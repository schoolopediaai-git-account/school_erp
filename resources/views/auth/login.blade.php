<x-layouts.auth :title="__('Sign in')">
    <div class="mb-10">
        <x-school-mark size="md" class="mb-6 lg:hidden" />
        <h1 class="t-display">{{ __('Sign in') }}</h1>
        <p class="mt-4 text-[17px] leading-7 text-ink-soft">{{ __('Use the account your school gave you.') }}</p>
    </div>

    @if (session('status'))
        <p class="mb-6 border-l-[3px] border-l-success bg-success-fill px-4 py-3 text-sm text-success">{{ session('status') }}</p>
    @endif

    @if ($errors->any())
        {{-- Error summary names the problem; each field is marked too. --}}
        <div class="mb-6 border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
            <p class="t-overline text-error">{{ __('Could not sign in') }}</p>
            <ul class="mt-2 flex flex-col gap-1 text-sm text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-8">
        @csrf

        <x-form.field
            name="email"
            :label="__('Email address')"
            type="email"
            autocomplete="username"
            required
            autofocus
        />

        <x-form.field
            name="password"
            :label="__('Password')"
            type="password"
            autocomplete="current-password"
            required
        />

        <label class="flex items-center gap-3 text-[15px] text-ink-soft">
            <input type="checkbox" name="remember" value="1" class="h-4 w-4 accent-(--color-copper)">
            {{ __('Keep me signed in') }}
        </label>

        <x-button type="submit" block>{{ __('Sign in') }}</x-button>
    </form>

    <p class="mt-10 border-t border-line pt-5 text-sm text-ink-muted">
        {{ __('Trouble signing in? Ask the school office to reset your password.') }}
    </p>
</x-layouts.auth>
