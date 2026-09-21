<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('School details')"
        :subtitle="__('These print on every marksheet, transfer certificate, receipt and ID card. A typo here is a typo on a legal document.')"
    >
        <x-slot:actions>
            <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ __('Save details') }}</span>
                <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
            </x-button>
        </x-slot:actions>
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
        <x-card :lift="false" :title="__('Identity')" tone="raised" accent="copper">
            <p class="-mt-2 mb-6 max-w-2xl text-sm leading-6 text-ink-muted">{{ __('The name is printed exactly as typed — including capitalisation.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-form.field name="form.name" :label="__('School name')" required wire:model="form.name" />
                </div>
                <x-form.field name="form.code" :label="__('School code')" :helper="__('Your own internal code, if you use one')" wire:model="form.code" />
                <x-form.select name="form.board" :label="__('Board')" :options="$boards" keyed required wire:model="form.board" />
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
                <x-form.field name="form.affiliation_no" :label="__('Affiliation number')" :helper="__('CBSE affiliation or CISCE school code')" wire:model="form.affiliation_no" />
                <x-form.field name="form.udise_code" :label="__('UDISE code')" inputmode="numeric" maxlength="11" :helper="__('11 digits')" wire:model="form.udise_code" />
                <x-form.field name="form.principal_name" :label="__('Principal')" :helper="__('Signs the transfer certificate')" wire:model="form.principal_name" />
                <x-form.field name="form.established_year" :label="__('Established')" inputmode="numeric" maxlength="4" wire:model="form.established_year" />
            </div>
        </x-card>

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
            <p class="-mt-2 mb-6 max-w-2xl text-sm leading-6 text-ink-muted">{{ __('Printed on the letterhead of every document.') }}</p>

            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-form.textarea name="form.address" :label="__('Street address')" :rows="2" wire:model="form.address" />
                </div>
                <x-form.select name="form.state_code" :label="__('State')" :options="$states" keyed wire:model="form.state_code" />
                <x-form.field name="form.district" :label="__('District')" wire:model="form.district" />
                <x-form.field name="form.city" :label="__('City / town')" wire:model="form.city" />
                <x-form.field name="form.pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" wire:model="form.pin" />
            </div>
        </x-card>

        <x-card :lift="false" :title="__('Logo')" tone="raised" accent="ink">
            <p class="-mt-2 mb-6 max-w-2xl text-sm leading-6 text-ink-muted">
                {{ __('Converted to WebP and stored at least 25% smaller, on a private disk — the same handler every other upload uses. A square or wide image works best on a letterhead.') }}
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
                    <input
                        type="file"
                        wire:model="logo"
                        accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.avif"
                        class="text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:uppercase"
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

                    @if ($school->hasLogo() && ! $logo)
                        <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingLogoRemoval', true)">{{ __('Remove logo') }}</x-button>
                    @endif
                </div>
            </div>
        </x-card>

        {{-- The letterhead on everything printed. Optional: without it the
             header is made from the details above. --}}
        <x-card :lift="false" :title="__('Print header (letterhead)')" tone="raised" accent="amber">
            <p class="-mt-2 mb-6 max-w-3xl text-sm leading-6 text-ink-muted">
                {{ __('A wide image with your logo, school name, address and contact laid out the way you like. It goes at the top of report cards, certificates and printed reports. Without one, the header is made from the details above.') }}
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
                    <input
                        type="file"
                        wire:model="printHeader"
                        accept=".jpg,.jpeg,.png,.webp"
                        class="text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:uppercase"
                    />
                    <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="printHeader">{{ __('Reading file…') }}</p>
                    @error('printHeader')
                        <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                    @enderror
                    <p class="max-w-2xl text-sm leading-6 text-ink-muted">{{ __('Best about 2000 × 300 pixels, on white. Press Save details after choosing it.') }}</p>

                    <div class="flex flex-wrap gap-3">
                        @if ($printHeader)
                            <x-button variant="ghost" size="sm" wire:click="$set('printHeader', null)">{{ __('Discard') }}</x-button>
                        @elseif ($school->hasPrintHeader())
                            <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingHeaderRemoval', true)">{{ __('Remove print header') }}</x-button>
                        @endif
                    </div>
                </div>
            </div>
        </x-card>

        {{-- Save again at the end of the form, so nobody scrolls back up to
             the header after the last field (owner, 2026-09-14). --}}
        <div class="flex flex-col sm:flex-row sm:justify-end">
            <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ __('Save details') }}</span>
                <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
            </x-button>
        </div>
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
