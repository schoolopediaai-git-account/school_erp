<?php

namespace App\Livewire\Concerns;

use App\Exceptions\DomainRefusal;
use App\Models\District;
use App\Services\DistrictService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Model;

/**
 * District as a dropdown that follows the chosen state, with "+ Add a
 * district" under it (resources/views/components/form/district.blade.php).
 *
 * An address is named by its prefix - `permanent`, `current` - and lives in
 * the form as `{prefix}_state_code` and `{prefix}_district_id`. The component
 * using this declares which prefixes it has (districtAddresses()) and a
 * public `$newDistrict` array keyed by them, holding the name being typed.
 *
 * Expects InteractsWithToasts beside it, for denies() and the toasts.
 */
trait PicksDistricts
{
    /** @return list<string> the address prefixes this form has */
    abstract protected function districtAddresses(): array;

    /**
     * A new state brings its own districts, so the one chosen under the old
     * state goes - left in place it would be saved against the wrong state.
     * The two fields' errors go too: "The state field is required" stayed
     * under a state that had just been filled in.
     */
    protected function stateChanged(string $key): void
    {
        foreach ($this->districtAddresses() as $which) {
            if ($key !== "{$which}_state_code") {
                continue;
            }

            $this->form["{$which}_district_id"] = null;
            $this->newDistrict[$which] = '';
            $this->resetErrorBag(["form.{$which}_state_code", "form.{$which}_district_id", "newDistrict.{$which}"]);
        }
    }

    /**
     * Add the typed name to the chosen state's districts as this school's own,
     * and choose it. A refusal (empty, too long, already there) is said under
     * the name, where the person is still typing.
     */
    public function addDistrict(string $which, DistrictService $districts): void
    {
        abort_unless(in_array($which, $this->districtAddresses(), true), 404);

        if ($this->denies('settings.lists:add')) {
            return;
        }

        $stateCode = (string) ($this->form["{$which}_state_code"] ?? '');

        try {
            $district = $districts->add($stateCode, (string) ($this->newDistrict[$which] ?? ''));
        } catch (DomainRefusal $refusal) {
            $this->addError("newDistrict.{$which}", $refusal->getMessage());

            return;
        }

        $this->form["{$which}_district_id"] = $district->id;
        $this->newDistrict[$which] = '';
        $this->resetErrorBag(["newDistrict.{$which}", "form.{$which}_district_id"]);

        // Closes the add row in the browser - the name is in the list now.
        $this->dispatch('district-added', field: "form.{$which}_district_id");

        $this->toast(__('“:name” added to :state and chosen.', [
            'name' => $district->name,
            'state' => app(LookupCatalogue::class)->labelFor('state', $stateCode) ?? $stateCode,
        ]));
    }

    /**
     * The chosen state's districts, plus the one this address already holds if
     * it has been switched off since - a select that cannot show the current
     * value would quietly drop it on the next save.
     *
     * @return array<int, string>
     */
    protected function districtOptions(string $which): array
    {
        $options = app(DistrictService::class)->optionsFor(($this->form["{$which}_state_code"] ?? null) ?: null);
        $current = (int) ($this->form["{$which}_district_id"] ?? 0);

        if ($options !== [] && $current && ! isset($options[$current])
            && ($name = District::query()->whereKey($current)->value('name'))) {
            $options[$current] = __(':value (inactive)', ['value' => $name]);
        }

        return $options;
    }

    /** @return array<string, array<int, string>> each address's districts, by prefix */
    protected function allDistrictOptions(): array
    {
        return collect($this->districtAddresses())
            ->mapWithKeys(fn (string $which) => [$which => $this->districtOptions($which)])
            ->all();
    }

    /**
     * A record saved before districts were a list holds only the typed text.
     * The select cannot show it, so say what it was and ask for the pick.
     *
     * @return array<string, string|null> a helper per address prefix
     */
    protected function districtHelpers(?Model $record): array
    {
        return collect($this->districtAddresses())->mapWithKeys(function (string $which) use ($record) {
            $old = $record?->getAttribute("{$which}_district");

            return [$which => filled($old) && blank($this->form["{$which}_district_id"] ?? null)
                ? __('Was saved as “:name” - pick it from the list.', ['name' => $old])
                : null];
        })->all();
    }
}
