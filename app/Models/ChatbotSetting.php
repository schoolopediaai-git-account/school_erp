<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Services\Chatbot\Ai\ClassifierDrivers;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * The school's chatbot settings: whether an AI may classify questions the
 * rule engine could not answer, which provider (a value of the
 * `ai_provider` list - its code), each provider's API key (encrypted at
 * rest, never serialised) and model, and the daily call limit.
 *
 * `api_key` / `model` are Claude's; `openrouter_api_key` /
 * `openrouter_model` are OpenRouter's. Only the super admin changes them
 * (User::isSuperAdmin()). Read by App\Services\Chatbot\AiTrainer, which uses
 * only these keys - never services.anthropic.key.
 *
 * @property bool $ai_enabled
 * @property bool $ai_answers
 * @property ?string $workspace_id
 * @property string $provider
 * @property ?string $api_key
 * @property string $model
 * @property ?string $openrouter_api_key
 * @property ?string $openrouter_model
 * @property int $daily_limit
 * @property bool $answers_with_queries
 * @property ?list<string> $phrasing_languages
 */
class ChatbotSetting extends Model
{
    use BelongsToSchool;

    public const DEFAULT_MODEL = 'claude-opus-5-5';

    public const DEFAULT_PROVIDER = 'claude';

    public const PROVIDER_LIST = 'ai_provider';

    /**
     * The languages that get stored phrasings by default (owner, 2026-11-28):
     * English, Hinglish (Hindi in Roman letters), Hindi.
     */
    public const DEFAULT_PHRASING_LANGUAGES = ['en', 'hi-Latn', 'hi'];

    protected $guarded = ['id', 'school_id'];

    /** The keys never leave the model: not in toArray(), toJson() or a Livewire payload. */
    protected $hidden = ['api_key', 'openrouter_api_key'];

    protected $attributes = [
        'ai_enabled' => false,
        'ai_answers' => false,
        'provider' => self::DEFAULT_PROVIDER,
        'model' => self::DEFAULT_MODEL,
        'daily_limit' => 200,
        'answers_with_queries' => false,
    ];

    protected function casts(): array
    {
        return [
            'ai_enabled' => 'boolean',
            'ai_answers' => 'boolean',
            'api_key' => 'encrypted',
            'openrouter_api_key' => 'encrypted',
            'daily_limit' => 'integer',
            'answers_with_queries' => 'boolean',
            'phrasing_languages' => 'array',
        ];
    }

    /** The current school's row, made with the defaults the first time it is read. */
    public static function current(): self
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        $existing = static::query()->where('school_id', $schoolId)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            $row = new self;
            $row->forceFill(['school_id' => $schoolId])->save();

            return $row->refresh();
        } catch (QueryException) {
            // Two first reads at once: the other one made it.
            return static::query()->where('school_id', $schoolId)->firstOrFail();
        }
    }

    /**
     * The providers to choose from, from the `ai_provider` list - only those
     * whose behaviour this code knows.
     *
     * @return list<array{code: string, label: string}>
     */
    public static function providers(): array
    {
        $lookups = app(LookupCatalogue::class);
        $out = [];

        foreach ($lookups->options(self::PROVIDER_LIST) as $code => $label) {
            if (in_array($lookups->mapsTo(self::PROVIDER_LIST, (string) $code), ClassifierDrivers::behaviours(), true)) {
                $out[] = ['code' => (string) $code, 'label' => (string) $label];
            }
        }

        return $out;
    }

    /** The chosen provider's behaviour code ('claude', 'openrouter'), or null for an unknown value. */
    public function behaviour(?string $provider = null): ?string
    {
        $behaviour = app(LookupCatalogue::class)->mapsTo(self::PROVIDER_LIST, $provider ?? $this->provider);

        return in_array($behaviour, ClassifierDrivers::behaviours(), true) ? $behaviour : null;
    }

    /** The chosen provider's key. */
    public function activeKey(): ?string
    {
        return $this->keyFor($this->provider);
    }

    /** The chosen provider's model. */
    public function activeModel(): ?string
    {
        $model = match ($this->behaviour()) {
            ClassifierDrivers::CLAUDE => $this->model,
            ClassifierDrivers::OPENROUTER => $this->openrouter_model,
            default => null,
        };

        return filled($model) ? trim((string) $model) : null;
    }

    /** Whether the chosen provider has a key. */
    public function hasKey(): bool
    {
        return filled($this->activeKey());
    }

    /** The chosen provider's key, masked. */
    public function maskedKey(): ?string
    {
        return $this->maskedKeyFor($this->provider);
    }

    /** "sk-ant-…a1b2", "sk-or-…a1b2" - enough to recognise a key, never enough to use it. */
    public function maskedKeyFor(string $provider): ?string
    {
        $key = $this->keyFor($provider);

        if (! filled($key)) {
            return null;
        }

        $key = (string) $key;
        $prefix = match (true) {
            str_starts_with($key, 'sk-ant-') => 'sk-ant-',
            str_starts_with($key, 'sk-or-') => 'sk-or-',
            default => '',
        };

        return $prefix.'…'.mb_substr($key, -4);
    }

    /** On, with a known provider, its key and its model: calls may be made. */
    public function isReady(): bool
    {
        return $this->ai_enabled && $this->behaviour() !== null && $this->hasKey() && $this->activeModel() !== null;
    }

    /**
     * Claude answers questions itself, with tools under the asker's role
     * (App\Services\Chatbot\AiAnswerer) - Claude only, and only when ready.
     */
    public function answersWithAi(): bool
    {
        return $this->ai_answers && $this->isReady() && $this->behaviour() === ClassifierDrivers::CLAUDE;
    }

    /**
     * Claude may answer with a safe query over the datasets (query_data), and
     * kept queries answer again without Claude - the switch on Bot training,
     * off by default (chatbot-rag-plan.md §14).
     */
    public function answersWithQueries(): bool
    {
        return (bool) $this->answers_with_queries;
    }

    /**
     * The languages that get stored phrasings, English always first and
     * always there.
     *
     * @return list<string>
     */
    public function phrasingLanguages(): array
    {
        $languages = is_array($this->phrasing_languages) && $this->phrasing_languages !== []
            ? array_values(array_filter(array_map('strval', $this->phrasing_languages), fn (string $l) => $l !== ''))
            : self::DEFAULT_PHRASING_LANGUAGES;

        return array_values(array_unique(['en', ...$languages]));
    }

    /**
     * Saving compares the new value with the stored one, which decrypts the
     * stored key: one that cannot be decrypted is simply "changed".
     */
    public function originalIsEquivalent($key): bool
    {
        try {
            return parent::originalIsEquivalent($key);
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * The provider's key, or null. A key saved under another APP_KEY (a
     * database copied from another site, or a changed .env) cannot be
     * decrypted: it reads as no key, so the screen asks for it again instead
     * of failing ("The MAC is invalid"), and saving a new key replaces it.
     */
    private function keyFor(string $provider): ?string
    {
        try {
            $key = match ($this->behaviour($provider)) {
                ClassifierDrivers::CLAUDE => $this->api_key,
                ClassifierDrivers::OPENROUTER => $this->openrouter_api_key,
                default => null,
            };
        } catch (DecryptException) {
            return null;
        }

        return filled($key) ? (string) $key : null;
    }
}
