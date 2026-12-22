<?php

/**
 * Plugin option helpers.
 */

namespace Adoology;

use stdClass;

if (!defined('ABSPATH')) {
    exit;
}

class Options
{
    /**
     * Return an option.
     *
     * @param  string  $name  Option name.
     * @param  mixed  $default  Default value.
     * @return mixed
     */
    public static function get($name, $default = false)
    {
        return get_option($name, $default);
    }

    /**
     * Store an option without autoloading it.
     *
     * @param  string  $name  Option name.
     * @param  mixed  $value  Option value.
     * @return bool
     */
    public static function update($name, $value)
    {
        $missing = new stdClass;

        if (get_option($name, $missing) === $missing) {
            return add_option($name, $value, '', false);
        }

        return update_option($name, $value, false);
    }

    /**
     * Delete an option.
     *
     * @param  string  $name  Option name.
     * @return bool
     */
    public static function delete($name)
    {
        return delete_option($name);
    }

    /**
     * Whether incomplete-order (abandoned cart) tracking is on.
     *
     * On by default: a fresh install stores 'yes', and a site with no
     * stored value is treated the same way. A saved 'no' is respected.
     *
     * @return bool
     */
    public static function tracking_enabled()
    {
        return self::get('adoology_tracking_enabled', 'yes') === 'yes';
    }

    /**
     * Read a minute-based setting exactly as the merchant entered it.
     *
     * Any whole number from 0 up is honoured as minutes; there is no
     * plugin-imposed minimum or maximum. Only an unreadable or negative
     * stored value falls back (to the default, or 0 when negative).
     *
     * @param  string  $name  Option name.
     * @param  int  $default  Value used when the option is missing or not numeric.
     * @return int
     */
    public static function minutes($name, $default)
    {
        $value = self::get($name, $default);
        if (!is_numeric($value)) {
            return max(0, (int) $default);
        }

        return max(0, (int) $value);
    }

    /**
     * Add defaults for one site.
     */
    public static function install_defaults()
    {
        $defaults = [
            'adoology_api_base_url' => 'https://api.adoology.com',
            'adoology_product_auto_sync' => 'yes',
            'adoology_inventory_auto_sync' => 'yes',
            'adoology_channel_product_add_sync' => 'yes',
            'adoology_tracking_enabled' => 'yes',
            'adoology_incomplete_timeout_minutes' => 30,
            'adoology_incomplete_expire_days' => 7,
            'adoology_fraud_enabled' => 'yes',
            'adoology_fraud_rate_limit' => 5,
            'adoology_duplicate_window_minutes' => 60,
            'adoology_duplicate_block_minutes' => 5,
            'adoology_fraud_flag_threshold' => 30,
            'adoology_fraud_hold_threshold' => 60,
            'adoology_fraud_block_threshold' => 90,
            'adoology_blocklist_enabled' => 'yes',
            'adoology_ip_source' => 'remote_addr',
            'adoology_order_form_enabled' => 'yes',
            'adoology_wc_webhook_ids' => [],
            'adoology_connection_state' => [],
            'adoology_webhook_retry_index' => [],
            'adoology_plugin_version' => defined('ADOOLOGY_VERSION') ? ADOOLOGY_VERSION : '1.0.0',
        ];

        foreach ($defaults as $name => $value) {
            $missing = new stdClass;
            if (get_option($name, $missing) === $missing) {
                add_option($name, $value, '', false);
            }
        }

        // Removed scaffold options must not leave plaintext signing material behind.
        delete_option('adoology_inbound_secret');
        delete_option('adoology_stock_subscription_state');
    }

    /**
     * All persistent options owned by this plugin.
     *
     * @return string[]
     */
    public static function names()
    {
        return [
            'adoology_api_base_url',
            'adoology_api_token',
            'adoology_product_auto_sync',
            'adoology_inventory_auto_sync',
            'adoology_channel_product_add_sync',
            'adoology_tracking_enabled',
            'adoology_incomplete_timeout_minutes',
            'adoology_incomplete_expire_days',
            'adoology_fraud_enabled',
            'adoology_fraud_rate_limit',
            'adoology_duplicate_window_minutes',
            'adoology_duplicate_block_minutes',
            'adoology_fraud_flag_threshold',
            'adoology_fraud_hold_threshold',
            'adoology_fraud_block_threshold',
            'adoology_blocklist_enabled',
            'adoology_ip_source',
            'adoology_blocklist',
            'adoology_order_form_enabled',
            'adoology_connection_id',
            'adoology_webhook_secret',
            'adoology_wc_webhook_ids',
            'adoology_wc_api_key_id',
            'adoology_wc_consumer_key',
            'adoology_connected_at',
            'adoology_connection_state',
            'adoology_last_error',
            'adoology_create_idempotency_key',
            'adoology_verify_idempotency_state',
            'adoology_repair_idempotency_state',
            'adoology_disconnect_idempotency_key',
            'adoology_full_sync_state',
            'adoology_webhook_retry_index',
            'adoology_webhooks_paused_by_deactivation',
            'adoology_plugin_version',
            'adoology_db_version',
            'adoology_pending_revoke_connection_id',
            'adoology_pending_revoke_secret',
            'adoology_pending_revoke_created_at',
            'adoology_events_continuation_state',
            'adoology_lifecycle_continuation_state',
            'adoology_inbound_secret',
            'adoology_stock_subscription_state',
            'adoology_plugin_release',
            'adoology_reported_plugin_version',
            'adoology_test_action_results',
            'adoology_identity_fields',
        ];
    }
}
