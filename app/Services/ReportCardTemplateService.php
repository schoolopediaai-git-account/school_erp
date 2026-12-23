<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\BoardProfileVersion;
use App\Models\ReportCardTemplate;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Exams\BoardRules;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintablePdf;
use App\Support\Printing\PrintImage;
use App\Support\Printing\ReportCardLayout;
use App\Support\Printing\ReportCardSample;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Report card designs (M12-06): the one writer of `report_card_templates`,
 * and the answer to "what does this result's card look like".
 *
 * Every design goes through ReportCardLayout::normalise on the way in and on
 * the way out, so what is stored and what is printed are always a design the
 * renderer knows. Making and changing designs is the same permission as
 * making results (results.manage).
 */
class ReportCardTemplateService
{
    /** Scanned signatures live on the private disk, never under public/. */
    public const DISK = 'local';

    /** A signature is a line, not a photograph. */
    private const SIGNATURE_WIDTH = 600;

    private const SIGNATURE_HEIGHT = 200;

    /** @return Collection<int, ReportCardTemplate> */
    public function templates(): Collection
    {
        return ReportCardTemplate::query()->withCount('resultSetups')->ordered()->get();
    }

    /**
     * Start a design, or change one.
     *
     * @param  array{name?: mixed, layout?: mixed, settings?: mixed}  $data
     */
    public function save(array $data, ?ReportCardTemplate $template = null, ?User $user = null): ReportCardTemplate
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give the design a name, like “Primary” or “Board classes”.'));
        }

        if (mb_strlen($name) > 60) {
            throw DomainRefusal::forField('name', __('Keep the name to 60 characters.'));
        }

        $taken = ReportCardTemplate::query()
            ->where('name', $name)
            ->when($template, fn ($q) => $q->whereKeyNot($template->id))
            ->exists();

        if ($taken) {
            throw DomainRefusal::forField('name', __('There is already a design called :name.', ['name' => $name]));
        }

        $design = ReportCardLayout::normalise(
            is_array($data['layout'] ?? null) ? $data['layout'] : ($template?->layout ?? ReportCardLayout::default()['layout']),
            is_array($data['settings'] ?? null) ? $data['settings'] : ($template?->settings ?? ReportCardLayout::default()['settings']),
        );

        // Signatures are only ever the files this design already has: a
        // path cannot be typed into the designer.
        $design['layout'] = $this->keepOwnSignatures($design['layout'], $template);
        $had = $template ? $this->signatureFiles($template->layout ?? []) : [];

        $saved = DB::transaction(function () use ($name, $design, $template, $user) {
            if ($template) {
                $template->update(['name' => $name] + $design);

                return $template->fresh();
            }

            return ReportCardTemplate::create([
                'name' => $name,
                'created_by' => $user?->id,
                // The school's first design is the one its results print in.
                'is_default' => ReportCardTemplate::query()->doesntExist(),
            ] + $design);
        });

        // A signature taken off the design is a file nobody will print again
        // - removed once the design without it is saved, not before.
        $gone = array_diff($had, $this->signatureFiles($saved->layout));
        Storage::disk(self::DISK)->delete(array_values($gone));

        return $saved;
    }

    /** A copy to change without touching the original. */
    public function duplicate(ReportCardTemplate $template, ?User $user = null): ReportCardTemplate
    {
        $base = __(':name (copy)', ['name' => $template->name]);
        $name = $base;

        for ($n = 2; ReportCardTemplate::query()->where('name', $name)->exists(); $n++) {
            $name = $base.' '.$n;
        }

        $copy = ReportCardTemplate::create([
            'name' => mb_substr($name, 0, 60),
            'layout' => $template->layout,
            'settings' => $template->settings,
            'is_default' => false,
            'created_by' => $user?->id,
        ]);

        // The copy gets its own signature files, so removing one design's
        // signature never takes it off the other.
        $layout = $copy->layout;

        foreach ($layout as $i => $block) {
            if (($block['type'] ?? null) !== 'signatures') {
                continue;
            }

            foreach ($block['slots'] ?? [] as $s => $slot) {
                $layout[$i]['slots'][$s]['image'] = $slot['image'] ? $this->copyFile($slot['image'], $copy) : null;
            }
        }

        $copy->update(['layout' => $layout]);

        return $copy->fresh();
    }

    public function makeDefault(ReportCardTemplate $template): void
    {
        DB::transaction(function () use ($template) {
            ReportCardTemplate::query()->whereKeyNot($template->id)->update(['is_default' => false]);
            $template->update(['is_default' => true]);
        });
    }

    /**
     * Remove a design. Results that used it print in the default design; if
     * it was the default, the next design takes its place.
     */
    public function delete(ReportCardTemplate $template): void
    {
        // A soft delete: the design and its signature images are kept, so a
        // result that printed with it can still be explained later.
        DB::transaction(function () use ($template) {
            $wasDefault = $template->is_default;

            // What the foreign key used to do on a hard delete: results that
            // used it print in the default design from now on.
            ResultSetup::query()->where('report_card_template_id', $template->id)->update(['report_card_template_id' => null]);
            $template->delete();

            if ($wasDefault && ($next = ReportCardTemplate::query()->orderBy('name')->first())) {
                $next->update(['is_default' => true]);
            }
        });
    }

    /**
     * A scanned signature for one person on the design: made a PNG, no
     * bigger than a signature needs, stored privately.
     */
    public function storeSignature(ReportCardTemplate $template, int $slot, UploadedFile $file): ReportCardTemplate
    {
        [$i, $slots] = $this->signatureBlock($template);

        if (! isset($slots[$slot])) {
            throw DomainRefusal::forField('signature', __('That signature is not on this design.'));
        }

        if (! str_starts_with((string) $file->getMimeType(), 'image/')) {
            throw DomainRefusal::forField('signature', __('Upload the signature as a picture — PNG or JPG.'));
        }

        try {
            $png = app(ImageManager::class)->read($file->getRealPath())
                ->scaleDown(self::SIGNATURE_WIDTH, self::SIGNATURE_HEIGHT)
                ->toPng();
        } catch (Throwable) {
            throw DomainRefusal::forField('signature', __('That picture could not be read. Try a PNG or JPG.'));
        }

        $path = "report-cards/signatures/{$template->id}/".Str::random(20).'.png';
        Storage::disk(self::DISK)->put($path, (string) $png);

        $old = $slots[$slot]['image'] ?? null;
        $layout = $template->layout;
        $layout[$i]['slots'][$slot]['image'] = $path;
        $template->update(['layout' => $layout]);

        if ($old) {
            Storage::disk(self::DISK)->delete($old);
        }

        return $template->fresh();
    }

    public function removeSignature(ReportCardTemplate $template, int $slot): ReportCardTemplate
    {
        [$i, $slots] = $this->signatureBlock($template);
        $old = $slots[$slot]['image'] ?? null;

        if (! $old) {
            return $template;
        }

        $layout = $template->layout;
        $layout[$i]['slots'][$slot]['image'] = null;
        $template->update(['layout' => $layout]);
        Storage::disk(self::DISK)->delete($old);

        return $template->fresh();
    }

    /**
     * The design a result's cards print in: its own, else the school's
     * default, else the built-in one. Normalised, with its signatures ready
     * for the PDF.
     *
     * @return array{layout: list<array<string, mixed>>, settings: array<string, mixed>, signatures: array<int, ?string>, name: ?string}
     */
    public function designFor(?ResultSetup $setup): array
    {
        $template = $setup?->report_card_template_id
            ? ReportCardTemplate::query()->find($setup->report_card_template_id)
            : null;

        // Else the design the board's rules name (M12-04: a board-wise card,
        // not one card with flags) - the rules the results were made on.
        if (! $template && $setup?->exists) {
            $version = BoardProfileVersion::query()->whereKey(
                Result::query()->where('result_setup_id', $setup->id)->whereNotNull('board_profile_version_id')->value('board_profile_version_id')
            )->first();
            $design = BoardRules::normalise($version?->rules)['report_card_design'];
            $template = $design ? ReportCardTemplate::query()->find($design) : null;
        }

        $template ??= ReportCardTemplate::query()->where('is_default', true)->first();

        return $this->design($template);
    }

    /**
     * @return array{layout: list<array<string, mixed>>, settings: array<string, mixed>, signatures: array<int, ?string>, name: ?string}
     */
    public function design(?ReportCardTemplate $template): array
    {
        $design = $template
            ? ReportCardLayout::normalise($template->layout, $template->settings)
            : ReportCardLayout::default();

        $slots = collect($design['layout'])->firstWhere('type', 'signatures')['slots'] ?? [];

        return $design + [
            'signatures' => collect($slots)->map(fn ($s) => PrintImage::png(self::DISK, $s['image'] ?? null, self::SIGNATURE_WIDTH))->all(),
            'name' => $template?->name,
        ];
    }

    /**
     * The PDF of some report cards, all of one result, in that result's
     * design - or in the design given, for a preview.
     *
     * @param  list<array<string, mixed>>  $cards  ResultService::reportCard()
     * @param  array<string, mixed>|null  $design  design() / designFor()
     */
    public function pdf(array $cards, ?array $design = null): PrintablePdf
    {
        $design ??= $this->designFor($cards[0]['setup'] ?? null);

        return Pdf::loadView('pdf.report-card', [
            'cards' => $cards,
            'design' => $design,
            'letterhead' => Letterhead::for($cards[0]['school'] ?? null),
        ])->setPaper($design['settings']['paper'], $design['settings']['orientation']);
    }

    // ============================================================ preview

    /**
     * The card the designer previews: the school's latest real result, so a
     * design is judged on its own subjects and names - or a made-up one if
     * no result has been made yet.
     *
     * @return array<string, mixed>
     */
    public function previewCard(): array
    {
        $result = Result::query()
            ->whereHas('setup', fn ($q) => $q->whereNotNull('generated_at'))
            ->latest('id')
            ->first();

        return $result
            ? app(ResultService::class)->reportCard($result)
            : ReportCardSample::card(app(SchoolContext::class)->school(), app(SchoolContext::class)->session()?->name);
    }

    /**
     * What the designer has on screen and not yet saved, so the preview can
     * show it: one per person and design, for half an hour.
     *
     * @param  array<int, mixed>  $layout
     * @param  array<string, mixed>  $settings
     */
    public function stashDraft(User $user, ReportCardTemplate $template, array $layout, array $settings): void
    {
        $design = ReportCardLayout::normalise($layout, $settings);
        $design['layout'] = $this->keepOwnSignatures($design['layout'], $template);

        Cache::put($this->draftKey($user, $template), $design, now()->addMinutes(30));
    }

    /**
     * The design as the preview should show it: the unsaved draft if there
     * is one, else what is saved.
     *
     * @return array{layout: list<array<string, mixed>>, settings: array<string, mixed>, signatures: array<int, ?string>, name: ?string}
     */
    public function previewDesign(User $user, ReportCardTemplate $template, bool $draft): array
    {
        $stashed = $draft ? Cache::get($this->draftKey($user, $template)) : null;

        if (! is_array($stashed)) {
            return $this->design($template);
        }

        $shadow = $template->replicate()->fill(['layout' => $stashed['layout'], 'settings' => $stashed['settings']]);

        return $this->design($shadow);
    }

    public function forgetDraft(User $user, ReportCardTemplate $template): void
    {
        Cache::forget($this->draftKey($user, $template));
    }

    private function draftKey(User $user, ReportCardTemplate $template): string
    {
        return "report-card-draft:{$template->school_id}:{$template->id}:{$user->id}";
    }

    // ============================================================ internals

    /** @return array{0: int, 1: array<int, array<string, mixed>>} the signatures block's index, and its slots */
    private function signatureBlock(ReportCardTemplate $template): array
    {
        foreach ($template->layout ?? [] as $i => $block) {
            if (($block['type'] ?? null) === 'signatures') {
                return [$i, $block['slots'] ?? []];
            }
        }

        throw DomainRefusal::forField('signature', __('This design has no signatures.'));
    }

    /**
     * @param  list<array<string, mixed>>  $layout
     * @return list<array<string, mixed>>
     */
    private function keepOwnSignatures(array $layout, ?ReportCardTemplate $template): array
    {
        $own = $template ? $this->signatureFiles($template->layout ?? []) : [];

        foreach ($layout as $i => $block) {
            if ($block['type'] !== 'signatures') {
                continue;
            }

            foreach ($block['slots'] as $s => $slot) {
                if ($slot['image'] && ! in_array($slot['image'], $own, true)) {
                    $layout[$i]['slots'][$s]['image'] = null;
                }
            }
        }

        return $layout;
    }

    /**
     * @param  array<int, mixed>  $layout
     * @return list<string>
     */
    private function signatureFiles(array $layout): array
    {
        return collect($layout)
            ->where('type', 'signatures')
            ->flatMap(fn ($b) => collect($b['slots'] ?? [])->pluck('image'))
            ->filter()
            ->values()
            ->all();
    }

    private function copyFile(string $path, ReportCardTemplate $to): ?string
    {
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($path)) {
            return null;
        }

        $copy = "report-cards/signatures/{$to->id}/".Str::random(20).'.png';
        $disk->copy($path, $copy);

        return $copy;
    }
}
