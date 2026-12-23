<?php

use App\Models\ChatbotAiAnswer;
use App\Models\ChatbotPhraseI18n;
use App\Models\ChatbotQueryPhrasing;
use App\Models\ChatbotSavedQuery;
use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Services\Chatbot\AiAnswerer;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Normalizer;
use App\Services\Chatbot\Phrases;
use App\Services\Chatbot\QuestionShape;
use App\Services\Chatbot\Saved\Pattern;
use App\Services\Chatbot\Saved\PhraseCopies;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Services\Chatbot\SmallTalk;
use App\Services\Chatbot\StudentFinder;
use App\Support\Chatbot\ChatReply;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__.'/saved-query-fixture.php';

/*
| Many languages (chatbot-rag-plan.md §8, owner 2026-11-28): with Claude a
| question may be in any language; stored phrasings in English, Hinglish
| (hi-Latn) and Hindi (hi), a question matched only against its own
| language's; the rule engine stays English only, and with Claude off a
| question in another language is asked again in English.
*/

beforeEach(function () {
    savedQuerySchool($this);
});

it('tells the language of a question', function (string $text, string $code) {
    expect(Normalizer::language($text))->toBe($code);
})->with([
    'English' => ['who is absent today', 'en'],
    'English, a name like a Hindi word' => ['phone of Abhi', 'en'],
    'Hinglish' => ['aaj kaun absent hai', 'hi-Latn'],
    'Hindi' => ['आज कौन अनुपस्थित है?', 'hi'],
    'Hindi with Roman letters' => ['कक्षा 6 A में आज कौन absent है', 'hi'],
    'Marathi reads as Hindi' => ['आज कोण गैरहजर आहे', 'hi'],
    'Bengali' => ['আজ কে অনুপস্থিত', 'bn'],
    'Tamil' => ['இன்று யார் வரவில்லை', 'ta'],
    'Urdu' => ['آج کون غیر حاضر ہے', 'ur'],
    'other script' => ['今日は誰が休みですか', 'other'],
]);

it('reads Devanagari digits, Hindi month names, कक्षा and सेक्शन as slots', function () {
    $pattern = app(Pattern::class);

    $read = $pattern->question('कक्षा ६ सेक्शन बी की अगस्त की हाजिरी');
    expect($read['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->b->id, 'month' => 'last_month'])
        ->and($read['pattern'])->toBe('{class} {section} {month} attendance');

    expect($pattern->question('कक्षा 6 ए में कल कौन अनुपस्थित था')['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => 'yesterday'])
        ->and($pattern->question('कक्षा ७ में परसों कौन अनुपस्थित था')['slots'])->toBe(['class_id' => $this->seven->id, 'date' => '2026-09-07'])
        ->and($pattern->question('६ ए की १२/०८/२०२६ की हाजिरी')['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => '2026-08-12'])
        ->and($pattern->question('इस महीने कक्षा 6 की हाजिरी')['slots'])->toBe(['class_id' => $this->six->id, 'month' => 'this_month'])
        ->and($pattern->question('class 6 mein kitni ladkiyan hain')['slots'])->toBe(['class_id' => $this->six->id, 'gender' => 'F'])
        ->and($pattern->question('कक्षा 6 में कितनी लड़कियाँ हैं')['slots'])->toBe(['class_id' => $this->six->id, 'gender' => 'F'])
        ->and($pattern->question('6 A parson kaun absent tha')['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->a->id, 'date' => '2026-09-07']);
});

it('finds the Roman-letter student a Devanagari name means', function () {
    [, $slots] = app(QuestionShape::class)->read('रोहन की हाजिरी');
    $found = app(StudentFinder::class)->find($this->admin, $slots->nameWords);

    expect($slots->nameWords)->toBe(['rohan'])
        ->and($found['students']->pluck('id')->all())->toBe([$this->rohan->id]);
});

it('keeps the Hindi, Hinglish and English forms of one question as one saved query', function () {
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    keepQuery($this->admin, '6 B mein aaj kaun absent tha', absentQuery($this, [
        'language' => 'hi-Latn', 'english' => 'who was absent in 6 B today',
        'slots' => ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today'],
    ]));
    keepQuery($this->admin, 'कक्षा 6 ए में आज कौन अनुपस्थित था', absentQuery($this, [
        'language' => 'hi', 'english' => 'who was absent in class 6 A today',
    ]));

    $row = ChatbotSavedQuery::query()->sole();

    // The Hinglish and Hindi questions read the same as phrasings Claude
    // already wrote: no second copy, but each asker's 👍 approves the row.
    $asked = ChatbotQueryPhrasing::query()->whereNotNull('chat_log_id')->orderBy('id')->get();

    expect($row->pattern)->toBe('who absent {class} {section} {date}')
        ->and($asked->pluck('language')->all())->toBe(['en', 'hi-Latn', 'hi'])
        ->and($asked->pluck('normalized')->unique()->all())->toBe(['who absent {class} {section} {date}', '{class} {section} {date} who absent']);

    app(SavedQueries::class)->vote((int) $asked[2]->chat_log_id, true);
    expect($row->fresh()->status)->toBe(ChatbotSavedQuery::APPROVED);
});

it('matches a Hindi question only against Hindi phrasings', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this, ['phrasings' => [
        ['language' => 'en', 'text' => 'who was absent in {class} {section} {date}'],
        ['language' => 'hi-Latn', 'text' => '{class} {section} mein {date} kaun absent tha'],
    ]]));
    $saved = app(SavedQueries::class);

    // Same words, but no Hindi phrasing yet: not matched.
    expect($saved->match($this->admin, 'कक्षा 6 बी में आज कौन अनुपस्थित था', 'hi'))->toBeNull()
        ->and($saved->match($this->admin, '6 B mein aaj kaun absent tha', 'hi-Latn'))->not->toBeNull()
        ->and($saved->match($this->admin, '6 B mein aaj kaun absent tha', 'hi'))->toBeNull();

    ChatbotQueryPhrasing::create([
        'saved_query_id' => ChatbotSavedQuery::query()->value('id'), 'phrasing' => '{class} {section} में {date} कौन अनुपस्थित था',
        'normalized' => app(Pattern::class)->phrasing('{class} {section} में {date} कौन अनुपस्थित था')['normalized'],
        'language' => 'hi', 'source' => ChatbotQueryPhrasing::SOURCE_ADMIN,
    ]);

    $match = $saved->match($this->admin, 'कक्षा 6 बी में आज कौन अनुपस्थित था', 'hi');
    expect($match)->not->toBeNull()
        ->and($match->slots)->toBe(['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today']);
});

it('answers a Hindi question from its saved query, the summary in Hindi and the headers in English', function () {
    approvedQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));

    $reply = savedAsk($this->admin, 'कक्षा 6 बी में आज कौन अनुपस्थित था');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toStartWith('sq:')
        ->and($reply->language)->toBe('hi')
        ->and($reply->text)->toContain('अनुपस्थित थे')
        ->and($reply->table['columns'])->toContain('name')
        ->and(collect($reply->table['rows'])->flatten()->all())->toContain('Bela Singh');

    expect(ChatLog::query()->find($reply->logId)->language)->toBe('hi');

    $hinglish = savedAsk($this->admin, '6 A mein aaj kaun absent tha');
    expect($hinglish->language)->toBe('hi-Latn')
        ->and($hinglish->text)->toContain('bachche absent the');
});

it('asks a question in another language again in English when Claude is off, with the school’s own copy under it', function () {
    $reply = savedAsk($this->admin, 'आज कौन अनुपस्थित है?');

    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and($reply->matchedKey)->toBe('english_only')
        ->and($reply->text)->toBe(Phrases::get('english_only'))
        ->and(ChatLog::query()->find($reply->logId)->language)->toBe('hi');

    ChatbotPhraseI18n::create(['phrase_key' => 'english_only', 'language' => 'hi', 'text' => 'कृपया अपना प्रश्न अंग्रेज़ी में पूछें।']);
    app(PhraseCopies::class)->forget();

    $again = savedAsk($this->admin, 'आज कौन अनुपस्थित है?');

    expect($again->text)->toBe(Phrases::get('english_only')."\n\nकृपया अपना प्रश्न अंग्रेज़ी में पूछें।")
        ->and(Phrases::get('english_only', 'hi'))->toBe('कृपया अपना प्रश्न अंग्रेज़ी में पूछें।')
        ->and(Phrases::get('denied', 'hi'))->toBe(Phrases::get('denied'))
        ->and(Phrases::get('english_only', 'hi-Latn'))->toBe(Phrases::get('english_only'));

    // Hinglish with no copy: the English alone.
    expect(savedAsk($this->admin, 'aaj kaun absent hai')->text)->toBe(Phrases::get('english_only'));
});

it('keeps the phrasing languages the school chose, English always first', function () {
    $settings = ChatbotSetting::current();

    expect($settings->answers_with_queries)->toBeTrue()
        ->and($settings->phrasingLanguages())->toBe(['en', 'hi-Latn', 'hi']);

    $settings->forceFill(['phrasing_languages' => ['hi']])->save();
    expect($settings->fresh()->phrasingLanguages())->toBe(['en', 'hi']);

    // Hinglish phrasings Claude wrote are not kept for a school without it.
    keepQuery($this->admin, 'who was absent in 6 A today', absentQuery($this));
    expect(ChatbotQueryPhrasing::query()->where('language', 'hi-Latn')->count())->toBe(0)
        ->and(ChatbotQueryPhrasing::query()->where('language', 'hi')->count())->toBeGreaterThan(0);
});

// ------------------------------------------------------------ plan §17.2: Hindi section letters

it('reads अ/ब/स/द as sections A/B/C/D only right after a class', function () {
    $pattern = app(Pattern::class);
    $normalizer = app(Normalizer::class);

    expect($pattern->question('कक्षा 6 ब में आज कौन अनुपस्थित था')['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today'])
        ->and($pattern->question('6 ब की हाजिरी')['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->b->id])
        ->and($pattern->question('६ ब में कितने बच्चे हैं')['slots'])->toBe(['class_id' => $this->six->id, 'section_id' => $this->b->id])
        ->and($pattern->question('कक्षा 7 अ की हाजिरी')['slots'])->toBe(['class_id' => $this->seven->id, 'section_id' => $this->a->id])
        ->and($normalizer->roman('कक्षा 6 स'))->toBe('kaksha 6 c')
        ->and($normalizer->roman('कक्षा 6 द'))->toBe('kaksha 6 d')
        ->and($normalizer->roman('6ब'))->toBe('6b')
        ->and($normalizer->roman('VI ब'))->toBe('vi b');

    // A lone स (or one not after a class) is a word, not section C.
    expect($normalizer->roman('स'))->toBe('s')
        ->and($normalizer->roman('राम स आया'))->toBe('ram s aaya')
        ->and($normalizer->roman('कक्षा 6 सेक्शन बी'))->toBe('kaksha 6 section b')
        ->and($normalizer->roman('6 से'))->toBe('6 se');
});

// ------------------------------------------------------------ plan §17.4: small talk

/** Claude switched on, with a transporter that counts every call. */
function smallTalkClaude(): object
{
    $claude = new class implements ClientInterface
    {
        public int $calls = 0;

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->calls++;

            throw new RuntimeException('Claude must not be asked for small talk.');
        }
    };

    app()->instance(AiAnswerer::class, app()->make(AiAnswerer::class, ['transporter' => $claude]));
    app()->forgetInstance(ChatbotService::class);
    ChatbotSetting::current()->update([
        'ai_enabled' => true, 'ai_answers' => true, 'provider' => 'claude',
        'api_key' => 'sk-ant-api03-secret-a1b2', 'model' => 'claude-sonnet-5-5', 'daily_limit' => 200,
    ]);

    return $claude;
}

it('answers small talk in the language it was said in, without Claude', function (string $text, string $kind, string $language) {
    $claude = smallTalkClaude();
    $reply = savedAsk($this->admin, $text);

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('smalltalk')
        ->and($reply->language)->toBe($language)
        ->and($reply->text)->toBe(Phrases::get('smalltalk_'.$kind, $language)."\n".Phrases::get('smalltalk_help', $language))
        ->and($claude->calls)->toBe(0);

    $log = ChatLog::query()->find($reply->logId);
    expect($log->outcome)->toBe(ChatReply::ANSWERED)
        ->and($log->language)->toBe($language)
        ->and(ChatbotSavedQuery::query()->count())->toBe(0)
        ->and(ChatbotAiAnswer::query()->count())->toBe(0);
})->with([
    'hello' => ['hello', 'greeting', 'en'],
    'hi' => ['Hi!', 'greeting', 'en'],
    'good morning' => ['Good morning sir', 'greeting', 'en'],
    'how are you' => ['how are you?', 'how_are_you', 'en'],
    'thank you' => ['Thank you so much', 'thanks', 'en'],
    'thanks' => ['thanks', 'thanks', 'en'],
    'kaise ho' => ['kaise ho', 'how_are_you', 'hi-Latn'],
    'keyse ho' => ['keyse ho', 'how_are_you', 'hi-Latn'],
    'kya haal hai' => ['kya haal hai ji', 'how_are_you', 'hi-Latn'],
    'namaste' => ['namaste', 'greeting', 'hi-Latn'],
    'dhanyavad' => ['dhanyavad', 'thanks', 'hi-Latn'],
    'कैसे हो' => ['कैसे हो?', 'how_are_you', 'hi'],
    'नमस्ते' => ['नमस्ते', 'greeting', 'hi'],
    'धन्यवाद' => ['धन्यवाद', 'thanks', 'hi'],
]);

it('says small talk in the three languages, the school’s own copy first', function () {
    expect(Phrases::get('smalltalk_thanks'))->toBe('You are welcome!')
        ->and(Phrases::get('smalltalk_thanks', 'hi-Latn'))->toBe('Aapka swagat hai!')
        ->and(Phrases::get('smalltalk_thanks', 'hi'))->toBe('आपका स्वागत है!');

    ChatbotPhraseI18n::create(['phrase_key' => 'smalltalk_thanks', 'language' => 'hi', 'text' => 'कोई बात नहीं!']);
    app(PhraseCopies::class)->forget();

    expect(savedAsk($this->admin, 'धन्यवाद')->text)->toStartWith('कोई बात नहीं!');
});

it('answers the question when small talk comes with one', function () {
    $reply = savedAsk($this->admin, 'hello, how many students?');

    expect($reply->matchedKey)->not->toBe('smalltalk')
        ->and($reply->text)->toContain('on the roll');

    // A how-to in Hinglish, or a greeting before a question, is not small talk.
    $smallTalk = app(SmallTalk::class);
    expect($smallTalk->read('attendance kaise lagayein'))->toBeNull()
        ->and($smallTalk->read('hi, who is absent today'))->toBeNull()
        ->and($smallTalk->read('kaise ho, 6 A ki attendance'))->toBeNull();
});
