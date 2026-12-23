<?php

namespace App\Notifications;

use App\Models\Exam;
use App\Models\Student;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * The office has shown an exam's admit cards to the parents of a class
 * (AdmitCardService::release), and this is a parent of one child in it. One
 * notification a child: a parent of two children in the class hears about
 * each by name.
 *
 * Sent once a parent, exam and child - showing, hiding and showing again
 * does not ring the phone twice (AdmitCardService::tellParents).
 */
class AdmitCardReady extends Notification
{
    use PushesToPhones;

    public const KIND = 'admit_card';

    public function __construct(
        private readonly Exam $exam,
        private readonly Student $student,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'icon' => 'exams',
            'accent' => 'copper',
            'title' => __('Admit card ready'),
            'body' => __(':exam admit card for :name is ready. Open the app to see it.', [
                'exam' => $this->exam->name,
                'name' => $this->student->fullName(),
            ]),
            // A parent has no web page for this; the app opens the card by exam and child.
            'url' => null,
            'exam_id' => (int) $this->exam->id,
            'student_id' => (int) $this->student->id,
        ];
    }

    /**
     * The phone push (FcmChannel): the exam and a first name - nothing else
     * about the child on a lock screen.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string, extra: array<string, string>}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => __('Admit card ready'),
            'body' => __(':exam admit card for :name is ready. Open the app to see it.', [
                'exam' => $this->exam->name,
                'name' => $this->student->first_name ?: __('your child'),
            ]),
            'route' => '/more/admit-card',
            'type' => self::KIND,
            'id' => (string) $this->exam->id,
            'extra' => [
                'exam_id' => (string) $this->exam->id,
                'student_id' => (string) $this->student->id,
            ],
        ];
    }
}
