<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\AccountCompany;
use App\Models\User;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Collection;
use Livewire\Component;

/**
 * "Company: <short name>" at the top of every Accounts page (multi-company
 * plan §6). Shown only while the user may open more than one active company;
 * a click - or Alt+F3, as in Tally - opens the list, and choosing one saves it
 * on the user's own row (AccountsContext::switchTo) and reloads the page, so
 * every figure on it is that company's. Nobody else's view moves.
 *
 * Rendered by the app layout on accounts.* pages only; it follows the user's
 * company itself (it has no route middleware on its update requests).
 */
class CompanySwitcher extends Component
{
    use InteractsWithToasts;

    public bool $open = false;

    /** Where to go back to after switching: the page it was drawn on. */
    public string $back = '';

    public function mount(): void
    {
        $this->back = url()->full();
    }

    public function show(): void
    {
        $this->open = true;
    }

    public function hide(): void
    {
        $this->open = false;
    }

    public function switchTo(int $id, AccountsContext $context): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        try {
            $context->switchTo($user, $id);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $context->forget();
        $name = AccountCompany::query()->whereKey($id)->value('name');
        session()->flash('status', __('You are now working in the books of :name. No other user is affected.', ['name' => $name]));

        // Every figure on an Accounts page is the open company's: a full reload is the honest answer.
        $this->redirect($this->safeBack(), navigate: false);
    }

    private function safeBack(): string
    {
        $root = url('/');

        return $this->back !== '' && str_starts_with($this->back, $root) ? $this->back : route('accounts.gateway');
    }

    public function render()
    {
        $context = app(AccountsContext::class);
        $context->followUser();

        /** @var Collection<int, AccountCompany> $companies */
        $companies = $context->allowedCompanies();
        $currentId = $context->companyIdOrNull();
        $current = $companies->firstWhere('id', $currentId);

        return view('livewire.accounts.company-switcher', [
            'companies' => $companies,
            'current' => $current,
            'shows' => $companies->count() > 1 && $current !== null,
        ]);
    }
}
