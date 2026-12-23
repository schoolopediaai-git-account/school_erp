{{--
 | Student fees -> Waive off approvals (App\Livewire\Fees\FeeReliefRequests).
 | The principal and super admin: every request, Approve or Refuse. Anybody
 | else: their own requests and how each was decided.
--}}
@php
    use App\Models\FeeReliefRequest;
    use App\Support\Fees\Money;

    $listOf = fn (string $status) => route('fees.relief-requests', ['status' => $status]);

    // The tiles' own words, so the chip over the list names the tile picked.
    $tileLabels = [
        FeeReliefRequest::PENDING => __('Waiting for approval'),
        FeeReliefRequest::APPROVED => __('Approved'),
        FeeReliefRequest::REFUSED => __('Refused'),
    ];
    $picked = $tileLabels[$status] ?? null;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Waive off approvals')"
        :subtitle="$approver
            ? __('Waive off and concessions above the counter limit wait here for you. Nothing comes off the student’s fees until you approve.')
            : __('Waive off and concessions you sent to the principal, and what was decided. After approval, collect the payment on Collect fees.')"
    />

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-stat
            :label="$tileLabels[FeeReliefRequest::PENDING]"
            :value="number_format($counts[FeeReliefRequest::PENDING])"
            :note="__('Requests not yet decided. Nothing is taken off yet.')"
            :accent="$counts[FeeReliefRequest::PENDING] > 0 ? 'amber' : 'stone'"
            :href="$listOf(FeeReliefRequest::PENDING)"
            :click="'showStatus(\''.FeeReliefRequest::PENDING.'\')'" :picked="$status === FeeReliefRequest::PENDING"
            dusk="relief-waiting"
        />
        <x-stat :label="$tileLabels[FeeReliefRequest::APPROVED]" :value="number_format($counts[FeeReliefRequest::APPROVED])"
            :note="__('Requests the principal agreed to. Taken off the fees.')"
            :href="$listOf(FeeReliefRequest::APPROVED)"
            :click="'showStatus(\''.FeeReliefRequest::APPROVED.'\')'" :picked="$status === FeeReliefRequest::APPROVED" dusk="relief-approved" />
        <x-stat :label="$tileLabels[FeeReliefRequest::REFUSED]" :value="number_format($counts[FeeReliefRequest::REFUSED])" accent="stone"
            :note="__('Requests the principal said no to. Fees stay as they were.')"
            :href="$listOf(FeeReliefRequest::REFUSED)"
            :click="'showStatus(\''.FeeReliefRequest::REFUSED.'\')'" :picked="$status === FeeReliefRequest::REFUSED" dusk="relief-refused" />
    </div>

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="card-list">
        @if ($picked)
            <p class="mb-4 flex flex-wrap items-center gap-2">
                <span class="t-overline bg-copper px-2 py-1 text-ink-invert">{{ __('Showing: :card', ['card' => $picked]) }}</span>
                <button type="button" wire:click="showStatus('')" class="t-label text-sm text-copper-text underline underline-offset-4" dusk="card-clear">{{ __('Show all') }}</button>
            </p>
        @endif
        <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-4">
            <div class="w-full sm:w-44">
                <x-form.select name="status" :label="__('Status')" :options="$statusOptions" :placeholder="__('Any status')" wire:model.live="status" />
            </div>
        </div>

        @if ($rows->isEmpty())
            <p class="px-2 py-10 text-center text-body text-ink-muted" dusk="relief-empty">{{ $picked ? __('Nothing under :card for these filters.', ['card' => $picked]) : __('Nothing here.') }}</p>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line">
                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Student') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Asked for') }}</th>
                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Reason') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Asked by') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Status') }}</th>
                            @if ($approver)
                                <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $r)
                            @php $enrol = $r->student?->currentEnrollment; @endphp
                            <tr class="border-b border-line-soft" wire:key="rr-{{ $r->id }}" dusk="relief-row-{{ $r->id }}">
                                <td data-cell="identity" class="px-6 py-3 text-left">
                                    <span class="block font-medium text-ink">{{ $r->student?->fullName() }} <x-rte-badge :student="$r->student" class="ml-1" /></span>
                                    <span class="t-num block text-sm text-ink-muted">
                                        {{ $r->student?->admission_no }}
                                        @if ($enrol)
                                            · {{ trim(($enrol->schoolClass?->name ?? '').' '.($enrol->section?->name ?? '')) }}
                                        @endif
                                    </span>
                                </td>
                                <td data-label="{{ __('Asked for') }}" class="px-4 py-3 text-ink">{{ ucfirst($what($r)) }}</td>
                                <td data-label="{{ __('Amount') }}" class="px-4 py-3 t-num text-right font-medium text-ink">{{ Money::rupees($r->total()) }}</td>
                                <td data-label="{{ __('Reason') }}" class="px-4 py-3 text-ink-soft">
                                    {{ collect([$r->waive_reason, $r->concession_reason])->filter()->unique()->implode(' · ') }}
                                </td>
                                <td data-label="{{ __('Asked by') }}" class="px-4 py-3 text-ink-soft">
                                    <span class="block">{{ $r->requester?->name }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $r->created_at?->format('d/m/Y h:i A') }}</span>
                                </td>
                                <td data-label="{{ __('Status') }}" class="px-4 py-3">
                                    @if ($r->status === FeeReliefRequest::PENDING)
                                        <span class="t-overline text-amber-text">{{ __('Waiting') }}</span>
                                    @elseif ($r->status === FeeReliefRequest::APPROVED)
                                        <span class="t-overline text-copper-text">{{ __('Approved') }}</span>
                                    @else
                                        <span class="t-overline text-error">{{ __('Refused') }}</span>
                                    @endif
                                    @if ($r->decider)
                                        <span class="block text-sm text-ink-muted">{{ $r->decider->name }} · {{ $r->decided_at?->format('d/m/Y') }}</span>
                                    @endif
                                    @if ($r->status === FeeReliefRequest::REFUSED && $r->decision_note)
                                        <span class="block text-sm text-ink-muted">{{ $r->decision_note }}</span>
                                    @endif
                                </td>
                                @if ($approver)
                                    <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                        @if ($r->status === FeeReliefRequest::PENDING)
                                            <div class="flex justify-end gap-2">
                                                <x-button wire:click="askRefuse({{ $r->id }})" variant="ghost" size="sm" dusk="relief-refuse-{{ $r->id }}">{{ __('Refuse') }}</x-button>
                                                <x-button wire:click="askApprove({{ $r->id }})" variant="secondary" size="sm" dusk="relief-approve-{{ $r->id }}">{{ __('Approve') }}</x-button>
                                            </div>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                {{ $rows->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>

    @if ($approving)
        <x-confirm
            :title="__('Approve :amount off for :name?', ['amount' => Money::rupees($approving->total()), 'name' => $approving->student?->fullName()])"
            :body="__(':what comes off the student’s fees now. The payment is then taken on Collect fees.', ['what' => ucfirst($what($approving))])"
            :confirm="__('Approve')"
            action="approve"
            cancel="closeBoxes"
            variant="primary"
            center
            dusk="relief-approve-box"
        />
    @endif

    @if ($refusing)
        <x-confirm
            :title="__('Refuse :amount off for :name?', ['amount' => Money::rupees($refusing->total()), 'name' => $refusing->student?->fullName()])"
            :body="__('Nothing comes off the student’s fees. Whoever asked is told, with your reason.')"
            :confirm="__('Refuse')"
            action="refuse"
            cancel="closeBoxes"
            ready="($wire.refuseNote ?? '').trim().length >= 3"
            center
            dusk="relief-refuse-box"
        >
            <div class="mt-4">
                <x-form.field name="refuseNote" :label="__('Reason')" wire:model="refuseNote" required maxlength="300" dusk="relief-refuse-note" />
            </div>
        </x-confirm>
    @endif
</div>
