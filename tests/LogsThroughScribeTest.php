<?php

declare(strict_types=1);

/*
 * Promises logs through Scribe, so it works with any logger or none. The channel
 * each class writes to is what the log is searched by, so it stays the same.
 */

// No covers(): this checks how the classes are put together, not code they run.

it('logs through Scribe on its own channel', function (string $class, string $channel) {
    expect(class_uses($class))->toContain(\Scribe\HasLogger::class);

    $logChannel = new ReflectionMethod($class, 'logChannel');

    expect($logChannel->invoke(null))->toBe($channel);
})->with([
    'McpController' => [\Promises\Http\McpController::class, 'mcpcontroller'],
    'Server' => [\Promises\Mcp\Server::class, 'server'],
    'Plugin' => [\Promises\Plugin::class, 'plugin'],
    'AssignMemberTool' => [\Promises\Tools\Trusted\AssignMemberTool::class, 'assignmembertool'],
    'UnassignTool' => [\Promises\Tools\Trusted\UnassignTool::class, 'unassigntool'],
]);
