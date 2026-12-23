<?php

namespace App\Http\Resources;

use App\Models\Homework;
use App\Models\HomeworkCompletion;
use App\Services\HomeworkService;
use App\Support\Access\TeachingScope;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One piece of homework, as the app shows it.
 *
 * `subject`, `due_on`, `link_url` and `attachment` are null rather than
 * absent, so a client has one branch rather than a key check.
 *
 * `due_in_days` counts to the due date from the school's today (0 = today,
 * negative once it has passed) and `due_label` words it - "Due today", "Due
 * tomorrow", "Due 24 Oct", "Was due 20 Oct" - so the phone never reads its
 * own clock. Both are null when no date was set.
 *
 * `attachment.url` is a **short-lived signed address** (thirty minutes): the
 * phone opens it in its browser, which holds no API token. Fetch the homework
 * again for a fresh one rather than keeping an old address.
 *
 * `can_edit` / `can_delete` are the server's answer - the token's action and
 * whether this person teaches the section it was set to - so a client never
 * works out for itself who may change what. `can_mark_done` is the same for
 * a parent: a child of theirs sits in that section.
 *
 * `completion` is one child's "done": present when the request names the
 * child (`student_id` in the query, or the body of the done endpoints), null
 * otherwise. `done_count` / `students_count` are for staff only - a parent is
 * never told how the rest of the class is doing.
 *
 * @mixin Homework
 */
class HomeworkResource extends JsonResource
{
    /** The request attribute a page's child sections are kept under. */
    private const CHILD_SECTIONS = 'homework.child_sections';

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $service = app(HomeworkService::class);
        $user = $request->user();
        $teaches = $user !== null && $service->canSetFor($user, (int) $this->school_class_id, (int) $this->section_id, $this->subject_id ? (int) $this->subject_id : null);
        $isParent = $user !== null && app(TeachingScope::class)->isParent($user);
        $studentId = (int) $request->input('student_id') ?: null;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'class' => [
                'id' => (int) $this->school_class_id,
                'name' => $this->schoolClass?->name,
                'code' => $this->schoolClass?->code,
            ],
            'section' => [
                'id' => (int) $this->section_id,
                'name' => $this->section?->name,
            ],
            'class_label' => $this->classLabel(),
            'subject' => $this->subject ? [
                'id' => (int) $this->subject->id,
                'name' => $this->subject->name,
            ] : null,
            'assigned_on' => $this->assigned_on?->toDateString(),
            'due_on' => $this->due_on?->toDateString(),
            'due_in_days' => $this->dueInDays(),
            'due_label' => $this->dueLabel(),
            'link_url' => $this->link_url,
            'attachment' => $this->hasAttachment() ? [
                'name' => $this->attachment_name,
                'mime' => $this->attachment_mime,
                'bytes' => (int) $this->attachment_bytes,
                'label' => $this->attachmentLabel(),
                'url' => $service->attachmentUrl($this->resource),
            ] : null,
            'set_by' => $this->createdBy?->name,
            // The teacher's photograph for a staff caller; null for a parent (StaffPhotoUrl).
            'set_by_photo_url' => StaffPhotoUrl::forUser($this->createdBy, $user),
            'can_edit' => $teaches && (bool) $user?->tokenCan('homework.view:edit'),
            'can_delete' => $teaches && (bool) $user?->tokenCan('homework.view:delete'),
            // A parent is told only about their own child, never a classmate.
            'completion' => $studentId !== null && (! $isParent || $this->childSections($request, $service)->contains('student', $studentId))
                ? $this->completion($service->completionFor($this->resource, $studentId))
                : null,
            'can_mark_done' => $isParent && $service->canMarkDone($user, $this->resource, $studentId, $this->childSections($request, $service)),
            $this->mergeWhen(! $isParent, fn () => [
                'done_count' => $service->doneCounts($this->resource)['done'],
                'students_count' => $service->doneCounts($this->resource)['total'],
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Where a parent's children sit, read once per request: a page of twenty
     * homework asks canMarkDone twenty times.
     *
     * @return Collection<int, array{student: int, class: int, section: int}>
     */
    private function childSections(Request $request, HomeworkService $service): Collection
    {
        if (! $request->attributes->has(self::CHILD_SECTIONS)) {
            $request->attributes->set(self::CHILD_SECTIONS, $service->childSections($request->user()));
        }

        return $request->attributes->get(self::CHILD_SECTIONS);
    }

    /** Days from today to the due date: 0 today, negative once past; null with no date. */
    private function dueInDays(): ?int
    {
        return $this->due_on === null
            ? null
            : (int) Carbon::today()->diffInDays($this->due_on->copy()->startOfDay(), false);
    }

    /** "Due today", "Due tomorrow", "Due 24 Oct", "Was due 20 Oct"; null with no date. */
    private function dueLabel(): ?string
    {
        $days = $this->dueInDays();
        if ($days === null) {
            return null;
        }

        // The year only when it is not this one: "Due 2 Jan 2027".
        $date = $this->due_on->translatedFormat($this->due_on->isSameYear(Carbon::today()) ? 'j M' : 'j M Y');

        return match (true) {
            $days === 0 => __('Due today'),
            $days === 1 => __('Due tomorrow'),
            $days > 1 => __('Due :date', ['date' => $date]),
            default => __('Was due :date', ['date' => $date]),
        };
    }

    /** @return array{done: bool, marked_at: ?string, marked_by: ?string} */
    private function completion(?HomeworkCompletion $mark): array
    {
        return [
            'done' => $mark !== null,
            'marked_at' => $mark?->marked_at?->toIso8601String(),
            'marked_by' => $mark?->markedBy?->name,
        ];
    }
}
