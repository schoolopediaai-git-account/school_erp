<?php

namespace App\Http\Requests;

use App\Services\FeeCounterConcessionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A concession given at the counter (Collect fees -> Concession): one from
 * the school's list, or one typed on the spot. The Collect fees screen
 * validates with the same rules (rulesFor), under its own property names, so
 * an API endpoint added later reads the same rules.
 */
class FeeCounterConcessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('fees.concession') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->has('concession_id') ? self::listRules() : self::typedRules();
    }

    /**
     * From the school's list: which concession, and an optional note.
     *
     * @param  array{concession?: string, note?: string}  $names
     * @return array<string, list<mixed>>
     */
    public static function listRules(array $names = []): array
    {
        return [
            ($names['concession'] ?? 'concession_id') => ['required', 'integer', 'min:1'],
            ($names['note'] ?? 'note') => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * Typed on the spot: rupees or a percentage, how much, on what, and why.
     *
     * @param  array{kind?: string, value?: string, scope?: string, head?: string, reason?: string}  $names
     * @return array<string, list<mixed>>
     */
    public static function typedRules(array $names = [], ?string $kind = null): array
    {
        return [
            ($names['kind'] ?? 'kind') => ['required', Rule::in([FeeCounterConcessionService::AMOUNT, FeeCounterConcessionService::PERCENT])],
            ($names['value'] ?? 'value') => ['required', 'numeric', 'gt:0', ...($kind === FeeCounterConcessionService::PERCENT ? ['max:100'] : ['max:9999999'])],
            ($names['scope'] ?? 'scope') => ['required', Rule::in(['all', 'ticked'])],
            ($names['head'] ?? 'head_id') => ['nullable', 'integer'],
            ($names['reason'] ?? 'reason') => ['required', 'string', 'min:3', 'max:200'],
        ];
    }
}
