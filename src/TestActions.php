<?php

/**
 * Administrator test actions: send one TEST record through a real flow.
 *
 * Every action reuses the production code path end to end and never takes a
 * shortcut, so a test can only pass when the real flow works.
 */

namespace Adoology;

use WC_Product;
use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

class TestActions
{
    const PAGE = 'adoology-test';

    const CAPABILITY = 'manage_options';

    const ABANDONED_CART = 'abandoned_cart';

    const ABANDONED_CART_ACTION = 'adoology_test_abandoned_cart';

    const RESULTS_OPTION = 'adoology_test_action_results';

    const CONFIRM_FIELD = 'adoology_test_confirm';

    /** Marker carried by every TEST value, so records are easy to find in Adoology. */
    const MARKER = 'TEST — Plugin Test';

    /** North American 555-01xx numbers are reserved for fiction and never reach a person. */
    const TEST_PHONE = '+15555550100';

    /** example.com is reserved (RFC 2606) and never delivers mail. */
    const TEST_EMAIL = 'plugin-test@example.com';

    /** Outbox passes the run makes before it reports the event as still queued. */
    const MAX_DELIVERY_PASSES = 3;

    const MAX_BODY_LENGTH = 2000;

    /**
     * The /v1/events response WordPress reported during the current outbox pass.
     *
     * @var array|WP_Error|null
     */
    private static $captured = null;

    /**
     * Register the admin-post handlers.
     */
    public static function register()
    {
        add_action('admin_post_' . self::ABANDONED_CART_ACTION, [self::class, 'handle_abandoned_cart']);
    }

    /**
     * Why an action cannot run now, or '' when it can.
     *
     * @param  string  $action  Action key.
     * @return string
     */
    public static function blocked_reason($action)
    {
        if (!current_user_can(self::CAPABILITY)) {
            return __('Only site administrators can run plugin tests.', 'adoology-for-woocommerce');
        }
        if (!Connection::is_connected()) {
            return __('This store is not connected to Adoology. Tests run only on a connected store.', 'adoology-for-woocommerce');
        }
        if (!Crypto::has_secret('adoology_api_token')) {
            return __('No Adoology workspace API key is saved, so nothing can be sent to Adoology.', 'adoology-for-woocommerce');
        }
        if ($action === self::ABANDONED_CART && !Options::tracking_enabled()) {
            return __('Abandoned-cart tracking is turned off in Settings, so real abandoned carts are not sent either.', 'adoology-for-woocommerce');
        }

        return '';
    }

    /**
     * Handle the confirmed Abandoned Cart Check form.
     */
    public static function handle_abandoned_cart()
    {
        $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if (!current_user_can(self::CAPABILITY) || $request_method !== 'POST') {
            wp_die(esc_html__('Security check failed.', 'adoology-for-woocommerce'));
        }
        check_admin_referer(self::ABANDONED_CART_ACTION);

        if (empty($_POST[self::CONFIRM_FIELD])) {
            set_transient(self::notice_key(), 'not_confirmed', MINUTE_IN_SECONDS);
        } else {
            self::run_abandoned_cart();
        }

        wp_safe_redirect(add_query_arg('page', self::PAGE, admin_url('admin.php')));
        exit;
    }

    /**
     * Send one TEST abandoned cart through the real abandoned-cart flow.
     *
     * The payload is built by IncompleteOrders::enqueue_incomplete_event(),
     * the method the checkout lifecycle uses for every real abandoned cart,
     * queued in the real event outbox and delivered by Events::process(),
     * the outbox worker, which posts it with ApiClient::ingest_events() to
     * POST /v1/events. The result is read back from the outbox delivery
     * record; it is never assumed.
     *
     * @return array Stored result.
     */
    public static function run_abandoned_cart()
    {
        $blocked = self::blocked_reason(self::ABANDONED_CART);
        if ($blocked !== '') {
            return self::finish(self::ABANDONED_CART, ['result' => 'blocked', 'error' => $blocked]);
        }

        $cart = self::abandoned_cart_row();
        if (is_wp_error($cart)) {
            return self::finish(self::ABANDONED_CART, ['result' => 'failed', 'error' => $cart->get_error_message()]);
        }
        $summary = self::cart_summary($cart);

        $event_id = IncompleteOrders::enqueue_incomplete_event($cart['row'], $cart['anonymous_id']);
        if (is_wp_error($event_id)) {
            return self::finish(self::ABANDONED_CART, ['result' => 'failed', 'error' => $event_id->get_error_message(), 'payload' => $summary]);
        }
        $summary['event_id'] = $event_id;

        return self::finish(self::ABANDONED_CART, self::deliver($event_id) + ['payload' => $summary]);
    }

    /**
     * Build an in-memory checkout row exactly as the snapshot store keeps
     * it (encrypted customer data included), for a TEST customer and up to
     * two of the store's own published products. Nothing is written to the
     * checkout table, so the lifecycle never picks this cart up again.
     *
     * @return array{row: array, anonymous_id: string}|WP_Error
     */
    public static function abandoned_cart_row()
    {
        $products = function_exists('wc_get_products') ? wc_get_products([
            'status' => 'publish',
            'type' => ['simple'],
            'limit' => 10,
            'orderby' => 'ID',
            'order' => 'ASC',
        ]) : [];
        $items = [];
        $value = 0.0;
        foreach ((array) $products as $product) {
            if (!$product instanceof WC_Product || !$product->is_purchasable() || $product->get_price() === '') {
                continue;
            }
            $items[] = ['product_id' => (int) $product->get_id(), 'variation_id' => 0, 'quantity' => 1];
            $value += (float) $product->get_price();
            if (count($items) === 2) {
                break;
            }
        }
        if ($items === []) {
            return new WP_Error('adoology_test_no_product', __('The store has no published, purchasable simple product to put in the TEST cart.', 'adoology-for-woocommerce'));
        }

        $checkout_id = wp_generate_uuid4();
        $anonymous_id = wp_generate_uuid4();
        $customer = [
            'name' => self::MARKER,
            'phone' => self::TEST_PHONE,
            'email' => self::TEST_EMAIL,
            'address' => self::MARKER . ' — not a real order',
            'city' => 'TEST',
            'anonymous_id' => $anonymous_id,
            'items' => $items,
            '_billing_contact' => true,
        ];
        $encrypted = Crypto::encrypt((string) wp_json_encode($customer), 'adoology_checkout_' . $checkout_id);
        if (is_wp_error($encrypted)) {
            return $encrypted;
        }

        return [
            'anonymous_id' => $anonymous_id,
            'row' => [
                'checkout_id' => $checkout_id,
                'session_id' => wp_generate_uuid4(),
                'flow' => 'checkout',
                'product_id' => $items[0]['product_id'],
                'variation_id' => 0,
                'quantity' => 1,
                'value_minor' => IncompleteOrders::to_minor($value),
                'currency' => get_woocommerce_currency(),
                'form_stage' => 'details',
                'customer_data' => $encrypted,
            ],
        ];
    }

    /**
     * Run the outbox worker until the TEST event has left the queue, and
     * report what really happened to it.
     *
     * @param  string  $event_id  Outbox event ULID.
     * @return array
     */
    private static function deliver($event_id)
    {
        self::$captured = null;
        $capture = static function ($response, $context, $class, $args, $url) {
            if ($context === 'response' && preg_match('#/v1/events$#', (string) wp_parse_url((string) $url, PHP_URL_PATH))) {
                self::$captured = $response;
            }
        };
        add_action('http_api_debug', $capture, 10, 5);

        $record = self::delivery_record($event_id);
        /** @var array|WP_Error|null $response */
        $response = null;
        try {
            for ($pass = 0; $pass < self::MAX_DELIVERY_PASSES && self::is_queued($record); $pass++) {
                self::$captured = null;
                Events::process();
                $record = self::delivery_record($event_id);
                if (!self::is_queued($record)) {
                    $response = self::$captured;
                }
            }
        } finally {
            remove_action('http_api_debug', $capture, 10);
        }

        $result = [
            'delivery_status' => is_array($record) ? (string) $record['status'] : 'missing',
            'http_status' => null,
            'response' => '',
            'error' => is_array($record) ? (string) ($record['last_error'] ?? '') : '',
        ];
        if (is_wp_error($response)) {
            $result['error'] = $result['error'] !== '' ? $result['error'] : $response->get_error_message();
        } elseif (is_array($response)) {
            $result['http_status'] = (int) wp_remote_retrieve_response_code($response);
            $body = Logger::redact_string((string) wp_remote_retrieve_body($response));
            $result['response'] = strlen($body) > self::MAX_BODY_LENGTH ? substr($body, 0, self::MAX_BODY_LENGTH) . '…' : $body;
        }

        $answered_ok = $result['http_status'] === null || ($result['http_status'] >= 200 && $result['http_status'] < 300);
        if ($result['delivery_status'] === 'sent' && $answered_ok) {
            $result['result'] = 'passed';
        } elseif ($result['delivery_status'] === 'pending' || $result['delivery_status'] === 'processing') {
            $result['result'] = 'pending';
            $result['error'] = __('The TEST event is still queued behind other events; the outbox will deliver it. Check the Logs page.', 'adoology-for-woocommerce');
        } else {
            $result['result'] = 'failed';
            if ($result['error'] === '') {
                $result['error'] = __('Adoology did not accept the TEST event.', 'adoology-for-woocommerce');
            }
        }

        return $result;
    }

    /**
     * @param  array|null  $record  Outbox row.
     */
    private static function is_queued($record)
    {
        return is_array($record) && in_array($record['status'], ['pending', 'retrying'], true)
            && (string) $record['available_at'] <= gmdate('Y-m-d H:i:s');
    }

    /**
     * @param  string  $event_id  Outbox event ULID.
     * @return array|null
     */
    private static function delivery_record($event_id)
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT status, attempts, last_error, available_at, sent_at FROM %i WHERE event_id = %s', Database::events_table(), $event_id), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /**
     * What the run sent, for the result panel and the log.
     *
     * @param  array  $cart  Built cart.
     * @return array
     */
    private static function cart_summary($cart)
    {
        $row = $cart['row'];
        $decrypted = Crypto::decrypt((string) $row['customer_data'], 'adoology_checkout_' . $row['checkout_id']);
        $customer = is_wp_error($decrypted) ? [] : (array) json_decode($decrypted, true);

        return [
            'event' => 'checkout.incomplete',
            'checkout_id' => $row['checkout_id'],
            'session_id' => $row['session_id'],
            'customer' => (string) ($customer['name'] ?? ''),
            'phone' => (string) ($customer['phone'] ?? ''),
            'email' => (string) ($customer['email'] ?? ''),
            'items' => array_map(static fn ($item): string => $item['product_id'] . ' × ' . $item['quantity'], (array) ($customer['items'] ?? [])),
            'value_minor' => (int) $row['value_minor'],
            'currency' => (string) $row['currency'],
        ];
    }

    /**
     * Store and log one run's result.
     *
     * @param  string  $action  Action key.
     * @param  array  $result  Result fields.
     * @return array
     */
    private static function finish($action, $result)
    {
        $result = array_merge([
            'action' => $action,
            'ran_at' => gmdate('Y-m-d H:i:s'),
            'result' => 'failed',
            'delivery_status' => '',
            'http_status' => null,
            'response' => '',
            'error' => '',
            'payload' => [],
        ], $result);

        $results = Options::get(self::RESULTS_OPTION, []);
        $results = is_array($results) ? $results : [];
        $results[$action] = $result;
        Options::update(self::RESULTS_OPTION, $results);

        Logger::log(
            $result['result'] === 'passed' ? 'info' : 'error',
            sprintf('Plugin test "%s": %s.', $action, strtoupper((string) $result['result'])),
            $result
        );

        return $result;
    }

    /**
     * Last stored result for one action.
     *
     * @param  string  $action  Action key.
     * @return array|null
     */
    public static function last_result($action)
    {
        $results = Options::get(self::RESULTS_OPTION, []);

        return is_array($results) && isset($results[$action]) && is_array($results[$action]) ? $results[$action] : null;
    }

    private static function notice_key()
    {
        return 'adoology_test_notice_' . get_current_user_id();
    }

    /**
     * Render the Test page.
     */
    public static function render_page()
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to run Adoology tests.', 'adoology-for-woocommerce'));
        }
        $notice = get_transient(self::notice_key());
        delete_transient(self::notice_key());
        $blocked = self::blocked_reason(self::ABANDONED_CART);
        $last = self::last_result(self::ABANDONED_CART);
        $confirm = sprintf(
            /* translators: 1: TEST customer name, 2: phone, 3: email. */
            __('This creates a real abandoned cart in Adoology for "%1$s" (%2$s, %3$s) with up to two of your products. Send it?', 'adoology-for-woocommerce'),
            self::MARKER,
            self::TEST_PHONE,
            self::TEST_EMAIL
        );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Adoology Test', 'adoology-for-woocommerce'); ?></h1>
            <?php if ($notice === 'not_confirmed') : ?>
                <div class="notice notice-warning is-dismissible"><p><?php esc_html_e('Nothing was sent: tick the confirmation box first.', 'adoology-for-woocommerce'); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('Each check sends one TEST record to Adoology through the same code the plugin uses for real customers, and shows Adoology\'s real answer. The record is real data in Adoology, marked TEST so you can find and delete it there.', 'adoology-for-woocommerce'); ?></p>

            <h2><?php esc_html_e('Abandoned Cart Check', 'adoology-for-woocommerce'); ?></h2>
            <p><?php esc_html_e('Sends a checkout.incomplete event, the event the plugin sends when a real checkout is abandoned, through the event outbox to the Adoology API.', 'adoology-for-woocommerce'); ?></p>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><?php esc_html_e('Customer', 'adoology-for-woocommerce'); ?></th><td><?php echo esc_html(self::MARKER); ?></td></tr>
                <tr><th scope="row"><?php esc_html_e('Phone / email', 'adoology-for-woocommerce'); ?></th><td><code><?php echo esc_html(self::TEST_PHONE); ?></code> · <code><?php echo esc_html(self::TEST_EMAIL); ?></code></td></tr>
                <tr><th scope="row"><?php esc_html_e('Items', 'adoology-for-woocommerce'); ?></th><td><?php esc_html_e('Up to two of your published simple products, one of each.', 'adoology-for-woocommerce'); ?></td></tr>
            </table>
            <?php if ($blocked !== '') : ?>
                <div class="notice notice-info inline"><p><?php echo esc_html($blocked); ?></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-adoology-confirm="<?php echo esc_attr($confirm); ?>">
                <?php wp_nonce_field(self::ABANDONED_CART_ACTION); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ABANDONED_CART_ACTION); ?>" />
                <p><label><input type="checkbox" name="<?php echo esc_attr(self::CONFIRM_FIELD); ?>" value="1" required <?php disabled($blocked !== ''); ?> /> <?php esc_html_e('I understand this creates a TEST abandoned cart in Adoology.', 'adoology-for-woocommerce'); ?></label></p>
                <?php submit_button(__('Run Abandoned Cart Check', 'adoology-for-woocommerce'), 'primary', 'submit', false, $blocked !== '' ? ['disabled' => 'disabled'] : []); ?>
            </form>

            <h3><?php esc_html_e('Last run', 'adoology-for-woocommerce'); ?></h3>
            <?php self::render_result($last); ?>
        </div>
        <?php
    }

    /**
     * @param  array|null  $result  Stored result.
     */
    private static function render_result($result)
    {
        if (!is_array($result)) {
            echo '<p>' . esc_html__('Not run yet.', 'adoology-for-woocommerce') . '</p>';

            return;
        }
        $labels = [
            'passed' => __('PASSED', 'adoology-for-woocommerce'),
            'failed' => __('FAILED', 'adoology-for-woocommerce'),
            'pending' => __('NOT CONFIRMED YET (still queued)', 'adoology-for-woocommerce'),
            'blocked' => __('NOT RUN (blocked)', 'adoology-for-woocommerce'),
        ];
        $status = (string) ($result['result'] ?? 'failed');
        ?>
        <table class="widefat striped">
            <tbody>
                <tr><th scope="row"><?php esc_html_e('Result', 'adoology-for-woocommerce'); ?></th><td><strong><?php echo esc_html($labels[$status] ?? strtoupper($status)); ?></strong></td></tr>
                <tr><th scope="row"><?php esc_html_e('Ran at', 'adoology-for-woocommerce'); ?></th><td><?php echo esc_html((string) ($result['ran_at'] ?? '')); ?> UTC</td></tr>
                <tr><th scope="row"><?php esc_html_e('HTTP status', 'adoology-for-woocommerce'); ?></th><td><?php echo esc_html($result['http_status'] !== null ? (string) $result['http_status'] : '—'); ?></td></tr>
                <tr><th scope="row"><?php esc_html_e('Delivery record', 'adoology-for-woocommerce'); ?></th><td><?php echo esc_html((string) ($result['delivery_status'] ?? '') !== '' ? (string) $result['delivery_status'] : '—'); ?></td></tr>
                <?php if (($result['error'] ?? '') !== '') : ?>
                    <tr><th scope="row"><?php esc_html_e('Error', 'adoology-for-woocommerce'); ?></th><td><?php echo esc_html((string) $result['error']); ?></td></tr>
                <?php endif; ?>
                <tr><th scope="row"><?php esc_html_e('Response body', 'adoology-for-woocommerce'); ?></th><td><code><?php echo esc_html((string) ($result['response'] ?? '') !== '' ? (string) $result['response'] : '—'); ?></code></td></tr>
                <?php if (!empty($result['payload'])) : ?>
                    <tr><th scope="row"><?php esc_html_e('Sent', 'adoology-for-woocommerce'); ?></th><td><code><?php echo esc_html((string) wp_json_encode($result['payload'])); ?></code></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php
    }
}
