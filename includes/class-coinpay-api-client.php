<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Thin HTTP client for the CoinPay merchant payment API.
 *
 * Replaces the previous CoinpayHelperClass.php, which despite its name
 * implemented ZarinPal's (an unrelated Iranian card-payment processor) API
 * end to end. This class implements the real CoinPay contract as confirmed
 * by the sibling coinpay/php-integration and coinpay/laravel-integration
 * SDKs being built against the same backend:
 *
 * - Base URL: https://platform.coinpay.finance/api/v1/coin-pay
 *   (staging: https://staging.coinpay.finance/api/v1/coin-pay)
 * - Auth header: `Authorization: <raw API key>` (no "Bearer " prefix)
 * - POST {baseUrl}/payment to create a payment
 * - GET {baseUrl} (the bare base URL, no further path) with a
 *   `transaction_id` query parameter to check a payment's status. This
 *   looks unusual for a REST API but is the confirmed contract used by
 *   every other first-party CoinPay SDK today - it is intentional, not a
 *   bug in this client. Worth confirming with the CoinPay API team if it
 *   is ever revisited.
 *
 * Uses WordPress's HTTP API (wp_remote_post/wp_remote_get) rather than raw
 * curl, consistent with WordPress.org plugin guidelines and with the
 * original helper class this replaces.
 */
class CoinPay_Api_Client {

    const PRODUCTION_BASE_URL = 'https://platform.coinpay.finance/api/v1/coin-pay';
    const STAGING_BASE_URL    = 'https://staging.coinpay.finance/api/v1/coin-pay';

    /** @var string */
    private $api_key;

    /** @var string */
    private $base_url;

    /** @var string */
    private $user_agent;

    /**
     * @param string $api_key            The merchant's raw CoinPay API key.
     * @param bool   $staging            Whether to use CoinPay's staging environment.
     * @param string $base_url_override  Optional explicit base URL, takes precedence over $staging.
     */
    public function __construct($api_key, $staging = false, $base_url_override = '') {
        $this->api_key = self::sanitize_api_key($api_key);

        if (!empty($base_url_override)) {
            $this->base_url = untrailingslashit($base_url_override);
        } else {
            $this->base_url = $staging ? self::STAGING_BASE_URL : self::PRODUCTION_BASE_URL;
        }

        $wc_version = (function_exists('WC') && WC()) ? WC()->version : 'n/a';
        $this->user_agent = sprintf(
            'CoinPaySdk-WooCommerce/1.0 (WooCommerce %s; WordPress %s; PHP %s)',
            $wc_version,
            get_bloginfo('version'),
            PHP_VERSION
        );
    }

    /**
     * Create a new payment with the CoinPay API.
     *
     * @param float  $amount         Amount to charge, in US dollars (CoinPay's API expects a
     *                                dollar amount - there is no currency multiplier here, unlike
     *                                the ZarinPal/Iranian-Rial logic this client replaces).
     * @param string $redirect_url   URL the customer is sent back to after paying.
     * @param string $client_ref_id  A unique reference ID for tracking the transaction (e.g. order id + order key).
     * @param string $payer_identity Optional. Payer's email or phone number.
     * @param string $name           Optional. Payer's full name.
     * @param string $description    Optional. Human-readable payment description.
     * @param string $national_code  Optional. Payer's national identification code.
     *
     * @return array{url: string, transaction_id: string, status: mixed}
     *
     * @throws Exception If the request fails (network failure) or the API returns an error.
     */
    public function create_payment($amount, $redirect_url, $client_ref_id, $payer_identity = '', $name = '', $description = '', $national_code = '') {
        $body = array(
            'amount' => (float) $amount,
            'redirect_url' => $redirect_url,
            'client_ref_id' => $client_ref_id,
        );

        if (!empty($payer_identity)) {
            $body['payer_identity'] = $payer_identity;
        }
        if (!empty($name)) {
            $body['name'] = $name;
        }
        if (!empty($description)) {
            $body['description'] = $description;
        }
        if (!empty($national_code)) {
            $body['national_code'] = $national_code;
        }

        list($status_code, $data) = $this->send('POST', $this->base_url . '/payment', $body);

        if ($status_code === 200 && is_array($data) && !empty($data['status']) && !empty($data['url'])) {
            return array(
                'url' => $data['url'],
                'transaction_id' => isset($data['transaction_id']) ? (string) $data['transaction_id'] : '',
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
        $url = $this->base_url . '?' . http_build_query(array('transaction_id' => $transaction_id));

        list($status_code, $data) = $this->send('GET', $url);

        if ($status_code === 200 && is_array($data) && !empty($data['status']) && isset($data['transaction_id'])) {
            return array(
                'status' => (string) $data['status'],
                'amount' => isset($data['amount']) ? $data['amount'] : '',
                'transaction_id' => (string) $data['transaction_id'],
                'reason' => isset($data['reason']) ? (string) $data['reason'] : '',
                'transaction_hash' => isset($data['transaction_hash']) ? (string) $data['transaction_hash'] : '',
                'network' => isset($data['network']) ? (string) $data['network'] : '',
            );
        }

        throw new Exception($this->extract_error_message($data, __('Checking payment status failed.', 'wc-coinpay')));
    }

    /**
     * @return array{0: int, 1: array|string|null}
     */
    private function send($method, $url, $body = null) {
        $args = array(
            'method' => $method,
            'headers' => array(
                'Authorization' => $this->api_key,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => $this->user_agent,
            ),
            'timeout' => 20,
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
        if (is_array($data) && !empty($data['message'])) {
            return $data['message'];
        }

        return $fallback;
    }

    /**
     * Strip a "Bearer " prefix if present. CoinPay's API expects the raw
     * key with no prefix, but this is kept as defensive input-cleaning in
     * case a merchant pastes a key copied from somewhere that includes it.
     */
    public static function sanitize_api_key($key) {
        $key = trim((string) $key);
        if (stripos($key, 'Bearer ') === 0) {
            return trim(substr($key, 7));
        }
        return $key;
    }
}
