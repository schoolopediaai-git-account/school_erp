{{--
 | Fee setup → Assign to students → Groups given by ticks. A fee group with
 | no class (a bus route, the hostel): made, named, filled with heads at its
 | own amounts and deleted here; given to students by the ticks above. Every
 | change is saved as it is made.
--}}
@php
    use App\Livewire\Fees\FeeSetup;

    $mayEdit = $canEdit && ! $readOnly;
@endphp
<section id="tick-groups" class="flex scroll-mt-24 flex-col gap-6" aria-labelledby="tick-groups-title" dusk="tick-groups">
    <x-card tone="raised" accent="copper" :lift="false">
        <div class="flex flex-col gap-6">
            <div class="flex flex-col gap-1">
                <h2 id="tick-groups-title" class="t-overline text-copper-text">{{ __('Groups given by ticks') }}</h2>
                <p class="text-body text-ink-soft">{{ __('For fees like a bus route or hostel: tick the students above. Set class fees on the class fee chart. Changes save at once.') }}</p>
            </div>

            @if ($canAdd && ! $readOnly)
                {{-- New group: a name, then Add. Enter adds too. --}}
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="sm:w-96">
                        <x-form.field
                            name="newGroupName"
                            :label="__('New group')"
                            :placeholder="__('e.g. BUS ROUTE 1')"
                            wire:model="newGroupName"
                            wire:keydown.enter.prevent="addGroup"
                            dusk="new-group-name"
                        />
                    </div>
                    <div @class(['sm:pb-6' => $errors->has('newGroupName')])>
                        <x-button wire:click="addGroup" size="sm" variant="ghost" dusk="add-group" wire:loading.attr="disabled" wire:target="addGroup">
                            <span wire:loading.remove wire:target="addGroup">{{ __('Add group') }}</span>
                            <span wire:loading wire:target="addGroup">{{ __('Adding…') }}</span>
                        </x-button>
                    </div>
                </div>
            @endif

            @if ($groups->isEmpty())
                <div class="flex flex-col items-start gap-2 border border-dashed border-line px-6 py-8" dusk="groups-empty">
                    <p class="text-body text-ink">{{ __('No groups given by ticks yet.') }}</p>
                    <p class="text-body text-ink-muted">{{ __('Most schools need none: class fees come from the class fee chart. Make one for a bus route or the hostel.') }}</p>
                </div>
            @else
                <div class="flex flex-col gap-6">
                    @foreach ($groups as $group)
                        @php
                            $gid = $group['id'];
                            $inGroup = collect($group['heads'])->pluck('head_id')->map(fn ($id) => (int) $id)->all();
                            $addable = $heads->reject(fn ($h) => in_array((int) $h->id, $inGroup, true))->pluck('name', 'id')->all();
                        @endphp
                        <article class="flex min-w-0 flex-col border border-line bg-surface" wire:key="group-{{ $gid }}" dusk="group-{{ $gid }}">
                            <header class="flex flex-col gap-3 border-b border-line-soft px-4 py-4 sm:px-5 md:flex-row md:items-start md:justify-between">
                                <div class="min-w-0 flex-1 md:max-w-md">
                                    @if ($mayEdit)
                                        <div wire:key="group-name-{{ $gid }}-{{ md5($group['name']) }}">
                                            <x-form.field
                                                name="groupName.{{ $gid }}"
                                                :label="__('Group name')"
                                                hide-label
                                                :value="$group['name']"
                                                class="t-title text-lg"
                                                x-on:keydown.enter.prevent="$el.blur()"
                                                x-on:change="$wire.renameGroup({{ $gid }}, $event.target.value)"
                                                dusk="group-name-{{ $gid }}"
                                            />
                                        </div>
                                    @else
                                        <h3 class="t-title text-lg text-ink">{{ $group['name'] }}</h3>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                                    @if ($group['ready'])
                                        <span class="t-overline w-fit bg-success-fill px-2 py-1 whitespace-nowrap text-success" dusk="group-ready-{{ $gid }}">{{ __('Ready') }}</span>
                                    @else
                                        <span class="t-overline w-fit bg-warning-fill px-2 py-1 text-warning" dusk="group-not-ready-{{ $gid }}">{{ $group['not_ready_reason'] ?: __('Not ready to assign') }}</span>
                                    @endif
                                    <span class="t-num text-sm text-ink-muted" dusk="group-assigned-{{ $gid }}">
                                        {{ trans_choice('{0}No students assigned|{1}1 student assigned|[2,*]:count students assigned', (int) $group['assigned'], ['count' => (int) $group['assigned']]) }}
                                    </span>
                                    @if ($canDelete && ! $readOnly)
                                        <x-button wire:click="askDeleteGroup({{ $gid }})" variant="ghost-danger" size="sm" dusk="delete-group-{{ $gid }}">{{ __('Delete group') }}</x-button>
                                    @endif
                                </div>
                            </header>

                            <div class="px-4 py-4 sm:px-5">
                                @if (count($group['heads']) === 0)
                                    <p class="text-body text-ink-muted">{{ __('No heads in this group yet. Add the first one below.') }}</p>
                                @else
                                    <table class="w-full border-collapse text-body" data-stack>
                                        <thead>
                                            <tr class="border-b border-line">
                                                <th class="py-3 pr-4 t-overline text-left text-ink-muted">{{ __('Head') }}</th>
                                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Falls due') }}</th>
                                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Amount') }}</th>
                                                @if ($mayEdit)
                                                    <th class="py-3 pl-4"><span class="sr-only">{{ __('Remove') }}</span></th>
                                                @endif
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($group['heads'] as $line)
                                                @php
                                                    $hid = (int) $line['head_id'];
                                                    $amount = $line['amount'] === null ? null : (float) $line['amount'];
                                                    $figure = FeeSetup::figure($amount);
                                                    $planLabel = $line['plan'];
                                                    $errorKey = "groupAmount.{$gid}.{$hid}";
                                                @endphp
                                                <tr class="border-b border-line-soft" wire:key="group-{{ $gid }}-head-{{ $hid }}">
                                                    <td data-cell="identity" class="py-3 pr-4">
                                                        <span class="font-medium text-ink">{{ $line['head'] }}</span>
                                                        @if ($line['charge_once'])
                                                            <span class="mt-1 block text-sm text-ink-muted">{{ __('Once a year') }}</span>
                                                        @endif
                                                    </td>
                                                    <td data-label="{{ __('Falls due') }}" @class(['px-4 py-3', 'text-ink-soft' => $planLabel, 'text-ink-muted' => ! $planLabel])>
                                                        {{ $planLabel ?: __('No dates chosen') }}
                                                    </td>
                                                    <td data-label="{{ __('Amount') }}" class="px-4 py-3">
                                                        @if ($mayEdit)
                                                            <div class="w-full max-w-52" x-data="{ state: '' }">
                                                                <div wire:key="group-amount-{{ $gid }}-{{ $hid }}-{{ $figure }}">
                                                                    <x-form.money
                                                                        :name="$errorKey"
                                                                        :label="__('Amount for :head in :group', ['head' => $line['head'], 'group' => $group['name']])"
                                                                        hide-label
                                                                        :suffix="$line['charge_once'] ? __('once') : __('/ year')"
                                                                        :placeholder="__('Set an amount')"
                                                                        value="{{ $figure }}"
                                                                        x-on:keydown.enter.prevent="$el.blur()"
                                                                        x-on:change="const box = $root; state = 'saving'; $wire.setGroupHeadAmount({{ $gid }}, {{ $hid }}, $event.target.value).then(() => { state = box.querySelector('[id$=-error]') ? '' : 'saved'; setTimeout(() => state = '', 2000) })"
                                                                        dusk="group-amount-{{ $gid }}-{{ $hid }}"
                                                                    />
                                                                </div>
                                                                <p class="mt-1 h-4 font-mono text-sm tracking-[0.06em]" aria-live="polite">
                                                                    <span x-show="state === 'saving'" x-cloak class="text-ink-muted">{{ __('Saving…') }}</span>
                                                                    <span x-show="state === 'saved'" x-cloak class="text-success" dusk="group-amount-saved-{{ $gid }}-{{ $hid }}">✓ {{ __('Saved') }}</span>
                                                                </p>
                                                            </div>
                                                        @elseif ($amount !== null)
                                                            <span class="t-num text-ink">{{ FeeSetup::rupees($amount) }}</span>
                                                            <span class="t-label text-ink-muted">{{ $line['charge_once'] ? __('one time') : __('per year') }}</span>
                                                        @else
                                                            <span class="text-ink-muted">{{ __('Not set') }}</span>
                                                        @endif
                                                    </td>
                                                    @if ($mayEdit)
                                                        <td data-cell="actions" class="py-3 pl-4 text-right">
                                                            <button
                                                                type="button"
                                                                wire:click="removeGroupHead({{ $gid }}, {{ $hid }})"
                                                                wire:loading.attr="disabled"
                                                                class="t-label inline-flex h-9 w-9 items-center justify-center border border-line-strong text-ink-muted transition-colors hover:border-error hover:text-error focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                                                                aria-label="{{ __('Take :head out of :group', ['head' => $line['head'], 'group' => $group['name']]) }}"
                                                                title="{{ __('Take it out of this group') }}"
                                                                dusk="remove-group-head-{{ $gid }}-{{ $hid }}"
                                                            >×</button>
                                                        </td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @endif
                            </div>

                            <footer class="flex flex-col gap-4 border-t border-line-soft px-4 py-4 sm:flex-row sm:items-end sm:justify-between sm:px-5">
                                @if ($mayEdit)
                                    @if ($addable !== [])
                                        <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-end" wire:key="group-add-{{ $gid }}-{{ implode('-', $inGroup) }}">
                                            <div class="w-full sm:w-64">
                                                <x-form.select
                                                    name="adding.{{ $gid }}.head"
                                                    :label="__('Add a head')"
                                                    :options="$addable"
                                                    :keyed="true"
                                                    :placeholder="__('Choose a head')"
                                                    wire:model="adding.{{ $gid }}.head"
                                                    dusk="add-group-head-{{ $gid }}"
                                                />
                                            </div>
                                            <div class="w-full sm:w-44">
                                                <x-form.money
                                                    name="adding.{{ $gid }}.amount"
                                                    :label="__('Amount a year')"
                                                    :placeholder="__('Set an amount')"
                                                    wire:model="adding.{{ $gid }}.amount"
                                                    dusk="add-group-amount-{{ $gid }}"
                                                />
                                            </div>
                                            <x-button size="sm" variant="ghost" wire:click="addGroupHead({{ $gid }})" wire:loading.attr="disabled" wire:target="addGroupHead({{ $gid }})" dusk="add-group-head-save-{{ $gid }}">{{ __('Add') }}</x-button>
                                        </div>
                                    @elseif ($heads->isEmpty())
                                        <p class="text-sm text-ink-muted">{{ __('Add fee heads on the class fee chart first.') }}</p>
                                    @else
                                        <p class="text-sm text-ink-muted">{{ __('Every fee head is in this group.') }}</p>
                                    @endif
                                @else
                                    <span></span>
                                @endif
                                <p class="flex items-baseline gap-3 sm:justify-end" dusk="group-total-{{ $gid }}">
                                    <span class="t-overline text-ink-muted">{{ __('Yearly total') }}</span>
                                    <span class="t-num text-lead text-ink">{{ FeeSetup::rupees((float) $group['annual']) }}</span>
                                </p>
                            </footer>
                        </article>
                    @endforeach
                </div>
            @endif
        </div>
    </x-card>

    @if ($confirmingGroup !== null)
        <x-confirm
            :title="__('Delete this group?')"
            :body="(int) $confirmingGroup['assigned'] > 0
                ? trans_choice('{1}“:name” is given to 1 student, so it will be retired, not erased: their fees stand, and it is not offered for new assignments.|[2,*]“:name” is given to :count students, so it will be retired, not erased: their fees stand, and it is not offered for new assignments.', (int) $confirmingGroup['assigned'], ['name' => $confirmingGroup['name'], 'count' => (int) $confirmingGroup['assigned']])
                : __('“:name” has not been given to anybody, so it will be deleted with its heads and amounts.', ['name' => $confirmingGroup['name']])"
            :confirm="(int) $confirmingGroup['assigned'] > 0 ? __('Retire group') : __('Delete group')"
            action="deleteGroup"
            cancel="cancelDeleteGroup"
        />
    @endif
</section>
