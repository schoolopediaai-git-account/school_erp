<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\AdmitCardOption;
use App\Models\AdmitCardRelease;
use App\Models\AdmitCardSchedule;
use App\Models\AdmitCardSetting;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamPaperRoom;
use App\Models\ExamSubject;
use App\Models\Guardian;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentSubject;
use App\Models\User;
use App\Notifications\AdmitCardReady;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Exams\ExamSubjectOrder;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintablePdf;
use App\Support\Printing\PrintImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Admit cards: one card a student for an exam, printed class and section
 * wise, listing the papers the class sits - each with its day, its times
 * and the room.
 *
 * Saved class and section wise (owner, 2026-12-21): each section - and in
 * XI / XII each stream of it - keeps its own day, times and room for a
 * paper (exam_paper_rooms, own_slot on). Saving XI-A never moves XI-B's
 * dates. A section not saved yet prints the class's date (exam_subjects).
 * The day and times are checked by ExamService::slot(); two papers clash
 * only inside the same class, section and stream - never because another
 * section or stream sits a subject then.
 *
 * Exam subjects stopped asking for dates (owner, 2026-09-23); this is the
 * one screen that brings them back, and it only dates papers already set -
 * which subjects are sat is still decided on Exam subjects.
 *
 * Parents see a card on the mobile app only once the office shows that
 * exam's cards to their child's class (owner, 2026-11-12): release() and
 * hide(), a row in admit_card_releases per exam and class. The app's card
 * and its PDF are this service's cards() and pdf() - the very card the
 * office prints.
 */
class AdmitCardService
{
    /** The longest room name a card has space for. */
    public const ROOM_MAX = 60;

    /** Showing an exam's cards to a class's parents, and hiding them again. */
    public const RELEASE = 'exams.admit-cards.release';

    /** How long the app's PDF address stays good, in minutes. */
    public const PDF_MINUTES = 30;

    /** What a saved schedule is of: every subject, or those examined in theory, or in practical. */
    public const TYPES = ['all', 'theory', 'practical'];

    /**
     * How the PDF lays the cards out (owner, 2026-12-04, as in the old ERP):
     * two students a page, one card a page, or two copies of one student's
     * card a page (one for the student, one for the office).
     */
    public const LAYOUTS = ['two', 'one', 'copies'];

    /** Printed when the school has not written its own (AdmitCardSetting). */
    public const DEFAULT_INSTRUCTIONS = [
        'Bring this admit card to every exam. You cannot sit the exam without it.',
        'Reach the exam room at least 15 minutes before the exam starts.',
        'Mobile phones, smart watches and other electronic devices are not allowed.',
        'Cheating in any way will cancel your exam.',
    ];

    public const MAX_INSTRUCTIONS = 10;

    public const INSTRUCTION_MAX = 200;

    public const TITLE_MAX = 100;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly ExamService $exams,
    ) {}

    // ============================================================== reads

    /**
     * This session's exams the class sits and has at least one paper in, in
     * the Exams page's order.
     *
     * @return Collection<int, Exam>
     */
    public function exams(SchoolClass $class): Collection
    {
        return $this->exams->exams()
            // A test typed in another exam's part ("All" -> PT) is not listed on its own.
            ->filter(fn (Exam $exam) => $exam->classes->contains('id', $class->id)
                && ! $this->exams->isTypedElsewhere($exam, $class->id)
                && $this->exams->papers($exam)->where('school_class_id', $class->id)->exists())
            ->values();
    }

    /**
     * The class's papers in its marksheet order, each with this section's
     * (or this stream's) day, times and room. A null section is a class that
     * runs none. A section or stream not saved yet has the class's date.
     *
     * @return Collection<int, array{paper_id: int, subject_id: int, optional: bool, theory: bool, practical: bool, subject: string, code: ?string, tag: ?string, exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}>
     */
    public function schedule(Exam $exam, SchoolClass $class, ?int $sectionId, ?int $streamId = null): Collection
    {
        $optional = $this->optionalIds($class);
        $structure = app(AcademicStructureService::class);

        // A section sits only the subjects taught in it - the list Exam
        // subjects shows for the section (owner, 2026-12-07).
        return $this->papersOf($exam, $class, $sectionId, $streamId)
            ->when($sectionId !== null, fn (Collection $papers) => $papers->filter(
                fn (ExamSubject $paper) => $structure->teaches($class->id, $sectionId, (int) $paper->subject_id, (int) $exam->academic_session_id),
            ))
            ->map(fn (ExamSubject $paper) => [
                ...$this->slotOf($paper, $streamId),
                'paper_id' => $paper->id,
                'subject_id' => (int) $paper->subject_id,
                'optional' => in_array((int) $paper->subject_id, $optional, true),
                'theory' => (bool) $paper->subject?->hasTheory(),
                'practical' => (bool) $paper->subject?->hasPractical(),
                'subject' => (string) $paper->subject?->name,
                'code' => $paper->subject?->code,
                'tag' => $paper->subject?->tag(),
            ])->values();
    }

    /**
     * One paper's day, times and room for the section its rooms were read
     * for: the stream's own row, else the section's, else the class's date
     * and no room. Only a row saved since 2026-12-21 (own_slot) has its own
     * date; an older one gives just its room.
     *
     * @return array{exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}
     */
    private function slotOf(ExamSubject $paper, ?int $streamId): array
    {
        $stream = $streamId !== null
            ? $paper->rooms->first(fn (ExamPaperRoom $r) => (int) $r->stream_id === $streamId && $r->own_slot)
            : null;
        $section = $paper->rooms->first(fn (ExamPaperRoom $r) => $r->stream_id === null);
        $own = $stream ?? ($section?->own_slot ? $section : null);

        return [
            'exam_on' => $this->day($own ? $own->exam_on : $paper->exam_on),
            'starts_at' => $own ? $this->hm($own->starts_at) : $paper->startsAt(),
            'ends_at' => $own ? $this->hm($own->ends_at) : $paper->endsAt(),
            'room' => $stream ? $stream->room : $section?->room,
        ];
    }

    /**
     * The students who get a card: enrolled and active this session in the
     * class (and section), only the sections a teacher teaches, in roll order
     * - no roll number last - then by first name. $streamId narrows it to
     * one stream (XI / XII: Science, Commerce, Arts...).
     *
     * @return Collection<int, Student>
     */
    public function roster(SchoolClass $class, ?int $sectionId, User $for, ?int $streamId = null): Collection
    {
        return Enrollment::query()
            ->tap(fn ($q) => app(TeachingScope::class)->onEnrollments($q, $for))
            ->with(['student.photo', 'student.father', 'student.mother', 'schoolClass', 'section'])
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $class->id)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->when($streamId, fn ($q) => $q->where('stream_id', $streamId))
            ->where('status', 'ACTIVE')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [
                $e->roll_no === null ? 1 : 0,
                (int) $e->roll_no,
                (string) $e->student->first_name,
            ])
            // The enrolment just read is the student's current one: hand it
            // over rather than ask for it again, student by student.
            ->map(fn (Enrollment $e) => $e->student->setRelation('currentEnrollment', $e))
            ->values();
    }

    /**
     * The rows of a schedule a stream's students sit (XI / XII): the class's
     * core subjects and the optional ones they chose - the list Exam subjects
     * shows for the stream (StudentSubjectService::subjectIdsOfStream). No
     * stream: every row.
     *
     * @param  Collection<int, array<string, mixed>>  $schedule
     * @return Collection<int, array<string, mixed>>
     */
    public function ofStream(Collection $schedule, SchoolClass $class, ?int $sectionId, ?int $streamId): Collection
    {
        if ($streamId === null) {
            return $schedule;
        }

        $ids = app(StudentSubjectService::class)->subjectIdsOfStream($class, $sectionId, $streamId);

        return $schedule->filter(fn (array $row) => in_array((int) $row['subject_id'], $ids, true))->values();
    }

    /**
     * The rows of a schedule a filter asks for: examined in theory or in
     * practical (a subject with both is in both), and of the optional ones
     * only $optionalId's when it is given.
     *
     * @param  Collection<int, array<string, mixed>>  $schedule
     * @return Collection<int, array<string, mixed>>
     */
    public function filtered(Collection $schedule, string $type = 'all', ?int $optionalId = null): Collection
    {
        return $schedule
            ->filter(fn (array $row) => match ($type) {
                'theory' => $row['theory'],
                'practical' => $row['practical'],
                default => true,
            })
            ->filter(fn (array $row) => $optionalId === null || ! $row['optional'] || $row['subject_id'] === $optionalId)
            ->values();
    }

    /**
     * The saved schedule for exactly this filter, if any: exam, class,
     * section, stream, subject type and optional subject (owner, 2026-12-07).
     */
    public function savedSchedule(Exam $exam, SchoolClass $class, ?int $sectionId, string $type = 'all', ?int $optionalId = null, ?int $streamId = null): ?AdmitCardSchedule
    {
        return AdmitCardSchedule::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('section_id', $sectionId)
            ->where('stream_id', $streamId)
            ->where('subject_type', $type)
            ->where('optional_subject_id', $optionalId)
            ->first();
    }

    /**
     * The schedule a stream's cards print: the stream's own, or else the one
     * saved for the whole class or section (before streams were kept apart).
     */
    public function scheduleFor(Exam $exam, SchoolClass $class, ?int $sectionId, string $type = 'all', ?int $optionalId = null, ?int $streamId = null): ?AdmitCardSchedule
    {
        return ($streamId !== null ? $this->savedSchedule($exam, $class, $sectionId, $type, $optionalId, $streamId) : null)
            ?? $this->savedSchedule($exam, $class, $sectionId, $type, $optionalId);
    }

    /**
     * This session's saved schedules of the sections this person may open,
     * by exam, then class and section.
     *
     * @return Collection<int, AdmitCardSchedule>
     */
    public function savedSchedules(User $for): Collection
    {
        $scope = app(TeachingScope::class);

        return AdmitCardSchedule::query()
            ->with(['exam', 'schoolClass', 'section', 'optionalSubject'])
            ->where('academic_session_id', $this->context->sessionId())
            ->get()
            ->filter(fn (AdmitCardSchedule $s) => $s->exam !== null && $s->schoolClass !== null
                && $scope->allowsSection($for, (int) $s->school_class_id, $s->section_id ? (int) $s->section_id : null))
            ->sortBy(fn (AdmitCardSchedule $s) => [$s->exam->name, $s->schoolClass->sequence, $s->section?->name ?? '', $s->stream_id ?? 0, $s->subject_type, $s->optionalSubject?->name ?? ''])
            ->values();
    }

    public function deleteSchedule(int $id, User $by): void
    {
        $schedule = $this->savedSchedules($by)->firstWhere('id', $id)
            ?? throw new DomainRefusal(__('That exam schedule is not there any more.'));

        RolloverService::assertOpen($schedule->academic_session_id);
        $schedule->delete();
    }

    /**
     * The roster for a filter: with an optional subject, only its students.
     *
     * @return Collection<int, Student>
     */
    public function students(SchoolClass $class, ?int $sectionId, User $for, ?int $optionalId = null, ?int $streamId = null): Collection
    {
        $students = $this->roster($class, $sectionId, $for, $streamId);

        if ($optionalId === null) {
            return $students;
        }

        $taken = $this->taken($students);

        return $students->filter(fn (Student $s) => in_array($optionalId, $taken[$s->id] ?? [], true))->values();
    }

    /**
     * What each card prints - every student on the roster, or just one. A
     * student without a photograph still gets a card, with an empty photo box:
     * an admit card is never held back for a missing picture.
     *
     * A card lists the subjects ticked in the saved schedule of the filter
     * (all of them when nothing is saved), less the subjects the student does
     * not take.
     *
     * $students: one student's id, or the ids of the students ticked on the
     * page - only those of them on the roster print. Null: every student.
     *
     * @param  int|list<int>|null  $students
     * @return list<array<string, mixed>>
     */
    public function cards(Exam $exam, SchoolClass $class, ?int $sectionId, User $for, int|array|null $students = null, string $type = 'all', ?int $optionalId = null, ?int $streamId = null): array
    {
        $this->assertSits($exam, $class);
        $this->assertSection($class, $sectionId);

        $only = $students === null ? null : array_map('intval', (array) $students);
        $students = $this->students($class, $sectionId, $for, $optionalId, $streamId);

        if ($only !== null) {
            $students = $students->whereIn('id', $only)->values();

            if ($students->isEmpty()) {
                throw new DomainRefusal(count($only) === 1
                    ? __('That student is not on this class’s list for admit cards.')
                    : __('None of those students is on this class’s list for admit cards.'));
            }
        }

        // One schedule a section and stream: each keeps its own dates and
        // rooms (owner, 2026-12-21). With no stream picked, a student still
        // gets their own stream's dates.
        $schedules = [];
        $taken = $this->taken($students);
        $dropped = app(StudentSubjectService::class)->dropped($this->context->sessionId(), $students->pluck('id'));
        $session = AcademicSession::query()->whereKey($exam->academic_session_id)->value('name');
        $title = $this->wording($exam)['title'];
        $lookups = app(LookupCatalogue::class);

        return $students->map(function (Student $student) use ($exam, $class, &$schedules, $session, $taken, $dropped, $type, $optionalId, $streamId, $title, $lookups) {
            $enrollment = $student->currentEnrollment;
            $section = $enrollment?->section_id;
            $datesOf = $streamId ?? ($enrollment?->stream_id ? (int) $enrollment->stream_id : null);
            $schedules[($section ?? 0).'-'.($datesOf ?? 0)] ??= $this->ticked($exam, $class, $section, $type, $optionalId, $streamId, $datesOf);

            return [
                'id' => $student->id,
                // The name the school chose for the card ('' prints none).
                'exam' => $title,
                'session' => $session,
                'name' => $student->fullName(),
                'admission_no' => $student->admission_no,
                'roll_no' => $enrollment?->roll_no,
                'class' => $enrollment?->schoolClass?->name ?? $class->name,
                'section' => $enrollment?->section?->name,
                'father' => $student->father?->name,
                'mother' => $student->mother?->name,
                'dob' => $student->dob?->format('d/m/Y'),
                'gender' => $lookups->label($student->gender_id),
                'photo' => $student->photo ? PrintImage::png($student->photo->disk, $student->photo->path, 360) : null,
                'papers' => $this->printable($this->ofStudent($schedules[($section ?? 0).'-'.($datesOf ?? 0)], $taken[$student->id] ?? [], $dropped, $student->id)),
            ];
        })->all();
    }

    /**
     * The PDF: A4 portrait. 'two' (the default): two students a page with a
     * line to cut along; 'one': one bigger card a page; 'copies': each
     * student's card twice on a page.
     *
     * @param  list<array<string, mixed>>  $cards
     */
    public function pdf(Exam $exam, array $cards, string $layout = 'two'): \Barryvdh\DomPDF\PDF
    {
        $layout = in_array($layout, self::LAYOUTS, true) ? $layout : 'two';

        $pages = match ($layout) {
            'one' => array_map(fn (array $card) => [$card], $cards),
            'copies' => array_map(fn (array $card) => [$card, $card], $cards),
            default => array_chunk($cards, 2),
        };

        $view = [
            'exam' => $exam,
            'layout' => $layout,
            'instructions' => $this->wording($exam)['instructions'],
            'letterhead' => Letterhead::for($this->context->school()),
            'scale' => 1.0,
            // The ERP theme's colours (owner, 2026-12-06).
            'colours' => app(AppearanceService::class)->printColours(auth()->user()),
        ];
        // School-wide choices (owner, 2026-12-06): the admission no. line, the principal's signature.
        $options = $this->options();
        $view['showAdmissionNo'] = $options['show_admission_no'];
        $view['principalSignature'] = PrintImage::png(self::SIGNATURE_DISK, $options['signature'], 400, true); // trimmed: only the ink prints
        // The signature lines switched on, then the principal's (owner, 2026-12-07).
        $view['signLines'] = $this->signLines();
        if ($layout !== 'one' && $cards !== []) {
            $view['scale'] = $this->halfCardScale($cards, $view);
        }

        /** @var PrintablePdf $pdf */
        $pdf = Pdf::loadView('pdf.admit-cards', $view + ['pages' => $pages])->setPaper('a4', 'portrait');

        // Each card fills its share of the sheet, measured on the paper and margins it is drawn on.
        return $pdf->finishWith(fn (string $html, float $widthPt, float $heightPt, ?float $marginMm) => $this->fill($html, $widthPt, $heightPt, $marginMm));
    }

    /** The space a cut line takes between two half cards, in mm (.cut: 2.5 mm each side and the line). */
    public const CUT_MM = 5.3;

    /** Kept free at the foot of the sheet so rounding never pushes a card onto a new page, in mm. */
    public const FILL_SAFETY_MM = 1.5;

    /** The admit card's own page margin (@page in pdf/admit-cards), in mm. */
    private const OWN_MARGIN_MM = 6.0;

    /** A paper row's own top and bottom padding, in mm: 0.3px a half card, 2.5px one card a page. */
    private const ROW_PAD_MM = ['half' => 0.08, 'one' => 0.66];

    /**
     * Every card made as tall as its share of the sheet - half the page, or
     * all of it for "one" (owner, 2026-12-06) - by giving the space left
     * over to its papers' rows. The cards are measured as dompdf draws them
     * on this paper's width; the rows' padding is put in <style id="ac-fill">.
     * A card already as tall as its share is left as it is.
     */
    public function fill(string $html, float $widthPt, float $heightPt, ?float $marginMm): string
    {
        $html = (string) preg_replace('#<style id="ac-fill">.*?</style>#s', '', $html);

        if (preg_match('/<body class="layout-(\w+)"/', $html, $layout) !== 1
            || preg_match_all('/class="card card-(\d+)" data-rows="(\d+)"/', $html, $cards, PREG_SET_ORDER) === 0) {
            return $html;
        }

        $whole = $layout[1] === 'one';
        $room = $heightPt * 25.4 / 72 - 2 * ($marginMm ?? self::OWN_MARGIN_MM) - self::FILL_SAFETY_MM;
        $target = $whole ? $room : ($room - self::CUT_MM) / 2;
        $heights = $this->cardHeights($html, $widthPt);
        $css = '';

        foreach ($cards as [, $no, $rows]) {
            $height = $heights[(int) $no] ?? null;
            if ($height === null || $height >= $target) {
                continue;
            }
            $pad = round(self::ROW_PAD_MM[$whole ? 'one' : 'half'] + ($target - $height) / max(1, (int) $rows) / 2, 2);
            $css .= '.card-'.$no.' .papers tbody td { padding-top: '.$pad.'mm !important; padding-bottom: '.$pad.'mm !important; }';
        }

        return $css === '' ? $html : (string) preg_replace('#</head>#i', '<style id="ac-fill">'.$css.'</style></head>', $html, 1);
    }

    /**
     * Each card's height in mm, border to border, by its number (card-N),
     * laid out on a sheet $widthPt wide and too tall to break a card.
     *
     * @return array<int, float>
     */
    private function cardHeights(string $html, float $widthPt): array
    {
        $pdf = Pdf::loadHTML($html)->setPaper([0, 0, $widthPt, 20000]);
        $dompdf = $pdf->getDomPDF();
        $heights = [];
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$heights) {
            $node = $frame->get_node();
            if ($node instanceof \DOMElement && preg_match('/(^|\s)card-(\d+)(\s|$)/', $node->getAttribute('class'), $m) === 1 && ! isset($heights[(int) $m[2]])) {
                $heights[(int) $m[2]] = (float) $frame->get_margin_height() * 25.4 / 72;
            }
        }]]);
        $dompdf->render();

        return $heights;
    }

    /** The tallest a half-page card may be, border to border, in mm: two and the cut line fill an A4 page. */
    private const HALF_CARD_MM = 133.0;

    /**
     * How much smaller a half-page card's type must be for two to fit one
     * page - as the old ERP's fitCards() does on screen (owner, 2026-12-06).
     * The card with the most papers is laid out alone on a tall sheet and
     * measured; while it is taller than HALF_CARD_MM the type is made
     * smaller and it is measured again. 1 = as designed; never under 0.6.
     *
     * @param  list<array<string, mixed>>  $cards
     * @param  array<string, mixed>  $view
     */
    private function halfCardScale(array $cards, array $view): float
    {
        $longest = collect($cards)->sortByDesc(fn (array $card) => [count($card['papers'] ?? []), mb_strlen(($card['name'] ?? '').($card['father'] ?? '').($card['mother'] ?? ''))])->first();
        $scale = 1.0;

        for ($try = 0; $try < 5; $try++) {
            $height = $this->cardHeight($view + ['pages' => [[$longest]]], $scale);
            if ($height === null || $height <= self::HALF_CARD_MM) {
                break;
            }
            $scale = max(0.6, floor($scale * self::HALF_CARD_MM / $height * 0.99 * 100) / 100);
            if ($scale <= 0.6) {
                break;
            }
        }

        return $scale;
    }

    /**
     * The card's height in mm, border to border, laid out at $scale on an A4-wide
     * sheet tall enough never to break it. Null when it cannot be measured.
     *
     * @param  array<string, mixed>  $view
     */
    private function cardHeight(array $view, float $scale): ?float
    {
        $pdf = Pdf::loadView('pdf.admit-cards', ['scale' => $scale] + $view)->setPaper([0, 0, 595.28, 2000]);
        $dompdf = $pdf->getDomPDF();
        $height = null;
        // dompdf lets go of its frames once drawn, so the card is measured as it is drawn.
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$height) {
            $node = $frame->get_node();
            if ($height === null && $node instanceof \DOMElement && preg_match('/(^|\s)card(\s|$)/', $node->getAttribute('class')) === 1) {
                $height = (float) $frame->get_margin_height() * 25.4 / 72;
            }
        }]]);
        $dompdf->render();

        return $height;
    }

    // ============================================== what the card says

    /**
     * The exam name printed on the card and its numbered instructions. Not
     * saved yet: the exam's own name and DEFAULT_INSTRUCTIONS.
     *
     * @return array{title: string, instructions: list<string>, saved: bool}
     */
    public function wording(Exam $exam): array
    {
        $setting = AdmitCardSetting::query()->where('exam_id', $exam->id)->first();

        return [
            'title' => $setting?->title ?? $exam->name,
            'instructions' => $setting ? array_values($setting->instructions ?? []) : self::DEFAULT_INSTRUCTIONS,
            'saved' => $setting !== null,
        ];
    }

    /**
     * Save what the exam's cards say, for every class that sits it. $title
     * blank prints no name; $instructions is one point a line (a leading
     * "1." or "-" is dropped), at most MAX_INSTRUCTIONS of them.
     */
    public function saveWording(Exam $exam, string $title, string $instructions, User $by): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        if (mb_strlen($title) > self::TITLE_MAX) {
            throw DomainRefusal::forField('cardTitle', __('The exam name on the card is at most :max characters.', ['max' => self::TITLE_MAX]));
        }

        $points = self::instructionLines($instructions);

        if (count($points) > self::MAX_INSTRUCTIONS) {
            throw DomainRefusal::forField('cardInstructions', __('Write at most :max instructions.', ['max' => self::MAX_INSTRUCTIONS]));
        }

        foreach ($points as $point) {
            if (mb_strlen($point) > self::INSTRUCTION_MAX) {
                throw DomainRefusal::forField('cardInstructions', __('One instruction is at most :max characters.', ['max' => self::INSTRUCTION_MAX]));
            }
        }

        AdmitCardSetting::query()->updateOrCreate(
            ['exam_id' => $exam->id],
            [
                'academic_session_id' => $exam->academic_session_id,
                // The exam's own name is kept as "not changed", so renaming
                // the exam later still shows on its cards.
                'title' => $title === $exam->name ? null : $title,
                'instructions' => $points,
                'saved_by' => $by->id,
            ],
        );
    }

    /** Back to the exam's own name and the default instructions. */
    public function resetWording(Exam $exam): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        AdmitCardSetting::query()->where('exam_id', $exam->id)->delete();
    }

    // ================================================ school-wide choices

    /** The principal's signature lives on the private disk, never under public/. */
    public const SIGNATURE_DISK = 'local';

    /**
     * The signature lines a school can switch on or off, left to right, and
     * their columns (owner, 2026-12-07). The principal's line is not here: it
     * always prints, last.
     */
    public const SIGN_LINES = [
        'student' => 'sign_student',
        'class_teacher' => 'sign_class_teacher',
        'accounts' => 'sign_accounts',
    ];

    /**
     * The choices every exam's cards share (owner, 2026-12-06): whether the
     * admission no. is printed (yes until switched off) and the principal's
     * signature PNG, if one is uploaded.
     *
     * And which signature lines print (each on until switched off).
     *
     * @return array{show_admission_no: bool, signature: ?string, signs: array<string, bool>}
     */
    public function options(): array
    {
        $row = AdmitCardOption::query()->first();

        return [
            'show_admission_no' => $row === null ? true : (bool) $row->show_admission_no,
            'signature' => $row?->principal_signature,
            'signs' => array_map(fn (string $column) => $row === null ? true : (bool) ($row->{$column} ?? true), self::SIGN_LINES),
        ];
    }

    /** Print one signature line (SIGN_LINES) on every admit card, or not. */
    public function saveSignLine(string $line, bool $show): void
    {
        if (! isset(self::SIGN_LINES[$line])) {
            throw new \InvalidArgumentException("Not an admit card signature line: {$line}.");
        }

        AdmitCardOption::query()->updateOrCreate([], [self::SIGN_LINES[$line] => $show]);
    }

    /**
     * The lines the cards print, left to right: the ones switched on, then
     * the principal's.
     *
     * @return list<string> keys of SIGN_LINES, and 'principal'
     */
    public function signLines(): array
    {
        return [...array_keys(array_filter($this->options()['signs'])), 'principal'];
    }

    /** Print the admission no. on every admit card, or not. */
    public function saveShowAdmissionNo(bool $show): void
    {
        AdmitCardOption::query()->updateOrCreate([], ['show_admission_no' => $show]);
    }

    /**
     * The principal's signature: a PNG only (owner, 2026-12-06), kept with
     * its see-through background and made no bigger than the card needs.
     * The one it replaces is deleted.
     */
    public function storePrincipalSignature(UploadedFile $file): void
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'png' || $file->getMimeType() !== 'image/png') {
            throw DomainRefusal::forField('signature', __('Upload the signature as a PNG picture.'));
        }

        try {
            $png = app(ImageManager::class)->read($file->getRealPath())->scaleDown(600, 200)->toPng();
        } catch (Throwable) {
            throw DomainRefusal::forField('signature', __('That picture could not be read. Try another PNG.'));
        }

        $path = 'admit-cards/signatures/principal-'.Str::random(20).'.png';
        Storage::disk(self::SIGNATURE_DISK)->put($path, (string) $png);

        $old = $this->options()['signature'];
        AdmitCardOption::query()->updateOrCreate([], ['principal_signature' => $path]);

        if ($old) {
            Storage::disk(self::SIGNATURE_DISK)->delete($old);
        }
    }

    /** Take the principal's signature off the cards, and its file with it. */
    public function removePrincipalSignature(): void
    {
        $old = $this->options()['signature'];

        if ($old) {
            AdmitCardOption::query()->update(['principal_signature' => null]);
            Storage::disk(self::SIGNATURE_DISK)->delete($old);
        }
    }

    /**
     * One point a line: trimmed, blank lines dropped, and a typed "1." or "-"
     * in front taken off - the card numbers them itself.
     *
     * @return list<string>
     */
    public static function instructionLines(string $text): array
    {
        return collect(preg_split('/\r\n|\r|\n/', $text) ?: [])
            ->map(fn (string $line) => trim((string) preg_replace('/^\s*(\d+[.)]|[-*\x{2022}])\s*/u', '', $line)))
            ->filter(fn (string $line) => $line !== '')
            ->values()
            ->all();
    }

    /**
     * The points as the Instructions box shows them: "1. ", "2. "... before
     * each, so the school reads them as the card prints them (owner,
     * 2026-12-06). instructionLines() takes the numbers off again.
     *
     * @param  list<string>  $points
     */
    public static function numberedLines(array $points): string
    {
        return collect($points)->values()->map(fn (string $point, int $i) => ($i + 1).'. '.$point)->implode("\n");
    }

    // ============================================================= writes

    /**
     * Save this section's (or, with a stream, this stream's) day, times and
     * room for each paper (owner, 2026-12-21). `$rows` is {paper id:
     * {exam_on, starts_at, ends_at, room}}, blank for none; a paper left out
     * of `$rows` is left as it is. Another section or stream is never
     * changed, and never makes a clash: two papers at the same time are
     * refused only inside this class, section and stream.
     *
     * All or nothing: a refusal on any row saves none, and names the row -
     * `rows.{paper id}.{field}` - so the screen can mark the box.
     *
     * With $tick, the subjects its cards print are saved with it, for that
     * filter: {type, optional, subjects, stream}. A stream's ticks are its own
     * saved schedule (owner, 2026-12-07): XI Arts and XI Commerce never
     * change each other's.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @param  array{type: string, optional: ?int, subjects: list<int>, stream?: ?int}|null  $tick
     */
    public function saveSchedule(Exam $exam, SchoolClass $class, ?int $sectionId, array $rows, User $by, ?array $tick = null): void
    {
        RolloverService::assertOpen($exam->academic_session_id);

        $this->assertSection($class, $sectionId);

        if (! app(TeachingScope::class)->allowsSection($by, $class->id, $sectionId)) {
            throw new DomainRefusal(__('You can set admit cards only for a section you teach.'));
        }

        $streamId = $tick['stream'] ?? null;
        $papers = $this->papersOf($exam, $class, $sectionId, $streamId)->keyBy('id');

        $given = [];

        foreach ($rows as $paperId => $row) {
            $paperId = (int) $paperId;

            if (! $papers->has($paperId)) {
                throw DomainRefusal::forField("rows.{$paperId}", __('That subject is not in :exam for :class.', ['exam' => $exam->name, 'class' => $class->name]));
            }

            $room = trim((string) ($row['room'] ?? ''));

            if (mb_strlen($room) > self::ROOM_MAX) {
                throw DomainRefusal::forField("rows.{$paperId}.room", __('A room is at most :max characters.', ['max' => self::ROOM_MAX]));
            }

            try {
                [$on, $from, $to] = $this->exams->slot([
                    'exam_on' => $this->blank($row['exam_on'] ?? null),
                    'starts_at' => $this->blank($row['starts_at'] ?? null),
                    'ends_at' => $this->blank($row['ends_at'] ?? null),
                ]);
            } catch (DomainRefusal $e) {
                throw DomainRefusal::forField("rows.{$paperId}.".($e->field ?? 'exam_on'), $e->getMessage());
            }

            $given[$paperId] = [
                'exam_on' => $on?->toDateString(),
                'starts_at' => $from,
                'ends_at' => $to,
                'room' => $room === '' ? null : $room,
            ];
        }

        $this->assertNoClash($exam, $class, $sectionId, $streamId, $given);

        $subjects = [];

        if ($tick !== null) {
            $all = $this->filtered($this->schedule($exam, $class, $sectionId), $tick['type'], $tick['optional']);
            $shown = $this->ofStream($all, $class, $sectionId, $tick['stream'] ?? null)->pluck('subject_id')->map(fn ($id) => (int) $id);
            $wanted = array_map('intval', $tick['subjects']);
            $chosen = $shown->intersect($wanted)->values()->all();

            if ($chosen === []) {
                throw DomainRefusal::forField('ticked', __('Tick at least one subject for the admit card.'));
            }

            $subjects = $chosen;
        }

        DB::transaction(function () use ($exam, $class, $sectionId, $streamId, $papers, $given, $by, $tick, $subjects) {
            if ($tick !== null) {
                $saved = $this->savedSchedule($exam, $class, $sectionId, $tick['type'], $tick['optional'], $tick['stream'] ?? null) ?? new AdmitCardSchedule([
                    'academic_session_id' => $exam->academic_session_id,
                    'exam_id' => $exam->id,
                    'school_class_id' => $class->id,
                    'section_id' => $sectionId,
                    'stream_id' => $tick['stream'] ?? null,
                    'subject_type' => $tick['type'],
                    'optional_subject_id' => $tick['optional'],
                ]);
                $saved->fill(['subject_ids' => $subjects, 'saved_by' => $by->id])->save();
            }

            // This section's (or stream's) own row; the class's paper and
            // every other section are left as they are (owner, 2026-12-21).
            foreach ($given as $paperId => $row) {
                $this->saveSlot($papers[$paperId], $sectionId, $streamId, $row, $by);
            }

            $this->exams->syncDates($exam);
        });
    }

    /**
     * The one rule a section's dates are held to (owner, 2026-12-21): the
     * same class, section and subject never twice at the same date and time
     * - say Mathematics in Half Yearly and in a Unit Test both at 10 AM on
     * the 14th. Every other schedule saves: two different subjects at once,
     * another section, another stream.
     *
     * @param  array<int, array{exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}>  $given
     */
    private function assertNoClash(Exam $exam, SchoolClass $class, ?int $sectionId, ?int $streamId, array $given): void
    {
        if (collect($given)->every(fn (array $row) => $row['exam_on'] === null || $row['starts_at'] === null)) {
            return;
        }

        // Every dated paper this section (stream) sits this session, with the
        // rows being saved in place of what is saved now.
        $slots = collect();

        foreach ($this->exams($class)->where('academic_session_id', $exam->academic_session_id) as $each) {
            $rows = $this->ofStream($this->schedule($each, $class, $sectionId, $streamId), $class, $sectionId, $streamId);

            foreach ($rows as $row) {
                $mine = (int) $each->id === (int) $exam->id && array_key_exists((int) $row['paper_id'], $given);
                $slot = $mine ? $given[(int) $row['paper_id']] : $row;

                if ($slot['exam_on'] !== null && $slot['starts_at'] !== null) {
                    $slots->push(['paper_id' => (int) $row['paper_id'], 'subject_id' => (int) $row['subject_id'], 'subject' => $row['subject'], 'exam' => $each->name, 'mine' => $mine] + $slot);
                }
            }
        }

        $clock = fn (string $t) => CarbonImmutable::createFromFormat('H:i', $t)->format('h:i A');

        // A row being saved is checked against what is saved and against the
        // rows above it, so the lower of two clashing rows is the one named.
        $checked = [];

        foreach ($slots->where('mine', true) as $paper) {
            $clash = $slots->first(fn (array $other) => $other['paper_id'] !== $paper['paper_id']
                && (! $other['mine'] || in_array($other['paper_id'], $checked, true))
                && $other['exam_on'] === $paper['exam_on']
                && $other['starts_at'] < $paper['ends_at']
                && $other['ends_at'] > $paper['starts_at']
                && $other['subject_id'] === $paper['subject_id']);

            if ($clash) {
                $section = $sectionId ? Section::query()->whereKey($sectionId)->value('name') : null;

                throw DomainRefusal::forField("rows.{$paper['paper_id']}.starts_at", __(':class already has :subject from :from to :to on :date (:exam).', [
                    'class' => trim($class->name.' '.($section ?? '')),
                    'subject' => $clash['subject'],
                    'from' => $clock($clash['starts_at']),
                    'to' => $clock($clash['ends_at']),
                    'date' => CarbonImmutable::parse($clash['exam_on'])->format('d/m/Y'),
                    'exam' => $clash['exam'],
                ]));
            }

            $checked[] = $paper['paper_id'];
        }
    }

    // ================================================ shown to parents

    /** Whether the parents of this class can see this exam's card. */
    public function isReleased(Exam $exam, SchoolClass $class): bool
    {
        return $this->releaseOf($exam, $class) !== null;
    }

    /**
     * The classes whose parents can see this exam's card.
     *
     * @return list<int>
     */
    public function releasedClassIds(Exam $exam): array
    {
        return AdmitCardRelease::query()
            ->where('exam_id', $exam->id)
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** The row that shows this exam's card to this class's parents, if any. */
    public function releaseOf(Exam $exam, SchoolClass $class): ?AdmitCardRelease
    {
        return AdmitCardRelease::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->first();
    }

    /**
     * Let the parents of the class see the exam's admit card on the app, and
     * tell them. Already shown: nothing changes and nobody is told again.
     * Refused when the class has no subject in the exam - there would be no
     * card to show.
     *
     * @return bool whether it was shown just now (false: it already was)
     */
    public function release(Exam $exam, SchoolClass $class, User $by): bool
    {
        $this->assertMayRelease($by, $class);
        $this->assertSits($exam, $class);
        RolloverService::assertOpen($exam->academic_session_id);

        if (! $this->hasPapers($exam, $class)) {
            throw new DomainRefusal(__(':class has no subjects in :exam yet, so there is no admit card to show. Add them on Exam subjects first.', ['class' => $class->name, 'exam' => $exam->name]));
        }

        // One row an exam and class: two people pressing together make one row
        // (the unique key), and only the one who made it tells the parents.
        $release = AdmitCardRelease::query()->createOrFirst(
            ['exam_id' => $exam->id, 'school_class_id' => $class->id],
            ['academic_session_id' => $exam->academic_session_id, 'released_by' => $by->id, 'released_at' => now()],
        );

        if (! $release->wasRecentlyCreated) {
            return false;
        }

        $this->tellParents($exam, $class);

        return true;
    }

    /**
     * Take the card off the parents' app for this class. The parents already
     * told are not told anything more; the card simply goes from the app.
     *
     * @return bool whether it was hidden just now (false: it was not shown)
     */
    public function hide(Exam $exam, SchoolClass $class, User $by): bool
    {
        $this->assertMayRelease($by, $class);

        return AdmitCardRelease::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->delete() > 0;
    }

    /**
     * Show the exam's card to the parents of every class that sits it and
     * has its subjects. A class without subjects is left out, not refused;
     * only an exam with none anywhere is.
     *
     * @return int how many classes were shown just now
     */
    public function releaseAll(Exam $exam, User $by): int
    {
        $this->assertMayRelease($by, null);

        $classes = $this->releasableClasses($exam);

        if ($classes->isEmpty()) {
            throw new DomainRefusal(__('No class has subjects in :exam yet, so there is no admit card to show. Add them on Exam subjects first.', ['exam' => $exam->name]));
        }

        return $classes->filter(fn (SchoolClass $class) => $this->release($exam, $class, $by))->count();
    }

    /**
     * The classes the exam's cards can be shown to: those that sit it and
     * have at least one of its subjects, in the class order. A person who
     * sees only the classes they teach gets only those.
     *
     * @return Collection<int, SchoolClass>
     */
    public function releasableClasses(Exam $exam, ?User $for = null): Collection
    {
        $withPapers = $this->exams->papers($exam)->distinct()->pluck('exam_subjects.school_class_id')->map(fn ($id) => (int) $id)->all();
        $taught = $for ? app(TeachingScope::class)->classIds($for) : null;

        return $exam->classes()->get()
            ->filter(fn (SchoolClass $class) => in_array((int) $class->id, $withPapers, true)
                && ($taught === null || in_array((int) $class->id, $taught, true)))
            ->sortBy('sequence')
            ->values();
    }

    /**
     * The exams whose card the child's parents can see: shown to the child's
     * class this session and still with subjects, the latest shown first.
     *
     * @return Collection<int, AdmitCardRelease>
     */
    public function releasedFor(Student $student): Collection
    {
        $enrollment = $this->enrollmentOf($student);

        if ($enrollment === null) {
            return collect();
        }

        $class = $enrollment->schoolClass;

        return AdmitCardRelease::query()
            ->with('exam')
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $enrollment->school_class_id)
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (AdmitCardRelease $release) => $release->exam !== null && $class !== null
                && $this->hasPapers($release->exam, $class))
            ->values();
    }

    /**
     * One child's card for the parents' app: the same lines the printed card
     * carries (cards()), plus the dates and times unformatted for the app.
     * Null when this exam's card is not shown to the child's class.
     *
     * @return array{release: AdmitCardRelease, card: array<string, mixed>, enrollment: Enrollment, schedule: Collection<int, array{paper_id: int, subject_id: int, optional: bool, theory: bool, practical: bool, subject: string, code: ?string, exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}>}|null
     */
    public function childCard(Exam $exam, Student $student, User $parent): ?array
    {
        $enrollment = $this->enrollmentOf($student);
        $class = $enrollment?->schoolClass;

        if ($enrollment === null || $class === null || (int) $exam->academic_session_id !== (int) $this->context->sessionId()) {
            return null;
        }

        $release = $this->releaseOf($exam, $class);

        if ($release === null || ! $this->hasPapers($exam, $class)) {
            return null;
        }

        try {
            $card = $this->cards($exam, $class, $enrollment->section_id, $parent, $student->id)[0] ?? null;
        } catch (DomainRefusal) {
            return null;
        }

        if ($card === null) {
            return null;
        }

        // The office may have saved more than one schedule; the parent's one
        // card is all of those that are for this child.
        $schedule = $this->childSchedule($exam, $class, $enrollment->section_id, $student, $enrollment->stream_id ? (int) $enrollment->stream_id : null);
        $card['papers'] = $this->printable($schedule);

        return [
            'release' => $release->setRelation('exam', $exam),
            'card' => $card,
            'enrollment' => $enrollment,
            'schedule' => $schedule,
        ];
    }

    /**
     * A short-lived signed address for one child's card as a PDF, for this
     * parent: the address names the parent, and the PDF is checked against
     * them again when it is opened.
     */
    public function pdfUrl(Exam $exam, Student $student, User $parent): string
    {
        return URL::temporarySignedRoute('admit-card.child-pdf', now()->addMinutes(self::PDF_MINUTES), [
            'exam' => $exam->id,
            'student' => $student->id,
            'user' => $parent->id,
        ]);
    }

    /**
     * Each parent login of each child enrolled in the class this session, told
     * by name - except where that parent was already told of this exam for
     * this child (shown, hidden and shown again rings once). A blocked login
     * is left out; a member of staff linked to the family is told as a parent.
     */
    private function tellParents(Exam $exam, SchoolClass $class): void
    {
        $students = Student::query()
            ->whereNotNull('family_id')
            ->whereHas('enrollments', fn ($q) => $q
                ->where('academic_session_id', $exam->academic_session_id)
                ->where('school_class_id', $class->id)
                ->where('status', 'ACTIVE'))
            ->get();

        if ($students->isEmpty()) {
            return;
        }

        // Each parent login with the family it belongs to.
        $logins = Guardian::query()
            ->whereIn('family_id', $students->pluck('family_id')->unique()->values())
            ->whereNotNull('user_id')
            ->get(['family_id', 'user_id']);

        $users = User::query()
            ->whereKey($logins->pluck('user_id')->unique()->values())
            ->whereNull('blocked_at')
            // A member of staff linked to the family (ViewAs) is told too, as a parent.
            ->get()
            ->keyBy('id');

        if ($users->isEmpty()) {
            return;
        }

        $told = DatabaseNotification::query()
            ->where('type', AdmitCardReady::class)
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $users->keys())
            ->where('data->exam_id', $exam->id)
            ->get(['notifiable_id', 'data'])
            ->map(fn (DatabaseNotification $n) => $n->notifiable_id.'-'.($n->data['student_id'] ?? 0))
            ->flip();

        foreach ($students as $student) {
            $to = $logins->where('family_id', $student->family_id)
                ->map(fn (Guardian $g) => $users->get($g->user_id))
                ->filter(fn (?User $user) => $user !== null && ! $told->has($user->id.'-'.$student->id))
                ->unique('id')
                ->values();

            if ($to->isNotEmpty()) {
                Notification::send($to, new AdmitCardReady($exam, $student));
            }
        }
    }

    private function assertMayRelease(User $by, ?SchoolClass $class): void
    {
        if (! Abilities::allows($by, self::RELEASE)) {
            throw new AuthorizationException(__('You may not show admit cards to parents.'));
        }

        $classIds = app(TeachingScope::class)->classIds($by);

        if ($class !== null && $classIds !== null && ! in_array((int) $class->id, $classIds, true)) {
            throw new AuthorizationException(__('You can show admit cards only for a class you teach.'));
        }
    }

    private function hasPapers(Exam $exam, SchoolClass $class): bool
    {
        return $exam->classes()->where('school_classes.id', $class->id)->exists()
            && $this->exams->papers($exam)->where('school_class_id', $class->id)->exists();
    }

    /** The child's enrolment this session, active, with its class and section. */
    private function enrollmentOf(Student $student): ?Enrollment
    {
        $enrollment = Enrollment::query()
            ->with(['schoolClass', 'section'])
            ->where('academic_session_id', $this->context->sessionId())
            ->where('student_id', $student->id)
            ->where('status', 'ACTIVE')
            ->first();

        return $enrollment?->schoolClass !== null ? $enrollment : null;
    }

    // ========================================================== internals

    /** @return list<int> the class's subjects that students choose */
    private function optionalIds(SchoolClass $class): array
    {
        return DB::table('class_subject')
            ->where('school_class_id', $class->id)
            ->where('is_optional', true)
            ->pluck('subject_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return array<int, list<int>> student id => the optional subjects they take this session
     */
    private function taken(Collection $students): array
    {
        return StudentSubject::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->whereIn('student_id', $students->pluck('id'))
            ->get(['student_id', 'subject_id'])
            ->groupBy('student_id')
            ->map(fn (Collection $rows) => $rows->pluck('subject_id')->map(fn ($id) => (int) $id)->values()->all())
            ->all();
    }

    /** The rows a filter's cards print: those ticked in its saved schedule, or all of them. */
    private function ticked(Exam $exam, SchoolClass $class, ?int $sectionId, string $type, ?int $optionalId, ?int $streamId = null, ?int $datesOf = null): Collection
    {
        $rows = $this->ofStream($this->filtered($this->schedule($exam, $class, $sectionId, $datesOf ?? $streamId), $type, $optionalId), $class, $sectionId, $streamId);
        $saved = $this->scheduleFor($exam, $class, $sectionId, $type, $optionalId, $streamId);

        return $saved ? $rows->whereIn('subject_id', $saved->subject_ids)->values() : $rows;
    }

    /**
     * Less the subjects the student does not take: optional ones they did not
     * choose, and normal ones taken off them.
     *
     * @param  list<int>  $taken
     * @param  array<int, array<int, true>>  $dropped  StudentSubjectService::dropped()
     */
    private function ofStudent(Collection $rows, array $taken, array $dropped, int $studentId): Collection
    {
        return $rows->filter(fn (array $row) => $row['optional']
            ? in_array($row['subject_id'], $taken, true)
            : ! isset($dropped[$row['subject_id']][$studentId]))->values();
    }

    /** What the app's card lists for one child: every saved schedule that is for them, together. */
    private function childSchedule(Exam $exam, SchoolClass $class, ?int $sectionId, Student $student, ?int $streamId = null): Collection
    {
        $taken = $this->taken(collect([$student]))[$student->id] ?? [];
        $saved = AdmitCardSchedule::query()
            ->where('exam_id', $exam->id)
            ->where('school_class_id', $class->id)
            ->where('section_id', $sectionId)
            ->get()
            ->filter(fn (AdmitCardSchedule $s) => $s->optional_subject_id === null || in_array((int) $s->optional_subject_id, $taken, true));
        // The child's stream's own schedules, where it has any; else the class's.
        $own = $saved->filter(fn (AdmitCardSchedule $s) => $streamId !== null && (int) $s->stream_id === $streamId);
        $saved = $own->isNotEmpty() ? $own : $saved->whereNull('stream_id');
        $rows = $this->ofStudent($this->schedule($exam, $class, $sectionId, $streamId), $taken,
            app(StudentSubjectService::class)->dropped($this->context->sessionId(), [$student->id]), $student->id);

        return $saved->isEmpty()
            ? $rows
            : $rows->whereIn('subject_id', $saved->flatMap(fn (AdmitCardSchedule $s) => $s->subject_ids)->unique())->values();
    }

    /**
     * The class's papers that still count (ExamService::papers), each with its
     * subject and this section's room, in marksheet order.
     *
     * @return Collection<int, ExamSubject>
     */
    private function papersOf(Exam $exam, SchoolClass $class, ?int $sectionId, ?int $streamId = null): Collection
    {
        $places = app(ExamSubjectOrder::class)->places($class->id, (int) $exam->academic_session_id, $exam);

        return $this->exams->papers($exam)
            ->where('school_class_id', $class->id)
            ->with([
                'subject',
                'rooms' => fn ($q) => $q
                    ->when($sectionId === null, fn ($q) => $q->whereNull('section_id'), fn ($q) => $q->where('section_id', $sectionId))
                    ->where(fn ($q) => $q->whereNull('stream_id')->when($streamId !== null, fn ($q) => $q->orWhere('stream_id', $streamId))),
            ])
            ->get()
            ->filter(fn (ExamSubject $paper) => $paper->subject !== null)
            ->sortBy(fn (ExamSubject $paper) => ExamSubjectOrder::key($places, $paper, $paper->subject))
            ->values();
    }

    /**
     * @param  array{exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}  $row
     */
    private function saveSlot(ExamSubject $paper, ?int $sectionId, ?int $streamId, array $row, User $by): void
    {
        // A null section or stream cannot be matched by updateOrCreate's
        // "= null", so the row is looked up by hand.
        $slot = ExamPaperRoom::query()
            ->where('exam_subject_id', $paper->id)
            ->when($sectionId === null, fn ($q) => $q->whereNull('section_id'), fn ($q) => $q->where('section_id', $sectionId))
            ->when($streamId === null, fn ($q) => $q->whereNull('stream_id'), fn ($q) => $q->where('stream_id', $streamId))
            ->first() ?? new ExamPaperRoom(['exam_subject_id' => $paper->id, 'section_id' => $sectionId, 'stream_id' => $streamId]);

        $slot->fill([
            'own_slot' => true,
            'exam_on' => $row['exam_on'],
            'starts_at' => $row['starts_at'],
            'ends_at' => $row['ends_at'],
            'room' => $row['room'],
            'updated_by' => $by->id,
        ])->save();
    }

    /**
     * A card's paper lines: the date as 14/09/2026 and its weekday, the times
     * as 10:00 AM – 01:00 PM, and blank for what is not set yet.
     *
     * In date order, earliest first, then by start time (owner, 2026-12-07):
     * the preview, the print and the app's card alike. A paper with no date
     * yet goes last; papers on the same day and time keep the marksheet order.
     *
     * @param  Collection<int, array<string, mixed>>  $schedule
     * @return list<array{subject: string, date: string, day: string, time: string, room: string}>
     */
    private function printable(Collection $schedule): array
    {
        $clock = fn (?string $time) => $time ? CarbonImmutable::createFromFormat('H:i', $time)?->format('h:i A') : null;

        $schedule = $schedule->values()
            ->sortBy(fn (array $row, int $i) => sprintf(
                '%d|%s|%s|%05d',
                $row['exam_on'] ? 0 : 1,
                (string) ($row['exam_on'] ?? ''),
                (string) ($row['starts_at'] ?? '99:99'),
                $i,
            ))
            ->values();

        return $schedule->map(function (array $row) use ($clock) {
            $on = $row['exam_on'] ? CarbonImmutable::parse($row['exam_on']) : null;
            $from = $clock($row['starts_at']);
            $to = $clock($row['ends_at']);

            return [
                'subject' => $row['subject'],
                'date' => $on?->format('d/m/Y') ?? '',
                'day' => $on?->translatedFormat('D') ?? '',
                'time' => $from && $to ? $from.' – '.$to : '',
                'room' => (string) ($row['room'] ?? ''),
            ];
        })->all();
    }

    /** The exam is this session's and the class sits it - the roster is this session's. */
    private function assertSits(Exam $exam, SchoolClass $class): void
    {
        if ((int) $exam->academic_session_id !== (int) $this->context->sessionId()) {
            throw new DomainRefusal(__(':exam is not an exam of this session.', ['exam' => $exam->name]));
        }

        if (! $exam->classes()->where('school_classes.id', $class->id)->exists()) {
            throw new DomainRefusal(__(':class does not sit :exam.', ['class' => $class->name, 'exam' => $exam->name]));
        }
    }

    /** A section has to be one the class runs; none is a class without sections. */
    private function assertSection(SchoolClass $class, ?int $sectionId): void
    {
        if ($sectionId === null) {
            return;
        }

        if (! $class->sections()->wherePivot('is_active', true)->where('sections.id', $sectionId)->exists()) {
            throw DomainRefusal::forField('section', __(':class has no such section.', ['class' => $class->name]));
        }
    }

    /** A date as Y-m-d, whether the model gave a date or a plain string. */
    private function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    /** A time as HH:MM, or null. */
    private function hm(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : substr((string) $value, 0, 5);
    }

    private function blank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
