<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Support\Content\UiTextStore;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * The words the application says, and the school's own (M22-08).
 *
 * Every user-facing string is written `__('…')`, and every one of them is a
 * key in one JSON file (storage/app/content/en.json): key = the code's words,
 * value = what the screen shows. One key is said on every page that uses it,
 * so changing "Save" here changes every Save button. The page filter comes
 * from resources/content/pages.json, which `content:scan` writes.
 *
 * Export downloads the file (all of it, one page, or only what was changed);
 * Import reads such a file back, shows what it would change, and changes it
 * only after a confirm.
 *
 * **Super admin only**, and twice over: the route carries `can:settings.content`
 * and mount asks the role directly.
 */
#[Layout('components.layouts.app')]
class ContentMaster extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    /** An imported file is a text list, never big. */
    private const IMPORT_MAX_KB = 2048;

    #[Url]
    public string $search = '';

    #[Url]
    public string $screen = '';

    /** Only what the school has reworded. */
    #[Url]
    public bool $changed = false;

    public int $perPage = 25;

    /** The key open for editing (its sha1), and what is being typed into it. */
    public ?string $editingKey = null;

    public string $draft = '';

    /** Import drawer. */
    public bool $importOpen = false;

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    /** @var array{change: int, back: int, same: int, new: int, skipped: int, examples: list<array{key: string, from: string, to: string}>}|null */
    public ?array $preview = null;

    public bool $confirmImport = false;

    public function mount(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'screen', 'changed', 'perPage'], true)) {
            $this->resetPage();
            $this->editingKey = null;
        }
    }

    // ---------------------------------------------------------- one key

    public function edit(string $key): void
    {
        $source = $this->sourceOf($key);

        if ($source === null) {
            return;
        }

        $this->editingKey = $key;
        $this->draft = $this->store()->all()[$source] ?? $source;
        $this->resetValidation();
    }

    public function cancel(): void
    {
        $this->editingKey = null;
        $this->draft = '';
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $this->validate([
            'draft' => ['required', 'string', 'max:2000'],
        ], attributes: ['draft' => __('wording')]);

        $source = $this->sourceOf((string) $this->editingKey);

        if ($source === null) {
            return;
        }

        $this->store()->set($source, $this->draft);

        $this->editingKey = null;
        $this->toast(__('Saved. Every screen that says this now says it your way.'));
    }

    /** Back to the words the application ships with. */
    public function useOriginal(string $key): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $source = $this->sourceOf($key);

        if ($source === null) {
            return;
        }

        $this->store()->restore($source);

        $this->editingKey = null;
        $this->toast(__('Put back the application’s own words.'));
    }

    // ------------------------------------------------------------ import

    public function openImport(): void
    {
        $this->importOpen = true;
        $this->clearFile();
    }

    public function closeImport(): void
    {
        $this->importOpen = false;
        $this->clearFile();
    }

    public function clearFile(): void
    {
        $this->file = null;
        $this->preview = null;
        $this->confirmImport = false;
        $this->resetValidation('file');
    }

    /** A file was picked: read it and show what it would change. */
    public function updatedFile(): void
    {
        $this->preview = null;
        $this->confirmImport = false;

        $this->validate(['file' => ['required', 'file', 'max:'.self::IMPORT_MAX_KB]], attributes: ['file' => __('file')]);

        $map = $this->readImport();

        if ($map === null) {
            return;
        }

        $current = $this->store()->all();
        $preview = ['change' => 0, 'back' => 0, 'same' => 0, 'new' => 0, 'skipped' => $map['skipped'], 'examples' => []];

        foreach ($map['texts'] as $key => $value) {
            $now = $current[$key] ?? null;

            if ($now === null) {
                $preview['new']++;
            } elseif ($now === $value) {
                $preview['same']++;

                continue;
            } elseif ($value === $key) {
                $preview['back']++;
            } else {
                $preview['change']++;
            }

            if (count($preview['examples']) < 8) {
                $preview['examples'][] = ['key' => $key, 'from' => $now ?? $key, 'to' => $value];
            }
        }

        $this->preview = $preview;
    }

    public function askImport(): void
    {
        if ($this->preview !== null && $this->preview['change'] + $this->preview['back'] + $this->preview['new'] > 0) {
            $this->confirmImport = true;
        }
    }

    public function cancelImport(): void
    {
        $this->confirmImport = false;
    }

    public function import(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);

        $map = $this->readImport();

        if ($map === null) {
            $this->confirmImport = false;

            return;
        }

        $changed = $this->store()->setMany($map['texts']);

        $this->closeImport();
        $this->resetPage();
        $this->toast(trans_choice('{0}Nothing changed.|{1}1 text changed on every screen that says it.|[2,*]:count texts changed on every screen that says them.', $changed, ['count' => $changed]));
    }

    /**
     * The uploaded file as key => value, or null (with the reason on the
     * file field) when it is not a JSON list of texts.
     *
     * @return array{texts: array<string, string>, skipped: int}|null
     */
    private function readImport(): ?array
    {
        if (! $this->file instanceof TemporaryUploadedFile) {
            $this->addError('file', __('Pick a JSON file first.'));

            return null;
        }

        $data = json_decode((string) $this->file->get(), true);

        if (! is_array($data) || array_is_list($data) && $data !== []) {
            $this->addError('file', __('This is not a JSON file of texts. Use a file made by Export JSON: { "text in the code": "what the screen shows" }.'));

            return null;
        }

        $texts = [];
        $skipped = 0;

        foreach ($data as $key => $value) {
            $key = trim((string) $key);

            // Only plain text: a number, a list or an empty value is not a
            // wording, and a key without a space or with a dot is a language
            // file's, not ours. Never a text the ERP fills in or data from
            // the records (editable()).
            if ($key === '' || ! is_string($value) || trim($value) === '' || mb_strlen($value) > 2000
                || (! str_contains($key, ' ') && str_contains($key, '.'))
                || ! $this->store()->editable($key)) {
                $skipped++;

                continue;
            }

            $texts[$key] = trim($value);
        }

        if ($texts === []) {
            $this->addError('file', __('No text in this file can be used.'));

            return null;
        }

        return ['texts' => $texts, 'skipped' => $skipped];
    }

    // ------------------------------------------------------------ the list

    public function render()
    {
        $store = $this->store();
        $all = $store->all();
        $pages = $store->pages();
        $where = $store->pagesByKey();

        $keys = array_keys($all);

        if ($this->screen !== '' && isset($pages[$this->screen])) {
            $keys = array_values(array_intersect($keys, $pages[$this->screen]));
        }

        if ($this->changed) {
            $keys = array_values(array_filter($keys, fn ($key) => $all[$key] !== $key));
        }

        $search = mb_strtolower(trim($this->search));

        if ($search !== '') {
            $keys = array_values(array_filter($keys, fn ($key) => str_contains(mb_strtolower($key), $search)
                || str_contains(mb_strtolower($all[$key]), $search)));
        }

        $perPage = max(10, min(100, $this->perPage));
        $page = $this->getPage();

        $rows = collect(array_slice($keys, ($page - 1) * $perPage, $perPage))->map(fn (string $key) => [
            'id' => sha1($key),
            'source' => $key,
            'text' => $all[$key],
            'changed' => $all[$key] !== $key,
            'pages' => $where[$key] ?? [],
        ]);

        $paginator = (new LengthAwarePaginator($rows, count($keys), $perPage, $page, [
            'path' => route('settings.content'),
            'pageName' => 'page',
        ]))->withQueryString();

        return view('livewire.settings.content-master', [
            'rows' => $paginator,
            'changedCount' => count(array_filter($all, fn ($value, $key) => $value !== $key, ARRAY_FILTER_USE_BOTH)),
            'total' => count($all),
            'screens' => array_keys($pages),
            'pageCount' => count($pages),
        ]);
    }

    private function sourceOf(string $key): ?string
    {
        foreach (array_keys($this->store()->all()) as $source) {
            if (sha1($source) === $key) {
                return $source;
            }
        }

        return null;
    }

    private function store(): UiTextStore
    {
        return app(UiTextStore::class);
    }
}
