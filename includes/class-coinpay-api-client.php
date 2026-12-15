<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thin HTTP client for the /v1/invoices merchant API. Amounts stay decimal
 * strings; the store API key is sent only from the WordPress server.
 *
 * Uses WordPress's HTTP API (wp_remote_post/wp_remote_get) rather than raw
 * curl, consistent with WordPress.org plugin guidelines and with the
 * original helper class this replaces.
 */
class CoinPay_Api_Client {

    const PRODUCTION_BASE_URL = 'https://api.coinpay.finance';

    /** @var string */
    private $api_key;

    /** @var string */
    private $base_url;

    /** @var string */
    private $user_agent;

    /**
     * @param string $api_key            Store API key.
     * @param bool   $staging            Requires an explicit non-production API origin.
     * @param string $base_url_override  Explicit API origin for staging or self-hosted testing.
     */
    public function __construct($api_key, $staging = false, $base_url_override = '') {
        $this->api_key = self::sanitize_api_key($api_key);

        if (!empty($base_url_override)) {
            $this->base_url = untrailingslashit($base_url_override);
        } else {
            $this->base_url = $staging ? '' : self::PRODUCTION_BASE_URL;
        }
        if ($staging && $this->base_url === self::PRODUCTION_BASE_URL) {
            $this->base_url = '';
        }

        $wc_version = (function_exists('WC') && WC()) ? WC()->version : 'n/a';
        $this->user_agent = sprintf(
            'CoinPaySdk-WooCommerce/1.1 (WooCommerce %s; WordPress %s; PHP %s)',
            $wc_version,
            get_bloginfo('version'),
            PHP_VERSION
        );
    }

    /**
     * Create a new payment with the CoinPay API.
     *
     * @param string $amount        USD decimal string (at most two fractional digits).
     * @param string $redirect_url  WooCommerce's order-received URL.
     * @param string $order_id      Stable WooCommerce order reference.
     * @param string $payer_email   Optional payer email.
     * @param string $name          Optional payer name.
     * @param string $description   Optional order description.
     * @param string $national_code Optional payer national code.
     * @param string $payer_ref     Stable customer reference for registered users.
     * @param string $idempotency_key Stable per payment attempt.
     *
     * @return array{url: string, transaction_id: string, status: mixed}
     *
     * @throws Exception If the request fails (network failure) or the API returns an error.
     */
    public function create_payment($amount, $redirect_url, $order_id, $payer_email = '', $name = '', $description = '', $national_code = '', $payer_ref = '', $idempotency_key = '') {
        $amount = (string) $amount;
        if (!preg_match('/\A(?:[1-9][0-9]*(?:\.[0-9]{1,2})?|0\.(?:0[1-9]|[1-9][0-9]?))\z/D', $amount)) {
            throw new Exception(__('CoinPay requires a positive USD amount with at most two decimal places.', 'wc-coinpay'));
        }
        $body = array(
            'price_currency' => 'USD',
            'price_amount' => $amount,
            'order_id' => (string) $order_id,
            'success_url' => $redirect_url,
        );

        $payer = array();
        if ($payer_email !== '') $payer['email'] = (string) $payer_email;
        if ($payer_ref !== '') $payer['ref'] = (string) $payer_ref;
        if ($name !== '') $payer['name'] = (string) $name;
        if ($national_code !== '') $payer['national_code'] = (string) $national_code;
        if ($payer) $body['payer'] = $payer;
        if (!empty($description)) {
            $body['description'] = $description;
        }

        $key = $idempotency_key !== '' ? $idempotency_key : 'woocommerce-' . $order_id;
        list($status_code, $data) = $this->send('POST', '/v1/invoices', $body, array('Idempotency-Key' => $key));

        if ($status_code === 201 && is_array($data) && !empty($data['id']) && !empty($data['checkout_url'])) {
            return array(
                'url' => $data['checkout_url'],
                'transaction_id' => (string) $data['id'],
                'status' => $data['status'],
            );
        }

        throw new Exception($this->extract_error_message($data, __('Payment request failed.', 'wc-coinpay')));
    }

    /**
     * Check the status of an existing CoinPay transaction.
     *
     * @param string $transaction_id The transaction ID to check.
     *
     * @return array{status: string, amount: mixed, transaction_id: string, reason: string, transaction_hash: string, network: string}
     *
     * @throws Exception If the request fails (network failure) or the API returns an error.
     */
    public function check_status($transaction_id) {
        $url = '/v1/invoices/' . rawurlencode($transaction_id);

        list($status_code, $data) = $this->send('GET', $url);

        if ($status_code === 200 && is_array($data) && !empty($data['status']) && isset($data['id'])) {
            return array(
                'status' => (string) $data['status'],
                'amount' => isset($data['amount']) ? $data['amount'] : '',
                'transaction_id' => (string) $data['id'],
                'reason' => isset($data['reason']) ? (string) $data['reason'] : '',
                'transaction_hash' => '',
                'network' => isset($data['asset']) ? (string) $data['asset'] : '',
                'checkout_url' => isset($data['checkout_url']) ? (string) $data['checkout_url'] : '',
            );
        }

        throw new Exception($this->extract_error_message($data, __('Checking payment status failed.', 'wc-coinpay')));
    }

    /**
     * @return array{0: int, 1: array|string|null}
     */
    private function send($method, $path, $body = null, $extra_headers = array()) {
        if ($this->base_url === '' || !preg_match('~\Ahttps://[^/@?#]+\z~D', $this->base_url)) {
            throw new Exception(__('Configure an HTTPS CoinPay API origin for staging mode.', 'wc-coinpay'));
        }
        $url = $this->base_url . $path;
        $args = array(
            'method' => $method,
            'headers' => array_merge(array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => $this->user_agent,
            ), $extra_headers),
            'timeout' => 20,
            'redirection' => 0,
        );

        if ($method === 'POST') {
            $args['body'] = wp_json_encode($body);
            $response = wp_remote_post($url, $args);
        } else {
            $response = wp_remote_get($url, $args);
        }

        if (is_wp_error($response)) {
            throw new Exception(sprintf(__('Could not connect to CoinPay: %s', 'wc-coinpay'), $response->get_error_message()));
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $decoded = json_decode($raw_body, true);
        $data = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $raw_body;

        return array($status_code, $data);
    }

    private function extract_error_message($data, $fallback) {
        if (is_array($data) && !empty($data['detail'])) {
            return $data['detail'];
        }

        return $fallback;
    }

    /**
     * Strip a pasted Bearer prefix; requests add exactly one prefix.
     */
    public static function sanitize_api_key($key) {
        $key = trim((string) $key);
        if (stripos($key, 'Bearer ') === 0) {
            return trim(substr($key, 7));
        }
        return $key;
    }
}
