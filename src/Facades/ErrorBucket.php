<?php

namespace Jatayu\ErrorBucket\Facades;

use Illuminate\Support\Facades\Facade;
use Jatayu\ErrorBucket\ErrorBucketClient;

/**
 * @method static bool report(\Throwable $e, string $level = 'error', ?\Illuminate\Http\Request $request = null, array $extraContext = [])
 * @method static bool reportLog(string $level, string $message, array $context = [], ?\Illuminate\Http\Request $request = null)
 * @method static bool send(array $payload)
 * @method static array ping()
 *
 * @see ErrorBucketClient
 */
class ErrorBucket extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ErrorBucketClient::class;
    }
}
