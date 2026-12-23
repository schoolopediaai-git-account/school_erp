<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\StaffFace\FaceDeskService;
use App\Services\StaffFace\FaceMatcher;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Face Desk, the staff face attendance app on the office computer
 * (staff-face-desk-contract.md 4): /api/v1/face-desk/*.
 *
 * Thin (ADR-002): who asks comes from the token, the desk from the
 * X-Face-Desk header and that login; every rule is FaceDeskService's. The
 * abilities are checked by the service on every call (a tick taken away
 * stops the desk at the next face), and the errors are answered in the
 * contract's own shape (contract 3):
 *   403 {message, code: forbidden | desk_pending | desk_stopped}
 *   423 {message, code: face_off}
 *   422 {message, errors}
 */
class FaceDeskController extends Controller
{
    public const HEADER = 'X-Face-Desk';

    /** A desk key: a UUID v4 from the app, or anything of letters, digits and dashes. */
    private const KEY_PATTERN = '/^[A-Za-z0-9-]{8,64}$/';

    public function __construct(private readonly FaceDeskService $desk) {}

    /** POST device (contract 4.1): register or refresh this desk. */
    public function register(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);
            $data = $this->valid($request, [
                'desk_key' => ['required', 'string', 'regex:'.self::KEY_PATTERN],
                'name' => ['required', 'string', 'max:100'],
                'app_version' => ['nullable', 'string', 'max:20'],
            ]);

            if ($data['desk_key'] !== $this->deskKey($request)) {
                throw DomainRefusal::forField('desk_key', __('The desk key does not match the X-Face-Desk header.'));
            }

            $desk = $this->desk->register($user, $data['desk_key'], $data['name'], $data['app_version'] ?? null, $request->ip(), $request->userAgent());

            return $this->desk->deskAnswer($user, $desk);
        });
    }

    /** GET device (contract 4.2): this desk's state; the Waiting screen polls it. */
    public function show(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);

            return $this->desk->deskAnswer($user, $this->desk->current($user, $this->deskKey($request)));
        });
    }

    /** POST scan (contract 4.3): one face. */
    public function scan(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);
            $desk = $this->desk->guardDesk($user, $this->deskKey($request));
            $this->desk->guardFaceOn();

            // Any length up to the old model's: a print of the wrong size is
            // saved as refused ("out of date"), not turned away (contract 4.3).
            $data = $this->valid($request, [
                'embedding' => ['required', 'array', 'min:1', 'max:1024'],
                'embedding.*' => ['numeric'],
                'model_version' => ['required', 'string', 'max:40'],
                'photo' => ['nullable', 'string', 'max:200000', 'starts_with:data:image/jpeg;base64,'],
                'live_check' => ['nullable', 'boolean'],
                'blinks' => ['nullable', 'integer', 'min:0', 'max:50'],
                'spoof_score' => ['nullable', 'numeric', 'between:0,1'],
                'nonce' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
                // The phone app's position, checked with Both (FaceDeskService::outsideSchool).
                'latitude' => ['nullable', 'numeric', 'between:-90,90'],
                'longitude' => ['nullable', 'numeric', 'between:-180,180'],
                'accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            ]);

            return $this->desk->scan($user, $desk, $data, $request->ip(), $request->userAgent());
        });
    }

    /** POST check (contract 4.4): is this face registered? Nothing saved. */
    public function check(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);
            $this->desk->guardDesk($user, $this->deskKey($request));
            $this->desk->guardFaceOn();

            $data = $this->valid($request, [
                'embedding' => ['required', 'array', 'size:'.FaceMatcher::DIMS],
                'embedding.*' => ['numeric'],
                'model_version' => ['required', 'string', 'in:'.FaceMatcher::MODEL_VERSION],
            ], [
                'embedding.size' => __('This app is out of date. Update Face Desk.'),
                'model_version.in' => __('This app is out of date. Update Face Desk.'),
            ]);

            return ['ok' => true, 'registered' => $this->desk->isRegistered($data['embedding'])];
        });
    }

    /** GET today (contract 4.5): the counts and the names behind them. */
    public function today(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);
            $this->desk->guardDesk($user, $this->deskKey($request));
            $this->desk->guardFaceOn();

            return $this->desk->today($user);
        });
    }

    /** GET staff (contract 4.6): ACTIVE staff for Register faces. */
    public function staff(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);
            $this->desk->guardDesk($user, $this->deskKey($request), enrol: true);
            $this->desk->guardFaceOn();

            return ['data' => $this->desk->staffList()];
        });
    }

    /** POST enrol (contract 4.7): register or redo one staff member's face. */
    public function enrol(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $user = $this->user($request);
            $this->desk->guardDesk($user, $this->deskKey($request), enrol: true);
            $this->desk->guardFaceOn();

            $outOfDate = __('This app is out of date. Update Face Desk.');
            $threePhotos = __('Take the 3 photos of the face: straight, a little left and a little right.');
            $data = $this->valid($request, [
                'staff_id' => ['required', 'integer'],
                'embeddings' => ['required', 'array', 'size:'.FaceDeskService::ENROL_PRINTS],
                'embeddings.*' => ['required', 'array', 'size:'.FaceMatcher::DIMS],
                'embeddings.*.*' => ['numeric'],
                'model_version' => ['required', 'string', 'max:40'],
                'photo' => ['nullable', 'string', 'max:200000', 'starts_with:data:image/jpeg;base64,'],
                'live_check' => ['nullable', 'boolean'],
                'consent' => ['accepted'],
            ], [
                'consent.accepted' => __('Tick that the staff member agrees to have their face registered.'),
                'embeddings.size' => $threePhotos,
                'embeddings.*.size' => $outOfDate,
            ]);

            return $this->desk->enrol(
                $user,
                (int) $data['staff_id'],
                $data['embeddings'],
                (string) $data['model_version'],
                $data['photo'] ?? null,
                (bool) ($data['live_check'] ?? false),
            );
        });
    }

    /** DELETE enrol/{staff} (contract 4.8): remove the face and retire the Face ID. */
    public function remove(Request $request, int $staff): JsonResponse
    {
        return $this->answer(function () use ($request, $staff) {
            $user = $this->user($request);
            $this->desk->guardDesk($user, $this->deskKey($request), enrol: true);
            $this->desk->guardFaceOn();

            return $this->desk->remove($staff);
        });
    }

    // ------------------------------------------------------------ inside

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /** The desk key from the header; a missing or broken one is a 422. */
    private function deskKey(Request $request): string
    {
        $key = trim((string) $request->header(self::HEADER, ''));

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw DomainRefusal::forField('desk_key', __('The X-Face-Desk header is missing. Restart Face Desk.'));
        }

        return $key;
    }

    /**
     * Validated input, or a 422 with the first problem as the message.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    private function valid(Request $request, array $rules, array $messages = []): array
    {
        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            throw new HttpResponseException(response()->json([
                'message' => (string) $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422));
        }

        return $validator->validated();
    }

    /**
     * Run an action and answer it in the contract's shape.
     *
     * @param  Closure(): array<string, mixed>  $action
     */
    private function answer(Closure $action): JsonResponse
    {
        try {
            return response()->json($action());
        } catch (HttpResponseException $e) {
            // Bad input (valid()): answered here, not by the API's renderer.
            /** @var JsonResponse $response */
            $response = $e->getResponse();

            return $response;
        } catch (DomainRefusal $e) {
            return match ($e->kind) {
                FaceDeskService::KIND_FORBIDDEN, FaceDeskService::KIND_PENDING, FaceDeskService::KIND_STOPPED => response()->json(['message' => $e->getMessage(), 'code' => $e->kind], 403),
                FaceDeskService::KIND_FACE_OFF => response()->json(['message' => $e->getMessage(), 'code' => $e->kind], 423),
                default => response()->json([
                    'message' => $e->getMessage(),
                    'errors' => $e->field !== null ? [$e->field => [$e->getMessage()]] : (object) [],
                ], 422),
            };
        }
    }
}
