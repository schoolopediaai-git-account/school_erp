<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\AdmissionDocumentRule;
use App\Models\AdmissionSetting;
use App\Models\SchoolClass;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admission control (M27-05): whether the school takes new applications, for
 * which session and classes, and until when. Read by the public page and form,
 * written on Admission settings.
 *
 * Closed means no new application starts and none is submitted. An applicant
 * who already has one can still open it, see its status and download the
 * acknowledgement.
 */
class AdmissionSettingsService
{
    private ?AdmissionSetting $setting = null;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly AdmissionDocumentRules $documents,
    ) {}

    /** The school's settings, or unsaved defaults: closed, no classes. */
    public function current(): AdmissionSetting
    {
        return $this->setting ??= AdmissionSetting::query()->with(['classes', 'academicSession'])->first()
            ?? new AdmissionSetting([
                'school_id' => $this->context->schoolId(),
                'academic_session_id' => $this->context->defaultSession()?->id,
                'is_open' => false,
            ]);
    }

    /** The session applicants are admitted into. */
    public function session(): ?AcademicSession
    {
        $setting = $this->current();

        return $setting->academicSession ?? $this->context->defaultSession();
    }

    /**
     * Whether a new application may be started or submitted today.
     */
    public function isAccepting(): bool
    {
        $setting = $this->current();

        if (! $setting->is_open || $this->session() === null || $this->openClassIds() === []) {
            return false;
        }

        return $setting->last_date === null || now()->startOfDay()->lte($setting->last_date);
    }

    /** Why not, in words for the public page. Null while accepting. */
    public function closedReason(): ?string
    {
        if ($this->isAccepting()) {
            return null;
        }

        $setting = $this->current();

        if ($setting->is_open && $setting->last_date !== null && now()->startOfDay()->gt($setting->last_date)) {
            return __('The last date for applications was :date.', ['date' => $setting->last_date->format('d/m/Y')]);
        }

        return __('Admissions are closed at the moment.');
    }

    /** @return Collection<int, SchoolClass> the classes open, in teaching order */
    public function openClasses(): Collection
    {
        $setting = $this->current();

        if (! $setting->exists) {
            return new Collection;
        }

        return $setting->classes->where('is_active', true)->sortBy([['sequence', 'asc'], ['code', 'asc']])->values();
    }

    /** @return list<int> */
    public function openClassIds(): array
    {
        return $this->openClasses()->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * @param  array{is_open: bool, academic_session_id: ?int, last_date: ?string, instructions: ?string, class_ids: list<int|string>}  $data
     */
    public function save(array $data, ?int $userId = null): AdmissionSetting
    {
        return DB::transaction(function () use ($data, $userId) {
            $setting = AdmissionSetting::query()->firstOrNew(['school_id' => $this->context->schoolId()]);

            $setting->fill([
                'is_open' => (bool) $data['is_open'],
                'academic_session_id' => $data['academic_session_id'] ?: null,
                'last_date' => $data['last_date'] ?: null,
                'instructions' => trim((string) ($data['instructions'] ?? '')) ?: null,
                'updated_by' => $userId,
            ])->save();

            $setting->classes()->sync(array_map('intval', $data['class_ids'] ?? []));

            $this->setting = null;

            return $setting->fresh(['classes', 'academicSession']);
        });
    }

    public function forget(): void
    {
        $this->setting = null;
        $this->documents->forget();
    }

    // ------------------------------------------------------------ documents

    /**
     * The Documents editor's rows: every active document type on the school's
     * list, those it has set up first in their order, then the rest as not
     * asked - a type added on Settings -> Lists appears here switched off.
     *
     * @return list<array{code: string, label: string, asked: bool, when: string, images_only: bool, note: string}>
     */
    public function documentRules(): array
    {
        $labels = $this->lookups->options('student_document_type');
        $settings = array_intersect_key($this->documents->settings(), $labels);
        $rows = [];

        foreach ($settings as $code => $spec) {
            $rows[] = [
                'code' => $code,
                'label' => $labels[$code],
                'asked' => $spec['asked'],
                'when' => $spec['when'],
                'images_only' => $spec['images_only'],
                'note' => (string) $spec['note'],
            ];
        }

        foreach (array_diff_key($labels, $settings) as $code => $label) {
            $rows[] = [
                'code' => $code,
                'label' => $label,
                'asked' => false,
                'when' => 'optional',
                'images_only' => AdmissionDocumentRules::isPhoto($code),
                'note' => '',
            ];
        }

        return $rows;
    }

    /**
     * Save the Documents editor, in the order given. The photographs stay
     * photo only whatever is sent; the student photograph stays asked and
     * required, because approval makes the student's photograph from it.
     *
     * @param  list<array{code: string, asked: bool, when: string, images_only: bool, note: ?string}>  $rows
     *
     * @throws DomainRefusal
     */
    public function saveDocumentRules(array $rows, ?int $userId = null): void
    {
        $types = [];

        foreach ($this->lookups->options('student_document_type') as $code => $label) {
            $types[$code] = (int) $this->lookups->id('student_document_type', $code);
        }

        foreach ($rows as $row) {
            if (! isset($types[$row['code']])) {
                throw DomainRefusal::forField('documents', __('That is not a document type on the school’s list.'));
            }

            if (! in_array($row['when'], AdmissionDocumentRules::REQUIREMENTS, true)) {
                throw DomainRefusal::forField('documents', __('Choose when each document is required.'));
            }

            if ($row['code'] === AdmissionDocumentRules::STUDENT_PHOTO && (! $row['asked'] || $row['when'] !== 'always')) {
                throw DomainRefusal::forField('documents', __('The student photograph is always asked for and always required: approving an application makes the student’s photograph from it.'));
            }
        }

        DB::transaction(function () use ($rows, $types, $userId) {
            foreach (array_values($rows) as $position => $row) {
                $note = trim((string) ($row['note'] ?? ''));

                AdmissionDocumentRule::query()->updateOrCreate(
                    ['school_id' => $this->context->schoolId(), 'document_type_id' => $types[$row['code']]],
                    [
                        'is_asked' => (bool) $row['asked'],
                        'requirement' => $row['when'],
                        'images_only' => AdmissionDocumentRules::isPhoto($row['code']) || (bool) $row['images_only'],
                        'note' => $note === '' ? null : $note,
                        'sort_order' => ($position + 1) * 10,
                        'updated_by' => $userId,
                    ],
                );
            }
        });

        $this->documents->forget();
    }
}
