<?php

use App\Models\User;
use App\Support\Navigation\Menu;
use Illuminate\Support\Facades\Route;
use Laravel\Dusk\Browser;

/*
| Every page in the menu, plus the forms behind it, opened once at desktop and
| screenshotted - the sweep for anything that sits badly on the page colour,
| run after a change to the look. Opens pages only; saves nothing.
|
| Screenshots land in tests/Browser/screenshots/tour-*.png.
*/

it('opens every page without a sideways scroll', function () {
    $routes = collect(Menu::sections())->flatten(1)
        ->filter(fn (array $item) => $item['ready'] && $item['route'])
        ->pluck('route')
        ->merge(['students.create', 'staff.create'])
        ->filter(fn (string $name) => Route::has($name))
        // TOUR_ONLY=settings.classes,students.index checks just those pages.
        ->when(getenv('TOUR_ONLY'), fn ($routes, $only) => $routes->intersect(explode(',', $only)))
        ->unique()
        ->values()
        ->mapWithKeys(fn (string $name) => [str_replace('.', '-', $name) => route($name, [], false)]);

    // TOUR_URLS=grid=/attendance?class=1&section=2 screenshots views behind a
    // parameter - a register, a marks sheet - that no menu entry opens.
    foreach (array_filter(explode(';', (string) getenv('TOUR_URLS'))) as $pair) {
        [$shot, $url] = explode('=', $pair, 2);
        $routes[$shot] = $url;
    }

    $this->browse(function (Browser $browser) use ($routes) {
        $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail())
            ->resize(1440, 1900);

        foreach ($routes as $shot => $url) {
            $browser->visit($url)->pause(1400);

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
                ->toBeLessThanOrEqual(0, "{$shot} scrolls sideways");

            $browser->screenshot('tour-'.$shot);
        }
    });
});
