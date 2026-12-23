{{--
 | What is inside the open folder of Manage E-library (E15.1), like a file
 | explorer's "Details" view: the folders first (classes, subjects, chapters
 | or topics), then the folder's own PDFs. Columns on a wide screen (Name ·
 | Type · Size · Status · ⋯) from 1280 px; one line of details under the
 | name below that. A folder opens with a click; every row has a ⋯ menu.
 |
 | $folders  tree nodes inside the open folder (ElibraryTree)
 | $docs     the open folder's own PDFs and books (zips), or null where
 |           neither can go. A book row is manage-book-row.
--}}
@use('App\Livewire\SmartClass\Elibrary\Manage')

@php
    $lists = app(\App\Services\SmartClass\SmartClassSubjects::class);
    $typeWord = [
        'class' => __('Class'), 'subject' => __('Book'), 'chapter' => __('Chapter'), 'topic' => __('Topic'),
    ];
    // Literal trans_choice() calls, so Settings -> Content files these words.
    $insideWords = fn (string $type, int $n) => match ($type) {
        'class' => trans_choice('{0}no books|{1}1 book|[2,*]:count books', $n, ['count' => $n]),
        'subject' => trans_choice('{0}no chapters|{1}1 chapter|[2,*]:count chapters', $n, ['count' => $n]),
        'chapter' => trans_choice('{0}no topics|{1}1 topic|[2,*]:count topics', $n, ['count' => $n]),
        default => null,
    };
    $pdfWords = fn (int $n) => trans_choice('{0}no PDFs|{1}1 PDF|[2,*]:count PDFs', $n, ['count' => $n]);
    $questions = fn (string $type, string $name) => match ($type) {
        'class' => __('Remove the class “:name”? It leaves the E-library list.', ['name' => $name]),
        'subject' => __('Remove the book “:name”? It leaves the E-library list.', ['name' => $name]),
        'chapter' => __('Remove the chapter “:name”?', ['name' => $name]),
        default => __('Remove the topic “:name”?', ['name' => $name]),
    };
    $grid = 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 xl:grid-cols-[minmax(0,1fr)_4.5rem_9.5rem_5.5rem_2.25rem]';

    $folderMenu = function (array $node, int $at, int $of) use ($canLists, $canContent, $lists, $questions) {
        $type = $node['type'];
        $id = $node['id'];
        $may = in_array($type, ['class', 'subject'], true) ? $canLists : $canContent;
        $name = ucfirst($type);
        $blocked = Manage::blockedBy($node, $lists);

        return [
            ['label' => __('Open'), 'click' => "open('{$type}', {$id})"],
            $may ? ['label' => __('Edit'), 'click' => "edit{$name}({$id})", 'dusk' => 'edit-'.$node['k']] : null,
            $may && $at > 0 ? ['label' => __('Move up'), 'click' => "move{$name}({$id}, -1)", 'dusk' => 'up-'.$node['k']] : null,
            $may && $at < $of - 1 ? ['label' => __('Move down'), 'click' => "move{$name}({$id}, 1)", 'dusk' => 'down-'.$node['k']] : null,
            $may ? ['label' => $node['on'] ? __('Hide from readers') : __('Show to readers'), 'click' => "toggle{$name}({$id})", 'dusk' => 'toggle-'.$node['k']] : null,
            // Something still inside: no question - the "no" (and what to remove first) comes straight back.
            $may ? ['label' => __('Remove'), 'click' => "remove{$name}({$id})", 'danger' => true, 'dusk' => 'remove-'.$node['k'],
                'confirm' => $blocked === null ? $questions($type, $node['name']) : null] : null,
        ];
    };

    $status = fn (bool $on) => $on
        ? '<span class="t-label inline-flex bg-success-fill px-1.5 py-0.5 text-xs text-success">'.e(__('Shown')).'</span>'
        : '<span class="t-label inline-flex bg-surface-sunk px-1.5 py-0.5 text-xs text-ink-muted">'.e(__('Hidden')).'</span>';
@endphp

<div role="table" aria-label="{{ __('Inside this folder') }}" dusk="elibrary-list">
    <div role="row" class="{{ $grid }} hidden border-b border-line bg-surface-sunk px-4 py-2.5 xl:grid">
        <span role="columnheader" class="t-overline text-ink-muted">{{ __('Name') }}</span>
        <span role="columnheader" class="t-overline text-ink-muted">{{ __('Type') }}</span>
        <span role="columnheader" class="t-overline text-ink-muted">{{ __('Size') }}</span>
        <span role="columnheader" class="t-overline text-ink-muted">{{ __('Status') }}</span>
        <span role="columnheader"><span class="sr-only">{{ __('Actions') }}</span></span>
    </div>

    <div role="rowgroup" wire:loading.class="opacity-60" wire:target="open,openTop,openUp">
        @foreach ($folders as $node)
            @php
                $inside = $node['type'] !== 'subject' || $canContent
                    ? $insideWords($node['type'], (int) $node['inside']) : null;
                $pdfs = $pdfWords((int) $node['pdfs']);
            @endphp
            <div role="row" wire:key="row-{{ $node['k'] }}" dusk="row-{{ $node['k'] }}"
                class="{{ $grid }} border-b border-line-soft px-3 py-2 transition-colors duration-150 hover:bg-surface-sunk lg:px-4">
                <button type="button" role="cell" wire:click="open('{{ $node['type'] }}', {{ $node['id'] }})" dusk="open-{{ $node['k'] }}"
                    class="flex min-w-0 items-center gap-3 py-1 text-left">
                    @if ($node['type'] === 'subject')
                        <x-elibrary.subject-icon :subject="$node['subject']" class="size-8" />
                    @else
                        <svg viewBox="0 0 20 20" class="size-8 shrink-0 text-copper" aria-hidden="true">
                            <path fill="currentColor" opacity=".7" d="M2 4h6l2 2h8v10H2z" />
                            <path fill="currentColor" d="M2 8h16v8H2z" />
                        </svg>
                    @endif
                    <span class="flex min-w-0 flex-col">
                        <span class="text-body font-medium break-words text-ink">{{ $node['name'] }}</span>
                        <span class="t-num text-sm text-ink-muted xl:hidden">
                            {{ collect([$typeWord[$node['type']], $inside, $pdfs])->filter()->implode(' · ') }}
                            @unless ($node['on'])· <span class="text-ink-soft">{{ __('Hidden') }}</span>@endunless
                        </span>
                        @if ($inside !== null && $node['inside'] > 0)
                            <span class="t-num hidden text-sm text-ink-muted xl:block">{{ $inside }}</span>
                        @endif
                    </span>
                </button>
                <span role="cell" class="hidden text-sm text-ink-soft xl:block">{{ $typeWord[$node['type']] }}</span>
                <span role="cell" class="t-num hidden text-sm whitespace-nowrap text-ink-soft xl:block">{{ $pdfs }}</span>
                <span role="cell" class="hidden xl:block">{!! $status($node['on']) !!}</span>
                <span role="cell" class="flex justify-end">
                    <x-row-actions dots menu :label="__('More for :name', ['name' => $node['name']])" :actions="$folderMenu($node, $loop->index, $loop->count)" dusk="menu-{{ $node['k'] }}" />
                </span>
            </div>
        @endforeach

        @foreach ($docs ?? [] as $pdf)
            @if ($pdf->isBook())
                @include('livewire.smart-class.elibrary.manage-book-row', ['book' => $pdf])
                @continue
            @endif
            @php
                $about = collect([
                    $pdf->isGeneral() ? collect([$pdf->author, $pdf->language])->filter()->implode(' · ') : null,
                    __('For :who', ['who' => Manage::readersOf($pdf)->implode(', ')]),
                    __('Uploaded by :name on :date', ['name' => $names[$pdf->uploaded_by] ?? __('Unknown'), 'date' => $pdf->created_at?->format('d/m/Y')]),
                ])->filter()->implode(' · ');
                $size = collect([
                    $pdf->page_count ? trans_choice('{1}1 page|[2,*]:count pages', $pdf->page_count, ['count' => $pdf->page_count]) : null,
                    \App\Services\Chat\ChatFiles::sizeLabel($pdf->file_size),
                ])->filter()->implode(' · ');
            @endphp
            <div role="row" wire:key="pdf-{{ $pdf->id }}" dusk="pdf-{{ $pdf->id }}"
                class="{{ $grid }} border-b border-line-soft px-3 py-2 transition-colors duration-150 hover:bg-surface-sunk lg:px-4">
                <div role="cell" class="flex min-w-0 items-center gap-3 py-1">
                    @if ($pdf->cover_path)
                        <img src="{{ route('smartclass.elibrary.manage.cover', $pdf->id) }}" alt="" loading="lazy"
                            class="h-10 w-8 shrink-0 border border-line object-cover">
                    @else
                        <span class="flex h-10 w-8 shrink-0 items-end justify-center border border-line-strong bg-surface-raised pb-1" aria-hidden="true">
                            <span class="t-label bg-copper px-0.5 text-[0.5625rem] leading-3 text-ink-invert">PDF</span>
                        </span>
                    @endif
                    <span class="flex min-w-0 flex-col">
                        <a href="{{ route('smartclass.elibrary.manage.file', $pdf->id) }}" target="_blank" rel="noopener"
                            class="text-body font-medium break-words text-ink hover:text-copper-text hover:underline">{{ $pdf->title }}</a>
                        <span class="t-num text-sm text-ink-muted xl:hidden">
                            {{ collect([__('PDF'), $size])->filter()->implode(' · ') }}
                            @unless ($pdf->is_active)· <span class="text-ink-soft">{{ __('Hidden') }}</span>@endunless
                        </span>
                        <span class="text-sm break-words text-ink-muted">{{ $about }}</span>
                    </span>
                </div>
                <span role="cell" class="hidden text-sm text-ink-soft xl:block">{{ __('PDF') }}</span>
                <span role="cell" class="t-num hidden text-sm whitespace-nowrap text-ink-soft xl:block">{{ $size }}</span>
                <span role="cell" class="hidden xl:block">{!! $status($pdf->is_active) !!}</span>
                <span role="cell" class="flex justify-end">
                    <x-row-actions dots menu :label="__('More for :name', ['name' => $pdf->title])" dusk="menu-pdf-{{ $pdf->id }}" :actions="[
                        ['label' => __('Open'), 'href' => route('smartclass.elibrary.manage.file', $pdf->id), 'navigate' => false, 'target' => '_blank'],
                        ['label' => __('Edit'), 'click' => 'editDocument('.$pdf->id.')', 'dusk' => 'edit-pdf-'.$pdf->id],
                        ['label' => __('Replace file'), 'click' => 'startReplace('.$pdf->id.')', 'dusk' => 'replace-pdf-'.$pdf->id],
                        $loop->first ? null : ['label' => __('Move up'), 'click' => 'moveDocument('.$pdf->id.', -1)', 'dusk' => 'up-pdf-'.$pdf->id],
                        $loop->last ? null : ['label' => __('Move down'), 'click' => 'moveDocument('.$pdf->id.', 1)', 'dusk' => 'down-pdf-'.$pdf->id],
                        ['label' => $pdf->is_active ? __('Hide from readers') : __('Show to readers'), 'click' => 'toggleActive('.$pdf->id.')', 'dusk' => 'toggle-pdf-'.$pdf->id],
                        ['label' => __('Remove'), 'click' => 'removeDocument('.$pdf->id.')', 'danger' => true, 'dusk' => 'remove-pdf-'.$pdf->id,
                            'confirm' => __('Remove “:title”? Readers will no longer see it.', ['title' => $pdf->title])],
                    ]" />
                </span>
            </div>
        @endforeach
    </div>
</div>
