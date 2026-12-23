<?php

namespace App\Support\Admissions;

use App\Models\AdmissionDocumentRule;
use App\Support\Lookups\LookupCatalogue;

/**
 * Which documents an admission application needs, and when - in one place.
 *
 * The public page's list, the form's Documents step, the submit check, the
 * staff review checklist, approval, the acknowledgement PDF and the printed
 * paper form all read this. The school sets the list on Admission settings ->
 * Documents (admission_document_rules); a school that has never saved it gets
 * DEFAULTS, the rules written out for sign-off in docs/rules/online-admission.md.
 *
 * Codes are the codes of the school's document type list
 * (student_document_type). A school may rename a type on Settings -> Lists;
 * the code stays, so these rules keep working. A type the school adds there
 * is not asked for until it is switched on here.
 *
 * `when` (the requirement) is behaviour, so it is a fixed set, not a list:
 *   always         every application
 *   optional       never required
 *   father         unless the father is the parent not in the family
 *   mother         unless the mother is the parent not in the family
 *   category       the category is a reserved one (anything but General and EWS)
 *   income         applying under RTE, or in the EWS category
 *   cwsn           the child is marked CWSN
 *
 * An application sent to the school carries the requirements it was sent
 * under (AdmissionApplication::document_rules, from snapshot()). Passed back
 * in as $asSent, a document is required only if it was then and still is
 * now: a rule the school tightens later never blocks an application already
 * sent, and one it relaxes helps it at once.
 */
class AdmissionDocumentRules
{
    public const REQUIREMENTS = ['always', 'optional', 'father', 'mother', 'category', 'income', 'cwsn'];

    /** Photographs: always images, never a PDF - approval copies them onto photo slots. */
    public const PHOTOS = ['STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO'];

    /** Always asked, always required: approval makes the student's photograph from it. */
    public const STUDENT_PHOTO = 'STUDENT_PHOTO';

    /**
     * The rules until a school saves its own (and what the migration seeded
     * every school with): code => [requirement, images_only, note].
     */
    public const DEFAULTS = [
        'STUDENT_PHOTO' => ['always', true, 'A recent passport-size photograph of the child.'],
        'FATHER_PHOTO' => ['father', true, null],
        'MOTHER_PHOTO' => ['mother', true, null],
        'FAMILY_PHOTO' => ['always', true, 'The child with the parents or guardians they live with.'],
        'BIRTH_CERTIFICATE' => ['always', false, 'Proves the name and the date of birth.'],
        'AADHAAR' => ['always', false, 'The child’s Aadhaar card.'],
        'ADDRESS_PROOF' => ['always', false, 'A utility bill, rent agreement or a parent’s Aadhaar showing this address.'],
        // Optional by the school's choice (2026-09-25): a family often has
        // them only after the old school's session ends.
        'TC' => ['optional', false, 'If the child comes from another school.'],
        'LAST_MARKSHEET' => ['optional', false, 'If the child comes from another school.'],
        'CASTE_CERTIFICATE' => ['category', false, null],
        'INCOME_CERTIFICATE' => ['income', false, 'An income or EWS certificate.'],
        'DISABILITY_CERT' => ['cwsn', false, 'The disability or UDISE certificate.'],
        'FATHER_AADHAAR' => ['optional', false, null],
        'MOTHER_AADHAAR' => ['optional', false, null],
        'MEDICAL' => ['optional', false, 'Immunisation record or a medical note.'],
    ];

    /** Categories that need no caste certificate. */
    private const UNRESERVED_CATEGORIES = ['GEN', 'EWS'];

    /** @var array<string, array{asked: bool, when: string, images_only: bool, note: ?string, sort: int}>|null */
    private ?array $settings = null;

    public function __construct(private readonly LookupCatalogue $lookups) {}

    /**
     * The choices on Admission settings -> Documents, in the admin's words.
     *
     * @return array<string, string>
     */
    public static function requirementOptions(): array
    {
        return [
            'always' => __('Always required'),
            'optional' => __('Optional'),
            'father' => __('Required unless the father is absent (single parent)'),
            'mother' => __('Required unless the mother is absent (single parent)'),
            'category' => __('Required for a reserved category'),
            'income' => __('Required for RTE or EWS'),
            'cwsn' => __('Required when the child is CWSN'),
        ];
    }

    /** When a document is needed, in the applicant's words. */
    public static function requirementPhrase(string $when): string
    {
        return match ($when) {
            'always' => __('Required.'),
            'father' => __('Required, unless the father is the parent not part of the family.'),
            'mother' => __('Required, unless the mother is the parent not part of the family.'),
            'category' => __('Required when the category is SC, ST, OBC or another reserved category.'),
            'income' => __('Required when applying under RTE, or in the EWS category.'),
            'cwsn' => __('Required when the child is marked CWSN.'),
            default => __('Optional.'),
        };
    }

    public static function isPhoto(string $code): bool
    {
        return in_array($code, self::PHOTOS, true);
    }

    /**
     * The school's setting for every document type it has one for, asked or
     * not, in order - or DEFAULTS when it has never saved any.
     *
     * @return array<string, array{asked: bool, when: string, images_only: bool, note: ?string, sort: int}>
     */
    public function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $rows = AdmissionDocumentRule::query()->orderBy('sort_order')->orderBy('id')->get();
        $out = [];

        if ($rows->isEmpty()) {
            $position = 0;

            foreach (self::DEFAULTS as $code => [$when, $imagesOnly, $note]) {
                $out[$code] = ['asked' => true, 'when' => $when, 'images_only' => $imagesOnly, 'note' => $note, 'sort' => ++$position * 10];
            }

            return $this->settings = $out;
        }

        foreach ($rows as $row) {
            $code = $this->lookups->code((int) $row->document_type_id);

            if ($code === null) {
                continue;
            }

            $out[$code] = [
                'asked' => (bool) $row->is_asked,
                'when' => in_array($row->requirement, self::REQUIREMENTS, true) ? $row->requirement : 'optional',
                // Locked on for the photographs, whatever a row says.
                'images_only' => self::isPhoto($code) || (bool) $row->images_only,
                'note' => $row->note,
                'sort' => (int) $row->sort_order,
            ];
        }

        return $this->settings = $out;
    }

    /** After a save, so the next read is the saved list. */
    public function forget(): void
    {
        $this->settings = null;
    }

    /**
     * Every document the application asks for, in the order it is asked for.
     * `rule` is the requirement and the school's note, as one sentence.
     *
     * @return array<string, array{when: string, images_only: bool, rule: string, note: ?string}>
     */
    public function catalogue(): array
    {
        $out = [];

        foreach ($this->settings() as $code => $spec) {
            if (! $spec['asked']) {
                continue;
            }

            $out[$code] = [
                'when' => $spec['when'],
                'images_only' => $spec['images_only'],
                'rule' => self::rule($spec['when'], $spec['note']),
                'note' => $spec['note'],
            ];
        }

        return $out;
    }

    /**
     * The documents for these answers, each saying whether it is required.
     * A type the school has switched off on Settings -> Lists is left out.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>|null  $asSent  the requirements the application was sent under
     * @return array<string, array{code: string, label: string, required: bool, images_only: bool, rule: string, note: ?string, when: string, need: string}>
     */
    public function forApplication(array $data, ?array $asSent = null): array
    {
        $labels = $this->lookups->options('student_document_type');
        $catalogue = $this->catalogue();

        // Asked when it was sent, not any more: still listed, so what was
        // uploaded for it stays in sight - never required.
        foreach (array_diff_key($asSent ?? [], $catalogue) as $code => $when) {
            $catalogue[$code] = ['when' => 'optional', 'images_only' => self::isPhoto($code), 'rule' => self::rule('optional', null), 'note' => null];
        }

        $out = [];

        foreach ($catalogue as $code => $spec) {
            if (! isset($labels[$code])) {
                continue;
            }

            $required = $this->isRequired($spec['when'], $data)
                && ($asSent === null || $this->isRequired((string) ($asSent[$code] ?? 'optional'), $data));

            $out[$code] = [
                'code' => $code,
                'label' => $labels[$code],
                'required' => $required,
                'images_only' => $spec['images_only'],
                'rule' => $spec['rule'],
                'note' => $spec['note'],
                'when' => $spec['when'],
                'need' => match ($spec['when']) {
                    'always' => 'required',
                    'optional' => 'optional',
                    default => 'conditional',
                },
            ];
        }

        return $out;
    }

    /**
     * The required documents not yet attached.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $attached  document type codes already uploaded
     * @param  array<string, string>|null  $asSent  the requirements the application was sent under
     * @return array<string, string> code => label
     */
    public function missing(array $data, array $attached, ?array $asSent = null): array
    {
        return collect($this->forApplication($data, $asSent))
            ->filter(fn (array $doc) => $doc['required'] && ! in_array($doc['code'], $attached, true))
            ->mapWithKeys(fn (array $doc) => [$doc['code'] => $doc['label']])
            ->all();
    }

    public function isImagesOnly(string $code): bool
    {
        return self::isPhoto($code) || (bool) ($this->settings()[$code]['images_only'] ?? false);
    }

    /**
     * @param  array<string, string>|null  $asSent  also accept what the application was sent under
     * @return list<string> the codes the application accepts
     */
    public function codes(?array $asSent = null): array
    {
        $codes = array_merge(array_keys($this->catalogue()), array_keys($asSent ?? []));

        return array_values(array_intersect(array_unique($codes), array_keys($this->lookups->options('student_document_type'))));
    }

    /**
     * The requirements as they stand, to keep on an application when it is
     * sent (AdmissionApplication::document_rules).
     *
     * @return array<string, string> code => requirement
     */
    public function snapshot(): array
    {
        return array_map(fn (array $spec) => $spec['when'], $this->catalogue());
    }

    private static function rule(string $when, ?string $note): string
    {
        // The note is the school's own words: data, not a string to translate.
        return trim(self::requirementPhrase($when).' '.(string) $note);
    }

    /** @param array<string, mixed> $data */
    private function isRequired(string $when, array $data): bool
    {
        $absent = ($data['is_single_parent'] ?? false) ? ($data['absent_parent'] ?? null) : null;
        $category = (string) ($data['category_code'] ?? '');

        return match ($when) {
            'always' => true,
            'father' => $absent !== 'FATHER',
            'mother' => $absent !== 'MOTHER',
            'category' => $category !== '' && ! in_array($category, self::UNRESERVED_CATEGORIES, true),
            'income' => (bool) ($data['is_rte'] ?? false) || $category === 'EWS',
            'cwsn' => (bool) ($data['is_cwsn'] ?? false),
            default => false,
        };
    }
}
