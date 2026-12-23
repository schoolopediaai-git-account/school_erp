{{-- Taking a login away. Needs $confirmingRevoke, $user, $fullName - and
     $removeGuide / $removeGuideId, the dialog's own walk-through. --}}
@if ($confirmingRevoke && $user)
    <x-confirm
        :title="__('Remove :name’s login?', ['name' => $fullName])"
        :body="__(':email stops working at once, on the School ERP and the phone app. To stop it only for a while, block it instead.', ['email' => $user->email])"
        :confirm="__('Remove login')"
        action="revoke"
        cancel="$set('confirmingRevoke', false)"
    >
        @isset($removeGuideId)
            <div class="mt-4" data-guide="remove-help">
                <x-button @click="$dispatch('guide-start', { id: '{{ $removeGuideId }}' })" variant="ghost" size="sm" dusk="show-me-how-remove">{{ __('Show me how') }}</x-button>
            </div>
            <x-guide :id="$removeGuideId" :steps="$removeGuide" :only="true" />
        @endisset
    </x-confirm>
@endif
