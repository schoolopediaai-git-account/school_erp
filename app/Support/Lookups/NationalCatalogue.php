<?php

namespace App\Support\Lookups;

/**
 * The vocabulary every Indian school starts with (ADR-017, M00-16).
 *
 * This is not sample data - it is the national tier of the catalogue, so it is
 * installed by the migration rather than by a seeder that a production deploy
 * would skip. A school adds its own rows on top; it never edits these.
 *
 * Codes are chosen to outlive the database: UDISE+ reporting categories, ISO
 * 639-2 language codes for the scheduled languages, ISO 3166 country codes for
 * nationality. A code is what a rule about "EWS students" still means after a
 * restore.
 */
class NationalCatalogue
{
    /** @return list<array{type: string, code: string, name: string, sort_order: int}> */
    public static function rows(): array
    {
        $rows = [];

        foreach (self::vocabularies() as $type => $values) {
            $order = 0;

            foreach ($values as $code => $name) {
                $rows[] = [
                    'type' => $type,
                    'code' => (string) $code,
                    'name' => $name,
                    'sort_order' => $order += 10,
                ];
            }
        }

        return $rows;
    }

    /** @return array<string, array<string, string>> */
    public static function vocabularies(): array
    {
        return [
            'gender' => [
                'M' => 'Male',
                'F' => 'Female',
                // UDISE+ reports a third category; a school cannot leave a
                // child out of the return because the form had two buttons.
                'O' => 'Other',
            ],

            'category' => [
                'GEN' => 'General',
                'OBC' => 'OBC',
                'SC' => 'SC',
                'ST' => 'ST',
                'EWS' => 'EWS',
            ],

            'religion' => [
                'HIN' => 'Hindu',
                'MUS' => 'Muslim',
                'CHR' => 'Christian',
                'SIK' => 'Sikh',
                'BUD' => 'Buddhist',
                'JAI' => 'Jain',
                'PAR' => 'Parsi',
                'OTH' => 'Other',
            ],

            // The 22 scheduled languages, plus English and an escape hatch.
            'mother_tongue' => [
                'ASM' => 'Assamese',
                'BEN' => 'Bengali',
                'BOD' => 'Bodo',
                'DOG' => 'Dogri',
                'ENG' => 'English',
                'GUJ' => 'Gujarati',
                'HIN' => 'Hindi',
                'KAN' => 'Kannada',
                'KAS' => 'Kashmiri',
                'KOK' => 'Konkani',
                'MAI' => 'Maithili',
                'MAL' => 'Malayalam',
                'MNI' => 'Manipuri',
                'MAR' => 'Marathi',
                'NEP' => 'Nepali',
                'ORI' => 'Odia',
                'PUN' => 'Punjabi',
                'SAN' => 'Sanskrit',
                'SAT' => 'Santali',
                'SND' => 'Sindhi',
                'TAM' => 'Tamil',
                'TEL' => 'Telugu',
                'URD' => 'Urdu',
                'OTH' => 'Other',
            ],

            'blood_group' => [
                'A+' => 'A+',
                'A-' => 'A-',
                'B+' => 'B+',
                'B-' => 'B-',
                'AB+' => 'AB+',
                'AB-' => 'AB-',
                'O+' => 'O+',
                'O-' => 'O-',
            ],

            'nationality' => [
                'IN' => 'Indian',
                'NP' => 'Nepali',
                'BT' => 'Bhutanese',
                'BD' => 'Bangladeshi',
                'LK' => 'Sri Lankan',
                'AF' => 'Afghan',
                'OTH' => 'Other',
            ],

            'relationship' => [
                'FATHER' => 'Father',
                'MOTHER' => 'Mother',
                'GRANDPARENT' => 'Grandparent',
                'UNCLE' => 'Uncle / Aunt',
                'SIBLING' => 'Elder sibling',
                'GUARDIAN' => 'Legal guardian',
                'OTHER' => 'Other',
            ],
        ];
    }
}
