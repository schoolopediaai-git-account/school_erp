<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Staff logins')"
        :subtitle="__('Every staff member\'s login on one page. Select people, then turn their login on or off, make logins for those who have none, or reset passwords - all at once.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            {{-- Everybody the filters leave, ticked or not. --}}
            <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export" data-guide="export">
                <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
            </x-button>
            <x-button variant="ghost" href="{{ route('staff.index') }}" wire:navigate data-guide="back">{{ __('Back to staff') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-logins" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Filters, all in the address bar, so a shared link opens the same list. --}}
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4" data-guide="filters">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Name, employee code, mobile or login email')"
                    wire:model.live.debounce.400ms="search"
                />

                <x-form.select
                    name="department"
                    :label="__('Department')"
                    :options="$departments"
                    :placeholder="__('All departments')"
                    wire:model.live="department"
                />

                <x-form.select
                    name="role"
                    :label="__('Role')"
                    :options="$roles"
                    keyed
                    :placeholder="__('All roles')"
                    wire:model.live="role"
                />

                <x-form.select
                    name="status"
                    :label="__('Login')"
                    :options="$statuses"
                    keyed
                    :placeholder="__('Any')"
                    wire:model.live="status"
                />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="t-overline text-ink-muted">
                    {{ trans_choice('{0}No staff|{1}1 person|[2,*]:count people', $people->total(), ['count' => $people->total()]) }}
                </p>

                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        </div>

        {{-- What the last action did, with every person it skipped and why. --}}
        @if ($result)
            <div class="mb-6 flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-sunk px-4 py-4" role="status" data-result data-guide="result">
                <div class="flex items-start justify-between gap-4">
                    <p class="text-body text-ink">
                        @switch($result['action'])
                            @case('on') {{ trans_choice('{0}No login was turned on.|{1}1 login was turned on.|[2,*]:count logins were turned on.', $result['done'], ['count' => $result['done']]) }} @break
                            @case('off') {{ trans_choice('{0}No login was turned off.|{1}1 login was turned off.|[2,*]:count logins were turned off.', $result['done'], ['count' => $result['done']]) }} @break
                            @case('make') {{ trans_choice('{0}No login was made.|{1}1 login was made.|[2,*]:count logins were made.', $result['done'], ['count' => $result['done']]) }} @break
                            @default {{ trans_choice('{0}No password was reset.|{1}1 password was reset.|[2,*]:count passwords were reset.', $result['done'], ['count' => $result['done']]) }}
                        @endswitch
                        @if ($result['skipped'] > 0)
                            {{ trans_choice('{1}1 person was skipped.|[2,*]:count people were skipped.', $result['skipped'], ['count' => $result['skipped']]) }}
                        @endif
                    </p>
                    <x-button variant="ghost" size="sm" wire:click="closeResult">{{ __('Close') }}</x-button>
                </div>

                @if (in_array($result['action'], ['make', 'reset'], true) && $result['done'] > 0)
                    <p class="text-sm text-ink-soft">
                        {{ __('They sign in with the email shown here and the password :password. They must choose a new password the first time.', ['password' => $defaultPassword]) }}
                    </p>
                @endif

                @if ($result['skips'] !== [])
                    <ul class="flex flex-col gap-1 text-sm text-ink-soft">
                        @foreach ($result['skips'] as $skip)
                            <li><span class="text-ink">{{ $skip['name'] }}</span> <span class="t-num text-ink-muted">{{ $skip['code'] }}</span> &middot; {{ $skip['reason'] }}</li>
                        @endforeach
                        @if ($result['skipped'] > count($result['skips']))
                            <li class="text-ink-muted">{{ __('and :count more.', ['count' => $result['skipped'] - count($result['skips'])]) }}</li>
                        @endif
                    </ul>
                @endif
            </div>
        @endif

        @if ($people->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nobody matches these filters. Clear them to see everyone.') }}
                    @else
                        {{ __('No staff yet. Add staff on the Staff page - each one gets a login by themselves when they have an email.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            @php
                $pageIds = $people->pluck('id')->all();
                $ticked = array_map('intval', $selected);
                $pageTicked = $allMatching || ($pageIds !== [] && array_diff($pageIds, $ticked) === []);
            @endphp

            {{-- The bar appears once somebody is ticked: how many, and the four actions. --}}
            @if ($allMatching || $ticked !== [])
                <div class="mb-4 flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3" data-bulk-bar data-guide="bulk-bar">
                    <p class="text-sm text-ink">
                        @if ($allMatching)
                            {{ trans_choice('{1}All 1 person is selected|[2,*]All :count people are selected', $chosen, ['count' => $chosen]) }}
                        @else
                            {{ trans_choice('{0}Nobody selected|{1}1 person selected|[2,*]:count people selected', $chosen, ['count' => $chosen]) }}
                            @if ($pageTicked && count($ticked) < $people->total())
                                &middot;
                                <button type="button" wire:click="selectAllMatching" class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">
                                    {{ __('Select all :count people', ['count' => $people->total()]) }}
                                </button>
                            @endif
                        @endif
                    </p>
                    <div class="flex flex-wrap gap-3">
                        <x-button size="sm" wire:click="ask('on')" wire:loading.attr="disabled">{{ __('Turn login on') }}</x-button>
                        <x-button variant="danger" size="sm" wire:click="ask('off')" wire:loading.attr="disabled">{{ __('Turn login off') }}</x-button>
                        <x-button variant="ghost" size="sm" wire:click="ask('make')" wire:loading.attr="disabled">{{ __('Make logins') }}</x-button>
                        <x-button variant="ghost" size="sm" wire:click="ask('reset')" wire:loading.attr="disabled">{{ __('Reset password to :password', ['password' => $defaultPassword]) }}</x-button>
                        <x-button variant="ghost" size="sm" wire:click="clearSelection">{{ __('Unselect all') }}</x-button>
                    </div>
                </div>
            @endif

            {{-- Wide content scrolls inside its own container; the body never does.
                 Below 768 each person is a card of their own (data-stack); on a
                 tablet the code and the name stay put while the rest scrolls. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $people->hasPages()])>
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 10.5rem">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline w-[10.5rem] py-3 pr-3 pl-6 font-medium whitespace-nowrap text-ink-muted" data-guide="tick">
                                <span class="inline-flex items-center gap-3">
                                    <input type="checkbox" class="h-4 w-4 accent-copper"
                                        aria-label="{{ __('Select everybody on this page') }}"
                                        @checked($pageTicked)
                                        @disabled($allMatching)
                                        wire:click="togglePage([{{ implode(',', $pageIds) }}])">
                                    {{ __('Code') }}
                                </span>
                            </th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Role') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Signs in with') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Login') }}</th>
                            <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Last seen') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($people as $person)
                            @php
                                $login = $person->user;
                                $isTicked = $allMatching || in_array($person->id, $ticked, true);
                                $seen = $login ? ($lastSeen[$login->id] ?? null) : null;
                            @endphp
                            <tr wire:key="login-{{ $person->id }}" @class(['border-b border-line-soft last:border-0', 'bg-surface-tint' => $isTicked])>
                                <td class="t-num w-[10.5rem] py-3 pr-3 pl-6 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Code') }}">
                                    <span class="inline-flex items-center gap-3">
                                        @if ($allMatching)
                                            <input type="checkbox" class="h-4 w-4 accent-copper" checked disabled aria-label="{{ __('Selected: :name', ['name' => $person->fullName()]) }}">
                                        @else
                                            <input type="checkbox" class="h-4 w-4 accent-copper" value="{{ $person->id }}" wire:model.live="selected"
                                                aria-label="{{ __('Select :name', ['name' => $person->fullName()]) }}">
                                        @endif
                                        {{ $person->employee_code }}
                                    </span>
                                </td>

                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="flex items-center gap-3">
                                        <x-person-photo :person="$person" size="sm" />
                                        <span class="min-w-0">
                                            <a href="{{ route('staff.login', $person) }}" wire:navigate class="font-medium text-ink transition-colors hover:text-copper-text">{{ $person->fullName() ?: __('No name') }}</a>
                                            <span class="block truncate text-sm text-ink-muted">{{ $person->lookupLabel('department_code') ?? __('No department') }}</span>
                                        </span>
                                    </span>
                                </td>

                                <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Role') }}">
                                    {{ $login?->role?->name ?? $person->role?->name ?? __('No role') }}
                                </td>

                                <td class="px-4 py-3 text-sm break-all" data-label="{{ __('Signs in with') }}">
                                    @if ($login)
                                        <span class="text-ink">{{ $login->email }}</span>
                                    @elseif ($person->email)
                                        <span class="text-ink-muted">{{ $person->email }}</span>
                                    @else
                                        <span class="text-ink-muted">{{ __('No email') }}</span>
                                    @endif
                                </td>

                                <td class="px-4 py-3" data-label="{{ __('Login') }}">
                                    {{-- The colour always comes with its word. --}}
                                    @if (! $login)
                                        <span class="t-overline bg-surface-sunk px-2 py-1 whitespace-nowrap text-ink-muted">{{ __('No login') }}</span>
                                        @if ($noLoginReasons[$person->id] ?? null)
                                            <span class="mt-1 block text-sm text-ink-muted">{{ $noLoginReasons[$person->id] }}</span>
                                        @endif
                                    @elseif ($login->isBlocked())
                                        <span class="t-overline bg-error-fill px-2 py-1 whitespace-nowrap text-error">{{ __('Off') }}</span>
                                    @else
                                        <span class="t-overline bg-success-fill px-2 py-1 whitespace-nowrap text-success">{{ __('On') }}</span>
                                        @if ($login->web_access === false)
                                            <span class="mt-1 block text-sm text-ink-muted">{{ __('Phone app only') }}</span>
                                        @elseif ($login->app_access === false)
                                            <span class="mt-1 block text-sm text-ink-muted">{{ __('School ERP only') }}</span>
                                        @endif
                                    @endif
                                    @if ($login?->mustChangePassword())
                                        <span class="mt-1 block text-sm text-warning">{{ __('Has not chosen own password yet') }}</span>
                                    @endif
                                </td>

                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Last seen') }}">
                                    @if (! $login)
                                        &mdash;
                                    @elseif ($seen)
                                        {{ $seen->timezone('Asia/Kolkata')->format('d/m/Y H:i') }}
                                    @else
                                        {{ __('Not seen') }}
                                    @endif
                                </td>

                                <td class="px-6 py-3" data-cell="actions">
                                    <div class="flex items-center justify-end" @if ($loop->first) data-guide="row-open" @endif>
                                        <x-button variant="ghost" size="sm" href="{{ route('staff.login', $person) }}" wire:navigate>
                                            {{ $login ? __('Open') : __('Give login') }}
                                        </x-button>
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

    {{-- Every action is deliberate: the dialog says how many people and what
         happens to them, never only "Are you sure?". --}}
    @if ($confirming)
        @php
            $count = $chosen;
            [$title, $body, $label, $variant] = match ($confirming) {
                'on' => [
                    trans_choice('{1}Turn on 1 login?|[2,*]Turn on :count logins?', $count, ['count' => $count]),
                    __('This turns on the login of :count people. They can sign in again with their own password. People who have no login are skipped.', ['count' => $count]),
                    __('Turn login on'),
                    'primary',
                ],
                'off' => [
                    trans_choice('{1}Turn off 1 login?|[2,*]Turn off :count logins?', $count, ['count' => $count]),
                    __('This turns off the login of :count people. They are signed out of the School ERP and the phone app at once, and cannot sign in until you turn the login on again. Nothing else is deleted. Your own login is never turned off.', ['count' => $count]),
                    __('Turn login off'),
                    'danger',
                ],
                'make' => [
                    trans_choice('{1}Make a login for 1 person?|[2,*]Make logins for :count people?', $count, ['count' => $count]),
                    __('Each person with no login gets one. They sign in with the email on their staff record and the password :password, and must choose a new password the first time. People with no email, or who already have a login, are skipped.', ['count' => $count, 'password' => $defaultPassword]),
                    __('Make logins'),
                    'primary',
                ],
                default => [
                    trans_choice('{1}Reset 1 password?|[2,*]Reset :count passwords?', $count, ['count' => $count]),
                    __('This sets the password of :count people to :password. They are signed out of the phone app and must choose a new password the next time they sign in. Your own password is never reset here.', ['count' => $count, 'password' => $defaultPassword]),
                    __('Reset passwords'),
                    'danger',
                ],
            };
        @endphp
        <div wire:key="confirm-{{ $confirming }}">
            <x-confirm :title="$title" :body="$body" :confirm="$label" action="run" cancel="cancel" :variant="$variant" />
        </div>
    @endif
</div>
