<?php

namespace App\Http\Middleware;

use App\Livewire\TextEditToggle;
use App\Support\Content\UiTextStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While the super admin has the pencil on, note every string this request
 * says, from its very first line (M22-08).
 *
 * The layout used to switch this on, but a full-page Livewire screen renders
 * its body before the layout around it: the cards, notes and paragraphs of
 * the screen were said before anybody was listening. Here it starts before
 * any of it, and on Livewire's own round trips too (a filter change).
 */
class CollectScreenText
{
    public function handle(Request $request, Closure $next): Response
    {
        if (session(TextEditToggle::SESSION_KEY) && $request->user()?->isSuperAdmin()) {
            app(UiTextStore::class)->collect();
        }

        return $next($request);
    }
}
