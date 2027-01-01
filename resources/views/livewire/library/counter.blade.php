{{--
 | Counter (L-13) - the librarian's main page.
 |
 | Students and staff are two sides, on tabs at the top.
 |
 | The big box gives books. Below it, "Books given out" has one row for each
 | book that is out, with its own Take back button; that opens a pop-up. A
 | barcode scanner types into either box and presses Enter, exactly as a
 | person does, so nothing here cares which of the two it was. After every
 | action the box just used takes the focus back (counter-focus), so the
 | next scan lands in it without a click.
--}}
@php
    $staffPage = $people === 'staff';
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
    $boxLabel = $person ? __('Book number or book name') : ($staffPage ? __('Staff member') : __('Student'));
    $boxPlaceholder = __('Type or scan');
    $boxHelp = $person ? __('Type the book number from the sticker, or part of the book name.') : ($staffPage
        ? __('Type the name or employee code. Or scan the ID card.')
        : __('Type the name or admission number. Or scan the ID card.'));
    $noticeTone = fn (string $kind) => [
        'error' => 'border-l-error bg-error-fill text-error',
        'warning' => 'border-l-warning bg-warning-fill text-warning',
    ][$kind] ?? 'border-l-copper bg-surface-tint text-ink';
    $day = fn ($at) => $at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y');
    $canCancel = fn ($issue) => Gate::allows('library.counter:delete') && app(\App\Services\Library\LibraryCirculationService::class)->canCancel($issue);
@endphp

<div
    class="flex flex-col gap-8"
    x-data
    {{-- After the page has redrawn (a short wait: the event can arrive
         before the morph that removes the button just pressed), and never
         from under an open dialog. --}}
    x-on:counter-focus.window="setTimeout(() => { const box = document.getElementById($event.detail.box ?? 'counter-box'); const dialogOpen = [...document.querySelectorAll('[role=alertdialog]')].some(d => d.offsetParent !== null); if (box && !dialogOpen) { box.focus(); } }, 80)"
>
    <x-page-header
        :title="__('Give / take back books')"
        :subtitle="__('Give a book at the top. To take one back, press Take back on its row in the list below. A barcode scanner works in both boxes.')"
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
        {{-- Whose books: students and staff are kept apart. --}}
        @if ($staffSide)
            <div class="flex flex-wrap gap-x-8 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Whose books?') }}">
                @foreach (['students' => __('Students'), 'staff' => __('Staff')] as $key => $label)
                    <button type="button" role="tab" aria-selected="{{ $people === $key ? 'true' : 'false' }}" wire:click="switchPeople('{{ $key }}')" dusk="people-{{ $key }}" @class([
                        't-label -mb-px min-h-11 border-b-[3px] px-1 text-lg transition-colors',
                        'border-copper text-copper-text' => $people === $key,
                        'border-transparent text-ink-muted hover:text-ink' => $people !== $key,
                    ])>{{ $label }}</button>
                @endforeach
            </div>
        @endif

        <div class="grid grid-cols-1 gap-(--gutter) lg:grid-cols-2">
            {{-- ======================================================== left --}}
            <div class="flex min-w-0 flex-col gap-(--gutter)">
                @if ($person)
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
                                            {{ $borrower->note ?? __(':name is not a member of this library.', ['name' => $borrower->name()]) }}
                                        @endif
                                    </p>
                                    @if ($canMakeMember)
                                        @can('library.members:add')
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
                                                @can('library.counter:fine')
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

                {{-- Beside the class or staff card, the two are one height. --}}
                <x-card tone="raised" accent="copper" :lift="false" :class="! $person && $results->isEmpty() ? 'grow' : ''" dusk="find-card">
                    <div class="flex flex-col gap-4">
                        @if ($person)
                            <p class="t-overline text-ink-muted">{{ __('Step 2 — add the books') }}</p>
                        @else
                            <p class="t-overline text-ink-muted">{{ $staffPage ? __('Step 1 — Which staff member is taking the book?') : __('Step 1 — Which student is taking the book?') }}</p>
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
                                    <span wire:loading.remove wire:target="go">{{ $person ? __('Add') : __('Find') }}</span>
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
                                                    wire:click="{{ ['copy' => 'addSuggestedCopy', 'book' => 'addBook', 'person' => 'pick'][$s['type']] }}({{ $s['type'] === 'person' ? "'".$s['id']."'" : $s['id'] }})"
                                                    x-on:mouseenter="hi = {{ $i }}"
                                                    x-bind:class="hi === {{ $i }} ? 'bg-surface-tint' : ''"
                                                    class="flex w-full items-center gap-3 border-b border-line-soft px-4 py-3 text-left last:border-0"
                                                    dusk="suggestion-{{ $i }}"
                                                >
                                                    <span class="min-w-0 flex-1">
                                                        <span class="block truncate text-ink">{{ $s['title'] }}</span>
                                                        <span class="block truncate text-sm {{ $s['available'] ? 'text-ink-muted' : 'text-warning' }}">{{ $s['detail'] }}</span>
                                                    </span>
                                                    <span class="t-overline shrink-0 text-ink-muted">{{ match ($s['type']) { 'book' => __('Title'), 'person' => $staffPage ? __('Staff') : __('Student'), default => __('Book no.') } }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                            <p id="counter-box-help" class="font-mono text-sm leading-5 tracking-[0.06em] text-ink-muted">
                                {{ $boxHelp }}
                            </p>
                        </form>

                        @if ($notice)
                            <div class="flex flex-col gap-3 border-l-[3px] px-4 py-3 sm:flex-row sm:items-center sm:justify-between {{ $noticeTone($notice['kind']) }}" role="alert" dusk="counter-notice">
                                <p class="text-body leading-6">{{ $notice['text'] }}</p>
                                @if (! empty($notice['copy']))
                                    <x-button size="sm" variant="ghost" wire:click="showReturn({{ $notice['copy'] }})">{{ __('Take it back') }}</x-button>
                                @elseif (! empty($notice['who']))
                                    <x-button size="sm" variant="ghost" wire:click="pick('{{ $notice['who'] }}')" dusk="open-other-side">{{ __('Open') }}</x-button>
                                @endif
                            </div>
                        @endif
                    </div>
                </x-card>

                @if (! $person)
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

                @else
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
                @endif
            </div>

            {{-- ======================================================= right --}}
            <div class="flex min-w-0 flex-col gap-(--gutter)">
                @if (! $person)
                    @if ($staffPage)
                    <x-card :title="__('Or pick from the staff list')" tone="raised" accent="stone" :lift="false" class="grow" dusk="pick-card">
                        @if ($department || $designation || $role)
                            <x-slot:action>
                                <x-button size="sm" variant="ghost" wire:click="clearStaffFilters" wire:loading.attr="disabled" wire:target="clearStaffFilters" dusk="clear-staff">{{ __('Clear') }}</x-button>
                            </x-slot:action>
                        @endif
                        @if ($results->isNotEmpty())
                            <p class="text-body text-ink-muted">{{ __('Pick from the names above.') }}</p>
                        @elseif (array_filter($staffFilters) === [])
                            <p class="text-body text-ink-muted">{{ __('No staff can take books from this library.') }}</p>
                        @else
                            <div class="flex flex-col gap-5">
                                <div class="grid grid-cols-2 gap-4 sm:gap-6 xl:grid-cols-3">
                                    <x-form.select name="department" :label="__('Department')" :options="$staffFilters['department']" keyed :placeholder="__('Choose')" wire:model.live="department" />
                                    <x-form.select name="designation" :label="__('Designation')" :options="$staffFilters['designation']" keyed :placeholder="__('Choose')" wire:model.live="designation" />
                                    <x-form.select name="role" :label="__('Role')" :options="$staffFilters['role']" keyed :placeholder="__('Choose')" wire:model.live="role" />
                                </div>

                                <div wire:loading.flex wire:target="department,designation,role" class="text-body text-ink-muted">{{ __('Loading the staff…') }}</div>

                                @if ($staffList->isNotEmpty())
                                <ul class="grid max-h-96 grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-2" wire:loading.remove wire:target="department,designation,role" dusk="staff-list">
                                    @foreach ($staffList as $row)
                                        <li wire:key="staff-{{ $row['staff']->id }}">
                                            <button type="button" wire:click="pick('staff:{{ $row['staff']->id }}')" class="flex w-full items-center gap-3 border border-line-soft px-3 py-2 text-left transition-colors hover:border-copper hover:bg-surface-tint">
                                                <x-person-photo :person="$row['staff']" size="xs" />
                                                <span class="min-w-0 flex-1">
                                                    <span class="block truncate text-ink">{{ $row['staff']->fullName() }}</span>
                                                    <span class="t-num block text-sm text-ink-muted">
                                                        {{ $row['staff']->employee_code }}
                                                        @if ($row['books'] > 0) · {{ trans_choice('{1}1 book|[2,*]:count books', $row['books'], ['count' => $row['books']]) }} @endif
                                                    </span>
                                                    @if ($row['standing'] === 'blocked')
                                                        <span class="t-overline mt-1 inline-block bg-error-fill px-2 py-0.5 text-error">{{ __('Stopped from taking books') }}</span>
                                                    @endif
                                                </span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                                @elseif ($department || $designation || $role)
                                    <p class="text-body text-ink-muted" wire:loading.remove wire:target="department,designation,role">{{ __('No staff member matches these filters.') }}</p>
                                @endif
                            </div>
                        @endif
                    </x-card>
                    @else
                    <x-card :title="__('Or pick from a class')" tone="raised" accent="stone" :lift="false" class="grow" dusk="pick-card">
                        @if ($class)
                            <x-slot:action>
                                <x-button size="sm" variant="ghost" wire:click="clearClass" wire:loading.attr="disabled" wire:target="clearClass" dusk="clear-class">{{ __('Clear') }}</x-button>
                            </x-slot:action>
                        @endif
                        <div class="flex flex-col gap-5">
                            <div class="grid grid-cols-2 gap-4 sm:max-w-md sm:gap-6">
                                <x-form.select name="class" :label="__('Class')" :options="$classes" keyed :placeholder="__('Choose')" wire:model.live="class" />
                                <x-form.select name="section" :label="__('Section')" :options="$sections" keyed :placeholder="$class ? __('All sections') : __('Select section')" :disabled="! $class" wire:model.live="section" />
                            </div>

                            <div wire:loading.flex wire:target="class,section" class="text-body text-ink-muted">{{ __('Loading the class…') }}</div>

                            @if ($class && $classList->isEmpty())
                                <p class="text-body text-ink-muted" wire:loading.remove wire:target="class,section">{{ __('No students in this class this session.') }}</p>
                            @elseif ($classList->isNotEmpty())
                                <ul class="grid max-h-96 grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-2" wire:loading.remove wire:target="class,section" dusk="class-list">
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
                                                    @if ($row['standing'] === 'blocked')
                                                        <span class="t-overline mt-1 inline-block bg-error-fill px-2 py-0.5 text-error">{{ __('Stopped from taking books') }}</span>
                                                    @elseif ($row['standing'] === 'not_member')
                                                        <span class="t-overline mt-1 inline-block border border-line px-2 py-0.5 text-ink-muted">{{ __('Not a member') }}</span>
                                                    @endif
                                                </span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </x-card>
                    @endif
                @else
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
                                                    <span class="t-num block text-sm text-ink-muted">{{ $issue->copy?->accession_no }} · {{ __('given :date', ['date' => $day($issue->issued_at)]) }}</span>
                                                </span>
                                                <span class="t-num shrink-0 text-sm {{ $dueTone }}">{{ $dueText }}</span>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-3">
                                                @can('library.counter:edit')
                                                    <x-button size="sm" variant="copper" wire:click="showReturn({{ $issue->library_copy_id }})" wire:loading.attr="disabled" wire:target="showReturn({{ $issue->library_copy_id }})" dusk="hand-return-{{ $issue->id }}">{{ __('Take back') }}</x-button>
                                                @endcan
                                                @can('library.counter:renew')
                                                    <x-button size="sm" variant="ghost" wire:click="renew({{ $issue->id }})" wire:loading.attr="disabled" wire:target="renew({{ $issue->id }})" dusk="renew-{{ $issue->id }}">{{ __('Give more days') }}</x-button>
                                                @endcan
                                                @if ($canCancel($issue))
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
            </div>
        </div>

        <p class="text-sm leading-6 text-ink-muted">
            {{ collect([
                trans_choice('{1}Books are given for 1 day.|[2,*]Books are given for :count days.', $library->loan_days, ['count' => $library->loan_days]),
                $staffPage ? null : trans_choice('{1}A student can take 1 book at a time.|[2,*]A student can take :count books at a time.', $library->max_books_student, ['count' => $library->max_books_student]),
                $staffPage && $library->staff_allowed ? trans_choice('{1}A staff member can take 1 book at a time.|[2,*]A staff member can take :count books at a time.', $library->max_books_staff, ['count' => $library->max_books_staff]) : null,
            ])->filter()->implode(' ') }}
        </p>

        {{-- Books given out: the full width, one row for each book, taken back from its row. --}}
        <x-card :title="$staffPage ? __('Books given to staff') : __('Books given to students')" tone="raised" accent="stone" :lift="false" dusk="books-out-card">
            <div class="flex flex-col gap-5">
                <form wire:submit="findOut" class="flex flex-col gap-2 sm:max-w-xl" autocomplete="off" x-data="{ sent: false }">
                    <label for="out-box" class="t-overline text-ink-muted">{{ __('Find a book to take back') }}</label>
                    {{-- The list narrows once typing pauses; a scanner's Enter goes out with the whole number. --}}
                    <input
                        id="out-box"
                        type="search"
                        wire:model="find"
                        x-on:input="sent = false"
                        x-on:input.debounce.300ms="if (! sent) $wire.set('find', $el.value)"
                        x-on:keydown.enter="sent = true"
                        placeholder="{{ $staffPage ? __('Book number, book name, staff name or code') : __('Book number, book name, student name or admission number') }}"
                        autocapitalize="off"
                        spellcheck="false"
                        enterkeyhint="search"
                        class="u-input h-12 w-full"
                        dusk="out-box"
                    />
                </form>

                @if ($outNotice)
                    <div class="flex flex-col gap-3 border-l-[3px] px-4 py-3 sm:flex-row sm:items-center sm:justify-between {{ $noticeTone($outNotice['kind']) }}" role="alert" dusk="out-notice">
                        <p class="text-body leading-6">{{ $outNotice['text'] }}</p>
                        @if (! empty($outNotice['who']) && Gate::allows('library.counter:fine'))
                            <x-button size="sm" variant="ghost" wire:click="pick('{{ $outNotice['who'] }}')" dusk="see-fines">{{ __('See the fine') }}</x-button>
                        @endif
                    </div>
                @endif

                @if ($booksOut->isEmpty())
                    <p class="text-body text-ink-muted" dusk="books-out-empty">
                        @if (trim($find) === '')
                            {{ $staffPage ? __('No staff member has a book now.') : __('No student has a book now.') }}
                        @elseif ($outOther > 0)
                            {{ $staffPage
                                ? __('No book with staff matches “:term”, but one with a student does. Press Students at the top to take it back.', ['term' => trim($find)])
                                : __('No book with students matches “:term”, but one with a staff member does. Press Staff at the top to take it back.', ['term' => trim($find)]) }}
                        @else
                            {{ __('No book given out matches “:term”.', ['term' => trim($find)]) }}
                        @endif
                    </p>
                @else
                    <div class="overflow-x-auto md:-mx-6">
                        <table class="w-full min-w-4xl border-collapse text-body" data-stack dusk="books-out">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ $staffPage ? __('Staff member') : __('Student') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Book') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Given on') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Return by') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Late') }}</th>
                                    <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($booksOut as $issue)
                                    @php
                                        $late = $issue->daysLate();
                                        $student = $issue->member?->student;
                                    @endphp
                                    <tr wire:key="out-{{ $issue->id }}" class="u-row border-b border-line-soft last:border-0">
                                        <td class="px-6 py-3" data-cell="identity">
                                            <span class="block font-medium text-ink">{{ $issue->member?->name() ?? '—' }}@if ($student)<x-rte-badge :student="$student" class="ml-1" />@endif</span>
                                            <span class="t-num block text-sm text-ink-muted">{{ collect([$issue->member?->memberId(), $student?->currentEnrollment?->classLabel()])->filter()->implode(' · ') }}</span>
                                        </td>
                                        <td class="px-4 py-3" data-label="{{ __('Book') }}">
                                            <span class="block">
                                                <span class="block text-ink">{{ $issue->copy?->book?->title ?? '—' }}</span>
                                                <span class="t-num block text-sm text-ink-muted">{{ $issue->copy?->accession_no }}</span>
                                            </span>
                                        </td>
                                        <td class="t-num px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Given on') }}">{{ $day($issue->issued_at) }}</td>
                                        <td class="t-num px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Return by') }}">{{ $issue->due_on->format('d/m/Y') }}</td>
                                        <td class="t-num px-4 py-3 whitespace-nowrap {{ $late > 0 ? 'text-error' : 'text-ink-muted' }}" data-label="{{ __('Late') }}">{{ $late > 0 ? trans_choice('{1}1 day late|[2,*]:count days late', $late, ['count' => $late]) : __('Not late') }}</td>
                                        <td class="px-6 py-3" data-cell="actions">
                                            <div class="flex flex-wrap items-center gap-2 md:justify-end">
                                                @can('library.counter:edit')
                                                    <x-button size="sm" variant="copper" wire:click="showReturn({{ $issue->library_copy_id }})" wire:loading.attr="disabled" wire:target="showReturn({{ $issue->library_copy_id }})" dusk="return-{{ $issue->id }}">{{ __('Take back') }}</x-button>
                                                @endcan
                                                <x-row-actions menu :label="__('More')" :actions="[
                                                    ['label' => __('Give more days'), 'click' => 'renew('.$issue->id.')', 'can' => 'library.counter:renew'],
                                                    $canCancel($issue) ? ['label' => __('Wrong entry — delete'), 'click' => 'confirmCancel('.$issue->id.')', 'danger' => true] : null,
                                                ]" />
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($booksOut->hasPages())
                        <div class="border-t border-line-soft pt-5">{{ $booksOut->links() }}</div>
                    @endif
                @endif
            </div>
        </x-card>
    @endif

    {{-- ===================================================== confirms --}}
    @if ($returnIssue)
        {{-- Take back: who has it, how late, and how the book came back. --}}
        @php
            $holder = $returnIssue->member;
            $holderPerson = $holder?->isStudent() ? $holder->student : $holder?->staff;
            $holderInFees = (bool) $holder?->isStudent();
            $price = $returnIssue->copy->book?->price;
            $bookName = ['title' => $returnIssue->copy->book?->title ?? '—', 'name' => $holder?->name() ?? '—'];
            $canReturn = Gate::allows('library.counter:edit');
            $bad = $condition !== 'ok';
        @endphp
        <x-confirm
            wide
            dusk="return-panel"
            :title="match ($condition) {
                'lost' => __('Mark :no lost?', ['no' => $returnIssue->copy->accession_no]),
                'damaged' => __('Mark :no damaged?', ['no' => $returnIssue->copy->accession_no]),
                default => __('Take back this book?'),
            }"
            :body="match ($condition) {
                'lost' => __('“:title” is marked lost. It comes off :name’s list and off the shelf. It cannot be given again until it is found and put back on the shelf on the Books page.', $bookName),
                'damaged' => __('“:title” is taken back from :name and kept off the shelf as damaged. Put it back on the shelf on the Books page once it is repaired.', $bookName),
                default => __('“:title” comes back from :name and goes on the shelf.', $bookName),
            }"
            :confirm="match ($condition) { 'lost' => __('Mark lost'), 'damaged' => __('Mark damaged'), default => __('Take back') }"
            :variant="$bad ? 'danger' : 'primary'"
            :action="$canReturn ? 'takeBack' : null"
            cancel="closeReturn"
        >
            {{-- The last button takes the focus, so scan + Enter takes the book back. --}}
            <div
                class="mt-5 flex flex-col gap-5"
                x-data
                x-init="$nextTick(() => [...$el.closest('[role=alertdialog]').querySelectorAll('button')].pop()?.focus())"
                {{-- Escape closes an open calendar first. --}}
                x-on:keydown.escape.window="if (! $el.querySelector('[aria-haspopup=dialog][aria-expanded=true]')) $wire.closeReturn()"
            >
                {{-- Who has it, and which copy. --}}
                <div class="flex items-center gap-4 border-t border-line-soft pt-5">
                    @if ($holderPerson)
                        <x-person-photo :person="$holderPerson" size="sm" />
                    @endif
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-ink">{{ $holder?->name() }}@if ($holderInFees && $holderPerson)<x-rte-badge :student="$holderPerson" class="ml-1" />@endif</p>
                        <p class="t-num text-sm text-ink-muted">{{ $holder?->memberId() }} · {{ $holderInFees ? ($holderPerson?->currentEnrollment?->classLabel() ?? '—') : __('Staff') }}</p>
                    </div>
                    <div class="hidden shrink-0 text-right sm:block">
                        <p class="t-overline text-ink-muted">{{ __('Book number') }}</p>
                        <p class="t-num pt-1 text-body text-ink">{{ $returnIssue->copy->accession_no }}</p>
                    </div>
                </div>

                {{-- The dates in one line, each value on the line of the date field. --}}
                <div @class(['grid grid-cols-2 gap-x-6 gap-y-4 border-y border-line-soft py-4', 'sm:grid-cols-[1fr_1fr_1.4fr_1fr]' => $canReturn, 'sm:grid-cols-3' => ! $canReturn])>
                    <div class="flex flex-col gap-2">
                        <p class="t-overline text-ink-muted">{{ __('Given on') }}</p>
                        <p class="t-num flex items-center text-body text-ink sm:h-10">{{ $day($returnIssue->issued_at) }}</p>
                    </div>
                    <div class="flex flex-col gap-2">
                        <p class="t-overline text-ink-muted">{{ __('Return by') }}</p>
                        <p class="t-num flex items-center text-body text-ink sm:h-10">{{ $returnIssue->due_on->format('d/m/Y') }}</p>
                    </div>
                    @if ($canReturn)
                        {{-- The calendar keeps inside the pop-up: its full width on a phone, from the right edge above that. --}}
                        <div class="col-span-2 max-sm:[&_[role=dialog]]:-left-6 max-sm:[&_[role=dialog]]:w-[calc(100%+3rem)] max-sm:[&_[role=dialog]]:max-w-none sm:col-span-1 sm:[&_[role=dialog]]:right-0 sm:[&_[role=dialog]]:left-auto">
                            <x-form.date name="returnedOn" :label="__('Returned on')" :value="$returnedOn" range="past" :min="$returnIssue->issued_at->toDateString()" :earliest-message="__('The book was given on :date. Pick that day or a later one.')" required wire:model.live="returnedOn" />
                        </div>
                    @endif
                    <div class="flex flex-col gap-2">
                        <p class="t-overline text-ink-muted">{{ __('Late') }}</p>
                        <p class="t-num flex items-center text-body sm:h-10 {{ $returnLate > 0 ? 'text-error' : 'text-ink-muted' }}">{{ $returnLate > 0 ? trans_choice('{1}1 day late|[2,*]:count days late', $returnLate, ['count' => $returnLate]) : __('Not late') }}</p>
                    </div>
                    {{-- On a phone the book number sits here, so the name above has the whole line. --}}
                    <div class="flex flex-col gap-2 sm:hidden">
                        <p class="t-overline text-ink-muted">{{ __('Book number') }}</p>
                        <p class="t-num text-body text-ink">{{ $returnIssue->copy->accession_no }}</p>
                    </div>
                    @if ($finePreview)
                        <div class="col-span-full">
                            <p class="t-overline text-ink-muted">{{ __('Late fine') }}</p>
                            <p class="t-num pt-1 text-body text-error">{{ $finePreview }}</p>
                        </div>
                    @endif
                </div>

                @if ($canReturn)
                    <div class="flex flex-col gap-2">
                        <p class="t-overline text-ink-muted" id="condition-label">{{ __('How is the book?') }}</p>
                        <div class="grid grid-cols-3 gap-2" role="radiogroup" aria-labelledby="condition-label">
                            @foreach (['ok' => __('Good'), 'damaged' => __('Damaged'), 'lost' => __('Lost')] as $key => $label)
                                <button type="button" role="radio" aria-checked="{{ $condition === $key ? 'true' : 'false' }}" wire:click="chooseCondition('{{ $key }}')" dusk="condition-{{ $key }}" @class([
                                    't-label h-11 border px-1 transition-colors max-sm:text-sm',
                                    'border-copper bg-surface-tint text-copper-text' => $condition === $key,
                                    'border-line-strong text-ink hover:border-copper hover:bg-surface-tint' => $condition !== $key,
                                ])>{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($bad && $fineEnabled)
                    <div class="flex flex-col gap-3" dusk="condition-fine">
                        <x-form.field
                            name="fineAmount"
                            :label="$condition === 'lost' ? __('Charge for the lost book (₹)') : __('Charge for the damage (₹)')"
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
                                    ? __(':amount will be added to :name’s fees.', ['amount' => \App\Support\Fees\Money::rupees($typed), 'name' => $holder?->name()])
                                    : __(':name must pay :amount in cash. Staff fines are not added to the fees.', ['amount' => \App\Support\Fees\Money::rupees($typed), 'name' => $holder?->name()]) }}
                            @else
                                {{ __('Nothing is charged for the book.') }}
                            @endif
                            @if ($finePreview)
                                {{ __('The late fine is added too: :fine.', ['fine' => $finePreview]) }}
                            @endif
                        </p>
                    </div>
                @endif

                @if ($canReturn)
                    <x-form.textarea name="returnNote" :label="$returnLate > 0 ? __('Note — why is it late? (optional)') : __('Note (optional)')" rows="2" maxlength="255" wire:model="returnNote" :placeholder="$returnLate > 0 ? __('e.g. Was ill last week') : __('e.g. Page 12 is torn')" dusk="return-note" />
                @endif
            </div>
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
