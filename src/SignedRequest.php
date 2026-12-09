<?php

/**
 * Verification of messages Adoology signs with this store's connection secret.
 */

namespace Adoology;

use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

class SignedRequest
{
    const HEADER = 'X-Adoology-Signature';

    const MAX_SKEW = 300;

    /**
     * Verify an HMAC-SHA256 signature over the exact raw JSON body.
     *
     * The body must name this store's connection and carry a Unix timestamp
     * within five minutes of the local clock.
     *
     * @param  string  $raw  Raw JSON body as received.
     * @param  string  $signature  Hex signature.
     * @return array<string, mixed>|WP_Error Decoded payload.
     */
    public static function verify($raw, $signature)
    {
        $raw = (string) $raw;
        $signature = strtolower(trim((string) $signature));
        $payload = json_decode($raw, true);
        $secret = Crypto::get_secret('adoology_webhook_secret');
        $local_id = Connection::connection_id();
        $connection_id = is_array($payload) ? sanitize_text_field((string) ($payload['connection_id'] ?? '')) : '';
        $timestamp = is_array($payload) ? (int) ($payload['timestamp'] ?? 0) : 0;

        if (!is_array($payload) || !preg_match('/^[a-f0-9]{64}$/D', $signature) ||
            $local_id === '' || !hash_equals($local_id, $connection_id) || abs(time() - $timestamp) > self::MAX_SKEW ||
            is_wp_error($secret) || $secret === '' ||
            !hash_equals(hash_hmac('sha256', $raw, $secret), $signature)) {
            return new WP_Error('adoology_signature_invalid', __('Invalid Adoology signature.', 'adoology-for-woocommerce'), ['status' => 401]);
        }

        return $payload;
    }
}
