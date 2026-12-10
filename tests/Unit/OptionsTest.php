<?php

/**
 * Options unit tests.
 */

namespace Adoology\Tests\Unit;

use Adoology\Options;
use Adoology\Settings;
use Adoology\Tests\TestCase;
use ReflectionClass;

use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * @coversDefaultClass \Adoology\Options
 */
class OptionsTest extends TestCase
{
    /**
     * @covers ::update
     */
    public function test_update_uses_add_option_when_missing()
    {
        $options = [];
        when('get_option')->alias(function ($name, $default = false) use (&$options) {
            return array_key_exists($name, $options) ? $options[$name] : $default;
        });
        expect('add_option')->once()->with('adoology_api_token', 'v', '', false)->andReturn(true);
        expect('update_option')->never();

        $this->assertTrue(Options::update('adoology_api_token', 'v'));
    }

    /**
     * @covers ::update
     */
    public function test_update_uses_update_option_when_present()
    {
        when('get_option')->justReturn('existing');
        expect('update_option')->once()->with('adoology_api_token', 'v2', false)->andReturn(true);
        expect('add_option')->never();

        $this->assertTrue(Options::update('adoology_api_token', 'v2'));
    }

    /**
     * @covers ::install_defaults
     */
    public function test_install_defaults_adds_missing_and_removes_legacy()
    {
        $options = ['adoology_inbound_secret' => 'stale'];
        when('get_option')->alias(function ($name, $default = false) use (&$options) {
            return array_key_exists($name, $options) ? $options[$name] : $default;
        });
        when('add_option')->alias(function ($name, $value) use (&$options) {
            $options[$name] = $value;

            return true;
        });
        when('delete_option')->alias(function ($name) use (&$options) {
            unset($options[$name]);

            return true;
        });

        Options::install_defaults();

        $this->assertSame('https://api.adoology.com', $options['adoology_api_base_url']);
        // Fresh install: abandoned-cart tracking is on by default.
        $this->assertSame('yes', $options['adoology_tracking_enabled']);
        $this->assertSame(30, $options['adoology_incomplete_timeout_minutes']);
        $this->assertArrayNotHasKey('adoology_inbound_secret', $options);
    }

    /**
     * @covers ::names
     */
    public function test_names_covers_core_options()
    {
        $names = Options::names();

        $this->assertContains('adoology_api_token', $names);
        $this->assertContains('adoology_webhook_secret', $names);
        $this->assertContains('adoology_connection_id', $names);
    }

    public function test_feature_integer_sanitizers_enforce_documented_ranges()
    {
        when('get_option')->alias(fn ($name, $default = false) => $default);
        $settings = (new ReflectionClass(Settings::class))->newInstanceWithoutConstructor();

        $this->assertSame(1, $settings->sanitize_expire_days(0));
        $this->assertSame(90, $settings->sanitize_expire_days(9999));
        $this->assertSame(2, $settings->sanitize_fraud_rate_limit(0));
        $this->assertSame(100, $settings->sanitize_risk_threshold(9999));
    }

    /**
     * Minute settings have no plugin-imposed minimum or maximum: any whole
     * number from 0 up is stored exactly as entered.
     *
     * @dataProvider minute_settings
     */
    public function test_minute_sanitizers_store_any_value_from_zero_exactly($method)
    {
        when('get_option')->alias(fn ($name, $default = false) => $default);
        $settings = (new ReflectionClass(Settings::class))->newInstanceWithoutConstructor();

        foreach ([0, 1, 2, 3, 5, 30, 1440, 1441, 100000] as $minutes) {
            $this->assertSame($minutes, $settings->{$method}($minutes), $method . ' ' . $minutes);
            $this->assertSame($minutes, $settings->{$method}((string) $minutes), $method . ' "' . $minutes . '"');
        }
        $this->assertSame(1, $settings->{$method}(' 1 '));
        $this->assertSame(0, $settings->{$method}(-5));
    }

    public static function minute_settings()
    {
        return [
            'mark incomplete after' => ['sanitize_timeout_minutes'],
            'duplicate window' => ['sanitize_duplicate_window_minutes'],
            'duplicate hard block' => ['sanitize_duplicate_block_minutes'],
        ];
    }

    public function test_blank_minute_submission_keeps_saved_value()
    {
        $options = ['adoology_incomplete_timeout_minutes' => 2];
        when('get_option')->alias(fn ($name, $default = false) => $options[$name] ?? $default);
        $settings = (new ReflectionClass(Settings::class))->newInstanceWithoutConstructor();

        $this->assertSame(2, $settings->sanitize_timeout_minutes(''));
        $this->assertSame(2, $settings->sanitize_timeout_minutes('abc'));
        $this->assertSame(60, $settings->sanitize_duplicate_window_minutes(''));
    }

    public function test_minutes_reader_honours_zero_and_one()
    {
        $options = ['adoology_incomplete_timeout_minutes' => 0, 'adoology_duplicate_window_minutes' => '1'];
        when('get_option')->alias(fn ($name, $default = false) => $options[$name] ?? $default);

        $this->assertSame(0, Options::minutes('adoology_incomplete_timeout_minutes', 30));
        $this->assertSame(1, Options::minutes('adoology_duplicate_window_minutes', 60));
        $this->assertSame(5, Options::minutes('adoology_duplicate_block_minutes', 5));
    }

    public function test_fresh_install_tracking_defaults_on_but_saved_choice_wins()
    {
        $options = [];
        when('get_option')->alias(function ($name, $default = false) use (&$options) {
            return array_key_exists($name, $options) ? $options[$name] : $default;
        });
        when('add_option')->alias(function ($name, $value) use (&$options) {
            $options[$name] = $value;

            return true;
        });
        when('delete_option')->justReturn(true);

        // No stored value at all is treated as on.
        $this->assertTrue(Options::tracking_enabled());

        // Fresh install stores 'yes'.
        Options::install_defaults();
        $this->assertSame('yes', $options['adoology_tracking_enabled']);
        $this->assertTrue(Options::tracking_enabled());

        // An existing install that saved 'no' keeps it, even when the
        // defaults run again (activation after an update).
        $options = ['adoology_tracking_enabled' => 'no', 'adoology_incomplete_timeout_minutes' => 1];
        Options::install_defaults();
        $this->assertSame('no', $options['adoology_tracking_enabled']);
        $this->assertSame(1, $options['adoology_incomplete_timeout_minutes']);
        $this->assertFalse(Options::tracking_enabled());
    }
}
