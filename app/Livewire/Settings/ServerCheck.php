<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Support\Diagnostics\ServerCheck as Checks;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings -> Server check: why pages on this server are slow, read from the
 * browser because the live host has no shell (App\Support\Diagnostics\
 * ServerCheck does the reading).
 *
 * "This request" splits the time of the request that drew the page - the
 * first load, or the last "Check again" - into the database (every query of
 * the request, Connection::totalQueryDuration) and the rest, PHP and Laravel.
 * It is taken before the checks below run, so their test queries are not
 * counted.
 *
 * Read-only. Super admin's alone (settings.server-check, Abilities::SUPER_ADMIN_ONLY).
 */
class ServerCheck extends Component
{
    public const ABILITY = 'settings.server-check';

    public function mount(): void
    {
        $this->authorize(self::ABILITY);
    }

    /** Draws the page again, so every figure is measured afresh. */
    #[Can(self::ABILITY)]
    public function recheck(): void {}

    #[Layout('components.layouts.app')]
    public function render(Checks $checks)
    {
        $request = $this->thisRequest();
        $sections = $checks->sections();
        $warnings = collect($sections)->flatMap(fn (array $s) => $s['lines'])->where('state', Checks::WARN)->count();

        return view('livewire.settings.server-check', [
            'request' => $request,
            'sections' => $sections,
            'warnings' => $warnings,
            'opcacheOn' => $checks->opcacheOn(),
            'checks' => $checks,
        ])->title(__('Server check'));
    }

    /**
     * Milliseconds of this request so far: in all, in the database (every
     * query of the request), and the rest - PHP and Laravel.
     *
     * @return array{total: float, db: float, php: float}
     */
    private function thisRequest(): array
    {
        $start = defined('LARAVEL_START') ? (float) LARAVEL_START : (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $total = max(0.0, (microtime(true) - $start) * 1000);
        $db = min($total, (float) DB::connection()->totalQueryDuration());

        return ['total' => $total, 'db' => $db, 'php' => max(0.0, $total - $db)];
    }
}
