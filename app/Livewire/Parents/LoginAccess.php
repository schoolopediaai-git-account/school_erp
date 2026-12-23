<?php

namespace App\Livewire\Parents;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ManagesLogin;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\User;
use App\Services\GuardianLoginService;
use App\Services\LoginControlService;
use App\Support\Auth\DefaultPassword;
use App\Support\Auth\LoginAccessGuide;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * A family's parent logins (Parents -> Login access): the father's and the
 * mother's, each on their own - give one, change it, block it, choose its
 * pages, see where it is signed in, take it away.
 *
 * Whatever pages a parent is given, they see only their own children on them
 * (Support\Access\ParentScope) - every child of this Parent ID.
 *
 * Thin (ADR-002): the rules are GuardianLoginService's and
 * LoginControlService's; what every Login access page shares is ManagesLogin.
 */
class LoginAccess extends Component
{
    use InteractsWithToasts, ManagesLogin;

    public Family $family;

    /** Which parent of the family, in the URL so a link opens on them. */
    #[Url(as: 'parent')]
    public ?int $guardianId = null;

    /** @var array{email: string, password: string} */
    public array $form = ['email' => '', 'password' => ''];

    /** The "link to staff login" confirm box is open. */
    public bool $confirmingLink = false;

    /** The "unlink staff login" confirm box is open. */
    public bool $confirmingUnlink = false;

    public function mount(Family $family, LoginControlService $control): void
    {
        $this->family = $family;

        if (! $this->guardian()) {
            // The first parent with a login, else the first parent.
            $parents = $this->parents();
            $this->guardianId = ($parents->firstWhere('user_id', '!=', null) ?? $parents->first())?->id;
        }

        $this->fillForm($control);
        $this->tab = in_array($this->tab, $this->tabs(), true) ? $this->tab : 'sign-in';
    }

    /** @return Collection<int, Guardian> the family's parents, father first */
    private function parents()
    {
        return $this->family->guardians()->with('user')->get()
            ->sortBy(fn (Guardian $g) => [$g->relationship === 'FATHER' ? 0 : ($g->relationship === 'MOTHER' ? 1 : 2), $g->id])
            ->values();
    }

    private function guardian(): ?Guardian
    {
        return $this->guardianId ? $this->family->guardians()->find($this->guardianId) : null;
    }

    public function pickParent(int $id, LoginControlService $control): void
    {
        abort_unless($this->family->guardians()->whereKey($id)->exists(), 404);

        $this->guardianId = $id;
        $this->reset(['handover', 'resetting', 'blocking', 'blockReason', 'confirmingRevoke', 'confirmingLink', 'confirmingUnlink']);
        $this->tab = 'sign-in';
        $this->fillForm($control);
    }

    protected function loginUser(): ?User
    {
        $guardian = $this->guardian();

        return $guardian?->user_id ? $guardian->user()->first() : null;
    }

    /**
     * Every action of the shared login panel (password, block, pages, sign
     * out) goes through here. A member of staff's own login, linked to this
     * parent, is managed on Staff -> Login access only - never from here.
     */
    protected function requireLogin(): User
    {
        $user = $this->loginUser() ?? abort(404);

        abort_if($user->staff()->exists(), 403, __('This is a staff login. Change it on Staff → Login access.'));

        return $user;
    }

    protected function firstName(): string
    {
        return (string) str($this->guardian()?->name ?? __('This parent'))->before(' ');
    }

    private function fillForm(LoginControlService $control): void
    {
        $user = $this->loginUser();

        $this->form = [
            'email' => (string) ($user?->email ?? $this->guardian()?->email),
            // A parent starts with the staff's shared first password and
            // chooses their own at the first sign-in. "Suggest" still gives
            // a random one instead.
            'password' => $user ? '' : DefaultPassword::value(),
        ];
        $this->fillChannels();
        $this->resetValidation();
    }

    /** A reset starts from the shared first password too, as a new login does. */
    public function openReset(LoginControlService $logins): void
    {
        $this->resetting = true;
        $this->newPassword = DefaultPassword::value();
        $this->resetValidation();
    }

    public function create(GuardianLoginService $logins, LoginControlService $control): void
    {
        $guardian = $this->guardian() ?? abort(404);

        $this->validate([
            'form.email' => ['required', 'email', 'max:255'],
            'form.password' => ['required', 'string', 'min:8', 'max:72'],
        ], [], ['form.email' => __('email'), 'form.password' => __('password')]);

        // The email is a member of staff's own login: the page offers to
        // link it instead (the note under the form), never "already used".
        if ($logins->staffLoginWithEmail($this->form['email'])) {
            return;
        }

        try {
            $user = $logins->create($guardian, $this->form['email'], $this->form['password']);
        } catch (RuntimeException $e) {
            $this->refuse($e);

            return;
        }

        $this->handover = [$user->email, $this->form['password']];
        $this->fillForm($control);
        $this->toast(__(':name can sign in now, and sees only this family’s children.', ['name' => $guardian->name]));
    }

    public function save(GuardianLoginService $logins): void
    {
        $guardian = $this->guardian() ?? abort(404);

        $this->validate(['form.email' => ['required', 'email', 'max:255']], [], ['form.email' => __('email')]);

        try {
            $user = $logins->update($guardian, $this->form['email']);
        } catch (RuntimeException $e) {
            $this->refuse($e);

            return;
        }

        $this->toast(__('Saved. :name signs in with :email.', ['name' => $guardian->name, 'email' => $user->email]));
    }

    /**
     * Link the staff login that uses the typed email to this parent, so the
     * staff member can switch to Parent in the phone app. No new login and
     * no password change.
     */
    public function linkStaff(GuardianLoginService $logins, LoginControlService $control): void
    {
        $this->authorize('parents.logins');
        $this->confirmingLink = false;
        $guardian = $this->guardian() ?? abort(404);
        $staffLogin = $logins->staffLoginWithEmail($this->form['email']);

        if (! $staffLogin) {
            $this->addError('form.email', __('No staff login uses this email.'));

            return;
        }

        try {
            $logins->linkStaff($guardian, $staffLogin);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->handover = null;
        $this->tab = 'sign-in';
        $this->fillForm($control);
        $this->toast(__('Linked. :staff can now switch to Parent in the phone app and see only this family’s children.', ['staff' => $staffLogin->name]));
    }

    /** Unlink a staff login from this parent. The staff login itself is not touched. */
    public function unlinkStaff(GuardianLoginService $logins, LoginControlService $control): void
    {
        $this->authorize('parents.logins');
        $this->confirmingUnlink = false;
        $guardian = $this->guardian() ?? abort(404);

        abort_unless($logins->isStaffLogin($guardian), 404);

        try {
            $logins->revoke($guardian);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->tab = 'sign-in';
        $this->fillForm($control);
        $this->toast(__('Unlinked. The staff login is unchanged; it can no longer switch to Parent for this family.'));
    }

    public function revoke(GuardianLoginService $logins, LoginControlService $control): void
    {
        $guardian = $this->guardian() ?? abort(404);
        $this->confirmingRevoke = false;

        // A staff login is unlinked (unlinkStaff), never removed from here.
        abort_if($logins->isStaffLogin($guardian), 403, __('This is a staff login. Unlink it instead.'));

        try {
            $logins->revoke($guardian);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->handover = null;
        $this->tab = 'sign-in';
        $this->fillForm($control);
        $this->toast(__(':name can no longer sign in. Their record and the children’s are kept.', ['name' => $guardian->name]));
    }

    #[Layout('components.layouts.app')]
    public function render(GuardianLoginService $logins)
    {
        $guardian = $this->guardian();
        $login = $this->loginUser()?->loadMissing('staff');

        return view('livewire.parents.login-access', $this->loginPanel() + [
            'guardian' => $guardian,
            // This parent's login is a member of staff's own, linked here.
            'staffLogin' => $login?->staff ? $login : null,
            // No login yet, and the email typed is a staff login: offer to link it.
            'staffMatch' => $guardian && ! $login ? $logins->staffLoginWithEmail($this->form['email']) : null,
            'parents' => $this->parents(),
            'children' => $this->family->students()->with(['photo', 'currentEnrollment.schoolClass', 'currentEnrollment.section'])->orderBy('id')->get(),
            'fullName' => (string) $guardian?->name,
        ] + $this->guides());
    }

    /**
     * The walk-through for the state the page is in, and the one inside the
     * remove-login dialog (LoginAccessGuide).
     *
     * @return array{guide: list<array{target?: string, title: string, body: string}>, guideId: string, removeGuide: list<array{target?: string, title: string, body: string}>, removeGuideId: string}
     */
    private function guides(): array
    {
        $guides = new LoginAccessGuide('parent');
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
