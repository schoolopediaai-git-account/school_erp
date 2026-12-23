<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The accounts questions (Data\Topics\Accounts): Cash-in-Hand and bank, a
| ledger's closing balance, the Day Book of a date, the month's Income &
| Expenditure and the vouchers waiting for approval - in Tally's words, for
| the roles that open the Accounts screens only.
|
| The books, on Wednesday 9 September 2026 (the fixture's day):
|   01/09  Payment  Electricity 800 from the bank
|   09/09  Receipt  Donations 5,000 into cash
|   09/09  Payment  Repairs 15,000 from cash - waiting for approval
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $chart = app(ChartOfAccountsService::class);
    $chart->forget();
    $chart->install();
    $this->chart = $chart;

    $this->actingAs($this->admin);
    $posting = app(PostingService::class);
    $this->pv = $posting->expense($chart->ledger('electricity')->id, '800', $chart->ledger('bank')->id, '2026-09-01', 'August bill');
    $this->rv = $posting->income($chart->ledger('donation')->id, '5000', $chart->ledger('cash')->id, '2026-09-09', 'Donation from PTA');
    $this->pending = $posting->expense($chart->ledger('repairs')->id, '15000', $chart->ledger('cash')->id, '2026-09-09', 'Roof repair', ['status' => 'pending']);

    $this->accountant = chatbotStaffUser($this, Role::where('code', 'accountant')->value('id'));
});

if (! function_exists('accountsTopicAsk')) {
    function accountsTopicAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    }
}

it('gives Cash-in-Hand and the bank balance with Dr / Cr', function () {
    $reply = accountsTopicAsk($this->accountant, 'cash in hand balance today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:accounts_cash_bank')
        ->and($reply->text)->toContain('09/09/2026')
        ->and($reply->text)->toContain('Cash-in-Hand: 5,000.00 Dr')
        ->and($reply->text)->not->toContain('Bank Accounts');

    $bank = accountsTopicAsk($this->accountant, 'what is the bank balance');
    expect($bank->matchedKey)->toBe('intent:accounts_cash_bank')
        ->and($bank->text)->toContain('Bank Accounts: 800.00 Cr')
        ->and($bank->text)->not->toContain('Cash-in-Hand');

    // As on a date before the receipt: no cash yet.
    expect(accountsTopicAsk($this->accountant, 'cash balance as on 5 september')->text)
        ->toContain('05/09/2026')->toContain('Cash-in-Hand: 0.00 Dr');
});

it('finds a ledger by the name typed and reads its closing balance by id', function () {
    $reply = accountsTopicAsk($this->accountant, 'balance of electricity ledger');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:accounts_ledger_balance')
        ->and($reply->text)->toContain('Electricity')
        ->and($reply->text)->toContain('800.00 Dr')
        ->and($reply->text)->not->toContain('security deposit')
        ->and(collect($reply->links)->pluck('url')->implode(' '))->toContain('ledger='.$this->chart->ledger('electricity')->id);

    expect(accountsTopicAsk($this->accountant, 'closing balance of zebra ledger')->outcome)->toBe(ChatReply::CLARIFY);
});

it('sums up the Day Book of a date', function () {
    $reply = accountsTopicAsk($this->accountant, 'how many vouchers today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:accounts_day_book')
        ->and($reply->text)->toContain('Day Book of 09/09/2026: 2 vouchers - 1 posted, 1 waiting for approval')
        ->and($reply->text)->toContain('Receipt: 5,000.00 (1 voucher)')
        ->and($reply->text)->not->toContain('Payment:');

    expect(accountsTopicAsk($this->accountant, 'day book of 1 september')->text)->toContain('Payment: 800.00');
});

it('lists the vouchers waiting for approval', function () {
    $reply = accountsTopicAsk($this->accountant, 'vouchers waiting for approval');

    expect($reply->matchedKey)->toBe('intent:accounts_pending_vouchers')
        ->and($reply->text)->toContain('1 voucher is waiting for approval, 15,000.00 in all')
        ->and($reply->text)->toContain($this->pending->number)
        ->and($reply->text)->toContain('Roof repair');
});

it('reads the month’s Income & Expenditure from the report', function () {
    $reply = accountsTopicAsk($this->accountant, 'income and expenses this month');

    expect($reply->matchedKey)->toBe('intent:accounts_income_expense')
        ->and($reply->text)->toContain('September 2026')
        ->and($reply->text)->toContain('Income: 5,000.00')
        ->and($reply->text)->toContain('Expenditure: 800.00')
        ->and($reply->text)->toContain('Excess of income over expenditure: 4,200.00');
});

it('refuses the teacher and the clerk, who have no Accounts', function () {
    $clerk = chatbotStaffUser($this, Role::where('code', 'clerk')->value('id'));

    foreach ([$this->teacher, $clerk] as $user) {
        foreach (['cash in hand balance today', 'balance of electricity ledger', 'vouchers waiting for approval'] as $question) {
            $reply = accountsTopicAsk($user, $question);
            expect($reply->outcome)->toBe(ChatReply::DENIED)
                ->and($reply->text)->not->toContain('5,000.00');
        }
    }
});

it('leaves "how do I make a payment voucher" to the help articles', function () {
    $reply = accountsTopicAsk($this->accountant, 'how do I make a payment voucher');

    expect($reply->outcome === ChatReply::ANSWERED && str_starts_with((string) $reply->matchedKey, 'intent:accounts_'))->toBeFalse()
        ->and($reply->text)->not->toContain('5,000.00');
});

it('answers as an AI tool, and refuses the tool to a teacher', function () {
    $run = app(AnswerTools::class)->run($this->accountant, false, 'accounts_ledger_balance', ['name' => 'Donations', 'date' => 'today']);

    expect($run['ok'])->toBeTrue()
        ->and($run['reply']->text)->toContain('Donations')
        ->and($run['reply']->text)->toContain('5,000.00 Cr');

    expect(app(AnswerTools::class)->run($this->teacher, false, 'accounts_cash_bank', [])['ok'])->toBeFalse();
});
