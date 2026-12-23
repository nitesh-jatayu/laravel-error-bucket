<?php

namespace Jatayu\ErrorBucket;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use Jatayu\ErrorBucket\Console\Commands\InstallErrorBucketCommand;
use Jatayu\ErrorBucket\Console\Commands\TestErrorBucketCommand;
use Jatayu\ErrorBucket\Console\Commands\UninstallErrorBucketCommand;
use Jatayu\ErrorBucket\Logging\ErrorBucketLoggerFactory;
use Throwable;

class ErrorBucketServiceProvider extends ServiceProvider
{
    private bool $exceptionHookRegistered = false;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/errorBucket.php', 'errorBucket');

        $this->app->singleton(PayloadBuilder::class);
        $this->app->singleton(ErrorBucketClient::class, function ($app): ErrorBucketClient {
            return new ErrorBucketClient($app->make(PayloadBuilder::class));
        });

        $this->registerLoggingChannel();
        $this->registerExceptionHandlerHook();
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/errorBucket.php' => config_path('errorBucket.php'),
            ], 'error-bucket-config');

            $this->commands([
                InstallErrorBucketCommand::class,
                TestErrorBucketCommand::class,
                UninstallErrorBucketCommand::class,
            ]);
        }
    }

    private function registerLoggingChannel(): void
    {
        $config = $this->app->make('config');

        if (! $config->has('logging.channels.error_bucket')) {
            $config->set('logging.channels.error_bucket', [
                'driver' => 'custom',
                'via' => ErrorBucketLoggerFactory::class,
                'level' => $config->get('errorBucket.log_level', 'error'),
            ]);
        }

        if (! $config->get('errorBucket.log_errors', true)) {
            return;
        }

        if ($config->get('logging.default') === 'stack') {
            $stackChannels = $config->get('logging.channels.stack.channels', []);
            if (is_array($stackChannels) && ! in_array('error_bucket', $stackChannels, true)) {
                $stackChannels[] = 'error_bucket';
                $config->set('logging.channels.stack.channels', $stackChannels);
            }
        }
    }

    private function registerExceptionHandlerHook(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($this->exceptionHookRegistered || ! method_exists($handler, 'reportable')) {
                return;
            }

            $this->exceptionHookRegistered = true;

            $handler->reportable(function (Throwable $e): void {
                if (! $this->app->make('config')->get('errorBucket.auto_report_exceptions', true)) {
                    return;
                }

                $this->app->make(ErrorBucketClient::class)->report(
                    $e,
                    'error',
                    ErrorBucketClient::currentHttpRequest(),
                );
            });
        });
    }
}
