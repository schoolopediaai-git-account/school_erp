<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A date of birth no later than the date of admission. It reads the other
 * field from the data being validated, so it works for the API (flat) and the
 * Livewire form (under `form.`) alike - and stays quiet while the admission
 * date is still missing, which its own rule reports.
 */
class BornBeforeAdmission implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $admissionField) {}

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $born = strtotime((string) $value);
        $admitted = strtotime((string) data_get($this->data, $this->admissionField));

        if ($born !== false && $admitted !== false && $born > $admitted) {
            $fail(__('The date of birth is after the date of admission. Check both dates - for a student admitted in an earlier year, the admission date is the day they first joined this school.'));
        }
    }
}
