<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\UiText;
use App\Support\Content\UiTextStore;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The words the application says, and the school's own (M22-08).
 *
 * Every user-facing string in this application is written `__('…')`, so this
 * one screen can reword any of them - a heading, a paragraph, a field label,
 * a button - without a developer or a deployment. `content:scan` reads them
 * out of the source; this is where somebody changes them.
 *
 * **Super admin only**, and twice over: the route carries `can:settings.content`
 * and mount asks the role directly. This is not a permission a school hands
 * out - rewording "Admission number" is the sort of change that reaches every
 * screen, every report and every parent at once.
 *
 * A rewording is never a delete: `value` null means the application's own
 * words, and *Use the original* puts it back there.
 */
#[Layout('components.layouts.app')]
class ContentMaster extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $screen = '';

    /** Only what the school has reworded. */
    #[Url]
    public bool $changed = false;

    public int $perPage = 25;

    /** The row open for editing, and what is being typed into it. */
    public ?int $editingId = null;

    public string $draft = '';

    /** @var list<string> every screen the scanner has filed a string under */
    public array $screens = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $this->screens = $this->knownScreens();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'screen', 'changed', 'perPage'], true)) {
            $this->resetPage();
            $this->editingId = null;
        }
    }

    public function edit(int $id): void
    {
        $text = UiText::find($id);

        if ($text === null) {
            return;
        }

        $this->editingId = $id;
        $this->draft = $text->text();
        $this->resetValidation();
    }

    public function cancel(): void
    {
        $this->editingId = null;
        $this->draft = '';
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $this->validate([
            'draft' => ['required', 'string', 'max:2000'],
        ], attributes: ['draft' => __('wording')]);

        $text = UiText::find($this->editingId);

        if ($text === null) {
            return;
        }

        $wanted = trim($this->draft);

        $text->update([
            // The same words as the code's are not a rewording at all.
            'value' => $wanted === $text->source ? null : $wanted,
            'updated_by' => auth()->id(),
        ]);

        // So the rest of this request - including this screen - already says it.
        app(UiTextStore::class)->forget();

        $this->editingId = null;
        $this->toast(__('Saved. Every screen that says this now says it your way.'));
    }

    /** Back to the words the application ships with. */
    public function useOriginal(int $id): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $text = UiText::find($id);

        if ($text === null || $text->value === null) {
            return;
        }

        $text->update(['value' => null, 'updated_by' => auth()->id()]);

        app(UiTextStore::class)->forget();

        $this->editingId = null;
        $this->toast(__('Put back the application’s own words.'));
    }

    public function render()
    {
        $rows = UiText::query()
            ->with('updatedBy')
            ->when($this->changed, fn ($q) => $q->changed())
            ->when($this->screen !== '', fn ($q) => $q->where('seen_on', 'like', '%'.$this->screen.'%'))
            ->when($this->search !== '', function ($q) {
                $like = '%'.trim($this->search).'%';
                $q->where(fn ($inner) => $inner->where('source', 'like', $like)->orWhere('value', 'like', $like));
            })
            ->orderBy('source')
            ->paginate(max(10, min(100, $this->perPage)))
            ->withQueryString();

        return view('livewire.settings.content-master', [
            'rows' => $rows,
            'changedCount' => UiText::changed()->count(),
            'total' => UiText::count(),
        ]);
    }

    /**
     * Every screen a string has been filed under, for the filter.
     *
     * Read once when the screen opens: the alternative is a JSON aggregate on
     * three thousand rows on every keystroke.
     *
     * @return list<string>
     */
    private function knownScreens(): array
    {
        return collect(DB::table('ui_texts')->whereNotNull('seen_on')->pluck('seen_on'))
            ->flatMap(fn (?string $json) => json_decode((string) $json, true) ?: [])
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
