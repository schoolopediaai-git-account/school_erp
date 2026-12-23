<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Login access')"
        :subtitle="$user
            ? __('How :name signs in, from where, and what they can open. Their role decides the pages unless you change them here for this one person.', ['name' => $staff->fullName()])
            : __(':name has no login yet. Give one here and they can sign in with the email and password below.', ['name' => $staff->fullName()])"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" size="sm" href="{{ route('staff.index') }}" wire:navigate>{{ __('Back to staff') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide :id="$guideId" :steps="$guide" /></div>

    @include('livewire.partials.login-access.tabs')

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">

        {{-- Whose login this is, and where it stands at a glance. --}}
        <x-card tone="raised" accent="stone" :lift="false" class="self-start lg:col-span-4 xl:col-span-3" data-guide="person">
            <div class="flex flex-col items-start gap-4">
                <x-person-photo :person="$staff" size="md" />
                <div class="flex flex-col gap-1">
                    <p class="t-title text-xl">{{ $staff->fullName() }}</p>
                    <p class="text-sm text-ink-muted">{{ $staff->postLabel() }}</p>
                    <p class="t-num text-sm text-ink-muted">{{ $staff->employee_code }}</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    @if (! $user)
                        <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('No login yet') }}</span>
                    @elseif ($user->isBlocked())
                        <span class="t-overline bg-error-fill px-2 py-1 text-error">{{ __('Blocked') }}</span>
                    @else
                        <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Can sign in') }}</span>
                        @if (! $user->web_access)
                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('App only') }}</span>
                        @elseif (! $user->app_access)
                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('School ERP only') }}</span>
                        @endif
                    @endif
                </div>

                @if ($user)
                    <dl class="grid w-full grid-cols-[4.5rem_minmax(0,1fr)] gap-x-3 gap-y-1 text-sm">
                        <dt class="text-ink-muted">{{ __('Email') }}</dt>
                        <dd class="break-all text-ink">{{ $user->email }}</dd>
                        <dt class="text-ink-muted">{{ __('Role') }}</dt>
                        <dd class="text-ink">{{ $user->role?->name ?? __('None') }}</dd>
                    </dl>
                @endif

                <x-button variant="ghost" size="sm" href="{{ route('staff.edit', $staff) }}" wire:navigate>{{ __('Edit staff record') }}</x-button>
            </div>
        </x-card>

        <div class="flex min-w-0 flex-col gap-6 lg:col-span-8 xl:col-span-9">

            @if ($linkedParent)
                {{-- Linked to a parent record on Parents → Login access: in the
                     phone app this login can switch between Staff and Parent. --}}
                <x-card :title="__('Also a parent')" tone="raised" accent="stone" :lift="false" dusk="linked-parent">
                    <div class="-mt-2 flex flex-col gap-4">
                        <p class="text-body leading-6 text-ink-soft">
                            {{ __('This login is linked to the parent record of :parent. In the phone app they can switch to Parent and see only these children.', ['parent' => $linkedParent->name]) }}
                        </p>
                        <ul class="flex flex-col gap-3">
                            @forelse ($linkedChildren as $child)
                                <li wire:key="linked-child-{{ $child->id }}" class="flex items-center gap-3">
                                    <x-student-photo :student="$child" size="xs" />
                                    <span class="flex min-w-0 flex-col">
                                        <span class="flex min-w-0 items-center"><span class="truncate text-body text-ink">{{ $child->fullName() }}</span><x-rte-badge :student="$child" class="ml-1 shrink-0" /></span>
                                        <span class="t-num text-sm text-ink-muted">{{ $child->admission_no }} · {{ $child->currentEnrollment?->classLabel() ?? __('No class this session') }}</span>
                                    </span>
                                </li>
                            @empty
                                <li class="text-body text-ink-soft">{{ __('No children under this Parent ID.') }}</li>
                            @endforelse
                        </ul>
                        <p class="text-sm leading-5 text-ink-muted">{{ __('To unlink, open the parent’s login. Removing this staff login also unlinks it; the parent record stays.') }}</p>
                        @can('parents.logins')
                            <div>
                                <x-button variant="ghost" size="sm" href="{{ route('parents.login', $linkedParent->family_id) }}" wire:navigate>{{ __('Open parent login') }}</x-button>
                            </div>
                        @endcan
                    </div>
                </x-card>
            @endif

            @include('livewire.partials.login-access.handover')

            @if (! $user)
                <x-card :title="__('Give a login')" tone="raised" :lift="false" data-guide="give-login">
                    <form wire:submit="create" class="flex flex-col gap-6">
                        <x-form.field name="form.email" type="email" :label="__('Email')" required autocomplete="off" data-guide="login-email"
                            :helper="__('What they type to sign in. Filled from the staff record where there is one.')"
                            wire:model="form.email" />
                        <div data-guide="login-role">
                            <x-form.select name="form.role_id" :label="__('Role')" :options="$roles" :keyed="true" required
                                :helper="__('Decides what they can see and do. The staff record takes the same role.')"
                                wire:model="form.role_id" />
                        </div>
                        <div class="flex items-end gap-3">
                            <x-form.field name="form.password" :label="__('Password')" required autocomplete="new-password" data-guide="login-password"
                                :helper="__('At least 8 characters. A suggested one is filled in.')"
                                wire:model="form.password" />
                            <x-button variant="ghost" size="sm" wire:click="suggest" class="mb-7 shrink-0" data-guide="suggest">{{ __('Suggest') }}</x-button>
                        </div>

                        <div>
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="create" data-guide="give-login-button">{{ __('Give login') }}</x-button>
                        </div>
                    </form>
                </x-card>
            @else
                @include('livewire.partials.login-access.panel', [
                    'detailsView' => 'livewire.staff.login-details',
                    'removeHint' => __('For someone who has left for good. Their staff record, attendance and the tasks given to them stay. Their own to-do notes and notifications go with the login.'),
                ])
            @endif
        </div>
    </div>

    @include('livewire.partials.login-access.confirm-revoke')
</div>
