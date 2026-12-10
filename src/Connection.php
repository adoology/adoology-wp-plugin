<?php

/**
 * Adoology channel connection lifecycle.
 */

namespace Adoology;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

class Connection
{
    const HEALTH_HOOK = 'adoology_connection_health_check';

    /** Most list pages read while looking for this store (25 per page). */
    const LIST_MAX_PAGES = 40;

    const KEY_DESCRIPTION = 'Adoology Connector';

    const KEY_DESCRIPTION_PREFIX = 'Adoology Connector ';

    const LEGACY_KEY_DESCRIPTION_PREFIX = 'Adoology - API (';

    const WEBHOOK_NAME_PREFIX = 'Adoology ';

    const WEBHOOK_NAMES = [
        'Adoology customer.created',
        'Adoology customer.deleted',
        'Adoology customer.updated',
        'Adoology order.created',
        'Adoology order.deleted',
        'Adoology order.updated',
        'Adoology product.created',
        'Adoology product.deleted',
        'Adoology product.updated',
        'Adoology: customer.created',
        'Adoology: customer.deleted',
        'Adoology: customer.updated',
        'Adoology: order.created',
        'Adoology: order.deleted',
        'Adoology: order.updated',
        'Adoology: product.created',
        'Adoology: product.deleted',
        'Adoology: product.updated',
    ];

    /**
     * Register scheduled callbacks.
     */
    public static function register()
    {
        add_action(self::HEALTH_HOOK, [self::class, 'health_check']);
    }

    /**
     * Whether a channel connection has been created.
     *
     * @return bool
     */
    public static function is_connected()
    {
        return self::connection_id() !== '';
    }

    /**
     * Local connection ID.
     *
     * @return string
     */
    public static function connection_id()
    {
        $connection_id = (string) Options::get('adoology_connection_id', '');

        return self::is_valid_connection_id($connection_id) ? $connection_id : '';
    }

    /**
     * Validate a backend ULID before using it in a URL.
     *
     * @param  mixed  $connection_id  Connection ID.
     * @return bool
     */
    public static function is_valid_connection_id($connection_id)
    {
        return is_string($connection_id) && (bool) preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $connection_id);
    }

    /**
     * Connect this store by finding its existing channel in Adoology.
     *
     * Read-only: lists the workspace's channel connections with
     * GET /v1/channel-connections and looks for the WooCommerce connection
     * whose store URL is this site's URL. When one is found, this store is
     * connected to it (its ID and status are saved locally). Nothing is
     * ever created in Adoology: no POST is sent. The channel itself is
     * added and managed in the Adoology panel.
     *
     * @return true|WP_Error
     */
    public static function connect()
    {
        if (!Crypto::is_available()) {
            return self::fail(new WP_Error('adoology_crypto_unavailable', __('OpenSSL AES-256-GCM support is required before connecting.', 'adoology-for-woocommerce')));
        }

        $token = ApiClient::token();
        if (is_wp_error($token)) {
            return self::fail($token);
        }
        if (!ApiClient::is_valid_token($token)) {
            return self::fail(new WP_Error('adoology_no_token', __('Save a valid Adoology workspace API key before connecting.', 'adoology-for-woocommerce')));
        }

        $site_url = self::site_url();
        $connection = self::find_site_connection($site_url);
        if (is_wp_error($connection)) {
            return self::fail($connection);
        }
        if ($connection === null) {
            return self::fail(new WP_Error('adoology_connection_not_found', sprintf(
                /* translators: %s: this store's URL. */
                __('No WooCommerce connection for %s was found in this Adoology workspace. Add this store in Adoology first, then click Connect Store again.', 'adoology-for-woocommerce'),
                $site_url
            )));
        }

        $connection_id = (string) $connection['id'];
        $previous_id = self::connection_id();
        if ($previous_id !== '' && !hash_equals(strtoupper($previous_id), strtoupper($connection_id))) {
            // A secret saved for another connection must not sign for this one.
            Options::delete('adoology_webhook_secret');
        }
        Options::update('adoology_connection_id', $connection_id);
        self::store_backend_state(['data' => $connection]);
        // The list lookup carries no secrets; the single-connection read
        // supplies the signing secret. If it fails, the hourly check retries.
        self::refresh_status();
        Options::delete('adoology_create_idempotency_key');
        Options::delete('adoology_last_error');

        return true;
    }

    /**
     * Keep the connection's signing secret from an authenticated
     * single-connection read (meta.webhook_secret). Adoology signs
     * plugin_updated and blocklist events with it. A missing value keeps
     * the stored secret; a different valid value replaces it (rotation).
     *
     * @param  mixed  $response  GET /channel-connections/{id} response.
     * @return bool Whether a secret was stored.
     */
    private static function store_signing_secret($response)
    {
        $secret = is_array($response) && isset($response['meta']['webhook_secret']) ? $response['meta']['webhook_secret'] : null;
        if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/Di', $secret)) {
            return false;
        }
        $secret = strtolower($secret);
        $current = Crypto::get_secret('adoology_webhook_secret');
        if (!is_wp_error($current) && hash_equals($current, $secret)) {
            return true;
        }

        return !is_wp_error(Crypto::set_secret('adoology_webhook_secret', $secret));
    }

    /**
     * This store's URL as Adoology records it.
     *
     * @return string
     */
    public static function site_url()
    {
        return untrailingslashit(home_url('/'));
    }

    /**
     * Find this site's WooCommerce connection in the workspace list.
     *
     * Pages through GET /v1/channel-connections. Among WooCommerce
     * connections whose store URL matches, an active one wins; otherwise
     * the most recent (the API lists newest first). Connections being
     * deleted are ignored.
     *
     * @param  string  $site_url  This store's URL.
     * @return array|null|WP_Error The connection resource, null when none matches, or an API error.
     */
    public static function find_site_connection($site_url)
    {
        $wanted = self::comparable_url($site_url);
        if ($wanted === '') {
            return new WP_Error('adoology_invalid_site_url', __('This site\'s URL could not be read.', 'adoology-for-woocommerce'));
        }

        $match = null;
        for ($page = 1; $page <= self::LIST_MAX_PAGES; $page++) {
            $response = ApiClient::list_connections($page);
            if (is_wp_error($response)) {
                return $response;
            }
            $items = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
            foreach ($items as $item) {
                if (!is_array($item) || !self::is_valid_connection_id($item['id'] ?? null)) {
                    continue;
                }
                $attributes = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : $item;
                $status = is_string($attributes['status'] ?? null) ? strtolower($attributes['status']) : '';
                if (($attributes['type'] ?? '') !== 'woocommerce' || in_array($status, ['deleting', 'deleted'], true) ||
                    !is_string($attributes['base_url'] ?? null) || self::comparable_url($attributes['base_url']) !== $wanted) {
                    continue;
                }
                if ($status === 'active') {
                    return $item;
                }
                $match ??= $item;
            }
            if (empty($response['links']['next']) || count($items) === 0) {
                break;
            }
        }

        return $match;
    }

    /**
     * Store URL reduced for comparison: host, port and path, lower-cased,
     * without scheme or trailing slash (http and https name the same store).
     *
     * @param  string  $url  URL.
     * @return string
     */
    private static function comparable_url($url)
    {
        $parts = wp_parse_url(trim((string) $url));
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';

        return strtolower($parts['host'] . $port . $path);
    }

    /**
     * Remove local connection state only.
     *
     * The channel in Adoology is managed from the Adoology panel and is
     * deliberately left in place: disconnecting here stops this store
     * from sending data, nothing more. The pending-revoke material
     * stored during disconnect still lets Adoology complete a key
     * revocation afterwards.
     *
     * @return true|WP_Error
     */
    public static function disconnect()
    {
        $connection_id = self::connection_id();
        $webhook_secret = Crypto::get_secret('adoology_webhook_secret');
        if ($connection_id !== '' && !is_wp_error($webhook_secret) && $webhook_secret !== '') {
            Options::update('adoology_pending_revoke_connection_id', $connection_id);
            $pending_secret = Crypto::set_secret('adoology_pending_revoke_secret', $webhook_secret);
            if (is_wp_error($pending_secret)) {
                self::delete_managed_woocommerce_credentials();

                return self::fail($pending_secret);
            }
            Options::update('adoology_pending_revoke_created_at', time());
        }

        // Local cleanup always runs: the merchant asked to stop sharing
        // data. No request is sent to Adoology: the channel there stays
        // exactly as it is, for the merchant to remove — or reconnect
        // to — from the Adoology panel.
        self::cleanup_local(true);
        Options::update('adoology_connection_state', [
            'status' => 'disconnected',
            'checked_at' => gmdate('Y-m-d H:i:s'),
        ]);
        Options::delete('adoology_last_error');

        return true;
    }

    /**
     * Fetch current backend status without destroying recoverable state on failure.
     *
     * @return true|WP_Error
     */
    public static function refresh_status()
    {
        $connection_id = self::connection_id();
        if ($connection_id === '') {
            return self::fail(new WP_Error('adoology_not_connected', __('Connect the store before checking its status.', 'adoology-for-woocommerce')));
        }

        $result = ApiClient::get_connection($connection_id);
        if (is_wp_error($result)) {
            if (ApiClient::error_status($result) === 404) {
                // Record the missing state but keep local credentials and
                // sync state: a 404 may simply mean the configured workspace
                // key points at the wrong workspace, and destroying the live
                // connection for that would be irreversible. Only explicit
                // disconnect or uninstall performs cleanup.
                Options::update('adoology_connection_state', [
                    'status' => 'missing',
                    'checked_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }

            return self::fail($result);
        }

        self::store_backend_state($result);
        self::store_signing_secret($result);
        Options::delete('adoology_last_error');
        // Missed-event safety: a site that was offline for a plugin_updated
        // event picks the same signed release up from this existing check.
        PluginUpdate::accept_from_sync($result);

        return true;
    }

    /**
     * Scheduled health callback.
     */
    public static function health_check()
    {
        $pending_created_at = (int) Options::get('adoology_pending_revoke_created_at', 0);
        if ($pending_created_at > 0 && abs(time() - $pending_created_at) > DAY_IN_SECONDS) {
            Options::delete('adoology_pending_revoke_connection_id');
            Options::delete('adoology_pending_revoke_secret');
            Options::delete('adoology_pending_revoke_created_at');
        }

        // Connections are found with a read-only lookup, which never hands
        // out a webhook secret, so a missing secret is normal: just refresh
        // the status. Cron never creates anything in Adoology.
        if (self::is_connected()) {
            self::refresh_status();
            PluginUpdate::report_if_needed();
        }
    }

    /**
     * Remove plugin-owned local state and legacy scaffold artifacts.
     *
     * @param  bool  $remove_api_token  Also remove workspace token.
     */
    public static function cleanup_local($remove_api_token)
    {
        self::delete_managed_woocommerce_credentials();
        Scheduler::unschedule_hook('adoology_webhook_retry');

        $options = [
            'adoology_connection_id',
            'adoology_webhook_secret',
            'adoology_wc_webhook_ids',
            'adoology_wc_api_key_id',
            'adoology_wc_consumer_key',
            'adoology_connected_at',
            'adoology_create_idempotency_key',
            'adoology_verify_idempotency_state',
            'adoology_repair_idempotency_state',
            'adoology_disconnect_idempotency_key',
            'adoology_full_sync_state',
            'adoology_webhook_retry_index',
            'adoology_webhooks_paused_by_deactivation',
            'adoology_inbound_secret',
            'adoology_stock_subscription_state',
            PluginUpdate::REPORTED_OPTION,
            Events::CONTINUATION_OPTION,
            IncompleteOrders::CONTINUATION_OPTION,
        ];
        if ($remove_api_token) {
            $options[] = 'adoology_api_token';
        }

        foreach ($options as $option) {
            Options::delete($option);
        }
    }

    /**
     * Revoke locally identifiable WooCommerce webhooks and API keys synchronously,
     * so no store data keeps flowing to Adoology after disconnect or uninstall.
     */
    public static function delete_managed_woocommerce_credentials()
    {
        self::delete_managed_webhooks();
        self::delete_managed_api_keys();
    }

    /**
     * Store allowlisted backend status and synchronization fields.
     *
     * @param  array  $response  API response.
     * @param  string  $fallback_status  Status when response omits one.
     */
    private static function store_backend_state($response, $fallback_status = 'unknown')
    {
        $data = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        $attributes = isset($data['attributes']) && is_array($data['attributes']) ? $data['attributes'] : $data;
        $status = isset($attributes['status']) && is_scalar($attributes['status'])
            ? sanitize_key((string) $attributes['status'])
            : $fallback_status;
        $state = [
            'status' => $status,
            'checked_at' => gmdate('Y-m-d H:i:s'),
        ];

        foreach (['last_full_sync_at', 'last_incremental_sync_at', 'last_error_at'] as $field) {
            if (isset($attributes[$field]) && is_string($attributes[$field])) {
                $state[$field] = sanitize_text_field($attributes[$field]);
            }
        }
        foreach (['name', 'base_url', 'timezone', 'presentment_currency'] as $field) {
            if (isset($attributes[$field]) && is_string($attributes[$field])) {
                $state[$field] = sanitize_text_field($attributes[$field]);
            }
        }
        if (isset($attributes['error_count'])) {
            $state['error_count'] = max(0, (int) $attributes['error_count']);
        }

        if ($status === 'active' && !Options::get('adoology_connected_at', '')) {
            Options::update('adoology_connected_at', gmdate('Y-m-d H:i:s'));
        }
        Options::update('adoology_connection_state', $state);
    }

    /**
     * Delete recorded and locally identifiable Adoology webhooks.
     */
    private static function delete_managed_webhooks()
    {
        global $wpdb;

        $table = $wpdb->prefix . 'wc_webhooks';
        $webhooks = $wpdb->get_results($wpdb->prepare(
            'SELECT webhook_id, name FROM %i WHERE name LIKE %s OR name LIKE %s', $table,
            $wpdb->esc_like(self::WEBHOOK_NAME_PREFIX) . '%',
            $wpdb->esc_like('Adoology: ') . '%'
        ), ARRAY_A);
        $recorded_ids = array_map('intval', (array) Options::get('adoology_wc_webhook_ids', []));
        $deleted_recorded_ids = [];
        foreach ($recorded_ids as $webhook_id) {
            $webhook = function_exists('wc_get_webhook') ? wc_get_webhook($webhook_id) : null;
            if ($webhook && in_array((string) $webhook->get_name(), self::WEBHOOK_NAMES, true)) {
                $webhook->delete(true);
                $deleted_recorded_ids[] = $webhook_id;
            }
        }
        foreach ((array) $webhooks as $row) {
            $webhook_id = (int) $row['webhook_id'];
            if (in_array($webhook_id, $deleted_recorded_ids, true) || !in_array((string) $row['name'], self::WEBHOOK_NAMES, true)) {
                continue;
            }
            $webhook = function_exists('wc_get_webhook') ? wc_get_webhook($webhook_id) : null;
            if ($webhook && in_array((string) $webhook->get_name(), self::WEBHOOK_NAMES, true)) {
                $webhook->delete(true);

                continue;
            }
            $wpdb->delete($table, ['webhook_id' => $webhook_id, 'name' => $row['name']], ['%d', '%s']);
            wp_cache_delete($webhook_id, 'webhooks');
            $sql_deleted = true;
        }
        if (!empty($sql_deleted)) {
            // WooCommerce caches webhook IDs; rows removed without its API must leave that cache.
            foreach (['', '_status_active', '_status_paused', '_status_disabled'] as $suffix) {
                delete_transient('woocommerce_webhook_ids' . $suffix);
            }
        }
    }

    /**
     * Delete recorded and locally identifiable Adoology API keys.
     */
    private static function delete_managed_api_keys()
    {
        global $wpdb;

        $table = $wpdb->prefix . 'woocommerce_api_keys';
        $key_id = (int) Options::get('adoology_wc_api_key_id', 0);
        $consumer_key = (string) Options::get('adoology_wc_consumer_key', '');
        if ($key_id > 0 && $consumer_key !== '') {
            $wpdb->delete($table, ['key_id' => $key_id, 'consumer_key' => $consumer_key], ['%d', '%s']);
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT key_id, description FROM %i WHERE description = %s OR description LIKE %s OR description LIKE %s', $table,
            self::KEY_DESCRIPTION,
            $wpdb->esc_like(self::KEY_DESCRIPTION_PREFIX) . '%',
            $wpdb->esc_like(self::LEGACY_KEY_DESCRIPTION_PREFIX) . '%'
        ), ARRAY_A);
        foreach ($rows as $row) {
            $description = (string) $row['description'];
            $managed = $description === self::KEY_DESCRIPTION ||
                (bool) preg_match('/^Adoology Connector [0-9A-HJKMNP-TV-Z]{26}(?: - API \(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\))?$/D', $description) ||
                (bool) preg_match('/^Adoology - API \(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\)$/D', $description);
            if ($managed) {
                $wpdb->delete($table, ['key_id' => (int) $row['key_id'], 'description' => $description], ['%d', '%s']);
            }
        }
    }

    /**
     * Store a redacted operational error.
     *
     * @param  WP_Error  $error  Error.
     * @return WP_Error
     */
    private static function fail($error)
    {
        $message = is_wp_error($error) ? $error->get_error_message() : __('Unknown Adoology connection error.', 'adoology-for-woocommerce');
        Options::update('adoology_last_error', [
            'message' => Logger::redact_string(sanitize_text_field($message)),
            'time' => gmdate('Y-m-d H:i:s'),
        ]);

        return is_wp_error($error) ? $error : new WP_Error('adoology_connection_error', $message);
    }
}
