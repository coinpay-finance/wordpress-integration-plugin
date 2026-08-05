<?php

use PHPUnit\Framework\TestCase;

final class CoinPayWebhookVerifierTest extends TestCase {

    private const SECRET = 'test-webhook-secret';

    public function test_verify_accepts_a_correctly_signed_request(): void {
        $raw_body = '{"status":"completed","transaction_id":"tx_123","amount":"12.50"}';
        $timestamp = (string) time();
        $delivery_id = 'a1b2c3d4-0000-0000-0000-000000000000';

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $timestamp, $delivery_id, self::SECRET);

        $this->assertTrue(
            CoinPay_Webhook_Verifier::verify($raw_body, $timestamp, $delivery_id, self::SECRET, $signature)
        );
    }

    public function test_verify_rejects_a_tampered_body(): void {
        $raw_body = '{"status":"completed","transaction_id":"tx_123","amount":"12.50"}';
        $timestamp = (string) time();
        $delivery_id = 'a1b2c3d4-0000-0000-0000-000000000000';

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $timestamp, $delivery_id, self::SECRET);

        $tampered_body = '{"status":"completed","transaction_id":"tx_123","amount":"999999.00"}';

        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify($tampered_body, $timestamp, $delivery_id, self::SECRET, $signature)
        );
    }

    public function test_verify_rejects_wrong_secret(): void {
        $raw_body = '{"status":"completed","transaction_id":"tx_123"}';
        $timestamp = (string) time();
        $delivery_id = 'delivery-1';

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $timestamp, $delivery_id, self::SECRET);

        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify($raw_body, $timestamp, $delivery_id, 'a-different-secret', $signature)
        );
    }

    public function test_verify_rejects_stale_timestamp(): void {
        $raw_body = '{"status":"completed","transaction_id":"tx_123"}';
        $delivery_id = 'delivery-1';
        $old_timestamp = (string) (time() - 301);

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $old_timestamp, $delivery_id, self::SECRET);

        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify($raw_body, $old_timestamp, $delivery_id, self::SECRET, $signature)
        );
    }

    public function test_verify_rejects_future_timestamp_outside_tolerance(): void {
        $raw_body = '{"status":"completed","transaction_id":"tx_123"}';
        $delivery_id = 'delivery-1';
        $future_timestamp = (string) (time() + 301);

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $future_timestamp, $delivery_id, self::SECRET);

        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify($raw_body, $future_timestamp, $delivery_id, self::SECRET, $signature)
        );
    }

    public function test_verify_accepts_timestamp_at_the_edge_of_tolerance(): void {
        $raw_body = '{"status":"completed","transaction_id":"tx_123"}';
        $delivery_id = 'delivery-1';
        $edge_timestamp = (string) (time() - 300);

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $edge_timestamp, $delivery_id, self::SECRET);

        $this->assertTrue(
            CoinPay_Webhook_Verifier::verify($raw_body, $edge_timestamp, $delivery_id, self::SECRET, $signature)
        );
    }

    public function test_verify_rejects_missing_signature(): void {
        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify('{}', (string) time(), 'delivery-1', self::SECRET, null)
        );
        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify('{}', (string) time(), 'delivery-1', self::SECRET, '')
        );
    }

    public function test_verify_rejects_when_no_secret_is_configured(): void {
        $raw_body = '{"status":"completed"}';
        $timestamp = (string) time();
        $delivery_id = 'delivery-1';

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $timestamp, $delivery_id, self::SECRET);

        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify($raw_body, $timestamp, $delivery_id, '', $signature)
        );
    }

    public function test_verify_rejects_a_different_delivery_id(): void {
        $raw_body = '{"status":"completed"}';
        $timestamp = (string) time();

        $signature = CoinPay_Webhook_Verifier::sign($raw_body, $timestamp, 'delivery-1', self::SECRET);

        $this->assertFalse(
            CoinPay_Webhook_Verifier::verify($raw_body, $timestamp, 'delivery-2', self::SECRET, $signature)
        );
    }

    public function test_verify_legacy_accepts_matching_secret(): void {
        $this->assertTrue(CoinPay_Webhook_Verifier::verify_legacy(self::SECRET, self::SECRET));
    }

    public function test_verify_legacy_rejects_mismatched_secret(): void {
        $this->assertFalse(CoinPay_Webhook_Verifier::verify_legacy(self::SECRET, 'wrong-secret'));
    }

    public function test_verify_legacy_rejects_empty_provided_secret(): void {
        $this->assertFalse(CoinPay_Webhook_Verifier::verify_legacy(self::SECRET, ''));
        $this->assertFalse(CoinPay_Webhook_Verifier::verify_legacy(self::SECRET, null));
    }

    public function test_verify_legacy_rejects_when_no_secret_is_configured(): void {
        $this->assertFalse(CoinPay_Webhook_Verifier::verify_legacy('', self::SECRET));
    }

    public function test_within_tolerance_rejects_non_numeric_timestamp(): void {
        $this->assertFalse(CoinPay_Webhook_Verifier::within_tolerance('not-a-number'));
        $this->assertFalse(CoinPay_Webhook_Verifier::within_tolerance(null));
        $this->assertFalse(CoinPay_Webhook_Verifier::within_tolerance(''));
    }

    public function test_sign_matches_the_documented_hmac_scheme(): void {
        $raw_body = '{"a":1}';
        $timestamp = '1700000000';
        $delivery_id = 'delivery-xyz';
        $secret = 'shh';

        $expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $delivery_id . '.' . $raw_body, $secret);

        $this->assertSame($expected, CoinPay_Webhook_Verifier::sign($raw_body, $timestamp, $delivery_id, $secret));
    }
}
