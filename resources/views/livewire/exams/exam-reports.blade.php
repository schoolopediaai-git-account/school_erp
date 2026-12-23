<div class="flex flex-col gap-5 sm:gap-8">
    {{-- A page a report, each its own entry under Exam reports in the sidebar
         (owner, 2026-09-30). --}}
    <x-page-header :title="$heading['title']" :subtitle="$heading['subtitle']" />

    @if ($tab === 'notes')
        @include('livewire.exams.exam-reports.notes')
    @elseif ($tab === 'rules' && $canEdit)
        @include('livewire.exams.exam-reports.rules')
    @else
        @include('livewire.exams.exam-reports.reports')
    @endif
</div>
