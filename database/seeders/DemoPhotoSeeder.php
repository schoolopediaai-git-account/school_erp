<?php

namespace Database\Seeders;

use App\Models\Staff;
use App\Models\Student;
use App\Services\StaffService;
use App\Services\StudentService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Demo photographs, so identity cards (M14-05) and every other screen that
 * shows a face have one to show on a demonstration database.
 *
 * A plain silhouette on a colour of its own for each person - clearly not a
 * real photograph - stored the way an upload is (StudentService /
 * StaffService::attachDocument). Only for people who have no photo, and only
 * in a local environment: a real school's records are never touched.
 */
class DemoPhotoSeeder extends Seeder
{
    private const COLOURS = ['#c9d6e8', '#e8d9c9', '#d3e6d0', '#e6d0dc', '#dcd6ec', '#f0e3c4', '#cfe3e6'];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('  Demo photos: local only - skipped.');

            return;
        }

        $catalogue = app(LookupCatalogue::class);
        $studentPhoto = $catalogue->firstMappedTo('student_document_type', 'PHOTO');
        $staffPhoto = $catalogue->firstMappedTo('staff_document_type', 'PHOTO');
        $made = ['students' => 0, 'staff' => 0];

        if ($studentPhoto) {
            foreach (Student::query()->whereDoesntHave('photo')->get() as $student) {
                $this->attach(fn (UploadedFile $file) => app(StudentService::class)->attachDocument($student, $studentPhoto, $file), $student->id, $made['students']);
            }
        }

        if ($staffPhoto) {
            foreach (Staff::query()->whereDoesntHave('photo')->get() as $member) {
                $this->attach(fn (UploadedFile $file) => app(StaffService::class)->attachDocument($member, $staffPhoto, $file), $member->id + 1000, $made['staff']);
            }
        }

        $this->command?->info("  Demo photos: {$made['students']} students, {$made['staff']} staff.");
    }

    private function attach(callable $store, int $seed, int &$count): void
    {
        $path = tempnam(sys_get_temp_dir(), 'demo-photo').'.png';

        try {
            file_put_contents($path, $this->silhouette($seed));
            $store(new UploadedFile($path, 'photo.png', 'image/png', null, true));
            $count++;
        } catch (Throwable $e) {
            $this->command?->warn('  Demo photo: '.$e->getMessage());
        } finally {
            @unlink($path);
        }
    }

    /** A passport-shaped silhouette: head and shoulders on a soft colour. */
    private function silhouette(int $seed): string
    {
        $image = app(ImageManager::class)->create(300, 375)->fill(self::COLOURS[$seed % count(self::COLOURS)]);
        $figure = '#8a939c';

        $image->drawEllipse(150, 150, function ($draw) use ($figure) {
            $draw->size(130, 150);
            $draw->background($figure);
        });

        $image->drawEllipse(150, 375, function ($draw) use ($figure) {
            $draw->size(270, 230);
            $draw->background($figure);
        });

        return (string) $image->toPng();
    }
}
