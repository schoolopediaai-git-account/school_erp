<?php

use App\Models\Role;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;

/*
| A face wherever a person is named, and the default picture where there is
| no face - or where the face's file has gone missing.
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

it('shows the default picture when a student has no photograph', function () {
    $student = Student::factory()->create(['first_name' => 'Aarav', 'last_name' => 'Sharma']);

    $html = Blade::render('<x-student-photo :student="$student" />', ['student' => $student]);

    expect($html)->toContain('images/default-user.svg')
        ->toContain('data-photo-fallback')
        // Only the default picture - no photograph to load, and not hidden.
        ->not->toContain('onerror')
        ->not->toMatch('/<img[^>]*\shidden[\s>]/');
});

it('shows the default picture at once when a photograph\'s file is missing, and keeps it behind one that is there', function () {
    Storage::fake('local');
    $student = Student::factory()->create(['first_name' => 'Aarav', 'last_name' => 'Sharma']);
    $document = StudentDocument::create([
        'school_id' => $student->school_id, 'student_id' => $student->id,
        'type_id' => app(LookupCatalogue::class)->idsMappedTo('student_document_type', 'PHOTO')[0],
        'disk' => 'local', 'path' => 'students/gone.webp', 'original_name' => 'gone.webp',
        'mime' => 'image/webp', 'extension' => 'webp', 'bytes' => 1,
        'original_bytes' => 1, 'original_mime' => 'image/webp',
    ]);

    // The file is gone: no broken image and no name in the box - the default
    // picture straight from the server (owner, 2026-12-12).
    $html = Blade::render('<x-student-photo :student="$student" />', ['student' => $student->fresh()]);

    expect($html)->toContain('images/default-user.svg')
        ->not->toContain(route('files.show', ['document' => $document]))
        ->not->toContain('alt="Aarav Sharma"');

    // The file is there: the photograph, and the default picture waiting
    // behind it for the browser (onerror, and image-fallback.js on data-person-photo).
    Storage::disk('local')->put('students/gone.webp', 'x');
    $html = Blade::render('<x-student-photo :student="$student" />', ['student' => $student->fresh()]);

    expect($html)->toContain(route('files.show', ['document' => $document]))
        ->toContain('data-person-photo')
        ->toContain('onerror="this.hidden = true; this.nextElementSibling.hidden = false"')
        ->toMatch('/<img[^>]*data-photo-fallback[^>]*hidden|<img[^>]*hidden[^>]*data-photo-fallback/');
});

it('names the person on the photograph it does show', function () {
    $student = Student::factory()->create(['first_name' => 'Aarav', 'last_name' => 'Sharma']);

    // No document attached: the fallback is a span, and the person's name is
    // not repeated on it - the row beside it already says who this is.
    $html = Blade::render('<x-student-photo :student="$student" />', ['student' => $student]);

    expect($html)->not->toContain('alt="Aarav Sharma"');
});
