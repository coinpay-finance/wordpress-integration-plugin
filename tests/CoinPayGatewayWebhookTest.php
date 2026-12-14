<?php

use PHPUnit\Framework\TestCase;

if (!function_exists('plugin_dir_path')) {
    function plugin_dir_path($path) { return dirname($path) . '/'; }
}
if (!function_exists('add_action')) {
    function add_action() {}
}
if (!function_exists('add_filter')) {
    function add_filter() {}
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value) { return trim($value); }
}
if (!function_exists('__')) {
    function __($message, $domain) { return $message; }
}
if (!function_exists('wc_get_orders')) {
    function wc_get_orders($query) { return array($GLOBALS['coinpay_order']); }
}

class WC_Payment_Gateway {}
class WP_REST_Request {
    private $body;
    private $headers;
    public function __construct($body, $headers) { $this->body = $body; $this->headers = $headers; }
    public function get_body() { return $this->body; }
    public function get_header($name) { return isset($this->headers[$name]) ? $this->headers[$name] : ''; }
}
class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data, $status) { $this->data = $data; $this->status = $status; }
}
class CoinPayTestOrder {
    public $meta = array('_coinpay_transaction_id' => 'inv_42');
    public $paid = false;
    public $complete_count = 0;
    public $status = 'pending';
    public function get_id() { return 42; }
    public function get_meta($key) { return isset($this->meta[$key]) ? $this->meta[$key] : ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function is_paid() { return $this->paid; }
    public function payment_complete($id) { $this->paid = true; $this->complete_count++; $this->status = 'processing'; }
    public function update_status($status, $note = '') { $this->status = $status; $this->paid = false; }
    public function add_order_note($note) {}
    public function save() {}
}

require_once dirname(__DIR__) . '/class-wc-gateway-coinpay.php';
Load_CoinPay_Gateway();

final class CoinPayGatewayWebhookTest extends TestCase {
    private const SECRET = 'a-test-secret-at-least-thirty-two-bytes-long';

    private function send($gateway, $status, $delivery, $timestamp, $order_ref = 'wc-42') {
        $body = json_encode(array('id' => 'evt_1', 'type' => 'invoice.' . $status,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', $timestamp),
            'data' => array('id' => 'inv_42', 'status' => $status, 'order_id' => $order_ref)));
        $request = new WP_REST_Request($body, array(
            'coinpay-signature' => CoinPay_Webhook_Verifier::sign($body, (string) time(), self::SECRET),
            'coinpay-delivery' => $delivery,
        ));
        return $gateway->handle_webhook($request);
    }

    public function test_confirm_replay_reorganisation_and_old_event(): void {
        $GLOBALS['coinpay_order'] = new CoinPayTestOrder();
        $gateway = (new ReflectionClass(WC_COINPAY::class))->newInstanceWithoutConstructor();
        $gateway->webhook_secret = self::SECRET;
        $now = time();
        $this->assertSame(200, $this->send($gateway, 'confirmed', 'dlv_1', $now)->status);
        $this->assertSame(1, $GLOBALS['coinpay_order']->complete_count);
        $this->assertSame(200, $this->send($gateway, 'confirmed', 'dlv_1', $now)->status);
        $this->assertSame(1, $GLOBALS['coinpay_order']->complete_count);
        $this->assertSame(200, $this->send($gateway, 'pending', 'dlv_2', $now + 1)->status);
        $this->assertSame('on-hold', $GLOBALS['coinpay_order']->status);
        $this->assertSame(200, $this->send($gateway, 'confirmed', 'dlv_old', $now)->status);
        $this->assertSame(1, $GLOBALS['coinpay_order']->complete_count);
        $this->assertSame(409, $this->send($gateway, 'pending', 'dlv_bad', $now + 2, 'wc-99')->status);
    }
}
