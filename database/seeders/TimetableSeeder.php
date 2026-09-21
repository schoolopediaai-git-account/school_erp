<?php

namespace Database\Seeders;

use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use App\Services\StaffService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Everything a timetable needs, the way a real CBSE school of this size is
 * set up, so the setup screens - and later the generator - have a whole
 * school to work on:
 *
 *   - two bells: the main school (8 periods, 5 on Saturday) and a shorter
 *     pre-primary day;
 *   - a subject list and weekly load for each stage (pre-primary, I-II,
 *     III-V, VI-VIII, IX-X, XI-XII science), each adding up to its week;
 *   - a home room for every section, and the labs, library and grounds;
 *   - enough teachers to cover it (about 60), each under 30 periods a week:
 *     a class teacher for every pre-primary and primary section who takes
 *     most of its periods, and subject teachers from VI up;
 *   - the principal and vice principal on a light load, the vice principal
 *     kept free for the first two periods (office).
 *
 * Runs once: a school with a bell already set up is left alone. Written
 * through TimetableSetupService like every other setup row.
 */
class TimetableSeeder extends Seeder
{
    /** Periods a week a seeded teacher is filled up to. */
    private const FILL = 30;

    /** The limits a seeded teacher gets: a full week, seven a day, four in a row. */
    private const LIMITS = ['max_per_day' => 7, 'max_per_week' => 32, 'max_in_a_row' => 4];

    /** Class code => stage. */
    private const STAGES = [
        'NUR' => 'pre', 'LKG' => 'pre', 'UKG' => 'pre',
        'I' => 'lower', 'II' => 'lower',
        'III' => 'upper', 'IV' => 'upper', 'V' => 'upper',
        'VI' => 'middle', 'VII' => 'middle', 'VIII' => 'middle',
        'IX' => 'secondary', 'X' => 'secondary',
        'XI' => 'senior', 'XII' => 'senior',
    ];

    /** Stage => subject code => periods a week. Each adds up to the stage's week. */
    private const LOADS = [
        'pre' => ['ENG' => 7, 'HIN' => 5, 'MATH' => 6, 'GK' => 3, 'ART' => 4, 'PE' => 4],
        'lower' => ['ENG' => 8, 'HIN' => 7, 'MATH' => 8, 'EVS' => 6, 'COMP' => 2, 'ART' => 3, 'PE' => 4, 'MORAL' => 2, 'GK' => 2, 'LIB' => 1, 'WORK' => 2],
        'upper' => ['ENG' => 7, 'HIN' => 6, 'MATH' => 8, 'SCI' => 5, 'SST' => 5, 'COMP' => 3, 'ART' => 2, 'PE' => 3, 'MORAL' => 1, 'GK' => 2, 'LIB' => 1, 'WORK' => 2],
        'middle' => ['ENG' => 7, 'HIN' => 6, 'MATH' => 8, 'SCI' => 7, 'SST' => 6, 'SANS' => 3, 'COMP' => 3, 'PE' => 2, 'ART' => 1, 'LIB' => 1, 'WORK' => 1],
        'secondary' => ['ENG' => 7, 'HIN' => 6, 'MATH' => 8, 'SCI' => 8, 'SST' => 7, 'COMP' => 4, 'PE' => 2, 'ART' => 1, 'LIB' => 1, 'WORK' => 1],
        'senior' => ['ENG' => 6, 'PHY' => 8, 'CHEM' => 8, 'MATH' => 8, 'BIO' => 7, 'COMP' => 3, 'PE' => 3, 'LIB' => 2],
    ];

    /**
     * What the class teacher of a pre-primary or primary section takes
     * themselves; the rest goes to subject teachers.
     */
    private const HOMEROOM = [
        'pre' => ['ENG', 'HIN', 'MATH', 'GK'],
        'lower' => ['ENG', 'MATH', 'EVS', 'MORAL', 'GK'],
        'upper' => ['ENG', 'MATH', 'SST', 'MORAL', 'GK'],
    ];

    /** Subjects taught by one pool of specialists across the whole school. */
    private const SPECIALIST = ['PE', 'ART', 'WORK', 'LIB', 'COMP'];

    /** Subject => [department, designation for the stage band]. */
    private const DEPARTMENTS = [
        'ENG' => 'ENGLISH', 'HIN' => 'HINDI', 'SANS' => 'SANSKRIT', 'MATH' => 'MATHS',
        'SCI' => 'SCIENCE', 'EVS' => 'SCIENCE', 'SST' => 'SOCIAL_SCIENCE', 'PHY' => 'PHYSICS',
        'CHEM' => 'CHEMISTRY', 'BIO' => 'BIOLOGY', 'COMP' => 'COMPUTER', 'PE' => 'SPORTS',
        'ART' => 'ARTS', 'WORK' => 'ARTS', 'LIB' => 'LIBRARY', 'MORAL' => 'PRIMARY', 'GK' => 'PRIMARY',
    ];

    private const FIRST_NAMES = [
        ['Aarti', 'F'], ['Rohit', 'M'], ['Neha', 'F'], ['Sandeep', 'M'], ['Pooja', 'F'], ['Vikas', 'M'],
        ['Kavita', 'F'], ['Rajesh', 'M'], ['Swati', 'F'], ['Manoj', 'M'], ['Priyanka', 'F'], ['Amit', 'M'],
        ['Shalini', 'F'], ['Deepak', 'M'], ['Ritu', 'F'], ['Sanjay', 'M'], ['Anjali', 'F'], ['Nitin', 'M'],
        ['Sunita', 'F'], ['Rakesh', 'M'], ['Meera', 'F'], ['Gaurav', 'M'], ['Rekha', 'F'], ['Alok', 'M'],
        ['Nidhi', 'F'], ['Harish', 'M'], ['Jyoti', 'F'], ['Pankaj', 'M'], ['Seema', 'F'], ['Tarun', 'M'],
        ['Divya', 'F'], ['Mukesh', 'M'], ['Poonam', 'F'], ['Ashok', 'M'], ['Geeta', 'F'], ['Vivek', 'M'],
        ['Madhu', 'F'], ['Sachin', 'M'], ['Usha', 'F'], ['Ajay', 'M'], ['Lata', 'F'], ['Kunal', 'M'],
        ['Rashmi', 'F'], ['Prakash', 'M'], ['Sarita', 'F'], ['Naveen', 'M'], ['Komal', 'F'], ['Yogesh', 'M'],
        ['Archana', 'F'], ['Hemant', 'M'], ['Bhavna', 'F'], ['Dinesh', 'M'], ['Mamta', 'F'], ['Rahul', 'M'],
        ['Sneha', 'F'], ['Arun', 'M'], ['Vandana', 'F'], ['Suresh', 'M'], ['Preeti', 'F'], ['Mohit', 'M'],
        ['Shweta', 'F'], ['Kiran', 'M'], ['Asha', 'F'], ['Vinod', 'M'],
    ];

    private const LAST_NAMES = [
        'Sharma', 'Verma', 'Gupta', 'Singh', 'Mishra', 'Joshi', 'Pandey', 'Nair', 'Reddy', 'Kulkarni',
        'Chauhan', 'Yadav', 'Saxena', 'Bhatt', 'Menon', 'Das', 'Rao', 'Pillai', 'Tiwari', 'Agarwal',
        'Kapoor', 'Malhotra', 'Srivastava', 'Chatterjee', 'Banerjee', 'Patil', 'Deshmukh', 'Shetty',
    ];

    private TimetableSetupService $setup;

    private StaffService $staff;

    /** @var array<int, int> staff id => periods given so far */
    private array $given = [];

    /** @var array<string, list<Staff>> pool key => teachers in it */
    private array $pools = [];

    private int $made = 0;

    public function run(): void
    {
        $context = app(SchoolContext::class);

        if ($context->school() === null || $context->session() === null || BellSchedule::query()->exists()) {
            return;
        }

        $this->setup = app(TimetableSetupService::class);
        $this->staff = app(StaffService::class);
        mt_srand(2026);

        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get()
            ->filter(fn (SchoolClass $c) => isset(self::STAGES[$c->code]));

        $this->bells($classes);
        $subjects = $this->subjects();
        $this->loads($classes, $subjects);
        $this->rooms($classes);
        $this->existingTeachers();
        $this->teachers($classes, $subjects);
    }

    // ---------------------------------------------------------------- bells

    private function bells(Collection $classes): void
    {
        $this->setup->saveSchedule([
            'name' => 'Main school',
            'days' => [1 => 8, 2 => 8, 3 => 8, 4 => 8, 5 => 8, 6 => 5, 7 => 0],
            'slots' => [
                ['kind' => BellSlot::ASSEMBLY, 'starts_at' => '07:50', 'ends_at' => '08:10'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '08:10', 'ends_at' => '08:50'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '08:50', 'ends_at' => '09:30'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '09:30', 'ends_at' => '10:10'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '10:10', 'ends_at' => '10:50'],
                ['kind' => BellSlot::BREAK, 'label' => 'Lunch', 'starts_at' => '10:50', 'ends_at' => '11:20'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '11:20', 'ends_at' => '12:00'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '12:00', 'ends_at' => '12:40'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '12:40', 'ends_at' => '13:20'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '13:20', 'ends_at' => '14:00'],
            ],
        ]);

        $this->setup->saveSchedule([
            'name' => 'Pre-primary',
            'days' => [1 => 5, 2 => 5, 3 => 5, 4 => 5, 5 => 5, 6 => 4, 7 => 0],
            'slots' => [
                ['kind' => BellSlot::ASSEMBLY, 'label' => 'Circle time', 'starts_at' => '08:30', 'ends_at' => '08:45'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '08:45', 'ends_at' => '09:15'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '09:15', 'ends_at' => '09:45'],
                ['kind' => BellSlot::BREAK, 'label' => 'Snack break', 'starts_at' => '09:45', 'ends_at' => '10:05'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '10:05', 'ends_at' => '10:35'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '10:35', 'ends_at' => '11:05'],
                ['kind' => BellSlot::PERIOD, 'starts_at' => '11:05', 'ends_at' => '11:35'],
            ],
            'classes' => $classes->filter(fn ($c) => self::STAGES[$c->code] === 'pre')->pluck('id')->all(),
        ]);
    }

    // ------------------------------------------------------------- subjects

    /** @return Collection<string, Subject> code => subject */
    private function subjects(): Collection
    {
        $structure = app(AcademicStructureService::class);

        $wanted = [
            'ENG' => ['name' => 'English', 'short_name' => 'Eng', 'type' => 'THEORY'],
            'HIN' => ['name' => 'Hindi', 'short_name' => 'Hin', 'type' => 'THEORY'],
            'MATH' => ['name' => 'Mathematics', 'short_name' => 'Math', 'type' => 'THEORY'],
            'SCI' => ['name' => 'Science', 'short_name' => 'Sci', 'type' => 'BOTH'],
            'SST' => ['name' => 'Social Science', 'short_name' => 'SSt', 'type' => 'THEORY'],
            'EVS' => ['name' => 'Environmental Studies', 'short_name' => 'EVS', 'type' => 'THEORY'],
            'SANS' => ['name' => 'Sanskrit', 'short_name' => 'Sans', 'type' => 'THEORY', 'is_elective' => true],
            'COMP' => ['name' => 'Computer Science', 'short_name' => 'Comp', 'type' => 'BOTH'],
            'PHY' => ['name' => 'Physics', 'short_name' => 'Phy', 'type' => 'BOTH'],
            'CHEM' => ['name' => 'Chemistry', 'short_name' => 'Chem', 'type' => 'BOTH'],
            'BIO' => ['name' => 'Biology', 'short_name' => 'Bio', 'type' => 'BOTH'],
            'PE' => ['name' => 'Physical Education', 'short_name' => 'PE', 'type' => 'PRACTICAL'],
            'ART' => ['name' => 'Art Education', 'short_name' => 'Art', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC'],
            'WORK' => ['name' => 'Work Education', 'short_name' => 'Work', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC'],
            'MORAL' => ['name' => 'Moral Science', 'short_name' => 'Moral', 'type' => 'THEORY', 'source' => 'SCHOOL'],
            'GK' => ['name' => 'General Knowledge', 'short_name' => 'GK', 'type' => 'THEORY', 'source' => 'SCHOOL', 'category' => 'CO_SCHOLASTIC'],
            // A library period: on the timetable and the library, never marked.
            'LIB' => ['name' => 'Library', 'short_name' => 'Lib', 'type' => 'PRACTICAL', 'source' => 'SCHOOL', 'category' => 'CO_SCHOLASTIC',
                'modules' => ['timetable', 'attendance', 'study_material']],
        ];

        $existing = Subject::query()->get()->keyBy('code');

        foreach ($wanted as $code => $row) {
            if (! $existing->has($code)) {
                $existing[$code] = $structure->saveSubject($row + ['code' => $code, 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
            }
        }

        return $existing;
    }

    // ---------------------------------------------------------------- loads

    private function loads(Collection $classes, Collection $subjects): void
    {
        $structure = app(AcademicStructureService::class);

        foreach ($classes as $class) {
            $load = self::LOADS[self::STAGES[$class->code]];
            $days = count($this->setup->scheduleFor($class)?->workingDays() ?? range(1, 6));

            foreach ($load as $code => $periods) {
                $subject = $subjects[$code];
                $structure->assignSubject($class, $subject);

                $this->setup->setLoad($class, $subject, [
                    'periods_per_week' => $periods,
                    // A practical comes as a double from VI up.
                    'double_periods' => in_array($code, ['SCI', 'PHY', 'CHEM', 'BIO', 'COMP'], true) && ! in_array(self::STAGES[$class->code], ['pre', 'lower', 'upper'], true) ? 1 : 0,
                    // More periods than days means two on some days.
                    // A subject needing a period on every working day has no
                    // slack; two a day gives the generator somewhere to put it.
                    'max_per_day' => $periods >= $days ? 2 : 1,
                    'room_kind' => ['COMP' => 'COMPUTER_LAB', 'PE' => 'GROUND', 'LIB' => 'LIBRARY'][$code] ?? null,
                    'prefer' => match ($code) {
                        'MATH', 'PHY', 'CHEM' => 'MORNING',
                        'ART', 'WORK' => 'AFTERNOON',
                        default => 'ANY',
                    },
                ]);
            }

            // On the class (the report card still lists them) but not in its
            // week: the core five went on every class, Nursery included.
            foreach ($class->subjects as $subject) {
                if (! isset($load[$subject->code])) {
                    $this->setup->setLoad($class, $subject, ['periods_per_week' => null]);
                }
            }
        }
    }

    // ---------------------------------------------------------------- rooms

    private function rooms(Collection $classes): void
    {
        $floors = ['pre' => 'G', 'lower' => '1', 'upper' => '1', 'middle' => '2', 'secondary' => '3', 'senior' => '4'];
        $numbers = [];

        foreach ($classes as $class) {
            $floor = $floors[self::STAGES[$class->code]];

            foreach ($class->sections()->wherePivot('is_active', true)->get() as $section) {
                $numbers[$floor] = ($numbers[$floor] ?? 0) + 1;
                $room = $this->setup->saveRoom([
                    'name' => ($floor === 'G' ? 'G-' : 'Room '.$floor).sprintf('%02d', $numbers[$floor]),
                    'kind' => 'CLASSROOM',
                    'capacity' => 40,
                ]);
                $this->setup->setHomeRoom($class, $section, $room);
            }
        }

        foreach ([
            ['Physics lab', 'SCIENCE_LAB', 30], ['Chemistry lab', 'SCIENCE_LAB', 30], ['Biology lab', 'SCIENCE_LAB', 30],
            ['Junior science lab', 'SCIENCE_LAB', 40],
            ['Computer lab 1', 'COMPUTER_LAB', 40], ['Computer lab 2', 'COMPUTER_LAB', 40], ['Computer lab 3', 'COMPUTER_LAB', 40],
            ['Library', 'LIBRARY', 60],
            ['Main ground', 'GROUND', null], ['Basketball court', 'GROUND', null], ['Indoor games room', 'GROUND', 40],
            ['Football field', 'GROUND', null], ['Skating rink', 'GROUND', null],
            ['Art room', 'ACTIVITY', 40], ['Music room', 'ACTIVITY', 40],
            ['Assembly hall', 'HALL', 400],
        ] as [$name, $kind, $capacity]) {
            $this->setup->saveRoom(['name' => $name, 'kind' => $kind, 'capacity' => $capacity]);
        }
    }

    // ------------------------------------------------------------- teachers

    /**
     * The staff the school already has go first, into the pool their
     * department and post fit: nobody hires a new physics teacher while the
     * one on the roll teaches nothing.
     */
    private function existingTeachers(): void
    {
        foreach ($this->setup->teachingStaff() as $person) {
            $designation = $person->designation_code;
            $department = $person->department_code;

            if ($designation === 'PRINCIPAL') {
                $this->setup->setLimits($person, ['max_per_day' => 2, 'max_per_week' => 6, 'max_in_a_row' => 1]);
                $this->pools['ENG|senior'][] = $person;
                $this->given[$person->id] = self::FILL - 6;

                continue;
            }

            if ($designation === 'VICE_PRINCIPAL') {
                // Office for the first two periods, every day.
                $this->setup->setLimits($person, [
                    'max_per_day' => 4, 'max_per_week' => 16, 'max_in_a_row' => 2,
                    'unavailable' => collect(range(1, 6))->flatMap(fn ($d) => ["{$d}-1", "{$d}-2"])->all(),
                ]);
                $this->pools['MATH|middle'][] = $person;
                $this->given[$person->id] = self::FILL - 16;

                continue;
            }

            $subject = array_search($department, self::DEPARTMENTS, true);
            $band = match ($designation) {
                'NTT' => 'pre',
                'PRT' => 'primary',
                'TGT' => 'middle',
                'PGT' => 'senior',
                default => null,
            };

            if ($designation === 'NTT' || $department === 'PRE_PRIMARY') {
                $this->pools['homeroom|pre'][] = $person;
            } elseif ($department === 'PRIMARY' && $designation === 'PRT') {
                $this->pools['homeroom|primary'][] = $person;
            } elseif ($subject !== false && $band !== null) {
                $this->pools[$this->poolKey($subject, in_array($subject, self::SPECIALIST, true) ? 'all' : $band)][] = $person;
            }

            $this->setup->setLimits($person, self::LIMITS);
        }
    }

    private function teachers(Collection $classes, Collection $subjects): void
    {
        foreach ($classes as $class) {
            $stage = self::STAGES[$class->code];

            foreach ($class->sections()->wherePivot('is_active', true)->get() as $section) {
                $homeroom = null;

                // Pre-primary and primary: one teacher takes most of the day.
                if (isset(self::HOMEROOM[$stage])) {
                    $periods = array_sum(array_intersect_key(self::LOADS[$stage], array_flip(self::HOMEROOM[$stage])));
                    $homeroom = $this->take($stage === 'pre' ? 'homeroom|pre' : 'homeroom|primary', $periods, $stage === 'pre' ? 'NTT' : 'PRT', $stage === 'pre' ? 'PRE_PRIMARY' : 'PRIMARY');

                    foreach (self::HOMEROOM[$stage] as $code) {
                        $this->setup->setSubjectTeacher($class, $section, $subjects[$code], $homeroom);
                    }

                    $this->setup->setClassTeacher($class, $section, $homeroom);
                }

                $bySection = [];

                foreach (self::LOADS[$stage] as $code => $periods) {
                    if ($homeroom && in_array($code, self::HOMEROOM[$stage], true)) {
                        continue;
                    }

                    $band = in_array($code, self::SPECIALIST, true) ? 'all' : $this->band($stage);
                    $teacher = $this->take($this->poolKey($code, $band), $periods, $this->designation($code, $band), self::DEPARTMENTS[$code]);
                    $this->setup->setSubjectTeacher($class, $section, $subjects[$code], $teacher);
                    $bySection[$teacher->id] = ($bySection[$teacher->id] ?? 0) + $periods;
                }

                // From VI up: the class teacher is whoever teaches the section
                // most and is not class teacher somewhere already.
                if (! $homeroom) {
                    arsort($bySection);

                    foreach (array_keys($bySection) as $staffId) {
                        try {
                            $this->setup->setClassTeacher($class, $section, Staff::find($staffId));
                            break;
                        } catch (\RuntimeException) {
                            continue;
                        }
                    }
                }
            }
        }
    }

    /**
     * A teacher from the pool with room for $periods more, or a new one. A
     * new teacher joins the pool, so the next section fills them up first.
     */
    private function take(string $pool, int $periods, string $designation, string $department): Staff
    {
        foreach ($this->pools[$pool] ?? [] as $teacher) {
            if (($this->given[$teacher->id] ?? 0) + $periods <= self::FILL) {
                $this->given[$teacher->id] = ($this->given[$teacher->id] ?? 0) + $periods;

                return $teacher;
            }
        }

        $teacher = $this->hire($designation, $department);
        $this->pools[$pool][] = $teacher;
        $this->given[$teacher->id] = $periods;

        return $teacher;
    }

    private function hire(string $designation, string $department): Staff
    {
        [$first, $gender] = self::FIRST_NAMES[$this->made % count(self::FIRST_NAMES)];
        // 5 and 28 share no factor, so every surname comes round in turn.
        $last = self::LAST_NAMES[($this->made * 5 + 3) % count(self::LAST_NAMES)];
        $this->made++;

        $person = $this->staff->appoint([
            'role_id' => Role::query()->where('code', 'teacher')->value('id'),
            'designation_code' => $designation,
            'department_code' => $department,
            'employment_type_code' => 'PERMANENT',
            'joined_on' => sprintf('%d-%02d-01', 2012 + $this->made % 13, 4 + $this->made % 3),
            'first_name' => $first,
            'last_name' => $last,
            'dob' => sprintf('%d-%02d-%02d', 1975 + $this->made % 20, 1 + $this->made % 12, 1 + $this->made % 27),
            'gender' => $gender,
            'nationality' => 'IN',
            'mobile' => sprintf('97%08d', 11000000 + $this->made * 137),
            'email' => strtolower($first.'.'.$last.$this->made).'@school.test',
            'current_city' => 'New Delhi',
            'current_state' => 'Delhi',
            'highest_qualification_code' => $designation === 'PGT' ? 'POST_GRADUATE' : 'GRADUATE',
            'professional_qualification' => 'B.Ed',
            'status' => 'ACTIVE',
            'is_teaching' => true,
            'is_tet_qualified' => $this->made % 3 !== 0,
            'is_cwsn' => false,
        ]);

        $this->setup->setLimits($person, self::LIMITS);

        return $person;
    }

    private function poolKey(string $subject, string $band): string
    {
        return $subject.'|'.$band;
    }

    /** Which teachers a stage shares: VI to X share TGTs, XI-XII PGTs. */
    private function band(string $stage): string
    {
        return match ($stage) {
            'pre' => 'pre',
            'lower', 'upper' => 'primary',
            'middle', 'secondary' => 'middle',
            default => 'senior',
        };
    }

    private function designation(string $subject, string $band): string
    {
        if ($subject === 'PE') {
            return 'SPORTS';
        }

        if ($subject === 'LIB') {
            return 'LIBRARIAN';
        }

        return match ($band) {
            'pre' => 'NTT',
            'primary', 'all' => $subject === 'COMP' ? 'TGT' : 'PRT',
            'middle' => 'TGT',
            default => 'PGT',
        };
    }
}
