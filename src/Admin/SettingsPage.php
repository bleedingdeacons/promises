<?php

declare(strict_types=1);

namespace Promises\Admin;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Promises\Auth\ApiKey;
use Promises\Mcp\SiteIdentity;
use Promises\Settings\Settings;
use Warden\FailureThrottle;
use Warden\SingleKey\SingleKey;
use Warden\SingleKey\SingleKeyAdminSection;

/**
 * Promises → Settings.
 *
 * Four things an administrator needs: the endpoint URL to paste into a
 * client, a key to authenticate with, and the two switches that decide how
 * much this server gives away — whether contact details are masked, and
 * whether the rota can be written to.
 *
 * Lives under a top-level "Promises" menu rather than inside Settings. An MCP
 * server is a thing you administer — hand out a key, revoke it, decide what it
 * exposes — not a preference you set once, and the top-level entry is also
 * where any second screen would hang.
 *
 * Constructed outside Unity's container (promises.php registers it on
 * plugins_loaded) so the screen still loads when Unity is missing or
 * misconfigured. That is the case where an admin most needs to see something
 * other than a blank page, so the notice explaining it lives here too.
 */
class SettingsPage
{
    private const PAGE_SLUG = 'promises';
    private const SAVE_ACTION = 'promises_save_settings';

    /**
     * Prefixes the key panel's admin-post actions and its show-once
     * transient. "promises" keeps the names this page used before Warden:
     * promises_generate_key, promises_revoke_key, promises_new_key_{user}.
     */
    public const KEY_ACTION_PREFIX = 'promises';

    private Settings $settings;
    private SingleKey $key;
    private ?SingleKeyAdminSection $keySection = null;

    public function __construct(?Settings $settings = null, ?SingleKey $key = null)
    {
        $this->settings = $settings ?? new Settings();
        $this->key = $key ?? ApiKey::forSettings($this->settings);
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        $this->keySection()->register();
        add_action('admin_post_' . self::SAVE_ACTION, [$this, 'handleSave']);
    }

    /**
     * Warden's key panel: which key is live, the new key shown once, and
     * Generate / Regenerate / Revoke. A new key is held in a per-user
     * transient just long enough to survive the redirect, and deleted by the
     * render that shows it; storing it longer would undo hashing it.
     */
    public function keySection(): SingleKeyAdminSection
    {
        return $this->keySection ??= new SingleKeyAdminSection(
            $this->key,
            self::KEY_ACTION_PREFIX,
            admin_url('admin.php?page=' . self::PAGE_SLUG)
        );
    }

    public function registerMenu(): void
    {
        add_menu_page(
            __('Promises — MCP server', 'promises'),
            __('Promises', 'promises'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'render'],
            'dashicons-rest-api',
            81
        );

        // add_menu_page() auto-creates a first child repeating the parent's
        // label. Registering the same slug again renames that child to
        // "Settings" rather than adding a second item, so the menu reads
        // Promises → Settings and has room for a sibling later.
        add_submenu_page(
            self::PAGE_SLUG,
            __('Promises — MCP server', 'promises'),
            __('Settings', 'promises'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'render']
        );
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Promises.', 'promises'));
        }

        $settings = $this->settings->all();
        $endpoint = rest_url('promises/v1/mcp');

        // Taken before the panel renders, so the new key can also go into the
        // ready-to-paste command below; it is still shown only once.
        $newKey = $this->keySection()->takeNewKey();
        $shownKey = $newKey !== '' ? $newKey : '<your API key>';

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Promises — MCP server', 'promises') . '</h1>';

        if (!did_action('unity/loaded')) {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__(
                'Unity has not loaded, so the MCP endpoint is not registered. Promises reads all of its data through Unity; check that Unity is active and correctly configured.',
                'promises'
            );
            echo '</p></div>';
        }

        echo '<h2>' . esc_html__('Endpoint', 'promises') . '</h2>';
        echo '<p>' . esc_html__('Point your MCP client at this URL and send the API key as a bearer token.', 'promises') . '</p>';
        echo '<p><code style="user-select:all;">' . esc_html($endpoint) . '</code></p>';
        if (class_exists(FailureThrottle::class)) {
            echo '<p class="description">' . esc_html(sprintf(
                /* translators: 1: failed attempts allowed per address, 2: minutes in the window */
                __('After %1$d failed attempts within %2$d minutes, an address is refused without its key being checked until those minutes are up.', 'promises'),
                FailureThrottle::DEFAULT_MAX_FAILURES,
                intdiv(FailureThrottle::DEFAULT_WINDOW_SECONDS, 60)
            )) . '</p>';
        }

        echo '<h2>' . esc_html__('API key', 'promises') . '</h2>';
        $this->keySection()->render($newKey);
        $this->renderExpiry();

        $serverName = SiteIdentity::current()->mcpServerName();

        echo '<h2>' . esc_html__('Connect Claude Code', 'promises') . '</h2>';
        echo '<p>' . esc_html__('Register this site as an MCP server, available in every project:', 'promises') . '</p>';
        echo '<pre style="user-select:all;white-space:pre-wrap;background:#f6f7f7;padding:8px 12px;">'
            . esc_html(sprintf(
                'claude mcp add --scope user --transport http %s %s --header "Authorization: Bearer %s"',
                $serverName,
                $endpoint,
                $shownKey
            ))
            . '</pre>';
        echo '<p class="description">' . esc_html(sprintf(
            /* translators: %s: the suggested MCP server name */
            __('The name %s comes from this site\'s address, so the same command from another site — test, staging, live — adds a second server instead of replacing this one. One Claude Code session can use them all; each tool is prefixed with its server\'s name.', 'promises'),
            $serverName
        )) . '</p>';

        echo '<h2>' . esc_html__('What the server exposes', 'promises') . '</h2>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::SAVE_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '" />';
        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th scope="row">' . esc_html__('Mask contact details', 'promises') . '</th><td>';
        echo '<label><input type="checkbox" name="mask_pii" value="1" ' . checked($settings['mask_pii'], true, false) . ' /> ';
        echo esc_html__('Mask members\' personal email addresses and mobile numbers in tool output.', 'promises');
        echo '</label><p class="description">';
        echo esc_html__(
            'Recommended. Tool output is read by a language model and may be repeated into a transcript the client stores. Turn this off only if the client genuinely needs to contact members directly.',
            'promises'
        );
        echo '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Allow rota changes', 'promises') . '</th><td>';
        echo '<label><input type="checkbox" name="allow_rota_writes" value="1" ' . checked($settings['allow_rota_writes'], true, false) . ' /> ';
        echo esc_html__('Let the MCP client assign and unassign telephone responders in Trusted.', 'promises');
        echo '</label><p class="description">';
        echo esc_html__(
            'Off by default. With this on, a client can change who answers the helpline. Reading the rota is unaffected either way, and the tools do not appear at all unless Trusted is active.',
            'promises'
        );
        echo '</p></td></tr>';

        echo '<tr><th scope="row"><label for="promises-key-lifetime">' . esc_html__('Key lifetime', 'promises') . '</label></th><td>';
        echo '<select id="promises-key-lifetime" name="key_lifetime_months">';
        foreach (Settings::KEY_LIFETIME_CHOICES as $months) {
            echo '<option value="' . esc_attr((string) $months) . '"' . selected($settings['key_lifetime_months'], $months, false) . '>'
                . esc_html(self::lifetimeLabel($months)) . '</option>';
        }
        echo '</select><p class="description">';
        echo esc_html__(
            'How long the API key works after it is generated. Three months unless changed. The change applies to the key already issued too: lengthening it revives an expired key, shortening it may expire the key at once.',
            'promises'
        );
        echo '</p></td></tr>';

        echo '</tbody></table>';
        submit_button(__('Save settings', 'promises'));
        echo '</form>';

        echo '</div>';
    }

    /**
     * When the key expires, under the key panel.
     */
    private function renderExpiry(): void
    {
        $lifetime = ApiKey::lifetime($this->settings);

        if ($lifetime === null) {
            echo '<p class="description">' . esc_html__(
                'An older copy of the Warden library is loaded on this site, so keys do not expire. Update the other suite plugins (Integrity, Sentinel) to enforce the key lifetime.',
                'promises'
            ) . '</p>';

            return;
        }

        if (!$this->key->isIssued()) {
            return;
        }

        $createdAt = $this->key->createdAt();

        if (!$lifetime->expires()) {
            echo '<p>' . esc_html__('This key does not expire.', 'promises') . '</p>';
        } elseif ($lifetime->hasExpired($createdAt)) {
            echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
                /* translators: %s: when the key expired (UTC) */
                __('This key expired on %s UTC. Every request is refused until you generate a new key or lengthen the key lifetime below.', 'promises'),
                $lifetime->expiresAt($createdAt)
            )) . '</p></div>';
        } else {
            echo '<p>' . esc_html(sprintf(
                /* translators: %s: when the key expires (UTC) */
                __('This key expires on %s UTC. Generate a new one before then.', 'promises'),
                $lifetime->expiresAt($createdAt)
            )) . '</p>';
        }
    }

    private static function lifetimeLabel(int $months): string
    {
        if ($months === 0) {
            return __('Never expires', 'promises');
        }

        $label = sprintf(
            /* translators: %d: number of months */
            _n('%d month', '%d months', $months, 'promises'),
            $months
        );

        return $months === Settings::DEFAULT_KEY_LIFETIME_MONTHS
            ? sprintf(
                /* translators: %s: e.g. "3 months" */
                __('%s (default)', 'promises'),
                $label
            )
            : $label;
    }

    public function handleSave(): void
    {
        $this->authorise(self::SAVE_ACTION);

        // Unchecked checkboxes are absent from the POST body rather than
        // present-and-false, so both are read as "is the key there at all"
        // and never as a value.
        $this->settings->save([
            'mask_pii' => isset($_POST['mask_pii']),
            'allow_rota_writes' => isset($_POST['allow_rota_writes']),
            'key_lifetime_months' => Settings::lifetimeChoice(
                isset($_POST['key_lifetime_months']) ? sanitize_text_field(wp_unslash((string) $_POST['key_lifetime_months'])) : ''
            ),
        ]);

        $this->redirectBack();
    }

    /**
     * Capability plus nonce, or stop.
     */
    private function authorise(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage Promises.', 'promises'));
        }

        check_admin_referer($action);
    }

    private function redirectBack(): void
    {
        // admin.php, not options-general.php: the screen is a top-level menu
        // page now, and the old URL 404s.
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG));
        exit;
    }
}
