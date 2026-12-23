<?php

namespace App\Providers;

use App\Livewire\Concerns\CompactsHtml;
use App\Models\Student;
use App\Models\User;
use App\Notifications\Channels\AudienceDatabaseChannel;
use App\Services\Chat\ChatPeople;
use App\Services\Chatbot\Conversation;
use App\Support\Access\Abilities;
use App\Support\Access\ElibraryScope;
use App\Support\Access\LibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Access\ViewAs;
use App\Support\Activity\ActivityContext;
use App\Support\Admissions\Reading\AdmissionFormReader;
use App\Support\Admissions\Reading\ClaudeAdmissionFormReader;
use App\Support\Chat\ChatScope;
use App\Support\Content\UiTextStore;
use App\Support\Content\UiTranslator;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use App\Support\Deploy\FreshViewsAfterUpdate;
use App\Support\Html\Indentation;
use App\Support\License\FirstAdminInstaller;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\PrintablePdf;
use App\Support\Printing\PrintFonts;
use App\Support\Queue\SelfTick;
use App\Support\SmartClass\MainNames;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Insidedigit\ErpLicence\Contracts\CreatesFirstAdmin;
use Insidedigit\ErpLicence\License;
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
        // Firebase (push notifications) only when its package is installed.
        // It is kept out of package discovery (composer.json dont-discover):
        // a server whose vendor/ predates it crashed on every request while
        // the cached package list still named its provider (2026-10-15).
        if (class_exists(\Kreait\Laravel\Firebase\ServiceProvider::class)) {
            $this->app->register(\Kreait\Laravel\Firebase\ServiceProvider::class);
        }

        // Every Pdf::loadView() gets the wrapper that can open a report as a
        // printable page first (PrintablePdf::printView).
        // Every PDF in the ERP's two fonts, Noto Sans and Poppins (PrintFonts).
        $this->app->bind('dompdf.wrapper', fn ($app) => new PrintablePdf(
            PrintFonts::register($app['dompdf']), $app['config'], $app['files'], $app['view'],
        ));

        // One school context per request: "current session" must never be
        // resolved twice and differently in the same request (ADR-012).
        $this->app->singleton(SchoolContext::class);

        // The accounts company the books are read and written for (accounts
        // multi-company contract §3): one per request, like the school.
        $this->app->singleton(AccountsContext::class);

        // One catalogue per request too (ADR-017): every screen that renders a
        // religion or a category asks it, and it must not re-read the table for
        // each of the 50 rows on a list.
        $this->app->singleton(LookupCatalogue::class);

        // Once per request as well: the sidebar asks what a role may do for
        // every one of its entries, and the answer is a database read.
        $this->app->singleton(RoleAbilities::class);

        // Online admission reads scanned paper forms with Claude. The tests
        // bind FakeAdmissionFormReader over this and never reach the API.
        $this->app->bind(AdmissionFormReader::class, ClaudeAdmissionFormReader::class);

        // A brand-new install: the licence file names the school's first
        // administrator, and this makes the account (Support\License).
        $this->app->bind(CreatesFirstAdmin::class, FirstAdminInstaller::class);

        // The same for "which classes does this teacher teach": every row of
        // a list and every dropdown asks it. Class and subject teacher rows
        // forget it when they change (TeachingScope::forget).
        $this->app->singleton(TeachingScope::class);
        $this->app->singleton(ParentScope::class);
        // Staff or Parent on the phone app (X-View), for one request only:
        // scoped, so a worker that serves many requests starts each afresh.
        $this->app->scoped(ViewAs::class);
        // Every bell row carries `for` (parent or staff), as its push does.
        $this->app->bind(DatabaseChannel::class, AudienceDatabaseChannel::class);
        // The chatbot's memory of this chat: the student an answer is about
        // is noted while answering and kept after it, in one request.
        $this->app->singleton(Conversation::class);
        // Which libraries a login works in, remembered once per request;
        // Library setup forgets it when librarians change (LibrarySetupService).
        $this->app->singleton(LibraryScope::class);
        // Staff chat: who is in which chat, and the names and photos on a
        // chat screen - each read once per request (staff-chat-plan.md 4.2, 11).
        $this->app->singleton(ChatScope::class);
        $this->app->singleton(ChatPeople::class);
        // Smart class: who may read and manage which E-library PDFs, and the
        // main database's class and people names - each read once per request
        // (smart-class-elibrary-plan.md 5, 8).
        $this->app->singleton(ElibraryScope::class);
        $this->app->singleton(MainNames::class);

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
        // After an update is uploaded, the old compiled screens go once, so
        // the new ones show without anybody running view:clear on the host.
        if (! $this->app->runningInConsole()) {
            FreshViewsAfterUpdate::check(
                base_path('VERSION'),
                (string) config('view.compiled'),
                storage_path('framework/views-version'),
            );
        }

        // The ERP's own cron (owner, 2026-11-25): work put on the queue - any
        // import, any report - starts on its own once the request is over.
        Event::listen(JobQueued::class, fn (JobQueued $event) => app(SelfTick::class)->whenQueued($event));

        // The licence's student limit counts the roll as the ERP does:
        // students not removed, status ACTIVE (insidedigit/erp-licence).
        License::countStudentsUsing(fn () => Student::query()->where('status', 'ACTIVE')->count());

        // Staff chat's tables live on the `chat` connection (staff-chat-plan.md
        // 4.1). Their migrations sit in their own folder and each names that
        // connection, so a plain `php artisan migrate` - a deploy, the test
        // suite, a new school's package - makes them with everything else.
        $this->loadMigrationsFrom(database_path('migrations/chat'));
        // Smart class's tables the same way, on the `smartclass` connection
        // (smart-class-elibrary-plan.md 5).
        $this->loadMigrationsFrom(database_path('migrations/smartclass'));
        // Gallery's tables the same way, on the `gallery` connection
        // (gallery-plan.md 2).
        $this->loadMigrationsFrom(database_path('migrations/gallery'));

        $this->gates();
        $this->rateLimits();
        $this->compactGrids();
        $this->screenTextOnRoundTrips();
        $this->scanContentAfterMigrating();
    }

    /**
     * Settings -> Content edits the words the application says, listed page
     * by page in resources/content/pages.json (content:scan). Scanning after
     * every migrate keeps that list whole: a deploy migrates, and a screen added since shows up
     * there without anybody remembering a second command. A scan never
     * touches what the school reworded. Not in the test suite, which
     * migrates for every run and needs none of it.
     */
    private function scanContentAfterMigrating(): void
    {
        Event::listen(MigrationsEnded::class, function (MigrationsEnded $event) {
            if ($event->method !== 'up' || $this->app->runningUnitTests()) {
                return;
            }

            Artisan::call('content:scan');
        });
    }

    /**
     * The pencil on a Livewire round trip (a filter change, a page of a
     * list): the strings the new HTML says go back with it, so the page
     * editor can mark them too. Only while the pencil is on.
     */
    private function screenTextOnRoundTrips(): void
    {
        on('dehydrate', function ($component, $context) {
            $store = $this->app->make(UiTextStore::class);

            if ($store->isCollecting() && \Livewire\Livewire::isLivewireRequest()) {
                $context->addEffect('uiTexts', $store->onThisPage());
            }
        });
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

        // One-click sign-in from the Owner Portal: per address only, whoever
        // is signed in on the browser (a token is single-use anyway).
        RateLimiter::for('owner-sso', fn (Request $request) => Limit::perMinute(20)->by('owner-sso:'.$request->ip()));
    }
}
