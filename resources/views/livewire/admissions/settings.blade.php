<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Admission settings')"
        :subtitle="__('Whether the public admission form takes new applications, for which session and classes, and until when. Closing stops new applications and submissions; anyone who already applied can still see their application.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('admission.landing') }}" target="_blank">{{ __('Public page') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="admissions-settings" :steps="$guide" />

    <div @class([
        'border-l-[3px] px-6 py-4',
        'border-l-success bg-success-fill' => $accepting,
        'border-l-warning bg-warning-fill' => ! $accepting,
    ]) role="status">
        <p @class(['t-overline', 'text-success' => $accepting, 'text-warning' => ! $accepting])>
            {{ $accepting ? __('Taking applications now') : __('Not taking applications') }}
        </p>
        @unless ($accepting)
            <p class="mt-1 text-body text-warning">{{ $closedReason }}</p>
        @endunless
    </div>

    <x-card tone="raised" :lift="false" accent="copper">
        <form wire:submit="save" class="flex flex-col gap-10">
            <x-fieldset :title="__('Admissions')" :columns="2" data-guide="settings-open">
                <div class="col-span-full">
                    <x-form.checkbox name="isOpen" :label="__('Admissions are open')" :helper="__('Unticked, the public form refuses new applications.')" wire:model.live="isOpen" />
                </div>
                <x-form.select name="sessionId" :label="__('Session applicants join')" :options="$sessions" required wire:model="sessionId" />
                <x-form.date name="lastDate" :value="$lastDate ?? ''" :label="__('Last date for applications')" range="any" :helper="__('Optional. The form closes after this day.')" wire:model="lastDate" />
            </x-fieldset>

            <x-fieldset data-guide="settings-classes" :title="__('Classes open for admission')" :note="__('Only these classes are offered on the public form.')" :columns="3">
                @forelse ($classes as $class)
                    <label wire:key="class-{{ $class->id }}" class="flex items-center gap-3 text-body text-ink">
                        <input type="checkbox" value="{{ $class->id }}" wire:model="classIds" class="h-4 w-4 accent-copper">
                        <span>{{ $class->name }}</span>
                    </label>
                @empty
                    <p class="text-sm text-ink-muted">{{ __('No classes yet. Add them on Classes first.') }}</p>
                @endforelse
                @error('classIds')
                    <p class="col-span-full font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </x-fieldset>

            <x-fieldset :title="__('Instructions for applicants')" :note="__('Shown on the public admission page: fees, test dates, whom to call.')" :columns="1">
                <x-form.textarea name="instructions" :label="__('Instructions')" rows="6" wire:model="instructions" />
            </x-fieldset>

            <div data-guide="settings-save">
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>
    </x-card>

    {{-- The documents the application asks for. Its own form and its own
         Save, so a change here never rides along with opening admissions. --}}
    <x-card tone="raised" :lift="false" accent="copper" :title="__('Documents to upload')">
        <form wire:submit="saveDocuments" class="flex flex-col gap-6">
            <div class="flex flex-col gap-2">
                <p class="text-sm leading-6 text-ink-muted">
                    {{ __('What the online form asks applicants to upload, and when each is required. The public page, the form, the review screen, the acknowledgement and the paper form all follow this list. Applications already submitted keep the rules they were sent under.') }}
                </p>
                <p class="text-sm leading-6 text-ink-muted">
                    {{ __('A document type that is not here yet is added to the school’s lists.') }}
                    @can('settings.lists')
                        <a href="{{ route('settings.lists', ['type' => 'student_document_type']) }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('Add a document type') }}</a>
                    @endcan
                </p>
            </div>

            @error('documents')
                <div class="border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
                    <p class="text-body text-error">{{ $message }}</p>
                </div>
            @enderror

            {{-- relative: the fields' screen-reader labels are positioned, and
                 must scroll with the table, not widen the page. --}}
            <div class="relative overflow-x-auto md:-mx-6" data-guide="settings-documents">
                <table class="w-full border-collapse text-body md:min-w-192" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Document') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('When required · note for applicants') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Photo only') }}</th>
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Order') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($documents as $i => $doc)
                            @php
                                $isStudentPhoto = $doc['code'] === \App\Support\Admissions\AdmissionDocumentRules::STUDENT_PHOTO;
                                $isPhoto = \App\Support\Admissions\AdmissionDocumentRules::isPhoto($doc['code']);
                            @endphp
                            <tr wire:key="doc-rule-{{ $doc['code'] }}" class="border-b border-line-soft align-top last:border-0">
                                <td class="px-6 py-3 md:min-w-48" data-cell="identity">
                                    <label class="flex items-start gap-3">
                                        <input type="checkbox" wire:model.live="documents.{{ $i }}.asked" class="mt-1 h-4 w-4 shrink-0 accent-copper" @disabled($isStudentPhoto)>
                                        <span class="flex flex-col items-start gap-1">
                                            <span @class(['text-body leading-6', 'text-ink' => $doc['asked'], 'text-ink-muted' => ! $doc['asked']])>{{ $doc['label'] }}</span>
                                            {{-- A word as well as a tint. --}}
                                            <span @class(['t-overline px-2 py-0.5', 'bg-success-fill text-success' => $doc['asked'], 'bg-surface-sunk text-ink-muted' => ! $doc['asked']])>
                                                {{ $doc['asked'] ? __('Asked') : __('Not asked') }}
                                            </span>
                                        </span>
                                    </label>
                                </td>
                                {{-- The requirement and the words the parent reads under it,
                                     together: they are read together. --}}
                                <td class="px-4 py-3 md:min-w-96" data-label="{{ __('When required') }}">
                                    <div class="flex flex-col gap-3">
                                        <x-form.select
                                            name="documents.{{ $i }}.when"
                                            :label="__('When :document is required', ['document' => $doc['label']])"
                                            hide-label
                                            :options="$requirementOptions"
                                            :keyed="true"
                                            required
                                            :disabled="$isStudentPhoto || ! $doc['asked']"
                                            search-threshold="99"
                                            :helper="$isStudentPhoto ? __('Always asked and required: approving an application makes the student’s photograph from it.') : null"
                                            wire:model="documents.{{ $i }}.when"
                                        />
                                        <x-form.field
                                            name="documents.{{ $i }}.note"
                                            :label="__('Note for :document', ['document' => $doc['label']])"
                                            hide-label
                                            maxlength="300"
                                            :placeholder="__('Note for applicants (optional)')"
                                            :disabled="! $doc['asked']"
                                            wire:model="documents.{{ $i }}.note"
                                        />
                                    </div>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Photo only') }}">
                                    <label class="flex items-center gap-3 text-sm text-ink-soft">
                                        <input type="checkbox" wire:model="documents.{{ $i }}.images_only" class="h-4 w-4 shrink-0 accent-copper" @disabled($isPhoto || ! $doc['asked'])>
                                        <span>{{ $isPhoto ? __('Always (a photograph)') : __('No PDF') }}</span>
                                    </label>
                                </td>
                                <td class="px-6 py-3" data-label="{{ __('Order') }}">
                                    <div class="flex gap-2" @if ($i === 0) data-guide="settings-order" @endif>
                                        <x-button variant="ghost" size="sm" type="button" wire:click="moveDocument({{ $i }}, -1)" :disabled="$i === 0" aria-label="{{ __('Move :document up', ['document' => $doc['label']]) }}">&uarr;</x-button>
                                        <x-button variant="ghost" size="sm" type="button" wire:click="moveDocument({{ $i }}, 1)" :disabled="$i === count($documents) - 1" aria-label="{{ __('Move :document down', ['document' => $doc['label']]) }}">&darr;</x-button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div data-guide="settings-save-documents">
                <x-button type="submit" wire:loading.attr="disabled" wire:target="saveDocuments">
                    <span wire:loading.remove wire:target="saveDocuments">{{ __('Save documents') }}</span>
                    <span wire:loading wire:target="saveDocuments">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>
    </x-card>
</div>
