<?php

/**
 * Connection identifier unit tests.
 */

namespace Adoology\Tests\Unit;

use Adoology\Connection;
use Adoology\Crypto;
use Adoology\SignedRequest;
use Adoology\Tests\TestCase;
use Mockery;
use ReflectionMethod;
use stdClass;
use WP_Error;

use function Brain\Monkey\Functions\when;

/**
 * @coversDefaultClass \Adoology\Connection
 */
class ConnectionTest extends TestCase
{
    /**
     * @covers ::is_valid_connection_id
     */
    public function test_accepts_26_char_ulid_alphabet()
    {
        $this->assertTrue(Connection::is_valid_connection_id('01ARZ3NDEKTSV4RRFFQ69G5FAV'));
    }

    /**
     * @covers ::is_valid_connection_id
     */
    public function test_rejects_malformed_ids()
    {
        $this->assertFalse(Connection::is_valid_connection_id('01ARZ3NDEKTSV4RRFFQ69G5FA'));
        $this->assertFalse(Connection::is_valid_connection_id('01ARZ3NDEKTSV4RRFFQ69G5FAVA'));
        $this->assertFalse(Connection::is_valid_connection_id('01ARZ3NDEKTSV4RRFFQ69G5FAU'));
        $this->assertFalse(Connection::is_valid_connection_id(''));
        $this->assertFalse(Connection::is_valid_connection_id(123));
    }

    /**
     * @covers ::is_valid_connection_id
     */
    public function test_rejects_disallowed_characters()
    {
        $this->assertFalse(Connection::is_valid_connection_id('0IARZ3NDEKTSV4RRFFQ69G5FAV'));
        $this->assertFalse(Connection::is_valid_connection_id('0LARZ3NDEKTSV4RRFFQ69G5FAV'));
        $this->assertFalse(Connection::is_valid_connection_id('0*ARZ3NDEKTSV4RRFFQ69G5FAV'));
    }

    /**
     * Stub WordPress for connect(): the API answers GET list pages from
     * $pages (page number => items, with a next link while more follow).
     *
     * @param  array<string, mixed>  $options  Options (by reference).
     * @param  array<int, mixed>  $requests  Captured requests (by reference).
     * @param  array<int, array<int, mixed>>  $pages  List pages.
     */
    private function stubLookupEnvironment(array &$options, array &$requests, array $pages, int $status = 200, ?string $secret = null)
    {
        when('__')->returnArg();
        when('sanitize_text_field')->returnArg();
        when('wp_salt')->justReturn('test-auth-secret');
        when('get_current_blog_id')->justReturn(1);
        when('get_option')->alias(function ($name, $default = false) use (&$options) {
            return array_key_exists($name, $options) ? $options[$name] : $default;
        });
        when('add_option')->alias(function ($name, $value) use (&$options) {
            $options[$name] = $value;

            return true;
        });
        when('update_option')->alias(function ($name, $value) use (&$options) {
            $options[$name] = $value;

            return true;
        });
        when('delete_option')->alias(function ($name) use (&$options) {
            unset($options[$name]);

            return true;
        });
        when('untrailingslashit')->alias(fn ($value) => rtrim((string) $value, '/'));
        when('wp_http_validate_url')->alias(fn ($url) => filter_var($url, FILTER_VALIDATE_URL) ? $url : false);
        when('wp_parse_url')->alias(fn ($url, $component = -1) => parse_url($url, $component));
        when('esc_url_raw')->returnArg();
        when('home_url')->alias(fn ($path = '') => 'https://wp.test' . $path);
        when('wp_safe_remote_request')->alias(function ($url, $arguments) use (&$requests, $pages, $status, $secret) {
            $requests[] = ['url' => $url, 'method' => $arguments['method']];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $page = (int) ($query['page'] ?? 1);
            $single = preg_match('#/channel-connections/([0-9A-Z]{26})$#', (string) parse_url($url, PHP_URL_PATH), $match) ? $match[1] : '';
            if ($status !== 200) {
                $body = ['message' => 'Unauthenticated.'];
            } elseif ($single !== '') {
                $body = ['data' => self::channel($single, 'https://wp.test')];
                if ($secret !== null) {
                    $body['meta'] = ['webhook_secret' => $secret];
                }
            } else {
                $body = ['data' => $pages[$page] ?? [], 'links' => ['next' => isset($pages[$page + 1]) ? 'next' : null]];
            }

            return [
                'response' => ['code' => $status],
                'headers' => ['content-type' => 'application/json'],
                'body' => wp_json_encode($body),
            ];
        });
        when('wp_remote_retrieve_response_code')->alias(fn ($response) => $response['response']['code']);
        when('wp_remote_retrieve_body')->alias(fn ($response) => $response['body']);
        when('wp_remote_retrieve_header')->alias(fn ($response, $header) => $response['headers'][strtolower($header)] ?? '');
    }

    private static function channel($id, $base_url, $status = 'active', $type = 'woocommerce')
    {
        return ['type' => 'channel-connections', 'id' => $id, 'attributes' => [
            'type' => $type, 'name' => 'Store ' . substr($id, -3), 'status' => $status, 'base_url' => $base_url,
            'timezone' => 'Asia/Dhaka', 'presentment_currency' => 'BDT', 'error_count' => 0,
        ]];
    }

    /**
     * @covers ::connect
     * @covers ::find_site_connection
     */
    public function test_connect_finds_this_site_with_get_only_and_marks_it_connected()
    {
        $options = [];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, [
            1 => [
                self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA1', 'https://other-shop.test'),
                self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA2', 'https://wp.test', 'active', 'shopify'),
            ],
            2 => [
                self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA3', 'http://WP.test/'),
            ],
        ]);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        $this->assertTrue(Connection::connect());

        $this->assertSame([
            ['url' => 'https://api.adoology.com/v1/channel-connections', 'method' => 'GET'],
            ['url' => 'https://api.adoology.com/v1/channel-connections?page=2', 'method' => 'GET'],
            ['url' => 'https://api.adoology.com/v1/channel-connections/01ARZ3NDEKTSV4RRFFQ69G5FA3', 'method' => 'GET'],
        ], $requests, 'Only GET lookups; never POST /channel-connections.');
        $this->assertTrue(Connection::is_connected());
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FA3', $options['adoology_connection_id']);
        $this->assertSame('active', $options['adoology_connection_state']['status']);
        $this->assertSame('Store FA3', $options['adoology_connection_state']['name']);
        $this->assertArrayHasKey('adoology_connected_at', $options);
        $this->assertArrayNotHasKey('adoology_last_error', $options);
    }

    /**
     * @covers ::connect
     * @covers ::store_signing_secret
     */
    public function test_connect_stores_signing_secret_so_signed_events_verify()
    {
        $options = [];
        $requests = [];
        $secret = str_repeat('e', 64);
        $this->stubLookupEnvironment($options, $requests, [1 => [self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA3', 'https://wp.test')]], 200, strtoupper($secret));
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        $this->assertTrue(Connection::connect());

        $this->assertSame($secret, Crypto::get_secret('adoology_webhook_secret'));
        $body = (string) json_encode(['event' => 'plugin_updated', 'connection_id' => '01ARZ3NDEKTSV4RRFFQ69G5FA3', 'timestamp' => time()]);
        $this->assertIsArray(SignedRequest::verify($body, hash_hmac('sha256', $body, $secret)));
    }

    /**
     * @covers ::refresh_status
     * @covers ::store_signing_secret
     */
    public function test_status_check_rotates_secret_and_keeps_it_when_absent_or_malformed()
    {
        $options = ['adoology_connection_id' => '01ARZ3NDEKTSV4RRFFQ69G5FA3'];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, [], 200, str_repeat('f', 64));
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));
        $this->assertTrue(Crypto::set_secret('adoology_webhook_secret', str_repeat('a', 64)));

        $this->assertTrue(Connection::refresh_status());
        $this->assertSame(str_repeat('f', 64), Crypto::get_secret('adoology_webhook_secret'));

        foreach ([null, 'not-a-secret', str_repeat('g', 64)] as $bad) {
            $this->stubLookupEnvironment($options, $requests, [], 200, $bad);
            $this->assertTrue(Connection::refresh_status());
            $this->assertSame(str_repeat('f', 64), Crypto::get_secret('adoology_webhook_secret'));
        }
    }

    /**
     * @covers ::connect
     */
    public function test_connect_succeeds_without_secret_when_backend_omits_it()
    {
        $options = [];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, [1 => [self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA3', 'https://wp.test')]]);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        $this->assertTrue(Connection::connect());
        $this->assertSame('', Crypto::get_secret('adoology_webhook_secret'));
        $this->assertArrayNotHasKey('adoology_last_error', $options);
    }

    /**
     * @covers ::find_site_connection
     */
    public function test_lookup_prefers_active_connection_and_skips_deleting_ones()
    {
        $options = [];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, [1 => [
            self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA1', 'https://wp.test', 'deleting'),
            self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA2', 'https://wp.test', 'disconnected'),
            self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA3', 'https://wp.test', 'active'),
        ]]);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FA3', Connection::find_site_connection('https://wp.test')['id']);
        $this->assertNull(Connection::find_site_connection('https://wp.test/shop'));
    }

    /**
     * @covers ::connect
     */
    public function test_connect_without_a_matching_connection_stays_disconnected()
    {
        $options = [];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, [1 => [self::channel('01ARZ3NDEKTSV4RRFFQ69G5FA1', 'https://other-shop.test')]]);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        $result = Connection::connect();

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('adoology_connection_not_found', $result->get_error_code());
        $this->assertStringContainsString('https://wp.test', $result->get_error_message());
        $this->assertFalse(Connection::is_connected());
        $this->assertArrayNotHasKey('adoology_connection_id', $options);
        $this->assertSame(['GET'], array_column($requests, 'method'));
    }

    /**
     * @covers ::connect
     */
    public function test_connect_with_rejected_key_stays_disconnected()
    {
        $options = [];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, [], 401);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        $this->assertInstanceOf(WP_Error::class, Connection::connect());
        $this->assertFalse(Connection::is_connected());
        $this->assertSame(['GET'], array_column($requests, 'method'));
    }

    /**
     * @covers ::connect
     */
    public function test_connect_without_key_sends_nothing()
    {
        $options = [];
        $requests = [];
        $this->stubLookupEnvironment($options, $requests, []);

        $this->assertSame('adoology_no_token', Connection::connect()->get_error_code());
        $this->assertSame([], $requests);
    }

    private function stubDisconnectEnvironment(array &$options, array &$requests, int $status)
    {
        global $wpdb;

        $wpdb = Mockery::mock(stdClass::class);
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('esc_like')->andReturnUsing(static fn ($value): string => (string) $value);
        $wpdb->shouldReceive('prepare')->andReturnUsing(static fn (string $sql): string => $sql);
        $wpdb->shouldReceive('get_results')->andReturn([]);

        when('__')->returnArg();
        when('sanitize_text_field')->returnArg();
        when('wp_salt')->justReturn('test-auth-secret');
        when('get_current_blog_id')->justReturn(1);
        when('get_option')->alias(function ($name, $default = false) use (&$options) {
            return array_key_exists($name, $options) ? $options[$name] : $default;
        });
        when('add_option')->alias(function ($name, $value) use (&$options) {
            $options[$name] = $value;

            return true;
        });
        when('update_option')->alias(function ($name, $value) use (&$options) {
            $options[$name] = $value;

            return true;
        });
        when('delete_option')->alias(function ($name) use (&$options) {
            unset($options[$name]);

            return true;
        });
        when('wp_http_validate_url')->alias(fn ($url) => filter_var($url, FILTER_VALIDATE_URL) ? $url : false);
        when('wp_parse_url')->alias(fn ($url, $component = -1) => parse_url($url, $component));
        when('esc_url_raw')->returnArg();
        when('untrailingslashit')->alias(fn ($value) => rtrim((string) $value, '/'));
        when('home_url')->alias(fn ($path = '') => 'https://woo.test' . $path);
        when('wp_generate_uuid4')->justReturn('12345678-1234-4234-8234-123456789abc');
        when('wp_safe_remote_request')->alias(function ($url, $arguments) use (&$requests, $status) {
            $requests[] = ['url' => $url, 'method' => $arguments['method']];

            return [
                'response' => ['code' => $status],
                'headers' => ['content-type' => 'application/json'],
                'body' => $status === 204 ? '' : wp_json_encode(['message' => 'Server error']),
            ];
        });
        when('wp_remote_retrieve_response_code')->alias(fn ($response) => $response['response']['code']);
        when('wp_remote_retrieve_body')->alias(fn ($response) => $response['body']);
        when('wp_remote_retrieve_header')->alias(fn ($response, $header) => $response['headers'][strtolower($header)] ?? '');
    }

    /**
     * @covers ::disconnect
     */
    public function test_disconnect_is_local_only_and_never_calls_the_backend()
    {
        $options = ['adoology_connection_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'];
        $requests = [];
        $this->stubDisconnectEnvironment($options, $requests, 403);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));
        $this->assertTrue(Crypto::set_secret('adoology_webhook_secret', str_repeat('a', 64)));

        $this->assertTrue(Connection::disconnect());

        $this->assertSame([], $requests);
        $this->assertArrayNotHasKey('adoology_connection_id', $options);
        $this->assertArrayNotHasKey('adoology_api_token', $options);
        $this->assertSame('disconnected', $options['adoology_connection_state']['status']);
    }

    /**
     * @covers ::health_check
     */
    public function test_health_check_without_webhook_secret_only_refreshes_status()
    {
        $options = ['adoology_connection_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'adoology_reported_plugin_version' => ADOOLOGY_VERSION];
        $requests = [];
        $this->stubDisconnectEnvironment($options, $requests, 200);
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));

        Connection::health_check();

        $this->assertSame([['url' => 'https://api.adoology.com/v1/channel-connections/01ARZ3NDEKTSV4RRFFQ69G5FAV', 'method' => 'GET']], $requests);
        $this->assertNotSame('needs_reconnect', $options['adoology_connection_state']['status'] ?? '');
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', $options['adoology_connection_id']);
    }

    /**
     * @covers ::delete_managed_api_keys
     */
    public function test_delete_managed_api_keys_removes_native_suffixed_key_descriptions()
    {
        global $wpdb;

        $wpdb = Mockery::mock(stdClass::class);
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('esc_like')->andReturnUsing(static fn ($value): string => addcslashes((string) $value, '_%\\'));
        $wpdb->shouldReceive('prepare')->andReturnUsing(static fn (string $sql): string => $sql);
        $wpdb->shouldReceive('get_results')->andReturn([
            ['key_id' => 7, 'description' => 'Adoology Connector 01ARZ3NDEKTSV4RRFFQ69G5FAV - API (2026-09-09 10:00:00)'],
            ['key_id' => 8, 'description' => 'Adoology Connector 01ARZ3NDEKTSV4RRFFQ69G5FAV'],
            ['key_id' => 9, 'description' => 'Adoology - API (2026-01-01 00:00:00)'],
            ['key_id' => 10, 'description' => 'Some other plugin key'],
        ]);

        $deleted = [];
        $wpdb->shouldReceive('delete')->andReturnUsing(static function ($table, $where) use (&$deleted) {
            $deleted[] = $where;

            return 1;
        });

        when('get_option')->justReturn(false);

        $method = new ReflectionMethod(Connection::class, 'delete_managed_api_keys');
        $method->setAccessible(true);
        $method->invoke(null);

        $this->assertSame([7, 8, 9], array_column($deleted, 'key_id'));
    }
}
