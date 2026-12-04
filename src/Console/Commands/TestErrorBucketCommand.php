<?php

namespace Jatayu\ErrorBucket\Console\Commands;

use Illuminate\Console\Command;
use Jatayu\ErrorBucket\ErrorBucketClient;
use RuntimeException;
use Throwable;

class TestErrorBucketCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'error-bucket:test {--exception : Also send a synthetic test exception to Error Bucket}';

    /**
     * @var string
     */
    protected $description = 'Verify connectivity, API token authentication, and optional error ingestion with Error Bucket';

    public function handle(ErrorBucketClient $client): int
    {
        if (! config('error-bucket.enabled')) {
            $this->warn('ERROR_BUCKET_ENABLED is false. Set ERROR_BUCKET_ENABLED=true in .env to enable reporting.');

            return self::FAILURE;
        }

        try {
            $pong = $client->ping();
        } catch (Throwable $e) {
            $this->error('Error Bucket ping failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $project = $pong['project'] ?? [];
        $token = $pong['token'] ?? [];

        $this->info('Connected to Error Bucket successfully.');
        $this->line(sprintf(
            'Project: #%s %s (%s) [%s / %s]',
            (string) ($project['id'] ?? '?'),
            (string) ($project['name'] ?? 'unknown'),
            (string) ($project['slug'] ?? 'unknown'),
            (string) ($project['environment'] ?? 'unknown'),
            (string) ($project['status'] ?? 'unknown'),
        ));
        $this->line(sprintf(
            'Token: %s (%s...%s)',
            (string) ($token['name'] ?? 'unknown'),
            (string) ($token['prefix'] ?? ''),
            (string) ($token['last_four'] ?? ''),
        ));

        if (! $this->option('exception')) {
            return self::SUCCESS;
        }

        $sent = $client->report(
            new RuntimeException('Error Bucket smoke test from '.config('app.name', 'laravel')),
            'error',
            null,
            ['source' => 'artisan:error-bucket:test']
        );

        if (! $sent) {
            $this->error('Failed to ingest synthetic test exception into Error Bucket.');

            return self::FAILURE;
        }

        $this->info('Synthetic test exception accepted by Error Bucket (HTTP 202).');

        return self::SUCCESS;
    }
}
