<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Staff;
use App\Services\Payroll\SalarySetupService;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Staff\MissingStaffFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Staff -> Incomplete data: which details are missing from staff records,
 * from whom, and filling them in (ADR-002 - the screen holds filters and
 * calls this). The staff twin of IncompleteDataService.
 *
 * Who is counted: the staff **on the roll** - a live record (not removed)
 * whose status works as Active or On leave, the same people the staff form
 * keeps without a leaving date. Somebody who has resigned or retired is not
 * the office's work today; counting them would keep the numbers from ever
 * reaching zero.
 *
 * The columns are designations (Teacher, Clerk, Driver...), as a class is on
 * the students' page.
 */
class StaffIncompleteDataService
{
    /** The status behaviours that are still on the roll. */
    public const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(
        private readonly StaffService $staff,
        private readonly LookupCatalogue $catalogue,
    ) {}

    /**
     * The staff on the roll, narrowed to a designation and to teaching or
     * not ('yes' / 'no' / '' for both).
     *
     * @return Builder<Staff>
     */
    public function roll(?int $designationId = null, string $teaching = ''): Builder
    {
        return Staff::query()
            ->whereIn('staff.status', self::ON_ROLL)
            ->when($designationId, fn (Builder $q) => $q->where('staff.designation_id', $designationId))
            ->when($teaching !== '', fn (Builder $q) => $q->where('staff.is_teaching', $teaching === 'yes'));
    }

    /**
     * How many are on the roll, designation by designation - what every
     * count on the page is out of. Nobody without a designation goes
     * uncounted: they sit under 0.
     *
     * @return array<int, int> designation id => staff
     */
    public function rollCounts(?int $designationId = null, string $teaching = ''): array
    {
        return $this->grouped($this->roll($designationId, $teaching));
    }

    /**
     * How many on the roll lack each detail, designation by designation: one
     * grouped count per detail, never one per cell.
     *
     * @return array<string, array<int, int>> field => designation id => staff missing it
     */
    public function counts(?int $designationId = null, string $teaching = ''): array
    {
        $counts = [];

        foreach (MissingStaffFields::keys() as $key) {
            $counts[$key] = $this->grouped(MissingStaffFields::whereBlank($this->roll($designationId, $teaching), $key));
        }

        return $counts;
    }

    /**
     * The staff missing one detail - and those whose ids are in $keep,
     * already filled on this visit, so a row does not vanish from under the
     * clerk the moment it is saved.
     *
     * @param  list<int>  $keep
     * @return Builder<Staff>
     */
    public function missing(string $field, ?int $designationId = null, string $teaching = '', string $search = '', array $keep = []): Builder
    {
        return $this->roll($designationId, $teaching)
            ->where(fn (Builder $q) => MissingStaffFields::whereBlank($q, $field)
                ->when($keep !== [], fn (Builder $w) => $w->orWhereIn('staff.id', $keep)))
            ->search($search)
            ->select('staff.*')
            ->with('photo');
    }

    /**
     * Fill one part of one detail (the address and the bank account have
     * two) through StaffService, so the audit trail and updated_by are the
     * same as a change made on the form. The value has been validated by the
     * caller with MissingStaffFields::rules().
     */
    public function fill(Staff $staff, string $field, string $part, ?string $value, ?int $userId = null): Staff
    {
        $spec = MissingStaffFields::get($field)['parts'][$part] ?? null;

        if ($spec === null) {
            throw new DomainRefusal(__('That detail cannot be filled in here.'));
        }

        // A salary is a Payroll version from the usual date, never a column.
        if (MissingStaffFields::get($field)['on'] === 'salary') {
            app(SalarySetupService::class)->saveMonthlySalary($staff, (string) $value);

            return $staff;
        }

        return $this->staff->update($staff, [$spec['rule'] => $value], $userId);
    }

    /**
     * The photograph, through the same upload path as the Documents step of
     * the staff form.
     */
    public function attachPhoto(Staff $staff, UploadedFile $file, ?int $userId = null): void
    {
        $type = $this->catalogue->firstMappedTo('staff_document_type', 'PHOTO');

        if ($type === null) {
            throw new DomainRefusal(__('No document type works as the staff photograph. Add one on Master lists → Staff document types first.'));
        }

        DB::transaction(function () use ($staff, $type, $file, $userId) {
            $this->staff->attachDocument($staff, $type, $file, $userId);
            $staff->update(['updated_by' => $userId]);
        });
    }

    /**
     * @param  Builder<Staff>  $query
     * @return array<int, int>
     */
    private function grouped(Builder $query): array
    {
        return $query->toBase()
            ->selectRaw('coalesce(staff.designation_id, 0) as designation, count(*) as people')
            ->groupByRaw('coalesce(staff.designation_id, 0)')
            ->pluck('people', 'designation')
            ->mapWithKeys(fn ($n, $designation) => [(int) $designation => (int) $n])
            ->all();
    }
}
