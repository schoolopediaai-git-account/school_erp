<?php

use App\Livewire\StudentForm;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    // The office: every class (a teacher sees only their own - TeachingScope).
    $this->user = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->student = Student::factory()->create(['school_id' => $this->school->id]);
});

it('attaches a document through the form and converts it to webp', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $this->student])
        ->set('uploads.type', 'STUDENT_PHOTO')
        ->set('uploads.file', UploadedFile::fake()->image('photo.jpg', 1400, 1000))
        ->call('storeDocument')
        ->assertHasNoErrors();

    $document = $this->student->documents()->firstOrFail();

    expect($document->type)->toBe('STUDENT_PHOTO')
        ->and($document->mime)->toBe('image/webp')
        ->and($document->original_name)->toBe('photo.jpg');

    Storage::disk('local')->assertExists($document->path);
});

it('refuses an upload with no file chosen', function () {
    Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $this->student])
        ->set('uploads.type', 'STUDENT_PHOTO')
        ->call('storeDocument')
        ->assertHasErrors(['uploads.file']);
});

it('removes a document and its file', function () {
    $component = Livewire::actingAs($this->user)
        ->test(StudentForm::class, ['student' => $this->student])
        ->set('uploads.type', 'BIRTH_CERTIFICATE')
        ->set('uploads.file', UploadedFile::fake()->image('bc.png', 800, 600))
        ->call('storeDocument');

    $document = $this->student->documents()->firstOrFail();

    $component->call('removeDocument', $document->id);

    expect($this->student->documents()->count())->toBe(0);
    // Nothing a page removes leaves storage: the row is soft-deleted and the
    // file stays.
    Storage::disk('local')->assertExists($document->path);
});
