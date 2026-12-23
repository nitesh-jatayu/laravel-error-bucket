# `jatayu/laravel-error-bucket`

Reusable Laravel SDK (Laravel 10, 11, and 12) for reporting unhandled exceptions and caught `Log::error` events to **Error Bucket** over `/api/v1/*`.

## Features

- **Zero-config Laravel auto-discovery:** Automatically registers `ErrorBucketServiceProvider`, hooks `ExceptionHandler::reportable()`, and attaches the `error_bucket` Monolog channel to the default `stack` log channel.
- **Deduplicated exception + log forwarding:** Forwards both uncaught exceptions (`report($e)`) and caught `Log::error($e)` / `Log::error('...')` calls without double-reporting the same `Throwable`.
- **Fail-safe & recursion-safe:** Enforces short connect/request timeouts, swallows transport failures, and guards against infinite reporting loops.
- **Client-side redaction & bounds:** Scrubs sensitive headers, query params, and request payloads, caps stack traces at 100 frames, and stays below Error Bucket's 64 KB `request_payload` limit.
- **Artisan helpers:** `php artisan error-bucket:install`, `php artisan error-bucket:test [--exception]`, and `php artisan error-bucket:uninstall`.

---

## Installation

### Option 1: Install directly from a local sibling folder (Monorepo / Local XAMPP)

In your Laravel project directory (for example `active-crm-new`, `active-cargo`, etc.):

```powershell
composer config repositories.jatayu-error-bucket path ../laravel-error-bucket
composer require jatayu/laravel-error-bucket
```

### Option 2: Install directly from Git / GitHub VCS

Push this repository to GitHub and tag a release (e.g., `v1.0.0`), then in any Laravel app:

```powershell
composer config repositories.jatayu-error-bucket vcs https://github.com/jatayudev/laravel-error-bucket.git
composer require jatayu/laravel-error-bucket:^1.0
```

### Option 3: Install from Packagist (once published)

```powershell
composer require jatayu/laravel-error-bucket
```

---

## Configuration

Run the installer command (or set the `.env` variables directly):

```powershell
php artisan error-bucket:install
```

Add your project's settings in `.env`:

```env
ERROR_BUCKET_ENABLED=true
ERROR_BUCKET_URL=http://127.0.0.1:8001
ERROR_BUCKET_TOKEN=eb_live_your_project_token
ERROR_BUCKET_PROJECT_ID=1
ERROR_BUCKET_ENV="${APP_ENV}"
ERROR_BUCKET_TIMEOUT=2.5
```

> No edits to `bootstrap/app.php`, `app/Exceptions/Handler.php`, or `config/logging.php` are required.

---

## Verify Connectivity

```powershell
php artisan error-bucket:test
php artisan error-bucket:test --exception
```

## Uninstall

Remove the published `config/errorBucket.php` file and `ERROR_BUCKET_*` environment variables:

```powershell
php artisan error-bucket:uninstall
```

## Optional Env Toggles

| Variable | Default | Purpose |
|---|---|---|
| `ERROR_BUCKET_ENABLED` | `false` | Master toggle (`false` in `phpunit.xml` recommended) |
| `ERROR_BUCKET_AUTO_REPORT` | `true` | Auto-hook `ExceptionHandler::reportable()` |
| `ERROR_BUCKET_LOG_ERRORS` | `true` | Auto-attach `error_bucket` channel to `stack` |
| `ERROR_BUCKET_LOG_LEVEL` | `error` | Minimum Monolog level forwarded (`error`..`emergency`) |
| `ERROR_BUCKET_CONNECT_TIMEOUT` | `1.5` | HTTP connect timeout in seconds |
| `ERROR_BUCKET_TIMEOUT` | `2.5` | Total HTTP request timeout in seconds |
| `ERROR_BUCKET_RELEASE` | `null` | Optional release/version tag attached to `context.release` |
