<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Giving what somebody asked the store for, from the app. With no `lines`
 * everything still to give is given as asked; otherwise only the lines
 * named, each `{line_id, qty}` in the item's own unit. The ability is the
 * route's; the rest is StockRequestService::give's.
 */
class InventoryGiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'lines' => ['nullable', 'array', 'min:1', 'max:30'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999', 'decimal:0,3'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.*.line_id.required' => __('Say which line to give.'),
            'lines.*.qty.required' => __('Enter how many.'),
            'lines.*.qty.gt' => __('Enter how many - more than zero.'),
            'lines.*.qty.decimal' => __('Up to 3 digits after the point.'),
        ];
    }

    /** @return list<array{line_id: int, qty: string}>|null */
    public function lines(): ?array
    {
        $lines = $this->validated('lines');

        return is_array($lines) ? array_values(array_map(fn (array $l) => ['line_id' => (int) $l['line_id'], 'qty' => (string) $l['qty']], $lines)) : null;
    }
}
