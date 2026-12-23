<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Voucher;
use App\Models\FeeChart;
use App\Models\Lookup;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\CompanySetupService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Services\ReceiptSeries;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\PrintImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Accounts › Setup › Companies (multi-company plan §3.1, §4.1, §5, §6): the
 * companies that keep separate books inside the school, and the school's
 * own multi-company settings - how a student's company is decided, what a
 * board change does, and whose fees a cashier takes.
 *
 * Thin (ADR-002): AccountCompanyService makes and changes a company,
 * CompanySetupService keeps the settings. Admin and principal only
 * (accounts.companies). Not tied to the open company: it lists them all, so
 * it does not follow the user's company (UsesAccountsCompany).
 */
class Companies extends Component
{
    use InteractsWithToasts;
    use WithFileUploads;

    /** null: the list; 'form': the add / edit drawer. */
    public ?string $drawer = null;

    public ?int $companyId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var TemporaryUploadedFile|null */
    public $logo = null;

    /** 'default' or 'deactivate', with the company it is about. */
    public ?string $asking = null;

    public ?int $askingId = null;

    /** @var array{by: string, board_rule: string, cashier_scope: string} */
    public array $settings = ['by' => 'board', 'board_rule' => 'forward', 'cashier_scope' => 'all'];

    /** @var array<int|string, string> board lookup id => company id ('' = none) */
    public array $boardMap = [];

    /** @var array<int|string, string> fee chart id => company id ('' = none) */
    public array $chartMap = [];

    public function mount(CompanySetupService $setup): void
    {
        abort_unless(Gate::allows('accounts.companies'), 403);

        $this->fillSettings($setup);
    }

    private function fillSettings(CompanySetupService $setup): void
    {
        $s = $setup->settings();
        $this->settings = ['by' => $s['by'], 'board_rule' => $s['board_rule'], 'cashier_scope' => $s['cashier_scope']];

        $this->boardMap = [];
        foreach (array_keys($this->boards()) as $id) {
            $this->boardMap[$id] = isset($s['boards'][$id]) ? (string) $s['boards'][$id] : '';
        }

        $this->chartMap = [];
        foreach (array_keys($this->charts()) as $id) {
            $this->chartMap[$id] = isset($s['charts'][$id]) ? (string) $s['charts'][$id] : '';
        }
    }

    // ------------------------------------------------------------ the drawer

    #[Can('accounts.companies:edit')]
    public function add(): void
    {
        $this->resetValidation();
        $this->companyId = null;
        $this->logo = null;
        $this->form = [
            'name' => '', 'short_name' => '', 'kind_code' => 'SCHOOL', 'address' => '', 'phone' => '', 'email' => '',
            'pan' => '', 'registration_no' => '', 'reg_12a' => '', 'reg_80g' => '', 'books_from' => '',
            'chart' => AccountCompany::CHART_SCHOOL, 'receipt_series' => AccountCompany::SERIES_SHARED,
            'receipt_prefix' => '', 'own_letterhead' => false,
        ];
        $this->drawer = 'form';
    }

    #[Can('accounts.companies:edit')]
    public function edit(int $id): void
    {
        $company = AccountCompany::query()->findOrFail($id);

        $this->resetValidation();
        $this->companyId = $company->id;
        $this->logo = null;
        $this->form = [
            'name' => (string) $company->name,
            'short_name' => (string) $company->short_name,
            'kind_code' => (string) ($company->kind_code ?? ''),
            'address' => (string) $company->address,
            'phone' => (string) $company->phone,
            'email' => (string) $company->email,
            'pan' => (string) $company->pan,
            'registration_no' => (string) $company->registration_no,
            'reg_12a' => (string) $company->reg_12a,
            'reg_80g' => (string) $company->reg_80g,
            'books_from' => $company->books_from?->format('Y-m-d') ?? '',
            'chart' => (string) $company->chart,
            'receipt_series' => (string) $company->receipt_series,
            'receipt_prefix' => (string) $company->receipt_prefix,
            'own_letterhead' => (bool) $company->own_letterhead,
        ];
        $this->drawer = 'form';
    }

    public function close(): void
    {
        $this->drawer = null;
        $this->companyId = null;
        $this->logo = null;
        $this->resetValidation();
    }

    #[Can('accounts.companies:edit')]
    public function saveCompany(AccountCompanyService $companies, CompanySetupService $setup, LookupCatalogue $lookups): void
    {
        $this->form['phone'] = preg_replace('/\D+/', '', (string) ($this->form['phone'] ?? '')) ?? '';
        $this->form['pan'] = strtoupper(trim((string) ($this->form['pan'] ?? '')));

        $this->validate([
            'form.name' => ['required', 'string', 'max:150'],
            'form.short_name' => ['nullable', 'string', 'max:30'],
            'form.kind_code' => ['nullable', 'string', 'in:'.implode(',', array_keys($lookups->options('account_company_kind')))],
            'form.address' => ['nullable', 'string', 'max:500'],
            'form.phone' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'form.email' => ['nullable', 'email', 'max:150'],
            'form.pan' => ['nullable', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'],
            'form.registration_no' => ['nullable', 'string', 'max:60'],
            'form.reg_12a' => ['nullable', 'string', 'max:60'],
            'form.reg_80g' => ['nullable', 'string', 'max:60'],
            'form.books_from' => ['nullable', 'date_format:Y-m-d'],
            'form.chart' => ['required', 'in:'.AccountCompany::CHART_SCHOOL.','.AccountCompany::CHART_TALLY],
            'form.receipt_series' => ['required', 'in:'.AccountCompany::SERIES_SHARED.','.AccountCompany::SERIES_OWN],
            'form.receipt_prefix' => ['nullable', 'required_if:form.receipt_series,'.AccountCompany::SERIES_OWN, 'string', 'max:10', 'regex:/^[A-Za-z0-9\/\-]+$/'],
            'form.own_letterhead' => ['boolean'],
            'logo' => ['nullable', 'image', 'max:2048'],
        ], [
            'form.phone.regex' => __('Type the 10-digit mobile number.'),
            'form.pan.regex' => __('A PAN is 5 letters, 4 digits and a letter, like ABCDE1234F.'),
            'form.receipt_prefix.required_if' => __('Type the prefix the company’s own receipts start with, like CB/.'),
            'form.receipt_prefix.regex' => __('Use letters, digits, / or - only.'),
            'logo.max' => __('The logo must be under 2 MB.'),
        ], [
            'form.name' => __('name'), 'form.short_name' => __('short name'), 'form.kind_code' => __('kind'), 'form.books_from' => __('books from'),
            'form.receipt_prefix' => __('receipt prefix'), 'form.reg_12a' => __('12A registration'), 'form.reg_80g' => __('80G registration'),
        ]);

        $data = collect($this->form)->except(['kind_code', 'chart'])->all();
        $data['kind_id'] = $this->form['kind_code'] !== '' ? $lookups->find('account_company_kind', (string) $this->form['kind_code']) : null;
        $data['books_from'] = $this->form['books_from'] !== '' ? $this->form['books_from'] : null;
        $data['own_letterhead'] = (bool) $this->form['own_letterhead'];
        if ($data['receipt_series'] === AccountCompany::SERIES_SHARED) {
            $data['receipt_prefix'] = '';
        }

        // A change of receipt series only while the company has no fee or
        // LWTC receipt in the working session (ReceiptSeries, plan §5.1).
        if ($this->companyId !== null) {
            $current = AccountCompany::query()->findOrFail($this->companyId);
            $newPrefix = $data['receipt_series'] === AccountCompany::SERIES_OWN ? (string) $data['receipt_prefix'] : '';
            $series = app(ReceiptSeries::class);

            if (($current->receipt_series !== $data['receipt_series'] || (string) $current->receipt_prefix !== $newPrefix)
                && ! $series->canChangeNow($current)) {
                $this->addError('form.receipt_series', $series->whyNot($current) ?? __('The receipt series cannot be changed now.'));

                return;
            }
        }

        try {
            if ($this->companyId === null) {
                $company = $companies->create($data + ['chart' => $this->form['chart']]);
            } else {
                $company = $companies->update(AccountCompany::query()->findOrFail($this->companyId), $data);
            }
        } catch (DomainRefusal $e) {
            $this->addError('form.'.($e->field ?? 'name'), $e->getMessage());

            return;
        }

        if ($this->logo instanceof TemporaryUploadedFile) {
            $old = $company->logo_path;
            $path = $this->logo->store('account-companies/'.$company->id, 'local');
            $companies->update($company, ['logo_path' => $path]);
            if ($old && $old !== $path) {
                Storage::disk('local')->delete($old);
            }
        }

        $setup->forgetAll();
        $this->toast($this->companyId === null
            ? __(':name is made, with its own books.', ['name' => $company->name])
            : __(':name is saved.', ['name' => $company->name]));
        $this->close();
        $this->fillSettings($setup);
    }

    // ------------------------------------------------ default / switch off

    #[Can('accounts.companies:edit')]
    public function ask(string $what, int $id): void
    {
        abort_unless(in_array($what, ['default', 'deactivate', 'activate'], true), 404);
        AccountCompany::query()->findOrFail($id);

        $this->asking = $what;
        $this->askingId = $id;
    }

    public function cancelAsk(): void
    {
        $this->asking = null;
        $this->askingId = null;
    }

    #[Can('accounts.companies:edit')]
    public function confirmAsk(AccountCompanyService $companies, CompanySetupService $setup): void
    {
        $company = AccountCompany::query()->findOrFail((int) $this->askingId);
        $what = $this->asking;
        $this->cancelAsk();

        try {
            match ($what) {
                'default' => $companies->setDefault($company),
                'deactivate' => $companies->deactivate($company),
                'activate' => $companies->update($company, ['is_active' => true]),
                default => abort(404),
            };
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $setup->forgetAll();
        $this->toast(match ($what) {
            'default' => __(':name is now the default company.', ['name' => $company->name]),
            'deactivate' => __(':name is switched off. Its books stay; nothing new goes into it.', ['name' => $company->name]),
            default => __(':name is switched on again.', ['name' => $company->name]),
        });
    }

    // ------------------------------------------------------ school settings

    #[Can('accounts.companies:edit')]
    public function saveSettings(CompanySetupService $setup): void
    {
        try {
            $setup->save(
                (string) $this->settings['by'],
                (string) $this->settings['board_rule'],
                (string) $this->settings['cashier_scope'],
                $this->boardMap,
                $this->chartMap,
            );
        } catch (DomainRefusal $e) {
            $this->addError('settings.'.($e->field ?? 'by'), $e->getMessage());

            return;
        }

        $this->resetValidation();
        $this->fillSettings($setup);
        $this->toast(__('School settings for Accounts are saved.'));
    }

    // ------------------------------------------------------------- reading

    /** @return array<int, string> board lookup id => name: the school's boards, and any a student is on. */
    private function boards(): array
    {
        $school = app(SchoolContext::class)->school();
        $ids = $school?->offeredBoardIds() ?? [];
        $used = DB::table('students')->where('school_id', $school->id ?? 0)->whereNull('deleted_at')
            ->whereNotNull('board_id')->distinct()->pluck('board_id')->map(fn ($id) => (int) $id)->all();

        return Lookup::query()->where('type', 'board')->whereIn('id', array_values(array_unique([...$ids, ...$used])))
            ->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /** @return array<int, string> fee chart id => name */
    private function charts(): array
    {
        return FeeChart::query()->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    #[Layout('components.layouts.app')]
    public function render(StudentCompanyResolver $resolver, LookupCatalogue $lookups)
    {
        $companies = AccountCompany::query()
            ->orderByDesc('is_default')->orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')
            ->get();

        // scope-exempt: every company's voucher count, for the list; the school scope stays on.
        $vouchers = Voucher::query()->withoutGlobalScope('company')
            ->selectRaw('company_id, COUNT(*) as n')->groupBy('company_id')
            ->pluck('n', 'company_id')->map(fn ($n) => (int) $n)->all();

        $editing = $this->companyId !== null ? $companies->firstWhere('id', $this->companyId) : null;

        $active = $companies->where('is_active', true);

        return view('livewire.accounts.companies', [
            'companies' => $companies,
            'vouchers' => $vouchers,
            'kinds' => $lookups->options('account_company_kind'),
            'companyOptions' => $active->mapWithKeys(fn (AccountCompany $c) => [(string) $c->id => $c->name])->all(),
            'boards' => $this->boards(),
            'charts' => $this->charts(),
            'unmapped' => $active->count() > 1 ? $resolver->unmappedCount() : 0,
            'editing' => $editing,
            'editingLogo' => $editing?->logo_path ? PrintImage::png('local', $editing->logo_path, 200) : null,
            'askingCompany' => $this->askingId !== null ? $companies->firstWhere('id', $this->askingId) : null,
        ])->title(__('Companies'));
    }
}
