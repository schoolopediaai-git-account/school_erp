<?php

namespace App\Http\Requests\Api;

use App\Models\Homework;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of homework sent from the app - types and sizes only.
 *
 * Whether the class is one this person teaches, whether the section is in the
 * class, whether the due day is before the day it was set, what a file really
 * is (sniffed, not trusted by its extension) - none of that is here. It is all
 * in HomeworkService::save, which the Homework screen calls too, so the phone
 * and the desk are refused in the same words (G-3).
 *
 * Presence is the service's to check as well ("Choose the class.", "Homework
 * needs a title."), so a missing field reads the same on both surfaces.
 */
class HomeworkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'school_class_id' => ['nullable', 'integer'],
            'section_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:5000'],
            'assigned_on' => ['nullable', 'date_format:Y-m-d'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'link_url' => ['nullable', 'string', 'max:500'],
            // The size is capped here too, so a 50 MB upload is turned away
            // before anything reads it; the type is the service's sniff.
            'attachment' => ['nullable', 'file', 'max:'.Homework::MAX_ATTACHMENT_KB],
            'remove_attachment' => ['nullable', 'in:0,1,true,false'],
        ];
    }
}
