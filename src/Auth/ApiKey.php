<?php

declare(strict_types=1);

namespace Promises\Auth;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Promises\Settings\Settings;
use Warden\KeyFormat;
use Warden\SingleKey\KeyLifetime;
use Warden\SingleKey\SingleKey;

/**
 * The single API key that guards the MCP endpoint, from the Warden library.
 *
 * Replaces Promises' own ApiKeyManager, whose code Integrity and Sentinel each
 * also carried a copy of. Same shape as before — "prm_" and 64 hex
 * characters, the first 12 shown on screen, Argon2id-hashed into the settings
 * row — so every key issued before Warden still verifies.
 *
 * Deliberately one key, as before: Promises has one consumer shape, an MCP
 * client configured once by the admin who generated it. If that becomes
 * several clients with different reach, this moves to Integrity's shape —
 * a key table over Warden's KeyFormat, KeyHasher and KeyVerifier.
 */
final class ApiKey
{
    public const PREFIX = 'prm_';

    public static function forSettings(Settings $settings): SingleKey
    {
        return new SingleKey($settings, new KeyFormat(self::PREFIX));
    }

    /**
     * How long the key lives, from the settings screen; null when the loaded
     * Warden predates KeyLifetime (1.2), in which case keys do not expire.
     */
    public static function lifetime(Settings $settings): ?KeyLifetime
    {
        if (!class_exists(KeyLifetime::class)) {
            return null;
        }

        return new KeyLifetime($settings->keyLifetimeMonths());
    }
}
