<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Exams\BoardRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use App\Support\Printing\TcFormats;
use App\Support\Text\Words;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Transfer certificates (M14-02, M14-03): the one writer of
 * `transfer_certificates`, and the only place a TC's rules live. The screen,
 * the print route and the API all come through here (ADR-002).
 *
 * The life of one TC:
 *
 *   prepare  a DRAFT, filled from the record (TransferCertificatePrefill).
 *            One live TC a student - a second "prepare" opens the draft
 *            that is already there.
 *   save     the office corrects the draft; every item stays editable.
 *   issue    the dues check, then - in one transaction - the next number
 *            from the TC register, the printed items frozen into `data`, the
 *            school's letterhead frozen beside them, the pupil marked as
 *            transferred and their enrolment ended, and the PDF made once
 *            and kept. From here the TC never changes (the model refuses).
 *   print    the kept PDF, byte for byte. Every print after the first is
 *            counted and logged as a reprint.
 *   cancel   with a reason: the TC keeps its number (never given again),
 *            and the pupil goes back to the status and class they had.
 *
 * The layout is the board profile's (BoardRules `tc_format`) - a board-wise
 * template file, never a board's name in this code (ADR-019).
 */
class TransferCertificateService
{
    /** Issuing with fees outstanding, with a reason - an action of its own. */
    public const DUES_OVERRIDE = 'students.tc.dues';

    public const DISK = 'local';

    /** Longest a one-line item may be; a long one gets twice this. */
    private const MAX_TEXT = 300;

    /**
     * True while issue() or cancel() changes the pupil's status itself, so
     * the Student hook (followStatus) leaves the enrolment to them.
     */
    private static bool $busy = false;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
        private readonly TransferCertificatePrefill $prefill,
        private readonly FeeCalculationService $fees,
        private readonly DocumentNumberService $numbers,
        private readonly BoardProfileService $boards,
        private readonly ActivityLogger $activity,
    ) {}

    // ============================================================ drafts

    /**
     * A draft TC for this student, filled from what the system knows. If one
     * is already being prepared it is that one; an issued TC must be
     * cancelled before another is prepared.
     */
    public function prepare(Student $student, ?User $by = null): TransferCertificate
    {
        $live = $this->liveFor($student);

        if ($live?->isDraft()) {
            return $live;
        }

        if ($live?->isIssued()) {
            throw new DomainRefusal(__(':name already has TC :number, issued on :date. Cancel it before making a new one.', [
                'name' => $student->fullName(),
                'number' => $live->number,
                'date' => $live->issue_date?->format('d/m/Y'),
            ]));
        }

        $values = $this->prefill->for($student);
        $enrollment = $this->prefill->lastEnrollment($student);

        try {
            $tc = TransferCertificate::create([
                'school_id' => $student->school_id,
                'academic_session_id' => $enrollment?->academic_session_id ?? $this->context->sessionId(),
                'student_id' => $student->id,
                'school_class_id' => $enrollment?->school_class_id,
                'section_id' => $enrollment?->section_id,
                'enrollment_id' => $enrollment?->id,
                'format' => $this->formatFor($enrollment),
                'status' => TransferCertificate::DRAFT,
                'data' => ['values' => $values],
                'application_date' => $values['application_date'],
                'issue_date' => $values['issue_date'],
                'prepared_by' => $by?->id,
            ]);
        } catch (QueryException $e) {
            // Two people pressed Prepare together: the unique key on the live
            // student let one draft in. The other gets that same draft.
            $again = $this->liveFor($student);

            if ($again === null) {
                throw $e;
            }

            return $again;
        }

        $this->activity->log('tc.prepared', 'Prepared a transfer certificate for '.$student->activityLabel(), $tc, subjectLabel: $student->activityLabel());

        return $tc;
    }

    /**
     * Keep the office's corrections on a draft.
     *
     * @param  array<string, mixed>  $values
     */
    public function saveDraft(TransferCertificate $tc, array $values): TransferCertificate
    {
        $this->assertDraft($tc);
        $clean = $this->normalise($tc->format, $values, forIssue: false);

        $tc->update([
            'data' => ['values' => $clean],
            'application_date' => $clean['application_date'] ?: null,
            'issue_date' => $clean['issue_date'] ?: null,
        ]);

        return $tc;
    }

    /**
     * Fill a draft again from the record - after a result is published or a
     * fee is paid. What the office typed themselves (conduct, reason, the
     * dates) is kept.
     */
    public function refill(TransferCertificate $tc): TransferCertificate
    {
        $this->assertDraft($tc);

        // Read afresh: the record is what changed since the draft was made.
        $fresh = $this->prefill->for(Student::withTrashed()->findOrFail($tc->student_id));
        $typed = array_intersect_key($tc->data['values'] ?? [], array_flip(TransferCertificatePrefill::TYPED));

        $tc->update(['data' => ['values' => array_merge($fresh, $typed)]]);

        return $tc;
    }

    /** Throw a draft away. An issued TC is cancelled instead, and keeps its number. */
    public function discard(TransferCertificate $tc): void
    {
        $this->assertDraft($tc);

        $label = $tc->student?->activityLabel() ?? '';
        $tc->delete();

        $this->activity->log('tc.discarded', 'Discarded a draft transfer certificate for '.$label, null, subjectLabel: $label);
    }

    // ============================================================ issue

    /**
     * What stands between this draft and being issued: the fees due by the
     * day of issue. Zero means nothing.
     */
    public function duesFor(Student $student, Carbon|string|null $on = null): float
    {
        return $this->fees->dueBy($student, $on ?? today())['total'];
    }

    /**
     * Issue the TC: number it, freeze it, and mark the pupil as gone.
     *
     * Fees due by the day of issue refuse it. Somebody with
     * `students.tc.dues` may issue anyway with a reason - which is kept on the
     * TC and in the activity log, with the amount.
     *
     * @param  array<string, mixed>  $values
     */
    public function issue(TransferCertificate $tc, array $values, User $by, ?string $overrideReason = null): TransferCertificate
    {
        $this->assertDraft($tc);
        $clean = $this->normalise($tc->format, $values, forIssue: true);

        return DB::transaction(function () use ($tc, $clean, $by, $overrideReason) {
            // Locked, so two people issuing the same draft at once issue it once.
            $tc = TransferCertificate::query()->lockForUpdate()->findOrFail($tc->id);
            $this->assertDraft($tc);

            $student = Student::withTrashed()->lockForUpdate()->findOrFail($tc->student_id);
            // Due by today, not by the date typed on the certificate: a
            // back-dated TC must not slip past an instalment that has fallen
            // due since.
            $dues = $this->duesFor($student, today());
            $reason = trim((string) $overrideReason);

            if ($dues > 0.004) {
                if (! $by->can(self::DUES_OVERRIDE)) {
                    throw new DomainRefusal(__(':name has :amount in fees to pay (due by :date). Collect it before issuing the TC.', [
                        'name' => $student->fullName(),
                        'amount' => Money::rupees($dues),
                        'date' => today()->format('d/m/Y'),
                    ]), kind: 'tc_dues');
                }

                if (mb_strlen($reason) < 5) {
                    throw DomainRefusal::forField('overrideReason', __(':amount in fees is not paid. Write why you are issuing the TC anyway.', ['amount' => Money::rupees($dues)]));
                }
            }

            $transferred = $this->catalogue->firstMappedTo('student_status', 'TRANSFERRED');

            if ($transferred === null) {
                throw new DomainRefusal(__('There is no student status for “Transferred”. First add one in Master lists → Student statuses.'));
            }

            $school = School::query()->findOrFail($tc->school_id);
            $serial = $this->numbers->next(DocumentNumberService::TC, null, $tc->school_id);
            $number = self::formatNumber($serial);
            // The enrolment as it is now, not as it was when the draft was
            // prepared: a promotion run in between moved the pupil on, and it
            // is the new one that has to end.
            $latest = $this->prefill->lastEnrollment($student);
            $enrollment = $latest ? Enrollment::query()->lockForUpdate()->find($latest->id) : null;

            $tc->update([
                'status' => TransferCertificate::ISSUED,
                'serial' => $serial,
                'number' => $number,
                'data' => [
                    'values' => $clean,
                    'print' => $this->printable($tc->format, $clean, $school, $student, $number),
                ],
                // The header as it is today, images and all - a new logo next
                // year must not change this certificate.
                'letterhead' => Letterhead::for($school),
                'application_date' => $clean['application_date'],
                'issue_date' => $clean['issue_date'],
                'dues_at_issue' => $dues,
                'dues_override_reason' => $dues > 0.004 ? $reason : null,
                'previous_status_id' => $student->status_id,
                'previous_enrollment_status' => $enrollment?->status,
                'enrollment_id' => $enrollment?->id,
                'school_class_id' => $enrollment?->school_class_id ?? $tc->school_class_id,
                'section_id' => $enrollment ? $enrollment->section_id : $tc->section_id,
                'issued_at' => now(),
                'issued_by' => $by->id,
            ]);

            self::quietly(fn () => $student->update(['status_code' => $transferred]));

            // Off the rolls: registers, marks lists and fee runs read ACTIVE
            // enrolments only.
            if ($enrollment && $enrollment->status === 'ACTIVE') {
                $enrollment->update(['status' => 'LEFT']);
            }

            // Made once and kept: every print is this file.
            $this->keepPdf($tc);

            $this->activity->log(
                'tc.issued',
                $dues > 0.004
                    ? sprintf('Issued TC %s to %s with %s outstanding (%s)', $number, $student->activityLabel(), Money::rupees($dues), $reason)
                    : sprintf('Issued TC %s to %s', $number, $student->activityLabel()),
                $tc,
                subjectLabel: $student->activityLabel(),
            );

            return $tc;
        });
    }

    /**
     * Cancel an issued TC. It keeps its number - the register shows it,
     * cancelled - and the pupil returns to the status and enrolment they had,
     * unless somebody has changed those since.
     */
    public function cancel(TransferCertificate $tc, string $reason, User $by): TransferCertificate
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw DomainRefusal::forField('cancelReason', __('Write why the TC is being cancelled.'));
        }

        return DB::transaction(function () use ($tc, $reason, $by) {
            $tc = TransferCertificate::query()->lockForUpdate()->findOrFail($tc->id);

            if (! $tc->isIssued()) {
                throw new DomainRefusal($tc->isCancelled()
                    ? __('TC :number is already cancelled.', ['number' => $tc->number])
                    : __('Only an issued TC can be cancelled. A draft is deleted instead.'));
            }

            $tc->update([
                'status' => TransferCertificate::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancel_reason' => mb_substr($reason, 0, 300),
            ]);

            $student = Student::withTrashed()->lockForUpdate()->find($tc->student_id);

            if ($student && $student->status === 'TRANSFERRED') {
                $back = $tc->previous_status_id
                    ? $this->catalogue->code((int) $tc->previous_status_id)
                    : null;
                self::quietly(fn () => $student->update(['status_code' => $back ?? $this->catalogue->firstMappedTo('student_status', 'ACTIVE')]));
            }

            $enrollment = $tc->enrollment_id ? Enrollment::query()->find($tc->enrollment_id) : null;

            if ($enrollment && $enrollment->status === 'LEFT') {
                $enrollment->update(['status' => $tc->previous_enrollment_status ?: 'ACTIVE']);
            }

            $this->activity->log(
                'tc.cancelled',
                sprintf('Cancelled TC %s of %s (%s)', $tc->number, $student?->activityLabel() ?? '', $reason),
                $tc,
                subjectLabel: $student?->activityLabel(),
            );

            return $tc;
        });
    }

    /**
     * The status became TRANSFERRED, or stopped being it, by another road
     * than issue/cancel (Edit student, an import, a script): the enrolment
     * follows, as it does for LWTC (owner, 2026-11-24). Without this a
     * child marked Transferred stayed ACTIVE on the roll.
     *
     * Into TRANSFERRED: this session's enrolment, if ACTIVE, becomes LEFT.
     * Out of it: a LEFT enrolment goes back to ACTIVE - unless an issued TC
     * ended it; that one comes back only when the TC is cancelled.
     */
    public function followStatus(Student $student, ?string $statusBefore): void
    {
        if (self::$busy || ! $student->exists || $student->trashed()) {
            return;
        }

        $now = $student->status;

        if (($now === 'TRANSFERRED') === ($statusBefore === 'TRANSFERRED')) {
            return;
        }

        DB::transaction(function () use ($student, $now) {
            $sessionId = $this->context->sessionId();
            $query = Enrollment::query()->where('student_id', $student->id)->lockForUpdate();
            $enrollment = ($sessionId !== null ? (clone $query)->where('academic_session_id', $sessionId)->first() : null)
                ?? $query->orderByDesc('academic_session_id')->orderByDesc('id')->first();

            if ($enrollment === null) {
                return;
            }

            if ($now === 'TRANSFERRED') {
                if ($enrollment->status === 'ACTIVE') {
                    $enrollment->update(['status' => 'LEFT']);
                    $this->activity->log('student.transferred', sprintf('Took %s off the roll - status changed to Transferred', $student->fullName()), $enrollment, subjectLabel: $student->fullName());
                }

                return;
            }

            $endedByTc = TransferCertificate::query()
                ->where('student_id', $student->id)
                ->where('status', TransferCertificate::ISSUED)
                ->exists();

            if ($enrollment->status === 'LEFT' && ! $endedByTc) {
                $enrollment->update(['status' => 'ACTIVE']);
                $this->activity->log('student.transferred.undone', sprintf('Put %s back on the roll - status changed from Transferred', $student->fullName()), $enrollment, subjectLabel: $student->fullName());
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private static function quietly(callable $work): mixed
    {
        $was = self::$busy;
        self::$busy = true;

        try {
            return $work();
        } finally {
            self::$busy = $was;
        }
    }

    // ============================================================ printing

    /**
     * The PDF to hand over, and count it. An issued TC is the file made when
     * it was issued; a draft is a preview marked as one, never counted.
     */
    public function printFor(TransferCertificate $tc, ?User $by = null): string
    {
        if ($tc->isCancelled()) {
            throw new DomainRefusal(__('TC :number was cancelled on :date. A cancelled certificate cannot be printed.', [
                'number' => $tc->number,
                'date' => $tc->cancelled_at?->format('d/m/Y'),
            ]));
        }

        if ($tc->isDraft()) {
            return $this->render($tc);
        }

        $bytes = $this->keptPdf($tc);

        if ($bytes === null) {
            // The kept file is gone or altered: make it again from the
            // snapshot, and say so - it should come out the same, and the log
            // is where anybody checks that it did.
            $was = $tc->pdf_sha256;
            $bytes = $this->keepPdf($tc);

            $this->activity->log('tc.pdf_remade', sprintf(
                'Made the PDF of TC %s again from its snapshot (%s)',
                $tc->number,
                $was === null ? 'none was kept' : ($was === $tc->pdf_sha256 ? 'identical to the original' : 'differs from the original'),
            ), $tc);
        }

        $reprint = $tc->first_printed_at !== null;

        $tc->forceFill([
            'first_printed_at' => $tc->first_printed_at ?? now(),
            'last_printed_at' => now(),
            'reprint_count' => $tc->reprint_count + ($reprint ? 1 : 0),
        ])->save();

        $this->activity->log(
            $reprint ? 'tc.reprinted' : 'tc.printed',
            sprintf('%s TC %s of %s', $reprint ? 'Reprinted' : 'Printed', $tc->number, $tc->student?->activityLabel() ?? ''),
            $tc,
            subjectLabel: $tc->student?->activityLabel(),
        );

        return $bytes;
    }

    /**
     * The PDF, made from the TC's own snapshot and nothing else - so the
     * same TC renders to the same bytes today and in ten years. The PDF's
     * dates and file id, which the renderer would otherwise stamp with "now"
     * and a random number, are pinned to the TC.
     */
    public function render(TransferCertificate $tc): string
    {
        $format = TcFormats::get($tc->format);
        $draft = $tc->isDraft();

        $print = $draft
            ? $this->printable($tc->format, $this->normalise($tc->format, $tc->data['values'] ?? [], forIssue: false), $tc->school_id ? School::query()->find($tc->school_id) : null, $tc->student, null)
            : $tc->data['print'];

        $letterhead = $draft ? Letterhead::for(School::query()->find($tc->school_id)) : ($tc->letterhead ?? Letterhead::for(null));

        $pdf = Pdf::loadView($format['view'], [
            'tc' => $print,
            'letterhead' => $letterhead,
            'draft' => $draft,
        ])->setPaper('a4', 'portrait');

        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        // On the school's clock, IST, with its offset (no UTC, owner 2026-11-17).
        $stamp = ($tc->issued_at ?? $tc->created_at ?? Carbon::create(2000))->copy()->setTimezone('Asia/Kolkata')->format('YmdHis');
        $dompdf->addInfo('CreationDate', "D:{$stamp}+05'30'");
        $dompdf->addInfo('ModDate', "D:{$stamp}+05'30'");

        $canvas = $dompdf->getCanvas();

        if (method_exists($canvas, 'get_cpdf')) {
            $canvas->get_cpdf()->fileIdentifier = md5('tc:'.$tc->school_id.':'.$tc->id.':'.$tc->number);
        }

        return $pdf->output();
    }

    /** The register's running number as it prints: 42 -> "0042". */
    public static function formatNumber(int $serial): string
    {
        return str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
    }

    // ============================================================ reading

    /**
     * The TCs this person may see: every one for somebody who sees every
     * class, else those of the class-sections they teach (TeachingScope) -
     * the register, the counts, the API and the print all read through here.
     *
     * Only one session's TCs: by default the session picked in the top bar
     * (owner, 2026-12-06). A teacher's class-sections are read in that same
     * session, so last year's class teacher of VI-A does not see this year's
     * VI-A TCs, nor the other way round.
     *
     * @return Builder<TransferCertificate>
     */
    public function visibleTo(?User $user, ?int $sessionId = null): Builder
    {
        $sessionId ??= app(SchoolContext::class)->sessionId();

        return app(TeachingScope::class)->onEnrollments(
            TransferCertificate::query()->where('transfer_certificates.academic_session_id', $sessionId),
            $user,
            $sessionId,
            'transfer_certificates',
        );
    }

    /** Whether this person may open one TC, judged in the TC's own session. */
    public function allows(?User $user, TransferCertificate $tc): bool
    {
        return $this->visibleTo($user, (int) $tc->academic_session_id)->whereKey($tc->id)->exists();
    }

    /** The draft or issued TC a student has, if any. */
    public function liveFor(Student $student): ?TransferCertificate
    {
        return TransferCertificate::query()->where('student_id', $student->id)->live()->first();
    }

    /**
     * The form's items for a layout, in order, numbered.
     *
     * @return list<array{no: int, key: string, label: string, type: string, suggestions: list<string>}>
     */
    public function itemsOf(string $format): array
    {
        $items = [];
        $no = 1;

        foreach (TcFormats::get($format)['items'] as $key => $item) {
            $items[] = [
                'no' => $no++,
                'key' => $key,
                'label' => $item['label'],
                'type' => $item['type'],
                'suggestions' => $item['suggestions'] ?? [],
            ];
        }

        return $items;
    }

    /**
     * The subjects the pupil's class offers in their own section - what "add
     * a subject" picks from, as names (Biology for XI Science, not XI Arts).
     * Never required: the list arrives filled.
     *
     * @return list<string>
     */
    public function subjectChoices(TransferCertificate $tc): array
    {
        $class = $tc->schoolClass;

        if ($class === null) {
            return [];
        }

        $structure = app(AcademicStructureService::class);
        $sectionId = $tc->section_id !== null ? (int) $tc->section_id : null;
        // The year the pupil left in: that session's subjects by section.
        $sessionId = $tc->academic_session_id !== null ? (int) $tc->academic_session_id : null;

        return $class->subjects()->wherePivot('is_active', true)->where('subjects.is_active', true)->get()
            ->filter(fn (Subject $s) => $sectionId === null || $structure->teaches($class->id, $sectionId, $s->id, $sessionId))
            ->map(fn (Subject $s) => (string) $s->name)
            ->values()->all();
    }

    // ============================================================ internals

    private function assertDraft(TransferCertificate $tc): void
    {
        if (! $tc->isDraft()) {
            throw new DomainRefusal($tc->isIssued()
                ? __('TC :number is issued and cannot be changed. Cancel it and make a new one.', ['number' => $tc->number])
                : __('This TC is cancelled.'));
        }
    }

    /** The layout the board prescribes for the class, on the day it is prepared. */
    private function formatFor(?Enrollment $enrollment): string
    {
        $class = $enrollment?->schoolClass;
        $version = $class ? $this->boards->versionFor($class, today()) : null;

        return TcFormats::resolve(BoardRules::normalise($version?->rules)['tc_format']);
    }

    /**
     * The office's values, checked and cleaned: only the layout's items,
     * trimmed, bounded; dates real and not in the future; the subjects a
     * clean list. Issuing also asks for what no TC can go without.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalise(string $format, array $input, bool $forIssue): array
    {
        $layout = TcFormats::get($format);
        $clean = [];
        $today = today()->toDateString();

        foreach (array_keys($layout['header']) as $key) {
            $clean[$key] = $this->text($input[$key] ?? '', $key, 30);
        }

        foreach ($layout['items'] as $key => $item) {
            $raw = $input[$key] ?? null;

            $clean[$key] = match ($item['type']) {
                'subjects' => $this->subjectList($raw),
                'date', 'dob' => $this->date($raw, $key, $today),
                'long' => $this->text($raw, $key, self::MAX_TEXT * 2),
                default => $this->text($raw, $key, self::MAX_TEXT),
            };
        }

        if ($forIssue) {
            foreach (['pupil_name' => __('the student’s name'), 'dob' => __('the date of birth'), 'last_class' => __('the class last studied'), 'application_date' => __('the date of application'), 'issue_date' => __('the date of issue'), 'reason' => __('the reason for leaving')] as $key => $what) {
                if (array_key_exists($key, $clean) && ($clean[$key] === '' || $clean[$key] === [])) {
                    throw DomainRefusal::forField('values.'.$key, __('Fill in :what before issuing.', ['what' => $what]));
                }
            }
        }

        if (($clean['application_date'] ?? '') !== '' && ($clean['issue_date'] ?? '') !== '' && $clean['application_date'] > $clean['issue_date']) {
            throw DomainRefusal::forField('values.issue_date', __('The date of issue cannot be before the date of application.'));
        }

        return $clean;
    }

    private function text(mixed $raw, string $key, int $max): string
    {
        $text = is_scalar($raw) ? trim(preg_replace('/\s+/u', ' ', (string) $raw) ?? '') : '';

        if (mb_strlen($text) > $max) {
            throw DomainRefusal::forField('values.'.$key, __('Keep this under :n characters.', ['n' => $max]));
        }

        return $text;
    }

    /** A day, Y-m-d, not in the future (a TC records what has happened). */
    private function date(mixed $raw, string $key, string $today): string
    {
        $raw = is_string($raw) ? trim($raw) : '';

        if ($raw === '') {
            return '';
        }

        $day = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $raw), null, false);

        if (! $day || $day->toDateString() !== $raw) {
            throw DomainRefusal::forField('values.'.$key, __('Give a real date.'));
        }

        if ($raw > $today) {
            throw DomainRefusal::forField('values.'.$key, __('This date cannot be in the future.'));
        }

        return $raw;
    }

    /** @return list<string> */
    private function subjectList(mixed $raw): array
    {
        $list = collect(is_array($raw) ? $raw : [])
            ->filter(fn ($s) => is_scalar($s))
            ->map(fn ($s) => trim((string) $s))
            ->filter(fn (string $s) => $s !== '')
            ->unique(fn (string $s) => mb_strtolower($s))
            ->values();

        if ($list->count() > 40 || $list->contains(fn (string $s) => mb_strlen($s) > 80)) {
            throw DomainRefusal::forField('values.subjects', __('That is not a list of subjects.'));
        }

        return $list->all();
    }

    /**
     * Everything the certificate prints, frozen: the heading, the numbers,
     * each item with its number, label and value. The template reads this
     * and nothing else.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function printable(string $format, array $values, ?School $school, ?Student $student, ?string $number): array
    {
        $layout = TcFormats::get($format);
        $items = [];
        $no = 1;
        $day = fn (string $v) => $v === '' ? '' : Carbon::parse($v)->format('d/m/Y');

        foreach ($layout['items'] as $key => $item) {
            $value = $values[$key] ?? '';

            $items[] = match ($item['type']) {
                'subjects' => ['no' => $no++, 'label' => $item['label'], 'value' => '', 'list' => array_values((array) $value)],
                'dob' => ['no' => $no++, 'label' => $item['label'], 'value' => $day((string) $value),
                    'words' => $value !== '' ? __('in words').': '.Words::date(Carbon::parse((string) $value)) : ''],
                'date' => ['no' => $no++, 'label' => $item['label'], 'value' => $day((string) $value)],
                default => ['no' => $no++, 'label' => $item['label'], 'value' => (string) $value],
            };
        }

        return [
            'format' => TcFormats::resolve($format),
            'title' => $layout['title'],
            'number' => (string) $number,
            'school' => [
                'name' => (string) $school?->name,
                'affiliation_no' => (string) $school?->affiliation_no,
                'code' => (string) $school?->code,
            ],
            'header' => [
                ['label' => __('Affiliation No.'), 'value' => (string) $school?->affiliation_no],
                ['label' => __('School Code'), 'value' => (string) $school?->code],
                ['label' => __('TC Sl. No.'), 'value' => (string) $number],
                ['label' => __('Admission No.'), 'value' => (string) $student?->admission_no],
                ...array_map(fn (string $key, string $label) => ['label' => $label, 'value' => (string) ($values[$key] ?? '')], array_keys($layout['header']), $layout['header']),
            ],
            'items' => $items,
            'signatures' => $layout['signatures'],
            'note' => $layout['note'],
        ];
    }

    private function pdfPath(TransferCertificate $tc): string
    {
        return 'transfer-certificates/'.$tc->school_id.'/'.$tc->id.'-'.$tc->number.'.pdf';
    }

    /** Make the issued TC's PDF and keep it, with its fingerprint. */
    private function keepPdf(TransferCertificate $tc): string
    {
        $bytes = $this->render($tc);
        $path = $this->pdfPath($tc);

        Storage::disk(self::DISK)->put($path, $bytes);
        $tc->forceFill(['pdf_path' => $path, 'pdf_sha256' => hash('sha256', $bytes)])->save();

        return $bytes;
    }

    /** The kept PDF, if it is still there and still what was made. */
    private function keptPdf(TransferCertificate $tc): ?string
    {
        if (! $tc->pdf_path || ! Storage::disk(self::DISK)->exists($tc->pdf_path)) {
            return null;
        }

        $bytes = (string) Storage::disk(self::DISK)->get($tc->pdf_path);

        return hash('sha256', $bytes) === $tc->pdf_sha256 ? $bytes : null;
    }
}
