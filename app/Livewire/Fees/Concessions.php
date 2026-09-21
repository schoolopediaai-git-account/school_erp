<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeHead;
use App\Models\Student;
use App\Services\FeeConcessionService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Concessions: the rules, who has them, and what they cost (M08-25).
 *
 * Two tabs, because they are two jobs. **Rules** is set up once a year by the
 * office. **Register** is the working list - who has what, what is waiting for
 * approval, and the total the school is giving up, which is the number
 * trustees ask for at audit and the one the legacy system could never produce.
 *
 * Granting never touches the ledger from here. It records a decision; the
 * calculation service posts the entries, and reverses them if the decision is
 * taken back.
 */
class Concessions extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $tab = 'register';

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    /** How many grants a page holds. The register is read, not scrolled. */
    public int $perPage = 25;

    /** The rule being added or edited. */
    public array $form = [
        'code' => '', 'name' => '', 'amount' => '', 'cap_amount' => '',
        'reason_code' => 'SIBLING', 'requires_approval' => true, 'head_ids' => [],
    ];

    public ?int $editingId = null;

    public bool $showForm = false;

    /** Granting: who, which rule, from when. */
    public string $grantSearch = '';

    public ?int $grantStudentId = null;

    public ?int $grantConcessionId = null;

    public string $grantFrom = '';

    public string $grantReason = '';

    public bool $showGrant = false;

    /** The grant being revoked, and why. */
    public ?int $revokingId = null;

    public string $revokeReason = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $session = app(SchoolContext::class)->session();
        $this->grantFrom = $session?->starts_on?->toDateString() ?? now()->toDateString();
    }

    /**
     * Narrowing the register puts you back on page one.
     *
     * Without this, searching a name from page four asks for page four of two
     * results and the screen goes blank, which reads as "no such student".
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    // --------------------------------------------------------------- rules

    public function newRule(): void
    {
        $this->editingId = null;
        $this->form = [
            'code' => '', 'name' => '', 'amount' => '', 'cap_amount' => '',
            'reason_code' => 'SIBLING', 'requires_approval' => true, 'head_ids' => [],
        ];
        $this->showForm = true;
        $this->resetValidation();
    }

    public function editRule(int $id): void
    {
        $rule = FeeConcession::with('heads')->findOrFail($id);

        $this->editingId = $rule->id;
        $this->form = [
            'code' => $rule->code,
            'name' => $rule->name,
            'amount' => (string) (float) $rule->amount,
            'cap_amount' => $rule->cap_amount !== null ? (string) (float) $rule->cap_amount : '',
            'reason_code' => $rule->reason_code,
            'requires_approval' => (bool) $rule->requires_approval,
            'head_ids' => $rule->heads->pluck('id')->all(),
        ];
        $this->showForm = true;
        $this->resetValidation();
    }

    public function saveRule(): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        $this->validate([
            'form.code' => ['required', 'string', 'max:20'],
            'form.name' => ['required', 'string', 'max:80'],
            'form.amount' => ['required', 'numeric', 'min:1'],
            'form.reason_code' => ['required', 'string'],
        ], attributes: [
            'form.code' => __('code'), 'form.name' => __('name'),
            'form.amount' => __('amount'), 'form.reason_code' => __('reason'),
        ]);

        $this->guard(function () {
            app(FeeConcessionService::class)->save(
                $this->form,
                $this->editingId ? FeeConcession::find($this->editingId) : null,
            );

            $this->showForm = false;
            $this->editingId = null;
            $this->toast(__('Concession saved.'));
        });
    }

    public function retireRule(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        app(FeeConcessionService::class)->retire(FeeConcession::findOrFail($id));
        $this->toast(__('Concession retired. Grants already given keep working until they are revoked.'));
    }

    // -------------------------------------------------------------- grants

    public function openGrant(): void
    {
        $this->showGrant = true;
        $this->reset(['grantSearch', 'grantStudentId', 'grantConcessionId', 'grantReason']);
        $this->resetValidation();
    }

    public function chooseStudent(int $id): void
    {
        $this->grantStudentId = $id;
        $this->grantSearch = '';
    }

    public function grant(): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        $this->validate([
            'grantStudentId' => ['required', 'integer'],
            'grantConcessionId' => ['required', 'integer'],
            'grantFrom' => ['required', 'date'],
        ], messages: [
            'grantStudentId.required' => __('Pick a student.'),
            'grantConcessionId.required' => __('Pick a concession.'),
        ]);

        $this->guard(function () {
            $grant = app(FeeConcessionService::class)->grant(
                Student::findOrFail($this->grantStudentId),
                FeeConcession::findOrFail($this->grantConcessionId),
                $this->grantFrom,
                reason: $this->grantReason ?: null,
            );

            $this->showGrant = false;
            $this->tab = 'register';

            $this->toast($grant->status === FeeConcessionGrant::PENDING
                ? __('Granted — waiting for approval.')
                : __('Concession granted and applied.'));
        });
    }

    public function approve(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.concession.approve'), 403);

        $this->guard(function () use ($id) {
            app(FeeConcessionService::class)->approve(FeeConcessionGrant::findOrFail($id));
            $this->toast(__('Approved and applied to what is already billed.'));
        });
    }

    public function startRevoke(int $id): void
    {
        $this->revokingId = $id;
        $this->revokeReason = '';
        $this->resetValidation();
    }

    public function revoke(): void
    {
        abort_unless(auth()->user()?->can('fees.concession'), 403);

        $this->validate(
            ['revokeReason' => ['required', 'string', 'min:3', 'max:200']],
            attributes: ['revokeReason' => __('reason')],
        );

        $this->guard(function () {
            app(FeeConcessionService::class)->revoke(
                FeeConcessionGrant::findOrFail($this->revokingId),
                $this->revokeReason,
            );

            $this->revokingId = null;
            $this->revokeReason = '';
            $this->toast(__('Concession revoked, and what it had given is reversed.'));
        });
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $register = app(FeeConcessionService::class)->register([
            'search' => $this->search ?: null,
            'status' => $this->status ?: null,
        ], perPage: max(10, min(100, $this->perPage)));

        return view('livewire.fees.concessions', [
            'rules' => FeeConcession::with(['reason', 'heads'])->orderBy('name')->get(),
            'register' => $register,
            'reasons' => app(LookupCatalogue::class)->options('concession_reason'),
            'heads' => FeeHead::where('is_active', true)->orderBy('sort_order')->get(),
            'matches' => $this->studentMatches(),
            'grantStudent' => $this->grantStudentId ? Student::find($this->grantStudentId) : null,
            'statuses' => [
                FeeConcessionGrant::PENDING => __('Waiting for approval'),
                FeeConcessionGrant::ACTIVE => __('In force'),
                FeeConcessionGrant::REVOKED => __('Revoked'),
            ],
        ]);
    }

    // -------------------------------------------------------------- internal

    private function studentMatches()
    {
        if (mb_strlen(trim($this->grantSearch)) < 2) {
            return collect();
        }

        $term = '%'.trim($this->grantSearch).'%';

        return Student::query()
            ->where(fn ($q) => $q->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('admission_no', 'like', $term))
            ->orderBy('first_name')
            ->limit(10)
            ->get();
    }

    private function guard(callable $work): void
    {
        try {
            $work();
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }
}
