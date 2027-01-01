<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\StaffDocument;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Printing\PrintImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The only way a stored document reaches a browser.
 *
 * Documents live on a private disk, so there is no URL to guess. This route
 * checks the session and the school scope on every request, then streams the
 * bytes. Nothing is ever copied into public/ (8.7).
 */
class DocumentController extends Controller
{
    public function show(Request $request, StudentDocument $document): StreamedResponse
    {
        // The global school scope already filters the binding, so a document
        // from another school resolves to a 404 rather than a leak.
        abort_unless($request->user() !== null, 403);

        // A teacher: only a student in a class they teach.
        app(TeachingScope::class)->authorizeStudent($request->user(), $document->student()->withTrashed()->firstOrFail());

        $disk = Storage::disk($document->disk);

        abort_unless($disk->exists($document->path), 404);

        return $disk->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, no-store'],
        );
    }

    /**
     * A parent's photograph: for anyone who can see the parents or the
     * students they belong to. The school scope on the binding keeps another
     * school's parents a 404.
     */
    public function guardianPhoto(Request $request, Guardian $guardian): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user && ($user->can('parents.view') || $user->can('students.view')), 403);
        abort_unless($guardian->hasPhoto(), 404);

        // A teacher: only the parents of a child in a class they teach.
        $scope = app(TeachingScope::class);
        abort_unless($scope->seesEverything($user) || $scope->onStudents(
            Student::query()->where(fn ($q) => $q->where('family_id', $guardian->family_id)->orWhereKey($guardian->student_id)),
            $user,
        )->exists(), 403);

        $disk = Storage::disk($guardian->photo_disk);

        abort_unless($disk->exists($guardian->photo_path), 404);

        return $disk->response($guardian->photo_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    public function staffDocument(Request $request, StaffDocument $document): StreamedResponse
    {
        abort_unless($request->user() !== null, 403);

        $disk = Storage::disk($document->disk);

        abort_unless($disk->exists($document->path), 404);

        return $disk->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, no-store'],
        );
    }

    /**
     * Anything on the public disk, served without a symlink.
     *
     * `php artisan storage:link` needs a shell this school's hosting does not
     * give, and the subfolder .htaccess denies /storage anyway, so the public
     * disk's URL points here instead (config/filesystems.php). No auth check:
     * a file on the public disk is public by definition - that is the whole
     * difference between it and the private one.
     *
     * Any origin may read it (CORS): the app's web build draws images on a
     * canvas, which needs that header, and nothing here is private anyway.
     */
    public function publicFile(string $path): StreamedResponse|BinaryFileResponse
    {
        // Flysystem normalises the path, but a traversal attempt should be a
        // refusal rather than something we hand to the filesystem and hope.
        abort_if(str_contains($path, '..'), 404);

        $disk = Storage::disk('public');

        abort_unless($disk->exists($path), 404);

        // A video is asked for in parts: an iPhone plays it no other way, and
        // moving forward needs it everywhere.
        if (str_ends_with(strtolower($path), '.mp4')) {
            return response()->file($disk->path($path), [
                'Content-Type' => 'video/mp4',
                'Cache-Control' => 'public, max-age=3600',
                'Access-Control-Allow-Origin' => '*',
            ]);
        }

        return $disk->response($path, basename($path), [
            'Content-Type' => $disk->mimeType($path) ?: 'application/octet-stream',
            'Cache-Control' => 'public, max-age=3600',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /**
     * The school's print header (letterhead image), for pages printed from the
     * browser. Signed-in users only - it is printed on the school's documents.
     * Its blank margin (white, or a PNG's see-through part) is cut off, as on
     * every PDF (PrintImage $trim).
     */
    public function printHeader(Request $request, SchoolContext $context): Response
    {
        abort_unless($request->user() !== null, 403);

        $school = $context->school();

        abort_unless($school?->print_header_path !== null, 404);

        $disk = Storage::disk($school->print_header_disk);

        abort_unless($disk->exists($school->print_header_path), 404);

        $image = PrintImage::pngBytes($school->print_header_disk, $school->print_header_path, 2400, trim: true);

        abort_if($image === null, 404);

        return response($image['png'], 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * The school logo. It lives on the private disk and is streamed by the app
     * like everything else, but it is readable without signing in: it is public
     * branding, and the sign-in screen is a guest page.
     */
    public function logo(SchoolContext $context): StreamedResponse|BinaryFileResponse
    {
        $school = $context->school();

        abort_unless($school?->logo_path !== null, 404);

        $disk = Storage::disk($school->logo_disk);

        // A logo on record whose file is gone (moved server, lost upload):
        // the placeholder, not a broken image under the school's name
        // (owner, 2026-10-15). Not cached, so a fresh upload shows at once.
        if (! $disk->exists($school->logo_path)) {
            return response()->file(public_path('images/placeholder-image.svg'), [
                'Content-Type' => 'image/svg+xml',
                'Cache-Control' => 'no-cache',
            ]);
        }

        return $disk->response($school->logo_path, 'logo', [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
