<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\BoardProfileVersion;
use App\Models\ReportCardTemplate;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\BoardProfileService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\BoardRules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\TcFormats;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * System → Board rules (M01-05, ADR-019).
 *
 * What the school's board - and any other board a class follows - means for
 * results: best of how many subjects, which are always counted, the
 * compartment and attendance a new result starts with, the report card
 * design. In versions dated from the day a circular takes effect; one a
 * result was made on is read-only, and a change is a new version.
 *
 * Thin by ADR-002: every rule is BoardProfileService's and BoardRules'.
 */
class BoardProfile extends Component
{
    use InteractsWithToasts;

    /** The version open for editing, in the URL so a link reopens it. */
    #[Url(as: 'version')]
    public ?int $versionId = null;

    /** @var array{effective_from: string, reference: string, best_of: string, always_counted: list<string>, compartment_limit: string, min_attendance: string, report_card_design: string, tc_format: string} */
    public array $form = [];

    /** Starting a board's first rules: which template, from when. @var array<int, array{template: string, from: string}> */
    public array $start = [];

    /** A new version from a later day, per board. @var array<int, string> */
    public array $newFrom = [];

    /** @var array<int, string> class id => board id ('' = the school's) */
    public array $classBoards = [];

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        $this->authorizeManage();
        $this->loadClassBoards();

        if ($this->versionId) {
            $this->open($this->versionId);
        }
    }

    public function open(int $id): void
    {
        $version = BoardProfileVersion::find($id);

        if (! $version) {
            $this->versionId = null;

            return;
        }

        $rules = BoardRules::normalise($version->rules);

        $this->versionId = $version->id;
        $this->form = [
            'effective_from' => $version->effective_from->toDateString(),
            'reference' => (string) $version->reference,
            'best_of' => (string) ($rules['best_of'] ?? ''),
            'always_counted' => $rules['always_counted'],
            'compartment_limit' => (string) ($rules['compartment_limit'] ?? ''),
            'min_attendance' => (string) ($rules['min_attendance'] ?? ''),
            'report_card_design' => (string) ($rules['report_card_design'] ?? ''),
            'tc_format' => (string) ($rules['tc_format'] ?? ''),
        ];
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->versionId = null;
        $this->form = [];
        $this->resetErrorBag();
    }

    #[Can('settings.board:add')]
    public function startFrom(int $boardId, BoardProfileService $boards): void
    {
        $this->authorizeManage();
        $pick = $this->start[$boardId] ?? [];

        $version = $this->attempt(fn () => $boards->createFromTemplate(
            (string) ($pick['template'] ?? ''),
            $boardId,
            (string) ($pick['from'] ?? ''),
            auth()->user(),
        ), "start.{$boardId}.");

        if ($version) {
            $this->open($version->id);
            $this->toast(__('Rules started. Check every number against the board’s circular, and put its reference in.'));
        }
    }

    #[Can('settings.board:add')]
    public function newVersion(int $versionId, BoardProfileService $boards): void
    {
        $this->authorizeManage();
        $version = BoardProfileVersion::find($versionId);

        if (! $version) {
            return;
        }

        $made = $this->attempt(fn () => $boards->newVersionFrom($version, (string) ($this->newFrom[$version->board_id] ?? ''), auth()->user()), "newFrom.{$version->board_id}.");

        if ($made) {
            $this->newFrom[$version->board_id] = '';
            $this->open($made->id);
            $this->toast(__('New version from :date. Change what the circular changed, then save.', ['date' => $made->effective_from->format('d/m/Y')]));
        }
    }

    #[Can('settings.board:edit')]
    public function save(BoardProfileService $boards): void
    {
        $this->authorizeManage();
        $version = $this->versionId ? BoardProfileVersion::find($this->versionId) : null;

        if (! $version) {
            return;
        }

        $saved = $this->attempt(fn () => $boards->save([
            'effective_from' => $this->form['effective_from'] ?? '',
            'reference' => $this->form['reference'] ?? '',
            'rules' => [
                'best_of' => $this->form['best_of'] ?? null,
                'always_counted' => $this->form['always_counted'] ?? [],
                'compartment_limit' => $this->form['compartment_limit'] ?? null,
                'min_attendance' => $this->form['min_attendance'] ?? null,
                'report_card_design' => $this->form['report_card_design'] ?? null,
                'tc_format' => $this->form['tc_format'] ?? null,
            ],
        ], $version, auth()->user()), 'form.');

        if ($saved) {
            $this->open($saved->id);
            $this->toast(__('Saved. Results made from :date follow these rules.', ['date' => $saved->effective_from->format('d/m/Y')]));
        }
    }

    #[Can('settings.board:delete')]
    public function delete(BoardProfileService $boards): void
    {
        $this->authorizeManage();
        $version = $this->confirmingDelete ? BoardProfileVersion::find($this->confirmingDelete) : null;
        $this->confirmingDelete = null;

        if ($version && $this->attempt(fn () => $boards->delete($version) ?? true)) {
            $this->close();
            $this->toast(__('Version removed.'));
        }
    }

    public function updatedClassBoards(mixed $value, string $classId): void
    {
        if ($this->denies('settings.board:edit')) {
            return;
        }

        $this->authorizeManage();
        $class = SchoolClass::find((int) $classId);

        if ($class && $this->attempt(fn () => app(BoardProfileService::class)->setClassBoard($class, $value === '' ? null : (int) $value) ?? true)) {
            $this->toast(__(':class follows :board.', [
                'class' => $class->name,
                'board' => app(LookupCatalogue::class)->label($class->fresh()->board_id ?: app(SchoolContext::class)->school()?->board_id) ?? __('the school’s board'),
            ]));
        }

        $this->loadClassBoards();
    }

    private function loadClassBoards(): void
    {
        $this->classBoards = SchoolClass::query()->ordered()->get()
            ->mapWithKeys(fn (SchoolClass $c) => [$c->id => (string) ($c->board_id ?? '')])
            ->all();
    }

    private function attempt(callable $call, string $prefix = ''): mixed
    {
        $this->resetErrorBag();

        try {
            return $call();
        } catch (DomainRefusal $e) {
            // The field the service names, under the part of the screen it came from.
            $e->field ? $this->addError($prefix.$e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return null;
        }
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()?->can(BoardProfileService::MANAGE), 403);
    }

    #[Layout('components.layouts.app')]
    public function render(BoardProfileService $boards)
    {
        $school = app(SchoolContext::class)->school();
        $version = $this->versionId ? BoardProfileVersion::query()->withCount('results')->find($this->versionId) : null;

        return view('livewire.settings.board-profile', [
            'boards' => $boards->boards(),
            'version' => $version,
            'boardOptions' => collect(app(LookupCatalogue::class)->options('board'))
                ->mapWithKeys(fn ($label, $code) => [app(LookupCatalogue::class)->find('board', $code) => $label])
                ->all(),
            'schoolBoard' => $school?->boardLabel(),
            'classes' => SchoolClass::query()->ordered()->get(),
            'templates' => BoardRules::templates($school?->board_code),
            // The subjects that count in the total - the ones a rule can
            // pick (best of N, an additional subject) - by the code the rules
            // name them with. A graded or marks-or-grade subject counts in none.
            'subjects' => Subject::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
                ->filter(fn (Subject $s) => $s->countsInTotal())
                ->mapWithKeys(fn (Subject $s) => [strtoupper($s->code) => $s->fullLabel()])
                ->all(),
            'designs' => ReportCardTemplate::query()->ordered()->pluck('name', 'id')->all(),
            'tcFormats' => TcFormats::options(),
        ])->title(__('Board rules'));
    }
}
