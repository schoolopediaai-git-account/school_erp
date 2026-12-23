<?php

use App\Livewire\Accounts\Companies;
use App\Models\AcademicSession;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\FeeChart;
use App\Models\FeeReceipt;
use App\Models\Lookup;
use App\Models\Student;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Access\RoleAbilities;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts › Setup › Companies (multi-company plan §3.1, §4.1, §5, §6):
| making and changing companies, the default, switching off, and the
| school's own settings - admin and principal only.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
    app(RoleAbilities::class)->forget();

    $board = fn (string $code) => (int) Lookup::query()->where('school_id', 0)->where('type', 'board')->where('code', $code)->value('id');
    $this->cbse = $board('CBSE');
    $this->rbse = $board('STATE');
});

it('opens for admin and principal, and refuses the accountant on the screen and in the component', function () {
    $this->get(route('accounts.companies'))->assertOk()->assertSee('Companies')->assertSee('Test School');

    $this->actingAs($this->userWithRole('principal'))->get(route('accounts.companies'))->assertOk();

    $accountant = $this->userWithRole('accountant');
    $this->actingAs($accountant)->get(route('accounts.companies'))->assertForbidden();
    Livewire::actingAs($accountant)->test(Companies::class)->assertForbidden();
});

it('makes a company with its own books and the school chart', function () {
    Livewire::test(Companies::class)
        ->call('add')
        ->assertSet('drawer', 'form')
        ->set('form.name', 'St Joseph RBSE')
        ->set('form.short_name', 'RB')
        ->set('form.phone', '98765 43210')
        ->set('form.pan', 'abcde1234f')
        ->set('form.own_letterhead', true)
        ->call('saveCompany')
        ->assertHasNoErrors()
        ->assertSet('drawer', null)
        ->assertSee('St Joseph RBSE');

    $company = AccountCompany::query()->where('name', 'St Joseph RBSE')->sole();

    expect($company->short_name)->toBe('RB')
        ->and($company->phone)->toBe('9876543210')
        ->and($company->pan)->toBe('ABCDE1234F')
        ->and($company->own_letterhead)->toBeTrue()
        ->and($company->is_default)->toBeFalse()
        ->and($company->chart)->toBe('school');

    // Its own Cash, not the default company's.
    $cash = $this->inCompany($company, fn () => $this->ledger('cash'));
    expect($cash->company_id)->toBe($company->id);
});

it('asks for the prefix of an own receipt series, a valid PAN and a free name', function () {
    Livewire::test(Companies::class)
        ->call('add')
        ->set('form.name', 'Test School')
        ->set('form.receipt_series', 'own')
        ->set('form.pan', 'NOTAPAN')
        ->call('saveCompany')
        ->assertHasErrors(['form.receipt_prefix', 'form.pan']);

    Livewire::test(Companies::class)
        ->call('add')
        ->set('form.name', 'Test School')
        ->call('saveCompany')
        ->assertHasErrors(['form.name']);

    expect(AccountCompany::query()->count())->toBe(1);
});

it('edits a company; the chart it was given stays', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB', 'chart' => 'tally']);

    Livewire::test(Companies::class)
        ->call('edit', $b->id)
        ->assertSet('form.name', 'RBSE School')
        ->set('form.name', 'RBSE Wing')
        ->set('form.chart', 'school')
        ->set('form.receipt_series', 'own')
        ->set('form.receipt_prefix', 'RB/')
        ->call('saveCompany')
        ->assertHasNoErrors();

    $b->refresh();
    expect($b->name)->toBe('RBSE Wing')
        ->and($b->chart)->toBe('tally')
        ->and($b->receipt_series)->toBe('own')
        ->and($b->receipt_prefix)->toBe('RB/');
});

it('never switches the default off, switches another off with its vouchers kept, and moves the default', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    $voucher = $this->inCompany($b, fn () => $this->posting->expense($this->ledger('water')->id, '500', $this->ledger('cash')->id, '2026-09-10'));

    // The default has no Switch off button, and the service refuses it anyway.
    Livewire::test(Companies::class)
        ->call('ask', 'deactivate', $this->company->id)
        ->call('confirmAsk')
        ->assertDispatched('toast');
    expect($this->company->refresh()->is_active)->toBeTrue();

    Livewire::test(Companies::class)
        ->call('ask', 'deactivate', $b->id)
        ->assertSee('Switch RBSE School off?')
        ->assertSee('Its books and its 1 vouchers stay')
        ->call('confirmAsk');

    expect($b->refresh()->is_active)->toBeFalse()
        ->and(AccountCompany::query()->whereKey($b->id)->exists())->toBeTrue()
        // scope-exempt: the test reads company B's voucher from the default company.
        ->and(Voucher::query()->withoutGlobalScope('company')->whereKey($voucher->id)->exists())->toBeTrue();

    // Switched off: it cannot be the default until switched on.
    Livewire::test(Companies::class)->call('ask', 'default', $b->id)->call('confirmAsk');
    expect($b->refresh()->is_default)->toBeFalse();

    Livewire::test(Companies::class)->call('ask', 'activate', $b->id)->call('confirmAsk');
    Livewire::test(Companies::class)->call('ask', 'default', $b->id)->call('confirmAsk');

    expect($b->refresh()->is_default)->toBeTrue()
        ->and($this->company->refresh()->is_default)->toBeFalse()
        ->and(AccountCompany::query()->where('is_default', true)->count())->toBe(1);
});

it('saves the school settings and the board map, and warns about students with no company', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    $cbseKid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => $this->cbse, 'category_code' => 'GEN']);
    $rbseKid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => $this->rbse, 'category_code' => 'GEN']);

    // Nothing mapped yet: both students fall to the default company.
    Livewire::test(Companies::class)->assertSee('2 students have no company yet');

    Livewire::test(Companies::class)
        ->set('boardMap.'.$this->cbse, (string) $this->company->id)
        ->set('boardMap.'.$this->rbse, (string) $b->id)
        ->set('settings.board_rule', 'move')
        ->set('settings.cashier_scope', 'own')
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertDontSee('have no company yet');

    app(SchoolContext::class)->forget();
    $school = app(SchoolContext::class)->school();
    $resolver = app(StudentCompanyResolver::class);

    expect($school->accounts_company_by)->toBe('board')
        ->and($school->board_change_rule)->toBe('move')
        ->and($school->cashier_scope)->toBe('own')
        ->and($resolver->companyIdFor($cbseKid))->toBe($this->company->id)
        ->and($resolver->companyIdFor($rbseKid))->toBe($b->id);

    // By fee chart: the chart map is kept on its own.
    $chart = FeeChart::create(['name' => 'RBSE fees', 'sort_order' => 1]);
    Livewire::test(Companies::class)
        ->set('settings.by', 'fee_chart')
        ->assertSee('RBSE fees')
        ->set('chartMap.'.$chart->id, (string) $b->id)
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect(DB::table('account_company_fee_charts')->where('fee_chart_id', $chart->id)->value('company_id'))->toBe($b->id)
        ->and(app(StudentCompanyResolver::class)->mode())->toBe('fee_chart');
});

it('refuses a map to a company that is not the school’s', function () {
    Livewire::test(Companies::class)
        ->set('boardMap.'.$this->cbse, '999999')
        ->call('saveSettings')
        ->assertHasErrors(['settings.boards']);
});

it('lists every company with its voucher count, whatever company is open', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    $this->inCompany($b, fn () => $this->posting->expense($this->ledger('water')->id, '10', $this->ledger('cash')->id, '2026-09-10'));
    $this->inCompany($b, fn () => $this->posting->expense($this->ledger('water')->id, '20', $this->ledger('cash')->id, '2026-09-11'));
    app(AccountsContext::class)->forget();

    $html = Livewire::test(Companies::class)->html();

    expect($html)->toContain('RBSE School')->toContain('Default')
        ->and(Ledger::query()->count())->toBeGreaterThan(0);
    expect(preg_match('/company-row-'.$b->id.'.*?>\s*2\s*</s', $html))->toBe(1);
});

it('refuses a new receipt series once the company has a receipt this session', function () {
    $b = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);
    app(AccountCompanyService::class)->assignBoards($b, [$this->rbse]);
    $kid = Student::factory()->create(['school_id' => $this->school->id, 'board_id' => $this->rbse, 'category_code' => 'GEN']);

    // No receipt yet: the series may change.
    Livewire::test(Companies::class)->call('edit', $b->id)
        ->set('form.receipt_series', 'own')->set('form.receipt_prefix', 'RB/')
        ->call('saveCompany')->assertHasNoErrors();

    FeeReceipt::query()->create([
        'school_id' => $this->school->id,
        'academic_session_id' => AcademicSession::query()->value('id'),
        'student_id' => $kid->id, 'receipt_no' => 'RB/2026-27/00001', 'receipt_date' => '2026-10-02',
        'mode_id' => Lookup::query()->where('type', 'payment_mode')->where('code', 'CASH')->value('id'),
        'total_amount' => '100.00', 'status' => 'ISSUED',
    ]);
    app(AccountsContext::class)->forget();

    Livewire::test(Companies::class)->call('edit', $b->id)
        ->set('form.receipt_prefix', 'RJ/')
        ->call('saveCompany')->assertHasErrors(['form.receipt_series']);
    expect($b->refresh()->receipt_prefix)->toBe('RB/');

    // Other fields still save.
    Livewire::test(Companies::class)->call('edit', $b->id)
        ->set('form.address', 'Ajmer')
        ->call('saveCompany')->assertHasNoErrors();
    expect($b->refresh()->address)->toBe('Ajmer');
});
