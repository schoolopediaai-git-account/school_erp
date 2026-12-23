{{--
    The public admission form. One step at a time, saved on the server as it
    goes (a moment after the applicant leaves a field, and on every step
    change), so a closed tab or a dropped connection loses nothing.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Apply for admission')"
        :subtitle="$session ? __('For the :session session. Fields marked * are required.', ['session' => $session->name]) : null"
    >
        <x-slot:actions>
            <x-button variant="ghost" size="sm" href="{{ route('admission.landing') }}">{{ __('Admission home') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($applicationId === null && ! $accepting)
        {{-- Closed: no new application. Anyone with one can still open it. --}}
        <x-card tone="raised" :lift="false">
            <div class="flex flex-col gap-4">
                <p class="t-overline text-warning">{{ __('Not taking applications') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ $closedReason }}</p>
                <p class="text-sm leading-6 text-ink-muted">{{ __('Already applied? Open your application from the admission page with its number and the child’s date of birth.') }}</p>
                <div><x-button href="{{ route('admission.landing') }}">{{ __('Admission page') }}</x-button></div>
            </div>
        </x-card>
    @else
        @if ($applicationNo)
            <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-alt px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <p class="t-overline text-ink-muted">{{ __('Application number') }}</p>
                    <p class="t-num pt-1 text-lead font-medium text-ink">{{ $applicationNo }}</p>
                </div>
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="autosave,next,previous,goToStep">
                    @if ($savedAt)
                        {{ __('Saved at :time', ['time' => $savedAt]) }}
                    @else
                        {{ __('Saved as you go') }}
                    @endif
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="autosave,next,previous,goToStep">{{ __('Saving…') }}</p>
            </div>
        @endif

        @if ($resumeUrl)
            {{-- Shown once: the secret link back to this application. --}}
            <div class="flex flex-col gap-3 border-l-[3px] border-l-success bg-success-fill px-5 py-4" role="status" x-data="{ copied: false }">
                <p class="t-overline text-success">{{ __('Keep this link to come back later') }}</p>
                <p class="text-sm leading-6 text-ink-soft">{{ __('Anyone with this link can open your application, so keep it private. You can also come back with the application number and the child’s date of birth.') }}</p>
                <div class="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-center">
                    <code class="min-w-0 flex-1 truncate border border-line bg-surface-raised px-3 py-2 font-mono text-sm text-ink" x-ref="link">{{ $resumeUrl }}</code>
                    <x-button variant="ghost" size="sm" x-on:click="navigator.clipboard.writeText($refs.link.innerText); copied = true; setTimeout(() => copied = false, 2000)">
                        <span x-show="! copied">{{ __('Copy link') }}</span>
                        <span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                    </x-button>
                </div>
            </div>
        @endif

        @if ($errors->any())
            <div class="border-l-[3px] border-l-error bg-error-fill px-5 py-4" role="alert">
                <p class="t-overline text-error">
                    {{ trans_choice('{1}1 thing needs attention|[2,*]:count things need attention', $errors->count(), ['count' => $errors->count()]) }}
                </p>
                <ul class="mt-2 flex flex-col gap-1 text-body text-error">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-[17.5rem_minmax(0,1fr)] lg:gap-x-(--gutter)">
            <x-form.steps :steps="$steps" :current="$step" />

            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                <form
                    class="flex flex-col"
                    wire:submit.prevent="{{ $key === 'submit' ? 'submit' : 'next' }}"
                    novalidate
                    @if ($applicationId) x-on:focusout.debounce.1500ms="$wire.autosave()" @endif
                >
                    <div class="flex flex-col gap-10 pb-10">
                        @if ($key === 'documents')
                            <x-fieldset :title="__('Documents')" :note="__('Photographs are converted and shrunk automatically. A PDF can be at most 1 MB; a photo up to 5 MB. On a phone, Camera takes the picture there and then.')" :columns="1">
                                @error('documents')
                                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                @enderror
                                <div class="flex flex-col">
                                    @foreach ($requirements as $doc)
                                        @php $attached = $documents->get($doc['code']); @endphp
                                        @include('admissions.partials.document-row', [
                                            'doc' => $doc,
                                            'attached' => $attached,
                                            'url' => $attached ? route('admission.document', $attached) : null,
                                            'editable' => true,
                                        ])
                                    @endforeach
                                </div>
                            </x-fieldset>
                        @elseif ($key === 'submit')
                            <x-fieldset :title="__('Check your application')" :note="__('Once submitted it can no longer be changed. Go back to any step to correct something.')" :columns="1">
                                @if ($missing)
                                    <div class="border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
                                        <p class="t-overline text-error">{{ __('Documents still needed') }}</p>
                                        <p class="mt-1 text-body text-error">{{ implode(', ', $missing) }}</p>
                                    </div>
                                @endif

                                @foreach ($summary as $heading => $rows)
                                    <section class="flex flex-col gap-2">
                                        <h3 class="t-overline text-ink-muted">{{ $heading }}</h3>
                                        <dl class="grid grid-cols-1 border-t border-line-soft sm:grid-cols-2">
                                            @foreach ($rows as $row)
                                                <div class="flex flex-col gap-0.5 border-b border-line-soft py-2 sm:pr-6">
                                                    <dt class="text-sm text-ink-muted">{{ $row['label'] }}</dt>
                                                    <dd class="text-body break-words text-ink">{{ $row['value'] }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    </section>
                                @endforeach

                                <x-form.checkbox name="form.declaration" :label="__('I declare that the information given is true and complete, and that the documents are genuine.')" wire:model="form.declaration" />

                                @include('admissions.partials.turnstile', ['siteKey' => $turnstileKey])

                                @error('submit')
                                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                @enderror
                            </x-fieldset>
                        @else
                            <x-fieldset :title="collect($steps)->firstWhere('key', $key)['label']" :note="collect($steps)->firstWhere('key', $key)['caption']" :columns="2">
                                @if ($key === 'address')
                                    <x-form.address
                                        :label="__('Home address')"
                                        :states="$fields['permanent_state_code']['options'] ?? []"
                                        required
                                        :fields="[
                                            'line1' => 'form.permanent_address',
                                            'state' => 'form.permanent_state_code',
                                            'district' => 'form.permanent_district',
                                            'city' => 'form.permanent_city',
                                            'pin' => 'form.permanent_pin',
                                        ]"
                                        :helpers="['district' => null]"
                                    />
                                @endif

                                @foreach ($fields as $fieldKey => $spec)
                                    @continue($key === 'address' && str_starts_with($fieldKey, 'permanent_'))

                                    @include('admissions.partials.field', [
                                        'key' => $fieldKey,
                                        'field' => $spec['field'],
                                        'options' => $spec['options'],
                                        'form' => $form,
                                        'live' => in_array($fieldKey, $live, true),
                                    ])
                                @endforeach

                                @if ($key === 'address' && in_array($form['emergency_source'] ?? null, ['FATHER', 'MOTHER'], true))
                                    @php $parent = strtolower($form['emergency_source']); @endphp
                                    <div class="col-span-full border-l-[3px] border-l-copper bg-surface-alt px-5 py-4">
                                        <p class="t-overline text-ink-muted">{{ __('From the Parents step') }}</p>
                                        <p class="mt-1 text-body font-medium text-ink">{{ ($form[$parent.'_name'] ?? null) ?: __('No name yet') }}</p>
                                        <p class="t-num text-body text-ink-soft">{{ ($form[$parent.'_mobile'] ?? null) ? '+91 '.$form[$parent.'_mobile'] : __('No mobile number yet') }}</p>
                                    </div>
                                @endif

                                @if ($key === 'child' && $applicationId === null)
                                    {{-- The honeypot: invisible to people, tempting to bots. --}}
                                    <div class="absolute -left-[9999px] h-px w-px overflow-hidden" aria-hidden="true">
                                        <label for="website">{{ __('Leave this empty') }}</label>
                                        <input id="website" type="text" tabindex="-1" autocomplete="off" wire:model="website">
                                    </div>

                                    <div class="col-span-full">
                                        @include('admissions.partials.turnstile', ['siteKey' => $turnstileKey])
                                        @error('start')
                                            <p class="mt-2 font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endif
                            </x-fieldset>
                        @endif
                    </div>

                    <div class="sticky bottom-0 -mx-6 -mb-6 flex flex-col gap-3 border-t border-line-soft bg-surface-raised px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <p class="t-overline text-ink-muted">
                            @if ($step < count($steps))
                                {{ __('Next: :label', ['label' => $steps[$step]['label']]) }}
                            @else
                                {{ __('Last step') }}
                            @endif
                        </p>

                        <div class="flex gap-3">
                            @if ($step > 1)
                                <x-button type="button" variant="ghost" wire:click="previous" wire:loading.attr="disabled">{{ __('Back') }}</x-button>
                            @endif

                            @if ($key === 'submit')
                                <x-button type="submit" wire:loading.attr="disabled" wire:target="submit">
                                    <span wire:loading.remove wire:target="submit">{{ __('Submit application') }}</span>
                                    <span wire:loading wire:target="submit">{{ __('Submitting…') }}</span>
                                </x-button>
                            @else
                                <x-button type="submit" wire:loading.attr="disabled" wire:target="next">
                                    <span wire:loading.remove wire:target="next">{{ $applicationId === null ? __('Start application') : __('Continue') }}</span>
                                    <span wire:loading wire:target="next">{{ __('Saving…') }}</span>
                                </x-button>
                            @endif
                        </div>
                    </div>
                </form>
            </x-card>
        </div>
    @endif
</div>
