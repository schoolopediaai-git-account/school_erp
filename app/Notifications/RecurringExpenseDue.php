<?php

namespace App\Notifications;

use App\Models\Accounts\RecurringExpense;
use App\Support\Fees\Money;
use Illuminate\Notifications\Notification;

/**
 * A monthly expense falls due today (M10-28) - rent, internet, an AMC.
 * Rings for everybody who enters expenses; "Post now" is one click away on
 * the monthly expenses page.
 */
class RecurringExpenseDue extends Notification
{
    public function __construct(private readonly RecurringExpense $template) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'accounts.recurring_due',
            'icon' => 'todo',
            'accent' => 'amber',
            'title' => __('Monthly expense due today'),
            'body' => __('“:what” · :amount', [
                'what' => $this->template->narration,
                'amount' => Money::rupees((float) $this->template->amount),
            ]),
            'url' => route('accounts.recurring', [], false),
            'recurring_expense_id' => $this->template->id,
            'due_on' => today()->toDateString(),
        ];
    }
}
