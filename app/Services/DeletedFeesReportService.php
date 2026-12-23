<?php

namespace App\Services;

use App\Models\FeeEntryDeletion;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Deleted fees: what was deleted between two days, newest first.
 * The rows on screen, the total and the Excel file all come from here.
 */
class DeletedFeesReportService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * @param  array<string, mixed>  $f  from, to (days it was deleted), class_id, section_id, mode_code, search, company_id
     * @return Builder<FeeEntryDeletion>
     */
    public function query(array $f): Builder
    {
        $search = trim((string) ($f['search'] ?? ''));
        $sessionId = $this->context->sessionId();

        $query = FeeEntryDeletion::query()
            ->with(['student' => fn ($q) => $q->withTrashed()->with(['enrollments' => fn ($e) => $e->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])]), 'mode', 'deletedBy'])
            ->where('fee_entry_deletions.academic_session_id', $sessionId)
            ->whereBetween('fee_entry_deletions.deleted_on', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['mode_code'] ?? null, fn (Builder $q, string $code) => $q->where('mode_id', $this->lookups->find('payment_mode', $code) ?? 0))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('receipt_no', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhereIn('student_id', Student::query()->search($search)->select('id'))));

        if (($f['class_id'] ?? null) !== null) {
            $query->whereExists(fn (QueryBuilder $e) => $e->selectRaw('1')->from('enrollments')
                ->whereColumn('enrollments.student_id', 'fee_entry_deletions.student_id')
                ->whereColumn('enrollments.academic_session_id', 'fee_entry_deletions.academic_session_id')
                ->where('enrollments.school_class_id', $f['class_id'])
                ->when($f['section_id'] ?? null, fn ($q, $id) => $q->where('enrollments.section_id', $id)));
        }

        if (($f['company_id'] ?? null) !== null) {
            app(FeeCompanyService::class)->constrainStudents($query, 'fee_entry_deletions.student_id', [$f['company_id']]);
        }

        return $query->orderByDesc('fee_entry_deletions.deleted_on')->orderByDesc('fee_entry_deletions.id');
    }

    /** @param  array<string, mixed>  $filters */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(fn () => Sheet::writeBook('php://output', [[
            'name' => __('Deleted fees'),
            'headings' => $this->headings(),
            'rows' => $this->rows($filters),
            'widths' => [4 => 26, 7 => 34, 13 => 40],
        ]], letterhead: true), $fileName, ['Content-Type' => Sheet::MIME]);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Deleted on'), __('Receipt no'), __('Entry date'), __('Student'), __('Adm. no'), __('Class'),
            __('Fee'), __('Type'), __('Mode'), __('Fee amount'), __('Late fee'), __('Amount'), __('Reason'), __('Deleted by'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|float|null>>
     */
    public function rows(array $filters): \Generator
    {
        $total = 0.0;

        foreach ($this->query($filters)->lazy(500) as $row) {
            $amount = round((float) $row->amount, 2);
            $fine = round((float) $row->fine_amount, 2);
            $total += $amount;

            yield [
                $row->deleted_on?->format('d/m/Y h:i A'), $row->receipt_no, $row->entry_date->format('d/m/Y'),
                $row->student?->fullName(), $row->student?->admission_no, $row->student?->enrollments->first()?->classLabel(),
                $row->label, $this->typeOf($row), $row->mode?->name,
                round($amount - $fine, 2), $fine, $amount, $row->reason, $row->deletedBy?->name,
            ];
        }

        yield [];
        yield [__('Total'), null, null, null, null, null, null, null, null, null, null, round($total, 2), null, null];
    }

    public function typeOf(FeeEntryDeletion $row): string
    {
        return __(FeeCollectionReportService::TYPES[$row->kind] ?? $row->kind);
    }
}
