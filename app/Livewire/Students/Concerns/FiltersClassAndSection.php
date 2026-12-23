<?php

namespace App\Livewire\Students\Concerns;

use App\Support\Academics\ClassSectionOptions;

/**
 * The Class and Section filters of Incomplete data - two dropdowns, never one
 * combined list, as on Students and Collect fees. Section waits for a class,
 * and a new class always starts with no section picked.
 *
 * A teacher is offered only the classes and sections they teach
 * (TeachingScope); anything else in the URL is ignored.
 *
 * @property ?int $class
 * @property ?int $section
 */
trait FiltersClassAndSection
{
    /** A new class always starts with no section picked. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    /**
     * A class or section typed into the URL that this person may not see is
     * dropped rather than obeyed - the counts would otherwise be of nobody.
     */
    protected function keepFiltersInScope(): void
    {
        if ($this->class && ! array_key_exists($this->class, $this->classOptions())) {
            $this->class = null;
        }

        // A bookmarked section stays if the class runs it.
        if ($this->section && ! array_key_exists($this->section, $this->sectionOptions())) {
            $this->section = null;
        }
    }

    /** @return array<int, string> the classes this person may open, in school order */
    protected function classOptions(): array
    {
        return app(ClassSectionOptions::class)->classes(auth()->user());
    }

    /**
     * The sections the chosen class runs - for a teacher, only those they teach.
     *
     * @return array<int, string>
     */
    protected function sectionOptions(): array
    {
        return app(ClassSectionOptions::class)->sections($this->class, auth()->user());
    }
}
