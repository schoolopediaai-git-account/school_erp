<x-layouts.public :title="__('Application :no', ['no' => $application->application_no])">
    <div class="flex flex-col gap-10">
        <x-page-header :title="__('Your application')" :subtitle="$application->fullName().' · '.($application->schoolClass?->name ?? '')" />

        <x-card tone="raised" :lift="false">
            <div class="flex flex-col gap-6">
                <dl class="grid grid-cols-1 gap-6 sm:grid-cols-3">
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Application number') }}</dt>
                        <dd class="t-num pt-1 text-lead font-medium text-ink">{{ $application->application_no }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Status') }}</dt>
                        <dd class="pt-1">
                            <span @class([
                                't-overline px-2 py-1',
                                'bg-success-fill text-success' => $application->status === 'APPROVED',
                                'bg-error-fill text-error' => $application->status === 'REJECTED',
                                'bg-warning-fill text-warning' => in_array($application->status, ['DRAFT', 'SUBMITTED', 'NEEDS_REVIEW'], true),
                            ])>{{ \App\Models\AdmissionApplication::statusLabel($application->status) }}</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Submitted on') }}</dt>
                        <dd class="t-num pt-1 text-body text-ink">{{ $application->submitted_at?->timezone('Asia/Kolkata')->format('d/m/Y H:i') ?? '—' }}</dd>
                    </div>
                </dl>

                <p class="border-t border-line pt-5 text-body leading-7 text-ink-soft">
                    @switch($application->status)
                        @case('DRAFT')
                            {{ __('This application has not been submitted yet.') }}
                            @break
                        @case('SUBMITTED')
                            {{ __('The school has your application and will check it. You will be contacted on :mobile.', ['mobile' => '+91 '.$application->contact_mobile]) }}
                            @break
                        @case('APPROVED')
                            {{ __('Your application has been approved. The school will contact you about joining.') }}
                            @break
                        @case('REJECTED')
                            {{ __('Your application was not accepted.') }}
                            @if ($application->rejection_reason)
                                <span class="mt-2 block text-ink">{{ __('Reason: :reason', ['reason' => $application->rejection_reason]) }}</span>
                            @endif
                            @break
                    @endswitch
                </p>

                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                    @if ($application->isDraft())
                        <x-button href="{{ route('admission.apply') }}">{{ __('Continue application') }}</x-button>
                    @else
                        <x-button href="{{ route('admission.acknowledgement') }}" target="_blank">{{ __('Download acknowledgement') }}</x-button>
                    @endif
                    <x-button variant="ghost" href="{{ route('admission.landing') }}">{{ __('Admission home') }}</x-button>
                </div>
            </div>
        </x-card>
    </div>
</x-layouts.public>
