<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Family;
use App\Services\StudentService;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Parents, one row per family (Parent ID). Change a father's number or the
 * home address here and every brother and sister has it - nobody opens each
 * child's record for it.
 *
 * Thin (ADR-002): the rules are the student form's own (StudentRequest), and
 * the write is StudentService::updateFamily.
 */
class ParentList extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    /** What the parents' side of the family is: the fields this page edits. */
    public const FIELDS = [
        'father_name', 'father_mobile', 'father_email', 'father_occupation', 'father_annual_income',
        'mother_name', 'mother_mobile', 'mother_email', 'mother_occupation',
        'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state_code', 'permanent_pin',
    ];

    #[Url]
    public string $search = '';

    #[Url]
    public int $perPage = 15;

    /** The family open in the side panel, in the URL so a link reopens it. */
    #[Url(as: 'parent')]
    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /**
     * Photographs chosen in the panel, keyed FATHER / MOTHER. Stored on save,
     * with the rest of the family's details.
     *
     * @var array<string, mixed>
     */
    public array $photos = [];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        if ($this->editingId) {
            $this->edit($this->editingId);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function edit(int $id): void
    {
        $family = Family::query()->with(['father', 'mother', 'students'])->find($id);

        if (! $family) {
            $this->closeEdit();

            return;
        }

        $child = $family->latestChild();

        $this->editingId = $family->id;
        $this->form = [
            'father_name' => $family->father?->name,
            'father_mobile' => $family->father?->mobile,
            'father_email' => $family->father?->email,
            'father_occupation' => $family->father?->occupation,
            'father_annual_income' => $family->father?->annual_income,
            'mother_name' => $family->mother?->name,
            'mother_mobile' => $family->mother?->mobile,
            'mother_email' => $family->mother?->email,
            'mother_occupation' => $family->mother?->occupation,
            // The home the children share, from the child admitted last.
            'permanent_address' => $child?->permanent_address,
            'permanent_city' => $child?->permanent_city,
            'permanent_district' => $child?->permanent_district,
            'permanent_state_code' => $child?->permanent_state_code,
            'permanent_pin' => $child?->permanent_pin,
        ];

        $this->resetValidation();
    }

    /** Take a parent's photograph off, straight away. */
    public function removePhoto(string $relationship, StudentService $students): void
    {
        abort_unless(in_array($relationship, ['FATHER', 'MOTHER'], true), 404);

        $family = Family::query()->findOrFail($this->editingId);

        try {
            $students->removeParentPhoto($family, $relationship);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        unset($this->photos[$relationship]);
        $this->toast(__('Photograph removed.'));
    }

    public function closeEdit(): void
    {
        $this->editingId = null;
        $this->form = [];
        $this->photos = [];
        $this->resetValidation();
    }

    public function save(StudentService $students): void
    {
        $family = Family::query()->findOrFail($this->editingId);

        $this->validate(
            $this->rules() + [
                'photos.FATHER' => ['nullable', 'image', 'max:4096'],
                'photos.MOTHER' => ['nullable', 'image', 'max:4096'],
            ],
            PrefixedRules::messages(StudentRequest::messagesFor()) + [
                'photos.*.image' => __('A photograph is an image — JPG, PNG or WebP.'),
                'photos.*.max' => __('The photograph must be under 4 MB.'),
            ],
            PrefixedRules::attributes(StudentRequest::rulesFor(), StudentRequest::attributeNames()),
        );

        try {
            $family = $students->updateFamily($family, array_intersect_key($this->form, array_flip(self::FIELDS)), auth()->id());

            foreach (['FATHER', 'MOTHER'] as $relationship) {
                if (! empty($this->photos[$relationship])) {
                    $students->setParentPhoto($family, $relationship, $this->photos[$relationship]);
                }
            }
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(trans_choice(
            '{1}Parent :code saved — their child has it now.|[2,*]Parent :code saved — all :count children have it now.',
            $family->students->count(),
            ['code' => $family->code, 'count' => $family->students->count()],
        ));

        $this->closeEdit();
    }

    /** The student form's rules for the fields this page edits. */
    private function rules(): array
    {
        $all = StudentRequest::rulesFor(null, 'form.');

        return collect(self::FIELDS)
            ->filter(fn (string $field) => isset($all[$field]))
            ->mapWithKeys(fn (string $field) => ["form.{$field}" => $all[$field]])
            ->all();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $term = trim($this->search);
        $digits = (string) preg_replace('/\D/', '', $term);

        $families = Family::query()
            ->whereHas('students')
            ->with([
                'father', 'mother',
                'students' => fn ($q) => $q->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])->orderBy('id'),
            ])
            ->when($term !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('code', 'like', "%{$term}%")
                ->orWhereHas('guardians', fn ($g) => $g
                    ->where('name', 'like', "%{$term}%")
                    ->when(strlen($digits) >= 4, fn ($g) => $g->orWhere('mobile', 'like', '%'.substr($digits, -10).'%')))
                ->orWhereHas('students', fn ($s) => $s->search($term))))
            ->orderByDesc('id')
            ->paginate($this->perPage);

        return view('livewire.parent-list', [
            'families' => $families,
            'editing' => $this->editingId ? Family::query()->with(['father', 'mother', 'students.currentEnrollment.schoolClass', 'students.currentEnrollment.section'])->find($this->editingId) : null,
            'states' => app(LookupCatalogue::class)->options('state'),
        ]);
    }
}
