<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Admit cards')"
        :subtitle="__('Pick a class, its section and the exam. Type each subject’s date, time and room, save, then print the students’ admit cards.')"
    />

    <div class="-mx-1 overflow-x-auto px-1">
        <div class="flex min-w-max gap-x-6 border-b border-line" role="tablist" aria-label="{{ __('Admit cards') }}">
            @foreach (['make' => __('Make admit cards'), 'saved' => __('Exam schedules')] as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="openTab('{{ $key }}')" dusk="tab-{{ $key }}" @class([
                    't-label -mb-px border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                    'border-copper text-copper-text' => $tab === $key,
                    'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                ])>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    @if ($tab === 'saved')
        @include('livewire.exams.partials.admit-card-schedules')
    @else
    {{-- Which class, which section, which exam. Class and Section are two
         dropdowns, always (owner): the section waits for the class. --}}
    <section class="u-hover-shadow grid grid-cols-1 gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:grid-cols-2 sm:gap-5 sm:p-5 {{ count($streams) ? 'xl:grid-cols-6' : 'xl:grid-cols-5' }}"
        aria-label="{{ __('Which class and exam') }}">
        <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId"
            :placeholder="__('Choose a class')" :options="$classes" />

        <div wire:key="section-pick-{{ $classId }}">
            <x-form.select name="sectionId" :label="__('Section')" keyed wire:model.live="sectionId"
                :placeholder="! $classId ? __('Pick a class first') : (count($sections) ? __('Choose a section') : __('No sections'))"
                :disabled="! $classId || ! count($sections)" :options="$sections" />
        </div>

        {{-- Stream only where the class has one (XI and XII). --}}
        @if (count($streams))
            <div wire:key="stream-pick-{{ $classId }}-{{ $sectionId }}">
                <x-form.select name="streamId" :label="__('Stream')" keyed wire:model.live="streamId"
                    :placeholder="__('All streams')" :options="$streams" />
            </div>
        @endif

        <div wire:key="exam-pick-{{ $classId }}">
            <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                :placeholder="$classId ? __('Choose an exam') : __('Pick a class first')"
                :disabled="! $classId || ! count($exams)" :options="$exams" />
        </div>

        <x-form.select name="type" :label="__('Subject type')" keyed wire:model.live="type"
            :options="$types" />

        <div wire:key="optional-pick-{{ $classId }}-{{ $examId }}-{{ $type }}-{{ count($optionals) }}">
            <x-form.select name="optionalId" :label="__('Optional subject')" keyed wire:model.live="optionalId"
                :placeholder="! $ready || count($optionals) ? __('All students') : __('No optional subject')"
                :disabled="! count($optionals)" :options="$optionals" />
        </div>
    </section>

    {{-- Whether this class's parents see the exam's card on the app. The
         status is for everybody who opens the page; Show / Hide only with
         "Show admit cards to parents". Status always in words, not colour alone. --}}
    @if ($shownExam)
        <section class="flex flex-col gap-4 border border-line bg-surface-raised p-4 sm:p-5 lg:flex-row lg:items-center lg:justify-between"
            aria-label="{{ __('Admit cards on the parents’ app') }}" wire:key="release-{{ $classId }}-{{ $shownExam->id }}">
            <div class="flex min-w-0 flex-col gap-1">
                <span class="t-label text-sm text-ink-muted">{{ __('Parents’ app') }}</span>
                @if ($release)
                    <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-body text-ink">
                        <span class="inline-flex items-center gap-2 border-l-[3px] border-l-success bg-success-fill px-2 py-0.5 text-sm text-success">{{ __('Parents can see it') }}</span>
                        <span class="text-sm text-ink-muted">{{ __('since :when', ['when' => $release->released_at->format('j M, g:i a')]) }}</span>
                    </p>
                    <p class="text-sm text-ink-muted">{{ __('Parents of :class see the :exam admit card on the mobile app and can save it as a PDF.', ['class' => $class->name, 'exam' => $shownExam->name]) }}</p>
                @else
                    <p class="flex flex-wrap items-center gap-2 text-body text-ink">
                        <span class="inline-flex items-center gap-2 border-l-[3px] border-l-warning bg-warning-fill px-2 py-0.5 text-sm text-warning">{{ __('Parents can’t see it yet') }}</span>
                    </p>
                    <p class="text-sm text-ink-muted">{{ __('Set the dates, times and rooms first. When you show it, parents of :class get a message and see the card on the mobile app.', ['class' => $class->name]) }}</p>
                @endif
                @if ($allClasses > 1)
                    <p class="t-num text-sm text-ink-muted">{{ __(':shown of :count classes in :exam can see it.', ['shown' => $allShown, 'count' => $allClasses, 'exam' => $shownExam->name]) }}</p>
                @endif
            </div>

            @can('exams.admit-cards.release')
                <div class="flex shrink-0 flex-col gap-3 sm:flex-row">
                    @if ($release)
                        <x-button variant="ghost-danger" wire:click="ask('hide')">{{ __('Hide from parents') }}</x-button>
                    @else
                        <x-button variant="copper" wire:click="ask('show')">{{ __('Show to parents') }}</x-button>
                    @endif
                    @if ($allClasses > 1 && $allShown < $allClasses)
                        <x-button variant="ghost" wire:click="ask('show-all')">{{ __('Show to parents for all classes') }}</x-button>
                    @endif
                </div>
            @endcan
        </section>

        @if ($confirming === 'show')
            <x-confirm
                :title="__('Show admit cards to parents?')"
                :body="__('Parents of every student in :class will see the :exam admit card on the mobile app, and get a message about it.', ['class' => $class->name, 'exam' => $shownExam->name])"
                :confirm="__('Show to parents')"
                action="confirmRelease"
                cancel="cancelConfirm"
                variant="primary"
            />
        @elseif ($confirming === 'hide')
            <x-confirm
                :title="__('Hide admit cards from parents?')"
                :body="__('Parents of :class will no longer see the :exam admit card on the mobile app. Nobody gets a message.', ['class' => $class->name, 'exam' => $shownExam->name])"
                :confirm="__('Hide from parents')"
                action="confirmRelease"
                cancel="cancelConfirm"
            />
        @elseif ($confirming === 'show-all')
            <x-confirm
                :title="__('Show admit cards to parents of all classes?')"
                :body="__('Parents in all :count classes that sit :exam will see its admit card on the mobile app, and get a message about it. Classes that can already see it are left as they are.', ['count' => $allClasses, 'exam' => $shownExam->name])"
                :confirm="__('Show for all classes')"
                action="confirmRelease"
                cancel="cancelConfirm"
                variant="primary"
            />
        @endif
    @endif

    @if (! $classId)
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Choose a class to begin. Its exams and sections come next.') }}</p>
        </div>
    @elseif (! count($exams))
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('This class has no exam with subjects yet. Set them up on Exams.') }}</p>
            @can('exams.setup')
                <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>
    @elseif ($needsSection)
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __(':class has sections. Choose one - each section has its own rooms and cards.', ['class' => $class->name]) }}</p>
        </div>
    @elseif (! $examId)
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Choose the exam to type its dates and print its cards.') }}</p>
        </div>
    @elseif ($ready)
        {{-- A row a subject: this section's (or stream's) own date, times
             and room (owner, 2026-12-21). --}}
        <x-card :lift="false" tone="raised" accent="copper" :title="__('Date, time and room')">
            <form wire:submit="save" class="flex flex-col gap-5">
                <p class="-mt-2 text-sm leading-6 text-ink-muted">
                    @if ($sectionName)
                        {{ __('Date, time and room are saved for :class section :section only. Other sections keep their own.', ['class' => $class->name, 'section' => $sectionName]) }}
                    @else
                        {{ __('Date, time and room are saved for :class.', ['class' => $class->name]) }}
                    @endif
                    {{ __('Only ticked subjects print on the admit card and show on the parents’ app. An optional subject shows only for the students who take it.') }}
                </p>

                {{-- One start and end time copied into every subject's row (owner,
                     2026-12-07); saved with the rest by Save exam schedule. --}}
                @if ($schedule->isNotEmpty())
                    <div class="flex flex-col gap-3 border border-line-soft bg-surface-sunk px-4 py-4 sm:flex-row sm:flex-wrap sm:items-end" data-guide="all-times">
                        <p class="t-overline w-full text-ink-muted">{{ __('Same time for every subject') }}</p>
                        <div class="sm:w-44">
                            <x-form.time name="allStartsAt" :label="__('Starts')" wire:model="allStartsAt" dusk="all-starts" />
                        </div>
                        <div class="sm:w-44">
                            <x-form.time name="allEndsAt" :label="__('Ends')" wire:model="allEndsAt" dusk="all-ends" />
                        </div>
                        <x-button type="button" variant="ghost" wire:click="applyTimesToAll" wire:loading.attr="disabled" wire:target="applyTimesToAll" dusk="apply-times">
                            {{ __('Apply to all subjects') }}
                        </x-button>
                    </div>
                @endif

                {{-- Visible on desktop, where the popover of a date must not be
                     clipped; below that the rows are cards and nothing scrolls. --}}
                <div class="-mx-6 overflow-x-auto lg:overflow-visible">
                    <table class="w-full border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="w-12 py-3 pr-1 pl-6">
                                    @php($allTicked = $schedule->isNotEmpty() && $schedule->every(fn ($p) => in_array((string) $p['subject_id'], array_map('strval', $ticked), true)))
                                    <input type="checkbox" class="h-4 w-4 accent-copper" aria-label="{{ __('Tick every subject') }}" @checked($allTicked)
                                        wire:key="all-{{ $allTicked ? 1 : 0 }}" wire:click="tickAll($event.target.checked)" dusk="tick-all">
                                </th>
                                <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                <th class="t-overline w-48 px-3 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline w-36 px-3 py-3 font-medium text-ink-muted">{{ __('Starts') }}</th>
                                <th class="t-overline w-36 px-3 py-3 font-medium text-ink-muted">{{ __('Ends') }}</th>
                                <th class="t-overline w-48 py-3 pr-6 pl-3 font-medium text-ink-muted">{{ __('Room') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($schedule as $paper)
                                @php($id = $paper['paper_id'])
                                <tr wire:key="paper-{{ $loadedFor }}-{{ $id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="py-3 pr-1 pl-6 align-top" data-label="{{ __('On the admit card') }}">
                                        <input type="checkbox" class="mt-1 h-4 w-4 accent-copper" value="{{ $paper['subject_id'] }}" wire:model.live="ticked"
                                            aria-label="{{ __('Print :subject on the admit card', ['subject' => $paper['subject']]) }}" dusk="tick-{{ $paper['subject_id'] }}">
                                    </td>
                                    <td class="px-3 py-3 align-top" data-cell="identity">
                                        <span class="flex flex-wrap items-center gap-2 font-medium text-ink">{{ $paper['subject'] }}
                                            @if ($paper['optional'])
                                                <span class="t-overline bg-copper px-1.5 py-0.5 whitespace-nowrap text-ink-invert">{{ __('Optional') }}</span>
                                            @endif
                                        </span>
                                        @if ($paper['tag'])
                                            <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">{{ $paper['tag'] }}</span>
                                        @endif
                                        @error("rows.{$id}")
                                            <span class="mt-1 block text-sm leading-5 text-error" role="alert">{{ $message }}</span>
                                        @enderror
                                    </td>
                                    <td class="px-3 py-3 align-top" data-label="{{ __('Date') }}">
                                        <x-form.date name="rows.{{ $id }}.exam_on" :label="__('Date of :subject', ['subject' => $paper['subject']])" hideLabel
                                            :value="$rows[$id]['exam_on'] ?? null" wire:model="rows.{{ $id }}.exam_on" />
                                    </td>
                                    <td class="px-3 py-3 align-top" data-label="{{ __('Starts') }}">
                                        <x-form.time name="rows.{{ $id }}.starts_at" :label="__(':subject starts at', ['subject' => $paper['subject']])" hideLabel
                                            wire:model="rows.{{ $id }}.starts_at" />
                                    </td>
                                    <td class="px-3 py-3 align-top" data-label="{{ __('Ends') }}">
                                        <x-form.time name="rows.{{ $id }}.ends_at" :label="__(':subject ends at', ['subject' => $paper['subject']])" hideLabel
                                            wire:model="rows.{{ $id }}.ends_at" />
                                    </td>
                                    <td class="py-3 pr-6 pl-3 align-top" data-label="{{ __('Room') }}">
                                        <x-form.field name="rows.{{ $id }}.room" :label="__('Room for :subject', ['subject' => $paper['subject']])" hideLabel
                                            maxlength="60" list="admit-card-rooms" autocomplete="off"
                                            wire:model.blur="rows.{{ $id }}.room" />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($schedule->isEmpty())
                    <p class="text-body text-ink-muted">{{ __('No subject of this type in this exam.') }}</p>
                @endif
                @error('ticked')
                    <p class="text-sm text-error" role="alert">{{ $message }}</p>
                @enderror

                @if (count($rooms))
                    <datalist id="admit-card-rooms">
                        @foreach ($rooms as $room)
                            <option value="{{ $room }}"></option>
                        @endforeach
                    </datalist>
                @endif

                <div class="flex flex-col gap-3 border-t border-line-soft pt-4 sm:flex-row sm:items-center sm:justify-between">
                    <p @class(['text-sm', 'text-warning' => $dirty, 'text-ink-muted' => ! $dirty])>
                        {{ $dirty ? __('Not saved yet - the cards print what is saved.') : ($isSaved ? __('Everything here is saved.') : __('Save to keep this under Exam schedules.')) }}
                    </p>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save exam schedule') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                    </x-button>
                </div>
            </form>
        </x-card>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:items-start lg:gap-x-(--gutter)">
            {{-- What the exam's cards say besides the schedule (owner,
                 2026-12-04, as in the old ERP): the exam name and the
                 numbered instructions - for every class of the exam. --}}
            {{-- Above the student list, across the 12 columns: the exam's wording in 8, the school's choices in 4. --}}
            <x-card :lift="false" tone="raised" accent="amber" :title="__('On the card')" class="min-w-0 lg:col-span-12">
                <p class="-mt-2 mb-5 text-sm leading-6 text-ink-muted">{{ __('Printed on every :exam admit card, for every class.', ['exam' => $shownExam->name]) }}</p>
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">
                <div class="flex min-w-0 flex-col gap-5 lg:col-span-8">

                    @if ($canWord)
                        <x-form.field name="cardTitle" :label="__('Exam name on the card')" maxlength="100"
                            :helper="__('Leave it empty to print no exam name.')"
                            wire:model.live.debounce.400ms="cardTitle" dusk="card-title" />

                        <x-form.textarea name="cardInstructions" :label="__('Instructions')" rows="7"
                            :helper="__('One numbered point on each line, at most :max. Press Enter for the next number.', ['max' => $maxInstructions])"
                            x-data
                            x-on:keydown.enter.prevent="
                                const at = $el.selectionStart;
                                const next = ($el.value.slice(0, at).match(/^\s*\d+[.)]/gm) || []).length + 1;
                                $el.value = $el.value.slice(0, at) + '\n' + next + '. ' + $el.value.slice($el.selectionEnd);
                                $el.selectionStart = $el.selectionEnd = at + String(next).length + 3;
                                $el.dispatchEvent(new Event('input'));
                            "
                            x-on:blur="$wire.numberInstructions()"
                            wire:model.live.debounce.400ms="cardInstructions" dusk="card-instructions" />
                        @error('cardInstructions')
                            <p class="-mt-3 text-sm text-error" role="alert">{{ $message }}</p>
                        @enderror

                        <div class="flex flex-wrap items-center gap-3">
                            <x-button wire:click="saveWording" wire:loading.attr="disabled" wire:target="saveWording" dusk="save-wording">
                                <span wire:loading.remove wire:target="saveWording">{{ __('Save') }}</span>
                                <span wire:loading wire:target="saveWording">{{ __('Saving…') }}</span>
                            </x-button>
                            @if ($wordingSaved)
                                <x-button variant="ghost" wire:click="askResetWording" dusk="reset-wording">{{ __('Back to usual wording') }}</x-button>
                            @endif
                        </div>
                        <p @class(['text-sm', 'text-warning' => $wordingDirty, 'text-ink-muted' => ! $wordingDirty])>
                            {{ $wordingDirty ? __('Not saved yet - the cards print what is saved.') : ($wordingSaved ? __('Saved.') : __('This is the usual wording. Change it and save if you need to.')) }}
                        </p>
                    @else
                        <div class="flex flex-col gap-1">
                            <span class="t-overline text-ink-muted">{{ __('Exam name on the card') }}</span>
                            <span class="text-body text-ink">{{ filled($cardTitle) ? $cardTitle : __('No exam name') }}</span>
                        </div>
                        <div class="flex flex-col gap-1">
                            <span class="t-overline text-ink-muted">{{ __('Instructions') }}</span>
                            <ol class="list-decimal pl-5 text-sm leading-6 text-ink-soft">
                                @foreach (\App\Services\AdmitCardService::instructionLines($cardInstructions) as $point)
                                    <li>{{ $point }}</li>
                                @endforeach
                            </ol>
                        </div>
                    @endif
                </div>

                    {{-- The same for every exam of the school (owner, 2026-12-06). --}}
                    <div class="flex min-w-0 flex-col gap-4 border-t border-line-soft pt-4 lg:col-span-4 lg:border-t-0 lg:border-l lg:pt-0 lg:pl-(--gutter)">
                        <span class="t-overline text-ink-muted">{{ __('For every exam') }}</span>

                        <label class="flex items-center gap-3 text-body text-ink">
                            <input type="checkbox" class="h-4 w-4 accent-copper" wire:model.live="showAdmissionNo"
                                @disabled(! $canWord) dusk="show-admission-no">
                            {{ __('Print the admission no. on the card') }}
                        </label>

                        {{-- Signature lines (owner, 2026-12-07): the ones ticked print, left
                             to right, sharing the width; the principal's always prints. --}}
                        <div class="flex flex-col gap-3">
                            <span class="t-overline text-ink-muted">{{ __('Signatures on the card') }}</span>
                            @foreach (['student' => __('Student’s signature'), 'class_teacher' => __('Class teacher'), 'accounts' => __('Accounts')] as $line => $label)
                                <label class="flex items-center gap-3 text-body text-ink">
                                    <input type="checkbox" class="h-4 w-4 accent-copper" wire:model.live="signs.{{ $line }}"
                                        @disabled(! $canWord) dusk="sign-{{ $line }}">
                                    {{ $label }}
                                </label>
                            @endforeach
                            <label class="flex items-center gap-3 text-body text-ink-muted">
                                <input type="checkbox" class="h-4 w-4 accent-copper" checked disabled>
                                {{ __('Principal - always printed') }}
                            </label>
                            <p class="text-sm text-ink-muted">{{ __('Untick a line to leave it off. The others move up and share the width.') }}</p>
                        </div>

                        <div class="flex flex-col gap-3">
                            <span class="t-overline text-ink-muted">{{ __('Principal’s signature') }}</span>
                            @if ($principalSignature)
                                {{-- A short, fixed box: the signature fits inside it, as small as it prints. --}}
                                <div class="flex h-20 w-full items-center justify-center border border-line-soft bg-white p-2">
                                    <img src="{{ $principalSignature }}" alt="{{ __('Principal’s signature') }}"
                                        class="max-h-full max-w-full object-contain" dusk="principal-signature">
                                </div>
                            @else
                                <p class="text-sm text-ink-muted">{{ __('None yet - the Principal line prints empty, to sign by hand.') }}</p>
                            @endif
                            @if ($canWord)
                                <div class="flex flex-wrap items-center gap-3">
                                    <input type="file" accept="image/png,.png" wire:model="signatureFile" dusk="signature-file"
                                        class="min-w-0 flex-1 text-sm text-ink-soft file:mr-3 file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-1.5 file:text-sm file:text-ink">
                                    @if ($principalSignature)
                                        <x-button variant="ghost-danger" size="sm" class="shrink-0" wire:click="removeSignature" dusk="remove-signature">{{ __('Remove') }}</x-button>
                                    @endif
                                </div>
                                <p class="text-sm text-ink-muted" wire:loading.remove wire:target="signatureFile">{{ __('PNG only. It prints above the Principal line on every admit card.') }}</p>
                                <p class="text-sm text-ink-muted" wire:loading wire:target="signatureFile">{{ __('Uploading…') }}</p>
                                @error('signatureFile')
                                    <p class="text-sm text-error" role="alert">{{ $message }}</p>
                                @enderror
                            @endif
                        </div>
                    </div>
                </div>
            </x-card>

            {{-- Who gets a card. Tick some to print only theirs; none ticked prints everybody. --}}
            <x-card :lift="false" tone="raised" accent="stone" :title="__('Students')" class="min-w-0 lg:col-span-12">
                <div class="flex flex-col gap-4">
                    <p class="-mt-2 text-body text-ink-soft">
                        <span class="t-num text-heading text-ink">{{ $roster->count() }}</span>
                        {{ trans_choice('{0}students|{1}student|[2,*]students', $roster->count()) }}
                        · {{ $class->name }}@if ($sectionName) {{ $sectionName }}@endif
                        @if (count($defaulters))
                            @php($owing = $roster->filter(fn ($s) => isset($defaulters[$s->id]))->count())
                            @if ($owing)
                                · <span class="text-warning">{{ trans_choice('{1}1 with fees overdue|[2,*]:count with fees overdue', $owing, ['count' => $owing]) }}</span>
                            @endif
                        @endif
                    </p>

                    @if ($undated > 0)
                        <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm text-warning">
                            {{ trans_choice('{1}1 subject has no date yet - its cards will show it blank.|[2,*]:count subjects have no date yet - their cards will show it blank.', $undated, ['count' => $undated]) }}
                        </p>
                    @endif

                    @if ($roster->isEmpty())
                        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-sunk px-5 py-8">
                            <p class="text-body text-ink-muted">{{ $optionalId ? __('No student here takes this optional subject. Assign it on Optional subjects.') : ($streamId ? __('No student of this stream in this class and section.') : __('No students on the roll of this class and section this session.')) }}</p>
                        </div>
                    @else
                        {{-- How the PDF lays the cards out, and printing. --}}
                        <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                            <div class="sm:w-64">
                                <x-form.select name="layout" :label="__('Cards on a page')" keyed search-threshold="0"
                                    wire:model.live="layout" :options="$layouts" dusk="card-layout" />
                            </div>
                            @php($chosenCount = count($chosen))
                            <x-button :href="route('exams.admit-cards.print', $chosenCount ? [...$printQuery, 'students' => implode(',', $chosen)] : $printQuery)" target="_blank" dusk="print-cards">
                                {{ $chosenCount ? trans_choice('{1}Print 1 ticked card|[2,*]Print :count ticked cards', $chosenCount, ['count' => $chosenCount]) : __('Print all admit cards') }} ↗
                            </x-button>
                        </div>

                        <ul class="flex flex-col divide-y divide-line-soft border-y border-line-soft">
                            <li class="flex items-center gap-3 bg-surface-sunk py-2">
                                @php($allChosen = $chosenCount > 0 && $chosenCount === $roster->count())
                                <input type="checkbox" class="ml-2 h-4 w-4 accent-copper" @checked($allChosen)
                                    wire:key="choose-all-{{ $allChosen ? 1 : 0 }}" wire:click="chooseAll($event.target.checked)"
                                    aria-label="{{ __('Tick every student') }}" dusk="choose-all">
                                <span class="t-overline text-ink-muted">{{ $chosenCount ? trans_choice('{1}1 ticked|[2,*]:count ticked', $chosenCount, ['count' => $chosenCount]) : __('Tick students to print only theirs') }}</span>
                            </li>
                            @foreach ($roster as $student)
                                <li class="flex items-center gap-3 py-2" wire:key="student-{{ $student->id }}">
                                    <input type="checkbox" class="ml-2 h-4 w-4 shrink-0 accent-copper" value="{{ $student->id }}" wire:model.live="chosen"
                                        aria-label="{{ __('Print the admit card of :name', ['name' => $student->fullName()]) }}" dusk="choose-{{ $student->id }}">
                                    <span class="t-num w-10 shrink-0 text-right text-sm text-ink-muted">{{ $student->currentEnrollment?->roll_no ?? '—' }}</span>
                                    <x-person-photo :person="$student" size="xs" />
                                    <span class="min-w-0 flex-1">
                                        <span class="flex min-w-0 flex-wrap items-center gap-x-1"><span class="truncate text-ink">{{ $student->fullName() }}</span><x-rte-badge :student="$student" class="shrink-0" />
                                            @if (isset($defaulters[$student->id]))
                                                <span class="t-overline shrink-0 border-l-[3px] border-l-warning bg-warning-fill px-1.5 py-0.5 text-warning" dusk="fee-overdue-{{ $student->id }}">{{ __('Fees overdue') }}</span>
                                            @endif
                                        </span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $student->admission_no }}</span>
                                    </span>
                                    <a href="{{ route('exams.admit-cards.print', [...$printQuery, 'student' => $student->id]) }}" target="_blank"
                                        class="t-label shrink-0 text-sm text-copper-text hover:text-copper"
                                        aria-label="{{ __('Print the admit card of :name', ['name' => $student->fullName()]) }}">{{ __('Print') }} ↗</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </x-card>
        </div>

        @if ($resettingWording)
            <x-confirm
                :title="__('Back to the usual wording?')"
                :body="__('The :exam admit cards will print the exam’s own name and the usual instructions again, for every class.', ['exam' => $shownExam->name])"
                :confirm="__('Use usual wording')"
                action="confirmResetWording"
                cancel="cancelResetWording"
                variant="primary"
            />
        @endif
    @endif
    @endif
</div>
