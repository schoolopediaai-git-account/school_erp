@php
    $offline = $application->source === 'OFFLINE';
    $pendingCount = count($pending);
@endphp

<div class="flex flex-col gap-8" @if ($reading) wire:poll.5s="tick" @endif>
    <x-busy-overlay
        :background="$background"
        :upload="__('Uploading the file…')"
        :targets="[
            'retryScan' => __('Starting to read the form again…'),
            'approve' => __('Admitting the student…'),
            'reject' => __('Rejecting the application…'),
        ]"
    />
    <x-page-header
        :title="$application->fullName()"
        :subtitle="__('Application :no · :source · :class', [
            'no' => $application->application_no,
            'source' => \App\Models\AdmissionApplication::sourceLabel($application->source),
            'class' => $application->schoolClass?->name ?? __('no class yet'),
        ])"
    >
        <x-slot:actions>
            {{-- The walk-through again, for anyone who closed it once. --}}
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('admissions.index') }}" wire:navigate>{{ __('All applications') }}</x-button>
            @if (! $application->isDraft())
                <x-button variant="ghost" href="{{ route('admissions.acknowledgement', $application) }}" target="_blank">{{ __('Acknowledgement') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="admissions-review" :steps="$guide" />

    {{-- Where the application stands, in words. --}}
    <div class="flex flex-col gap-3">
        @if ($application->status === 'APPROVED')
            <div class="flex flex-col gap-2 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status">
                <p class="text-body text-success">
                    {{ __('Approved on :date by :who. Admitted as :admission.', [
                        'date' => $application->reviewed_at?->timezone('Asia/Kolkata')->format('d/m/Y'),
                        'who' => $application->reviewer?->name ?? __('staff'),
                        'admission' => $application->student?->admission_no ?? '—',
                    ]) }}
                </p>
                @if ($application->student)
                    <x-button variant="ghost" size="sm" href="{{ route('students.edit', $application->student) }}" wire:navigate>{{ __('Open student record') }}</x-button>
                @endif
            </div>
        @elseif ($application->status === 'REJECTED')
            <div class="border-l-[3px] border-l-error bg-error-fill px-5 py-4" role="status">
                <p class="t-overline text-error">{{ __('Rejected') }}</p>
                <p class="mt-1 text-body text-error">{{ $application->rejection_reason }}</p>
            </div>
        @elseif ($application->status === 'DRAFT')
            <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4" role="status">
                <p class="text-body text-ink-soft">{{ __('The applicant is still filling this in. It can be checked once they submit it.') }}</p>
            </div>
        @endif

        @if ($reading)
            <div class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-4" role="status">
                <p class="t-overline text-copper-text">{{ __('Reading the scan…') }}</p>
                <p class="mt-1 text-sm text-ink-soft">{{ __('The answers appear here when the AI has read the form. This usually takes under a minute.') }}</p>
                @if ($application->scan_error)
                    <p class="mt-1 text-sm text-warning">{{ $application->scan_error }}</p>
                @endif
            </div>
        @elseif ($application->scan_status === 'FAILED')
            <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="alert">
                <div>
                    <p class="t-overline text-error">{{ __('The scan could not be read') }}</p>
                    <p class="mt-1 text-body text-error">{{ $application->scan_error }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('The scan is kept. Try again, or type the form in from the pages beside.') }}</p>
                </div>
                @if ($editable)
                    <x-button variant="ghost" size="sm" wire:click="retryScan" wire:loading.attr="disabled" wire:target="retryScan">{{ __('Try again') }}</x-button>
                @endif
            </div>
        @elseif ($application->scan_status === 'NOT_CONFIGURED')
            <div class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-4" role="status">
                <p class="text-body text-warning">{{ __('AI reading is not set up on this server, so the form was not read. Type it in from the scan beside.') }}</p>
            </div>
        @endif

        @if ($application->isAwaitingReview() && $pendingCount > 0)
            <div class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-4" role="status">
                <p class="t-overline text-warning">{{ trans_choice('{1}1 field to check|[2,*]:count fields to check', $pendingCount, ['count' => $pendingCount]) }}</p>
                <p class="mt-1 text-sm text-ink-soft">{{ __('Each marked field was read with less than full confidence, could not be read, or fails a rule. Compare it with the scan, then correct it or press “Looks right”. Approve opens when none is left.') }}</p>
            </div>
        @endif

        @if ($duplicates->isNotEmpty())
            <div class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-4" role="alert">
                <p class="t-overline text-warning">{{ __('Possibly already on the register') }}</p>
                <ul class="mt-2 flex flex-col gap-1 text-body text-ink">
                    @foreach ($duplicates as $duplicate)
                        <li>
                            <a href="{{ route('students.edit', $duplicate) }}" class="font-medium underline decoration-line-strong underline-offset-4 hover:text-copper-text" target="_blank">{{ $duplicate->fullName() }}</a>
                            · <span class="t-num">{{ $duplicate->admission_no }}</span>
                            · {{ $duplicate->dob?->format('d/m/Y') }}
                            · {{ $duplicate->currentEnrollment?->classLabel() ?? __('not enrolled this session') }}
                            @if ($duplicate->aadhaar && $duplicate->aadhaar === ($form['aadhaar'] ?? null))
                                · <span class="text-warning">{{ __('same Aadhaar') }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @error('approve')
            <p class="border-l-[3px] border-l-error bg-error-fill px-5 py-3 text-body text-error" role="alert">{{ $message }}</p>
        @enderror
    </div>

    <div @class(['grid grid-cols-1 gap-6', 'lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)]' => $offline])>
        @if ($offline)
            {{-- The paper beside the answers: pages stay in view while the fields scroll. --}}
            <x-card tone="raised" :lift="false" :title="__('Scanned form')" data-guide="scan" class="min-w-0 lg:sticky lg:top-24 lg:max-h-[calc(100dvh-7rem)] lg:self-start lg:overflow-y-auto" x-data="{ open: true }">
                <div class="flex flex-col gap-4">
                    <button type="button" class="t-label self-start text-sm text-copper-text lg:hidden" x-on:click="open = ! open">
                        <span x-show="open">{{ __('Hide the scan') }}</span>
                        <span x-show="! open" x-cloak>{{ __('Show the scan') }}</span>
                    </button>
                    <div class="flex flex-col gap-4" x-show="open">
                        @forelse ($application->scanPages as $page)
                            <figure wire:key="scan-{{ $page->id }}" class="flex flex-col gap-2">
                                @if ($page->isImage())
                                    <a href="{{ $scanUrls[$page->id] }}" target="_blank">
                                        <img src="{{ $scanUrls[$page->id] }}" alt="{{ __('Page :n', ['n' => $page->position]) }}" class="w-full border border-line bg-surface-sunk">
                                    </a>
                                @else
                                    <iframe src="{{ $scanUrls[$page->id] }}" title="{{ __('Scanned form, file :n', ['n' => $page->position]) }}" class="h-[70vh] w-full border border-line bg-surface-sunk"></iframe>
                                @endif
                                <figcaption class="flex items-center justify-between gap-3 font-mono text-sm tracking-[0.06em] text-ink-muted">
                                    <span class="truncate">{{ $page->position }}. {{ $page->original_name }}</span>
                                    <a href="{{ $scanUrls[$page->id] }}" target="_blank" class="shrink-0 text-copper-text hover:text-copper">{{ __('Open') }}</a>
                                </figcaption>
                            </figure>
                        @empty
                            <p class="text-sm text-ink-muted">{{ __('No scan attached.') }}</p>
                        @endforelse

                        @if ($application->ai_model)
                            <p class="border-t border-line-soft pt-3 font-mono text-sm tracking-[0.06em] text-ink-muted">
                                {{ __('Read by :model on :date · :in in / :out out tokens', [
                                    'model' => $application->ai_model,
                                    'date' => $application->read_at?->timezone('Asia/Kolkata')->format('d/m/Y H:i'),
                                    'in' => number_format((int) $application->ai_input_tokens),
                                    'out' => number_format((int) $application->ai_output_tokens),
                                ]) }}
                            </p>
                        @endif
                    </div>
                </div>
            </x-card>
        @endif

        <div class="flex min-w-0 flex-col gap-6">
            <fieldset @disabled(! $editable) class="flex flex-col gap-6" data-guide="answers">
                @foreach ($sections as $section)
                    <x-card tone="raised" :lift="false" :title="$section['label']" wire:key="section-{{ $section['key'] }}">
                        <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                            @foreach ($section['fields'] as $fieldKey => $spec)
                                @php $flag = $pending[$fieldKey] ?? null; @endphp
                                <div @class(['min-w-0', 'col-span-full' => $spec['field']['type'] === 'flag' || in_array($fieldKey, ['absent_parent', 'emergency_source', 'gender', 'admission_type_code', 'permanent_address'], true)])>
                                    @include('admissions.partials.field', [
                                        'key' => $fieldKey,
                                        'field' => $spec['field'],
                                        'options' => $spec['options'],
                                        'form' => $form,
                                        'live' => in_array($fieldKey, $live, true),
                                        'flag' => $flag,
                                    ])
                                    @if ($flag && $editable)
                                        <button type="button" wire:click="confirmField('{{ $fieldKey }}')" wire:loading.attr="disabled"
                                            class="t-label mt-2 border border-line-strong px-3 py-1.5 text-sm text-ink hover:border-copper hover:bg-surface-tint">
                                            {{ __('Looks right') }}
                                        </button>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        @if ($section['key'] === 'parents')
                            {{-- Brothers and sisters: link the family the way the admission form does. --}}
                            <div class="mt-8 flex flex-col gap-4 border-t border-line pt-6" data-guide="siblings">
                                <p class="t-overline text-ink-muted">{{ __('Brother or sister already in this school?') }}</p>
                                @if ($editable)
                                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                                        <div class="min-w-0 flex-1">
                                            <x-form.field name="siblingSearch" :label="__('Parent’s mobile, Parent ID, or a child’s name or admission number')" wire:model="siblingSearch" wire:keydown.enter.prevent="searchSiblings" />
                                        </div>
                                        <x-button type="button" variant="ghost" wire:click="searchSiblings">{{ __('Find') }}</x-button>
                                    </div>
                                @endif

                                @if ($siblingSearched)
                                    @forelse ($families as $family)
                                        <div wire:key="family-{{ $family->id }}" class="flex flex-col gap-2 border border-line-soft px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                            <div class="min-w-0 text-sm text-ink-soft">
                                                <span class="t-num font-medium text-ink">{{ $family->code }}</span>
                                                @foreach ($family->students as $child)
                                                    · {{ $child->fullName() }} ({{ $child->admission_no }})
                                                @endforeach
                                            </div>
                                            <x-button size="sm" wire:click="linkFamily({{ $family->id }})">{{ __('Link') }}</x-button>
                                        </div>
                                    @empty
                                        <p class="text-sm text-ink-muted">{{ __('No family found for that.') }}</p>
                                    @endforelse
                                @endif

                                @foreach ($linked as $sibling)
                                    <div wire:key="sibling-{{ $sibling->id }}" class="flex items-center justify-between gap-3 border-l-[3px] border-l-copper bg-surface-alt px-4 py-3">
                                        <div class="min-w-0">
                                            <p class="text-body font-medium text-ink">{{ $sibling->fullName() }}</p>
                                            <p class="text-sm text-ink-soft"><span class="t-num">{{ $sibling->admission_no }}</span> · {{ $sibling->family?->code }} · {{ $sibling->currentEnrollment?->classLabel() ?? __('not enrolled this session') }}</p>
                                        </div>
                                        @if ($editable)
                                            <x-button variant="ghost-danger" size="sm" wire:click="unlinkSibling({{ $sibling->id }})">{{ __('Unlink') }}</x-button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </x-card>
                @endforeach
            </fieldset>

            <x-card tone="raised" :lift="false" :title="__('Documents')" data-guide="documents">
                @if ($missing)
                    <div class="mb-4 border-l-[3px] border-l-error bg-error-fill px-4 py-3" role="alert">
                        <p class="t-overline text-error">{{ __('Missing') }}</p>
                        <p class="mt-1 text-body text-error">{{ implode(', ', $missing) }}</p>
                    </div>
                @endif
                @error('documents')
                    <p class="mb-4 text-body text-error" role="alert">{{ $message }}</p>
                @enderror
                <div class="flex flex-col">
                    @foreach ($requirements as $doc)
                        @php $attached = $documents->get($doc['code']); @endphp
                        @include('admissions.partials.document-row', [
                            'doc' => $doc,
                            'attached' => $attached,
                            'url' => $attached ? $documentUrls[$doc['code']] : null,
                            'editable' => $editable,
                        ])
                    @endforeach
                </div>
            </x-card>
        </div>
    </div>

    {{-- The decisions, in one bar that stays in reach at the foot of the
         screen while the fields scroll - and says why Approve is shut. --}}
    @if ($editable)
        <div data-guide="decision" class="sticky bottom-0 z-20 -mx-[var(--gutter)] -mb-12 flex flex-col gap-3 border-t border-line bg-surface-raised px-[var(--gutter)] py-3 sm:flex-row sm:items-center sm:justify-between">
            <p @class(['t-overline', 'text-success' => $canApprove, 'text-warning' => ! $canApprove])>
                @if ($canApprove)
                    {{ __('Ready to approve') }}
                @else
                    {{ collect([
                        $pendingCount ? trans_choice('{1}1 field to check|[2,*]:count fields to check', $pendingCount, ['count' => $pendingCount]) : null,
                        $missing ? trans_choice('{1}1 document missing|[2,*]:count documents missing', count($missing), ['count' => count($missing)]) : null,
                    ])->filter()->implode(' · ') }}
                @endif
            </p>
            <div class="flex flex-wrap gap-3">
                <x-button variant="ghost" size="sm" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save changes') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost-danger" size="sm" wire:click="askReject">{{ __('Reject') }}</x-button>
                <x-button size="sm" wire:click="askApprove" :disabled="! $canApprove">{{ __('Approve & admit') }}</x-button>
            </div>
        </div>
    @endif

    {{-- Approving admits a child: said plainly, with what will happen. --}}
    @if ($confirmingApprove)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="approve-dialog">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="approve-title">
                <h2 id="approve-title" class="t-title text-xl">{{ __('Admit :name?', ['name' => $application->fullName()]) }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('This creates the student record with an admission number, the parents and family, the enrolment in :class for :session, and copies the documents onto the record.', [
                        'class' => trim(($application->schoolClass?->name ?? '').' '.($application->section?->name ?? '')),
                        'session' => $application->academicSession?->name ?? '',
                    ]) }}
                </p>
                @if ($duplicates->isNotEmpty())
                    <p class="mt-3 text-sm leading-6 text-warning">{{ __('A student with the same name and date of birth, or Aadhaar, is already on the register. Make sure this is not the same child.') }}</p>
                @endif
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelApprove">{{ __('Cancel') }}</x-button>
                    <x-button wire:click="approve" wire:loading.attr="disabled" wire:target="approve">
                        <span wire:loading.remove wire:target="approve">{{ __('Admit student') }}</span>
                        <span wire:loading wire:target="approve">{{ __('Admitting…') }}</span>
                    </x-button>
                </div>
            </div>
        </div>
    @endif

    @if ($rejecting)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="reject-dialog">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="reject-title">
                <h2 id="reject-title" class="t-title text-xl">{{ __('Reject this application?') }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">{{ __('The applicant sees the reason on their status page.') }}</p>
                <div class="mt-4">
                    <x-form.textarea name="rejectReason" :label="__('Reason')" required wire:model="rejectReason" />
                </div>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelReject">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="reject" wire:loading.attr="disabled">{{ __('Reject application') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
