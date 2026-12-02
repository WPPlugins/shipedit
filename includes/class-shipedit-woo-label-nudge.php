<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Per-store print nudge for WooCommerce > ShipEdit Labels: shift in mm and a
 * scale, applied to every print and reprint. One option (autoload off).
 * Removed by uninstall.php.
 */
final class Label_Nudge
{
    public const OPTION = 'shipedit_woo_label_nudge';
    public const MM_LIMIT = 5.0;
    public const SCALE_MIN = 0.9;
    public const SCALE_MAX = 1.1;

    public static function init(): void
    {
        add_action('wp_ajax_shipedit_labels_nudge_save', [self::class, 'ajax_save']);
    }

    /** @return array{xMm: float, yMm: float, scale: float} */
    public static function defaults(): array
    {
        return ['xMm' => 0.0, 'yMm' => 0.0, 'scale' => 1.0];
    }

    /**
     * Validate a client value. Out of range numbers are rejected, not clamped.
     *
     * @param mixed $raw Decoded JSON.
     * @return array{xMm: float, yMm: float, scale: float}
     * @throws \InvalidArgumentException With a message that is safe to show.
     */
    public static function normalize($raw): array
    {
        $o = is_array($raw) ? $raw : [];
        foreach (['xMm', 'yMm', 'scale'] as $k) {
            if (!isset($o[$k]) || !is_numeric($o[$k])) {
                throw new \InvalidArgumentException('Enter numbers for the offset and the scale.');
            }
        }
        $x = (float) $o['xMm'];
        $y = (float) $o['yMm'];
        $scale = (float) $o['scale'];
        if (abs($x) > self::MM_LIMIT || abs($y) > self::MM_LIMIT) {
            throw new \InvalidArgumentException('Offset must be from -5 to 5 mm.');
        }
        if ($scale < self::SCALE_MIN || $scale > self::SCALE_MAX) {
            throw new \InvalidArgumentException('Scale must be from 0.9 to 1.1.');
        }
        return ['xMm' => round($x, 1), 'yMm' => round($y, 1), 'scale' => round($scale, 2)];
    }

    /** Saved nudge, or the default when none is saved or the value is damaged. */
    public static function get(): array
    {
        try {
            return self::normalize(get_option(self::OPTION, []));
        } catch (\InvalidArgumentException $e) {
            return self::defaults();
        }
    }

    public static function save(array $nudge): void
    {
        update_option(self::OPTION, $nudge, false);
    }

    public static function erase(): void
    {
        delete_option(self::OPTION);
    }

    public static function ajax_save(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You do not have permission to do this.', 'shipedit')], 403);
        }
        if (!check_ajax_referer(Labels_Admin::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => __('Your session expired. Reload the page.', 'shipedit')], 403);
        }
        Labels_Admin::require_enabled();
        $raw = isset($_POST['nudge']) ? wp_unslash($_POST['nudge']) : '';
        try {
            $nudge = self::normalize(is_string($raw) ? json_decode($raw, true) : null);
        } catch (\InvalidArgumentException $e) {
            wp_send_json_error(['message' => $e->getMessage(), 'code' => 'invalid_nudge'], 400);
        }
        self::save($nudge);
        wp_send_json_success(['nudge' => $nudge]);
    }
}
