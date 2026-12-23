<?php

use App\Livewire\Settings\SchoolProfile;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The letterhead on everything printed: the school's uploaded print header,
| or a header made from its details.
*/

beforeEach(function () {
    $this->school = School::create([
        'name' => 'Sunrise Academy', 'board_code' => 'CBSE', 'address' => '12 Mall Road',
        'city' => 'Shimla', 'pin' => '171001', 'phone' => '0177-2650000', 'email' => 'office@sunrise.test',
        'affiliation_no' => '630123', 'udise_code' => '02030100101',
    ]);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    Letterhead::forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

it('makes the header from the school’s details when no image is uploaded', function () {
    $this->school->update(['state_code' => 'HP']);
    $head = Letterhead::for($this->school->fresh());

    expect($head['image'])->toBeNull()
        ->and($head['name'])->toBe('Sunrise Academy')
        ->and($head['lines'])->toBe([
            '12 Mall Road, Shimla, Himachal Pradesh, 171001',
            'Phone 0177-2650000 · office@sunrise.test',
        ]);
    // Board, affiliation, school code and UDISE are entered but never printed (owner, 2026-11-10).

    $pdf = view('pdf.partials.letterhead', ['letterhead' => $head, 'aside' => 'Session 2026-27'])->render();
    expect($pdf)->toContain('Sunrise Academy')->not->toContain('Affiliation no.')->not->toContain('CBSE')->toContain('Session 2026-27');

    $html = Blade::render('<x-print-header title="Seat plan" />');
    expect($html)->toContain('data-print-only')->toContain('Sunrise Academy')->toContain('Seat plan');
});

it('uses the uploaded print header on paper, and falls back once it is removed', function () {
    Storage::fake('local');

    $screen = Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->assertSee('Printed now — made from the details')
        ->assertSee('See a sample')
        ->set('printHeader', UploadedFile::fake()->image('letterhead.png', 2000, 300))
        ->call('save')
        ->assertHasNoErrors();

    $school = $this->school->fresh();

    expect($school->hasPrintHeader())->toBeTrue()
        ->and($school->print_header_path)->toEndWith('.webp');
    Storage::disk('local')->assertExists($school->print_header_path);

    $head = Letterhead::for($school);
    expect($head['image'])->toStartWith('data:image/png;base64,');

    $pdf = view('pdf.partials.letterhead', ['letterhead' => $head])->render();
    expect($pdf)->toContain('data:image/png;base64,')->not->toContain('Affiliation no.');

    expect(Blade::render('<x-print-header />'))->toContain(route('files.print-header'));

    $this->actingAs($this->admin)->get(route('files.print-header'))->assertOk();

    $path = $school->print_header_path;
    $screen->call('removePrintHeader');

    expect($this->school->fresh()->hasPrintHeader())->toBeFalse()
        ->and(Letterhead::for($this->school->fresh())['image'])->toBeNull();
    Storage::disk('local')->assertMissing($path);
});

it('refuses a print header that is not an image', function () {
    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('printHeader', UploadedFile::fake()->create('header.pdf', 20, 'application/pdf'))
        ->call('save')
        ->assertHasErrors('printHeader');
});

it('keeps the print header from anyone signed out', function () {
    $this->get(route('files.print-header'))->assertRedirect();
});

it('ships a sample letterhead to show a school what to upload', function () {
    expect(file_exists(public_path('images/sample-letterhead.png')))->toBeTrue();
});
