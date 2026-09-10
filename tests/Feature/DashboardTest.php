<?php

use App\Livewire\Dashboard;
use App\Models\User;
use Livewire\Livewire;

it('renders the dashboard for a signed-in user', function () {
    $this->actingAs(User::factory()->create(['name' => 'School Admin']))
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('Dashboard')
        ->assertSee('School Admin');
});

it('defaults the range filter to today', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->assertSet('range', 'today');
});

it('changes the range filter', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->call('setRange', 'week')
        ->assertSet('range', 'week');
});

it('ignores a range value it does not know', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(Dashboard::class)
        ->call('setRange', 'century')
        ->assertSet('range', 'today');
});

it('falls back to today when the URL carries a bad range', function () {
    Livewire::actingAs(User::factory()->create())
        ->withUrlParams(['range' => 'century'])
        ->test(Dashboard::class)
        ->assertSet('range', 'today');
});

it('labels the placeholder figures as a design preview', function () {
    // Honest state: nothing on this screen may look like real school data.
    $this->actingAs(User::factory()->create())
        ->get('/dashboard')
        ->assertSee('Design preview');
});
