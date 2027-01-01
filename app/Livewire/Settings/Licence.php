<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Support\License\LicenseModules;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Artisan;
use Insidedigit\ErpLicence\Http\Requests\UploadLicenceRequest;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseFileRefusal;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Settings -> Licence: what the installed licence file says, the
 * installation key, and an upload for a renewed file - while the licence is
 * active. (While it is not, nobody can get here: /licence and its licence
 * administrator sign-in are the way back in.)
 *
 * The school cannot change the licence itself - only upload a file the
 * License Admin signed for this installation and web address (License::install,
 * the same checks as /licence). The key is shown for a renewal or a move to
 * a new web address; the address itself never is - it is sealed in the key.
 * "Check now" asks the licence server (every licence is checked online, on
 * every sign-in and now and then). Super admin's alone (settings.licence,
 * Abilities::SUPER_ADMIN_ONLY, owner 2026-12-07).
 */
class Licence extends Component
{
    use InteractsWithToasts, WithFileUploads;

    /** "Clear cache" is asking first (the app's own box, never a browser one). */
    public bool $confirmingClear = false;

    /** The renewed licence file being uploaded. */
    public ?TemporaryUploadedFile $licenceFile = null;

    public function mount(): void
    {
        $this->authorize('settings.licence');
    }

    public function install(License $license): void
    {
        $this->authorize('settings.licence');
        $this->validate(
            ['licenceFile' => UploadLicenceRequest::fileRules()],
            UploadLicenceRequest::fileMessages('licenceFile'),
        );

        $file = $this->licenceFile;

        try {
            $payload = $license->install($file === null ? '' : (string) file_get_contents($file->getRealPath()));
        } catch (LicenseFileRefusal $refusal) {
            $this->addError('licenceFile', $refusal->getMessage());

            return;
        }

        $this->reset('licenceFile');
        $this->toast(__('Licence activated for :school until :date.', [
            'school' => is_string($payload['school'] ?? null) ? $payload['school'] : __('this school'),
            'date' => date('d/m/Y', (int) strtotime((string) $payload['valid_until'])),
        ]));
    }

    public function checkNow(License $license): void
    {
        $this->authorize('settings.licence');

        if (! $license->onlineCheckEnabled()) {
            $this->toastInfo(__('There is no licence file for this web address, so there is nothing to ask.'));

            return;
        }

        if ($license->checkNow()) {
            $this->toast(__('The licence server was asked just now.'));

            return;
        }

        $this->toastError($license->lastError() ?? __('The licence server could not be reached. The last answer still stands.'));
    }

    /**
     * "Clear cache" (owner, 2026-11-16): `php artisan optimize:clear` for a
     * host with FTP only - compiled screens, cached config, routes and
     * events, and the app cache - so an update that does not show yet shows.
     *
     * `clear-compiled` is left out: it deletes bootstrap/cache's packages
     * and services files, and on a host where the app cannot write them back
     * the whole site stops. The app cache also holds the licence's "ask the
     * server again" flag, so it is set again: the next request re-confirms
     * the licence. Nothing in the database, no upload and no licence file is
     * touched; signed-in people stay signed in.
     */
    public function askClearCache(): void
    {
        $this->authorize('settings.licence');
        $this->confirmingClear = true;
    }

    public function cancelClearCache(): void
    {
        $this->confirmingClear = false;
    }

    public function clearCache(License $license): void
    {
        $this->authorize('settings.licence');
        $this->confirmingClear = false;

        try {
            Artisan::call('optimize:clear', ['--except' => 'compiled']);
        } catch (Throwable $e) {
            report($e);
            $this->toastError(__('The cache could not be cleared: :error', ['error' => $e->getMessage()]));

            return;
        }

        if ($license->onlineCheckEnabled()) {
            $license->markDue();
        }

        $this->toast(__('Cache cleared. Pages are made fresh from the files on the server.'));
    }

    #[Layout('components.layouts.app')]
    public function render(License $license): View
    {
        $state = $license->current();

        return view('livewire.settings.licence', [
            'state' => $state,
            'students' => $license->activeStudents(),
            'lastVerified' => $license->lastVerifiedAt(),
            'lastError' => $license->lastError(),
            'serverStatus' => self::serverStatus($license),
            'key' => $license->installationKey(),
            'version' => is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : null,
            'modules' => collect(LicenseModules::offered())->mapWithKeys(fn (string $code) => [$code => [
                'label' => self::moduleLabel($code),
                'on' => $state->hasModule($code),
            ]])->all(),
        ])->title(__('Licence'));
    }

    /** One line on the licence server: its last answer, or why there is none. */
    private static function serverStatus(License $license): string
    {
        if ($license->serverUrl() === null) {
            return __('No licence server is set');
        }

        if ($license->lastError() !== null) {
            return __('Could not be reached at the last check');
        }

        return match ($license->lastAnswerStatus()) {
            null => __('Not asked yet'),
            'ACTIVE' => __('Answered: licence active'),
            'EXPIRED' => __('Answered: licence ended'),
            'BLOCKED' => __('Answered: licence suspended'),
            'UNKNOWN_KEY' => __('Answered: licence not found'),
            'DOMAIN_MISMATCH' => __('Answered: not for this web address'),
            default => __('Answered: licence not active'),
        };
    }

    public static function moduleLabel(string $code): string
    {
        return match ($code) {
            'students' => __('Students'),
            'attendance' => __('Attendance'),
            'timetable' => __('Timetable'),
            'academics' => __('Academics'),
            'exams' => __('Examination'),
            'fees' => __('Fees'),
            'homework' => __('Homework'),
            'notices' => __('Notices'),
            'admissions' => __('Admissions'),
            'id_cards' => __('ID cards'),
            'certificates' => __('Certificates'),
            'reports' => __('Reports'),
            'staff' => __('Staff'),
            'leave' => __('Leave'),
            'mobile_app' => __('Mobile app'),
            'library' => __('Library'),
            'inventory' => __('Store'),
            'front_desk' => __('Front desk'),
            'accounts' => __('Accounts'),
            'payroll' => __('Payroll'),
            'chatbot' => __('School assistant'),
            'staff_chat' => __('Staff chat'),
            'smart_class' => __('Smart class'),
            'smart_elibrary' => __('Smart class – E-library'),
            'smart_games' => __('Smart class – Games'),
            'smart_quiz' => __('Smart class – Quiz'),
            'gallery' => __('Gallery'),
            default => $code,
        };
    }
}
