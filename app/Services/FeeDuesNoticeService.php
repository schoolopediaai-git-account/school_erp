<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Guardian;
use App\Models\Notice;
use App\Support\Fees\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fee defaulters report -> Send notice (owner, 2026-12-03): the ticked late
 * dues, sent to the parents of each student with their amounts in the text.
 *
 * One notice a student, never one for all: each parent reads only their own
 * child's dues. The amounts are read again when it is sent, so a due paid
 * since it was ticked is not asked for.
 */
class FeeDuesNoticeService
{
    /** Students in one send: the live server cuts a request at 30 seconds. */
    public const MAX_STUDENTS = 100;

    public function __construct(
        private readonly FeeDuesReportService $dues,
        private readonly NoticeService $notices,
    ) {}

    /**
     * What each student's notice will say of their fees.
     *
     * @param  list<int>  $demandIds
     * @return Collection<int, array{student_id: int, name: string, admission_no: string, class: string, total: float, details: string, reachable: bool}>
     */
    public function drafts(array $demandIds): Collection
    {
        if ($demandIds === []) {
            return collect();
        }

        $lines = $this->dues->lines(['ids' => $demandIds], lateOnly: true);
        $withLogin = Guardian::query()->whereNotNull('user_id')
            ->whereIn('family_id', $lines->pluck('student.family_id')->filter()->unique()->values())
            ->pluck('family_id')->flip();

        return $lines->groupBy('student_id')->map(function (Collection $own) use ($withLogin) {
            $first = $own->first();
            $class = $first['class'].($first['section'] !== '' ? ' ('.$first['section'].')' : '');
            $total = Money::paise((float) $own->sum('balance'));

            $details = $own->map(fn (array $l) => '- '.__(':head, :instalment (due :date): :amount', [
                'head' => $l['head'], 'instalment' => $l['instalment'],
                'date' => $l['due_date']->format('d/m/Y'), 'amount' => Money::rupees($l['balance']),
            ]).($l['fine'] > 0.004 ? ' '.__('(late fee :amount included)', ['amount' => Money::rupees($l['fine'])]) : ''));

            return [
                'student_id' => $first['student_id'],
                'name' => $first['name'],
                'admission_no' => $first['admission_no'],
                'class' => $class,
                'total' => $total,
                'details' => $details
                    ->prepend(__('Fees due for :name, :class', ['name' => $first['name'], 'class' => $class]).':')
                    ->push(__('Total due: :amount', ['amount' => Money::rupees($total)]))
                    ->implode("\n"),
                'reachable' => $withLogin->has((int) $first['student']->family_id),
            ];
        })->values();
    }

    /**
     * All of them or none.
     *
     * @param  list<int>  $demandIds
     * @return int how many notices went up
     */
    public function send(array $demandIds, string $title, string $message, ?string $showUntil, ?int $userId): int
    {
        $drafts = $this->drafts($demandIds);

        if ($drafts->isEmpty()) {
            throw DomainRefusal::forField('picked', __('None of the selected dues is late any more.'));
        }

        if ($drafts->count() > self::MAX_STUDENTS) {
            throw DomainRefusal::forField('picked', __('Send to at most :max students at a time.', ['max' => self::MAX_STUDENTS]));
        }

        DB::transaction(function () use ($drafts, $title, $message, $showUntil, $userId) {
            foreach ($drafts as $draft) {
                $notice = $this->notices->save([
                    'title' => $title,
                    'body' => trim(trim($message)."\n\n".$draft['details']),
                    'audience' => Notice::CUSTOM,
                    'recipients' => ['students' => [$draft['student_id']]],
                    'expires_on' => $showUntil,
                ], null, $userId);

                $this->notices->publish($notice, $userId);
            }
        });

        return $drafts->count();
    }
}
