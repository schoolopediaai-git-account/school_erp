<?php

namespace Database\Seeders;

use App\Models\Enrollment;
use App\Models\Library\Library;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibrarySetupService;
use App\Services\StaffService;
use App\Support\Access\LibraryScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * The library on a demonstration database (L-19): two libraries, each with
 * its own librarian, about 150 books apiece and two months of lending.
 *
 *   - Primary Library (P) - Nursery to Class V; Senior Library (S) - VI to XII
 *   - librarians: the staff already on the librarian role, else made here
 *     (with a login each, password "password")
 *   - 1-4 copies a book, numbered P-0001 / S-0001 by the library itself
 *   - about 60 lendings a library over the last 60 days, through the real
 *     circulation service with the clock wound back, so every event, due
 *     date and copy state is what the counter would have written: most
 *     returned (a few late, a few lost or damaged), some still out and not
 *     yet due, some 5-20 days late and about 10 between the two libraries
 *     more than a month late
 *
 * Idempotent: a library that exists is left as it is, a library with books
 * gets no more, and one with any lending gets no more lending. Random but
 * repeatable (a fixed seed), so two fresh databases match.
 */
class LibrarySeeder extends Seeder
{
    /** How far back the lending goes. */
    private const DAYS = 60;

    /** Lendings a library, roughly. */
    private const LENDINGS = 60;

    /** Lendings left out more than a month, per library. */
    private const VERY_LATE = 5;

    /** Lendings left out 5-20 days late, per library. */
    private const LATE = 7;

    private const TZ = 'Asia/Kolkata';

    private ?CarbonInterface $clock = null;

    public function run(): void
    {
        $context = app(SchoolContext::class);

        if ($context->school() === null || $context->sessionId() === null) {
            $this->command?->warn('LibrarySeeder: no school or no current session - nothing seeded.');

            return;
        }

        mt_srand(20261008);
        $before = Auth::user();
        // The clock is wound back while lending and put back as it was (a
        // test's frozen clock included).
        $this->clock = Carbon::getTestNow();

        try {
            [$first, $second] = $this->librarians();

            $classes = SchoolClass::query()->pluck('id', 'code');
            $primary = $this->library('Primary Library', 'P', ['NUR', 'LKG', 'UKG', 'I', 'II', 'III', 'IV', 'V'], $first, $classes);
            $senior = $this->library('Senior Library', 'S', ['VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'], $second, $classes);

            foreach ([[$primary, $first, self::primaryBooks()], [$senior, $second, self::seniorBooks()]] as [$library, $librarian, $books]) {
                $this->actAs($librarian);
                $this->books($library, $books);
                $this->lending($library);
            }
        } finally {
            Carbon::setTestNow($this->clock);
            $before instanceof Authenticatable ? Auth::setUser($before) : Auth::forgetUser();
            app(LibraryScope::class)->forget();
        }
    }

    // ----------------------------------------------------------- librarians

    /** @return array{0: Staff, 1: Staff} */
    private function librarians(): array
    {
        $roleId = Role::query()->where('code', 'librarian')->value('id');
        $found = Staff::query()->where('role_id', $roleId)->where('status', 'ACTIVE')->orderBy('id')->limit(2)->get()->values();

        $first = $found->get(0) ?? $this->appoint('Bhavna', 'Rao', 'F', '9880099009', 'library@school.test', (int) $roleId);
        $second = $found->get(1) ?? $this->appoint('Kavita', 'Menon', 'F', '9880099011', 'library.senior@school.test', (int) $roleId);

        foreach ([$first, $second] as $staff) {
            $this->login($staff, (int) $roleId);
        }

        return [$first, $second];
    }

    private function appoint(string $first, string $last, string $gender, string $mobile, string $email, int $roleId): Staff
    {
        $existing = Staff::query()->where('email', $email)->first();

        if ($existing) {
            return $existing;
        }

        $lookups = app(LookupCatalogue::class);

        return app(StaffService::class)->appoint(array_filter([
            'role_id' => $roleId,
            'designation_code' => $lookups->id('designation', 'LIBRARIAN') ? 'LIBRARIAN' : null,
            'department_code' => $lookups->id('department', 'LIBRARY') ? 'LIBRARY' : null,
            'employment_type_code' => $lookups->id('employment_type', 'PERMANENT') ? 'PERMANENT' : null,
            'joined_on' => '2021-06-14',
            'is_teaching' => false,
            'first_name' => $first,
            'last_name' => $last,
            'gender' => $gender,
            'mobile' => $mobile,
            'email' => $email,
            'nationality' => 'IN',
            'status' => 'ACTIVE',
        ], fn ($v) => $v !== null));
    }

    /** A login for a librarian who has none: their email, password "password". */
    private function login(Staff $staff, int $roleId): void
    {
        if ($staff->user_id) {
            return;
        }

        $email = $staff->email ?: 'library.'.$staff->id.'@school.test';

        $user = User::query()->firstOrCreate(['email' => $email], [
            'name' => $staff->fullName(),
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'role_id' => $roleId,
        ]);

        // A login already held by another staff record is not taken over.
        if (! Staff::query()->where('user_id', $user->id)->exists()) {
            $staff->update(['user_id' => $user->id]);
        }
    }

    private function actAs(Staff $staff): void
    {
        $user = $staff->fresh()?->user_id ? User::query()->find($staff->fresh()->user_id) : null;

        $user ? Auth::setUser($user) : Auth::forgetUser();
    }

    // ------------------------------------------------------------ libraries

    /**
     * @param  list<string>  $codes
     * @param  Collection<string, int>  $classes
     */
    private function library(string $name, string $code, array $codes, Staff $librarian, Collection $classes): Library
    {
        $existing = Library::query()->where('code', $code)->first();

        if ($existing) {
            return $existing;
        }

        // A class another library already serves stays where it is.
        $owners = app(LibrarySetupService::class)->classOwners();
        $classIds = collect($codes)->map(fn (string $c) => $classes[$c] ?? null)->filter()
            ->reject(fn (int $id) => isset($owners[$id]))
            ->values()->all();

        return app(LibrarySetupService::class)->save(
            null,
            ['name' => $name, 'code' => $code, ...Library::RULE_DEFAULTS, 'is_active' => true],
            $classIds,
            [$librarian->id],
        );
    }

    // ---------------------------------------------------------------- books

    /** @param list<array{0: string, 1: ?string, 2: string, 3: string, 4: int}> $books title, author, category, language, price */
    private function books(Library $library, array $books): void
    {
        if ($library->books()->exists()) {
            return;
        }

        $service = app(LibraryBookService::class);
        $racks = [];

        foreach ($books as [$title, $author, $category, $language, $price]) {
            $racks[$category] ??= chr(65 + count($racks) % 26).'-'.(1 + intdiv(count($racks), 26));

            $book = $service->save(null, [
                'library_id' => $library->id,
                'title' => $title,
                'author' => $author,
                'category_code' => $category,
                'language_code' => $language,
                'rack' => $racks[$category],
                'price' => $price,
                'published_year' => mt_rand(1995, 2025),
            ]);

            $service->addCopies($book, mt_rand(1, 4), [], Carbon::now()->subYears(mt_rand(1, 6))->toDateString());
        }
    }

    // -------------------------------------------------------------- lending

    private function lending(Library $library): void
    {
        if (LibraryIssue::query()->where('library_id', $library->id)->exists()) {
            return;
        }

        $students = $this->students($library);

        if ($students->isEmpty()) {
            return;
        }

        $staff = Staff::query()->where('status', 'ACTIVE')->orderBy('id')->limit(12)->get();
        $members = app(LibraryMembershipService::class);
        $circulation = app(LibraryCirculationService::class);
        $copies = LibraryCopy::query()->where('library_id', $library->id)->where('status', LibraryCopy::STATUS_AVAILABLE)->pluck('id')->all();

        $today = Carbon::now(self::TZ)->startOfDay();
        $start = $today->copy()->subDays(self::DAYS);
        $perDay = self::LENDINGS / self::DAYS;

        /** @var array<string, list<array{copy: int, condition: string}>> $returns date => what comes back that day */
        $returns = [];
        $holding = [];
        $veryLate = 0;
        $late = 0;
        $window = 0;
        $made = 0;

        try {
            for ($day = $start->copy(); $day->lessThanOrEqualTo($today); $day->addDay()) {
                // Morning: the day's lendings. Sundays the library is shut.
                if (! $day->isSunday()) {
                    Carbon::setTestNow($day->copy()->setTime(10, mt_rand(0, 59))->utc());
                    $count = $this->poisson($perDay * 1.15);

                    for ($i = 0; $i < $count && $copies !== []; $i++) {
                        $daysAgo = (int) $day->diffInDays($today);
                        $person = (mt_rand(1, 100) <= 10 && $staff->isNotEmpty() && $library->staff_allowed)
                            ? $staff[mt_rand(0, $staff->count() - 1)]
                            : $students[mt_rand(0, $students->count() - 1)];
                        $key = ($person instanceof Student ? 's' : 't').$person->id;

                        // Nobody past their limit: the demo never needs a reason typed.
                        if (($holding[$key] ?? 0) >= 1) {
                            continue;
                        }

                        $pick = array_rand($copies);
                        $copyId = $copies[$pick];

                        try {
                            $member = $members->memberFor($library, $person);

                            if ($member->status !== LibraryMember::STATUS_ACTIVE) {
                                continue;
                            }

                            $circulation->issue($member, [LibraryCopy::query()->findOrFail($copyId)]);
                        } catch (Throwable) {
                            continue;
                        }

                        unset($copies[$pick]);
                        $holding[$key] = ($holding[$key] ?? 0) + 1;
                        $made++;

                        // What happens to it. Due after the loan days (15).
                        if ($daysAgo > 46 && $veryLate < self::VERY_LATE) {
                            $veryLate++;     // still out, more than a month late

                            continue;
                        }

                        // Every other lending of that fortnight, so the days late spread from 5 to 20.
                        if ($daysAgo >= 20 && $daysAgo <= 35 && $late < self::LATE && $window++ % 2 === 0) {
                            $late++;         // still out, 5-20 days late

                            continue;
                        }

                        if ($daysAgo < 15 && mt_rand(1, 100) <= 55) {
                            continue;        // still out, not due yet
                        }

                        $after = mt_rand(1, 100) <= 80 ? mt_rand(4, 15) : mt_rand(16, 24);
                        $back = $day->copy()->addDays(min($after, max(1, $daysAgo)));

                        if ($back->greaterThan($today)) {
                            continue;
                        }

                        $roll = mt_rand(1, 100);
                        $returns[$back->toDateString()][] = [
                            'copy' => $copyId,
                            'key' => $key,
                            'condition' => $roll <= 3 ? LibraryIssue::CONDITION_LOST : ($roll <= 6 ? LibraryIssue::CONDITION_DAMAGED : LibraryIssue::CONDITION_OK),
                        ];
                    }
                }

                // Afternoon: what comes back today.
                foreach ($returns[$day->toDateString()] ?? [] as $back) {
                    Carbon::setTestNow($day->copy()->setTime(14, mt_rand(0, 59))->utc());

                    try {
                        $circulation->return(LibraryCopy::query()->findOrFail($back['copy']), $back['condition']);
                    } catch (Throwable) {
                        continue;
                    }

                    $holding[$back['key']] = max(0, ($holding[$back['key']] ?? 1) - 1);

                    if ($back['condition'] === LibraryIssue::CONDITION_OK) {
                        $copies[] = $back['copy'];
                    }
                }
            }
        } finally {
            Carbon::setTestNow($this->clock);
        }

        $this->command?->info("LibrarySeeder: {$library->name} - {$made} lendings.");
    }

    /**
     * Students of the library's classes this session.
     *
     * @return Collection<int, Student>
     */
    private function students(Library $library): Collection
    {
        $classIds = $library->classes()->pluck('school_classes.id');

        return Student::query()
            ->whereIn('id', Enrollment::query()->whereIn('school_class_id', $classIds)->select('student_id'))
            ->where('status', 'ACTIVE')
            ->orderBy('id')
            ->limit(400)
            ->get();
    }

    /** A small whole number around $mean: how many lendings a day. */
    private function poisson(float $mean): int
    {
        $limit = exp(-$mean);
        $p = 1.0;
        $k = 0;

        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $limit);

        return $k - 1;
    }

    // ------------------------------------------------------------ catalogue

    /** @return list<array{0: string, 1: ?string, 2: string, 3: string, 4: int}> */
    public static function primaryBooks(): array
    {
        $books = [
            ['Panchatantra Stories', 'Vishnu Sharma', 'STORY', 'ENGLISH', 180],
            ['Jataka Tales', null, 'STORY', 'ENGLISH', 150],
            ['Akbar and Birbal', null, 'STORY', 'ENGLISH', 120],
            ['Tenali Raman Stories', null, 'STORY', 'ENGLISH', 120],
            ['Hitopadesha Tales', 'Narayana Pandit', 'STORY', 'ENGLISH', 160],
            ['Vikram and Betaal', null, 'STORY', 'ENGLISH', 140],
            ['Grandma\'s Bag of Stories', 'Sudha Murty', 'STORY', 'ENGLISH', 250],
            ['How I Taught My Grandmother to Read', 'Sudha Murty', 'STORY', 'ENGLISH', 199],
            ['The Magic Drum and Other Favourite Stories', 'Sudha Murty', 'STORY', 'ENGLISH', 225],
            ['The Blue Umbrella', 'Ruskin Bond', 'STORY', 'ENGLISH', 150],
            ['The Room on the Roof', 'Ruskin Bond', 'NOVEL', 'ENGLISH', 199],
            ['Rusty Runs Away', 'Ruskin Bond', 'STORY', 'ENGLISH', 175],
            ['The Cherry Tree', 'Ruskin Bond', 'STORY', 'ENGLISH', 130],
            ['Angry River', 'Ruskin Bond', 'STORY', 'ENGLISH', 140],
            ['Swami and Friends', 'R. K. Narayan', 'NOVEL', 'ENGLISH', 199],
            ['Malgudi Schooldays', 'R. K. Narayan', 'STORY', 'ENGLISH', 175],
            ['The Jungle Book', 'Rudyard Kipling', 'STORY', 'ENGLISH', 160],
            ['Alice in Wonderland', 'Lewis Carroll', 'NOVEL', 'ENGLISH', 150],
            ['The Adventures of Pinocchio', 'Carlo Collodi', 'NOVEL', 'ENGLISH', 150],
            ['Charlotte\'s Web', 'E. B. White', 'NOVEL', 'ENGLISH', 299],
            ['Matilda', 'Roald Dahl', 'NOVEL', 'ENGLISH', 350],
            ['Charlie and the Chocolate Factory', 'Roald Dahl', 'NOVEL', 'ENGLISH', 350],
            ['The Enchanted Wood', 'Enid Blyton', 'NOVEL', 'ENGLISH', 250],
            ['Five on a Treasure Island', 'Enid Blyton', 'NOVEL', 'ENGLISH', 250],
            ['The Magic Faraway Tree', 'Enid Blyton', 'NOVEL', 'ENGLISH', 250],
            ['Malory Towers: First Term', 'Enid Blyton', 'NOVEL', 'ENGLISH', 250],
            ['The Very Hungry Caterpillar', 'Eric Carle', 'STORY', 'ENGLISH', 299],
            ['Where the Wild Things Are', 'Maurice Sendak', 'STORY', 'ENGLISH', 299],
            ['Rhymes for Little Ones', null, 'POETRY', 'ENGLISH', 95],
            ['Mother Goose Nursery Rhymes', null, 'POETRY', 'ENGLISH', 120],
            ['Bal Kavitayen', null, 'POETRY', 'HINDI', 90],
            ['Idgah', 'Munshi Premchand', 'STORY', 'HINDI', 60],
            ['Panchtantra Ki Kahaniyan', 'Vishnu Sharma', 'STORY', 'HINDI', 110],
            ['Akbar Birbal Ke Kisse', null, 'STORY', 'HINDI', 95],
            ['Dadi Maa Ki Kahaniyan', null, 'STORY', 'HINDI', 85],
            ['Chandamama Ki Sair', null, 'STORY', 'HINDI', 90],
            ['Thakurmar Jhuli', 'Dakshinaranjan Mitra Majumdar', 'STORY', 'BENGALI', 175],
            ['Abol Tabol', 'Sukumar Ray', 'POETRY', 'BENGALI', 150],
            ['Hitopadesh Katha', null, 'STORY', 'SANSKRIT', 120],
            ['My First Book of Science', null, 'SCIENCE', 'ENGLISH', 225],
            ['Why Is the Sky Blue?', null, 'SCIENCE', 'ENGLISH', 199],
            ['Plants Around Us', null, 'SCIENCE', 'ENGLISH', 160],
            ['Our Solar System', null, 'SCIENCE', 'ENGLISH', 210],
            ['Fun with Numbers', null, 'MATHS', 'ENGLISH', 140],
            ['Tables and Mental Maths', null, 'MATHS', 'ENGLISH', 95],
            ['Maths Puzzles for Kids', null, 'MATHS', 'ENGLISH', 175],
            ['My First Atlas of India', null, 'GEOGRAPHY', 'ENGLISH', 250],
            ['Children\'s Picture Atlas', null, 'GEOGRAPHY', 'ENGLISH', 299],
            ['Stories from Indian History', null, 'HISTORY', 'ENGLISH', 180],
            ['Our Freedom Fighters', null, 'HISTORY', 'ENGLISH', 150],
            ['My Book of General Knowledge', null, 'GK', 'ENGLISH', 160],
            ['Quiz Time for Juniors', null, 'GK', 'ENGLISH', 140],
            ['Mahatma Gandhi for Children', null, 'BIOGRAPHY', 'ENGLISH', 130],
            ['A. P. J. Abdul Kalam: The Missile Man', null, 'BIOGRAPHY', 'ENGLISH', 150],
            ['Swami Vivekananda for Children', null, 'BIOGRAPHY', 'ENGLISH', 130],
            ['Oxford Children\'s Dictionary', 'Oxford University Press', 'DICTIONARY', 'ENGLISH', 395],
            ['My First Picture Dictionary', null, 'DICTIONARY', 'ENGLISH', 250],
            ['Hindi-English Shabdkosh for Children', null, 'DICTIONARY', 'HINDI', 220],
            ['Children\'s Encyclopaedia of Animals', null, 'REFERENCE', 'ENGLISH', 499],
            ['Ramayana for Children', null, 'RELIGION', 'ENGLISH', 199],
            ['Mahabharata for Children', null, 'RELIGION', 'ENGLISH', 199],
            ['Moral Stories for Children', null, 'RELIGION', 'ENGLISH', 120],
            ['Drawing and Colouring Book', null, 'ART', 'ENGLISH', 80],
            ['Paper Craft for Kids', null, 'ART', 'ENGLISH', 150],
            ['Origami Made Easy', null, 'ART', 'ENGLISH', 175],
            ['Computer Fun for Kids', null, 'COMPUTER', 'ENGLISH', 210],
            ['Chhota Bheem and the Throne of Bali', null, 'COMICS', 'ENGLISH', 99],
            ['Chacha Chaudhary Comics', 'Pran', 'COMICS', 'HINDI', 60],
            ['Champak (Bound Volume)', 'Delhi Press', 'MAGAZINE', 'HINDI', 240],
            ['Nandan (Bound Volume)', 'Hindustan Times', 'MAGAZINE', 'HINDI', 240],
            ['Magic Pot (Bound Volume)', 'Delhi Press', 'MAGAZINE', 'ENGLISH', 240],
        ];

        foreach (['Krishna', 'Hanuman', 'Shivaji', 'Rani of Jhansi', 'Ganesha', 'Prahlad', 'Dhruva and Ashtavakra', 'Savitri', 'Birbal the Wise', 'Tenali Raman', 'Buddha', 'Guru Nanak', 'Ashoka', 'Tales of Arjuna', 'Kalidasa', 'Raja Raja Chola', 'Swami Vivekananda', 'Subhas Chandra Bose', 'Bhagat Singh', 'Rana Pratap', 'Chanakya', 'Harishchandra', 'Nala Damayanti', 'Karna', 'Bheema', 'Shakuntala', 'Panchatantra: The Jackal and the Drum', 'Jataka Tales: Monkey Stories', 'Tales of Shivaji', 'Vivekananda'] as $title) {
            $books[] = ['Amar Chitra Katha: '.$title, 'Anant Pai', 'COMICS', 'ENGLISH', 70];
        }

        for ($n = 1; $n <= 20; $n++) {
            $books[] = ['Tinkle Digest No. '.(100 + $n * 7), 'Tinkle', 'COMICS', 'ENGLISH', 90];
        }

        foreach (['I', 'II', 'III', 'IV', 'V'] as $class) {
            $books[] = ["Marigold — English Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 65];
            $books[] = ["Rimjhim — Hindi Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'HINDI', 60];
            $books[] = ["Math-Magic for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 60];
        }

        foreach (['III', 'IV', 'V'] as $class) {
            $books[] = ["Looking Around (EVS) for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 70];
        }

        foreach (['Alphabet', 'Numbers', 'Colours and Shapes', 'Animals', 'Birds', 'Fruits and Vegetables', 'Transport', 'Our Helpers', 'Seasons', 'Good Habits'] as $topic) {
            $books[] = ["My Big Book of {$topic}", null, 'STORY', 'ENGLISH', 120];
        }

        return $books;
    }

    /** @return list<array{0: string, 1: ?string, 2: string, 3: string, 4: int}> */
    public static function seniorBooks(): array
    {
        $books = [
            ['Wings of Fire', 'A. P. J. Abdul Kalam', 'BIOGRAPHY', 'ENGLISH', 299],
            ['Ignited Minds', 'A. P. J. Abdul Kalam', 'BIOGRAPHY', 'ENGLISH', 250],
            ['The Story of My Experiments with Truth', 'M. K. Gandhi', 'BIOGRAPHY', 'ENGLISH', 199],
            ['The Discovery of India', 'Jawaharlal Nehru', 'HISTORY', 'ENGLISH', 499],
            ['Glimpses of World History', 'Jawaharlal Nehru', 'HISTORY', 'ENGLISH', 599],
            ['India After Gandhi', 'Ramachandra Guha', 'HISTORY', 'ENGLISH', 799],
            ['Freedom at Midnight', 'Larry Collins, Dominique Lapierre', 'HISTORY', 'ENGLISH', 450],
            ['Gitanjali', 'Rabindranath Tagore', 'POETRY', 'ENGLISH', 175],
            ['Gitanjali', 'Rabindranath Tagore', 'POETRY', 'BENGALI', 160],
            ['Madhushala', 'Harivansh Rai Bachchan', 'POETRY', 'HINDI', 150],
            ['Rashmirathi', 'Ramdhari Singh Dinkar', 'POETRY', 'HINDI', 175],
            ['Godan', 'Munshi Premchand', 'NOVEL', 'HINDI', 250],
            ['Nirmala', 'Munshi Premchand', 'NOVEL', 'HINDI', 150],
            ['Mansarovar (Part 1)', 'Munshi Premchand', 'STORY', 'HINDI', 199],
            ['Gunahon Ka Devta', 'Dharamvir Bharati', 'NOVEL', 'HINDI', 299],
            ['Raag Darbari', 'Shrilal Shukla', 'NOVEL', 'HINDI', 350],
            ['Pather Panchali', 'Bibhutibhushan Bandyopadhyay', 'NOVEL', 'BENGALI', 299],
            ['Devdas', 'Sarat Chandra Chattopadhyay', 'NOVEL', 'BENGALI', 175],
            ['The Guide', 'R. K. Narayan', 'NOVEL', 'ENGLISH', 250],
            ['Malgudi Days', 'R. K. Narayan', 'STORY', 'ENGLISH', 225],
            ['The Financial Expert', 'R. K. Narayan', 'NOVEL', 'ENGLISH', 225],
            ['Train to Pakistan', 'Khushwant Singh', 'NOVEL', 'ENGLISH', 250],
            ['Untouchable', 'Mulk Raj Anand', 'NOVEL', 'ENGLISH', 225],
            ['The God of Small Things', 'Arundhati Roy', 'NOVEL', 'ENGLISH', 399],
            ['The White Tiger', 'Aravind Adiga', 'NOVEL', 'ENGLISH', 399],
            ['Five Point Someone', 'Chetan Bhagat', 'NOVEL', 'ENGLISH', 199],
            ['The Palace of Illusions', 'Chitra Banerjee Divakaruni', 'NOVEL', 'ENGLISH', 399],
            ['The Immortals of Meluha', 'Amish Tripathi', 'NOVEL', 'ENGLISH', 350],
            ['Wise and Otherwise', 'Sudha Murty', 'STORY', 'ENGLISH', 250],
            ['The Diary of a Young Girl', 'Anne Frank', 'BIOGRAPHY', 'ENGLISH', 199],
            ['To Kill a Mockingbird', 'Harper Lee', 'NOVEL', 'ENGLISH', 399],
            ['Animal Farm', 'George Orwell', 'NOVEL', 'ENGLISH', 150],
            ['Nineteen Eighty-Four', 'George Orwell', 'NOVEL', 'ENGLISH', 250],
            ['The Old Man and the Sea', 'Ernest Hemingway', 'NOVEL', 'ENGLISH', 175],
            ['Great Expectations', 'Charles Dickens', 'NOVEL', 'ENGLISH', 250],
            ['A Tale of Two Cities', 'Charles Dickens', 'NOVEL', 'ENGLISH', 250],
            ['Pride and Prejudice', 'Jane Austen', 'NOVEL', 'ENGLISH', 225],
            ['The Merchant of Venice', 'William Shakespeare', 'NOVEL', 'ENGLISH', 120],
            ['Julius Caesar', 'William Shakespeare', 'NOVEL', 'ENGLISH', 120],
            ['The Alchemist', 'Paulo Coelho', 'NOVEL', 'ENGLISH', 299],
            ['Harry Potter and the Philosopher\'s Stone', 'J. K. Rowling', 'NOVEL', 'ENGLISH', 499],
            ['A Brief History of Time', 'Stephen Hawking', 'SCIENCE', 'ENGLISH', 450],
            ['Surely You\'re Joking, Mr. Feynman!', 'Richard P. Feynman', 'SCIENCE', 'ENGLISH', 499],
            ['The Selfish Gene', 'Richard Dawkins', 'SCIENCE', 'ENGLISH', 550],
            ['Concepts of Physics, Vol. 1', 'H. C. Verma', 'SCIENCE', 'ENGLISH', 545],
            ['Concepts of Physics, Vol. 2', 'H. C. Verma', 'SCIENCE', 'ENGLISH', 545],
            ['Problems in General Physics', 'I. E. Irodov', 'SCIENCE', 'ENGLISH', 425],
            ['Organic Chemistry', 'Morrison and Boyd', 'SCIENCE', 'ENGLISH', 899],
            ['Physical Chemistry', 'O. P. Tandon', 'SCIENCE', 'ENGLISH', 750],
            ['Objective Biology', 'Dinesh', 'SCIENCE', 'ENGLISH', 650],
            ['Mathematics for Class 9', 'R. D. Sharma', 'MATHS', 'ENGLISH', 575],
            ['Mathematics for Class 10', 'R. D. Sharma', 'MATHS', 'ENGLISH', 595],
            ['Mathematics for Class 11', 'R. D. Sharma', 'MATHS', 'ENGLISH', 795],
            ['Mathematics for Class 12 (Vol. 1)', 'R. D. Sharma', 'MATHS', 'ENGLISH', 695],
            ['Mathematics for Class 12 (Vol. 2)', 'R. D. Sharma', 'MATHS', 'ENGLISH', 695],
            ['Secondary School Mathematics', 'R. S. Aggarwal', 'MATHS', 'ENGLISH', 495],
            ['Senior Secondary School Mathematics', 'R. S. Aggarwal', 'MATHS', 'ENGLISH', 650],
            ['Mathematical Olympiad Primer', null, 'MATHS', 'ENGLISH', 399],
            ['The Man Who Knew Infinity', 'Robert Kanigel', 'BIOGRAPHY', 'ENGLISH', 499],
            ['Certificate Physical and Human Geography', 'Goh Cheng Leong', 'GEOGRAPHY', 'ENGLISH', 450],
            ['Oxford Student Atlas for India', 'Oxford University Press', 'GEOGRAPHY', 'ENGLISH', 375],
            ['India: A History', 'John Keay', 'HISTORY', 'ENGLISH', 699],
            ['Indian Polity', 'M. Laxmikanth', 'COMPETITIVE', 'ENGLISH', 850],
            ['Lucent\'s General Knowledge', 'Lucent Publications', 'GK', 'ENGLISH', 260],
            ['Manorama Yearbook 2026', 'Malayala Manorama', 'GK', 'ENGLISH', 350],
            ['Quantitative Aptitude', 'R. S. Aggarwal', 'COMPETITIVE', 'ENGLISH', 699],
            ['A Modern Approach to Verbal and Non-Verbal Reasoning', 'R. S. Aggarwal', 'COMPETITIVE', 'ENGLISH', 650],
            ['Word Power Made Easy', 'Norman Lewis', 'REFERENCE', 'ENGLISH', 199],
            ['High School English Grammar and Composition', 'Wren and Martin', 'REFERENCE', 'ENGLISH', 499],
            ['Oxford Advanced Learner\'s Dictionary', 'Oxford University Press', 'DICTIONARY', 'ENGLISH', 795],
            ['Roget\'s Thesaurus', 'Peter Mark Roget', 'DICTIONARY', 'ENGLISH', 450],
            ['Hindi-English Dictionary', 'Hardev Bahri', 'DICTIONARY', 'HINDI', 425],
            ['Sanskrit-Hindi Kosh', 'Vaman Shivram Apte', 'DICTIONARY', 'SANSKRIT', 550],
            ['Bhagavad Gita As It Is', 'A. C. Bhaktivedanta Swami Prabhupada', 'RELIGION', 'ENGLISH', 350],
            ['Ramcharitmanas', 'Goswami Tulsidas', 'RELIGION', 'HINDI', 299],
            ['Computer Science with Python, Class 11', 'Sumita Arora', 'COMPUTER', 'ENGLISH', 595],
            ['Computer Science with Python, Class 12', 'Sumita Arora', 'COMPUTER', 'ENGLISH', 625],
            ['Let Us C', 'Yashavant Kanetkar', 'COMPUTER', 'ENGLISH', 399],
            ['Introduction to Algorithms', 'Cormen, Leiserson, Rivest, Stein', 'COMPUTER', 'ENGLISH', 1299],
            ['Sketching and Drawing for Beginners', null, 'ART', 'ENGLISH', 299],
            ['Indian Art and Culture', 'Nitin Singhania', 'ART', 'ENGLISH', 599],
            ['Science Reporter (Bound Volume)', 'CSIR-NIScPR', 'MAGAZINE', 'ENGLISH', 300],
            ['Competition Success Review (Bound Volume)', null, 'MAGAZINE', 'ENGLISH', 300],
            ['Le Petit Prince', 'Antoine de Saint-Exupéry', 'NOVEL', 'FRENCH', 350],
            ['Die Verwandlung', 'Franz Kafka', 'NOVEL', 'GERMAN', 299],
        ];

        foreach (['VI', 'VII', 'VIII', 'IX', 'X'] as $class) {
            $books[] = ["Mathematics Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 75];
            $books[] = ["Science Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 80];
            $books[] = ["Ganit — Class {$class}", 'NCERT', 'TEXTBOOK', 'HINDI', 70];
            $books[] = ["Social Science for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 85];
        }

        foreach (['VI' => 'Honeysuckle', 'VII' => 'Honeycomb', 'VIII' => 'Honeydew', 'IX' => 'Beehive', 'X' => 'First Flight'] as $class => $name) {
            $books[] = ["{$name} — English Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 65];
        }

        foreach (['VI', 'VII', 'VIII'] as $class) {
            $books[] = ["Vasant — Hindi Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'HINDI', 60];
            $books[] = ["Ruchira — Sanskrit Textbook for Class {$class}", 'NCERT', 'TEXTBOOK', 'SANSKRIT', 55];
        }

        foreach (['XI', 'XII'] as $class) {
            foreach (['Hindi — Aroh / Antra', 'Physics Part I', 'Physics Part II', 'Chemistry Part I', 'Chemistry Part II', 'Biology', 'Mathematics', 'Accountancy', 'Economics', 'Business Studies', 'English — Hornbill / Flamingo'] as $subject) {
                $books[] = ["{$subject}, Class {$class}", 'NCERT', 'TEXTBOOK', 'ENGLISH', 90];
            }
        }

        foreach (['Physics', 'Chemistry', 'Mathematics', 'Biology'] as $subject) {
            $books[] = ["NCERT Exemplar Problems — {$subject} Class 11", 'NCERT', 'COMPETITIVE', 'ENGLISH', 150];
            $books[] = ["NCERT Exemplar Problems — {$subject} Class 12", 'NCERT', 'COMPETITIVE', 'ENGLISH', 160];
        }

        return $books;
    }
}
