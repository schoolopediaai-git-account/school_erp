<?php

namespace App\Livewire\Concerns;

use App\Models\User;
use App\Services\LoginControlService;
use App\Support\Access\Abilities;
use App\Support\Access\AppCatalogue;
use App\Support\Access\RoleAbilities;
use Livewire\Attributes\Url;
use RuntimeException;

/**
 * What every Login access page does once the person has a login - staff and
 * parents alike: the three tabs, the password, blocking, where they may sign
 * in from, their own pages, and where they are signed in. The page itself
 * says whose login it is (loginUser) and gives, changes and removes it.
 *
 * The view half is livewire/partials/login-access/*.
 */
trait ManagesLogin
{
    /** sign-in | pages | sessions */
    #[Url]
    public string $tab = 'sign-in';

    /** The new password, while the reset panel is open. */
    public string $newPassword = '';

    public bool $resetting = false;

    public bool $confirmingRevoke = false;

    /** A password just set, shown once: [email, password]. */
    public ?array $handover = null;

    public bool $blocking = false;

    public string $blockReason = '';

    public bool $webAccess = true;

    public bool $appAccess = true;

    /** The Pages tab's half: 'web' (School ERP) or 'app' (Mobile app), as on Settings -> Permissions. */
    public string $pagesFor = 'web';

    /** The login this page is about, or null before one is given. */
    abstract protected function loginUser(): ?User;

    /** "Jyoti" - how the page speaks of them. */
    abstract protected function firstName(): string;

    protected function fillChannels(): void
    {
        $user = $this->loginUser();

        $this->webAccess = $user?->web_access ?? true;
        $this->appAccess = $user?->app_access ?? true;
    }

    /** The tabs this page has now. Somebody with no login has only the first. @return list<string> */
    protected function tabs(): array
    {
        if (! $this->loginUser()) {
            return ['sign-in'];
        }

        return array_values(array_filter([
            'sign-in',
            $this->canSetPages() ? 'pages' : null,
            'sessions',
        ]));
    }

    public function show(string $tab): void
    {
        $this->tab = in_array($tab, $this->tabs(), true) ? $tab : 'sign-in';
    }

    public function showPagesFor(string $for): void
    {
        $this->pagesFor = $for === 'app' ? 'app' : 'web';
    }

    /** Pages for one person is Permissions for one person: the same ability. */
    protected function canSetPages(): bool
    {
        return Abilities::allows(auth()->user(), 'settings.permissions');
    }

    // ------------------------------------------------------------ password

    public function suggest(LoginControlService $logins): void
    {
        $this->resetting
            ? $this->newPassword = $logins->suggestPassword()
            : $this->form['password'] = $logins->suggestPassword();
    }

    public function openReset(LoginControlService $logins): void
    {
        $this->resetting = true;
        $this->newPassword = $logins->suggestPassword();
        $this->resetValidation();
    }

    public function resetPassword(LoginControlService $control): void
    {
        $this->validate(['newPassword' => ['required', 'string', 'min:8', 'max:72']], [], ['newPassword' => 'password']);

        $user = $this->requireLogin();
        $done = $this->attempt(fn () => $control->resetPassword($user, $this->newPassword));

        if ($done) {
            $this->handover = [$user->email, $this->newPassword];
            $this->resetting = false;
            $this->newPassword = '';
            $this->toast(__('Password changed. The app on their phone asks them to sign in again.'));
        }
    }

    // ---------------------------------------------------- block, where from

    public function block(LoginControlService $control): void
    {
        $this->validate(['blockReason' => ['nullable', 'string', 'max:255']], [], ['blockReason' => 'reason']);

        $done = $this->attempt(
            fn () => $control->block($this->requireLogin(), $this->blockReason, auth()->user()),
            __(':name is blocked and signed out everywhere.', ['name' => $this->firstName()]),
        );

        if ($done) {
            $this->blocking = false;
            $this->blockReason = '';
        }
    }

    public function unblock(LoginControlService $control): void
    {
        $this->attempt(
            fn () => $control->unblock($this->requireLogin()),
            __(':name can sign in again.', ['name' => $this->firstName()]),
        );
    }

    public function saveChannels(LoginControlService $control): void
    {
        $this->attempt(
            fn () => $control->setChannels($this->requireLogin(), $this->webAccess, $this->appAccess, auth()->user()),
            __('Saved where :name can sign in from.', ['name' => $this->firstName()]),
        );

        $this->fillChannels();
    }

    // --------------------------------------------------------------- pages

    public function setAbility(string $ability, bool $granted, LoginControlService $control): void
    {
        abort_unless($this->canSetPages(), 403);

        $this->attempt(fn () => $control->setAbility($this->requireLogin(), $ability, $granted, auth()->user()));
    }

    public function resetAbilities(LoginControlService $control): void
    {
        abort_unless($this->canSetPages(), 403);

        $this->attempt(
            fn () => $control->resetAbilities($this->requireLogin(), auth()->user()),
            __(':name follows their role again.', ['name' => $this->firstName()]),
        );
    }

    // ------------------------------------------------------------ signed in

    public function endSignIn(string $kind, string $id, LoginControlService $control): void
    {
        $this->attempt(fn () => $control->endSignIn($this->requireLogin(), $kind, $id, session()->getId()), __(':name is signed out there. Their open page goes to the sign-in page.', ['name' => $this->firstName()]));
    }

    public function signOutEverywhere(LoginControlService $control): void
    {
        $this->attempt(
            fn () => $control->signOutEverywhere($this->requireLogin(), session()->getId()),
            __(':name is signed out everywhere.', ['name' => $this->firstName()]),
        );
    }

    // ------------------------------------------------------------- helpers

    protected function requireLogin(): User
    {
        return $this->loginUser() ?? abort(404);
    }

    /** Run one action; a refusal becomes a toast. Says whether it went through. */
    protected function attempt(callable $action, ?string $done = null): bool
    {
        try {
            $action();
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return false;
        }

        if ($done) {
            $this->toast($done);
        }

        return true;
    }

    protected function refuse(RuntimeException $e): void
    {
        $field = property_exists($e, 'field') ? $e->field : null;

        $field ? $this->addError($field, $e->getMessage()) : $this->toastError($e->getMessage());
    }

    /**
     * The person's ticks on the half shown (AppCatalogue).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function pagesHalf(User $user): array
    {
        $forParents = (bool) $user->role?->isForParents();
        $all = Abilities::forViewer(Abilities::catalogue($forParents), auth()->user());

        return $this->pagesFor === 'app' ? AppCatalogue::app($all, $forParents) : AppCatalogue::web($all);
    }

    /**
     * What the shared panel needs, for the page's render().
     *
     * @return array<string, mixed>
     */
    protected function loginPanel(): array
    {
        $user = $this->loginUser()?->loadMissing('role');
        $tabs = $this->tabs();
        $this->tab = in_array($this->tab, $tabs, true) ? $this->tab : 'sign-in';
        $onPages = $user && $this->tab === 'pages';
        $registry = app(RoleAbilities::class);

        return [
            'user' => $user,
            'tabs' => $tabs,
            'firstName' => $this->firstName(),
            'isSelf' => $user !== null && $user->id === auth()->id(),
            'isSuperAdmin' => (bool) $user?->role?->isSuperAdmin(),
            'blockedBy' => $user?->blocked_by ? User::with('staff')->find($user->blocked_by) : null,
            // A parent's own box only on a parent's login (Abilities::catalogue).
            // System ticks: super admin and the principal only (owner, 2026-12-07).
            'catalogue' => $onPages ? $this->pagesHalf($user) : [],
            'appTitle' => $user ? AppCatalogue::title((bool) $user->role?->isForParents()) : '',
            'effective' => $onPages ? Abilities::for($user) : [],
            'overrides' => $onPages ? $registry->overridesFor($user) : [],
            'signIns' => $user && $this->tab === 'sessions'
                ? app(LoginControlService::class)->signIns($user, session()->getId())
                : collect(),
        ];
    }
}
