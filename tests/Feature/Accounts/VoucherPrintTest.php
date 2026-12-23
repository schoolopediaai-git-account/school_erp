<?php

use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpAccounts;

/*
| The printed voucher (M10-26).
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();
});

it('prints a voucher as a PDF, a cancelled one marked', function () {
    $v = $this->posting->expense($this->ledger('electricity')->id, '1234.50', $this->ledger('cash')->id, '2026-10-02', 'September bill');

    $response = $this->get(route('accounts.voucher.print', $v))->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf');

    $html = view('pdf.accounts.voucher', [
        'voucher' => $v->load('lines.ledger'), 'school' => $this->school, 'letterhead' => [],
    ])->render();
    expect($html)->toContain($v->number)
        ->toContain('Payment Voucher')
        ->toContain('One Thousand Two Hundred')
        ->toContain('Prepared by')->toContain('Approved by')->toContain('Receiver');

    $this->posting->cancel($v, 'Wrong head');
    $html = view('pdf.accounts.voucher', [
        'voucher' => $v->fresh()->load('lines.ledger', 'reversal'), 'school' => $this->school, 'letterhead' => [],
    ])->render();
    expect($html)->toContain('Cancelled')->toContain('Wrong head');
});

it('is 403 without accounts.view', function () {
    $v = $this->posting->expense($this->ledger('electricity')->id, '100', $this->ledger('cash')->id, '2026-10-02');

    $this->actingAs($this->userWithRole('clerk'));
    $this->get(route('accounts.voucher.print', $v))->assertForbidden();
});
