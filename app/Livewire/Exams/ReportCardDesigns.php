<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\ReportCardTemplate;
use App\Services\ReportCardTemplateService;
use App\Support\Printing\ReportCardLayout;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Examination → Results → Report card designs (M12-06).
 *
 * A design is a column of blocks: drag them into order (or use the arrows),
 * switch each on or off, open one to change what it shows. The page beside it
 * is the card as it will print, redrawn as you go - from the unsaved design,
 * so trying something costs nothing until Save.
 *
 * Thin by ADR-002: every rule is ReportCardTemplateService's and
 * ReportCardLayout's.
 */
class ReportCardDesigns extends Component
{
    use InteractsWithToasts, WithFileUploads;

    #[Url(as: 'design')]
    public ?int $templateId = null;

    public string $name = '';

    /** @var list<array<string, mixed>> the blocks, in order */
    public array $layout = [];

    /** @var array<string, mixed> */
    public array $settings = [];

    /** The block whose settings are open. */
    public ?string $openBlock = null;

    /** Something changed since the last save. */
    public bool $dirty = false;

    /** Bumped on every change, so the preview frame reloads. */
    public int $version = 0;

    /** A scanned signature being chosen, and for which person. */
    public $signature = null;

    public ?int $signatureSlot = null;

    public ?int $confirmingDelete = null;

    public function mount(ReportCardTemplateService $designs): void
    {
        $this->authorizeManage();

        // A school's first visit starts it off with the standard card, so
        // there is always something to look at and change.
        if (ReportCardTemplate::query()->doesntExist()) {
            $designs->save(['name' => __('Standard')], null, auth()->user());
        }

        $this->load($this->templateId ?? ReportCardTemplate::query()->ordered()->value('id'));
    }

    public function load(?int $id): void
    {
        $template = $id ? ReportCardTemplate::find($id) : null;

        if (! $template) {
            $template = ReportCardTemplate::query()->ordered()->first();
        }

        $design = ReportCardLayout::normalise($template->layout, $template->settings);

        $this->templateId = $template->id;
        $this->name = $template->name;
        $this->layout = $design['layout'];
        $this->settings = $design['settings'];
        $this->openBlock = null;
        $this->dirty = false;
        $this->signature = null;
        $this->signatureSlot = null;
        $this->resetErrorBag();
        app(ReportCardTemplateService::class)->forgetDraft(auth()->user(), $template);
        $this->version++;
    }

    // ============================================================ blocks

    /** Move a block from one place to another - a drop, or an arrow. */
    public function move(int $from, int $to): void
    {
        if (! isset($this->layout[$from]) || $to < 0 || $to >= count($this->layout) || $from === $to) {
            return;
        }

        $block = array_splice($this->layout, $from, 1)[0];
        array_splice($this->layout, $to, 0, [$block]);
        $this->changed();
    }

    public function toggle(int $i): void
    {
        if (isset($this->layout[$i])) {
            $this->layout[$i]['on'] = ! $this->layout[$i]['on'];
            $this->changed();
        }
    }

    public function openSettings(string $type): void
    {
        $this->openBlock = $this->openBlock === $type ? null : $type;
    }

    /** Put a field, column or item on the card, or take it off. */
    public function pick(int $i, string $list, string $value): void
    {
        if (! isset($this->layout[$i]) || ! in_array($list, ['fields', 'columns', 'items'], true)) {
            return;
        }

        $items = (array) ($this->layout[$i][$list] ?? []);
        $items = in_array($value, $items, true)
            ? array_values(array_diff($items, [$value]))
            : [...$items, $value];

        // normalise() is the judge of which values a block may have.
        $this->layout[$i][$list] = $items;
        $this->layout = ReportCardLayout::normalise($this->layout, $this->settings)['layout'];
        $this->changed();
    }

    /** Move a field, column or item within its block's list, up or down. */
    public function shift(int $i, string $list, string $value, int $step): void
    {
        $items = $this->layout[$i][$list] ?? null;

        if (! is_array($items) || ($at = array_search($value, $items, true)) === false) {
            return;
        }

        $to = $at + $step;

        if ($to < 0 || $to >= count($items)) {
            return;
        }

        [$items[$at], $items[$to]] = [$items[$to], $items[$at]];
        $this->layout[$i][$list] = array_values($items);
        $this->changed();
    }

    /** Add or take away one person who signs. */
    public function addSignature(int $i): void
    {
        $slots = $this->layout[$i]['slots'] ?? [];

        if (count($slots) < ReportCardLayout::MAX_SIGNATURES) {
            $slots[] = ['label' => '', 'name' => '', 'principal' => false, 'image' => null];
            $this->layout[$i]['slots'] = $slots;
            $this->changed();
        }
    }

    public function removeSignature(int $i, int $slot): void
    {
        $slots = $this->layout[$i]['slots'] ?? [];

        if (count($slots) > 1 && isset($slots[$slot])) {
            array_splice($slots, $slot, 1);
            $this->layout[$i]['slots'] = array_values($slots);
            $this->changed();
        }
    }

    /** Anything typed or ticked in a block's settings or the page settings. */
    public function updated(string $property): void
    {
        if (str_starts_with($property, 'layout') || str_starts_with($property, 'settings') || $property === 'name') {
            $this->changed();
        }
    }

    // ======================================================== signatures

    public function pickSignature(int $slot): void
    {
        $this->signatureSlot = $slot;
        $this->signature = null;
        $this->resetErrorBag('signature');
    }

    public function updatedSignature(): void
    {
        $this->validate(['signature' => ['required', 'image', 'max:2048']], [
            'signature.image' => __('Upload the signature as a picture — PNG or JPG.'),
            'signature.max' => __('The signature must be under 2 MB.'),
        ]);

        $template = $this->template();

        if (! $template || $this->signatureSlot === null) {
            return;
        }

        // The design must be saved first, so the signature has a place in it.
        if ($this->dirty && ! $this->save()) {
            return;
        }

        $saved = $this->attempt(fn () => app(ReportCardTemplateService::class)
            ->storeSignature($template->fresh(), $this->signatureSlot, $this->signature));

        if ($saved) {
            $this->syncSignatures($saved);
            $this->toast(__('Signature added.'));
        }

        $this->signature = null;
        $this->signatureSlot = null;
    }

    public function dropSignature(int $slot): void
    {
        $template = $this->template();

        if (! $template) {
            return;
        }

        if ($this->dirty && ! $this->save()) {
            return;
        }

        $saved = $this->attempt(fn () => app(ReportCardTemplateService::class)->removeSignature($template->fresh(), $slot));

        if ($saved) {
            $this->syncSignatures($saved);
        }
    }

    // ============================================================ designs

    public function save(): bool
    {
        $this->authorizeManage();
        $template = $this->template();

        $saved = $this->attempt(fn () => app(ReportCardTemplateService::class)->save([
            'name' => $this->name,
            'layout' => $this->layout,
            'settings' => $this->settings,
        ], $template, auth()->user()));

        if (! $saved) {
            return false;
        }

        $this->load($saved->id);
        $this->toast(__('Design saved. Results using it print this way from now on.'));

        return true;
    }

    public function discard(): void
    {
        $this->load($this->templateId);
    }

    public function create(): void
    {
        $this->authorizeManage();

        $base = __('New design');
        $name = $base;

        for ($n = 2; ReportCardTemplate::query()->where('name', $name)->exists(); $n++) {
            $name = $base.' '.$n;
        }

        $made = $this->attempt(fn () => app(ReportCardTemplateService::class)->save(['name' => $name], null, auth()->user()));

        if ($made) {
            $this->load($made->id);
            $this->toast(__('Started from the standard card. Change what you need, then save.'));
        }
    }

    public function duplicate(): void
    {
        $this->authorizeManage();
        $template = $this->template();

        if ($template) {
            $copy = app(ReportCardTemplateService::class)->duplicate($template, auth()->user());
            $this->load($copy->id);
            $this->toast(__('Copied. The original is unchanged.'));
        }
    }

    public function makeDefault(): void
    {
        $this->authorizeManage();
        $template = $this->template();

        if ($template) {
            app(ReportCardTemplateService::class)->makeDefault($template);
            $this->toast(__(':name is now the default. Results without a design of their own print in it.', ['name' => $template->name]));
        }
    }

    public function delete(): void
    {
        $this->authorizeManage();
        $template = $this->confirmingDelete ? ReportCardTemplate::find($this->confirmingDelete) : null;
        $this->confirmingDelete = null;

        if (! $template) {
            return;
        }

        app(ReportCardTemplateService::class)->delete($template);

        if (ReportCardTemplate::query()->doesntExist()) {
            app(ReportCardTemplateService::class)->save(['name' => __('Standard')], null, auth()->user());
        }

        $this->load(null);
        $this->toast(__('Design removed. Its results print in the default design.'));
    }

    // ============================================================ internals

    private function changed(): void
    {
        $this->dirty = true;
        $template = $this->template();

        if ($template) {
            app(ReportCardTemplateService::class)->stashDraft(auth()->user(), $template, $this->layout, $this->settings);
        }

        $this->version++;
    }

    /** After a signature is stored or removed: the design as saved, the rest as typed. */
    private function syncSignatures(ReportCardTemplate $saved): void
    {
        $slots = collect($saved->layout)->firstWhere('type', 'signatures')['slots'] ?? [];

        foreach ($this->layout as $i => $block) {
            if ($block['type'] === 'signatures') {
                foreach ($block['slots'] as $s => $slot) {
                    $this->layout[$i]['slots'][$s]['image'] = $slots[$s]['image'] ?? null;
                }
            }
        }

        $this->version++;
    }

    private function template(): ?ReportCardTemplate
    {
        return $this->templateId ? ReportCardTemplate::find($this->templateId) : null;
    }

    private function attempt(callable $call): mixed
    {
        $this->resetErrorBag();

        try {
            return $call();
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError($e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return null;
        }
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()?->can('results.manage'), 403);
    }

    #[Layout('components.layouts.app')]
    public function render(ReportCardTemplateService $designs)
    {
        $templates = $designs->templates();

        return view('livewire.exams.report-card-designs', [
            'templates' => $templates,
            'current' => $templates->firstWhere('id', $this->templateId),
            'blockLabels' => ReportCardLayout::blockLabels(),
            'fieldLabels' => ReportCardLayout::studentFieldLabels(),
            'markLabels' => ReportCardLayout::markColumnLabels(),
            'coLabels' => ReportCardLayout::coscholasticColumnLabels(),
            'summaryLabels' => ReportCardLayout::summaryItemLabels(),
            'fonts' => ReportCardLayout::fontLabels(),
            'papers' => ReportCardLayout::paperLabels(),
            'orientations' => ReportCardLayout::orientationLabels(),
            'maxSignatures' => ReportCardLayout::MAX_SIGNATURES,
            'previewUrl' => $this->templateId
                ? route('exams.report-card-designs.preview', ['template' => $this->templateId, 'draft' => 1, 'v' => $this->version])
                : null,
            'pdfUrl' => $this->templateId
                ? route('exams.report-card-designs.preview', ['template' => $this->templateId, 'draft' => 1, 'as' => 'pdf', 'v' => $this->version])
                : null,
        ])->title(__('Report card designs'));
    }
}
