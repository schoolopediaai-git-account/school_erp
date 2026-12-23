<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\LookupService;
use App\Support\Lookups\LookupBehaviours;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Component;
use RuntimeException;

/**
 * "+ Add to Religions" under a dropdown that reads a school list: a small
 * popup that adds the value to Settings -> Master lists without leaving the
 * form, and hands it back so the dropdown shows it - chosen - at once.
 *
 * One on every page (the app layout). A dropdown asks for it with the browser
 * event `quick-lookup` {type, origin}; once saved it answers with
 * `lookup-added` {type, id, code, label, origin}, which every dropdown of that
 * list hears - they all gain the value, and the one that asked selects it
 * (resources/js/searchable-select.js).
 *
 * Adding a value is Master lists' Add (settings.lists:add), the same as on
 * that page; the link only shows to somebody who has it.
 */
class QuickLookup extends Component
{
    use InteractsWithToasts;

    public bool $open = false;

    public string $type = '';

    /** The dropdown that asked, so only it selects the new value. */
    public string $origin = '';

    public string $name = '';

    public string $mapsTo = '';

    #[On('quick-lookup')]
    public function start(string $type, string $origin = ''): void
    {
        if (! array_key_exists($type, LookupMaster::types())) {
            return;
        }

        $this->type = $type;
        $this->origin = $origin;
        $this->name = '';
        $this->mapsTo = (string) array_key_first(LookupBehaviours::for($type)['options'] ?? []);
        $this->resetValidation();
        $this->open = true;
    }

    /**
     * Lists whose "+ Add" is open beyond Settings -> Lists: a bank missing
     * from the list is added by whoever fills a form that picks one (owner,
     * 2026-10-11: "new bank name add vi kar paye"). Any one ability will do.
     *
     * @var array<string, list<string>>
     */
    public const OPEN_TO = [
        'bank' => ['accounts.bank', 'accounts.settings', 'accounts.journal', 'fees.collect', 'staff.view:add', 'staff.view:edit'],
    ];

    /** Whether the signed-in person may add to this list from a dropdown. */
    public static function canAdd(string $type): bool
    {
        return Gate::allows('settings.lists:add') || Gate::any(self::OPEN_TO[$type] ?? []);
    }

    public function save(LookupService $lookups): void
    {
        // Refused the way #[Can] refuses: a toast, and nothing saved.
        if (! self::canAdd($this->type)) {
            $this->toastError(__('You do not have permission to :action here. Ask the admin to give it on Settings → Permissions.', [
                'action' => mb_strtolower(__('Add')),
            ]));

            return;
        }

        abort_unless(array_key_exists($this->type, LookupMaster::types()), 404);

        $this->validate(['name' => ['required', 'string', 'max:80']], [], ['name' => 'name']);

        try {
            $lookup = $lookups->addSchoolValue($this->type, $this->name, $this->mapsTo !== '' ? $this->mapsTo : null);
        } catch (RuntimeException $e) {
            $field = property_exists($e, 'field') ? $e->field : null;
            $field === 'maps_to' ? $this->addError('mapsTo', $e->getMessage()) : $this->addError('name', $e->getMessage());

            return;
        }

        $this->dispatch('lookup-added', type: $this->type, id: $lookup->id, code: $lookup->code, label: $lookup->name, origin: $this->origin);
        $this->toast(__('“:name” added to :list.', ['name' => $lookup->name, 'list' => LookupMaster::types()[$this->type]]));
        $this->open = false;
    }

    public function close(): void
    {
        $this->open = false;
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.settings.quick-lookup', [
            'listName' => LookupMaster::types()[$this->type] ?? '',
            'behaviour' => $this->type !== '' ? LookupBehaviours::for($this->type) : null,
        ]);
    }
}
