<?php

namespace Jatayu\ErrorBucket\Tests;

use Jatayu\ErrorBucket\ErrorBucketServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            ErrorBucketServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('error-bucket.enabled', true);
        $app['config']->set('error-bucket.url', 'http://127.0.0.1:8001');
        $app['config']->set('error-bucket.token', 'eb_live_pkg_test_token_12345');
        $app['config']->set('error-bucket.project_id', 1);
        $app['config']->set('error-bucket.environment', 'testing');
        $app['config']->set('error-bucket.timeout', 2.5);
        $app['config']->set('error-bucket.connect_timeout', 1.5);
    }
}
