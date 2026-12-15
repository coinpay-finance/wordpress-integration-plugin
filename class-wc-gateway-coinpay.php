<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once plugin_dir_path(__FILE__) . 'includes/class-coinpay-api-client.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinpay-webhook-verifier.php';

define('WC_COINPAY_TEXT_DOMAIN', 'wc-coinpay');

add_action('plugins_loaded', 'load_coinpay_textdomain');
function load_coinpay_textdomain() {
    load_plugin_textdomain(WC_COINPAY_TEXT_DOMAIN, false, dirname(plugin_basename(__FILE__)) . '/languages/');
}

function Load_CoinPay_Gateway() {
    if (!function_exists('Woocommerce_Add_CoinPay_Gateway') && class_exists('WC_Payment_Gateway') && !class_exists('WC_COINPAY')) {
        add_filter('woocommerce_payment_gateways', 'Woocommerce_Add_CoinPay_Gateway');
        function Woocommerce_Add_CoinPay_Gateway($methods) {
            $methods[] = 'WC_COINPAY';
            return $methods;
        }

        /**
         * WC_COINPAY
         *
         * WooCommerce payment gateway for CoinPay (https://coinpay.finance).
         *
         * Payment flow:
         * 1. process_payment() redirects the customer to this gateway's WooCommerce
         *    "pay for order" receipt page, which fires Send_to_CoinPay_Gateway().
         * 2. Send_to_CoinPay_Gateway() calls the CoinPay API to create a payment and
         *    redirects the customer straight to the URL CoinPay returns - there is no
         *    separate "authority + start-pay URL" construction step like the legacy
         *    card-payment flow this replaced.
         * 3. When the customer completes (or abandons) the CoinPay checkout, CoinPay
         *    redirects their browser back to WooCommerce's own order-received
         *    ("thank you") page. That page reads the order's real status from the
         *    database, never from the redirect's query string, and thankyou_page()
         *    adds a "your payment is awaiting confirmation" note if it isn't paid yet.
         * 4. The authoritative confirmation is a server-to-server webhook
         *    (handle_webhook(), registered as the REST route POST /wp-json/coinpay/v1/webhook)
         *    that CoinPay calls once the blockchain transaction confirms. Only that
         *    webhook calls $order->payment_complete().
         *
         * This is deliberate: blockchain confirmations are asynchronous, so the
         * browser redirect can happen well before (or without) an actual payment
         * confirmation, and must never be trusted to mark an order paid.
         */
        class WC_COINPAY extends WC_Payment_Gateway {
            public $api_key;
            public $staging;
            public $webhook_secret;
            public $successMessage;
            public $failedMessage;
            public $instructions;
            /** @var CoinPay_Api_Client */
            public $api_client;

            const WEBHOOK_NAMESPACE = 'coinpay/v1';
            const WEBHOOK_ROUTE = '/webhook';
            const SUPPORTED_CURRENCY = 'USD';

            public function __construct() {
                $this->id = 'WC_COINPAY';
                $this->method_title = __('CoinPay', WC_COINPAY_TEXT_DOMAIN);
                $this->method_description = __('Accept cryptocurrency payments through CoinPay.', WC_COINPAY_TEXT_DOMAIN);
                $this->icon = apply_filters('wc_coinpay_logo', plugin_dir_url(__FILE__) . 'assets/images/logo.svg');
                $this->has_fields = true;
                $this->supports = array(
                    'products',
                    'wc-blocks',
                );
                $this->init_form_fields();
                $this->init_settings();
                $this->enabled = $this->get_option('enabled');

                $this->title = $this->get_option('title');
                $this->description = $this->get_option('description');
                $this->api_key = CoinPay_Api_Client::sanitize_api_key($this->get_option('api_key'));
                $this->staging = ('yes' === $this->get_option('staging'));
                $this->webhook_secret = $this->get_option('webhook_secret');
                $this->successMessage = $this->get_option('success_message');
                $this->failedMessage = $this->get_option('failed_message');
                $this->instructions = $this->get_option('instructions');
                $this->order_button_text = __('Pay with CoinPay', WC_COINPAY_TEXT_DOMAIN);

                $this->api_client = new CoinPay_Api_Client($this->api_key, $this->staging, $this->get_option('api_base_url'));

                add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
                add_action('woocommerce_receipt_' . $this->id, array($this, 'Send_to_CoinPay_Gateway'));
                add_action('woocommerce_email_after_order_table', array($this, 'email_instructions'), 10, 3);
                add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_page'));

                add_action('rest_api_init', array($this, 'register_webhook_route'));

                if (is_admin() && $this->staging) {
                    add_action('admin_bar_menu', array($this, 'add_staging_notice_to_admin_bar'), 100);
                }
                add_action('admin_notices', array($this, 'admin_notice_missing_api_key'));
                add_action('admin_notices', array($this, 'admin_notice_unsupported_currency'));
            }

            public function init_form_fields() {
                $webhook_url = rest_url(self::WEBHOOK_NAMESPACE . self::WEBHOOK_ROUTE);

                $this->form_fields = apply_filters(
                    'wc_coinpay_settings_fields',
                    array(
                        'base_config' => array(
                            'title' => __('Basic Settings', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'title',
                            'description' => '',
                        ),
                        'enabled' => array(
                            'title' => __('Enable/Disable', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'checkbox',
                            'label' => __('Enable CoinPay', WC_COINPAY_TEXT_DOMAIN),
                            'description' => __('Check this box to enable the CoinPay payment gateway.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => 'yes',
                            'desc_tip' => true,
                        ),
                        'title' => array(
                            'title' => __('Title', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'text',
                            'description' => __('The title customers see for this payment method during checkout.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => __('CoinPay', WC_COINPAY_TEXT_DOMAIN),
                            'desc_tip' => true,
                        ),
                        'description' => array(
                            'title' => __('Description', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'textarea',
                            'desc_tip' => true,
                            'description' => __('The description customers see for this payment method during checkout.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => __('Pay securely with cryptocurrency via CoinPay.', WC_COINPAY_TEXT_DOMAIN),
                        ),
                        'account_config' => array(
                            'title' => __('CoinPay Account Settings', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'title',
                            'description' => '',
                        ),
                        'api_key' => array(
                            'title' => __('API Key', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'password',
                            'description' => __('Your CoinPay store API key. The server sends it as a Bearer token.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => '',
                            'desc_tip' => true,
                        ),
                        'staging' => array(
                            'title' => __('Staging Mode', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'checkbox',
                            'label' => __('Use a test API origin', WC_COINPAY_TEXT_DOMAIN),
                            'description' => __('Staging mode requires an explicit HTTPS API origin below.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => 'no',
                            'desc_tip' => true,
                        ),
                        'api_base_url' => array(
                            'title' => __('Staging API origin', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'text',
                            'description' => __('Required only in staging mode. Enter the HTTPS origin supplied for your test environment.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => '',
                            'desc_tip' => true,
                        ),
                        'webhook_config' => array(
                            'title' => __('Webhook Settings', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'title',
                            /* translators: %s: webhook URL to configure in the CoinPay dashboard */
                            'description' => sprintf(
                                __('CoinPay confirms payments asynchronously (blockchain confirmations are not instant). Configure the following URL as your webhook endpoint in the CoinPay dashboard so orders are marked paid automatically: %s', WC_COINPAY_TEXT_DOMAIN),
                                '<code>' . esc_html($webhook_url) . '</code>'
                            ),
                        ),
                        'webhook_secret' => array(
                            'title' => __('Webhook Secret', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'password',
                            'description' => __('The signing secret shown in your CoinPay dashboard for this webhook endpoint. Used to verify that incoming webhook requests really came from CoinPay.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => '',
                            'desc_tip' => true,
                        ),
                        'payment_config' => array(
                            'title' => __('Payment Messages', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'title',
                            'description' => '',
                        ),
                        'success_message' => array(
                            'title' => __('Success Message', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'textarea',
                            'description' => __('Message shown to the customer once payment is confirmed. You can use the {transaction_id} placeholder.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => __('Thank you. Your order has been paid successfully.', WC_COINPAY_TEXT_DOMAIN),
                        ),
                        'failed_message' => array(
                            'title' => __('Failure Message', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'textarea',
                            'description' => __('Message shown to the customer if payment fails. You can use the {fault} placeholder.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => __('Your payment was not successful. Please try again or contact the site administrator.', WC_COINPAY_TEXT_DOMAIN),
                        ),
                        'instructions' => array(
                            'title' => __('Instructions', WC_COINPAY_TEXT_DOMAIN),
                            'type' => 'textarea',
                            'description' => __('Instructions shown to the customer on the order-received page and in the order email after checkout.', WC_COINPAY_TEXT_DOMAIN),
                            'default' => '',
                            'desc_tip' => true,
                        ),
                    )
                );
            }

            public function admin_options() {
                echo '<h3>' . esc_html__('CoinPay Payment Gateway', WC_COINPAY_TEXT_DOMAIN) . '</h3>';
                echo '<p>' . esc_html__('Settings for the CoinPay payment gateway.', WC_COINPAY_TEXT_DOMAIN) . '</p>';
                echo '<table class="form-table">';
                $this->generate_settings_html();
                echo '</table>';
            }

            public function get_icon() {
                $icon = '<img src="' . esc_url(plugin_dir_url(__FILE__) . 'assets/images/logo.svg') . '" alt="CoinPay" />';
                return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
            }

            public function payment_fields() {
                if ($this->description) {
                    echo wpautop(wptexturize($this->description));
                }
            }

            public function is_available() {
                if (!parent::is_available()) {
                    return false;
                }
                return !empty($this->api_key);
            }

            public function process_payment($order_id) {
                $order = wc_get_order($order_id);
                return array(
                    'result' => 'success',
                    'redirect' => $order->get_checkout_payment_url(true),
                );
            }

            /**
             * Whether the store's active currency is one CoinPay can charge in.
             *
             * CoinPay's create-payment API expects a plain dollar amount with no
             * currency code alongside it - there is no per-request currency
             * parameter. This plugin does not perform FX conversion, so it only
             * supports stores whose active WooCommerce currency is already USD;
             * sending e.g. a EUR total as though it were USD would silently
             * overcharge or undercharge every customer.
             */
            public function is_store_currency_supported() {
                return get_woocommerce_currency() === self::SUPPORTED_CURRENCY;
            }

            /**
             * Create the CoinPay payment and redirect the customer to it.
             *
             * Replaces the old ZarinPal "authority" flow entirely: there is no
             * separate authorization + StartPay-URL step, and the amount is sent
             * as a plain USD number rather than a Rial value multiplied by a
             * currency-unit factor (irt/irhr/irht).
             */
            public function Send_to_CoinPay_Gateway($order_id) {
                $order = wc_get_order($order_id);
                if (!$order) {
                    wc_add_notice(__('Order not found.', WC_COINPAY_TEXT_DOMAIN), 'error');
                    wp_redirect(wc_get_checkout_url());
                    exit;
                }

                if (!$this->is_store_currency_supported()) {
                    wc_add_notice(
                        sprintf(
                            /* translators: %s: the store's active currency code */
                            __('CoinPay cannot process this payment: the store currency (%s) is not USD, and this plugin does not perform currency conversion. Please contact the site administrator.', WC_COINPAY_TEXT_DOMAIN),
                            get_woocommerce_currency()
                        ),
                        'error'
                    );
                    wp_redirect(wc_get_checkout_url());
                    exit;
                }

                $amount = (string) $order->get_total();
                $redirect_url = $order->get_checkout_order_received_url();
                $client_ref_id = 'wc-' . $order_id;
                $description = sprintf(
                    /* translators: %s: order number */
                    __('Order #%s', WC_COINPAY_TEXT_DOMAIN),
                    $order->get_order_number()
                );
                $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
                $payer_identity = $order->get_billing_email();
                $payer_ref = $order->get_customer_id() ? 'wc-user-' . $order->get_customer_id() : '';

                try {
                    $attempt = max(1, (int) $order->get_meta('_coinpay_attempt'));
                    $existing_id = $order->get_meta('_coinpay_transaction_id');
                    if ($existing_id) {
                        $existing = $this->api_client->check_status($existing_id);
                        if ($existing['status'] !== 'expired') {
                            if (!empty($existing['checkout_url']) && !in_array($existing['status'], array('confirmed', 'overpaid'), true)) {
                                wp_redirect($existing['checkout_url']);
                                exit;
                            }
                            wp_redirect($redirect_url);
                            exit;
                        }
                        if ($order->get_meta('_coinpay_expired_invoice_id') !== $existing_id) {
                            $attempt++;
                            $order->update_meta_data('_coinpay_expired_invoice_id', $existing_id);
                        }
                    }
                    $order->update_meta_data('_coinpay_attempt', $attempt);
                    $order->save();
                    $payment = $this->api_client->create_payment(
                        $amount,
                        $redirect_url,
                        $client_ref_id,
                        $payer_identity,
                        $name,
                        $description,
                        '',
                        $payer_ref,
                        'woocommerce-' . $order_id . '-' . $attempt
                    );

                    $order->update_meta_data('_coinpay_transaction_id', $payment['transaction_id']);
                    $order->save();
                    $order->add_order_note(sprintf(
                        /* translators: %s: CoinPay transaction id */
                        __('Customer was redirected to CoinPay. Transaction ID: %s', WC_COINPAY_TEXT_DOMAIN),
                        $payment['transaction_id']
                    ));

                    wp_redirect($payment['url']);
                    exit;
                } catch (Exception $e) {
                    wc_add_notice(__('Error connecting to CoinPay: ', WC_COINPAY_TEXT_DOMAIN) . $e->getMessage(), 'error');
                    wp_redirect(wc_get_checkout_url());
                    exit;
                }
            }

            /**
             * Register the REST route CoinPay's webhook posts to.
             *
             * A REST route is used (rather than the older `woocommerce_api_*`
             * query-var style) so the raw, unparsed request body can be read
             * exactly as CoinPay signed it - required for HMAC verification.
             * `permission_callback` is intentionally public: authentication
             * happens inside handle_webhook() via the HMAC/legacy secret check,
             * not via WordPress capabilities (CoinPay's server has none).
             */
            public function register_webhook_route() {
                register_rest_route(self::WEBHOOK_NAMESPACE, self::WEBHOOK_ROUTE, array(
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => array($this, 'handle_webhook'),
                    'permission_callback' => '__return_true',
                ));
            }

            /**
             * Handle an incoming CoinPay webhook delivery.
             *
             * This is the ONLY code path in this plugin that ever marks an order
             * paid. The browser redirect-back (see thankyou_page()) never does,
             * because blockchain confirmation is asynchronous and the browser
             * returning does not mean the payment has actually confirmed.
             */
            public function handle_webhook(WP_REST_Request $request) {
                $raw_body = $request->get_body();

                $signature = $request->get_header('coinpay-signature');
                $delivery_id = $request->get_header('coinpay-delivery');
                if (!CoinPay_Webhook_Verifier::verify($raw_body, $delivery_id, $this->webhook_secret, $signature)) {
                    return new WP_REST_Response(array(
                        'status' => 'error',
                        'message' => 'Invalid or missing webhook signature.',
                    ), 401);
                }

                $payload = json_decode($raw_body, true);
                if (!is_array($payload)) {
                    return new WP_REST_Response(array(
                        'status' => 'error',
                        'message' => 'Invalid JSON payload.',
                    ), 400);
                }

                $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
                $transaction_id = isset($data['id']) ? sanitize_text_field((string) $data['id']) : '';
                $status = isset($data['status']) ? sanitize_text_field((string) $data['status']) : '';
                $event_type = isset($payload['type']) ? sanitize_text_field((string) $payload['type']) : '';
                $order_ref = isset($data['order_id']) ? sanitize_text_field((string) $data['order_id']) : '';

                try {
                    $event_time = isset($payload['created_at']) ? (new DateTimeImmutable($payload['created_at']))->format('U.u') : '';
                } catch (Exception $e) {
                    $event_time = '';
                }
                if (empty($transaction_id) || $event_type !== 'invoice.' . $status || $event_time === '') {
                    return new WP_REST_Response(array(
                        'status' => 'error',
                        'message' => 'Invalid invoice event.',
                    ), 400);
                }

                $order = $this->find_order_by_transaction_id($transaction_id);
                if (!$order) {
                    return new WP_REST_Response(array(
                        'status' => 'error',
                        'message' => 'No order found for this transaction_id.',
                    ), 404);
                }
                if ($order_ref !== 'wc-' . $order->get_id()) {
                    return new WP_REST_Response(array('status' => 'error', 'message' => 'Order reference mismatch.'), 409);
                }
                $delivery_key = '_coinpay_delivery_' . substr(hash('sha256', $delivery_id), 0, 32);
                if ($order->get_meta($delivery_key)) {
                    return new WP_REST_Response(array('status' => 'ok'), 200);
                }
                $last_event_time = (string) $order->get_meta('_coinpay_last_event_time');
                if ($last_event_time !== '' && strcmp($event_time, $last_event_time) < 0) {
                    return new WP_REST_Response(array('status' => 'ok'), 200);
                }

                if ('confirmed' === $status || 'overpaid' === $status) {
                    if (!$order->is_paid()) {
                        $order->payment_complete($transaction_id);
                        $order->add_order_note(sprintf(
                            /* translators: %s: CoinPay transaction id */
                            __('Payment confirmed via CoinPay webhook. Transaction ID: %s', WC_COINPAY_TEXT_DOMAIN),
                            $transaction_id
                        ));
                        $order->save();
                    }
                } elseif ('expired' === $status) {
                    if (!$order->is_paid()) {
                        $order->update_status('failed');
                    }
                } elseif ('pending' === $status && $order->is_paid()) {
                    $order->update_status('on-hold', __('CoinPay payment confirmation was reversed after a chain reorganisation.', WC_COINPAY_TEXT_DOMAIN));
                } else {
                    $order->add_order_note(sprintf(
                        /* translators: 1: webhook status value, 2: CoinPay transaction id */
                        __('CoinPay webhook received with status "%1$s" for transaction %2$s.', WC_COINPAY_TEXT_DOMAIN),
                        $status,
                        $transaction_id
                    ));
                }

                $order->update_meta_data($delivery_key, '1');
                $order->update_meta_data('_coinpay_last_event_time', $event_time);
                $order->save();

                return new WP_REST_Response(array('status' => 'ok'), 200);
            }

            /**
             * @return WC_Order|false
             */
            private function find_order_by_transaction_id($transaction_id) {
                $orders = wc_get_orders(array(
                    'limit' => 1,
                    'meta_key' => '_coinpay_transaction_id',
                    'meta_value' => $transaction_id,
                ));

                return !empty($orders) ? $orders[0] : false;
            }

            /**
             * The order-received ("thank you") page CoinPay redirects the customer
             * back to. This must never trust query parameters to decide whether the
             * order is paid - it only reflects the order's real, database-backed
             * status, and the webhook (handle_webhook()) is what actually updates
             * that status.
             */
            public function thankyou_page($order_id) {
                $order = wc_get_order($order_id);
                if ($order && !$order->is_paid()) {
                    echo wpautop(wptexturize(__('Your payment has been sent to CoinPay and is awaiting blockchain confirmation. Your order status will update automatically once it confirms - this can take a few minutes depending on network conditions. There is no need to submit payment again.', WC_COINPAY_TEXT_DOMAIN)));
                }
                if ($this->instructions) {
                    echo wpautop(wptexturize($this->instructions));
                }
            }

            public function email_instructions($order, $sent_to_admin, $plain_text = false) {
                if ($order->get_payment_method() !== $this->id || $sent_to_admin) {
                    return;
                }
                if ($this->instructions) {
                    echo wpautop(wptexturize($this->instructions)) . PHP_EOL;
                }
            }

            public function get_transaction_url($order) {
                $transaction_id = $order->get_meta('_coinpay_transaction_id');
                if ($transaction_id) {
                    return add_query_arg(array(
                        'action' => 'coinpay_transaction_info',
                        'transaction_id' => $transaction_id,
                        'order_id' => $order->get_id(),
                        '_wpnonce' => wp_create_nonce('coinpay_info_' . $order->get_id()),
                    ), admin_url('admin-ajax.php'));
                }
                return '';
            }

            public function add_staging_notice_to_admin_bar($wp_admin_bar) {
                if (!current_user_can('manage_options')) {
                    return;
                }
                $message = sprintf(
                    /* translators: %s: link to the CoinPay settings page */
                    __('CoinPay staging mode is active. No real payments will be processed. To change this, go to the gateway settings <a href="%s">here</a>.', WC_COINPAY_TEXT_DOMAIN),
                    esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=wc_coinpay'))
                );
                echo '<div class="notice notice-warning is-dismissible">';
                echo '<p>' . wp_kses_post($message) . '</p>';
                echo '</div>';
            }

            public function admin_notice_missing_api_key() {
                if (empty($this->api_key) && 'yes' === $this->get_option('enabled')) {
                    echo '<div class="notice notice-error is-dismissible">';
                    echo '<p>' . esc_html__('The CoinPay API key is empty. Please set it in the gateway settings.', WC_COINPAY_TEXT_DOMAIN) . '</p>';
                    echo '</div>';
                }
            }

            public function admin_notice_unsupported_currency() {
                if ('yes' === $this->get_option('enabled') && !$this->is_store_currency_supported()) {
                    echo '<div class="notice notice-error is-dismissible">';
                    echo '<p>' . sprintf(
                        /* translators: %s: the store's active currency code */
                        esc_html__('CoinPay is enabled, but your store currency (%s) is not USD. CoinPay charges in US dollars and this plugin does not convert currencies, so payments will be blocked until the store currency is changed to USD.', WC_COINPAY_TEXT_DOMAIN),
                        esc_html(get_woocommerce_currency())
                    ) . '</p>';
                    echo '</div>';
                }
            }
        }
    }
}
add_action('plugins_loaded', 'Load_CoinPay_Gateway', 11);

add_action('wp_ajax_coinpay_transaction_info', 'coinpay_display_transaction_info');
function coinpay_display_transaction_info() {
    function gregorian_to_jalali($g_y, $g_m, $g_d) {
        $g_days_in_month = [31,28,31,30,31,30,31,31,30,31,30,31];
        $j_days_in_month = [31,31,31,31,31,31,30,30,30,30,30,29];
        $gy = $g_y - 1600;
        $gm = $g_m - 1;
        $gd = $g_d - 1;
        $g_day_no = 365 * $gy + floor(($gy + 3) / 4) - floor(($gy + 99) / 100) + floor(($gy + 399) / 400);
        for ($i = 0; $i < $gm; ++$i)
            $g_day_no += $g_days_in_month[$i];
        if ($gm > 1 && (($gy % 4 == 0 && $gy % 100 != 0) || ($gy % 400 == 0)))
            $g_day_no++;
        $g_day_no += $gd;
        $j_day_no = $g_day_no - 79;
        $j_np = floor($j_day_no / 12053);
        $j_day_no = $j_day_no % 12053;
        $jy = 979 + 33 * $j_np + 4 * floor($j_day_no / 1461);
        $j_day_no %= 1461;
        if ($j_day_no >= 366) {
            $jy += floor(($j_day_no - 366) / 365);
            $j_day_no = ($j_day_no - 366) % 365;
        }
        for ($i = 0; $i < 11 && $j_day_no >= $j_days_in_month[$i]; ++$i)
            $j_day_no -= $j_days_in_month[$i];
        $jm = $i + 1;
        $jd = $j_day_no + 1;
        return [$jy, $jm, $jd];
    }
    function format_jalali_date($date_str) {
        if (empty($date_str)) {
            return '-';
        }
        $date = new DateTime($date_str);
        $g_y = (int)$date->format('Y');
        $g_m = (int)$date->format('m');
        $g_d = (int)$date->format('d');
        list($j_y, $j_m, $j_d) = gregorian_to_jalali($g_y, $g_m, $g_d);
        return sprintf('%04d/%02d/%02d %02d:%02d:%02d', $j_y, $j_m, $j_d, $date->format('H'), $date->format('i'), $date->format('s'));
    }
    $transaction_id = isset($_GET['transaction_id']) ? sanitize_text_field($_GET['transaction_id']) : '';
    $order_id = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;
    if (!current_user_can('manage_woocommerce') || empty($transaction_id) || empty($order_id)) {
        wp_die(__('You do not have permission to view this information.', WC_COINPAY_TEXT_DOMAIN));
    }
    if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'coinpay_info_' . $order_id)) {
        wp_die(__('You do not have permission to view this information.', WC_COINPAY_TEXT_DOMAIN));
    }
    $order = wc_get_order($order_id);
    if (!$order) {
        wp_die(__('Order not found.', WC_COINPAY_TEXT_DOMAIN));
    }
    $settings = get_option('woocommerce_WC_COINPAY_settings');
    $api_key = isset($settings['api_key']) ? $settings['api_key'] : '';
    $staging = (isset($settings['staging']) && $settings['staging'] === 'yes');
    if (empty($api_key)) {
        echo '<p style="color:red; text-align:center;">' . esc_html__('You must set your CoinPay API key in the gateway settings to use this feature.', WC_COINPAY_TEXT_DOMAIN) . '</p>';
        exit;
    }
    $coinpay = new CoinPay_Api_Client($api_key, $staging, isset($settings['api_base_url']) ? $settings['api_base_url'] : '');
    try {
        $stored_transaction_id = $order->get_meta('_coinpay_transaction_id');
        if (empty($stored_transaction_id)) {
            wp_die(__('No CoinPay transaction was found for this order.', WC_COINPAY_TEXT_DOMAIN));
        }
        $status = $coinpay->check_status($stored_transaction_id);
        echo '<style>
            .transaction-container {
                font-family: Tahoma, Arial, sans-serif;
                margin: 20px auto;
                max-width: 800px;
                padding: 20px;
                background-color: #f9f9f9;
                box-shadow: 0 0 10px rgba(0,0,0,0.1);
                border-radius: 8px;
            }
            .transaction-title {
                text-align: center;
                margin-bottom: 20px;
                color: #333;
                font-size: 24px;
                border-bottom: 2px solid #ddd;
                padding-bottom: 10px;
            }
            .transaction-table {
                width: 100%;
                border-collapse: collapse;
            }
            .transaction-table th, .transaction-table td {
                padding: 12px;
                border: 1px solid #ddd;
                text-align: left;
            }
            .transaction-table th {
                background-color: #f2f2f2;
                width: 30%;
                font-weight: bold;
            }
            .transaction-table tr:nth-child(even) td {
                background-color: #f5f5f5;
            }
            </style>';
        echo '<div class="transaction-container">';
        echo '<h2 class="transaction-title">' . esc_html__('Transaction Information', WC_COINPAY_TEXT_DOMAIN) . '</h2>';
        echo '<table class="transaction-table">';
        function render_row($title, $value) {
            echo '<tr>';
            echo '<th>' . $title . '</th>';
            echo '<td>' . $value . '</td>';
            echo '</tr>';
        }
        render_row(__('Transaction ID', WC_COINPAY_TEXT_DOMAIN), esc_html($status['transaction_id']));
        render_row(__('Status', WC_COINPAY_TEXT_DOMAIN), esc_html($status['status']));
        render_row(__('Amount (USD)', WC_COINPAY_TEXT_DOMAIN), esc_html($status['amount']));
        render_row(__('Network', WC_COINPAY_TEXT_DOMAIN), esc_html($status['network'] ?: '-'));
        render_row(__('Transaction Hash', WC_COINPAY_TEXT_DOMAIN), esc_html($status['transaction_hash'] ?: '-'));
        render_row(__('Reason', WC_COINPAY_TEXT_DOMAIN), esc_html($status['reason'] ?: '-'));
        $order_date = $order->get_date_created();
        if ($order_date) {
            render_row(__('Order Created (Jalali)', WC_COINPAY_TEXT_DOMAIN), esc_html(format_jalali_date($order_date->date('Y-m-d H:i:s'))));
        }
        echo '</table>';
        echo '</div>';
    } catch (Exception $e) {
        echo '<p>' . esc_html__('Error retrieving transaction information: ', WC_COINPAY_TEXT_DOMAIN) . esc_html($e->getMessage()) . '</p>';
    }
    exit;
}

add_action('wp_ajax_coinpay_manual_verify', 'coinpay_manual_verify_transaction');
function coinpay_manual_verify_transaction() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(__('You do not have permission to perform this action.', WC_COINPAY_TEXT_DOMAIN));
    }
    $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
    if (!$order_id) {
        wp_die(__('Order not found.', WC_COINPAY_TEXT_DOMAIN));
    }
    check_ajax_referer('coinpay_verify_' . $order_id);
    $order = wc_get_order($order_id);
    if (!$order) {
        wp_die(__('Order not found.', WC_COINPAY_TEXT_DOMAIN));
    }
    $settings = get_option('woocommerce_WC_COINPAY_settings');
    $api_key = isset($settings['api_key']) ? $settings['api_key'] : '';
    $staging = (isset($settings['staging']) && $settings['staging'] === 'yes');
    if (empty($api_key)) {
        echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('You must set your CoinPay API key in the gateway settings to use this feature.', WC_COINPAY_TEXT_DOMAIN) . '</p></div>';
        wp_die();
    }
    $coinpay = new CoinPay_Api_Client($api_key, $staging, isset($settings['api_base_url']) ? $settings['api_base_url'] : '');
    $transaction_id = $order->get_meta('_coinpay_transaction_id');
    if (empty($transaction_id)) {
        wp_die(__('No CoinPay transaction was found for this order.', WC_COINPAY_TEXT_DOMAIN));
    }
    try {
        $status = $coinpay->check_status($transaction_id);
        if ('confirmed' === $status['status'] || 'overpaid' === $status['status']) {
            if (!$order->is_paid()) {
                $order->payment_complete($status['transaction_id']);
            }
            $order->add_order_note(sprintf(
                /* translators: %s: CoinPay transaction id */
                __('Payment confirmed via manual check. Transaction ID: %s', WC_COINPAY_TEXT_DOMAIN),
                $status['transaction_id']
            ));
            $message = sprintf(
                /* translators: %s: CoinPay transaction id */
                __('Payment confirmed. Transaction ID: %s', WC_COINPAY_TEXT_DOMAIN),
                $status['transaction_id']
            );
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
        } elseif ('pending' === $status['status']) {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__('The transaction is still pending confirmation.', WC_COINPAY_TEXT_DOMAIN) . '</p></div>';
        } else {
            $message = sprintf(
                /* translators: 1: status value, 2: failure reason */
                __('Transaction status: %1$s. Reason: %2$s', WC_COINPAY_TEXT_DOMAIN),
                $status['status'],
                $status['reason'] ?: '-'
            );
            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    } catch (Exception $e) {
        echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('Error: ', WC_COINPAY_TEXT_DOMAIN) . esc_html($e->getMessage()) . '</p></div>';
    }
    wp_die();
}

add_action('woocommerce_admin_order_data_after_order_details', 'coinpay_manual_verify_button');
function coinpay_manual_verify_button($order) {
    if ($order->get_payment_method() !== 'WC_COINPAY') {
        return;
    }
    $order_id = $order->get_id();
    ?>
    <p style="margin-top:20px;">
        <a href="#" id="coinpay-manual-verify-btn" class="button button-primary" style="margin-top:20px;">
            <?php esc_html_e('Re-check Transaction Status', WC_COINPAY_TEXT_DOMAIN); ?>
        </a>
    </p>
    <div id="coinpay-manual-verify-result"></div>
    <script type="text/javascript">
        jQuery(document).ready(function($) {
            $('#coinpay-manual-verify-btn').on('click', function(e) {
                e.preventDefault();
                var btn = $(this);
                btn.prop('disabled', true);
                $('#coinpay-manual-verify-result').html('<div class="notice notice-info is-dismissible"><p><?php echo esc_js(__('Checking transaction...', WC_COINPAY_TEXT_DOMAIN)); ?></p></div>');
                $.post(ajaxurl, { action: 'coinpay_manual_verify', order_id: <?php echo intval($order_id); ?>, _ajax_nonce: '<?php echo esc_js(wp_create_nonce('coinpay_verify_' . $order_id)); ?>' }, function(response) {
                    $('#coinpay-manual-verify-result').html(response);
                    btn.prop('disabled', false);
                });
            });
        });
    </script>
    <?php
}
