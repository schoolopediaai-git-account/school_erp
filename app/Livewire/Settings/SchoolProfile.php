<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\School;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * School basic details and logo.
 *
 * These fields are not decoration: the name, address, affiliation number and
 * logo print on every marksheet, transfer certificate, receipt and ID card. A
 * typo here is a typo on a legal document.
 */
class SchoolProfile extends Component
{
    use InteractsWithToasts, WithFileUploads;

    public School $school;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Deliberately not named upload(): WithFileUploads owns that name on $wire. */
    public $logo = null;

    public bool $confirmingLogoRemoval = false;

    /** So the message can say whether the logo went up too. */
    public bool $logoJustReplaced = false;

    public function mount(SchoolContext $context): void
    {
        abort_unless(auth()->check(), 403);

        $this->school = $context->school() ?? School::query()->firstOrFail();

        $this->form = $this->school->only([
            'name', 'code', 'board_code', 'affiliation_no', 'udise_code', 'email', 'phone',
            'website', 'principal_name', 'address', 'city', 'district', 'state', 'pin',
            'established_year',
        ]);
    }

    public function save(AcademicStructureService $structure): void
    {
        $this->validate([
            'form.name' => ['required', 'string', 'max:255'],
            'form.code' => ['nullable', 'string', 'max:30'],
            'form.board_code' => ['required', 'in:CBSE,ICSE,STATE,OTHER'],
            'form.affiliation_no' => ['nullable', 'string', 'max:50'],
            'form.udise_code' => ['nullable', 'digits:11'],
            'form.email' => ['nullable', 'email', 'max:255'],
            'form.phone' => ['nullable', 'string', 'max:20'],
            'form.website' => ['nullable', 'url', 'max:255'],
            'form.principal_name' => ['nullable', 'string', 'max:120'],
            'form.address' => ['nullable', 'string', 'max:500'],
            'form.city' => ['nullable', 'string', 'max:80'],
            'form.district' => ['nullable', 'string', 'max:80'],
            'form.state' => ['nullable', 'string', 'max:80'],
            'form.pin' => ['nullable', 'digits:6'],
            'form.established_year' => ['nullable', 'integer', 'min:1800', 'max:'.now()->year],
            'logo' => ['nullable', 'image', 'max:4096'],
        ], [
            'form.udise_code.digits' => __('A UDISE code is 11 digits.'),
            'form.established_year.max' => __('A school cannot have been established in the future.'),
            'logo.max' => __('The logo must be under 4 MB.'),
        ], [
            'form.name' => 'school name',
            'form.board_code' => 'board',
            'form.udise_code' => 'UDISE code',
            'form.pin' => 'PIN code',
        ]);

        $this->logoJustReplaced = $this->logo !== null;

        $structure->saveSchool($this->school, $this->form, $this->logo);

        $this->logo = null;
        $this->school->refresh();

        if ($this->logoJustReplaced) {
            // The sidebar and the sign-in screen live in the layout, and
            // Livewire never re-renders that on a component update - the logo
            // would sit unchanged there until the next page load. Navigating
            // is the honest way to make "it appears everywhere" true.
            session()->flash('status', __('School details and logo saved. The new logo is in use everywhere.'));

            $this->redirectRoute('settings.school', navigate: true);

            return;
        }

        $this->toast(__('School details saved.'));
    }

    public function removeLogo(AcademicStructureService $structure): void
    {
        $structure->removeLogo($this->school);

        $this->confirmingLogoRemoval = false;
        $this->school->refresh();

        session()->flash('status', __('Logo removed. The school initial is shown in its place.'));

        $this->redirectRoute('settings.school', navigate: true);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.settings.school-profile', [
            'boards' => ['CBSE' => __('CBSE'), 'ICSE' => __('ICSE / CISCE'), 'STATE' => __('State board'), 'OTHER' => __('Other')],
            'states' => array_combine(
                $s = ['Andhra Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Delhi', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Odisha', 'Punjab', 'Rajasthan', 'Tamil Nadu', 'Telangana', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal'],
                $s,
            ),
        ]);
    }
}
