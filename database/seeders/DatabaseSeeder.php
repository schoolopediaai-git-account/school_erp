<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            SchoolSeeder::class,
            AcademicStructureSeeder::class,
            StudentSeeder::class,
        ]);

        // The account that set the school up runs it (ADR-004). The roles
        // themselves ship with the migration, not from here.
        User::query()->updateOrCreate(
            ['email' => 'admin@school.test'],
            [
                'name' => 'School Admin',
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
                'role_id' => Role::query()->where('code', 'super_admin')->value('id'),
            ],
        );

        // Subjects need the classes the academic structure seeder made.
        $this->call([SubjectSeeder::class]);

        // Staff last: they report to a principal who has to exist first.
        $this->call([StaffSeeder::class]);
    }
}
