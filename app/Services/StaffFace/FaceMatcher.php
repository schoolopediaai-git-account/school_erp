<?php

namespace App\Services\StaffFace;

use App\Models\StaffFaceTemplate;
use App\Models\StaffLocationSetting;

/**
 * Which Face ID a face print belongs to (staff-face-desk-contract.md 5).
 *
 * Face Desk sends OpenCV SFace prints (128 numbers). SFace prints are
 * compared by the cosine: the dot product of the two prints scaled to
 * length 1, about 0.0-0.3 for two different people and 0.5 and up for the
 * same person.
 *
 * Matching is per **Face ID** (staff_face_profiles): every live profile of a
 * staff record that is still there, with its three prints. Each profile's
 * best print counts once, so the "next closest" is always a different Face
 * ID. A face is accepted (accepts()) only when the best profile:
 *  - reaches the school's face_desk_threshold,
 *  - beats the next profile by face_desk_margin, so two look-alikes are
 *    refused rather than guessed, and
 *  - has a second print that reaches face_desk_support (2 of 3 photos):
 *    somebody else may come near one photo by chance, hardly near two.
 *
 * Prints of another model (the old phone kiosk's human-faceres-1) are never
 * compared: their numbers mean something else, and they must be registered
 * again on Face Desk.
 */
class FaceMatcher
{
    /** Face Desk's face model (OpenCV SFace, face_recognition_sface_2021dec). */
    public const MODEL_VERSION = 'opencv-sface-1';

    /** Numbers in one SFace print. */
    public const DIMS = 128;

    /** The old phone kiosk's model; its prints are never matched any more. */
    public const OLD_MODEL_VERSION = 'human-faceres-1';

    /** Staff statuses that keep their Face ID (ON_LEAVE keeps it, but its scans are refused). */
    public const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    /** The only status that is marked. */
    public const ACTIVE = 'ACTIVE';

    /** Every print of the same person at registration is at least this alike. */
    public const SAME_PERSON = 0.30;

    /** @var array<int, array{staff_id: int, prints: list<list<float>>}>|null profile id => staff and prints, per request */
    private ?array $profiles = null;

    /**
     * The closest Face ID and the next closest different one.
     *
     * @param  array<int|string, mixed>  $embedding
     * @param  int|null  $exceptStaffId  leave this staff member out (registering their face again)
     * @return array{profile_id: int, staff_id: int, score: float, second_score: ?float, support: ?float}|null null when no face is registered
     *                                                                                                         support: the closest profile's second-best print (null with only one print)
     */
    public function best(array $embedding, ?int $exceptStaffId = null): ?array
    {
        $probe = self::normalise($embedding);
        if (count($probe) !== self::DIMS) {
            return null;
        }

        $scores = [];
        $each = [];
        foreach ($this->profiles() as $profileId => $profile) {
            if ($profile['staff_id'] === $exceptStaffId) {
                continue;
            }
            foreach ($profile['prints'] as $print) {
                $score = self::dot($probe, $print);
                $each[$profileId][] = $score;
                if (! isset($scores[$profileId]) || $score > $scores[$profileId]) {
                    $scores[$profileId] = $score;
                }
            }
        }

        if ($scores === []) {
            return null;
        }

        arsort($scores);
        $ids = array_keys($scores);
        $own = $each[$ids[0]];
        rsort($own);

        return [
            'profile_id' => (int) $ids[0],
            'staff_id' => $this->profiles()[$ids[0]]['staff_id'],
            'score' => round($scores[$ids[0]], 4),
            'second_score' => isset($ids[1]) ? round($scores[$ids[1]], 4) : null,
            'support' => isset($own[1]) ? round($own[1], 4) : null,
        ];
    }

    /**
     * Whether a best() answer is sure enough: threshold, support and margin.
     *
     * @param  array{score: float, second_score: ?float, support?: ?float}|null  $best
     */
    public function accepts(?array $best, StaffLocationSetting $settings): bool
    {
        return $best !== null && $this->passesThreshold($best, $settings) && $this->passesSupport($best, $settings) && $this->passesMargin($best, $settings);
    }

    /** @param  array{score: float}  $best */
    public function passesThreshold(array $best, StaffLocationSetting $settings): bool
    {
        return $best['score'] >= self::threshold($settings);
    }

    /** @param  array{score: float, second_score: ?float}  $best */
    public function passesMargin(array $best, StaffLocationSetting $settings): bool
    {
        // A tiny tolerance so 0.58 - 0.50 still counts as a 0.08 gap.
        return $best['second_score'] === null
            || (float) $settings->face_desk_margin <= $best['score'] - $best['second_score'] + 1e-9;
    }

    /** @param  array{support?: ?float}  $best */
    public function passesSupport(array $best, StaffLocationSetting $settings): bool
    {
        $support = $best['support'] ?? null;

        return $support === null || $support >= (float) $settings->face_desk_support;
    }

    /** The school's Face Desk match threshold. */
    public static function threshold(StaffLocationSetting $settings): float
    {
        return (float) $settings->face_desk_threshold;
    }

    /** Whether some registered faces were made by the old kiosk model (they must be registered again). */
    public function hasOutdatedTemplates(): bool
    {
        return StaffFaceTemplate::query()->where('model_version', '!=', self::MODEL_VERSION)->exists();
    }

    /** Forget the prints read in this request (after registering or removing a face). */
    public function forget(): void
    {
        $this->profiles = null;
    }

    /**
     * How alike two SFace prints are: the cosine, -1..1 (1 is the same print).
     *
     * @param  array<int|string, mixed>  $a
     * @param  array<int|string, mixed>  $b
     */
    public static function similarity(array $a, array $b): float
    {
        $a = self::normalise($a);
        $b = self::normalise($b);

        return ($a === [] || count($a) !== count($b)) ? 0.0 : self::dot($a, $b);
    }

    /**
     * The vector scaled to length 1; [] for an empty, all-zero or broken one.
     *
     * @param  array<int|string, mixed>  $vector
     * @return list<float>
     */
    public static function normalise(array $vector): array
    {
        $values = array_map('floatval', array_values($vector));
        $sum = 0.0;
        foreach ($values as $v) {
            if (! is_finite($v)) {
                return [];
            }
            $sum += $v * $v;
        }

        if ($sum <= 0.0 || ! is_finite($sum)) {
            return [];
        }

        $length = sqrt($sum);

        return array_map(fn (float $v) => $v / $length, $values);
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $v) {
            $sum += $v * $b[$i];
        }

        return $sum;
    }

    /** @return array<int, array{staff_id: int, prints: list<list<float>>}> */
    private function profiles(): array
    {
        if ($this->profiles !== null) {
            return $this->profiles;
        }

        $this->profiles = [];

        // Live Face IDs of staff records still there (the template's school
        // scope); the status is checked after the match, so an ON_LEAVE face
        // is told "not active" instead of being taken for someone else.
        $templates = StaffFaceTemplate::query()
            ->where('model_version', self::MODEL_VERSION)
            ->where('dims', self::DIMS)
            ->whereNotNull('face_profile_id')
            ->whereHas('profile', fn ($q) => $q->whereNull('retired_at'))
            ->whereHas('staff')
            ->orderBy('id')
            ->get(['id', 'staff_id', 'face_profile_id', 'embedding']);

        foreach ($templates as $template) {
            $print = self::normalise($template->vector());
            if (count($print) === self::DIMS) {
                $id = (int) $template->face_profile_id;
                $this->profiles[$id]['staff_id'] = (int) $template->staff_id;
                $this->profiles[$id]['prints'][] = $print;
            }
        }

        return $this->profiles;
    }
}
