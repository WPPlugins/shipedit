<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Buyer "Report damage" on My Account order view (and order-received when simple).
 * Guest orders: button is not shown (ownership cannot be verified the same way).
 */
final class Claims_Storefront
{
    public static function init(): void
    {
        add_action('woocommerce_view_order', [self::class, 'render_report_damage'], 25);
        add_action('woocommerce_thankyou', [self::class, 'render_report_damage'], 25);
        add_action('wp_enqueue_scripts', [self::class, 'maybe_enqueue']);
        add_action('wp_ajax_shipedit_customer_claim_link', [self::class, 'ajax_claim_link']);
        // Guests: no action registered on nopriv - document skip in readme.
    }

    public static function maybe_enqueue(): void
    {
        $on_view = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order');
        if (!is_order_received_page() && !$on_view) {
            return;
        }
        if (!Api::is_configured() || !is_user_logged_in()) {
            return;
        }
        if (!Api::damage_claims_entitled()) {
            return;
        }
        wp_enqueue_style(
            'shipedit-woo',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit.css',
            [],
            SHIPEDIT_WOO_VERSION
        );
        wp_enqueue_script(
            'shipedit-woo-claims-storefront',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-claims-storefront.js',
            [],
            SHIPEDIT_WOO_VERSION,
            true
        );
        wp_localize_script(
            'shipedit-woo-claims-storefront',
            'shipeditClaimsStorefront',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('shipedit_customer_claim_link'),
                'i18n' => [
                    'working' => __('Opening claim...', 'shipedit'),
                    'error' => __('Could not start a claim. Please try again.', 'shipedit'),
                ],
            ]
        );
    }

    public static function render_report_damage($order_id): void
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0 || !Api::is_configured()) {
            return;
        }
        if (!is_user_logged_in()) {
            // Guest orders: skip. Buyers need a logged-in account so we can
            // verify order ownership server-side before minting a portal link.
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }
        if (!self::customer_owns_order($order)) {
            return;
        }
        // Fulfilled / completed only (matches Woo claimable mapping).
        if (!$order->has_status('completed')) {
            return;
        }
        // Hide when the store plan does not include damage claims (cached briefly).
        if (!Api::damage_claims_entitled()) {
            return;
        }

        echo '<div class="shipedit-claims-report shipedit-root is-visible" data-order-id="' . esc_attr((string) $order_id) . '">';
        echo '<h3>' . esc_html__('Damage claim', 'shipedit') . '</h3>';
        echo '<p>' . esc_html__('If something arrived damaged or incomplete, you can report it here.', 'shipedit') . '</p>';
        echo '<p class="shipedit-actions">';
        echo '<button type="button" class="shipedit-primary shipedit-report-damage" data-order-id="' . esc_attr((string) $order_id) . '">';
        echo esc_html__('Report damage', 'shipedit');
        echo '</button></p>';
        echo '<p class="shipedit-msg" hidden></p>';
        echo '</div>';
    }

    public static function ajax_claim_link(): void
    {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => __('Please sign in to report damage.', 'shipedit')], 403);
        }
        check_ajax_referer('shipedit_customer_claim_link', 'nonce');

        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            wp_send_json_error(['message' => __('Order not found.', 'shipedit')], 404);
        }
        if (!self::customer_owns_order($order)) {
            wp_send_json_error(['message' => __('Order does not belong to this customer.', 'shipedit')], 403);
        }
        if (!$order->has_status('completed')) {
            wp_send_json_error(
                ['message' => __('Claims can be filed once the order is fulfilled.', 'shipedit')],
                400
            );
        }
        if (!Api::damage_claims_entitled()) {
            wp_send_json_error(
                ['message' => __('Damage claims are not included in this plan.', 'shipedit')],
                403
            );
        }

        $email = (string) $order->get_billing_email();
        if ($email === '') {
            wp_send_json_error(['message' => __('Order has no customer email.', 'shipedit')], 400);
        }

        $result = Api::post('/api/woo/claims/customer-claim-link', [
            'orderId' => (string) $order_id,
            'orderNumber' => (string) $order->get_order_number(),
            'customerEmail' => $email,
            'customerName' => trim($order->get_formatted_billing_full_name()),
        ]);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 400);
        }

        $portal = isset($result['portalUrl']) ? (string) $result['portalUrl'] : '';
        if ($portal === '') {
            wp_send_json_error(['message' => __('Claim link was not returned.', 'shipedit')], 500);
        }

        wp_send_json_success([
            'portalUrl' => $portal,
            'reused' => !empty($result['reused']),
            'publicId' => isset($result['publicId']) ? (string) $result['publicId'] : '',
        ]);
    }

    private static function customer_owns_order(\WC_Order $order): bool
    {
        $user_id = (int) get_current_user_id();
        if ($user_id <= 0) {
            return false;
        }
        return (int) $order->get_customer_id() === $user_id;
    }
}
