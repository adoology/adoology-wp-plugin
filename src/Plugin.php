<?php

/**
 * Plugin bootstrap: registration, activation, deactivation, and scheduling.
 */

namespace Adoology;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

final class Plugin
{
    /**
     * Legacy scaffold hooks that must never run again.
     *
     * @var string[]
     */
    const LEGACY_HOOKS = [
        'adoology_recover_outbox',
        'adoology_cleanup_outbox',
        'adoology_retry_webhook_delivery',
        'adoology_webhook_retry',
    ];

    /**
     * Register all plugin hooks.
     */
    public static function boot()
    {
        add_action('plugins_loaded', [self::class, 'init']);
        add_action('before_woocommerce_init', [self::class, 'declare_woocommerce_compatibility']);
        add_filter('cron_schedules', [self::class, 'cron_schedules']);
        PluginUpdate::register();
    }

    /**
     * Initialize the plugin once all plugins are loaded.
     */
    public static function init()
    {
        if (!class_exists('WooCommerce') || !defined('WC_VERSION')) {
            add_action('admin_notices', [self::class, 'woocommerce_missing_notice']);

            return;
        }

        if (version_compare(WC_VERSION, '8.0', '<')) {
            add_action('admin_notices', [self::class, 'woocommerce_version_notice']);

            return;
        }

        Database::maybe_upgrade();
        IdentityFields::install();
        add_action('init', [IdentityFields::class, 'register']);
        Connection::register();
        KeyRevocation::register();
        Events::register();
        IncompleteOrders::register();
        Device::register();
        Blocklist::register();
        BlocklistSync::register();
        Fraud::register();
        OrderForm::register();
        TestActions::register();
        Settings::get_instance();
        self::ensure_schedules();
    }

    /**
     * Install defaults, tables, and schedules on activation.
     *
     * @param  bool  $network_wide  Network-wide activation flag.
     */
    public static function activate($network_wide = false)
    {
        if (is_multisite() && $network_wide) {
            deactivate_plugins(plugin_basename(ADOOLOGY_PLUGIN_FILE), true, true);
            wp_die(esc_html__('Adoology for WooCommerce must be activated separately on each site.', 'adoology-for-woocommerce'));
        }
        Options::install_defaults();
        Database::install();
        IdentityFields::install();
        self::ensure_schedules();
        foreach (self::LEGACY_HOOKS as $legacy_hook) {
            Scheduler::unschedule_hook($legacy_hook);
        }
    }

    /**
     * Stop plugin-owned scheduled work on deactivation.
     */
    public static function deactivate()
    {
        $hooks = [
            Connection::HEALTH_HOOK,
            Events::PROCESS_HOOK,
            Events::CLEANUP_HOOK,
            IncompleteOrders::LIFECYCLE_HOOK,
            IncompleteOrders::COMPLETION_HOOK,
            Blocklist::REFRESH_HOOK,
            PluginUpdate::REPORT_HOOK,
        ];
        foreach (array_merge($hooks, self::LEGACY_HOOKS) as $hook) {
            Scheduler::unschedule_hook($hook);
        }
        Options::delete(Events::CONTINUATION_OPTION);
        Options::delete(IncompleteOrders::CONTINUATION_OPTION);
    }

    /**
     * Repair required recurring jobs after activation or upgrade.
     */
    public static function ensure_schedules()
    {
        if (!wp_next_scheduled(Connection::HEALTH_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', Connection::HEALTH_HOOK);
        }
        if (!wp_next_scheduled(Events::PROCESS_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'adoology_five_minutes', Events::PROCESS_HOOK);
        }
        if (!Blocklist::available()) {
            if (wp_next_scheduled(Blocklist::REFRESH_HOOK)) {
                Scheduler::unschedule_hook(Blocklist::REFRESH_HOOK);
            }
        } elseif (!wp_next_scheduled(Blocklist::REFRESH_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'adoology_five_minutes', Blocklist::REFRESH_HOOK);
        }
        if (!wp_next_scheduled(Events::CLEANUP_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', Events::CLEANUP_HOOK);
        }
        // Runs every minute so short "mark incomplete after" values (0, 1,
        // 2 minutes...) are honoured close to the configured time.
        if (wp_get_schedule(IncompleteOrders::LIFECYCLE_HOOK) !== 'adoology_every_minute') {
            Scheduler::unschedule_hook(IncompleteOrders::LIFECYCLE_HOOK);
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'adoology_every_minute', IncompleteOrders::LIFECYCLE_HOOK);
        }
    }

    /**
     * Add event queue recurrence.
     *
     * @param  array  $schedules  Cron schedules.
     * @return array
     */
    public static function cron_schedules($schedules)
    {
        $schedules['adoology_every_minute'] = [
            'interval' => MINUTE_IN_SECONDS,
            'display' => __('Every minute', 'adoology-for-woocommerce'),
        ];
        $schedules['adoology_five_minutes'] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display' => __('Every five minutes', 'adoology-for-woocommerce'),
        ];

        return $schedules;
    }

    /**
     * Declare support for WooCommerce features.
     */
    public static function declare_woocommerce_compatibility()
    {
        if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
            FeaturesUtil::declare_compatibility('custom_order_tables', ADOOLOGY_PLUGIN_FILE, true);
        }
    }

    /**
     * Notice when WooCommerce is not active.
     */
    public static function woocommerce_missing_notice()
    {
        $screen = get_current_screen();
        if (!current_user_can('activate_plugins') || !$screen || $screen->base !== 'plugins') {
            return;
        }
        echo '<div class="notice notice-error"><p>';
        esc_html_e('Adoology for WooCommerce requires WooCommerce to be installed and active. Install and activate WooCommerce from the Plugins screen.', 'adoology-for-woocommerce');
        echo '</p></div>';
    }

    /**
     * Notice when WooCommerce is too old.
     */
    public static function woocommerce_version_notice()
    {
        $screen = get_current_screen();
        if (!current_user_can('activate_plugins') || !$screen || $screen->base !== 'plugins') {
            return;
        }
        echo '<div class="notice notice-error"><p>';
        esc_html_e('Adoology for WooCommerce requires WooCommerce 8.0 or newer. Update WooCommerce from the Plugins screen.', 'adoology-for-woocommerce');
        echo '</p></div>';
    }

    /**
     * Settings link on the plugins list.
     *
     * @param  array  $links  Action links.
     * @return array
     */
    public static function action_links($links)
    {
        $settings_link = '<a href="' . esc_url(admin_url('admin.php?page=adoology')) . '">' . esc_html__('Dashboard', 'adoology-for-woocommerce') . '</a>';
        array_unshift($links, $settings_link);

        return $links;
    }
}
