<?php

namespace App\Providers;

use App\Livewire\Concerns\CompactsHtml;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Activity\ActivityContext;
use App\Support\Content\UiTextStore;
use App\Support\Content\UiTranslator;
use App\Support\Context\SchoolContext;
use App\Support\Html\Indentation;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

use function Livewire\on;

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

        // Once per request as well: the sidebar asks what a role may do for
        // every one of its entries, and the answer is a database read.
        $this->app->singleton(RoleAbilities::class);

        // One per request too, and for a second reason besides the saving: a
        // command or a seeder names the screen it is standing in for
        // (ActivityContext::on), and a fresh instance per resolve would throw
        // that away - every row would say "console" whatever it was told.
        $this->app->singleton(ActivityContext::class);

        // GD is present on this machine and handles WebP. Swap to Imagick here
        // if the server ever has it - nothing else needs to know.
        $this->app->singleton(ImageManager::class, fn () => new ImageManager(new Driver));

        // The school's own wording, read once per request (M22-08).
        $this->app->singleton(UiTextStore::class);

        // Every user-facing string is written `__('Fee setup')`, so the
        // translator is where a school's rewording belongs - one seam instead
        // of an edit to four thousand Blade lines.
        $this->app->extend('translator', function (Translator $translator) {
            $ours = new UiTranslator($translator->getLoader(), $translator->getLocale());
            $ours->setFallback($translator->getFallback());

            return $ours;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->gates();
        $this->rateLimits();
        $this->compactGrids();
    }

    /**
     * Grid screens send their HTML without indentation (R-9): half of a
     * forty-row Marks entry response was spaces. Only components that ask for
     * it (CompactsHtml), after every render - the first page load and every
     * round trip after it.
     */
    private function compactGrids(): void
    {
        on('render', function ($component) {
            if (! $component instanceof CompactsHtml) {
                return null;
            }

            return function (string $html, callable $replaceHtml) {
                $replaceHtml(Indentation::strip($html));
            };
        });
    }

    /**
     * A Gate for every page and action the application knows (ADR-004).
     *
     * They read what the school decided on Settings -> Permissions, falling
     * back to the shipped defaults for a role nobody has edited - the same
     * answer the API mints its tokens from. Three things follow from one
     * definition:
     *
     *   - the `can:` middleware on each screen's route refuses the page, and
     *     Livewire re-applies it on every button press on that page;
     *   - the sidebar hides an entry whose Gate denies, so nobody is shown a
     *     door they cannot open;
     *   - a mobile token carries the same names.
     */
    private function gates(): void
    {
        foreach (Abilities::all() as $ability) {
            Gate::define($ability, fn (?User $user) => Abilities::allows($user, $ability));
        }
    }

    /**
     * What /api/v1 will take from one caller (PROJECT_PLAN.md 7.4).
     *
     * Two limits, because they guard different things. The general one is
     * per **token**, not per IP: a whole school behind one broadband line
     * shares an address, and limiting by IP would throttle the staff room
     * because one phone is busy. The login one is per email **and** address,
     * and is deliberately tight - it is the only endpoint that can be used to
     * guess a password, and six tries a minute is generous for a person and
     * useless for a script.
     */
    private function rateLimits(): void
    {
        RateLimiter::for('api', fn (Request $request) => $request->user()
            ? Limit::perMinute(120)->by('user:'.$request->user()->id)
            : Limit::perMinute(30)->by('ip:'.$request->ip()));

        RateLimiter::for('api-login', fn (Request $request) => [
            Limit::perMinute(6)->by('login:'.strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perDay(60)->by('login-ip:'.$request->ip()),
        ]);
    }
}
