<?php

namespace Jatayu\ErrorBucket;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * Formats exceptions and error log records into Error Bucket's /api/v1/errors payload schema.
 */
class PayloadBuilder
{
    private const MAX_FRAMES = 100;

    private const MAX_PAYLOAD_BYTES = 60000;

    private const MAX_SCRUB_DEPTH = 10;

    private const VALID_LEVELS = [
        'debug',
        'info',
        'notice',
        'warning',
        'error',
        'critical',
        'alert',
        'emergency',
    ];

    /**
     * Build an ingestion payload from a Throwable instance.
     *
     * @param  array<string, mixed>  $extraContext
     * @return array<string, mixed>
     */
    public function build(Throwable $e, string $level = 'error', ?Request $request = null, array $extraContext = []): array
    {
        $rawMessage = trim($this->sanitizeUtf8($e->getMessage()));
        $rawFile = $this->sanitizeUtf8($e->getFile());
        $rawTrace = $this->sanitizeUtf8($e->getTraceAsString());

        $payload = [
            'environment' => $this->sanitizeEnvironment((string) config('error-bucket.environment', app()->environment())),
            'exception_class' => Str::limit($e::class, 191, ''),
            'message' => $rawMessage !== '' ? Str::limit($rawMessage, 65000) : Str::limit($e::class, 191, ''),
            'level' => $this->normalizeLevel($level),
            'file' => $rawFile !== '' ? Str::limit($rawFile, 500, '') : 'unknown',
            'line' => max(0, (int) $e->getLine()),
            'stack_trace' => $this->extractFrames($e),
            'raw_trace' => $rawTrace !== '' ? Str::limit($rawTrace, 65000) : null,
            'timestamp' => now()->utc()->toIso8601ZuluString(),
            'context' => $this->buildContext($extraContext),
        ];

        return $this->attachProjectAndRequest($payload, $request);
    }

    /**
     * Build an ingestion payload from a Monolog/Laravel error log entry.
     *
     * @param  array<string, mixed>  $extraContext
     * @return array<string, mixed>
     */
    public function buildForLog(string $level, string $message, array $extraContext = [], ?Request $request = null): array
    {
        $normalizedLevel = $this->normalizeLevel($level);
        $cleanMessage = trim($this->sanitizeUtf8($message));
        $parsed = $this->parseStringifiedException($cleanMessage);
        $callerFrames = $this->extractCallerFrames();

        if ($parsed !== null) {
            $exceptionClass = $parsed['exception_class'];
            $finalMessage = $parsed['message'];
            $file = $parsed['file'];
            $line = $parsed['line'];
            $frames = $parsed['frames'] !== [] ? $parsed['frames'] : $callerFrames;
            $rawTrace = $parsed['raw_trace'] !== '' ? $parsed['raw_trace'] : $cleanMessage;
        } else {
            $exceptionClass = 'Logged'.ucfirst($normalizedLevel);
            $finalMessage = $cleanMessage !== '' ? $cleanMessage : $exceptionClass;
            $file = $callerFrames[0]['file'] ?? 'unknown';
            $line = $callerFrames[0]['line'] ?? 0;
            $frames = $callerFrames;
            $rawTrace = null;
        }

        $payload = [
            'environment' => $this->sanitizeEnvironment((string) config('error-bucket.environment', app()->environment())),
            'exception_class' => Str::limit($exceptionClass, 191, ''),
            'message' => Str::limit($finalMessage, 65000),
            'level' => $normalizedLevel,
            'file' => Str::limit($file, 500, ''),
            'line' => max(0, (int) $line),
            'stack_trace' => $frames,
            'raw_trace' => $rawTrace !== null ? Str::limit($rawTrace, 65000) : null,
            'timestamp' => now()->utc()->toIso8601ZuluString(),
            'context' => $this->buildContext($extraContext, 'log'),
        ];

        return $this->attachProjectAndRequest($payload, $request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function attachProjectAndRequest(array $payload, ?Request $request): array
    {
        $projectId = (int) config('error-bucket.project_id', 0);
        if ($projectId >= 1) {
            $payload['project_id'] = $projectId;
        }

        if ($request !== null) {
            $payload['request_url'] = Str::limit($this->sanitizeUtf8($request->fullUrl()), 2048, '');
            $payload['request_method'] = Str::limit(strtoupper($request->method()), 16, '');
            $payload['request_id'] = $request->header('X-Request-Id')
                ? Str::limit($this->sanitizeUtf8((string) $request->header('X-Request-Id')), 128, '')
                : null;
            $payload['user_id'] = $this->resolveUserId($request);
            $payload['headers'] = $this->scrub($request->headers->all());
            $payload['query_params'] = $this->scrub($request->query());
            $payload['request_payload'] = $this->capRequestPayload($this->scrub($request->except(['_token', '_method'])));
        } else {
            $payload['request_method'] = app()->runningInConsole() ? 'CLI' : null;
        }

        return $payload;
    }

    private function normalizeLevel(string $level): string
    {
        $normalized = strtolower(trim($level));

        return in_array($normalized, self::VALID_LEVELS, true) ? $normalized : 'error';
    }

    private function sanitizeEnvironment(string $environment): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._-]/', '-', trim($environment)) ?: 'production';
        $clean = trim($clean, '-.');

        return Str::limit($clean !== '' ? $clean : 'production', 64, '');
    }

    /**
     * @param  array<string, mixed>  $extraContext
     * @return array<string, mixed>
     */
    private function buildContext(array $extraContext, ?string $source = null): array
    {
        $context = [
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'server' => gethostname() ?: null,
            'running_in_console' => app()->runningInConsole(),
            'source' => $source,
        ];

        $release = config('error-bucket.release');
        if (is_string($release) && trim($release) !== '') {
            $context['release'] = trim($release);
        }

        if ($extraContext !== []) {
            $context['extra'] = $this->scrub($extraContext);
        }

        return array_filter($context, static fn (mixed $value): bool => $value !== null);
    }

    private function resolveUserId(Request $request): ?string
    {
        try {
            $identifier = $request->user()?->getAuthIdentifier();
        } catch (Throwable) {
            return null;
        }

        if ($identifier === null || is_array($identifier) || is_object($identifier)) {
            return null;
        }

        $value = trim((string) $identifier);

        return $value !== '' ? Str::limit($this->sanitizeUtf8($value), 191, '') : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractFrames(Throwable $e): array
    {
        $vendorPrefix = str_replace('\\', '/', base_path('vendor')).'/';
        $originFile = $this->sanitizeUtf8($e->getFile() !== '' ? $e->getFile() : '[internal]');
        $normalizedOrigin = str_replace('\\', '/', $originFile);

        $frames = [[
            'file' => $originFile,
            'line' => max(0, (int) $e->getLine()),
            'class' => null,
            'function' => null,
            'type' => null,
            'is_vendor' => $originFile !== '[internal]' && str_starts_with($normalizedOrigin, $vendorPrefix),
        ]];

        foreach (array_slice($e->getTrace(), 0, self::MAX_FRAMES - 1) as $frame) {
            $file = $this->sanitizeUtf8((string) ($frame['file'] ?? '[internal]'));
            $normalizedFile = str_replace('\\', '/', $file);

            $frames[] = [
                'file' => $file,
                'line' => max(0, (int) ($frame['line'] ?? 0)),
                'class' => isset($frame['class']) ? $this->sanitizeUtf8((string) $frame['class']) : null,
                'function' => isset($frame['function']) ? $this->sanitizeUtf8((string) $frame['function']) : null,
                'type' => isset($frame['type']) ? (string) $frame['type'] : null,
                'is_vendor' => $file !== '[internal]' && str_starts_with($normalizedFile, $vendorPrefix),
            ];
        }

        return $frames;
    }

    /**
     * @return array{exception_class: string, message: string, file: string, line: int, frames: list<array<string, mixed>>, raw_trace: string}|null
     */
    private function parseStringifiedException(string $message): ?array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $message);
        $parts = explode("\nStack trace:\n", $normalized, 2);
        $header = $parts[0];
        $rawTrace = $parts[1] ?? '';

        if (str_ends_with($header, "\nStack trace:")) {
            $header = substr($header, 0, -strlen("\nStack trace:"));
        }

        if (! preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*):\s*([\s\S]+?)\s+in\s+(.+):(\d+)$/', trim($header), $matches)) {
            return null;
        }

        $vendorPrefix = str_replace('\\', '/', base_path('vendor')).'/';
        $frames = [];

        if ($rawTrace !== '') {
            foreach (explode("\n", $rawTrace) as $traceLine) {
                $traceLine = trim($traceLine);
                if (! preg_match('/^#\d+\s+(?:\[internal function\]|(.+?)\((\d+)\)):\s*(.*)$/', $traceLine, $frameMatch)) {
                    continue;
                }

                $frameFile = ($frameMatch[1] ?? '') !== '' ? $frameMatch[1] : '[internal]';
                $frameLine = ($frameMatch[2] ?? '') !== '' ? (int) $frameMatch[2] : 0;
                $call = trim($frameMatch[3] ?? '');
                $class = null;
                $type = null;
                $function = $call !== '' ? $call : null;

                if (preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(->|::)([^(]+)\(/', $call, $callMatch)) {
                    $class = $callMatch[1];
                    $type = $callMatch[2];
                    $function = $callMatch[3];
                } elseif (preg_match('/^([^(]+)\(/', $call, $fnMatch)) {
                    $function = $fnMatch[1];
                }

                $frames[] = [
                    'file' => $frameFile,
                    'line' => $frameLine,
                    'class' => $class,
                    'function' => $function,
                    'type' => $type,
                    'is_vendor' => $frameFile !== '[internal]' && str_starts_with(str_replace('\\', '/', $frameFile), $vendorPrefix),
                ];

                if (count($frames) >= self::MAX_FRAMES) {
                    break;
                }
            }
        }

        return [
            'exception_class' => $matches[1],
            'message' => trim($matches[2]) !== '' ? trim($matches[2]) : $matches[1],
            'file' => trim($matches[3]) !== '' ? trim($matches[3]) : 'unknown',
            'line' => (int) $matches[4],
            'frames' => $frames,
            'raw_trace' => $rawTrace,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractCallerFrames(): array
    {
        $vendorPrefix = str_replace('\\', '/', base_path('vendor')).'/';
        $packageSrcPrefix = str_replace('\\', '/', realpath(__DIR__) ?: __DIR__).'/';
        $skipPrefixes = array_values(array_unique([
            $packageSrcPrefix,
            str_replace('\\', '/', __DIR__).'/',
            str_replace('\\', '/', base_path('vendor/jatayu/laravel-error-bucket/src/')),
            str_replace('\\', '/', base_path('vendor/monolog/')),
            str_replace('\\', '/', base_path('vendor/laravel/framework/src/Illuminate/Log/')),
            str_replace('\\', '/', base_path('vendor/laravel/framework/src/Illuminate/Support/Facades/')),
        ]));

        $frames = [];

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $file = $this->sanitizeUtf8((string) ($frame['file'] ?? '[internal]'));
            $normalizedFile = str_replace('\\', '/', $file);

            $shouldSkip = false;
            foreach ($skipPrefixes as $prefix) {
                if (str_starts_with($normalizedFile, $prefix)) {
                    $shouldSkip = true;
                    break;
                }
            }

            if ($shouldSkip) {
                continue;
            }

            $frames[] = [
                'file' => $file,
                'line' => max(0, (int) ($frame['line'] ?? 0)),
                'class' => isset($frame['class']) ? $this->sanitizeUtf8((string) $frame['class']) : null,
                'function' => isset($frame['function']) ? $this->sanitizeUtf8((string) $frame['function']) : null,
                'type' => isset($frame['type']) ? (string) $frame['type'] : null,
                'is_vendor' => $file !== '[internal]' && str_starts_with($normalizedFile, $vendorPrefix),
            ];

            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }
        }

        return $frames;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function scrub(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_SCRUB_DEPTH) {
            return ['_truncated' => 'Max scrub depth reached'];
        }

        $needles = array_map(
            static fn (mixed $item): string => strtolower(trim((string) $item)),
            (array) config('error-bucket.scrub_keys', [])
        );

        $clean = [];

        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            $isSensitive = false;

            foreach ($needles as $needle) {
                if ($needle !== '' && str_contains($lowerKey, $needle)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $clean[$key] = '[REDACTED]';
            } elseif ($value instanceof UploadedFile) {
                $clean[$key] = '[UploadedFile: '.$this->sanitizeUtf8($value->getClientOriginalName()).']';
            } elseif (is_object($value)) {
                $clean[$key] = '[object '.$value::class.']';
            } elseif (is_array($value)) {
                $clean[$key] = $this->scrub($value, $depth + 1);
            } elseif (is_string($value)) {
                $clean[$key] = Str::limit($this->sanitizeUtf8($value), 8192);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private function capRequestPayload(array $payload): array
    {
        $encoded = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);

        if ($encoded !== false && strlen($encoded) <= self::MAX_PAYLOAD_BYTES) {
            return $payload;
        }

        return ['_truncated' => 'Client request payload exceeded 64 KB ingestion cap'];
    }

    private function sanitizeUtf8(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $converted = @mb_convert_encoding($value, 'UTF-8', 'UTF-8');

        return is_string($converted) ? $converted : '';
    }
}
