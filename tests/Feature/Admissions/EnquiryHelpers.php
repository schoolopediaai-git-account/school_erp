<?php

/*
| Shared set-up for the admission enquiry tests: the admissions school
| (helpers.php) plus a receptionist and a quick way to write an enquiry.
*/

use App\Models\AdmissionEnquiry;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\EnquiryService;

require_once __DIR__.'/helpers.php';

function enquirySetup(object $test): void
{
    admissionSetup($test);

    $test->receptionist = User::factory()->create(['role_id' => Role::where('code', 'receptionist')->value('id')]);
    $test->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
}

/** @param  array<string, mixed>  $overrides */
function enquiryData(array $overrides = []): array
{
    return array_merge([
        'child_name' => 'Aarav Sharma',
        'guardian_name' => 'Rakesh Sharma',
        'mobile' => '9810012345',
        'email' => 'rakesh@example.com',
        'address' => 'Rajouri Garden',
        'school_class_id' => test()->six->id,
        'children_count' => 1,
        'note' => 'Asked about fees and the bus.',
        'enquired_on' => today()->toDateString(),
        'next_follow_up_on' => null,
        'assigned_staff_id' => null,
        'source_code' => 'NEWSPAPER',
        'reference_code' => null,
        'academic_session_id' => test()->session->id,
    ], $overrides);
}

/** @param  array<string, mixed>  $overrides */
function makeEnquiry(array $overrides = []): AdmissionEnquiry
{
    return app(EnquiryService::class)->save(null, enquiryData($overrides), test()->admin->id);
}

function enquiryStaff(string $firstName, ?User $user = null): Staff
{
    $staff = Staff::factory()->create(['school_id' => test()->school->id, 'first_name' => $firstName, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01']);

    if ($user) {
        $staff->update(['user_id' => $user->id]);
    }

    return $staff;
}
