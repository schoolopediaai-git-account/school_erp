<?php

namespace App\Providers;

use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\ServiceProvider;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One school context per request: "current session" must never be
        // resolved twice and differently in the same request (ADR-012).
        $this->app->singleton(SchoolContext::class);

        // One catalogue per request too (ADR-017): every screen that renders a
        // religion or a category asks it, and it must not re-read the table for
        // each of the 50 rows on a list.
        $this->app->singleton(LookupCatalogue::class);

        // GD is present on this machine and handles WebP. Swap to Imagick here
        // if the server ever has it - nothing else needs to know.
        $this->app->singleton(ImageManager::class, fn () => new ImageManager(new Driver));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
