<?php

namespace Jatayu\ErrorBucket\Console\Commands;

use Illuminate\Console\Command;

class UninstallErrorBucketCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'error-bucket:uninstall';

    /**
     * @var string
     */
    protected $description = 'Remove published Error Bucket configuration and environment variables';

    public function handle(): int
    {
        $this->removePublishedConfigs();
        $this->removeEnvKeys(base_path('.env'));
        $this->removeEnvKeys(base_path('.env.example'));

        $this->info('Error Bucket SDK uninstalled.');
        $this->line('Next: remove the package via Composer if desired:');
        $this->line('  composer remove jatayu/laravel-error-bucket');

        return self::SUCCESS;
    }

    private function removePublishedConfigs(): void
    {
        foreach (['errorBucket.php', 'error-bucket.php'] as $filename) {
            $path = config_path($filename);
            if (! is_file($path)) {
                continue;
            }

            if (@unlink($path)) {
                $this->line('Removed config/'.$filename.'.');
            }
        }
    }

    private function removeEnvKeys(string $path): void
    {
        if (! is_file($path) || ! is_writable($path)) {
            return;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return;
        }

        $eol = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\n|\r/', $contents);
        if ($lines === false) {
            return;
        }

        $filtered = [];
        $removed = false;

        foreach ($lines as $line) {
            if (preg_match('/^\s*ERROR_BUCKET_[A-Z0-9_]*=/', $line) === 1) {
                $removed = true;

                continue;
            }

            $filtered[] = $line;
        }

        if (! $removed) {
            return;
        }

        while ($filtered !== [] && trim((string) end($filtered)) === '') {
            array_pop($filtered);
        }

        $updated = $filtered === [] ? '' : implode($eol, $filtered).$eol;
        file_put_contents($path, $updated);
        $this->line('Removed ERROR_BUCKET_* keys from '.basename($path).'.');
    }
}
