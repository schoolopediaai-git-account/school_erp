<?php

namespace App\Support\Printing;

use App\Listeners\Accounts\FeePoster;
use App\Listeners\Accounts\LwtcPoster;
use App\Models\Accounts\AccountCompany;
use App\Models\School;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;
use Throwable;

/**
 * The top of everything the school prints - report cards, certificates,
 * reports (PDF and browser print alike).
 *
 * If the school has uploaded a print header (Settings → School details), that
 * image is the header, as the school laid it out. If not, the header is made
 * from the school's details: logo, name, address and contact. Either
 * way every document reads it from here, so a new letterhead changes them all.
 *
 * Images come back as PNG data URIs: the PDF renderer does not read WebP,
 * which is how uploads are stored.
 *
 * Accounts companies (multi-company plan §5.2): money papers - fee and LWTC
 * receipts, donation receipts, vouchers, the BRS and account reports - print
 * the heading of the company whose books they belong to (heading()). A
 * company with its own letterhead prints its own name, address, phone and
 * registration number (PAN, 12A and 80G too on a donation receipt); any other
 * company prints the school's letterhead, exactly as before.
 */
final class Letterhead
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /** @var array<string, ?float> */
    private static array $ratios = [];

    /**
     * @return array{image: ?string, logo: ?string, name: string, lines: list<string>}
     */
    public static function for(?School $school): array
    {
        $key = ($school?->id ?? 0).'-'.($school?->updated_at?->timestamp ?? 0);

        return self::$cache[$key] ??= [
            'image' => $school?->hasPrintHeader() ? PrintImage::png($school->print_header_disk, $school->print_header_path, 2400, trim: true) : null,
            'logo' => $school?->hasLogo() ? self::png($school->logo_disk, $school->logo_path, 240) : null,
            'name' => (string) ($school?->name ?? ''),
            'lines' => self::lines($school),
        ];
    }

    /**
     * The details under the name, a line each, empty ones left out.
     *
     * @return list<string>
     */
    public static function lines(?School $school): array
    {
        if (! $school) {
            return [];
        }

        return array_values(array_filter([
            collect([$school->address, $school->locality()])->filter()->implode(', '),
            collect([
                $school->phone ? __('Phone :n', ['n' => $school->phone]) : null,
                $school->email,
                $school->website,
            ])->filter()->implode(' · '),
            // No board / affiliation / school code / UDISE line (owner,
            // 2026-11-10): they are entered on School details but no longer
            // printed on receipts, reports or any other document.
        ]));
    }

    /**
     * The name and lines at the top of a money paper: the company's own
     * letterhead when it has one, else the school's (name and lines()).
     *
     * 'image' is the school's print header (Settings → School details): when
     * it is there the paper prints it in place of the name and lines. A
     * company with its own letterhead never prints the school's image.
     *
     * @return array{name: string, lines: list<string>, logo: ?string, image: ?string}
     */
    public static function heading(?School $school, ?AccountCompany $company = null, bool $registrations = false): array
    {
        if ($company === null || ! $company->own_letterhead) {
            return ['name' => (string) ($school?->name ?? ''), 'lines' => self::lines($school), 'logo' => null, 'image' => self::for($school)['image']];
        }

        $regs = array_filter([
            $company->registration_no ? __('Reg. no. :n', ['n' => $company->registration_no]) : null,
            $registrations && $company->pan ? __('PAN :n', ['n' => $company->pan]) : null,
            $registrations && $company->reg_12a ? __('12A :n', ['n' => $company->reg_12a]) : null,
            $registrations && $company->reg_80g ? __('80G :n', ['n' => $company->reg_80g]) : null,
        ]);

        return [
            'name' => (string) $company->name,
            'lines' => array_values(array_filter([
                (string) $company->address,
                collect([$company->phone ? __('Phone :n', ['n' => $company->phone]) : null, $company->email])->filter()->implode(' · '),
                implode(' · ', $regs),
            ])),
            'logo' => $company->logo_path ? self::png('local', $company->logo_path, 240) : null,
            'image' => null,
        ];
    }

    /**
     * Height over width of a PNG data URI, or null when it cannot be read.
     * The PDF header partial uses it to fit the print header without
     * stretching it (pdf/partials/header-image).
     */
    public static function ratio(?string $image): ?float
    {
        if ($image === null || ! str_contains($image, ',')) {
            return null;
        }

        $key = md5($image);

        if (! array_key_exists($key, self::$ratios)) {
            $size = @getimagesizefromstring((string) base64_decode(substr($image, strpos($image, ',') + 1), true));
            self::$ratios[$key] = is_array($size) && $size[0] > 0 ? $size[1] / $size[0] : null;
        }

        return self::$ratios[$key];
    }

    /** heading() for the company whose books Accounts has open - vouchers, BRS, reports, donations. */
    public static function forOpenCompany(?School $school, bool $registrations = false): array
    {
        return self::heading($school, self::company(fn (AccountsContext $c) => $c->companyIdOrNull()), $registrations);
    }

    /** heading() for a fee receipt: the company it was posted in, else the student's. */
    public static function forFeeReceipt(?School $school, int $receiptId, ?int $studentId): array
    {
        return self::heading($school, self::company(fn () => app(FeePoster::class)->companyIdForReceipt($receiptId, $studentId)));
    }

    /** heading() for an LWTC receipt: the company it was posted in, else the student's. */
    public static function forLwtcReceipt(?School $school, int $receiptId, ?int $studentId): array
    {
        return self::heading($school, self::company(function () use ($receiptId, $studentId) {
            $posted = app(LwtcPoster::class)->liveVoucher($receiptId);

            return $posted !== null ? (int) $posted->company_id
                : ($studentId !== null ? app(StudentCompanyResolver::class)->companyIdFor($studentId) : null);
        }));
    }

    /** heading() for a student's fee paper with no receipt (an instalment): the student's company. */
    public static function forStudent(?School $school, ?int $studentId): array
    {
        return self::heading($school, self::company(fn () => $studentId !== null ? app(StudentCompanyResolver::class)->companyIdFor($studentId) : null));
    }

    /**
     * forStudent() for many students, read once a company.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{name: string, lines: list<string>, logo: ?string, image: ?string}> by student id
     */
    public static function forStudents(?School $school, array $studentIds): array
    {
        try {
            $companies = app(StudentCompanyResolver::class)->companyIdsFor($studentIds);
        } catch (Throwable) {
            // No books: the school's letterhead for everybody.
            $companies = [];
        }

        $headings = [];
        $out = [];

        foreach ($studentIds as $id) {
            $company = $companies[(int) $id] ?? null;
            $out[(int) $id] = $headings[(int) $company] ??= self::heading($school, self::company(fn () => $company));
        }

        return $out;
    }

    /** @param  callable(AccountsContext): ?int  $pick */
    private static function company(callable $pick): ?AccountCompany
    {
        try {
            $id = $pick(app(AccountsContext::class));
        } catch (Throwable) {
            // No school yet, or no books: the school's letterhead.
            return null;
        }

        // scope-exempt: the id came from this school's context or its posted voucher.
        return $id !== null ? AccountCompany::query()->withoutGlobalScopes()->find($id) : null;
    }

    public static function forget(): void
    {
        self::$cache = [];
        self::$ratios = [];
    }

    private static function png(?string $disk, ?string $path, int $edge): ?string
    {
        return PrintImage::png($disk, $path, $edge);
    }
}
