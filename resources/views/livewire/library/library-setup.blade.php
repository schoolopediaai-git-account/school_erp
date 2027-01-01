{{--
 | Library setup (L-06).
 |
 | The school's libraries as cards; one drawer to add or change a library -
 | its name, book number prefix, classes, librarians and lending rules.
 | Nothing here talks about "Primary" or "Senior": a school with one library
 | sees one card called whatever it named it.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Library setup')"
        :subtitle="__('Your libraries: which classes use each one, who looks after it, and how many books a person can take and for how long.')"
    >
        <x-slot:actions>
            @can('library.setup:add')
                @if ($libraries->isNotEmpty())
                    <x-button size="sm" wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding" dusk="add-library">{{ __('Add library') }}</x-button>
                @endif
            @endcan
        </x-slot:actions>
    </x-page-header>

    @if ($unassigned->isNotEmpty())
        {{-- Students of these classes cannot borrow anything until a library has them. --}}
        <div class="flex flex-col gap-2 border-l-[3px] border-l-amber bg-amber-fill px-5 py-4" role="status">
            <p class="t-overline text-copper-text">{{ __('Not in any library') }}</p>
            <p class="text-body leading-6 text-ink">
                {{ trans_choice('{1}:classes is not in any library, so its students cannot take books.|[2,*]:classes are not in any library, so their students cannot take books.', $unassigned->count(), ['classes' => $unassigned->pluck('name')->implode(', ')]) }}
            </p>
        </div>
    @endif

    @if ($libraries->isEmpty())
        <x-card :title="__('No library yet')" tone="raised" accent="stone" :lift="false">
            <div class="flex flex-col items-start gap-6">
                <ol class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                    <li class="flex gap-3"><span class="t-num text-copper-text">1</span><span>{{ __('Add the library. Give it a name, choose its classes and its librarian.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">2</span><span>{{ __('Add the books, one by one or from Excel.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">3</span><span>{{ __('Students of those classes can take books at once. Give books at the Counter.') }}</span></li>
                </ol>
                @can('library.setup:add')
                    <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding" dusk="add-first-library">{{ __('Add the library') }}</x-button>
                @else
                    <p class="text-body text-ink-muted">{{ __('Ask the admin to set the library up.') }}</p>
                @endcan
            </div>
        </x-card>
    @else
        <div class="grid grid-cols-1 gap-(--gutter) xl:grid-cols-2">
            @foreach ($libraries as $library)
                <x-card wire:key="library-{{ $library->id }}" :title="$library->name" tone="raised" :accent="$library->is_active ? 'copper' : 'stone'">
                    <x-slot:action>
                        <span class="t-num text-sm text-ink-muted" title="{{ __('Book numbers start with this short code') }}">{{ $library->code }}-0001</span>
                    </x-slot:action>

                    <div class="flex flex-col gap-5">
                        @unless ($library->is_active)
                            <p><span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Not in use') }}</span></p>
                        @endunless

                        <div class="flex flex-col gap-2">
                            <p class="t-overline text-ink-muted">{{ __('Classes') }}</p>
                            @if ($library->classes->isEmpty())
                                <p class="text-body text-ink-muted">{{ __('No classes yet') }}</p>
                            @else
                                <ul class="flex flex-wrap gap-2">
                                    @foreach ($library->classes as $class)
                                        <li class="t-num border border-line px-2 py-0.5 text-sm text-ink">{{ $class->name }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>

                        <div class="flex flex-col gap-1">
                            <p class="t-overline text-ink-muted">{{ trans_choice('{1}Librarian|[0,*]Librarians', $library->librarians->count()) }}</p>
                            <p class="text-body text-ink">
                                {{ $library->librarians->map->fullName()->implode(', ') ?: __('Nobody yet. Only the admin can use it.') }}
                            </p>
                        </div>

                        <dl class="grid grid-cols-2 gap-x-6 gap-y-3 border-t border-line-soft pt-4 sm:grid-cols-4">
                            <div>
                                <dt class="t-overline text-ink-muted">{{ __('Keep for') }}</dt>
                                <dd class="t-num pt-1 text-body text-ink">{{ trans_choice('{1}1 day|[2,*]:count days', $library->loan_days, ['count' => $library->loan_days]) }}</dd>
                            </div>
                            <div>
                                <dt class="t-overline text-ink-muted">{{ __('Student') }}</dt>
                                <dd class="t-num pt-1 text-body text-ink">{{ trans_choice('{1}1 book|[2,*]:count books', $library->max_books_student, ['count' => $library->max_books_student]) }}</dd>
                            </div>
                            <div>
                                <dt class="t-overline text-ink-muted">{{ __('Staff') }}</dt>
                                <dd class="t-num pt-1 text-body text-ink">{{ $library->staff_allowed ? trans_choice('{1}1 book|[2,*]:count books', $library->max_books_staff, ['count' => $library->max_books_staff]) : __('Staff cannot take books') }}</dd>
                            </div>
                            <div>
                                <dt class="t-overline text-ink-muted">{{ __('Books') }}</dt>
                                <dd class="t-num pt-1 text-body text-ink">{{ $library->books_count }}</dd>
                            </div>
                        </dl>

                        <p class="text-sm leading-6 text-ink-muted">
                            {{ collect([
                                $library->auto_membership ? __('Every student of these classes can take books.') : __('Members are added on the Members page.'),
                                __('A book is very late after :count days.', ['count' => $library->due_alert_days]),
                                $library->block_when_overdue ? __('No new book is given while one is late.') : null,
                                $library->fine_enabled ? __('Late fine ₹:amount a day.', ['amount' => $library->fine_per_day]) : null,
                            ])->filter()->implode(' ') }}
                        </p>

                        <div class="flex flex-wrap gap-3 border-t border-line-soft pt-4">
                            @can('library.setup:edit')
                                <x-button size="sm" variant="ghost" wire:click="edit({{ $library->id }})" wire:loading.attr="disabled" wire:target="edit({{ $library->id }})" dusk="edit-library-{{ $library->id }}">{{ __('Edit') }}</x-button>
                            @endcan
                            @can('library.setup:delete')
                                <x-button size="sm" variant="ghost-danger" wire:click="$set('confirmingRemove', {{ $library->id }})">{{ __('Remove') }}</x-button>
                            @endcan
                        </div>
                    </div>
                </x-card>
            @endforeach
        </div>
    @endif

    {{-- =============================================================== drawer --}}
    @if ($showForm)
        <x-drawer wire:key="library-drawer" close="resetForm" :label="$editingId ? __('Edit library') : __('Add library')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Library') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit :name', ['name' => $form['name']]) : __('Add library') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="library-form" class="flex flex-col gap-10">
                <x-fieldset :title="__('Name')" :columns="2">
                    <x-form.field name="form.name" :label="__('Library name')" :helper="__('Any name, like Main Library')" wire:model="form.name" required autofocus />
                    <x-form.field name="form.code" :label="__('Short code')" :helper="__('Used at the start of book numbers. Letters or numbers: P gives P-0001, P-0002 and so on.')" wire:model="form.code" required maxlength="10" />
                    <x-form.checkbox name="form.is_active" :label="__('In use')" :helper="__('Untick to stop using this library. Its books and records are kept.')" wire:model="form.is_active" />
                </x-fieldset>

                <x-fieldset :title="__('Classes')" :note="__('Students of these classes take books from this library. A class can be in only one library.')" :columns="1">
                    @if ($classes->isEmpty())
                        <p class="text-body text-ink-muted">{{ __('There are no classes yet. Add them on the Classes page first.') }}</p>
                    @else
                        <div class="flex flex-col gap-4">
                            <div>
                                <x-button size="sm" variant="ghost" wire:click="tickFreeClasses" wire:loading.attr="disabled" wire:target="tickFreeClasses">{{ __('Tick all classes not in a library') }}</x-button>
                            </div>
                            <div class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                                @foreach ($classes as $class)
                                    @php $owner = $owners[$class->id] ?? null; $taken = $owner && $owner->id !== $editingId; @endphp
                                    <label wire:key="class-{{ $class->id }}" @class([
                                        'flex items-start gap-3 text-body leading-6',
                                        'text-ink' => ! $taken,
                                        'cursor-not-allowed text-ink-muted' => $taken,
                                    ])>
                                        <input type="checkbox" value="{{ $class->id }}" wire:model="classIds" @disabled($taken) class="mt-1 h-4 w-4 shrink-0 accent-copper" />
                                        <span>
                                            {{ $class->name }}
                                            @if ($taken)
                                                <span class="block font-mono text-sm leading-4 tracking-[0.06em]">{{ __('In :library', ['library' => $owner->name]) }}</span>
                                            @endif
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error('classIds')
                                <p class="font-mono text-sm leading-5 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                </x-fieldset>

                <x-fieldset :title="__('Librarians')" :note="__('They see only this library. If one person looks after two libraries, tick them in both.')" :columns="1">
                    @if ($staff->isEmpty())
                        <p class="text-body text-ink-muted">{{ __('There are no staff yet. Add them on the Staff directory page first.') }}</p>
                    @else
                        <div class="flex flex-col gap-4" x-data="{ q: '' }">
                            <div class="w-full lg:max-w-sm">
                                <label for="librarian-search" class="t-overline text-ink-muted">{{ __('Find a staff member') }}</label>
                                <input id="librarian-search" type="search" x-model="q" class="u-input mt-2" placeholder="{{ __('Name or employee code') }}" autocomplete="off" />
                            </div>
                            <div class="grid max-h-72 grid-cols-1 gap-x-6 gap-y-3 overflow-y-auto border border-line-soft p-4 sm:grid-cols-2 lg:grid-cols-3">
                                @foreach ($staff as $person)
                                    <label wire:key="staff-{{ $person->id }}"
                                        x-show="q === '' || {{ Js::from(mb_strtolower($person->fullName().' '.$person->employee_code)) }}.includes(q.toLowerCase())"
                                        class="flex items-start gap-3 text-body leading-6 text-ink">
                                        <input type="checkbox" value="{{ $person->id }}" wire:model="staffIds" class="mt-1 h-4 w-4 shrink-0 accent-copper" />
                                        <span class="min-w-0">
                                            {{ $person->fullName() }}
                                            <span class="block font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $person->employee_code }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </x-fieldset>

                <x-fieldset :title="__('Rules for taking books')" :columns="2">
                    <x-form.field name="form.loan_days" :label="__('Days a book can be kept')" inputmode="numeric" wire:model="form.loan_days" required />
                    <x-form.field name="form.max_books_student" :label="__('Books a student can take at one time')" inputmode="numeric" wire:model="form.max_books_student" required />
                    <x-form.field name="form.max_books_staff" :label="__('Books a staff member can take at one time')" inputmode="numeric" wire:model="form.max_books_staff" required />
                    <x-form.field name="form.due_alert_days" :label="__('Mark a book very late after (days)')" inputmode="numeric" :helper="__('After this many days, the book shows in red and the librarian is told')" wire:model="form.due_alert_days" required />
                    <x-form.field name="form.max_renewals" :label="__('How many times a book can be given more days')" inputmode="numeric" :helper="__('Type 0 for never')" wire:model="form.max_renewals" required />
                </x-fieldset>

                <x-fieldset :title="__('Who can take books')" :columns="1">
                    <x-form.checkbox name="form.auto_membership" :label="__('Every student of these classes can take books (no sign-up needed)')" :helper="__('If unticked, add students and staff on the Members page with Add member.')" wire:model="form.auto_membership" />
                    <x-form.checkbox name="form.staff_allowed" :label="__('Staff can take books too')" :helper="__('All staff when the box above is ticked. Otherwise only the staff added on the Members page.')" wire:model="form.staff_allowed" />
                    <x-form.checkbox name="form.block_when_overdue" :label="__('Don’t give a new book while one is late')" :helper="__('If unticked, the Counter only shows a warning.')" wire:model="form.block_when_overdue" />
                </x-fieldset>

                <x-fieldset :title="__('Late fine')" :note="__('The fine is charged when a late book comes back, or when a book is lost. For students it is added to their fees. Staff pay in cash.')" :columns="2">
                    <div class="sm:col-span-2">
                        <x-form.checkbox name="form.fine_enabled" :label="__('Charge a fine when a book is late')" wire:model.live="form.fine_enabled" />
                    </div>
                    @if ($form['fine_enabled'])
                        <x-form.field name="form.fine_per_day" :label="__('Late fine per day (₹)')" inputmode="decimal" wire:model="form.fine_per_day" required />
                        <x-form.field name="form.fine_max" :label="__('Most late fine for one book (₹)')" inputmode="decimal" :helper="__('Leave empty for no limit')" wire:model="form.fine_max" />
                    @endif
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="library-form" wire:loading.attr="disabled" wire:target="save" dusk="save-library">
                    <span wire:loading.remove wire:target="save">{{ $editingId ? __('Save changes') : __('Save library') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($confirmingRemove)
        @php $removing = $libraries->firstWhere('id', $confirmingRemove); @endphp
        <x-confirm
            :title="__('Remove :name?', ['name' => $removing?->name])"
            :body="__('Its classes can then be given to another library, and its librarians can no longer open it. You cannot remove a library that still has books. Untick “In use” instead.')"
            :confirm="__('Remove library')"
            action="remove"
            cancel="$set('confirmingRemove', null)"
        />
    @endif
</div>
