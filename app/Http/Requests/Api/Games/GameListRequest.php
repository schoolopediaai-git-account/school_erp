<?php

namespace App\Http\Requests\Api\Games;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/games?subject_id=&chapter_id=&topic_id=
 * (docs/design/smart-class-games-plan.md 9.4): the games at exactly the
 * level asked - on the book (no chapter), on a whole chapter (no topic) or
 * on a topic. A topic needs its chapter.
 */
class GameListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'subject_id' => ['required', 'integer', 'min:1'],
            'chapter_id' => ['nullable', 'integer', 'min:1', 'required_with:topic_id'],
            'topic_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'subject_id.required' => __('Choose a book first.'),
            'chapter_id.required_with' => __('Choose the chapter of this topic.'),
        ];
    }

    public function subjectId(): int
    {
        return $this->integer('subject_id');
    }

    public function chapterId(): ?int
    {
        return $this->filled('chapter_id') ? $this->integer('chapter_id') : null;
    }

    public function topicId(): ?int
    {
        return $this->filled('topic_id') ? $this->integer('topic_id') : null;
    }
}
