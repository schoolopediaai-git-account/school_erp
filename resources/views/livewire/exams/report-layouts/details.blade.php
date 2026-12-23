@php
    $heading = match (true) {
        $formSample !== null => __('Install “:name”', ['name' => $form['name']]),
        $formId !== null => __('Details of “:name”', ['name' => $form['name']]),
        default => __('New layout'),
    };
    $ticked = collect($form['class_ids'] ?? [])->map(fn ($id) => (int) $id)->all();
@endphp

<x-drawer wire:key="layout-details" close="cancelForm" :label="$heading">
    <x-slot:header>
        <h2 class="truncate text-xl leading-7 font-medium text-ink">{{ $heading }}</h2>
        @if ($formSample !== null)
            <p class="pt-2 text-sm text-ink-soft">{{ __('Tick the classes that print this card. You can change them, the paper and the name later.') }}</p>
        @endif
    </x-slot:header>

    @if ($formSample === null)
        <x-form.field name="form.name" wire:model="form.name" maxlength="80" required :label="__('Name')" :helper="__('Classes I to V, Board classes')" autofocus />

        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <x-form.radio-group name="form.paper" wire:model="form.paper" :label="__('Paper')" :options="$papers" />
            <x-form.radio-group name="form.orientation" wire:model="form.orientation" :label="__('Way up')" :options="$orientations" />
        </div>

        <x-form.checkbox name="form.print_background" wire:model="form.print_background"
            :label="__('Print the uploaded picture under the values (plain paper)')"
            :helper="__('Unticked: only the values print, onto the school’s own printed cards. The test print always shows the picture.')" />

        {{-- The school's letterhead in a blank band at the top of the first page. --}}
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2" data-letterhead-room>
            <x-form.field name="form.letterhead_mm" wire:model="form.letterhead_mm" inputmode="decimal" maxlength="5"
                :label="__('Space for the letterhead at the top (mm)')"
                :helper="__('How much of the top of page 1 is left empty for the school letterhead. 0 = none.')" />
            <div class="sm:pt-6">
                <x-form.checkbox name="form.print_letterhead" wire:model="form.print_letterhead"
                    :label="__('Print the school letterhead in that space')"
                    :helper="$hasLetterhead
                        ? __('Untick if your paper already has the letterhead printed on it.')
                        : __('No letterhead uploaded yet — upload it on Settings → School details (Print header).')" />
            </div>
        </div>
    @endif

    <fieldset class="flex flex-col gap-3">
        <legend class="t-overline mb-1 text-ink-muted">{{ __('Classes that print this card') }}</legend>

        @if ($classes->isNotEmpty())
            {{-- The range first: most cards are for a run of classes. --}}
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <div wire:key="form-from-{{ $form['from'] ?? 'x' }}">
                    <x-form.select name="form.from" :label="__('From class')" keyed wire:model.live="form.from" :placeholder="__('Pick the first class')" :options="$classOptions" />
                </div>
                <div wire:key="form-to-{{ $form['from'] ?? 'x' }}-{{ $form['to'] ?? 'x' }}">
                    <x-form.select name="form.to" :label="__('To class')" keyed wire:model.live="form.to" :placeholder="__('Pick the last class')" :options="$toOptions" />
                </div>
            </div>
            <p class="text-sm text-ink-muted" data-range-note>
                @if (($form['class_ids'] ?? []) !== [] && ($form['from'] ?? null) === null)
                    {{ __('The classes ticked below are not one run, so there is no range — that is fine.') }}
                @else
                    {{ __('Every class from the first to the last is ticked below. Or tick classes one by one.') }}
                @endif
                {{ __('A class prints from one layout: ticking one another layout has moves it here.') }}
            </p>
        @endif

        @if ($classes->isEmpty())
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-sm text-ink-soft">{{ __('The school has no classes yet. Add them on Academics → Classes.') }}</p>
        @else
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                @foreach ($classes as $c)
                    @php
                        $elsewhere = $classLayout[$c->id] ?? null;
                        $elsewhere = $elsewhere && $elsewhere->id !== $formId ? $elsewhere : null;
                        $on = in_array($c->id, $ticked, true);
                    @endphp
                    <label wire:key="form-class-{{ $c->id }}" @class([
                        'flex cursor-pointer items-start gap-3 border px-3 py-2.5',
                        'border-copper bg-surface-tint' => $on,
                        'border-line' => ! $on,
                    ])>
                        <input type="checkbox" value="{{ $c->id }}" wire:model.live="form.class_ids" data-class-tick class="mt-1 h-4 w-4 shrink-0 accent-copper" />
                        <span class="min-w-0">
                            <span class="block text-body text-ink">{{ $c->name }}</span>
                            @if ($elsewhere)
                                <span @class(['block text-sm', 'text-warning' => $on, 'text-ink-muted' => ! $on])>
                                    {{ $on ? __('Moves here from “:name”', ['name' => $elsewhere->name]) : __('In “:name”', ['name' => $elsewhere->name]) }}
                                </span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </div>
        @endif
        @error('form.class_ids') <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p> @enderror
    </fieldset>

    {{-- Said plainly before saving: a class leaves the layout it prints from now. --}}
    @if ($moving !== [])
        <div class="flex flex-col gap-1 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" role="status" data-moving>
            @foreach ($moving as $m)
                <p wire:key="moving-{{ $m['class_id'] }}">{{ __(':class moves from “:from”.', ['class' => $m['class'], 'from' => $m['from']]) }}</p>
            @endforeach
        </div>
    @endif

    <x-slot:footer>
        <x-button wire:click="saveDetails" wire:loading.attr="disabled" wire:target="saveDetails">
            <span wire:loading.remove wire:target="saveDetails">{{ match (true) { $formSample !== null => __('Install sample'), $formId !== null => __('Save'), default => __('Make layout') } }}</span>
            <span wire:loading wire:target="saveDetails">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="cancelForm">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
