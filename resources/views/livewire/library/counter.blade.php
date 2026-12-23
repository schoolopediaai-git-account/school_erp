{{--
 | Counter (L-13) - the librarian's main page.
 |
 | One job at a time (Lend / Take back), one big box for it. A barcode
 | scanner types into the box and presses Enter, exactly as a person does,
 | so nothing here cares which of the two it was. After every action the
 | box empties and takes the focus back (counter-focus), so the next scan
 | lands in it without a click.
--}}
@php
    $lending = $mode === 'lend';
    $person = $borrower?->person;
    $dueLabel = function ($issue) {
        $late = $issue->daysLate();
        if ($late > 0) {
            return [trans_choice('{1}1 day late|[2,*]:count days late', $late, ['count' => $late]), 'text-error'];
        }
        if ($issue->due_on->isToday()) {
            return [__('Return by today'), 'text-warning'];
        }
        return [__('Return by :date', ['date' => $issue->due_on->format('d/m/Y')]), 'text-ink-muted'];
    };
    $boxLabel = ! $lending
        ? __('Book number')
        : ($person ? __('Book number or book name') : __('Student or staff'));
    $boxPlaceholder = __('Type or scan');
    $boxHelp = ! $lending
        ? __('Type the book number from the sticker. The book name works too.')
        : ($person ? __('Type the book number from the sticker, or part of the book name.') : __('Type the name, admission number or employee code. Or scan the ID card.'));
@endphp

<div
    class="flex flex-col gap-8"
    x-data
    {{-- After the page has redrawn (a short wait: the event can arrive
         before the morph that removes the button just pressed), and never
         from under an open dialog. --}}
    x-on:counter-focus.window="setTimeout(() => { const box = document.getElementById('counter-box'); const dialogOpen = [...document.querySelectorAll('[role=alertdialog]')].some(d => d.offsetParent !== null); if (box && !dialogOpen) { box.focus(); } }, 80)"
>
    <x-page-header
        :title="__('Give / take back books')"
        :subtitle="__('Give a book or take it back. Type the book number or scan it — a barcode scanner works in the same box.')"
    >
        <x-slot:actions>
            <livewire:library.library-switcher />
        </x-slot:actions>
    </x-page-header>

    @if (! $library)
        <x-card :title="__('No library yet')" tone="raised" accent="stone" :lift="false">
            <p class="text-body leading-6 text-ink-soft">{{ __('No library is set up for you yet. The admin can add a library and its librarian on Library setup.') }}</p>
        </x-card>
    @else
        {{-- The two jobs. Big, because this is what the librarian presses all day. --}}
        <div class="grid grid-cols-2 gap-3 sm:max-w-xl" role="tablist" aria-label="{{ __('What do you want to do?') }}">
            <x-button size="md" variant="ghost" :active="$lending" role="tab" aria-selected="{{ $lending ? 'true' : 'false' }}" wire:click="switchMode('lend')" dusk="mode-lend">{{ __('Give a book') }}</x-button>
            <x-button size="md" variant="ghost" :active="! $lending" role="tab" aria-selected="{{ $lending ? 'false' : 'true' }}" wire:click="switchMode('return')" dusk="mode-return">{{ __('Take back') }}</x-button>
        </div>

        <div class="grid grid-cols-1 gap-(--gutter) lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
            {{-- ======================================================== left --}}
            <div class="flex min-w-0 flex-col gap-(--gutter)">
                @if ($lending && $person)
                    {{-- ========================= the borrower and their list --}}
                    <x-card tone="raised" accent="copper" :lift="false" dusk="borrower-card">
                        <div class="flex flex-col gap-5">
                            <div class="flex items-start gap-4">
                                <x-person-photo :person="$person" size="md" />
                                <div class="min-w-0 flex-1">
                                    <p class="t-title text-xl">{{ $borrower->name() }}</p>
                                    <p class="t-num pt-1 text-body text-ink-muted">{{ $borrower->memberId() }} · {{ $borrower->detail() ?: ($borrower->isStudent() ? __('Student') : __('Staff')) }}</p>
                                    <p class="pt-2 text-body text-ink-soft">
                                        {{ trans_choice('{0}Has no books now|{1}Has 1 book now|[2,*]Has :count books now', $inHand->count(), ['count' => $inHand->count()]) }}
                                        @php $lateCount = $inHand->filter(fn ($i) => $i->daysLate() > 0)->count(); @endphp
                                        @if ($lateCount > 0)
                                            · <span class="text-error">{{ trans_choice('{1}1 late|[2,*]:count late', $lateCount, ['count' => $lateCount]) }}</span>
                                        @endif
                                    </p>
                                </div>
                                <x-button size="sm" variant="ghost" wire:click="clearBorrower" dusk="change-borrower">{{ __('Change') }}</x-button>
                            </div>

                            @if ($borrower->isBlocked())
                                <div class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-error" role="alert">
                                    <p class="t-overline">{{ __('Stopped from taking books') }}</p>
                                    <p class="pt-1 text-body">{{ $borrower->member->block_reason ?: __('No reason written.') }}</p>
                                    <p class="pt-1 text-sm">{{ __('They can still give back the books they have. To let them take books again, go to the Members page.') }}</p>
                                </div>
                            @elseif (! $borrower->isMember)
                                <div class="flex flex-col gap-3 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 sm:flex-row sm:items-center sm:justify-between" role="alert" dusk="not-member">
                                    <p class="text-body text-ink">
                                        @if ($canMakeMember)
                                            {{ __(':name is not a member yet. Make them a member now?', ['name' => $borrower->name()]) }}
                                        @else
                                            {{ $borrower->note }}
                                        @endif
                                    </p>
                                    @if ($canMakeMember)
                                        @can('library.counter:add')
                                            <x-button size="sm" wire:click="makeMember" wire:loading.attr="disabled" wire:target="makeMember" dusk="make-member">{{ __('Yes, make a member') }}</x-button>
                                        @endcan
                                    @endif
                                </div>
                            @endif

                            @if ($owed->isNotEmpty())
                                {{-- Fines still owed (L-20). A student's are on the fees; staff pay in cash here. --}}
                                <div class="flex flex-col gap-2 border-t border-line-soft pt-4" dusk="fines-owed">
                                    <p class="t-overline text-ink-muted">{{ __('Fines to pay') }}</p>
                                    <ul class="flex flex-col">
                                        @foreach ($owed as $fine)
                                            <li wire:key="owed-{{ $fine->id }}" class="flex flex-col gap-2 border-b border-line-soft py-2 last:border-0 sm:flex-row sm:items-center">
                                                <span class="min-w-0 flex-1">
                                                    <span class="block text-ink">{{ \App\Models\Library\LibraryFine::kindLabel($fine->kind) }} · {{ $fine->issue?->copy?->book?->title ?? '—' }}</span>
                                                    <span class="block text-sm text-ink-muted">
                                                        <span class="t-num">{{ $fine->created_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y') }}</span>
                                                        · {{ $fine->inFees() ? __('Added to the fees — pay at Collect fees') : __('Not in the fees — take the money in cash') }}
                                                    </span>
                                                </span>
                                                <span class="t-num shrink-0 font-medium text-error">{{ \App\Support\Fees\Money::rupees((float) $fine->figures['outstanding']) }}</span>
                                                @can('library.counter:edit')
                                                    <span class="flex shrink-0 gap-2">
                                                        @unless ($fine->inFees())
                                                            <x-button size="sm" variant="ghost" wire:click="askCollect({{ $fine->id }})" dusk="collect-{{ $fine->id }}">{{ __('Paid in cash') }}</x-button>
                                                        @endunless
                                                        <x-button size="sm" variant="ghost" wire:click="askWaive({{ $fine->id }})" dusk="waive-{{ $fine->id }}">{{ __('Remove fine') }}</x-button>
                                                    </span>
                                                @endcan
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    </x-card>
                @endif

                <x-card tone="raised" accent="copper" :lift="false">
                    <div class="flex flex-col gap-4">
                        @if ($lending && $person)
                            <p class="t-overline text-ink-muted">{{ __('Step 2 — add the books') }}</p>
                        @elseif ($lending)
                            <p class="t-overline text-ink-muted">{{ __('Step 1 — Who is taking the book?') }}</p>
                        @endif

                        <form wire:submit="go" class="flex flex-col gap-2" autocomplete="off">
                            <label for="counter-box" class="t-overline text-ink-muted">{{ $boxLabel }}</label>
                            {{-- While a book is being typed, matches drop down under the box
                                 (arrow keys + Enter, or a tap). Enter with nothing highlighted
                                 goes on as before, so a scanner's number + Enter is untouched. --}}
                            <div
                                class="relative flex items-end gap-3"
                                x-data="{ open: true, hi: -1, sent: false, n() { return this.$root.querySelectorAll('[role=option]').length } }"
                                x-on:click.outside="open = false"
                            >
                                <input
                                    id="counter-box"
                                    x-ref="box"
                                    type="search"
                                    {{-- Plain wire:model, so a scanner's Enter goes out with the
                                         whole number; the matches are fetched apart, once typing pauses. --}}
                                    wire:model="term"
                                    x-on:input="open = true; hi = -1; sent = false"
                                    x-on:input.debounce.300ms="if (! sent && ($el.value.trim().length >= 2 || n() > 0)) $wire.set('term', $el.value)"
                                    x-on:focus="open = true"
                                    x-on:keydown.arrow-down.prevent="open = true; hi = n() ? (hi + 1) % n() : -1"
                                    x-on:keydown.arrow-up.prevent="hi = n() ? (hi <= 0 ? n() - 1 : hi - 1) : -1"
                                    x-on:keydown.escape="open = false; hi = -1"
                                    x-on:keydown.enter="sent = true; if (open && hi >= 0 && hi < n()) { $event.preventDefault(); $refs['suggestion' + hi]?.click(); hi = -1 }"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-controls="counter-suggestions"
                                    x-bind:aria-expanded="open"
                                    placeholder="{{ $boxPlaceholder }}"
                                    autofocus
                                    autocomplete="off"
                                    autocapitalize="off"
                                    spellcheck="false"
                                    enterkeyhint="go"
                                    aria-describedby="counter-box-help"
                                    class="u-input h-12 min-w-0 flex-1 text-xl"
                                    dusk="counter-box"
                                />
                                <x-button type="submit" wire:loading.attr="disabled" wire:target="go" dusk="counter-go">
                                    <span wire:loading.remove wire:target="go">{{ $lending && $person ? __('Add') : __('Find') }}</span>
                                    <span wire:loading wire:target="go">{{ __('Finding…') }}</span>
                                </x-button>

                                @if ($suggestions !== [])
                                    <ul
                                        id="counter-suggestions"
                                        role="listbox"
                                        x-show="open"
                                        class="absolute inset-x-0 top-full z-30 mt-1 max-h-80 overflow-y-auto border border-line bg-surface-raised shadow-sm"
                                        dusk="counter-suggestions"
                                    >
                                        @foreach ($suggestions as $i => $s)
                                            <li wire:key="suggest-{{ $s['type'] }}-{{ $s['id'] }}" role="option" x-bind:aria-selected="hi === {{ $i }}">
                                                <button
                                                    type="button"
                                                    x-ref="suggestion{{ $i }}"
                                                    wire:click="{{ ['copy' => 'addSuggestedCopy', 'book' => 'addBook', 'issue' => 'showReturn'][$s['type']] }}({{ $s['id'] }})"
                                                    x-on:mouseenter="hi = {{ $i }}"
                                                    x-bind:class="hi === {{ $i }} ? 'bg-surface-tint' : ''"
                                                    class="flex w-full items-center gap-3 border-b border-line-soft px-4 py-3 text-left last:border-0"
                                                    dusk="suggestion-{{ $i }}"
                                                >
                                                    <span class="min-w-0 flex-1">
                                                        <span class="block truncate text-ink">{{ $s['title'] }}</span>
                                                        <span class="block truncate text-sm {{ $s['available'] ? 'text-ink-muted' : 'text-warning' }}">{{ $s['detail'] }}</span>
                                                    </span>
                                                    <span class="t-overline shrink-0 text-ink-muted">{{ $s['type'] === 'book' ? __('Title') : __('Book no.') }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                            <p id="counter-box-help" class="font-mono text-sm leading-5 tracking-[0.06em] text-ink-muted">
                                {{ ! $lending && $returnIssue ? __('Press Enter again to take it back, or scan the next book.') : $boxHelp }}
                            </p>
                        </form>

                        @if ($notice)
                            @php
                                $tone = [
                                    'error' => 'border-l-error bg-error-fill text-error',
                                    'warning' => 'border-l-warning bg-warning-fill text-warning',
                                    'info' => 'border-l-copper bg-surface-tint text-ink',
                                ][$notice['kind']] ?? 'border-l-copper bg-surface-tint text-ink';
                            @endphp
                            <div class="flex flex-col gap-3 border-l-[3px] px-4 py-3 sm:flex-row sm:items-center sm:justify-between {{ $tone }}" role="alert" dusk="counter-notice">
                                <p class="text-body leading-6">{{ $notice['text'] }}</p>
                                @if (! empty($notice['copy']))
                                    <x-button size="sm" variant="ghost" wire:click="showReturn({{ $notice['copy'] }})">{{ __('Take it back') }}</x-button>
                                @endif
                            </div>
                        @endif
                    </div>
                </x-card>

                @if ($lending && ! $person)
                    {{-- ============================== step 1: find the borrower --}}
                    @if ($results->isNotEmpty())
                        <x-card :title="__('Who is it?')" tone="raised" accent="stone" :lift="false">
                            <ul class="flex flex-col" dusk="borrower-results">
                                @foreach ($results as $found)
                                    <li wire:key="found-{{ $found->type() }}-{{ $found->person->id }}" class="border-b border-line-soft last:border-0">
                                        <button type="button" wire:click="pick('{{ $found->type() }}:{{ $found->person->id }}')" class="flex w-full items-center gap-3 py-3 text-left transition-colors hover:bg-surface-tint">
                                            <x-person-photo :person="$found->person" size="sm" />
                                            <span class="min-w-0 flex-1">
                                                <span class="block font-medium text-ink">{{ $found->name() }}</span>
                                                <span class="t-num block text-sm text-ink-muted">{{ $found->memberId() }} · {{ $found->detail() ?: ($found->isStudent() ? __('Student') : __('Staff')) }}</span>
                                                @if ($found->note)
                                                    <span class="block text-sm text-warning">{{ $found->note }}</span>
                                                @endif
                                            </span>
                                            @if ($found->isBlocked())
                                                <span class="t-overline shrink-0 bg-error-fill px-2 py-0.5 text-error">{{ __('Stopped from taking books') }}</span>
                                            @elseif (! $found->isMember)
                                                <span class="t-overline shrink-0 border border-line px-2 py-0.5 text-ink-muted">{{ __('Not a member') }}</span>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </x-card>
                    @endif

                    <x-card :title="__('Or pick from a class')" tone="raised" accent="stone" :lift="false">
                        <div class="flex flex-col gap-5">
                            <div class="grid grid-cols-2 gap-4 sm:max-w-md sm:gap-6">
                                <x-form.select name="class" :label="__('Class')" :options="$classes" keyed :placeholder="__('Choose')" wire:model.live="class" />
                                <x-form.select name="section" :label="__('Section')" :options="$sections" keyed :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" wire:model.live="section" />
                            </div>

                            <div wire:loading.flex wire:target="class,section" class="text-body text-ink-muted">{{ __('Loading the class…') }}</div>

                            @if ($class && $classList->isEmpty())
                                <p class="text-body text-ink-muted" wire:loading.remove wire:target="class,section">{{ __('No students in this class this session.') }}</p>
                            @elseif ($classList->isNotEmpty())
                                <ul class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3" wire:loading.remove wire:target="class,section" dusk="class-list">
                                    @foreach ($classList as $row)
                                        <li wire:key="class-student-{{ $row['student']->id }}">
                                            <button type="button" wire:click="pick('student:{{ $row['student']->id }}')" class="flex w-full items-center gap-3 border border-line-soft px-3 py-2 text-left transition-colors hover:border-copper hover:bg-surface-tint">
                                                <x-person-photo :person="$row['student']" size="xs" />
                                                <span class="min-w-0 flex-1">
                                                    <span class="flex min-w-0 items-center"><span class="truncate text-ink">{{ $row['student']->fullName() }}</span><x-rte-badge :student="$row['student']" class="ml-1 shrink-0" /></span>
                                                    <span class="t-num block text-sm text-ink-muted">
                                                        {{ $row['student']->admission_no }}
                                                        @if ($row['books'] > 0) · {{ trans_choice('{1}1 book|[2,*]:count books', $row['books'], ['count' => $row['books']]) }} @endif
                                                    </span>
                                                </span>
                                                @if ($row['standing'] === 'blocked')
                                                    <span class="t-overline shrink-0 bg-error-fill px-2 py-0.5 text-error">{{ __('Stopped from taking books') }}</span>
                                                @elseif ($row['standing'] === 'not_member')
                                                    <span class="t-overline shrink-0 border border-line px-2 py-0.5 text-ink-muted">{{ __('Not a member') }}</span>
                                                @endif
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </x-card>
                @elseif ($lending)
                    @if ($bookResults->isNotEmpty())
                        <x-card :title="__('Which book?')" tone="raised" accent="stone" :lift="false">
                            <ul class="flex flex-col" dusk="book-results">
                                @foreach ($bookResults as $book)
                                    <li wire:key="book-{{ $book->id }}" class="flex items-center gap-3 border-b border-line-soft py-3 last:border-0">
                                        <span class="min-w-0 flex-1">
                                            <span class="block font-medium text-ink">{{ $book->title }}</span>
                                            <span class="block text-sm text-ink-muted">{{ collect([$book->author, $book->rack ? __('Shelf :rack', ['rack' => $book->rack]) : null])->filter()->implode(' · ') ?: '—' }}</span>
                                        </span>
                                        @if ($book->available_count > 0)
                                            <span class="t-num shrink-0 text-sm text-ink-muted">{{ trans_choice('{1}1 on the shelf|[2,*]:count on the shelf', $book->available_count, ['count' => $book->available_count]) }}</span>
                                            <x-button size="sm" wire:click="addBook({{ $book->id }})" wire:loading.attr="disabled" wire:target="addBook({{ $book->id }})">{{ __('Add') }}</x-button>
                                        @else
                                            <span class="t-overline shrink-0 border border-line px-2 py-0.5 text-ink-muted">{{ __('None on the shelf') }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </x-card>
                    @endif

                    @if ($basketRows !== [])
                        <x-card :title="__('Giving now')" tone="raised" accent="copper" :lift="false" dusk="basket">
                            <div class="flex flex-col gap-6">
                                <ul class="flex flex-col">
                                    @foreach ($basketRows as $row)
                                        <li wire:key="basket-{{ $row['copy']->id }}" class="flex flex-col gap-2 border-b border-line-soft py-3 last:border-0">
                                            <div class="flex items-start gap-3">
                                                <span class="t-num w-20 shrink-0 pt-0.5 text-sm text-ink-muted">{{ $row['copy']->accession_no }}</span>
                                                <span class="min-w-0 flex-1 font-medium text-ink">{{ $row['copy']->book?->title ?? '—' }}</span>
                                                <x-button size="sm" variant="ghost" wire:click="removeFromBasket({{ $row['copy']->id }})" aria-label="{{ __('Take :no off the list', ['no' => $row['copy']->accession_no]) }}">{{ __('Remove') }}</x-button>
                                            </div>
                                            @foreach ($row['blocks'] as $text)
                                                <p class="border-l-[3px] border-l-error bg-error-fill px-3 py-2 text-sm text-error">{{ $text }}</p>
                                            @endforeach
                                            @foreach ($row['warnings'] as $text)
                                                <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">{{ $text }}</p>
                                            @endforeach
                                        </li>
                                    @endforeach
                                </ul>

                                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                                    <x-form.date name="dueOn" :label="__('Return by')" :value="$dueOn" range="future" required wire:model="dueOn" />
                                    @if ($overLimit)
                                        <x-form.field name="overrideReason" :label="__('Why give more books than allowed?')" :helper="__('They already have the most books allowed. Write the reason — it is saved with the entry.')" wire:model="overrideReason" maxlength="255" required dusk="override-reason" />
                                    @endif
                                </div>

                                @can('library.counter:add')
                                    <div>
                                        <x-button wire:click="lend" wire:loading.attr="disabled" wire:target="lend" dusk="lend">
                                            <span wire:loading.remove wire:target="lend">{{ trans_choice('{1}Give 1 book|[2,*]Give :count books', count($basketRows), ['count' => count($basketRows)]) }}</span>
                                            <span wire:loading wire:target="lend">{{ __('Giving…') }}</span>
                                        </x-button>
                                    </div>
                                @endcan
                            </div>
                        </x-card>
                    @endif
                @else
                    {{-- ============================================ take back --}}
                    @if ($returnIssue)
                        @php
                            $holder = $returnIssue->member;
                            $holderPerson = $holder?->isStudent() ? $holder->student : $holder?->staff;
                            [$dueText, $dueTone] = $dueLabel($returnIssue);
                        @endphp
                        <x-card tone="raised" accent="copper" :lift="false" dusk="return-panel">
                            <div class="flex flex-col gap-5">
                                <div>
                                    <p class="t-num text-sm text-ink-muted">{{ $returnIssue->copy->accession_no }}</p>
                                    <p class="t-title pt-1 text-xl">{{ $returnIssue->copy->book?->title ?? '—' }}</p>
                                </div>

                                <div class="flex items-center gap-4 border-t border-line-soft pt-4">
                                    @if ($holderPerson)
                                        <x-person-photo :person="$holderPerson" size="sm" />
                                    @endif
                                    <div class="min-w-0">
                                        <p class="font-medium text-ink">{{ $holder?->name() }}</p>
                                        <p class="t-num text-sm text-ink-muted">{{ $holder?->memberId() }} · {{ $holder?->isStudent() ? ($holderPerson?->currentEnrollment?->classLabel() ?? '—') : __('Staff') }}</p>
                                    </div>
                                </div>

                                <dl class="grid grid-cols-2 gap-x-6 gap-y-3 sm:grid-cols-3">
                                    <div>
                                        <dt class="t-overline text-ink-muted">{{ __('Given on') }}</dt>
                                        <dd class="t-num pt-1 text-body text-ink">{{ $returnIssue->issued_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y') }}</dd>
                                    </div>
                                    <div>
                                        <dt class="t-overline text-ink-muted">{{ __('Return by') }}</dt>
                                        <dd class="t-num pt-1 text-body text-ink">{{ $returnIssue->due_on->format('d/m/Y') }}</dd>
                                    </div>
                                    <div class="col-span-2 sm:col-span-1">
                                        <dt class="t-overline text-ink-muted">{{ __('Late') }}</dt>
                                        <dd class="t-num pt-1 text-body {{ $dueTone }}">{{ $returnIssue->daysLate() > 0 ? $dueText : __('Not late') }}</dd>
                                    </div>
                                    @if ($finePreview)
                                        {{-- Filled by L-20 (LibraryFineService); see Counter::finePreview(). --}}
                                        <div class="col-span-2 sm:col-span-3">
                                            <dt class="t-overline text-ink-muted">{{ __('Late fine') }}</dt>
                                            <dd class="t-num pt-1 text-body text-error">{{ $finePreview }}</dd>
                                        </div>
                                    @endif
                                </dl>

                                @can('library.counter:edit')
                                    <div class="flex flex-col gap-3 border-t border-line-soft pt-5 sm:flex-row sm:flex-wrap">
                                        <x-button wire:click="takeBack" wire:loading.attr="disabled" wire:target="takeBack" dusk="take-back">
                                            <span wire:loading.remove wire:target="takeBack">{{ __('Take back') }}</span>
                                            <span wire:loading wire:target="takeBack">{{ __('Taking back…') }}</span>
                                        </x-button>
                                        <x-button variant="ghost" wire:click="renew({{ $returnIssue->id }})" wire:loading.attr="disabled" wire:target="renew">{{ __('Give more days instead') }}</x-button>
                                        <x-button variant="ghost-danger" wire:click="confirmCondition('damaged')" dusk="damaged">{{ __('Damaged') }}</x-button>
                                        <x-button variant="ghost-danger" wire:click="confirmCondition('lost')" dusk="lost">{{ __('Lost') }}</x-button>
                                    </div>
                                @endcan
                                <div class="flex flex-wrap gap-3">
                                    @if (Gate::allows('library.counter:delete') && app(\App\Services\Library\LibraryCirculationService::class)->canCancel($returnIssue))
                                        <button type="button" class="t-label text-sm text-ink-muted underline underline-offset-4 hover:text-error" wire:click="confirmCancel({{ $returnIssue->id }})">{{ __('Wrong entry — delete') }}</button>
                                    @endif
                                    <button type="button" class="t-label text-sm text-ink-muted underline underline-offset-4 hover:text-ink" wire:click="closeReturn">{{ __('Not this one') }}</button>
                                </div>
                            </div>
                        </x-card>
                    @endif

                    @if ($returnResults->isNotEmpty())
                        <x-card :title="__('Which book?')" tone="raised" accent="stone" :lift="false">
                            <ul class="flex flex-col" dusk="return-results">
                                @foreach ($returnResults as $issue)
                                    <li wire:key="out-{{ $issue->id }}" class="border-b border-line-soft last:border-0">
                                        <button type="button" wire:click="showReturn({{ $issue->library_copy_id }})" class="flex w-full items-center gap-3 py-3 text-left transition-colors hover:bg-surface-tint">
                                            <span class="t-num w-20 shrink-0 text-sm text-ink-muted">{{ $issue->copy?->accession_no }}</span>
                                            <span class="min-w-0 flex-1">
                                                <span class="block font-medium text-ink">{{ $issue->copy?->book?->title }}</span>
                                                <span class="block text-sm text-ink-muted">{{ $issue->member?->name() }}</span>
                                            </span>
                                            @php [$t, $c] = $dueLabel($issue); @endphp
                                            <span class="t-num shrink-0 text-sm {{ $c }}">{{ $t }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </x-card>
                    @endif

                    @if (! $returnIssue && $returnResults->isEmpty())
                        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                            <p class="t-overline text-ink-muted">{{ __('Ready') }}</p>
                            <p class="text-body leading-6 text-ink-soft">{{ __('Scan the book that is coming back. You will see who has it, when they took it and how late it is. No need to find the student first.') }}</p>
                        </div>
                    @endif
                @endif
            </div>

            {{-- ======================================================= right --}}
            <div class="flex min-w-0 flex-col gap-(--gutter)">
                @if ($lending && $person)
                    <x-card :title="__('Books they have now')" tone="raised" accent="stone" :lift="false" dusk="in-hand">
                        <div>
                            @if ($inHand->isEmpty())
                                <p class="text-body text-ink-muted">{{ __(':name has no books from :library.', ['name' => $borrower->name(), 'library' => $library->name]) }}</p>
                            @else
                                <ul class="flex flex-col">
                                    @foreach ($inHand as $issue)
                                        @php [$dueText, $dueTone] = $dueLabel($issue); @endphp
                                        <li wire:key="hand-{{ $issue->id }}" @class([
                                            'flex flex-col gap-2 border-b border-line-soft py-3 last:border-0',
                                            'border-l-[3px] border-l-error pl-3' => $issue->daysLate() > 0,
                                        ])>
                                            <div class="flex items-start gap-3">
                                                <span class="min-w-0 flex-1">
                                                    <span class="block font-medium text-ink">{{ $issue->copy?->book?->title ?? '—' }}</span>
                                                    <span class="t-num block text-sm text-ink-muted">{{ $issue->copy?->accession_no }} · {{ __('given :date', ['date' => $issue->issued_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y')]) }}</span>
                                                </span>
                                                <span class="t-num shrink-0 text-sm {{ $dueTone }}">{{ $dueText }}</span>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-3">
                                                @can('library.counter:edit')
                                                    <x-button size="sm" variant="ghost" wire:click="renew({{ $issue->id }})" wire:loading.attr="disabled" wire:target="renew({{ $issue->id }})" dusk="renew-{{ $issue->id }}">{{ __('Give more days') }}</x-button>
                                                @endcan
                                                @if (Gate::allows('library.counter:delete') && app(\App\Services\Library\LibraryCirculationService::class)->canCancel($issue))
                                                    <button type="button" class="t-label text-sm text-ink-muted underline underline-offset-4 hover:text-error" wire:click="confirmCancel({{ $issue->id }})" dusk="cancel-{{ $issue->id }}">{{ __('Wrong entry — delete') }}</button>
                                                @endif
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </x-card>
                @endif

                <x-card :title="__('Done just now')" tone="raised" accent="stone" :lift="false">
                    <div>
                        @if ($recent === [])
                            <p class="text-body text-ink-muted">{{ __('Books you give and take back on this page show here.') }}</p>
                        @else
                            <ul class="flex flex-col" dusk="recent">
                                @foreach ($recent as $i => $item)
                                    <li wire:key="recent-{{ $i }}-{{ $item['at'] }}" class="flex gap-3 border-b border-line-soft py-2 last:border-0">
                                        <span class="t-num shrink-0 pt-0.5 text-sm text-ink-muted">{{ $item['at'] }}</span>
                                        <span class="flex min-w-0 flex-col gap-1">
                                            <span @class([
                                                'text-body leading-6',
                                                'text-ink' => $item['kind'] !== 'warning',
                                                'text-warning' => $item['kind'] === 'warning',
                                            ])>{{ $item['text'] }}</span>
                                            @can('library.counter:edit')
                                                @foreach ($item['fines'] ?? [] as $fineId)
                                                    @if (isset($recentFines[$fineId]))
                                                        <button type="button" class="t-label w-fit text-sm text-ink-muted underline underline-offset-4 hover:text-ink" wire:click="askWaive({{ $fineId }})" dusk="recent-waive-{{ $fineId }}">
                                                            {{ __('Remove :amount fine', ['amount' => \App\Support\Fees\Money::rupees((float) $recentFines[$fineId]->amount)]) }}
                                                        </button>
                                                    @endif
                                                @endforeach
                                            @endcan
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </x-card>

                <p class="text-sm leading-6 text-ink-muted">
                    {{ collect([
                        trans_choice('{1}Books are given for 1 day.|[2,*]Books are given for :count days.', $library->loan_days, ['count' => $library->loan_days]),
                        trans_choice('{1}A student can take 1 book at a time.|[2,*]A student can take :count books at a time.', $library->max_books_student, ['count' => $library->max_books_student]),
                        $library->staff_allowed ? trans_choice('{1}Staff can take 1.|[2,*]Staff can take :count.', $library->max_books_staff, ['count' => $library->max_books_staff]) : null,
                    ])->filter()->implode(' ') }}
                </p>
            </div>
        </div>
    @endif

    {{-- ===================================================== confirms --}}
    @if ($confirmingCondition && $returnIssue)
        @php
            $holderInFees = (bool) $returnIssue->member?->isStudent();
            $price = $returnIssue->copy->book?->price;
        @endphp
        <x-confirm
            :title="$confirmingCondition === 'lost' ? __('Mark :no lost?', ['no' => $returnIssue->copy->accession_no]) : __('Mark :no damaged?', ['no' => $returnIssue->copy->accession_no])"
            :body="$confirmingCondition === 'lost'
                ? __('“:title” is marked lost. It comes off :name’s list and off the shelf. It cannot be given again until it is found and put back on the shelf on the Books page.', ['title' => $returnIssue->copy->book?->title, 'name' => $returnIssue->member?->name()])
                : __('“:title” is taken back from :name and kept off the shelf as damaged. Put it back on the shelf on the Books page once it is repaired.', ['title' => $returnIssue->copy->book?->title, 'name' => $returnIssue->member?->name()])"
            :confirm="$confirmingCondition === 'lost' ? __('Mark lost') : __('Mark damaged')"
            action="takeBack"
            cancel="cancelCondition"
        >
            @if ($fineEnabled)
                <div class="mt-5 flex flex-col gap-3" dusk="condition-fine">
                    <x-form.field
                        name="fineAmount"
                        :label="$confirmingCondition === 'lost' ? __('Charge for the lost book (₹)') : __('Charge for the damage (₹)')"
                        :helper="($price !== null ? __('The book’s price is :price.', ['price' => \App\Support\Fees\Money::rupees((float) $price)]) : __('This book has no price.')).' '.__('Change it, or type 0 to charge nothing.')"
                        wire:model.live.debounce.400ms="fineAmount"
                        inputmode="decimal"
                        maxlength="10"
                        dusk="fine-amount"
                    />
                    @php
                        $typed = \App\Support\Fees\Money::parse($fineAmount);
                    @endphp
                    <p class="text-body leading-6 text-ink" dusk="condition-fine-text">
                        @if ($typed !== null && $typed > 0)
                            {{ $holderInFees
                                ? __(':amount will be added to :name’s fees.', ['amount' => \App\Support\Fees\Money::rupees($typed), 'name' => $returnIssue->member?->name()])
                                : __(':name must pay :amount in cash. Staff fines are not added to the fees.', ['amount' => \App\Support\Fees\Money::rupees($typed), 'name' => $returnIssue->member?->name()]) }}
                        @else
                            {{ __('Nothing is charged for the book.') }}
                        @endif
                        @if ($finePreview)
                            {{ __('The late fine is added too: :fine.', ['fine' => $finePreview]) }}
                        @endif
                    </p>
                </div>
            @endif
        </x-confirm>
    @endif

    @if ($waivingFine)
        <x-confirm
            :title="__('Remove this fine?')"
            :body="$waivingFine->inFees()
                ? __('The :amount fine (:kind, “:title”) for :name will be removed. It comes off the fees. The reason is saved.', ['amount' => \App\Support\Fees\Money::rupees((float) $waivingFine->amount), 'kind' => mb_strtolower(\App\Models\Library\LibraryFine::kindLabel($waivingFine->kind)), 'title' => $waivingFine->issue?->copy?->book?->title, 'name' => $waivingFine->member?->name()])
                : __('The :amount fine (:kind, “:title”) for :name will be removed. Nothing needs to be paid. The reason is saved.', ['amount' => \App\Support\Fees\Money::rupees((float) $waivingFine->amount), 'kind' => mb_strtolower(\App\Models\Library\LibraryFine::kindLabel($waivingFine->kind)), 'title' => $waivingFine->issue?->copy?->book?->title, 'name' => $waivingFine->member?->name()])"
            :confirm="__('Remove fine')"
            action="waiveFine"
            cancel="closeWaive"
        >
            <div class="mt-5">
                <x-form.field name="waiveReason" :label="__('Why are you removing it?')" :helper="__('e.g. “Was ill that week” or “Book was already torn”')" wire:model="waiveReason" maxlength="255" required dusk="waive-reason" />
            </div>
        </x-confirm>
    @endif

    @if ($collectingFine)
        <x-confirm
            :title="__('Paid in cash?')"
            :body="__(':name has paid the :amount fine in cash at the library. It will be marked paid. Keep the cash with the library’s money.', ['name' => $collectingFine->member?->name(), 'amount' => \App\Support\Fees\Money::rupees((float) $collectingFine->amount)])"
            :confirm="__('Mark paid')"
            variant="primary"
            action="collectFine"
            cancel="closeCollect"
        />
    @endif

    @if ($cancellingIssue)
        <x-confirm
            :title="__('Delete this wrong entry?')"
            :body="__('“:title” was not really given to :name. The entry is kept but marked as a mistake, and the book goes back on the shelf.', ['title' => $cancellingIssue->copy?->book?->title, 'name' => $cancellingIssue->member?->name()])"
            :confirm="__('Delete entry')"
            action="cancelEntry"
            cancel="closeCancel"
        >
            <div class="mt-5">
                <x-form.field name="cancelReason" :label="__('What was wrong?')" :helper="__('e.g. “Wrong student” or “Scanned the wrong book”')" wire:model="cancelReason" maxlength="255" required dusk="cancel-reason" />
            </div>
        </x-confirm>
    @endif
</div>
