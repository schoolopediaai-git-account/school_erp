<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Lookup;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupBehaviours;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Str;

/**
 * Adding a school's own value to a list from somewhere other than the Lists
 * screen - the "Add a kind" shortcut on Subjects, for one.
 *
 * The code is made from the name, because somebody adding "Language" in the
 * middle of another form should not be asked for LANGUAGE as well.
 */
class LookupService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $catalogue,
    ) {}

    public function addSchoolValue(string $type, string $name, ?string $mapsTo = null): Lookup
    {
        $name = trim($name);
        $behaviour = LookupBehaviours::for($type);

        if ($name === '') {
            throw DomainRefusal::forField('name', __('Give it a name.'));
        }

        if ($behaviour && ! array_key_exists((string) $mapsTo, $behaviour['options'])) {
            throw DomainRefusal::forField('maps_to', __('Choose which :what it belongs to.', ['what' => mb_strtolower($behaviour['label'])]));
        }

        $schoolId = $this->context->schoolId() ?? 0;
        $existing = Lookup::query()->visibleTo($schoolId)->where('type', $type)->get();

        if ($existing->contains(fn (Lookup $l) => mb_strtolower($l->name) === mb_strtolower($name))) {
            throw DomainRefusal::forField('name', __('“:name” is already on the list.', ['name' => $name]));
        }

        $lookup = Lookup::create([
            'school_id' => $schoolId,
            'type' => $type,
            'code' => $this->codeFor($name, $existing->pluck('code')->all()),
            'name' => $name,
            'maps_to' => $behaviour ? $mapsTo : null,
            'sort_order' => ((int) $existing->max('sort_order')) + 10,
            'is_active' => true,
        ]);

        $this->catalogue->forget();

        return $lookup;
    }

    /**
     * "Internal assessment" -> INTERNAL_ASSESSMEN, made unique with a number
     * when it has to be. Always starts with a letter, as the Lists screen asks.
     *
     * @param  list<string>  $taken
     */
    private function codeFor(string $name, array $taken): string
    {
        $base = Str::of(Str::ascii($name))->upper()->replaceMatches('/[^A-Z0-9]+/', '_')->trim('_')->toString();
        $base = preg_match('/^[A-Z]/', $base) ? $base : 'K_'.$base;
        $base = substr(rtrim($base, '_') ?: 'KIND', 0, 20);

        $code = $base;
        for ($n = 2; in_array($code, $taken, true); $n++) {
            $code = substr($base, 0, 20 - strlen((string) $n) - 1).'_'.$n;
        }

        return $code;
    }
}
