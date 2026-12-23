<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\IdCardSetting;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Barcode\Code128;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\IdCardLayout;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Identity cards (M14-05): the school's card design for students and for
 * staff, and the cards themselves - one person's, a class's or section's, or
 * the staff's.
 *
 * A card needs a photograph: a card with no face is not a card (TASKS, the
 * photo rule). Anyone without one is left out of the print and named, so the
 * office can add the photo and print them after.
 */
class IdCardService
{
    public const DISK = 'local';

    /** Card print formats: a sheet of A4 to cut, or one card a page for a card printer. */
    public const SHEET = 'sheet';

    public const CARD = 'card';

    /** Cards on one A4 sheet: three across, three down. */
    public const PER_SHEET = 9;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
    ) {}

    // ============================================================ design

    /** @return array{accent: string, fields: list<string>, validity: string, signatory: string, signature: ?string} */
    public function settings(string $type): array
    {
        $row = IdCardSetting::query()->where('type', $this->type($type))->first();

        return IdCardLayout::normalise($type, $row?->settings);
    }

    /** @param array<string, mixed> $settings */
    public function save(string $type, array $settings): array
    {
        $type = $this->type($type);
        $current = $this->settings($type);

        // The signature is only ever the file already stored for this design.
        $clean = IdCardLayout::normalise($type, ['signature' => $current['signature']] + $settings);
        $clean['signature'] = $current['signature'];

        IdCardSetting::query()->updateOrCreate(['type' => $type], ['settings' => $clean]);

        return $clean;
    }

    /** A scanned signature for the card's foot: a PNG, no bigger than it needs, kept privately. */
    public function storeSignature(string $type, UploadedFile $file): array
    {
        $type = $this->type($type);

        if (! str_starts_with((string) $file->getMimeType(), 'image/')) {
            throw DomainRefusal::forField('signature', __('Upload the signature as a picture — PNG or JPG.'));
        }

        try {
            $png = app(ImageManager::class)->read($file->getRealPath())->scaleDown(400, 140)->toPng();
        } catch (Throwable) {
            throw DomainRefusal::forField('signature', __('That picture could not be read. Try a PNG or JPG.'));
        }

        $path = 'id-cards/signatures/'.strtolower($type).'-'.Str::random(20).'.png';
        Storage::disk(self::DISK)->put($path, (string) $png);

        $settings = $this->settings($type);
        $old = $settings['signature'];
        $settings['signature'] = $path;
        IdCardSetting::query()->updateOrCreate(['type' => $type], ['settings' => $settings]);

        if ($old) {
            Storage::disk(self::DISK)->delete($old);
        }

        return $settings;
    }

    public function removeSignature(string $type): array
    {
        $type = $this->type($type);
        $settings = $this->settings($type);

        if ($settings['signature']) {
            Storage::disk(self::DISK)->delete($settings['signature']);
            $settings['signature'] = null;
            IdCardSetting::query()->updateOrCreate(['type' => $type], ['settings' => $settings]);
        }

        return $settings;
    }

    // ============================================================ students

    /**
     * The cards of a class, or of one section of it, in section and roll
     * order - and who is left out for want of a photograph.
     *
     * @return array{cards: list<array<string, mixed>>, missing: Collection<int, Student>}
     */
    public function studentsOfClass(int $classId, ?int $sectionId = null, ?User $for = null): array
    {
        return $this->studentCards($this->classEnrollments($classId, $sectionId, $for));
    }

    /**
     * Who in a class would get a card, and who has no photograph - without
     * drawing any card, for a screen that only needs the counts.
     *
     * @return array{ready: Collection<int, Student>, missing: Collection<int, Student>}
     */
    public function rosterOfClass(int $classId, ?int $sectionId = null, ?User $for = null): array
    {
        [$ready, $missing] = $this->classEnrollments($classId, $sectionId, $for)
            ->map(fn (Enrollment $e) => $e->student)
            ->partition(fn (Student $s) => $this->hasPhoto($s->photo));

        return ['ready' => $ready->values(), 'missing' => $missing->values()];
    }

    /**
     * Given a person, only the sections of the class they teach.
     *
     * @return Collection<int, Enrollment> in section and roll order
     */
    private function classEnrollments(int $classId, ?int $sectionId, ?User $for = null): Collection
    {
        return Enrollment::query()
            ->when($for, fn ($q) => app(TeachingScope::class)->onEnrollments($q, $for))
            ->with(['student.photo', 'student.father', 'student.mother', 'student.guardians', 'schoolClass', 'section'])
            ->where('academic_session_id', $this->context->sessionId())
            ->where('school_class_id', $classId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->where('status', 'ACTIVE')
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [$e->section?->name ?? '', (int) ($e->roll_no ?? PHP_INT_MAX), $e->student->first_name])
            ->values();
    }

    /** @return array{cards: list<array<string, mixed>>, missing: Collection<int, Student>} */
    public function student(Student $student): array
    {
        $enrollment = Enrollment::query()
            ->with(['student.photo', 'student.father', 'student.mother', 'student.guardians', 'schoolClass', 'section'])
            ->where('academic_session_id', $this->context->sessionId())
            ->where('student_id', $student->id)
            ->first();

        if (! $enrollment) {
            throw new DomainRefusal(__(':name has no class this session, so there is nothing to put on a card.', ['name' => $student->fullName()]));
        }

        return $this->studentCards(collect([$enrollment]));
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array{cards: list<array<string, mixed>>, missing: Collection<int, Student>}
     */
    private function studentCards(Collection $enrollments): array
    {
        $settings = $this->settings(IdCardSetting::STUDENT);
        $labels = IdCardLayout::fieldLabels(IdCardSetting::STUDENT);
        $cards = [];
        $missing = collect();

        foreach ($enrollments as $enrollment) {
            $student = $enrollment->student;
            $photo = $student->photo ? PrintImage::png($student->photo->disk, $student->photo->path, 360) : null;

            if (! $photo) {
                $missing->push($student);

                continue;
            }

            $class = $enrollment->schoolClass?->name.($enrollment->section ? ' — '.$enrollment->section->name : '');
            $primary = $student->guardians->firstWhere('is_primary_contact', true) ?? $student->father ?? $student->mother;

            $value = fn (string $field) => match ($field) {
                'class' => $class,
                'roll' => $enrollment->roll_no,
                'admission_no', IdCardLayout::BARCODE => $student->admission_no,
                'dob' => $student->dob?->format('d/m/Y'),
                'blood_group' => $this->catalogue->label($student->blood_group_id),
                'father' => $student->father?->name,
                'mother' => $student->mother?->name,
                'phone' => $primary?->mobile ?: $student->emergency_mobile,
                'address' => collect([$student->permanent_address, $student->permanent_city])->filter()->implode(', '),
                'house' => $enrollment->house_id ? $this->catalogue->label($enrollment->house_id) : null,
                default => null,
            };

            $cards[] = [
                'id' => $student->id,
                'name' => $student->fullName(),
                // Under the name, when the design prints the class at all.
                'subtitle' => in_array('class', $settings['fields'], true) ? $class : null,
                'photo' => $photo,
                'lines' => $this->lines($settings['fields'], $labels, $value, skip: ['class']),
            ];
        }

        return ['cards' => $cards, 'missing' => $missing];
    }

    // ============================================================== staff

    /**
     * The cards of everyone on the staff roll, or of one department.
     *
     * @return array{cards: list<array<string, mixed>>, missing: Collection<int, Staff>}
     */
    public function staffOf(?int $departmentId = null): array
    {
        return $this->staffCards($this->activeStaff($departmentId));
    }

    /** @return array{ready: Collection<int, Staff>, missing: Collection<int, Staff>} */
    public function rosterOfStaff(?int $departmentId = null): array
    {
        [$ready, $missing] = $this->activeStaff($departmentId)->partition(fn (Staff $m) => $this->hasPhoto($m->photo));

        return ['ready' => $ready->values(), 'missing' => $missing->values()];
    }

    /** @return Collection<int, Staff> */
    private function activeStaff(?int $departmentId): Collection
    {
        return Staff::query()
            ->with('photo')
            ->active()
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
    }

    /** @return array{cards: list<array<string, mixed>>, missing: Collection<int, Staff>} */
    public function staffMember(Staff $staff): array
    {
        return $this->staffCards(collect([$staff->loadMissing('photo')]));
    }

    /**
     * @param  Collection<int, Staff>  $staff
     * @return array{cards: list<array<string, mixed>>, missing: Collection<int, Staff>}
     */
    private function staffCards(Collection $staff): array
    {
        $settings = $this->settings(IdCardSetting::STAFF);
        $labels = IdCardLayout::fieldLabels(IdCardSetting::STAFF);
        $cards = [];
        $missing = collect();

        foreach ($staff as $member) {
            $photo = $member->photo ? PrintImage::png($member->photo->disk, $member->photo->path, 360) : null;

            if (! $photo) {
                $missing->push($member);

                continue;
            }

            $designation = $this->catalogue->label($member->designation_id);

            $value = fn (string $field) => match ($field) {
                'designation' => $designation,
                'department' => $this->catalogue->label($member->department_id),
                'employee_code', IdCardLayout::BARCODE => $member->employee_code,
                'dob' => $member->dob?->format('d/m/Y'),
                'blood_group' => $this->catalogue->label($member->blood_group_id),
                'phone' => $member->mobile,
                'emergency' => $member->emergency_mobile,
                'joined_on' => $member->joined_on?->format('d/m/Y'),
                'address' => collect([$member->current_address, $member->current_city])->filter()->implode(', '),
                default => null,
            };

            $cards[] = [
                'id' => $member->id,
                'name' => $member->fullName(),
                'subtitle' => in_array('designation', $settings['fields'], true) ? $designation : null,
                'photo' => $photo,
                'lines' => $this->lines($settings['fields'], $labels, $value, skip: ['designation']),
            ];
        }

        return ['cards' => $cards, 'missing' => $missing];
    }

    // ============================================================== print

    /**
     * What every card of this kind shares: the school at the top, the colour,
     * the validity line and the signature at the foot.
     *
     * @return array<string, mixed>
     */
    public function frame(string $type): array
    {
        $type = $this->type($type);
        $settings = $this->settings($type);
        $school = $this->context->school();
        $letterhead = Letterhead::for($school);

        $validity = $settings['validity'] !== ''
            ? $settings['validity']
            : ($type === IdCardSetting::STUDENT && $this->context->session() ? __('Session :s', ['s' => $this->context->session()->name]) : '');

        return [
            'type' => $type,
            'title' => $type === IdCardSetting::STAFF ? __('Staff identity card') : __('Student identity card'),
            'school' => $letterhead['name'],
            // The first line of the school's address, as the letterhead writes it.
            'place' => $letterhead['lines'][0] ?? '',
            'logo' => $letterhead['logo'],
            'accent' => $settings['accent'],
            'validity' => $validity,
            'signatory' => $settings['signatory'],
            'signature' => PrintImage::png(self::DISK, $settings['signature'], 400),
            // The school's chosen text sizes, and what follows from them.
            'detail_size' => (float) $settings['detail_size'],
            'name_size' => (float) $settings['name_size'],
            'line_height' => IdCardLayout::lineHeight((float) $settings['detail_size']),
            'barcode_height' => IdCardLayout::barcodeHeight((float) $settings['detail_size']),
            'label_width' => IdCardLayout::labelWidth((float) $settings['detail_size']),
            'value_chars' => IdCardLayout::valueChars((float) $settings['detail_size']),
            // A value has its own box beside the label, so one too long for it
            // is cut at the edge rather than wrapping out of sight.
            'value_width' => round(48 - IdCardLayout::labelWidth((float) $settings['detail_size']), 1),
            'name_chars' => (int) floor(28 * IdCardLayout::DEFAULT_NAME_SIZE / (float) $settings['name_size']),
        ];
    }

    /**
     * The PDF: a sheet of A4 with nine cards to cut, or one card a page for a
     * card printer.
     *
     * @param  list<array<string, mixed>>  $cards
     */
    public function pdf(string $type, array $cards, string $format = self::SHEET): \Barryvdh\DomPDF\PDF
    {
        $format = $format === self::CARD ? self::CARD : self::SHEET;
        $mm = fn (float $v) => $v * 72 / 25.4;

        $pdf = Pdf::loadView('pdf.id-cards', [
            'cards' => $cards,
            'frame' => $this->frame($type),
            'format' => $format,
        ]);

        return $format === self::CARD
            ? $pdf->setPaper([0, 0, $mm(IdCardLayout::WIDTH_MM), $mm(IdCardLayout::HEIGHT_MM)])
            : $pdf->setPaper('a4', 'portrait');
    }

    // ============================================================ internals

    /**
     * The detail lines under the name, in the design's order, leaving out
     * what is empty and what is already printed as the subtitle. The barcode
     * is a line of its own shape: the picture, its width on the card and the
     * number printed under it.
     *
     * @param  list<string>  $fields
     * @param  array<string, string>  $labels
     * @param  list<string>  $skip
     * @return list<array{0: string, 1: string}|array{barcode: string, text: string, width: float}>
     */
    private function lines(array $fields, array $labels, callable $value, array $skip = []): array
    {
        $out = [];

        foreach ($fields as $field) {
            if (in_array($field, $skip, true)) {
                continue;
            }

            $v = trim((string) $value($field));

            if ($v === '') {
                continue;
            }

            if ($field === IdCardLayout::BARCODE) {
                if ($barcode = $this->barcode($v)) {
                    $out[] = $barcode;
                }

                continue;
            }

            $out[] = [$labels[$field], $v];
        }

        return $out;
    }

    /**
     * A Code 128 of the number, sized for the card: 0.33 mm a module where
     * it fits, narrower for a long number, never wider than the card's 48 mm.
     * Null for a number Code 128 cannot hold (not plain ASCII).
     *
     * @return array{barcode: string, text: string, width: float}|null
     */
    private function barcode(string $number): ?array
    {
        $modules = Code128::width($number);
        // Three pixels a module: crisp bars once the printer scales the picture.
        $png = Code128::png($number, 3, 90);

        if ($modules === null || $png === null) {
            return null;
        }

        return [
            'barcode' => $png,
            'text' => $number,
            'width' => round(min(IdCardLayout::BARCODE_MAX_MM, $modules * IdCardLayout::BARCODE_MODULE_MM), 2),
        ];
    }

    /** A stored photograph that is really there. */
    private function hasPhoto(mixed $document): bool
    {
        return $document !== null && $document->path && Storage::disk($document->disk ?: self::DISK)->exists($document->path);
    }

    private function type(string $type): string
    {
        return $type === IdCardSetting::STAFF ? IdCardSetting::STAFF : IdCardSetting::STUDENT;
    }
}
