<?php

use App\Http\Controllers\PageController;
use App\Models\CardPayments;
use App\Models\Storefront;
use App\Payments\Stripe;
use App\Support\ConfigDataException;
use App\Support\OrderEmails;
use App\Support\OrderStatus;
use App\Support\StoreConfig;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('storefront:refresh-catalog', function () {
    Storefront::refresh();
    $this->info('Catalog cache invalidated: the next page request rebuilds it from the database.');
})->purpose('Show admin catalog changes immediately (otherwise they appear within ~1–6 minutes)');

Artisan::command('storefront:retry-order-emails', function () {
    $this->info('Re-queued '.OrderEmails::retryStuck().' order confirmation email(s).');
})->purpose('Re-queue order confirmation emails that are queued, failed or stuck (safe to repeat; sent ones are never resent)');

Artisan::command('storefront:reconcile-payments {--minutes=2}', function () {
    if (! Stripe::ready()) {
        return $this->warn('Stripe is not configured: '.Stripe::problem());
    }
    $out = CardPayments::reconcilePending((int) $this->option('minutes'));
    $this->info($out ? json_encode($out) : 'No card payments waiting for confirmation.');
})->purpose('Ask Stripe about card payments still waiting for their webhook and apply verified results (same rules as the webhook)');

// Needs the usual cron entry:  * * * * * php artisan schedule:run
Schedule::command('storefront:retry-order-emails')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('storefront:reconcile-payments')->everyFiveMinutes()->withoutOverlapping();

/*
| Read-only check of the running configuration before/after a deploy (STOREFRONT_DEPLOYMENT_CHECKLIST.md). Prints only
| setting names and verdicts, never secret values. Exit code 1 when any FAIL is found.
*/
Artisan::command('storefront:deploy-check', function () {
    $rows = [];
    $add = function (string $level, string $item, string $note) use (&$rows) {
        $rows[] = [$level, $item, $note];
    };
    $url = (string) config('app.url');

    $add(app()->isProduction() ? 'OK' : 'FAIL', 'APP_ENV', app()->isProduction() ? 'production' : 'must be production (now: '.app()->environment().')');
    $add(config('app.debug') ? 'FAIL' : 'OK', 'APP_DEBUG', config('app.debug') ? 'must be false: errors would show code and settings' : 'false');
    $add(config('app.key') ? 'OK' : 'FAIL', 'APP_KEY', config('app.key') ? 'set' : 'missing: run php artisan key:generate once (never rotate casually: it signs sessions)');
    $add(str_starts_with($url, 'https://') ? 'OK' : 'FAIL', 'APP_URL', str_starts_with($url, 'https://') ? 'https' : 'must be the public https origin (canonical URLs, sitemap, robots.txt, cookies)');
    // Canonicals, Open Graph, JSON-LD, the sitemap and robots.txt are built from APP_URL: a local/test host there would
    // publish unreachable URLs to search engines.
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $localHost = $host === '' || in_array(trim($host, '[]'), ['localhost', '0.0.0.0', '::1'], true) || str_starts_with($host, '127.')
        || (bool) preg_match('/\.(test|local|localhost|invalid)$/', $host);
    $add($localHost ? 'FAIL' : 'OK', 'APP_URL host', $localHost ? 'local/test host ('.($host ?: 'none').'): set the public domain (canonical URLs and the sitemap use it)' : $host);
    $add(config('app.timezone') === 'UTC' ? 'OK' : 'WARN', 'APP_TIMEZONE', config('app.timezone') === 'UTC' ? 'UTC (storage standard)' : 'expected UTC; use STOREFRONT_DISPLAY_TIMEZONE for display');
    $add(config('session.secure') ? 'OK' : 'FAIL', 'SESSION_SECURE_COOKIE', config('session.secure') ? 'true' : 'must be true over HTTPS');
    $add(in_array(config('session.driver'), ['file', 'redis', 'database', 'memcached'], true) ? 'OK' : 'FAIL', 'SESSION_DRIVER', (string) config('session.driver').(config('session.driver') === 'database' ? ' (needs a sessions table: not in sql/ecom.sql)' : ''));
    if (config('session.driver') === 'database') {
        $rows[array_key_last($rows)][0] = 'FAIL';
    }
    $cache = (string) config('cache.default');
    $add(in_array($cache, ['file', 'redis'], true) ? 'OK' : 'FAIL', 'CACHE_STORE', $cache.(in_array($cache, ['file', 'redis'], true) ? '' : ': use file (one server) or redis (several); database has no cache table in sql/ecom.sql'));
    $add(in_array(config('queue.default'), ['sync', 'redis'], true) ? 'OK' : 'WARN', 'QUEUE_CONNECTION', config('queue.default').' (the storefront queues nothing; database needs a jobs table)');
    $level = (string) config('logging.channels.'.config('logging.default').'.level', config('logging.channels.single.level'));
    $add($level === 'debug' ? 'WARN' : 'OK', 'LOG_LEVEL', $level.($level === 'debug' ? ': use warning or error in production' : ''));
    $add(in_array(config('mail.default'), ['log', 'array'], true) ? 'WARN' : 'OK', 'MAIL_MAILER', config('mail.default').(in_array(config('mail.default'), ['log', 'array'], true) ? ': password-reset emails will not be delivered' : ''));
    $add(config('database.connections.mysql.timezone') === '+00:00' ? 'OK' : 'WARN', 'DB_TIMEZONE', (string) config('database.connections.mysql.timezone'));
    $add(file_exists(public_path('robots.txt')) ? 'FAIL' : 'OK', 'public/robots.txt', file_exists(public_path('robots.txt')) ? 'remove it: it hides the dynamic /robots.txt' : 'absent (dynamic route serves robots.txt)');
    foreach (['.env', 'composer.json'] as $f) {
        $add(file_exists(public_path($f)) ? 'FAIL' : 'OK', 'public/'.$f, file_exists(public_path($f)) ? 'must not be inside the web root' : 'not in web root');
    }
    // public/storage must be the `php artisan storage:link` symlink to storage/app/public (sourcing-request photos are
    // served from there) — never a copy of, or a link to, the whole storage directory.
    $link = public_path('storage');
    $target = is_link($link) ? realpath($link) : false;
    $publicDisk = realpath(storage_path('app/public'));
    $linkOk = $target && $publicDisk && $target === $publicDisk;
    $add($linkOk ? 'OK' : 'FAIL', 'public/storage', $linkOk ? 'symlink to storage/app/public' : (file_exists($link) || is_link($link)
        ? 'must be only the storage:link symlink to storage/app/public (remove it and run php artisan storage:link)'
        : 'missing: run php artisan storage:link (staff cannot view sourcing-request photos without it)'));
    foreach ([storage_path('framework/cache'), storage_path('framework/sessions'), storage_path('framework/views'), storage_path('logs'), storage_path('app/public'), base_path('bootstrap/cache')] as $dir) {
        $add(is_writable($dir) ? 'OK' : 'FAIL', str_replace(base_path().'/', '', $dir), is_writable($dir) ? 'writable' : 'must be writable by the web server user');
    }
    // Uploaded photos are decoded and re-encoded with GD (App\Support\ImageUpload); without it every upload is refused.
    $gd = extension_loaded('gd') && function_exists('imagecreatefromstring') && function_exists('imagejpeg') && function_exists('imagepng') && function_exists('imagewebp');
    $add($gd ? 'OK' : 'FAIL', 'PHP gd extension', $gd ? 'loaded (JPEG, PNG, WebP)' : 'required with JPEG, PNG and WebP support: photo uploads are re-encoded for safety');

    $tz = (string) config('storefront.display_timezone');
    $tzValid = in_array($tz, timezone_identifiers_list(), true);
    $add(! $tzValid ? 'FAIL' : ($tz === 'Australia/Sydney' ? 'OK' : 'WARN'), 'STOREFRONT_DISPLAY_TIMEZONE', ! $tzValid ? "not a valid time zone: {$tz}" : ($tz === 'Australia/Sydney' ? $tz : "{$tz} (owner decision is Australia/Sydney; unset it to use the default)"));
    $add(config('storefront.trusted_proxies') ? 'OK' : 'WARN', 'TRUSTED_PROXIES', config('storefront.trusted_proxies') ? 'set' : 'empty: set it if a load balancer/CDN terminates TLS');

    // Admin-managed business configuration (config_data, App\Support\StoreConfig): every key must exist and be valid,
    // or the pages that need it fail. The checks below that read it are skipped while it is unreadable.
    try {
        $configProblems = StoreConfig::problems();
        $add($configProblems ? 'FAIL' : 'OK', 'config_data', $configProblems
            ? implode(' | ', $configProblems)
            : 'all '.count(StoreConfig::KEYS).' keys present and valid');
        $configOk = $configProblems === [];
    } catch (ConfigDataException $e) {
        $add('FAIL', 'config_data', $e->getMessage());
        $configOk = false;
    }
    $cfg = fn (string $key) => StoreConfig::get($key);

    if ($configOk) {
        // Policy pages stay "being finalised" (noindex, not in the sitemap) until the owner approves their wording.
        $pages = array_keys(PageController::INFO_PAGES);
        $listed = (array) $cfg('approved_info_pages');
        $unknown = array_diff($listed, $pages);
        $pending = array_diff($pages, $listed);
        $add($unknown ? 'FAIL' : ($pending ? 'WARN' : 'OK'), 'config_data approved_info_pages', $unknown
            ? 'unknown page(s): '.implode(', ', $unknown).' (allowed: '.implode(', ', $pages).')'
            : ($pending ? 'not approved yet (shown as drafts, noindex): '.implode(', ', $pending) : 'all policy pages approved'));
        $contact = array_filter((array) $cfg('contact_details'));
        $add($contact ? 'OK' : 'WARN', 'config_data contact_details', $contact ? 'set: '.implode(', ', array_keys($contact)) : 'none set: /contact shows only the form (owner to provide email/phone/hours)');

    }

    // Admin order contract: dedicated gift columns and the 11-value order_status enum must exist before orders are placed
    // (the storefront writes gift_wrap_* on every order). Verdict only; run the Admin's SQL, never ALTER from here.
    try {
        $missing = array_values(array_filter(
            ['orders.order_note', 'orders.gift_wrap_requested', 'orders.gift_wrap_items_count', 'orders.gift_wrap_fee', 'orders.gift_message', 'order_items.gift_wrap_qty'],
            fn ($c) => ! Schema::hasColumn(...explode('.', $c))
        ));
        $enum = (string) (DB::selectOne("SELECT COLUMN_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'order_status'")->t ?? '');
        $enumMissing = array_values(array_filter(OrderStatus::ALL, fn ($v) => ! str_contains($enum, "'{$v}'")));
    } catch (Throwable) {
        $missing = ['(database unreachable)'];
        $enumMissing = [];
    }
    $add($missing || $enumMissing ? 'FAIL' : 'OK', 'Admin order contract (order_note, gift columns + 11 order statuses)', $missing || $enumMissing
        ? 'missing: '.implode(', ', array_merge($missing, $enumMissing)).' (apply the Admin SQL: GIFT WRAPPING and ORDER STATUS PROGRESSION blocks)'
        : 'gift columns and all 11 order_status values present');

    if ($configOk) {
        // Return requests: off by default. Turning them on needs an approved policy, the tables in sql/proposed_changes.sql §4
        // and the admin review screens. The database is only queried when the switch is on.
        if ($cfg('returns_enabled')) {
            try {
                $tables = Schema::hasTable('order_return_requests') && Schema::hasTable('order_return_request_events');
            } catch (Throwable) {
                $tables = false;
            }
            $add($tables ? 'WARN' : 'FAIL', 'config_data returns_enabled', $tables
                ? 'ON: confirm the owner approved the returns policy and the admin app can review requests'
                : 'ON but the return-request tables are missing (sql/proposed_changes.sql §4): the form stays hidden');
        } else {
            $add('OK', 'config_data returns_enabled', 'off (default; returns policy, tables and admin review still pending)');
        }
        $window = $cfg('returns_window_days');
        $add($window === null || $window > 0 ? 'OK' : 'FAIL', 'config_data returns_window_days', $window === null ? 'not set (no limit; owner decision pending)' : ($window > 0 ? "{$window} days after delivery" : 'must be a positive number of days, or unset'));
    }

    // Stripe card payments (docs/stripe-deployment.md). Verdicts only: key values are never printed.
    if (config('services.stripe.enabled')) {
        $problem = Stripe::problem();
        $live = Stripe::mode() === 'live';
        $add($problem ? 'FAIL' : ($live ? 'OK' : (app()->isProduction() ? 'WARN' : 'OK')), 'STRIPE_*', $problem
            ? $problem.': the card option is hidden until fixed'
            : ($live ? 'live mode, keys and webhook secret set' : 'TEST mode (Sandbox): no real money is collected'));
        $add(str_starts_with($url, 'https://') ? 'OK' : 'WARN', 'Stripe webhook URL', rtrim($url, '/').'/webhooks/stripe (register it in the Dashboard; events: checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired, payment_intent.payment_failed)');
    } else {
        $add('OK', 'STRIPE_ENABLED', 'false: cash on delivery only');
    }

    $this->table(['', 'Setting', 'Result'], $rows);
    $fails = count(array_filter($rows, fn ($r) => $r[0] === 'FAIL'));
    $fails ? $this->error("{$fails} blocking problem(s).") : $this->info('No blocking problems.');

    return $fails ? 1 : 0;
})->purpose('Check production configuration (read-only; prints no secrets)');
