<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\School;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * Theme & fonts: how the application looks.
 *
 *   - **the colour theme** - one of three brand families;
 *   - **font sizes** - one size a kind of text (page title, body text, labels,
 *     buttons, inputs...);
 *   - **light or dark** - also from the moon in the top bar.
 *
 * Two layers, in this order:
 *
 *   1. **the person's own** (`users.appearance`, `users.theme_mode`) - what one
 *      teacher picks changes nobody else's screen (owner, 2026-09-14);
 *   2. **the school's look** (`schools.default_appearance`) - set by someone
 *      allowed `settings.appearance.everyone`, it is what everyone without a
 *      look of their own sees, new users included;
 *
 * and after both, the look the app was built with. Applying a look to everyone
 * stores the school's look and clears every person's own, so all follow it
 * until they choose again.
 *
 * The one writer of all three columns.
 *
 * The look itself lives in resources/css/app.css: a theme is `data-brand` on
 * <html>, a mode is `data-mode`, and each size is a `--fs-*` custom property
 * that every text class reads. This class only decides the values and keeps
 * them in range - the 14px floor included, where the app already held it.
 */
class AppearanceService
{
    public const MODES = ['light', 'dark'];

    public const DEFAULT_BRAND = 'copper';

    public const DEFAULT_MODE = 'light';

    /** Who may make one look everybody's. */
    public const EVERYONE = 'settings.appearance.everyone';

    /** The cookie that keeps the last signed-in look on a browser. */
    public const DEVICE_COOKIE = 'look';

    public function __construct(private readonly SchoolContext $context) {}

    /** @return array<string, array{label: string, note: string}> */
    public static function brands(): array
    {
        return [
            'copper' => ['label' => __('Copper'), 'note' => __('Warm copper and coffee — the original look.')],
            'forest' => ['label' => __('Forest'), 'note' => __('Deep green: calm, fresh and easy on the eyes.')],
            'royal' => ['label' => __('Royal blue'), 'note' => __('Classic school blue, crisp and formal.')],
        ];
    }

    /**
     * Every kind of text the app sizes, in the order a page reads.
     *
     * @return array<string, array{label: string, tags: list<string>, where: string, sample: string, default: int, min: int, max: int}>
     */
    public static function sizes(): array
    {
        return [
            'display' => ['label' => __('Page title'), 'tags' => ['h1'], 'where' => __('The big heading at the top of every page'), 'sample' => __('Marks entry'), 'default' => 40, 'min' => 28, 'max' => 56],
            'title' => ['label' => __('Section title'), 'tags' => ['h2'], 'where' => __('Headings of panels, forms and sections'), 'sample' => __('Class VIII · English'), 'default' => 24, 'min' => 18, 'max' => 36],
            'heading' => ['label' => __('Card heading'), 'tags' => ['h3', 'h4'], 'where' => __('Headings inside cards, drawers and lists'), 'sample' => __('Half Yearly'), 'default' => 20, 'min' => 16, 'max' => 30],
            'lead' => ['label' => __('Page introduction'), 'tags' => ['p.lead'], 'where' => __('The sentence under a page title'), 'sample' => __('Pick a subject and type the marks.'), 'default' => 17, 'min' => 14, 'max' => 22],
            'body' => ['label' => __('Body text'), 'tags' => ['p', 'td', 'li', 'a'], 'where' => __('Most text: names, table cells, sentences'), 'sample' => __('Aarav Sharma scored 72.5 in English.'), 'default' => 15, 'min' => 14, 'max' => 20],
            'base' => ['label' => __('Base text'), 'tags' => ['body'], 'where' => __('Any text without a size of its own'), 'sample' => __('The quick brown fox jumps over the lazy dog.'), 'default' => 16, 'min' => 14, 'max' => 20],
            'small' => ['label' => __('Small text'), 'tags' => ['small'], 'where' => __('Help lines, counts, the second line under a name'), 'sample' => __('Saved at 10:42 · 28 of 40 done'), 'default' => 14, 'min' => 14, 'max' => 18],
            'label' => ['label' => __('Labels & table headings'), 'tags' => ['label', 'th'], 'where' => __('Capital labels above fields and columns'), 'sample' => 'CLASS · SECTION', 'default' => 14, 'min' => 14, 'max' => 18],
            'button' => ['label' => __('Buttons & badges'), 'tags' => ['button', '.badge'], 'where' => __('Words on buttons and status chips'), 'sample' => 'SAVE · SUBMITTED', 'default' => 14, 'min' => 14, 'max' => 18],
            'input' => ['label' => __('Inputs & dropdowns'), 'tags' => ['input', 'select', 'textarea'], 'where' => __('What people type and pick'), 'sample' => __('Class VIII — Section A'), 'default' => 15, 'min' => 14, 'max' => 20],
            'nav' => ['label' => __('Sidebar menu'), 'tags' => ['nav a'], 'where' => __('Page names in the menu on the left'), 'sample' => __('Student attendance'), 'default' => 15, 'min' => 14, 'max' => 18],
            'figure' => ['label' => __('Big numbers'), 'tags' => ['.stat'], 'where' => __('Figures on tiles and totals'), 'sample' => '1,248', 'default' => 36, 'min' => 24, 'max' => 48],
            'card' => ['label' => __('Card labels on phones'), 'tags' => ['td::before'], 'where' => __('The small capitals beside each value when a table turns into cards'), 'sample' => 'ROLL NO. · TOTAL', 'default' => 11, 'min' => 11, 'max' => 16],
        ];
    }

    /**
     * This person's look, defaults filled in: their own if they chose one,
     * else the school's, else the look the app was built with. Nobody signed
     * in gets the school's look here; the sign-in page reads signInLook().
     *
     * @return array{brand: string, sizes: array<string, int>}
     */
    public function current(?User $user): array
    {
        return $this->filled($user?->appearance ?? $this->schoolSaved());
    }

    /**
     * The school's look, defaults filled in - what anyone without their own sees.
     *
     * @return array{brand: string, sizes: array<string, int>, mode: string}
     */
    public function schoolLook(): array
    {
        $saved = $this->schoolSaved();

        return [...$this->filled($saved), 'mode' => $this->validMode($saved['mode'] ?? null) ?? self::DEFAULT_MODE];
    }

    /**
     * Save this person's theme and sizes. Sizes left out go back to their
     * default. A look identical to the school's stores nothing, so that person
     * simply follows the school.
     *
     * @param  array<string, mixed>  $sizes  role => px
     * @return array{brand: string, sizes: array<string, int>}
     */
    public function save(User $user, string $brand, array $sizes): array
    {
        $look = $this->validated($brand, $sizes);

        $user->forceFill([
            'appearance' => $this->filled($look) == $this->filled($this->schoolSaved()) ? null : $look,
        ])->save();

        return $this->current($user);
    }

    /**
     * Make this look the whole school's: store it as the school's look and
     * clear every person's own theme, sizes and light or dark, so all of them
     * see it. Anyone may choose their own again afterwards.
     *
     * @param  array<string, mixed>  $sizes  role => px
     * @return int how many people it reached
     */
    public function applyToEveryone(User $by, string $brand, array $sizes, string $mode): int
    {
        $look = $this->validated($brand, $sizes);

        if ($this->validMode($mode) === null) {
            throw DomainRefusal::forField('mode', __('The mode is light or dark.'));
        }

        $school = $this->context->school()
            ?? throw new DomainRefusal(__('Set the school up first, then its look.'));

        $default = $look['brand'] === self::DEFAULT_BRAND && $look['sizes'] === [] && $mode === self::DEFAULT_MODE
            ? null
            : [...$look, 'mode' => $mode];

        $reached = DB::transaction(function () use ($school, $default) {
            $school->forceFill(['default_appearance' => $default])->save();

            // Users carry no school of their own: one installation is one
            // school (SchoolContext), so every account is this school's.
            $reached = User::query()->lockForUpdate()->count();

            User::query()->update(['appearance' => null, 'theme_mode' => null]);

            return $reached;
        });

        // The one who applied it is usually the signed-in user; the rest of
        // this request should already see them following the school.
        $by->refresh();

        return $reached;
    }

    /** How many people "everyone" is today. */
    public function everyoneCount(): int
    {
        return User::query()->count();
    }

    /**
     * The sizes that differ from the defaults, as the style attribute of
     * <html>: "--fs-body: 17px; --fs-label: 15px". Empty when nothing differs.
     */
    public function cssVariables(?User $user): string
    {
        return $this->sizeVariables($this->current($user)['sizes']);
    }

    /**
     * The same style attribute for a set of sizes already filled in.
     *
     * @param  array<string, int>  $sizes
     */
    public function sizeVariables(array $sizes): string
    {
        $roles = self::sizes();

        return collect($sizes)
            ->reject(fn (int $px, string $key) => $px === $roles[$key]['default'])
            ->map(fn (int $px, string $key) => "--fs-{$key}: {$px}px")
            ->join('; ');
    }

    /**
     * This person's whole look as this browser keeps it for the sign-in page
     * (RememberLook): theme, the sizes that differ, light or dark.
     *
     * @return array{brand: string, sizes: array<string, int>, mode: string}
     */
    public function remembered(User $user): array
    {
        $roles = self::sizes();
        $look = $this->current($user);

        return [
            'brand' => $look['brand'],
            'sizes' => array_filter($look['sizes'], fn (int $px, string $key) => $px !== $roles[$key]['default'], ARRAY_FILTER_USE_BOTH),
            'mode' => $this->modeFor($user),
        ];
    }

    /**
     * The sign-in page's look: the one last signed in on this browser (the
     * DEVICE_COOKIE value), else the look the app was built with - copper,
     * light, default sizes (owner, 2026-09-15). The cookie is read, never
     * trusted - anything out of range falls back to its default.
     *
     * @return array{brand: string, sizes: array<string, int>, mode: string}
     */
    public function signInLook(mixed $remembered): array
    {
        $saved = is_string($remembered) ? json_decode($remembered, true) : null;

        if (! is_array($saved)) {
            return [...$this->filled(null), 'mode' => self::DEFAULT_MODE];
        }

        return [
            ...$this->filled(['brand' => $saved['brand'] ?? null, 'sizes' => is_array($saved['sizes'] ?? null) ? $saved['sizes'] : []]),
            'mode' => $this->validMode($saved['mode'] ?? null) ?? self::DEFAULT_MODE,
        ];
    }

    /** This person's own light or dark, else the school's, else light. */
    public function modeFor(?User $user): string
    {
        return $this->validMode($user?->theme_mode)
            ?? $this->validMode($this->schoolSaved()['mode'] ?? null)
            ?? self::DEFAULT_MODE;
    }

    public function setMode(User $user, string $mode): string
    {
        if ($this->validMode($mode) === null) {
            throw DomainRefusal::forField('mode', __('The mode is light or dark.'));
        }

        $user->forceFill(['theme_mode' => $mode])->save();

        return $mode;
    }

    /**
     * The one check for a theme and its sizes, for a person's look and the
     * school's alike.
     *
     * @param  array<string, mixed>  $sizes
     * @return array{brand: string, sizes: array<string, int>} sizes only where they differ from the default
     */
    private function validated(string $brand, array $sizes): array
    {
        if (! array_key_exists($brand, self::brands())) {
            throw DomainRefusal::forField('brand', __('Pick one of the three colour themes.'));
        }

        $changed = [];

        foreach (self::sizes() as $key => $role) {
            $raw = $sizes[$key] ?? $role['default'];
            $value = filter_var($raw, FILTER_VALIDATE_INT);

            if ($value === false) {
                throw DomainRefusal::forField("sizes.{$key}", __(':label is a whole number of pixels.', ['label' => $role['label']]));
            }

            if ($value < $role['min'] || $value > $role['max']) {
                throw DomainRefusal::forField("sizes.{$key}", __(':label can be :min to :max px.', ['label' => $role['label'], 'min' => $role['min'], 'max' => $role['max']]));
            }

            if ($value !== $role['default']) {
                $changed[$key] = $value;
            }
        }

        return ['brand' => $brand, 'sizes' => $changed];
    }

    /**
     * A stored look with the defaults filled in; anything out of range is
     * read as its default.
     *
     * @param  array<string, mixed>|null  $saved
     * @return array{brand: string, sizes: array<string, int>}
     */
    private function filled(?array $saved): array
    {
        $saved ??= [];
        $brand = is_string($saved['brand'] ?? null) && array_key_exists($saved['brand'], self::brands()) ? $saved['brand'] : self::DEFAULT_BRAND;
        $sizes = [];

        foreach (self::sizes() as $key => $role) {
            $value = $saved['sizes'][$key] ?? null;
            $sizes[$key] = is_int($value) && $value >= $role['min'] && $value <= $role['max'] ? $value : $role['default'];
        }

        return ['brand' => $brand, 'sizes' => $sizes];
    }

    /** @return array<string, mixed>|null */
    private function schoolSaved(): ?array
    {
        $school = $this->context->school();

        return $school instanceof School && is_array($school->default_appearance) ? $school->default_appearance : null;
    }

    private function validMode(mixed $mode): ?string
    {
        return in_array($mode, self::MODES, true) ? $mode : null;
    }
}
