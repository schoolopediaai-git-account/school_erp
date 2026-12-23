<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * The E-library open log (docs/design/smart-class-elibrary-plan.md 6.2, Q8).
 *
 * One row in sc_document_opens per open, for the E-library report. The same
 * person opening the same PDF again within DocumentOpen::REPEAT_MINUTES is
 * the same reading, so it is not written again - this also keeps a viewer's
 * repeat requests for one file (reloads, PDF.js range reads) to one row.
 *
 * Both surfaces call this: the web file route with via "web", the app's
 * /api/v1/elibrary file endpoint with via "app".
 */
class ElibraryOpens
{
    /**
     * Write that this person opened this PDF, unless they already did within
     * the last REPEAT_MINUTES (on any surface).
     *
     * @param  string  $via  DocumentOpen::WEB or DocumentOpen::APP
     */
    public function record(Document $doc, User $user, string $via): void
    {
        if (! in_array($via, [DocumentOpen::WEB, DocumentOpen::APP], true)) {
            throw new InvalidArgumentException("Unknown E-library open source [{$via}].");
        }

        // Two requests for the same file arrive together (a double tap, the
        // viewer's first range reads): only one of them may write the row.
        $lock = Cache::lock('elibrary-open:'.$doc->id.':'.$user->id, 10);

        try {
            $lock->block(5, fn () => $this->writeUnlessRecent($doc, $user, $via));
        } catch (LockTimeoutException) {
            // The other request holding the lock is writing this very open.
        }
    }

    /** Whether this person opened this PDF within the last REPEAT_MINUTES. */
    public function openedRecently(Document $doc, User $user): bool
    {
        return DocumentOpen::query()
            ->where('user_id', $user->id)
            ->where('document_id', $doc->id)
            ->where('opened_at', '>', now()->subMinutes(DocumentOpen::REPEAT_MINUTES))
            ->exists();
    }

    private function writeUnlessRecent(Document $doc, User $user, string $via): void
    {
        if ($this->openedRecently($doc, $user)) {
            return;
        }

        DocumentOpen::query()->create([
            'document_id' => $doc->id,
            'user_id' => $user->id,
            'opened_at' => now(),
            'via' => $via,
        ]);
    }
}
