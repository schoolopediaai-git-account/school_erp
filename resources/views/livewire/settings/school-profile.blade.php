<div class="flex flex-col gap-10">
    {{-- Without Edit the details are shown, not changed: the fields are
         disabled and there is nothing to save or upload. --}}
    @php $canEdit = Gate::allows('settings.school:edit'); @endphp
    <x-page-header
        :title="__('School details')"
        :subtitle="__('These print on every marksheet, transfer certificate, receipt and ID card. A typo here is a typo on a legal document.')"
    >
        @if ($canEdit)
            <x-slot:actions>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save details') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if ($errors->any())
        <div class="border-l-[3px] border-l-error bg-error-fill px-6 py-4" role="alert">
            <p class="t-overline text-error">
                {{ trans_choice('{1}1 field needs attention|[2,*]:count fields need attention', $errors->count(), ['count' => $errors->count()]) }}
            </p>
            <ul class="mt-2 flex flex-col gap-1 text-body text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Every section of the page is a white card with a coloured top rule -
         the dashboard's card (x-card tone="raised"), so the form reads as
         panels on the tinted canvas rather than fields floating on it. --}}
    <div class="flex flex-col gap-8">
        <fieldset @disabled(! $canEdit) class="contents">
        <x-card :lift="false" :title="__('Identity')" tone="raised" accent="copper">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('The name is printed exactly as typed — including capitalisation.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-form.field name="form.name" :label="__('School name')" required wire:model="form.name" />
                </div>
                <x-form.field name="form.code" :label="__('School code')" :helper="__('Your own internal code, if you use one')" wire:model="form.code" />
                <x-form.select lookup="board" name="form.board" :label="__('Main board')" :options="$boards" keyed required :helper="__('Sets report cards, TCs and the board rules')" wire:model.live="form.board" />
                @php
                    $prefix = \App\Models\School::normaliseAdmissionPrefix($form['admission_prefix'] ?? null);
                @endphp
                <x-form.field
                    name="form.admission_prefix"
                    :label="__('Number prefix')"
                    maxlength="10"
                    autocomplete="off"
                    :helper="__('Letters and digits. Admission numbers look like :admission, staff codes like :staff, Parent IDs like :parent', [
                        'admission' => ($prefix ? $prefix.'-' : '').'00001',
                        'staff' => \App\Models\School::staffCodeFor($prefix, 1),
                        'parent' => \App\Models\School::parentCodeFor($prefix, 1),
                    ])"
                    wire:model.live.debounce.400ms="form.admission_prefix"
                />
                <x-form.field name="form.affiliation_no" :label="__('Affiliation number')" :helper="__('CBSE affiliation or ICSE school code')" wire:model="form.affiliation_no" />
                <x-form.field name="form.udise_code" :label="__('UDISE code')" inputmode="numeric" maxlength="11" :helper="__('11 digits')" wire:model="form.udise_code" />
                <x-form.field name="form.principal_name" :label="__('Principal')" :helper="__('Signs the transfer certificate')" wire:model="form.principal_name" />
                <x-form.field name="form.established_year" :label="__('Established')" inputmode="numeric" maxlength="4" wire:model="form.established_year" />
            </div>

            {{-- The boards a student may be on. The main board is always
                 one of them, so its box is ticked and cannot be cleared. --}}
            <div class="mt-8 flex flex-col gap-3 border-t border-line-soft pt-6" role="group" aria-labelledby="school-boards-label" data-school-boards>
                <p id="school-boards-label" class="t-overline text-ink-muted">{{ __('Boards this school offers') }}</p>
                <div class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($boardChoices as $code => $label)
                        @php $isMain = $code === ($form['board'] ?? null); @endphp
                        <label wire:key="board-{{ $code }}" @class(['flex items-center gap-3 text-body text-ink', 'cursor-pointer' => ! $isMain])>
                            <input type="checkbox" value="{{ $code }}" wire:model="form.boards" @disabled($isMain) @checked($isMain) class="h-4 w-4 shrink-0 accent-copper disabled:opacity-60" />
                            <span>{{ $label }}</span>
                            @if ($isMain)
                                <span class="t-overline text-copper-text">{{ __('Main') }}</span>
                            @endif
                        </label>
                    @endforeach
                </div>
                @error('form.boards')
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @else
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('The main board above sets report cards, TCs and rules; tick the others this school also teaches.') }}</p>
                @enderror
            </div>
        </x-card>

        {{-- RTE in one place (owner, 2026-10-06): the seats kept and what
             the government pays a child for the session open in the header.
             The rate used to sit on Fee setup; it is saved with Save details
             through RteService, the same path as before. Which fees the
             government pays is still ticked per student on Collect fees. --}}
        {{-- #rte: the "Government rate per child" tile on RTE claims opens
             here; wire:navigate does not jump to a hash, so the card does. --}}
        <x-card
            :lift="false" :title="__('RTE')" tone="raised" accent="stone" dusk="rte-group"
            id="rte" class="scroll-mt-24"
            x-data x-init="if (window.location.hash === '#rte') $nextTick(() => $el.scrollIntoView({ block: 'start' }))"
        >
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('Tick the fees the government pays for each RTE student on Collect fees. Anything above the government’s rate is given up by the school.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <x-form.field
                    name="form.rte_quota_percent"
                    :label="__('RTE quota (%)')"
                    inputmode="decimal"
                    maxlength="5"
                    :helper="__('Share of entry-class seats kept for RTE, shown on the admission form. Usually 25%.')"
                    wire:model="form.rte_quota_percent"
                />
                <x-form.money
                    name="rteRate"
                    :label="__('Government rate per child (₹ / year)')"
                    :placeholder="__('No limit')"
                    :helper="$rteSession
                        ? __('For :session, the session open in the header. Blank - the whole covered fee is claimed.', ['session' => $rteSession])
                        : __('This session. Blank - the whole covered fee is claimed.')"
                    wire:model="rteRate"
                    dusk="rte-rate"
                />
            </div>

            <p class="mt-6 text-sm leading-6 text-ink-muted">{{ __('The claim is the covered fees or this rate, whichever is lower. A change applies when a student’s RTE fees are next saved, or when fees:rte-sync runs.') }}</p>
        </x-card>

        {{-- The limits a teacher gets on the timetable until they are given
             their own on Teacher load (owner, 2026-10-27). --}}
        <x-card :lift="false" :title="__('Teacher limits for the timetable')" tone="raised" accent="amber" dusk="teacher-limits-group">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('The timetable never gives a teacher more than this. Change it for one teacher on Timetable → Teacher load.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-3">
                <x-form.field name="form.teacher_max_per_day" type="number" min="1" max="12" :label="__('Periods a day')" required wire:model="form.teacher_max_per_day" />
                <x-form.field name="form.teacher_max_per_week" type="number" min="1" max="60" :label="__('Periods a week')" required wire:model="form.teacher_max_per_week" />
                <x-form.field name="form.teacher_max_in_a_row" type="number" min="1" max="12" :label="__('Periods in a row')" required wire:model="form.teacher_max_in_a_row" />
            </div>

            <label class="mt-6 flex max-w-3xl items-start gap-3 text-body text-ink">
                <input type="checkbox" wire:model="limitsForEveryTeacher" class="mt-1 h-4 w-4 shrink-0 accent-copper" />
                <span>
                    {{ __('Also use these for every teacher now') }}
                    <span class="block text-sm text-ink-muted">{{ __('Replaces the limits already set for each teacher. The periods a teacher is never free stay as they are.') }}</span>
                </span>
            </label>
        </x-card>

        {{-- The ERP's own cron, on or off, and how the background work stands
             (owner, 2026-11-25). --}}
        <x-card :lift="false" :title="__('Background work')" tone="raised" accent="stone" dusk="background-work">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('An import always runs to the end on its own, even with every browser closed, and stops when it is done. On: reports and daily tasks keep running on their own too. Off: they run while a page is open, or when an outside cron service opens the cron link.') }}</p>

            <label class="flex max-w-3xl items-start gap-3 text-body text-ink">
                <input type="checkbox" wire:model="selfTick" class="mt-1 h-4 w-4 shrink-0 accent-copper" dusk="self-tick" />
                <span>
                    {{ __('Keep background work going on its own') }}
                    <span class="block text-sm text-ink-muted">{{ __('Saved with Save details. Leave it off unless reports or daily tasks wait too long.') }}</span>
                </span>
            </label>

            <div class="mt-6 flex flex-col gap-3 border-t border-line pt-5" data-queue-status>
                <div class="flex flex-wrap items-baseline justify-between gap-3">
                    <p class="t-overline text-ink-muted">{{ __('Status now') }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-button variant="ghost" type="button" wire:click="$refresh" wire:loading.attr="disabled" wire:target="$refresh">{{ __('Refresh') }}</x-button>
                        <x-button variant="copper" type="button" wire:click="restartBackgroundWork" wire:loading.attr="disabled" wire:target="restartBackgroundWork" dusk="queue-restart">{{ __('Restart') }}</x-button>
                        <x-button variant="ghost-danger" type="button" wire:click="$set('confirmingQueueStop', true)" dusk="queue-stop">{{ __('Stop') }}</x-button>
                    </div>
                </div>
                <p class="text-sm text-ink-muted">{{ __('Restart runs failed, stuck or unfinished work again, with today’s daily tasks. Stop takes all work off the queue.') }}</p>
                <dl class="grid grid-cols-2 gap-x-8 gap-y-4 sm:grid-cols-4">
                    <div>
                        <dt class="text-sm text-ink-muted">{{ __('On its own') }}</dt>
                        <dd class="text-body {{ $queue['on'] ? 'text-success' : 'text-ink' }}">{{ $queue['on'] ? __('On') : __('Off') }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-ink-muted">{{ __('Jobs waiting') }}</dt>
                        <dd class="t-num text-body text-ink" data-queue-waiting>{{ number_format($queue['waiting']) }}@if ($queue['running'] > 0) <span class="text-sm text-ink-muted">· {{ __(':count running', ['count' => number_format($queue['running'])]) }}</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-ink-muted">{{ __('Last run') }}</dt>
                        <dd class="t-num text-body text-ink">
                            @if ($queue['last_at'])
                                {{ \Illuminate\Support\Carbon::parse($queue['last_at'])->format('d/m/Y H:i:s') }}
                            @else
                                {{ __('Not yet') }}
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm text-ink-muted">{{ __('Jobs failed') }}</dt>
                        <dd class="t-num text-body {{ $queue['failed'] > 0 ? 'text-error' : 'text-ink' }}">{{ number_format($queue['failed']) }}</dd>
                    </div>
                </dl>
                @if ($queue['waiting'] > 0 && $queue['oldest'])
                    <p class="text-sm text-ink-muted">{{ __('The oldest job has waited since :time.', ['time' => \Illuminate\Support\Carbon::parse($queue['oldest'])->format('d/m/Y H:i')]) }}</p>
                @endif
                @if ($queue['waiting'] > 0 && $queue['last_at'] && \Illuminate\Support\Carbon::parse($queue['last_at'])->lt(now()->subMinutes(5)))
                    <p class="text-sm text-error">{{ __('Jobs are waiting but nothing has run for over 5 minutes. Open the page of the import, or check that this switch is on.') }}</p>
                @endif
            </div>
        </x-card>

        {{-- Auto backup (owner, 2026-12-22): every day on this server, kept
             for the days set, downloaded from here. Super admin only: the
             files hold every record and password hash. It replaced the
             Database backup download card. Its own component: it saves apart
             from the school's details. --}}
        @if (auth()->user()?->isSuperAdmin())
            <livewire:settings.auto-backup wire:key="auto-backup" />

            {{-- Gallery files (owner, 2026-12-30): photo and video size, and
                 this server, Cloudflare R2 or Cloudinary. Super admin only:
                 it holds the keys of a paid account. --}}
            <livewire:settings.media-server wire:key="media-server" />
        @endif

        <x-card :lift="false" :title="__('Contact')" tone="raised" accent="amber">
            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <x-form.field name="form.phone" :label="__('Phone')" wire:model="form.phone" />
                <x-form.field name="form.email" type="email" :label="__('Email')" wire:model="form.email" />
                <div class="sm:col-span-2">
                    <x-form.field name="form.website" :label="__('Website')" :helper="__('Including https://')" wire:model="form.website" />
                </div>
            </div>
        </x-card>

        <x-card :lift="false" :title="__('Address')" tone="raised" accent="stone">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('Printed on the letterhead of every document.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-form.textarea name="form.address" :label="__('Street address')" :rows="2" wire:model="form.address" />
                </div>
                <x-form.select lookup="state" name="form.state_code" :label="__('State')" :options="$states" keyed wire:model="form.state_code" />
                <x-form.field name="form.district" :label="__('District')" wire:model="form.district" />
                <x-form.field name="form.city" :label="__('City / town')" wire:model="form.city" />
                <x-form.field name="form.pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" wire:model="form.pin" />
            </div>
        </x-card>

        {{-- The school's point on the map: staff attendance by location
             marks a staff member in when their phone comes near it. The
             browser's own location fills the boxes when the office computer
             or phone is at the school. --}}
        <x-card :lift="false" :title="__('School location')" tone="raised" accent="copper" dusk="school-location">
            <div x-data="{
                finding: false,
                problem: '',
                find() {
                    this.problem = '';
                    if (! navigator.geolocation) {
                        this.problem = @js(__('This browser cannot tell its location. Type the latitude and longitude instead.'));
                        return;
                    }
                    this.finding = true;
                    navigator.geolocation.getCurrentPosition((p) => {
                        this.finding = false;
                        $wire.set('form.latitude', p.coords.latitude.toFixed(7), false);
                        $wire.set('form.longitude', p.coords.longitude.toFixed(7), false);
                        if (p.coords.accuracy > 100) {
                            this.problem = @js(__('The location found is only accurate to about :m metres. Check it on the map before you save.')).replace(':m', Math.round(p.coords.accuracy));
                        }
                    }, (e) => {
                        this.finding = false;
                        this.problem = e.code === 1
                            ? @js(__('Location was not allowed. Allow location for this site in the browser, or type the numbers.'))
                            : @js(__('The location could not be found. Try again outside, or type the numbers.'));
                    }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
                },
                get mapUrl() {
                    const lat = String($wire.form.latitude ?? '').trim();
                    const lng = String($wire.form.longitude ?? '').trim();
                    return lat !== '' && lng !== '' ? 'https://www.google.com/maps?q=' + encodeURIComponent(lat + ',' + lng) : '';
                },
            }">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('Used by staff attendance by location: a staff member’s app marks them in near this point. Stand at the school’s main building and press Use my current location, or copy the numbers from Google Maps.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <x-form.field name="form.latitude" :label="__('Latitude')" inputmode="decimal" maxlength="12" :helper="__('For example 26.9124336')" wire:model="form.latitude" dusk="school-latitude" />
                <x-form.field name="form.longitude" :label="__('Longitude')" inputmode="decimal" maxlength="13" :helper="__('For example 75.7872709')" wire:model="form.longitude" dusk="school-longitude" />
            </div>

            <div class="mt-6 flex flex-wrap items-center gap-3">
                @if ($canEdit)
                    <x-button variant="ghost" type="button" x-on:click="find()" x-bind:disabled="finding" dusk="use-my-location">
                        <span x-show="! finding">{{ __('Use my current location') }}</span>
                        <span x-show="finding" x-cloak>{{ __('Finding location…') }}</span>
                    </x-button>
                @endif
                <a
                    x-show="mapUrl !== ''" x-cloak
                    x-bind:href="mapUrl"
                    target="_blank" rel="noopener"
                    class="t-label text-copper-text hover:text-copper"
                    data-map-link
                >{{ __('Open in Google Maps') }} ↗</a>
            </div>
            <p class="mt-3 text-sm text-error" x-show="problem !== ''" x-cloak x-text="problem" role="alert"></p>
            <p class="mt-3 text-sm text-ink-muted">{{ __('Saved with Save details.') }}</p>
            </div>
        </x-card>
        </fieldset>

        <x-card :lift="false" :title="__('Logo')" tone="raised" accent="ink">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                {{ __('A square or wide image works best. It is made smaller by itself.') }}
            </p>

            <div class="flex flex-col gap-6 sm:flex-row sm:items-start sm:gap-10">
                {{-- Current logo, and - once a file is chosen - what it will
                     become. Seeing the crop and the aspect before committing is
                     the whole point of a preview. --}}
                <div class="flex shrink-0 gap-5">
                    <div class="flex flex-col gap-2">
                        <span class="t-overline text-ink-muted">{{ $logo ? __('Now') : __('Logo') }}</span>
                        <div class="grid h-28 w-28 place-items-center border border-line bg-surface-sunk">
                            @if ($school->hasLogo())
                                <img src="{{ route('files.logo') }}?v={{ $school->updated_at?->timestamp }}" alt="{{ $school->name }}" class="max-h-24 max-w-24 object-contain">
                            @else
                                <span class="t-overline px-2 text-center text-ink-muted">{{ __('No logo') }}</span>
                            @endif
                        </div>
                    </div>

                    @if ($logo)
                        <div class="flex flex-col gap-2">
                            <span class="t-overline text-copper-text">{{ __('After save') }}</span>
                            <div class="grid h-28 w-28 place-items-center border border-copper bg-surface-sunk">
                                <img src="{{ $logo->temporaryUrl() }}" alt="{{ __('Selected logo') }}" class="max-h-24 max-w-24 object-contain">
                            </div>
                        </div>
                    @endif
                </div>

                <div class="flex min-w-0 flex-col gap-4">
                    @if ($canEdit)
                        <input
                            type="file"
                            wire:model="logo"
                            accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.avif"
                            class="text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                        />

                        <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="logo">{{ __('Reading file…') }}</p>

                        @error('logo')
                            <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror

                        @if ($logo)
                            <div class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3">
                                <p class="text-body leading-6 text-ink-soft">
                                    {{ __('Not saved yet. Press Save details to replace the logo — it appears in the sidebar and on the sign-in screen straight away.') }}
                                </p>
                                <x-button variant="ghost" size="sm" class="mt-3" wire:click="$set('logo', null)">{{ __('Discard') }}</x-button>
                            </div>
                        @else
                            <p class="max-w-md text-sm leading-6 text-ink-muted">
                                {{ __('Choose a file to see how it will look, then press Save details.') }}
                            </p>
                        @endif
                    @endif

                    @if ($school->hasLogo() && ! $logo && Gate::allows('settings.school:delete'))
                        <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingLogoRemoval', true)">{{ __('Remove logo') }}</x-button>
                    @endif
                </div>
            </div>
        </x-card>

        {{-- The letterhead on everything printed. Optional: without it the
             header is made from the details above. --}}
        <x-card :lift="false" :title="__('Print header (letterhead)')" tone="raised" accent="amber">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                {{ __('A wide image for the top of report cards, certificates and printed reports. Without one, the details above are used.') }}
                <a href="{{ asset('images/sample-letterhead.png') }}" target="_blank" class="t-label text-copper-text hover:text-copper">{{ __('See a sample') }} ↗</a>
            </p>

            <div class="flex flex-col gap-6">
                <div class="flex flex-col gap-2">
                    <span class="t-overline text-ink-muted">{{ $school->hasPrintHeader() ? __('Printed now') : __('Printed now — made from the details') }}</span>
                    <div class="border border-line bg-white p-4">
                        @if ($school->hasPrintHeader())
                            <img src="{{ route('files.print-header') }}?v={{ $school->updated_at?->timestamp }}" alt="{{ $school->name }}" class="max-h-32 w-full object-contain">
                        @else
                            @php $lines = \App\Support\Printing\Letterhead::lines($school); @endphp
                            <div class="flex items-center gap-4 border-b-2 border-copper pb-3">
                                @if ($school->hasLogo())
                                    <img src="{{ route('files.logo') }}?v={{ $school->updated_at?->timestamp }}" alt="" class="h-14 w-14 object-contain">
                                @endif
                                <div @class(['min-w-0 flex-1', 'text-center' => ! $school->hasLogo()])>
                                    <p class="text-lg font-bold text-ink">{{ $school->name }}</p>
                                    @foreach ($lines as $line)
                                        <p class="text-sm text-ink-soft">{{ $line }}</p>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </div>

                @if ($printHeader?->isPreviewable())
                    <div class="flex flex-col gap-2">
                        <span class="t-overline text-copper-text">{{ __('After save') }}</span>
                        <div class="border border-copper bg-white p-4">
                            <img src="{{ $printHeader->temporaryUrl() }}" alt="{{ __('Selected print header') }}" class="max-h-32 w-full object-contain">
                        </div>
                    </div>
                @endif

                <div class="flex flex-col gap-3">
                    @if ($canEdit)
                        <input
                            type="file"
                            wire:model="printHeader"
                            accept=".jpg,.jpeg,.png,.webp"
                            class="text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                        />
                        <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="printHeader">{{ __('Reading file…') }}</p>
                        @error('printHeader')
                            <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror
                        <p class="text-sm leading-6 text-ink-muted">{{ __('Best about 2000 × 300 pixels, on white. Press Save details after choosing it.') }}</p>
                    @endif

                    <div class="flex flex-wrap gap-3">
                        @if ($printHeader)
                            <x-button variant="ghost" size="sm" wire:click="$set('printHeader', null)">{{ __('Discard') }}</x-button>
                        @elseif ($school->hasPrintHeader() && Gate::allows('settings.school:delete'))
                            <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingHeaderRemoval', true)">{{ __('Remove print header') }}</x-button>
                        @endif
                    </div>
                </div>
            </div>
        </x-card>

        {{-- Save again at the end of the form, so nobody scrolls back up to
             the header after the last field (owner, 2026-09-14). --}}
        @if ($canEdit)
            <div class="flex flex-col sm:flex-row sm:justify-end">
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save details') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        @endif
    </div>

    @if ($confirmingHeaderRemoval)
        <x-confirm
            :title="__('Remove the print header?')"
            :body="__('Documents printed after this get a header made from the school’s details. The file is deleted from storage.')"
            :confirm="__('Remove print header')"
            action="removePrintHeader"
            cancel="$set('confirmingHeaderRemoval', false)"
        />
    @endif

    @if ($confirmingQueueStop)
        <x-confirm
            :title="__('Stop all background work?')"
            :body="__('Every job waiting is taken off the queue. A fee payments import going on is stopped and can be carried on later from its page, without anything doubled. Today’s daily tasks that have not finished are stopped; Restart runs them again.')"
            :confirm="__('Stop')"
            action="stopBackgroundWork"
            cancel="$set('confirmingQueueStop', false)"
        />
    @endif

    @if ($confirmingLogoRemoval)
        <x-confirm
            :title="__('Remove the logo?')"
            :body="__('Documents generated after this will print without a logo until a new one is uploaded. The file is deleted from storage.')"
            :confirm="__('Remove logo')"
            action="removeLogo"
            cancel="$set('confirmingLogoRemoval', false)"
        />
    @endif
</div>
