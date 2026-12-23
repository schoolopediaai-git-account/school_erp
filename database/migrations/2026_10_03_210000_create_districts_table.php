<?php

use App\Support\Lookups\DistrictName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * District becomes a choice from a list, tied to the state it is in.
 *
 * Two tiers, like `lookups`: school_id 0 is the built-in list every school
 * gets (database/data/india_districts.json), a school id is a district that
 * school added itself. No foreign key on school_id for the same reason as
 * lookups - 0 is not a school.
 *
 * Students and staff get a *_district_id beside the old text column. The text
 * stays, as a copy of the district's name, so every export, drawer and
 * certificate that reads it keeps working. The old text is matched to the
 * list (DistrictName - the same comparison DistrictService uses); text that
 * matches nothing becomes the school's own district, so nothing typed is lost.
 *
 * Each step checks before it acts: MySQL cannot roll a half-run migration
 * back, so running it again finishes what an interrupted run began.
 */
return new class extends Migration
{
    /** table => [[text column, id column, state id column], ...] */
    private const LINKS = [
        'students' => [['permanent_district', 'permanent_district_id', 'permanent_state_id']],
        'staff' => [
            ['current_district', 'current_district_id', 'current_state_id'],
            ['permanent_district', 'permanent_district_id', 'permanent_state_id'],
        ],
    ];

    /** @var array{matched: int, created: int, skipped: int} rows, for the log */
    private array $tally = ['matched' => 0, 'created' => 0, 'skipped' => 0];

    public function up(): void
    {
        $this->createTable();
        $this->seedBuiltIn();

        foreach (self::LINKS as $table => $links) {
            foreach ($links as [$text, $id, $state]) {
                $this->addColumn($table, $text, $id);
                $this->backfill($table, $text, $id, $state);
            }
        }

        Log::info('districts: backfilled old text', $this->tally);
    }

    public function down(): void
    {
        foreach (self::LINKS as $table => $links) {
            foreach ($links as [, $id]) {
                if (Schema::hasColumn($table, $id)) {
                    Schema::table($table, function (Blueprint $t) use ($id) {
                        $t->dropForeign([$id]);
                        $t->dropColumn($id);
                    });
                }
            }
        }

        Schema::dropIfExists('districts');
    }

    private function createTable(): void
    {
        if (Schema::hasTable('districts')) {
            return;
        }

        Schema::create('districts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            // 0 = built in, for every school; else the school that added it.
            $table->unsignedBigInteger('school_id')->default(0);
            $table->unsignedBigInteger('state_id');
            $table->string('name', 80);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->softDeletes();
            $table->timestamps();

            $table->index('state_id');
            $table->foreign('state_id')->references('id')->on('lookups');
            $table->unique(['school_id', 'state_id', 'name', 'alive'], 'uq_district_name_alive');
        });
    }

    /** The built-in list, keyed by state code. Rows already there are left alone. */
    private function seedBuiltIn(): void
    {
        $path = database_path('data/india_districts.json');

        if (! is_file($path)) {
            throw new RuntimeException("The district list is missing: {$path}");
        }

        /** @var array<string, list<string>> $list */
        $list = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $states = DB::table('lookups')->where('type', 'state')->where('school_id', 0)->pluck('id', 'code');
        $now = now();

        foreach ($list as $code => $names) {
            $stateId = $states[$code] ?? null;

            if ($stateId === null) {
                continue;
            }

            $rows = array_map(fn (string $name) => [
                'school_id' => 0, 'state_id' => $stateId, 'name' => DistrictName::clean($name),
                'sort_order' => 0, 'is_active' => true, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now,
            ], $names);

            // The unique key (school, state, name, alive) is what makes a re-run harmless.
            DB::table('districts')->insertOrIgnore($rows);
        }
    }

    private function addColumn(string $table, string $text, string $id): void
    {
        if (Schema::hasColumn($table, $id)) {
            return;
        }

        Schema::table($table, function (Blueprint $t) use ($text, $id) {
            $t->unsignedBigInteger($id)->nullable()->after($text);
            $t->foreign($id)->references('id')->on('districts');
        });
    }

    /**
     * Old text to a district id. Rows are grouped by school, state and text,
     * so the five students who wrote "South 24 PGNS." cost one lookup. Text
     * without a state stays text: a district cannot be filed under no state.
     */
    private function backfill(string $table, string $text, string $id, string $state): void
    {
        $groups = DB::table($table)
            ->select('school_id', $state.' as state_id', $text.' as text', DB::raw('COUNT(*) as n'))
            ->whereNull($id)
            ->whereNotNull($text)
            ->where($text, '<>', '')
            ->groupBy('school_id', $state, $text)
            ->get();

        foreach ($groups as $group) {
            if ($group->state_id === null || DistrictName::key($group->text) === '') {
                $this->tally['skipped'] += (int) $group->n;

                continue;
            }

            [$districtId, $name, $created] = $this->districtFor((int) $group->school_id, (int) $group->state_id, (string) $group->text);
            $this->tally[$created ? 'created' : 'matched'] += (int) $group->n;

            DB::table($table)
                ->where('school_id', $group->school_id)
                ->where($state, $group->state_id)
                ->where($text, $group->text)
                ->whereNull($id)
                // The text becomes the list's spelling, as every later save keeps it.
                ->update([$id => $districtId, $text => $name]);
        }
    }

    /** @return array{0: int, 1: string, 2: bool} id, name, whether it had to be added */
    private function districtFor(int $schoolId, int $stateId, string $text): array
    {
        $key = DistrictName::key($text);

        $visible = DB::table('districts')
            ->where('state_id', $stateId)
            ->whereIn('school_id', [0, $schoolId])
            ->whereNull('deleted_at')
            // Built-in first, so a school's own copy never wins over the list.
            ->orderBy('school_id')
            ->orderBy('id')
            ->get(['id', 'name']);

        foreach ($visible as $row) {
            if (DistrictName::key($row->name) === $key) {
                return [(int) $row->id, (string) $row->name, false];
            }
        }

        $name = mb_substr(DistrictName::clean($text), 0, 80);
        $now = now();

        $newId = DB::table('districts')->insertGetId([
            'school_id' => $schoolId, 'state_id' => $stateId, 'name' => $name,
            'sort_order' => 0, 'is_active' => true, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [(int) $newId, $name, true];
    }
};
