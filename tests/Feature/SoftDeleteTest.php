<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Holiday;
use App\Models\Lookup;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\AttendanceService;
use App\Services\LookupService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
| Nothing a page removes leaves the database: Remove is a soft delete, and a
| removed row stops holding its code, name or date against a new one.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    $this->user = User::factory()->create();
});

it('keeps a removed class in the database, and lets its code be used again', function () {
    $structure = app(AcademicStructureService::class);
    $old = $structure->saveClass(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $structure->deleteClass($old);

    expect(SchoolClass::query()->find($old->id))->toBeNull()
        ->and(DB::table('school_classes')->where('id', $old->id)->value('deleted_at'))->not->toBeNull()
        // Its code is untouched - the row is simply out of the unique key.
        ->and(DB::table('school_classes')->where('id', $old->id)->value('code'))->toBe('VI');

    $new = $structure->saveClass(['code' => 'VI', 'name' => 'Class VI (new)', 'sequence' => 60]);

    expect($new->id)->not->toBe($old->id)
        ->and(SchoolClass::count())->toBe(1)
        ->and(SchoolClass::withTrashed()->count())->toBe(2);

    // Bringing the old one back while "VI" is taken is refused in words.
    expect(fn () => SchoolClass::withTrashed()->find($old->id)->restoreOrRefuse())->toThrow(DomainRefusal::class);
});

it('keeps a removed section and list value, freeing their names', function () {
    $structure = app(AcademicStructureService::class);
    $section = $structure->saveSection(['name' => 'D']);
    $structure->deleteSection($section);
    $structure->saveSection(['name' => 'D']);

    $house = app(LookupService::class)->addSchoolValue('house', 'Tagore');
    $house->delete();
    app(LookupService::class)->addSchoolValue('house', 'Tagore');

    expect(Section::withTrashed()->where('name', 'D')->count())->toBe(2)
        ->and(Lookup::withTrashed()->where(['type' => 'house', 'code' => 'TAGORE'])->count())->toBe(2);

    app(LookupCatalogue::class)->forget();
    expect(app(LookupCatalogue::class)->options('house'))->toHaveCount(1);
});

it('keeps a removed holiday, and the day can be a holiday again', function () {
    $attendance = app(AttendanceService::class);
    // A weekday inside the session.
    $day = CarbonImmutable::parse('2026-07-15');

    $attendance->declareHoliday($day, null, 'Local festival');
    $attendance->removeHoliday($day);
    $attendance->declareHoliday($day, null, 'Local festival');

    expect(Holiday::count())->toBe(1)
        ->and(Holiday::withTrashed()->count())->toBe(2);
});

it('keeps a removed document and its file', function () {
    Storage::fake('local');

    $student = Student::factory()->create(['school_id' => $this->school->id]);
    $document = app(StudentService::class)->attachDocument($student, 'BIRTH_CERTIFICATE', UploadedFile::fake()->image('bc.jpg', 600, 800), $this->user->id);

    app(StudentService::class)->removeDocument($document);

    expect(StudentDocument::query()->find($document->id))->toBeNull()
        ->and(StudentDocument::withTrashed()->find($document->id))->not->toBeNull();

    Storage::disk('local')->assertExists($document->path);
});
