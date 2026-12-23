<?php

namespace App\Http\Controllers\SmartClass;

use App\Http\Controllers\Controller;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\User;
use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryOpens;
use App\Support\Access\ElibraryScope;
use App\Support\SmartClass\ElibrarySettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * One E-library PDF on the web (docs/design/smart-class-elibrary-plan.md 7,
 * 9.3; E7.5-E7.7):
 *
 *  - show():  the full page viewer (PDF.js) around it;
 *  - file():  the PDF itself, streamed inline - the only way to its bytes;
 *  - cover(): its cover picture.
 *
 * Each asks the same question first: may this person open it - as a reader
 * (ElibraryScope::canRead: the ability with the licence, the "who
 * can read it" tick, everything above it switched on) or as somebody who
 * manages it (canManageDocument, to check what they put up). No to both is
 * 403. A removed PDF is not found - 404 - for everybody.
 *
 * Opening the file is written to the open log (ElibraryOpens, via "web"),
 * once per person per 30 minutes.
 *
 * A flip book made from a book zip has no PDF and is read in the app only
 * (elibrary-flipbook-plan.md 6.2, Q8): its viewer and file are 404 here; its
 * cover still shows.
 */
class ElibraryDocumentController extends Controller
{
    public function __construct(private readonly ElibraryScope $scope) {}

    public function show(Request $request, int $document, ElibrarySettings $settings): View
    {
        $doc = $this->openable($request, $document);
        abort_if($doc->isBook(), 404);
        $subject = $doc->subject()->first();

        return view('smart-class.elibrary-viewer', [
            'document' => $doc,
            'where' => collect([
                // The E-library class (plan 3.3) - none for a general subject.
                $subject?->elibraryClass()->first()?->name,
                $subject?->name,
                $doc->chapter_id !== null ? $doc->chapter()->first()?->label() : null,
                $doc->topic_id !== null ? $doc->topic()->first()?->name : null,
            ])->filter()->implode(' / '),
            'allowDownload' => $settings->allowDownload(),
            'fileUrl' => route('smartclass.elibrary.file', $doc),
            'backUrl' => $this->backUrl($request),
        ]);
    }

    public function file(Request $request, int $document, ElibraryFiles $files, ElibraryOpens $opens): BinaryFileResponse
    {
        $doc = $this->openable($request, $document);
        abort_if($doc->isBook(), 404);
        $path = $files->absolutePath($doc);

        abort_unless(is_file($path), 404);

        // A part of the file asked again (a range read past the start) is
        // the same open; only the first read is written.
        if (! $this->isLaterRange($request)) {
            $opens->record($doc, $this->user($request), DocumentOpen::WEB);
        }

        $name = Str::slug($doc->title) ?: 'document';

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function cover(Request $request, int $document, ElibraryFiles $files): BinaryFileResponse
    {
        $doc = $this->openable($request, $document);
        $path = $files->coverPath($doc);

        abort_if($path === null, 404);

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The PDF, if this person may open it: 404 when removed or never there, 403 when not theirs. */
    private function openable(Request $request, int $id): Document
    {
        $doc = Document::query()->find($id);
        abort_if($doc === null, 404);

        $user = $this->user($request);
        abort_unless($this->scope->canRead($user, $doc) || $this->scope->canManageDocument($user, $doc), 403);

        return $doc;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** A Range header that does not start at the first byte. */
    private function isLaterRange(Request $request): bool
    {
        $range = (string) $request->headers->get('Range', '');

        return $range !== '' && preg_match('/^bytes=0-/', $range) !== 1;
    }

    /**
     * Where Back goes: the E-library page the reader came from, when they
     * came from this site; the E-library home otherwise.
     */
    private function backUrl(Request $request): string
    {
        $home = route('smartclass.elibrary');
        $from = (string) $request->headers->get('referer', '');

        return $from !== '' && str_starts_with($from, $home) ? $from : $home;
    }
}
