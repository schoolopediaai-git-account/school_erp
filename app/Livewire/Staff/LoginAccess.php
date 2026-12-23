<?php

namespace App\Livewire\Staff;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ManagesLogin;
use App\Models\Accounts\AccountCompany;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\CompanySetupService;
use App\Services\LoginControlService;
use App\Services\StaffLoginService;
use App\Support\Access\Abilities;
use App\Support\Auth\LoginAccessGuide;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * One member of staff's login, in three tabs:
 *
 *   - Sign-in: give one, change its email or role, reset the password, block
 *     it, say where it may be used from (website, phone app), or take it away;
 *   - Pages: what this one person may open, where it differs from their role;
 *   - Signed in: the browsers and phones using it now, and ending them.
 *
 * Thin (ADR-002) - the rules are StaffLoginService's and LoginControlService's;
 * what every Login access page shares is ManagesLogin.
 *
 * A password is shown on screen once, right after it is set, so the office can
 * read it out or write it down. It is never stored anywhere it can be read back.
 */
class LoginAccess extends Component
{
    use InteractsWithToasts, ManagesLogin;

    public Staff $staff;

    /** @var array{email: string, role_id: string, password: string} */
    public array $form = ['email' => '', 'role_id' => '', 'password' => ''];

    /** @var list<string> the accounts companies ticked for this login (multi-company plan §5.6) */
    public array $companyIds = [];

    public function mount(Staff $staff, LoginControlService $control): void
    {
        $this->staff = $staff;
        $this->fillForm($control);
        $this->tab = in_array($this->tab, $this->tabs(), true) ? $this->tab : 'sign-in';
    }

    protected function loginUser(): ?User
    {
        return $this->staff->user_id ? $this->staff->user()->first() : null;
    }

    protected function firstName(): string
    {
        return (string) $this->staff->first_name;
    }

    private function fillForm(LoginControlService $control): void
    {
        $user = $this->loginUser();

        $this->form = [
            'email' => (string) ($user?->email ?? $this->staff->email),
            'role_id' => (string) ($user?->role_id ?? $this->staff->role_id ?? ''),
            'password' => $user ? '' : $control->suggestPassword(),
        ];
        $this->fillChannels();
        $this->companyIds = $user ? array_map('strval', $user->accountCompanyIds()) : [];
        $this->resetValidation();
    }

    /** The accounts companies this login may open - admin and principal tick them (accounts.companies). */
    public function saveCompanies(CompanySetupService $setup): void
    {
        abort_unless(Gate::allows('accounts.companies'), 403);
        $user = $this->loginUser();
        abort_if($user === null, 404);

        try {
            $setup->setUserCompanies($user, array_map('intval', $this->companyIds));
        } catch (DomainRefusal $e) {
            $this->addError('companyIds', $e->getMessage());

            return;
        }

        $this->toast(__('Saved. :name can open the books of the ticked companies.', ['name' => $this->staff->fullName()]));
    }

    /**
     * The tick list: null when it is not shown (one company only, no login,
     * or the viewer cannot set companies up).
     *
     * @return array{accountCompanies: array<int, string>|null, accountCompaniesAll: bool}
     */
    private function companyTicks(): array
    {
        $user = $this->loginUser();
        $companies = AccountCompany::query()->active()->orderByDesc('is_default')->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);

        if ($user === null || ! Gate::allows('accounts.companies') || $companies->count() < 2) {
            return ['accountCompanies' => null, 'accountCompaniesAll' => false];
        }

        return [
            'accountCompanies' => $companies->mapWithKeys(fn ($c) => [(int) $c->id => (string) $c->name])->all(),
            'accountCompaniesAll' => Abilities::seesEveryCompany($user),
        ];
    }

    public function create(StaffLoginService $logins, LoginControlService $control): void
    {
        $this->validate([
            'form.email' => ['required', 'email', 'max:255'],
            'form.role_id' => ['required', 'integer'],
            'form.password' => ['required', 'string', 'min:8', 'max:72'],
        ], [], ['form.email' => __('email'), 'form.role_id' => __('role'), 'form.password' => __('password')]);

        try {
            $user = $logins->create($this->staff, $this->form['email'], (int) $this->form['role_id'], $this->form['password']);
        } catch (RuntimeException $e) {
            $this->refuse($e);

            return;
        }

        $this->handover = [$user->email, $this->form['password']];
        $this->staff->refresh();
        $this->fillForm($control);
        $this->toast(__(':name can sign in now.', ['name' => $this->staff->fullName()]));
    }

    public function save(StaffLoginService $logins): void
    {
        $this->validate([
            'form.email' => ['required', 'email', 'max:255'],
            'form.role_id' => ['required', 'integer'],
        ], [], ['form.email' => __('email'), 'form.role_id' => __('role')]);

        try {
            $logins->update($this->staff, $this->form['email'], (int) $this->form['role_id']);
        } catch (RuntimeException $e) {
            $this->refuse($e);

            return;
        }

        $this->staff->refresh();
        $this->toast(__('Saved. :name signs in with :email.', ['name' => $this->staff->fullName(), 'email' => $this->staff->user->email]));
    }

    public function revoke(StaffLoginService $logins, LoginControlService $control): void
    {
        $this->confirmingRevoke = false;

        try {
            $logins->revoke($this->staff);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->handover = null;
        $this->tab = 'sign-in';
        $this->staff->refresh();
        $this->fillForm($control);
        $this->toast(__(':name can no longer sign in. Their staff record and the tasks given to them are kept.', ['name' => $this->staff->fullName()]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $this->staff->loadMissing(['photo', 'role']);

        return view('livewire.staff.login-access', $this->loginPanel() + [
            'fullName' => $this->staff->fullName(),
            'roles' => Role::query()->forStaff()->ordered()->pluck('name', 'id')->all(),
        ] + $this->linkedParent() + $this->companyTicks() + $this->guides());
    }

    /**
     * The parent record this login is linked to, when the office linked it
     * on Parents → Login access - then the person can switch to Parent in
     * the phone app - and the children they see as Parent.
     *
     * @return array{linkedParent: ?Guardian, linkedChildren: Collection<int, Student>}
     */
    private function linkedParent(): array
    {
        $user = $this->loginUser();
        $parent = $user ? Guardian::query()->where('user_id', $user->id)->first() : null;

        return [
            'linkedParent' => $parent,
            'linkedChildren' => $parent?->family_id
                ? Student::query()->where('family_id', $parent->family_id)
                    ->with('currentEnrollment.schoolClass', 'currentEnrollment.section')
                    ->orderBy('first_name')->get()
                : collect(),
        ];
    }

    /**
     * The walk-through for the state the page is in, and the one inside the
     * remove-login dialog (LoginAccessGuide).
     *
     * @return array{guide: list<array{target?: string, title: string, body: string}>, guideId: string, removeGuide: list<array{target?: string, title: string, body: string}>, removeGuideId: string}
     */
    private function guides(): array
    {
        $guides = new LoginAccessGuide('staff');
        $user = $this->loginUser();
        $hasLogin = $user !== null;

        return [
            'guide' => $guides->steps($this->tab, $hasLogin, $user?->id === auth()->id()),
            'guideId' => $guides->id($this->tab, $hasLogin),
            'removeGuide' => $guides->remove(),
            'removeGuideId' => $guides->removeId(),
        ];
    }
}
