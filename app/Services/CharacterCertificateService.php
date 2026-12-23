<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\CertificateTemplate;
use App\Models\CharacterCertificate;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\Student;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\CharacterCertificateLayout;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintImage;
use App\Support\Text\Words;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Character certificates (M14-04): the one writer of `character_certificates`,
 * and the only place their rules live. The screen and the print route both
 * come through here (ADR-002).
 *
 * The wording starts from the built-in one (CharacterCertificateLayout), or
 * from a template the school saved before that page was taken away
 * (2026-12-12). Each certificate may have its own wording, typed on the issue
 * form or later.
 *
 * The life of one certificate:
 *
 *   issue    in one transaction: the next number from the certificate
 *            register, the wording filled in for this student and frozen
 *            into `data`, the photograph, signatures and letterhead frozen
 *            beside it. One standing certificate a student a session - the
 *            database's unique key says so too.
 *   edit     the wording, conduct, date of leaving, last line and date of
 *            issue changed: the number, photo, signatures and letterhead stay.
 *   print    the PDF made from that snapshot and nothing else, with its dates
 *            and file id pinned. Every print after the first is counted.
 *   cancel   with a reason: it keeps its number (never given again), and the
 *            student may be issued another.
 */
class CharacterCertificateService
{
    /** Scanned signatures (saved before the template page went) live here, privately. */
    public const DISK = 'local';

    private const SIGNATURE_WIDTH = 600;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
        private readonly DocumentNumberService $numbers,
        private readonly ActivityLogger $activity,
    ) {}

    // ============================================================ template

    /**
     * The school's template, normalised - or the built-in one until the
     * school saves its own.
     *
     * @return array<string, mixed>
     */
    public function template(): array
    {
        $row = CertificateTemplate::query()->where('kind', CertificateTemplate::CHARACTER)->first();

        return CharacterCertificateLayout::normalise($row?->design);
    }

    // ============================================================ values

    /**
     * What every token prints for this student, on these choices.
     *
     * @param  array{conduct?: ?string, leaving_date?: ?string, issue_date?: ?string}  $choices
     * @return array<string, string>
     */
    public function valuesFor(Student $student, array $choices = [], ?Enrollment $enrollment = null): array
    {
        $student->loadMissing(['father', 'mother']);
        $enrollment ??= $this->enrollmentFor($student);
        $school = School::query()->find($student->school_id);
        $day = fn (?string $v) => $v ? Carbon::parse($v)->format('d/m/Y') : '';

        $admitted = $student->admission_date?->format('d/m/Y') ?? '';
        $left = $day($choices['leaving_date'] ?? null);

        return [
            'student_name' => $student->fullName(),
            'father_name' => (string) $student->father?->name,
            'mother_name' => (string) $student->mother?->name,
            'admission_no' => (string) $student->admission_no,
            'dob' => (string) $student->dob?->format('d/m/Y'),
            'dob_words' => $student->dob ? Words::date($student->dob) : '',
            'class' => (string) $enrollment?->schoolClass?->name,
            'section' => (string) $enrollment?->section?->name,
            'session' => (string) $enrollment?->academicSession?->name,
            'roll_no' => (string) $enrollment?->roll_no,
            'date_of_admission' => $admitted,
            'date_of_leaving' => $left,
            'study_period' => $this->studyPeriod($admitted, $left),
            'conduct' => (string) $this->catalogue->labelFor('conduct', $choices['conduct'] ?? null),
            'school_name' => (string) $school?->name,
            'school_place' => (string) $school?->city,
            'today' => $day($choices['issue_date'] ?? today()->toDateString()),
            ...CharacterCertificateLayout::pronouns($student->gender),
        ];
    }

    /**
     * The enrolment a certificate speaks of: the one in the session being
     * worked in, else the latest the student had - a pupil who left last
     * year is certified for the class they last studied in.
     */
    public function enrollmentFor(Student $student): ?Enrollment
    {
        $all = Enrollment::query()
            ->where('student_id', $student->id)
            ->with(['schoolClass' => fn ($q) => $q->withTrashed(), 'section' => fn ($q) => $q->withTrashed(), 'academicSession'])
            ->get();

        return $all->firstWhere('academic_session_id', $this->context->sessionId())
            ?? $all->sortBy(fn (Enrollment $e) => [$e->academicSession?->starts_on?->toDateString() ?? '0000-00-00', $e->id])->last();
    }

    /** The day an issued TC says the student left - the default date of leaving. */
    public function leavingDateFor(Student $student): ?string
    {
        return TransferCertificate::query()
            ->where('student_id', $student->id)
            ->where('status', TransferCertificate::ISSUED)
            ->latest('issued_at')
            ->value('issue_date')?->toDateString();
    }

    /** The conduct values to pick from, code => label. */
    public function conducts(): array
    {
        return $this->catalogue->options('conduct');
    }

    /**
     * The certificate as it prints, from a design and the values - what the
     * snapshot keeps and the print partial reads.
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    public function compose(array $design, array $values, ?string $remarks, ?string $number): array
    {
        $design = CharacterCertificateLayout::normalise($design);
        $closing = $remarks ?? $design['closing'];

        return [
            'title' => $design['title'],
            'number' => (string) $number,
            'admission_no' => $values['admission_no'] ?? '',
            'issue_date' => $values['today'] ?? '',
            'body' => CharacterCertificateLayout::compose($design['body'], $values),
            'closing' => CharacterCertificateLayout::compose($closing, $values),
            'place' => $design['place'] !== '' ? CharacterCertificateLayout::fill($design['place'], $values) : '',
            'signatories' => array_column($design['signatories'], 'label'),
            'show_photo' => $design['show_photo'],
            'show_letterhead' => $design['show_letterhead'],
            'border' => $design['border'],
            'font_size' => $design['font_size'],
            'values' => $values,
        ];
    }

    /**
     * Everything the preview beside a form needs: the certificate composed,
     * the images as the browser can load them, and the letterhead.
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, string>  $values
     * @return array{cert: array<string, mixed>, images: array{photo: ?string, signatures: list<?string>}, letterhead: ?array<string, mixed>}
     */
    public function preview(array $design, array $values, ?string $remarks, ?Student $student, ?string $number = null): array
    {
        $cert = $this->compose($design, $values, $remarks, $number);
        $school = $this->context->school();
        $stamp = $school?->updated_at?->timestamp;

        return [
            'cert' => $cert,
            'images' => [
                // The browser loads the photo by its address; the PDF gets it embedded.
                'photo' => $cert['show_photo'] ? $student?->photo?->url() : null,
                'signatures' => $this->signatureImages($design, 400),
            ],
            // Addresses, not embedded images: a preview redrawn on every
            // keystroke must not carry the whole print header each time.
            'letterhead' => $cert['show_letterhead'] ? [
                'image' => $school?->hasPrintHeader() ? route('files.print-header').'?v='.$stamp : null,
                'logo' => $school?->hasLogo() ? route('files.logo').'?v='.$stamp : null,
                'name' => (string) $school?->name,
                'lines' => Letterhead::lines($school),
            ] : null,
        ];
    }

    // ============================================================ issue

    /**
     * Issue a student's certificate: number it and freeze it.
     *
     * @param  array{conduct?: mixed, remarks?: mixed, leaving_date?: mixed}  $input
     */
    public function issue(Student $student, array $input, User $by): CharacterCertificate
    {
        $choices = $this->choices($input);
        $enrollment = $this->enrollmentFor($student);
        $sessionId = $enrollment?->academic_session_id ?? $this->context->sessionId();

        $existing = $this->liveFor($student, $sessionId);

        if ($existing) {
            throw new DomainRefusal(__(':name already has character certificate :number for this session. Print it again, or cancel it before issuing a new one.', [
                'name' => $student->fullName(),
                'number' => $existing->number,
            ]), kind: 'certificate_exists');
        }

        try {
            return DB::transaction(function () use ($student, $choices, $enrollment, $sessionId, $by) {
                $certificate = $this->create($student, $choices, $enrollment, (int) $sessionId, $this->template(), $by);

                $this->activity->log(
                    'certificate.character_issued',
                    sprintf('Issued character certificate %s to %s', $certificate->number, $student->activityLabel()),
                    $certificate,
                    subjectLabel: $student->activityLabel(),
                );

                return $certificate;
            });
        } catch (QueryException $e) {
            // Two people issued together: the unique key on the standing
            // student let one in. The other is told which.
            $again = $this->liveFor($student, $sessionId);

            if ($again === null) {
                throw $e;
            }

            throw new DomainRefusal(__(':name was issued certificate :number a moment ago.', ['name' => $student->fullName(), 'number' => $again->number]), kind: 'certificate_exists');
        }
    }

    /**
     * What the edit form starts from: the certificate's own choices, and its
     * own wording - the usual wording for one issued before wording was kept.
     *
     * @return array{conduct: string, remarks: string, body: string, leaving_date: string, issue_date: string}
     */
    public function formFor(CharacterCertificate $certificate): array
    {
        $template = $this->template();

        return [
            'conduct' => (string) $this->catalogue->code($certificate->conduct_id),
            'remarks' => $certificate->remarks ?? $template['closing'],
            'body' => $certificate->body ?? $template['body'],
            'leaving_date' => (string) $certificate->leaving_date?->toDateString(),
            'issue_date' => (string) $certificate->issue_date?->toDateString(),
        ];
    }

    /**
     * The certificate as it would print after an edit - its own title, place,
     * signatories, look, photo and letterhead, the new words and choices.
     *
     * @param  array<string, mixed>  $input  conduct, remarks, body, leaving_date, issue_date (unchecked)
     * @return array{cert: array<string, mixed>, images: array<string, mixed>, letterhead: ?array<string, mixed>}
     */
    public function editPreview(CharacterCertificate $certificate, array $input): array
    {
        $day = fn (mixed $v) => is_string($v) && rescue(fn () => Carbon::createFromFormat('!Y-m-d', $v), null, false) ? $v : null;
        $values = $this->valuesFor($certificate->student, [
            'conduct' => is_string($input['conduct'] ?? null) ? $input['conduct'] : null,
            'leaving_date' => $day($input['leaving_date'] ?? null),
            'issue_date' => $day($input['issue_date'] ?? null) ?? $certificate->issue_date?->toDateString(),
        ], $this->enrollmentOf($certificate));

        $body = is_string($input['body'] ?? null) && trim($input['body']) !== '' ? $input['body'] : ($certificate->body ?? $this->template()['body']);
        $remarks = is_string($input['remarks'] ?? null) ? $input['remarks'] : $certificate->remarks;

        return [
            'cert' => $this->compose($this->frozenDesign($certificate, $body), $values, $remarks, $certificate->number),
            'images' => $certificate->images ?? ['photo' => null, 'signatures' => []],
            'letterhead' => $certificate->letterhead,
        ];
    }

    /**
     * Change an issued certificate: its wording, conduct, date of leaving,
     * last line and date of issue. It keeps its number, photo, signatures and
     * letterhead. A cancelled one is not changed.
     *
     * @param  array<string, mixed>  $input
     */
    public function edit(CharacterCertificate $certificate, array $input, User $by): CharacterCertificate
    {
        $choices = $this->choices($input);

        return DB::transaction(function () use ($certificate, $choices, $by) {
            $certificate = CharacterCertificate::query()->lockForUpdate()->findOrFail($certificate->id);

            if ($certificate->isCancelled()) {
                throw new DomainRefusal(__('Certificate :number is cancelled. A cancelled certificate is not changed.', ['number' => $certificate->number]));
            }

            $body = $choices['body'] ?? $certificate->body ?? $this->template()['body'];
            $values = $this->valuesFor($certificate->student, [
                'conduct' => $choices['conduct'],
                'leaving_date' => $choices['leaving_date'],
                'issue_date' => $choices['issue_date'],
            ], $this->enrollmentOf($certificate));

            $certificate->fill([
                'conduct_id' => $this->catalogue->id('conduct', $choices['conduct']),
                'remarks' => $choices['remarks'],
                'body' => $body,
                'leaving_date' => $choices['leaving_date'],
                'issue_date' => $choices['issue_date'],
                'data' => $this->compose($this->frozenDesign($certificate, $body), $values, $choices['remarks'], $certificate->number),
            ]);

            $changed = collect(['conduct_id' => 'conduct', 'body' => 'wording', 'remarks' => 'last line', 'leaving_date' => 'date of leaving', 'issue_date' => 'date of issue'])
                ->filter(fn (string $_, string $column) => $certificate->isDirty($column))
                ->values()
                ->all();

            if (! $certificate->isDirty()) {
                return $certificate;
            }

            CharacterCertificate::whileEditing(fn () => $certificate->forceFill([
                'edited_at' => now(),
                'edited_by' => $by->id,
            ])->save());

            $this->activity->log(
                'certificate.character_edited',
                sprintf('Changed character certificate %s of %s (%s)', $certificate->number, $certificate->student?->activityLabel() ?? '', $changed !== [] ? implode(', ', $changed) : 'student details'),
                $certificate,
                subjectLabel: $certificate->student?->activityLabel(),
            );

            return $certificate;
        });
    }

    /**
     * Cancel an issued certificate. It keeps its number - the register shows
     * it, cancelled - and the student may be issued another.
     */
    public function cancel(CharacterCertificate $certificate, string $reason, User $by): CharacterCertificate
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw DomainRefusal::forField('cancelReason', __('Write why the certificate is being cancelled.'));
        }

        return DB::transaction(function () use ($certificate, $reason, $by) {
            $certificate = CharacterCertificate::query()->lockForUpdate()->findOrFail($certificate->id);

            if ($certificate->isCancelled()) {
                throw new DomainRefusal(__('Certificate :number is already cancelled.', ['number' => $certificate->number]));
            }

            $certificate->update([
                'status' => CharacterCertificate::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $by->id,
                'cancel_reason' => mb_substr($reason, 0, 300),
            ]);

            $this->activity->log(
                'certificate.character_cancelled',
                sprintf('Cancelled character certificate %s of %s (%s)', $certificate->number, $certificate->student?->activityLabel() ?? '', $reason),
                $certificate,
                subjectLabel: $certificate->student?->activityLabel(),
            );

            return $certificate;
        });
    }

    // ============================================================ printing

    /** The PDF of one certificate, counted: the first print, then reprints. */
    public function printFor(CharacterCertificate $certificate, ?User $by = null): string
    {
        $this->assertPrintable($certificate);
        $bytes = $this->render(collect([$certificate]));
        $this->countPrint($certificate);

        return $bytes;
    }

    /**
     * The PDF of these certificates, a page each, made from their snapshots
     * and nothing else - so the same certificates render to the same bytes
     * today and in ten years. The PDF's dates and file id, which the renderer
     * would otherwise stamp with "now" and a random number, are pinned to the
     * first certificate.
     *
     * @param  Collection<int, CharacterCertificate>  $certificates
     */
    public function render(Collection $certificates): string
    {
        $pdf = Pdf::loadView('pdf.character-certificate', [
            'pages' => $certificates->map(fn (CharacterCertificate $c) => [
                'cert' => $c->data,
                'images' => $c->images ?? ['photo' => null, 'signatures' => []],
                'letterhead' => $c->letterhead,
            ])->all(),
        ])->setPaper('a4', 'portrait');

        $pdf->render();

        $first = $certificates->first();
        $dompdf = $pdf->getDomPDF();
        // On the school's clock, IST, with its offset (no UTC, owner 2026-11-17).
        $stamp = ($first->issued_at ?? $first->created_at ?? Carbon::create(2000))->copy()->setTimezone('Asia/Kolkata')->format('YmdHis');
        $dompdf->addInfo('CreationDate', "D:{$stamp}+05'30'");
        $dompdf->addInfo('ModDate', "D:{$stamp}+05'30'");

        $canvas = $dompdf->getCanvas();

        if (method_exists($canvas, 'get_cpdf')) {
            $canvas->get_cpdf()->fileIdentifier = md5('cc:'.$first->school_id.':'.$certificates->pluck('id')->implode(','));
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
     * The certificates this person may see: every one for somebody who sees
     * every class, else those of the class-sections they teach
     * (TeachingScope). A parent's login never sees the register, whatever it
     * is given - a certificate is the school's word about a child, not the
     * family's record.
     *
     * Only one session's certificates: by default the session picked in the
     * top bar (owner, 2026-12-06), and a teacher's class-sections are read in
     * that same session.
     *
     * @return Builder<CharacterCertificate>
     */
    public function visibleTo(?User $user, ?int $sessionId = null): Builder
    {
        $sessionId ??= app(SchoolContext::class)->sessionId();
        $query = CharacterCertificate::query()->where('character_certificates.academic_session_id', $sessionId);

        if ($this->isParent($user)) {
            return $query->whereRaw('1 = 0');
        }

        return app(TeachingScope::class)->onEnrollments($query, $user, $sessionId, 'character_certificates');
    }

    /** Whether this person may open one certificate, judged in its own session. */
    public function allows(?User $user, CharacterCertificate $certificate): bool
    {
        return $this->visibleTo($user, (int) $certificate->academic_session_id)->whereKey($certificate->id)->exists();
    }

    public function isParent(?User $user): bool
    {
        return ! app(TeachingScope::class)->seesEverything($user) && app(ParentScope::class)->isParent($user);
    }

    /** The certificate standing for a student in a session, if any. */
    public function liveFor(Student $student, ?int $sessionId = null): ?CharacterCertificate
    {
        return CharacterCertificate::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->live()
            ->first();
    }

    // ============================================================ internals

    /**
     * The office's choices, checked: a conduct from the list, a wording and a
     * remark of a sensible length, real dates of leaving and of issue, neither
     * in the future. No date of issue given means today.
     *
     * @param  array<string, mixed>  $input
     * @return array{conduct: string, remarks: ?string, body: ?string, leaving_date: ?string, issue_date: string}
     */
    private function choices(array $input): array
    {
        $conduct = is_string($input['conduct'] ?? null) ? $input['conduct'] : '';

        if (! array_key_exists($conduct, $this->conducts())) {
            throw DomainRefusal::forField('conduct', __('Pick the student’s conduct.'));
        }

        $remarks = array_key_exists('remarks', $input) && $input['remarks'] !== null
            ? trim(str_replace(["\r\n", "\r"], "\n", (string) $input['remarks']))
            : null;

        if ($remarks !== null && mb_strlen($remarks) > CharacterCertificateLayout::MAX_CLOSING) {
            throw DomainRefusal::forField('remarks', __('Keep this under :n characters.', ['n' => CharacterCertificateLayout::MAX_CLOSING]));
        }

        $body = null;

        if (array_key_exists('body', $input) && $input['body'] !== null) {
            $body = trim(str_replace(["\r\n", "\r"], "\n", (string) $input['body']));

            if ($body === '') {
                throw DomainRefusal::forField('body', __('Write the certificate’s wording. Press “Use the usual wording” to start again.'));
            }

            if (mb_strlen($body) > CharacterCertificateLayout::MAX_BODY) {
                throw DomainRefusal::forField('body', __('Keep this under :n characters.', ['n' => CharacterCertificateLayout::MAX_BODY]));
            }
        }

        $leaving = $this->pastDate($input['leaving_date'] ?? null, 'leavingDate', __('The date of leaving cannot be in the future.'));
        $issued = $this->pastDate($input['issue_date'] ?? null, 'issueDate', __('The date of issue cannot be in the future.'));

        return [
            'conduct' => $conduct,
            'remarks' => $remarks,
            'body' => $body,
            'leaving_date' => $leaving,
            'issue_date' => $issued ?? today()->toDateString(),
        ];
    }

    /** A typed Y-m-d that is a real day and not in the future, or null when empty. */
    private function pastDate(mixed $raw, string $field, string $future): ?string
    {
        $value = is_string($raw) ? trim($raw) : '';

        if ($value === '') {
            return null;
        }

        $day = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $value), null, false);

        if (! $day || $day->toDateString() !== $value) {
            throw DomainRefusal::forField($field, __('Give a real date.'));
        }

        if ($value > today()->toDateString()) {
            throw DomainRefusal::forField($field, $future);
        }

        return $value;
    }

    /**
     * One certificate, numbered and frozen. Runs inside the caller's
     * transaction, which the number needs.
     *
     * @param  array{conduct: string, remarks: ?string, body: ?string, leaving_date: ?string, issue_date: string}  $choices
     * @param  array<string, mixed>  $design
     */
    private function create(Student $student, array $choices, ?Enrollment $enrollment, int $sessionId, array $design, User $by): CharacterCertificate
    {
        $school = School::query()->findOrFail($student->school_id);
        $serial = $this->numbers->next(DocumentNumberService::CHARACTER, null, $student->school_id);
        $number = self::formatNumber($serial);

        $body = $choices['body'] ?? $design['body'];
        $design['body'] = $body;
        $leaving = $choices['leaving_date'];
        $values = $this->valuesFor($student, ['conduct' => $choices['conduct'], 'leaving_date' => $leaving, 'issue_date' => $choices['issue_date']], $enrollment);
        $cert = $this->compose($design, $values, $choices['remarks'], $number);

        $photo = null;

        if ($cert['show_photo'] && $student->photo) {
            $photo = PrintImage::png($student->photo->disk, $student->photo->path, 480);
        }

        return CharacterCertificate::create([
            'school_id' => $student->school_id,
            'academic_session_id' => $sessionId,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment?->id,
            'school_class_id' => $enrollment?->school_class_id,
            'section_id' => $enrollment?->section_id,
            'serial' => $serial,
            'number' => $number,
            'status' => CharacterCertificate::ISSUED,
            'conduct_id' => $this->catalogue->id('conduct', $choices['conduct']),
            'remarks' => $choices['remarks'],
            'body' => $body,
            'leaving_date' => $leaving,
            'issue_date' => $choices['issue_date'],
            'data' => $cert,
            // As they are today - a new photo or signature next year must not
            // change this certificate.
            'images' => ['photo' => $photo, 'signatures' => $this->signatureImages($design, self::SIGNATURE_WIDTH)],
            'letterhead' => $cert['show_letterhead'] ? Letterhead::for($school) : null,
            'issued_at' => now(),
            'issued_by' => $by->id,
        ]);
    }

    /**
     * The certificate's own look as a design, with this wording: its title,
     * place (already filled in), signatories and look as they were frozen.
     *
     * @return array<string, mixed>
     */
    private function frozenDesign(CharacterCertificate $certificate, string $body): array
    {
        $data = $certificate->data ?? [];

        return [
            'title' => $data['title'] ?? '',
            'body' => $body,
            'closing' => '',
            'place' => $data['place'] ?? '',
            'signatories' => array_map(fn ($label) => ['label' => (string) $label, 'image' => null], $data['signatories'] ?? []),
            'show_photo' => $data['show_photo'] ?? false,
            'show_letterhead' => $data['show_letterhead'] ?? true,
            'border' => $data['border'] ?? null,
            'font_size' => $data['font_size'] ?? null,
        ];
    }

    /** The enrolment the certificate was issued in, with its class, section and session. */
    private function enrollmentOf(CharacterCertificate $certificate): ?Enrollment
    {
        $enrollment = $certificate->enrollment_id
            ? Enrollment::query()
                ->with(['schoolClass' => fn ($q) => $q->withTrashed(), 'section' => fn ($q) => $q->withTrashed(), 'academicSession'])
                ->find($certificate->enrollment_id)
            : null;

        return $enrollment ?? ($certificate->student ? $this->enrollmentFor($certificate->student) : null);
    }

    /**
     * "from 12/04/2019 to 31/03/2026" / "since 12/04/2019" - how long the
     * student has been at the school, as the body says it.
     */
    private function studyPeriod(string $admitted, string $left): string
    {
        return match (true) {
            $admitted !== '' && $left !== '' => __('from :from to :to', ['from' => $admitted, 'to' => $left]),
            $admitted !== '' => __('since :from', ['from' => $admitted]),
            $left !== '' => __('until :to', ['to' => $left]),
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $design
     * @return list<?string>
     */
    private function signatureImages(array $design, int $edge): array
    {
        return array_map(
            fn (array $slot) => $slot['image'] ? PrintImage::png(self::DISK, $slot['image'], $edge) : null,
            CharacterCertificateLayout::normalise($design)['signatories'],
        );
    }

    private function assertPrintable(CharacterCertificate $certificate): void
    {
        if ($certificate->isCancelled()) {
            throw new DomainRefusal(__('Certificate :number was cancelled on :date. A cancelled certificate cannot be printed.', [
                'number' => $certificate->number,
                'date' => $certificate->cancelled_at?->format('d/m/Y'),
            ]));
        }
    }

    private function countPrint(CharacterCertificate $certificate): void
    {
        $reprint = $certificate->first_printed_at !== null;

        $certificate->forceFill([
            'first_printed_at' => $certificate->first_printed_at ?? now(),
            'last_printed_at' => now(),
            'reprint_count' => $certificate->reprint_count + ($reprint ? 1 : 0),
        ])->save();

        $this->activity->log(
            $reprint ? 'certificate.character_reprinted' : 'certificate.character_printed',
            sprintf('%s character certificate %s of %s', $reprint ? 'Reprinted' : 'Printed', $certificate->number, $certificate->student?->activityLabel() ?? ''),
            $certificate,
            subjectLabel: $certificate->student?->activityLabel(),
        );
    }
}
