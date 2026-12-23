<?php

namespace App\Livewire\Reports;

use App\Livewire\Attributes\Can;
use App\Models\SmartClass\Game;
use App\Services\SmartClass\GameReport as GameReportService;
use App\Support\Academics\ClassSectionOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Reports -> Game report (docs/design/smart-class-games-plan.md 7 Q6, 8,
 * 9.4): pick a class (and a section), and each student on this session's
 * roll shows how they played - plays, best and last score, best stars, last
 * played, or "Not played". A student clicked opens their whole history in
 * a drawer, newest first.
 *
 * Read-only and thin: every figure is the GameReport service's, which the
 * Excel file reads too. Class and Section are two dropdowns
 * (ClassSectionOptions); a new class always empties the section. A teacher
 * gets only the classes and sections they teach. The filters live in the
 * address, so a link reopens the same report.
 */
class GameReport extends Component
{
    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public ?int $game = null;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** The student whose history is open in the drawer. */
    #[Url(as: 'student')]
    public ?int $studentId = null;

    public function mount(): void
    {
        $this->authorize('games.report');

        $this->from = $this->validDate($this->from) ?? $this->service()->defaultFrom();
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
        $this->keepFiltersInScope();
    }

    /** A new class brings its own sections; the old one's is always dropped, and nothing is picked for the user. */
    public function updatedClass(): void
    {
        $this->section = null;
        $this->studentId = null;
        $this->keepFiltersInScope();
    }

    public function updatedSection(): void
    {
        $this->studentId = null;
        $this->keepFiltersInScope();
    }

    public function updatedGame(): void
    {
        if ($this->game !== null && ! Game::withTrashed()->whereKey($this->game)->exists()) {
            $this->game = null;
        }
    }

    public function updatedFrom(): void
    {
        $this->from = $this->validDate($this->from) ?? $this->service()->defaultFrom();
        $this->orderDates();
    }

    public function updatedTo(): void
    {
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
        $this->orderDates();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'game', 'studentId']);
        $this->from = $this->service()->defaultFrom();
        $this->to = now()->toDateString();
    }

    public function open(int $studentId): void
    {
        $this->authorize('games.report');

        if ($this->class === null || ! $this->service()->allowsStudent(auth()->user(), $this->class, $this->section, $studentId)) {
            return;
        }

        $this->studentId = $studentId;
    }

    public function closeHistory(): void
    {
        $this->studentId = null;
    }

    /** The students and every play of theirs in the range, as one workbook. */
    #[Can('games.report')]
    public function export(): ?StreamedResponse
    {
        if ($this->class === null) {
            return null;
        }

        $classes = $this->classes();
        $name = Str::slug(($classes[$this->class] ?? 'class').' '.($this->sections()[$this->section] ?? '')) ?: 'class';

        return $this->service()->download(
            $this->service()->students(auth()->user(), $this->class, $this->section),
            $this->filters(),
            'game-report-'.$name.'-'.$this->from.'-to-'.$this->to.'.xlsx',
        );
    }

    /** @return array{game_id: ?int, from: string, to: string} */
    private function filters(): array
    {
        return ['game_id' => $this->game, 'from' => $this->from, 'to' => $this->to];
    }

    /** A class or section in the address this person may not open is dropped, not obeyed. */
    private function keepFiltersInScope(): void
    {
        if ($this->class !== null && ! array_key_exists($this->class, $this->classes())) {
            $this->class = null;
        }

        if ($this->section !== null && ! array_key_exists($this->section, $this->sections())) {
            $this->section = null;
        }

        if ($this->studentId !== null && ($this->class === null
            || ! $this->service()->allowsStudent(auth()->user(), $this->class, $this->section, $this->studentId))) {
            $this->studentId = null;
        }
    }

    /** @return array<int, string> */
    private function classes(): array
    {
        return app(ClassSectionOptions::class)->classes(auth()->user());
    }

    /** @return array<int, string> */
    private function sections(): array
    {
        return app(ClassSectionOptions::class)->sections($this->class, auth()->user());
    }

    private function orderDates(): void
    {
        if ($this->from > $this->to) {
            [$this->from, $this->to] = [$this->to, $this->from];
        }
    }

    private function service(): GameReportService
    {
        return app(GameReportService::class);
    }

    private function validDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = $this->service();
        $students = $this->class === null ? collect() : $service->students(auth()->user(), $this->class, $this->section);
        $open = $this->studentId === null ? null : $students->first(fn ($e) => (int) $e->student_id === $this->studentId);

        return view('livewire.reports.game-report', [
            'classes' => $this->classes(),
            'sections' => $this->sections(),
            'games' => $service->gameOptions(),
            'students' => $students,
            'stats' => $service->stats($students, $this->filters()),
            'open' => $open,
            'history' => $open === null ? null : $service->history((int) $open->student_id),
        ]);
    }
}
