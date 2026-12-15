<?php

use PHPUnit\Framework\TestCase;

function get_bloginfo($key) { return '6.8'; }
function untrailingslashit($value) { return rtrim($value, '/'); }
function wp_json_encode($value) { return json_encode($value); }
function wp_remote_post($url, $args) { $GLOBALS['coinpay_request'] = array($url, $args); return $GLOBALS['coinpay_response']; }
function wp_remote_get($url, $args) { $GLOBALS['coinpay_request'] = array($url, $args); return $GLOBALS['coinpay_response']; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_wp_error($response) { return false; }
function __($message, $domain) { return $message; }

require_once dirname(__DIR__) . '/includes/class-coinpay-api-client.php';

final class CoinPayApiClientTest extends TestCase {
    public function test_create_invoice_sends_exact_amount_customer_and_idempotency(): void {
        $GLOBALS['coinpay_response'] = array('code' => 201, 'body' => json_encode(array(
            'id' => 'inv_42', 'checkout_url' => 'https://pay.coinpay.finance/i/inv_42', 'status' => 'awaiting_selection',
        )));
        $client = new CoinPay_Api_Client('Bearer test-key');
        $created = $client->create_payment('12.50', 'https://shop.example/thankyou', 'wc-42',
            'buyer@example.test', 'Buyer', 'Order 42', '', 'wc-user-7');
        $this->assertSame('inv_42', $created['transaction_id']);
        $this->assertSame('https://api.coinpay.finance/v1/invoices', $GLOBALS['coinpay_request'][0]);
        $args = $GLOBALS['coinpay_request'][1];
        $this->assertSame('Bearer test-key', $args['headers']['Authorization']);
        $this->assertSame('woocommerce-wc-42', $args['headers']['Idempotency-Key']);
        $body = json_decode($args['body'], true);
        $this->assertSame('12.50', $body['price_amount']);
        $this->assertSame('USD', $body['price_currency']);
        $this->assertSame('wc-42', $body['order_id']);
        $this->assertSame('wc-user-7', $body['payer']['ref']);
        $this->assertSame('buyer@example.test', $body['payer']['email']);
    }

    public function test_invoice_status_uses_current_get_route(): void {
        $GLOBALS['coinpay_response'] = array('code' => 200, 'body' => json_encode(array(
            'id' => 'inv_42', 'status' => 'confirmed', 'amount' => '0.01', 'asset' => 'BTC',
        )));
        $status = (new CoinPay_Api_Client('key'))->check_status('inv_42');
        $this->assertSame('confirmed', $status['status']);
        $this->assertSame('https://api.coinpay.finance/v1/invoices/inv_42', $GLOBALS['coinpay_request'][0]);
    }

    public function test_invalid_amount_and_unconfigured_staging_fail_before_network(): void {
        foreach (array('0', '0.00', '1.001', '1e3', '-1') as $amount) {
            try {
                (new CoinPay_Api_Client('key'))->create_payment($amount, 'https://shop.example/ok', 'wc-1');
                $this->fail('Invalid amount was accepted: ' . $amount);
            } catch (Exception $expected) {
                $this->assertStringContainsString('positive USD amount', $expected->getMessage());
            }
        }
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('HTTPS CoinPay API origin');
        (new CoinPay_Api_Client('key', true))->check_status('inv_42');
    }

    public function test_staging_uses_only_an_explicit_test_origin(): void {
        $GLOBALS['coinpay_response'] = array('code' => 200, 'body' => '{"id":"inv_42","status":"pending"}');
        (new CoinPay_Api_Client('key', true, 'https://sandbox.example'))->check_status('inv_42');
        $this->assertSame('https://sandbox.example/v1/invoices/inv_42', $GLOBALS['coinpay_request'][0]);
        $this->expectException(Exception::class);
        (new CoinPay_Api_Client('key', true, CoinPay_Api_Client::PRODUCTION_BASE_URL))->check_status('inv_42');
    }
}
