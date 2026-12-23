<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\Visitor;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * The visitor book (front-desk-module.md §5; M23-29) - the one place a visit
 * is written, read back for the page and printed.
 *
 * Rules it keeps:
 *  - A time is typed on the school's clock (IST) and stored as typed - the
 *    app runs on IST and nothing is kept in UTC (owner, 2026-11-17). The
 *    visit's date is the date of the in time.
 *  - The out time is never before the in time, and neither is later than
 *    now (a typo, not a visit). Marking out twice changes nothing.
 *  - Of an ID number only the last 4 letters or digits are kept. The full
 *    number - an Aadhaar, usually - is never written anywhere, not even to
 *    the activity log.
 *  - A returning visitor is found by mobile: the newest visit with that
 *    number gives the name.
 *  - Who the visitor is (the visitor_type list) decides whether a child is
 *    asked for: a type that works as PARENT needs the class, the section
 *    and the child; any other type keeps no child at all (gate visitor,
 *    owner 2026-11-11).
 *  - Three doors write a visit (VIA_*): the Visitor book page, the gate app
 *    (photo, staff member and note required; the in time is the server's
 *    clock) and other modules (an appointment marked met), for which the
 *    visitor type may be left out.
 *
 * The page, the print and any later API call these methods; nothing else
 * writes the visitors table.
 */
class VisitorService
{
    /** The school's clock: what the gate types and the register prints. */
    public const TZ = 'Asia/Kolkata';

    public const MAX_PHOTO_KB = 10240;

    /** The behaviour (lookups.maps_to) that offers "Make an enquiry". */
    public const ADMISSION = 'ADMISSION';

    /** The visitor_type behaviour that asks for the class, section and child. */
    public const PARENT = 'PARENT';

    /** The Visitor book page: visitor type required, date and times typed. */
    public const VIA_DESK = 'desk';

    /** The gate app: photo, staff member and note required; in = now. */
    public const VIA_GATE = 'gate';

    /** Another module writing a visit (an appointment marked met). */
    public const VIA_OTHER = 'other';

    public const TAB_INSIDE = 'inside';

    public const TAB_TODAY = 'today';

    public const TAB_ALL = 'all';

    /** A few minutes of grace for a clock a little ahead of the server's. */
    private const FUTURE_GRACE_MINUTES = 5;

    public function __construct(
        private readonly LookupCatalogue $lookups,
        private readonly UploadHandler $uploads,
        private readonly SchoolContext $context,
    ) {}

    // ------------------------------------------------------------ writing

    /**
     * The rules a visit's form is checked against - the page and the gate
     * app use these same rules, so there is one answer to "what is a valid
     * visit". $data is the form so far: a parent's class, section and child
     * are required only when the visitor type picked works as PARENT.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<mixed>>
     */
    public function rules(bool $editing = false, string $via = self::VIA_DESK, array $data = []): array
    {
        $gate = $via === self::VIA_GATE;
        $parent = $this->isParentType(isset($data['visitor_type']) ? (string) $data['visitor_type'] : null);
        // An edit that keeps the child it had needs no class or section again
        // (the child may have moved on since); a new child is checked against
        // them all the same (assertChildIn).
        $childRule = $parent && $via !== self::VIA_OTHER && ! $editing ? 'required' : 'nullable';

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'mobile' => ['nullable', 'regex:/^[6-9][0-9]{9}$/'],
            'people_count' => ['required', 'integer', 'min:1', 'max:500'],
            'visitor_type' => [$via === self::VIA_OTHER ? 'nullable' : 'required', 'string', Rule::in($this->lookups->codes('visitor_type', activeOnly: ! $editing))],
            'purpose' => ['required', 'string', Rule::in($this->lookups->codes('visit_purpose', activeOnly: ! $editing))],
            'meet_staff_id' => [$gate ? 'required' : 'nullable', 'integer'],
            'class_id' => [$childRule, 'integer'],
            'section_id' => [$childRule, 'integer'],
            'student_id' => [$parent ? 'required' : 'nullable', 'integer'],
            'id_proof' => ['nullable', 'string', 'max:30'],
            'visited_on' => ['required', 'date_format:Y-m-d'],
            'in_time' => ['required', 'date_format:H:i'],
            'out_time' => ['nullable', 'date_format:H:i'],
            'note' => [$gate ? 'required' : 'nullable', 'string', 'max:500'],
            'photo' => [$gate ? 'required' : 'nullable', 'image', 'max:'.self::MAX_PHOTO_KB],
        ];

        // At the gate the time is the server's, never typed, and no ID is asked.
        if ($gate) {
            unset($rules['visited_on'], $rules['in_time'], $rules['out_time'], $rules['id_proof']);
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => __('Write the visitor’s name.'),
            'mobile.regex' => __('A mobile number is 10 digits and starts with 6, 7, 8 or 9.'),
            'people_count.min' => __('At least 1 person.'),
            'purpose.required' => __('Pick why they came.'),
            'purpose.in' => __('Pick why they came from the list.'),
            'visitor_type.required' => __('Pick who the visitor is.'),
            'visitor_type.in' => __('Pick who the visitor is from the list.'),
            'meet_staff_id.required' => __('Pick the staff member they came to meet.'),
            'class_id.required' => __('A parent: pick the child’s class.'),
            'section_id.required' => __('A parent: pick the child’s section.'),
            'student_id.required' => __('A parent: pick the child.'),
            'note.required' => __('Write why they came to meet.'),
            'photo.required' => __('Take the visitor’s photo.'),
            'in_time.required' => __('Write the in time.'),
            'in_time.date_format' => __('Write the time like 10:30.'),
            'out_time.date_format' => __('Write the time like 10:30.'),
            'photo.image' => __('The photo must be a picture - JPG, PNG or WebP.'),
            'photo.max' => __('The photo must be under :size MB.', ['size' => self::MAX_PHOTO_KB / 1024]),
        ];
    }

    /**
     * A visitor comes in.
     *
     * @param  array<string, mixed>  $data  name, mobile?, people_count, visitor_type (code), purpose (code), meet_staff_id?,
     *                                      class_id?, section_id?, student_id?, id_proof?, visited_on (Y-m-d), in_time (H:i),
     *                                      out_time?, note?, photo? - at the gate (VIA_GATE) no date or times: now
     */
    public function checkIn(array $data, ?User $by = null, string $via = self::VIA_OTHER): Visitor
    {
        $row = $this->attributes($data, editing: false, via: $via);

        return DB::transaction(function () use ($row, $data, $by) {
            $visitor = Visitor::create([...$row, 'created_by' => $by?->getKey()]);
            $this->storePhoto($visitor, $data['photo'] ?? null);

            return $visitor;
        });
    }

    /**
     * A visit corrected - a name spelt wrong, the out time written later.
     * A photo sent replaces the old one; the old file stays on disk.
     *
     * @param  array<string, mixed>  $data  as checkIn()
     */
    public function update(Visitor $visitor, array $data, string $via = self::VIA_OTHER): Visitor
    {
        $row = $this->attributes($data, editing: true, via: $via, visitor: $visitor);

        // An ID number left empty on an edit keeps the last 4 already held:
        // the form never shows them back as a full number to retype.
        if ($row['id_proof_last4'] === null) {
            unset($row['id_proof_last4']);
        }

        return DB::transaction(function () use ($visitor, $row, $data) {
            $visitor->update($row);
            $this->storePhoto($visitor, $data['photo'] ?? null);

            return $visitor->refresh();
        });
    }

    /**
     * The visitor leaves - now, unless a time is given. A visit already
     * marked out is left as it is (two people pressing at once, or twice);
     * with $refuseIfOut the second press is told so instead (the gate app).
     */
    public function markOut(Visitor $visitor, ?CarbonImmutable $at = null, bool $refuseIfOut = false): Visitor
    {
        $at ??= CarbonImmutable::now();

        if ($at->lessThan($visitor->in_at)) {
            throw DomainRefusal::forField('out_time', __('The out time cannot be before the in time (:in).', ['in' => $visitor->inLabel()]));
        }

        DB::transaction(function () use ($visitor, $at, $refuseIfOut) {
            // Locked and re-read: only the first of two presses writes.
            $fresh = Visitor::query()->lockForUpdate()->find($visitor->id);

            if ($fresh !== null && $fresh->out_at === null) {
                $fresh->update(['out_at' => $at->setTimezone(self::TZ)]);
            } elseif ($fresh !== null && $refuseIfOut) {
                throw new DomainRefusal(__('Already marked out at :time.', ['time' => $fresh->clockLabel($fresh->out_at)]));
            }
        });

        return $visitor->refresh();
    }

    /** Remove is a soft delete: the visit stays in the table, out of every list. */
    public function remove(Visitor $visitor): void
    {
        $visitor->delete();
    }

    /** Take the photo off; the file stays on disk (nothing a page removes leaves storage). */
    public function removePhoto(Visitor $visitor): void
    {
        if ($visitor->hasPhoto()) {
            $visitor->update(['photo_disk' => null, 'photo_path' => null]);
        }
    }

    // ------------------------------------------------------------ reading

    /** The newest visit with this mobile - a returning visitor's name. */
    public function lastByMobile(?string $mobile): ?Visitor
    {
        $mobile = preg_replace('/\D/', '', (string) $mobile);

        if ($mobile === null || strlen($mobile) !== 10) {
            return null;
        }

        return Visitor::query()->where('mobile', $mobile)->latest('in_at')->latest('id')->first();
    }

    /** Today on the school's clock, Y-m-d. */
    public function today(): string
    {
        return CarbonImmutable::now(self::TZ)->toDateString();
    }

    /**
     * The visits a tab lists, newest first, with a search and filters.
     *
     * inside: today's visits not marked out. today: every visit today.
     * all: every visit, or one day's ($date).
     *
     * @return Builder<Visitor>
     */
    public function browse(string $tab, string $search = '', ?string $date = null, ?string $purpose = null): Builder
    {
        $today = $this->today();
        $search = trim($search);
        $digits = preg_replace('/\D/', '', $search) ?? '';

        return Visitor::query()
            ->when($tab === self::TAB_INSIDE, fn (Builder $q) => $q->whereDate('visited_on', $today)->whereNull('out_at'))
            ->when($tab === self::TAB_TODAY, fn (Builder $q) => $q->whereDate('visited_on', $today))
            // "All visits" is the top bar session's (owner, 2026-12-06); the
            // inside and today tabs stay the gate's live view of right now.
            ->when($tab === self::TAB_ALL, fn (Builder $q) => $q->where('visitors.academic_session_id', $this->context->sessionId()))
            ->when($tab === self::TAB_ALL && $this->isDate($date), fn (Builder $q) => $q->whereDate('visited_on', (string) $date))
            ->when($purpose !== null && $purpose !== '', function (Builder $q) use ($purpose) {
                $q->where('purpose_id', $this->lookups->find('visit_purpose', $purpose) ?? 0);
            })
            ->when($search !== '', function (Builder $q) use ($search, $digits) {
                $q->where(function (Builder $inner) use ($search, $digits) {
                    $inner->where('name', 'like', '%'.$search.'%');

                    if (strlen($digits) >= 3) {
                        $inner->orWhere('mobile', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->orderByDesc('in_at')
            ->orderByDesc('id');
    }

    /**
     * How many on each tab - not narrowed by the search or filters, so the
     * guard always sees how many are inside. "All" counts the top bar
     * session's visits, as browse() lists them.
     *
     * @return array{inside: int, today: int, all: int}
     */
    public function counts(): array
    {
        $today = $this->today();

        $row = Visitor::query()
            ->selectRaw('SUM(academic_session_id <=> ?) AS total', [$this->context->sessionId()])
            ->selectRaw('SUM(visited_on = ?) AS today', [$today])
            ->selectRaw('SUM(visited_on = ? AND out_at IS NULL) AS inside', [$today])
            ->toBase()
            ->first();

        return [
            self::TAB_INSIDE => (int) ($row->inside ?? 0),
            self::TAB_TODAY => (int) ($row->today ?? 0),
            self::TAB_ALL => (int) ($row->total ?? 0),
        ];
    }

    /** Whether a visitor type code works as Parent (asks for the child). */
    public function isParentType(?string $typeCode): bool
    {
        return $this->lookups->mapsTo('visitor_type', $typeCode) === self::PARENT;
    }

    /** @return list<int> ids of every visitor type that works as Parent */
    public function parentTypeIds(): array
    {
        return $this->lookups->idsMappedTo('visitor_type', self::PARENT);
    }

    /** Whether a purpose code works as Admission (offers "Make an enquiry"). */
    public function isAdmission(?string $purposeCode): bool
    {
        return $this->lookups->mapsTo('visit_purpose', $purposeCode) === self::ADMISSION;
    }

    /** @return list<int> ids of every purpose that works as Admission */
    public function admissionPurposeIds(): array
    {
        return $this->lookups->idsMappedTo('visit_purpose', self::ADMISSION);
    }

    /** @return array<int, string> active staff, by name - who a visitor can meet */
    public function staffOptions(?int $keep = null): array
    {
        return Staff::query()
            ->where(fn (Builder $q) => $q->where('status', 'ACTIVE')->when($keep, fn ($q) => $q->orWhere('id', $keep)))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name'])
            ->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName()])
            ->all();
    }

    /**
     * The students of a class (and section) in the current session, by name - the
     * parent's child: "Riya Das · Roll 7", with "· RTE" for an RTE child
     * (a dropdown cannot hold the badge itself).
     *
     * @return array<int, string>
     */
    public function studentOptions(?int $classId, ?int $sectionId, ?int $keep = null): array
    {
        $options = [];

        foreach ($this->children($classId, $sectionId) as $child) {
            $options[$child['id']] = self::childLabel($child);
        }

        if ($keep && ! isset($options[$keep])) {
            $student = Student::query()->find($keep);
            if ($student) {
                $options = [$student->id => $student->fullName()] + $options;
            }
        }

        return $options;
    }

    /**
     * The active students of a class (and one section, or all of them) in
     * the school's current session, by name, with the roll number and whether they are RTE - the
     * gate app's child list, and the page's.
     *
     * @return list<array{id: int, name: string, roll_no: ?string, class: string, section: ?string, is_rte: bool}>
     */
    public function children(?int $classId, ?int $sectionId = null): array
    {
        $sessionId = $this->currentSessionId();

        if (! $classId || ! $sessionId) {
            return [];
        }

        /** @var list<array{id: int, name: string, roll_no: ?string, class: string, section: ?string, is_rte: bool}> $rows */
        $rows = Enrollment::query()
            ->where('academic_session_id', $sessionId)
            ->where('school_class_id', $classId)
            ->when($sectionId, fn (Builder $q) => $q->where('section_id', $sectionId))
            ->where('status', 'ACTIVE')
            ->whereHas('student')
            ->with(['student:id,first_name,middle_name,last_name,is_rte,concession_type_id', 'schoolClass:id,name', 'section:id,name'])
            ->get()
            ->map(fn (Enrollment $e) => [
                'id' => (int) $e->student_id,
                'name' => (string) $e->student?->fullName(),
                'roll_no' => $e->roll_no !== null && $e->roll_no !== '' ? (string) $e->roll_no : null,
                'class' => (string) $e->schoolClass?->name,
                'section' => $e->section?->name,
                'is_rte' => (bool) $e->student?->isRte(),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return $rows;
    }

    /** @param  array{name: string, roll_no: ?string, is_rte: bool}  $child */
    public static function childLabel(array $child): string
    {
        return $child['name']
            .($child['roll_no'] !== null ? ' · '.__('Roll :no', ['no' => $child['roll_no']]) : '')
            .($child['is_rte'] ? ' · '.__('RTE') : '');
    }

    /**
     * Keep only the last 4 letters or digits of an ID number; null when
     * nothing was typed. Fewer than 4 is refused - "12" identifies nobody.
     */
    public static function last4(?string $raw): ?string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $raw));

        if ($clean === '') {
            return null;
        }

        if (strlen($clean) < 4) {
            throw DomainRefusal::forField('id_proof', __('Write at least the last 4 digits of the ID.'));
        }

        return substr($clean, -4);
    }

    // ------------------------------------------------------------ inside

    /**
     * Check a form and turn it into the row's columns. Throws a
     * DomainRefusal (with its field) for the first thing wrong.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, bool $editing, string $via = self::VIA_OTHER, ?Visitor $visitor = null): array
    {
        $validator = Validator::make($data, $this->rules($editing, $via, $data), $this->messages());

        if ($validator->fails()) {
            $field = (string) array_key_first($validator->errors()->messages());

            throw DomainRefusal::forField($field, (string) $validator->errors()->first($field));
        }

        $now = CarbonImmutable::now();
        $latest = $now->addMinutes(self::FUTURE_GRACE_MINUTES);

        if ($via === self::VIA_GATE) {
            // The gate never types a time: the visitor is in now.
            $in = $now->setTimezone(self::TZ);
            $data['out_time'] = null;
            $data['id_proof'] = null;
        } else {
            $in = CarbonImmutable::createFromFormat('Y-m-d H:i|', (string) $data['visited_on'].' '.$data['in_time'], self::TZ);
            if ($in === null) {
                throw DomainRefusal::forField('in_time', __('Write the time like 10:30.'));
            }

            if ($in->greaterThan($latest)) {
                throw DomainRefusal::forField('in_time', __('The in time cannot be later than now.'));
            }
        }

        $date = $in->toDateString();

        $out = null;
        if (($data['out_time'] ?? '') !== '' && $data['out_time'] !== null) {
            $out = CarbonImmutable::createFromFormat('Y-m-d H:i|', $date.' '.$data['out_time'], self::TZ);

            if ($out === null) {
                throw DomainRefusal::forField('out_time', __('Write the time like 10:30.'));
            }

            if ($out->lessThan($in)) {
                throw DomainRefusal::forField('out_time', __('The out time cannot be before the in time.'));
            }

            if ($out->greaterThan($latest)) {
                throw DomainRefusal::forField('out_time', __('The out time cannot be later than now.'));
            }
        }

        $staffId = ($data['meet_staff_id'] ?? null) ? (int) $data['meet_staff_id'] : null;
        if ($staffId !== null && ! Staff::query()->whereKey($staffId)->exists()) {
            throw DomainRefusal::forField('meet_staff_id', __('Pick the person from the list.'));
        }

        $typeCode = ($data['visitor_type'] ?? null) ? (string) $data['visitor_type'] : null;
        $parent = $this->isParentType($typeCode);

        // Only a parent brings a child: any other visitor keeps none, whatever
        // was left in the form. A visit another module writes with no visitor
        // type (an appointment) keeps the child it was given.
        $studentId = ($parent || ($typeCode === null && $via === self::VIA_OTHER)) && ($data['student_id'] ?? null)
            ? (int) $data['student_id']
            : null;

        if ($studentId !== null && ! Student::query()->whereKey($studentId)->exists()) {
            throw DomainRefusal::forField('student_id', __('Pick the child from the list.'));
        }

        // The child must be in the class and section picked - unless an edit
        // keeps the child the visit already had (they may have moved on).
        if ($parent && $studentId !== null && $via !== self::VIA_OTHER && $studentId !== $visitor?->student_id) {
            $this->assertChildIn($studentId, (int) ($data['class_id'] ?? 0), ($data['section_id'] ?? null) ? (int) $data['section_id'] : null);
        }

        $mobile = preg_replace('/\D/', '', (string) ($data['mobile'] ?? ''));

        return [
            'name' => trim((string) $data['name']),
            'mobile' => $mobile !== '' ? $mobile : null,
            'people_count' => (int) $data['people_count'],
            'visitor_type_id' => $this->lookups->id('visitor_type', $typeCode),
            'purpose_id' => $this->lookups->id('visit_purpose', (string) $data['purpose']),
            'meet_staff_id' => $staffId,
            'student_id' => $studentId,
            'id_proof_last4' => self::last4(isset($data['id_proof']) ? (string) $data['id_proof'] : null),
            'visited_on' => $in->toDateString(),
            'academic_session_id' => $this->sessionOn($in->toDateString()),
            'in_at' => $in->setTimezone(self::TZ),
            'out_at' => $out?->setTimezone(self::TZ),
            'note' => ($note = trim((string) ($data['note'] ?? ''))) !== '' ? $note : null,
        ];
    }

    /**
     * The school's current session - never the one a user switched to: the
     * parent at the gate is the parent of a child in school now (owner
     * 2026-11-11), whatever year the desk is looking at.
     */
    private function currentSessionId(): ?int
    {
        return $this->context->defaultSession()?->id;
    }

    /** The session a visit on this date belongs to; the current one if none covers it. */
    private function sessionOn(string $date): ?int
    {
        $id = AcademicSession::query()
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->orderByDesc('is_current')
            ->value('id');

        return $id !== null ? (int) $id : $this->currentSessionId();
    }

    /** The child picked must be in the class and section picked, in the current session. */
    private function assertChildIn(int $studentId, int $classId, ?int $sectionId): void
    {
        $sessionId = $this->currentSessionId();

        $enrolled = $sessionId && Enrollment::query()
            ->where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->where('school_class_id', $classId)
            ->when($sectionId, fn (Builder $q) => $q->where('section_id', $sectionId))
            ->exists();

        if (! $enrolled) {
            throw DomainRefusal::forField('student_id', __('This child is not in the class and section picked.'));
        }
    }

    private function storePhoto(Visitor $visitor, mixed $photo): void
    {
        if (! $photo instanceof UploadedFile) {
            return;
        }

        try {
            $stored = $this->uploads->store($photo, 'visitors/'.$visitor->visited_on->format('Y-m'));
        } catch (RuntimeException) {
            throw DomainRefusal::forField('photo', __('The photo must be a picture - JPG, PNG or WebP.'));
        }

        $visitor->update(['photo_disk' => $stored->disk, 'photo_path' => $stored->path]);
    }

    private function isDate(?string $date): bool
    {
        return $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
    }
}
