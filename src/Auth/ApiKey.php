<?php

declare(strict_types=1);

namespace Promises\Auth;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Promises\Settings\Settings;
use Warden\KeyFormat;
use Warden\KeySet\KeySet;

/**
 * The API keys that guard the MCP endpoint, from the Warden library.
 *
 * Several keys, one per person or machine, each with a label, its own
 * auto-disable timer and an on/off switch (Warden 1.3's KeySet). Same key
 * shape as always — "prm_" and 64 hex characters, the first 12 shown on
 * screen, Argon2id-hashed into the settings row — so the single key issued
 * before 2.5, moved into the list by {@see Settings::migrateLegacyKey()},
 * still verifies.
 */
final class ApiKey
{
    public const PREFIX = 'prm_';

    public static function keysFor(Settings $settings): KeySet
    {
        $keys = new KeySet($settings, new KeyFormat(self::PREFIX));
        $settings->migrateLegacyKey($keys);

        return $keys;
    }
}
