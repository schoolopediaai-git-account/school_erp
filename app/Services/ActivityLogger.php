<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes the activity log (M01-21). The only door in.
 *
 * Two rules it keeps, and both matter more than they look:
 *
 * **1. Logging never breaks the thing being logged.** Every write is wrapped:
 * if the log table is missing, full, or the row is somehow invalid, the fee is
 * still collected and the failure goes to the application log instead. An audit
 * trail that can take the counter down is worse than no audit trail, because
 * the first outage is the last day anybody leaves it switched on.
 *
 * **2. Secrets never reach it.** Passwords, tokens and remember-me values are
 * stripped from the diff before it is written - a field-level history is
 * exactly where a plaintext secret would sit for years without anybody looking.
 */
class ActivityLogger
{
    /**
     * Fields never written to the log, whatever model they are on.
     *
     * Matched on the column name, so `password`, `password_confirmation` and
     * `api_password` are all caught by one entry.
     */
    private const REDACT = [
        'password', 'remember_token', 'token', 'secret', 'api_key',
        'gateway_password', 'gateway_secret_key', 'signature',
    ];

    /** Columns whose movement is noise, not history. */
    private const IGNORE = ['updated_at', 'created_at', 'deleted_at'];

    public function __construct(
        private readonly ActivityContext $where,
        private readonly SchoolContext $school,
    ) {}

    /**
     * Record something that happened.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    public function log(
        string $action,
        string $summary,
        ?Model $subject = null,
        array $changes = [],
        ?string $subjectLabel = null,
    ): ?ActivityLog {
        try {
            $user = auth()->user();

            return ActivityLog::create([
                'school_id' => $this->school->schoolId(),
                'academic_session_id' => $this->school->sessionId(),
                'user_id' => $user?->getKey(),
                // Copied in: a user can be renamed or removed, and
                // "User #14 changed a fee" is useless at an audit.
                'user_name' => $user?->name,
                'user_role' => $user?->role?->name,
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => $subjectLabel ?? ($subject ? $this->labelFor($subject) : null),
                'page' => $this->where->page(),
                'method' => $this->where->method(),
                'url' => $this->where->url(),
                'summary' => mb_substr($summary, 0, 255),
                'changed_fields' => $changes === [] ? null : $changes,
                'ip' => $this->where->ip(),
                'user_agent' => $this->where->userAgent(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Never let the audit trail take the counter down.
            Log::warning('Activity log write failed', [
                'action' => $action,
                'summary' => $summary,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** A model was created. */
    public function created(Model $subject, ?string $summary = null): ?ActivityLog
    {
        return $this->log(
            ActivityLog::CREATED,
            $summary ?? $this->sentence('Added', $subject),
            $subject,
        );
    }

    /**
     * A model changed.
     *
     * The diff is passed in rather than read here: by the time an `updated`
     * event fires the model is clean again, so whoever captured it did so on
     * `updating` (see RecordsActivity).
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    public function updated(Model $subject, array $changes, ?string $summary = null): ?ActivityLog
    {
        if ($changes === []) {
            return null;
        }

        return $this->log(
            ActivityLog::UPDATED,
            $summary ?? $this->updatedSentence($subject, $changes),
            $subject,
            $changes,
        );
    }

    /**
     * "Changed student "Yashvi Lalwani" - roll no, section id".
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    public function updatedSentence(Model $subject, array $changes): string
    {
        return $this->sentence('Changed', $subject, $this->fieldList($changes));
    }

    /** @param  array<string, array{from: mixed, to: mixed}>  $changes  what the record held, when it says */
    public function deleted(Model $subject, ?string $summary = null, array $changes = []): ?ActivityLog
    {
        return $this->log(
            ActivityLog::DELETED,
            $summary ?? $this->sentence('Removed', $subject),
            $subject,
            array_map(fn (array $move) => ['from' => $this->readable($move['from']), 'to' => null], $changes),
        );
    }

    /** A removed (soft-deleted) record brought back. */
    public function restored(Model $subject, ?string $summary = null): ?ActivityLog
    {
        return $this->log(
            ActivityLog::RESTORED,
            $summary ?? $this->sentence('Brought back', $subject),
            $subject,
        );
    }

    /**
     * What moved on a model that is mid-save, as {field: {from, to}}.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function diff(Model $subject): array
    {
        $changes = [];

        foreach ($subject->getDirty() as $field => $to) {
            if (in_array($field, self::IGNORE, true)) {
                continue;
            }

            $from = $subject->getOriginal($field);

            if ($this->isSecret($field)) {
                // Recorded as having changed, never as what it changed to.
                $changes[$field] = ['from' => '•••', 'to' => '•••'];

                continue;
            }

            if ($from === $to) {
                continue;
            }

            $changes[$field] = [
                'from' => $this->readable($from),
                'to' => $this->readable($to),
            ];
        }

        return $changes;
    }

    // -------------------------------------------------------------- internal

    private function isSecret(string $field): bool
    {
        foreach (self::REDACT as $secret) {
            if (str_contains($field, $secret)) {
                return true;
            }
        }

        return false;
    }

    /** Keep a log row readable: no objects, no essays. */
    private function readable(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }

        if (is_array($value)) {
            return mb_substr(json_encode($value) ?: '', 0, 200);
        }

        return mb_substr((string) $value, 0, 200);
    }

    /**
     * What to call this record in the log.
     *
     * Models say so themselves where they can (`activityLabel()`); the rest
     * fall back to whatever name-shaped column they have.
     */
    private function labelFor(Model $subject): ?string
    {
        if (method_exists($subject, 'activityLabel')) {
            return mb_substr((string) $subject->activityLabel(), 0, 160);
        }

        foreach (['name', 'title', 'code', 'receipt_no', 'admission_no'] as $column) {
            $value = $subject->getAttribute($column);

            if (is_string($value) && $value !== '') {
                return mb_substr($value, 0, 160);
            }
        }

        return null;
    }

    private function sentence(string $verb, Model $subject, ?string $tail = null): string
    {
        $what = $this->humanType($subject);
        $label = $this->labelFor($subject);

        return trim(sprintf(
            '%s %s%s%s',
            $verb,
            $what,
            $label ? " \"{$label}\"" : '',
            $tail ? " — {$tail}" : '',
        ));
    }

    /** "FeeStructureVersion" reads as "fee structure version". */
    private function humanType(Model $subject): string
    {
        return mb_strtolower(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', class_basename($subject)) ?? ''));
    }

    /** @param  array<string, mixed>  $changes */
    private function fieldList(array $changes): string
    {
        $fields = array_map(
            fn (string $field) => str_replace('_', ' ', $field),
            array_keys($changes),
        );

        return count($fields) > 4
            ? implode(', ', array_slice($fields, 0, 4)).' and '.(count($fields) - 4).' more'
            : implode(', ', $fields);
    }
}
