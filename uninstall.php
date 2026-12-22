<?php

/**
 * Remove Adoology connection state and legacy local artifacts.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (is_readable(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

use Adoology\ApiClient;
use Adoology\Connection;
use Adoology\Scheduler;

/**
 * Uninstall plugin data for current site.
 */
function adoology_uninstall_site()
{
    global $wpdb;

    $connection_id = (string) get_option('adoology_connection_id', '');
    $preserve_remote_state = $connection_id !== '' && !class_exists(ApiClient::class);

    if (class_exists(Connection::class)) {
        Connection::delete_managed_woocommerce_credentials();
    } else {
        $webhook_table = $wpdb->prefix . 'wc_webhooks';
        $webhook_names = [];
        foreach (['Adoology ', 'Adoology: '] as $adoology_prefix) {
            foreach (['customer', 'order', 'product'] as $adoology_resource) {
                foreach (['created', 'deleted', 'updated'] as $adoology_event) {
                    $webhook_names[] = $adoology_prefix . $adoology_resource . '.' . $adoology_event;
                }
            }
        }
        $webhooks = $wpdb->get_results($wpdb->prepare(
            'SELECT webhook_id, name FROM %i WHERE name LIKE %s', $webhook_table,
            $wpdb->esc_like('Adoology') . '%'
        ), ARRAY_A);
        foreach ((array) $webhooks as $webhook) {
            if (in_array((string) $webhook['name'], $webhook_names, true)) {
                $wpdb->delete($webhook_table, ['webhook_id' => (int) $webhook['webhook_id'], 'name' => $webhook['name']], ['%d', '%s']);
                wp_cache_delete((int) $webhook['webhook_id'], 'webhooks');
            }
        }
        // WooCommerce caches webhook IDs; rows removed without its API must leave that cache.
        foreach (['', '_status_active', '_status_paused', '_status_disabled'] as $adoology_suffix) {
            delete_transient('woocommerce_webhook_ids' . $adoology_suffix);
        }

        $key_table = $wpdb->prefix . 'woocommerce_api_keys';
        $keys = $wpdb->get_results($wpdb->prepare(
            'SELECT key_id, description FROM %i WHERE description = %s OR description LIKE %s OR description LIKE %s', $key_table,
            'Adoology Connector',
            $wpdb->esc_like('Adoology Connector ') . '%',
            $wpdb->esc_like('Adoology - API (') . '%'
        ), ARRAY_A);
        foreach ($keys as $key) {
            $description = (string) $key['description'];
            $managed = $description === 'Adoology Connector' ||
                (bool) preg_match('/^Adoology Connector [0-9A-HJKMNP-TV-Z]{26}(?: - API \(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\))?$/D', $description) ||
                (bool) preg_match('/^Adoology - API \(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\)$/D', $description);
            if ($managed) {
                $wpdb->delete($key_table, ['key_id' => (int) $key['key_id'], 'description' => $description], ['%d', '%s']);
            }
        }
    }

    foreach (['adoology_connection_health_check', 'adoology_webhook_retry', 'adoology_process_events', 'adoology_cleanup_events', 'adoology_incomplete_order_lifecycle', 'adoology_complete_checkout', 'adoology_blocklist_refresh', 'adoology_report_plugin_version'] as $hook) {
        if (class_exists(Scheduler::class)) {
            Scheduler::unschedule_hook($hook);
        } else {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($hook);
            }
            wp_clear_scheduled_hook($hook);
        }
    }

    $preserved = [
        'adoology_api_base_url',
        'adoology_api_token',
        'adoology_connection_id',
        'adoology_disconnect_idempotency_key',
    ];
    $options = [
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
        'adoology_inbound_secret',
        'adoology_stock_subscription_state',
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
        'adoology_plugin_release',
        'adoology_reported_plugin_version',
        'adoology_test_action_results',
        'adoology_identity_fields',
    ];

    foreach ($options as $option) {
        if (!$preserve_remote_state || !in_array($option, $preserved, true)) {
            delete_option($option);
        }
    }

    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'adoology_events'));
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'adoology_incomplete_orders'));
}

if (is_multisite()) {
    $adoology_site_ids = get_sites(['fields' => 'ids', 'number' => 0]);
    foreach ($adoology_site_ids as $adoology_site_id) {
        switch_to_blog((int) $adoology_site_id);
        adoology_uninstall_site();
        restore_current_blog();
    }
} else {
    adoology_uninstall_site();
}
