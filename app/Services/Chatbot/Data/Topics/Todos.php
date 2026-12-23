<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Todo;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\Topic;
use App\Support\Chatbot\ChatReply;
use Illuminate\Support\Carbon;

/**
 * The asking person's own to-do list. Read only through $user->todos() and
 * $user->assignedTodos(), like the To-do page - nobody else's list can come
 * back.
 */
final class Todos extends Topic
{
    public function questions(): array
    {
        return [
            'todo_due' => [
                'label' => 'What is on my to-do list today?',
                'audience' => 'staff',
                'abilities' => ['todo.use'],
                'words' => [
                    ['todo', 'todos', 'to do', 'to-do', 'to do list', 'task', 'tasks'],
                    ['today', 'due', 'overdue', 'pending', 'late', 'my', 'list', 'open', 'left', 'count', 'what', 'mine'],
                ],
                'examples' => ['What is on my to-do list today?', 'My overdue tasks', 'How many tasks are pending?'],
                'description' => 'The asking person\'s own to-do items not done yet: due today, overdue, and how many tasks they handed to others are still open.',
                'properties' => [],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        $today = Carbon::today()->toDateString();
        $open = $ask->user->todos()->open()->inDueOrder()->get(['id', 'title', 'due_on', 'due_at', 'completed_at']);
        $dueToday = $open->filter(fn (Todo $t) => $t->due_on?->toDateString() === $today);
        $overdue = $open->filter(fn (Todo $t) => $t->isOverdue());
        $link = $this->link($ask->user, 'Open my to-do list', 'todos.index', [], 'todo.use');

        if ($open->isEmpty()) {
            $text = 'Your to-do list has nothing left to do.';
        } else {
            $text = $open->count().' '.($open->count() === 1 ? 'item' : 'items').' not done.';
            $text .= $dueToday->isEmpty()
                ? ' Nothing is due today.'
                : ' Due today: '.$this->names($dueToday->map(fn (Todo $t) => $t->title.($t->time() ? ' ('.$t->time().')' : ''))).'.';

            if ($overdue->isNotEmpty()) {
                $text .= ' Overdue: '.$this->names($overdue->map(fn (Todo $t) => $t->title.' ('.$t->due_on?->format('d/m/Y').')')).'.';
            }
        }

        if (app(Access::class)->allows($ask->user, 'todo.assign')) {
            $given = $ask->user->assignedTodos()->open()->count();

            if ($given > 0) {
                $text .= ' Tasks you gave to others still open: '.$given.'.';
            }
        }

        return $this->answered($ask, $text, [$link]);
    }
}
