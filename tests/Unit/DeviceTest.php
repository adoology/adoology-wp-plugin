<?php

/**
 * Device ID unit tests.
 */

namespace Adoology\Tests\Unit;

use Adoology\Device;
use Adoology\Tests\TestCase;
use Mockery;
use WC_Order;

use function Brain\Monkey\Functions\when;

/**
 * @coversDefaultClass \Adoology\Device
 */
class DeviceTest extends TestCase
{
    private const COOKIE_ID = '12345678-1234-4234-8234-123456789abc';

    private const NEW_ID = '72345678-1234-4234-8234-123456789abc';

    /** @var string[] */
    private $logged = [];

    protected function set_up()
    {
        parent::set_up();
        $this->logged = [];
        unset($_COOKIE[Device::COOKIE]);
        $_SERVER['REQUEST_URI'] = '/landing/?place-order=1';
        when('wp_unslash')->returnArg();
        when('wp_generate_uuid4')->justReturn(self::NEW_ID);
        when('headers_sent')->justReturn(false);
        when('setcookie')->justReturn(true);
        when('is_ssl')->justReturn(false);
        when('wp_doing_cron')->justReturn(false);
        when('wp_doing_ajax')->justReturn(false);
        when('is_admin')->justReturn(false);
        when('admin_url')->justReturn('https://shop.test/wp-admin/');
        when('wp_get_raw_referer')->justReturn('https://shop.test/landing/');
        $logger = Mockery::mock();
        $logger->shouldReceive('log')->andReturnUsing(function ($level, $message) {
            $this->logged[] = $level . ': ' . $message;
        });
        when('wc_get_logger')->justReturn($logger);
    }

    protected function tear_down()
    {
        unset($_COOKIE[Device::COOKIE], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_USER_AGENT']);
        parent::tear_down();
    }

    /**
     * @covers ::order_created
     */
    public function test_landing_page_order_gets_the_browser_device_id()
    {
        $_COOKIE[Device::COOKIE] = self::COOKIE_ID;

        Device::order_created(501, $this->order([], $written));

        $this->assertSame([Device::META_KEY => self::COOKIE_ID], $written);
        $this->assertSame([], $this->logged);
    }

    /**
     * @covers ::order_created
     */
    public function test_landing_page_order_without_a_cookie_creates_the_device_id()
    {
        Device::order_created(501, $this->order([], $written));

        $this->assertSame([Device::META_KEY => self::NEW_ID], $written);
        $this->assertSame(self::NEW_ID, $_COOKIE[Device::COOKIE]);
    }

    /**
     * @covers ::order_created
     */
    public function test_landing_page_order_posted_through_admin_ajax_gets_a_device_id()
    {
        when('wp_doing_ajax')->justReturn(true);
        when('is_admin')->justReturn(true);

        Device::order_created(501, $this->order([], $written));

        $this->assertSame([Device::META_KEY => self::NEW_ID], $written);
    }

    /**
     * @covers ::order_created
     */
    public function test_order_keeps_the_device_id_it_already_has()
    {
        $_COOKIE[Device::COOKIE] = self::COOKIE_ID;

        Device::order_created(501, $this->order([Device::META_KEY => self::NEW_ID], $written));

        $this->assertSame([], $written);
    }

    /**
     * @covers ::order_created
     *
     * @dataProvider requests_without_a_shopper
     */
    public function test_order_without_a_shopper_browser_is_logged_and_never_takes_the_staff_device($functions, $uri, $user_agent = 'Mozilla/5.0')
    {
        $_COOKIE[Device::COOKIE] = self::COOKIE_ID;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_USER_AGENT'] = $user_agent;
        foreach ($functions as $function => $value) {
            when($function)->justReturn($value);
        }

        Device::order_created(501, $this->order([], $written));

        $this->assertSame([], $written);
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('"order_id":501', $this->logged[0]);
    }

    public static function requests_without_a_shopper()
    {
        return [
            'staff order screen' => [['is_admin' => true], '/wp-admin/admin.php?page=wc-orders&action=new'],
            'staff ajax' => [['is_admin' => true, 'wp_doing_ajax' => true, 'wp_get_raw_referer' => 'https://shop.test/wp-admin/admin.php'], '/wp-admin/admin-ajax.php'],
            'scheduled job' => [['wp_doing_cron' => true], '/wp-cron.php'],
            'scheduled job run through admin-ajax with the staff cookies' => [['is_admin' => true, 'wp_doing_ajax' => true, 'wp_get_raw_referer' => false, 'doing_action' => true], '/wp-admin/admin-ajax.php?action=as_async_request_queue_runner'],
            'other background request WordPress sends to itself' => [['is_admin' => true, 'wp_doing_ajax' => true, 'wp_get_raw_referer' => false], '/wp-admin/admin-ajax.php?action=wp_background_job', 'WordPress/6.8; https://shop.test'],
            'REST integration' => [[], '/wp-json/wc/v3/orders'],
            'REST integration without pretty links' => [[], '/index.php?rest_route=%2Fwc%2Fv3%2Forders'],
        ];
    }

    /**
     * @covers ::attach
     */
    public function test_checkout_without_a_cookie_creates_the_device_id()
    {
        Device::attach($this->order([], $written));

        $this->assertSame([Device::META_KEY => self::NEW_ID], $written);
    }

    /**
     * @covers ::attach
     */
    public function test_device_id_that_cannot_reach_the_browser_is_still_saved_and_logged()
    {
        when('headers_sent')->justReturn(true);

        Device::attach($this->order([], $written));

        $this->assertSame([Device::META_KEY => self::NEW_ID], $written);
        $this->assertStringStartsWith('warning: ', $this->logged[0]);
    }

    private function order($meta, &$written)
    {
        $written = [];
        $order = Mockery::mock(WC_Order::class);
        $order->shouldReceive('get_id')->andReturn(501);
        $order->shouldReceive('get_meta')->andReturnUsing(static fn ($key) => $meta[$key] ?? '');
        $order->shouldReceive('update_meta_data')->andReturnUsing(function ($key, $value) use (&$written) {
            $written[$key] = $value;
        });
        $order->shouldReceive('save_meta_data');

        return $order;
    }
}
