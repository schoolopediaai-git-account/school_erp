<?php

namespace Insidedigit\ErpLicence\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Insidedigit\ErpLicence\Http\LicenceAdminSession;
use Insidedigit\ErpLicence\Http\Requests\AccessSignInRequest;
use Insidedigit\ErpLicence\Http\Requests\UploadLicenceRequest;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseFileRefusal;
use Throwable;

/**
 * /licence - the one public page while the licence is not active, and the
 * licence administrator's page at any time:
 *
 *   GET  /licence           status, whom to call, the access sign-in; for a
 *                           signed-in licence administrator the installation
 *                           key and the licence file upload
 *   POST /licence/sign-in   Access ID + Access code (5 a minute per IP)
 *   POST /licence/sign-out
 *   POST /licence/upload    the licence file, licence administrator only
 *   POST /licence/check     "Check again", for a file with online checks
 *   POST /licence/refresh   the License Admin's signed "check now" ping:
 *                           no session, no CSRF, 6 a minute per IP; only
 *                           marks the next request's check due (204)
 *
 * The key is never on the page for a visitor who has not signed in: an
 * unlicensed copy of the ERP must not hand out a key to whoever finds it.
 */
class LicenceController extends Controller
{
    public function show(Request $request, License $license): View
    {
        $admin = new LicenceAdminSession($request->session());
        $accessId = $admin->accessId();

        return view('erp-licence::page', [
            'state' => $license->current(),
            'accessId' => $accessId,
            'key' => $accessId !== null ? $license->installationKey() : null,
            'timedOut' => $admin->timedOut,
            'hasLicence' => $license->isActivated(),
            'loginUrl' => Route::has('login') ? route('login') : url('/'),
        ]);
    }

    public function signIn(AccessSignInRequest $request, License $license): RedirectResponse
    {
        $accessId = (string) $request->validated('access_id');

        if (! $license->acceptsAccess($accessId, (string) $request->validated('access_code'))) {
            Log::notice('Licence administrator sign-in refused', ['access_id' => mb_substr($accessId, 0, 64), 'ip' => $request->ip()]);

            return back()
                ->withErrors(['access' => __('Those details are not right. Check the Access ID and code you received from Schoolopedia.')])
                ->onlyInput('access_id');
        }

        (new LicenceAdminSession($request->session()))->start(strtoupper((string) preg_replace('/\s+/', '', $accessId)));
        Log::info('Licence administrator signed in', ['ip' => $request->ip()]);

        return redirect()->route('licence.show');
    }

    public function signOut(Request $request): RedirectResponse
    {
        (new LicenceAdminSession($request->session()))->end();

        return redirect()->route('licence.show')->with('licence_status', __('You have signed out as licence administrator.'));
    }

    public function upload(UploadLicenceRequest $request, License $license): RedirectResponse
    {
        $admin = new LicenceAdminSession($request->session());

        if ($admin->accessId() === null) {
            return redirect()->route('licence.show')
                ->withErrors(['access' => __('Your licence administrator session has ended. Sign in again to upload the licence file.')]);
        }

        $file = $request->file('licence_file');
        $contents = $file && ! is_array($file) ? (string) file_get_contents($file->getRealPath()) : '';

        try {
            $payload = $license->install($contents);
        } catch (LicenseFileRefusal $refusal) {
            return redirect()->route('licence.show')->withErrors(['licence_file' => $refusal->getMessage()]);
        }

        $school = is_string($payload['school'] ?? null) ? $payload['school'] : __('this school');

        // A brand-new install: the file names the school's first
        // administrator. The licence is installed whatever happens here; a
        // failure keeps the licence administrator signed in to upload again.
        try {
            $firstAdmin = $license->bootstrapFirstAdmin($payload);
        } catch (Throwable $e) {
            Log::error('First administrator could not be created from the licence file', ['exception' => $e]);

            return redirect()->route('licence.show')->withErrors(['licence_file' => __('The licence is active, but the school’s first administrator could not be created. Upload the licence file again. If this keeps happening, contact Schoolopedia.')]);
        }

        // Done: the licence administrator's work ends with the upload, and
        // the school's staff take over at the ordinary sign-in.
        $admin->end();

        $message = $firstAdmin
            ? __('Licence activated for :school. Sign in with the login details Schoolopedia sent you.', ['school' => $school])
            : __('Licence activated for :school until :date. Staff can now sign in.', [
                'school' => $school,
                'date' => date('d/m/Y', (int) strtotime((string) $payload['valid_until'])),
            ]);

        return redirect()->to(Route::has('login') ? route('login') : url('/'))->with('status', $message);
    }

    /**
     * The License Admin changed something its answer says (a module, the
     * status, the dates, the student limit) and asks this school to check
     * now. Never calls the licence server here - the next request does
     * (License::acceptRefreshPing) - so a ping cannot be turned into a flood
     * of calls. Works while the licence is blocked or expired: that is
     * exactly when an unblock or a renewal has to land.
     */
    public function refresh(Request $request, License $license): Response
    {
        if (! $license->acceptRefreshPing($request->input('ts'), $request->input('signature'))) {
            Log::notice('Licence refresh ping ignored: signature or time not right', ['ip' => $request->ip()]);

            return response()->noContent(403);
        }

        Log::info('Licence refresh ping taken: the next request asks the licence server', ['ip' => $request->ip()]);

        return response()->noContent();
    }

    public function check(License $license): RedirectResponse
    {
        $saved = $license->checkNow();

        return redirect()->route('licence.show')->with('licence_status', $license->current()->isAllowed()
            ? __('The licence is active again. Staff can sign in.')
            : ($saved
                ? __('The licence server was asked just now. It says the licence is still not active.')
                // Not lastError(): it names the server and the network
                // failure, which is not for a public page.
                : __('The licence server could not be reached. Try again in a few minutes.')));
    }
}
