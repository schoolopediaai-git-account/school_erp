<?php

namespace App\Support\Printing;

use App\Models\School;

/**
 * The top of everything the school prints - report cards, certificates,
 * reports (PDF and browser print alike).
 *
 * If the school has uploaded a print header (Settings → School details), that
 * image is the header, as the school laid it out. If not, the header is made
 * from the school's details: logo, name, address, contact, affiliation. Either
 * way every document reads it from here, so a new letterhead changes them all.
 *
 * Images come back as PNG data URIs: the PDF renderer does not read WebP,
 * which is how uploads are stored.
 */
final class Letterhead
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /**
     * @return array{image: ?string, logo: ?string, name: string, lines: list<string>}
     */
    public static function for(?School $school): array
    {
        $key = ($school?->id ?? 0).'-'.($school?->updated_at?->timestamp ?? 0);

        return self::$cache[$key] ??= [
            'image' => $school?->hasPrintHeader() ? self::png($school->print_header_disk, $school->print_header_path, 2400) : null,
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
            collect([
                $school->boardLabel() ?: null,
                $school->affiliation_no ? __('Affiliation no. :n', ['n' => $school->affiliation_no]) : null,
                $school->code ? __('School code :n', ['n' => $school->code]) : null,
                $school->udise_code ? __('UDISE :n', ['n' => $school->udise_code]) : null,
            ])->filter()->implode(' · '),
        ]));
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    private static function png(?string $disk, ?string $path, int $edge): ?string
    {
        return PrintImage::png($disk, $path, $edge);
    }
}
