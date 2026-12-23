<?php

namespace App\Livewire\Account;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\User;
use App\Services\AccountProfileService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * My profile - every signed-in person's own name, mobile, photograph and
 * password. No ability: being signed in is the permission, and the subject is
 * always auth()->user(), never an id from the request.
 *
 * Holds the form and calls AccountProfileService; where each field is kept
 * (staff record, guardian row or the login itself) is the service's answer.
 */
class MyProfile extends Component
{
    use InteractsWithToasts, WithFileUploads;

    /** @var array<string, string|null> */
    public array $form = [];

    /** The photograph being chosen. Deliberately not named upload() (WithFileUploads). */
    public ?TemporaryUploadedFile $photo = null;

    /** @var array{current_password: string, password: string, password_confirmation: string} */
    public array $passwords = ['current_password' => '', 'password' => '', 'password_confirmation' => ''];

    public bool $confirmingPhotoRemoval = false;

    public function mount(AccountProfileService $profiles): void
    {
        abort_unless(auth()->check(), 403);

        $this->loadForm($profiles);
    }

    private function loadForm(AccountProfileService $profiles): void
    {
        $details = $profiles->details($this->user());

        $this->form = $details['kind'] === AccountProfileService::KIND_STAFF
            ? [
                'first_name' => $details['first_name'],
                'middle_name' => $details['middle_name'],
                'last_name' => $details['last_name'],
                'mobile' => $details['mobile'],
            ]
            : ['name' => $details['name'], 'mobile' => $details['mobile']];
    }

    public function save(AccountProfileService $profiles): void
    {
        $kind = $profiles->kind($this->user());

        $validated = $this->validate(
            UpdateProfileRequest::rulesFor($kind, 'form.'),
            UpdateProfileRequest::messagesFor('form.'),
        );

        try {
            $profiles->update($this->user(), $validated['form']);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        // The name is in the top bar's menu, which a component update never
        // re-renders: reloading the page is the honest way to show it there.
        session()->flash('status', __('Your details are saved.'));
        $this->redirectRoute('profile', navigate: true);
    }

    public function savePhoto(AccountProfileService $profiles): void
    {
        $this->validate(
            ['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']],
            [
                'photo.required' => __('Choose a photo first.'),
                'photo.image' => __('A photo must be a picture — JPG, PNG or WebP.'),
                'photo.mimes' => __('A photo must be a picture — JPG, PNG or WebP.'),
                'photo.max' => __('The photo must be smaller than 4 MB.'),
            ],
        );

        if ($this->photo === null) {
            return;
        }

        try {
            $profiles->setPhoto($this->user(), $this->photo);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->photo = null;
        session()->flash('status', __('Your new photo is saved.'));
        $this->redirectRoute('profile', navigate: true);
    }

    /** A photo is checked the moment it is chosen, so a wrong file is said at once. */
    public function updatedPhoto(): void
    {
        $this->validateOnly('photo', ['photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']], [
            'photo.image' => __('A photo must be a picture — JPG, PNG or WebP.'),
            'photo.mimes' => __('A photo must be a picture — JPG, PNG or WebP.'),
            'photo.max' => __('The photo must be smaller than 4 MB.'),
        ]);
    }

    public function discardPhoto(): void
    {
        $this->photo = null;
        $this->resetErrorBag('photo');
    }

    public function removePhoto(AccountProfileService $profiles): void
    {
        $profiles->removePhoto($this->user());

        $this->confirmingPhotoRemoval = false;
        session()->flash('status', __('Your photo is removed.'));
        $this->redirectRoute('profile', navigate: true);
    }

    public function changePassword(AccountProfileService $profiles): void
    {
        $this->validate(
            ChangePasswordRequest::rulesFor('passwords.'),
            ChangePasswordRequest::messagesFor('passwords.'),
            ['passwords.current_password' => __('current password'), 'passwords.password' => __('new password')],
        );

        try {
            $profiles->changePassword(
                $this->user(),
                $this->passwords['current_password'],
                $this->passwords['password'],
                keepSessionId: session()->getId(),
            );
        } catch (DomainRefusal $refusal) {
            $this->addError('passwords.'.($refusal->field ?? 'current_password'), $refusal->getMessage());

            return;
        }

        $this->passwords = ['current_password' => '', 'password' => '', 'password_confirmation' => ''];
        $this->toast(__('Password changed. You stay signed in here; every other computer and phone is signed out.'));
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    #[Layout('components.layouts.app')]
    public function render(): View
    {
        $profiles = app(AccountProfileService::class);

        return view('livewire.account.my-profile', [
            'details' => $profiles->details($this->user()),
            'photoUrl' => $profiles->photoUrl($this->user()),
        ])->layoutData(['breadcrumb' => __('My profile')]); // not a menu page, so the top bar can't find it there
    }
}
