<?php

namespace App\Rules;

use App\Models\District;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A district id that is one this school can see, filed under the state chosen
 * beside it. It reads the state field (a code like "WB") from the data being
 * validated, so it works for the API (flat) and the Livewire form (under
 * `form.`) alike.
 *
 * Without the second half a clerk could pick Kolkata, change the state to
 * Rajasthan, and save a Rajasthani address in a Bengal district.
 */
class DistrictInState implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $stateField) {}

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $district = is_numeric($value)
            ? District::query()->visibleTo(app(SchoolContext::class)->schoolId())->find((int) $value)
            : null;

        if ($district === null) {
            $fail(__('That district is not on the list any more - pick the district again.'));

            return;
        }

        $code = (string) data_get($this->data, $this->stateField);
        $stateId = app(LookupCatalogue::class)->find('state', $code);

        // A district with no state beside it would be filed under nothing.
        if ($code === '') {
            $fail(__('Choose the state first, then the district.'));

            return;
        }

        // An unknown state code: the state's own rule says so, once is enough.
        if ($stateId !== null && $district->state_id !== $stateId) {
            $fail(__('That district is not in the chosen state - pick the district again after choosing the state.'));
        }
    }
}
