<?php

namespace App\Livewire\Concerns;

use App\Support\Access\PageActions;
use Illuminate\Support\Facades\Gate;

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

    /**
     * Whether this person lacks one of a page's actions (`students.view:add`),
     * saying so in a toast when they do - for a method that adds or edits
     * depending on what is open, where #[Can] on the method cannot tell:
     *
     *     if ($this->denies($this->editing ? 'rooms:edit' : 'rooms:add')) return;
     */
    protected function denies(string $ability): bool
    {
        if (Gate::allows($ability)) {
            return false;
        }

        $this->toastError(__('You do not have permission to :action here. Ask the admin to give it on Settings → Permissions.', [
            'action' => mb_strtolower(PageActions::actionLabel($ability)),
        ]));

        return true;
    }
}
