<?php

namespace Jatayu\ErrorBucket\Console\Commands;

use Illuminate\Console\Command;
use Jatayu\ErrorBucket\ErrorBucketServiceProvider;

class InstallErrorBucketCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'error-bucket:install {--force : Overwrite existing config/error-bucket.php if present}';

    /**
     * @var string
     */
    protected $description = 'Publish Error Bucket configuration and append missing environment variables';

    /**
     * @var array<string, string>
     */
    private const ENV_DEFAULTS = [
        'ERROR_BUCKET_ENABLED' => 'true',
        'ERROR_BUCKET_URL' => 'http://127.0.0.1:8001',
        'ERROR_BUCKET_TOKEN' => '',
        'ERROR_BUCKET_PROJECT_ID' => '',
        'ERROR_BUCKET_ENV' => '"${APP_ENV}"',
        'ERROR_BUCKET_TIMEOUT' => '2.5',
    ];

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--provider' => ErrorBucketServiceProvider::class,
            '--tag' => 'error-bucket-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $this->appendMissingEnvKeys(base_path('.env'));
        $this->appendMissingEnvKeys(base_path('.env.example'), forceDisabled: true);

        $this->info('Error Bucket SDK installed.');
        $this->line('Next: set ERROR_BUCKET_URL, ERROR_BUCKET_TOKEN, and ERROR_BUCKET_PROJECT_ID in .env, then run:');
        $this->line('  php artisan error-bucket:test --exception');

        return self::SUCCESS;
    }

    private function appendMissingEnvKeys(string $path, bool $forceDisabled = false): void
    {
        if (! is_file($path) || ! is_writable($path)) {
            return;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return;
        }

        $linesToAdd = [];
        foreach (self::ENV_DEFAULTS as $key => $value) {
            if (preg_match('/^'.preg_quote($key, '/').'=/m', $contents)) {
                continue;
            }

            if ($forceDisabled && $key === 'ERROR_BUCKET_ENABLED') {
                $value = 'false';
            }

            $linesToAdd[] = "{$key}={$value}";
        }

        if ($linesToAdd === []) {
            return;
        }

        $separator = str_ends_with($contents, "\n") ? "\n" : "\n\n";
        file_put_contents($path, $contents.$separator.implode("\n", $linesToAdd)."\n");
        $this->line('Updated '.basename($path).' with missing ERROR_BUCKET_* keys.');
    }
}
