<?php
/**
 * Adoology administration page.
 */

namespace Adoology;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

class Settings
{
    /**
     * @var Settings|null
     */
    private static $instance = null;

    /**
     * @var array<string|false>
     */
    private $page_hooks = [];

    /**
     * @return Settings
     */
    public static function get_instance()
    {
        if (self::$instance === null) {
            self::$instance = new self;
        }

        return self::$instance;
    }

    private function __construct()
    {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_post_adoology_connect', [$this, 'handle_connect']);
        add_action('admin_post_adoology_disconnect', [$this, 'handle_disconnect']);
        add_action('admin_post_adoology_sync_products', [$this, 'handle_sync_products']);
        add_action('admin_post_adoology_retry_events', [$this, 'handle_retry_events']);
        add_action('admin_post_adoology_sync_blocklist', [$this, 'handle_sync_blocklist']);
        add_filter('option_page_capability_adoology_settings', [$this, 'settings_capability']);
        add_filter('option_page_capability_adoology_features', [$this, 'settings_capability']);
    }

    /**
     * Add WooCommerce submenu.
     */
    public function add_menu()
    {
        $this->page_hooks[] = add_menu_page(
            __('Adoology', 'adoology-for-woocommerce'),
            __('Adoology', 'adoology-for-woocommerce'),
            'manage_woocommerce',
            'adoology',
            [$this, 'render_dashboard'],
            'dashicons-shield-alt',
            56
        );
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Dashboard', 'adoology-for-woocommerce'), __('Dashboard', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology', [$this, 'render_dashboard']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Connection', 'adoology-for-woocommerce'), __('Connection', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-connection', [$this, 'render_settings_page']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Sync', 'adoology-for-woocommerce'), __('Sync', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-sync', [$this, 'render_sync']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Incomplete Orders', 'adoology-for-woocommerce'), __('Incomplete Orders', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-incomplete', [$this, 'render_incomplete_orders']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Fraud Protection', 'adoology-for-woocommerce'), __('Fraud Protection', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-fraud', [$this, 'render_fraud']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Order Form', 'adoology-for-woocommerce'), __('Order Form', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-order-form', [$this, 'render_order_form']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Settings', 'adoology-for-woocommerce'), __('Settings', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-settings', [$this, 'render_feature_settings']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Logs', 'adoology-for-woocommerce'), __('Logs', 'adoology-for-woocommerce'), 'manage_woocommerce', 'adoology-logs', [$this, 'render_logs']);
        $this->page_hooks[] = add_submenu_page('adoology', __('Adoology Test', 'adoology-for-woocommerce'), __('Test', 'adoology-for-woocommerce'), TestActions::CAPABILITY, TestActions::PAGE, [TestActions::class, 'render_page']);
    }

    /**
     * Load assets only on this plugin's administration pages.
     *
     * @param  string  $hook_suffix  Current administration page hook.
     */
    public function enqueue_assets($hook_suffix)
    {
        if (!current_user_can('manage_woocommerce') || !in_array($hook_suffix, $this->page_hooks, true)) {
            return;
        }

        wp_enqueue_style('adoology-admin', plugins_url('assets/css/admin.css', ADOOLOGY_PLUGIN_FILE), [], ADOOLOGY_VERSION);
        wp_enqueue_script('adoology-admin', plugins_url('assets/js/admin.js', ADOOLOGY_PLUGIN_FILE), [], ADOOLOGY_VERSION, true);
    }

    /**
     * Register connection settings.
     */
    public function register_settings()
    {
        register_setting('adoology_settings', 'adoology_api_base_url', [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_api_base_url'],
            'default' => 'https://api.adoology.com',
        ]);
        register_setting('adoology_settings', 'adoology_api_token', [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_api_token'],
            'default' => '',
        ]);

        $checkbox_defaults = [
            'adoology_tracking_enabled' => 'yes',
            'adoology_fraud_enabled' => 'yes',
            'adoology_blocklist_enabled' => 'yes',
            'adoology_order_form_enabled' => 'yes',
        ];
        if (!Blocklist::available()) {
            // Its checkbox is not on the form yet, so saving would store "no".
            unset($checkbox_defaults['adoology_blocklist_enabled']);
        }
        foreach ($checkbox_defaults as $option => $default) {
            register_setting('adoology_features', $option, [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitize_checkbox'],
                'default' => $default,
            ]);
        }
        $integer_sanitizers = [
            'adoology_incomplete_timeout_minutes' => 'sanitize_timeout_minutes',
            'adoology_incomplete_expire_days' => 'sanitize_expire_days',
            'adoology_fraud_rate_limit' => 'sanitize_fraud_rate_limit',
            'adoology_duplicate_window_minutes' => 'sanitize_duplicate_window_minutes',
            'adoology_duplicate_block_minutes' => 'sanitize_duplicate_block_minutes',
            'adoology_fraud_flag_threshold' => 'sanitize_risk_threshold',
            'adoology_fraud_hold_threshold' => 'sanitize_risk_threshold',
            'adoology_fraud_block_threshold' => 'sanitize_risk_threshold',
        ];
        register_setting('adoology_features', 'adoology_ip_source', [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitize_ip_source'],
            'default' => 'remote_addr',
        ]);
        foreach ($integer_sanitizers as $option => $sanitizer) {
            register_setting('adoology_features', $option, [
                'type' => 'integer',
                'sanitize_callback' => [$this, $sanitizer],
            ]);
        }
    }

    /**
     * Validate API base URL before storage.
     *
     * @param  string  $value  Submitted URL.
     * @return string
     */
    public function sanitize_api_base_url($value)
    {
        $validated = ApiClient::validate_base_url($value);
        if (is_wp_error($validated)) {
            add_settings_error('adoology_api_base_url', 'invalid_api_url', $validated->get_error_message());

            return (string) Options::get('adoology_api_base_url', 'https://api.adoology.com');
        }
        $current = (string) Options::get('adoology_api_base_url', 'https://api.adoology.com');
        if ($current !== '' && !hash_equals($current, $validated)) {
            if (Connection::is_connected()) {
                add_settings_error('adoology_api_base_url', 'api_url_locked', __('Disconnect the store before changing the Adoology API URL.', 'adoology-for-woocommerce'));

                return $current;
            }
            Options::delete('adoology_api_token');
            add_settings_error('adoology_api_base_url', 'api_url_changed', __('API URL changed. Enter the workspace API key again.', 'adoology-for-woocommerce'), 'warning');
        }

        return $validated;
    }

    /**
     * Encrypt a submitted workspace token and never expose the stored value.
     *
     * @param  string  $value  Submitted token.
     * @return string
     */
    public function sanitize_api_token($value)
    {
        $value = trim(sanitize_text_field((string) $value));
        $stored = (string) Options::get('adoology_api_token', '');
        if ($value === '') {
            return $stored;
        }
        if (strpos($value, Crypto::PREFIX) === 0) {
            return is_wp_error(Crypto::decrypt($value, 'adoology_api_token')) ? $stored : $value;
        }
        if (!ApiClient::is_valid_token($value)) {
            add_settings_error('adoology_api_token', 'invalid_api_token', __('Enter a valid Adoology workspace API key beginning with dc_.', 'adoology-for-woocommerce'));

            return $stored;
        }

        $encrypted = Crypto::encrypt($value, 'adoology_api_token');
        if (is_wp_error($encrypted)) {
            add_settings_error('adoology_api_token', 'token_encryption_failed', $encrypted->get_error_message());

            return $stored;
        }

        return $encrypted;
    }

    /**
     * Let WooCommerce managers save this settings group.
     *
     * @return string
     */
    public function settings_capability()
    {
        return 'manage_woocommerce';
    }

    /**
     * Normalize a checkbox option.
     *
     * @param  mixed  $value  Submitted value.
     * @return string
     */
    public function sanitize_checkbox($value)
    {
        return $value === 'yes' ? 'yes' : 'no';
    }

    /**
     * Minute settings accept any whole number from 0 up, used exactly as
     * entered. An empty or non-numeric submission keeps the saved value.
     *
     * @param  mixed  $value  Submitted value.
     * @param  string  $option  Option being saved.
     * @param  int  $default  Fallback when nothing valid is saved yet.
     * @return int
     */
    private function sanitize_minutes($value, $option, $default)
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if (!is_numeric($value)) {
            return Options::minutes($option, $default);
        }

        return max(0, (int) $value);
    }

    public function sanitize_timeout_minutes($value)
    {
        return $this->sanitize_minutes($value, 'adoology_incomplete_timeout_minutes', 30);
    }

    public function sanitize_expire_days($value)
    {
        return min(90, max(1, absint($value)));
    }

    public function sanitize_fraud_rate_limit($value)
    {
        return min(100, max(2, absint($value)));
    }

    public function sanitize_duplicate_window_minutes($value)
    {
        return $this->sanitize_minutes($value, 'adoology_duplicate_window_minutes', 60);
    }

    public function sanitize_duplicate_block_minutes($value)
    {
        return $this->sanitize_minutes($value, 'adoology_duplicate_block_minutes', 5);
    }

    public function sanitize_risk_threshold($value)
    {
        return min(100, max(1, absint($value)));
    }

    /**
     * Connect by finding this store's existing connection in Adoology
     * (read-only lookup; nothing is created).
     */
    public function handle_connect()
    {
        $this->authorize_action('adoology_connect');
        $this->redirect_with_result('adoology_connect', Connection::connect());
    }

    /**
     * Disconnect backend channel.
     */
    public function handle_disconnect()
    {
        $this->authorize_action('adoology_disconnect');
        $this->redirect_with_result('adoology_disconnect', Connection::disconnect());
    }

    /**
     * Start manual product synchronization.
     */
    public function handle_sync_products()
    {
        $this->authorize_action('adoology_sync_products');
        $connection_id = Connection::connection_id();
        $result = $connection_id === ''
            ? new WP_Error('adoology_not_connected', __('Connect the store before starting synchronization.', 'adoology-for-woocommerce'))
            : ApiClient::start_product_sync($connection_id);
        if ($connection_id !== '' && !is_wp_error($result)) {
            delete_transient('adoology_sync_runs_' . md5($connection_id));
        }
        $this->redirect_with_result('adoology_sync', is_wp_error($result) ? $result : true);
    }

    /**
     * Recent sync runs, cached briefly so the Sync page never waits on the API
     * on every load.
     *
     * @param  string  $connection_id  Connection ID.
     * @return array|WP_Error
     */
    public static function cached_sync_runs($connection_id)
    {
        $transient = 'adoology_sync_runs_' . md5((string) $connection_id);
        $cached = get_transient($transient);
        if (is_array($cached)) {
            return $cached;
        }
        $runs = ApiClient::get_sync_runs($connection_id);
        if (!is_wp_error($runs)) {
            set_transient($transient, $runs, MINUTE_IN_SECONDS);
        }

        return $runs;
    }

    /**
     * Download the workspace blocklist now.
     */
    public function handle_sync_blocklist()
    {
        $this->authorize_action('adoology_sync_blocklist');
        $this->redirect_with_result('adoology_blocklist', Blocklist::refresh());
    }

    /**
     * Which header holds the real visitor IP.
     *
     * @param  mixed  $value  Submitted value.
     * @return string
     */
    public function sanitize_ip_source($value)
    {
        $value = sanitize_key((string) $value);

        return in_array($value, ['remote_addr', 'cf-connecting-ip', 'x-forwarded-for'], true) ? $value : 'remote_addr';
    }

    /**
     * Retry dead-letter and retrying event rows.
     */
    public function handle_retry_events()
    {
        global $wpdb;

        $this->authorize_action('adoology_retry_events');
        $events_table = Database::events_table();
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'pending', attempts = 0, available_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE status IN ('failed','retrying')", $events_table));
        Events::schedule_processing();
        $this->redirect_with_result('adoology_retry', true);
    }

    /**
     * Render admin page.
     */
    public function render_settings_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $connection_id = Connection::connection_id();
        $state = Options::get('adoology_connection_state', []);
        $state = is_array($state) ? $state : [];
        $status = isset($state['status']) ? sanitize_key((string) $state['status']) : 'not_connected';
        $token_set = Crypto::has_secret('adoology_api_token');
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Adoology', 'adoology-for-woocommerce'); ?></h1>
            <?php settings_errors(); ?>
            <?php $this->render_action_notice(); ?>

            <h2><?php esc_html_e('Connection', 'adoology-for-woocommerce'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Status', 'adoology-for-woocommerce'); ?></th>
                    <td><strong><?php echo esc_html(ucwords(str_replace('_', ' ', $status))); ?></strong></td>
                </tr>
                <?php if (!empty($state['name'])) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Store', 'adoology-for-woocommerce'); ?></th>
                        <td><?php echo esc_html((string) $state['name']); ?></td>
                    </tr>
                <?php endif; ?>
                <?php if (!empty($state['base_url'])) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Store URL', 'adoology-for-woocommerce'); ?></th>
                        <td><code><?php echo esc_html((string) $state['base_url']); ?></code></td>
                    </tr>
                <?php endif; ?>
                <?php if ($connection_id !== '') : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Connection ID', 'adoology-for-woocommerce'); ?></th>
                        <td><code><?php echo esc_html($connection_id); ?></code></td>
                    </tr>
                <?php endif; ?>
                <?php if (!empty($state['checked_at'])) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Last checked', 'adoology-for-woocommerce'); ?></th>
                        <td><?php echo esc_html((string) $state['checked_at']); ?> UTC</td>
                    </tr>
                <?php endif; ?>
                <?php if (!empty($state['last_full_sync_at'])) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('Last full sync', 'adoology-for-woocommerce'); ?></th>
                        <td><?php echo esc_html((string) $state['last_full_sync_at']); ?></td>
                    </tr>
                <?php endif; ?>
                <?php if (isset($state['error_count'])) : ?>
                    <tr>
                        <th scope="row"><?php esc_html_e('API errors', 'adoology-for-woocommerce'); ?></th>
                        <td><?php echo esc_html((string) (int) $state['error_count']); ?></td>
                    </tr>
                <?php endif; ?>
            </table>

            <h2><?php esc_html_e('Credentials', 'adoology-for-woocommerce'); ?></h2>
            <form method="post" action="options.php">
                <?php settings_fields('adoology_settings'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="adoology_api_base_url"><?php esc_html_e('Adoology API URL', 'adoology-for-woocommerce'); ?></label></th>
                        <td><input name="adoology_api_base_url" id="adoology_api_base_url" type="url" class="regular-text" value="<?php echo esc_attr((string) Options::get('adoology_api_base_url', 'https://api.adoology.com')); ?>" required /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="adoology_api_token"><?php esc_html_e('Workspace API Key', 'adoology-for-woocommerce'); ?></label></th>
                        <td>
                            <input name="adoology_api_token" id="adoology_api_token" type="password" class="regular-text" value="" autocomplete="new-password" maxlength="512" placeholder="<?php echo $token_set ? esc_attr__('Key saved; leave blank to keep it', 'adoology-for-woocommerce') : esc_attr('dc_...'); ?>" />
                            <p class="description"><?php esc_html_e('Stored encrypted. Existing keys are never rendered into HTML.', 'adoology-for-woocommerce'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('Save Credentials', 'adoology-for-woocommerce')); ?>
            </form>

            <?php if ($connection_id === '') : ?>
                <p class="description"><?php
                printf(
                    /* translators: %s: this store's URL. */
                    esc_html__('Connect Store looks up %s in your Adoology workspace. Add the store in Adoology first; nothing is created from here.', 'adoology-for-woocommerce'),
                    '<code>' . esc_html(Connection::site_url()) . '</code>'
                );
                ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('adoology_connect'); ?>
                    <input type="hidden" name="action" value="adoology_connect" />
                    <?php submit_button(__('Connect Store', 'adoology-for-woocommerce'), 'primary', 'submit', false, $token_set ? [] : ['disabled' => 'disabled']); ?>
                </form>
            <?php else : ?>
                <p><?php esc_html_e('This store is linked to its connection in Adoology. The connection itself, WooCommerce API access, webhooks and synchronization are managed in the Adoology panel.', 'adoology-for-woocommerce'); ?></p>
                <?php if ($status === 'needs_reconnect') : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="adoology-connection-action">
                        <?php wp_nonce_field('adoology_connect'); ?>
                        <input type="hidden" name="action" value="adoology_connect" />
                        <?php submit_button(__('Repair Connection', 'adoology-for-woocommerce'), 'primary', 'submit', false, $token_set ? [] : ['disabled' => 'disabled']); ?>
                    </form>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="adoology-connection-action" data-adoology-confirm="<?php echo esc_attr__('Disconnect this store from Adoology?', 'adoology-for-woocommerce'); ?>">
                    <?php wp_nonce_field('adoology_disconnect'); ?>
                    <input type="hidden" name="action" value="adoology_disconnect" />
                    <?php submit_button(__('Disconnect', 'adoology-for-woocommerce'), 'delete', 'submit', false); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render operational dashboard.
     */
    public function render_dashboard()
    {
        global $wpdb;

        $this->guard_page();
        $state = Options::get('adoology_connection_state', []);
        $state = is_array($state) ? $state : [];
        $events_table = Database::events_table();
        $incomplete_table = Database::incomplete_table();
        $events = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $events_table), OBJECT_K);
        $incomplete = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $incomplete_table), OBJECT_K);
        $risk_orders = wc_get_orders([
            'limit' => 1,
            'paginate' => true,
            'meta_query' => [[
                'key' => '_adoology_risk_score',
                'value' => max(1, (int) Options::get('adoology_fraud_flag_threshold', 30)),
                'compare' => '>=',
                'type' => 'NUMERIC',
            ]],
        ]);
        $last_sync = $state['last_full_sync_at'] ?? null;
        $last_sync_timestamp = is_string($last_sync) ? strtotime($last_sync) : false;
        $last_sync_display = $last_sync_timestamp === false
            ? __('Not available', 'adoology-for-woocommerce')
            : sprintf(
                /* translators: 1: date, 2: time. */
                __('%1$s at %2$s', 'adoology-for-woocommerce'),
                wp_date(get_option('date_format'), $last_sync_timestamp),
                wp_date(get_option('time_format'), $last_sync_timestamp)
            );
        $cards = [
            __('Connection', 'adoology-for-woocommerce') => ucfirst((string) ($state['status'] ?? 'not connected')),
            __('Queued events', 'adoology-for-woocommerce') => $this->group_count($events, ['pending', 'retrying']),
            __('Sent events', 'adoology-for-woocommerce') => $this->group_count($events, ['sent']),
            __('Incomplete orders', 'adoology-for-woocommerce') => $this->group_count($incomplete, ['incomplete']),
            __('Recovered orders', 'adoology-for-woocommerce') => $this->group_count($incomplete, ['recovered']),
            __('Flagged orders', 'adoology-for-woocommerce') => is_object($risk_orders) && isset($risk_orders->total) ? (int) $risk_orders->total : 0,
            __('API errors', 'adoology-for-woocommerce') => (int) ($state['error_count'] ?? 0),
            __('Last successful sync', 'adoology-for-woocommerce') => $last_sync_display,
        ];
        ?>
        <div class="wrap"><h1><?php esc_html_e('Adoology Dashboard', 'adoology-for-woocommerce'); ?></h1>
            <?php $this->render_action_notice(); ?>
            <div class="adoology-cards">
                <?php foreach ($cards as $label => $value) : ?>
                    <div class="adoology-card"><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html((string) $value); ?></strong></div>
                <?php endforeach; ?>
            </div>
            <p><a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=adoology-sync')); ?>"><?php esc_html_e('Open synchronization', 'adoology-for-woocommerce'); ?></a> <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=adoology-incomplete')); ?>"><?php esc_html_e('View incomplete orders', 'adoology-for-woocommerce'); ?></a></p>
        </div>
        <?php
    }

    /**
     * Render synchronization controls and recent backend runs.
     */
    public function render_sync()
    {
        $this->guard_page();
        $connection_id = Connection::connection_id();
        $runs = $connection_id ? self::cached_sync_runs($connection_id) : new WP_Error('not_connected', __('Store is not connected.', 'adoology-for-woocommerce'));
        ?>
        <div class="wrap"><h1><?php esc_html_e('Adoology Sync', 'adoology-for-woocommerce'); ?></h1>
            <?php $this->render_action_notice(); ?>
            <p><?php esc_html_e('Adoology automatically imports products, orders, and customers after WooCommerce authorization. Product sync can also be started manually.', 'adoology-for-woocommerce'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('adoology_sync_products'); ?><input type="hidden" name="action" value="adoology_sync_products" />
                <?php submit_button(__('Sync Products Now', 'adoology-for-woocommerce'), 'primary', 'submit', false, $connection_id ? [] : ['disabled' => 'disabled']); ?>
            </form>
            <h2><?php esc_html_e('Recent Runs', 'adoology-for-woocommerce'); ?></h2>
            <?php if (is_wp_error($runs)) : ?><div class="notice notice-warning inline"><p><?php echo esc_html($runs->get_error_message()); ?></p></div>
            <?php else : ?>
                <table class="widefat striped"><thead><tr><th><?php esc_html_e('Resource', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Mode', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Status', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Processed', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Failed', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Updated', 'adoology-for-woocommerce'); ?></th></tr></thead><tbody>
                <?php foreach ((array) ($runs['data'] ?? []) as $run) : $attributes = (array) ($run['attributes'] ?? []); ?>
                    <tr><td><?php echo esc_html((string) ($attributes['resource'] ?? '')); ?></td><td><?php echo esc_html((string) ($attributes['mode'] ?? '')); ?></td><td><?php echo esc_html((string) ($attributes['status'] ?? '')); ?></td><td><?php echo esc_html((string) (int) ($attributes['records_processed'] ?? 0)); ?></td><td><?php echo esc_html((string) (int) ($attributes['records_failed'] ?? 0)); ?></td><td><?php echo esc_html((string) ($attributes['updated_at'] ?? '')); ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render tracked incomplete orders (read-only; editing happens in Adoology).
     */
    public function render_incomplete_orders()
    {
        global $wpdb;

        $this->guard_page();
        // Read-only view selector on a capability-checked page; nothing is changed.
        $detail_id = isset($_GET['detail']) ? absint($_GET['detail']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($detail_id > 0) {
            $this->render_incomplete_detail($detail_id);

            return;
        }

        $incomplete_table = Database::incomplete_table();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY updated_at DESC LIMIT 100', $incomplete_table), ARRAY_A);
        ?>
        <div class="wrap"><h1><?php esc_html_e('Incomplete Orders', 'adoology-for-woocommerce'); ?></h1>
            <p><?php esc_html_e('Checkout and landing-page starts are marked incomplete after the configured inactivity window. Records are read-only here; contact, recovery, and order creation are managed in Adoology.', 'adoology-for-woocommerce'); ?></p>
            <table class="widefat striped"><thead><tr><th><?php esc_html_e('Status', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Flow', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Customer', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Product', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Value', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Stage', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Last activity', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Order', 'adoology-for-woocommerce'); ?></th><th></th></tr></thead><tbody>
            <?php if (!$rows) : ?><tr><td colspan="9"><?php esc_html_e('No tracked checkouts.', 'adoology-for-woocommerce'); ?></td></tr><?php endif; ?>
            <?php foreach ($rows as $row) : $customer = $this->checkout_customer($row);
                $product = wc_get_product((int) ($row['variation_id'] ?: $row['product_id'])); ?>
                <tr><td><strong><?php echo esc_html(ucfirst($row['status'])); ?></strong></td><td><?php echo esc_html(str_replace('_', ' ', $row['flow'])); ?></td><td><?php echo esc_html(trim(($customer['name'] ?? '') . ' ' . ($customer['phone'] ?? '')) ?: __('Anonymous', 'adoology-for-woocommerce')); ?></td><td><?php echo esc_html($product ? $product->get_name() : '#' . $row['product_id']); ?> × <?php echo esc_html((string) $row['quantity']); ?></td><td><?php echo wp_kses_post(wc_price(((int) $row['value_minor']) / 10 ** wc_get_price_decimals(), ['currency' => $row['currency']])); ?></td><td><?php echo esc_html($row['form_stage']); ?></td><td><?php echo esc_html($row['last_activity_at']); ?> UTC</td><td><?php if ($row['order_id']) : ?><a href="<?php echo esc_url($this->order_edit_url($row['order_id'])); ?>">#<?php echo esc_html((string) $row['order_id']); ?></a><?php else : ?>—<?php endif; ?></td><td><a href="<?php echo esc_url(add_query_arg(['page' => 'adoology-incomplete', 'detail' => (int) $row['id']], admin_url('admin.php'))); ?>"><?php esc_html_e('View', 'adoology-for-woocommerce'); ?></a></td></tr>
            <?php endforeach; ?></tbody></table>
        </div>
        <?php
    }

    /**
     * Render one read-only incomplete checkout record.
     *
     * @param  int  $id  Row ID.
     */
    private function render_incomplete_detail($id)
    {
        global $wpdb;

        $incomplete_table = Database::incomplete_table();
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $incomplete_table, $id), ARRAY_A);
        if (!$row) {
            echo '<div class="wrap"><h1>' . esc_html__('Incomplete Orders', 'adoology-for-woocommerce') . '</h1><div class="notice notice-error inline"><p>' . esc_html__('Record not found.', 'adoology-for-woocommerce') . '</p></div><p><a class="button" href="' . esc_url(admin_url('admin.php?page=adoology-incomplete')) . '">' . esc_html__('Back to list', 'adoology-for-woocommerce') . '</a></p></div>';

            return;
        }

        $customer = $this->checkout_customer($row);
        $product = wc_get_product((int) ($row['variation_id'] ?: $row['product_id']));
        $fields = [
            __('Status', 'adoology-for-woocommerce') => esc_html(ucfirst($row['status'])),
            __('Flow', 'adoology-for-woocommerce') => esc_html(str_replace('_', ' ', $row['flow'])),
            __('Checkout ID', 'adoology-for-woocommerce') => esc_html($row['checkout_id']),
            __('Stage', 'adoology-for-woocommerce') => esc_html($row['form_stage']),
            __('Name', 'adoology-for-woocommerce') => esc_html(($customer['name'] ?? '') ?: __('Anonymous', 'adoology-for-woocommerce')),
            __('Phone', 'adoology-for-woocommerce') => esc_html((string) ($customer['phone'] ?? '')),
            __('Email', 'adoology-for-woocommerce') => esc_html((string) ($customer['email'] ?? '')),
            __('Address', 'adoology-for-woocommerce') => esc_html(trim(($customer['address'] ?? '') . ' ' . ($customer['city'] ?? '') . ' ' . ($customer['postcode'] ?? '') . ' ' . ($customer['country'] ?? ''))),
            __('Product', 'adoology-for-woocommerce') => esc_html(($product ? $product->get_name() : '#' . $row['product_id']) . ' × ' . $row['quantity']),
            __('Value', 'adoology-for-woocommerce') => wp_kses_post(wc_price(((int) $row['value_minor']) / 10 ** wc_get_price_decimals(), ['currency' => $row['currency']])),
            __('Landing page', 'adoology-for-woocommerce') => esc_url((string) $row['landing_page']),
            __('Last activity', 'adoology-for-woocommerce') => esc_html($row['last_activity_at']) . ' UTC',
            __('Created', 'adoology-for-woocommerce') => esc_html($row['created_at']) . ' UTC',
            __('Expires', 'adoology-for-woocommerce') => esc_html($row['expires_at']) . ' UTC',
        ];
        ?>
        <div class="wrap"><h1><?php esc_html_e('Incomplete Order', 'adoology-for-woocommerce'); ?></h1>
            <p><?php esc_html_e('Read-only snapshot. Contact, recovery, and order creation are managed in Adoology.', 'adoology-for-woocommerce'); ?></p>
            <table class="form-table" role="presentation">
                <?php foreach ($fields as $label => $value) : ?>
                    <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each field value is escaped above.?></td></tr>
                <?php endforeach; ?>
                <?php if ((int) $row['order_id'] > 0) : ?>
                    <tr><th scope="row"><?php esc_html_e('Order', 'adoology-for-woocommerce'); ?></th><td><a href="<?php echo esc_url($this->order_edit_url($row['order_id'])); ?>">#<?php echo esc_html((string) $row['order_id']); ?></a></td></tr>
                <?php endif; ?>
            </table>
            <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=adoology-incomplete')); ?>"><?php esc_html_e('Back to list', 'adoology-for-woocommerce'); ?></a></p>
        </div>
        <?php
    }

    /**
     * Render fraud settings and assessed orders.
     */
    public function render_fraud()
    {
        $this->guard_page();
        $threshold = max(1, (int) Options::get('adoology_fraud_flag_threshold', 30));
        $orders = wc_get_orders([
            'limit' => 50,
            'orderby' => 'date',
            'order' => 'DESC',
            'meta_query' => [['key' => '_adoology_risk_score', 'value' => $threshold, 'compare' => '>=', 'type' => 'NUMERIC']],
        ]);
        ?>
        <div class="wrap"><h1><?php esc_html_e('Fraud Protection', 'adoology-for-woocommerce'); ?></h1>
            <?php $this->render_action_notice(); ?>
            <p><?php esc_html_e('Signals use visitor IP velocity, duplicate contacts/products, invalid contact data, suspicious user agents, and a server-side honeypot. Orders from a contact that already ordered within the hard-block window are rejected outright.', 'adoology-for-woocommerce'); ?></p>
            <p><strong><?php esc_html_e('Actions:', 'adoology-for-woocommerce'); ?></strong> <?php printf(
                /* translators: 1: flag threshold, 2: hold threshold, 3: block threshold. */
                esc_html__('Flag at %1$d, hold at %2$d, block at %3$d.', 'adoology-for-woocommerce'),
                absint($threshold),
                absint((int) Options::get('adoology_fraud_hold_threshold', 60)),
                absint((int) Options::get('adoology_fraud_block_threshold', 90))
            ); ?></p>
            <?php if (Blocklist::available()) : ?>
            <?php $blocklist = Blocklist::summary(); ?>
            <h2><?php esc_html_e('Workspace blocklist', 'adoology-for-woocommerce'); ?></h2>
            <p><?php esc_html_e('Phones, IP addresses and devices blocked in Adoology are flagged at checkout; the order is still accepted. Manage the list in Adoology → Settings → Blocklist.', 'adoology-for-woocommerce'); ?></p>
            <p><?php
            if ($blocklist['fetched_at'] > 0) {
                printf(
                    /* translators: 1: number of blocks, 2: last sync time. */
                    esc_html__('%1$d active blocks, last synced %2$s.', 'adoology-for-woocommerce'),
                    absint($blocklist['count']),
                    esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $blocklist['fetched_at']))
                );
            } else {
                esc_html_e('Not synced yet.', 'adoology-for-woocommerce');
            }
        ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('adoology_sync_blocklist'); ?>
                <input type="hidden" name="action" value="adoology_sync_blocklist" />
                <?php submit_button(__('Sync now', 'adoology-for-woocommerce'), 'secondary', 'submit', false); ?>
            </form>
            <?php endif; ?>
            <h2><?php esc_html_e('Flagged orders', 'adoology-for-woocommerce'); ?></h2>
            <table class="widefat striped"><thead><tr><th><?php esc_html_e('Order', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Score', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Action', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Signals', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Status', 'adoology-for-woocommerce'); ?></th></tr></thead><tbody>
            <?php if (!$orders) : ?><tr><td colspan="5"><?php esc_html_e('No flagged orders.', 'adoology-for-woocommerce'); ?></td></tr><?php endif; ?>
            <?php foreach ($orders as $order) : ?><tr><td><a href="<?php echo esc_url($this->order_edit_url($order->get_id())); ?>">#<?php echo esc_html((string) $order->get_id()); ?></a></td><td><?php echo esc_html((string) $order->get_meta('_adoology_risk_score', true)); ?>/100</td><td><?php echo esc_html((string) $order->get_meta('_adoology_risk_action', true)); ?></td><td><?php echo esc_html(implode(', ', (array) json_decode((string) $order->get_meta('_adoology_risk_signals', true), true))); ?></td><td><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td></tr><?php endforeach; ?>
            </tbody></table>
        </div>
        <?php
    }

    /**
     * Render form usage documentation.
     */
    public function render_order_form()
    {
        $this->guard_page();
        ?>
        <div class="wrap"><h1><?php esc_html_e('Adoology Order Form', 'adoology-for-woocommerce'); ?></h1>
            <p><?php esc_html_e('Creates a normal WooCommerce order without requiring the WooCommerce cart. Payment gateways continue through WooCommerce order-pay pages.', 'adoology-for-woocommerce'); ?></p>
            <h2><?php esc_html_e('Shortcode', 'adoology-for-woocommerce'); ?></h2><p><code>[adoology_order_form product_id="123"]</code></p>
            <p><code>[adoology_order_form product_id="123" title="Order today" delivery_options="standard:Standard Delivery,pickup:Pickup"]</code></p>
            <h2><?php esc_html_e('Block', 'adoology-for-woocommerce'); ?></h2><p><?php esc_html_e('Add the “Adoology Order Form” block and enter a WooCommerce product ID in its sidebar.', 'adoology-for-woocommerce'); ?></p>
        </div>
        <?php
    }

    /**
     * Render feature settings.
     */
    public function render_feature_settings()
    {
        $this->guard_page();
        ?>
        <div class="wrap"><h1><?php esc_html_e('Adoology Settings', 'adoology-for-woocommerce'); ?></h1><?php settings_errors(); ?>
            <p><?php esc_html_e('Incomplete-order (abandoned cart) tracking is on by default. Make sure the store privacy policy covers it and that you obtain any consent required in your jurisdiction, or turn it off here.', 'adoology-for-woocommerce'); ?></p>
            <form method="post" action="options.php"><?php settings_fields('adoology_features'); ?>
                <table class="form-table" role="presentation">
                    <?php $this->checkbox_row('adoology_tracking_enabled', __('Incomplete-order tracking', 'adoology-for-woocommerce')); ?>
                    <?php $this->number_row('adoology_incomplete_timeout_minutes', __('Mark incomplete after (minutes)', 'adoology-for-woocommerce'), 0, null, 30, __('Any whole number of minutes, 0 or more. 0 marks a checkout incomplete on the next background run (about every minute).', 'adoology-for-woocommerce')); ?>
                    <?php $this->number_row('adoology_incomplete_expire_days', __('Expire data after (days)', 'adoology-for-woocommerce'), 1, 90, 7); ?>
                    <?php $this->checkbox_row('adoology_fraud_enabled', __('Fraud and bot protection', 'adoology-for-woocommerce')); ?>
                    <?php if (Blocklist::available()) : ?>
                        <?php $this->checkbox_row('adoology_blocklist_enabled', __('Check the Adoology blocklist at checkout', 'adoology-for-woocommerce')); ?>
                    <?php endif; ?>
                    <tr><th scope="row"><label for="adoology_ip_source"><?php esc_html_e('Visitor IP comes from', 'adoology-for-woocommerce'); ?></label></th><td>
                        <?php $ip_source = (string) Options::get('adoology_ip_source', 'remote_addr'); ?>
                        <select id="adoology_ip_source" name="adoology_ip_source">
                            <option value="remote_addr" <?php selected($ip_source, 'remote_addr'); ?>><?php esc_html_e('Direct connection (REMOTE_ADDR)', 'adoology-for-woocommerce'); ?></option>
                            <option value="cf-connecting-ip" <?php selected($ip_source, 'cf-connecting-ip'); ?>><?php esc_html_e('Cloudflare (CF-Connecting-IP)', 'adoology-for-woocommerce'); ?></option>
                            <option value="x-forwarded-for" <?php selected($ip_source, 'x-forwarded-for'); ?>><?php esc_html_e('Proxy or load balancer (X-Forwarded-For)', 'adoology-for-woocommerce'); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e('Pick the header your host sets. Behind Cloudflare or a proxy, the direct connection is the proxy, so IP blocks would not work.', 'adoology-for-woocommerce'); ?></p>
                    </td></tr>
                    <?php $this->number_row('adoology_fraud_rate_limit', __('Order attempts per 10 minutes', 'adoology-for-woocommerce'), 2, 100, 5); ?>
                    <?php $this->number_row('adoology_duplicate_window_minutes', __('Duplicate-order window (minutes, 0 disables)', 'adoology-for-woocommerce'), 0, null, 60); ?>
                    <?php $this->number_row('adoology_duplicate_block_minutes', __('Duplicate-order hard block (minutes, 0 disables)', 'adoology-for-woocommerce'), 0, null, 5); ?>
                    <?php $this->number_row('adoology_fraud_flag_threshold', __('Flag threshold', 'adoology-for-woocommerce'), 1, 100, 30); ?>
                    <?php $this->number_row('adoology_fraud_hold_threshold', __('Hold threshold', 'adoology-for-woocommerce'), 1, 100, 60); ?>
                    <?php $this->number_row('adoology_fraud_block_threshold', __('Block threshold', 'adoology-for-woocommerce'), 1, 100, 90); ?>
                    <?php $this->checkbox_row('adoology_order_form_enabled', __('Landing-page order form', 'adoology-for-woocommerce')); ?>
                </table><?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Render event delivery log.
     */
    public function render_logs()
    {
        global $wpdb;

        $this->guard_page();
        $events_table = Database::events_table();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT event_id, event_name, status, attempts, last_error, created_at, sent_at FROM %i ORDER BY id DESC LIMIT 100', $events_table), ARRAY_A);
        ?>
        <div class="wrap"><h1><?php esc_html_e('Adoology Logs', 'adoology-for-woocommerce'); ?></h1><?php $this->render_action_notice(); ?>
            <form class="adoology-log-actions" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('adoology_retry_events'); ?><input type="hidden" name="action" value="adoology_retry_events" /><?php submit_button(__('Retry Failed Events', 'adoology-for-woocommerce'), 'secondary', 'submit', false); ?></form>
            <table class="widefat striped"><thead><tr><th><?php esc_html_e('Event', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Status', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Attempts', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Error', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Created', 'adoology-for-woocommerce'); ?></th><th><?php esc_html_e('Sent', 'adoology-for-woocommerce'); ?></th></tr></thead><tbody>
            <?php if (!$rows) : ?><tr><td colspan="6"><?php esc_html_e('No event deliveries.', 'adoology-for-woocommerce'); ?></td></tr><?php endif; ?>
            <?php foreach ($rows as $row) : ?><tr><td><code><?php echo esc_html($row['event_name']); ?></code><br><small><?php echo esc_html($row['event_id']); ?></small></td><td><?php echo esc_html($row['status']); ?></td><td><?php echo esc_html((string) $row['attempts']); ?></td><td><?php echo esc_html((string) $row['last_error']); ?></td><td><?php echo esc_html($row['created_at']); ?> UTC</td><td><?php echo esc_html((string) $row['sent_at']); ?></td></tr><?php endforeach; ?>
            </tbody></table>
        </div>
        <?php
    }

    private function guard_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to manage Adoology.', 'adoology-for-woocommerce'));
        }
    }

    private function group_count($groups, $statuses)
    {
        $total = 0;
        foreach ($statuses as $status) {
            if (isset($groups[$status]->total)) {
                $total += (int) $groups[$status]->total;
            }
        }

        return $total;
    }

    private function checkout_customer($row)
    {
        if (empty($row['customer_data'])) {
            return [];
        }
        $decrypted = Crypto::decrypt($row['customer_data'], 'adoology_checkout_' . $row['checkout_id']);
        $decoded = is_wp_error($decrypted) ? null : json_decode($decrypted, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function order_edit_url($order_id)
    {
        $order = wc_get_order((int) $order_id);

        return $order ? $order->get_edit_order_url() : admin_url('edit.php?post_type=shop_order');
    }

    private function checkbox_row($option, $label)
    {
        // Every feature checkbox, abandoned-cart tracking included, defaults to on.
        $default = 'yes';
        ?><tr><th scope="row"><?php echo esc_html($label); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr($option); ?>" value="yes" <?php checked(Options::get($option, $default), 'yes'); ?> /> <?php esc_html_e('Enabled', 'adoology-for-woocommerce'); ?></label></td></tr><?php
    }

    /**
     * Render one numeric setting.
     *
     * @param  string  $option  Option name.
     * @param  string  $label  Label.
     * @param  int  $min  Lowest accepted value.
     * @param  int|null  $max  Highest accepted value, or null for no upper limit.
     * @param  int  $default  Value shown when nothing is saved.
     * @param  string  $description  Optional help text.
     */
    private function number_row($option, $label, $min, $max, $default, $description = '')
    {
        ?><tr><th scope="row"><label for="<?php echo esc_attr($option); ?>"><?php echo esc_html($label); ?></label></th><td><input type="number" class="small-text" step="1" id="<?php echo esc_attr($option); ?>" name="<?php echo esc_attr($option); ?>" value="<?php echo esc_attr((string) Options::get($option, $default)); ?>" min="<?php echo esc_attr((string) $min); ?>"<?php if ($max !== null) : ?> max="<?php echo esc_attr((string) $max); ?>"<?php endif; ?> /><?php if ($description !== '') : ?><p class="description"><?php echo esc_html($description); ?></p><?php endif; ?></td></tr><?php
    }

    /**
     * Verify capability and action nonce.
     *
     * @param  string  $action  Nonce action.
     */
    private function authorize_action($action)
    {
        $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if (!current_user_can('manage_woocommerce') || $request_method !== 'POST') {
            wp_die(esc_html__('Security check failed.', 'adoology-for-woocommerce'));
        }
        check_admin_referer($action);
    }

    /**
     * Redirect to admin page with a safe result flag.
     *
     * @param  string  $action  Action query key.
     * @param  true|WP_Error  $result  Action result.
     */
    private function redirect_with_result($action, $result)
    {
        set_transient('adoology_admin_notice_' . get_current_user_id(), [
            'action' => sanitize_key($action),
            'status' => is_wp_error($result) ? 'error' : 'ok',
            'message' => is_wp_error($result) ? Logger::redact_string(sanitize_text_field($result->get_error_message())) : '',
        ], MINUTE_IN_SECONDS);
        $pages = [
            'adoology_connect' => 'adoology-connection',
            'adoology_disconnect' => 'adoology-connection',
            'adoology_sync' => 'adoology-sync',
            'adoology_retry' => 'adoology-logs',
            'adoology_blocklist' => 'adoology-fraud',
        ];
        wp_safe_redirect(add_query_arg('page', $pages[$action] ?? 'adoology', admin_url('admin.php')));
        exit;
    }

    /**
     * Render action result from allowlisted query flags.
     */
    private function render_action_notice()
    {
        $actions = [
            'adoology_connect' => __('Store connected: Adoology found this store\'s connection.', 'adoology-for-woocommerce'),
            'adoology_disconnect' => __('Store disconnected from Adoology.', 'adoology-for-woocommerce'),
            'adoology_sync' => __('Product synchronization started.', 'adoology-for-woocommerce'),
            'adoology_retry' => __('Failed events queued for retry.', 'adoology-for-woocommerce'),
            'adoology_blocklist' => __('Blocklist synced.', 'adoology-for-woocommerce'),
        ];
        $transient = 'adoology_admin_notice_' . get_current_user_id();
        $notice = get_transient($transient);
        delete_transient($transient);
        if (!is_array($notice) || !isset($notice['action'], $notice['status']) || !isset($actions[$notice['action']])) {
            return;
        }
        if ($notice['status'] === 'ok') {
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($actions[$notice['action']]));
        } elseif ($notice['status'] === 'error') {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html((string) ($notice['message'] ?? '')));
        }
    }
}
