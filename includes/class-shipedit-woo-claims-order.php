<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ShipEdit claims box on the WooCommerce order edit screen (HPOS + legacy).
 */
final class Claims_Order
{
    public static function init(): void
    {
        add_action('add_meta_boxes', [self::class, 'register_meta_box'], 30);
        add_action('admin_notices', [self::class, 'render_admin_notice']);
        add_action('admin_post_shipedit_order_start_claim', [self::class, 'handle_start_claim']);
    }

    public static function register_meta_box(): void
    {
        $screens = ['shop_order', 'woocommerce_page_wc-orders'];
        foreach ($screens as $screen) {
            add_meta_box(
                'shipedit-woo-claims',
                __('ShipEdit Claims', 'shipedit'),
                [self::class, 'render_meta_box'],
                $screen,
                'side',
                'default'
            );
        }
    }

    /**
     * Show shipedit_msg from Start claim redirects on HPOS and legacy order screens.
     */
    public static function render_admin_notice(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        if (!self::is_order_edit_screen()) {
            return;
        }
        if (empty($_GET['shipedit_msg'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash after redirect.
        $msg = sanitize_text_field(wp_unslash((string) $_GET['shipedit_msg']));
        if ($msg === '') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $type = isset($_GET['shipedit_msg_type'])
            ? sanitize_key(wp_unslash((string) $_GET['shipedit_msg_type']))
            : 'success';
        $class = $type === 'error' ? 'notice-error' : 'notice-success';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }

    private static function is_order_edit_screen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return false;
        }
        if ($screen->id === 'shop_order') {
            return true;
        }
        // HPOS order edit: woocommerce_page_wc-orders with action=edit.
        if ($screen->id === 'woocommerce_page_wc-orders') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $action = isset($_GET['action']) ? sanitize_key(wp_unslash((string) $_GET['action'])) : '';
            return $action === 'edit';
        }
        return false;
    }

    /**
     * @param \WP_Post|\WC_Order $post_or_order
     */
    public static function render_meta_box($post_or_order): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $order = self::resolve_order($post_or_order);
        if (!$order instanceof \WC_Order) {
            echo '<p>' . esc_html__('Order not found.', 'shipedit') . '</p>';
            return;
        }

        if (!Api::is_configured()) {
            echo '<p>' . esc_html__('Connect ShipEdit under WooCommerce > ShipEdit to manage claims.', 'shipedit') . '</p>';
            return;
        }

        $order_id = (string) $order->get_id();
        $list = Api::get('/api/woo/claims/by-order/' . rawurlencode($order_id));
        if (is_wp_error($list)) {
            echo '<p class="shipedit-claims-error">' . esc_html($list->get_error_message()) . '</p>';
            return;
        }

        $claims = isset($list['claims']) && is_array($list['claims']) ? $list['claims'] : [];
        if (!$claims) {
            echo '<p>' . esc_html__('No claims for this order yet.', 'shipedit') . '</p>';
        } else {
            echo '<ul class="shipedit-order-claims">';
            foreach ($claims as $claim) {
                if (!is_array($claim)) {
                    continue;
                }
                $id = isset($claim['id']) ? (string) $claim['id'] : '';
                $code = isset($claim['public_id']) ? (string) $claim['public_id'] : $id;
                $status = isset($claim['status']) ? (string) $claim['status'] : '';
                $url = admin_url('admin.php?page=' . Claims_Admin::PAGE_SLUG . '&claim_id=' . rawurlencode($id));
                echo '<li><a href="' . esc_url($url) . '"><code>' . esc_html($code) . '</code></a>';
                echo ' &middot; ' . esc_html(Claims_Admin::status_label($status)) . '</li>';
            }
            echo '</ul>';
        }

        if (!Api::damage_claims_entitled()) {
            echo '<p class="description">' . esc_html__('Damage claims are not included in this plan.', 'shipedit') . '</p>';
            return;
        }

        $action = admin_url('admin-post.php');
        echo '<form method="post" action="' . esc_url($action) . '" style="margin-top:0.75rem">';
        echo '<input type="hidden" name="action" value="shipedit_order_start_claim" />';
        echo '<input type="hidden" name="order_id" value="' . esc_attr($order_id) . '" />';
        wp_nonce_field('shipedit_order_start_claim_' . $order_id);
        submit_button(__('Start claim', 'shipedit'), 'secondary', 'submit', false);
        echo '</form>';
    }

    public static function handle_start_claim(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Forbidden', 'shipedit'), 403);
        }
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        check_admin_referer('shipedit_order_start_claim_' . $order_id);
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            wp_die(esc_html__('Order not found.', 'shipedit'), 404);
        }

        $back = self::order_edit_url($order_id);
        if (!Api::damage_claims_entitled()) {
            $back = add_query_arg(
                [
                    'shipedit_msg' => __('Damage claims are not included in this plan.', 'shipedit'),
                    'shipedit_msg_type' => 'error',
                ],
                $back
            );
            wp_safe_redirect($back);
            exit;
        }

        $email = (string) $order->get_billing_email();
        $name = trim($order->get_formatted_billing_full_name());
        $body = [
            'orderId' => (string) $order_id,
            'orderNumber' => (string) $order->get_order_number(),
        ];
        if ($email !== '') {
            $body['customerEmail'] = $email;
        }
        if ($name !== '') {
            $body['customerName'] = $name;
        }

        $result = Api::post('/api/woo/claims/invite', $body);
        if (is_wp_error($result)) {
            $back = add_query_arg(
                [
                    'shipedit_msg' => $result->get_error_message(),
                    'shipedit_msg_type' => 'error',
                ],
                $back
            );
            wp_safe_redirect($back);
            exit;
        }

        $claim = isset($result['claim']) && is_array($result['claim']) ? $result['claim'] : [];
        $id = isset($claim['id']) ? (string) $claim['id'] : '';
        if ($id !== '') {
            wp_safe_redirect(
                admin_url('admin.php?page=' . Claims_Admin::PAGE_SLUG . '&claim_id=' . rawurlencode($id))
            );
            exit;
        }
        wp_safe_redirect($back);
        exit;
    }

    /**
     * @param \WP_Post|\WC_Order|mixed $post_or_order
     */
    private static function resolve_order($post_or_order): ?\WC_Order
    {
        if ($post_or_order instanceof \WC_Order) {
            return $post_or_order;
        }
        if ($post_or_order instanceof \WP_Post) {
            $order = wc_get_order($post_or_order->ID);
            return $order instanceof \WC_Order ? $order : null;
        }
        if (isset($_GET['id'])) {
            $order = wc_get_order(absint($_GET['id']));
            return $order instanceof \WC_Order ? $order : null;
        }
        return null;
    }

    private static function order_edit_url(int $order_id): string
    {
        if (function_exists('wc_get_container')) {
            try {
                if (
                    class_exists('\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController')
                    && wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
                ) {
                    return admin_url('admin.php?page=wc-orders&action=edit&id=' . $order_id);
                }
            } catch (\Throwable $e) {
                // Fall through to legacy URL.
            }
        }
        return admin_url('post.php?post=' . $order_id . '&action=edit');
    }
}
