<?php

use App\Livewire\Fees\FeeDues;
use App\Livewire\Reports\FeeDefaultersReport;
use App\Livewire\Reports\FeeDuesReport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeDemandSlipService;
use App\Services\FeeDuesReportService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\PrintablePdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/* Fee dues and Fee defaulters -> Print demand slip (owner, 2026-12-22). */

beforeEach(function () {
    // 20 Apr and 20 Jul are past; 20 Oct and 20 Jan to come.
    $this->travelTo(Carbon::parse('2026-08-10 10:00:00'));

    $this->school = School::create(['name' => 'Slip School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'JUNIOR', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $bill = function (string $first, string $adm): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Sharma', 'admission_no' => $adm, 'category_code' => 'GEN']);
        Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE']);
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->bill = $bill;
    $this->aarav = $bill('Aarav', 'A101');
    $this->bhavya = $bill('Bhavya', 'B202');

    $family = Family::create(['school_id' => $this->school->id, 'code' => 'F-1']);
    $this->aarav->update(['family_id' => $family->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'Ramesh Sharma', 'mobile' => '9876543210']);

    $this->lines = app(FeeDuesReportService::class)->lines([]);
    $this->ids = fn (Student $s, ?int $seq = null) => $this->lines->where('student_id', $s->id)
        ->filter(fn ($l) => $seq === null || FeeDemand::find($l['id'])->instalment_seq === $seq)
        ->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
});

it('makes one slip a student with each ticked fee, the late fee and the total', function () {
    $ids = array_merge(($this->ids)($this->aarav, 1), ($this->ids)($this->aarav, 2), ($this->ids)($this->bhavya, 3));
    $slips = app(FeeDemandSlipService::class)->slips(array_map('intval', $ids));

    expect($slips)->toHaveCount(2);
    $aarav = $slips->firstWhere('student_id', $this->aarav->id);
    $own = $this->lines->whereIn('id', array_map('intval', array_slice($ids, 0, 2)));

    expect($aarav['lines'])->toHaveCount(2)
        ->and($aarav['lines'][0]['label'])->toContain('Tuition')
        ->and($aarav['fees'])->toBe((float) $own->sum('fees'))
        ->and($aarav['fine'])->toBe((float) $own->sum('fine'))
        ->and($aarav['total'])->toBe((float) $own->sum('balance'))
        ->and($aarav['fees'] + $aarav['fine'])->toBe($aarav['total'])
        ->and($aarav['parent']['name'])->toBe('Ramesh Sharma')
        ->and($aarav['mobile'])->toBe('9876543210')
        // Instalments 1 and 2 of a quarterly plan: April to September.
        ->and($aarav['period'])->toBe("Apr'26 - Sep'26")
        // Both late already: pay today.
        ->and($aarav['last_date']->toDateString())->toBe('2026-08-10')
        ->and($aarav['barcode_text'])->toBe('A101-'.number_format(round($aarav['total']), 0, '', ''))
        ->and($aarav['barcode'])->toStartWith('data:image/png');

    $bhavya = $slips->firstWhere('student_id', $this->bhavya->id);
    // The third quarter, due 20 Oct, 7 days' grace.
    expect($bhavya['period'])->toBe("Oct'26 - Dec'26")
        ->and($bhavya['last_date']->toDateString())->toBe('2026-10-27')
        ->and($bhavya['fine'])->toBe(0.0);
});

it('runs the last instalment to the end of the session', function () {
    $slip = app(FeeDemandSlipService::class)->slips(array_map('intval', ($this->ids)($this->bhavya, 4)))->sole();

    expect($slip['period'])->toBe("Jan'27 - Mar'27");
});

it('gives the earliest day still free of a late fee as the last date', function () {
    $ids = array_map('intval', array_merge(($this->ids)($this->bhavya, 2), ($this->ids)($this->bhavya, 3), ($this->ids)($this->bhavya, 4)));
    $slip = app(FeeDemandSlipService::class)->slips($ids)->sole();

    // July is late already; October's 27th comes before January's.
    expect($slip['last_date']->toDateString())->toBe('2026-10-27')
        ->and($slip['period'])->toBe("Jul'26 - Mar'27");
});

it('leaves out a fee paid since it was ticked', function () {
    $ids = array_map('intval', ($this->ids)($this->bhavya, 1));
    // Paid on time, before any late fee.
    $this->travelTo(Carbon::parse('2026-04-18 10:00:00'));
    app(FeeCollectionService::class)->collect($this->bhavya, 10000, ['on' => '2026-04-18']);
    $this->travelTo(Carbon::parse('2026-08-10 10:00:00'));

    expect(app(FeeDemandSlipService::class)->slips($ids))->toHaveCount(0);
});

it('prints the ticked dues from Fee dues and Fee defaulters as three copies', function (string $screen) {
    Livewire::test($screen)
        ->assertSee('Print demand slip')
        ->call('slipUrl')->assertReturned(null)
        ->set('picked', ($this->ids)($this->aarav, 1))
        // The address the new tab opens; the list stays as it is.
        ->call('slipUrl')->assertNoRedirect()
        ->tap(fn ($page) => expect($page->effects['returns'][0] ?? null)->toContain('/print/'));

    $html = view('pdf.fees.demand-slips', ['slips' => app(FeeDemandSlipService::class)->slips(array_map('intval', ($this->ids)($this->aarav, 1)))])->render();

    // Three copies, with no copy names (owner).
    expect($html)->toContain('Aarav Sharma', 'A101', 'Ramesh Sharma', 'Slip School')
        ->and($html)->not->toContain('copy</')
        ->and(substr_count($html, '<div class="band">Fee demand slip</div>'))->toBe(3)
        ->and($html)->not->toContain('CBSE');
})->with([[FeeDuesReport::class], [FeeDefaultersReport::class]]);

it('ticks every page of the list, and prints one slip a student with all their dues', function (string $screen, int $each) {
    $page = Livewire::test($screen)->call('tickAll');
    $ids = array_map('intval', $page->get('picked'));

    expect($ids)->toHaveCount($each * 2);
    $slips = app(FeeDemandSlipService::class)->slips($ids);
    expect($slips)->toHaveCount(2)
        ->and($slips->map(fn ($s) => count($s['lines']))->all())->toBe([$each, $each]);

    // Only the list as filtered.
    $page->set('search', 'Bhavya')->assertSet('picked', [])->call('tickAll')->assertCount('picked', $each);
})->with([[FeeDuesReport::class, 4], [FeeDefaultersReport::class, 2]]);

it('ticks the rows past the first page too', function () {
    foreach (['Charu' => 'C303', 'Deepa' => 'D404'] as $first => $adm) {
        ($this->bill)($first, $adm);
    }

    Livewire::test(FeeDuesReport::class)
        // 16 rows, 10 on the page.
        ->assertViewHas('rows', fn ($rows) => $rows->total() === 16 && $rows->count() === 10)
        ->call('tickAll')->assertCount('picked', 16)
        // Another page keeps the ticks.
        ->call('gotoPage', 2)->assertCount('picked', 16);
});

it('keeps a long print packed, and opens it as it was', function () {
    $html = '<html><head></head><body>'.str_repeat('<p>Slip ₹ 100</p>', 100000).'</body></html>';
    $url = Pdf::loadHTML($html)->printLater('long.pdf');
    $token = basename(parse_url($url, PHP_URL_PATH));

    expect(strlen(serialize(Cache::get('print-view:'.$token))))->toBeLessThan(100000)
        ->and(PrintablePdf::kept($token)->html())->toBe($html);
});

it('keeps the school header picture once however many slips there are', function () {
    $image = 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('images/sample-letterhead.png')));
    $service = app(FeeDemandSlipService::class);
    $slips = $service->slips($this->lines->pluck('id')->all())->map(fn ($s) => ['letterhead' => ['image' => $image, 'logo' => null, 'name' => 'Slip School', 'lines' => []]] + $s);
    $url = $service->pdf($slips)->printLater('slips.pdf');

    $html = $this->get($url)->assertOk()->getContent();
    expect(substr_count($html, 'data-pv-src="'))->toBe(2 * 3)
        ->and(substr_count($html, substr($image, 22)))->toBe(1);

    // The PDF has the picture itself.
    expect($this->get($url.'?pdf=1')->assertOk()->getContent())->toStartWith('%PDF')->toContain('/Subtype /Image');
});

it('drops the ticks when the list changes', function () {
    Livewire::test(FeeDuesReport::class)
        ->set('picked', ($this->ids)($this->aarav))
        ->set('search', 'Aarav')->assertSet('picked', [])
        ->set('picked', ($this->ids)($this->aarav))
        ->call('pickCard', 'upcoming')->assertSet('picked', []);
});

it('needs its own tick, on by default for the accountant, admin and principal', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'librarian')->value('id')]);
    DB::table('user_abilities')->insert(['user_id' => $user->id, 'ability' => 'reports.fees.dues', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($user)->test(FeeDuesReport::class)
        ->assertDontSee('Print demand slip')->assertDontSee('Select all')
        ->set('picked', ($this->ids)($this->aarav, 1))
        // Refused, so no print view.
        ->call('slipUrl')->assertReturned(null);

    foreach (['accountant', 'admin', 'principal'] as $role) {
        expect(User::factory()->create(['role_id' => Role::where('code', $role)->value('id')])->can('reports.fees.demand-slip'))->toBeTrue();
    }

    // Listed under Fee dues report on Permissions.
    $row = collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', 'reports.fees.demand-slip');
    expect($row)->not->toBeNull()->and($row['label'])->toBe('Print fee demand slip')
        ->and($row['inside'] ?? null)->toBe(collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', 'reports.fees.dues')['label']);
});

it('gives the tick to edited admin, principal and accountant roles only, once', function () {
    $now = now();
    $edited = Role::where('code', 'accountant')->first();
    $edited->update(['abilities_configured_at' => $now]);
    $other = Role::create(['code' => 'office_view', 'name' => 'Office view', 'scope' => 'staff', 'abilities_configured_at' => $now]);

    $migration = require database_path('migrations/2026_12_22_110000_grant_fee_demand_slip.php');
    $migration->up();
    $migration->up();

    $ticks = fn (Role $role) => DB::table('role_abilities')->where('role_id', $role->id)->where('ability', 'reports.fees.demand-slip')->count();
    expect($ticks($edited))->toBe(1)->and($ticks($other))->toBe(0);
});

it('prints a student’s slip from the Actions menu on Student fees -> Fee dues, in a new tab', function () {
    $slip = route('fees.demand-slip', ['student' => $this->aarav->id]);
    Livewire::test(FeeDues::class)
        ->assertSee('Print demand slip')->assertSee('Show lines')
        ->assertSeeHtml('href="'.$slip.'"')->assertSeeHtml('target="_blank"');
    Livewire::test(FeeDues::class)->set('view', 'defaulters')->assertSeeHtml('href="'.$slip.'?late=1"');

    $this->get($slip)->assertOk()->assertSee('Aarav Sharma')->assertSee('id="pv-bar"', false);

    // All dues: every unpaid quarter. Defaulters: only the late ones.
    $all = app(FeeDemandSlipService::class)->slips(array_map('intval', ($this->ids)($this->aarav)))->sole();
    $late = app(FeeDemandSlipService::class)->slips(array_map('intval', ($this->ids)($this->aarav)), lateOnly: true)->sole();
    expect($all['lines'])->toHaveCount(4)->and($late['lines'])->toHaveCount(2);

    // Late only: two quarters on the page, not four.
    $html = $this->get($slip.'?late=1')->assertOk()->getContent();
    expect(substr_count($html, 'Tuition - Instalment'))->toBe(2 * 3);
});

it('shows no Print demand slip in the menu without the tick', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'librarian')->value('id')]);
    DB::table('user_abilities')->insert(['user_id' => $user->id, 'ability' => 'fees.dues', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($user)->test(FeeDues::class)
        ->assertSee('Show lines')->assertDontSee('Print demand slip');
    $this->actingAs($user)->get(route('fees.demand-slip', ['student' => $this->aarav->id]))->assertForbidden();
});

it('prints only the instalments ticked in an open row, and only that student’s', function () {
    [$first, $second] = ($this->ids)($this->aarav);
    $other = ($this->ids)($this->bhavya)[0];

    Livewire::test(FeeDues::class)->call('toggle', $this->aarav->id)
        ->assertSeeHtml('dusk="slip-line-'.$first.'"')->assertSeeHtml('dusk="slip-picked-'.$this->aarav->id.'"');

    $html = $this->get(route('fees.demand-slip', ['student' => $this->aarav->id, 'ids' => $first.','.$second.','.$other]))->assertOk()->getContent();
    // Two instalments, three copies; never the other student's fee.
    expect(substr_count($html, 'Tuition - Instalment'))->toBe(2 * 3)
        ->and($html)->not->toContain('Bhavya');

    $this->get(route('fees.demand-slip', ['student' => $this->aarav->id, 'ids' => $other]))->assertNotFound();
});

it('opens a row on a click and shows paid instalments with a Paid badge and no tick', function () {
    $paid = ($this->ids)($this->bhavya, 1)[0];
    $open = ($this->ids)($this->bhavya, 2)[0];
    $this->travelTo(Carbon::parse('2026-04-18 10:00:00'));
    app(FeeCollectionService::class)->collect($this->bhavya, 10000, ['on' => '2026-04-18']);
    $this->travelTo(Carbon::parse('2026-08-10 10:00:00'));

    Livewire::test(FeeDues::class)
        // The row itself toggles; the name, buttons and menu do not.
        ->assertSeeHtml('$wire.toggle('.$this->bhavya->id.')')
        ->call('toggle', $this->bhavya->id)
        ->assertSeeHtml('dusk="paid-'.$paid.'"')->assertDontSeeHtml('dusk="slip-line-'.$paid.'"')
        ->assertSeeHtml('dusk="slip-line-'.$open.'"')->assertDontSeeHtml('dusk="paid-'.$open.'"');
});
