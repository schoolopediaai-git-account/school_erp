<?php

namespace App\Livewire\Concerns;

/**
 * A component whose rendered HTML goes out without its indentation (R-9).
 *
 * A grid repeats one row forty times, and Blade repeats that row's
 * indentation with it: on Marks entry half of every response was spaces
 * (PROJECT_PLAN 8.2 - the Livewire payload budget is 100 KB).
 *
 * Opt in by implementing this; AppServiceProvider runs the component's HTML
 * through App\Support\Html\Indentation::strip() after every render.
 */
interface CompactsHtml {}
