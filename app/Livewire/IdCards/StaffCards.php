<?php

namespace App\Livewire\IdCards;

use App\Livewire\Concerns\EditsIdCardDesign;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\IdCardSetting;
use App\Models\Staff;
use App\Services\IdCardService;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\IdCardLayout;
use Illuminate\Support\Facades\Gate;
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
            'guide' => $this->guideSteps(),
            'designGuide' => $this->designGuideSteps(),
        ])->title(__('Staff ID cards'));
    }

    /**
     * The page's "Show me how" walk-through. A step whose thing is not on
     * screen - the no-photo list when everybody has one, Print before there
     * is a card - is skipped by x-guide; a step about a button the role does
     * not have is left out here.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="card-mode"]', 'title' => __('Whose cards?'), 'body' => __('Press All staff to print cards for everybody, or for one department. Press One person to print just one card.')],
            ['target' => '[data-guide="card-which"]', 'title' => __('Pick the department'), 'body' => __('Choose a Department, or leave it on All departments. For one person, type the name or employee code and press their name in the list.')],
            ['target' => '[data-guide="card-missing"]', 'title' => __('No photo, no card'), 'body' => __('These people have no photo, so their cards are not printed. Press Add photo to open their staff record, add the photo there, then print again.')],
            ['target' => '[data-guide="card-preview"]', 'title' => __('How the card looks'), 'body' => __('This is the card exactly as it prints. For all staff, it shows the first person’s card.')],
            ['target' => '[data-guide="card-design"]', 'title' => __('Card design'), 'body' => __('This box shows the text sizes and the details printed on every card.')],
            ...(Gate::allows('staff.id-cards:edit') ? [
                ['target' => '[data-guide="design-open"]', 'title' => __('Change size & design'), 'body' => __('Press Change size & design to choose the details, the text size, the colour and the signature. Press Close when you are done.')],
            ] : []),
            ['target' => '[data-guide="card-print-on"]', 'title' => __('Print on'), 'body' => __('A4 sheet prints 9 cards on one page, to cut out. Card printer prints one card on each page, for a card printer.')],
            ['target' => '[data-guide="card-print"]', 'title' => __('Print'), 'body' => __('Press the Print button. The cards open in a new tab, ready to print. People without a photo are left out.')],
        ];
    }

    /**
     * The design panel's own walk-through, once Change size & design is open.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function designGuideSteps(): array
    {
        return [
            ['target' => '[data-guide="design-fields"]', 'title' => __('What prints under the name'), 'body' => __('Tick a detail to print it, untick it to take it off. Press ↑ or ↓ to change the order. Only as many lines as fit are printed.')],
            ['target' => '[data-guide="design-sizes"]', 'title' => __('Text size'), 'body' => __('Choose the Details text size and the Name text size. Bigger text is easier to read, but fewer lines fit.')],
            ['target' => '[data-guide="design-look"]', 'title' => __('Colour and words'), 'body' => __('Pick the card’s Colour. Type who signs it in Signed by, and the Validity line, like Valid till March 2027.')],
            ['target' => '[data-guide="design-signature"]', 'title' => __('Signature'), 'body' => __('Press Add a scanned signature to upload a picture of the signature. It prints on every card.')],
            ...(Gate::allows('staff.id-cards:delete') ? [
                ['target' => '[data-guide="design-signature"]', 'title' => __('Remove signature'), 'body' => __('Press Remove signature to take it off the cards. You can add a new one after that.')],
            ] : []),
            ['target' => '[data-guide="design-open"]', 'title' => __('Saved as you go'), 'body' => __('Every change is saved at once and is used on every card from now on. Press Close when you are done.')],
        ];
    }
}
