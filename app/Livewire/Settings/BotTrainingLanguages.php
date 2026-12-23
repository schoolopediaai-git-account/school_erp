<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\User;
use App\Services\Chatbot\Ai\PhraseMaker;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\Training\LanguageAdmin;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;
use Throwable;

/**
 * Settings -> Bot training -> Languages (chatbot-rag-plan.md §8.1, §8.6):
 * which languages the bot keeps phrasings in, and its fixed sentences in
 * each of them, with "Make phrases" to have Claude write a language's set.
 *
 * Mounted by BotTraining's view on that tab. Thin (ADR-002): every read and
 * write is LanguageAdmin's; the Claude call is PhraseMaker's. Opening it is
 * chatbot.train; every change is the page's Edit.
 */
class BotTrainingLanguages extends Component
{
    use InteractsWithToasts;

    /** @var list<string> the chosen language codes, English always among them */
    public array $languages = [];

    /** The language whose bot phrases are listed. */
    #[Url(as: 'lang', except: '')]
    public string $phraseLanguage = '';

    /** The phrase open for editing, and its text as typed. */
    public ?string $editingKey = null;

    public string $editingText = '';

    /** "Make phrases" is waiting on its confirmation. */
    public bool $confirmingMake = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('chatbot.train'), 403);

        $this->languages = $this->admin()->chosen();
        $this->pickPhraseLanguage();
    }

    #[Can('chatbot.train:edit')]
    public function saveLanguages(): void
    {
        $codes = array_values(array_filter(array_map('strval', $this->languages)));

        try {
            $this->languages = $this->admin()->saveLanguages($codes);
        } catch (InvalidArgumentException $e) {
            $this->addError('languages', $e->getMessage());

            return;
        }

        $this->pickPhraseLanguage();
        $this->toast(__('Saved. New saved queries get phrasings in these languages.'));
    }

    public function showPhrases(string $language): void
    {
        if (in_array($language, $this->otherLanguages(), true)) {
            $this->phraseLanguage = $language;
            $this->reset('editingKey', 'editingText', 'confirmingMake');
        }
    }

    #[Can('chatbot.train:edit')]
    public function edit(string $key): void
    {
        $row = collect($this->admin()->phrases($this->phraseLanguage))->firstWhere('key', $key);

        if ($row === null) {
            return;
        }

        $this->editingKey = $key;
        $this->editingText = (string) ($row['text'] ?? '');
        $this->resetValidation();
    }

    public function cancelEdit(): void
    {
        $this->reset('editingKey', 'editingText');
        $this->resetValidation();
    }

    #[Can('chatbot.train:edit')]
    public function savePhrase(): void
    {
        if ($this->editingKey === null) {
            return;
        }

        $this->validate(['editingText' => ['nullable', 'string', 'max:1000']], [], ['editingText' => __('phrase')]);

        try {
            $this->admin()->savePhrase($this->phraseLanguage, $this->editingKey, $this->editingText, $this->user());
        } catch (InvalidArgumentException $e) {
            $this->addError('editingText', $e->getMessage());

            return;
        }

        $empty = trim($this->editingText) === '';
        $this->reset('editingKey', 'editingText');
        $this->toast($empty ? __('Phrase cleared. The bot says this one in English.') : __('Phrase saved.'));
    }

    #[Can('chatbot.train:edit')]
    public function makePhrases(): void
    {
        $this->confirmingMake = false;

        try {
            $kept = $this->admin()->makePhrases($this->phraseLanguage, $this->user(), app(PhraseMaker::class));
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        } catch (Throwable $e) {
            report($e);
            $this->toastError(__('Claude did not answer just now. Check AI learning (key, daily limit) and try again in a minute.'));

            return;
        }

        $kept > 0
            ? $this->toast(__(':count phrases made. Read them and correct any that sound wrong.', ['count' => $kept]))
            : $this->toastError(__('Claude sent back no phrases. Try again in a minute.'));
    }

    public function render(): View
    {
        $admin = $this->admin();
        $others = $this->otherLanguages();

        return view('livewire.settings.bot-training-languages', [
            'choices' => LanguageAdmin::LANGUAGES,
            'others' => $others,
            'counts' => collect($others)->mapWithKeys(fn (string $code) => [$code => $admin->phraseCount($code)])->all(),
            'phrases' => $this->phraseLanguage !== '' ? $admin->phrases($this->phraseLanguage) : [],
            'canEdit' => Gate::allows('chatbot.train:edit'),
            'total' => count(LanguageAdmin::PHRASE_KEYS),
        ]);
    }

    /** @return list<string> the saved languages other than English */
    private function otherLanguages(): array
    {
        return array_values(array_filter($this->admin()->chosen(), fn (string $code) => $code !== Phrases::ENGLISH));
    }

    private function pickPhraseLanguage(): void
    {
        $others = $this->otherLanguages();

        if (! in_array($this->phraseLanguage, $others, true)) {
            $this->phraseLanguage = $others[0] ?? '';
        }
    }

    /** @return LanguageAdmin */
    private function admin()
    {
        return app(LanguageAdmin::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
