<?php

namespace Database\Factories;

use App\Models\Role;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Staff> */
class StaffFactory extends Factory
{
    protected $model = Staff::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $gender = fake()->randomElement(['M', 'F']);

        return [
            'employee_code' => 'EMP/2026/'.fake()->unique()->numerify('####'),
            'role_id' => Role::query()->where('code', 'teacher')->value('id'),
            'designation_code' => fake()->randomElement(['PGT', 'TGT', 'PRT']),
            'department_code' => fake()->randomElement(['MATHS', 'SCIENCE', 'ENGLISH', 'HINDI']),
            'employment_type_code' => 'PERMANENT',
            'joined_on' => fake()->dateTimeBetween('-8 years', '-1 month'),
            'status' => 'ACTIVE',
            'is_teaching' => true,
            'first_name' => fake()->firstName($gender === 'M' ? 'male' : 'female'),
            'last_name' => fake()->lastName(),
            'dob' => fake()->dateTimeBetween('-55 years', '-25 years'),
            'gender' => $gender,
            'nationality' => 'IN',
            'mobile' => fake()->numerify('98########'),
            'current_address' => fake()->streetAddress(),
            'current_city' => fake()->city(),
            'current_state' => 'Maharashtra',
            'current_pin' => fake()->numerify('4#####'),
            'emergency_name' => fake()->name(),
            'emergency_relationship' => 'OTHER',
            'emergency_mobile' => fake()->numerify('98########'),
            'highest_qualification_code' => 'POST_GRADUATE',
            'subjects_taught' => 'Mathematics',
            'is_tet_qualified' => false,
            'is_cwsn' => false,
        ];
    }
}
