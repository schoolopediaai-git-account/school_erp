<?php

namespace App\Livewire\SmartClass;

use App\Support\SmartClass\SmartClassModules;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Smart class -> Games / Quiz while there is nothing to open yet
 * (docs/design/smart-class-elibrary-plan.md 11.0): the message only, no
 * other buttons. The route gives the sub-module (`games` or `quiz`) and its
 * `can:` ability; SmartClassModules decides the rest, the same answer the
 * sidebar and the app get. A sub-module the person may not use is a 403.
 */
class ComingSoon extends Component
{
    public string $module = '';

    public function mount(string $module): void
    {
        $this->module = $module;

        abort_unless(app(SmartClassModules::class)->find(auth()->user(), $module) !== null, 403);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $module = app(SmartClassModules::class)->find(auth()->user(), $this->module);
        abort_if($module === null, 403);

        return view('livewire.smart-class.coming-soon', ['item' => $module]);
    }
}
