<?php

namespace App\Livewire\Attendance;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\StaffLocationSetting;
use App\Services\StaffFace\FaceDeskService;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Staff -> Face attendance desks (staff-face-desk-contract.md 5): the Face
 * Desk computers that asked to take staff attendance, each with Approve and
 * Stop, and the ACTIVE staff who still have no face registered on Face Desk.
 *
 * The address, the route name (attendance.face-qr) and the tick
 * (attendance.face.qr) are the old Face attendance QR page's, so roles keep
 * what they were given. Thin (ADR-002): every rule is FaceDeskService's.
 * The route's `can:` guards the page; #[Can] every click on it.
 */
class FaceAttendanceQr extends Component
{
    use InteractsWithToasts;

    public const ABILITY = 'attendance.face.qr';

    /** The desk the Stop box is asking about. */
    public ?int $confirmingStop = null;

    public function mount(): void
    {
        $this->authorize(self::ABILITY);
    }

    #[Can(self::ABILITY)]
    public function approve(int $deskId, FaceDeskService $desks): void
    {
        $desk = $desks->desk($deskId);
        if ($desk === null) {
            $this->toastError(__('That desk is no longer there. The list has been refreshed.'));

            return;
        }

        try {
            $desks->approve($desk, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':name can take face attendance now.', ['name' => $desk->name ?? __('The desk')]));
    }

    public function askStop(int $deskId): void
    {
        $this->confirmingStop = $deskId;
    }

    public function cancelStop(): void
    {
        $this->confirmingStop = null;
    }

    #[Can(self::ABILITY)]
    public function stop(FaceDeskService $desks): void
    {
        $desk = $this->confirmingStop ? $desks->desk($this->confirmingStop) : null;
        $this->confirmingStop = null;

        if ($desk === null || $desk->stopped_at !== null) {
            $this->toastError(__('That desk is already stopped.'));

            return;
        }

        $desks->stop($desk, (int) auth()->id());

        $this->toast(__(':name is stopped. It cannot take attendance until it asks again and is approved.', ['name' => $desk->name ?? __('The desk')]));
    }

    #[Layout('components.layouts.app')]
    public function render(FaceDeskService $desks)
    {
        $list = $desks->desks();
        $setting = StaffLocationSetting::current();

        return view('livewire.attendance.face-attendance-qr', [
            'desks' => $list,
            'toRegister' => $desks->staffToRegister(),
            'faceOn' => $setting->usesFace(),
            'switchedOn' => (bool) $setting->is_enabled,
            'confirmDesk' => $this->confirmingStop ? $list->firstWhere('id', $this->confirmingStop) : null,
        ])->title(__('Face attendance desks'));
    }
}
