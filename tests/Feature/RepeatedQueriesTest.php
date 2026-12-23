<?php

use App\Livewire\Academics\ClassTeachers;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\Accounts\AccountsAnalyticsService;
use App\Services\RolloverService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Pages that once ran one query per class or per month (N+1): how often the
| repeated query runs must not grow with the number of classes or months.
*/

uses(SetsUpAccounts::class);

/** How many queries containing $needle the closure ran. */
function countQueries(string $needle, Closure $run): int
{
    $count = 0;
    DB::listen(function ($query) use ($needle, &$count) {
        if (str_contains($query->sql, $needle)) {
            $count++;
        }
    });
    $run();

    return $count;
}

/** Eight classes, two sections and three subjects each. */
function makeClasses(): void
{
    $structure = app(AcademicStructureService::class);
    $a = Section::create(['name' => 'A']);
    $b = Section::create(['name' => 'B']);
    $subjects = collect(['MATH' => 'Mathematics', 'ENG' => 'English', 'ART' => 'Art'])
        ->map(fn (string $name, string $code) => $structure->saveSubject(['code' => $code, 'name' => $name, 'type' => 'THEORY']));

    foreach (range(1, 8) as $n) {
        $class = SchoolClass::create(['code' => 'C'.$n, 'name' => 'Class '.$n, 'sequence' => $n * 10]);
        $structure->assignSection($class, $a);
        $structure->assignSection($class, $b);
        $subjects->each(fn ($subject) => $structure->assignSubject($class, $subject));
    }
}

it('reads the subjects of every class in one query on Class teachers', function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    makeClasses();
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $subjectReads = countQueries('from `subjects` inner join `class_subject`', function () use ($admin) {
        Livewire::actingAs($admin)->test(ClassTeachers::class)
            ->assertOk()
            ->assertViewHas('overview', fn ($overview) => $overview->count() === 16 && $overview->every(fn ($r) => $r['subjects'] === 3));
    });

    // mount (overview once, kept) + render (overview) + the open sheet:
    // never one a class.
    expect($subjectReads)->toBeLessThanOrEqual(4);
});

it('reads the sections of every class in one query for Promotion', function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    makeClasses();

    $choices = null;
    $sectionReads = countQueries('from `sections` inner join `school_class_section`', function () use (&$choices) {
        $choices = app(RolloverService::class)->classChoices();
    });

    expect($sectionReads)->toBe(1)
        ->and($choices)->toHaveCount(8)
        ->and($choices->every(fn (SchoolClass $c) => $c->sections->pluck('name')->all() === ['A', 'B']))->toBeTrue();
});

it('reads the closing journals once and every month in one query on Analysis', function () {
    $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
    $this->setUpAccounts();
    $this->posting->expense($this->ledger('electricity')->id, '2500', $this->ledger('cash')->id, '2026-06-10', 'June bill');

    $service = app(AccountsAnalyticsService::class);
    $f = $service->normalise(['fy' => '2026-04-01', 'from' => '2026-04', 'to' => '2026-12', 'compare' => true]);

    $closingReads = countQueries('where `source_type` = ?', function () use ($service, $f) {
        $service->kpis($f);
        $service->incomeExpense($f);
        $service->salaryRatio($f);
        $service->expenseVsYardstick($f);
    });
    $movementReads = countQueries('SUM(voucher_lines.debit_amount) AS dr', function () use ($service, $f) {
        $flows = $service->incomeExpense($f);
        expect($flows['expense_total'])->toBe('2500.00');
    });
    $statementReads = countQueries('voucher_lines.narration AS line_narration', function () use ($service, $f) {
        // The opening cash went out on the June bill.
        expect($service->moneyDaily($f)['lowest']['amount'])->toBe('-2500.00');
    });

    expect($closingReads)->toBe(1)
        // Nine months this year and nine last year: one read each.
        ->and($movementReads)->toBe(2)
        ->and($statementReads)->toBe(0);
});
