<?php

use PHPUnit\Framework\TestCase;

final class CoinPayWebhookVerifierTest extends TestCase {
    private const SECRET = 'a-test-secret-at-least-thirty-two-bytes-long';

    public function test_current_invoice_signature_and_tampering(): void {
        $body = '{"type":"invoice.confirmed","data":{"id":"inv_123"}}';
        $header = CoinPay_Webhook_Verifier::sign($body, (string) time(), self::SECRET);
        $this->assertTrue(CoinPay_Webhook_Verifier::verify($body, 'dlv_1', self::SECRET, $header));
        $this->assertFalse(CoinPay_Webhook_Verifier::verify($body . ' ', 'dlv_1', self::SECRET, $header));
        $this->assertFalse(CoinPay_Webhook_Verifier::verify($body, '', self::SECRET, $header));
        $this->assertFalse(CoinPay_Webhook_Verifier::verify($body, 'dlv_1', 'weak', $header));
    }

    public function test_rejects_stale_future_and_malformed_signatures(): void {
        $body = '{}';
        $now = time();
        foreach (array($now - 301, $now + 301) as $time) {
            $header = CoinPay_Webhook_Verifier::sign($body, (string) $time, self::SECRET);
            $this->assertFalse(CoinPay_Webhook_Verifier::verify($body, 'dlv_1', self::SECRET, $header, $now));
        }
        foreach (array('', 'v1=deadbeef', 't=abc,v1=deadbeef', 't=1,v1=deadbeef', 'SECRET=static') as $header) {
            $this->assertFalse(CoinPay_Webhook_Verifier::verify($body, 'dlv_1', self::SECRET, $header, $now));
        }
    }

    public function test_sign_matches_go_webhook_contract(): void {
        $body = '{"a":1}';
        $timestamp = '1700000000';
        $expected = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);
        $this->assertSame($expected, CoinPay_Webhook_Verifier::sign($body, $timestamp, self::SECRET));
    }
}
