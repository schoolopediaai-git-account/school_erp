<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Accounts\AccountCompany;
use App\Models\FeeReceipt;
use App\Models\LwtcReceipt;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use Illuminate\Support\Facades\DB;

/**
 * Fee and LWTC receipt numbers per accounts company (multi-company plan
 * §5.1). One door for both series, so the rule lives in one place.
 *
 * Each company says how its students' receipts are numbered
 * (account_companies.receipt_series):
 *
 *   shared  the school's one series, as before multi-company:
 *           fee  `2026-27/00142`, LWTC `LWTC/2026-27/0001`
 *   own     the company's own counter (document_sequences, the series key
 *           carries the company id) behind its prefix:
 *           fee  `CB/2026-27/00001`, LWTC `CB/LWTC/2026-27/0001`
 *           No prefix typed: the company's short name and a slash, so two
 *           own series can never print the same number.
 *
 * **A change counts from a new session only** - mid-year, a switch would
 * leave two receipts with one number or a gap a parent cannot explain.
 * canChangeNow() is the rule the Companies setup screen asks before saving a
 * change of series or prefix: allowed while no fee or LWTC receipt has been
 * issued this session for a student of that company. Numbers already given
 * never change - a receipt keeps its receipt_no for ever.
 *
 * The student's company is the one their money posts to
 * (StudentCompanyResolver).
 */
class ReceiptSeries
{
    /** document_sequences.series for a company's own fee receipts. */
    public static function feeSeries(int $companyId): string
    {
        return 'FEE:C'.$companyId;
    }

    /** document_sequences.series for a company's own LWTC receipts. */
    public static function lwtcSeries(int $companyId): string
    {
        return LwtcService::SERIES.':C'.$companyId;
    }

    public function __construct(
        private readonly SchoolContext $context,
        private readonly DocumentNumberService $numbers,
        private readonly FeeCompanyService $companies,
    ) {}

    /** The next fee receipt number for this student. Call inside the transaction that saves the receipt. */
    public function nextFeeNumber(int $studentId, AcademicSession $session): string
    {
        $company = $this->ownSeriesCompany($studentId);

        if ($company !== null) {
            $serial = $this->numbers->next(self::feeSeries((int) $company->id), (int) $session->id, (int) $company->school_id);

            return $this->prefixOf($company).$session->name.'/'.str_pad((string) $serial, 5, '0', STR_PAD_LEFT);
        }

        return $this->nextSharedFeeNumber($session->name);
    }

    /** The next LWTC receipt number for this student. Call inside the transaction that saves the receipt. */
    public function nextLwtcNumber(int $studentId, AcademicSession $session, int $schoolId): string
    {
        $company = $this->ownSeriesCompany($studentId);

        if ($company !== null) {
            $serial = $this->numbers->next(self::lwtcSeries((int) $company->id), (int) $session->id, $schoolId);

            return $this->prefixOf($company).LwtcService::formatNumber($session->name, $serial);
        }

        return LwtcService::formatNumber($session->name, $this->numbers->next(LwtcService::SERIES, (int) $session->id, $schoolId));
    }

    /**
     * Whether the company's series or prefix may change now: only before its
     * first receipt of the working session (fee or LWTC). The screen shows
     * whyNot() when it may not.
     */
    public function canChangeNow(AccountCompany $company): bool
    {
        return $this->whyNot($company) === null;
    }

    /** Null when a change is allowed; otherwise the sentence the screen shows. */
    public function whyNot(AccountCompany $company): ?string
    {
        $session = $this->context->session();

        if ($session === null) {
            return null;
        }

        $students = $this->companies->constrainStudents(DB::query()->select('id')->from('students'), 'students.id', [(int) $company->id]);

        $issued = FeeReceipt::query()->withoutGlobalScope(FeeReceipt::NOT_REMOVED)->where('academic_session_id', $session->id)->whereIn('student_id', $students)->exists()
            || LwtcReceipt::query()->where('academic_session_id', $session->id)->whereIn('student_id', $students)->exists();

        return $issued
            ? __('Receipts have already been issued in :session for :company. The receipt number series can change only from a new session, before its first receipt.', [
                'session' => $session->name,
                'company' => $company->name,
            ])
            : null;
    }

    /** The company of this student when it keeps its own series; null for the shared one. */
    private function ownSeriesCompany(int $studentId): ?AccountCompany
    {
        $company = $this->companies->activeCompanies()[$this->companies->companyIdFor($studentId)] ?? null;

        return $company !== null && $company->receipt_series === AccountCompany::SERIES_OWN ? $company : null;
    }

    /** "CB/" - the prefix as typed (a slash added when it has none), else the short name. */
    private function prefixOf(AccountCompany $company): string
    {
        $prefix = trim((string) ($company->receipt_prefix ?? ''));

        if ($prefix === '') {
            $prefix = mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $company->displayName()) ?: 'C'.$company->id, 0, 9);
        }

        return str_ends_with($prefix, '/') || str_ends_with($prefix, '-') ? $prefix : $prefix.'/';
    }

    /**
     * The school's shared fee series: one counter for the whole school,
     * restarting each session with the session in the number
     * (FeeRules::RECEIPT_SERIES_PER_SESSION) - `2026-27/00142`. Locked while
     * it is read, so twenty counters at once get twenty different numbers.
     * A company's own series (`CB/2026-27/...`) never matches the pattern.
     */
    private function nextSharedFeeNumber(string $sessionName): string
    {
        $prefix = FeeRules::RECEIPT_SERIES_PER_SESSION ? $sessionName.'/' : '';

        $last = FeeReceipt::withoutGlobalScope(FeeReceipt::NOT_REMOVED)->where('receipt_no', 'like', $prefix.'%')
            // Longest first, then highest: plain string ordering puts /9999
            // above /10000, and the school would start reusing numbers.
            ->orderByRaw('LENGTH(receipt_no) DESC, receipt_no DESC')
            ->lockForUpdate()
            ->value('receipt_no');

        $sequence = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }
}
