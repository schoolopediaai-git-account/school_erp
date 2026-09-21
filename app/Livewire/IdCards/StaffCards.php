<?php

namespace App\Livewire\IdCards;

use App\Livewire\Concerns\EditsIdCardDesign;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\IdCardSetting;
use App\Models\Staff;
use App\Services\IdCardService;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\IdCardLayout;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Staff → Staff ID cards (M14-05).
 *
 * Everyone on the staff roll at once - or one department - or one person's
 * card. As with students, anyone without a photograph is named and left out
 * until it is added.
 *
 * Thin by ADR-002: every rule is IdCardService's.
 */
class StaffCards extends Component
{
    use EditsIdCardDesign, InteractsWithToasts, WithFileUploads;

    /** all: the staff or a department at once; one: one person. */
    #[Url(as: 'for')]
    public string $mode = 'all';

    #[Url(as: 'department')]
    public ?int $departmentId = null;

    #[Url(as: 'staff')]
    public ?int $staffId = null;

    public string $search = '';

    public string $format = IdCardService::SHEET;

    public function mount(): void
    {
        $this->loadDesign();

        if ($this->staffId) {
            $this->mode = 'one';
        }
    }

    protected function cardType(): string
    {
        return IdCardSetting::STAFF;
    }

    public function setMode(string $mode): void
    {
        $this->mode = $mode === 'one' ? 'one' : 'all';
    }

    public function pick(int $id): void
    {
        $this->staffId = $id;
        $this->search = '';
    }

    #[Layout('components.layouts.app')]
    public function render(IdCardService $cards, LookupCatalogue $catalogue)
    {
        $roster = null;
        $preview = null;
        $problem = null;
        $picked = $this->staffId ? Staff::query()->find($this->staffId) : null;

        if ($this->mode === 'all') {
            $roster = $cards->rosterOfStaff($this->departmentId);
            $first = $roster['ready']->first();
            $preview = $first ? ($cards->staffMember($first)['cards'][0] ?? null) : null;
        }

        if ($this->mode === 'one' && $picked) {
            $preview = $cards->staffMember($picked)['cards'][0] ?? null;
            $problem = $preview ? null : __(':name has no photograph. Add one on their staff record, then print.', ['name' => $picked->fullName()]);
        }

        $found = $this->mode === 'one' && mb_strlen(trim($this->search)) >= 2
            ? Staff::query()->active()->search(trim($this->search))->orderBy('first_name')->limit(8)->get()
            : collect();

        $query = array_filter([
            'format' => $this->format,
            'staff' => $this->mode === 'one' ? $this->staffId : null,
            'department' => $this->mode === 'all' ? $this->departmentId : null,
        ]);

        return view('livewire.id-cards.staff-cards', [
            'departments' => collect($catalogue->options('department'))
                ->mapWithKeys(fn ($label, $code) => [$catalogue->find('department', $code) => $label])
                ->all(),
            'roster' => $roster,
            'found' => $found,
            'picked' => $picked,
            'preview' => $preview,
            'problem' => $problem,
            'frame' => $cards->frame(IdCardSetting::STAFF),
            'printUrl' => ($roster && $roster['ready']->isNotEmpty()) || ($this->mode === 'one' && $preview)
                ? route('staff.id-cards.print', $query)
                : null,
            'count' => $this->mode === 'one' ? ($preview ? 1 : 0) : ($roster['ready'] ?? collect())->count(),
            'cardType' => IdCardSetting::STAFF,
            'fieldLabels' => IdCardLayout::fieldLabels(IdCardSetting::STAFF),
            'maxFields' => IdCardLayout::linesAt((float) $this->design['detail_size']),
            'detailSizes' => IdCardLayout::detailSizeLabels(),
            'nameSizes' => IdCardLayout::nameSizeLabels(),
        ])->title(__('Staff ID cards'));
    }
}
