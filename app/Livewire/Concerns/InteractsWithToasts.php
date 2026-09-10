<?php

namespace App\Livewire\Concerns;

/**
 * One way to tell the user something happened.
 *
 * Every screen that saves without navigating away needs this: a checkbox that
 * writes to the database and says nothing leaves the user wondering whether it
 * took, and the usual response is to click it again.
 *
 * Variants matter. A refusal ("this section has students in it") rendered in
 * success green reads as "done" at a glance, which is worse than saying
 * nothing at all.
 */
trait InteractsWithToasts
{
    protected function toast(string $message): void
    {
        $this->dispatch('toast', message: $message, variant: 'success');
    }

    protected function toastError(string $message): void
    {
        $this->dispatch('toast', message: $message, variant: 'error');
    }

    protected function toastInfo(string $message): void
    {
        $this->dispatch('toast', message: $message, variant: 'info');
    }
}
