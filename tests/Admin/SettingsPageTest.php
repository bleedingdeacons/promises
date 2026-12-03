<?php

declare(strict_types=1);

namespace Promises\Tests\Admin;

use BleedingDeacons\WpMocks\WpState;
use Promises\Admin\SettingsPage;

/*
 * Where the settings screen hangs in the admin menu.
 *
 * The screen itself is excluded from coverage — it is form markup and
 * admin-post handlers that end in wp_safe_redirect() + exit — but its menu
 * registration is neither of those things, and it is the part that decides
 * whether an admin can find the API key at all. It moved out of Settings to a
 * top-level menu, so the shape is worth pinning: two calls against one slug,
 * because the second renames the child add_menu_page() creates rather than
 * adding a second item.
 */

it('registers a top-level Promises menu', function () {
    (new SettingsPage())->registerMenu();

    expect(WpState::$menus[0])
        ->type->toBe('menu')
        ->slug->toBe('promises')
        ->title->toBe('Promises')
        ->cap->toBe('manage_options');
});

it('makes the settings screen the first child of that menu', function () {
    (new SettingsPage())->registerMenu();

    expect(WpState::$menus)->toHaveCount(2);

    $submenu = WpState::$menus[1];

    expect($submenu)
        ->type->toBe('submenu')
        ->parent->toBe('promises')
        ->title->toBe('Settings')
        ->cap->toBe('manage_options');
});

// The submenu has to reuse the parent's slug. A different one would leave
// the auto-generated "Promises" child in place and add "Settings" beside
// it, so the menu would list the same screen twice.
it('reuses the parent slug for the child so it renames rather than duplicates', function () {
    (new SettingsPage())->registerMenu();

    expect(WpState::$menus[1]['slug'])->toBe(WpState::$menus[0]['slug']);
});

/*
 * The Connect Claude Code section: a ready-to-paste `claude mcp add` command,
 * with the new key in it the one time the key is shown.
 */
function renderPromisesSettings(SettingsPage $page): string
{
    // The one admin template function wp-mocks does not provide; what it
    // prints is not what these tests are about.
    \Brain\Monkey\Functions\when('submit_button')->justReturn(null);

    ob_start();
    $page->render();

    return (string) ob_get_clean();
}

it('offers a claude mcp add command with a placeholder until a key is generated', function () {
    $html = renderPromisesSettings(new SettingsPage());

    expect($html)->toContain('Connect Claude Code')
        ->toContain('claude mcp add --scope user --transport http promises-')
        ->toContain('/wp-json/promises/v1/mcp --header &quot;Authorization: Bearer &lt;your API key&gt;&quot;');
});

it('puts a new key into the command once, alongside the panel', function () {
    $page = new SettingsPage();
    $_POST = ['label' => 'Laptop', 'auto_disable_after' => '2592000'];
    $page->keySection()->handleAdd();
    $_POST = [];

    $first = renderPromisesSettings($page);
    $second = renderPromisesSettings(new SettingsPage());

    preg_match_all('/prm_[0-9a-f]{64}/', $first, $m);

    expect(array_unique($m[0]))->toHaveCount(1)
        ->and($first)->toContain('Bearer ' . $m[0][0])
        ->and($second)->not->toContain($m[0][0])
        ->and($second)->toContain('Bearer &lt;your API key&gt;')
        ->and($second)->toContain('Laptop');
});

it('lists the keys with their time left and drops the old lifetime setting', function () {
    $html = renderPromisesSettings(new SettingsPage());

    expect($html)->toContain('API keys')
        ->toContain('No keys have been added')
        ->not->toContain('key_lifetime_months');
});
