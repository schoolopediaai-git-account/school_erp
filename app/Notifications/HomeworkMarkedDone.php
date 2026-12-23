<?php

namespace App\Notifications;

use App\Models\Enrollment;
use App\Models\Homework;
use App\Models\HomeworkCompletion;
use App\Models\Student;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * A parent has said their child did this homework and handed it in at school.
 *
 * Goes to the teacher who set it, and only to them - the owner's words: the
 * teacher should know which child, which class, which parent, and when. So all
 * of that is written into the notice itself, not looked up when it is read: a
 * parent may later undo it, or the child change section, and the notice
 * should still read as what happened at the time.
 *
 * The time in the sentence is the school's clock (IST), because the teacher
 * reads it against the school day; `marked_at` beside it is ISO 8601 for the
 * app to format for itself.
 */
class HomeworkMarkedDone extends Notification
{
    use PushesToPhones;

    public function __construct(
        private readonly Homework $homework,
        private readonly Student $student,
        private readonly ?Enrollment $enrollment,
        private readonly HomeworkCompletion $completion,
        private readonly string $parentName,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $enrollment = $this->enrollment;
        $classLabel = trim(($this->homework->schoolClass?->name ?? '').' / '.($this->homework->section?->name ?? ''), ' /');
        $roll = $enrollment?->roll_no !== null && $enrollment->roll_no !== '' ? (string) $enrollment->roll_no : null;
        $name = $this->student->fullName();

        return [
            'kind' => 'homework.done',
            'icon' => 'check',
            'accent' => 'success',
            'title' => __('Homework done: :title', ['title' => $this->homework->title]),
            'body' => implode(' · ', array_filter([
                $name,
                $classLabel,
                $roll !== null ? __('Roll :roll', ['roll' => $roll]) : null,
            ])).' — '.__('marked done by :parent on :at', [
                'parent' => $this->parentName,
                'at' => $this->completion->markedAtLabel(),
            ]),
            'url' => route('homework.index', ['homework' => $this->homework->id], false),
            'homework_id' => (int) $this->homework->id,
            'student_id' => (int) $this->student->id,
            'student_name' => $name,
            'class_label' => $classLabel,
            'roll_no' => $roll,
            'parent_name' => $this->parentName,
            'marked_at' => $this->completion->marked_at->toIso8601String(),
        ];
    }

    /**
     * The phone push (FcmChannel): plain words for a lock screen - a first
     * name at most, never marks, money or anything else about the child.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => __('Homework done'),
            'body' => __(':name’s parent marked “:title” as done.', [
                'name' => $this->student->first_name,
                'title' => mb_strimwidth((string) $this->homework->title, 0, 60, '…'),
            ]),
            'route' => '/more/homework',
            'type' => 'homework.done',
            'id' => (string) $this->homework->id,
        ];
    }
}
