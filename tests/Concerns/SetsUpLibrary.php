<?php

namespace Tests\Concerns;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibrarySetupService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;

/**
 * A school ready for library tests. In a Pest file:
 *
 *     uses(Tests\Concerns\SetsUpLibrary::class);
 *     beforeEach(fn () => $this->setUpLibrary());
 *
 * Then $this->school, $this->session, $this->admin (super admin, signed in),
 * classes $this->classes['V'], ['VI'], ['VII'] and section $this->sectionA.
 *
 *   $this->libraryStudent('VI', 'Riya')            a student enrolled in VI-A
 *   $this->libraryStaff('Asha')                    an active member of staff
 *   $this->libraryUser('librarian', $staff)        a login, linked to the staff record
 *   $this->makeLibrary('Primary', 'P', ['V'], [$staff], ['loan_days' => 7])
 *   $this->bookWithCopies($library, 'Panchatantra', 2)   a book and its copies
 */
trait SetsUpLibrary
{
    protected School $school;

    protected AcademicSession $session;

    protected User $admin;

    /** @var array<string, SchoolClass> */
    protected array $classes = [];

    protected Section $sectionA;

    protected function setUpLibrary(): void
    {
        $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

        $this->session = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);

        foreach (['V' => 50, 'VI' => 60, 'VII' => 70] as $code => $sequence) {
            $this->classes[$code] = SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Class '.$code, 'sequence' => $sequence]);
        }

        $this->sectionA = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(RoleAbilities::class)->forget();
        app(LibraryScope::class)->forget();

        $this->admin = $this->libraryUser('super_admin');
        $this->actingAs($this->admin);
    }

    protected function libraryStudent(string $class, string $firstName, array $attributes = []): Student
    {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $firstName, ...$attributes]);

        Enrollment::create([
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'student_id' => $student->id,
            'school_class_id' => $this->classes[$class]->id,
            'section_id' => $this->sectionA->id,
            'status' => 'ACTIVE',
        ]);

        return $student;
    }

    protected function libraryStaff(string $firstName, array $attributes = []): Staff
    {
        return Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => $firstName, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', ...$attributes]);
    }

    /** A login with this role, linked to the staff record when given. */
    protected function libraryUser(string $roleCode, ?Staff $staff = null): User
    {
        $user = User::factory()->create(['role_id' => Role::query()->where('code', $roleCode)->value('id')]);

        $staff?->update(['user_id' => $user->id]);

        return $user;
    }

    /**
     * @param  list<string>  $classCodes
     * @param  list<Staff>  $librarians
     * @param  array<string, mixed>  $rules
     */
    protected function makeLibrary(string $name, string $code, array $classCodes = [], array $librarians = [], array $rules = []): Library
    {
        return app(LibrarySetupService::class)->save(
            null,
            ['name' => $name, 'code' => $code, ...Library::RULE_DEFAULTS, 'is_active' => true, ...$rules],
            array_map(fn (string $c) => $this->classes[$c]->id, $classCodes),
            array_map(fn (Staff $s) => $s->id, $librarians),
        );
    }

    /** @return Collection<int, LibraryCopy> */
    protected function bookWithCopies(Library $library, string $title, int $copies = 1, array $attributes = []): Collection
    {
        $books = app(LibraryBookService::class);
        $book = $books->save(null, ['library_id' => $library->id, 'title' => $title, ...$attributes]);

        return $books->addCopies($book, $copies);
    }

    protected function libraryBook(Library $library, string $title): LibraryBook
    {
        return app(LibraryBookService::class)->save(null, ['library_id' => $library->id, 'title' => $title]);
    }
}
