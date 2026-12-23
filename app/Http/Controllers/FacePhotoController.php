<?php

namespace App\Http\Controllers;

use App\Models\StaffFaceScan;
use App\Models\StaffFaceTemplate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The small photos of staff face attendance, from the private disk: a
 * scan's photo for the Face attendance log and a registered face's photo.
 * The
 * routes carry the abilities; the models' school scope keeps another
 * school's photo out of reach.
 */
class FacePhotoController extends Controller
{
    public function scan(int $scan): Response
    {
        $row = StaffFaceScan::query()->findOrFail($scan);

        return $this->photo($row->photo_path);
    }

    public function template(int $template): Response
    {
        $row = StaffFaceTemplate::query()->findOrFail($template);

        return $this->photo($row->photo_path);
    }

    private function photo(?string $path): Response
    {
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
