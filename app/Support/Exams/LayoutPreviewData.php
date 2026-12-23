<?php

namespace App\Support\Exams;

use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\ExamComponent;
use App\Models\ReportLayout;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\ExamSheetService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/**
 * A made-up student's report, in the shape ExamSheetService::sheet() gives,
 * so a layout - a sample, or the school's own before any marks are in - can
 * be previewed filled (owner, 2026-09-30: "add a preview option with sample
 * static data, if new layout add then also"). Nothing is read from or
 * written to the marks; the figures are fixed so a preview never changes.
 *
 * Which subjects and parts depends on the layout's classes: pre-primary gets
 * graded subjects only - and, when the layout has a marks table or "Your own
 * table", marked subjects in a Written and an Oral part (one of them in
 * Written alone), as the Nursery-HKG cards print; I-VIII a four-part term
 * (PT, notebook, enrichment, term exam) and co-scholastic grades; IX-XII a
 * written paper and a practical/internal part, so the theory/practical
 * tables fill too. Every exam carries its percentage and grade, and the
 * student an overall grade (nine-point, on the percentage).
 */
class LayoutPreviewData
{
    public const PRE_PRIMARY = 'pre-primary';

    public const PRIMARY = 'primary';

    public const SENIOR = 'senior';

    /**
     * @param  list<string>  $classCodes  the layout's classes (codes), for choosing the kind of card
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} [sheet, students]
     */
    public static function for(ReportLayout $layout, array $classCodes = []): array
    {
        $band = self::band($classCodes ?: $layout->classes->pluck('code')->all());
        $class = new SchoolClass(['code' => self::sampleClass($band)[0], 'name' => self::sampleClass($band)[1]]);
        $class->id = 0;

        $session = app(SchoolContext::class)->session() ?? new AcademicSession([
            'name' => now()->format('Y').'-'.now()->addYear()->format('y'),
            'starts_on' => now()->startOfYear()->addMonths(3),
            'ends_on' => now()->startOfYear()->addMonths(15)->subDay(),
        ]);

        // ---- exams, three slots -------------------------------------------
        $names = match ($band) {
            self::SENIOR => [__('Annual Examination'), __('Half Yearly Examination'), __('Pre-Board')],
            default => [__('Term I'), __('Term II'), __('Periodic Test')],
        };

        $exams = collect($names)->map(function (string $name, int $i) {
            $exam = new Exam(['name' => $name]);
            $exam->id = 900001 + $i;

            return $exam;
        });

        // A pre-primary card with marks on it (Nursery-HKG: Written and Oral).
        $preMarks = $band === self::PRE_PRIMARY
            && collect((array) $layout->fields)->contains(fn ($f) => in_array($f['key'] ?? null, ['exam.marks', LayoutFields::CUSTOM], true));

        $partSets = match ($band) {
            self::PRE_PRIMARY => $preMarks ? [
                ['title' => __('Written'), 'max' => 50, 'source' => ExamComponent::WRITTEN],
                ['title' => __('Oral'), 'max' => 20, 'source' => ExamComponent::INTERNAL],
            ] : [],
            self::SENIOR => [
                ['title' => __('Theory'), 'max' => 80, 'source' => ExamComponent::WRITTEN],
                ['title' => __('Practical / IA'), 'max' => 20, 'source' => ExamComponent::PRACTICAL],
            ],
            default => [
                ['title' => __('Periodic Test'), 'max' => 10, 'source' => ExamComponent::INTERNAL],
                ['title' => __('Notebook'), 'max' => 5, 'source' => ExamComponent::INTERNAL],
                ['title' => __('Subject Enrichment'), 'max' => 5, 'source' => ExamComponent::INTERNAL],
                ['title' => __('Term Exam'), 'max' => 80, 'source' => ExamComponent::WRITTEN],
            ],
        };

        $parts = [];

        foreach ($exams as $e => $exam) {
            $parts[$exam->id] = [];
            $main = collect($partSets)->max('max');

            foreach ($partSets as $p => $set) {
                $parts[$exam->id][] = [
                    'id' => 910000 + $e * 10 + $p,
                    'title' => $set['title'],
                    'max' => $set['max'],
                    'source' => $set['source'],
                    'carried' => false,
                    'written' => $set['source'] === ExamComponent::WRITTEN,
                    'main' => $set['max'] === $main,
                ];
            }
        }

        // ---- subjects -------------------------------------------------------
        [$marked, $graded] = self::subjectNames($band);

        if ($preMarks) {
            $marked = [__('English'), __('Hindi'), __('Mathematics'), __('General Knowledge')];
        }

        // The last marked pre-primary subject is in its first part alone.
        $onePart = $preMarks ? $marked[count($marked) - 1] : null;
        $kinds = collect((array) $layout->fields)->where('key', 'exam.category')->pluck('options.kind')->filter()->unique()->values()->all();
        $catalogue = app(LookupCatalogue::class);
        $coKind = $catalogue->firstMappedTo('subject_kind', 'GRADE') ?? 'CO_SCHOLASTIC';

        $subjects = [];
        $id = 920000;
        $add = function (string $name, bool $isGraded, string $kind) use (&$subjects, &$id, $catalogue) {
            $subject = new Subject(['name' => $name, 'result_as' => $isGraded ? 'GRADE' : 'MARKS']);
            $subject->id = ++$id;
            $subject->setAttribute('category', $kind);

            $subjects[] = [
                'id' => $id, 'subject' => $subject, 'name' => $name, 'code' => null,
                'kind' => $kind, 'kind_label' => $catalogue->labelFor('subject_kind', $kind),
                'graded' => $isGraded, 'shows_grade' => false, 'optional' => false, 'decides_pass' => ! $isGraded,
            ];
        };

        foreach ($marked as $name) {
            $add($name, false, 'SCHOLASTIC');
        }

        foreach ($graded as $name) {
            $add($name, true, $coKind);
        }

        // A few subjects for each category a layout has its own table for.
        foreach ($kinds as $kind) {
            foreach ([__('Thinking skills'), __('Social skills'), __('Emotional skills')] as $n => $name) {
                $label = $catalogue->labelFor('subject_kind', $kind) ?? $kind;
                $add($n === 0 ? $label.' · '.$name : $name, true, $kind);
            }
        }

        // ---- the student --------------------------------------------------
        $letters = ['A', 'A', 'B', 'A', 'A', 'B', 'A', 'A', 'A', 'B', 'A', 'A', 'B', 'A', 'A'];
        $examRows = [];
        $grand = 0.0;
        $max = 0;

        foreach ($exams as $e => $exam) {
            $own = [];
            $total = 0.0;
            $outOf = 0;

            foreach ($subjects as $i => $s) {
                if ($s['graded']) {
                    $letter = $letters[($i + $e) % count($letters)];
                    $own[$s['id']] = [
                        'graded' => true, 'letter' => $letter, 'grade' => $letter, 'parts' => [], 'raw' => [],
                        'max' => 0, 'max_parts' => [], 'total' => null, 'total_zero' => 0.0, 'blank' => null,
                        'theory' => null, 'theory_max' => 0, 'practical' => null, 'practical_max' => 0,
                        'percent' => null, 'below_theory' => false,
                    ];

                    continue;
                }

                $cells = [];
                $raw = [];
                $theory = 0.0;
                $practical = 0.0;

                foreach ($parts[$exam->id] as $p => $part) {
                    if ($s['name'] === $onePart && $p > 0) {
                        continue;
                    }

                    // A steady, believable mark: 70-95 % of the part, varied by subject and exam.
                    $share = 0.70 + ((($i * 7 + $p * 3 + $e * 5) % 26) / 100);
                    $mark = (float) round($part['max'] * $share);
                    $cells[$part['id']] = ExamSheetService::number($mark);
                    $raw[$part['id']] = $mark;
                    if ($part['written']) {
                        $theory += $mark;
                    } else {
                        $practical += $mark;
                    }
                }

                $ownParts = collect($parts[$exam->id])->filter(fn ($part) => array_key_exists($part['id'], $raw));
                $subjectMax = (int) $ownParts->sum('max');
                $sum = $theory + $practical;
                $percent = $subjectMax > 0 ? round($sum / $subjectMax * 100, 2) : null;

                $own[$s['id']] = [
                    'graded' => false, 'letter' => null, 'grade' => $percent === null ? null : self::nineGrade($percent),
                    'parts' => $cells, 'raw' => $raw,
                    'max' => $subjectMax, 'max_parts' => $ownParts->pluck('max', 'id')->all(),
                    'total' => $sum, 'total_zero' => $sum, 'blank' => null,
                    'theory' => $theory, 'theory_max' => (int) $ownParts->where('written', true)->sum('max'),
                    'practical' => $practical, 'practical_max' => (int) $ownParts->where('written', false)->sum('max'),
                    'percent' => $percent, 'below_theory' => false,
                ];

                $total += $sum;
                $outOf += $subjectMax;
            }

            $examPercent = $outOf > 0 ? round($total / $outOf * 100, 2) : null;
            $examRows[$exam->id] = [
                'subjects' => $own, 'total' => $total, 'max' => $outOf,
                'percent' => $examPercent, 'grade' => $examPercent === null ? null : self::nineGrade($examPercent),
            ];
            $grand += $total;
            $max += $outOf;
        }

        $percent = $max > 0 ? round($grand / $max * 100, 2) : null;
        $section = new Section(['name' => 'A']);

        $student = [
            'enrollment' => null, 'student' => null,
            'roll' => '7', 'admission_no' => '2026/0142',
            'name' => __('Sample Student'), 'display_name' => __('Sample Student'),
            'dob' => Carbon::parse(self::birthYear($band).'-08-14'),
            'father' => 'Rajesh Kumar Sharma', 'mother' => 'Sunita Sharma',
            'aadhaar' => 'XXXX XXXX 4821', 'pen' => '2100418776', 'apaar_id' => '481207365912',
            'blood_group' => 'B+', 'gender' => null, 'gender_code' => null, 'category' => null, 'category_code' => null,
            'house' => __('Blue House'), 'stream' => $band === self::SENIOR ? __('Science') : null,
            'section' => $section, 'left' => false,
            'photo' => null, 'photo_src' => self::photoPlaceholder(),
            'attendance' => ['attended' => 186.0, 'marked' => 201, 'text' => '186/201'],
            'note' => [
                'promoted_to' => self::sampleClass($band)[2],
                'remark' => __('A cheerful, hard-working student who takes part in every class activity. Keep it up!'),
                'height_cm' => $band === self::PRE_PRIMARY ? 104.0 : 138.5,
                'weight_kg' => $band === self::PRE_PRIMARY ? 17.0 : 33.0,
            ],
            'exams' => $examRows,
            'grand' => $grand, 'max' => $max, 'percent' => $percent,
            'grade' => $percent === null ? null : self::nineGrade($percent),
            'division' => $percent === null ? null : ($percent >= 75 ? 'Dist.' : ($percent >= 60 ? 'I' : 'II')),
            'rank' => 2, 'rank_label' => 'II',
            'failed' => false, 'absent' => false, 'incomplete' => false, 'failed_subjects' => [],
        ];

        $sheet = [
            'class' => $class,
            'section' => $section,
            'session' => $session,
            'exams' => $exams,
            'settings' => ExamSheetService::DEFAULTS,
            'subjects' => $subjects,
            'parts' => $parts,
            'students' => [$student],
            'preview' => true,
        ];

        return [$sheet, [$student]];
    }

    /** @param list<string> $codes */
    public static function band(array $codes): string
    {
        $codes = array_map('strtoupper', $codes);

        if ($codes !== [] && array_diff($codes, ['NUR', 'LKG', 'UKG', 'PREP', 'KG']) === []) {
            return self::PRE_PRIMARY;
        }

        $roman = ['IX' => 9, 'X' => 10, 'XI' => 11, 'XII' => 12];

        if ($codes !== [] && array_diff($codes, array_keys($roman)) === []) {
            return self::SENIOR;
        }

        return self::PRIMARY;
    }

    /** @return array{0: string, 1: string, 2: string} code, name, promoted to */
    private static function sampleClass(string $band): array
    {
        return match ($band) {
            self::PRE_PRIMARY => ['UKG', __('Upper KG'), __('Class I - A')],
            self::SENIOR => ['XI', __('Class XI'), __('Class XII - Science')],
            default => ['VI', __('Class VI'), __('Class VII - A')],
        };
    }

    private static function birthYear(string $band): int
    {
        return (int) now()->format('Y') - match ($band) {
            self::PRE_PRIMARY => 5,
            self::SENIOR => 16,
            default => 11,
        };
    }

    /** @return array{0: list<string>, 1: list<string>} marked, graded */
    private static function subjectNames(string $band): array
    {
        return match ($band) {
            self::PRE_PRIMARY => [[], [
                __('English — Oral'), __('English — Written'), __('Hindi — Oral'), __('Hindi — Written'),
                __('Number work'), __('General awareness'), __('Rhymes and stories'), __('Drawing and colouring'),
                __('Music and movement'), __('Games'), __('Conduct'),
            ]],
            self::SENIOR => [[
                __('English Core'), __('Physics'), __('Chemistry'), __('Mathematics'), __('Computer Science'),
            ], [
                __('Work Experience'), __('Physical & Health Education'), __('General Studies'),
            ]],
            default => [[
                __('English'), __('Hindi'), __('Mathematics'), __('Science'), __('Social Science'), __('Sanskrit'), __('Computer'),
            ], [
                __('Art Education'), __('Physical & Health Education'), __('Value Education'), __('General Knowledge'),
            ]],
        };
    }

    /** The CBSE nine-point grade on a percentage - only for the made-up marks. */
    public static function nineGrade(float $percent): string
    {
        foreach ([91 => 'A1', 81 => 'A2', 71 => 'B1', 61 => 'B2', 51 => 'C1', 41 => 'C2', 33 => 'D'] as $min => $grade) {
            if ($percent >= $min) {
                return $grade;
            }
        }

        return 'E';
    }

    /** A grey head-and-shoulders outline, where the student's photo goes. */
    public static function photoPlaceholder(): string
    {
        static $src = null;

        if ($src !== null) {
            return $src;
        }

        $w = 300;
        $h = 360;
        $img = imagecreatetruecolor($w, $h);
        $bg = imagecolorallocate($img, 232, 229, 222);
        $fg = imagecolorallocate($img, 190, 185, 176);
        imagefilledrectangle($img, 0, 0, $w, $h, $bg);
        imagefilledellipse($img, (int) ($w / 2), 135, 130, 150, $fg);
        imagefilledellipse($img, (int) ($w / 2), 360, 260, 220, $fg);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return $src = 'data:image/png;base64,'.base64_encode($png);
    }
}
