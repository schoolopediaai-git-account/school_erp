<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * One of the bot's fixed sentences (App\Services\Chatbot\Phrases) in another
 * language, for this school. Read by Phrases::get() before the English.
 *
 * @property string $phrase_key
 * @property string $language
 * @property string $text
 */
class ChatbotPhraseI18n extends Model
{
    use BelongsToSchool;

    protected $table = 'chatbot_phrases_i18n';

    protected $guarded = ['id'];
}
