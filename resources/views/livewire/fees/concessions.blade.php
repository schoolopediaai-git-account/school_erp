{{--
 | Concessions (M08-25).
 |
 | The register's total is the number the legacy system could never produce:
 | how much the school gives up in a year, and to whom. There, every concession
 | was a number typed into the "Less" box, indistinguishable afterwards from a
 | waiver or a typo.
--}}
@php use App\Support\Fees\Money; use App\Models\FeeConcessionGrant; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Concessions')"
        :subtitle="__('What the school gives up, to whom, and on whose approval. A flat rupee amount each — never a percentage.')"
    >
        <x-slot:actions>
            <div class="flex items-center gap-1 border border-line-soft p-1">
                <x-button wire:click="$set('tab', 'register')" size="sm" :variant="$tab === 'register' ? 'primary' : 'ghost'">
                    {{ __('Register') }}
                </x-button>
                <x-button wire:click="$set('tab', 'rules')" size="sm" :variant="$tab === 'rules' ? 'primary' : 'ghost'">
                    {{ __('Rules') }}
                </x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- =============================================================== register --}}
    @if ($tab === 'register')
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <x-stat :label="__('Given up this session')" :value="Money::rupees($register['total'], false)" />
            <x-stat
                :label="__('Waiting for approval')"
                :value="$register['pending']"
                :meta="$register['pending'] > 0 ? __('nobody is getting these yet') : null"
                :accent="$register['pending'] > 0 ? 'amber' : 'stone'"
            />
            <x-stat :label="__('Concessions in force')" :value="number_format($register['live'])" />
        </div>

        @if ($register['by_reason'])
            <x-card :lift="false" tone="raised" accent="copper">
                <x-fieldset :title="__('By reason')" :note="__('What each kind of concession costs the school across the session.')" :columns="1">
                    <div class="flex flex-col">
                        @foreach ($register['by_reason'] as $reason => $figures)
                            <div class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2.5" wire:key="reason-{{ $loop->index }}">
                                <span class="text-ink">{{ $reason }}</span>
                                <span class="t-num text-ink-muted">
                                    {{ trans_choice('{1}1 student|[2,*]:count students', $figures['count'], ['count' => $figures['count']]) }}
                                    <span class="ml-4 font-medium text-ink">{{ Money::group($figures['total']) }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                </x-fieldset>
            </x-card>
        @endif

        {{-- ------------------------------------------------------- grant form --}}
        @can('fees.concession')
            @if ($showGrant)
                <x-card :lift="false" tone="raised" accent="copper">
                    <x-fieldset :title="__('Grant a concession')" :columns="2">
                        @if ($grantStudent)
                            <div class="sm:col-span-2 flex items-center justify-between gap-4 border border-line-soft bg-surface-alt px-4 py-3">
                                <span class="text-ink">
                                    <span class="font-medium">{{ $grantStudent->fullName() }}</span>
                                    <span class="t-num ml-2 text-sm text-ink-muted">{{ $grantStudent->admission_no }}</span>
                                </span>
                                <x-button wire:click="$set('grantStudentId', null)" variant="ghost" size="sm">{{ __('Change') }}</x-button>
                            </div>
                        @else
                            <div class="sm:col-span-2">
                                <x-form.field
                                    name="grantSearch" :label="__('Student')"
                                    wire:model.live.debounce.350ms="grantSearch"
                                    placeholder="{{ __('Name or admission number') }}"
                                />
                                @if ($matches->isNotEmpty())
                                    <ul class="mt-3 flex flex-col border-t border-line-soft">
                                        @foreach ($matches as $match)
                                            <li wire:key="gm-{{ $match->id }}">
                                                <button type="button" wire:click="chooseStudent({{ $match->id }})"
                                                    class="flex w-full items-baseline gap-3 border-b border-line-soft px-2 py-2.5 text-left hover:bg-surface-alt">
                                                    <span class="font-medium text-ink">{{ $match->fullName() }}</span>
                                                    <span class="t-num text-sm text-ink-muted">{{ $match->admission_no }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                @error('grantStudentId')
                                    <p class="mt-2 font-mono text-sm text-error">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        <x-form.select
                            name="grantConcessionId" :label="__('Concession')"
                            :options="$rules->where('is_active', true)->mapWithKeys(fn ($r) => [$r->id => $r->name.' — '.Money::rupees((float) $r->amount)])->all()"
                            :placeholder="__('Pick one')"
                            wire:model="grantConcessionId" required
                        />
                        <x-form.date name="grantFrom" :label="__('In force from')" wire:model="grantFrom" required />
                        <div class="sm:col-span-2">
                            <x-form.field name="grantReason" :label="__('Note')" wire:model="grantReason" :helper="__('Why this student, in a line.')" />
                        </div>
                    </x-fieldset>

                    <div class="mt-6 flex items-center justify-end gap-3 border-t border-line-soft pt-6">
                        <x-button wire:click="$set('showGrant', false)" variant="ghost" size="sm">{{ __('Never mind') }}</x-button>
                        <x-button wire:click="grant">{{ __('Grant') }}</x-button>
                    </div>
                </x-card>
            @endif
        @endcan

        {{-- ---------------------------------------------------------- the list --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="mb-5 flex flex-wrap items-end justify-between gap-4 border-b border-line-soft pb-4">
                <div class="grid flex-1 grid-cols-1 gap-4 sm:grid-cols-2 sm:max-w-lg">
                    <x-form.field name="search" :label="__('Search')" wire:model.live.debounce.400ms="search" placeholder="{{ __('Student name or number') }}" />
                    <x-form.select name="status" :label="__('Status')" :options="$statuses" :placeholder="__('Any status')" wire:model.live="status" />
                </div>
                @can('fees.concession')
                    @unless ($showGrant)
                        <x-button wire:click="openGrant" size="sm">{{ __('Grant a concession') }}</x-button>
                    @endunless
                @endcan
            </div>

            @if ($register['rows']->isEmpty())
                <p class="px-2 py-10 text-center text-body text-ink-muted">{{ __('Nobody has been given a concession yet.') }}</p>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Student') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Concession') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Reason') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('From') }}</th>
                                <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('A year') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Status') }}</th>
                                <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($register['rows'] as $grant)
                                <tr class="border-b border-line-soft" wire:key="g-{{ $grant->id }}">
                                    <td data-cell="identity" class="px-6 py-3 text-left">
                                        <span class="block font-medium text-ink">{{ $grant->student?->fullName() }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $grant->student?->admission_no }}</span>
                                    </td>
                                    <td data-label="{{ __('Concession') }}" class="px-4 py-3 text-ink">{{ $grant->concession?->name }}</td>
                                    <td data-label="{{ __('Reason') }}" class="px-4 py-3 text-ink-soft">{{ $grant->concession?->reason?->name }}</td>
                                    <td data-label="{{ __('From') }}" class="px-4 py-3 t-num whitespace-nowrap text-ink-soft">{{ $grant->valid_from->format('d M Y') }}</td>
                                    <td data-label="{{ __('A year') }}" class="px-4 py-3 t-num text-right text-ink">{{ Money::group((float) $grant->concession?->amount) }}</td>
                                    <td data-label="{{ __('Status') }}" class="px-4 py-3">
                                        @if ($grant->status === FeeConcessionGrant::PENDING)
                                            <span class="t-overline text-amber-text">{{ __('Waiting') }}</span>
                                        @elseif ($grant->status === FeeConcessionGrant::REVOKED)
                                            <span class="t-overline text-error">{{ __('Revoked') }}</span>
                                        @else
                                            <span class="t-overline text-copper-text">{{ __('In force') }}</span>
                                            @if ($grant->approvedBy)
                                                <span class="block text-sm text-ink-muted">{{ $grant->approvedBy->name }}</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                        @if ($grant->status === FeeConcessionGrant::PENDING)
                                            @can('fees.concession.approve')
                                                <x-button wire:click="approve({{ $grant->id }})" variant="secondary" size="sm">{{ __('Approve') }}</x-button>
                                            @endcan
                                        @elseif ($grant->status === FeeConcessionGrant::ACTIVE)
                                            @can('fees.concession')
                                                <x-button wire:click="startRevoke({{ $grant->id }})" variant="ghost" size="sm">{{ __('Revoke') }}</x-button>
                                            @endcan
                                        @endif
                                    </td>
                                </tr>

                                @if ($revokingId === $grant->id)
                                    <tr class="border-b border-line-soft bg-surface-alt" wire:key="rv-{{ $grant->id }}">
                                        <td colspan="7" class="px-3 py-4">
                                            <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                                                <div class="flex-1">
                                                    <x-form.field name="revokeReason" :label="__('Why is this being taken away?')" wire:model="revokeReason"
                                                        :helper="__('What it has already given will be reversed on the student’s statement.')" required />
                                                </div>
                                                <div class="flex gap-2 pb-1">
                                                    <x-button wire:click="$set('revokingId', null)" variant="ghost" size="sm">{{ __('Never mind') }}</x-button>
                                                    <x-button wire:click="revoke" size="sm">{{ __('Revoke') }}</x-button>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                @elseif ($grant->status === FeeConcessionGrant::REVOKED && $grant->reason)
                                    <tr wire:key="rr-{{ $grant->id }}">
                                        <td colspan="7" class="pb-3 text-sm text-ink-muted">{{ $grant->reason }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- onEachSide(0) and a scroller: Laravel's default paginator
                     lays every page link out in a row, and a register with
                     thirty pages of them runs past 768px (ADR-018). --}}
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5 md:mx-0">
                    {{ $register['rows']->onEachSide(0)->links() }}
                </div>
            @endif
        </x-card>
    @endif

    {{-- ================================================================== rules --}}
    @if ($tab === 'rules')
        @can('fees.concession')
            @if ($showForm)
                <x-card :lift="false" tone="raised" accent="copper">
                    <x-fieldset
                        :title="$editingId ? __('Edit concession') : __('New concession')"
                        :note="__('A flat rupee amount for the year. It is spread across the instalments the same way the fee is.')"
                        :columns="2"
                    >
                        <x-form.field name="form.name" :label="__('Name')" wire:model="form.name" required />
                        <x-form.field name="form.code" :label="__('Short code')" wire:model="form.code" required />
                        <x-form.field name="form.amount" type="number" step="0.01" min="0" :label="__('Amount for the year')" wire:model="form.amount" required />
                        <x-form.field name="form.cap_amount" type="number" step="0.01" min="0" :label="__('Cap')" :helper="__('Optional ceiling per student per year.')" wire:model="form.cap_amount" />
                        <x-form.select name="form.reason_code" :label="__('Reason')" :options="$reasons" wire:model="form.reason_code" required />
                        <div class="flex items-end pb-1">
                            <x-form.checkbox name="form.requires_approval" :label="__('Needs approval before it reduces anybody’s bill')" wire:model="form.requires_approval" />
                        </div>

                        <div class="sm:col-span-2">
                            <p class="t-overline mb-2 text-ink-muted">{{ __('Comes off which heads') }}</p>
                            <p class="mb-3 text-sm text-ink-muted">{{ __('Tick none and it comes off everything, which is what most schools mean.') }}</p>
                            <div class="flex flex-wrap gap-x-6 gap-y-2">
                                @foreach ($heads as $head)
                                    <label class="flex items-center gap-2 text-body text-ink" wire:key="h-{{ $head->id }}">
                                        <input type="checkbox" value="{{ $head->id }}" wire:model="form.head_ids" class="h-4 w-4 accent-copper" />
                                        {{ $head->name }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    </x-fieldset>

                    <div class="mt-6 flex items-center justify-end gap-3 border-t border-line-soft pt-6">
                        <x-button wire:click="$set('showForm', false)" variant="ghost" size="sm">{{ __('Never mind') }}</x-button>
                        <x-button wire:click="saveRule">{{ __('Save') }}</x-button>
                    </div>
                </x-card>
            @endif
        @endcan

        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="mb-5 flex flex-wrap items-center justify-between gap-3 border-b border-line-soft pb-4">
                <p class="text-lead text-ink">{{ __('Concession rules') }}</p>
                @can('fees.concession')
                    @unless ($showForm)
                        <x-button wire:click="newRule" size="sm">{{ __('New concession') }}</x-button>
                    @endunless
                @endcan
            </div>

            @if ($rules->isEmpty())
                <p class="px-2 py-10 text-center text-body text-ink-muted">{{ __('No concessions defined yet.') }}</p>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Name') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Reason') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Heads') }}</th>
                                <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('A year') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Approval') }}</th>
                                <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rules as $rule)
                                <tr class="border-b border-line-soft {{ $rule->is_active ? '' : 'text-ink-muted' }}" wire:key="rule-{{ $rule->id }}">
                                    <td data-label="{{ __('Name') }}" class="px-6 py-3">
                                        <span class="font-medium text-ink">{{ $rule->name }}</span>
                                        <span class="t-num ml-2 text-sm text-ink-muted">{{ $rule->code }}</span>
                                        @unless ($rule->is_active)
                                            <span class="t-overline ml-2 text-ink-muted">{{ __('Retired') }}</span>
                                        @endunless
                                    </td>
                                    <td data-label="{{ __('Reason') }}" class="px-4 py-3 text-ink-soft">{{ $rule->reason?->name }}</td>
                                    <td data-label="{{ __('Heads') }}" class="px-4 py-3 text-ink-soft">
                                        {{ $rule->heads->isEmpty() ? __('Everything') : $rule->heads->pluck('name')->implode(', ') }}
                                    </td>
                                    <td data-label="{{ __('A year') }}" class="px-4 py-3 t-num text-right text-ink">{{ Money::group((float) $rule->amount) }}</td>
                                    <td data-label="{{ __('Approval') }}" class="px-4 py-3 text-ink-soft">{{ $rule->requires_approval ? __('Required') : __('Not needed') }}</td>
                                    <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                        @can('fees.concession')
                                            <x-button wire:click="editRule({{ $rule->id }})" variant="ghost" size="sm">{{ __('Edit') }}</x-button>
                                            @if ($rule->is_active)
                                                <x-button wire:click="retireRule({{ $rule->id }})" variant="ghost" size="sm">{{ __('Retire') }}</x-button>
                                            @endif
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif
</div>
