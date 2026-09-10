<?php

namespace App\Support\Forms;

/**
 * A Livewire form binds to `form.first_name`, so Laravel calls the field
 * "form.first name" and the message reads "The form.first name field is
 * required." - which is what a clerk sees.
 *
 * The FormRequest already names the handful of fields whose label is not the
 * column name. This fills in every other one, so nothing has to be listed twice
 * and no field can be forgotten.
 */
class PrefixedRules
{
    /**
     * @param  array<string, mixed>  $rules  the FormRequest's rules, unprefixed
     * @param  array<string, string>  $explicit  the names it does spell out
     * @return array<string, string>
     */
    public static function attributes(array $rules, array $explicit, string $prefix = 'form.'): array
    {
        $attributes = [];

        foreach (array_keys($rules) as $field) {
            $attributes[$prefix.$field] = $explicit[$field] ?? str_replace('_', ' ', $field);
        }

        return $attributes;
    }

    /**
     * @param  array<string, string>  $messages
     * @return array<string, string>
     */
    public static function messages(array $messages, string $prefix = 'form.'): array
    {
        $prefixed = [];

        foreach ($messages as $key => $message) {
            $prefixed[$prefix.$key] = $message;
        }

        return $prefixed;
    }
}
