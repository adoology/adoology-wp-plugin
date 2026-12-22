<?php

/**
 * Order custom fields that hold the shopper's identity.
 */

namespace Adoology;

if (!defined('ABSPATH')) {
    exit;
}

class IdentityFields
{
    public const OPTION = 'adoology_identity_fields';

    public const KEYS = [
        Device::META_KEY,
        '_adoology_session_id',
        '_adoology_checkout_id',
        '_adoology_anonymous_id',
    ];

    /**
     * Record the fields on this site. Runs on activation, and again after an
     * update that changes the list, because updates skip activation hooks.
     */
    public static function install()
    {
        if (Options::get(self::OPTION, []) !== self::KEYS) {
            Options::update(self::OPTION, self::KEYS);
        }
    }

    /**
     * Register the fields with WordPress. WordPress keeps registrations in
     * memory only, so this runs on every request.
     */
    public static function register()
    {
        foreach (self::KEYS as $key) {
            register_post_meta('shop_order', $key, [
                'type' => 'string',
                'single' => true,
                'sanitize_callback' => 'sanitize_text_field',
                'show_in_rest' => false,
            ]);
        }
    }
}
