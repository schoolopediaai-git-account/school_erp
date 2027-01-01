<?php

namespace App\Notifications;

use App\Models\Todo;
use Illuminate\Notifications\Notification;

/**
 * The principal or the admin has handed this person a task.
 *
 * Everything the bell draws is copied in now: the task may be withdrawn later,
 * and the notice should still read as a sentence.
 */
class TaskAssigned extends Notification
{
    public function __construct(private readonly Todo $todo, private readonly string $from) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $when = match (true) {
            $this->todo->due_on === null => __('No date'),
            $this->todo->due_on->isToday() => __('Today'),
            $this->todo->due_on->isTomorrow() => __('Tomorrow'),
            default => $this->todo->due_on->translatedFormat('D, d/m/Y'),
        };

        return [
            'kind' => 'todo.assigned',
            'icon' => 'todo',
            'accent' => 'amber',
            'title' => __(':name gave you a task', ['name' => $this->from]),
            'body' => __('“:title” · :when', [
                'title' => $this->todo->title,
                'when' => $this->todo->time() ? $when.' · '.$this->todo->time() : $when,
            ]),
            'url' => route('todos.index', ['view' => 'received'], false),
            'todo_id' => $this->todo->id,
        ];
    }
}
