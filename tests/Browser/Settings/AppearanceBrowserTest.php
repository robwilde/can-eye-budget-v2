<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

use App\Models\User;

function textIsDark(string $selector): string
{
    return <<<JS
    (() => {
        const context = document.createElement('canvas').getContext('2d');
        context.fillStyle = getComputedStyle(document.querySelector('{$selector}')).color;
        context.fillRect(0, 0, 1, 1);
        const [r, g, b] = context.getImageData(0, 0, 1, 1).data;

        return r < 160 && g < 160 && b < 160;
    })()
    JS;
}

it('stays light for a stored theme under a dark OS scheme', function (string $theme, string $path, string $selector) {
    $user = User::factory()->create();
    $user->updatePreferences(['theme' => $theme]);

    $this->actingAs($user);

    visit($path)->inDarkMode()
        ->assertScript("document.documentElement.classList.contains('dark')", false)
        ->assertScript(textIsDark($selector))
        ->assertNoJavaScriptErrors();
})->with([
    'dark on settings' => ['dark', '/settings/profile', 'h1[data-flux-heading]'],
    'dark on dashboard' => ['dark', '/dashboard', '[data-testid="dashboard-period-label"]'],
    'system on settings' => ['system', '/settings/profile', 'h1[data-flux-heading]'],
    'system on dashboard' => ['system', '/dashboard', '[data-testid="dashboard-period-label"]'],
]);

it('stays light when the browser storage is stale or refuses writes', function (string $beforePageScripts) {
    $this->actingAs(User::factory()->create());

    $page = visit('/settings/profile')->inDarkMode();
    $page->page()->context()->addInitScript($beforePageScripts);

    $page->refresh()
        ->assertScript("document.documentElement.classList.contains('dark')", false)
        ->assertScript(textIsDark('h1[data-flux-heading]'));
})->with([
    'a stored dark appearance' => ["window.localStorage.setItem('flux.appearance', 'dark')"],
    'a storage that throws on write' => ["window.localStorage.removeItem('flux.appearance'); Storage.prototype.setItem = () => { throw new DOMException('quota', 'QuotaExceededError'); }"],
    'a stored dark appearance and a storage that throws on write' => ["window.localStorage.setItem('flux.appearance', 'dark'); Storage.prototype.setItem = () => { throw new DOMException('quota', 'QuotaExceededError'); }"],
]);
