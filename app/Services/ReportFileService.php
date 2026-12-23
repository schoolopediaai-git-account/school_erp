<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Jobs\BuildReportCards;
use App\Models\ReportFile;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Files built on the `reports` queue (M12-07): asked for here, built by a job,
 * kept on the private disk behind a signed link until they expire.
 *
 * Nothing heavy happens in a web request. A class of report cards is forty
 * pages of PDF, and a school at result time is hundreds - that is a queue's
 * work, and the school watches the row go from *Waiting* to *Ready*.
 */
class ReportFileService
{
    /** The queue heavy, slow work belongs on (PROJECT_PLAN.md 8.4). */
    public const QUEUE = 'reports';

    /** A built file is kept this long; making it again takes seconds. */
    public const KEEP_DAYS = 7;

    /** One school does not queue the same thing over and over. */
    public const MAX_WAITING = 5;

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Ask for a file. The job builds it; this returns the row to watch.
     *
     * @param  array<string, mixed>  $params
     */
    public function request(string $kind, string $label, array $params, User $user): ReportFile
    {
        if (ReportFile::query()->whereIn('status', [ReportFile::QUEUED, ReportFile::RUNNING])->count() >= self::MAX_WAITING) {
            throw new DomainRefusal(__('There are already :n files being built. Wait for those to finish.', ['n' => self::MAX_WAITING]));
        }

        $file = ReportFile::create([
            'academic_session_id' => $this->context->sessionId(),
            'kind' => $kind,
            'label' => Str::limit($label, 160, ''),
            'params' => $params,
            'status' => ReportFile::QUEUED,
            'requested_by' => $user->id,
        ]);

        if ($kind === ReportFile::REPORT_CARDS) {
            BuildReportCards::dispatch($file->id)->onQueue(self::QUEUE)->onConnection(WebQueueRunner::connection());
        }

        return $file;
    }

    /**
     * The school's recent files of a kind, made in one session: the one
     * picked in the top bar unless another is named.
     *
     * @return Collection<int, ReportFile>
     */
    public function recent(string $kind, int $limit = 6, ?int $sessionId = null): Collection
    {
        return ReportFile::query()
            ->where('kind', $kind)
            ->where('academic_session_id', $sessionId ?? $this->context->sessionId())
            ->recent()
            ->limit($limit)
            ->get();
    }

    public function starting(ReportFile $file): void
    {
        $file->update(['status' => ReportFile::RUNNING, 'started_at' => now(), 'error' => null]);
    }

    /** Keep what the job built, and open the link. */
    public function store(ReportFile $file, string $contents, int $pages = 0): ReportFile
    {
        $disk = config('uploads.disk', 'local');
        $path = 'reports/'.$file->kind.'/'.Str::ulid()->toString().'.pdf';

        Storage::disk($disk)->put($path, $contents);

        $file->update([
            'status' => ReportFile::READY,
            'disk' => $disk,
            'path' => $path,
            'bytes' => strlen($contents),
            'pages' => $pages ?: null,
            'finished_at' => now(),
            'expires_at' => now()->addDays(self::KEEP_DAYS),
        ]);

        return $file->fresh();
    }

    /** The job could not finish. The row says so, in words a person can read. */
    public function failed(ReportFile $file, string $message): void
    {
        $file->update([
            'status' => ReportFile::FAILED,
            'error' => Str::limit($message, 300, ''),
            'finished_at' => now(),
        ]);
    }

    public function delete(ReportFile $file): void
    {
        if ($file->path) {
            app(UploadHandler::class)->delete($file->path, $file->disk);
        }

        $file->delete();
    }

    /**
     * Files past their day, with their bytes. Run from the scheduler - a
     * marksheet nobody downloaded is not worth keeping for a year.
     */
    public function prune(): int
    {
        $gone = 0;

        // scope-exempt: the cleanup runs without a school in context.
        foreach (ReportFile::query()->withoutGlobalScopes()->whereNotNull('expires_at')->where('expires_at', '<', now())->get() as $file) {
            $this->delete($file);
            $gone++;
        }

        return $gone;
    }
}
