<?php

namespace Database\Factories;

use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Student> */
class StudentFactory extends Factory
{
    protected $model = Student::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $gender = fake()->randomElement(['M', 'F']);

        return [
            'admission_no' => fake()->unique()->numerify('2026/####'),
            'admission_date' => fake()->dateTimeBetween('-6 months', 'now'),
            'admission_type' => fake()->randomElement(['NEW', 'NEW', 'TRANSFER']),
            'first_name' => fake()->firstName($gender === 'M' ? 'male' : 'female'),
            'last_name' => fake()->lastName(),
            'dob' => fake()->dateTimeBetween('-16 years', '-4 years'),
            'gender' => $gender,
            'blood_group' => fake()->randomElement(['A+', 'B+', 'O+', 'AB+', 'O-']),
            'nationality' => 'IN',
            'religion_code' => fake()->randomElement(['HIN', 'MUS', 'CHR', 'SIK']),
            'category_code' => fake()->randomElement(['GEN', 'OBC', 'SC', 'ST', 'EWS']),
            'mother_tongue_code' => fake()->randomElement(['HIN', 'ENG', 'BEN', 'TAM']),
            'permanent_address' => fake()->streetAddress(),
            'permanent_city' => fake()->city(),
            'permanent_district' => fake()->city(),
            'permanent_state' => fake()->randomElement(['Delhi', 'Maharashtra', 'Karnataka', 'Uttar Pradesh']),
            'permanent_pin' => fake()->numerify('######'),
            'emergency_name' => fake()->name(),
            'emergency_relationship' => 'FATHER',
            'emergency_mobile' => fake()->numerify('9#########'),
            'status' => 'ACTIVE',
        ];
    }
}
