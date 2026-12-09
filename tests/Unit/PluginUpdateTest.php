<?php

/**
 * Signed plugin_updated event receiver tests.
 */

namespace Adoology\Tests\Unit;

use Adoology\BlocklistSync;
use Adoology\Connection;
use Adoology\Crypto;
use Adoology\Options;
use Adoology\PluginUpdate;
use Adoology\Tests\TestCase;
use Mockery;
use Mockery\MockInterface;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use function Brain\Monkey\Functions\when;

/**
 * @coversDefaultClass \Adoology\PluginUpdate
 */
class PluginUpdateTest extends TestCase
{
    const CONNECTION_ID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    const BASENAME = 'adoology-for-woocommerce/adoology-connector.php';

    /** @var array<string, mixed> */
    private $options = [];

    /** @var mixed */
    private $transient = false;

    /** @var string */
    private $secret;

    /** @var string */
    private $wp_version = '6.5';

    /** @var array<int, array<string, mixed>> */
    private $requests = [];

    /** @var int */
    private $api_status = 201;

    /** @var array<string, bool> */
    private $scheduled = [];

    protected function set_up()
    {
        parent::set_up();
        if (!class_exists('WP_REST_Response')) {
            class_alias(PluginUpdateTestResponse::class, 'WP_REST_Response');
        }

        $this->options = ['adoology_connection_id' => self::CONNECTION_ID];
        $this->transient = (object) ['last_checked' => time(), 'response' => [], 'no_update' => [], 'translations' => []];
        $this->requests = [];
        $this->api_status = 201;
        $this->scheduled = [];
        $this->wp_version = '6.5';
        $this->secret = str_repeat('b', 64);

        $logger = Mockery::mock();
        $logger->shouldReceive('log')->andReturnNull();
        when('wc_get_logger')->justReturn($logger);
        when('wp_json_encode')->alias(fn ($value) => json_encode($value));
        when('__')->returnArg();
        when('esc_html')->returnArg();
        when('esc_html__')->returnArg();
        when('wpautop')->alias(fn ($text) => '<p>' . $text . '</p>');
        when('sanitize_textarea_field')->alias(fn ($text) => trim(strip_tags((string) $text)));
        when('wp_salt')->justReturn('test-auth-secret');
        when('get_current_blog_id')->justReturn(1);
        when('get_option')->alias(fn ($name, $default = false) => array_key_exists($name, $this->options) ? $this->options[$name] : $default);
        when('add_option')->alias(function ($name, $value) {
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
        when('get_site_transient')->alias(fn () => $this->transient);
        when('set_site_transient')->alias(function ($name, $value) {
            $this->transient = $value;

            return true;
        });
        when('plugin_basename')->justReturn(self::BASENAME);
        when('is_wp_version_compatible')->alias(fn ($required) => version_compare($this->wp_version, $required, '>='));
        when('is_php_version_compatible')->alias(fn ($required) => version_compare(PHP_VERSION, $required, '>='));
        when('get_bloginfo')->justReturn('6.5');
        when('wp_next_scheduled')->alias(fn ($hook) => $this->is_scheduled($hook) ? time() : false);
        when('wp_schedule_single_event')->alias(function ($timestamp, $hook) {
            $this->scheduled[$hook] = true;

            return true;
        });

        $this->assertTrue(Crypto::set_secret('adoology_webhook_secret', $this->secret));
    }

    private function is_scheduled($hook)
    {
        return array_key_exists((string) $hook, $this->scheduled);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload($changes = [])
    {
        return array_replace([
            'event' => 'plugin_updated',
            'connection_id' => self::CONNECTION_ID,
            'timestamp' => time(),
            'latest_version' => '0.2.5',
            'download_url' => 'https://github.com/adoology/adoology-wp-plugin/releases/download/v0.2.5/adoology-for-woocommerce-0.2.5.zip',
            'checksum_sha256' => str_repeat('c', 64),
            'requires_wp' => '6.2',
            'requires_php' => '7.4',
            'changelog' => "* Receive plugin updates from Adoology.\n* Fixes.",
        ], $changes);
    }

    /**
     * @return WP_REST_Request&MockInterface
     */
    private function request($body, $signature)
    {
        /** @var WP_REST_Request&MockInterface $request */
        $request = Mockery::mock(WP_REST_Request::class);
        $request->shouldReceive('get_body')->andReturn($body);
        $request->shouldReceive('get_header')->with('X-Adoology-Signature')->andReturn($signature);

        return $request;
    }

    /**
     * @return WP_REST_Request&MockInterface
     */
    private function signed_request($payload)
    {
        $body = (string) json_encode($payload);

        return $this->request($body, hash_hmac('sha256', $body, $this->secret));
    }

    private function fake_api()
    {
        when('untrailingslashit')->alias(fn ($value) => rtrim((string) $value, '/'));
        when('wp_http_validate_url')->alias(fn ($url) => filter_var($url, FILTER_VALIDATE_URL) ? $url : false);
        when('wp_parse_url')->alias(fn ($url, $component = -1) => parse_url($url, $component));
        when('esc_url_raw')->returnArg();
        when('home_url')->justReturn('https://woo.test/');
        when('wp_generate_uuid4')->justReturn('12345678-1234-4234-8234-123456789abc');
        when('wp_safe_remote_request')->alias(function ($url, $arguments) {
            $this->requests[] = ['url' => $url, 'arguments' => $arguments];

            return ['response' => ['code' => $this->api_status], 'headers' => ['content-type' => 'application/json'], 'body' => '{"data":{}}'];
        });
        when('wp_remote_retrieve_response_code')->alias(fn ($response) => $response['response']['code']);
        when('wp_remote_retrieve_body')->alias(fn ($response) => $response['body']);
        when('wp_remote_retrieve_header')->alias(fn ($response, $header) => $response['headers'][strtolower($header)] ?? '');
        $this->assertTrue(Crypto::set_secret('adoology_api_token', 'dc_workspace-token'));
    }

    /**
     * @covers ::verify_request
     * @covers ::handle
     * @covers ::refresh_update_transient
     */
    public function test_valid_signed_event_offers_the_update_through_wordpress()
    {
        $request = $this->signed_request($this->payload());

        $this->assertTrue(PluginUpdate::verify_request($request));
        $response = PluginUpdate::handle($request);

        $this->assertInstanceOf(WP_REST_Response::class, $response);
        $this->assertSame(202, $response->get_status());
        $this->assertSame(['accepted' => true, 'offered' => true, 'plugin_version' => ADOOLOGY_VERSION], $response->get_data());
        $this->assertSame('0.2.5', $this->options['adoology_plugin_release']['version']);

        $entry = $this->transient->response[self::BASENAME];
        $this->assertSame('0.2.5', $entry->new_version);
        $this->assertSame('https://github.com/adoology/adoology-wp-plugin/releases/download/v0.2.5/adoology-for-woocommerce-0.2.5.zip', $entry->package);
        $this->assertSame('adoology-for-woocommerce', $entry->slug);
        $this->assertSame(self::BASENAME, $entry->plugin);
        $this->assertSame('6.2', $entry->requires);
        $this->assertSame('7.4', $entry->requires_php);
        $this->assertArrayNotHasKey(self::BASENAME, $this->transient->no_update);
    }

    /**
     * @covers ::verify_request
     */
    public function test_rejects_invalid_signature()
    {
        $body = (string) json_encode($this->payload());
        $request = $this->request($body, hash_hmac('sha256', $body, str_repeat('d', 64)));

        $this->assertSame(401, PluginUpdate::verify_request($request)->get_error_data()['status']);
        $this->assertSame(401, PluginUpdate::handle($request)->get_error_data()['status']);
        $this->assertArrayNotHasKey('adoology_plugin_release', $this->options);
        $this->assertSame([], $this->transient->response);
    }

    /**
     * @covers ::verify_request
     */
    public function test_rejects_missing_signature()
    {
        $request = $this->request((string) json_encode($this->payload()), '');

        $this->assertTrue(is_wp_error(PluginUpdate::verify_request($request)));
        $this->assertTrue(is_wp_error(PluginUpdate::handle($request)));
        $this->assertArrayNotHasKey('adoology_plugin_release', $this->options);
    }

    /**
     * @covers ::verify_request
     */
    public function test_rejects_tampered_body_stale_timestamp_other_connection_and_disconnected_site()
    {
        $body = (string) json_encode($this->payload());
        $signature = hash_hmac('sha256', $body, $this->secret);
        $tampered = str_replace('0.2.5', '9.9.9', $body);
        $this->assertTrue(is_wp_error(PluginUpdate::verify_request($this->request($tampered, $signature))));

        $this->assertTrue(is_wp_error(PluginUpdate::verify_request($this->signed_request($this->payload(['timestamp' => time() - 301])))));
        $this->assertTrue(is_wp_error(PluginUpdate::verify_request($this->signed_request($this->payload(['connection_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW'])))));

        unset($this->options['adoology_connection_id']);
        $this->assertTrue(is_wp_error(PluginUpdate::verify_request($this->signed_request($this->payload()))));
    }

    /**
     * @covers ::handle
     * @covers ::validate_release
     */
    public function test_rejects_signed_events_with_unsafe_or_malformed_release_fields()
    {
        $cases = [
            ['download_url' => 'https://evil.example/adoology-for-woocommerce-0.2.5.zip'],
            ['download_url' => 'https://github.com/someone/fork/releases/download/v0.2.5/adoology-for-woocommerce-0.2.5.zip'],
            ['download_url' => 'https://github.com/adoology/adoology-wp-plugin/releases/download/v0.2.4/adoology-for-woocommerce-0.2.4.zip'],
            ['download_url' => 'http://github.com/adoology/adoology-wp-plugin/releases/download/v0.2.5/adoology-for-woocommerce-0.2.5.zip'],
            ['checksum_sha256' => ''],
            ['checksum_sha256' => 'abc'],
            ['latest_version' => '0.2'],
            ['latest_version' => '../0.2.5'],
            ['requires_php' => '7.4; drop'],
        ];
        foreach ($cases as $changes) {
            $result = PluginUpdate::handle($this->signed_request($this->payload($changes)));
            $this->assertTrue(is_wp_error($result), (string) json_encode($changes));
            $this->assertSame(422, $result->get_error_data()['status']);
        }

        $wrong_event = PluginUpdate::handle($this->signed_request($this->payload(['event' => 'blocklist_changed'])));
        $this->assertSame(400, $wrong_event->get_error_data()['status']);
        $this->assertArrayNotHasKey('adoology_plugin_release', $this->options);
        $this->assertSame([], $this->transient->response);
    }

    /**
     * @covers ::is_offerable
     * @covers ::is_compatible
     * @covers ::entry
     */
    public function test_requirement_gating_keeps_incompatible_release_out_of_updates()
    {
        $response = PluginUpdate::handle($this->signed_request($this->payload(['requires_php' => '99.0'])));
        $this->assertFalse($response->get_data()['offered']);
        $this->assertArrayNotHasKey(self::BASENAME, $this->transient->response);
        $this->assertSame(ADOOLOGY_VERSION, $this->transient->no_update[self::BASENAME]->new_version);
        $this->assertSame('', $this->transient->no_update[self::BASENAME]->package);

        $this->wp_version = '6.1';
        $response = PluginUpdate::handle($this->signed_request($this->payload(['requires_wp' => '6.2'])));
        $this->assertFalse($response->get_data()['offered']);
        $this->assertArrayNotHasKey(self::BASENAME, $this->transient->response);

        $this->wp_version = '6.5';
        $response = PluginUpdate::handle($this->signed_request($this->payload()));
        $this->assertTrue($response->get_data()['offered']);
        $this->assertArrayHasKey(self::BASENAME, $this->transient->response);
    }

    /**
     * @covers ::is_offerable
     */
    public function test_same_or_older_version_is_not_offered()
    {
        $older = PluginUpdate::validate_release($this->payload([
            'latest_version' => '0.1.9',
            'download_url' => PluginUpdate::expected_download_url('0.1.9'),
        ]));
        $same = PluginUpdate::validate_release($this->payload([
            'latest_version' => ADOOLOGY_VERSION,
            'download_url' => PluginUpdate::expected_download_url(ADOOLOGY_VERSION),
        ]));

        $this->assertIsArray($older);
        $this->assertIsArray($same);
        $this->assertFalse(PluginUpdate::is_offerable($older));
        $this->assertFalse(PluginUpdate::is_offerable($same));
    }

    /**
     * @covers ::update_entry
     */
    public function test_update_uri_filter_answers_only_for_this_plugin()
    {
        $this->assertFalse(PluginUpdate::update_entry(false, [], 'other/other.php'));

        $current = PluginUpdate::update_entry(false, [], self::BASENAME);
        $this->assertSame(ADOOLOGY_VERSION, $current['version']);
        $this->assertSame('', $current['package']);

        PluginUpdate::handle($this->signed_request($this->payload()));
        $offered = PluginUpdate::update_entry(false, [], self::BASENAME);
        $this->assertSame('0.2.5', $offered['version']);
        $this->assertSame(PluginUpdate::expected_download_url('0.2.5'), $offered['package']);
    }

    /**
     * @covers ::refresh_update_transient
     */
    public function test_missing_update_transient_is_left_for_wordpress_to_build()
    {
        $this->transient = false;
        $response = PluginUpdate::handle($this->signed_request($this->payload()));

        $this->assertTrue($response->get_data()['offered']);
        $this->assertFalse($this->transient);
        $this->assertSame('0.2.5', $this->options['adoology_plugin_release']['version']);
    }

    /**
     * @covers ::remember_package
     * @covers ::verify_package
     */
    public function test_checksum_guards_only_this_release_package()
    {
        $zip = (string) tempnam(sys_get_temp_dir(), 'ado');
        file_put_contents($zip, 'release-bytes');
        PluginUpdate::handle($this->signed_request($this->payload(['checksum_sha256' => hash('sha256', 'release-bytes')])));

        $this->assertFalse(PluginUpdate::remember_package(false, PluginUpdate::expected_download_url('0.2.5')));
        $this->assertTrue(PluginUpdate::verify_package(true, $zip));

        PluginUpdate::remember_package(false, PluginUpdate::expected_download_url('0.2.5'));
        file_put_contents($zip, 'tampered-bytes');
        $refused = PluginUpdate::verify_package(true, $zip);
        $this->assertInstanceOf(WP_Error::class, $refused);
        $this->assertSame('adoology_package_checksum', $refused->get_error_code());

        PluginUpdate::remember_package(false, 'https://downloads.wordpress.org/plugin/woocommerce.zip');
        $this->assertTrue(PluginUpdate::verify_package(true, $zip));
        unlink($zip);
    }

    /**
     * @covers ::plugin_information
     */
    public function test_view_details_shows_release_changelog()
    {
        PluginUpdate::handle($this->signed_request($this->payload()));

        $info = PluginUpdate::plugin_information(false, 'plugin_information', (object) ['slug' => 'adoology-for-woocommerce']);
        $this->assertInstanceOf(stdClass::class, $info);
        $this->assertSame('0.2.5', $info->version);
        $this->assertStringContainsString('Receive plugin updates from Adoology.', $info->sections['changelog']);

        $other = new stdClass;
        $this->assertSame($other, PluginUpdate::plugin_information($other, 'plugin_information', (object) ['slug' => 'woocommerce']));
    }

    /**
     * @covers ::accept_from_sync
     */
    public function test_connection_check_applies_only_a_signed_release()
    {
        $this->assertNull(PluginUpdate::accept_from_sync(['data' => []]));

        $body = (string) json_encode($this->payload());
        $unsigned = PluginUpdate::accept_from_sync(['meta' => ['plugin_release' => ['payload' => $body, 'signature' => str_repeat('0', 64)]]]);
        $this->assertTrue(is_wp_error($unsigned));
        $this->assertArrayNotHasKey('adoology_plugin_release', $this->options);

        $signed = PluginUpdate::accept_from_sync(['meta' => ['plugin_release' => ['payload' => $body, 'signature' => hash_hmac('sha256', $body, $this->secret)]]]);
        $this->assertTrue($signed);
        $this->assertSame('0.2.5', $this->transient->response[self::BASENAME]->new_version);
    }

    /**
     * @covers ::report_version
     */
    public function test_reports_running_version_and_clears_installed_release()
    {
        $this->fake_api();
        $this->options['adoology_reported_plugin_version'] = '0.1.9';
        $this->options['adoology_plugin_release'] = PluginUpdate::validate_release($this->payload([
            'latest_version' => ADOOLOGY_VERSION,
            'download_url' => PluginUpdate::expected_download_url(ADOOLOGY_VERSION),
        ]));

        $this->assertTrue(PluginUpdate::report_version());

        $this->assertCount(1, $this->requests);
        $this->assertSame('https://api.adoology.com/v1/channel-connections/' . self::CONNECTION_ID . '/plugin-version', $this->requests[0]['url']);
        $this->assertSame('POST', $this->requests[0]['arguments']['method']);
        $this->assertSame([
            'plugin_version' => ADOOLOGY_VERSION,
            'previous_version' => '0.1.9',
            'wp_version' => '6.5',
            'php_version' => PHP_VERSION,
        ], json_decode($this->requests[0]['arguments']['body'], true));
        $this->assertSame(ADOOLOGY_VERSION, $this->options['adoology_reported_plugin_version']);
        $this->assertArrayNotHasKey('adoology_plugin_release', $this->options);

        PluginUpdate::report_if_needed();
        $this->assertCount(1, $this->requests);
    }

    /**
     * @covers ::report_version
     * @covers ::report_if_needed
     */
    public function test_failed_report_is_retried_by_the_hourly_check()
    {
        $this->fake_api();
        $this->api_status = 404;

        $this->assertTrue(is_wp_error(PluginUpdate::report_version()));
        $this->assertArrayNotHasKey('adoology_reported_plugin_version', $this->options);

        $this->api_status = 201;
        PluginUpdate::report_if_needed();
        $this->assertCount(2, $this->requests);
        $this->assertSame(ADOOLOGY_VERSION, $this->options['adoology_reported_plugin_version']);
    }

    /**
     * @covers ::report_version
     */
    public function test_disconnected_site_does_not_report()
    {
        unset($this->options['adoology_connection_id']);

        $this->assertTrue(is_wp_error(PluginUpdate::report_version()));
        PluginUpdate::report_if_needed();
        $this->assertSame([], $this->requests);
    }

    /**
     * @covers ::detect_version_change
     */
    public function test_new_version_schedules_one_background_report()
    {
        $this->options['adoology_plugin_version'] = '0.1.9';

        PluginUpdate::detect_version_change();
        PluginUpdate::detect_version_change();

        $this->assertSame([PluginUpdate::REPORT_HOOK => true], $this->scheduled);
        $this->assertSame(ADOOLOGY_VERSION, $this->options['adoology_plugin_version']);
    }

    /**
     * Shared verification keeps the blocklist ping's behaviour.
     *
     * @covers \Adoology\BlocklistSync::verify_request
     */
    public function test_blocklist_sync_uses_the_same_signature_check()
    {
        $payload = ['connection_id' => self::CONNECTION_ID, 'timestamp' => time()];
        $this->assertTrue(BlocklistSync::verify_request($this->signed_request($payload)));

        $body = (string) json_encode($payload);
        $invalid = BlocklistSync::verify_request($this->request($body, str_repeat('a', 64)));
        $this->assertSame('adoology_blocklist_sync_invalid', $invalid->get_error_code());
        $this->assertSame(401, $invalid->get_error_data()['status']);
        $this->assertTrue(Connection::is_connected());
        $this->assertSame(self::CONNECTION_ID, Options::get('adoology_connection_id'));
    }
}

class PluginUpdateTestResponse
{
    private $data;

    private $status;

    private $headers = [];

    public function __construct($data = null, $status = 200)
    {
        $this->data = $data;
        $this->status = $status;
    }

    public function get_data()
    {
        return $this->data;
    }

    public function get_status()
    {
        return $this->status;
    }

    public function header($name, $value)
    {
        $this->headers[$name] = $value;
    }

    public function get_headers()
    {
        return $this->headers;
    }
}
