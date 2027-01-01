<?php

namespace App\Http\Resources;

use App\Models\AdmitCardRelease;
use App\Models\Enrollment;
use App\Models\Student;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One child's admit card for one exam, as the parents' app shows it - what
 * the printed card carries (AdmitCardService::cards), with each paper's date
 * and times both as values and as words, and a short-lived PDF address for
 * the same card the school prints.
 *
 * Built from AdmitCardService::childCard() plus `student` and `pdf_url`.
 *
 * @property array{release: AdmitCardRelease, card: array<string, mixed>, enrollment: Enrollment, schedule: Collection<int, array<string, mixed>>, student: Student, pdf_url: string} $resource
 */
class ChildAdmitCardResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $release = $this->resource['release'];
        $card = $this->resource['card'];
        $enrollment = $this->resource['enrollment'];
        $student = $this->resource['student'];

        $class = (string) ($enrollment->schoolClass?->code ?: $enrollment->schoolClass?->name);
        $section = $enrollment->section?->name;
        $roll = $card['roll_no'] ?? null;

        return [
            'exam' => [
                'id' => (int) $release->exam_id,
                'name' => $release->exam?->name,
            ],
            'session' => $card['session'] ?? null,
            'released_at' => $release->released_at->toIso8601String(),
            'student' => [
                'id' => (int) $student->id,
                'name' => $student->fullName(),
                'admission_no' => $student->admission_no,
                // The RTE badge beside the name (Student::isRte).
                'is_rte' => $student->isRte(),
            ],
            'class_label' => $section ? $class.' / '.$section : $class,
            'roll_no' => $roll !== null && $roll !== '' ? (string) $roll : null,
            'father_name' => ($card['father'] ?? null) ?: null,
            'mother_name' => ($card['mother'] ?? null) ?: null,
            'dob' => $student->dob?->toDateString(),
            'photo_url' => $student->photo ? route('api.students.photo', $student) : null,
            'papers' => $this->resource['schedule']->map(fn (array $paper) => $this->paper($paper))->values()->all(),
            'pdf_url' => $this->resource['pdf_url'],
        ];
    }

    /**
     * @param  array<string, mixed>  $paper
     * @return array<string, mixed>
     */
    private function paper(array $paper): array
    {
        $on = $paper['exam_on'] ? CarbonImmutable::parse($paper['exam_on']) : null;
        $clock = fn (?string $time) => $time ? strtolower((string) CarbonImmutable::createFromFormat('H:i', $time)?->format('g:i a')) : null;
        $from = $clock($paper['starts_at']);
        $to = $clock($paper['ends_at']);

        return [
            'subject' => $paper['subject'],
            'code' => $paper['code'] ?: null,
            'exam_on' => $paper['exam_on'],
            'exam_on_label' => $on?->translatedFormat('D, d/m/Y'),
            'starts_at' => $paper['starts_at'],
            'ends_at' => $paper['ends_at'],
            'time_label' => $from && $to ? $from.' – '.$to : null,
            'room' => $paper['room'] ?: null,
        ];
    }
}
