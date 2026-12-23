<x-layouts.auth :title="__('Choose a new password')">
    <div class="mb-10">
        <h1 class="t-display">{{ __('Choose a new password') }}</h1>
        <p class="mt-4 text-lead leading-7 text-ink-soft">
            {{ __('Hello :name. You signed in with the password the school gave you. Choose your own password now - only you should know it.', ['name' => $user->name]) }}
        </p>
    </div>

    @if ($errors->any())
        {{-- Error summary names the problem; the field is marked too. --}}
        <div class="mb-6 border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
            <p class="t-overline text-error">{{ __('Please fix this') }}</p>
            <ul class="mt-2 flex flex-col gap-1 text-sm text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('password.change-first.update') }}" class="flex flex-col gap-8">
        @csrf

        {{-- For password managers: which account this new password belongs to. --}}
        <input type="text" name="username" value="{{ $user->email }}" autocomplete="username" class="hidden" readonly aria-hidden="true" tabindex="-1">

        <x-form.field
            name="password"
            :label="__('New password')"
            type="password"
            autocomplete="new-password"
            :helper="__('At least 8 characters, with a letter and a number.')"
            required
            autofocus
        />

        <x-form.field
            name="password_confirmation"
            :label="__('Type it again')"
            type="password"
            autocomplete="new-password"
            required
        />

        <x-button type="submit" block>{{ __('Save my new password') }}</x-button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-10 border-t border-line pt-5">
        @csrf
        <p class="text-sm text-ink-muted">
            {{ __('Not you, or want to do this later?') }}
            <button type="submit" class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Sign out') }}</button>
        </p>
    </form>
</x-layouts.auth>
