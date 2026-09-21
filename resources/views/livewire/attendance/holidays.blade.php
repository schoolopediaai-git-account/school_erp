<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Holidays')"
        :subtitle="__('Days the school is shut on top of Sundays. Nobody is marked on them and they are left out of every percentage.')"
    />

    <div class="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-x-(--gutter)">
        <section class="flex flex-col gap-8" aria-label="{{ __('Holidays this session') }}">
            {{-- Sundays are never stored - they are shut by rule. Said here so
                 nobody adds fifty-two of them by hand. --}}
            <div class="flex items-start gap-4 border-l-[3px] border-l-amber bg-amber-fill px-5 py-4">
                <x-nav-icon name="sessions" class="mt-0.5 h-5 w-5 text-copper-text" />
                <p class="text-body leading-6 text-ink-soft">
                    <span class="font-medium text-ink">{{ __('Every Sunday is a holiday already.') }}</span>
                    {{ __('Add only the extra days here — festivals, a break, a sudden closure. A holiday applies to every class and the staff. You can also declare one straight from the student or staff attendance screen.') }}
                </p>
            </div>

            @foreach (['upcoming' => __('Coming up'), 'past' => __('Already gone')] as $key => $heading)
                @php $list = $$key; @endphp
                <x-card :title="$heading" tone="raised" :accent="$key === 'upcoming' ? 'amber' : 'stone'">
                    <x-slot:action>
                        <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ $list->count() }}</span>
                    </x-slot:action>

                    @if ($list->isEmpty())
                        <p class="text-sm text-ink-muted">
                            {{ $key === 'upcoming' ? __('No holidays declared ahead. Add the festival list for the session on the right.') : __('None yet this session.') }}
                        </p>
                    @else
                        <ul class="-mx-6 flex flex-col">
                            @foreach ($list as $holiday)
                                <li wire:key="holiday-{{ $holiday->id }}" class="group flex items-center gap-4 border-t border-line-soft px-6 py-3 transition-colors duration-200 first:border-t-0 hover:bg-surface-alt">
                                    <span class="flex h-12 w-12 shrink-0 flex-col items-center justify-center bg-amber-fill" aria-hidden="true">
                                        <span class="text-lg leading-none font-medium text-ink">{{ $holiday->date->format('d') }}</span>
                                        <span class="t-overline text-sm text-copper-text">{{ $holiday->date->translatedFormat('M') }}</span>
                                    </span>
                                    <span class="flex min-w-0 flex-1 flex-col">
                                        <span class="truncate text-body font-medium text-ink">{{ $holiday->name }}</span>
                                        <span class="text-sm text-ink-muted">{{ $holiday->date->translatedFormat('l, j F Y') }}</span>
                                    </span>
                                    <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingDelete', {{ $holiday->id }})">{{ __('Remove') }}</x-button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
            @endforeach
        </section>

        {{-- On a phone the form comes first: adding is why you opened this. --}}
        <x-card :lift="false" :title="__('Add a holiday')" tone="raised" accent="amber" class="order-first lg:sticky lg:top-24 lg:order-last lg:self-start">
            <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('One day, or a range for a break. Sundays inside a range are skipped — they are shut already.') }}</p>

            <form wire:submit="add" class="flex flex-col gap-6">
                <x-form.field name="form.name" :label="__('Name')" :placeholder="__('Diwali')" required wire:model="form.name" />
                <x-form.date name="form.from" :label="__('Date')" :value="$form['from']" range="session" required wire:model="form.from" />
                <x-form.date name="form.to" :label="__('Last day')" :value="$form['to']" range="session" :helper="__('Only for a break of several days')" wire:model="form.to" />
                <div>
                    <x-button type="submit" wire:loading.attr="disabled">{{ __('Add holiday') }}</x-button>
                </div>
            </form>
        </x-card>
    </div>

    @if ($confirmDelete)
        <x-confirm
            :title="__('Make this a working day?')"
            :body="__(':name on :date comes off the holiday list, and the day can be marked again.', ['name' => $confirmDelete->name, 'date' => $confirmDelete->date->format('d/m/Y')])"
            :confirm="__('Remove holiday')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
