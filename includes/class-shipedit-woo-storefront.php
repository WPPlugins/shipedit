<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

final class Storefront
{
    /** @var bool Prevents duplicate panels when classic thankyou + block inject both run. */
    private static $panelPrinted = false;

    public static function init(): void
    {
        add_action('woocommerce_thankyou', [self::class, 'render_thankyou'], 20);
        add_action('woocommerce_view_order', [self::class, 'render_view_order'], 20);
        // Block Order Confirmation templates often omit Additional Information, so
        // woocommerce_thankyou never runs. Inject after a standard confirmation block.
        add_filter('render_block', [self::class, 'inject_after_order_confirmation_block'], 20, 2);
        add_action('wp_enqueue_scripts', [self::class, 'maybe_enqueue']);
    }

    public static function maybe_enqueue(): void
    {
        $on_view_order = function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order');
        if (!is_order_received_page() && !$on_view_order) {
            return;
        }
        $settings = Settings::get();
        if ($settings['api_base_url'] === '' || $settings['integration_key'] === '') {
            return;
        }
        wp_enqueue_style(
            'shipedit-woo',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit.css',
            [],
            SHIPEDIT_WOO_VERSION
        );
        wp_enqueue_script(
            'shipedit-woo-busy',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-busy.js',
            [],
            SHIPEDIT_WOO_VERSION,
            true
        );
        wp_enqueue_script(
            'shipedit-woo',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit.js',
            ['shipedit-woo-busy'],
            SHIPEDIT_WOO_VERSION,
            true
        );
    }

    public static function render_thankyou($order_id): void
    {
        self::render_panel((int) $order_id);
    }

    public static function render_view_order($order_id): void
    {
        self::render_panel((int) $order_id);
    }

    /**
     * @param string               $block_content
     * @param array<string, mixed> $block
     */
    public static function inject_after_order_confirmation_block($block_content, $block): string
    {
        $name = is_array($block) ? (string) ($block['blockName'] ?? '') : '';
        // Summary is present on the default block Order Confirmation template.
        if ($name !== 'woocommerce/order-confirmation-summary') {
            return $block_content;
        }
        $order_id = absint(get_query_var('order-received'));
        if ($order_id <= 0) {
            return $block_content;
        }
        ob_start();
        self::render_panel($order_id);
        $panel = ob_get_clean();
        if ($panel === '') {
            return $block_content;
        }
        return $block_content . $panel;
    }

    private static function render_panel(int $order_id): void
    {
        if (self::$panelPrinted || $order_id <= 0) {
            return;
        }
        $settings = Settings::get();
        if ($settings['api_base_url'] === '' || $settings['integration_key'] === '') {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }
        // Never emit the order key (or panel) unless the visitor may see this order.
        if (!self::visitor_can_view_order($order)) {
            return;
        }
        $order_key = $order->get_order_key();
        $config = [
            'apiBaseUrl' => untrailingslashit($settings['api_base_url']),
            'integrationKey' => $settings['integration_key'],
            'orderId' => (string) $order_id,
            'orderKey' => $order_key,
            'orderName' => $order->get_order_number(),
        ];
        self::$panelPrinted = true;
        echo '<div id="shipedit-root" class="shipedit-root" data-shipedit="' . esc_attr(wp_json_encode($config)) . '"></div>';
    }

    /**
     * Mirror Woo order-received / view-order access so the panel is not shown (and the
     * order key is never printed) for unauthorized visitors, including sequential
     * /checkout/order-received/<id>/ probes on block themes.
     */
    private static function visitor_can_view_order(\WC_Order $order): bool
    {
        $order_id = (int) $order->get_id();

        // My Account -> View order: same capability Woo uses for that endpoint.
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order')) {
            return current_user_can('view_order', $order_id);
        }

        $key_ok = self::request_has_matching_order_key($order);
        $user_id = (int) get_current_user_id();
        $owns = $user_id > 0 && (int) $order->get_customer_id() === $user_id;

        if (!$key_ok && !$owns) {
            return false;
        }

        $customer_id = (int) $order->get_customer_id();
        if ($customer_id > 0) {
            /**
             * Same filter as Woo classic / block order-received for known shoppers.
             *
             * @param bool $verify_known_shoppers If verification is required.
             * @since WooCommerce 8.4.0
             */
            $verify_known = (bool) apply_filters('woocommerce_order_received_verify_known_shoppers', true);
            if ($verify_known && !$owns) {
                return false;
            }
            return true;
        }

        // Guest orders: require a matching key, and do not render while Woo's email gate applies.
        if (!$key_ok) {
            return false;
        }
        return !self::guest_email_verification_required($order);
    }

    private static function request_has_matching_order_key(\WC_Order $order): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bearer-style order key; compared with hash_equals.
        if (empty($_GET['key']) || !is_string($_GET['key'])) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return hash_equals($order->get_order_key(), wc_clean(wp_unslash($_GET['key'])));
    }

    /**
     * True when Woo would withhold guest order details pending email verification.
     * Prefer Woo's public helper when present; otherwise apply the same filter.
     */
    private static function guest_email_verification_required(\WC_Order $order): bool
    {
        $order_id = (int) $order->get_id();
        $supplied_email = null;

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Same POST path Woo uses for verify-email.
        if (!empty($_POST['email']) && !empty($_POST['check_submission'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $nonce = wp_unslash($_POST['check_submission']);
            if (is_string($nonce) && wp_verify_nonce($nonce, 'wc_verify_email')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $supplied_email = sanitize_email(wp_unslash((string) $_POST['email']));
            }
        }

        $users_class = '\\Automattic\\WooCommerce\\Internal\\Utilities\\Users';
        if (class_exists($users_class) && is_callable([$users_class, 'should_user_verify_order_email'])) {
            return (bool) $users_class::should_user_verify_order_email($order_id, $supplied_email, 'order-received');
        }

        // Woo 8.0-8.3: Users::should_user_verify_order_email is missing. Mirror the
        // safe core of Woo's rule (grace period + session email match) so a guest with
        // a valid order key is not blocked forever; still honor the same filter.
        $required = true;
        $billing_email = (string) $order->get_billing_email();
        if ($billing_email === '') {
            $required = false;
        } else {
            $grace = (int) apply_filters(
                'woocommerce_order_email_verification_grace_period',
                10 * MINUTE_IN_SECONDS,
                $order,
                'order-received'
            );
            $created = $order->get_date_created();
            if (is_a($created, '\WC_DateTime') && (time() - $created->getTimestamp()) <= $grace) {
                $required = false;
            } else {
                $session_email = '';
                if (function_exists('WC') && WC() && isset(WC()->session) && is_object(WC()->session)) {
                    $customer = WC()->session->get('customer');
                    if (is_array($customer) && !empty($customer['email'])) {
                        $session_email = (string) $customer['email'];
                    }
                }
                $session_match = $session_email !== '' && strcasecmp($session_email, $billing_email) === 0;
                $supplied_match = is_string($supplied_email) && $supplied_email !== ''
                    && strcasecmp($supplied_email, $billing_email) === 0;
                if ($session_match || $supplied_match) {
                    $required = false;
                }
            }
        }

        /**
         * Same filter Woo uses when deciding guest email verification on order-received.
         *
         * @param bool      $required Whether verification is required.
         * @param \WC_Order $order    Order.
         * @param string    $context  Context.
         */
        return (bool) apply_filters('woocommerce_order_email_verification_required', $required, $order, 'order-received');
    }
}
