<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

use App\Enums\TransactionDirection;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

function lowestContrast(string $selector): string
{
    return <<<JS
    (() => {
        const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        const rgba = (value) => {
            canvas.clearRect(0, 0, 1, 1);
            canvas.fillStyle = value;
            canvas.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = canvas.getImageData(0, 0, 1, 1).data;

            return { r, g, b, a: a / 255 };
        };
        const over = (top, bottom) => {
            const a = top.a + bottom.a * (1 - top.a);

            return {
                r: (top.r * top.a + bottom.r * bottom.a * (1 - top.a)) / a,
                g: (top.g * top.a + bottom.g * bottom.a * (1 - top.a)) / a,
                b: (top.b * top.a + bottom.b * bottom.a * (1 - top.a)) / a,
                a,
            };
        };
        const luminance = ({ r, g, b }) => [r, g, b]
            .map((v) => (v /= 255) <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
            .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
        const ratioFor = (element) => {
            const layers = [];

            for (let node = element; node; node = node.parentElement) {
                const layer = rgba(getComputedStyle(node).backgroundColor);

                if (layer.a > 0) {
                    layers.push(layer);
                }
            }

            const background = layers.reduceRight((below, layer) => over(layer, below), { r: 255, g: 255, b: 255, a: 1 });
            const foreground = over(rgba(getComputedStyle(element).color), background);
            const [lighter, darker] = [luminance(foreground), luminance(background)].sort((a, b) => b - a);

            return (lighter + 0.05) / (darker + 0.05);
        };
        const elements = [...document.querySelectorAll('{$selector}')].filter((element) => element.offsetParent !== null);

        return elements.length > 0 && Math.min(...elements.map(ratioFor)) >= 4.5;
    })()
    JS;
}

it('keeps shell and money text at AA contrast', function (string $selector) {
    $this->actingAs(User::factory()->create());

    visit('/dashboard')
        ->assertScript(lowestContrast($selector))
        ->assertNoJavaScriptErrors();
})->with([
    'sidebar nav labels' => '[data-flux-sidebar-item] > div',
    'sidebar brand' => '[data-flux-sidebar-brand] span',
    'sidebar group heading' => '[data-flux-sidebar-group] > div:first-child div',
    'sidebar user footer' => '[data-flux-sidebar] button .truncate',
    'owed label' => '.mcard.owed .mlabel',
    'available label' => '.mcard.available .mlabel',
]);

it('keeps hovered sidebar labels at AA contrast', function () {
    $this->actingAs(User::factory()->create());

    visit('/dashboard')
        ->hover('a[data-flux-sidebar-item][href$="/accounts"]')
        ->assertScript(lowestContrast('a[data-flux-sidebar-item][href$="/accounts"] > div'))
        ->assertNoJavaScriptErrors();
});

it('keeps day totals on the payday cell at AA contrast', function (string $path) {
    $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(12, 0));

    $user = User::factory()->withPayCycle()->create();
    $account = Account::factory()->for($user)->create();
    $payday = $user->next_pay_date;

    Transaction::factory()->for($user)->for($account)->create(['direction' => TransactionDirection::Debit, 'post_date' => $payday]);
    Transaction::factory()->for($user)->for($account)->credit()->create(['post_date' => $payday]);

    $this->actingAs($user);

    visit($path)
        ->assertScript(lowestContrast('.cyc-day.payday .cyc-day-debit, .cyc-day.payday .cyc-day-credit, .cyc-day.payday .cyc-pip-amt'))
        ->assertNoJavaScriptErrors();
})->with(['/dashboard', '/calendar']);
