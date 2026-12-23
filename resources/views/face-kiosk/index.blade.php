{{--
 | Staff -> Face attendance. The phone browser kiosk is switched off
 | (staff-face-desk-contract.md 5): this page only says where face attendance
 | went - Face Desk on the office computer - and how to start it. The other
 | /face-kiosk addresses answer 410 with the same sentence.
--}}
@extends('face-kiosk.layout')

@section('title', __('Face attendance'))

@push('head')
    @vite(['resources/css/app.css'])
@endpush

@section('body')
    <main class="flex flex-1 items-center justify-center overflow-y-auto p-6">
        <div class="w-full max-w-md border border-on-dark/15 p-6 sm:p-8" dusk="face-kiosk-moved">
            <x-school-mark size="md" invert />

            <h1 class="mt-8 text-2xl text-on-dark">{{ __('Face attendance') }}</h1>

            <p class="mt-4 border-l-4 border-copper px-4 py-3 text-body text-on-dark" role="status" data-face-desk-moved>
                {{ __('Face attendance now uses the Face Desk app on the office computer.') }}
            </p>

            <ol class="mt-6 flex flex-col gap-3 text-body leading-6 text-on-dark/80">
                <li>1. {{ __('Install Face Desk on the office computer.') }}</li>
                <li>2. {{ __('Sign in on it with your own ERP login.') }}</li>
                <li>3. {{ __('Approve the computer on Staff → Face attendance desks (a separate menu item, below this one).') }}</li>
            </ol>

            <div class="mt-8 flex flex-wrap gap-3">
                {{-- The desks page is a separate menu item; people opening this one
                     to approve a computer get a straight way there. --}}
                @can('attendance.face.qr')
                    <x-button :href="route('attendance.face-qr')" dusk="open-face-desks">{{ __('Open Face attendance desks') }}</x-button>
                @endcan
                <x-button variant="invert" :href="route('dashboard')">{{ __('Back to the ERP') }}</x-button>
            </div>
        </div>
    </main>
@endsection
