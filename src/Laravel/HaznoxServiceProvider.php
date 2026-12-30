<?php

declare(strict_types=1);

namespace Haznox\Seo\Laravel;

use Haznox\Seo\Handler;
use Haznox\Seo\PdoStore;
use Haznox\Seo\StoreInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the HCP routes outside the `web` group (no CSRF, no session):
 * Haznox requests are authenticated by their HMAC signature instead.
 *
 * .env: HAZNOX_SITE_URL, HAZNOX_SITE_ID, HAZNOX_SITE_SECRET.
 * Create the tables once with app(StoreInterface::class)->migrate()
 * (e.g. from a migration's up()).
 */
final class HaznoxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StoreInterface::class, static fn (): PdoStore => new PdoStore(DB::connection()->getPdo()));
        $this->app->singleton(Handler::class, static fn ($app): Handler => new Handler($app->make(StoreInterface::class), [
            'stack' => 'php',
            'revalidate' => static function (array $paths): void {
                // Hook your page cache here (e.g. Cache::tags('pages')->flush()).
            },
        ]));
    }

    public function boot(): void
    {
        $base = trim((string) (getenv('HAZNOX_BASE_PATH') ?: 'api/haznox/v1'), '/');
        Route::get('.well-known/haznox-connect.json', HaznoxController::class);
        Route::any($base . '/{path}', HaznoxController::class)->where('path', '.*');
    }
}
