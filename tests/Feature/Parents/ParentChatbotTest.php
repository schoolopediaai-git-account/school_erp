<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\Guardian;
use App\Models\Notice;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\Chatbot\ParentIntents;
use App\Services\Chatbot\Slots;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\HomeworkService;
use App\Services\NoticeService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| The school assistant for a parent (Chatbot\ParentIntents): attendance, fees,
| homework and notices - only ever their own children's.
|
| The Das family: Riya (VI A) and her brother Arjun (VII A); their father
| signs in. The Sen family: Kabir, who sits beside Riya in VI A; his father
| signs in too. Every answer to the Das father must leave Kabir out, and the
| other way round.
|
| Wednesday 16 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-16 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    foreach ([$this->six, $this->seven] as $class) {
        $class->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $das = Family::create(['school_id' => $this->school->id]);
    $sen = Family::create(['school_id' => $this->school->id]);

    $enrol = function (string $first, string $last, SchoolClass $class, int $roll, int $familyId) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last, 'family_id' => $familyId]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->riya = $enrol('Riya', 'Das', $this->six, 7, $das->id);
    $this->arjun = $enrol('Arjun', 'Das', $this->seven, 3, $das->id);
    $this->kabir = $enrol('Kabir', 'Sen', $this->six, 8, $sen->id);

    $parentRole = Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent']);
    $this->das = User::factory()->create(['role_id' => $parentRole->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $das->id, 'name' => 'Subodh Das', 'user_id' => $this->das->id]);
    $this->sen = User::factory()->create(['role_id' => $parentRole->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $sen->id, 'name' => 'Amit Sen', 'user_id' => $this->sen->id]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->bot = app(ParentIntents::class);
});

function askParent(User $user, string $key, ?Slots $slots = null, string $language = 'en'): ?ChatReply
{
    app(ParentScope::class)->forget();

    return app(ParentIntents::class)->answer($user, $key, $slots ?? new Slots, $language);
}

function markDay(Student $student, SchoolClass $class, string $date, string $status): void
{
    StudentAttendance::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id, 'student_id' => $student->id,
        'school_class_id' => $class->id, 'section_id' => test()->a->id, 'date' => $date, 'status' => $status,
    ]);
}

/** A parent role the school edited on Permissions, with exactly these abilities. */
function configuredParentRole(string $code, array $abilities): Role
{
    $role = Role::create(['code' => $code, 'name' => ucfirst($code), 'scope' => 'parent', 'abilities_configured_at' => now()]);

    foreach ($abilities as $ability) {
        RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
    }

    app(RoleAbilities::class)->forget();

    return $role;
}

/** Nothing in a reply is Devanagari: the assistant speaks English only. */
function hasDevanagari(string $text): bool
{
    return (bool) preg_match('/\p{Devanagari}/u', $text);
}

// ------------------------------------------------------------ who may ask

it('gives the parent role the assistant by default, tickable on Permissions', function () {
    expect(Abilities::defaults('parent'))->toContain('chatbot.use')
        ->and(Abilities::allows($this->das, 'chatbot.use'))->toBeTrue();

    $row = collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', 'chatbot.use');
    expect($row)->not->toBeNull()->and($row['locked'])->toBeFalse();
});

it('answers only its own keys, and only for a parent', function () {
    expect(askParent($this->das, 'intent:absentees_today'))->toBeNull()
        ->and(askParent($this->das, 'help:students#add'))->toBeNull();

    $staff = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $staff->id]);

    foreach (ParentIntents::KEYS as $key) {
        $reply = askParent($staff->fresh(), $key);
        expect($reply->outcome)->toBe(ChatReply::DENIED)
            ->and($reply->text)->toBe('I can answer about your own children only.');
    }

    // A caller still passing the old Hinglish code gets English (owner, 2026-10-22).
    expect(askParent($staff->fresh(), 'intent:parent_fees', null, 'hg')->text)
        ->toBe('I can answer about your own children only.');
});

it('refuses an answer whose page the parent role was not given', function () {
    $role = configuredParentRole('parent_limited', ['students.view', 'chatbot.use']);
    $this->das->update(['role_id' => $role->id]);
    $das = $this->das->fresh();

    expect(askParent($das, 'intent:parent_homework')->outcome)->toBe(ChatReply::DENIED)
        ->and(askParent($das, 'intent:parent_notices')->outcome)->toBe(ChatReply::DENIED)
        ->and(askParent($das, 'intent:parent_attendance')->outcome)->toBe(ChatReply::ANSWERED);
});

it('says so when no child is linked to the login', function () {
    $lonely = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => Family::create(['school_id' => $this->school->id])->id, 'name' => 'Nobody', 'user_id' => $lonely->id]);

    $reply = askParent($lonely, 'intent:parent_attendance');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toBe('No child is linked to your login yet. Please ask the school office.');
});

it('names the ability each intent needs, and an English label for each', function () {
    expect($this->bot->ability('intent:parent_attendance'))->toBe('students.view')
        ->and($this->bot->ability('intent:parent_fees'))->toBe('students.view')
        ->and($this->bot->ability('intent:parent_homework'))->toBe('homework.view')
        ->and($this->bot->ability('intent:parent_notices'))->toBe('notices.view');

    $catalogue = ParentIntents::catalogue();
    expect(array_keys($catalogue))->toBe(ParentIntents::KEYS);

    foreach ($catalogue as $row) {
        expect($row['en'])->not->toBe('')
            ->and($row)->not->toHaveKey('hg')
            ->and($row['words'])->not->toBeEmpty()
            ->and(hasDevanagari($row['en'].implode(' ', $row['words'])))->toBeFalse();
    }

    expect($catalogue['intent:parent_attendance']['words'])->toContain('hajiri', 'haziri', 'upasthiti')
        ->and($catalogue['intent:parent_homework']['words'])->toContain('gruhkarya')
        ->and($catalogue['intent:parent_notices']['words'])->toContain('suchna');

    foreach (ParentIntents::PHRASES as $key => $row) {
        expect(array_keys($row))->toBe(['en'], "{$key} has another language")
            ->and(hasDevanagari($row['en']))->toBeFalse("{$key} has Devanagari");
    }
});

// ------------------------------------------------------------ attendance

it('gives each of the parent’s children’s attendance, and never another family’s', function () {
    // Riya: 1-15 Sep - 3 present, 1 absent; present today.
    foreach (['2026-09-10' => 'P', '2026-09-11' => 'A', '2026-09-14' => 'P', '2026-09-15' => 'LV'] as $day => $status) {
        markDay($this->riya, $this->six, $day, $status);
    }
    markDay($this->riya, $this->six, '2026-09-16', 'P');
    // Kabir, beside her: absent today.
    markDay($this->kabir, $this->six, '2026-09-16', 'A');
    // Arjun's class has not been marked today.

    $reply = askParent($this->das, 'intent:parent_attendance');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:parent_attendance')
        ->and($reply->text)->toContain('Riya Das (VI / A)')
        ->and($reply->text)->toContain('Arjun Das (VII / A)')
        ->and($reply->text)->toContain('September 2026: present 3, absent 1, late 0, leave 1, half day 0')
        ->and($reply->text)->toContain('Today: Present.')
        ->and($reply->text)->toContain('Today: not marked yet.')
        ->and($reply->text)->not->toContain('Kabir')
        ->and($reply->text)->not->toContain('Absent.');

    // A record link for each of their own children, none for Kabir.
    $urls = array_column($reply->links, 'url');
    expect($urls)->toHaveCount(2)
        ->and(implode(' ', $urls))->toContain('student='.$this->riya->id)
        ->and(implode(' ', $urls))->toContain('student='.$this->arjun->id)
        ->and(implode(' ', $urls))->not->toContain('student='.$this->kabir->id.'');

    // The other family: Kabir alone.
    $sen = askParent($this->sen, 'intent:parent_attendance');
    expect($sen->text)->toContain('Kabir Sen (VI / A)')->toContain('Today: Absent.')
        ->and($sen->text)->not->toContain('Riya')->not->toContain('Arjun');
});

it('answers about one child when the question names them - and only their own', function () {
    markDay($this->riya, $this->six, '2026-09-16', 'P');

    $slots = new Slots;
    $slots->nameWords = ['riya'];
    $one = askParent($this->das, 'intent:parent_attendance', $slots);
    expect($one->text)->toContain('Riya')->not->toContain('Arjun');

    // Naming another family's child gives nothing of that child.
    $slots = new Slots;
    $slots->nameWords = ['Kabir'];
    $other = askParent($this->das, 'intent:parent_attendance', $slots);
    expect($other->text)->not->toContain('Kabir')->toContain('Riya')->toContain('Arjun');

    // A chosen id outside the family is ignored the same way.
    $slots = new Slots;
    $slots->studentId = $this->kabir->id;
    expect(askParent($this->das, 'intent:parent_attendance', $slots)->text)->not->toContain('Kabir');
});

it('reads another month when one is asked, without a today line', function () {
    foreach (['2026-08-03' => 'P', '2026-08-04' => 'A'] as $day => $status) {
        markDay($this->riya, $this->six, $day, $status);
    }

    $slots = new Slots;
    $slots->month = [2026, 8];
    $reply = askParent($this->das, 'intent:parent_attendance', $slots);

    expect($reply->text)->toContain('August 2026: present 1, absent 1')
        ->and($reply->text)->toContain('August 2026: no attendance has been marked yet.') // Arjun
        ->and($reply->text)->not->toContain('Today');
});

it('answers in English even for a caller still passing an old Hindi or Hinglish code', function (string $old) {
    markDay($this->riya, $this->six, '2026-09-15', 'LV');

    $reply = askParent($this->das, 'intent:parent_attendance', null, $old);

    expect($reply->language)->toBe('en')
        ->and($reply->text)->toContain('leave 1')
        ->and($reply->text)->toContain('Today: not marked yet.')
        ->and($reply->text)->not->toContain('Kabir')
        ->and(hasDevanagari($reply->text))->toBeFalse()
        ->and(array_column($reply->links, 'label'))->toContain('Open Arjun’s record');
})->with(['hg', 'hi']);

it('says the school is shut on a Sunday', function () {
    $this->travelTo(Carbon::parse('2026-09-20 10:00'));

    expect(askParent($this->das, 'intent:parent_attendance')->text)->toContain('Today the school is closed — ');
});

// ------------------------------------------------------------ fees

it('gives what is due and the next instalment, per child, without posting a fine', function () {
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 45496]]);
    $fees->setScopes($version, [['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    foreach ([$this->riya, $this->kabir] as $child) {
        $ledger->raiseDemands($ledger->assign($child, $version), '2026-04-01');
    }

    // Riya's first quarter is paid; Kabir has paid nothing.
    app(FeeCollectionService::class)->collect($this->riya, 11374, ['on' => '2026-04-20']);

    $reply = askParent($this->das, 'intent:parent_fees');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('Riya Das (VI / A)')
        // Q2 (20 July) is late, with the late fee worked out to today the
        // way the Fees page shows it (11,374 + 1,137); Q3 and Q4 still to come.
        ->and($reply->text)->toContain('Due now: ₹12,511.00, of which ₹12,511.00 is late.')
        ->and($reply->text)->toContain('Total outstanding this session: ₹35,259.00.')
        ->and($reply->text)->toContain('Next: Tuition · Instalment 3, ₹11,374.00, due on 20/10/2026.')
        // Arjun's class has no fee: nothing due.
        ->and($reply->text)->toContain('Arjun Das (VII / A)'."\n".'Nothing is due — every fee of this session is paid.')
        ->and($reply->text)->toContain('fee counter')
        ->and($reply->text)->not->toContain('Kabir')
        ->and($reply->text)->not->toContain('45,496');

    // Kabir's father sees Kabir's whole year, and nothing of Riya's.
    $sen = askParent($this->sen, 'intent:parent_fees');
    expect($sen->text)->toContain('Kabir Sen')->toContain('Due now: ₹25,022.00')
        ->and($sen->text)->not->toContain('Riya');

    // Asking never moves money.
    expect(FeeLedgerEntry::query()->whereIn('student_id', [$this->riya->id, $this->kabir->id])->where('type', FeeLedgerEntry::FINE)->count())->toBe(0);
});

// ------------------------------------------------------------ homework

it('lists this week’s homework of each child’s own section only', function () {
    $set = function (SchoolClass $class, string $title, string $on, ?string $due = null) {
        return app(HomeworkService::class)->save($this->admin, [
            'school_class_id' => $class->id, 'section_id' => $this->a->id, 'title' => $title,
        ])->forceFill(['assigned_on' => $on, 'due_on' => $due])->save();
    };

    $set($this->six, 'Fractions, exercise 2', '2026-09-16', '2026-09-18');
    $set($this->seven, 'Essay on monsoon', '2026-09-14');
    $set($this->six, 'Old map work', '2026-09-01');

    $reply = askParent($this->das, 'intent:parent_homework');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain("Riya Das (VI / A)\n• 16/09/2026 — General: Fractions, exercise 2 (due 18/09/2026)")
        ->and($reply->text)->toContain("Arjun Das (VII / A)\n• 14/09/2026 — General: Essay on monsoon")
        ->and($reply->text)->not->toContain('Old map work')
        ->and($reply->links[0]['url'])->toBe(route('homework.index'));

    // Kabir's father: VI A's homework only, never VII A's.
    $sen = askParent($this->sen, 'intent:parent_homework');
    expect($sen->text)->toContain('Fractions')->not->toContain('Essay')->not->toContain('Riya');

    expect($reply->links[0]['label'])->toBe('Open homework');
});

it('says when no homework was set this week', function () {
    expect(askParent($this->das, 'intent:parent_homework')->text)->toContain('No homework was set in the last 7 days.');
});

// ------------------------------------------------------------ notices

it('lists the notices meant for this family, and not another family’s', function () {
    $service = app(NoticeService::class);
    $publish = fn (string $title, array $recipients) => $service->publish($service->save([
        'title' => $title, 'audience' => Notice::CUSTOM, 'publish_on' => '2026-09-15', 'recipients' => $recipients,
    ], null, $this->admin->id), $this->admin->id);

    $publish('Kabir: bring your lab coat', ['students' => [$this->kabir->id]]);
    $publish('Riya: library book overdue', ['students' => [$this->riya->id]]);
    $publish('PTM on Saturday', ['roles' => [Role::where('code', 'parent')->value('id')]]);
    $service->publish($service->save(['title' => 'Staff meeting', 'audience' => 'TEACHING', 'publish_on' => '2026-09-15'], null, $this->admin->id), $this->admin->id);

    $reply = askParent($this->das, 'intent:parent_notices');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('The latest notices for you:')
        ->and($reply->text)->toContain('15/09/2026 — Riya: library book overdue')
        ->and($reply->text)->toContain('PTM on Saturday')
        ->and($reply->text)->not->toContain('Kabir')
        ->and($reply->text)->not->toContain('Staff meeting')
        ->and($reply->links[0]['url'])->toBe(route('notices.index'));

    $sen = askParent($this->sen, 'intent:parent_notices');
    expect($sen->text)->toContain('The latest notices for you:')->toContain('Kabir: bring your lab coat')->toContain('PTM')
        ->and($sen->text)->not->toContain('Riya');
});

it('says when there is no notice', function () {
    expect(askParent($this->das, 'intent:parent_notices')->text)->toBe('There is no notice for you right now.');
});

// ------------------------------------------------------------ the grant

it('grants the assistant to parent roles the school already edited, once', function () {
    // The parent role, as a school that edited it on Permissions before
    // parents had the assistant.
    $edited = Role::where('code', 'parent')->firstOrFail();
    $edited->forceFill(['abilities_configured_at' => now()])->save();
    RoleAbility::where('role_id', $edited->id)->where('ability', 'chatbot.use')->delete();

    $migration = require database_path('migrations/2026_10_16_200000_grant_chatbot_to_parents.php');
    $migration->up();
    $migration->up();

    expect(RoleAbility::where('role_id', $edited->id)->where('ability', 'chatbot.use')->count())->toBe(1);

    // A staff role is not touched by it.
    $staffRole = Role::create(['code' => 'no_bot_staff', 'name' => 'No bot', 'scope' => 'staff', 'abilities_configured_at' => now()]);
    $migration->up();
    expect(RoleAbility::where('role_id', $staffRole->id)->count())->toBe(0);

    // down() takes it back from the parent role only.
    $teacherRole = Role::where('code', 'teacher')->first();
    DB::table('role_abilities')->insertOrIgnore(['role_id' => $teacherRole->id, 'ability' => 'chatbot.use', 'created_at' => now(), 'updated_at' => now()]);
    $migration->down();
    expect(RoleAbility::where('role_id', $edited->id)->where('ability', 'chatbot.use')->exists())->toBeFalse()
        ->and(RoleAbility::where('role_id', $teacherRole->id)->where('ability', 'chatbot.use')->exists())->toBeTrue();
});
