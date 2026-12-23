<?php

namespace App\Support\Imports;

/**
 * An export whose sheet can be read back by an import: its header row in the
 * school's wording, and the same row in plain English.
 */
interface SheetExport
{
    /** @return list<string> the header row, in the school's own wording */
    public function headings(): array;

    /** @return list<string> the header row before translation */
    public function labels(): array;

    /** @return list<int> positions of the columns the admission form insists on, marked on the sheet */
    public function requiredPositions(): array;
}
