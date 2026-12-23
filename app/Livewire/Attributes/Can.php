<?php

namespace App\Livewire\Attributes;

use App\Support\Access\PageActions;
use Attribute;
use Illuminate\Support\Facades\Gate;
use Livewire\Attribute as LivewireAttribute;

/**
 * A button press that needs one of a page's actions - `#[Can('students.view:add')]`
 * on the Livewire method that adds, edits or deletes.
 *
 * Settings -> Permissions splits every page into View (opening it, the route's
 * `can:`) and, where the page has them, Add, Edit and Delete (App\Support\
 * Access\PageActions). The page opens for anybody with View; each button that
 * changes something asks for its own action here, on the server, on every
 * press - so a hidden button pressed from the browser console is refused the
 * same way.
 *
 * Refused, the method never runs and the person is told why in a toast, not
 * shown an error page: they were allowed on the page, only not to do this.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class Can extends LivewireAttribute
{
    public function __construct(public string $ability) {}

    public function call(array $params, callable $returnEarly): void
    {
        if (Gate::allows($this->ability)) {
            return;
        }

        $this->component->dispatch(
            'toast',
            message: __('You do not have permission to :action here. Ask the admin to give it on Settings → Permissions.', [
                'action' => mb_strtolower(PageActions::actionLabel($this->ability)),
            ]),
            variant: 'error',
        );

        $returnEarly();
    }
}
