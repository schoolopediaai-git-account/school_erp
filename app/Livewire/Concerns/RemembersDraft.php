<?php

namespace App\Livewire\Concerns;

/**
 * A long form's unsaved answers, kept in the browser and handed back after a
 * reload (resources/js/form-draft.js). The browser holds the draft; this side
 * decides what it may set.
 *
 * Only the form's own fields are taken back - a draft is typed by the person
 * using the page, but it is still input, so nothing outside the form is
 * reachable through it and nothing skips validation: save checks every step
 * as it always does. The steps it says were done are re-checked here rather
 * than believed.
 *
 * The component using this supplies $form, $passed, $steps, draftFields() and
 * (through TracksFormSteps) stepPasses().
 */
trait RemembersDraft
{
    /**
     * @param  array<string, mixed>  $form
     * @param  array<int, mixed>  $passed
     */
    public function restoreDraft(array $form, array $passed = []): void
    {
        $allowed = array_flip($this->draftFields());
        $restored = 0;

        foreach ($form as $field => $value) {
            if (! is_string($field) || ! isset($allowed[$field])) {
                continue;
            }

            if (is_array($value)) {
                // Only a list of ids is ever an array here (linked siblings).
                $value = array_values(array_filter(array_map(
                    fn ($item) => is_numeric($item) ? (int) $item : null,
                    $value,
                )));
            } elseif ($value !== null && ! is_scalar($value)) {
                continue;
            }

            if (($this->form[$field] ?? null) !== $value) {
                $this->form[$field] = $value;
                $restored++;
            }
        }

        $this->passed = collect($passed)
            ->map(fn ($step) => (int) $step)
            ->filter(fn (int $step) => $step >= 1 && $step <= count($this->steps) && $this->stepPasses($step))
            ->unique()->sort()->values()->all();

        $this->draftRestored($restored);
    }

    /** @return list<string> the form keys a draft may set */
    abstract protected function draftFields(): array;

    /** Said once the draft is back, so the person knows why the form is filled. */
    protected function draftRestored(int $fields): void {}
}
