<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Parent login access')"
        :subtitle="__('Parent ID :code. Each parent signs in on their own and sees only these children - whatever pages the parent role is given on Settings → Permissions.', ['code' => $family->code])"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" size="sm" href="{{ route('parents.index') }}" wire:navigate>{{ __('Back to parents') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide :id="$guideId" :steps="$guide" /></div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">

        {{-- The family: which parent this page is on, and the children their
             login reaches. --}}
        <div class="flex flex-col gap-6 self-start lg:col-span-4 xl:col-span-3">
            <x-card :title="__('Parents')" tone="raised" accent="stone" :lift="false" data-guide="parents">
                @if ($parents->isEmpty())
                    <p class="-mt-2 text-body leading-6 text-ink-soft">{{ __('No parent is recorded for this family yet. Add one on the Parents page first.') }}</p>
                @else
                    <ul class="-mx-6 -mt-2 flex flex-col">
                        @foreach ($parents as $parent)
                            <li wire:key="parent-{{ $parent->id }}">
                                <button type="button" wire:click="pickParent({{ $parent->id }})"
                                    aria-pressed="{{ $guardian?->id === $parent->id ? 'true' : 'false' }}"
                                    @class([
                                        'flex w-full items-center gap-3 border-l-[3px] px-6 py-3 text-left transition-colors duration-200',
                                        'border-l-copper bg-surface-tint' => $guardian?->id === $parent->id,
                                        'border-l-transparent hover:bg-surface-alt' => $guardian?->id !== $parent->id,
                                    ])>
                                    <x-guardian-photo :guardian="$parent" size="xs" />
                                    <span class="flex min-w-0 flex-1 flex-col">
                                        <span class="truncate text-body text-ink">{{ $parent->name }}</span>
                                        <span class="text-sm text-ink-muted">{{ $parent->relationshipLabel() }}</span>
                                    </span>
                                    @if (! $parent->user)
                                        <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('No login') }}</span>
                                    @elseif ($parent->user->staff)
                                        <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink">{{ __('Staff login') }}</span>
                                    @elseif ($parent->user->isBlocked())
                                        <span class="t-overline bg-error-fill px-1.5 py-0.5 text-error">{{ __('Blocked') }}</span>
                                    @else
                                        <span class="t-overline bg-success-fill px-1.5 py-0.5 text-success">{{ __('Login') }}</span>
                                    @endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>

            <x-card :title="__('Sees these children')" tone="raised" accent="stone" :lift="false" data-guide="children">
                <ul class="-mt-2 flex flex-col gap-3">
                    @forelse ($children as $child)
                        <li wire:key="child-{{ $child->id }}" class="flex items-center gap-3">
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
            </x-card>
        </div>

        <div class="flex min-w-0 flex-col gap-6 lg:col-span-8 xl:col-span-9">
            @if ($guardian)
                <div class="flex flex-wrap items-center gap-3">
                    <x-guardian-photo :guardian="$guardian" size="sm" />
                    <div class="flex flex-col">
                        <p class="t-title text-xl">{{ $guardian->name }}</p>
                        <p class="text-sm text-ink-muted">
                            {{ $guardian->relationshipLabel() }}@if ($guardian->mobile) · <span class="t-num">{{ $guardian->mobile }}</span>@endif
                        </p>
                    </div>
                    <div class="ml-auto flex flex-wrap gap-2">
                        @if (! $user)
                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('No login yet') }}</span>
                        @elseif ($staffLogin)
                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink">{{ __('Linked to staff login') }}</span>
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
                </div>

                @if ($staffLogin)
                    {{-- A member of staff's own login, linked to this parent: managed
                         on Staff, only unlinked here. --}}
                    <x-card :title="__('Staff login: :name', ['name' => $staffLogin->name])" tone="raised" :lift="false" data-guide="staff-login" dusk="linked-staff-login">
                        <div class="-mt-2 flex flex-col gap-4">
                            <p class="text-body leading-6 text-ink-soft">
                                {{ __(':name signs in with their staff login, :email. In the phone app they can switch between Staff and Parent; as Parent they see only this family’s children.', ['name' => $staffLogin->name, 'email' => $staffLogin->email]) }}
                            </p>
                            <p class="text-sm leading-5 text-ink-muted">{{ __('Password, blocking and pages of this login are changed on Staff → Login access, not here.') }}</p>
                            <div class="flex flex-wrap gap-3">
                                @can('staff.logins')
                                    <x-button variant="ghost" size="sm" href="{{ route('staff.login', $staffLogin->staff) }}" wire:navigate>{{ __('Open staff login') }}</x-button>
                                @endcan
                                <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingUnlink', true)" dusk="unlink-staff">{{ __('Unlink') }}</x-button>
                            </div>
                        </div>
                    </x-card>
                @else
                    @include('livewire.partials.login-access.tabs')

                    @include('livewire.partials.login-access.handover')
                @endif

                @if (! $user)
                    <x-card :title="__('Give a login')" tone="raised" :lift="false" data-guide="give-login">
                        <form wire:submit="create" class="flex flex-col gap-6">
                            <x-form.field name="form.email" type="email" :label="__('Email')" required autocomplete="off" data-guide="login-email"
                                :helper="__('What they type to sign in. Filled from the parent’s record where there is one.')"
                                wire:model.blur="form.email" />
                            @if ($staffMatch)
                                {{-- The email is a member of staff's own login: link it
                                     rather than refuse it as taken. --}}
                                <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3" dusk="staff-match">
                                    <p class="text-body leading-6 text-ink">{{ __('This email is the login of staff member :name. Link it so they can switch to Parent in the app.', ['name' => $staffMatch->name]) }}</p>
                                    <div>
                                        <x-button variant="secondary" size="sm" wire:click="$set('confirmingLink', true)" dusk="link-staff">{{ __('Link to staff login') }}</x-button>
                                    </div>
                                </div>
                            @endif
                            <div class="flex items-end gap-3">
                                <x-form.field name="form.password" :label="__('Password')" required autocomplete="new-password" data-guide="login-password"
                                    :helper="__('The school’s first password, :password, is filled in - the same as for staff. They must choose their own the first time they sign in.', ['password' => \App\Support\Auth\DefaultPassword::value()])"
                                    wire:model="form.password" />
                                <x-button variant="ghost" size="sm" wire:click="suggest" class="mb-7 shrink-0" data-guide="suggest">{{ __('Suggest') }}</x-button>
                            </div>
                            <p class="text-sm leading-5 text-ink-muted">{{ __('The login has the parent role. What it can open is set on Settings → Permissions; on every page it sees only these children.') }}</p>

                            @unless ($staffMatch)
                                <div>
                                    <x-button type="submit" wire:loading.attr="disabled" wire:target="create" data-guide="give-login-button">{{ __('Give login') }}</x-button>
                                </div>
                            @endunless
                        </form>
                    </x-card>
                @elseif (! $staffLogin)
                    @include('livewire.partials.login-access.panel', [
                        'detailsView' => 'livewire.parents.login-details',
                        'removeHint' => __('For a parent who should not sign in any more. Their record and the children’s stay. Their notifications go with the login.'),
                    ])
                @endif
            @endif
        </div>
    </div>

    @unless ($staffLogin)
        @include('livewire.partials.login-access.confirm-revoke')
    @endunless

    @if ($confirmingLink && $staffMatch && $guardian)
        <x-confirm
            :title="__('Link :staff to :parent?', ['staff' => $staffMatch->name, 'parent' => $guardian->name])"
            :body="__(':staff keeps their staff login and password. In the phone app they can switch to Parent and see this family’s children: :children. The School ERP website stays staff only.', ['staff' => $staffMatch->name, 'children' => $children->map->fullName()->implode(', ') ?: __('none yet')])"
            :confirm="__('Link to staff login')"
            action="linkStaff"
            variant="primary"
            cancel="$set('confirmingLink', false)"
        />
    @endif

    @if ($confirmingUnlink && $staffLogin)
        <x-confirm
            :title="__('Unlink :name?', ['name' => $staffLogin->name])"
            :body="__(':name can no longer switch to Parent for this family in the phone app. Their staff login, password and pages stay as they are.', ['name' => $staffLogin->name])"
            :confirm="__('Unlink')"
            action="unlinkStaff"
            cancel="$set('confirmingUnlink', false)"
        />
    @endif
</div>
