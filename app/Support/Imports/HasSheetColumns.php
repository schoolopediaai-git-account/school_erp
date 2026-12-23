<?php

namespace App\Support\Imports;

use App\Support\Content\UiTranslator;

/**
 * An export described as one list - heading => how to read it off a record -
 * so the header row and the cells can never drift apart, and the plain
 * English header comes from the same list with the translator switched off.
 */
trait HasSheetColumns
{
    /** @return array<string, callable> heading => reader */
    abstract protected function columns(): array;

    /** @return list<string> the header row, in the school's own wording */
    public function headings(): array
    {
        return array_keys($this->columns());
    }

    /**
     * The header row before translation - the plain English names. An import
     * matches a sheet's headings against these as well as against the
     * translated ones, so a sheet exported before the school renamed a label
     * still reads.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        $translator = app('translator');

        // The same list with the translator switched off, so the two can
        // never drift apart - and every heading stays a __() the content
        // scan (content:scan) can find.
        return $translator instanceof UiTranslator
            ? $translator->plain(fn () => array_keys($this->columns()))
            : array_keys($this->columns());
    }

    /**
     * The columns a record cannot be saved without on its own form, by their
     * plain English heading - marked red with a "*" on the sheet. None by
     * default.
     *
     * @return list<string>
     */
    protected function required(): array
    {
        return [];
    }

    /** @return list<int> positions of required() in the header row */
    public function requiredPositions(): array
    {
        return array_keys(array_intersect($this->labels(), $this->required()));
    }
}
