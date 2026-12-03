<?php

declare(strict_types=1);

namespace Promises\Tests\Mcp;

use Promises\Mcp\SiteIdentity;

/*
 * The Claude Code server name the settings screen suggests: from the site's
 * address, so test, staging and live each get their own server.
 */

it('names the server after the site address', function (string $url, string $name) {
    expect((new SiteIdentity($url))->mcpServerName())->toBe($name);
})->with([
    'subdirectory' => ['https://aa-bristol.org/amber/', 'promises-aa-bristol-org-amber'],
    'subdomain' => ['https://staging62.aa-bristol.org/', 'promises-staging62-aa-bristol-org'],
    'upper case' => ['https://Example.ORG/', 'promises-example-org'],
    'no address' => ['', 'promises'],
]);

it('reads the current site from home_url', function () {
    expect(SiteIdentity::current()->mcpServerName())->toStartWith('promises-');
});
