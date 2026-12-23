<?php

use App\Livewire\Settings\BotTraining;
use App\Models\AcademicSession;
use App\Models\ChatbotSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Chatbot\AiTrainer;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\KnowledgePack;
use App\Services\Chatbot\TrainingService;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Fakes\RecordingProgressStream;

/*
| Settings -> Bot training. TrainingService, AiTrainer and KnowledgePack
| are stood in for with plain Mockery doubles bound under their names: these
| say who may open the page and change what the bot knows, that the AI
| learning tab is the super admin's alone - on the server, not only by hiding it - and
| that each button reaches the service with what was chosen.
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->superAdmin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    // The layout's chat drawer asks the engine too; it is not under test here.
    $bot = Mockery::mock();
    $bot->shouldReceive('canUse')->andReturn(false);
    app()->instance(ChatbotService::class, $bot);

    $this->training = Mockery::mock();
    $this->training->shouldReceive('unanswered')->andReturn(collect([
        (object) ['normalized' => 'tc kaise', 'sample' => 'TC kaise banta hai?', 'count' => 14, 'last_asked_at' => '2026-10-03 11:00:00'], // created_at, written on the app's clock (Asia/Kolkata since 2026-11-11)
        (object) ['normalized' => 'rokad', 'sample' => 'aaj ki rokad', 'count' => 2, 'last_asked_at' => now()],
    ]))->byDefault();
    $this->training->shouldReceive('pendingQuestions')->andReturn(collect([
        (object) ['id' => 5, 'text' => 'hajiri kaise lagaye', 'answer_key' => 'attendance-mark', 'answer_label' => 'Marking attendance', 'confirm_count' => 2, 'source' => 'people'],
        (object) ['id' => 6, 'text' => 'tc ki fees', 'answer_key' => 'students-tc', 'answer_label' => 'Transfer certificates', 'confirm_count' => 0, 'source' => 'claude'],
        (object) ['id' => 7, 'text' => 'rokad bahi', 'answer_key' => 'cash-book', 'answer_label' => 'Cash book', 'confirm_count' => 0, 'source' => 'pack'],
    ]))->byDefault();
    $this->training->shouldReceive('synonyms')->andReturn(collect([
        (object) ['id' => 8, 'word' => 'hajiri', 'canonical' => 'attendance', 'language' => 'hi'],
    ]))->byDefault();
    app()->instance(TrainingService::class, $this->training);

    $this->trainer = Mockery::mock();
    $this->trainer->shouldReceive('usageToday')
        ->andReturn(['calls' => 12, 'input_tokens' => 34567, 'output_tokens' => 8901, 'limit' => 200])->byDefault();
    $this->trainer->shouldReceive('providerQuota')->andReturn(null)->byDefault();
    app()->instance(AiTrainer::class, $this->trainer);

    $this->pack = Mockery::mock();
    app()->instance(KnowledgePack::class, $this->pack);
});

it('opens for the admin and turns a teacher away, on the route and the component', function () {
    $this->actingAs($this->admin)->get(route('settings.bot-training'))
        ->assertOk()
        ->assertSee('Bot training')
        ->assertSee('TC kaise banta hai?')
        ->assertSee('03/10/2026 11:00')
        ->assertSee('When an AI key is set, the bot asks the AI about questions like these and learns the answer.')
        ->assertDontSee('@js(', false);

    $this->actingAs($this->teacher)->get(route('settings.bot-training'))->assertForbidden();

    Livewire::actingAs($this->teacher)->test(BotTraining::class)->assertForbidden();
});

it('has no Teach any more - the AI does the teaching', function () {
    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->assertSee('TC kaise banta hai?')
        ->assertSee('14')
        ->assertDontSee('>Teach<', false)
        ->assertDontSee('startTeach', false)
        ->assertDontSee('Teach the bot');

    expect(method_exists(BotTraining::class, 'startTeach'))->toBeFalse()
        ->and(method_exists(BotTraining::class, 'teach'))->toBeFalse()
        ->and(method_exists(BotTraining::class, 'closeTeach'))->toBeFalse()
        ->and(property_exists(BotTraining::class, 'answerKey'))->toBeFalse();
});

it('approves and rejects a learned question, and says where each came from', function () {
    $this->training->shouldReceive('approveQuestion')->once()->withArgs(fn ($id, $user) => $id === 5);
    $this->training->shouldReceive('rejectQuestion')->once()->withArgs(fn ($id, $user) => $id === 5);

    Livewire::actingAs($this->admin)->test(BotTraining::class)
        ->call('showTab', 'pending')
        ->assertSee('hajiri kaise lagaye')
        ->assertSee('Marking attendance')
        ->assertSee('2 people')
        ->assertSeeInOrder(['hajiri kaise lagaye', 'People', 'tc ki fees', 'Claude', 'rokad bahi', 'Pack'])
        ->call('approve', 5)
        ->assertDispatched('toast', variant: 'success')
        ->call('reject', 5);
});

it('adds and removes a synonym', function () {
    $this->training->shouldReceive('addSynonym')->once()
        ->withArgs(fn ($word, $canonical, $user) => $word === 'rokad' && $canonical === 'cash');
    $this->training->shouldReceive('removeSynonym')->once()->with(8);

    Livewire::actingAs($this->admin)->test(BotTraining::class)
        ->call('showTab', 'synonyms')
        ->assertSee('hajiri')
        ->assertSee('Hinglish') // an old 'hi' row reads as Hinglish
        ->set('word', 'cash')
        ->set('canonical', 'cash')
        ->call('addSynonym')
        ->assertHasErrors(['word'])
        ->set('word', 'two words')
        ->call('addSynonym')
        ->assertHasErrors(['word' => 'regex'])
        ->set('word', ' rokad ')
        ->call('addSynonym')
        ->assertHasNoErrors()
        ->assertSet('word', '')
        ->set('removingSynonym', 8)
        ->assertSee('Remove “hajiri”?')
        ->call('removeSynonym')
        ->assertSet('removingSynonym', null);
});

it('lets somebody with the page but not its Edit read, and refuses every change', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['chatbot.train'], true, $this->admin);
    app(RoleAbilities::class)->forget();
    $reader = User::factory()->create(['role_id' => $role->id]);

    $this->training->shouldNotReceive('approveQuestion');
    $this->training->shouldNotReceive('addSynonym');

    Livewire::actingAs($reader)->test(BotTraining::class)
        ->assertSee('TC kaise banta hai?')
        ->call('approve', 5)
        ->assertDispatched('toast', variant: 'error')
        ->set('word', 'a')->set('canonical', 'b')
        ->call('addSynonym');
});

it('shows each tab’s empty state', function () {
    $this->training->shouldReceive('unanswered')->andReturn(collect());
    $this->training->shouldReceive('pendingQuestions')->andReturn(collect());
    $this->training->shouldReceive('synonyms')->andReturn(collect());

    Livewire::actingAs($this->admin)->test(BotTraining::class)
        ->assertSee('Nothing waiting')
        ->call('showTab', 'pending')
        ->assertSee('Nothing to review')
        ->call('showTab', 'synonyms')
        ->assertSee('No synonyms yet')
        ->call('showTab', 'nonsense')
        ->assertSet('tab', 'synonyms');
});

// -------------------------------------------------------------- AI learning

it('shows OpenRouter’s free allowance, and a countdown to the reset once it is used up', function () {
    $this->trainer->shouldReceive('providerQuota')->andReturn(
        ['used' => 12, 'limit' => 50, 'remaining' => 38, 'freeTier' => true, 'reached' => false, 'resetAt' => time() + 3600, 'resetKnown' => false],
        ['used' => 50, 'limit' => 50, 'remaining' => 0, 'freeTier' => true, 'reached' => true, 'resetAt' => time() + 2 * 3600 + 5 * 60, 'resetKnown' => true],
    );

    $component = Livewire::actingAs($this->superAdmin)->test(BotTraining::class)->call('showTab', 'ai')
        ->assertSee('OpenRouter free allowance')
        ->assertSee('12 / 50')
        ->assertSee('38')
        ->assertSee('requests a day, not tokens')
        ->assertDontSee('Daily free limit reached');

    $component->call('showTab', 'ai')
        ->assertSee('50 / 50')
        ->assertSee('Daily free limit reached')
        ->assertSee('Resets in')
        ->assertSee('02:0', false)
        ->assertDontSee('(estimated)');
});

it('shows the AI learning tab to the super admin only', function () {
    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->assertSee('AI learning')
        ->call('showTab', 'ai')
        ->assertSet('tab', 'ai')
        ->assertSet('provider', 'claude')
        ->assertSee('Claude API key')
        ->assertSee('No key set')
        ->assertSee('claude-opus-5-5 is the default.')
        ->assertSee('12 / 200')
        ->assertSee('34,567')
        ->assertSee('8,901')
        ->assertSee('so the AI is not paid twice for the same question');

    Livewire::actingAs($this->admin)->test(BotTraining::class)
        ->assertDontSee('AI learning')
        ->assertDontSee('Claude API key');

    // A bookmarked ?tab=ai falls back for anybody else.
    Livewire::actingAs($this->admin)->withQueryParams(['tab' => 'ai'])->test(BotTraining::class)
        ->assertSet('tab', 'unanswered')
        ->assertDontSee('Claude API key');
});

it('draws the provider select from ChatbotSetting::providers(), and only the chosen provider’s fields', function () {
    $providers = ChatbotSetting::current()->providers();
    expect(array_column($providers, 'code'))->toContain('claude', 'openrouter');

    $component = Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai');

    foreach ($providers as $provider) {
        $component->assertSeeHtml('value="'.e($provider['code']).'"')->assertSee($provider['label']);
    }

    $component->assertSee('Claude API key')
        ->assertDontSee('OpenRouter API key')
        ->set('provider', 'openrouter')
        ->assertSee('OpenRouter API key')
        ->assertSee('Create one at openrouter.ai → Keys.')
        ->assertSee('Free models end in :free')
        ->assertDontSee('Claude API key')
        ->assertDontSee('claude-opus-5-5 is the default.');
});

it('refuses every AI learning action to an admin who is not the super admin', function (string $method, array $args) {
    $this->trainer->shouldNotReceive('test');
    $this->pack->shouldNotReceive('export');
    $this->pack->shouldNotReceive('import');

    Livewire::actingAs($this->admin)->test(BotTraining::class)
        ->set('apiKey', 'sk-ant-sneaky')
        ->set('model', 'claude-opus-5-5')
        ->set('dailyLimit', 5)
        ->set('removingKey', 'claude')
        ->call($method, ...$args)
        ->assertForbidden();

    expect(ChatbotSetting::current()->maskedKeyFor('claude'))->toBeNull();
})->with([
    'open the tab' => ['showTab', ['ai']],
    'save' => ['saveAi', []],
    'remove a key' => ['removeKey', []],
    'test the connection' => ['testConnection', []],
    'export' => ['exportPack', []],
    'import' => ['importPack', []],
]);

it('refuses a provider switch to an admin who is not the super admin', function () {
    Livewire::actingAs($this->admin)->test(BotTraining::class)
        ->set('provider', 'openrouter')
        ->assertForbidden();
});

it('keeps the saved key when the field is left empty, replaces it when filled, and never shows it', function () {
    ChatbotSetting::current()->update(['api_key' => 'sk-ant-api03-ORIGINALSECRET1111']);

    $component = Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        ->assertSee('sk-ant-…1111')
        ->assertDontSee('ORIGINALSECRET')
        ->set('aiEnabled', true)
        ->set('model', 'claude-haiku-4-5')
        ->set('dailyLimit', 50)
        ->call('saveAi')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    $setting = ChatbotSetting::current();
    expect($setting->api_key)->toBe('sk-ant-api03-ORIGINALSECRET1111')
        ->and($setting->provider)->toBe('claude')
        ->and($setting->ai_enabled)->toBeTrue()
        ->and($setting->model)->toBe('claude-haiku-4-5')
        ->and($setting->daily_limit)->toBe(50);

    $component->set('apiKey', 'sk-ant-api03-REPLACEMENTKEY2222')
        ->call('saveAi')
        ->assertHasNoErrors()
        ->assertSet('apiKey', '')
        ->assertSee('sk-ant-…2222')
        ->assertDontSee('REPLACEMENTKEY')
        ->assertDontSee('ORIGINALSECRET');

    expect(ChatbotSetting::current()->api_key)->toBe('sk-ant-api03-REPLACEMENTKEY2222')
        // Not in the snapshot the browser gets back either.
        ->and(json_encode($component->snapshot))->not->toContain('REPLACEMENTKEY');

    // A refused save does not hand the typed key back to the browser.
    $component->set('apiKey', 'sk-ant-api03-THIRDKEY3333')
        ->set('model', 'not a model!')
        ->call('saveAi')
        ->assertHasErrors(['model'])
        ->assertSet('apiKey', '');

    expect(ChatbotSetting::current()->api_key)->toBe('sk-ant-api03-REPLACEMENTKEY2222');
});

it('switches to OpenRouter without touching the Claude key, and back again', function () {
    ChatbotSetting::current()->update(['api_key' => 'sk-ant-api03-CLAUDESECRET1111']);

    $component = Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        // A key half-typed for Claude is dropped when the provider changes.
        ->set('apiKey', 'sk-ant-half-typed')
        ->set('provider', 'openrouter')
        ->assertSet('apiKey', '')
        ->assertSee('No key set')
        // OpenRouter needs its model.
        ->set('model', '')
        ->call('saveAi')
        ->assertHasErrors(['model' => 'required'])
        ->set('model', 'meta-llama/llama-3.3-70b-instruct:free')
        ->set('apiKey', 'sk-or-v1-OPENROUTERSECRET4444')
        ->call('saveAi')
        ->assertHasNoErrors()
        ->assertSet('apiKey', '')
        ->assertDontSee('OPENROUTERSECRET')
        ->assertDontSee('CLAUDESECRET');

    $setting = ChatbotSetting::current();
    expect($setting->provider)->toBe('openrouter')
        ->and($setting->openrouter_api_key)->toBe('sk-or-v1-OPENROUTERSECRET4444')
        ->and($setting->openrouter_model)->toBe('meta-llama/llama-3.3-70b-instruct:free')
        ->and($setting->api_key)->toBe('sk-ant-api03-CLAUDESECRET1111')
        ->and($setting->model)->toBe('claude-opus-5-5')
        ->and(json_encode($component->snapshot))->not->toContain('OPENROUTERSECRET');

    // Back to Claude with an empty key field: both keys stay.
    $component->set('provider', 'claude')
        ->assertSet('model', 'claude-opus-5-5')
        ->assertSee('sk-ant-…1111')
        ->call('saveAi')
        ->assertHasNoErrors();

    $setting = ChatbotSetting::current();
    expect($setting->provider)->toBe('claude')
        ->and($setting->api_key)->toBe('sk-ant-api03-CLAUDESECRET1111')
        ->and($setting->openrouter_api_key)->toBe('sk-or-v1-OPENROUTERSECRET4444')
        ->and($setting->openrouter_model)->toBe('meta-llama/llama-3.3-70b-instruct:free');
});

it('checks the provider, the daily limit and the key before saving', function () {
    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        ->set('dailyLimit', -1)
        ->call('saveAi')
        ->assertHasErrors(['dailyLimit'])
        ->set('dailyLimit', 'many')
        ->call('saveAi')
        ->assertHasErrors(['dailyLimit'])
        ->set('dailyLimit', 10)
        ->set('apiKey', 'sk-ant with spaces')
        ->call('saveAi')
        ->assertHasErrors(['apiKey'])
        ->assertSet('apiKey', '')
        ->set('provider', 'gpt-from-nowhere')
        ->set('model', 'x')
        ->call('saveAi')
        ->assertHasErrors(['provider' => 'in']);

    expect(ChatbotSetting::current()->maskedKeyFor('claude'))->toBeNull()
        ->and(ChatbotSetting::current()->provider)->toBe('claude');
});

it('removes only the chosen provider’s key, behind a confirmation', function () {
    ChatbotSetting::current()->update([
        'provider' => 'openrouter',
        'openrouter_model' => 'meta-llama/llama-3.3-70b-instruct:free',
        'api_key' => 'sk-ant-api03-CLAUDEKEEPS1111',
        'openrouter_api_key' => 'sk-or-v1-TOBEREMOVED9999',
    ]);

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        ->assertSet('provider', 'openrouter')
        ->assertSee('OpenRouter API key')
        ->set('removingKey', 'openrouter')
        ->assertSee('Remove the OpenRouter API key?')
        ->call('removeKey')
        ->assertSet('removingKey', null)
        ->assertDispatched('toast', variant: 'success')
        ->assertSee('No key set');

    $setting = ChatbotSetting::current();
    expect($setting->openrouter_api_key)->toBeNull()
        ->and($setting->api_key)->toBe('sk-ant-api03-CLAUDEKEEPS1111');
});

it('tests the connection through the trainer, either way', function () {
    $this->trainer->shouldReceive('test')->once()->andReturn(['ok' => true, 'message' => 'Claude answered in 0.8 s.']);

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        ->call('testConnection')
        ->assertDispatched('toast', variant: 'success', message: 'Claude answered in 0.8 s.');

    $this->trainer->shouldReceive('test')->once()->andReturn(['ok' => false, 'message' => 'The API key was refused (401).']);

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('testConnection')
        ->assertDispatched('toast', variant: 'error', message: 'The API key was refused (401).');
});

it('says Test connection checks the saved provider while another is chosen and not saved', function () {
    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'ai')
        ->assertDontSee('Test connection checks the saved provider')
        ->set('provider', 'openrouter')
        ->assertSee('Test connection checks the saved provider');
});

it('exports the knowledge pack as a dated JSON file', function () {
    $this->travelTo(now()->setDate(2026, 10, 5)->setTime(6, 0));
    $this->pack->shouldReceive('export')->once()->andReturn(['version' => 1, 'questions' => [['text' => 'हाजिरी कैसे लगाएं']]]);

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('exportPack')
        ->assertFileDownloaded('school-erp-chatbot-pack-2026-10-05.json', json_encode(['version' => 1, 'questions' => [['text' => 'हाजिरी कैसे लगाएं']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json');
});

it('imports a knowledge pack and says what it did', function () {
    $this->pack->shouldReceive('import')->once()
        ->withArgs(fn ($pack, $by) => $pack === ['version' => 1, 'questions' => []] && $by->is($this->superAdmin))
        ->andReturn(['added' => 4, 'updated' => 2, 'skipped' => 1, 'synonyms' => 3]);

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'claude')
        ->call('importPack')
        ->assertHasErrors(['packFile' => 'required'])
        ->set('packFile', UploadedFile::fake()->createWithContent('pack.json', '{"version":1,"questions":[]}'))
        ->call('importPack')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success', message: 'Added 4, updated 2, skipped 1 (not in this version), 3 synonyms.')
        ->assertSet('packFile', null);
});

it('turns away a file that is not a knowledge pack', function () {
    $this->pack->shouldReceive('import')->once()->andThrow(new InvalidArgumentException('This pack is from a newer version of the ERP.'));

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'claude')
        ->set('packFile', UploadedFile::fake()->createWithContent('notes.txt', 'hello'))
        ->call('importPack')
        ->assertHasErrors(['packFile' => 'extensions'])
        ->set('packFile', UploadedFile::fake()->createWithContent('pack.json', '{not json'))
        ->call('importPack')
        ->assertDispatched('toast', variant: 'error', message: 'That file is not a knowledge pack - it could not be read as JSON.')
        ->set('packFile', UploadedFile::fake()->createWithContent('pack.json', '{"version":99}'))
        ->call('importPack')
        ->assertDispatched('toast', variant: 'error', message: 'This pack is from a newer version of the ERP.');
});

it('shows the knowledge pack import step by step, with the counts the service reports', function () {
    $progress = RecordingProgressStream::bind();
    $this->pack->shouldReceive('import')->once()
        ->andReturnUsing(function (array $pack, User $by, ?callable $onProgress = null) {
            expect($onProgress)->not->toBeNull();
            foreach ([0, 1, 2, 3] as $done) {
                $onProgress($done, 3, 'questions');
            }
            foreach ([0, 1, 2] as $done) {
                $onProgress($done, 2, 'synonyms');
            }

            return ['added' => 2, 'updated' => 0, 'skipped' => 1, 'synonyms' => 2];
        });

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'claude')
        ->set('packFile', UploadedFile::fake()->createWithContent('pack.json', '{"version":1,"questions":[]}'))
        ->call('importPack')
        ->assertHasNoErrors();

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Reading the file', 'Adding the questions', 'Adding the synonyms'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and($progress->counts())->toContain('3 of 3 questions', '2 of 2 synonyms')
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100]);
});

it('never says a refused knowledge pack finished', function () {
    $progress = RecordingProgressStream::bind();
    $this->pack->shouldReceive('import')->once()->andThrow(new InvalidArgumentException('This knowledge pack is damaged.'));

    Livewire::actingAs($this->superAdmin)->test(BotTraining::class)
        ->call('showTab', 'claude')
        ->set('packFile', UploadedFile::fake()->createWithContent('pack.json', '{"version":1}'))
        ->call('importPack');

    expect(collect($progress->messages())->where('finished', true))->toBeEmpty();
});
