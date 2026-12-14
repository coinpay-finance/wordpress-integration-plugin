<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Verifies the signed invoice events sent by the CoinPay Go API. */
class CoinPay_Webhook_Verifier {
    const TOLERANCE_SECONDS = 300;

    /**
     * The signature covers "<unix timestamp>.<raw JSON body>". The delivery ID
     * is required separately for replay detection by the caller.
     */
    public static function verify($raw_body, $delivery_id, $secret, $header, $now = null) {
        if (!is_string($raw_body) || !is_string($delivery_id) || $delivery_id === '' ||
            !is_string($secret) || strlen($secret) < 32 || !is_string($header)) {
            return false;
        }
        $parts = explode(',', $header);
        $timestamp = null;
        $signatures = array();
        foreach ($parts as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) return false;
            if ($pair[0] === 't') $timestamp = $pair[1];
            if ($pair[0] === 'v1') $signatures[] = $pair[1];
        }
        if ($timestamp === null || !$signatures || !ctype_digit($timestamp)) return false;
        $now = $now === null ? time() : $now;
        if (abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) return false;
        $expected = hash_hmac('sha256', $timestamp . '.' . $raw_body, $secret);
        foreach ($signatures as $signature) {
            if (strlen($signature) === 64 && hash_equals($expected, $signature)) return true;
        }
        return false;
    }

    public static function sign($raw_body, $timestamp, $secret) {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $raw_body, $secret);
    }
}
