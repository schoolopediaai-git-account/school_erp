<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A school's own word for a thing the chatbot knows ("rokad" = "cash").
 * Read by App\Services\Chatbot\Normalizer on top of config/chatbot.php.
 * `source` is 'people', 'claude' or 'pack' - the KbQuestion::SOURCE_* values.
 * `language` is the language the word belongs to ('en', 'hi-Latn', 'hi'...);
 * the Normalizer reads every row, since a question is turned into Roman words
 * first whatever its language.
 */
class KbSynonym extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected $attributes = [
        'language' => 'en',
    ];
}
