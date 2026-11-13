<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WordPress personal data exporter and eraser for ShipEdit claim data.
 */
final class Privacy
{
    public static function init(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [self::class, 'register_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [self::class, 'register_eraser']);
    }

    /**
     * @param array<string, array<string, mixed>> $exporters
     * @return array<string, array<string, mixed>>
     */
    public static function register_exporter(array $exporters): array
    {
        $exporters['shipedit-claims'] = [
            'exporter_friendly_name' => __('ShipEdit Claims', 'shipedit'),
            'callback' => [self::class, 'export'],
        ];
        return $exporters;
    }

    /**
     * Registered privacy callbacks (exporter + eraser). Used by tests to assert
     * both hooks point at real callable methods.
     *
     * @return array{exporter: callable, eraser: callable}
     */
    public static function registered_callbacks(): array
    {
        return [
            'exporter' => [self::class, 'export'],
            'eraser' => [self::class, 'erase'],
        ];
    }

    /**
     * True when both WordPress privacy callbacks are callable.
     */
    public static function registered_callbacks_are_callable(): bool
    {
        foreach (self::registered_callbacks() as $callback) {
            if (!is_callable($callback)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $erasers
     * @return array<string, array<string, mixed>>
     */
    public static function register_eraser(array $erasers): array
    {
        $erasers['shipedit-claims'] = [
            'eraser_friendly_name' => __('ShipEdit Claims', 'shipedit'),
            'callback' => [self::class, 'erase'],
        ];
        return $erasers;
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, done: bool}
     */
    public static function export(string $email_address, int $page = 1): array
    {
        $email_address = sanitize_email($email_address);
        $data = [];
        $done = true;

        if ($email_address === '' || !Api::is_configured()) {
            return ['data' => $data, 'done' => $done];
        }

        $result = Api::post('/api/woo/claims/export-buyer', ['email' => $email_address]);
        if (is_wp_error($result)) {
            return ['data' => $data, 'done' => $done];
        }

        $export = isset($result['export']) && is_array($result['export']) ? $result['export'] : [];
        $claims = isset($export['claims']) && is_array($export['claims']) ? $export['claims'] : [];
        foreach ($claims as $claim) {
            if (!is_array($claim)) {
                continue;
            }
            $item = [
                'group_id' => 'shipedit-claims',
                'group_label' => __('ShipEdit Claims', 'shipedit'),
                'item_id' => 'shipedit-claim-' . (isset($claim['id']) ? (string) $claim['id'] : wp_generate_uuid4()),
                'data' => [],
            ];
            $map = [
                'public_id' => __('Claim code', 'shipedit'),
                'order_number' => __('Order number', 'shipedit'),
                'shopify_order_id' => __('Order ID', 'shipedit'),
                'customer_email' => __('Customer email', 'shipedit'),
                'customer_name' => __('Customer name', 'shipedit'),
                'status' => __('Status', 'shipedit'),
                'damage_type' => __('Damage type', 'shipedit'),
                'description' => __('Description', 'shipedit'),
                'created_at' => __('Created', 'shipedit'),
                'updated_at' => __('Updated', 'shipedit'),
            ];
            foreach ($map as $key => $label) {
                if (!isset($claim[$key]) || $claim[$key] === null || $claim[$key] === '') {
                    continue;
                }
                $item['data'][] = [
                    'name' => $label,
                    'value' => (string) $claim[$key],
                ];
            }
            if ($item['data']) {
                $data[] = $item;
            }
        }

        return ['data' => $data, 'done' => $done];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
     */
    public static function erase(string $email_address, int $page = 1): array
    {
        $email_address = sanitize_email($email_address);
        $response = [
            'items_removed' => false,
            'items_retained' => false,
            'messages' => [],
            'done' => true,
        ];

        if ($email_address === '' || !Api::is_configured()) {
            return $response;
        }

        $result = Api::post('/api/woo/claims/erase-buyer', ['email' => $email_address]);
        if (is_wp_error($result)) {
            $response['items_retained'] = true;
            $response['messages'][] = $result->get_error_message();
            return $response;
        }

        $deleted = isset($result['claimsDeleted']) ? (int) $result['claimsDeleted'] : 0;
        if ($deleted > 0) {
            $response['items_removed'] = true;
            $response['messages'][] = sprintf(
                /* translators: %d: number of claims erased */
                _n(
                    'Erased %d ShipEdit damage claim.',
                    'Erased %d ShipEdit damage claims.',
                    $deleted,
                    'shipedit'
                ),
                $deleted
            );
        } else {
            $response['messages'][] = __('No ShipEdit claims found for this email.', 'shipedit');
        }

        return $response;
    }
}
