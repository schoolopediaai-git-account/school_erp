<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\Validator;

/**
 * Which steps of a long form have actually passed their rules.
 *
 * The stepper's ticks and its "n/total done" read from here, not from the step
 * number: being past a step is not the same as having filled it in. A step
 * joins the list when its rules pass (Continue, or a jump forward that has to
 * pass it), and leaves it when a save finds an error on it.
 *
 * The component using this supplies $steps, $step, $form, rulesForStep(),
 * prefixedMessages() and prefixedAttributes() - the same rules the screen
 * already validates with, so there is no second rule set.
 */
trait TracksFormSteps
{
    /** @var list<int> step numbers whose rules have passed */
    public array $passed = [];

    /**
     * Settle the list when the screen opens.
     *
     * An existing record is checked step by step, quietly, so a complete one
     * opens with every step done. A new form starts with nothing done, whatever
     * step the address opens on (?step=7): nobody has filled anything in yet,
     * and a step with only optional fields must not tick itself unvisited. The
     * address still opens that step - save checks every step regardless.
     */
    protected function settleSteps(bool $editing): void
    {
        $this->passed = [];

        if (! $editing) {
            return;
        }

        foreach (array_keys($this->steps) as $index) {
            if ($this->stepPasses($index + 1)) {
                $this->passed[] = $index + 1;
            }
        }
    }

    protected function markPassed(int $step): void
    {
        if (! in_array($step, $this->passed, true)) {
            $this->passed[] = $step;
            sort($this->passed);
        }
    }

    /**
     * After a save that failed: a step holding an error is not done any more.
     *
     * @param  list<string>  $errorKeys  e.g. form.first_name
     */
    protected function forgetFailedSteps(array $errorKeys): void
    {
        $fields = array_map(fn (string $key) => str_replace('form.', '', $key), $errorKeys);

        $this->passed = array_values(array_filter(
            $this->passed,
            fn (int $step) => ! array_intersect($fields, $this->steps[$step - 1]['fields'] ?? []),
        ));
    }

    private function stepPasses(int $step): bool
    {
        return Validator::make(
            ['form' => $this->form],
            $this->rulesForStep($step),
            $this->prefixedMessages(),
            $this->prefixedAttributes(),
        )->passes();
    }
}
