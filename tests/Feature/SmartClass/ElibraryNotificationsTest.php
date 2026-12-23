<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Notifications\ElibraryPdfAdded;
use App\Services\LoginControlService;
use App\Services\SmartClass\ElibraryNotifier;
use App\Services\StudentService;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;

/*
| "New in E-library" notifications (docs/design/smart-class-elibrary-plan.md
| 3.3, 10A, Q13; E9.1-E9.8, E13.8).
|
| Since plan 3.3 nobody is kept to a class: a new PDF - class subject or
| general - tells everyone who can read it, by its "who can read it" ticks.
|
| ERP classes V and VI are here only to show they no longer matter: Mohan's
| family has Aarav and Anu in V, Sita's family has Kiran in VI. Staff: Asha
| and Ravi (teachers), the principal, the librarian. A student login.
| E-library: its own class "Class V" with Mathematics -> Ch 3 Fractions ->
| Adding fractions; Novel is general.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $class = fn (string $code, int $seq) => SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Std '.$code, 'sequence' => $seq]);
    $this->five = $class('V', 50);
    $this->six = $class('VI', 60);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->user = fn (string $code, string $scope = 'staff') => User::factory()->create(['role_id' => $role($code, $scope)->id]);
    $staffOf = fn (User $user) => Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $user->id, 'status' => 'ACTIVE']);

    $this->asha = ($this->user)('teacher');
    $staffOf($this->asha);
    $this->ravi = ($this->user)('teacher');
    $staffOf($this->ravi);
    $this->principal = ($this->user)('principal');
    $staffOf($this->principal);
    $this->librarian = ($this->user)('librarian');
    $staffOf($this->librarian);
    $this->student = ($this->user)('student', 'student');

    $family = function (string $parent, string $mobile, array $children) {
        $family = app(StudentService::class)->newFamily($this->school->id);

        foreach ($children as [$name, $class]) {
            $child = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'family_id' => $family->id]);
            Enrollment::create([
                'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $child->id,
                'school_class_id' => $class->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
            ]);
        }

        $user = ($this->user)('parent', 'parent');
        Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => $parent, 'mobile' => $mobile, 'user_id' => $user->id]);

        return $user;
    };
    $this->mohan = $family('Mohan', '9830000001', [['Aarav', $this->five], ['Anu', $this->five]]);
    $this->sita = $family('Sita', '9830000002', [['Kiran', $this->six]]);

    $this->classV = ElibraryClass::factory()->create(['name' => 'Class V']);
    $mathsSc = Subject::factory()->inClass($this->classV)->create(['name' => 'Mathematics']);
    $this->fiveChapter = Chapter::factory()->create(['subject_id' => $mathsSc->id, 'number' => '3', 'name' => 'Fractions']);
    $this->fiveTopic = Topic::factory()->create(['chapter_id' => $this->fiveChapter->id, 'name' => 'Adding fractions']);
    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);

    $this->classPdf = fn (array $attributes = []) => Document::factory()->onTopic($this->fiveTopic)
        ->create(['uploaded_by' => $this->principal->id, 'title' => 'Worksheet 1', ...$attributes]);
    $this->generalPdf = fn (array $attributes = []) => Document::factory()
        ->create(['subject_id' => $this->novel->id, 'uploaded_by' => $this->librarian->id, 'title' => 'Malgudi Days', ...$attributes]);

    // Everyone but the principal (who uploads the class PDFs) reads a class PDF.
    $this->classReaders = fn () => [
        $this->asha->id, $this->ravi->id, $this->librarian->id, $this->student->id, $this->mohan->id, $this->sita->id,
    ];

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    Notification::fake();
    $this->notifier = app(ElibraryNotifier::class);
});

/** The logins that got an ElibraryPdfAdded, each with how many. */
function elibraryTold(): array
{
    $told = [];

    foreach (User::all() as $user) {
        $count = Notification::sent($user, ElibraryPdfAdded::class)->count();

        if ($count > 0) {
            $told[$user->id] = $count;
        }
    }

    return $told;
}

/** Exactly these logins told, each once. */
function elibraryToldOnce(array $ids): void
{
    $told = elibraryTold();

    expect(array_keys($told))->toEqualCanonicalizing($ids)
        ->and(array_values(array_unique(array_values($told))))->toBe($told === [] ? [] : [1]);
}

it('tells everyone who can read a class PDF - any class, staff, parents, students - but not the uploader', function () {
    $pdf = ($this->classPdf)();

    $this->notifier->added(collect([$pdf]));

    // Sita's child is in VI and Ravi teaches nothing in V: told all the same.
    // Mohan has two children and is told once.
    elibraryToldOnce(($this->classReaders)());

    // Whoever is told can open it.
    $scope = app(ElibraryScope::class);
    foreach (array_keys(elibraryTold()) as $id) {
        expect($scope->canRead(User::findOrFail($id), $pdf))->toBeTrue();
    }

    expect($pdf->fresh()->notified_at)->not->toBeNull();
});

it('words one PDF with the E-library class name and carries the ids for the bell and the app - no child_id', function () {
    $pdf = ($this->classPdf)();

    $this->notifier->added(collect([$pdf]));

    Notification::assertSentTo($this->mohan, ElibraryPdfAdded::class, function (ElibraryPdfAdded $n) use ($pdf) {
        $data = $n->toDatabase($this->mohan);
        $push = $n->toFcm($this->mohan);

        return $data['kind'] === 'elibrary.added'
            && $data['title'] === 'New in E-library'
            && $data['body'] === 'Mathematics · Class V · Ch 3 Fractions · Adding fractions: Worksheet 1 (PDF)'
            && $data['shelf'] === 'class'
            && $data['subject_id'] === $pdf->subject_id
            && $data['class_id'] === $this->classV->id
            && $data['chapter_id'] === $this->fiveChapter->id
            && $data['topic_id'] === $this->fiveTopic->id
            && $data['count'] === 1
            && ! array_key_exists('child_id', $data)
            && str_starts_with($data['url'], '/smart-class/elibrary?')
            && str_contains($data['url'], 'tab=class')
            && str_contains($data['url'], 'class='.$this->classV->id)
            && str_contains($data['url'], 'subject='.$pdf->subject_id)
            && str_contains($data['url'], 'chapter='.$this->fiveChapter->id)
            && str_contains($data['url'], 'topic='.$this->fiveTopic->id)
            && $push['type'] === 'elibrary.added'
            && $push['route'] === '/smart-class/elibrary'
            && $push['title'] === 'New in E-library'
            && $push['extra']['kind'] === 'class'
            && $push['extra']['class_id'] === $this->classV->id
            && $push['extra']['topic_id'] === $this->fiveTopic->id
            && ! array_key_exists('child_id', $push['extra']);
    });
});

it('names the E-library class by its own name, never an ERP class', function () {
    $own = ElibraryClass::factory()->create(['name' => 'Junior Readers']);
    $subject = Subject::factory()->inClass($own)->create(['name' => 'English']);
    $chapter = Chapter::factory()->create(['subject_id' => $subject->id, 'number' => null, 'name' => 'Poems']);
    $pdf = Document::factory()->wholeChapter($chapter)->create(['uploaded_by' => $this->principal->id, 'title' => 'Rhymes']);

    $this->notifier->added(collect([$pdf]));

    Notification::assertSentTo($this->asha, ElibraryPdfAdded::class, fn (ElibraryPdfAdded $n) => $n->body() === 'English · Junior Readers · Poems: Rhymes (PDF)'
        && $n->ids()['class_id'] === $own->id && $n->ids()['topic_id'] === null);
});

it('sends one notification for five PDFs at one place, counted', function () {
    $pdfs = collect(range(1, 5))->map(fn (int $i) => ($this->classPdf)(['title' => 'Sheet '.$i]));

    $this->notifier->added($pdfs);

    elibraryToldOnce(($this->classReaders)());

    Notification::assertSentTo($this->asha, ElibraryPdfAdded::class, fn (ElibraryPdfAdded $n) => $n->count() === 5
        && $n->body() === '5 new PDFs in Mathematics · Class V · Ch 3 Fractions · Adding fractions');
});

it('tells everyone who can read a general PDF, the uploader aside', function () {
    $this->notifier->added(collect([($this->generalPdf)()]));

    elibraryToldOnce([
        $this->asha->id, $this->ravi->id, $this->principal->id, $this->student->id, $this->mohan->id, $this->sita->id,
    ]);

    Notification::assertSentTo($this->sita, ElibraryPdfAdded::class, function (ElibraryPdfAdded $n) {
        $data = $n->toDatabase($this->sita);

        return $data['shelf'] === 'general' && $data['class_id'] === null && $data['chapter_id'] === null
            && $data['body'] === 'Novel: Malgudi Days (PDF)'
            && str_contains($data['url'], 'tab=general')
            && ! str_contains($data['url'], 'class=')
            && ! array_key_exists('child_id', $data)
            && ! array_key_exists('class_id', $n->toFcm($this->sita)['extra']);
    });
});

it('names the chapter and topic of a general PDF when it sits on them', function () {
    $chapter = Chapter::factory()->create(['subject_id' => $this->novel->id, 'number' => '2', 'name' => 'Swami']);
    $topic = Topic::factory()->create(['chapter_id' => $chapter->id, 'name' => 'Monday morning']);
    $onTopic = Document::factory()->onTopic($topic)->create(['uploaded_by' => $this->librarian->id, 'title' => 'Notes']);
    $onChapter = Document::factory()->wholeChapter($chapter)->create(['uploaded_by' => $this->librarian->id, 'title' => 'Summary']);

    $this->notifier->added(collect([$onTopic, $onChapter]));

    // Two places: the topic and the chapter.
    expect(elibraryTold()[$this->sita->id])->toBe(2);
    Notification::assertSentTo($this->sita, ElibraryPdfAdded::class, fn (ElibraryPdfAdded $n) => $n->body() === 'Novel · Ch 2 Swami · Monday morning: Notes (PDF)'
        && $n->toDatabase($this->sita)['shelf'] === 'general' && $n->ids()['topic_id'] === $topic->id);
    Notification::assertSentTo($this->sita, ElibraryPdfAdded::class, fn (ElibraryPdfAdded $n) => $n->body() === 'Novel · Ch 2 Swami: Summary (PDF)');
});

it('follows the who-can-read ticks, and counts each group only its own PDFs', function () {
    // Not for parents: staff and the student only.
    $this->notifier->added(collect([($this->classPdf)(['for_parents' => false])]));
    elibraryToldOnce([$this->asha->id, $this->ravi->id, $this->librarian->id, $this->student->id]);

    // A batch where one of three is kept from parents: parents hear of two.
    $batch = collect([($this->classPdf)(), ($this->classPdf)(), ($this->classPdf)(['for_parents' => false])]);
    $this->notifier->added($batch);

    Notification::assertSentTo($this->mohan, ElibraryPdfAdded::class, fn (ElibraryPdfAdded $n) => $n->count() === 2);
    Notification::assertSentTo($this->asha, ElibraryPdfAdded::class, fn (ElibraryPdfAdded $n) => $n->count() === 3);
});

it('tells only staff about a staff-only PDF, and only students about a students-only one', function () {
    $this->notifier->added(collect([($this->classPdf)(['for_parents' => false, 'for_students' => false])]));
    elibraryToldOnce([$this->asha->id, $this->ravi->id, $this->librarian->id]);

    Notification::fake();
    $this->notifier->added(collect([($this->classPdf)(['for_parents' => false, 'for_staff' => false])]));
    elibraryToldOnce([$this->student->id]);
});

it('tells nobody when the E-library is off on the licence', function () {
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['smart_elibrary'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();

    $this->notifier->added(collect([($this->classPdf)(), ($this->generalPdf)()]));

    expect(elibraryTold())->toBe([]);
});

it('tells nobody whose reading tick is taken away', function () {
    $control = app(LoginControlService::class);
    $control->setAbility($this->asha, 'elibrary.view', false, $this->principal);
    $control->setAbility($this->mohan, 'elibrary.child', false, $this->principal);
    app(RoleAbilities::class)->forget();

    $this->notifier->added(collect([($this->classPdf)()]));

    expect(elibraryTold())->not->toHaveKey($this->asha->id)
        ->and(elibraryTold())->not->toHaveKey($this->mohan->id)
        ->and(elibraryTold())->toHaveKey($this->sita->id);
});

it('says nothing for a PDF saved as not active, then once when it is switched on', function () {
    $pdf = ($this->classPdf)(['is_active' => false]);

    $this->notifier->added(collect([$pdf]));
    expect(elibraryTold())->toBe([])
        ->and($pdf->fresh()->notified_at)->toBeNull();

    $pdf->update(['is_active' => true]);
    $this->notifier->added(collect([$pdf->fresh()]));
    $this->notifier->added(collect([$pdf->fresh()]));

    elibraryToldOnce(($this->classReaders)());
});

it('says nothing while its E-library class is switched off', function () {
    $this->classV->update(['is_active' => false]);
    $pdf = ($this->classPdf)();

    $this->notifier->added(collect([$pdf]));

    expect(elibraryTold())->toBe([])
        ->and($pdf->fresh()->notified_at)->toBeNull();
});

it('sends one notification per place when a batch spans two places', function () {
    $this->notifier->added(collect([($this->classPdf)(), ($this->classPdf)(), ($this->generalPdf)()]));

    $told = elibraryTold();

    // Readers of both: one for the class V topic, one for Novel. The
    // principal uploaded the class PDFs, the librarian the novel.
    expect($told[$this->mohan->id])->toBe(2)
        ->and($told[$this->asha->id])->toBe(2)
        ->and($told[$this->sita->id])->toBe(2)
        ->and($told[$this->principal->id])->toBe(1)
        ->and($told[$this->librarian->id])->toBe(1);
});

it('never tells a blocked login', function () {
    $this->mohan->forceFill(['blocked_at' => now()])->save();

    $this->notifier->added(collect([($this->classPdf)()]));

    expect(elibraryTold())->not->toHaveKey($this->mohan->id)
        ->and(elibraryTold())->toHaveKey($this->sita->id);
});

it('rings the real bell: a stored database notification with the read screen address', function () {
    Notification::swap(new ChannelManager(app()));

    $this->notifier->added(collect([($this->classPdf)(), ($this->classPdf)()]));

    $stored = $this->mohan->notifications()->get();

    expect($stored)->toHaveCount(1)
        ->and($stored->first()->data['kind'])->toBe('elibrary.added')
        ->and($stored->first()->data['body'])->toBe('2 new PDFs in Mathematics · Class V · Ch 3 Fractions · Adding fractions')
        ->and($stored->first()->data['url'])->toStartWith('/smart-class/elibrary?')
        ->and($stored->first()->data)->not->toHaveKey('child_id')
        ->and($this->sita->notifications()->count())->toBe(1)
        ->and($this->principal->notifications()->count())->toBe(0);
});
