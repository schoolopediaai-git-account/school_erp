<?php

namespace App\Services\Chatbot;

use App\Models\SchoolClass;
use App\Models\Section;
use Carbon\CarbonImmutable;

/**
 * What a question named, besides its words: a class and section, a day, a
 * month, a percentage line, and the words that may be a student's name.
 *
 * Filled by SlotParser from the question, or - for a "Which Rahul?" choice -
 * from the choice's key, and then always re-checked against the asking
 * person's scope by the intent that reads it.
 */
final class Slots
{
    public ?SchoolClass $class = null;

    public ?Section $section = null;

    /** A class word was typed but matched no class of the school. */
    public bool $unknownClass = false;

    public ?CarbonImmutable $date = null;

    /** @var array{0: int, 1: int}|null [year, month] */
    public ?array $month = null;

    public ?int $below = null;

    /** 'M' or 'F' - "female students", "ladkiyan", "boys" - for a count of only those. */
    public ?string $gender = null;

    /** @var list<string> raw words that may be a student's name */
    public array $nameWords = [];

    /**
     * Words a help doc happens to use - "Sharma" is in an activity-log
     * example - that may still be part of a name. They help match a name
     * already given ("Rahul Sharma"), but never make a question about a
     * student on their own ("admission settings").
     *
     * @var list<string>
     */
    public array $maybeNameWords = [];

    /** A student chosen already (a clarify choice) - still checked against scope. */
    public ?int $studentId = null;

    /**
     * Words with a digit that nothing else took ("889909", "ts0012") - may
     * be an admission number, matched exactly and only inside the person's
     * scope (StudentFinder::byNumber).
     *
     * @var list<string>
     */
    public array $numbers = [];

    /** @var list<string> record fields asked for (student_info) */
    public array $fields = [];
}
