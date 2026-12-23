<?php

namespace App\Services;

use App\Models\StaffFaceDevice;
use App\Models\StaffFaceLinkAttempt;
use App\Models\StaffFaceScan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the office reads of staff face attendance (staff-face-kiosk-contract.md):
 * today's linked kiosk phones on Staff -> Face attendance QR, and the two
 * tabs of Reports -> Staff face attendance log - every face scan, and every
 * refused QR scan. Screen, print view and Excel all read from here, so they
 * can never disagree. Read-only.
 *
 * Dates stay inside the session open in the top bar, the same way the
 * location reports do (StaffLocationReportService does the date work).
 */
class StaffFaceReportService
{
    public const REPORTS = ['scans', 'refused'];

    public const RESULTS = ['accepted', 'ignored', 'refused'];

    /** More lines than this are too many for the print view. */
    public const PRINT_LIMIT = 3000;

    public function __construct(private readonly StaffLocationReportService $dates) {}

    // ------------------------------------------------------------ QR page

    /**
     * The kiosk phones linked on a day, the first linked first, stopped ones
     * too (they say when and by whom).
     *
     * @return Collection<int, StaffFaceDevice>
     */
    public function devicesOn(string $date): Collection
    {
        return StaffFaceDevice::query()
            ->with(['user:id,name', 'stoppedBy:id,name'])
            ->whereDate('valid_on', $date)
            ->orderBy('linked_at')->orderBy('id')
            ->get();
    }

    /** One of today's phones, or null when it is not today's or not this school's. */
    public function deviceToday(int $id): ?StaffFaceDevice
    {
        /** @var StaffFaceDevice|null $device */
        $device = StaffFaceDevice::query()->whereDate('valid_on', today()->toDateString())->find($id);

        return $device;
    }

    // ------------------------------------------------------------ filters

    /** @return array{0: string, 1: string} */
    public function sessionBounds(): array
    {
        return $this->dates->sessionBounds();
    }

    /** @return array{0: string, 1: string} */
    public function defaultRange(): array
    {
        return $this->dates->defaultRange();
    }

    /**
     * The filters as the report uses them: dates real and inside the session,
     * a known tab, a known result.
     *
     * @param  array<string, mixed>  $input
     * @return array{report: string, from: string, to: string, taker_id: ?int, result: string}
     */
    public function normalise(array $input): array
    {
        $dates = $this->dates->normalise(['from' => $input['from'] ?? '', 'to' => $input['to'] ?? '']);
        $taker = (int) ($input['taker_id'] ?? 0);
        $result = (string) ($input['result'] ?? '');

        return [
            'report' => in_array($input['report'] ?? null, self::REPORTS, true) ? (string) $input['report'] : 'scans',
            'from' => $dates['from'],
            'to' => $dates['to'],
            'taker_id' => $taker > 0 ? $taker : null,
            'result' => in_array($result, self::RESULTS, true) ? $result : '',
        ];
    }

    /**
     * Everybody who has taken face attendance or tried to start a kiosk.
     *
     * @return array<int, string>
     */
    public function takerOptions(): array
    {
        $ids = StaffFaceScan::query()->distinct()->pluck('user_id')
            ->merge(StaffFaceDevice::query()->distinct()->pluck('user_id'))
            ->merge(StaffFaceLinkAttempt::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))
            ->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return User::query()->whereIn('id', $ids)->orderBy('name')
            ->pluck('name', 'id')
            ->map(fn ($name) => (string) $name)
            ->all();
    }

    /** @param array{from: string, to: string, taker_id: ?int, result?: string} $filters */
    public function describe(array $filters): string
    {
        $text = Carbon::parse($filters['from'])->format('d/m/Y').' – '.Carbon::parse($filters['to'])->format('d/m/Y');
        if ($filters['taker_id']) {
            $text .= ' · '.__('Taken by :name', ['name' => $this->takerOptions()[$filters['taker_id']] ?? '']);
        }
        if (($filters['result'] ?? '') !== '') {
            $text .= ' · '.self::resultLabel($filters['result']);
        }

        return $text;
    }

    // ------------------------------------------------------------ Scans

    /**
     * Every face scan in the dates, any result, oldest first.
     *
     * @param  array{from: string, to: string, taker_id: ?int, result: string}  $filters
     * @return Builder<StaffFaceScan>
     */
    public function scansQuery(array $filters): Builder
    {
        return $this->scansBase($filters)
            ->with(['staff:id,first_name,middle_name,last_name,employee_code', 'user:id,name', 'profile:id,face_id'])
            ->when($filters['result'] !== '', fn (Builder $q) => $q->where('result', $filters['result']))
            ->orderBy('scanned_at')->orderBy('id');
    }

    /**
     * The figures above the scans: how many, and how many of each result.
     * The result filter is left out, so the figures always show the split.
     *
     * @param  array{from: string, to: string, taker_id: ?int}  $filters
     * @return array{scans: int, accepted: int, ignored: int, refused: int}
     */
    public function scanSummary(array $filters): array
    {
        $byResult = $this->scansBase($filters)
            ->selectRaw('result, COUNT(*) AS n')
            ->groupBy('result')
            ->pluck('n', 'result');

        return [
            'scans' => (int) $byResult->sum(),
            'accepted' => (int) ($byResult['accepted'] ?? 0),
            'ignored' => (int) ($byResult['ignored'] ?? 0),
            'refused' => (int) ($byResult['refused'] ?? 0),
        ];
    }

    /** One scan for the photo drawer, or null. */
    public function scan(int $id): ?StaffFaceScan
    {
        /** @var StaffFaceScan|null $scan */
        $scan = StaffFaceScan::query()
            ->with(['staff:id,first_name,middle_name,last_name,employee_code', 'user:id,name', 'profile:id,face_id'])
            ->find($id);

        return $scan;
    }

    // ------------------------------------------------------------ QR refused

    /**
     * Every refused QR scan (somebody tried to start a kiosk and was turned
     * down), oldest first.
     *
     * @param  array{from: string, to: string, taker_id: ?int}  $filters
     * @return Builder<StaffFaceLinkAttempt>
     */
    public function refusedQuery(array $filters): Builder
    {
        return StaffFaceLinkAttempt::query()
            ->with('user:id,name')
            ->whereBetween('created_at', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->when($filters['taker_id'], fn (Builder $q, int $id) => $q->where('user_id', $id))
            ->orderBy('created_at')->orderBy('id');
    }

    // ------------------------------------------------------------ words

    public static function resultLabel(string $result): string
    {
        return match ($result) {
            'accepted' => __('Marked'),
            'ignored' => __('Not counted'),
            'refused' => __('Refused'),
            default => $result,
        };
    }

    public static function kindLabel(?string $kind): string
    {
        return match ($kind) {
            'in' => __('Check-in'),
            'out' => __('Check-out'),
            default => '—',
        };
    }

    /** A match score as two decimals ("0.82"), or "—". */
    public static function score(mixed $score): string
    {
        return $score === null || $score === '' ? '—' : number_format((float) $score, 2);
    }

    /**
     * "Android 14 · Chrome" from the browser's user agent, or "—". Only the
     * phone's system and the browser: enough to tell two phones apart.
     */
    public static function deviceLabel(?string $userAgent): string
    {
        $ua = (string) $userAgent;
        if (trim($ua) === '') {
            return '—';
        }

        $system = match (true) {
            (bool) preg_match('/Android\s+([\d.]+)/i', $ua, $m) => 'Android '.explode('.', $m[1])[0],
            (bool) preg_match('/(iPhone|iPad).*?OS\s+(\d+)/i', $ua, $m) => $m[1].' iOS '.$m[2],
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        $browser = match (true) {
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Edg') => 'Edge',
            str_contains($ua, 'OPR') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'Chrome') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => null,
        };

        return collect([$system, $browser])->filter()->implode(' · ') ?: mb_substr($ua, 0, 40);
    }

    /**
     * @param  array{from: string, to: string, taker_id: ?int}  $filters
     * @return Builder<StaffFaceScan>
     */
    private function scansBase(array $filters): Builder
    {
        return StaffFaceScan::query()
            ->whereBetween('scanned_at', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->when($filters['taker_id'], fn (Builder $q, int $id) => $q->where('user_id', $id));
    }
}
