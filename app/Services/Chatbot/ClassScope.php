<?php

namespace App\Services\Chatbot;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Support\Access\TeachingScope;

/**
 * The class-and-section half of a data answer's permission: may this person
 * ask about this class or section, and - when not - which classes are theirs.
 *
 * A thin reading of TeachingScope, so the chatbot cannot disagree with the
 * screens about who teaches what.
 */
final class ClassScope
{
    public function __construct(private readonly TeachingScope $scope) {}

    /**
     * A section: only if the person teaches it (or the whole class). A class
     * without a section: if they teach any part of it - the answer is then
     * narrowed to their sections by TeachingScope::onEnrollments.
     */
    public function allows(User $user, SchoolClass $class, ?Section $section): bool
    {
        $sections = $this->scope->sections($user);

        if ($sections === null) {
            return true;
        }

        if ($section !== null) {
            return $this->scope->allowsSection($user, $class->id, $section->id);
        }

        return $sections->contains(fn (array $s) => $s['class'] === $class->id);
    }

    /** Whether the person has any class at all this session. */
    public function hasAny(User $user): bool
    {
        $sections = $this->scope->sections($user);

        return $sections === null || $sections->isNotEmpty();
    }

    /** "VI / A, VII (all sections)" - the classes this person may ask about. */
    public function describe(User $user): string
    {
        $sections = $this->scope->sections($user) ?? collect();
        $classes = SchoolClass::query()->whereIn('id', $sections->pluck('class'))->get()->keyBy('id');
        $names = Section::query()->whereIn('id', $sections->pluck('section')->filter())->pluck('name', 'id');

        return $sections
            ->map(function (array $s) use ($classes, $names) {
                $code = $classes->get($s['class'])?->code ?? '?';

                return $s['section'] === null ? $code.' (all sections)' : $code.' / '.$names->get($s['section'], '?');
            })
            ->unique()
            ->sort()
            ->implode(', ');
    }

    public function denial(User $user, string $language): string
    {
        return $this->hasAny($user)
            ? Phrases::get('not_in_classes', $language, ['classes' => $this->describe($user)])
            : Phrases::get('no_classes', $language);
    }
}
