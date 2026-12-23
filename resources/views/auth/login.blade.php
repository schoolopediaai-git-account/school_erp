@php
    // The same words the app's sign-in screen shows (GET /api/v1/sign-in).
    $text = \App\Support\Auth\SignInScreen::texts();
@endphp
<x-layouts.auth :title="$text['title']">
    <div class="mb-10">
        <h1 class="t-display">{{ $text['title'] }}</h1>
        <p class="mt-4 text-lead leading-7 text-ink-soft">{{ $text['lead'] }}</p>
    </div>

    @if (session('status'))
        <p class="mb-6 border-l-[3px] border-l-success bg-success-fill px-4 py-3 text-sm text-success">{{ session('status') }}</p>
    @endif

    @if ($errors->any())
        {{-- Error summary names the problem; each field is marked too. --}}
        <div class="mb-6 border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
            <p class="t-overline text-error">{{ $text['error_title'] }}</p>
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
            :label="$text['email']"
            type="email"
            autocomplete="username"
            required
            autofocus
        />

        <x-form.field
            name="password"
            :label="$text['password']"
            type="password"
            autocomplete="current-password"
            required
        />

        <label class="flex items-center gap-3 text-body text-ink-soft">
            <input type="checkbox" name="remember" value="1" class="h-4 w-4 accent-(--color-copper)">
            {{ __('Keep me signed in') }}
        </label>

        <x-button type="submit" block>{{ $text['submit'] }}</x-button>
    </form>

    <p class="mt-10 border-t border-line pt-5 text-sm text-ink-muted">
        {{ $text['help'] }}
    </p>
</x-layouts.auth>
