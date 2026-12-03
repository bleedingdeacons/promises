<?php

declare(strict_types=1);

namespace Promises\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which site this MCP server is, for the Claude Code server name the settings
 * screen suggests.
 *
 * One Claude Code session can be connected to several Promises servers at
 * once — a test bed, staging, the live site — and every one offers the same
 * tool names. Claude Code keeps them apart by server name, so the suggested
 * name comes from the site's address rather than a bare "promises", which a
 * second site's command would overwrite. Sentinel's SiteIdentity does the
 * same for its server.
 */
final class SiteIdentity
{
    public function __construct(
        public readonly string $url,
    ) {
    }

    /**
     * This WordPress site, by its home URL.
     */
    public static function current(): self
    {
        return new self((string) home_url('/'));
    }

    /**
     * A Claude Code MCP server name for this site: "promises-" and the site's
     * host and path as a slug, e.g. "promises-aa-bristol-org-amber".
     *
     * From the address, not the title: a test copy usually shares the live
     * site's title, and two sites with one name would collide.
     */
    public function mcpServerName(): string
    {
        $host = (string) (parse_url($this->url, PHP_URL_HOST) ?? '');
        $path = (string) (parse_url($this->url, PHP_URL_PATH) ?? '');
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $host . $path), '-'));

        return $slug === '' ? 'promises' : 'promises-' . $slug;
    }
}
