{{--
 | Concessions (M08-25).
 |
 | The register's total is the number the legacy system could never produce:
 | how much the school gives up in a year, and to whom. There, every concession
 | was a number typed into the "Less" box, indistinguishable afterwards from a
 | waiver or a typo.
--}}
@php use App\Support\Fees\Money; use App\Models\FeeConcessionGrant; @endphp
@php
    // What this person may do here. Approving is an Edit on the page that
    // also needs the approver's own ability; revoking and retiring are the
    // page's Delete.
    $canAdd = Gate::allows('fees.concession:add');
    $canEdit = Gate::allows('fees.concession:edit');
    $canDelete = Gate::allows('fees.concession:delete');
    $canApprove = $canEdit && Gate::allows('fees.concession.approve');

    // The three steps, in the order the work is done. A step is ticked when
    // what it makes exists; step 2 opens once there is a concession to give.
    $hasRules = $rules->where('is_active', true)->isNotEmpty();
    $hasGrants = ($register['live'] + $register['pending']) > 0;
    $steps = [
        ['key' => 'rules', 'label' => __('Make concession types'), 'caption' => __('Name, amount for the year, which fees'), 'action' => "goToStep('rules')"],
        ['key' => 'give', 'label' => __('Give to a student'), 'caption' => __('Pick the student and the concession'), 'action' => $hasRules ? "goToStep('give')" : null],
        ['key' => 'register', 'label' => __('Approve and check'), 'caption' => __('Approve the waiting ones, see the total'), 'action' => "goToStep('register')"],
    ];
    $current = array_search($tab, array_column($steps, 'key'), true) + 1;
    $passed = array_keys(array_filter([1 => $hasRules, 2 => $hasGrants, 3 => $hasGrants && $register['pending'] === 0]));
    $previousStep = $steps[$current - 2] ?? null;
    $nextStep = $steps[$current] ?? null;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Concession setup')"
        :subtitle="__('Three steps: make the kinds of concession, give one to a student, then approve and check. Each is a flat rupee amount for the year — never a percentage.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- One walk-through per step, each with its own id (x-guide keys itself
         on it), so changing the step swaps the guide rather than morphing it. --}}
    <x-guide :id="$this->guideId()" :steps="$guide" />

    <x-steps-bar :steps="$steps" :current="$current" :passed="$passed" :label="__('Concession steps')" data-guide="concession-steps" />

    {{-- =============================================================== register --}}
    @if ($tab === 'register')
        {{-- Each figure opens the register narrowed to the grants behind it.
             The total is what the grants in force give up, so it opens those.
             Not while a grant or a revoke is half filled in: the link reloads
             the page, and what was typed would go with it. --}}
        @php
            // The tile already picked opens the whole register again, so a
            // second click lets go of it (owner, 2026-12-13).
            $registerOf = fn (string $status) => $revokingId
                ? null
                : route('fees.concessions', array_filter(['tab' => 'register', 'status' => $status === $this->status ? null : $status]));
            $tileLabels = [
                FeeConcessionGrant::PENDING => __('Waiting for approval'),
                FeeConcessionGrant::ACTIVE => __('Concessions in force'),
            ];
            $picked = $tileLabels[$status] ?? ($status !== '' ? ($statuses[$status] ?? null) : null);
        @endphp
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3" data-guide="concession-totals">
            <x-stat :label="__('Given up this session')" :value="Money::rupees($register['total'], false)"
                :note="__('Fees the school lets go this session through concessions in force.')"
                :href="$registerOf(FeeConcessionGrant::ACTIVE)" />
            <x-stat
                :label="$tileLabels[FeeConcessionGrant::PENDING]"
                :value="$register['pending']"
                :meta="$register['pending'] > 0 ? __('nobody is getting these yet') : null"
                :note="__('Concessions given but not yet approved.')"
                :accent="$register['pending'] > 0 ? 'amber' : 'stone'"
                :href="$registerOf(FeeConcessionGrant::PENDING)"
                :picked="$status === FeeConcessionGrant::PENDING"
                dusk="card-pending"
            />
            <x-stat :label="$tileLabels[FeeConcessionGrant::ACTIVE]" :value="number_format($register['live'])"
                :note="__('Approved concessions that students are getting now.')"
                :href="$registerOf(FeeConcessionGrant::ACTIVE)"
                :picked="$status === FeeConcessionGrant::ACTIVE"
                dusk="card-active" />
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

        {{-- ---------------------------------------------------------- the list --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="card-list">
            @if ($picked)
                <p class="mb-4 flex flex-wrap items-center gap-2">
                    <span class="t-overline bg-copper px-2 py-1 text-ink-invert">{{ __('Showing: :card', ['card' => $picked]) }}</span>
                    <button type="button" wire:click="$set('status', '')" class="t-label text-sm text-copper-text underline underline-offset-4" dusk="card-clear">{{ __('Show all') }}</button>
                </p>
            @endif
            <div class="mb-5 flex flex-wrap items-end justify-between gap-4 border-b border-line-soft pb-4">
                <div class="grid flex-1 grid-cols-1 gap-4 sm:grid-cols-2 sm:max-w-lg" data-guide="concession-filters">
                    <x-form.field name="search" :label="__('Search')" wire:model.live.debounce.400ms="search" placeholder="{{ __('Student name or number') }}" />
                    <x-form.select name="status" :label="__('Status')" :options="$statuses" :placeholder="__('Any status')" wire:model.live="status" />
                </div>
                @if ($canAdd && $hasRules)
                    <x-button wire:click="openGrant" size="sm" data-guide="concession-give">{{ __('Give a concession') }}</x-button>
                @endif
            </div>

            @if ($register['rows']->isEmpty())
                <p class="px-2 py-10 text-center text-body text-ink-muted">{{ $picked ? __('Nothing under :card for these filters.', ['card' => $picked]) : __('Nobody has been given a concession yet.') }}</p>
            @else
                @php
                    // The first Approve and the first Revoke carry the guide's marks.
                    $firstWaiting = $register['rows']->getCollection()->firstWhere('status', FeeConcessionGrant::PENDING)?->id;
                    $firstInForce = $register['rows']->getCollection()->firstWhere('status', FeeConcessionGrant::ACTIVE)?->id;
                @endphp
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <x-sort-header column="student" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-6 py-3 text-left text-ink-muted" />
                                <x-sort-header column="concession" :label="__('Concession')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-left text-ink-muted" />
                                <x-sort-header column="reason" :label="__('Reason')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-left text-ink-muted" />
                                <x-sort-header column="from" :label="__('From')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-left text-ink-muted" />
                                <x-sort-header column="amount" :label="__('A year')" :sort="$sort" :dir="$dir" align="right" class="px-4 py-3 text-right text-ink-muted" />
                                <x-sort-header column="status" :label="__('Status')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-left text-ink-muted" />
                                @if ($canApprove || $canDelete)
                                    <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($register['rows'] as $grant)
                                <tr class="border-b border-line-soft" wire:key="g-{{ $grant->id }}">
                                    <td data-cell="identity" class="px-6 py-3 text-left">
                                        <span class="block font-medium text-ink">{{ $grant->student?->fullName() }} <x-rte-badge :student="$grant->student" class="ml-1" /></span>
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
                                    @if ($canApprove || $canDelete)
                                        <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                            @if ($grant->status === FeeConcessionGrant::PENDING && $canApprove)
                                                <x-button wire:click="approve({{ $grant->id }})" variant="secondary" size="sm" :data-guide="$grant->id === $firstWaiting ? 'concession-approve' : null">{{ __('Approve') }}</x-button>
                                            @elseif ($grant->status === FeeConcessionGrant::ACTIVE && $canDelete)
                                                <x-button wire:click="startRevoke({{ $grant->id }})" variant="ghost" size="sm" :data-guide="$grant->id === $firstInForce ? 'concession-revoke' : null">{{ __('Revoke') }}</x-button>
                                            @endif
                                        </td>
                                    @endif
                                </tr>

                                @if ($canDelete && $revokingId === $grant->id)
                                    <tr class="border-b border-line-soft bg-surface-alt" wire:key="rv-{{ $grant->id }}">
                                        <td colspan="{{ ($canApprove || $canDelete) ? 7 : 6 }}" class="px-3 py-4">
                                            <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                                                <div class="flex-1">
                                                    <x-form.field name="revokeReason" :label="__('Why is this being taken away?')" wire:model="revokeReason"
                                                        :helper="__('What it has already given will be reversed on the student’s statement.')" required />
                                                </div>
                                                <div class="flex gap-2 pb-1">
                                                    <x-button wire:click="$set('revokingId', null)" variant="ghost" size="sm">{{ __('Cancel') }}</x-button>
                                                    <x-button wire:click="revoke" size="sm">{{ __('Revoke') }}</x-button>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                @elseif ($grant->status === FeeConcessionGrant::REVOKED && $grant->reason)
                                    <tr wire:key="rr-{{ $grant->id }}">
                                        <td colspan="{{ ($canApprove || $canDelete) ? 7 : 6 }}" class="pb-3 text-sm text-ink-muted">{{ $grant->reason }}</td>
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

    {{-- ================================================================ give --}}
    @if ($tab === 'give')
        {{-- Step 2: the student, the concession, from when. --}}
        @if ($canAdd)
            @if ($hasRules)
                <x-card :lift="false" tone="raised" accent="copper">
                    <x-fieldset :title="__('Give a concession')" :note="__('Pick the student, then which concession and from when. One that needs approval waits in step 3.')" :columns="2">
                        @if ($grantStudent)
                            <div class="sm:col-span-2 flex items-center justify-between gap-4 border border-line-soft bg-surface-alt px-4 py-3" data-guide="grant-student">
                                <span class="text-ink">
                                    <span class="font-medium">{{ $grantStudent->fullName() }}</span>
                                    <span class="t-num ml-2 text-sm text-ink-muted">{{ $grantStudent->admission_no }}</span>
                                </span>
                                <x-button wire:click="$set('grantStudentId', null)" variant="ghost" size="sm">{{ __('Change') }}</x-button>
                            </div>
                        @else
                            {{-- Search, then Class and Section: two dropdowns, never one. --}}
                            <div class="grid grid-cols-1 gap-5 sm:col-span-2 sm:grid-cols-3 lg:items-start" data-guide="grant-filters">
                                <x-form.field
                                    name="grantSearch" :label="__('Search')"
                                    wire:model.live.debounce.350ms="grantSearch"
                                    placeholder="{{ __('Name or admission number') }}"
                                />
                                <x-form.select name="grantClass" :label="__('Class')" :options="$grantClasses" :placeholder="__('All classes')" wire:model.live="grantClass" />
                                <x-form.select
                                    name="grantSection"
                                    :label="__('Section')"
                                    :options="$grantSections"
                                    :placeholder="$grantClass ? __('All sections') : __('Pick a class first')"
                                    :disabled="! $grantClass"
                                    wire:model.live="grantSection"
                                />
                            </div>

                            <div class="sm:col-span-2" data-guide="grant-student">
                                @if ($matches->isNotEmpty())
                                    <ul class="flex max-h-[28rem] flex-col overflow-y-auto border-t border-line-soft" aria-label="{{ __('Students') }}" dusk="grant-matches">
                                        @foreach ($matches->take(\App\Livewire\Fees\Concessions::GRANT_LIST_SIZE) as $match)
                                            @php $enrolment = $match->enrollments->first(); @endphp
                                            <li wire:key="gm-{{ $match->id }}">
                                                <button type="button" wire:click="chooseStudent({{ $match->id }})"
                                                    class="flex w-full flex-wrap items-baseline gap-x-3 gap-y-0.5 border-b border-line-soft px-2 py-2.5 text-left hover:bg-surface-alt">
                                                    <span class="font-medium text-ink">{{ $match->fullName() }} <x-rte-badge :student="$match" class="ml-1" /></span>
                                                    <span class="t-num text-sm text-ink-muted">{{ $match->admission_no }}</span>
                                                    <span class="text-sm text-ink-soft sm:ml-auto">{{ $enrolment?->classLabel() ?? '—' }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if ($matches->count() > \App\Livewire\Fees\Concessions::GRANT_LIST_SIZE)
                                        <p class="mt-2 text-sm text-ink-muted">{{ __('Only the first :count are shown. Choose a section or type a name to find the rest.', ['count' => \App\Livewire\Fees\Concessions::GRANT_LIST_SIZE]) }}</p>
                                    @endif
                                @elseif (mb_strlen(trim($grantSearch)) >= 2 || $grantClass)
                                    <p class="border-t border-line-soft px-2 py-4 text-body text-ink-muted">{{ __('No student of this session matches. Try another name, class or section.') }}</p>
                                @else
                                    <p class="border-t border-line-soft px-2 py-4 text-body text-ink-muted">{{ __('Choose a class, or type two letters of a name, to see the students.') }}</p>
                                @endif
                                @error('grantStudentId')
                                    <p class="mt-2 font-mono text-sm text-error">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                        <x-form.select
                            data-guide="grant-concession"
                            name="grantConcessionId" :label="__('Concession')"
                            :options="$rules->where('is_active', true)->mapWithKeys(fn ($r) => [$r->id => $r->name.' — '.Money::rupees((float) $r->amount)])->all()"
                            :placeholder="__('Pick one')"
                            wire:model="grantConcessionId" required
                        />
                        <div data-guide="grant-from">
                            @php [$sessionFrom, $sessionTo] = $this->grantFromRange(); @endphp
                            {{-- Only days of the current session: an older one is blocked. --}}
                            <x-form.date
                                name="grantFrom" :value="$grantFrom" :label="__('In force from')" wire:model="grantFrom" required
                                :min="$sessionFrom" :max="$sessionTo"
                                :earliest-message="__('Pick a date in this session. It cannot be before the session starts.')"
                                :latest-message="__('Pick a date in this session. It cannot be after the session ends.')"
                            />
                        </div>
                        <div class="sm:col-span-2">
                            <x-form.field name="grantReason" :label="__('Note')" wire:model="grantReason" :helper="__('Why this student, in a line.')" />
                        </div>
                    </x-fieldset>

                    <div class="mt-6 flex items-center justify-end gap-3 border-t border-line-soft pt-6">
                        <x-button wire:click="openGrant" variant="ghost">{{ __('Cancel') }}</x-button>
                        <x-button wire:click="grant" data-guide="grant-give">{{ __('Give') }}</x-button>
                    </div>
                </x-card>
            @else
                <x-card :lift="false" tone="raised" accent="copper" data-guide="grant-none">
                    <p class="text-body text-ink-muted">{{ __('There is no concession to give yet. Make one in step 1 first.') }}</p>
                    <div class="mt-4"><x-button wire:click="goToStep('rules')" size="sm">{{ __('Make concession types') }}</x-button></div>
                </x-card>
            @endif
        @else
            <x-card :lift="false" tone="raised" accent="copper" data-guide="grant-none">
                <p class="text-body text-ink-muted">{{ __('You can see who has a concession in step 3. Giving one needs the Add permission on Concession setup.') }}</p>
            </x-card>
        @endif

    @endif

    {{-- ================================================================== rules --}}
    @if ($tab === 'rules')
        @if ($editingId ? $canEdit : $canAdd)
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
                        <x-form.select lookup="concession_reason" name="form.reason_code" :label="__('Reason')" :options="$reasons" wire:model="form.reason_code" required />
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
                        <x-button wire:click="$set('showForm', false)" variant="ghost">{{ __('Cancel') }}</x-button>
                        <x-button wire:click="saveRule">{{ __('Save') }}</x-button>
                    </div>
                </x-card>
            @endif
        @endif

        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="mb-5 flex flex-wrap items-center justify-between gap-3 border-b border-line-soft pb-4" data-guide="concession-rules">
                <p class="text-lead text-ink">{{ __('Concession rules') }}</p>
                @if ($canAdd && ! $showForm)
                    <x-button wire:click="newRule" size="sm" data-guide="concession-new">{{ __('New concession') }}</x-button>
                @endif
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
                                @if ($canEdit || $canDelete)
                                    <th class="px-6 py-3 t-overline text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                                @endif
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
                                    @if ($canEdit || $canDelete)
                                        <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap" @if ($loop->first) data-guide="concession-edit" @endif>
                                            @if ($canEdit)
                                                <x-button wire:click="editRule({{ $rule->id }})" variant="ghost" size="sm">{{ __('Edit') }}</x-button>
                                            @endif
                                            @if ($canDelete && $rule->is_active)
                                                <x-button wire:click="retireRule({{ $rule->id }})" variant="ghost" size="sm">{{ __('Retire') }}</x-button>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    {{-- Back / Continue, the same as exam setup's step bar. --}}
    <div class="flex flex-col gap-3 border border-line-soft bg-surface-alt px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5" data-guide="concession-next">
        <p class="t-overline text-ink-muted">
            {{ $nextStep ? __('Next: :label', ['label' => $nextStep['label']]) : __('Last step') }}
        </p>
        <div class="flex flex-wrap gap-3">
            @if ($previousStep)
                <x-button variant="ghost" wire:click="goToStep('{{ $previousStep['key'] }}')">{{ __('Back') }}</x-button>
            @endif
            @if ($nextStep)
                <x-button wire:click="goToStep('{{ $nextStep['key'] }}')" :disabled="! $nextStep['action']">{{ __('Continue') }}</x-button>
            @endif
        </div>
    </div>
</div>
