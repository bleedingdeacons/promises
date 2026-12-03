<?php

declare(strict_types=1);

namespace Promises\Settings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Warden\KeySet\KeySet;
use Warden\KeySet\KeySetStorage;

/**
 * Reads and writes the single wp_options row Promises owns.
 *
 * One row (PROMISES_OPTION_KEY), as Tamar and WhatsApp do, rather than an
 * option per field — it keeps uninstall to a single delete_option() and means
 * a partially-written settings form can never leave half the plugin
 * configured.
 *
 * It is also where Warden keeps the API keys: {@see KeySetStorage} over the
 * "api_keys" field, a list of key records (hashes, labels, auto-disable
 * timers — never a key itself).
 *
 * Defaults are chosen so that a freshly activated Promises exposes nothing it
 * shouldn't: no keys means the endpoint rejects everything, masking is on,
 * and the rota write tools are off.
 *
 * <b>Before 2.5</b> the row held one key (api_key_hash, api_key_prefix,
 * api_key_created_at) and a lifetime in months (key_lifetime_months).
 * {@see migrateLegacyKey()} moves that key into the list once, and the next
 * save drops the old fields.
 */
class Settings implements KeySetStorage
{
    /** The label the key carried over from before 2.5 is given. */
    public const LEGACY_KEY_LABEL = 'Original key';

    /**
     * The stored shape. Every getter below falls back to these, so a missing
     * or truncated option row reads as "safe defaults" rather than as null.
     *
     * @var array{
     *     api_keys: list<array<mixed>>,
     *     mask_pii: bool,
     *     allow_rota_writes: bool
     * }
     */
    private const DEFAULTS = [
        'api_keys' => [],
        // On by default: tool output goes to a language model, not just to the
        // client that holds the key. See Utils\Mask.
        'mask_pii' => true,
        // Off by default. Reading the rota is a low-stakes thing to get wrong;
        // reassigning a helpline shift is not, so an admin has to opt in.
        'allow_rota_writes' => false,
    ];

    /**
     * @return array{
     *     api_keys: list<array<mixed>>,
     *     mask_pii: bool,
     *     allow_rota_writes: bool
     * }
     */
    public function all(): array
    {
        $stored = $this->stored();
        $keys = $stored['api_keys'] ?? [];

        return [
            'api_keys' => is_array($keys) ? array_values(array_filter($keys, 'is_array')) : [],
            'mask_pii' => isset($stored['mask_pii']) ? (bool) $stored['mask_pii'] : self::DEFAULTS['mask_pii'],
            'allow_rota_writes' => isset($stored['allow_rota_writes']) ? (bool) $stored['allow_rota_writes'] : self::DEFAULTS['allow_rota_writes'],
        ];
    }

    /**
     * Merge the given keys into the stored row, leaving the rest alone.
     *
     * @param array<string, mixed> $values
     */
    public function save(array $values): bool
    {
        $merged = array_merge($this->all(), array_intersect_key($values, self::DEFAULTS));

        return (bool) update_option(PROMISES_OPTION_KEY, $merged);
    }

    // ── KeySetStorage (Warden) ──

    public function keyRecords(): array
    {
        return $this->all()['api_keys'];
    }

    public function storeKeyRecords(array $records): void
    {
        $this->save(['api_keys' => $records]);
    }

    public function maskPii(): bool
    {
        return $this->all()['mask_pii'];
    }

    public function allowRotaWrites(): bool
    {
        return $this->all()['allow_rota_writes'];
    }

    // ── Before 2.5 ──

    /**
     * Move the single key stored before 2.5 into $keys, once.
     *
     * The key keeps working: it is imported with its hash and creation time,
     * labelled "Original key", with an auto-disable period matching the old
     * lifetime (three months unless it was changed) counted from now. A key
     * the old lifetime had already expired — on a site running 2.3, which
     * enforced it — comes across disabled, so moving to 2.5 does not bring it
     * back without someone pressing Enable.
     *
     * Does nothing when there is no old key, or once the list has keys.
     */
    public function migrateLegacyKey(KeySet $keys): void
    {
        $stored = $this->stored();
        $hash = isset($stored['api_key_hash']) && is_string($stored['api_key_hash']) ? $stored['api_key_hash'] : '';

        if ($hash === '' || !$keys->isEmpty()) {
            return;
        }

        $months = self::legacyMonths($stored['key_lifetime_months'] ?? null);
        $createdAt = isset($stored['api_key_created_at']) && is_string($stored['api_key_created_at']) ? $stored['api_key_created_at'] : '';

        $record = $keys->import(
            $hash,
            isset($stored['api_key_prefix']) && is_string($stored['api_key_prefix']) ? $stored['api_key_prefix'] : '',
            $createdAt,
            self::LEGACY_KEY_LABEL,
            $months === 0 ? 0 : self::monthsInSeconds($months)
        );

        // Only a site that was enforcing a lifetime refused the key: the row
        // has key_lifetime_months only once a version with expiry (2.3) has
        // saved it. Before that, a key of any age worked, and must keep working.
        $enforced = array_key_exists('key_lifetime_months', $stored);

        if ($record !== null && $enforced && $months > 0 && self::legacyKeyExpired($createdAt, $months, $keys->now())) {
            $keys->disable($record->id);
        }
    }

    /** @return array<mixed> */
    private function stored(): array
    {
        $stored = get_option(PROMISES_OPTION_KEY, []);

        return is_array($stored) ? $stored : [];
    }

    /** The lifetime choices before 2.5 were 1, 3, 6 and 12 months, or 0 for never; three by default. */
    private static function legacyMonths(mixed $value): int
    {
        return is_numeric($value) && in_array((int) $value, [1, 3, 6, 12, 0], true) ? (int) $value : 3;
    }

    private static function monthsInSeconds(int $months): int
    {
        return $months === 12 ? 365 * DAY_IN_SECONDS : $months * 30 * DAY_IN_SECONDS;
    }

    private static function legacyKeyExpired(string $createdAt, int $months, int $now): bool
    {
        $created = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt, new \DateTimeZone('UTC'));

        return $created === false || $now >= $created->modify(sprintf('+%d months', $months))->getTimestamp();
    }
}
