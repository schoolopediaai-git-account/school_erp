<?php

namespace App\Livewire\Communication;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Notice;
use App\Services\NoticeService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Files\Attachment;
use App\Support\Lists\PageSizes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;

/**
 * The notice board (M23-05): what the office and the principal put up, and
 * what every member of staff reads on their dashboard.
 *
 * Thin by ADR-002 - who may see a notice, when it is live and who gets told
 * are all NoticeService's answers. This screen writes the form and shows the
 * list.
 */
class NoticeBoard extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    /** Notices a page: "Rows a page", as on every list (PageSizes). */
    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    /** People a page in the "Sent to" drawer; staff and students page apart. */
    public int $sentPerPage = PageSizes::DEFAULT;

    /**
     * ALL, DRAFT, PUBLISHED or ARCHIVED - or LIVE, UPCOMING or EXPIRING, the
     * slices the figures on top count, so a figure opens the list behind it.
     */
    #[Url(as: 'show')]
    public string $status = 'ALL';

    /** NOTICE, EVENT, or null for both. */
    #[Url(as: 'kind')]
    public ?string $kind = null;

    /** Sent on or after this day (Y-m-d), or open. */
    #[Url]
    public ?string $from = null;

    /** Sent on or before this day (Y-m-d), or open. */
    #[Url]
    public ?string $to = null;

    /** The notice being written; 0 while putting up a new one. */
    #[Url(as: 'notice')]
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** The document picked in the form, stored on Save. */
    public ?TemporaryUploadedFile $attachment = null;

    // ------------------------------------------------- chosen people (CUSTOM)
    //
    // Kept apart from $form, and kept while the audience is switched about:
    // somebody who picks "All staff" by mistake and back again has not lost
    // the forty students they added. Only a CUSTOM notice sends them.

    /** @var list<int|string> Role ids ticked; strings, as the checkboxes send them. */
    public array $chosenRoles = [];

    /**
     * Staff and students added from a search. Locked: the browser only ever
     * asks to add an id, and the name on a chip is the one the server found.
     *
     * @var list<array{id: int, name: string, label: string}>
     */
    #[Locked]
    public array $chosenStaff = [];

    /** @var list<array{id: int, name: string, label: string}> */
    #[Locked]
    public array $chosenStudents = [];

    /**
     * Two more ways to choose people (owner, 2026-12-03), saved as a CUSTOM
     * notice: ticked classes, and students found with filters.
     */
    public const CLASSES = 'CLASSES';

    public const STUDENTS = 'STUDENTS';

    /** @var list<string> "12" for a whole class, "12:3" for its section 3. */
    public array $chosenClasses = [];

    /** @var list<int|string> Classes ticked on Filter students. */
    public array $filterClasses = [];

    /** @var list<int|string> Sections ticked there; one narrows only the classes that have it. */
    public array $filterSections = [];

    /** YES, NO, or '' for both. */
    public string $studentRte = '';

    /** Only students with late fees. */
    public bool $studentLate = false;

    public string $staffSearch = '';

    public string $studentSearch = '';

    public ?int $studentClass = null;

    public ?int $studentSection = null;

    /** Staff listed under the search box. */
    private const STAFF_SHOWN = 10;

    /** Students listed under the search box. */
    private const STUDENTS_SHOWN = 20;

    /**
     * One search asks for this many - the service's own ceiling - which is
     * also how far the "found" count on screen reaches before it says "50+".
     */
    private const STUDENTS_PAGE = 50;

    /** "Add all" stops here: a whole class of several sections, with room to spare. */
    private const STUDENTS_MAX = 400;

    /** The notice whose "Sent to" list is open in the drawer. */
    #[Locked]
    public ?int $sentToId = null;

    public function showSentTo(int $id): void
    {
        $this->sentToId = $this->mine()->whereKey($id)->exists() ? $id : null;
        $this->resetPage('staffPage');
        $this->resetPage('studentsPage');
    }

    public function closeSentTo(): void
    {
        $this->sentToId = null;
        $this->resetPage('staffPage');
        $this->resetPage('studentsPage');
    }

    /**
     * One page of a "Sent to" list.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function sentPage(array $rows, string $pageName): LengthAwarePaginator
    {
        $page = max(1, (int) $this->getPage($pageName));
        $size = PageSizes::valid($this->sentPerPage);
        $page = min($page, max(1, (int) ceil(count($rows) / $size)));

        return new LengthAwarePaginator(
            array_slice($rows, ($page - 1) * $size, $size),
            count($rows), $size, $page,
            ['path' => route('communication.notices'), 'pageName' => $pageName],
        );
    }

    /**
     * The notices this login may work with here: its own, or every one with
     * "See every notice sent" (owner, 2026-12-04).
     *
     * @return Builder<Notice>
     */
    private function mine(): Builder
    {
        return app(NoticeService::class)->sentList(auth()->user());
    }

    public function mount(): void
    {
        $this->mayWrite();

        if ($this->editingId) {
            $this->edit($this->editingId);
        } elseif ($this->editingId === 0) {
            // ?notice=0 is the address of a new notice (reload, a shared
            // link). Open it the way the button does, or the form comes up
            // with none of its defaults - "Show from" was blank.
            Gate::allows('notices.manage:add') ? $this->compose() : $this->editingId = null;
        }
    }

    // --------------------------------------------------------------- form

    public function compose(): void
    {
        $this->editingId = 0;
        $this->form = self::blank();
        $this->attachment = null;
        $this->forgetRecipients();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedKind(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->perPage = PageSizes::valid($this->perPage);
        $this->resetPage();
    }

    public function updatedSentPerPage(): void
    {
        $this->sentPerPage = PageSizes::valid($this->sentPerPage);
        $this->resetPage('staffPage');
        $this->resetPage('studentsPage');
    }

    public function updatedFrom(): void
    {
        $this->from = $this->day($this->from);
        $this->resetPage();
    }

    public function updatedTo(): void
    {
        $this->to = $this->day($this->to);
        $this->resetPage();
    }

    public function clearDates(): void
    {
        $this->from = $this->to = null;
        $this->resetPage();
    }

    /** A Y-m-d day, or null for anything else. */
    private function day(?string $value): ?string
    {
        return $value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function edit(int $id): void
    {
        $notice = $this->mine()->find($id);

        if (! $notice) {
            $this->editingId = null;

            return;
        }

        $this->editingId = $notice->id;
        $this->form = [
            'title' => $notice->title,
            'body' => $notice->body ?? '',
            'kind' => $notice->kind,
            'audience' => $notice->audience,
            'event_on' => $notice->event_on?->toDateString() ?? '',
            'event_time' => $notice->event_time ?? '',
            'venue' => $notice->venue ?? '',
            'publish_on' => $notice->publish_on?->toDateString() ?? '',
            'expires_on' => $notice->expires_on?->toDateString() ?? '',
            'is_pinned' => (bool) $notice->is_pinned,
            'link_url' => $notice->link_url ?? '',
            'remove_attachment' => false,
        ];
        $this->attachment = null;

        $this->forgetRecipients();

        if ($notice->audience === Notice::CUSTOM) {
            $chosen = app(NoticeService::class)->recipientsOf($notice);

            $this->chosenRoles = array_map(fn (array $role) => (string) $role['id'], $chosen['roles']);
            $this->chosenStaff = self::people($chosen['staff']);
            $this->chosenStudents = self::people($chosen['students']);
            $this->chosenClasses = $chosen['classes'];

            if ($chosen['classes'] && ! $chosen['roles'] && ! $chosen['staff'] && ! $chosen['students']) {
                $this->form['audience'] = self::CLASSES;
            }
        }
    }

    public function close(): void
    {
        $this->editingId = null;
        $this->form = [];
        $this->attachment = null;
        $this->forgetRecipients();
    }

    public function save(NoticeService $notices): void
    {
        if ($this->denies($this->editingId ? 'notices.manage:edit' : 'notices.manage:add')) {
            return;
        }

        $this->validate($this->fileRules(), $this->fileMessages());

        $saved = $this->attempt(fn () => $notices->save(
            $this->payload(),
            $this->editingId ? $this->mine()->findOrFail($this->editingId) : null,
            auth()->id(),
            $this->attachment,
        ));

        if ($saved) {
            $this->close();
            $this->toast(__('Saved as a draft. Publish it when it is ready.'));
        }
    }

    /** Write it and put it on the board in one press - the usual case. */
    public function saveAndPublish(NoticeService $notices): void
    {
        if ($this->denies($this->editingId ? 'notices.manage:edit' : 'notices.manage:add')) {
            return;
        }

        $this->validate($this->fileRules(), $this->fileMessages());

        $notice = $this->attempt(fn () => $notices->save(
            $this->payload(),
            $this->editingId ? $this->mine()->findOrFail($this->editingId) : null,
            auth()->id(),
            $this->attachment,
        ));

        if (! $notice) {
            return;
        }

        $this->attempt(fn () => $notices->publish($notice, auth()->id()));
        $this->close();
        $this->toast(__('On the board. Everybody it is for has been told.'));
    }

    // ----------------------------------------------------------- the file

    /** Checked the moment it is picked, so a wrong file is said at once. */
    public function updatedAttachment(): void
    {
        $this->validateOnly('attachment', $this->fileRules(), $this->fileMessages());
    }

    /** Take the document off - on Save, so Cancel still keeps it. */
    public function toggleRemoveAttachment(): void
    {
        $this->form['remove_attachment'] = empty($this->form['remove_attachment']);
    }

    /**
     * The quick check on the upload before it reaches the service, which
     * sniffs it again and has the last word.
     *
     * @return array<string, list<string>>
     */
    private function fileRules(): array
    {
        return ['attachment' => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:'.Notice::MAX_ATTACHMENT_KB]];
    }

    /** @return array<string, string> */
    private function fileMessages(): array
    {
        return [
            'attachment.mimes' => __('Attach a PDF, a Word file or a photo.'),
            'attachment.max' => Attachment::tooLarge(Notice::MAX_ATTACHMENT_KB),
        ];
    }

    // ---------------------------------------------------- choosing people

    /**
     * Add one member of staff - only one the search on screen actually found,
     * so an id sent from the browser console adds nobody.
     */
    public function addStaff(int $id, NoticeService $notices): void
    {
        $this->mayWrite();

        $found = collect($this->staffFound($notices, self::STAFF_SHOWN))->firstWhere('id', $id);

        if ($found) {
            $this->chosenStaff[] = self::person($found);
        }
    }

    public function removeStaff(int $id): void
    {
        $this->chosenStaff = array_values(array_filter($this->chosenStaff, fn (array $p) => $p['id'] !== $id));
    }

    public function clearStaff(): void
    {
        $this->chosenStaff = [];
    }

    public function addStudent(int $id, NoticeService $notices): void
    {
        $this->mayWrite();

        $found = collect($this->studentsFound($notices, self::STUDENTS_PAGE))->firstWhere('id', $id);

        if ($found) {
            $this->chosenStudents[] = self::person($found);
        }
    }

    /**
     * Everybody the class, section and search narrow to - a whole section in
     * one press. The service hands out a page of 50 at a time, and each page
     * leaves out those already added, so asking again until a page comes
     * back short walks the whole list.
     */
    public function addAllStudents(NoticeService $notices): void
    {
        $this->mayWrite();

        $added = 0;

        while (count($this->chosenStudents) < self::STUDENTS_MAX) {
            $page = $this->studentsFound($notices, self::STUDENTS_PAGE);

            $chosen = array_column($this->chosenStudents, 'id');
            $before = $added;

            foreach ($page as $found) {
                if (count($this->chosenStudents) >= self::STUDENTS_MAX) {
                    break;
                }

                if (! in_array((int) $found['id'], $chosen, true)) {
                    $this->chosenStudents[] = self::person($found);
                    $added++;
                }
            }

            // A short page is the end of the list; a page with nobody new in
            // it means the search is not moving on, so stop rather than spin.
            if (count($page) < self::STUDENTS_PAGE || $added === $before) {
                break;
            }
        }

        if (count($this->chosenStudents) >= self::STUDENTS_MAX && $this->studentsFound($notices, 1) !== []) {
            $this->toastInfo(__('Only the first :max students were added. For more, use Classes.', ['max' => self::STUDENTS_MAX]));
        }
    }

    public function removeStudent(int $id): void
    {
        $this->chosenStudents = array_values(array_filter($this->chosenStudents, fn (array $p) => $p['id'] !== $id));
    }

    public function clearStudents(): void
    {
        $this->chosenStudents = [];
    }

    /** A whole class ticked: its sections are in it already. */
    public function updatedChosenClasses(): void
    {
        $this->chosenClasses = array_values(array_filter(
            array_unique(array_map('strval', $this->chosenClasses)),
            fn (string $key) => ! str_contains($key, ':') || ! in_array(explode(':', $key)[0], array_map('strval', $this->chosenClasses), true),
        ));
    }

    /** Every class, or none when they are all ticked. */
    public function tickAllClasses(NoticeService $notices): void
    {
        $all = array_map(fn (array $c) => (string) $c['id'], $notices->classList());
        $this->chosenClasses = array_diff($all, $this->chosenClasses) === [] ? [] : $all;
    }

    /** @return array{classes: list<string>, rte: string, late: bool} the filters of "Filter students"; none elsewhere */
    private function studentFilters(): array
    {
        $on = ($this->form['audience'] ?? null) === self::STUDENTS;

        return [
            'classes' => $on ? $this->filterClassKeys() : [],
            'rte' => $on ? $this->studentRte : '',
            // Who owes is for those who may see it.
            'late' => $on && $this->studentLate && Gate::allows('reports.fees.defaulters'),
        ];
    }

    /** A class change always empties the sections. */
    public function updatedFilterClasses(): void
    {
        $this->filterSections = [];
    }

    /**
     * The ticked classes: "12" for all of it, "12:3" for each section ticked.
     *
     * @return list<string>
     */
    private function filterClassKeys(): array
    {
        $keys = [];

        foreach (array_unique(array_filter(array_map('intval', $this->filterClasses))) as $class) {
            $sections = array_intersect(array_keys(app(ClassSectionOptions::class)->sections($class)), array_map('intval', $this->filterSections));
            array_push($keys, ...($sections ? array_map(fn (int $s) => $class.':'.$s, $sections) : [(string) $class]));
        }

        return array_values($keys);
    }

    /** @return array<int, string> every section of the ticked classes */
    private function filterSectionOptions(): array
    {
        $options = [];

        foreach (array_unique(array_filter(array_map('intval', $this->filterClasses))) as $class) {
            $options += app(ClassSectionOptions::class)->sections($class);
        }

        return $options;
    }

    private function mode(): ?string
    {
        return $this->form['audience'] ?? null;
    }

    public function updatedStudentClass(): void
    {
        $this->studentSection = null;
    }

    public function updatedStudentSection(): void
    {
        if ($this->studentSection !== null && ! array_key_exists($this->studentSection, $this->sectionOptions())) {
            $this->studentSection = null;
        }
    }

    /**
     * What goes to the service: the form, plus the chosen people when - and
     * only when - the notice is for chosen people. Switching back to "All
     * staff" and saving leaves nobody chosen behind.
     *
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $custom = $this->mode() === Notice::CUSTOM;

        return [
            'audience' => in_array($this->mode(), [self::CLASSES, self::STUDENTS], true) ? Notice::CUSTOM : $this->mode(),
        ] + ['recipients' => [
            // Only where the ticks are on screen: never sent unseen.
            'classes' => $this->mode() === self::CLASSES ? $this->chosenClasses : [],
            'roles' => $custom ? array_values(array_unique(array_map('intval', $this->chosenRoles))) : [],
            'staff' => $custom ? array_column($this->chosenStaff, 'id') : [],
            'students' => $custom || $this->mode() === self::STUDENTS ? array_column($this->chosenStudents, 'id') : [],
        ]] + $this->form;
    }

    /** @return list<array<string, mixed>> */
    private function staffFound(NoticeService $notices, int $limit): array
    {
        $term = trim($this->staffSearch);

        if (mb_strlen($term) < 2) {
            return [];
        }

        return array_values($notices->searchStaff($term, $limit, array_column($this->chosenStaff, 'id')));
    }

    /**
     * A class on its own lists that class (and a section, that section), so
     * a whole section can be added without typing a name.
     *
     * @return list<array<string, mixed>>
     */
    private function studentsFound(NoticeService $notices, int $limit): array
    {
        $term = trim($this->studentSearch);
        $typed = mb_strlen($term) >= 2;

        $filters = $this->studentFilters();
        // The single class and section belong to Chosen people.
        $single = $this->mode() !== self::STUDENTS;

        if (! $typed && ! ($single && $this->studentClass) && ! array_filter($filters)) {
            return [];
        }

        return array_values($notices->searchStudents(
            $typed ? $term : '',
            $single ? $this->studentClass : null,
            $single ? ($this->studentSection ?: null) : null,
            $limit,
            array_column($this->chosenStudents, 'id'),
            $filters,
        ));
    }

    /**
     * The sections the chosen class runs.
     *
     * @return array<int, string>
     */
    private function sectionOptions(): array
    {
        return app(ClassSectionOptions::class)->sections($this->studentClass);
    }

    private function forgetRecipients(): void
    {
        $this->chosenClasses = [];
        $this->reset(['filterClasses', 'filterSections', 'studentRte', 'studentLate']);
        $this->chosenRoles = [];
        $this->chosenStaff = [];
        $this->chosenStudents = [];
        $this->staffSearch = '';
        $this->studentSearch = '';
        $this->studentClass = null;
        $this->studentSection = null;
        $this->resetErrorBag();
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $people
     * @return list<array{id: int, name: string, label: string}>
     */
    private static function people(array $people): array
    {
        return array_values(array_map(self::person(...), $people));
    }

    /**
     * @param  array<string, mixed>  $found
     * @return array{id: int, name: string, label: string}
     */
    private static function person(array $found): array
    {
        return [
            'id' => (int) $found['id'],
            'name' => (string) $found['name'],
            'label' => (string) ($found['label'] ?? ''),
        ];
    }

    // ------------------------------------------------------------- actions

    #[Can('notices.manage:edit')]
    public function publish(int $id, NoticeService $notices): void
    {
        if ($this->attempt(fn () => $notices->publish($this->mine()->findOrFail($id), auth()->id()))) {
            $this->toast(__('On the board. Everybody it is for has been told.'));
        }
    }

    #[Can('notices.manage:edit')]
    public function archive(int $id, NoticeService $notices): void
    {
        if ($this->attempt(fn () => $notices->archive($this->mine()->findOrFail($id)))) {
            $this->toast(__('Taken down. It stays in the list.'));
        }
    }

    #[Can('notices.manage:edit')]
    public function togglePin(int $id, NoticeService $notices): void
    {
        $this->mayWrite();

        $notice = $this->mine()->findOrFail($id);
        $notices->pin($notice, ! $notice->is_pinned);
    }

    #[Can('notices.manage:delete')]
    public function delete(int $id, NoticeService $notices): void
    {
        if ($this->attempt(fn () => $notices->delete($this->mine()->findOrFail($id)))) {
            $this->close();
            $this->toast(__('Removed.'));
        }
    }

    /**
     * Run a service call and turn its refusal into a toast.
     *
     * The one try/catch on this screen rather than five - the same reasoning
     * as the API's single renderer, at a smaller scale.
     */
    private function attempt(callable $work): mixed
    {
        // Checked on every write, not only on the way in: mount() runs once,
        // and a Livewire action is a fresh request that would otherwise reach
        // the service on a component somebody kept open after losing the
        // ability - or hydrated by hand.
        $this->mayWrite();
        $this->resetErrorBag();

        try {
            return $work();
        } catch (DomainRefusal $refusal) {
            // A refusal about one field is shown under that field as well:
            // "choose somebody" belongs under the people, not only in a toast.
            if ($refusal->field) {
                $this->addError($refusal->field === 'attachment' ? 'attachment' : 'form.'.$refusal->field, $refusal->getMessage());
            }

            $this->toastError($refusal->getMessage());

            return null;
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return null;
        }
    }

    /**
     * Only the school itself puts a notice up: super admin, admin, principal
     * (Support\Access\Abilities). Everybody else reads the board on their
     * dashboard and never reaches this screen - the route refuses it, the
     * sidebar does not offer it, and this refuses it again.
     */
    private function mayWrite(): void
    {
        abort_unless(auth()->check() && Gate::allows('notices.manage'), 403);
    }

    /** @return array<string, mixed> */
    private static function blank(): array
    {
        return [
            'title' => '', 'body' => '', 'kind' => Notice::NOTICE, 'audience' => 'ALL',
            'event_on' => '', 'event_time' => '', 'venue' => '',
            'publish_on' => now()->toDateString(), 'expires_on' => '', 'is_pinned' => false,
            'link_url' => '', 'remove_attachment' => false,
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(NoticeService $notices)
    {
        // The pickers are only worked out while somebody is choosing people.
        $open = $this->editingId !== null;
        $choosing = $open && $this->mode() === Notice::CUSTOM;
        $filtering = $open && $this->mode() === self::STUDENTS;
        $byClass = $open && $this->mode() === self::CLASSES;
        $students = $choosing || $filtering ? $this->studentsFound($notices, self::STUDENTS_PAGE) : [];

        $board = $notices->boardQuery($this->status, $this->kind, auth()->user(), $this->day($this->from), $this->day($this->to))->paginate(PageSizes::valid($this->perPage));
        $sentNotice = $this->sentToId ? $this->mine()->find($this->sentToId) : null;

        return view('livewire.communication.notice-board', [
            'notices' => $board,
            // Signed, short-lived addresses for each notice's document, made
            // here rather than asked of the service from the view.
            'fileUrls' => $board->getCollection()->filter(fn (Notice $n) => $n->hasAttachment())
                ->mapWithKeys(fn (Notice $n) => [$n->id => $notices->attachmentUrl($n)])
                ->all(),
            // The notice being changed, for its current file in the form.
            'editing' => $this->editingId ? ($board->getCollection()->firstWhere('id', $this->editingId) ?? $this->mine()->find($this->editingId)) : null,
            'sentNotice' => $sentNotice,
            'sentTo' => $sentTo = $sentNotice ? $notices->sentTo($sentNotice) : null,
            'sentStaff' => $sentTo ? $this->sentPage($sentTo['staff'], 'staffPage') : null,
            'sentStudents' => $sentTo ? $this->sentPage($sentTo['students'], 'studentsPage') : null,
            'pageSizes' => PageSizes::labels(),
            'summary' => $notices->summary(auth()->user()),
            // Who sent each notice is worth a line only to somebody who sees
            // other people's notices too.
            'seesAll' => $notices->seesAllSent(auth()->user()),
            'staffCount' => $notices->staffCount(),
            'choosing' => $choosing,
            'roles' => $choosing ? $notices->recipientRoles() : [],
            'staffResults' => $choosing ? $this->staffFound($notices, self::STAFF_SHOWN) : [],
            'studentResults' => array_slice($students, 0, self::STUDENTS_SHOWN),
            'studentTotal' => count($students),
            // A full page means there may be more than it counted.
            'studentMore' => count($students) >= self::STUDENTS_PAGE,
            // Only the classes still running.
            'filtering' => $filtering,
            'byClass' => $byClass,
            'classList' => $byClass ? $notices->classList() : [],
            'classReach' => $byClass ? $notices->classReach($this->chosenClasses) : 0,
            'filtersOn' => (bool) array_filter($this->studentFilters()),
            'filterSectionList' => $filtering ? $this->filterSectionOptions() : [],
            'canLate' => $filtering && Gate::allows('reports.fees.defaulters'),
            'classes' => $choosing || $filtering ? app(ClassSectionOptions::class)->classes() : [],
            'sections' => $choosing ? $this->sectionOptions() : [],
        ])->title(__('Notice board'));
    }
}
