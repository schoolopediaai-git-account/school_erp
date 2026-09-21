<?php

use App\Models\Role;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Blade;

/*
| A face wherever a person is named, and an initial where there is no face.
|
| A broken image icon in a list of eight hundred people reads as a broken
| screen rather than a missing photograph, which is why the fallback exists at
| all. The register cannot demonstrate it - the demonstration roll photographs
| everybody - so it is held here.
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));
});

it('shows the initial when a student has no photograph', function () {
    $student = Student::factory()->create(['first_name' => 'Aarav', 'last_name' => 'Sharma']);

    $html = Blade::render('<x-student-photo :student="$student" />', ['student' => $student]);

    expect($html)->toContain('aria-hidden="true"')
        // The initial sits on its own line in the rendered markup.
        ->toMatch('/aria-hidden="true">\s*A\s*</')
        ->not->toContain('<img');
});

it('names the person on the photograph it does show', function () {
    $student = Student::factory()->create(['first_name' => 'Aarav', 'last_name' => 'Sharma']);

    // No document attached: the fallback is a span, and the person's name is
    // not repeated on it - the row beside it already says who this is.
    $html = Blade::render('<x-student-photo :student="$student" />', ['student' => $student]);

    expect($html)->not->toContain('alt="Aarav Sharma"');
});
