{{--
 | Chatbot usage: who asks the chatbot how much, and how often it could answer.
 |
 | The tiles and the totals line are the whole range for the filters, not the
 | page on screen. Every count opens what is behind it in the drawer - the
 | questions, the votes or the AI calls - and a person's name opens their
 | overview. Answers are never stored, so never shown.
--}}
@php
    $outcomes = [
        'answered' => [__('Answered'), 'bg-success-fill text-success'],
        'suggested' => [__('Did you mean'), 'bg-amber-fill text-copper-text'],
        'clarify' => [__('Asked back'), 'bg-amber-fill text-copper-text'],
        'unanswered' => [__('Not answered'), 'bg-warning-fill text-warning'],
        'denied' => [__('Not in role'), 'bg-error-fill text-error'],
    ];
    // Each count's title in the drawer, and what a screen reader hears.
    $kinds = [
        'questions' => [__('Questions'), __('questions')],
        'answered' => [__('Answered'), __('answered questions')],
        'suggested' => [__('Did you mean'), __('"Did you mean" questions')],
        'unanswered' => [__('Not answered'), __('unanswered questions')],
        'denied' => [__('Not in role'), __('"Not in role" questions')],
        'helpful' => [__('Helpful'), __('questions marked helpful')],
        'unhelpful' => [__('Not helpful'), __('questions marked not helpful')],
        'ai_calls' => [__('AI calls'), __('AI calls')],
    ];
    $fmt = fn (int $n) => number_format($n);
    $canRemove = Gate::allows('reports.chatbot:delete');
    $what = fn (string $kind, int $n, ?string $name = null) => $name
        ? __('Show the :count :what of :name', ['count' => $fmt($n), 'what' => $kinds[$kind][1], 'name' => $name])
        : __('Show the :count :what', ['count' => $fmt($n), 'what' => $kinds[$kind][1]]);
    $rangeShort = \Illuminate\Support\Carbon::parse($range['from'])->format('d/m').'–'.\Illuminate\Support\Carbon::parse($range['to'])->format('d/m');
    // The totals line and the phone's totals list, in one order.
    $totals = [
        ['questions', $summary['questions']],
        ['answered', $summary['answered']],
        ['suggested', $summary['suggested']],
        ['unanswered', $summary['unanswered']],
        ['denied', $summary['denied']],
        ['helpful', $summary['helpful_up']],
        ['unhelpful', $summary['helpful_down']],
        ['ai_calls', $summary['ai_calls']],
    ];
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Chatbot usage')"
        :subtitle="__('Who asks the chatbot how much, and how often it could answer them, between two dates. Click any number to see the questions behind it.')"
    >
        @if ($people->total() > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select
                    name="role" :label="__('Role')" wire:model.live="role"
                    :options="$roles" :keyed="true" :placeholder="__('All roles')"
                />
            </div>
            <div class="w-full sm:w-64">
                <x-form.field
                    name="search" :label="__('Search')" :placeholder="__('Part of a name')"
                    wire:model.live.debounce.300ms="search"
                />
            </div>
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-4 border-t border-line-soft pt-4">
            <p class="t-overline text-ink-muted" wire:loading.remove wire:target="from,to,role,search">
                {{ trans_choice('{0}Nobody asked anything|{1}1 person|[2,*]:count people', $people->total(), ['count' => $fmt($people->total())]) }}
            </p>
            <p class="t-overline text-ink-muted" wire:loading wire:target="from,to,role,search">{{ __('Loading…') }}</p>

            <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
        </div>
    </x-card>

    {{-- ------------------------------------------------------------ figures
         A tile with something behind it opens it, by mouse or keyboard. --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat
            :label="__('Questions asked')" :value="$fmt($summary['questions'])" accent="copper" :index="0"
            :note="__('Questions typed to the chatbot in these dates.')"
            :role="$summary['questions'] > 0 ? 'button' : null" :tabindex="$summary['questions'] > 0 ? '0' : null"
            :aria-label="$summary['questions'] > 0 ? $what('questions', $summary['questions']) : null"
            :wire:click="$summary['questions'] > 0 ? 'show(\'questions\')' : null"
            :x-on:keydown.enter="$summary['questions'] > 0 ? '$wire.show(\'questions\')' : null"
            :class="$summary['questions'] > 0 ? 'u-lift cursor-pointer' : ''"
        />
        <x-stat :label="__('People who used it')" :value="$fmt($summary['people'])" accent="amber" :index="1" :note="__('Different people who asked at least one question.')" />
        <x-stat
            :label="__('Answered for sure')"
            :value="$summary['answered_percent'].'%'"
            :meta="trans_choice('{0}No questions|{1}1 of 1 question|[2,*]:answered of :count questions', $summary['questions'], ['answered' => $fmt($summary['answered']), 'count' => $fmt($summary['questions'])])"
            :progress="$summary['answered_percent']"
            accent="stone" :index="2"
            :note="__('Questions where the chatbot found a sure answer.')"
            :role="$summary['answered'] > 0 ? 'button' : null" :tabindex="$summary['answered'] > 0 ? '0' : null"
            :aria-label="$summary['answered'] > 0 ? $what('answered', $summary['answered']) : null"
            :wire:click="$summary['answered'] > 0 ? 'show(\'answered\')' : null"
            :x-on:keydown.enter="$summary['answered'] > 0 ? '$wire.show(\'answered\')' : null"
            :class="$summary['answered'] > 0 ? 'u-lift cursor-pointer' : ''"
        />
        <x-stat
            :label="__('AI calls')"
            :value="$fmt($summary['ai_calls'])"
            :meta="__(':in tokens in · :out out', ['in' => $fmt($summary['tokens_in']), 'out' => $fmt($summary['tokens_out'])])"
            accent="ink" :index="3"
            :note="__('Times the chatbot asked the AI service for help.')"
            :role="$summary['ai_calls'] > 0 ? 'button' : null" :tabindex="$summary['ai_calls'] > 0 ? '0' : null"
            :aria-label="$summary['ai_calls'] > 0 ? $what('ai_calls', $summary['ai_calls']) : null"
            :wire:click="$summary['ai_calls'] > 0 ? 'show(\'ai_calls\')' : null"
            :x-on:keydown.enter="$summary['ai_calls'] > 0 ? '$wire.show(\'ai_calls\')' : null"
            :class="$summary['ai_calls'] > 0 ? 'u-lift cursor-pointer' : ''"
        />
    </div>

    {{-- ----------------------------------------------- where answers came from
         Saved queries (no Claude) against Claude, why Claude's queries
         were refused, and the languages questions came in. Text beside
         every bar, never the bar alone. --}}
    @php
        $claudeTotal = $sources['claude_answer'] + $sources['claude_query'];
        $answerTotal = max(1, $sources['saved'] + $claudeTotal);
        $languageNames = \App\Services\Chatbot\Training\LanguageAdmin::LANGUAGES + ['other' => 'Other'];
        $langPeak = max(1, collect($sources['languages'])->max('questions') ?? 1);
    @endphp
    <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3" data-section="sources">
        <x-card :lift="false" :title="__('Answers: saved queries or Claude')" tone="raised" accent="copper" class="min-w-0">
            <dl class="flex flex-col gap-3">
                @foreach ([
                    ['saved', __('From a saved query (no Claude)'), $sources['saved']],
                    ['claude_query', __('Claude wrote a query'), $sources['claude_query']],
                    ['claude_answer', __('Claude answered'), $sources['claude_answer']],
                ] as $i => [$key, $label, $count])
                    <div class="flex flex-col gap-1.5 border-b border-line-soft pb-3 last:border-0" wire:key="source-{{ $key }}">
                        <div class="flex items-baseline justify-between gap-4">
                            <dt class="text-sm text-ink-soft">{{ $label }}</dt>
                            <dd class="t-num text-ink">{{ $fmt($count) }}</dd>
                        </div>
                        <div class="h-1.5 bg-surface-sunk" aria-hidden="true">
                            <div class="u-grow-x h-full bg-copper" style="width: {{ round($count / $answerTotal * 100) }}%; --i: {{ $i }}"></div>
                        </div>
                    </div>
                @endforeach
            </dl>
            @if ($sources['claude_phrases'] > 0)
                <p class="mt-3 text-sm text-ink-muted">{{ trans_choice('{1}Plus 1 call to make bot phrases.|[2,*]Plus :count calls to make bot phrases.', $sources['claude_phrases'], ['count' => $fmt($sources['claude_phrases'])]) }}</p>
            @endif
        </x-card>

        <x-card :lift="false" :title="__('Queries refused')" tone="raised" accent="amber" class="min-w-0">
            @if ($sources['rejects'] === [])
                <p class="text-body text-ink-muted">{{ __('None. Every query Claude wrote passed the safety check.') }}</p>
            @else
                <p class="-mt-2 mb-3 text-sm text-ink-muted">{{ trans_choice('{1}1 query Claude wrote was refused, by reason:|[2,*]:count queries Claude wrote were refused, by reason:', $sources['rejects_total'], ['count' => $fmt($sources['rejects_total'])]) }}</p>
                <ul class="flex flex-col">
                    @foreach ($sources['rejects'] as $reject)
                        <li class="flex items-baseline justify-between gap-4 border-b border-line-soft py-2 last:border-0" wire:key="reject-{{ md5($reject['reason']) }}">
                            <span class="min-w-0 text-sm break-words text-ink-soft">{{ $reject['reason'] }}</span>
                            <span class="t-num shrink-0 text-ink">{{ $fmt($reject['count']) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card :lift="false" :title="__('Questions by language')" tone="raised" accent="stone" class="min-w-0 md:col-span-2 xl:col-span-1">
            @if ($sources['languages'] === [])
                <p class="text-body text-ink-muted">{{ __('No questions in these dates.') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk">
                                <th scope="col" class="t-overline px-3 py-2 text-left text-ink-muted">{{ __('Language') }}</th>
                                <th scope="col" class="t-overline px-3 py-2 text-right text-ink-muted">{{ __('Questions') }}</th>
                                <th scope="col" class="t-overline px-3 py-2 text-right text-ink-muted">{{ __('Sent to Claude') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sources['languages'] as $i => $row)
                                <tr class="border-b border-line-soft last:border-0" wire:key="language-{{ $row['language'] }}">
                                    <td class="px-3 py-2 text-ink">
                                        {{ __($languageNames[$row['language']] ?? strtoupper($row['language'])) }}
                                        <div class="mt-1 h-1 bg-surface-sunk" aria-hidden="true"><div class="u-grow-x h-full bg-copper" style="width: {{ round($row['questions'] / $langPeak * 100) }}%; --i: {{ $i }}"></div></div>
                                    </td>
                                    <td class="t-num px-3 py-2 text-right text-ink">{{ $fmt($row['questions']) }}</td>
                                    <td class="t-num px-3 py-2 text-right text-ink-soft">{{ $fmt($row['claude']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    </div>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ __('People') }}
                <span class="t-num ml-2 text-ink-muted">
                    {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d M Y') }}
                </span>
            </p>
            <p class="text-sm text-ink-muted">{{ __('Click a name for their overview, or a number for the questions behind it.') }}</p>
        </div>

        @if ($people->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('Nobody asked the chatbot in this range') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider date range, or clear the filters.') }}</p>
            </div>
        @else
            {{-- On a phone the stacked cards have no columns to total under,
                 so the totals come first as their own list. --}}
            <dl class="mb-5 grid grid-cols-2 border-t border-l border-line md:hidden" data-totals="phone">
                @foreach ($totals as [$kind, $n])
                    <div class="flex items-baseline justify-between gap-3 border-r border-b border-line px-3 py-2">
                        <dt class="t-overline text-ink-muted">{{ $kinds[$kind][0] }}</dt>
                        <dd class="font-medium text-ink"><x-count-link :count="$n" :click="'show(\''.$kind.'\')'" :label="$what($kind, $n)" /></dd>
                    </div>
                @endforeach
            </dl>

            {{-- Below 768 each person is a card; 768-1023 the table scrolls
                 with the person pinned. --}}
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[58rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <x-sort-header column="name" :label="__('Person')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="questions" :label="__('Questions')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="answered" :label="__('Answered')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="suggested" :label="__('Did you mean')" :sort="$sort" :dir="$dir" align="right" class="min-w-[6.5rem] px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="unanswered" :label="__('Not answered')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="denied" :label="__('Not in role')" :sort="$sort" :dir="$dir" align="right" class="min-w-[6rem] px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="helpful" :label="__('Up / down')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="ai_calls" :label="__('AI calls')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                            <x-sort-header column="last_used" :label="__('Last used')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php $id = $row['user_id']; @endphp
                            <tr
                                wire:key="person-{{ $id }}"
                                wire:click="open({{ $id }})"
                                @class([
                                    'u-row cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $personId === $id,
                                ])
                            >
                                <td class="px-4 py-3" data-cell="identity">
                                    <button type="button" wire:click.stop="open({{ $id }})" class="block text-left font-medium whitespace-nowrap text-ink transition-colors hover:text-copper-text">{{ $row['name'] }}</button>
                                    <span class="block text-sm whitespace-nowrap text-ink-muted">{{ $row['role'] !== '' ? $row['role'] : __('No role') }}</span>
                                </td>
                                {{-- Each cell's content sits in one block: a stacked card
                                     lays a cell out as label + one grid cell. --}}
                                @foreach (['questions', 'answered', 'suggested', 'unanswered', 'denied'] as $kind)
                                    <td @class(['px-2.5 py-3 text-right', 'font-medium text-ink' => $kind === 'questions']) data-label="{{ $kinds[$kind][0] }}" data-count="{{ $kind }}">
                                        <span class="block"><x-count-link :count="$row[$kind]" :click="'show(\''.$kind.'\', '.$id.')'" :label="$what($kind, $row[$kind], $row['name'])" /></span>
                                    </td>
                                @endforeach
                                <td class="px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Up / down') }}">
                                    <span class="block">
                                        <x-count-link :count="$row['helpful_up']" :click="'show(\'helpful\', '.$id.')'" :label="$what('helpful', $row['helpful_up'], $row['name'])" />
                                        <span class="text-ink-muted">/</span>
                                        <x-count-link :count="$row['helpful_down']" :click="'show(\'unhelpful\', '.$id.')'" :label="$what('unhelpful', $row['helpful_down'], $row['name'])" />
                                    </span>
                                </td>
                                <td class="px-2.5 py-3 text-right" data-label="{{ __('AI calls') }}" data-count="ai_calls">
                                    <span class="block"><x-count-link :count="$row['ai_calls']" :click="'show(\'ai_calls\', '.$id.')'" :label="$what('ai_calls', $row['ai_calls'], $row['name'])" /></span>
                                </td>
                                {{-- Date over time, so the whole table fits a laptop
                                     without a sideways scroll. --}}
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Last used') }}">
                                    <span class="block">
                                        {{ $row['last_used']?->format('d/m/Y') ?? '—' }}
                                        @if ($row['last_used'])
                                            <span class="text-sm text-ink-muted md:block">{{ $row['last_used']->format('H:i') }}</span>
                                        @endif
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    {{-- The whole range, not this page. --}}
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk" data-totals="table">
                            <td class="t-overline px-4 py-3 whitespace-nowrap text-ink-muted" title="{{ __('Every page, not just this one') }}">{{ __('Total') }}</td>
                            @foreach (array_slice($totals, 0, 5) as [$kind, $n])
                                <td class="px-2.5 py-3 text-right font-medium text-ink" data-count="{{ $kind }}">
                                    <x-count-link :count="$n" :click="'show(\''.$kind.'\')'" :label="$what($kind, $n)" />
                                </td>
                            @endforeach
                            <td class="px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">
                                <x-count-link :count="$summary['helpful_up']" :click="'show(\'helpful\')'" :label="$what('helpful', $summary['helpful_up'])" />
                                <span class="text-ink-muted">/</span>
                                <x-count-link :count="$summary['helpful_down']" :click="'show(\'unhelpful\')'" :label="$what('unhelpful', $summary['helpful_down'])" />
                            </td>
                            <td class="px-2.5 py-3 text-right font-medium text-ink" data-count="ai_calls">
                                <x-count-link :count="$summary['ai_calls']" :click="'show(\'ai_calls\')'" :label="$what('ai_calls', $summary['ai_calls'])" />
                            </td>
                            <td class="px-4 py-3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($people->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $people->onEachSide(0)->links() }}
                </div>
            @endif
        @endif
    </x-card>

    {{-- ------------------------------------------------------------ drawer
         One drawer, two faces: a list behind a count, or a person's
         overview. One wire:key, so switching between them swaps the
         contents instead of replaying the slide. --}}
    @if ($listing)
        @php
            [$title] = $kinds[$listing['kind']];
            $whoText = $listing['who'] ?? __('all users');
        @endphp
        <x-drawer wire:key="chatbot-usage-drawer" close="closePerson" :label="$title.' — '.$whoText">
            <x-slot:header>
                <div class="min-w-0">
                    @if ($listing['back'])
                        <button type="button" wire:click="backToPerson" class="t-overline text-copper-text underline-offset-4 hover:underline">
                            ← {{ __('Back to :name', ['name' => $listing['back']]) }}
                        </button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Chatbot usage') }}</p>
                    @endif
                    <h2 class="pt-1 text-xl leading-7 font-medium text-ink" data-drawer-title>{{ $title }} — {{ $whoText }}, <span class="t-num">{{ $rangeShort }}</span></h2>
                    <p class="pt-2 text-sm text-ink-soft">
                        {{ trans_choice('{0}Nothing to show|{1}1 line, newest first|[2,*]:count lines, newest first', $listing['page']->total(), ['count' => $fmt($listing['page']->total())]) }}
                    </p>
                </div>
            </x-slot:header>

            @if ($listing['lines'] === [])
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                    <p class="text-body text-ink-soft">{{ __('Nothing in this range for these filters.') }}</p>
                </div>
            @elseif ($listing['kind'] === 'ai_calls')
                {{-- The question's shape (names already replaced), never its text,
                     and never a key. --}}
                <ul class="flex flex-col border-t border-line" data-list="ai_calls">
                    @foreach ($listing['lines'] as $call)
                        <li class="flex flex-col gap-1.5 border-b border-line-soft py-3" wire:key="call-{{ $call['id'] }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <span class="font-medium text-ink">{{ $call['person'] }}</span>
                                <span class="t-num text-sm whitespace-nowrap text-ink-muted">{{ $call['at']->format('d/m/Y H:i') }}</span>
                            </div>
                            <span class="break-words text-ink-soft">{{ $call['shape'] }}</span>
                            <span class="flex flex-wrap items-center gap-2 text-sm">
                                <span class="t-overline bg-surface-sunk px-2 py-0.5 text-ink-muted">{{ $call['provider'] }}</span>
                                @if ($call['ok'])
                                    <span class="t-overline bg-success-fill px-2 py-0.5 text-success">{{ __('OK') }}</span>
                                @else
                                    <span class="t-overline bg-error-fill px-2 py-0.5 text-error">{{ __('Failed') }}</span>
                                @endif
                                @if ($call['answer'])
                                    <span class="text-ink-soft">→ {{ $call['answer'] }}</span>
                                @endif
                                <span class="t-num text-ink-muted">{{ __(':in in · :out out', ['in' => $fmt($call['tokens_in']), 'out' => $fmt($call['tokens_out'])]) }}</span>
                            </span>
                            @if ($call['error'])
                                <span class="text-sm break-words text-error">{{ $call['error'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @else
                {{-- Removing is its own red action, apart from reading, and only
                     with the page's Delete (reports.chatbot:delete). --}}
                @if ($canRemove)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-ink-muted">{{ __('Removed questions are kept, but leave this report and the Bot training queue.') }}</p>
                        <x-button variant="ghost-danger" size="sm" wire:click="confirmRemoveAll" data-remove-all>
                            {{ trans_choice('{1}Remove the 1 question in this list|[2,*]Remove all :count in this list', $listing['page']->total(), ['count' => $fmt($listing['page']->total())]) }}
                        </x-button>
                    </div>
                @endif
                <ul class="flex flex-col border-t border-line" data-list="questions">
                    @foreach ($listing['lines'] as $q)
                        @php [$badge, $tone] = $outcomes[$q['outcome']] ?? [$q['outcome'], 'bg-surface-sunk text-ink-muted']; @endphp
                        <li class="flex flex-col gap-1.5 border-b border-line-soft py-3" wire:key="line-{{ $q['id'] }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <span class="font-medium text-ink">{{ $q['person'] }}</span>
                                <span class="t-num text-sm whitespace-nowrap text-ink-muted">{{ $q['at']->format('d/m/Y H:i') }}</span>
                            </div>
                            <span class="break-words text-ink">{{ $q['text'] }}</span>
                            <span class="flex flex-wrap items-center gap-2 text-sm">
                                <span class="t-overline px-2 py-0.5 {{ $tone }}">{{ $badge }}</span>
                                @if ($q['matched'])
                                    <span class="text-ink-soft">→ {{ $q['matched'] }}</span>
                                @endif
                                @if ($q['helpful'] === true)
                                    <span class="t-overline text-success">{{ __('Helpful') }}</span>
                                @elseif ($q['helpful'] === false)
                                    <span class="t-overline text-error">{{ __('Not helpful') }}</span>
                                @endif
                                @if ($canRemove)
                                    <x-button variant="ghost-danger" size="sm" class="ml-auto"
                                        :wire:click="'confirmRemove('.$q['id'].')'"
                                        :aria-label="__('Remove this question')" data-remove>{{ __('Remove') }}</x-button>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($listing['page']->hasPages())
                <div class="overflow-x-auto border-t border-line-soft pt-5">
                    {{ $listing['page']->onEachSide(0)->links() }}
                </div>
            @endif
        </x-drawer>
    @elseif ($person)
        @php
            $p = $person['row'];
            $peak = max(1, collect($person['days'])->max('count') ?? 1);
        @endphp
        <x-drawer wire:key="chatbot-usage-drawer" close="closePerson" :label="__('Chatbot use by :name', ['name' => $p['name']])">
            <x-slot:header>
                <div class="min-w-0">
                    <p class="t-overline text-ink-muted">{{ $p['role'] !== '' ? $p['role'] : __('No role') }}</p>
                    <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink" data-drawer-title>{{ $p['name'] }}</h2>
                    <p class="t-num pt-2 text-sm text-ink-soft">
                        {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d M Y') }}
                    </p>
                </div>
            </x-slot:header>

            {{-- Their counts, each opening the questions behind it. --}}
            <section class="flex flex-col gap-3" data-section="counts">
                <p class="t-overline text-ink-muted">{{ __('In this range') }}</p>
                <dl class="grid grid-cols-2 border-t border-l border-line sm:grid-cols-4">
                    @foreach ([
                        ['questions', $p['questions']],
                        ['answered', $p['answered']],
                        ['suggested', $p['suggested']],
                        ['unanswered', $p['unanswered']],
                        ['denied', $p['denied']],
                        ['helpful', $p['helpful_up']],
                        ['unhelpful', $p['helpful_down']],
                        ['ai_calls', $p['ai_calls']],
                    ] as [$kind, $n])
                        <div class="border-r border-b border-line px-4 py-3">
                            <dt class="t-overline text-ink-muted">{{ $kinds[$kind][0] }}</dt>
                            <dd class="pt-1 text-xl font-medium text-ink">
                                <x-count-link :count="$n" :click="'show(\''.$kind.'\', '.$p['user_id'].', true)'" :label="$what($kind, $n, $p['name'])" />
                            </dd>
                        </div>
                    @endforeach
                </dl>
                @if ($p['ai_calls'] > 0)
                    <p class="text-sm text-ink-muted">{{ __('AI tokens: :in in · :out out', ['in' => $fmt($p['tokens_in']), 'out' => $fmt($p['tokens_out'])]) }}</p>
                @endif
            </section>

            {{-- Questions a day: only the days they asked something. --}}
            <section class="flex flex-col gap-3" data-section="days">
                <p class="t-overline text-ink-muted">{{ __('Questions a day') }}</p>
                <ul class="flex flex-col">
                    @foreach ($person['days'] as $day)
                        <li class="grid grid-cols-[6.5rem_minmax(0,1fr)_3rem] items-center gap-3 border-b border-line-soft py-1.5 last:border-0" wire:key="day-{{ $day['date']->format('Ymd') }}">
                            <span class="t-num text-sm text-ink-soft">{{ $day['date']->format('d M, D') }}</span>
                            <span class="h-2 bg-surface-sunk">
                                <span class="u-grow-x block h-full bg-copper" style="width: {{ round($day['count'] / $peak * 100, 1) }}%; --i: {{ $loop->index }}"></span>
                            </span>
                            <span class="t-num text-right text-sm font-medium text-ink">{{ $fmt($day['count']) }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>

            {{-- Their latest questions, newest first. Only the question: the
                 answer is never stored. --}}
            <section class="flex flex-col gap-3" data-section="recent">
                <p class="t-overline text-ink-muted">
                    {{ trans_choice('{1}Their last question|[2,*]Their last :count questions', count($person['recent']), ['count' => count($person['recent'])]) }}
                </p>
                <ul class="flex flex-col border-t border-line">
                    @foreach ($person['recent'] as $q)
                        @php [$badge, $tone] = $outcomes[$q['outcome']] ?? [$q['outcome'], 'bg-surface-sunk text-ink-muted']; @endphp
                        <li class="flex flex-col gap-1.5 border-b border-line-soft py-3 sm:flex-row sm:items-start sm:gap-4" wire:key="q-{{ $loop->index }}">
                            <span class="min-w-0 flex-1 break-words text-ink">{{ $q['text'] }}</span>
                            <span class="flex shrink-0 flex-wrap items-center gap-2">
                                <span class="t-overline px-2 py-0.5 {{ $tone }}">{{ $badge }}</span>
                                @if ($q['helpful'] === true)
                                    <span class="t-overline text-success">{{ __('Helpful') }}</span>
                                @elseif ($q['helpful'] === false)
                                    <span class="t-overline text-error">{{ __('Not helpful') }}</span>
                                @endif
                                <span class="t-num text-sm whitespace-nowrap text-ink-muted">{{ $q['at']->format('d/m/Y H:i') }}</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        </x-drawer>
    @endif

    {{-- Asked over the drawer, naming exactly what goes. --}}
    @if ($confirmingRemove && $listing)
        <x-confirm
            :title="__('Remove this question?')"
            :body="__('It leaves this report and the Bot training queue. The record is kept.')"
            :confirm="__('Remove')"
            action="remove"
            cancel="cancelRemove"
        />
    @elseif ($confirmingRemoveAll && $listing && $listing['describe'])
        <x-confirm
            :title="__('Remove these questions?')"
            :body="__('Remove :what? They leave this report and the Bot training queue.', ['what' => $listing['describe']])"
            :confirm="__('Remove them')"
            action="removeAll"
            cancel="cancelRemove"
        />
    @endif
</div>
