<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\AppearanceService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Project settings → Theme & fonts: the colour theme and every kind of text's
 * size and bold - for the person signed in, and nobody else.
 *
 * Nothing waits for Save to be seen: the page paints the choice onto <html>
 * as it is made (data-brand, --fs-*, --fw-*), so the whole app changes as it is
 * chosen, sidebar included. Leaving without saving puts the saved look back.
 *
 * Someone allowed `settings.appearance.everyone` also gets "For everyone":
 * the look on the page, plus a light or dark, made the school's look and
 * everyone's - replacing what each person had chosen.
 *
 * Open to everyone who signs in (Abilities::ALWAYS) - it is a preference, not
 * a permission. Thin by ADR-002: ranges and themes are AppearanceService's.
 */
class Appearance extends Component
{
    use InteractsWithToasts;

    public string $brand = AppearanceService::DEFAULT_BRAND;

    /** @var array<string, int|string> role => px */
    public array $sizes = [];

    /** @var array<string, bool|int|string> role => bold or not */
    public array $weights = [];

    /** The light or dark "For everyone" applies. */
    public string $everyoneMode = AppearanceService::DEFAULT_MODE;

    public function mount(AppearanceService $look): void
    {
        $this->fill($look->current(auth()->user()));
        $this->everyoneMode = $look->modeFor(auth()->user());
    }

    public function save(AppearanceService $look): void
    {
        $this->resetErrorBag();

        try {
            $saved = $look->save(auth()->user(), $this->brand, $this->sizes, $this->weights);
        } catch (DomainRefusal $e) {
            $this->refused($e);

            return;
        }

        $this->fill($saved);
        $this->dispatch('appearance-saved', saved: $saved);
        $this->toast(__('Saved. This is how the app looks for you now — nobody else’s screen changed.'));
    }

    /** The look on the page - saved or not - and the mode picked here, for everyone. */
    public function applyToEveryone(AppearanceService $look): void
    {
        Gate::authorize(AppearanceService::EVERYONE);

        $this->resetErrorBag();

        try {
            $reached = $look->applyToEveryone(auth()->user(), $this->brand, $this->sizes, $this->everyoneMode, $this->weights);
        } catch (DomainRefusal $e) {
            $this->refused($e);

            return;
        }

        $applied = $look->current(auth()->user());

        $this->fill($applied);
        $this->dispatch('appearance-saved', saved: $applied, mode: $look->modeFor(auth()->user()));
        $this->toast(trans_choice('Applied to :count person.|Applied to :count people.', $reached, ['count' => $reached]));
    }

    /** The sizes and weights the app was built with. Not saved until Save. */
    public function defaults(): void
    {
        $this->sizes = array_map(fn (array $role) => $role['default'], AppearanceService::sizes());
        $this->weights = array_map(fn () => false, AppearanceService::sizes());
        $this->resetErrorBag();
    }

    /** Back to what is saved. */
    public function discard(AppearanceService $look): void
    {
        $this->fill($look->current(auth()->user()));
        $this->resetErrorBag();
    }

    private function refused(DomainRefusal $e): void
    {
        if ($e->field) {
            $this->addError($e->field === 'mode' ? 'everyoneMode' : $e->field, $e->getMessage());
        }

        $this->toastError($e->getMessage());
    }

    #[Layout('components.layouts.app')]
    public function render(AppearanceService $look)
    {
        $forEveryone = Gate::allows(AppearanceService::EVERYONE);

        return view('livewire.settings.appearance', [
            'brands' => AppearanceService::brands(),
            'roles' => AppearanceService::sizes(),
            'saved' => $look->current(auth()->user()),
            'forEveryone' => $forEveryone,
            'people' => $forEveryone ? $look->everyoneCount() : 0,
        ])->title(__('Theme & fonts'));
    }
}
