<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/** Putting monthly bills back to the quarter: why. The screen uses rulesFor too. */
class FeeSplitUndoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor();
    }

    /** @return array<string, list<string>> */
    public static function rulesFor(string $name = 'reason'): array
    {
        return [$name => ['required', 'string', 'min:3', 'max:200']];
    }
}
