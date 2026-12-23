<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\ChatbotAiCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\ChatbotUsageReportService;
use App\Support\Content\Words;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Reports -> Chatbot usage: who asks the chatbot how much, and how often it
 * could answer (owner, 2026-10-05).
 *
 * Read-only and thin: every figure - the tiles, the table, the drawer and the
 * spreadsheet - is ChatbotUsageReportService's. The filters live in the
 * address, so a link (from the chatbot itself, later) can open the report
 * already narrowed.
 */
class ChatbotUsageReport extends Component
{
    use InteractsWithToasts, WithPagination;

    /** Each question list in words, for a removal's confirmation and log line. */
    #[Words]
    private const KIND_WORDS = [
        'questions' => 'questions',
        'answered' => 'answered questions',
        'suggested' => '"Did you mean" questions',
        'unanswered' => 'unanswered questions',
        'denied' => '"Not in role" questions',
        'helpful' => 'questions marked helpful',
        'unhelpful' => 'questions marked not helpful',
    ];

    /** The question waiting on "Remove it?", or null. */
    public ?int $confirmingRemove = null;

    /** "Remove all N in this list?" is open. */
    public bool $confirmingRemoveAll = false;

    public const PER_PAGE = 25;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** A roles.id, null for every role. */
    #[Url]
    public ?int $role = null;

    /** Part of the person's name. */
    #[Url]
    public string $search = '';

    #[Url]
    public string $sort = 'questions';

    #[Url]
    public string $dir = 'desc';

    /** The person open in the drawer, in the address so a link reopens it. */
    #[Url(as: 'person')]
    public ?int $personId = null;

    /**
     * The count open in the drawer as a list of what is behind it, one of
     * ChatbotUsageReportService::LISTS; null shows the person (or nothing).
     */
    #[Url(as: 'list')]
    public ?string $list = null;

    /** Whose count it is; null for everybody the filters let in. */
    #[Url(as: 'of')]
    public ?int $listUser = null;

    public function mount(): void
    {
        $this->authorize('reports.chatbot');

        $this->from = $this->validDate($this->from) ?? $this->monthStart();
        $this->to = $this->validDate($this->to) ?? $this->today();

        if (! array_key_exists($this->sort, ChatbotUsageReportService::SORTS)) {
            $this->sort = 'questions';
        }

        $this->dir = $this->dir === 'asc' ? 'asc' : 'desc';

        if ($this->list !== null && ! in_array($this->list, ChatbotUsageReportService::LISTS, true)) {
            $this->list = null;
            $this->listUser = null;
        }
    }

    public function updated(string $property): void
    {
        // A date cleared or half-typed falls back rather than breaking the query.
        if ($property === 'from') {
            $this->from = $this->validDate($this->from) ?? $this->monthStart();
        }

        if ($property === 'to') {
            $this->to = $this->validDate($this->to) ?? $this->today();
        }

        if (in_array($property, ['from', 'to', 'role', 'search'], true)) {
            $this->resetPage();
            $this->resetPage('listPage');
        }
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use. Counts start biggest first, a name A to Z.
     */
    public function sortOn(string $column): void
    {
        if (! array_key_exists($column, ChatbotUsageReportService::SORTS)) {
            return;
        }

        $this->dir = $this->sort === $column
            ? ($this->dir === 'asc' ? 'desc' : 'asc')
            : ($column === 'name' ? 'asc' : 'desc');
        $this->sort = $column;
        $this->resetPage();
    }

    /** A person clicked: their overview in the drawer. */
    public function open(int $userId): void
    {
        $this->personId = $userId;
        $this->list = null;
        $this->listUser = null;
    }

    /**
     * A count clicked: the questions (or AI calls) behind it, in the drawer.
     * From the person's own overview it keeps the person, for "Back to".
     */
    public function show(string $kind, ?int $userId = null, bool $fromPerson = false): void
    {
        if (! in_array($kind, ChatbotUsageReportService::LISTS, true)) {
            return;
        }

        $this->list = $kind;
        $this->listUser = $userId;

        if (! $fromPerson) {
            $this->personId = null;
        }

        $this->resetPage('listPage');
    }

    /** Back from a list to the person it was opened from. */
    public function backToPerson(): void
    {
        $this->list = null;
        $this->listUser = null;
    }

    /** The drawer closed, whatever it showed. */
    public function closePerson(): void
    {
        $this->personId = null;
        $this->list = null;
        $this->listUser = null;
    }

    /** Ask before removing one question from the open list. */
    public function confirmRemove(int $logId): void
    {
        $this->confirmingRemoveAll = false;
        $this->confirmingRemove = $logId;
    }

    /** Ask before removing every question in the open list. */
    public function confirmRemoveAll(): void
    {
        $this->confirmingRemove = null;
        $this->confirmingRemoveAll = true;
    }

    public function cancelRemove(): void
    {
        $this->confirmingRemove = null;
        $this->confirmingRemoveAll = false;
    }

    /**
     * Remove the one question asked about: soft-deleted and kept. The drawer
     * stays on the same list, which refreshes without it.
     */
    #[Can('reports.chatbot:delete')]
    public function remove(ChatbotUsageReportService $reports): void
    {
        abort_unless($this->confirmingRemove !== null && $this->isQuestionList(), 404);

        $reports->removeQuestion($this->confirmingRemove);

        $this->confirmingRemove = null;
        $this->toast(__('Question removed. It has left this report and the Bot training queue.'));
    }

    /**
     * Remove every question in the open list - exactly its filters: kind,
     * person, dates, role and search.
     */
    #[Can('reports.chatbot:delete')]
    public function removeAll(ChatbotUsageReportService $reports): void
    {
        abort_unless($this->confirmingRemoveAll && $this->isQuestionList(), 404);

        $kind = (string) $this->list;
        $count = $reports->questionList($this->filters(), $kind, $this->listUser)->count();
        $removed = $reports->removeList($this->filters(), $kind, $this->listUser, $this->listDescription($count));

        $this->confirmingRemoveAll = false;
        $this->resetPage('listPage');
        $this->toast(trans_choice('{0}Nothing to remove.|{1}1 question removed.|[2,*]:count questions removed.', $removed, ['count' => number_format($removed)]));
    }

    public function clearFilters(): void
    {
        $this->reset(['role', 'search']);
        $this->from = $this->monthStart();
        $this->to = $this->today();
        $this->resetPage();
    }

    /** Every matching person as a spreadsheet, not just the page on screen. */
    #[Can('reports.chatbot')]
    public function export(): StreamedResponse
    {
        $filters = $this->filters();
        [$from, $to] = $filters['from'] <= $filters['to'] ? [$filters['from'], $filters['to']] : [$filters['to'], $filters['from']];

        return app(ChatbotUsageReportService::class)->download($filters, 'chatbot-usage-'.$from.'-to-'.$to.'.xlsx');
    }

    /** @return array{from: string, to: string, role_id: ?int, search: string, sort: string, dir: string} */
    private function filters(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'role_id' => $this->role,
            'search' => $this->search,
            'sort' => $this->sort,
            'dir' => $this->dir,
        ];
    }

    /** Questions can be removed from a question list, never from the AI calls. */
    private function isQuestionList(): bool
    {
        return $this->list !== null && $this->list !== 'ai_calls'
            && in_array($this->list, ChatbotUsageReportService::LISTS, true);
    }

    /**
     * The open list in words, for the confirmation and the activity log:
     * "10 unanswered questions of School Admin from 01/10 to 05/10".
     */
    private function listDescription(int $count): string
    {
        $what = self::KIND_WORDS[(string) $this->list] ?? 'questions';
        $who = $this->listUser ? User::query()->whereKey($this->listUser)->value('name') : null;
        $from = Carbon::parse(min($this->from, $this->to))->format('d/m');
        $to = Carbon::parse(max($this->from, $this->to))->format('d/m');

        return $who
            ? __(':count :what of :name from :from to :to', ['count' => number_format($count), 'what' => __($what), 'name' => $who, 'from' => $from, 'to' => $to])
            : __(':count :what of all users from :from to :to', ['count' => number_format($count), 'what' => __($what), 'from' => $from, 'to' => $to]);
    }

    private function today(): string
    {
        return now()->timezone(ChatbotUsageReportService::TIMEZONE)->toDateString();
    }

    private function monthStart(): string
    {
        return now()->timezone(ChatbotUsageReportService::TIMEZONE)->startOfMonth()->toDateString();
    }

    private function validDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $reports = app(ChatbotUsageReportService::class);
        $filters = $this->filters();

        $people = $reports->query($filters)->paginate(self::PER_PAGE);
        $rows = collect($people->items())->map(fn (object $row) => $reports->row($row))->all();

        $person = $this->personId && $this->list === null ? $reports->person($this->personId, $filters) : null;

        return view('livewire.reports.chatbot-usage-report', [
            'people' => $people,
            'rows' => $rows,
            'summary' => $reports->summary($filters),
            'sources' => $reports->sources($filters),
            // From the roles table, as Settings -> Permissions lists them:
            // the roles that sign in.
            'roles' => Role::query()->signsIn()->ordered()->pluck('name', 'id')->all(),
            'person' => $person,
            'listing' => $this->list !== null ? $this->listing($reports, $filters) : null,
            'range' => [
                'from' => min($this->from, $this->to),
                'to' => max($this->from, $this->to),
            ],
        ]);
    }

    /**
     * The open list: what it is, for whom, and a page of its lines.
     *
     * @param  array{from: string, to: string, role_id: ?int, search: string, sort: string, dir: string}  $filters
     * @return array{kind: string, who: ?string, back: ?string, page: LengthAwarePaginator<int, mixed>, lines: list<array<string, mixed>>, describe: ?string}
     */
    private function listing(ChatbotUsageReportService $reports, array $filters): array
    {
        $kind = (string) $this->list;

        $page = $kind === 'ai_calls'
            ? $reports->aiCallList($filters, $this->listUser)->paginate(ChatbotUsageReportService::LIST_PAGE, pageName: 'listPage')
            : $reports->questionList($filters, $kind, $this->listUser)->paginate(ChatbotUsageReportService::LIST_PAGE, pageName: 'listPage');

        // The last line of a later page removed: show the page before, not an
        // empty one.
        if ($page->isEmpty() && $page->currentPage() > 1) {
            $this->setPage(max(1, $page->lastPage()), 'listPage');

            return $this->listing($reports, $filters);
        }

        $lines = collect($page->items())
            ->map(fn ($item) => $item instanceof ChatbotAiCall ? $reports->aiCallLine($item) : $reports->questionLine($item))
            ->values()
            ->all();

        return [
            'kind' => $kind,
            'who' => $this->listUser ? User::query()->whereKey($this->listUser)->value('name') : null,
            'back' => $this->personId ? User::query()->whereKey($this->personId)->value('name') : null,
            'page' => $page,
            'lines' => $lines,
            // What "Remove all" takes, in words, for its button and its question.
            'describe' => $kind === 'ai_calls' ? null : $this->listDescription($page->total()),
        ];
    }
}
