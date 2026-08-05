<?php
/**
 * PHPUnit bootstrap.
 *
 * Only the WordPress-independent pieces of this plugin (currently just
 * CoinPay_Webhook_Verifier) can be unit tested here, since there is no
 * WordPress/WooCommerce install available in this workspace to load the
 * rest of the plugin against. ABSPATH is defined so the `if (!defined(
 * 'ABSPATH')) exit;` guard at the top of includes/*.php doesn't short
 * circuit the require below.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

require_once dirname(__DIR__) . '/includes/class-coinpay-webhook-verifier.php';
