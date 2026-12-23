<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\RecurringExpense;
use App\Models\Accounts\Voucher;
use App\Models\User;
use App\Notifications\RecurringExpenseDue;
use App\Support\Accounts\ListSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Expenses paid every month - rent, internet, AMC (M10-28).
 *
 * A template carries the expense type, where it is paid from, the amount
 * and the day of the month it falls due (the last day in a shorter month).
 * Nothing posts by itself: on the due day the bell reminds everybody who
 * enters expenses, and "Post now" makes the payment through EntryService -
 * so the cashier and approval limits apply exactly as on the expense form.
 * One posting per template per month.
 */
class RecurringExpenseService
{
    public function __construct(private readonly EntryService $entries) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'ledger_id' => ['required', 'integer'],
            'through_ledger_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'day_of_month' => ['required', 'integer', 'min:1', 'max:31'],
            'narration' => ['required', 'string', 'max:200'],
            'party' => ['nullable', 'string', 'max:120'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function save(array $data, ?RecurringExpense $template = null): RecurringExpense
    {
        Ledger::query()->active()->ofNature('expense')->whereKey((int) $data['ledger_id'])->exists()
            || throw DomainRefusal::forField('ledger_id', __('Choose an expense type from the list.'));
        Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->whereKey((int) $data['through_ledger_id'])->exists()
            || throw DomainRefusal::forField('through_ledger_id', __('Choose a cash or bank account from the list.'));

        $values = [
            'ledger_id' => (int) $data['ledger_id'],
            'through_ledger_id' => (int) $data['through_ledger_id'],
            'amount' => PostingService::amount($data['amount']),
            'day_of_month' => (int) $data['day_of_month'],
            'narration' => trim((string) $data['narration']),
            'party' => ($p = trim((string) ($data['party'] ?? ''))) === '' ? null : $p,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        if ($template === null) {
            return RecurringExpense::query()->create($values);
        }

        $template->fill($values)->save();

        return $template;
    }

    /**
     * Where a template stands this month: 'posted', 'due' (its day has come
     * and it is not posted), 'upcoming' or 'paused'.
     */
    public function state(RecurringExpense $template, ?Carbon $today = null): string
    {
        $today ??= today();

        return match (true) {
            ! $template->is_active => 'paused',
            $template->postedIn($today) => 'posted',
            $template->dueOn($today)->lte($today) => 'due',
            default => 'upcoming',
        };
    }

    /**
     * Post this month's payment now, dated today. Refused when this month's
     * is already posted (a second click finds the first).
     *
     * @throws DomainRefusal
     */
    /**
     * The page's list: active first, by due day. The search box matches the
     * narration, who it is paid to, the expense ledger, the account it is
     * paid from, or the amount.
     *
     * @return Builder<RecurringExpense>
     */
    public function listQuery(?string $search = null): Builder
    {
        $term = ListSearch::clean($search);

        return RecurringExpense::query()->with(['ledger:id,name', 'throughLedger:id,name'])
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = ListSearch::like($term);
                $amount = ListSearch::amount($term);

                $q->where(function (Builder $w) use ($like, $amount) {
                    $w->where('narration', 'like', $like)
                        ->orWhere('party', 'like', $like)
                        ->orWhereHas('ledger', fn (Builder $l) => $l->where('name', 'like', $like))
                        ->orWhereHas('throughLedger', fn (Builder $l) => $l->where('name', 'like', $like));

                    if ($amount !== null) {
                        $w->orWhere('amount', $amount);
                    }
                });
            })
            ->orderByDesc('is_active')
            ->orderBy('day_of_month');
    }

    public function postNow(RecurringExpense $template, User $user): Voucher
    {
        return DB::transaction(function () use ($template, $user) {
            /** @var RecurringExpense $locked */
            $locked = RecurringExpense::query()->lockForUpdate()->findOrFail($template->id);
            $today = today();

            if (! $locked->is_active) {
                throw new DomainRefusal(__('This monthly expense is paused. Turn it back on to post it.'));
            }
            if ($locked->postedIn($today)) {
                throw new DomainRefusal(__('This month’s :what is already posted (:date).', [
                    'what' => $locked->narration, 'date' => $locked->last_posted_on?->format('d/m/Y'),
                ]));
            }

            $voucher = $this->entries->record(EntryService::EXPENSE, [
                'date' => $today->toDateString(),
                'ledgerId' => $locked->ledger_id,
                'throughId' => $locked->through_ledger_id,
                'amount' => $locked->amount,
                'party' => $locked->party,
                'narration' => $locked->narration.' · '.$today->format('M Y'),
            ], $user);

            $locked->forceFill(['last_posted_on' => $today->toDateString()])->save();
            $template->refresh();

            return $voucher;
        });
    }

    /**
     * Templates due today and not yet posted this month.
     *
     * @return Collection<int, RecurringExpense>
     */
    public function dueToday(?Carbon $today = null): Collection
    {
        $today ??= today();

        return RecurringExpense::query()->where('is_active', true)->with('ledger:id,name')->get()
            ->filter(fn (RecurringExpense $t) => $t->dueOn($today)->isSameDay($today) && ! $t->postedIn($today))
            ->values();
    }

    /**
     * Ring the bell for today's due templates: every user who may enter
     * expenses, once per template per day (last_notified_on), however often
     * this runs. Returns how many templates were announced.
     */
    public function notifyDue(?Carbon $today = null): int
    {
        $today ??= today();
        $due = $this->dueToday($today)->reject(fn (RecurringExpense $t) => $t->last_notified_on?->isSameDay($today));

        if ($due->isEmpty()) {
            return 0;
        }

        $users = User::query()->get()->filter(fn (User $u) => $u->canUseWeb() && $u->can('accounts.recurring'));

        foreach ($due as $template) {
            DB::transaction(function () use ($template, $users, $today) {
                $fresh = RecurringExpense::query()->lockForUpdate()->find($template->id);
                if ($fresh === null || $fresh->last_notified_on?->isSameDay($today)) {
                    return;
                }

                Notification::send($users, new RecurringExpenseDue($fresh));
                $fresh->forceFill(['last_notified_on' => $today->toDateString()])->save();
            });
        }

        return $due->count();
    }
}
