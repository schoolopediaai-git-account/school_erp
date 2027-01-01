{{--
 | Members (L-12).
 |
 | Who may borrow from the library chosen on the switcher: students of its
 | classes (and staff, on their own tab), with where each one stands and the
 | books they hold. When the library makes its students members by itself
 | the page says so first, so nobody goes looking for an enrol button they
 | do not need.
--}}
@use('App\Services\Library\LibraryMembershipService', 'Membership')
@php
    $chips = [
        Membership::STANDING_MEMBER => [__('Member'), 'bg-success-fill text-success'],
        Membership::STANDING_NOT_MEMBER => [__('Not a member'), 'bg-surface-sunk text-ink-muted border border-line'],
        Membership::STANDING_BLOCKED => [__('Stopped from taking books'), 'bg-error-fill text-error'],
    ];
    $isStaffTab = $tab === 'staff';
    $canBlock = Gate::allows('library.members:edit');
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Members')"
        :subtitle="__('Who can take books from this library: students of its classes, and staff. The admission number or employee code is the member number. The school ID card works as the library card.')"
    >
        <x-slot:actions>
            <livewire:library.library-switcher />
            @if ($canAdd)
                <x-button wire:click="openAdd" wire:loading.attr="disabled" wire:target="openAdd" dusk="add-member">{{ __('Add member') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (! $library)
        <x-card :title="__('No library yet')" tone="raised" accent="stone" :lift="false">
            <p class="text-body leading-6 text-ink-soft">{{ __('No library is set up for you yet. The admin can add a library and its librarian on Library setup.') }}</p>
        </x-card>
    @else
        {{-- How students become members here, before anything else. --}}
        @if ($isStaffTab && ($library->auto_membership || ! $library->staff_allowed))
            <div class="flex flex-col gap-2 border-l-[3px] border-l-success bg-success-fill px-5 py-4" role="status" dusk="auto-membership">
                <p class="t-overline text-success">{{ __('Members automatically') }}</p>
                <p class="text-body leading-6 text-ink">
                    {{ $library->staff_allowed
                        ? __('Every working staff member can take books from :library. There is nothing to add. If someone should not take books, stop them here.', ['library' => $library->name])
                        : __('Staff cannot take books from :library. The staff shown here took books before this was turned off in Library setup.', ['library' => $library->name]) }}
                </p>
            </div>
        @elseif (! $isStaffTab && $library->auto_membership)
            <div class="flex flex-col gap-2 border-l-[3px] border-l-success bg-success-fill px-5 py-4" role="status" dusk="auto-membership">
                <p class="t-overline text-success">{{ __('Members automatically') }}</p>
                <p class="text-body leading-6 text-ink">
                    {{ __('All students of these classes are members of :library automatically — new admissions too. There is nothing to add. If a student should not take books, stop them here.', ['library' => $library->name]) }}
                </p>
            </div>
        @else
            <div class="flex flex-col gap-2 border-l-[3px] border-l-amber bg-amber-fill px-5 py-4" role="status" dusk="manual-membership">
                <p class="t-overline text-copper-text">{{ __('Members are made here') }}</p>
                <p class="text-body leading-6 text-ink">
                    {{ $isStaffTab
                        ? __('This list shows members only. Press Add member to see the staff who are not members yet and add them.')
                        : __('This list shows members only. Press Add member to see the students who are not members yet and add them.') }}
                </p>
            </div>
        @endif

        <x-card tone="raised" accent="copper" :lift="false">
            @if ($staffTab)
                <div class="mb-6 flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist">
                    @foreach (['students' => __('Students'), 'staff' => __('Staff')] as $key => $label)
                        <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="showTab('{{ $key }}')" dusk="tab-{{ $key }}" @class([
                            't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                            'border-copper text-copper-text' => $tab === $key,
                            'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                        ])>{{ $label }}</button>
                    @endforeach
                </div>
            @endif

            {{-- Filters, all in the URL. --}}
            <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
                <div class="lg:max-w-xs lg:flex-1">
                    <x-form.field
                        name="search"
                        :label="__('Search')"
                        :placeholder="$isStaffTab ? __('Name or employee code') : __('Name or admission number')"
                        wire:model.live.debounce.300ms="search"
                        autocomplete="off"
                    />
                </div>

                @unless ($isStaffTab)
                    <div class="grid grid-cols-2 gap-4 sm:gap-6 lg:w-auto">
                        <x-form.select
                            name="class"
                            :label="__('Class')"
                            :options="$classes"
                            keyed
                            :placeholder="__('All classes')"
                            class="lg:w-40"
                            wire:model.live="class"
                        />
                        <x-form.select
                            name="section"
                            :label="__('Section')"
                            :options="$sections"
                            keyed
                            :placeholder="$class ? __('All sections') : __('Select section')"
                            :disabled="! $class"
                            class="lg:w-40"
                            wire:model.live="section"
                        />
                    </div>
                @endunless

                <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                    <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,showTab">
                        {{ $isStaffTab
                            ? trans_choice('{0}No staff|{1}1 member of staff|[2,*]:count staff', $people->total(), ['count' => $people->total()])
                            : trans_choice('{0}No students|{1}1 student|[2,*]:count students', $people->total(), ['count' => $people->total()]) }}
                    </p>
                    <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,showTab">{{ __('Searching…') }}</p>
                </div>
            </div>

            @if ($people->isEmpty())
                <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ $isStaffTab ? __('No staff found') : __('No students found') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        @if ($search !== '' || $class)
                            {{ __('Nothing matches. Clear the search or pick another class.') }}
                        @elseif ($isStaffTab)
                            {{ $library->auto_membership ? __('No working staff yet. Add staff on the Staff directory.') : __('No staff members yet. Press Add member to add staff.') }}
                        @elseif ($classes === [])
                            {{ __(':library has no classes yet. Add classes to it on Library setup.', ['library' => $library->name]) }}
                        @else
                            {{ $library->auto_membership ? __('No students are in this library’s classes this session.') : __('No members yet. Press Add member to add students.') }}
                        @endif
                    </p>
                </div>
            @else
                <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $people->hasPages()])>
                    <table class="w-full min-w-3xl border-collapse text-body" data-stack data-pin="2">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline w-36 px-6 py-3 font-medium text-ink-muted">{{ $isStaffTab ? __('Employee code') : __('Admission no.') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ $isStaffTab ? __('Post') : __('Class') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Books they have') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($people as $person)
                                @php
                                    $s = $standings[$person->id];
                                    [$chipLabel, $chipClass] = $chips[$s['standing']];
                                    $who = ($isStaffTab ? 'staff:' : 'student:').$person->id;
                                @endphp
                                <tr wire:key="person-{{ $who }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="t-num px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ $isStaffTab ? __('Employee code') : __('Admission no.') }}">
                                        {{ $isStaffTab ? $person->employee_code : $person->admission_no }}
                                    </td>
                                    <td class="px-4 py-3" data-cell="identity">
                                        <span class="flex items-center gap-3">
                                            <x-person-photo :person="$person" size="xs" />
                                            <span class="font-medium text-ink">{{ $person->fullName() }}@unless ($isStaffTab) <x-rte-badge :student="$person" class="ml-1" />@endunless</span>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-ink-soft" data-label="{{ $isStaffTab ? __('Post') : __('Class') }}">
                                        {{ $isStaffTab ? ($person->postLabel() ?: '—') : ($person->currentEnrollment?->classLabel() ?? __('Not enrolled')) }}
                                    </td>
                                    <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                        <span class="t-overline inline-block px-2 py-0.5 whitespace-nowrap {{ $chipClass }}">{{ $chipLabel }}</span>
                                        @if ($s['standing'] === Membership::STANDING_BLOCKED && $s['member']?->block_reason)
                                            <span class="block pt-1 text-sm text-ink-muted">{{ $s['member']->block_reason }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-3 text-right" data-label="{{ __('Books they have') }}">
                                        <span class="text-ink">{{ $s['books'] }}</span>
                                        @if ($s['late'] > 0)
                                            <span class="block text-sm text-error">{{ trans_choice('{1}1 late|[2,*]:count late', $s['late'], ['count' => $s['late']]) }}</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-3" data-cell="actions">
                                        <div class="flex items-center justify-end">
                                            <x-row-actions :actions="[
                                                $s['standing'] !== Membership::STANDING_NOT_MEMBER && Gate::allows('library.counter')
                                                    ? ['label' => __('Open at the Counter'), 'href' => route('library.counter', ['who' => $who])]
                                                    : null,
                                                $s['standing'] === Membership::STANDING_MEMBER && $canBlock
                                                    ? ['label' => __('Stop from taking books'), 'click' => 'confirmBlock(\''.$who.'\')', 'danger' => true]
                                                    : null,
                                                $s['standing'] === Membership::STANDING_BLOCKED && $canBlock
                                                    ? ['label' => __('Allow books again'), 'click' => 'unblock('.$s['member']->id.')']
                                                    : null,
                                            ]" />
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($people->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $people->links() }}</div>
                @endif
            @endif
        </x-card>
    @endif

    {{-- Add member: the students who are not members yet. --}}
    @if ($adding && $toAdd)
        <x-drawer close="closeAdd" wire:key="add-member-drawer" :label="__('Add member')" dusk="add-drawer">
            <x-slot:header>
                <h2 class="t-title text-xl">{{ __('Add member') }}</h2>
                <p class="pt-1 text-body text-ink-muted">{{ $isStaffTab ? __('Staff who are not members of :library yet.', ['library' => $library->name]) : __('Students who are not members of :library yet.', ['library' => $library->name]) }}</p>
            </x-slot:header>

            <div class="flex flex-wrap items-end gap-x-6 gap-y-4">
                <div class="w-full sm:w-64">
                    <x-form.field name="addSearch" :label="__('Search')" :placeholder="$isStaffTab ? __('Name or employee code') : __('Name or admission number')" wire:model.live.debounce.300ms="addSearch" autocomplete="off" />
                </div>
                @unless ($isStaffTab)
                <div class="w-full sm:w-44">
                    <x-form.select name="addClass" :label="__('Class')" :options="$classes" keyed :placeholder="__('All classes')" wire:model.live="addClass" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="addSection" :label="__('Section')" :options="$addSections" keyed :placeholder="$addClass ? __('All sections') : __('Select section')" :disabled="! $addClass" wire:model.live="addSection" />
                </div>
                @endunless
                <p class="t-overline pb-2 text-ink-muted" dusk="add-count">{{ $isStaffTab ? trans_choice('{0}No staff|{1}1 member of staff|[2,*]:count staff', $toAdd->total(), ['count' => $toAdd->total()]) : trans_choice('{0}No students|{1}1 student|[2,*]:count students', $toAdd->total(), ['count' => $toAdd->total()]) }}</p>
            </div>

            @if ($toAdd->isEmpty())
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8 text-body text-ink-soft">
                    {{ $isStaffTab
                        ? ($addSearch !== '' ? __('Nobody here to add. Clear the search.') : __('Every working staff member is a member already.'))
                        : ($addSearch !== '' || $addClass ? __('Nobody here to add. Clear the search or pick another class.') : __('Every student of this library’s classes is a member already.')) }}
                </p>
            @else
                <div class="overflow-x-auto border border-line-soft bg-surface-raised">
                    <table class="w-full min-w-3xl border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="w-12 px-6 py-3">
                                    <input type="checkbox" class="h-4 w-4 accent-copper" aria-label="{{ __('Select all') }}" title="{{ __('Select all') }}" @checked(count($selected) >= $toAdd->total()) wire:click="toggleAll" wire:key="select-all-{{ count($selected) >= $toAdd->total() ? 'on' : 'off' }}" />
                                </th>
                                <th class="t-overline w-44 px-4 py-3 font-medium text-ink-muted">{{ $isStaffTab ? __('Employee code') : __('Admission no.') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                                @if ($isStaffTab)
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Post') }}</th>
                                @else
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Roll no.') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Father') }}</th>
                                @endif
                                <th class="px-6 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($toAdd as $one)
                                @php $isPicked = in_array($one->id, $selected, true); @endphp
                                <tr wire:key="add-{{ $one->id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="w-12 px-6 py-3" data-label="{{ __('Select') }}"><input type="checkbox" class="h-4 w-4 accent-copper" @checked($isPicked) wire:key="select-{{ $one->id }}-{{ $isPicked ? 'on' : 'off' }}" wire:click="toggleSelected({{ $one->id }})" aria-label="{{ __('Select :name', ['name' => $one->fullName()]) }}" dusk="select-{{ $one->id }}" /></td>
                                    <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ $isStaffTab ? __('Employee code') : __('Admission no.') }}">{{ $isStaffTab ? $one->employee_code : $one->admission_no }}</td>
                                    <td class="px-4 py-3" data-cell="identity">
                                        <span class="flex items-center gap-3">
                                            <x-person-photo :person="$one" size="xs" />
                                            <span class="font-medium text-ink">{{ $one->fullName() }}@unless ($isStaffTab) <x-rte-badge :student="$one" class="ml-1" />@endunless</span>
                                        </span>
                                    </td>
                                    @if ($isStaffTab)
                                        <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Post') }}">{{ $one->postLabel() ?: '—' }}</td>
                                    @else
                                    <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Class') }}">{{ $one->currentEnrollment?->classLabel() ?? '—' }}</td>
                                    <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Roll no.') }}">{{ $one->currentEnrollment?->roll_no ?: '—' }}</td>
                                    <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Father') }}">{{ $one->father?->name ?: '—' }}</td>
                                    @endif
                                    <td class="px-6 py-3 text-right" data-cell="actions">
                                        <x-button size="sm" variant="ghost" wire:click="addOne({{ $one->id }})" wire:loading.attr="disabled" wire:target="addOne({{ $one->id }})" dusk="add-{{ $one->id }}">{{ __('Add') }}</x-button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($toAdd->hasPages())
                    <div>{{ $toAdd->links() }}</div>
                @endif
            @endif

            <x-slot:footer>
                <x-button wire:click="addSelected" wire:loading.attr="disabled" wire:target="addSelected" :disabled="$selected === []" dusk="add-selected">
                    <span wire:loading.remove wire:target="addSelected">{{ $selected === [] ? __('Add members') : trans_choice('{1}Add 1 member|[2,*]Add :count members', count($selected), ['count' => count($selected)]) }}</span>
                    <span wire:loading wire:target="addSelected">{{ __('Adding…') }}</span>
                </x-button>
                @if ($toAdd->total() > 0)
                    <x-button variant="ghost" wire:click="toggleAll" wire:loading.attr="disabled" wire:target="toggleAll" dusk="select-all">{{ count($selected) >= $toAdd->total() ? __('Unselect all') : __('Select all :count', ['count' => $toAdd->total()]) }}</x-button>
                @endif
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($blockingPerson)
        <x-confirm
            :title="__('Stop :name from taking books?', ['name' => $blockingPerson->fullName()])"
            :body="__('The Counter will not give :name any book until you allow them again here. They can still give back the books they already have.', ['name' => $blockingPerson->fullName()])"
            :confirm="__('Yes, stop')"
            action="block"
            cancel="cancelBlock"
        >
            <div class="mt-5">
                <x-form.textarea name="blockReason" :label="__('Why?')" :helper="__('This is shown at the Counter, e.g. “Tore two books”')" rows="2" wire:model="blockReason" required dusk="block-reason" />
            </div>
        </x-confirm>
    @endif
</div>
