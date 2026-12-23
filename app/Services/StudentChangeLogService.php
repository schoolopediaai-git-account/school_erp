<?php

namespace App\Services;

use App\Http\Requests\StudentRequest;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Support\Access\TeachingScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Students -> Student change log (owner, 2026-12-08): which student record
 * changed, who changed it, when, and on which screen.
 *
 * Nothing new is written for it. Student, Enrollment, Guardian and
 * StudentDocument already log every change themselves (RecordsActivity);
 * this reads those rows back and turns each into a person: an Enrollment
 * row is its student, a parent's row is every child of the family, a
 * document's row is its student. The screen holds the filters and renders.
 */
class StudentChangeLogService
{
    /** Record filter key => the subject_type it reads. */
    public const RECORDS = [
        'student' => 'Student',
        'class' => 'Enrollment',
        'parents' => 'Guardian',
        'documents' => 'StudentDocument',
    ];

    private const ACTIONS = [ActivityLog::CREATED, ActivityLog::UPDATED, ActivityLog::DELETED, ActivityLog::RESTORED];

    /**
     * Screen filter key => the `page` values ActivityContext writes for it
     * (Livewire's component name, "students.bulk-edit" -> "Students · Bulk
     * edit"), plus the route names of a plain post.
     */
    private const BULK_PAGES = ['Students · Bulk edit', 'students.bulk-edit'];

    private const EDIT_PAGES = ['Student form', 'students.edit', 'students.create'];

    private const LIST_PAGES = ['Student list', 'students.index'];

    private const PARENT_PAGES = ['Parent list', 'parents.index'];

    private const INCOMPLETE_PAGES = ['Students · Incomplete data', 'Students · Missing data', 'students.incomplete', 'students.incomplete.list'];

    private const IMPORT_PAGES = ['Student imports', 'Import changes', 'students.import', 'imports.changes'];

    private const SYSTEM_PAGES = ['console', 'queue.tick', 'session.check'];

    /**
     * Rows written before ActivityContext read Livewire's snapshot right
     * carry only the update route; their method still says an import.
     */
    private const LEGACY_PAGES = ['default.livewire.update', 'livewire.update'];

    private const IMPORT_METHODS = ['import', 'importNext', 'pollRun', 'check'];

    /** Columns whose movement says nothing to a person reading the log. */
    private const HIDDEN = [
        'updated_by', 'created_by', 'family_id', 'school_id', 'alive', 'photo_disk',
        'uploaded_by', 'disk', 'path', 'mime', 'extension', 'bytes', 'original_bytes',
        'original_mime', 'width', 'height', 'original_name', 'user_id', 'student_id',
    ];

    /** A text column the model keeps beside its id twin: shown only alone. */
    private const TWINS = [
        'permanent_district' => 'permanent_district_id',
        'current_district' => 'current_district_id',
        'status' => 'status_id',
        'admission_type' => 'admission_type_id',
    ];

    /** Columns holding a row of Settings -> Lists (lookups). */
    private const LOOKUP_COLUMNS = [
        'admission_type_id', 'emergency_relationship_id', 'nationality_id', 'blood_group_id',
        'mother_tongue_id', 'religion_id', 'category_id', 'gender_id', 'board_id', 'prev_board_id',
        'permanent_state_id', 'current_state_id', 'concession_type_id', 'status_id', 'stream_id',
        'house_id', 'relationship_id', 'qualification_id', 'type_id',
    ];

    private const DATE_COLUMNS = ['dob', 'admission_date', 'tc_date'];

    /** @var array<string, string>|null */
    private ?array $labels = null;

    public function __construct(private readonly TeachingScope $scope) {}

    /** @return array<string, string> filter key => label */
    public function screens(): array
    {
        return [
            'bulk' => __('Bulk edit'),
            'edit' => __('Edit student'),
            'quick' => __('Quick edit'),
            'parents' => __('Parents'),
            'incomplete' => __('Incomplete data'),
            'import' => __('Import'),
            'other' => __('Other'),
        ];
    }

    /** @return array<string, string> */
    public function records(): array
    {
        return [
            'student' => __('Student details'),
            'class' => __('Class & roll'),
            'parents' => __('Parents'),
            'documents' => __('Documents'),
        ];
    }

    /**
     * The log rows, filtered, newest first.
     *
     * @param  array{session: ?int, from?: string, to?: string, class?: ?int, section?: ?int, record?: string, user?: ?int, screen?: string, search?: string}  $filters
     * @return Builder<ActivityLog>
     */
    public function query(array $filters, ?User $viewer): Builder
    {
        $sessionId = $filters['session'];
        $query = ActivityLog::query()
            ->where('academic_session_id', $sessionId)
            ->whereIn('subject_type', array_values(self::RECORDS))
            // Record changes only: fee events written against a student
            // (fee.rebilled, fee.waiver...) belong to the fee pages.
            ->whereIn('action', self::ACTIONS);

        // A teacher limited to their class sees only that class's students;
        // the class and section filters narrow the same way.
        $limited = ! $this->scope->seesEverything($viewer);
        $class = $filters['class'] ?? null;
        $section = $filters['section'] ?? null;

        if ($limited || $class) {
            $students = Enrollment::query()->select('student_id')
                ->where('academic_session_id', $sessionId)
                ->when($class, fn ($q) => $q->where('school_class_id', $class))
                ->when($class && $section, fn ($q) => $q->where('section_id', $section));

            if ($limited) {
                $this->scope->onEnrollments($students, $viewer, $sessionId);
            }

            $query->where(fn (Builder $q) => $this->aboutStudents($q, $students));
        }

        if (($record = $filters['record'] ?? '') !== '' && isset(self::RECORDS[$record])) {
            $query->where('subject_type', self::RECORDS[$record]);
        }

        if (($filters['user'] ?? null) !== null) {
            $query->where('user_id', $filters['user']);
        }

        if (($filters['from'] ?? '') !== '') {
            $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }

        if (($filters['to'] ?? '') !== '') {
            $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        if (($screen = $filters['screen'] ?? '') !== '') {
            $this->onScreen($query, $screen);
        }

        if (($term = trim($filters['search'] ?? '')) !== '') {
            $like = '%'.$term.'%';
            // scope-exempt: a removed student's changes are still history.
            $named = Student::withTrashed()->select('id')->where(fn ($q) => $q
                ->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('admission_no', 'like', $like)
                ->orWhereRaw("CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ?", [$like])
                ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", [$like]));

            $query->where(fn (Builder $q) => $q
                ->where('subject_label', 'like', $like)
                ->orWhere('user_name', 'like', $like)
                ->orWhere(fn (Builder $about) => $this->aboutStudents($about, $named)));
        }

        return $query->orderByDesc('id');
    }

    /** People who changed a student record this session, for "Done by". */
    public function people(?int $sessionId): Collection
    {
        return ActivityLog::query()
            ->where('academic_session_id', $sessionId)
            ->whereIn('subject_type', array_values(self::RECORDS))
            ->whereIn('action', self::ACTIONS)
            ->whereNotNull('user_id')
            ->select('user_id', DB::raw('MAX(user_name) as user_name'))
            ->groupBy('user_id')
            ->orderBy('user_name')
            ->pluck('user_name', 'user_id');
    }

    /**
     * For each row of a page: the students it is about. One query per kind,
     * whatever the page size.
     *
     * @param  iterable<ActivityLog>  $rows
     * @return array<int, Collection<int, Student>> log id => students
     */
    public function studentsFor(iterable $rows, ?int $sessionId, ?User $viewer): array
    {
        $rows = collect($rows);
        $ids = fn (string $type) => $rows->where('subject_type', $type)->pluck('subject_id')->filter()->unique()->values();

        $enrollments = Enrollment::query()->whereIn('id', $ids('Enrollment'))->pluck('student_id', 'id');
        // scope-exempt: a removed document still names its student.
        $documents = StudentDocument::withTrashed()->whereIn('id', $ids('StudentDocument'))->pluck('student_id', 'id');
        $guardianFamilies = Guardian::query()->whereIn('id', $ids('Guardian'))->pluck('family_id', 'id');

        // A removed parent is gone from guardians: its "removed" row kept the family.
        $gone = $ids('Guardian')->diff($guardianFamilies->keys());

        if ($gone->isNotEmpty()) {
            ActivityLog::query()->where('subject_type', 'Guardian')->where('action', ActivityLog::DELETED)
                ->whereIn('subject_id', $gone)->get(['subject_id', 'changed_fields'])
                ->each(function (ActivityLog $removed) use ($guardianFamilies) {
                    $family = data_get($removed->changed_fields, 'family_id.from');

                    if ($family) {
                        $guardianFamilies[$removed->subject_id] = (int) $family;
                    }
                });
        }

        $studentIds = $ids('Student')->merge($enrollments->values())->merge($documents->values());
        $familyIds = $guardianFamilies->filter()->unique()->values();

        // scope-exempt: a removed student's changes are still history.
        $students = Student::withTrashed()
            ->where(fn ($q) => $q->whereIn('id', $studentIds->unique())->orWhereIn('family_id', $familyIds))
            ->orderBy('first_name')
            ->get();

        $this->attachClassLabels($students, $sessionId);

        // A limited viewer is not shown the brother in a class not theirs.
        if (! $this->scope->seesEverything($viewer)) {
            $allowed = $this->scope->onEnrollments(
                Enrollment::query()->where('academic_session_id', $sessionId)->whereIn('student_id', $students->pluck('id')),
                $viewer,
                $sessionId,
            )->pluck('student_id')->flip();
            $students = $students->filter(fn (Student $s) => $allowed->has($s->id))->values();
        }

        $byId = $students->keyBy('id');
        $byFamily = $students->groupBy('family_id');

        $out = [];

        foreach ($rows as $row) {
            $out[$row->id] = match ($row->subject_type) {
                'Student' => collect([$byId->get($row->subject_id)])->filter()->values(),
                'Enrollment' => collect([$byId->get($enrollments->get($row->subject_id))])->filter()->values(),
                'StudentDocument' => collect([$byId->get($documents->get($row->subject_id))])->filter()->values(),
                'Guardian' => collect($byFamily->get($guardianFamilies->get($row->subject_id), [])),
                default => collect(),
            };
        }

        return $out;
    }

    /** "Student details", "Class & roll", "Parent: Father: Ram Kumar", "Document: Birth certificate". */
    public function recordLabel(ActivityLog $row): string
    {
        return match ($row->subject_type) {
            'Student' => __('Student details'),
            'Enrollment' => __('Class & roll'),
            'Guardian' => __('Parent').($row->subject_label ? ' · '.$row->subject_label : ''),
            'StudentDocument' => __('Document').($row->subject_label ? ' · '.$row->subject_label : ''),
            default => (string) $row->subject_type,
        };
    }

    /** "Added", "Changed", "Removed", "Brought back". */
    public function actionLabel(ActivityLog $row): string
    {
        return match ($row->action) {
            ActivityLog::CREATED => __('Added'),
            ActivityLog::UPDATED => __('Changed'),
            ActivityLog::DELETED => __('Removed'),
            ActivityLog::RESTORED => __('Brought back'),
            default => Str::headline((string) $row->action),
        };
    }

    /** The screen a row came from, as a person would name it. */
    public function screenLabel(ActivityLog $row): string
    {
        $page = (string) $row->page;
        $method = (string) $row->method;

        return match (true) {
            in_array($page, self::BULK_PAGES, true) => __('Bulk edit'),
            in_array($page, self::EDIT_PAGES, true) => $row->action === ActivityLog::CREATED && $row->subject_type === 'Student'
                ? __('Add student') : __('Edit student'),
            $method === 'saveQuickEdit' => __('Students list – Quick edit'),
            in_array($page, self::LIST_PAGES, true) => __('Students list'),
            in_array($page, self::PARENT_PAGES, true) || str_starts_with($page, 'Parents · ') => __('Parents'),
            in_array($page, self::INCOMPLETE_PAGES, true) => __('Incomplete data'),
            in_array($page, self::IMPORT_PAGES, true),
            in_array($page, self::LEGACY_PAGES, true) && in_array($method, self::IMPORT_METHODS, true) => __('Import'),
            in_array($page, self::SYSTEM_PAGES, true) || str_contains($page, ':') => __('System'),
            $page === 'Students · Photographs' => __('Photographs'),
            $page === 'Academics · Rollover' => __('Rollover'),
            str_starts_with($page, 'Admissions') => __('Admissions'),
            // Written before the screen was recorded: the method is all there is.
            in_array($page, self::LEGACY_PAGES, true) => $method !== '' ? __('Not recorded (:method)', ['method' => $method]) : __('Not recorded'),
            $page === '' => __('System'),
            default => $page,
        };
    }

    /**
     * The fields of one row, for the open detail: names a person reads and
     * values with every id turned into its name.
     *
     * @return list<array{field: string, from: string, to: string}>
     */
    public function changes(ActivityLog $row): array
    {
        $fields = collect($row->changed_fields ?? [])
            ->reject(fn ($move, $field) => in_array($field, self::HIDDEN, true))
            ->reject(fn ($move, $field) => isset(self::TWINS[$field]) && array_key_exists(self::TWINS[$field], $row->changed_fields ?? []));

        $names = $this->namesFor($fields);
        $out = [];

        foreach ($fields as $field => $move) {
            $out[] = [
                'field' => $this->fieldLabel((string) $field),
                'from' => $this->value((string) $field, $move['from'] ?? null, $names),
                'to' => $this->value((string) $field, $move['to'] ?? null, $names),
            ];
        }

        return $out;
    }

    /** The field names of a row, joined: "First name, Mobile number". */
    public function fieldList(ActivityLog $row): string
    {
        $labels = collect(array_keys($row->changed_fields ?? []))
            ->reject(fn ($field) => in_array($field, self::HIDDEN, true))
            ->reject(fn ($field) => isset(self::TWINS[$field]) && array_key_exists(self::TWINS[$field], $row->changed_fields ?? []))
            ->map(fn ($field) => $this->fieldLabel((string) $field))
            ->unique()->values();

        return $labels->count() > 4
            ? $labels->take(4)->implode(', ').' '.__('and :count more', ['count' => $labels->count() - 4])
            : $labels->implode(', ');
    }

    /** How many fields the open detail would show. */
    public function visibleCount(ActivityLog $row): int
    {
        return count($this->changes($row));
    }

    /**
     * Field => the label the screen shows, in the school's wording. Built
     * once per request: a page asks for the same labels row after row.
     *
     * @return array<string, string>
     */
    private function labels(): array
    {
        return $this->labels ??= [
            'first_name' => __('First name'),
            'middle_name' => __('Middle name'),
            'last_name' => __('Last name'),
            'admission_no' => __('Admission number'),
            'admission_type_id' => __('Admission type'),
            'admission_type' => __('Admission type'),
            'emergency_relationship_id' => __('Emergency contact relation'),
            'emergency_name' => __('Emergency contact name'),
            'emergency_mobile' => __('Emergency mobile number'),
            'permanent_address' => __('Permanent address'),
            'permanent_city' => __('Permanent city / town / village'),
            'permanent_district' => __('Permanent district'),
            'permanent_district_id' => __('Permanent district'),
            'permanent_state_id' => __('Permanent state'),
            'permanent_pin' => __('Permanent PIN code'),
            'current_district' => __('Current district'),
            'current_district_id' => __('Current district'),
            'current_state_id' => __('Current state'),
            'current_same_as_permanent' => __('Current address same as permanent'),
            'prev_school_name' => __('Last school'),
            'prev_board_id' => __('Last board'),
            'prev_class_id' => __('Last class studied'),
            'board_reg_no' => __('Board registration number'),
            'tc_number' => __('TC number'),
            'tc_date' => __('TC date'),
            'is_rte' => __('RTE'),
            'is_cwsn' => __('Special needs (CWSN)'),
            'is_single_girl_child' => __('Single girl child'),
            'is_single_parent' => __('Single parent'),
            'udid' => __('UDID'),
            'pen' => __('PEN'),
            'apaar_id' => __('APAAR ID'),
            'aadhaar' => __('Aadhaar'),
            'identification_mark_1' => __('Identification mark 1'),
            'identification_mark_2' => __('Identification mark 2'),
            'needs_transport' => __('Needs transport'),
            'concession_type_id' => __('Fee concession'),
            'status_id' => __('Status'),
            'account_company_id' => __('Company'),
            'roll_no' => __('Roll number'),
            'house_id' => __('House'),
            'fee_chart_id' => __('Fee chart'),
            'academic_session_id' => __('Session'),
            'relationship_id' => __('Relationship'),
            'qualification_id' => __('Qualification'),
            'is_primary_contact' => __('Main contact'),
            'annual_income' => __('Yearly income'),
            'photo_path' => __('Photograph'),
            'type_id' => __('Document type'),
            'mobile' => __('Mobile number'),
        ];
    }

    public function fieldLabel(string $field): string
    {
        if (isset($this->labels()[$field])) {
            return $this->labels()[$field];
        }

        $named = StudentRequest::attributeNames()[$field] ?? null;

        return __(Str::ucfirst($named ?? str_replace('_', ' ', preg_replace('/_id$/', '', $field) ?? $field)));
    }

    // -------------------------------------------------------------- internal

    /**
     * Rows about any of these students: their own record, their class rows,
     * their documents, and their family's parents - including a parent since
     * removed, found through the family its "removed" row kept.
     *
     * @param  Builder<ActivityLog>  $query
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $students  a query selecting student_id / id
     */
    private function aboutStudents(Builder $query, Builder $students): void
    {
        // scope-exempt: a removed student still holds their family.
        $families = Student::withTrashed()->select('family_id')->whereNotNull('family_id')->whereIn('id', $students);

        $query->where(fn (Builder $q) => $q->where('subject_type', 'Student')->whereIn('subject_id', $students))
            ->orWhere(fn (Builder $q) => $q->where('subject_type', 'Enrollment')
                ->whereIn('subject_id', Enrollment::query()->select('id')->whereIn('student_id', $students)))
            ->orWhere(fn (Builder $q) => $q->where('subject_type', 'StudentDocument')
                // scope-exempt: removed documents are history too.
                ->whereIn('subject_id', StudentDocument::withTrashed()->select('id')->whereIn('student_id', $students)))
            ->orWhere(fn (Builder $q) => $q->where('subject_type', 'Guardian')->where(fn (Builder $g) => $g
                ->whereIn('subject_id', Guardian::query()->select('id')->whereIn('family_id', $families))
                ->orWhereIn('subject_id', fn (QueryBuilder $removed) => $removed->from('activity_logs')
                    ->select('subject_id')
                    ->where('subject_type', 'Guardian')
                    ->where('action', ActivityLog::DELETED)
                    ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(changed_fields, '$.family_id.from'))"), $families->toBase()))));
    }

    /**
     * Narrow to one screen. COALESCE keeps "Other" honest for rows with no
     * page or method: NOT (NULL IN ...) would drop them.
     *
     * @param  Builder<ActivityLog>  $query
     */
    private function onScreen(Builder $query, string $screen): void
    {
        $page = DB::raw("COALESCE(page, '')");
        $method = DB::raw("COALESCE(method, '')");

        $match = fn (string $key) => function (Builder $q) use ($key, $page, $method) {
            match ($key) {
                'bulk' => $q->whereIn($page, self::BULK_PAGES),
                'edit' => $q->whereIn($page, self::EDIT_PAGES),
                'quick' => $q->where($method, 'saveQuickEdit'),
                'parents' => $q->whereIn($page, self::PARENT_PAGES)->orWhere($page, 'like', 'Parents · %'),
                'incomplete' => $q->whereIn($page, self::INCOMPLETE_PAGES),
                'import' => $q->whereIn($page, self::IMPORT_PAGES)
                    ->orWhere(fn (Builder $l) => $l->whereIn($page, self::LEGACY_PAGES)->whereIn($method, self::IMPORT_METHODS)),
                default => $q->whereRaw('1 = 0'),
            };
        };

        if ($screen === 'other') {
            foreach (['bulk', 'edit', 'quick', 'parents', 'incomplete', 'import'] as $key) {
                $query->whereNot($match($key));
            }

            return;
        }

        if (array_key_exists($screen, $this->screens())) {
            $query->where($match($screen));
        }
    }

    /** "VI / A" of this session on each student, as `change_log_class`. */
    private function attachClassLabels(Collection $students, ?int $sessionId): void
    {
        $labels = Enrollment::query()->with(['schoolClass', 'section'])
            ->where('academic_session_id', $sessionId)
            ->whereIn('student_id', $students->pluck('id'))
            ->get()
            ->mapWithKeys(fn (Enrollment $e) => [$e->student_id => $e->classLabel()]);

        $students->each(fn (Student $s) => $s->setAttribute('change_log_class', $labels->get($s->id)));
    }

    /**
     * Names for every id in these fields, one query per table.
     *
     * Read straight from the tables: removed lookups, classes and districts
     * still have to name an old value. scope-exempt: the ids come from this
     * school's own log rows.
     *
     * @param  Collection<string, mixed>  $fields
     * @return array<string, array<int, string>> table => id => name
     */
    private function namesFor(Collection $fields): array
    {
        $want = ['lookups' => [], 'school_classes' => [], 'sections' => [], 'districts' => [], 'fee_charts' => [], 'account_companies' => [], 'academic_sessions' => []];

        foreach ($fields as $field => $move) {
            $table = $this->tableFor((string) $field);

            if ($table === null) {
                continue;
            }

            foreach ([$move['from'] ?? null, $move['to'] ?? null] as $value) {
                if (is_numeric($value)) {
                    $want[$table][] = (int) $value;
                }
            }
        }

        $names = [];

        foreach ($want as $table => $ids) {
            $names[$table] = $ids === [] ? [] : DB::table($table)->whereIn('id', array_unique($ids))->pluck('name', 'id')->all();
        }

        return $names;
    }

    private function tableFor(string $field): ?string
    {
        return match (true) {
            in_array($field, self::LOOKUP_COLUMNS, true) => 'lookups',
            in_array($field, ['school_class_id', 'prev_class_id'], true) => 'school_classes',
            $field === 'section_id' => 'sections',
            str_ends_with($field, 'district_id') => 'districts',
            $field === 'fee_chart_id' => 'fee_charts',
            $field === 'account_company_id' => 'account_companies',
            $field === 'academic_session_id' => 'academic_sessions',
            default => null,
        };
    }

    /** @param  array<string, array<int, string>>  $names */
    private function value(string $field, mixed $value, array $names): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (($table = $this->tableFor($field)) !== null && is_numeric($value)) {
            return $names[$table][(int) $value] ?? '#'.$value;
        }

        if (str_starts_with($field, 'is_') || in_array($field, ['needs_transport', 'current_same_as_permanent'], true)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? __('Yes') : __('No');
        }

        if (in_array($field, self::DATE_COLUMNS, true)) {
            try {
                return Carbon::parse((string) $value)->format('d/m/Y');
            } catch (\Throwable) {
                return (string) $value;
            }
        }

        // Never a whole Aadhaar on a screen, the log included.
        if ($field === 'aadhaar') {
            $digits = preg_replace('/\D/', '', (string) $value) ?? '';

            return 'XXXX XXXX '.substr($digits, -4);
        }

        if ($field === 'photo_path') {
            return __('Photograph');
        }

        return (string) $value;
    }
}
