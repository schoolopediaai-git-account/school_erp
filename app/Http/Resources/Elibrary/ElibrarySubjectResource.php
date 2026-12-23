<?php

namespace App\Http\Resources\Elibrary;

use App\Models\SmartClass\Subject;
use App\Services\SmartClass\SubjectIcons;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A Smart class subject on the app's E-library (docs/design/smart-class-
 * elibrary-plan.md 3.3, 10B). Both kinds carry chapters_count (a general
 * subject's chapters are optional) and documents_count - every PDF of the
 * subject this reader may open. A general subject also carries
 * subject_documents_count: its own PDFs, on no chapter
 * (GET /elibrary/subjects/{id}/documents). The counts come from
 * ElibraryCatalogue. icon_url (E14.1) is never null: the subject's logo, or the
 * flat book drawn by the server in its colour.
 *
 * @mixin Subject
 */
class ElibrarySubjectResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'short_name' => $this->short_name,
            'colour' => $this->colour,
            // Never null (E14.1): the logo, or the flat book in `colour`.
            'icon_url' => self::iconUrl($this->resource),
            'chapters_count' => (int) $this->getAttribute('chapters_count'),
            'documents_count' => (int) $this->getAttribute('documents_count'),
            'subject_documents_count' => $this->when(! $this->is_class_subject, fn () => (int) $this->getAttribute('subject_documents_count')),
        ];
    }

    /** The subject's picture; ?v= changes with the subject (a new logo or colour), so the app fetches it again. */
    public static function iconUrl(Subject $subject): string
    {
        return route('api.elibrary.subjects.icon', [
            'subject' => $subject->id,
            'v' => ($subject->updated_at?->getTimestamp() ?? 0).'.'.SubjectIcons::VERSION,
        ]);
    }
}
