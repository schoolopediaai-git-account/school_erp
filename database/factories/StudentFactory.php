<?php

namespace Database\Factories;

use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Student> */
class StudentFactory extends Factory
{
    protected $model = Student::class;

    /** @return array<string, mixed> */
    /** Admitted on this date - a new admission to the session it falls in. */
    public function admittedOn(string $date): static
    {
        return $this->state(['admission_date' => $date]);
    }

    public function definition(): array
    {
        $gender = fake()->randomElement(['M', 'F']);
        // A real district of the state, so the model files it under the
        // built-in list instead of adding a made-up one (SyncsDistrictNames).
        [$state, $district] = fake()->randomElement([['DL', 'West Delhi'], ['MH', 'Pune'], ['KA', 'Bengaluru Urban'], ['UP', 'Lucknow']]);

        return [
            'admission_no' => fake()->unique()->numerify('2026/####'),
            // On the roll for a year or more, which is most of any school:
            // a random date in the last six months made one factory student in
            // three a mid-year admission, and a fee test's bill a lottery.
            // A test about a new admission says so.
            'admission_date' => fake()->dateTimeBetween('-4 years', '-15 months'),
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
            'permanent_district' => $district,
            'permanent_state_code' => $state,
            'permanent_pin' => fake()->numerify('######'),
            'emergency_name' => fake()->name(),
            'emergency_relationship' => 'FATHER',
            'emergency_mobile' => fake()->numerify('9#########'),
            'status' => 'ACTIVE',
        ];
    }
}
