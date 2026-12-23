<?php

use App\Livewire\Settings\ServerCheck;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Diagnostics\OpcacheProbe;
use Livewire\Livewire;

/*
| Settings -> Server check: super admin's alone, read-only, and it renders
| whatever the host has switched off - OPcache missing, its status function
| disabled or throwing.
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->super = User::factory()->create(['role_id' => $role('super_admin', 'system')->id]);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
});

/** A probe that answers as the given host would. */
function fakeOpcache(bool $loaded, ?string $enable, Closure $status): OpcacheProbe
{
    return new class($loaded, $enable, $status) extends OpcacheProbe
    {
        public function __construct(private bool $isLoaded, private ?string $enable, private Closure $statusFn) {}

        public function loaded(): bool
        {
            return $this->isLoaded;
        }

        public function ini(string $key): ?string
        {
            return str_starts_with($key, 'opcache.enable') ? $this->enable : null;
        }

        public function status(): array
        {
            return ($this->statusFn)();
        }
    };
}

it('opens for super admin with every group, and is 403 for the principal and the admin', function () {
    $this->actingAs($this->super)->get(route('settings.server-check'))->assertOk()
        ->assertSee('Server check')
        ->assertSee('This request')
        ->assertSee('OPcache')
        ->assertSee('Laravel caches')
        ->assertSee('Config cached')
        ->assertSee('Routes cached')
        ->assertSee('APP_DEBUG')
        ->assertSee('Round trip (SELECT 1)')
        ->assertSee('Memory limit')
        ->assertDontSee((string) config('database.connections.mysql.password') ?: 'NO-PASSWORD-SET')
        ->assertDontSee((string) config('app.key'));

    $this->actingAs($this->principal)->get(route('settings.server-check'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('settings.server-check'))->assertForbidden();
});

it('is never offered on Permissions', function () {
    expect(Abilities::SUPER_ADMIN_ONLY)->toContain(ServerCheck::ABILITY)
        ->and(collect(Abilities::catalogue())->flatten(1)->pluck('ability'))->not->toContain(ServerCheck::ABILITY);
});

it('says OPcache is off when the extension is not there', function () {
    app()->instance(OpcacheProbe::class, fakeOpcache(false, null, fn () => ['status' => null, 'reason' => 'none']));

    Livewire::actingAs($this->super)->test(ServerCheck::class)
        ->assertOk()
        ->assertSee('OPcache is off - this is most likely why pages are slow.')
        ->assertSee('Not installed');
});

it('survives opcache_get_status being disabled or throwing', function () {
    app()->instance(OpcacheProbe::class, fakeOpcache(true, '1', fn () => ['status' => null, 'reason' => 'opcache_get_status() gave no answer (often opcache.restrict_api on shared hosting).']));

    Livewire::actingAs($this->super)->test(ServerCheck::class)
        ->assertOk()
        ->assertDontSee('OPcache is off')
        ->assertSee('OPcache details')
        ->assertSee('opcache.restrict_api');

    // The real probe on this machine never throws, whatever the host allows.
    $read = (new OpcacheProbe)->status();
    expect($read)->toHaveKeys(['status', 'reason'])
        ->and($read['status'] === null ? is_string($read['reason']) : is_array($read['status']))->toBeTrue();
});

it('reads a full OPcache status and warns when it is full', function () {
    app()->instance(OpcacheProbe::class, fakeOpcache(true, '1', fn () => ['status' => [
        'opcache_enabled' => true,
        'cache_full' => true,
        'memory_usage' => ['used_memory' => 127 * 1024 * 1024, 'free_memory' => 1024 * 1024, 'wasted_memory' => 0],
        'opcache_statistics' => ['num_cached_scripts' => 9990, 'max_cached_keys' => 10000, 'hits' => 50000, 'misses' => 9000, 'opcache_hit_rate' => 84.7],
    ], 'reason' => null]));

    Livewire::actingAs($this->super)->test(ServerCheck::class)
        ->assertOk()
        ->assertSee('9,990 of 10,000')
        ->assertSee('84.7%')
        ->assertSee('Full: new scripts are not cached.', false)
        ->call('recheck')
        ->assertOk()
        ->assertSee('This request');
});

it('refuses Check again for anybody but super admin', function () {
    Livewire::actingAs($this->principal)->test(ServerCheck::class)->assertForbidden();
});
