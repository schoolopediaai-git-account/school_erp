<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\ChatbotSetting;
use App\Models\KbQuestion;
use App\Models\User;
use App\Services\Chatbot\Ai\ClassifierDrivers;
use App\Services\Chatbot\AiTrainer;
use App\Services\Chatbot\KnowledgePack;
use App\Services\Chatbot\Training\SavedQueryAdmin;
use App\Services\Chatbot\TrainingService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings -> Bot training (docs/design/chatbot-no-ai.md, section 5): where
 * the school assistant learns.
 *
 * **Unanswered** - what staff asked and the bot could not answer, grouped so
 * twenty people asking the same thing is one row. Read only: when an AI key
 * is set, the bot asks the AI about these and learns the answer (the admin
 * "Teach" panel was removed on 2026-10-05). **Pending** - questions the
 * bot matched to an answer (from the AI, a knowledge pack or staff picking a
 * "Did you mean"); three different people approve one on their own, an admin
 * here can do it sooner or throw it out. **Synonyms** - a word the bot should
 * read as another ("hajiri" is "attendance"). **AI learning** - super admin
 * only: which AI the bot learns from (Claude, or OpenRouter's free models),
 * that provider's API key and model, the daily limit, and the knowledge pack
 * that copies what one school's bot learned into another school's ERP
 * (its import shows real steps on the busy cover: reading the file, adding
 * the questions, adding the synonyms - ReportsProgress).
 *
 * **Saved queries** and **Languages** (chatbot-rag-plan.md §10) are their own
 * components, mounted on their tab: BotTrainingSavedQueries (the queries
 * Claude wrote that the bot runs again, their phrasings, clashes, "Run as
 * me") and BotTrainingLanguages (which languages keep phrasings, and the
 * bot's fixed phrases per language). The switch that lets Claude answer with
 * a safe query sits on AI learning, beside "Claude answers every question".
 *
 * Thin (ADR-002): every read and write is TrainingService's, AiTrainer's,
 * KnowledgePack's or ChatbotSetting's. Opening the page is chatbot.train;
 * changing what the bot knows is its Edit; the AI learning tab is a super-admin
 * gate inside it, checked again in every one of its methods.
 */
class BotTraining extends Component
{
    use InteractsWithToasts, ReportsProgress, WithFileUploads;

    private const TABS = ['unanswered', 'pending', 'synonyms', 'queries', 'languages', 'ai'];

    /**
     * Where each provider behaviour's key and model live on ChatbotSetting.
     * Keyed by the `ai_provider` list value's maps_to, never by its code - the
     * school's list names the providers. Saving one provider never writes the
     * other's columns, so switching back and forth keeps both keys.
     */
    private const COLUMNS = [
        ClassifierDrivers::CLAUDE => ['key' => 'api_key', 'model' => 'model'],
        ClassifierDrivers::OPENROUTER => ['key' => 'openrouter_api_key', 'model' => 'openrouter_model'],
    ];

    private const PACK_MAX_KB = 5120;

    #[Url(except: 'unanswered')]
    public string $tab = 'unanswered';

    public string $word = '';

    public string $canonical = '';

    public ?int $removingSynonym = null;

    /** The AI the bot learns from: a ChatbotSetting::providers() code. */
    public string $provider = ChatbotSetting::DEFAULT_PROVIDER;

    /**
     * A new key for the chosen provider, as typed. Never filled from the
     * database and cleared on every save and every provider switch, so a key
     * is not sent back to the browser.
     */
    public string $apiKey = '';

    public bool $aiEnabled = false;

    /** Claude answers questions itself, with data under the asker's role (Claude only). */
    public bool $aiAnswers = false;

    /**
     * Claude may answer a data question by writing one safe, read-only query
     * over the datasets the asker may use (chatbot-rag-plan.md §5). Off by
     * default; Claude only, staff only.
     */
    public bool $aiQueries = false;

    /** Claude only: the workspace an Anthropic key that is not scoped to one must name. */
    public string $workspaceId = '';

    /** The model for the chosen provider. */
    public string $model = '';

    public int|string $dailyLimit = 0;

    /** The provider whose key is waiting on the Remove confirmation. */
    public ?string $removingKey = null;

    /** The knowledge pack chosen to import (Livewire temporary upload, private disk). */
    public mixed $packFile = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('chatbot.train'), 403);

        if (! in_array($this->tab, self::TABS, true) || ($this->tab === 'ai' && ! $this->isSuperAdmin())) {
            $this->tab = 'unanswered';
        }

        if ($this->isSuperAdmin()) {
            $this->fillAiSettings();
        }
    }

    public function showTab(string $tab): void
    {
        if (! in_array($tab, self::TABS, true)) {
            return;
        }

        if ($tab === 'ai') {
            $this->requireSuperAdmin();
        }

        $this->tab = $tab;
    }

    #[Can('chatbot.train:edit')]
    public function approve(int $id): void
    {
        try {
            $this->training()->approveQuestion($id, $this->user());
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('Approved. The bot now answers this question directly.'));
    }

    #[Can('chatbot.train:edit')]
    public function reject(int $id): void
    {
        try {
            $this->training()->rejectQuestion($id, $this->user());
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('Rejected. The bot will not learn this match.'));
    }

    #[Can('chatbot.train:edit')]
    public function addSynonym(): void
    {
        $this->word = trim($this->word);
        $this->canonical = trim($this->canonical);

        $this->validate([
            // One word: the engine matches word by word (TrainingService::addSynonym).
            'word' => ['required', 'string', 'max:60', 'regex:/^\S+$/u', 'different:canonical'],
            'canonical' => ['required', 'string', 'max:60'],
        ], [
            'word.regex' => __('One word only - the bot swaps word for word.'),
            'word.different' => __('A word cannot mean itself. Type the word staff use, and the word the bot knows.'),
        ], ['word' => __('word'), 'canonical' => __('means')]);

        try {
            $this->training()->addSynonym($this->word, $this->canonical, $this->user());
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->addError('word', $e->getMessage());

            return;
        }

        $this->toast(__('“:word” now means “:canonical”.', ['word' => $this->word, 'canonical' => $this->canonical]));
        $this->reset('word', 'canonical');
    }

    #[Can('chatbot.train:edit')]
    public function removeSynonym(): void
    {
        if ($this->removingSynonym === null) {
            return;
        }

        try {
            $this->training()->removeSynonym($this->removingSynonym);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->removingSynonym = null;
        $this->toast(__('Synonym removed.'));
    }

    // ---------------------------------------------------------- AI learning

    /** Another provider chosen: its own model shows, and a half-typed key is dropped. */
    public function updatedProvider(): void
    {
        $this->requireSuperAdmin();

        $this->apiKey = '';
        $this->removingKey = null;
        $this->resetValidation();

        $columns = $this->columnsFor($this->provider);

        if ($columns !== null) {
            $this->model = (string) ChatbotSetting::current()->getAttribute($columns['model']);
        }
    }

    /** Save the AI settings. An empty key field keeps the chosen provider's saved key. */
    public function saveAi(): void
    {
        $this->requireSuperAdmin();

        // Taken out of the component first, so neither a refusal below nor
        // the save sends the typed key back to the browser.
        $key = trim($this->apiKey);
        $this->apiKey = '';
        $this->model = trim($this->model);

        $setting = ChatbotSetting::current();
        $codes = array_values(array_filter(
            array_column(ChatbotSetting::providers(), 'code'),
            fn (string $code) => $this->columnsFor($code) !== null,
        ));

        $this->validate([
            'provider' => ['required', 'string', Rule::in($codes)],
            'model' => ['required', 'string', 'max:150', 'regex:/^[A-Za-z0-9._:\/\-]+$/'],
            'dailyLimit' => ['required', 'integer', 'min:0', 'max:100000'],
            'aiEnabled' => ['boolean'],
            'aiAnswers' => ['boolean'],
            'aiQueries' => ['boolean'],
            'workspaceId' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_\-]*$/'],
        ], [
            'provider.in' => __('Choose a provider from the list.'),
            'model.regex' => __('A model name is letters, digits, dots, dashes and slashes, like claude-opus-5-5.'),
        ], ['provider' => __('provider'), 'model' => __('model'), 'dailyLimit' => __('daily limit')]);

        if ($key !== '' && (mb_strlen($key) > 500 || preg_match('/\s/u', $key) === 1)) {
            $this->addError('apiKey', __('That does not look like an API key. Paste the key exactly as the provider shows it, with no spaces.'));

            return;
        }

        $columns = $this->columnsFor($this->provider);

        if ($columns === null) {
            $this->addError('provider', __('Choose a provider from the list.'));

            return;
        }
        $values = [
            'provider' => $this->provider,
            'ai_enabled' => $this->aiEnabled,
            'ai_answers' => $this->aiAnswers,
            'answers_with_queries' => $this->aiQueries,
            'workspace_id' => trim($this->workspaceId) !== '' ? trim($this->workspaceId) : null,
            'daily_limit' => (int) $this->dailyLimit,
            $columns['model'] => $this->model,
        ];

        if ($key !== '') {
            $values[$columns['key']] = $key;
        }

        $setting->update($values);

        $this->fillAiSettings();

        if ($this->aiEnabled && ! $setting->hasKey()) {
            $this->toastInfo(__('Saved. The bot does not ask the AI anything until an API key is set.'));

            return;
        }

        $this->toast($key !== '' ? __('Saved, with the new API key.') : __('Saved.'));
    }

    /** Clears the key of the provider on the confirmation - only that one. */
    public function removeKey(): void
    {
        $this->requireSuperAdmin();

        $provider = $this->removingKey;
        $this->removingKey = null;

        $columns = $provider !== null ? $this->columnsFor($provider) : null;

        if ($columns === null) {
            return;
        }

        ChatbotSetting::current()->update([$columns['key'] => null]);

        $this->apiKey = '';
        $this->toast(__('API key removed. The bot stops asking this AI until a new key is set.'));
    }

    /** Asks the provider that is saved - not one chosen in the form and not saved yet. */
    public function testConnection(): void
    {
        $this->requireSuperAdmin();

        try {
            $result = $this->trainer()->test();
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $message = (string) ($result['message'] ?? '');

        if ((bool) ($result['ok'] ?? false)) {
            $this->toast($message !== '' ? $message : __('The AI answered. The connection works.'));
        } else {
            $this->toastError($message !== '' ? $message : __('The AI did not answer. Check the key and the model name.'));
        }
    }

    public function exportPack(): StreamedResponse
    {
        $this->requireSuperAdmin();

        $json = json_encode($this->pack()->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $date = now()->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('Y-m-d');

        return response()->streamDownload(
            function () use ($json): void {
                echo $json;
            },
            'school-erp-chatbot-pack-'.$date.'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    public function importPack(): void
    {
        $this->requireSuperAdmin();

        $this->validate([
            'packFile' => ['required', 'file', 'max:'.self::PACK_MAX_KB, 'extensions:json'],
        ], [
            'packFile.required' => __('Choose the knowledge pack file first.'),
            'packFile.extensions' => __('A knowledge pack is a .json file, exported from another school’s Bot training screen.'),
        ], ['packFile' => __('knowledge pack')]);

        /** @var TemporaryUploadedFile $file */
        $file = $this->packFile;

        $this->progressSteps([
            __('Reading the file'),
            ['label' => __('Adding the questions'), 'unit' => __('questions'), 'weight' => 4],
            ['label' => __('Adding the synonyms'), 'unit' => __('synonyms'), 'weight' => 2],
        ]);

        try {
            $pack = json_decode((string) file_get_contents($file->getRealPath()), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->discardPack($file);
            $this->toastError(__('That file is not a knowledge pack - it could not be read as JSON.'));

            return;
        }

        if (! is_array($pack)) {
            $this->discardPack($file);
            $this->toastError(__('That file is not a knowledge pack.'));

            return;
        }

        try {
            $result = $this->pack()->import($pack, $this->user(), $this->progressReporter(['questions' => 2, 'synonyms' => 3]));
        } catch (InvalidArgumentException $e) {
            $this->discardPack($file);
            $this->toastError($e->getMessage());

            return;
        }

        $this->progressDone();
        $this->discardPack($file);
        $this->toast(__('Added :added, updated :updated, skipped :skipped (not in this version), :synonyms synonyms.', [
            'added' => (int) ($result['added'] ?? 0),
            'updated' => (int) ($result['updated'] ?? 0),
            'skipped' => (int) ($result['skipped'] ?? 0),
            'synonyms' => (int) ($result['synonyms'] ?? 0),
        ]));
    }

    #[Layout('components.layouts.app')]
    public function render(): View
    {
        $training = $this->training();

        // Counts for every tab's label; only the open tab's rows are drawn.
        $unanswered = $training->unanswered();
        $pending = $training->pendingQuestions();
        $synonyms = $training->synonyms();

        $superAdmin = $this->isSuperAdmin();
        $aiOpen = $superAdmin && $this->tab === 'ai';
        $setting = $aiOpen ? ChatbotSetting::current() : null;

        return view('livewire.settings.bot-training', [
            'unanswered' => $unanswered,
            'pending' => $pending,
            'synonyms' => $synonyms,
            'savedQueries' => app(SavedQueryAdmin::class)->count(),
            'canEdit' => Gate::allows('chatbot.train:edit'),
            'superAdmin' => $superAdmin,
            'removing' => $this->removingSynonym !== null ? $synonyms->firstWhere('id', $this->removingSynonym) : null,
            'providers' => $setting !== null ? collect(ChatbotSetting::providers())->pluck('label', 'code')->all() : [],
            'behaviour' => $setting?->behaviour($this->provider),
            'savedProvider' => $setting?->provider,
            'maskedKey' => $setting?->maskedKeyFor($this->provider),
            'usage' => $aiOpen ? $this->trainer()->usageToday() : null,
            // The provider's own free allowance (OpenRouter) - only on the saved provider.
            'quota' => $aiOpen ? $this->trainer()->providerQuota() : null,
            'packMaxMb' => intdiv(self::PACK_MAX_KB, 1024),
            // What the pack would carry: approved questions, by where they came from.
            'known' => $aiOpen ? KbQuestion::query()->where('status', KbQuestion::APPROVED)->toBase()->selectRaw('source, COUNT(*) as n')->groupBy('source')->pluck('n', 'source')->map(fn ($n) => (int) $n)->all() : [],
        ]);
    }

    private function fillAiSettings(): void
    {
        $setting = ChatbotSetting::current();

        $this->provider = (string) $setting->provider;
        $this->aiEnabled = (bool) $setting->ai_enabled;
        $this->aiAnswers = (bool) $setting->ai_answers;
        $this->aiQueries = (bool) $setting->answers_with_queries;
        $this->workspaceId = (string) $setting->workspace_id;
        $columns = $this->columnsFor($this->provider);
        $this->model = $columns !== null ? (string) $setting->getAttribute($columns['model']) : '';
        $this->dailyLimit = (int) $setting->daily_limit;
    }

    /**
     * The key and model columns for a provider code, through its behaviour.
     *
     * @return array{key: string, model: string}|null
     */
    private function columnsFor(string $provider): ?array
    {
        $behaviour = ChatbotSetting::current()->behaviour($provider);

        return $behaviour !== null ? (self::COLUMNS[$behaviour] ?? null) : null;
    }

    private function discardPack(TemporaryUploadedFile $file): void
    {
        $file->delete();
        $this->reset('packFile');
    }

    private function isSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /** Every AI learning action asks this on the server - hiding the tab is not the guard. */
    private function requireSuperAdmin(): void
    {
        abort_unless($this->isSuperAdmin(), 403);
    }

    /**
     * No native return type on purpose: TrainingService is final, and this
     * screen's tests hand the container a stand-in with the same methods.
     *
     * @return TrainingService
     */
    private function training()
    {
        return app(TrainingService::class);
    }

    /** @return AiTrainer */
    private function trainer()
    {
        return app(AiTrainer::class);
    }

    /** @return KnowledgePack */
    private function pack()
    {
        return app(KnowledgePack::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
