<?php

namespace Jatayu\ErrorBucket\Logging;

use Jatayu\ErrorBucket\ErrorBucketClient;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

class ErrorBucketLogHandler extends AbstractProcessingHandler
{
    public function __construct(int|string|Level $level = Level::Error, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        try {
            if (! function_exists('app') || ! app()->bound('config')) {
                return;
            }

            if (! config('error-bucket.enabled') || ! config('error-bucket.log_errors', true)) {
                return;
            }

            app(ErrorBucketClient::class)->reportLog(
                $record->level->toPsrLogLevel(),
                $record->message,
                $record->context,
                ErrorBucketClient::currentHttpRequest(),
            );
        } catch (Throwable) {
            // Never disrupt host application logging if Error Bucket forwarding fails.
        }
    }
}
