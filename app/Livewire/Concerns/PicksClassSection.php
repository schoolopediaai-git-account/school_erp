<?php

namespace App\Livewire\Concerns;

/**
 * Two dropdowns over one value: the class, and then the section.
 *
 * Several screens are about one class-section at a time and hold it as a
 * single `"3-7"` - the class id, the section id - because that is what a
 * report or a timetable is drawn for. One combined dropdown of every
 * class-section is how that started on screen, and in a school of twelve
 * classes with four sections each it is a list of forty-eight to scroll.
 *
 * The value stays one string, so nothing that reads it had to change; the
 * picking is split in two (x-form.class-section).
 *
 * Nothing is written unless the key chosen is one the screen itself offers -
 * `classSectionOptions()` is the only list consulted - so neither of these
 * methods can be asked to set a property to something arbitrary.
 */
trait PicksClassSection
{
    /**
     * The flat `"classId-sectionId" => "Class · Section"` map behind one of
     * this screen's properties. An unknown property has no options, and so
     * nothing can be set on it.
     *
     * @return array<string, string>
     */
    abstract public function classSectionOptions(string $property): array;

    /** A class chosen: take its first section, since one must be shown. */
    public function pickClass(string $property, string $classId): void
    {
        $options = $this->classSectionOptions($property);
        $classId = (string) $classId;

        // "Every section" and the like: an option in its own right, not a
        // class. The keys of a class-section map are always "3-7", so a bare
        // class id is never one of them and these cannot be confused.
        if (isset($options[$classId])) {
            $this->putClassSection($property, $classId);

            return;
        }

        foreach (array_keys($options) as $key) {
            if (str_starts_with((string) $key, $classId.'-')) {
                $this->putClassSection($property, (string) $key);

                return;
            }
        }
    }

    public function pickSection(string $property, string $key): void
    {
        if (isset($this->classSectionOptions($property)[$key])) {
            $this->putClassSection($property, (string) $key);
        }
    }

    /**
     * Through the screen's own setter where it has one: choosing a section on
     * the year report also moves the month report to it, and that rule lives
     * on the screen, not here.
     */
    private function putClassSection(string $property, string $value): void
    {
        $setter = 'set'.ucfirst($property);

        if (method_exists($this, $setter)) {
            $this->{$setter}($value);

            return;
        }

        $this->{$property} = $value;
    }
}
