<?php

use App\Models\School;
use App\Models\SchoolClass;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The turn-over to the E-library's own classes (docs/design/smart-class-
| elibrary-plan.md 3.3; E13.1, E13.2): the six 2026_11_16_5000xx smart class
| migrations, run on the old shape - subjects ticked for ERP classes
| (sc_subject_classes) and chapters made per ERP class (sc_chapters.class_id).
|
| Each test builds the old shape with the original create migrations, fills
| it, and runs the new ones. That is DDL, which ends the smart class
| connection's test transaction, so these tests leave that transaction at the
| start and put the tables back - new shape, empty - at the end
| (afterEach), opening a fresh transaction for the rollback that follows.
| The main connection never touches an sc_ table here, so it never holds a
| lock the DDL would wait on.
*/

const SC_OLD_MIGRATIONS = [
    '2026_11_14_500000_create_sc_subjects_table',
    '2026_11_14_500100_create_sc_subject_classes_table',
    '2026_11_14_500200_create_sc_chapters_table',
    '2026_11_14_500300_create_sc_topics_table',
    '2026_11_14_500400_create_sc_documents_table',
    '2026_11_14_500500_create_sc_document_opens_table',
];

const SC_NEW_MIGRATIONS = [
    '2026_11_16_500000_create_sc_classes_table',
    '2026_11_16_500100_add_sc_class_id_to_sc_subjects',
    '2026_11_16_500200_move_elibrary_to_its_own_classes',
    '2026_11_16_500300_derive_sc_subjects_is_class_subject',
    '2026_11_16_500400_drop_class_id_from_sc_chapters',
    '2026_11_16_500500_drop_sc_subject_classes_table',
];

function scMigration(string $name): object
{
    return require database_path("migrations/smartclass/{$name}.php");
}

/** Every sc_ table gone, then the old (2026-11-14) shape made again, empty. */
function scOldShape(): void
{
    $sc = DB::connection('smartclass');
    $sc->statement('SET FOREIGN_KEY_CHECKS = 0');

    foreach (['sc_document_opens', 'sc_documents', 'sc_topics', 'sc_chapters', 'sc_subject_classes', 'sc_subjects', 'sc_classes'] as $table) {
        Schema::connection('smartclass')->dropIfExists($table);
    }

    $sc->statement('SET FOREIGN_KEY_CHECKS = 1');

    foreach (SC_OLD_MIGRATIONS as $name) {
        scMigration($name)->up();
    }
}

/** The six new migrations, in order. */
function scForward(?array $only = null): void
{
    foreach ($only ?? SC_NEW_MIGRATIONS as $name) {
        scMigration($name)->up();
    }
}

/**
 * Every smart class row, table by table, for "a second run changed nothing".
 *
 * @return array<string, list<array<string, mixed>>>
 */
function scSnapshot(): array
{
    $sc = DB::connection('smartclass');
    $out = [];

    foreach (['sc_classes', 'sc_subjects', 'sc_chapters', 'sc_topics', 'sc_documents', 'sc_document_opens'] as $table) {
        $out[$table] = $sc->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $out;
}

/** @param  array<string, mixed>  $row */
function scInsert(string $table, array $row): int
{
    return (int) DB::connection('smartclass')->table($table)->insertGetId($row);
}

function scDoc(int $subjectId, ?int $chapterId, ?int $topicId, string $title): int
{
    return scInsert('sc_documents', [
        'subject_id' => $subjectId, 'chapter_id' => $chapterId, 'topic_id' => $topicId, 'title' => $title,
        'file_path' => 'smartclass/elibrary/'.$title.'.pdf', 'file_size' => 10, 'sha256' => hash('sha256', $title),
        'original_name' => $title.'.pdf',
    ]);
}

beforeEach(function () {
    // Leave the smart class test transaction: the DDL below would end it anyway.
    DB::connection('smartclass')->rollBack();
});

afterEach(function () {
    // Back to the shape every other test expects - new, empty - and a transaction to roll back.
    scOldShape();
    scForward();
    scLater();
    DB::connection('smartclass')->beginTransaction();
});

/**
 * Every smart class migration after the six (E14.1 icon_path and on), so the
 * tables are put back in today's shape for the tests that follow.
 */
function scLater(): void
{
    $last = SC_NEW_MIGRATIONS[count(SC_NEW_MIGRATIONS) - 1];

    foreach (glob(database_path('migrations/smartclass/*.php')) ?: [] as $path) {
        $name = basename($path, '.php');

        if (strcmp($name, $last) > 0) {
            scMigration($name)->up();
        }
    }
}

it('turns subjects ticked for ERP classes into one subject per E-library class, chapters following their class', function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $other = School::create(['name' => 'Branch School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    $erp = fn (int $schoolId, string $code, string $name, int $seq) => SchoolClass::create(['school_id' => $schoolId, 'code' => $code, 'name' => $name, 'sequence' => $seq]);
    $v = $erp($school->id, 'V', 'Class V', 50);
    $vi = $erp($school->id, 'VI', 'Class VI', 60);
    $ix = $erp($school->id, 'IX', 'Class IX', 90);
    $xi = $erp($school->id, 'XI', 'Class XI', 110);
    $xi->delete();
    $branchV = $erp($other->id, 'V', 'Class V', 50);

    scOldShape();

    // Mathematics: ticked V, VI, IX. V has a chapter with a topic, a topic PDF and a whole-chapter PDF; IX a chapter with a PDF; VI nothing.
    $maths = scInsert('sc_subjects', ['name' => 'Mathematics', 'is_class_subject' => 1, 'sort_order' => 3, 'colour' => 'blue', 'created_by' => 7]);
    foreach ([$v, $vi, $ix] as $class) {
        scInsert('sc_subject_classes', ['subject_id' => $maths, 'class_id' => $class->id]);
    }
    $chV = scInsert('sc_chapters', ['subject_id' => $maths, 'class_id' => $v->id, 'number' => '3', 'name' => 'Fractions']);
    $tV = scInsert('sc_topics', ['chapter_id' => $chV, 'name' => 'Adding fractions']);
    $docVTopic = scDoc($maths, $chV, $tV, 'v-topic');
    $docVWhole = scDoc($maths, $chV, null, 'v-whole');
    $chIX = scInsert('sc_chapters', ['subject_id' => $maths, 'class_id' => $ix->id, 'name' => 'Polynomials']);
    $tIX = scInsert('sc_topics', ['chapter_id' => $chIX, 'name' => 'Zeroes']);
    $docIX = scDoc($maths, $chIX, $tIX, 'ix-topic');
    $open = scInsert('sc_document_opens', ['document_id' => $docIX, 'user_id' => 7, 'opened_at' => now()]);

    // Science: ticked for this school's V and the branch's V - one name, one E-library class.
    $science = scInsert('sc_subjects', ['name' => 'Science', 'is_class_subject' => 1]);
    scInsert('sc_subject_classes', ['subject_id' => $science, 'class_id' => $v->id]);
    scInsert('sc_subject_classes', ['subject_id' => $science, 'class_id' => $branchV->id]);
    $chSciA = scInsert('sc_chapters', ['subject_id' => $science, 'class_id' => $v->id, 'name' => 'Plants']);
    $chSciB = scInsert('sc_chapters', ['subject_id' => $science, 'class_id' => $branchV->id, 'name' => 'Animals']);

    // English: no tick, but a chapter made for XI (an ERP class removed since).
    $english = scInsert('sc_subjects', ['name' => 'English', 'is_class_subject' => 1]);
    $chEn = scInsert('sc_chapters', ['subject_id' => $english, 'class_id' => $xi->id, 'name' => 'Poems']);

    // Drawing: ticked for a class the main database does not have.
    $drawing = scInsert('sc_subjects', ['name' => 'Drawing', 'is_class_subject' => 1]);
    scInsert('sc_subject_classes', ['subject_id' => $drawing, 'class_id' => 999999]);

    // A removed subject, ticked V and VI with a chapter in VI.
    $oldMaths = scInsert('sc_subjects', ['name' => 'Old maths', 'is_class_subject' => 1, 'alive' => null, 'deleted_at' => now()]);
    scInsert('sc_subject_classes', ['subject_id' => $oldMaths, 'class_id' => $v->id]);
    scInsert('sc_subject_classes', ['subject_id' => $oldMaths, 'class_id' => $vi->id]);
    $chOld = scInsert('sc_chapters', ['subject_id' => $oldMaths, 'class_id' => $vi->id, 'name' => 'Old chapter']);
    $docOld = scDoc($oldMaths, $chOld, null, 'old');

    // A general subject, and a class subject with no class anywhere.
    $novel = scInsert('sc_subjects', ['name' => 'Novel', 'is_class_subject' => 0]);
    $docNovel = scDoc($novel, null, null, 'novel');
    $orphan = scInsert('sc_subjects', ['name' => 'Nowhere', 'is_class_subject' => 1]);

    scForward();

    $sc = DB::connection('smartclass');

    // The old columns and table are gone.
    expect(Schema::connection('smartclass')->hasTable('sc_subject_classes'))->toBeFalse()
        ->and(Schema::connection('smartclass')->hasColumn('sc_chapters', 'class_id'))->toBeFalse();

    // One E-library class per ERP class name in use, in the ERP's order, names only.
    $classes = $sc->table('sc_classes')->orderBy('sort_order')->orderBy('id')->get();
    expect($classes->pluck('name')->all())->toBe(['Class 999999', 'Class V', 'Class VI', 'Class IX', 'Class XI'])
        ->and($classes->pluck('sort_order')->map(fn ($n) => (int) $n)->all())->toBe([0, 50, 60, 90, 110]);
    $class = $classes->pluck('id', 'name')->map(fn ($id) => (int) $id);

    $subjects = $sc->table('sc_subjects')->orderBy('id')->get();
    $in = fn (string $name, string $className) => $subjects->where('name', $name)->where('sc_class_id', $class[$className])->values();

    // Mathematics: the original row stays with V (first in order); VI and IX get copies.
    $mathsV = $in('Mathematics', 'Class V');
    $mathsVI = $in('Mathematics', 'Class VI');
    $mathsIX = $in('Mathematics', 'Class IX');
    expect($mathsV)->toHaveCount(1)->and((int) $mathsV[0]->id)->toBe($maths)
        ->and($mathsVI)->toHaveCount(1)->and($mathsIX)->toHaveCount(1)
        ->and($subjects->where('name', 'Mathematics'))->toHaveCount(3)
        // A copy keeps the subject's own details.
        ->and($mathsIX[0]->colour)->toBe('blue')
        ->and((int) $mathsIX[0]->sort_order)->toBe(3)
        ->and((int) $mathsIX[0]->created_by)->toBe(7)
        ->and((int) $mathsIX[0]->is_class_subject)->toBe(1);

    $chapters = $sc->table('sc_chapters')->get()->keyBy('id');
    $docs = $sc->table('sc_documents')->get()->keyBy('id');
    expect((int) $chapters[$chV]->subject_id)->toBe($maths)
        ->and((int) $chapters[$chIX]->subject_id)->toBe((int) $mathsIX[0]->id)
        ->and($chapters->where('subject_id', $mathsVI[0]->id))->toHaveCount(0)
        // Topics stay on their chapter; PDFs follow the chapter's subject; opens stay on the PDF.
        ->and((int) $sc->table('sc_topics')->where('id', $tIX)->value('chapter_id'))->toBe($chIX)
        ->and((int) $docs[$docVTopic]->subject_id)->toBe($maths)
        ->and((int) $docs[$docVWhole]->subject_id)->toBe($maths)
        ->and((int) $docs[$docIX]->subject_id)->toBe((int) $mathsIX[0]->id)
        ->and((int) $docs[$docIX]->chapter_id)->toBe($chIX)
        ->and((int) $docs[$docIX]->topic_id)->toBe($tIX)
        ->and((int) $sc->table('sc_document_opens')->where('id', $open)->value('document_id'))->toBe($docIX);

    // Science: both ERP "Class V"s are one E-library class - one subject, both chapters.
    expect($subjects->where('name', 'Science'))->toHaveCount(1)
        ->and((int) $in('Science', 'Class V')[0]->id)->toBe($science)
        ->and((int) $chapters[$chSciA]->subject_id)->toBe($science)
        ->and((int) $chapters[$chSciB]->subject_id)->toBe($science);

    // English: placed by its chapter's (removed) ERP class.
    expect((int) $in('English', 'Class XI')[0]->id)->toBe($english)
        ->and((int) $chapters[$chEn]->subject_id)->toBe($english);

    // Drawing: a class the main database does not have still gets a name.
    expect((int) $in('Drawing', 'Class 999999')[0]->id)->toBe($drawing);

    // The removed subject moves too, and its copy stays removed.
    $oldV = $in('Old maths', 'Class V');
    $oldVI = $in('Old maths', 'Class VI');
    expect((int) $oldV[0]->id)->toBe($oldMaths)
        ->and($oldVI[0]->deleted_at)->not->toBeNull()
        ->and($oldVI[0]->alive)->toBeNull()
        ->and((int) $chapters[$chOld]->subject_id)->toBe((int) $oldVI[0]->id)
        ->and((int) $docs[$docOld]->subject_id)->toBe((int) $oldVI[0]->id);

    // General subjects are left alone; a class subject with no class anywhere becomes general.
    $byId = $subjects->keyBy('id');
    expect($byId[$novel]->sc_class_id)->toBeNull()
        ->and((int) $byId[$novel]->is_class_subject)->toBe(0)
        ->and((int) $docs[$docNovel]->subject_id)->toBe($novel)
        ->and($byId[$orphan]->sc_class_id)->toBeNull()
        ->and((int) $byId[$orphan]->is_class_subject)->toBe(0);

    // Every class subject is in a class; is_class_subject matches sc_class_id on every row.
    foreach ($subjects as $row) {
        expect((int) $row->is_class_subject)->toBe($row->sc_class_id === null ? 0 : 1);
    }

    expect($subjects)->toHaveCount(10);

    // Run again - all of it, and the data move on its own - nothing changes.
    $before = scSnapshot();
    scForward();
    scMigration('2026_11_16_500200_move_elibrary_to_its_own_classes')->up();
    expect(scSnapshot())->toBe($before);
});

it('gives the same result when stopped part way and run again', function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    $v = SchoolClass::create(['school_id' => $school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $vi = SchoolClass::create(['school_id' => $school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    scOldShape();
    $maths = scInsert('sc_subjects', ['name' => 'Mathematics', 'is_class_subject' => 1]);
    scInsert('sc_subject_classes', ['subject_id' => $maths, 'class_id' => $v->id]);
    scInsert('sc_subject_classes', ['subject_id' => $maths, 'class_id' => $vi->id]);
    $chapter = scInsert('sc_chapters', ['subject_id' => $maths, 'class_id' => $vi->id, 'name' => 'Decimals']);

    // The first three ran (data moved), then it stopped; the data move is run again, then the rest.
    scForward(array_slice(SC_NEW_MIGRATIONS, 0, 3));
    scForward(array_slice(SC_NEW_MIGRATIONS, 1));

    $sc = DB::connection('smartclass');
    $classes = $sc->table('sc_classes')->pluck('id', 'name');
    $copy = (int) $sc->table('sc_subjects')->where('sc_class_id', $classes['Class VI'])->value('id');

    expect($classes->keys()->sort()->values()->all())->toBe(['Class V', 'Class VI'])
        ->and($sc->table('sc_subjects')->count())->toBe(2)
        ->and((int) $sc->table('sc_subjects')->where('id', $maths)->value('sc_class_id'))->toBe((int) $classes['Class V'])
        ->and((int) $sc->table('sc_chapters')->where('id', $chapter)->value('subject_id'))->toBe($copy);
});

it('runs on an empty database, and rolls back to the old shape and forward again', function () {
    scOldShape();
    scForward();

    $schema = Schema::connection('smartclass');
    expect($schema->hasTable('sc_classes'))->toBeTrue()
        ->and(DB::connection('smartclass')->table('sc_classes')->count())->toBe(0)
        ->and(DB::connection('smartclass')->table('sc_subjects')->count())->toBe(0);

    // Run twice on empty: nothing made.
    scForward();
    expect(DB::connection('smartclass')->table('sc_classes')->count())->toBe(0);

    // Rolled back, newest first: the old shape again.
    foreach (array_reverse(SC_NEW_MIGRATIONS) as $name) {
        scMigration($name)->down();
    }

    expect($schema->hasTable('sc_classes'))->toBeFalse()
        ->and($schema->hasTable('sc_subject_classes'))->toBeTrue()
        ->and($schema->hasColumn('sc_chapters', 'class_id'))->toBeTrue()
        ->and($schema->hasColumn('sc_subjects', 'sc_class_id'))->toBeFalse()
        ->and($schema->hasColumn('sc_subjects', 'is_class_subject'))->toBeTrue();

    // The old shape takes a hand-set kind again.
    DB::connection('smartclass')->table('sc_subjects')->insert(['name' => 'Novel', 'is_class_subject' => 0]);
    DB::connection('smartclass')->table('sc_subjects')->delete();

    scForward();
    expect($schema->hasTable('sc_subject_classes'))->toBeFalse()
        ->and($schema->hasColumn('sc_subjects', 'sc_class_id'))->toBeTrue();
});
