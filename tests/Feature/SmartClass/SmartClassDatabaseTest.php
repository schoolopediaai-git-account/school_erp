<?php

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\SmartClass\MainNames;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Smart class's own database (docs/design/smart-class-elibrary-plan.md 3.3,
| 5, 6; E2.1-E2.11, E13.1): the `smartclass` connection, its sc_ tables made
| by a plain `migrate`, the models on it with their relations and scopes -
| the E-library's own classes, a class subject in one class, chapters on the
| subject only - the main-database name loader, and - in the tests - the one
| test database, rolled back like the main connection.
*/

const SC_TABLES = ['sc_classes', 'sc_subjects', 'sc_chapters', 'sc_topics', 'sc_documents', 'sc_document_opens'];

it('points the smartclass connection at the one test database in the tests', function () {
    expect(config('database.connections.smartclass.database'))->toBe(env('DB_TEST_DATABASE', 'school_erp_test'))
        ->and(DB::connection('smartclass')->getDatabaseName())->toBe(DB::connection()->getDatabaseName());
});

it('makes every sc_ table on the smartclass connection with a plain migrate, InnoDB and utf8mb4', function () {
    foreach (SC_TABLES as $table) {
        expect(Schema::connection('smartclass')->hasTable($table))->toBeTrue("{$table} is missing");
    }

    $status = collect(DB::connection('smartclass')->select(
        'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
        ['sc\_%'],
    ));

    expect($status->pluck('name')->sort()->values()->all())->toBe(collect(SC_TABLES)->sort()->values()->all());

    foreach ($status as $row) {
        expect($row->engine)->toBe('InnoDB')
            ->and($row->collation)->toStartWith('utf8mb4');
    }

    // Every smart class migration is recorded as run, so the next migrate skips it.
    $files = collect(glob(database_path('migrations/smartclass/*.php')))->map(fn (string $path) => basename($path, '.php'));

    expect($files)->toHaveCount(13)
        ->and(DB::table('migrations')->whereIn('migration', $files)->count())->toBe(13);

    // The ERP's classes are gone from the smart class tables (plan 3.3).
    expect(Schema::connection('smartclass')->hasColumn('sc_chapters', 'class_id'))->toBeFalse()
        ->and(Schema::connection('smartclass')->hasColumn('sc_subjects', 'sc_class_id'))->toBeTrue();
});

it('keeps every smart class model on the smartclass connection', function () {
    foreach ([ElibraryClass::class, Subject::class, Chapter::class, Topic::class, Document::class, DocumentOpen::class] as $model) {
        expect((new $model)->getConnectionName())->toBe('smartclass');
    }
});

it('has no foreign key that leaves the smart class tables', function () {
    $keys = DB::connection('smartclass')->select(
        'SELECT TABLE_NAME AS t, REFERENCED_TABLE_NAME AS r FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? AND REFERENCED_TABLE_NAME IS NOT NULL',
        ['sc\_%'],
    );

    expect($keys)->not->toBeEmpty();

    foreach ($keys as $key) {
        expect($key->r)->toStartWith('sc_');
    }
});

it('joins an E-library class to its subjects, chapters, topics and PDFs', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $nine = ElibraryClass::factory()->create(['name' => 'Class IX', 'sort_order' => 9]);
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    $nineMaths = Subject::factory()->inClass($nine)->create(['name' => 'Mathematics']);
    $fractions = Chapter::factory()->create(['subject_id' => $maths->id, 'number' => '3', 'name' => 'Fractions']);
    $polynomials = Chapter::factory()->create(['subject_id' => $nineMaths->id, 'name' => 'Polynomials', 'number' => null]);
    $adding = Topic::factory()->create(['chapter_id' => $fractions->id, 'name' => 'Adding fractions']);
    $onTopic = Document::factory()->onTopic($adding)->create();
    $whole = Document::factory()->wholeChapter($fractions)->create();

    expect($five->subjects->pluck('id')->all())->toBe([$maths->id])
        ->and($maths->elibraryClass?->is($five))->toBeTrue()
        ->and($maths->is_class_subject)->toBeTrue()
        ->and($maths->fresh()?->is_class_subject)->toBeTrue()
        ->and($maths->isGeneral())->toBeFalse()
        ->and($maths->chapters->pluck('id')->all())->toBe([$fractions->id])
        ->and($nineMaths->chapters->pluck('id')->all())->toBe([$polynomials->id])
        ->and($maths->documents->pluck('id')->all())->toEqualCanonicalizing([$onTopic->id, $whole->id])
        ->and($fractions->subject->is($maths))->toBeTrue()
        ->and($fractions->topics->pluck('id')->all())->toBe([$adding->id])
        ->and($fractions->documents->pluck('id')->all())->toEqualCanonicalizing([$onTopic->id, $whole->id])
        ->and($adding->chapter->is($fractions))->toBeTrue()
        ->and($adding->documents->pluck('id')->all())->toBe([$onTopic->id])
        ->and($onTopic->subject->is($maths))->toBeTrue()
        ->and($onTopic->chapter->is($fractions))->toBeTrue()
        ->and($onTopic->topic->is($adding))->toBeTrue()
        ->and($fractions->label())->toBe('Ch 3 Fractions')
        ->and($polynomials->label())->toBe('Polynomials');

    // A "Whole chapter" PDF (Q11): the chapter, no topic. Its class is its subject's.
    expect($whole->isWholeChapter())->toBeTrue()
        ->and($whole->isGeneral())->toBeFalse()
        ->and($whole->classId())->toBe($five->id)
        ->and($onTopic->isWholeChapter())->toBeFalse()
        ->and($onTopic->classId())->toBe($five->id);

    // A removed subject still names its class.
    $maths->delete();
    expect($onTopic->fresh()?->classId())->toBe($five->id);
});

it('keeps a general subject with no class, a PDF on the subject, a chapter or a topic', function () {
    $novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $book = Document::factory()->create(['subject_id' => $novel->id, 'author' => 'R. K. Narayan', 'language' => 'English']);
    $part = Chapter::factory()->create(['subject_id' => $novel->id, 'number' => null, 'name' => 'Short stories']);
    $topic = Topic::factory()->create(['chapter_id' => $part->id, 'name' => 'Malgudi']);
    $onChapter = Document::factory()->wholeChapter($part)->create();
    $onTopic = Document::factory()->onTopic($topic)->create();

    expect($novel->isGeneral())->toBeTrue()
        ->and($novel->is_class_subject)->toBeFalse()
        ->and($novel->fresh()?->is_class_subject)->toBeFalse()
        ->and($novel->elibraryClass)->toBeNull()
        ->and($novel->chapters->pluck('id')->all())->toBe([$part->id])
        ->and($book->isGeneral())->toBeTrue()
        ->and($book->isWholeChapter())->toBeFalse()
        ->and($book->classId())->toBeNull()
        ->and($onChapter->isGeneral())->toBeTrue()
        ->and($onChapter->isWholeChapter())->toBeTrue()
        ->and($onChapter->classId())->toBeNull()
        ->and($onTopic->isGeneral())->toBeTrue()
        ->and($onTopic->subject_id)->toBe($novel->id)
        ->and($book->for_staff && $book->for_parents && $book->for_students)->toBeTrue()
        ->and($book->notified_at)->toBeNull();
});

it('works is_class_subject out from the class, and never writes it', function () {
    $five = ElibraryClass::factory()->create();
    $subject = Subject::factory()->general()->create(['name' => 'Moral science']);
    $stored = fn () => (int) DB::connection('smartclass')->table('sc_subjects')->where('id', $subject->id)->value('is_class_subject');

    expect($stored())->toBe(0);

    // Into a class: the database turns it into a class subject.
    $subject->update(['sc_class_id' => $five->id]);
    expect($stored())->toBe(1)
        ->and($subject->is_class_subject)->toBeTrue();

    // A copy of a row read back carries the generated columns; they are left out on save.
    $copy = $subject->fresh()?->replicate();
    expect($copy)->not->toBeNull();
    $copy->name = 'Moral science 2';
    $copy->save();
    expect($copy->fresh()?->is_class_subject)->toBeTrue()
        ->and($copy->sc_class_id)->toBe($five->id);

    // The database itself refuses a hand-set value.
    expect(fn () => DB::connection('smartclass')->table('sc_subjects')->insert(['name' => 'Bad', 'is_class_subject' => 1]))
        ->toThrow(QueryException::class);
});

it('sorts classes, subjects and PDFs by kind, by class and by what is switched on', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $six = ElibraryClass::factory()->create(['name' => 'Class VI', 'sort_order' => 6]);
    $closed = ElibraryClass::factory()->inactive()->create(['name' => 'Class XII', 'sort_order' => 12]);
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    $closedMaths = Subject::factory()->inClass($closed)->create(['name' => 'Mathematics']);
    $novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $old = Subject::factory()->general()->inactive()->create(['name' => 'Old shelf']);
    $chapter = Chapter::factory()->create(['subject_id' => $maths->id]);
    $quietChapter = Chapter::factory()->create(['subject_id' => $maths->id, 'is_active' => false]);
    $topic = Topic::factory()->create(['chapter_id' => $chapter->id]);
    $quietTopic = Topic::factory()->create(['chapter_id' => $chapter->id, 'is_active' => false]);

    $classPdf = Document::factory()->onTopic($topic)->create();
    $novelPdf = Document::factory()->create(['subject_id' => $novel->id]);
    $offPdf = Document::factory()->inactive()->create(['subject_id' => $novel->id]);
    $oldShelfPdf = Document::factory()->create(['subject_id' => $old->id]);
    $quietChapterPdf = Document::factory()->wholeChapter($quietChapter)->create();
    $quietTopicPdf = Document::factory()->onTopic($quietTopic)->create();
    $closedClassPdf = Document::factory()->wholeChapter(Chapter::factory()->create(['subject_id' => $closedMaths->id]))->create();

    expect(ElibraryClass::ordered()->pluck('id')->all())->toBe([$five->id, $six->id, $closed->id])
        ->and(ElibraryClass::active()->ordered()->pluck('id')->all())->toBe([$five->id, $six->id]);

    expect(Subject::classSubjects()->pluck('id')->all())->toEqualCanonicalizing([$maths->id, $closedMaths->id])
        ->and(Subject::general()->pluck('id')->all())->toEqualCanonicalizing([$novel->id, $old->id])
        ->and(Subject::general()->active()->pluck('id')->all())->toBe([$novel->id])
        ->and(Subject::forClass($five->id)->pluck('id')->all())->toBe([$maths->id])
        ->and(Subject::forClass($six->id)->pluck('id')->all())->toBe([]);

    expect(Document::classSubjects()->pluck('id')->all())->toEqualCanonicalizing([$classPdf->id, $quietChapterPdf->id, $quietTopicPdf->id, $closedClassPdf->id])
        ->and(Document::general()->pluck('id')->all())->toEqualCanonicalizing([$novelPdf->id, $offPdf->id, $oldShelfPdf->id])
        ->and(Document::inClass($five->id)->pluck('id')->all())->toEqualCanonicalizing([$classPdf->id, $quietChapterPdf->id, $quietTopicPdf->id])
        // Shown to readers: the PDF, its subject, the subject's class, chapter and topic all on.
        ->and(Document::active()->pluck('id')->all())->toEqualCanonicalizing([$classPdf->id, $novelPdf->id]);
});

it('keeps a class name unique among the classes not removed', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V']);

    expect(fn () => ElibraryClass::factory()->create(['name' => 'Class V']))->toThrow(QueryException::class);

    $five->delete();
    $again = ElibraryClass::factory()->create(['name' => 'Class V']);

    expect($again->id)->not->toBe($five->id)
        ->and(ElibraryClass::withTrashed()->where('name', 'Class V')->count())->toBe(2);
});

it('keeps a subject name unique per class and once among the general subjects', function () {
    $five = ElibraryClass::factory()->create();
    $six = ElibraryClass::factory()->create();
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);

    // The same name in another class, and as a general subject: fine.
    Subject::factory()->inClass($six)->create(['name' => 'Mathematics']);
    $general = Subject::factory()->general()->create(['name' => 'Mathematics']);

    expect(fn () => Subject::factory()->inClass($five)->create(['name' => 'Mathematics']))->toThrow(QueryException::class)
        ->and(fn () => Subject::factory()->general()->create(['name' => 'Mathematics']))->toThrow(QueryException::class);

    // Removed (soft delete): the name is free again, and the old row stays.
    $maths->delete();
    $general->delete();
    $again = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    Subject::factory()->general()->create(['name' => 'Mathematics']);

    expect($again->id)->not->toBe($maths->id)
        ->and(Subject::withTrashed()->where('name', 'Mathematics')->count())->toBe(5)
        ->and(Subject::where('name', 'Mathematics')->count())->toBe(3);
});

it('refuses rows that point nowhere', function () {
    expect(fn () => Subject::query()->create(['sc_class_id' => 999999, 'name' => 'Lost']))->toThrow(QueryException::class)
        ->and(fn () => Chapter::query()->create(['subject_id' => 999999, 'name' => 'Lost']))->toThrow(QueryException::class)
        ->and(fn () => Topic::query()->create(['chapter_id' => 999999, 'name' => 'Lost']))->toThrow(QueryException::class);
});

it('soft deletes chapters, topics and PDFs, keeping the rows', function () {
    $topic = Topic::factory()->create();
    $pdf = Document::factory()->onTopic($topic)->create();

    $pdf->delete();
    $topic->delete();

    expect(Document::find($pdf->id))->toBeNull()
        ->and(Document::withTrashed()->find($pdf->id))->not->toBeNull()
        ->and(Topic::withTrashed()->find($topic->id)?->trashed())->toBeTrue();
});

it('logs an open as web or app, and nothing else', function () {
    $pdf = Document::factory()->create();

    $open = DocumentOpen::factory()->create(['document_id' => $pdf->id, 'user_id' => 7, 'via' => DocumentOpen::APP]);

    expect($pdf->opens->pluck('id')->all())->toBe([$open->id])
        ->and($open->document->is($pdf))->toBeTrue()
        ->and(fn () => DocumentOpen::query()->create(['document_id' => $pdf->id, 'user_id' => 7, 'opened_at' => now(), 'via' => 'sms']))
        ->toThrow(QueryException::class);
});

it('reads class and people names from the main database, one query each, once per request', function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    $five = SchoolClass::create(['school_id' => $school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $nine = SchoolClass::create(['school_id' => $school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $gone = SchoolClass::create(['school_id' => $school->id, 'code' => 'XI', 'name' => 'Class XI', 'sequence' => 110]);
    $gone->delete();
    $asha = User::factory()->create(['name' => 'Asha Sen']);
    $ravi = User::factory()->create(['name' => 'Ravi Das']);

    $names = app(MainNames::class);
    $names->forget();
    // The school the class list is scoped to is read once per request anyway.
    app(SchoolContext::class)->schoolId();

    DB::enableQueryLog();
    $classes = $names->classes([$five->id, $nine->id, $gone->id, null, 0]);
    $users = $names->users([$asha->id, $ravi->id, $asha->id]);
    $firstRound = count(DB::getQueryLog());

    // Asked again - and one at a time - nothing is read again.
    $names->classes([$five->id]);
    $names->className($nine->id);
    $names->userName($ravi->id);
    $secondRound = count(DB::getQueryLog()) - $firstRound;
    DB::disableQueryLog();

    expect($classes)->toBe([$five->id => 'Class V', $nine->id => 'Class IX', $gone->id => 'Class XI'])
        ->and($users)->toBe([$asha->id => 'Asha Sen', $ravi->id => 'Ravi Das'])
        ->and($firstRound)->toBe(2)
        ->and($secondRound)->toBe(0)
        ->and($names->userName(999999))->toBe('Unknown')
        ->and($names->className(null))->toBe('');
});

it('rolls smart class rows back after each test like the main database', function () {
    // The tests above each made subjects and PDFs; none of them is left.
    expect(ElibraryClass::withTrashed()->count())->toBe(0)
        ->and(Subject::withTrashed()->count())->toBe(0)
        ->and(Document::withTrashed()->count())->toBe(0)
        ->and(DocumentOpen::count())->toBe(0);
});
