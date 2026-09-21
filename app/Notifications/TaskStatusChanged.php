<?php

namespace App\Notifications;

use App\Models\Todo;
use Illuminate\Notifications\Notification;

/**
 * Somebody has moved a task this person handed them: started it, finished it,
 * or put it back to not started. Their note travels with it, because "done,
 * the report is on your desk" is the useful half.
 */
class TaskStatusChanged extends Notification
{
    public function __construct(private readonly Todo $todo, private readonly string $by) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $replace = ['name' => $this->by, 'title' => $this->todo->title];

        [$title, $accent] = match ($this->todo->status) {
            Todo::DONE => [__(':name finished “:title”', $replace), 'success'],
            Todo::IN_PROGRESS => [__(':name started “:title”', $replace), 'amber'],
            default => [__(':name reopened “:title”', $replace), 'stone'],
        };

        return [
            'kind' => 'todo.status',
            'icon' => 'todo',
            'accent' => $accent,
            'title' => $title,
            'body' => $this->todo->status_note ?: Todo::statusLabel($this->todo->status),
            'url' => route('todos.index', ['view' => 'assigned'], false),
            'todo_id' => $this->todo->id,
            'status' => $this->todo->status,
        ];
    }
}
