<x-layouts.public :title="__('Admission')">
    <div class="flex flex-col gap-10">
        <x-page-header
            :title="__('Admission')"
            :subtitle="$session ? __('Applications for the :session session.', ['session' => $session->name]) : null"
        />

        @if ($errors->has('resume'))
            <div class="border-l-[3px] border-l-error bg-error-fill px-5 py-4" role="alert">
                <p class="text-body text-error">{{ $errors->first('resume') }}</p>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            {{-- Open or closed, first: it is the one thing everyone came to find out. --}}
            <x-card tone="raised" :lift="false" :accent="$accepting ? 'copper' : 'stone'">
                <div class="flex flex-col gap-6">
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($accepting)
                            <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Open') }}</span>
                            @if ($setting->last_date)
                                <span class="text-sm text-ink-soft">{{ __('Last date: :date', ['date' => $setting->last_date->format('d/m/Y')]) }}</span>
                            @endif
                        @else
                            <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Closed') }}</span>
                            <span class="text-sm text-ink-soft">{{ $closedReason }}</span>
                        @endif
                    </div>

                    @if (! $accepting && auth()->user()?->can('admissions.settings'))
                        {{-- Staff looking at the public page: the one thing that opens it. --}}
                        <p class="text-sm text-ink-soft">
                            {{ __('Online applications start once admissions are opened.') }}
                            <a href="{{ route('admissions.settings') }}" class="text-copper-text underline underline-offset-4">{{ __('Open admissions in Settings') }}</a>
                        </p>
                    @endif

                    @if ($accepting)
                        <div class="flex flex-col gap-2">
                            <p class="t-overline text-ink-muted">{{ __('Classes open for admission') }}</p>
                            <p class="text-lead leading-7 text-ink">{{ $classes->pluck('name')->implode(', ') }}</p>
                        </div>
                    @endif

                    @if ($setting->instructions)
                        <div class="max-w-prose text-body leading-7 whitespace-pre-line text-ink-soft">{{ $setting->instructions }}</div>
                    @endif

                    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                        @if ($current && $current->isDraft())
                            <x-button href="{{ route('admission.apply') }}">{{ __('Continue application :no', ['no' => $current->application_no]) }}</x-button>
                        @elseif ($current)
                            <x-button href="{{ route('admission.status') }}">{{ __('See application :no', ['no' => $current->application_no]) }}</x-button>
                        @elseif ($accepting)
                            <x-button href="{{ route('admission.apply') }}">{{ __('Apply online') }}</x-button>
                        @else
                            {{-- Shown even while closed, so a parent knows the online
                                 form exists and comes back, rather than assuming paper only. --}}
                            <x-button disabled title="{{ $closedReason }}">{{ __('Apply online') }}</x-button>
                        @endif
                        <x-button variant="ghost" href="{{ route('admission.paper-form') }}" target="_blank">{{ __('Download paper form') }}</x-button>
                    </div>

                    @if ($current)
                        <form method="POST" action="{{ route('admission.leave') }}">
                            @csrf
                            <button type="submit" class="t-label text-sm text-copper-text hover:text-copper">{{ __('Not your application? Start a new one') }}</button>
                        </form>
                    @endif
                </div>
            </x-card>

            {{-- Back to an application already started. --}}
            <x-card tone="raised" :lift="false" :title="__('Already applied?')">
                <form method="POST" action="{{ route('admission.resume.lookup') }}" class="flex flex-col gap-7">
                    @csrf
                    <p class="text-sm leading-6 text-ink-muted">{{ __('Open your application with its number and the child’s date of birth, or use the link you saved when you started.') }}</p>
                    <x-form.field name="application_no" :label="__('Application number')" :placeholder="'APP-'.now()->format('Y').'-00001'" autocomplete="off" required />
                    <x-form.date name="dob" :value="old('dob')" :label="__('Child’s date of birth')" range="lifetime" required />
                    <x-button type="submit" variant="ghost">{{ __('Open application') }}</x-button>
                </form>
            </x-card>
        </div>

        {{-- What to keep ready, before anyone starts typing: the school's own
             list (Admission settings -> Documents), the one the form checks. --}}
        <x-card tone="raised" :lift="false" :title="__('Documents to upload online')">
            <div class="flex flex-col gap-5">
                <p class="text-sm leading-6 text-ink-muted">
                    {{ __('The online form asks you to upload these. Keep a clear photo or a scan of each one ready before you start: a photo can be up to 5 MB, a PDF up to 1 MB. Required ones must be uploaded before the application can be submitted.') }}
                </p>
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Document') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Needed') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Note') }}</th>
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('File') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($documents as $doc)
                                <tr class="border-b border-line-soft last:border-0">
                                    <td class="px-6 py-3 text-ink" data-cell="identity">{{ $doc['label'] }}</td>
                                    <td class="px-4 py-3 text-sm leading-6" data-label="{{ __('Needed') }}">
                                        {{-- A word, never a colour alone. --}}
                                        @if ($doc['need'] === 'required')
                                            <span class="t-overline bg-error-fill px-2 py-1 text-error">{{ __('Required') }}</span>
                                        @elseif ($doc['need'] === 'optional')
                                            <span class="t-overline px-2 py-1 text-ink-muted">{{ __('Optional') }}</span>
                                        @else
                                            <span class="text-ink-soft">{{ \App\Support\Admissions\AdmissionDocumentRules::requirementPhrase($doc['when']) }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-sm leading-6 text-ink-soft" data-label="{{ __('Note') }}">{{ $doc['note'] ?: '—' }}</td>
                                    <td class="px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('File') }}">{{ $doc['images_only'] ? __('Photo only') : __('Photo or PDF') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </x-card>
    </div>
</x-layouts.public>
