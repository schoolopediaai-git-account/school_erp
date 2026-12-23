<?php

namespace App\Services\Reports\Breakdowns;

use App\Models\User;
use App\Services\Reports\StudentBreakdownService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Student details: the roll split by one detail a class is sorted by -
 * gender, category, religion, house ... The counting stays in
 * StudentBreakdownService; this is its face on the Report dropdown.
 */
final class DetailsBreakdown implements Breakdown
{
    public function __construct(private readonly StudentBreakdownService $service) {}

    public function key(): string
    {
        return 'details';
    }

    public function label(): string
    {
        return __('Student details');
    }

    public function filters(): array
    {
        return [
            'detail' => ['label' => __('Detail'), 'type' => 'select', 'options' => StudentBreakdownService::details()],
        ];
    }

    public function defaults(): array
    {
        return ['detail' => 'gender'];
    }

    /**
     * The detail's list in the school's order, plus any value a student on
     * the roll still holds that the list no longer offers (a retired blood
     * group) - a count never vanishes because its label was switched off.
     * "Not filled" last.
     */
    public function values(array $filters): array
    {
        $detail = $this->detail($filters);

        return $this->service->columns($detail, $this->service->counts(auth()->user(), $detail, null, null, 'class'));
    }

    public function mutedValues(): array
    {
        return [StudentBreakdownService::BLANK];
    }

    public function counts(?User $for, array $filters, ?int $classId, ?int $sectionId, string $by): array
    {
        return $this->service->counts($for, $this->detail($filters), $classId, $sectionId, $by);
    }

    public function students(?User $for, array $filters, string $value, ?int $classId, ?int $sectionId): Builder
    {
        return $this->service->students($for, $this->detail($filters), $value, $classId, $sectionId);
    }

    /** Every student in the list holds the same value: nothing to add. */
    public function listColumns(array $filters, iterable $students): array
    {
        return [];
    }

    /** @param  array<string, string|null>  $filters */
    private function detail(array $filters): string
    {
        $detail = $filters['detail'] ?? null;

        return StudentBreakdownService::exists($detail) ? (string) $detail : 'gender';
    }
}
