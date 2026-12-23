<?php

namespace App\Models\Concerns;

use App\Models\District;
use App\Services\DistrictService;

/**
 * Keeps a record's district id and the district text beside it in step.
 *
 * The id is the truth; the text is a copy of the district's name, kept so that
 * every export, drawer, certificate and API resource that reads the text keeps
 * working. On save:
 *
 *   - a new id copies its district's name into the text;
 *   - an id taken away takes the text with it;
 *   - text written without an id (the Excel import, the Parents page, an
 *     online application, the phone's admission) is matched to the list
 *     within the state, or added as the school's own district - so the id is
 *     set and nothing typed is lost (DistrictService::resolve);
 *   - a legacy row that never had an id keeps its text as it is.
 *
 * The model names its pairs in districtColumns().
 */
trait SyncsDistrictNames
{
    /**
     * id column => [text column, state id column].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    abstract public static function districtColumns(): array;

    public static function bootSyncsDistrictNames(): void
    {
        static::saving(function ($model) {
            foreach (static::districtColumns() as $idColumn => [$textColumn, $stateColumn]) {
                $model->syncDistrictPair($idColumn, $textColumn, $stateColumn);
            }
        });
    }

    private function syncDistrictPair(string $idColumn, string $textColumn, string $stateColumn): void
    {
        $id = $this->getAttribute($idColumn);

        if ($this->isDirty($idColumn)) {
            if ($id !== null && $id !== '') {
                // withTrashed: a district removed from the list is still the
                // place this person lives; their record keeps its name.
                $this->setAttribute($textColumn, District::withTrashed()->find((int) $id)?->name ?? $this->getAttribute($textColumn));
            } else {
                // A form's blank is '', which a strict database refuses.
                $this->setAttribute($idColumn, null);

                if ($this->getOriginal($idColumn) !== null) {
                    $this->setAttribute($textColumn, null);
                }
            }

            return;
        }

        if (! $this->isDirty($textColumn)) {
            return;
        }

        $text = $this->getAttribute($textColumn);

        if ($text === null || trim((string) $text) === '') {
            // Blank text beside an id is a caller that does not carry the
            // text at all (a form that only knows the id) - not a request to
            // forget the district. Clearing one is done by clearing its id.
            $this->setAttribute($textColumn, $id === null ? null : District::withTrashed()->find((int) $id)?->name);

            return;
        }

        $stateId = $this->getAttribute($stateColumn);
        $district = app(DistrictService::class)->resolve(
            $stateId === null ? null : (int) $stateId,
            (string) $text,
            $this->getAttribute('school_id') === null ? null : (int) $this->getAttribute('school_id'),
        );

        // No state to file it under: the text stays as typed, and an id
        // from before no longer describes it.
        $this->setAttribute($idColumn, $district?->id);

        if ($district !== null) {
            $this->setAttribute($textColumn, $district->name);
        }
    }
}
