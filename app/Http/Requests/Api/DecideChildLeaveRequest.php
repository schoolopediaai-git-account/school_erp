<?php

namespace App\Http\Requests\Api;

use App\Services\ChildLeaveService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Approving or refusing a leave note. Refusing needs a `reason` the parent
 * reads; approving takes an optional `note`. The screen validates with the
 * same rules (DecideChildLeaveRequest::rulesFor).
 */
class DecideChildLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor(str_ends_with($this->path(), '/reject'));
    }

    /** @return array<string, list<string>> */
    public static function rulesFor(bool $refusing, string $prefix = ''): array
    {
        return $refusing
            ? [$prefix.'reason' => ['required', 'string', 'max:'.ChildLeaveService::MAX_DECISION_NOTE]]
            : [$prefix.'note' => ['nullable', 'string', 'max:'.ChildLeaveService::MAX_DECISION_NOTE]];
    }
}
