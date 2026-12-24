<?php

namespace Jatayu\ErrorBucket;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Fail-safe HTTP client for verifying connectivity and sending errors to Error Bucket.
 */
class ErrorBucketClient
{
    private static bool $isReporting = false;

    /**
     * @var WeakMap<Throwable, bool>|null
     */
    private static ?WeakMap $reportedExceptions = null;

    public function __construct(
        private readonly PayloadBuilder $payloadBuilder,
    ) {}

    /**
     * Resolve the active HTTP request only outside real CLI/queue executions.
     */
    public static function currentHttpRequest(): ?Request
    {
        if ((app()->runningInConsole() && ! app()->runningUnitTests()) || ! app()->bound('request')) {
            return null;
        }

        $request = request();

        return $request instanceof Request ? $request : null;
    }

    /**
     * Report a Throwable exception to Error Bucket.
     *
     * @param  array<string, mixed>  $extraContext
     */
    public function report(Throwable $e, string $level = 'error', ?Request $request = null, array $extraContext = []): bool
    {
        if (self::$isReporting || ! $this->isConfigured() || $this->isExcluded($e)) {
            return false;
        }

        self::$reportedExceptions ??= new WeakMap;
        self::$reportedExceptions[$e] = true;

        return $this->sendSafely(fn (): array => $this->payloadBuilder->build($e, $level, $request, $extraContext));
    }

    /**
     * Forward a caught Laravel Log error record to Error Bucket, deduplicating reported Throwables.
     *
     * @param  array<string, mixed>  $context
     */
    public function reportLog(string $level, string $message, array $context = [], ?Request $request = null): bool
    {
        if (self::$isReporting || ! $this->isConfigured() || ! (bool) config('errorBucket.log_errors', true)) {
            return false;
        }

        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        if ($exception instanceof Throwable) {
            self::$reportedExceptions ??= new WeakMap;
            if (isset(self::$reportedExceptions[$exception])) {
                return false;
            }

            $extra = $context;
            if (trim($message) !== '' && trim($message) !== trim($exception->getMessage())) {
                $extra['log_message'] = $message;
            }

            return $this->report($exception, $level, $request, $extra);
        }

        return $this->sendSafely(fn (): array => $this->payloadBuilder->buildForLog($level, $message, $context, $request));
    }

    /**
     * Send a pre-built payload directly to POST /api/v1/errors.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload): bool
    {
        if (self::$isReporting || ! $this->isConfigured()) {
            return false;
        }

        return $this->sendSafely(static fn (): array => $payload);
    }

    /**
     * Verify endpoint reachability and API token authentication via GET /api/v1/ping.
     *
     * @return array<string, mixed>
     */
    public function ping(): array
    {
        if ($this->baseUrl() === '' || $this->token() === '') {
            throw new RuntimeException('ERROR_BUCKET_URL and ERROR_BUCKET_TOKEN must both be configured.');
        }

        $response = $this->httpClient()->get('/api/v1/ping');
        $response->throw();

        $decoded = $response->json();

        if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'ok' || ! is_array($decoded['project'] ?? null)) {
            throw new RuntimeException('Unexpected response from Error Bucket /api/v1/ping endpoint.');
        }

        return $decoded;
    }

    /**
     * @param  callable(): array<string, mixed>  $payloadFactory
     */
    private function sendSafely(callable $payloadFactory): bool
    {
        self::$isReporting = true;

        try {
            $payload = $payloadFactory();
            $response = $this->httpClient()->post('/api/v1/errors', $payload);

            return $response->status() === 202;
        } catch (Throwable) {
            return false;
        } finally {
            self::$isReporting = false;
        }
    }

    private function httpClient(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withToken($this->token())
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'User-Agent' => 'jatayu-laravel-error-bucket/1.0',
                'X-Error-Bucket-SDK' => 'jatayu/laravel-error-bucket',
                'X-Error-Bucket-Token' => $this->token(),
            ])
            ->connectTimeout(max(0.2, (float) config('errorBucket.connect_timeout', 1.5)))
            ->timeout(max(0.5, (float) config('errorBucket.timeout', 2.5)));
    }

    private function isConfigured(): bool
    {
        return (bool) config('errorBucket.enabled', false)
            && $this->baseUrl() !== ''
            && $this->token() !== '';
    }

    private function baseUrl(): string
    {
        $url = config('errorBucket.url');
        if (! is_string($url) || trim($url) === '') {
            $url = config('errorBucket.endpoint', '');
        }

        return rtrim(trim((string) $url), '/');
    }

    private function token(): string
    {
        return trim((string) config('errorBucket.token', ''));
    }

    private function isExcluded(Throwable $e): bool
    {
        $excluded = config('errorBucket.excluded_exceptions', []);
        if (! is_array($excluded)) {
            return false;
        }

        foreach ($excluded as $class) {
            if (is_string($class) && $class !== '' && $e instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
