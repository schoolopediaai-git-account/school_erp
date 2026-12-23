<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\District;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\DistrictName;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Collection;

/**
 * The district list, as forms, imports and the API use it.
 *
 * A district is always asked for under a state: the form shows the chosen
 * state's districts, a school adds a missing one under a state, and old free
 * text is matched within its state. The record stores the district's id; the
 * text column beside it is a copy of the name (see SyncsDistrictNames).
 */
class DistrictService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * The districts a form offers for a state: built-in plus the school's own,
     * active, by name. Empty until a state is chosen.
     *
     * @return array<int, string> district id => name
     */
    public function optionsFor(?string $stateCode): array
    {
        $stateId = $this->lookups->find('state', $stateCode);

        if ($stateId === null) {
            return [];
        }

        return District::query()
            ->visibleTo($this->context->schoolId())
            ->where('state_id', $stateId)
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * A district this school adds under a state - the clerk's "+ Add a
     * district" when the list does not name the pupil's.
     *
     * @throws DomainRefusal
     */
    public function add(string $stateCode, string $name): District
    {
        $stateId = $this->lookups->find('state', $stateCode);

        if ($stateId === null) {
            throw DomainRefusal::forField('state', __('Choose the state first, then add the district under it.'));
        }

        $name = DistrictName::clean($name);

        if ($name === '' || DistrictName::key($name) === '') {
            throw DomainRefusal::forField('name', __('Type the name of the district.'));
        }

        if (mb_strlen($name) > 80) {
            throw DomainRefusal::forField('name', __('A district name is at most 80 characters.'));
        }

        // "South 24 Pgs" is South 24 Parganas: the same comparison the
        // matching uses, so the list never gets a second spelling of a place.
        $existing = $this->findIn($stateId, $name, $this->context->schoolId());

        if ($existing !== null) {
            throw DomainRefusal::forField('name', __('“:name” is already in the list for :state - pick it from the list.', [
                'name' => $existing->name,
                'state' => $this->lookups->label($stateId) ?? $stateCode,
            ]));
        }

        return District::create([
            'school_id' => $this->context->schoolId() ?? 0,
            'state_id' => $stateId,
            'name' => $name,
        ]);
    }

    /**
     * The district a piece of free text means, within a state: the same name
     * ignoring case, spaces and punctuation, with the common short forms
     * ("PGNS", "S. 24 Parganas", "24 Pgs (S)") written out. Null when nothing
     * in the list is that place.
     *
     * $schoolId defaults to the current school; an import or the backfill
     * passes the record's own.
     */
    public function match(?int $stateId, ?string $text, ?int $schoolId = null): ?District
    {
        if ($stateId === null || DistrictName::key($text) === '') {
            return null;
        }

        return $this->findIn($stateId, (string) $text, $schoolId ?? $this->context->schoolId());
    }

    /**
     * match(), and when the text names nowhere on the list, the text added as
     * the school's own district - so what a person typed is never thrown away.
     * Null only when there is no state or no text.
     */
    public function resolve(?int $stateId, ?string $text, ?int $schoolId = null): ?District
    {
        $schoolId ??= $this->context->schoolId();
        $found = $this->match($stateId, $text, $schoolId);

        if ($found !== null || $stateId === null || DistrictName::key($text) === '') {
            return $found;
        }

        return District::create([
            'school_id' => $schoolId ?? 0,
            'state_id' => $stateId,
            'name' => mb_substr(DistrictName::clean($text), 0, 80),
        ]);
    }

    /**
     * One visible district of a state whose name compares equal, built-in
     * first. Inactive rows count: a retired name is still that place, and
     * adding it again would only collide with it.
     */
    private function findIn(int $stateId, string $text, ?int $schoolId): ?District
    {
        $key = DistrictName::key($text);

        /** @var Collection<int, District> $rows */
        $rows = District::query()
            ->visibleTo($schoolId)
            ->where('state_id', $stateId)
            ->orderBy('school_id')
            ->orderBy('id')
            ->get();

        return $rows->first(fn (District $d) => DistrictName::key($d->name) === $key);
    }
}
