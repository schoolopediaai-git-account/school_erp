<?php

namespace App\Livewire\Concerns;

use App\Exceptions\DomainRefusal;
use App\Models\IdCardSetting;
use App\Services\IdCardService;
use App\Support\Printing\IdCardLayout;

/**
 * The card design panel both identity card screens share (M14-05): which
 * details print and in what order, the colour, the validity line, who signs
 * and their scanned signature. Every change is saved as it is made - it is a
 * handful of settings, and the preview beside it shows the result at once.
 *
 * The screen says which card it is (cardType) and uses WithFileUploads and
 * InteractsWithToasts.
 */
trait EditsIdCardDesign
{
    /** @var array{accent: string, fields: list<string>, validity: string, signatory: string, signature: ?string} */
    public array $design = [];

    /** A scanned signature being chosen. */
    public $signature = null;

    public bool $designOpen = false;

    abstract protected function cardType(): string;

    protected function loadDesign(): void
    {
        $this->design = app(IdCardService::class)->settings($this->cardType());
    }

    /**
     * The card page's action (Settings -> Permissions): changing the design
     * is its Edit, taking the signature off its Delete.
     */
    protected function designAbility(string $action): string
    {
        $page = $this->cardType() === IdCardSetting::STAFF ? 'staff.id-cards' : 'students.id-cards';

        return $page.':'.$action;
    }

    /** The colour, the sizes, the validity line or who signs, changed. */
    public function updatedDesign(): void
    {
        // Not theirs to change: put the saved design back on screen.
        if ($this->denies($this->designAbility('edit'))) {
            $this->loadDesign();

            return;
        }

        $before = $this->design['fields'];
        $this->saveDesign();

        // Larger text fits fewer lines: say which came off.
        $gone = array_diff($before, $this->design['fields']);

        if ($gone !== []) {
            $labels = IdCardLayout::fieldLabels($this->cardType());
            $this->toastInfo(__('At this size the card has room for :n lines, so :list came off.', [
                'n' => IdCardLayout::linesAt((float) $this->design['detail_size']),
                'list' => collect($gone)->map(fn ($f) => $labels[$f])->implode(', '),
            ]));
        }
    }

    /** Put a detail on the card, or take it off. */
    public function toggleField(string $field): void
    {
        if ($this->denies($this->designAbility('edit'))) {
            return;
        }

        $fields = $this->design['fields'];

        if (in_array($field, $fields, true)) {
            $fields = array_values(array_diff($fields, [$field]));
        } elseif (IdCardLayout::lineCount($this->cardType(), [...$fields, $field]) > ($room = IdCardLayout::linesAt((float) $this->design['detail_size']))) {
            $this->toastError($field === IdCardLayout::BARCODE
                ? __('The barcode needs the room of :lines lines, and the card has :n. Take a detail off first, or choose a smaller size.', ['lines' => IdCardLayout::BARCODE_LINES, 'n' => $room])
                : __('At this text size a card has room for :n details under the name. Take one off first, or choose a smaller size.', ['n' => $room]));

            return;
        } else {
            $fields[] = $field;
        }

        $this->design['fields'] = $fields;
        $this->saveDesign();
    }

    /** Move a detail up or down the card. */
    public function moveField(string $field, int $step): void
    {
        if ($this->denies($this->designAbility('edit'))) {
            return;
        }

        $fields = $this->design['fields'];
        $at = array_search($field, $fields, true);
        $to = $at === false ? -1 : $at + $step;

        if ($to < 0 || $to >= count($fields)) {
            return;
        }

        [$fields[$at], $fields[$to]] = [$fields[$to], $fields[$at]];
        $this->design['fields'] = $fields;
        $this->saveDesign();
    }

    public function updatedSignature(): void
    {
        if ($this->denies($this->designAbility('edit'))) {
            $this->signature = null;

            return;
        }

        $this->validate(['signature' => ['required', 'image', 'max:2048']], [
            'signature.image' => __('Upload the signature as a picture — PNG or JPG.'),
            'signature.max' => __('The signature must be under 2 MB.'),
        ]);

        try {
            $this->design = app(IdCardService::class)->storeSignature($this->cardType(), $this->signature);
            $this->toast(__('Signature added.'));
        } catch (DomainRefusal $e) {
            $this->addError('signature', $e->getMessage());
        }

        $this->signature = null;
    }

    public function dropSignature(): void
    {
        if ($this->denies($this->designAbility('delete'))) {
            return;
        }

        $this->design = app(IdCardService::class)->removeSignature($this->cardType());
    }

    private function saveDesign(): void
    {
        $this->design = app(IdCardService::class)->save($this->cardType(), $this->design);
    }
}
