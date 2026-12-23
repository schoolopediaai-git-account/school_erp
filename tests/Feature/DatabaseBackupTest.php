<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\DatabaseBackupService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/*
 | The whole database as SQL, in steps (owner, 2026-12-19): what the Auto
 | backup on School details saves (AutoBackupTest covers the card).
 */

beforeEach(function () {
    $this->school = School::create(['name' => "St. Mary's \\ School\nहिन्दी", 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    $this->super = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
});

/** Every step, as AutoBackupService takes them. */
function wholeBackup(): string
{
    $backup = app(DatabaseBackupService::class);
    $databases = $backup->databases();
    // Tests keep every module in the one test database: taken once.
    expect($databases)->toHaveCount(1);

    $sql = '';
    $from = null;
    do {
        $step = $backup->step($databases[0]['connection'], $from);
        $sql .= $step['sql'];
        $from = $step['next'];
    } while ($from !== null);

    return $sql;
}

it('gives every table and row, complete', function () {
    $zone = DB::selectOne('SELECT @@session.time_zone z')->z;

    $sql = wholeBackup();

    foreach (DB::connection()->getSchemaBuilder()->getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
        expect(str_contains($sql, "DROP TABLE IF EXISTS `{$table}`;"))->toBeTrue($table);
    }
    expect(str_contains($sql, DB::getPdo()->quote($this->school->name)))->toBeTrue()
        ->and(str_ends_with($sql, "-- Backup complete\n"))->toBeTrue()
        ->and(str_contains($sql, 'INSERT INTO `sessions`'))->toBeFalse()
        ->and(DB::selectOne('SELECT @@session.time_zone z')->z)->toBe($zone);
});

it('writes each row once when a table takes many reads', function (string $key) {
    DB::statement("CREATE TEMPORARY TABLE backup_many (id INT, name VARCHAR(20), bytes BLOB, twice INT AS (id * 2) STORED, PRIMARY KEY ({$key}))");
    foreach (array_chunk(range(1, 1203), 400) as $ids) {
        DB::table('backup_many')->insert(array_map(fn (int $id) => ['id' => $id, 'name' => "many-{$id}", 'bytes' => "\x00\xff"], $ids));
    }

    $read = new ReflectionMethod(DatabaseBackupService::class, 'read');
    $sql = '';
    $after = null;
    do {
        // No room: each call stops after a single read.
        [$piece, $after] = $read->invoke(app(DatabaseBackupService::class), DB::getPdo(), 'backup_many', $after, microtime(true) + 60, 0);
        $sql .= $piece;
    } while ($after !== null);
    DB::statement('DROP TEMPORARY TABLE backup_many');

    expect(preg_match_all("/\(\d+, 'many-\d+', 0x00ff\)/", $sql, $found))->toBe(1203)
        ->and(array_unique($found[0]))->toHaveCount(1203)
        ->and(str_contains($sql, '(`id`, `name`, `bytes`) VALUES'))->toBeTrue();
})->with(['by id' => 'id', 'by position' => 'id, name']);

it('refuses a database, table or place that is not the ERP\'s', function () {
    $backup = app(DatabaseBackupService::class);
    $main = config('database.default');

    expect(fn () => $backup->step('pgsql', null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $backup->step($main, ['table' => 'users; DROP', 'after' => null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $backup->step($main, ['table' => 'users', 'after' => '1 OR 1=1']))->toThrow(InvalidArgumentException::class);
});

it('no longer has the download card on School details', function () {
    $this->actingAs($this->super)->get(route('settings.school'))->assertOk()
        ->assertDontSee('Download backup')
        ->assertSee('Auto backup');
});
