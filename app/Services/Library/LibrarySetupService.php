<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Models\Library\LibraryClass;
use App\Models\Library\LibraryStaff;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Support\Access\LibraryScope;
use App\Support\Context\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Library setup (LIBRARY_PLAN.md §2, §3): a library's name, its book number
 * prefix, the classes it serves, its librarians and its lending rules.
 *
 * The one rule that matters most lives here: **a class belongs to one
 * library only.** Ticking Class V for the senior library while the primary
 * library has it is refused with a sentence naming both, before anything is
 * saved; the unique key on library_classes refuses it again underneath.
 */
class LibrarySetupService
{
    public function __construct(private readonly LibraryScope $scope) {}

    /**
     * The fields of a library, as the setup form and any other caller send
     * them. Unprefixed: a form adds its own prefix.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(?Library $library = null): array
    {
        $unique = fn (string $column) => Rule::unique('libraries', $column)
            ->where('school_id', app(SchoolContext::class)->schoolId())
            ->whereNull('deleted_at')
            ->ignore($library?->id);

        return [
            'name' => ['required', 'string', 'max:100', $unique('name')],
            // Letters and digits only: it starts every book number (P-0001).
            'code' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9]+$/', $unique('code')],
            'loan_days' => ['required', 'integer', 'min:1', 'max:365'],
            'max_books_student' => ['required', 'integer', 'min:1', 'max:50'],
            'max_books_staff' => ['required', 'integer', 'min:1', 'max:50'],
            'due_alert_days' => ['required', 'integer', 'min:1', 'max:365'],
            'auto_membership' => ['boolean'],
            'staff_allowed' => ['boolean'],
            'block_when_overdue' => ['boolean'],
            'max_renewals' => ['required', 'integer', 'min:0', 'max:20'],
            'fine_enabled' => ['boolean'],
            'fine_per_day' => ['nullable', 'required_if_accepted:fine_enabled', 'numeric', 'min:0', 'max:10000'],
            'fine_max' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['boolean'],
        ];
    }

    /** @return array<string, string> what each field is called in a message */
    public static function attributes(): array
    {
        return [
            'name' => __('name'),
            'code' => __('short code'),
            'loan_days' => __('days a book can be kept'),
            'max_books_student' => __('books a student can take at one time'),
            'max_books_staff' => __('books a staff member can take at one time'),
            'due_alert_days' => __('days before a book is very late'),
            'max_renewals' => __('times a book can be given more days'),
            'fine_per_day' => __('late fine per day'),
            'fine_max' => __('most late fine for one book'),
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'code.regex' => __('Use only letters and numbers. It comes at the start of every book number, like P-0001.'),
            'code.unique' => __('Another library already uses this short code.'),
            'name.unique' => __('Another library already has this name.'),
        ];
    }

    /**
     * Add or change a library, with its classes and librarians.
     *
     * @param  array<string, mixed>  $data  the fields of rules()
     * @param  array<int|string>  $classIds  school_classes ids it serves
     * @param  array<int|string>  $staffIds  staff ids of its librarians
     */
    public function save(?Library $library, array $data, array $classIds, array $staffIds): Library
    {
        $values = Validator::make($data, self::rules($library), self::messages(), self::attributes())->validate();
        $values['code'] = strtoupper($values['code']);
        $values['fine_per_day'] = isset($values['fine_per_day']) && $values['fine_per_day'] !== '' ? (string) $values['fine_per_day'] : '0';
        $values['fine_max'] = isset($values['fine_max']) && $values['fine_max'] !== '' ? (string) $values['fine_max'] : null;

        $classIds = SchoolClass::query()->whereKey(array_map('intval', $classIds))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $staffIds = Staff::query()->whereKey(array_map('intval', $staffIds))->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->refuseTakenClasses($library, $classIds);

        try {
            $saved = DB::transaction(function () use ($library, $values, $classIds, $staffIds) {
                $library ??= new Library([
                    'sort_order' => ((int) Library::query()->max('sort_order')) + 10,
                    'created_by' => auth()->id(),
                ]);

                $library->fill([...$values, 'updated_by' => auth()->id()])->save();

                LibraryClass::query()->where('library_id', $library->id)->whereNotIn('school_class_id', $classIds ?: [0])->delete();
                $have = LibraryClass::query()->where('library_id', $library->id)->pluck('school_class_id')->map(fn ($id) => (int) $id)->all();

                foreach (array_diff($classIds, $have) as $classId) {
                    LibraryClass::create(['library_id' => $library->id, 'school_class_id' => $classId]);
                }

                LibraryStaff::query()->where('library_id', $library->id)->whereNotIn('staff_id', $staffIds ?: [0])->delete();
                $have = LibraryStaff::query()->where('library_id', $library->id)->pluck('staff_id')->map(fn ($id) => (int) $id)->all();

                foreach (array_diff($staffIds, $have) as $staffId) {
                    LibraryStaff::create(['library_id' => $library->id, 'staff_id' => $staffId]);
                }

                return $library;
            });
        } catch (UniqueConstraintViolationException) {
            // Another screen took the class between the check and the save.
            throw DomainRefusal::forField('classIds', __('Someone just put one of these classes in another library. Open the page again and check the classes.'));
        }

        $this->scope->forget();

        return $saved->fresh(['classes', 'librarians']) ?? $saved;
    }

    /**
     * Remove a library. Refused while it holds books - they would vanish with
     * it; switch it off instead - and while any of its books is out.
     */
    public function remove(Library $library): void
    {
        $out = $library->issues()->open()->count();

        if ($out > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}A book of :library is still given out. Take it back first, or untick “In use” instead.|[2,*]:count books of :library are still given out. Take them back first, or untick “In use” instead.',
                $out,
                ['count' => $out, 'library' => $library->name],
            ));
        }

        $books = $library->books()->count();

        if ($books > 0) {
            throw new DomainRefusal(trans_choice(
                '{1}:library still has a book. Remove it first, or untick “In use” instead.|[2,*]:library still has :count books. Remove them first, or untick “In use” instead.',
                $books,
                ['count' => $books, 'library' => $library->name],
            ));
        }

        DB::transaction(function () use ($library) {
            // Its classes are free for another library at once.
            LibraryClass::query()->where('library_id', $library->id)->delete();
            LibraryStaff::query()->where('library_id', $library->id)->delete();
            $library->delete();
        });

        $this->scope->forget();
    }

    /**
     * Which library each class is in now: class id => library.
     *
     * @return array<int, Library>
     */
    public function classOwners(): array
    {
        $libraries = Library::query()->get()->keyBy('id');
        $owners = [];

        foreach (LibraryClass::query()->get(['library_id', 'school_class_id']) as $row) {
            if ($library = $libraries->get($row->library_id)) {
                $owners[(int) $row->school_class_id] = $library;
            }
        }

        return $owners;
    }

    /**
     * The active classes no library serves - their students cannot borrow.
     *
     * @return Collection<int, SchoolClass>
     */
    public function unassignedClasses(): Collection
    {
        return SchoolClass::query()
            ->where('is_active', true)
            ->whereNotIn('id', LibraryClass::query()->whereIn('library_id', Library::query()->select('id'))->select('school_class_id'))
            ->ordered()
            ->get();
    }

    /**
     * A sentence per class already in another library: "Class V is already
     * in Primary Library."
     *
     * @param  list<int>  $classIds
     */
    private function refuseTakenClasses(?Library $library, array $classIds): void
    {
        $owners = $this->classOwners();
        $names = SchoolClass::query()->whereKey($classIds)->pluck('name', 'id');
        $clashes = [];

        foreach ($classIds as $classId) {
            $owner = $owners[$classId] ?? null;

            if ($owner !== null && $owner->id !== $library?->id) {
                $clashes[] = __(':class is already in :library.', ['class' => $names[$classId] ?? $classId, 'library' => $owner->name]);
            }
        }

        if ($clashes !== []) {
            throw DomainRefusal::forField('classIds', implode(' ', $clashes).' '.__('A class can be in only one library.'));
        }
    }
}
