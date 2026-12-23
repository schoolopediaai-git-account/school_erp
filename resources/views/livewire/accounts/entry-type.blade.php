{{-- A voucher type by Tally's name (Voucher::LABELS - Receipt, Payment, Contra…). Expects $type. --}}
{{ \App\Models\Accounts\Voucher::label($type) }}
