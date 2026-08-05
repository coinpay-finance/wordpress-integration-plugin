<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Verifies that an incoming CoinPay webhook request is authentic.
 *
 * This class has NO WordPress dependency by design, so it can be exercised
 * directly with PHPUnit (see tests/CoinPayWebhookVerifierTest.php) even
 * though the rest of this plugin cannot be meaningfully unit tested without
 * a full WordPress/WooCommerce install.
 *
 * Two verification schemes are accepted by CoinPay's backend today (mirrors
 * the sibling coinpay/php-integration and coinpay/laravel-integration SDKs
 * so all first-party integrations agree on the exact same rules):
 *
 * - Current (HMAC-SHA256, primary): the request carries
 *   `X-Coinpay-Signature: v1=<hex-hmac-sha256>`, `X-Coinpay-Timestamp: <unix-seconds>`
 *   and `X-Coinpay-Delivery: <uuid>` headers. The signature covers the string
 *   "{timestamp}.{deliveryId}.{rawBody}". Use verify() for this scheme.
 *
 * - Legacy (deprecated but still accepted by CoinPay): a static shared
 *   secret sent as the `SECRET` header, compared (constant-time) directly
 *   against the merchant's configured webhook secret. Use verify_legacy().
 *   Prefer the HMAC scheme for anything new; this exists only because
 *   CoinPay's backend still accepts it from senders that haven't migrated.
 */
class CoinPay_Webhook_Verifier {

    const HEADER_SIGNATURE = 'X-Coinpay-Signature';
    const HEADER_TIMESTAMP = 'X-Coinpay-Timestamp';
    const HEADER_DELIVERY  = 'X-Coinpay-Delivery';

    const ALGORITHM = 'sha256';
    const VERSION    = 'v1';

    /**
     * Seconds a signed request stays acceptable. Bounds the replay window
     * for a captured-but-unseen delivery.
     */
    const TOLERANCE_SECONDS = 300;

    /**
     * Verify an HMAC-signed webhook delivery.
     *
     * Recomputes the expected signature over the raw request body and
     * compares it against the provided one using a constant-time
     * comparison, and rejects the request if the timestamp falls outside
     * the +/-300 second tolerance window (guards against replay).
     *
     * @param string      $raw_body            The raw, unparsed request body exactly as
     *                                          received (e.g. `file_get_contents('php://input')`
     *                                          or `$request->get_body()` for a WP REST request —
     *                                          do NOT use a re-encoded/re-serialized body, it will
     *                                          not match).
     * @param string      $timestamp           Value of the X-Coinpay-Timestamp header (unix seconds).
     * @param string      $delivery_id         Value of the X-Coinpay-Delivery header.
     * @param string      $secret              The merchant's configured CoinPay webhook secret.
     * @param string|null $provided_signature  Value of the X-Coinpay-Signature header (e.g. "v1=abcdef...").
     *
     * @return bool True if the signature is valid and the timestamp is within tolerance.
     */
    public static function verify($raw_body, $timestamp, $delivery_id, $secret, $provided_signature) {
        if ($provided_signature === null || $provided_signature === '' || $secret === null || $secret === '') {
            return false;
        }

        if (!self::within_tolerance($timestamp)) {
            return false;
        }

        $expected = self::sign((string) $raw_body, (string) $timestamp, (string) $delivery_id, (string) $secret);

        return hash_equals($expected, (string) $provided_signature);
    }

    /**
     * Verify a legacy static-secret webhook delivery.
     *
     * @deprecated Retained only because CoinPay still accepts this path for senders that
     * have not adopted signature verification. Prefer verify() for new integrations.
     *
     * @param string      $secret          The merchant's configured CoinPay webhook secret.
     * @param string|null $provided_secret Value of the `SECRET` header on the incoming request.
     */
    public static function verify_legacy($secret, $provided_secret) {
        if ($provided_secret === null || $provided_secret === '' || $secret === null || $secret === '') {
            return false;
        }

        return hash_equals((string) $secret, (string) $provided_secret);
    }

    /**
     * Build the versioned signature header value ("v1=<hex-hmac-sha256>") for a payload.
     * Exposed mainly for testing; verifying inbound webhooks should use verify().
     */
    public static function sign($raw_body, $timestamp, $delivery_id, $secret) {
        $digest = hash_hmac(self::ALGORITHM, self::base_string($raw_body, $timestamp, $delivery_id), $secret);

        return self::VERSION . '=' . $digest;
    }

    /**
     * Whether a timestamp sits inside the accepted +/-300 second window.
     */
    public static function within_tolerance($timestamp, $now = null) {
        if ($timestamp === null || $timestamp === '' || !ctype_digit((string) $timestamp)) {
            return false;
        }

        $now = $now !== null ? $now : time();

        return abs($now - (int) $timestamp) <= self::TOLERANCE_SECONDS;
    }

    private static function base_string($raw_body, $timestamp, $delivery_id) {
        return $timestamp . '.' . $delivery_id . '.' . $raw_body;
    }
}
