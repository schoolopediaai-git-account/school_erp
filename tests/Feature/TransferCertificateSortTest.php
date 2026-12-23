<?php

use App\Livewire\Students\TransferCertificates;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Transfer certificates: TC no., Student, Class, Status and Issued on sort the
| register. By default drafts first, then the newest number, as always.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $classes = [];
    foreach (['VII' => 70, 'VIII' => 80, 'IX' => 90] as $code => $sequence) {
        $classes[$code] = SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Class '.$code, 'sequence' => $sequence]);
        $classes[$code]->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $n = 0;
    $tc = function (string $first, string $class, string $status, ?int $serial, ?string $issued) use (&$n, $a, $classes) {
        $n++;
        $mobile = '98043490'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        $student = app(StudentService::class)->admit([
            'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
            'school_class_id' => $classes[$class]->id, 'section_id' => $a->id,
            'first_name' => $first, 'last_name' => 'Kumar', 'dob' => '2014-06-11', 'gender' => 'M',
            'category_code' => 'GEN', 'nationality' => 'IN',
            'father_name' => $first.' Father', 'father_mobile' => $mobile,
            'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
            'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
            'emergency_name' => $first.' Father', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => $mobile,
            'status' => 'ACTIVE',
        ], $this->admin->id);

        TransferCertificate::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $classes[$class]->id, 'section_id' => $a->id,
            'format' => 'CBSE', 'status' => $status, 'data' => ['values' => []],
            'serial' => $serial, 'number' => $serial ? str_pad((string) $serial, 4, '0', STR_PAD_LEFT) : null,
            'issue_date' => $issued,
        ]);
    };

    // Made in an order none of the sorts share.
    $tc('Chetan', 'IX', 'ISSUED', 1, '2026-06-10');
    $tc('Arya', 'VIII', 'ISSUED', 2, '2026-05-01');
    $tc('Bina', 'VII', 'DRAFT', null, null);
    $tc('Dev', 'VII', 'CANCELLED', 3, '2026-07-01');
});

it('puts drafts first, then the newest number, by default', function () {
    Livewire::actingAs($this->admin)
        ->test(TransferCertificates::class)
        ->assertSet('sort', 'number')->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Bina Kumar', 'Dev Kumar', 'Arya Kumar', 'Chetan Kumar']);
});

it('turns the direction round on a second click: oldest number first, drafts last', function () {
    Livewire::actingAs($this->admin)
        ->test(TransferCertificates::class)
        ->call('sortOn', 'number')
        ->assertSet('dir', 'asc')
        ->assertSeeInOrder(['Chetan Kumar', 'Arya Kumar', 'Dev Kumar', 'Bina Kumar']);
});

it('sorts by student, by class in class order, and by status', function () {
    Livewire::actingAs($this->admin)
        ->test(TransferCertificates::class)
        ->call('sortOn', 'student')
        ->assertSeeInOrder(['Arya Kumar', 'Bina Kumar', 'Chetan Kumar', 'Dev Kumar'])
        // VII (the draft before the cancelled one), VIII, IX - not A to Z.
        ->call('sortOn', 'class')
        ->assertSeeInOrder(['Bina Kumar', 'Dev Kumar', 'Arya Kumar', 'Chetan Kumar'])
        ->call('sortOn', 'status')
        ->assertSeeInOrder(['Bina Kumar', 'Arya Kumar', 'Chetan Kumar', 'Dev Kumar']);
});

it('sorts by issue date with a draft (no date) last either way', function () {
    Livewire::actingAs($this->admin)
        ->test(TransferCertificates::class)
        ->call('sortOn', 'issued')
        ->assertSeeInOrder(['Arya Kumar', 'Chetan Kumar', 'Dev Kumar', 'Bina Kumar'])
        ->call('sortOn', 'issued')
        ->assertSeeInOrder(['Dev Kumar', 'Chetan Kumar', 'Arya Kumar', 'Bina Kumar']);
});

it('ignores a column it does not sort by', function () {
    Livewire::actingAs($this->admin)
        ->test(TransferCertificates::class)
        ->call('sortOn', 'printed')
        ->assertSet('sort', 'number')
        ->assertSet('dir', 'desc');
});
