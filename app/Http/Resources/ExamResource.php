<?php

namespace App\Http\Resources;

use App\Models\Exam;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An exam as the app lists it: what it is, when, and who sits it.
 *
 * @mixin Exam
 */
class ExamResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            // The built-in kind it behaves like, and the school's own.
            'kind' => $this->kind,
            'kind_code' => $this->kind_code,
            'kind_label' => $this->kindLabel(),
            'term' => $this->term_code,
            'term_label' => $this->termLabel(),
            'starts_on' => $this->starts_on?->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            'classes' => $this->whenLoaded('classes', fn () => $this->classes->sortBy('sequence')->pluck('code')->values()),
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
