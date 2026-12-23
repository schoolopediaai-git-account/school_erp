<?php

namespace App\Livewire\Settings;

use App\Models\ActivityLog as ActivityLogRow;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Who did what, when, and on which screen (M22-06).
 *
 * The log is written by `ActivityLogger` from everywhere in the application;
 * this screen is only a window onto it. It is read-only by construction - the
 * rows refuse update and delete at the model, so there is no action here that
 * could change history even if somebody added one.
 *
 * Filters live in the URL, so "what did Sachin do on the fees screens last
 * Tuesday" is a link somebody can send.
 */
class ActivityLog extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $user = null;

    /** all · fees · money · students · staff · settings · sign-ins */
    #[Url]
    public string $area = 'all';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public int $perPage = 25;

    /** The row whose field-by-field changes are open. */
    public ?int $openId = null;

    /** Which actions belong to which area of the application. */
    private const AREAS = [
        'money' => ['fee.payment', 'fee.refund', 'fee.waiver', 'fee.adjustment', 'receipt.cancelled'],
        'fees' => ['fee.'],
        'students' => ['Student', 'Enrollment'],
        'staff' => ['Staff'],
        'settings' => ['Lookup', 'Role', 'School', 'AcademicSession', 'SchoolClass', 'Section', 'Subject'],
        'sign-ins' => ['auth.'],
    ];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'user', 'area', 'from', 'to', 'perPage'], true)) {
            $this->resetPage();
            $this->openId = null;
        }
    }

    public function toggle(int $id): void
    {
        $this->openId = $this->openId === $id ? null : $id;
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'user', 'area', 'from', 'to']);
        $this->resetPage();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        // The session picked in the top bar (owner, 2026-12-06): every row
        // carries the session its writer was working in.
        $sessionId = app(SchoolContext::class)->sessionId();

        $rows = ActivityLogRow::query()
            ->where('academic_session_id', $sessionId)
            ->when($this->search !== '', function ($q) {
                $term = '%'.$this->search.'%';
                $q->where(fn ($w) => $w->where('summary', 'like', $term)
                    ->orWhere('subject_label', 'like', $term)
                    ->orWhere('user_name', 'like', $term)
                    ->orWhere('page', 'like', $term));
            })
            ->when($this->user !== null, fn ($q) => $q->where('user_id', $this->user))
            ->when($this->from !== '', fn ($q) => $q->where('created_at', '>=', Carbon::parse($this->from)->startOfDay()))
            ->when($this->to !== '', fn ($q) => $q->where('created_at', '<=', Carbon::parse($this->to)->endOfDay()))
            ->when($this->area !== 'all', fn ($q) => $this->narrowToArea($q))
            ->orderByDesc('id')
            ->paginate($this->perPage);

        return view('livewire.settings.activity-log', [
            'rows' => $rows,
            'people' => User::orderBy('name')->get(['id', 'name']),
            'areas' => [
                'all' => __('Everything'),
                'money' => __('Money moved'),
                'fees' => __('Fees'),
                'students' => __('Students'),
                'staff' => __('Staff'),
                'settings' => __('Settings & masters'),
                'sign-ins' => __('Sign-ins'),
            ],
            'today' => ActivityLogRow::query()->where('academic_session_id', $sessionId)->whereDate('created_at', today())->count(),
        ]);
    }

    /**
     * Narrow to one area.
     *
     * An area is matched on the action for the things that have their own verbs
     * (fees, sign-ins) and on the subject type for the rest, because a student
     * record's history is "created / updated / deleted" like everything else -
     * what makes it a student is what it happened to.
     */
    private function narrowToArea(Builder $query): void
    {
        $keys = self::AREAS[$this->area] ?? [];

        $query->where(function ($q) use ($keys) {
            foreach ($keys as $key) {
                str_contains($key, '.')
                    ? $q->orWhere('action', 'like', $key.'%')
                    : $q->orWhere('subject_type', $key);
            }
        });
    }
}
