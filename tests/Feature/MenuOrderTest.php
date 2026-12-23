<?php

use App\Livewire\Settings\MenuOrderPage;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Navigation\Menu;
use App\Support\Navigation\MenuOrder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Settings -> Menu order (owner, 2026-12-04): the pages inside each main
| menu group are dragged into the school's own order, never into another
| group. The principal by default (and super admin); a System tick any role
| or person can be given since 2026-12-11 (owner).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    DB::table('menu_orders')->delete();
    MenuOrder::flush();

    $this->user = fn (string $code) => User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff'])->id,
    ]);

    $this->keys = fn (string $group) => array_column(MenuOrder::apply(Menu::sections())[$group], 'key');
});

it('starts with the principal and follows the tick for anybody else', function () {
    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff']);
    $teacherRole->forceFill(['abilities_configured_at' => now()])->save();
    RoleAbility::create(['role_id' => $teacherRole->id, 'ability' => MenuOrder::ABILITY]);
    app(RoleAbilities::class)->forget();

    expect(Abilities::allows(($this->user)('admin'), MenuOrder::ABILITY))->toBeFalse()
        ->and(Abilities::allows(($this->user)('principal'), MenuOrder::ABILITY))->toBeTrue()
        ->and(Abilities::allows(User::factory()->create(['role_id' => $teacherRole->id]), MenuOrder::ABILITY))->toBeTrue()
        ->and(Abilities::allows(($this->user)('accountant'), MenuOrder::ABILITY))->toBeFalse()
        ->and(Abilities::isSystemTick(MenuOrder::ABILITY))->toBeTrue()
        ->and(collect(Abilities::catalogue(false))->flatten(1)->pluck('ability'))->toContain(MenuOrder::ABILITY);

    $this->actingAs(($this->user)('accountant'))->get(route('settings.menu-order'))->assertForbidden();
    $this->actingAs(User::factory()->create(['role_id' => $teacherRole->id]))->get(route('settings.menu-order'))->assertOk();
    $this->actingAs(($this->user)('principal'))->get(route('settings.menu-order'))->assertOk()->assertSee('Menu order');
});

it('saves a dragged order and the sidebar shows it', function () {
    $this->actingAs(($this->user)('principal'));
    $keys = ($this->keys)('Reports');
    $reversed = array_reverse($keys);

    Livewire::test(MenuOrderPage::class)->set('group', 'Reports')->call('arrange', $reversed)->assertHasNoErrors();

    MenuOrder::flush();
    expect(($this->keys)('Reports'))->toBe($reversed);

    $html = $this->get(route('dashboard'))->getContent();
    expect(strpos($html, 'href="'.route('reports.fees.dues').'"'))
        ->toBeLessThan(strpos($html, 'href="'.route('reports.fees.collection').'"'));
});

it('never moves a page into another group', function () {
    $this->actingAs(($this->user)('principal'));
    $reports = ($this->keys)('Reports');
    $mixed = [...array_slice($reports, 1), ($this->keys)('System')[0]];

    Livewire::test(MenuOrderPage::class)->set('group', 'Reports')->call('arrange', $mixed);

    expect(DB::table('menu_orders')->count())->toBe(0);
});

it('moves a page one place with the arrows, and a dropdown’s pages only among themselves', function () {
    $this->actingAs(($this->user)('principal'));
    $keys = ($this->keys)('Reports');

    Livewire::test(MenuOrderPage::class)->set('group', 'Reports')->call('move', $keys[1], -1);
    MenuOrder::flush();
    expect(array_slice(($this->keys)('Reports'), 0, 2))->toBe([$keys[1], $keys[0]]);

    $accounts = collect(MenuOrder::apply(Menu::sections())['Accounts'] ?? [])->firstWhere(fn ($item) => ! empty($item['children']));
    if ($accounts) {
        $kids = array_column($accounts['children'], 'key');
        Livewire::test(MenuOrderPage::class)->set('group', 'Accounts')->call('arrange', array_reverse($kids));
        MenuOrder::flush();
        $after = collect(MenuOrder::apply(Menu::sections())['Accounts'])->firstWhere('key', $accounts['key']);
        expect(array_column($after['children'], 'key'))->toBe(array_reverse($kids));
    }
});

it('puts a group back to the usual order', function () {
    $this->actingAs(($this->user)('principal'));
    $keys = ($this->keys)('Reports');

    Livewire::test(MenuOrderPage::class)->set('group', 'Reports')
        ->call('arrange', array_reverse($keys))
        ->call('askReset')->assertSet('resetting', true)
        ->call('confirmReset')->assertSet('resetting', false);

    MenuOrder::flush();
    expect(($this->keys)('Reports'))->toBe($keys)
        ->and(DB::table('menu_orders')->count())->toBe(0);
});
