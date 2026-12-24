<?php

namespace Jatayu\ErrorBucket\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Jatayu\ErrorBucket\ErrorBucketClient;
use Jatayu\ErrorBucket\Facades\ErrorBucket;
use Jatayu\ErrorBucket\Tests\TestCase;
use RuntimeException;

class ErrorBucketPackageTest extends TestCase
{
    public function test_auto_discovery_registers_client_facade_and_log_channel(): void
    {
        $this->assertInstanceOf(ErrorBucketClient::class, app(ErrorBucketClient::class));
        $this->assertInstanceOf(ErrorBucketClient::class, ErrorBucket::getFacadeRoot());
        $this->assertContains('error_bucket', config('logging.channels.stack.channels'));
        $this->assertSame('custom', config('logging.channels.error_bucket.driver'));
    }

    public function test_it_reports_exceptions_automatically_without_duplicating_into_log_stack(): void
    {
        config(['logging.default' => 'error_bucket']);

        Http::fake([
            'http://127.0.0.1:8001/api/v1/errors' => Http::response(['status' => 'accepted'], 202),
        ]);

        report(new RuntimeException('Auto-hooked package exception'));

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request): bool {
            return $request->hasHeader('X-Error-Bucket-SDK', 'jatayu/laravel-error-bucket')
                && $request->hasHeader('X-Error-Bucket-Token', 'eb_live_pkg_test_token_12345')
                && $request->hasHeader('Authorization', 'Bearer eb_live_pkg_test_token_12345')
                && $request->data()['message'] === 'Auto-hooked package exception';
        });
    }

    public function test_it_scrubs_sensitive_request_data_and_truncates_oversized_payloads(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/v1/errors' => Http::response(['status' => 'accepted'], 202),
        ]);

        $fields = [
            'password' => 'top-secret',
            'email' => 'ops@activecargo.in',
        ];
        for ($i = 0; $i < 10; $i++) {
            $fields["chunk_{$i}"] = str_repeat('X', 7000);
        }

        $request = Request::create(
            'https://app.example.com/submit?token=abc',
            'POST',
            $fields,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer secret-jwt']
        );

        $sent = ErrorBucket::report(new RuntimeException(''), 'error', $request);

        $this->assertTrue($sent);

        Http::assertSent(function (ClientRequest $httpRequest): bool {
            $data = $httpRequest->data();

            return $data['message'] === RuntimeException::class
                && $data['headers']['authorization'] === '[REDACTED]'
                && $data['query_params']['token'] === '[REDACTED]'
                && $data['request_payload'] === [
                    '_truncated' => 'Client request payload exceeded 64 KB ingestion cap',
                ];
        });
    }

    public function test_it_parses_caught_stringified_exceptions_from_log_error(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/v1/errors' => Http::response(['status' => 'accepted'], 202),
        ]);

        $stringified = "PDOException: SQLSTATE[42S02]: Base table or view not found: 1146 Table 'active_crm_new.party' doesn't exist in D:\\xampp\\htdocs\\projects\\active-crm-new\\vendor\\laravel\\framework\\src\\Illuminate\\Database\\Connection.php:407\n"
            ."Stack trace:\n"
            ."#0 D:\\xampp\\htdocs\\projects\\active-crm-new\\app\\Services\\CfsTripService.php(450): App\\Repositories\\CfsTripRepository->listQuery()\n"
            .'#1 {main}';

        Log::channel('error_bucket')->error($stringified);

        Http::assertSent(function (ClientRequest $httpRequest): bool {
            $data = $httpRequest->data();

            return $data['exception_class'] === 'PDOException'
                && $data['line'] === 407
                && str_ends_with((string) $data['file'], 'Connection.php')
                && str_contains((string) $data['message'], "Table 'active_crm_new.party' doesn't exist");
        });
    }

    public function test_it_swallows_transport_failures(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/v1/errors' => static function (): void {
                throw new ConnectionException('Connection refused');
            },
        ]);

        $this->assertFalse(ErrorBucket::report(new RuntimeException('Unreachable test')));
    }

    public function test_test_command_verifies_ping_and_exception(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/v1/ping' => Http::response([
                'status' => 'ok',
                'project' => ['id' => 1, 'name' => 'Active CRM New', 'slug' => 'active-crm-new', 'environment' => 'local', 'status' => 'active'],
                'token' => ['name' => 'Primary', 'prefix' => 'eb_live_1234', 'last_four' => 'abcd'],
            ], 200),
            'http://127.0.0.1:8001/api/v1/errors' => Http::response(['status' => 'accepted'], 202),
        ]);

        $this->artisan('error-bucket:test --exception')
            ->expectsOutputToContain('Connected to Error Bucket successfully.')
            ->expectsOutputToContain('Synthetic test exception accepted by Error Bucket (HTTP 202).')
            ->assertExitCode(0);
    }

    public function test_toggles_disable_exception_and_log_forwarding_when_set_false(): void
    {
        Http::fake();
        config([
            'errorBucket.auto_report_exceptions' => false,
            'errorBucket.log_errors' => false,
        ]);

        report(new RuntimeException('Skipped auto report'));
        Log::channel('error_bucket')->error('Skipped log forwarding');

        Http::assertNothingSent();
    }

    public function test_ping_rejects_non_error_bucket_200_responses(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/api/v1/ping' => Http::response('<html>Not Error Bucket</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->artisan('error-bucket:test')
            ->expectsOutputToContain('Error Bucket ping failed:')
            ->assertExitCode(1);
    }

    public function test_it_does_not_duplicate_reportable_hook_when_exception_handler_is_decorated(): void
    {
        config(['logging.default' => 'null']);

        Http::fake([
            'http://127.0.0.1:8001/api/v1/errors' => Http::response(['status' => 'accepted'], 202),
        ]);

        $innerHandler = $this->app->make(ExceptionHandler::class);
        $this->app->singleton(ExceptionHandler::class, static fn () => new class($innerHandler) implements ExceptionHandler
        {
            public function __construct(private readonly ExceptionHandler $inner) {}

            public function report(\Throwable $e): void
            {
                $this->inner->report($e);
            }

            public function shouldReport(\Throwable $e): bool
            {
                return $this->inner->shouldReport($e);
            }

            public function render($request, \Throwable $e)
            {
                return $this->inner->render($request, $e);
            }

            public function renderForConsole($output, \Throwable $e): void
            {
                $this->inner->renderForConsole($output, $e);
            }

            public function reportable(callable $reportUsing)
            {
                return $this->inner->reportable($reportUsing);
            }
        });

        report(new RuntimeException('Decorated handler single report'));

        Http::assertSentCount(1);
    }

    public function test_install_and_uninstall_commands_manage_config_and_env_files(): void
    {
        $configPath = config_path('errorBucket.php');
        $legacyConfigPath = config_path('error-bucket.php');
        $envPath = base_path('.env');
        $envExamplePath = base_path('.env.example');

        $originalEnv = is_file($envPath) ? file_get_contents($envPath) : null;
        $originalEnvExample = is_file($envExamplePath) ? file_get_contents($envExamplePath) : null;

        try {
            @unlink($configPath);
            @unlink($legacyConfigPath);
            file_put_contents($envPath, "APP_NAME=TestApp\n");
            file_put_contents($envExamplePath, "APP_NAME=Laravel\n");

            $this->artisan('error-bucket:install')
                ->expectsOutputToContain('Error Bucket SDK installed.')
                ->assertExitCode(0);

            $this->assertFileExists($configPath);
            $this->assertStringContainsString('ERROR_BUCKET_ENABLED=true', (string) file_get_contents($envPath));
            $this->assertStringContainsString('ERROR_BUCKET_ENABLED=false', (string) file_get_contents($envExamplePath));

            file_put_contents($legacyConfigPath, "<?php return [];\n");

            $exitCode = Artisan::call('error-bucket:uninstall');
            $output = Artisan::output();

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('Removed config/errorBucket.php.', $output);
            $this->assertStringContainsString('Removed config/error-bucket.php.', $output);
            $this->assertStringContainsString('Removed ERROR_BUCKET_* keys from .env.', $output);
            $this->assertStringContainsString('Removed ERROR_BUCKET_* keys from .env.example.', $output);
            $this->assertStringContainsString('Error Bucket SDK uninstalled.', $output);

            $this->assertFileDoesNotExist($configPath);
            $this->assertFileDoesNotExist($legacyConfigPath);
            $this->assertSame("APP_NAME=TestApp\n", file_get_contents($envPath));
            $this->assertSame("APP_NAME=Laravel\n", file_get_contents($envExamplePath));
        } finally {
            @unlink($configPath);
            @unlink($legacyConfigPath);

            if ($originalEnv === null) {
                @unlink($envPath);
            } else {
                file_put_contents($envPath, $originalEnv);
            }

            if ($originalEnvExample === null) {
                @unlink($envExamplePath);
            } else {
                file_put_contents($envExamplePath, $originalEnvExample);
            }
        }
    }
}
