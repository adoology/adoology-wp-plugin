<?php

/**
 * Order identity custom field unit tests.
 */

namespace Adoology\Tests\Unit;

use Adoology\IdentityFields;
use Adoology\Options;
use Adoology\Tests\TestCase;

use function Brain\Monkey\Functions\when;

/**
 * @coversDefaultClass \Adoology\IdentityFields
 */
class IdentityFieldsTest extends TestCase
{
    private const FIELDS = ['_adoology_device_id', '_adoology_session_id', '_adoology_checkout_id', '_adoology_anonymous_id'];

    /**
     * @covers ::install
     */
    public function test_install_records_the_fields_once()
    {
        /** @var array<string, mixed> $stored */
        $stored = [];
        $writes = 0;
        when('get_option')->alias(function ($name, $default = false) use (&$stored) {
            return $stored[$name] ?? $default;
        });
        when('add_option')->alias(function ($name, $value) use (&$stored, &$writes) {
            $stored[$name] = $value;
            $writes++;

            return true;
        });

        IdentityFields::install();
        IdentityFields::install();

        $this->assertSame(self::FIELDS, $stored['adoology_identity_fields']);
        $this->assertSame(1, $writes);
    }

    /**
     * @covers ::register
     */
    public function test_register_adds_every_field_to_orders()
    {
        $registered = [];
        when('register_post_meta')->alias(function ($type, $key) use (&$registered) {
            $registered[] = [$type, $key];

            return true;
        });

        IdentityFields::register();

        $this->assertSame(array_map(static fn ($key) => ['shop_order', $key], self::FIELDS), $registered);
    }

    /**
     * Uninstall removes the plugin's options only; the fields on orders stay.
     */
    public function test_uninstall_removes_the_option_and_keeps_order_fields()
    {
        $uninstall = (string) file_get_contents(__DIR__ . '/../../uninstall.php');

        $this->assertContains(IdentityFields::OPTION, Options::names());
        $this->assertStringContainsString("'" . IdentityFields::OPTION . "'", $uninstall);
        foreach (self::FIELDS as $field) {
            $this->assertStringNotContainsString($field, $uninstall);
        }
    }
}
