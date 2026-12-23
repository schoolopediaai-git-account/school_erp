<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Document;
use App\Models\User;
use App\Notifications\ElibraryPdfAdded;
use App\Support\Access\ElibraryScope;
use App\Support\SmartClass\SmartClassAudience;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tells the readers about new E-library PDFs - bell and phone
 * (docs/design/smart-class-elibrary-plan.md 10A).
 *
 * The Manage page calls added() once per upload batch, and when a PDF saved
 * as not active is first switched on. Then:
 *
 *  - a PDF that is not shown to readers (it, its subject, chapter or topic
 *    switched off), removed, or already told about is left out. A PDF left
 *    out for being switched off keeps notified_at empty, so switching it on
 *    later tells people then - once (10A.1). Replacing a file, editing,
 *    re-ordering and removing never call this (Q13);
 *  - each PDF is claimed by setting notified_at only where it is still
 *    empty, so two calls at once never tell anybody twice;
 *  - the PDFs are grouped by place - subject + chapter + topic, or a general
 *    subject - and each place sends ONE notification ("5 new PDFs in ...");
 *  - the people are SmartClassAudience's - everyone the E-library is open
 *    to (ElibraryScope: licence + ability; no class limits since plan 3.3),
 *    class subject or general alike - the uploaders left out, and each is
 *    counted only the PDFs whose "who can read it" tick is theirs - a PDF
 *    kept from parents is not in the parents' count, and no PDF for them
 *    means no notification. So everyone told passes ElibraryScope::canRead
 *    for the PDFs they are told about.
 *
 * Sent straight away - the live server has no queue worker - in chunks, one
 * person at a time, so one failure is reported and the rest are still told.
 * The push goes after the response (Push::queue).
 *
 * A flip book made from a book zip (elibrary-flipbook-plan.md 9) is told the
 * same way, once ElibraryBooks::finish() has made it ready and active, worded
 * "New book in ...".
 */
class ElibraryNotifier
{
    private const CHUNK = 100;

    public function __construct(
        private readonly SmartClassAudience $audience,
        private readonly ElibraryScope $scope,
    ) {}

    /** @param  Collection<int, Document>  $documents */
    public function added(Collection $documents): void
    {
        $ids = $documents->map(fn (Document $d) => (int) $d->id)->unique()->values()->all();

        if ($ids === []) {
            return;
        }

        $fresh = Document::query()
            ->active()
            ->whereKey($ids)
            ->whereNull('sc_documents.notified_at')
            ->with(['subject.elibraryClass', 'chapter', 'topic'])
            ->ordered()
            ->get();

        $claimed = $fresh->filter(fn (Document $d) => Document::query()
            ->whereKey($d->id)
            ->whereNull('notified_at')
            ->toBase()
            ->update(['notified_at' => now()]) === 1);

        $claimed
            // Books and PDFs are worded apart ("New book in ..."), so never share one notification.
            ->groupBy(fn (Document $d) => $d->subject_id.'|'.($d->chapter_id ?? 0).'|'.($d->topic_id ?? 0).'|'.$d->format)
            ->each(fn (Collection $place) => $this->tell($place->values()));
    }

    /** @param  Collection<int, Document>  $documents  PDFs at one place */
    private function tell(Collection $documents): void
    {
        /** @var Document $first */
        $first = $documents->first();
        $classId = $first->classId();

        $uploaders = $documents->pluck('uploaded_by')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        $ids = [
            'subject_id' => (int) $first->subject_id,
            'class_id' => $classId,
            'chapter_id' => $first->chapter_id,
            'topic_id' => $first->topic_id,
        ];
        $place = $this->place($first);

        // Readers by their "who can read it" tick: the same PDFs, so the same words.
        $byTick = $this->audience->readers($uploaders)
            ->groupBy(fn (User $user) => (string) $this->scope->tickColumn($user));

        foreach ($byTick as $tick => $users) {
            $mine = $tick === '' ? collect() : $documents->filter(fn (Document $d) => (bool) $d->getAttribute($tick))->values();

            if ($mine->isEmpty()) {
                continue;
            }

            $notification = new ElibraryPdfAdded($ids, $place, $mine->count(), $mine->count() === 1 ? (string) $mine->first()->title : null, $first->isBook());

            $users->chunk(self::CHUNK)->each(function (Collection $chunk) use ($notification) {
                foreach ($chunk as $user) {
                    try {
                        $user->notify($notification);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
    }

    /**
     * "Mathematics · Class V · Ch 3 Fractions · Adding fractions" - Class V
     * being the E-library class's name - or "Novel", with its chapter and
     * topic when the general PDF sits on one.
     */
    private function place(Document $document): string
    {
        $chapter = $document->chapter;
        $subject = $document->subject;

        return collect([
            $subject?->name,
            $subject?->sc_class_id !== null ? $subject->elibraryClass?->name : null,
            $chapter === null ? null : (filled($chapter->number)
                ? __('Ch :number :name', ['number' => $chapter->number, 'name' => $chapter->name])
                : $chapter->name),
            $document->topic?->name,
        ])->filter(fn ($part) => filled($part))->implode(' · ');
    }
}
