<?php

namespace App\Support\SmartClass;

use App\Models\SchoolClass;
use App\Models\User;

/**
 * The main database's names behind the smart class database's plain numbers
 * (docs/design/smart-class-elibrary-plan.md 5): class names for class_id,
 * people's names for created_by / uploaded_by / user_id.
 *
 * The two databases are never joined. A screen hands in every id it is about
 * to show, all at once - one query for the classes, one for the people - and
 * each name is remembered for the rest of the request (a singleton), so a
 * list of a hundred PDFs costs two queries, not two hundred.
 *
 * A class or a person removed since still has a name: old rows keep saying
 * who uploaded them and which class they were for.
 */
class MainNames
{
    /** @var array<int, string> class id => name */
    private array $classes = [];

    /** @var array<int, string> user id => name */
    private array $users = [];

    public function forget(): void
    {
        $this->classes = [];
        $this->users = [];
    }

    /**
     * Class names by id, read together for the ids not read yet.
     *
     * @param  iterable<int|null>  $classIds
     * @return array<int, string> class id => name, for the ids asked that exist
     */
    public function classes(iterable $classIds): array
    {
        $ids = $this->wanted($classIds);
        $missing = array_values(array_diff($ids, array_keys($this->classes)));

        if ($missing !== []) {
            $found = SchoolClass::withTrashed()->whereKey($missing)->pluck('name', 'id')->all();

            foreach ($found as $id => $name) {
                $this->classes[(int) $id] = (string) $name;
            }
        }

        return array_intersect_key($this->classes, array_flip($ids));
    }

    /** One class's name; empty when it does not exist. */
    public function className(?int $classId): string
    {
        return $classId === null ? '' : ($this->classes([$classId])[$classId] ?? '');
    }

    /**
     * People's names by users.id, read together for the ids not read yet.
     *
     * @param  iterable<int|null>  $userIds
     * @return array<int, string> user id => name, for the ids asked that exist
     */
    public function users(iterable $userIds): array
    {
        $ids = $this->wanted($userIds);
        $missing = array_values(array_diff($ids, array_keys($this->users)));

        if ($missing !== []) {
            $found = User::query()->whereKey($missing)->pluck('name', 'id')->all();

            foreach ($found as $id => $name) {
                $this->users[(int) $id] = (string) $name;
            }
        }

        return array_intersect_key($this->users, array_flip($ids));
    }

    /** One person's name; "Unknown" when the login is gone. */
    public function userName(?int $userId): string
    {
        return $userId === null ? '' : ($this->users([$userId])[$userId] ?? __('Unknown'));
    }

    /**
     * @param  iterable<int|null>  $ids
     * @return list<int>
     */
    private function wanted(iterable $ids): array
    {
        $out = [];

        foreach ($ids as $id) {
            if ($id !== null && (int) $id > 0) {
                $out[(int) $id] = (int) $id;
            }
        }

        return array_values($out);
    }
}
