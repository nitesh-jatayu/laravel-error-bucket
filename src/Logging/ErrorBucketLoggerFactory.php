<?php

namespace Jatayu\ErrorBucket\Logging;

use Monolog\Level;
use Monolog\Logger;
use Throwable;

class ErrorBucketLoggerFactory
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __invoke(array $config): Logger
    {
        $configuredLevel = $config['level'] ?? 'error';

        try {
            $level = is_string($configuredLevel)
                ? Level::fromName($configuredLevel)
                : Level::Error;
        } catch (Throwable) {
            $level = Level::Error;
        }

        return new Logger('error_bucket', [
            new ErrorBucketLogHandler($level),
        ]);
    }
}
