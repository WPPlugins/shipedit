<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Server-to-server client for ShipEdit Worker APIs.
 * Uses the store integration key from options; never prints it to the browser.
 */
final class Api
{
    /**
     * @return array{api_base_url:string,integration_key:string}
     */
    public static function settings(): array
    {
        return Settings::get();
    }

    public static function is_configured(): bool
    {
        $s = self::settings();
        return $s['api_base_url'] !== '' && $s['integration_key'] !== '';
    }

    /**
     * Whether damage claims are entitled for this connected store.
     * Cached briefly in a transient so storefront pages do not hit the worker
     * on every view.
     */
    public static function damage_claims_entitled(): bool
    {
        if (!self::is_configured()) {
            return false;
        }
        $settings = self::settings();
        $cache_key = 'shipedit_woo_dc_' . md5(
            $settings['api_base_url'] . '|' . $settings['integration_key']
        );
        $cached = get_transient($cache_key);
        if ($cached === '1') {
            return true;
        }
        if ($cached === '0') {
            return false;
        }

        $ent = self::get('/api/woo/claims/entitlement');
        $ok = !is_wp_error($ent) && !empty($ent['damageClaims']);
        set_transient($cache_key, $ok ? '1' : '0', 5 * MINUTE_IN_SECONDS);
        return $ok;
    }

    /**
     * Clear the damage-claims entitlement cache (after settings save, etc.).
     */
    public static function clear_entitlement_cache(): void
    {
        $settings = self::settings();
        if ($settings['api_base_url'] === '' && $settings['integration_key'] === '') {
            return;
        }
        delete_transient(
            'shipedit_woo_dc_' . md5(
                $settings['api_base_url'] . '|' . $settings['integration_key']
            )
        );
    }

    /**
     * Cache key for the Worker barcode-labels flag (includes the API base so
     * switching QA/prod does not reuse a stale value).
     */
    public static function barcode_labels_cache_key(): string
    {
        $settings = self::settings();
        return 'shipedit_woo_bl_' . md5(
            $settings['api_base_url'] . '|' . $settings['integration_key']
        );
    }

    public static function clear_barcode_labels_cache(): void
    {
        $settings = self::settings();
        if ($settings['api_base_url'] === '' && $settings['integration_key'] === '') {
            return;
        }
        delete_transient(self::barcode_labels_cache_key());
    }

    /**
     * Whether the ShipEdit Worker currently has barcode labels on.
     *
     * Reads BARCODE_LABELS_ENABLED from GET /api/woo/bootstrap (connected
     * stores only) and caches the result for one hour.
     *
     * - If a cached value exists and the Worker cannot be reached, the cached
     *   value is kept so a brief outage does not hide or show the page.
     * - If the store is not connected, or there is no cache yet and the Worker
     *   cannot be reached, the feature is hidden (prefer hidden).
     */
    public static function barcode_labels_enabled(): bool
    {
        if (!self::is_configured()) {
            return false;
        }
        $cache_key = self::barcode_labels_cache_key();
        $cached = get_transient($cache_key);
        if ($cached === '1') {
            return true;
        }
        if ($cached === '0') {
            return false;
        }

        $data = self::get('/api/woo/bootstrap');
        if (is_wp_error($data) || !is_array($data) || !array_key_exists('barcodeLabelsEnabled', $data)) {
            return false;
        }
        $on = !empty($data['barcodeLabelsEnabled']);
        set_transient($cache_key, $on ? '1' : '0', HOUR_IN_SECONDS);
        return $on;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string|int> $query
     * @return array<string, mixed>|\WP_Error
     */
    public static function request(string $method, string $path, $body = null, array $query = [])
    {
        if (!self::is_configured()) {
            return new \WP_Error(
                'shipedit_not_configured',
                __('ShipEdit is not connected. Add the API base URL and integration key under WooCommerce > ShipEdit.', 'shipedit')
            );
        }

        $settings = self::settings();
        $base = untrailingslashit($settings['api_base_url']);
        $url = $base . '/' . ltrim($path, '/');
        if ($query) {
            $url = add_query_arg($query, $url);
        }

        $args = [
            'method' => strtoupper($method),
            'timeout' => 30,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-ShipEdit-Integration-Key' => $settings['integration_key'],
            ],
        ];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw = (string) wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = [];
        }

        if ($code < 200 || $code >= 300) {
            $message = '';
            if (!empty($data['error']) && is_string($data['error'])) {
                $message = $data['error'];
            } elseif (!empty($data['message']) && is_string($data['message'])) {
                $message = $data['message'];
            } else {
                $message = sprintf(
                    /* translators: %d: HTTP status code */
                    __('ShipEdit request failed (HTTP %d).', 'shipedit'),
                    $code
                );
            }
            $error = new \WP_Error('shipedit_http_error', $message, [
                'status' => $code,
                'body' => $data,
            ]);
            if (!empty($data['code']) && is_string($data['code'])) {
                $error->add_data(['code' => $data['code']], 'shipedit_http_error');
            }
            return $error;
        }

        return $data;
    }

    /**
     * @param array<string, string|int> $query
     * @return array<string, mixed>|\WP_Error
     */
    public static function get(string $path, array $query = [])
    {
        return self::request('GET', $path, null, $query);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|\WP_Error
     */
    public static function post(string $path, $body = null)
    {
        return self::request('POST', $path, $body === null ? [] : $body);
    }
}
