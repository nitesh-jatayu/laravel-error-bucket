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
        $app['config']->set('errorBucket.enabled', true);
        $app['config']->set('errorBucket.url', 'http://127.0.0.1:8001');
        $app['config']->set('errorBucket.token', 'eb_live_pkg_test_token_12345');
        $app['config']->set('errorBucket.project_id', 1);
        $app['config']->set('errorBucket.environment', 'testing');
        $app['config']->set('errorBucket.timeout', 2.5);
        $app['config']->set('errorBucket.connect_timeout', 1.5);
    }
}
