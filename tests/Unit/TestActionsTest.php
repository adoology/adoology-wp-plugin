<?php

/**
 * Admin test actions: the Abandoned Cart Check runs the real outbox path
 * (IncompleteOrders::enqueue_incomplete_event → Events::process →
 * ApiClient::ingest_events) with only the HTTP transport simulated.
 */

namespace Adoology\Tests\Unit;

use Adoology\Crypto;
use Adoology\Database;
use Adoology\TestActions;
use Adoology\Tests\TestCase;
use Mockery;
use RuntimeException;
use WC_Product;
use WP_Error;

use function Brain\Monkey\Actions\expectAdded;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * @coversDefaultClass \Adoology\TestActions
 */
class TestActionsTest extends TestCase
{
    const CONNECTION = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    /** @var array<string, mixed> */
    private $options = [];

    /** @var TestActionsWpdb */
    private $db;

    /** @var array<int, array{url: string, args: array}> */
    private $requests = [];

    /** @var array|WP_Error */
    private $api_response;

    /** @var array<int, array{level: string, message: string}> */
    private $logs = [];

    /** @var callable|null */
    private $debug_hook;

    private $can_manage = true;

    private $previous_wpdb;

    protected function set_up()
    {
        parent::set_up();
        $this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
        $this->db = new TestActionsWpdb;
        $GLOBALS['wpdb'] = $this->db;
        $this->api_response = $this->json_response(202, ['accepted' => 1]);

        when('__')->returnArg();
        when('esc_html__')->returnArg();
        when('wp_salt')->justReturn('test-actions-secret');
        when('get_current_blog_id')->justReturn(1);
        when('get_current_user_id')->justReturn(1);
        when('current_user_can')->alias(fn ($capability) => $capability === 'manage_options' && $this->can_manage);
        when('get_option')->alias(fn ($name, $default = false) => array_key_exists($name, $this->options) ? $this->options[$name] : $default);
        when('add_option')->alias(function ($name, $value) {
            if (array_key_exists($name, $this->options)) {
                return false;
            }
            $this->options[$name] = $value;

            return true;
        });
        when('update_option')->alias(function ($name, $value) {
            $this->options[$name] = $value;

            return true;
        });
        when('delete_option')->alias(function ($name) {
            unset($this->options[$name]);

            return true;
        });
        $uuid = 0;
        when('wp_generate_uuid4')->alias(function () use (&$uuid) {
            return sprintf('7e570000-0000-4000-8000-%012d', ++$uuid);
        });
        when('wc_get_products')->alias(fn () => [$this->product(30, '12.50'), $this->product(40, '7.50'), $this->product(50, '1.00')]);
        when('wc_get_product')->alias(function ($id) {
            $product = Mockery::mock();
            $product->shouldReceive('get_name')->andReturn('Product ' . $id);
            $product->shouldReceive('get_image_id')->andReturn(0);

            return $product;
        });
        when('wc_get_price_decimals')->justReturn(2);
        when('get_woocommerce_currency')->justReturn('BDT');
        when('did_action')->justReturn(0);
        when('wp_next_scheduled')->justReturn(false);
        when('wp_schedule_single_event')->justReturn(true);
        $logger = Mockery::mock();
        $logger->shouldReceive('log')->andReturnUsing(function ($level, $message) {
            $this->logs[] = ['level' => $level, 'message' => $message];
        });
        when('wc_get_logger')->justReturn($logger);
        when('untrailingslashit')->alias(fn ($value) => rtrim((string) $value, '/'));
        when('wp_http_validate_url')->alias(fn ($url) => filter_var($url, FILTER_VALIDATE_URL) ? $url : false);
        when('wp_parse_url')->alias(fn ($url, $component = -1) => parse_url($url, $component));
        when('esc_url_raw')->returnArg();
        when('home_url')->alias(fn ($path = '') => 'https://wp.test' . $path);
        expectAdded('http_api_debug')->zeroOrMoreTimes()->whenHappen(function ($callback) {
            $this->debug_hook = $callback;
        });
        when('remove_action')->alias(function () {
            $this->debug_hook = null;

            return true;
        });
        when('wp_safe_remote_request')->alias(function ($url, $args) {
            $this->requests[] = ['url' => $url, 'args' => $args];
            // WP_Http fires http_api_debug for every request it makes.
            if ($this->debug_hook !== null) {
                ($this->debug_hook)($this->api_response, 'response', 'WpOrg\Requests\Requests', $args, $url);
            }

            return $this->api_response;
        });
        when('wp_remote_retrieve_response_code')->alias(fn ($response) => $response['response']['code']);
        when('wp_remote_retrieve_body')->alias(fn ($response) => $response['body']);
        when('wp_remote_retrieve_header')->alias(fn ($response, $header) => $response['headers'][strtolower($header)] ?? '');

        $this->connect();
    }

    protected function tear_down()
    {
        $GLOBALS['wpdb'] = $this->previous_wpdb;
        parent::tear_down();
    }

    private function connect()
    {
        $this->options['adoology_api_base_url'] = 'https://api.adoology.test';
        $this->options['adoology_connection_id'] = self::CONNECTION;
        $this->options['adoology_tracking_enabled'] = 'yes';
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_plugintest_token_123'));
    }

    private function product($id, $price)
    {
        /** @var WC_Product&Mockery\MockInterface $product */
        $product = Mockery::mock(WC_Product::class);
        $product->shouldReceive('get_id')->andReturn($id);
        $product->shouldReceive('get_price')->andReturn($price);
        $product->shouldReceive('is_purchasable')->andReturn(true);

        return $product;
    }

    private function json_response($status, $body)
    {
        return [
            'response' => ['code' => $status],
            'headers' => ['content-type' => 'application/json'],
            'body' => json_encode($body),
        ];
    }

    /** @return array<int, array> Events sent to the API. */
    private function sent_events()
    {
        $events = [];
        foreach ($this->requests as $request) {
            $events = array_merge($events, json_decode($request['args']['body'], true)['events']);
        }

        return $events;
    }

    /**
     * @covers ::blocked_reason
     * @covers ::run_abandoned_cart
     */
    public function test_not_connected_blocks_the_run_and_sends_nothing()
    {
        unset($this->options['adoology_connection_id']);

        $this->assertStringContainsString('not connected', TestActions::blocked_reason(TestActions::ABANDONED_CART));
        $result = TestActions::run_abandoned_cart();

        $this->assertSame('blocked', $result['result']);
        $this->assertStringContainsString('not connected', $result['error']);
        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->db->rows);
    }

    /**
     * @covers ::blocked_reason
     */
    public function test_missing_api_key_and_disabled_tracking_block_the_run()
    {
        $this->options['adoology_tracking_enabled'] = 'no';
        $this->assertStringContainsString('tracking is turned off', TestActions::blocked_reason(TestActions::ABANDONED_CART));

        $this->options['adoology_tracking_enabled'] = 'yes';
        unset($this->options['adoology_api_token']);
        $this->assertStringContainsString('API key', TestActions::blocked_reason(TestActions::ABANDONED_CART));
        $this->assertSame('blocked', TestActions::run_abandoned_cart()['result']);
        $this->assertSame([], $this->requests);
    }

    /**
     * @covers ::blocked_reason
     * @covers ::handle_abandoned_cart
     */
    public function test_non_admin_is_blocked_before_the_nonce_and_sends_nothing()
    {
        $this->can_manage = false;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST[TestActions::CONFIRM_FIELD] = '1';
        when('wp_unslash')->returnArg();
        when('sanitize_text_field')->returnArg();
        when('wp_die')->alias(function () {
            throw new RuntimeException('Request rejected');
        });
        expect('check_admin_referer')->never();

        $this->assertStringContainsString('administrators', TestActions::blocked_reason(TestActions::ABANDONED_CART));
        try {
            TestActions::handle_abandoned_cart();
            $this->fail('A non-admin request must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Request rejected', $exception->getMessage());
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_POST[TestActions::CONFIRM_FIELD]);
        }
        $this->assertSame([], $this->requests);
    }

    /**
     * @covers ::handle_abandoned_cart
     */
    public function test_unconfirmed_submission_sends_nothing()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        when('wp_unslash')->returnArg();
        when('sanitize_text_field')->returnArg();
        expect('check_admin_referer')->once()->with(TestActions::ABANDONED_CART_ACTION)->andReturn(1);
        expect('set_transient')->once()->with('adoology_test_notice_1', 'not_confirmed', Mockery::any());
        when('admin_url')->alias(fn ($path = '') => 'https://wp.test/wp-admin/' . $path);
        when('add_query_arg')->justReturn('https://wp.test/wp-admin/admin.php?page=adoology-test');
        when('wp_safe_redirect')->alias(function () {
            throw new RuntimeException('Redirected');
        });

        try {
            TestActions::handle_abandoned_cart();
            $this->fail('The handler must redirect.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Redirected', $exception->getMessage());
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
        }
        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->db->rows);
    }

    /**
     * @covers ::render_page
     */
    public function test_page_disables_the_action_and_shows_the_reason_when_disconnected()
    {
        unset($this->options['adoology_connection_id']);
        $this->stub_rendering();

        ob_start();
        TestActions::render_page();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('not connected', $html);
        $this->assertMatchesRegularExpression('/<input type="checkbox"[^>]*disabled/', $html);
        $this->assertStringContainsString('button-disabled', $html);
    }

    /**
     * @covers ::render_page
     */
    public function test_page_asks_for_confirmation_naming_what_is_sent()
    {
        $this->stub_rendering();

        ob_start();
        TestActions::render_page();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('data-adoology-confirm="This creates a real abandoned cart in Adoology for &quot;TEST — Plugin Test&quot; (+15555550100, plugin-test@example.com)', $html);
        $this->assertMatchesRegularExpression('/name="adoology_test_confirm"[^>]*required/', $html);
        $this->assertStringNotContainsString('button-disabled', $html);
    }

    /**
     * @covers ::run_abandoned_cart
     * @covers ::abandoned_cart_row
     */
    public function test_payload_has_the_real_abandoned_cart_shape_and_endpoint()
    {
        $result = TestActions::run_abandoned_cart();

        $this->assertSame('passed', $result['result'], (string) $result['error']);
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://api.adoology.test/v1/events', $this->requests[0]['url']);
        $this->assertSame('POST', $this->requests[0]['args']['method']);
        $events = $this->sent_events();
        $this->assertCount(1, $events);
        $event = $events[0];

        // Envelope built by Events::enqueue(), as for every real event.
        $this->assertSame(['id', 'name', 'anonymous_id', 'session_id', 'channel_connection_id', 'properties', 'context', 'source', 'occurred_at'], array_keys($event));
        $this->assertSame('checkout.incomplete', $event['name']);
        $this->assertSame(self::CONNECTION, $event['channel_connection_id']);
        $this->assertSame('api', $event['source']);
        // Properties built by IncompleteOrders::incomplete_event_properties().
        $this->assertSame(['checkout_id', 'flow', 'product_id', 'variation_id', 'quantity', 'value_minor', 'currency', 'form_stage', 'customer', 'product_name', 'items'], array_keys($event['properties']));
        $this->assertSame(['name', 'phone', 'email', 'address', 'city'], array_keys($event['properties']['customer']));
        $this->assertSame('checkout', $event['properties']['flow']);
        $this->assertSame(2000, $event['properties']['value_minor']);
        $this->assertSame('BDT', $event['properties']['currency']);
        $this->assertSame([
            ['product_id' => 30, 'variation_id' => 0, 'quantity' => 1, 'product_name' => 'Product 30'],
            ['product_id' => 40, 'variation_id' => 0, 'quantity' => 1, 'product_name' => 'Product 40'],
        ], $event['properties']['items']);
        $this->assertSame($result['payload']['event_id'], $event['id']);
        $this->assertSame($result['payload']['checkout_id'], $event['properties']['checkout_id']);
    }

    /**
     * @covers ::abandoned_cart_row
     */
    public function test_payload_carries_the_test_marker()
    {
        TestActions::run_abandoned_cart();
        $customer = $this->sent_events()[0]['properties']['customer'];

        $this->assertSame('TEST — Plugin Test', $customer['name']);
        $this->assertStringContainsString('TEST', $customer['address']);
        $this->assertSame('TEST', $customer['city']);
        $this->assertSame('+15555550100', $customer['phone']);
        $this->assertSame('plugin-test@example.com', $customer['email']);
    }

    /**
     * @covers ::run_abandoned_cart
     */
    public function test_passing_run_shows_the_real_response_and_writes_logs()
    {
        $this->api_response = $this->json_response(202, ['data' => ['accepted' => 1, 'duplicates' => 0]]);

        $result = TestActions::run_abandoned_cart();

        $this->assertSame('passed', $result['result']);
        $this->assertSame(202, $result['http_status']);
        $this->assertSame('{"data":{"accepted":1,"duplicates":0}}', $result['response']);
        $this->assertSame('sent', $result['delivery_status']);
        $this->assertSame($result, TestActions::last_result(TestActions::ABANDONED_CART));
        // Plugin log (WooCommerce logger) entry for the run.
        $runs = array_values(array_filter($this->logs, fn ($log) => strpos($log['message'], 'Plugin test "abandoned_cart"') === 0));
        $this->assertCount(1, $runs);
        $this->assertSame('info', $runs[0]['level']);
        $this->assertStringContainsString('PASSED', $runs[0]['message']);
        $this->assertStringContainsString('"customer":"TEST \\u2014 Plugin Test"', $runs[0]['message']);
        $this->assertStringContainsString('"http_status":202', $runs[0]['message']);
        // Delivery record listed on the Logs page.
        $rows = array_values($this->db->rows[Database::events_table()]);
        $this->assertCount(1, $rows);
        $this->assertSame('checkout.incomplete', $rows[0]['event_name']);
        $this->assertSame('sent', $rows[0]['status']);
    }

    /**
     * @covers ::run_abandoned_cart
     */
    public function test_api_error_is_a_failed_run_carrying_the_real_error()
    {
        $this->api_response = $this->json_response(422, ['message' => 'The events.0.properties.customer.phone field is invalid.']);

        $result = TestActions::run_abandoned_cart();

        $this->assertSame('failed', $result['result']);
        $this->assertSame(422, $result['http_status']);
        $this->assertStringContainsString('customer.phone field is invalid', $result['response']);
        $this->assertStringContainsString('customer.phone field is invalid', $result['error']);
        $this->assertSame('retrying', $result['delivery_status']);
        $this->assertSame('failed', TestActions::last_result(TestActions::ABANDONED_CART)['result']);
        $runs = array_values(array_filter($this->logs, fn ($log) => strpos($log['message'], 'Plugin test "abandoned_cart"') === 0));
        $this->assertCount(1, $runs);
        $this->assertSame('error', $runs[0]['level']);
        $this->assertStringContainsString('FAILED', $runs[0]['message']);
    }

    /**
     * @covers ::run_abandoned_cart
     */
    public function test_transport_error_is_a_failed_run()
    {
        $this->api_response = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');

        $result = TestActions::run_abandoned_cart();

        $this->assertSame('failed', $result['result']);
        $this->assertNull($result['http_status']);
        $this->assertSame('Could not reach the Adoology API.', $result['error']);
    }

    /**
     * @covers ::run_abandoned_cart
     */
    public function test_repeat_runs_send_separate_test_checkouts()
    {
        $first = TestActions::run_abandoned_cart();
        $second = TestActions::run_abandoned_cart();

        $this->assertSame('passed', $second['result']);
        $this->assertNotSame($first['payload']['checkout_id'], $second['payload']['checkout_id']);
        $this->assertNotSame($first['payload']['event_id'], $second['payload']['event_id']);
        $this->assertCount(2, $this->sent_events());
        $this->assertSame($second, TestActions::last_result(TestActions::ABANDONED_CART));
    }

    private function stub_rendering()
    {
        when('get_transient')->justReturn(false);
        when('delete_transient')->justReturn(true);
        when('esc_html')->returnArg();
        when('esc_attr')->alias(fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES));
        when('esc_url')->returnArg();
        when('admin_url')->alias(fn ($path = '') => 'https://wp.test/wp-admin/' . $path);
        when('esc_html_e')->alias(function ($text) {
            echo $text;
        });
        when('wp_nonce_field')->justReturn('');
        when('disabled')->alias(function ($disabled) {
            echo $disabled ? ' disabled="disabled"' : '';
        });
        when('submit_button')->alias(function ($text, $type, $name, $wrap, $other) {
            echo '<input type="submit" class="button' . (isset($other['disabled']) ? ' button-disabled" disabled="disabled' : '') . '" value="' . $text . '" />';
        });
    }
}

/**
 * In-memory events table that understands the outbox worker's queries.
 */
class TestActionsWpdb
{
    public $prefix = 'wp_';

    /** @var array<string, array<int, array<string, mixed>>> */
    public $rows = [];

    private $next_id = 0;

    public function prepare($sql, ...$args)
    {
        $values = [];
        $sql = preg_replace_callback('/%[sdfi]/', static function ($match) use (&$args, &$values) {
            $value = array_shift($args);
            if ($match[0] === '%i') {
                return $value;
            }
            $values[] = $value;

            return $match[0];
        }, $sql);

        return (object) ['sql' => $sql, 'args' => $values];
    }

    public function insert($table, $row, $format = [])
    {
        $id = ++$this->next_id;
        $this->rows[$table][$id] = $row + ['id' => $id, 'lease_token' => null, 'last_error' => null, 'sent_at' => null];

        return 1;
    }

    public function update($table, $values, $where)
    {
        $count = 0;
        foreach ($this->rows[$table] ?? [] as $id => $row) {
            if (array_intersect_key($row, $where) == $where) {
                $this->rows[$table][$id] = array_replace($row, $values);
                $count++;
            }
        }

        return $count;
    }

    public function get_col($query)
    {
        if (!preg_match("/^SELECT id FROM (\\w+) WHERE status IN \\('pending','retrying'\\) AND available_at <= %s ORDER BY id ASC LIMIT 25$/", $query->sql, $match)) {
            throw new RuntimeException('Unexpected get_col: ' . $query->sql);
        }
        $ids = [];
        foreach ($this->rows[$match[1]] ?? [] as $id => $row) {
            if (in_array($row['status'], ['pending', 'retrying'], true) && $row['available_at'] <= $query->args[0]) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function get_results($query, $format = null)
    {
        if (!preg_match("/^SELECT id, event_id, payload, attempts FROM (\\w+) WHERE lease_token = %s AND status = 'processing'/", $query->sql, $match)) {
            throw new RuntimeException('Unexpected get_results: ' . $query->sql);
        }
        $rows = [];
        foreach ($this->rows[$match[1]] ?? [] as $row) {
            if ($row['status'] === 'processing' && $row['lease_token'] === $query->args[0]) {
                $rows[] = array_intersect_key($row, array_flip(['id', 'event_id', 'payload', 'attempts']));
            }
        }

        return $rows;
    }

    public function get_row($query, $format = null)
    {
        if (!preg_match('/^SELECT (.+) FROM (\w+) WHERE event_id = %s$/', $query->sql, $match)) {
            throw new RuntimeException('Unexpected get_row: ' . $query->sql);
        }
        foreach ($this->rows[$match[2]] ?? [] as $row) {
            if ($row['event_id'] === $query->args[0]) {
                return array_intersect_key($row, array_flip(array_map('trim', explode(',', $match[1]))));
            }
        }

        return null;
    }

    public function query($query)
    {
        $sql = $query->sql;
        $args = $query->args;
        if (preg_match("/^UPDATE (\\w+) SET status = 'retrying', lease_token = NULL/", $sql)) {
            return 0;
        }
        if (preg_match("/^UPDATE (\\w+) SET status = 'processing', lease_token = %s, lease_expires_at = %s, updated_at = %s WHERE id IN \\(([%d,]+)\\)/", $sql, $match)) {
            [$token, $expires, $now] = array_slice($args, 0, 3);
            $ids = array_slice($args, 3, substr_count($match[2], '%d'));
            foreach ($ids as $id) {
                if (in_array($this->rows[$match[1]][$id]['status'], ['pending', 'retrying'], true)) {
                    $this->rows[$match[1]][$id] = array_replace($this->rows[$match[1]][$id], ['status' => 'processing', 'lease_token' => $token, 'lease_expires_at' => $expires, 'updated_at' => $now]);
                }
            }

            return count($ids);
        }
        if (preg_match("/^UPDATE (\\w+) SET status = 'sent', sent_at = %s, updated_at = %s, .* WHERE id IN \\(([%d,]+)\\)/", $sql, $match)) {
            [$sent_at] = $args;
            $ids = array_slice($args, 2, substr_count($match[2], '%d'));
            $token = end($args);
            foreach ($ids as $id) {
                if ($this->rows[$match[1]][$id]['status'] === 'processing' && $this->rows[$match[1]][$id]['lease_token'] === $token) {
                    $this->rows[$match[1]][$id] = array_replace($this->rows[$match[1]][$id], ['status' => 'sent', 'sent_at' => $sent_at, 'last_error' => null, 'lease_token' => null]);
                }
            }

            return count($ids);
        }
        throw new RuntimeException('Unexpected query: ' . $sql);
    }
}
