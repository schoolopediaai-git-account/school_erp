<?php

namespace App\Notifications;

use App\Models\Homework;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * New homework for a section, told to the parents of every child in it.
 *
 * Only when it is first set (HomeworkService::save): changing the wording or
 * the due date later does not ring every parent again.
 */
class HomeworkSet extends Notification
{
    use PushesToPhones;

    /**
     * @param  array<int, string>  $childNames  user id => their child's first name(s) in the section
     */
    public function __construct(private readonly Homework $homework, private readonly array $childNames = []) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $classLabel = trim(($this->homework->schoolClass?->name ?? '').' / '.($this->homework->section?->name ?? ''), ' /');

        return [
            'kind' => 'homework.set',
            'icon' => 'lists',
            'accent' => 'amber',
            'title' => __('New homework: :title', ['title' => $this->homework->title]),
            'body' => implode(' · ', array_filter([
                $this->homework->subject?->name,
                $classLabel,
                $this->homework->due_on ? __('due :date', ['date' => $this->homework->due_on->format('d/m/Y')]) : null,
            ])),
            'url' => route('homework.index', ['homework' => $this->homework->id], false),
            'homework_id' => (int) $this->homework->id,
        ];
    }

    /**
     * The phone push (FcmChannel): the subject and the title - what the
     * teacher wrote for the whole section - under the parent's own child's
     * first name ("Riya: New homework").
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        $title = mb_strimwidth((string) $this->homework->title, 0, 80, '…');
        $subject = $this->homework->subject?->name;

        $child = $this->childNames[(int) ($notifiable->id ?? 0)] ?? '';

        return [
            'title' => $child !== '' ? __(':name: New homework', ['name' => $child]) : __('New homework'),
            'body' => $subject ? $subject.': '.$title : $title,
            'route' => '/more/homework',
            'type' => 'homework.set',
            'id' => (string) $this->homework->id,
        ];
    }
}
