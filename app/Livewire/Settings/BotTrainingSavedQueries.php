<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\ChatbotSavedQuery;
use App\Models\User;
use App\Services\Chatbot\Training\SavedQueryAdmin;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Settings -> Bot training -> Saved queries (chatbot-rag-plan.md §10): the
 * list of queries the bot runs again without Claude, and a drawer for one
 * of them - its SQL (read only), its phrasings by language with Remove, the
 * phrasings it shares with another query (a red box), its learnt
 * follow-ups with Remove (§9.4), and "Run as me".
 *
 * Mounted by BotTraining's view on that tab. Thin (ADR-002): every read and
 * write is SavedQueryAdmin's. Opening it is chatbot.train, as the page;
 * switching a query or removing a phrasing or a follow-up is the page's Edit. "Run as me"
 * needs only the page: it runs under the signed-in person's own scope, so it
 * shows nothing their own chat would not.
 */
class BotTrainingSavedQueries extends Component
{
    use InteractsWithToasts, WithPagination;

    /** Rows of a "Run as me" result kept on the screen - the rest is counted. */
    public const RUN_ROWS = 50;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** pending | approved | off, '' for all. */
    #[Url(as: 'status', except: '')]
    public string $status = '';

    /** The saved query open in the drawer. */
    #[Url(as: 'query')]
    public ?int $openId = null;

    /** The phrasing waiting on "Remove it?". */
    public ?int $removingPhrasing = null;

    /** The learnt follow-up waiting on "Remove it?". */
    public ?int $removingFollowup = null;

    // "Run as me" boxes - only those the open query needs are shown.
    public ?int $runClass = null;

    public ?int $runSection = null;

    public string $runDate = '';

    public string $runFrom = '';

    public string $runTo = '';

    /** YYYY-MM */
    public string $runMonth = '';

    public string $runGender = '';

    public string $runNumber = '';

    /**
     * The last "Run as me" result: at most RUN_ROWS rows, so the payload stays small.
     *
     * @var array{ok: bool, error: ?string, columns: list<string>, rows: list<list<string>>, total: int, truncated: bool}|null
     */
    public ?array $result = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('chatbot.train'), 403);

        if (! in_array($this->status, ['', ChatbotSavedQuery::PENDING, ChatbotSavedQuery::APPROVED, ChatbotSavedQuery::OFF], true)) {
            $this->status = '';
        }

        if ($this->openId !== null && $this->admin()->find($this->openId) === null) {
            $this->openId = null;
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /** A new class empties the section; it is never picked for the person. */
    public function updatedRunClass(): void
    {
        $this->runSection = null;
    }

    public function open(int $id): void
    {
        if ($this->admin()->find($id) === null) {
            $this->toastError(__('That saved query is no longer there.'));

            return;
        }

        $this->openId = $id;
        $this->reset('result', 'removingPhrasing', 'removingFollowup', 'runClass', 'runSection', 'runFrom', 'runTo', 'runGender', 'runNumber');
        $this->runDate = now()->format('Y-m-d');
        $this->runMonth = now()->format('Y-m');
    }

    public function close(): void
    {
        $this->openId = null;
        $this->reset('result', 'removingPhrasing', 'removingFollowup');
    }

    #[Can('chatbot.train:edit')]
    public function switch(int $id, bool $on): void
    {
        try {
            $this->admin()->switch($id, $on, $this->user());
        } catch (InvalidArgumentException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($on
            ? __('Switched on. The bot answers this question without Claude now.')
            : __('Switched off. The bot asks Claude for this question again.'));
    }

    #[Can('chatbot.train:edit')]
    public function removePhrasing(): void
    {
        if ($this->removingPhrasing === null) {
            return;
        }

        try {
            $this->admin()->removePhrasing($this->removingPhrasing, $this->user());
        } catch (InvalidArgumentException $e) {
            $this->toastError($e->getMessage());
            $this->removingPhrasing = null;

            return;
        }

        $this->removingPhrasing = null;
        $this->toast(__('Phrasing removed. Questions asked this way go to Claude again.'));
    }

    #[Can('chatbot.train:edit')]
    public function removeFollowup(): void
    {
        if ($this->removingFollowup === null) {
            return;
        }

        try {
            $this->admin()->removeFollowup($this->removingFollowup, $this->user());
        } catch (InvalidArgumentException $e) {
            $this->toastError($e->getMessage());
            $this->removingFollowup = null;

            return;
        }

        $this->removingFollowup = null;
        $this->toast(__('Follow-up removed. Next time, Claude answers it again.'));
    }

    /** Run the open query for the signed-in person, with the boxes filled in. */
    public function runAsMe(): void
    {
        $admin = $this->admin();
        $query = $this->openId !== null ? $admin->find($this->openId) : null;

        if ($query === null) {
            return;
        }

        $needed = $admin->slotsNeeded($query);

        $rules = [];
        $names = [];

        foreach ($needed as $slot) {
            [$property, $rule, $name] = match ($slot) {
                'class_id' => ['runClass', ['required', 'integer'], __('class')],
                'section_id' => ['runSection', ['required', 'integer'], __('section')],
                'date' => ['runDate', ['required', 'date_format:Y-m-d'], __('date')],
                'from' => ['runFrom', ['required', 'date_format:Y-m-d'], __('from')],
                'to' => ['runTo', ['required', 'date_format:Y-m-d'], __('to')],
                'month' => ['runMonth', ['required', 'date_format:Y-m'], __('month')],
                'gender' => ['runGender', ['required', 'string', 'max:20'], __('gender')],
                'number' => ['runNumber', ['required', 'numeric'], __('number')],
            };
            $rules[$property] = $rule;
            $names[$property] = $name;
        }

        if ($rules !== []) {
            $this->validate($rules, [], $names);
        }

        $slots = array_filter([
            'class_id' => in_array('class_id', $needed, true) ? $this->runClass : null,
            'section_id' => in_array('section_id', $needed, true) ? $this->runSection : null,
            'date' => in_array('date', $needed, true) ? $this->runDate : null,
            'from' => in_array('from', $needed, true) ? $this->runFrom : null,
            'to' => in_array('to', $needed, true) ? $this->runTo : null,
            'month' => in_array('month', $needed, true) ? $this->runMonth : null,
            'gender' => in_array('gender', $needed, true) ? $this->runGender : null,
            'number' => in_array('number', $needed, true) && is_numeric($this->runNumber) ? 0 + $this->runNumber : null,
        ], fn ($v) => $v !== null && $v !== '');

        $user = $this->user();
        $run = $admin->runAsMe($user, app(TeachingScope::class)->isParent($user), $query, $slots);

        $this->result = [
            'ok' => $run->ok,
            'error' => $run->error,
            'columns' => array_values(array_map('strval', $run->columns)),
            'rows' => array_map(
                fn (array $row) => array_values(array_map(fn ($v) => $v === null ? '' : (string) $v, $row)),
                array_slice(array_values($run->rows), 0, self::RUN_ROWS),
            ),
            'total' => $run->count,
            'truncated' => $run->truncated,
        ];
    }

    public function render(): View
    {
        $admin = $this->admin();
        $page = $admin->list($this->search, $this->status !== '' ? $this->status : null, $this->getPage());
        $ids = collect($page->items())->pluck('id')->map(fn ($id) => (int) $id)->all();

        $open = $this->openId !== null ? $admin->find($this->openId) : null;
        $needed = $open !== null ? $admin->slotsNeeded($open) : [];
        $options = app(ClassSectionOptions::class);
        $user = $this->user();

        return view('livewire.settings.bot-training-saved-queries', [
            'page' => $page,
            'roles' => $admin->roleLabels(array_merge(
                collect($page->items())->pluck('role_key')->map(fn ($k) => (string) $k)->all(),
                $open !== null ? [(string) $open->role_key] : [],
            )),
            'clashing' => $admin->clashing($ids),
            'canEdit' => Gate::allows('chatbot.train:edit'),
            'open' => $open,
            'phrasings' => $open !== null ? $admin->phrasings((int) $open->id) : [],
            'clashes' => $open !== null ? $admin->clashes((int) $open->id) : [],
            'followups' => $open !== null ? $admin->followups($open) : [],
            'summary' => $open !== null ? $admin->summary($open) : '',
            'needed' => $needed,
            'classes' => in_array('class_id', $needed, true) ? $options->classes($user) : [],
            'sections' => in_array('section_id', $needed, true) ? $options->sections($this->runClass, $user) : [],
            'genders' => in_array('gender', $needed, true) ? app(LookupCatalogue::class)->options('gender') : [],
        ]);
    }

    /** @return SavedQueryAdmin */
    private function admin()
    {
        return app(SavedQueryAdmin::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
