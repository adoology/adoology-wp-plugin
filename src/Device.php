<?php

/**
 * Persistent storefront device ID used by the Adoology blocklist.
 */

namespace Adoology;

use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class Device
{
    public const COOKIE = 'adoology_device_id';

    public const META_KEY = '_adoology_device_id';

    /**
     * Register device ID hooks.
     */
    public static function register()
    {
        add_action('template_redirect', [self::class, 'ensure_cookie']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_keeper']);
        add_action('woocommerce_checkout_create_order', [self::class, 'attach'], 20, 1);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'attach'], 15, 1);
        // Landing-page plugins create orders without the checkout hooks above.
        add_action('woocommerce_new_order', [self::class, 'order_created'], 15, 2);
    }

    /**
     * Give every storefront visitor a device ID. Set regardless of checkout
     * tracking, because blocklist matching depends on it.
     */
    public static function ensure_cookie()
    {
        if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        self::id();
    }

    /**
     * Current device ID, created when missing.
     *
     * @return string
     */
    public static function id()
    {
        $value = self::from_cookie();
        if ($value === '') {
            $value = strtolower(wp_generate_uuid4());
            if (!headers_sent()) {
                setcookie(self::COOKIE, $value, [
                    'expires' => time() + 2 * YEAR_IN_SECONDS,
                    'path' => COOKIEPATH ?: '/',
                    'domain' => (string) COOKIE_DOMAIN,
                    'secure' => is_ssl(),
                    'httponly' => false,
                    'samesite' => 'Lax',
                ]);
            }
            $_COOKIE[self::COOKIE] = $value;
        }

        return $value;
    }

    /**
     * Device ID sent by the browser, or an empty string.
     *
     * @return string
     */
    public static function from_cookie()
    {
        $value = isset($_COOKIE[self::COOKIE]) ? strtolower(sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE]))) : '';

        return self::is_valid($value) ? $value : '';
    }

    /**
     * Save the shopper's device ID on an order, creating the ID when this
     * browser does not have one yet (cached page, cookies cleared).
     *
     * @param  WC_Order  $order  Order.
     */
    public static function attach($order)
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        $device_id = self::from_cookie();
        if ($device_id === '') {
            if (self::is_valid($order->get_meta(self::META_KEY, true))) {
                return;
            }
            if (headers_sent()) {
                Logger::log('warning', 'Device ID saved on the order but not in the browser: the page had already started.', ['order_id' => (int) $order->get_id()]);
            }
            $device_id = self::id();
        }
        $order->update_meta_data(self::META_KEY, $device_id);
    }

    /**
     * Bind the device ID to an order created outside the WooCommerce
     * checkout. An order made by staff, an API client or a background job
     * has no shopper browser: it is logged instead, because saving the
     * staff browser's ID would make unrelated customers look like one device.
     *
     * @param  int  $order_id  Order ID.
     * @param  mixed  $order  Order object passed by the hook, when available.
     */
    public static function order_created($order_id, $order = null)
    {
        if (!$order instanceof WC_Order) {
            $order = wc_get_order($order_id);
        }
        if (!$order instanceof WC_Order || self::is_valid($order->get_meta(self::META_KEY, true))) {
            return;
        }
        if (!self::is_shopper_request()) {
            Logger::log('info', 'Order has no device ID: it was not created from a shopper browser.', ['order_id' => (int) $order_id]);

            return;
        }
        self::attach($order);
        $order->save_meta_data();
    }

    /**
     * Whether the current request comes from a shopper's browser.
     *
     * @return bool
     */
    private static function is_shopper_request()
    {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return false;
        }
        // Background jobs also run through admin-ajax, in a request WordPress
        // sends to itself with the cookies of whoever triggered it.
        if (doing_action('action_scheduler_run_queue') || strpos(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')), 'WordPress/') === 0) {
            return false;
        }
        if (wp_doing_ajax()) {
            // Landing pages post to admin-ajax.php too; staff screens do so from wp-admin.
            return strpos((string) wp_get_raw_referer(), (string) admin_url()) !== 0;
        }
        if (is_admin()) {
            return false;
        }

        // WooCommerce's REST API (/wc/v3 and similar) serves integrations; /wc/store serves shoppers.
        $uri = rawurldecode(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')));

        return !preg_match('#/wc/v[0-9]+/|/wc-(?:api|admin|analytics)/#', $uri);
    }

    /**
     * Whether a value is a well-formed device ID.
     *
     * @param  mixed  $value  Value.
     * @return bool
     */
    private static function is_valid($value)
    {
        return is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value) === 1;
    }

    /**
     * Keep a copy in localStorage so clearing cookies alone does not reset
     * the device ID.
     */
    public static function enqueue_keeper()
    {
        if (is_admin()) {
            return;
        }
        wp_register_script('adoology-device', false, [], ADOOLOGY_VERSION, true);
        wp_enqueue_script('adoology-device');
        $script = sprintf(
            '(function(){try{var n=%1$s,p=/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/,m=document.cookie.match(new RegExp("(?:^|; )"+n+"=([^;]*)")),c=m?decodeURIComponent(m[1]):"",s=localStorage.getItem(n)||"";if(p.test(c)){if(s!==c)localStorage.setItem(n,c)}else if(p.test(s)){document.cookie=n+"="+s+"; path=%2$s; max-age=63072000; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"")}}catch(e){}})();',
            wp_json_encode(self::COOKIE),
            esc_js(COOKIEPATH ?: '/')
        );
        wp_add_inline_script('adoology-device', $script);
    }
}
