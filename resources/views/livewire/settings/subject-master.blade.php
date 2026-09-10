<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Subjects')"
        :subtitle="__('What the school teaches, whether each subject is examined as theory, practical or both, and the marks it takes to pass.')"
    >
        <x-slot:actions>
            @unless ($showForm)
                <x-button wire:click="startAdding">{{ __('Add subject') }}</x-button>
            @endunless
        </x-slot:actions>
    </x-page-header>

    {{-- The second column only opens for the form. Prose beside the table was
         costing it 320px, which the actions column paid for by stacking three
         buttons into three lines on every row. --}}
    <div @class([
        'grid grid-cols-1 gap-10',
        'xl:grid-cols-[minmax(0,1fr)_20rem] xl:gap-10' => $showForm,
    ])>

        <section class="flex flex-col gap-6">
            @if ($subjects->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    <p class="max-w-xl text-[17px] leading-7 text-ink-soft">
                        {{ __('No subjects yet. Add the ones the school teaches, then put each on the classes that run it.') }}
                    </p>
                    <x-button size="sm" wire:click="startAdding">{{ __('Add subject') }}</x-button>
                </div>
            @else
                <div class="overflow-x-auto border-t-[3px] border-t-ink">
                    <table class="w-full min-w-[36rem] border-collapse text-[15px]" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Examined as') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Marks') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Classes') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($subjects as $subject)
                                <tr wire:key="subject-{{ $subject->id }}" @class([
                                    'border-b border-line-soft last:border-0 hover:bg-surface-alt',
                                    'bg-surface-sunk' => $selected?->id === $subject->id,
                                ])>
                                    <td class="px-4 py-4 align-top" data-cell="identity">
                                        <span @class(['font-medium', 'text-ink' => $subject->is_active, 'text-ink-muted' => ! $subject->is_active])>
                                            {{ $subject->name }}
                                        </span>
                                        <span class="block font-mono text-[11px] tracking-[0.06em] text-ink-muted">
                                            {{ $subject->code }}
                                            @if ($subject->short_name) &middot; {{ $subject->short_name }} @endif
                                            @if ($subject->is_elective) &middot; {{ __('Elective') }} @endif
                                            @unless ($subject->is_active) &middot; {{ __('Inactive') }} @endunless
                                        </span>
                                    </td>

                                    <td class="px-4 py-4 align-top" data-label="{{ __('Examined as') }}">
                                        <span class="flex flex-wrap items-center gap-1.5">
                                            @if ($subject->isGraded())
                                                <span class="t-overline bg-surface-sunk px-2 py-1 whitespace-nowrap text-ink-muted">{{ __('Graded') }}</span>
                                            @else
                                                @if ($subject->hasTheory())
                                                    <span class="t-overline border border-line px-2 py-1 whitespace-nowrap text-ink-soft">{{ __('Theory') }}</span>
                                                @endif
                                                @if ($subject->hasPractical())
                                                    <span class="t-overline border border-copper px-2 py-1 whitespace-nowrap text-copper-text">{{ __('Practical') }}</span>
                                                @endif
                                            @endif
                                        </span>
                                    </td>

                                    <td class="t-num px-4 py-4 align-top text-xs whitespace-nowrap text-ink-muted" data-label="{{ __('Marks') }}">
                                        {{ $subject->marksSummary() }}
                                        @unless ($subject->isGraded())
                                            <span class="block">{{ __(':n% to pass', ['n' => $subject->passPercent()]) }}</span>
                                        @endunless
                                    </td>

                                    <td class="t-num px-4 py-4 align-top text-ink-muted" data-label="{{ __('Classes') }}">
                                        {{ $subject->school_classes_count }}
                                    </td>

                                    <td class="px-4 py-4 align-top" data-cell="actions">
                                        {{-- Three, not four. Active/inactive is a
                                             checkbox in the edit panel already, and a
                                             fourth button turned every row into four
                                             stacked lines. --}}
                                        <div class="flex flex-nowrap items-center justify-end gap-2">
                                            <x-button variant="ghost" size="sm" wire:click="select({{ $subject->id }})">
                                                {{ $selected?->id === $subject->id ? __('Close') : __('Classes') }}
                                            </x-button>
                                            <x-button variant="ghost" size="sm" wire:click="edit({{ $subject->id }})">{{ __('Edit') }}</x-button>
                                            <x-button variant="ghost" size="sm" wire:click="$set('confirmingDelete', {{ $subject->id }})">{{ __('Delete') }}</x-button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            {{-- ------------------------------------------ class assignment --}}
            @if ($selected)
                <section class="flex flex-col gap-6 border border-line bg-surface-alt p-6" wire:key="classes-{{ $selected->id }}-{{ $revision }}">
                    <div class="flex flex-col gap-2 border-b border-line pb-4">
                        <h3 class="t-title text-xl">{{ __('Classes that run :subject', ['subject' => $selected->name]) }}</h3>
                        <p class="max-w-2xl text-sm leading-6 text-ink-muted">
                            {{ __('Tick the classes that teach it. Each class uses the subject’s own marks — :summary — unless you set different numbers for that class.', [
                                'summary' => $selected->marksSummary(),
                            ]) }}
                        </p>
                    </div>

                    <ul class="flex flex-col divide-y divide-line-soft">
                        @foreach ($classes as $class)
                            @php
                                $pivot = $class->subjects->firstWhere('id', $selected->id)?->pivot;
                                $assigned = $pivot !== null;
                                $scheme = $assigned ? $selected->schemeFor($class->subjects->firstWhere('id', $selected->id)) : null;
                                $overridden = $assigned && collect(App\Models\Subject::COMPONENTS)
                                    ->contains(fn ($m) => $pivot->{"{$m}_max"} !== null || $pivot->{"{$m}_pass"} !== null);
                                $open = $editingScheme[$class->id] ?? false;
                            @endphp

                            <li class="flex flex-col gap-4 py-4" wire:key="class-{{ $class->id }}-{{ $revision }}">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <label class="flex min-w-0 items-start gap-3">
                                        <input
                                            type="checkbox"
                                            class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                            wire:click="toggleClass({{ $class->id }})"
                                            @checked($assigned)
                                        >
                                        <span class="min-w-0">
                                            <span class="block text-[15px] font-medium text-ink">{{ $class->name }}</span>
                                            @if ($assigned)
                                                <span class="block font-mono text-[11px] tracking-[0.06em] text-ink-muted">
                                                    {{ $selected->marksSummary($scheme) }}
                                                    @if ($overridden)
                                                        &middot; <span class="text-copper-text">{{ __('Own marks') }}</span>
                                                    @endif
                                                </span>
                                            @else
                                                <span class="block font-mono text-[11px] tracking-[0.06em] text-line-strong">{{ __('Not taught here') }}</span>
                                            @endif
                                        </span>
                                    </label>

                                    @if ($assigned && ! $selected->isGraded())
                                        <div class="flex shrink-0 flex-wrap gap-2">
                                            @unless ($open)
                                                <x-button variant="ghost" size="sm" wire:click="editScheme({{ $class->id }})">
                                                    {{ $overridden ? __('Edit marks') : __('Set own marks') }}
                                                </x-button>
                                            @endunless
                                            @if ($overridden && ! $open)
                                                <x-button variant="ghost" size="sm" wire:click="clearScheme({{ $class->id }})">{{ __('Use default') }}</x-button>
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                @if ($open)
                                    {{-- An empty box means "use the subject's number", so a
                                         school that changes only the theory paper does not
                                         have to retype the rest. --}}
                                    <div class="flex flex-col gap-5 border-l-[3px] border-l-copper bg-surface px-5 py-5">
                                        <p class="t-overline text-copper-text">{{ __('Marks for :class', ['class' => $class->name]) }}</p>

                                        <div class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 lg:grid-cols-3">
                                            {{-- Not $component: Blade uses that name for
                                                 the component being rendered, and an
                                                 <x-...> inside the loop reads ours. --}}
                                            @foreach (App\Models\Subject::COMPONENTS as $mark)
                                                @php
                                                    $applies = match ($mark) {
                                                        'theory' => $selected->hasTheory(),
                                                        'practical' => $selected->hasPractical(),
                                                        default => true,
                                                    };
                                                @endphp

                                                @if ($applies)
                                                    <div class="flex flex-col gap-5">
                                                        <x-form.field
                                                            :name="'overrides.'.$class->id.'.'.$mark.'_max'"
                                                            :label="__(':part maximum', ['part' => ucfirst($mark)])"
                                                            inputmode="numeric"
                                                            :placeholder="(string) $selected->{$mark.'_max'}"
                                                            :helper="__('Blank uses :n', ['n' => $selected->{$mark.'_max'}])"
                                                            wire:model="overrides.{{ $class->id }}.{{ $mark }}_max"
                                                        />
                                                        <x-form.field
                                                            :name="'overrides.'.$class->id.'.'.$mark.'_pass'"
                                                            :label="__(':part pass marks', ['part' => ucfirst($mark)])"
                                                            inputmode="numeric"
                                                            :placeholder="(string) $selected->{$mark.'_pass'}"
                                                            :helper="__('Blank uses :n', ['n' => $selected->{$mark.'_pass'}])"
                                                            wire:model="overrides.{{ $class->id }}.{{ $mark }}_pass"
                                                        />
                                                    </div>
                                                @endif
                                            @endforeach
                                        </div>

                                        <div class="flex flex-col gap-3 sm:flex-row">
                                            <x-button size="sm" wire:click="saveScheme({{ $class->id }})">{{ __('Save marks') }}</x-button>
                                            <x-button variant="ghost" size="sm" wire:click="cancelScheme({{ $class->id }})">{{ __('Cancel') }}</x-button>
                                        </div>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </section>

        <aside class="flex flex-col gap-6">
            @if ($showForm)
                <div class="flex flex-col gap-6 border border-line bg-surface-alt p-6">
                    <div class="flex flex-col gap-2 border-b border-line pb-4">
                        <h3 class="t-title text-xl">{{ $editing ? __('Edit subject') : __('Add subject') }}</h3>
                        <p class="text-sm leading-6 text-ink-muted">
                            {{ __('These marks are the school’s default for this subject. A class can be given its own on the list to the left.') }}
                        </p>
                    </div>

                    <div class="flex flex-col gap-7">
                        <x-form.field name="form.name" :label="__('Name')" required :helper="__('As it appears on the timetable')" wire:model="form.name" />
                        <x-form.field name="form.code" :label="__('Code')" required :helper="__('Short and stable — SCI, SOC_SCI. Reports use it')" wire:model="form.code" />
                        <x-form.field name="form.short_name" :label="__('Short name')" :helper="__('For the marksheet column, where the full name will not fit')" wire:model="form.short_name" />

                        <x-form.select name="form.type" :label="__('Examined as')" :options="$types" required wire:model.live="form.type" />
                        <x-form.select name="form.category" :label="__('Kind')" :options="$categories" required :helper="__('Co-scholastic subjects — work education, art, health — carry a grade, not marks')" wire:model.live="form.category" />

                        <x-form.checkbox name="form.is_elective" :label="__('Elective')" :helper="__('Chosen by the student rather than taken by everybody')" wire:model="form.is_elective" />
                        <x-form.checkbox name="form.is_active" :label="__('Active')" :helper="__('Untick to stop offering it on new classes')" wire:model="form.is_active" />
                    </div>

                    @if (($form['category'] ?? 'SCHOLASTIC') === 'SCHOLASTIC')
                        <div class="flex flex-col gap-5 border-t border-line pt-6">
                            <p class="t-overline text-ink-muted">{{ __('Marks and passing') }}</p>

                            @if (in_array($form['type'] ?? 'THEORY', ['THEORY', 'BOTH'], true))
                                <div class="grid grid-cols-2 gap-x-6 gap-y-5">
                                    <x-form.field name="form.theory_max" :label="__('Theory max')" inputmode="numeric" wire:model="form.theory_max" />
                                    <x-form.field name="form.theory_pass" :label="__('Theory pass')" inputmode="numeric" wire:model="form.theory_pass" />
                                </div>
                            @endif

                            @if (in_array($form['type'] ?? 'THEORY', ['PRACTICAL', 'BOTH'], true))
                                <div class="grid grid-cols-2 gap-x-6 gap-y-5">
                                    <x-form.field name="form.practical_max" :label="__('Practical max')" inputmode="numeric" wire:model="form.practical_max" />
                                    <x-form.field name="form.practical_pass" :label="__('Practical pass')" inputmode="numeric" wire:model="form.practical_pass" />
                                </div>
                            @endif

                            <div class="grid grid-cols-2 gap-x-6 gap-y-5">
                                <x-form.field name="form.internal_max" :label="__('Internal max')" inputmode="numeric" :helper="__('CBSE internal assessment')" wire:model="form.internal_max" />
                                <x-form.field name="form.internal_pass" :label="__('Internal pass')" inputmode="numeric" wire:model="form.internal_pass" />
                            </div>

                            <p class="t-overline text-ink-muted">
                                {{ __('Total :max · pass :pass', [
                                    'max' => (int) ($form['theory_max'] ?? 0) + (int) ($form['practical_max'] ?? 0) + (int) ($form['internal_max'] ?? 0),
                                    'pass' => (int) ($form['theory_pass'] ?? 0) + (int) ($form['practical_pass'] ?? 0) + (int) ($form['internal_pass'] ?? 0),
                                ]) }}
                            </p>
                        </div>
                    @endif

                    <div class="flex flex-col gap-3 sm:flex-row">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save subject') : __('Add subject') }}</x-button>
                        <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                    </div>
                </div>
            @endif
        </aside>
    </div>

    @unless ($showForm)
        <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
            <p class="t-overline text-copper-text">{{ __('Two levels of marks') }}</p>
            <p class="mt-2 max-w-4xl text-[15px] leading-6 text-ink-soft">
                {{ __('A subject carries the school’s default scheme — what it is marked out of and what it takes to pass. Any class that runs it can be given its own numbers instead, because Class X English is marked 80 + 20 and Class VI English out of 100.') }}
            </p>
            <p class="mt-4 max-w-4xl text-[15px] leading-6 text-ink-soft">
                {{ __('A subject that runs in a class cannot be deleted — take it off the class first, so nobody loses a marksheet column without deciding to.') }}
            </p>
        </div>
    @endunless


    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="subject-confirm-title">
                <h2 id="subject-confirm-title" class="t-title text-xl">{{ __('Remove this subject?') }}</h2>
                <p class="mt-4 text-[15px] leading-6 text-ink-soft">
                    {{ __('":name" will be removed. This is refused while any class still runs it.', ['name' => $confirming->name]) }}
                </p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="$set('confirmingDelete', null)">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete">{{ __('Remove') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
