<?php
/**
 * Plugin Name: ShipEdit
 * Plugin URI: https://shipeditapp.com
 * Description: Let customers change shipping address or cancel unfulfilled orders within your ShipEdit edit window, file damage claims after fulfillment (thank-you and My Account order pages), and print free barcode labels.
 * Version: 0.3.1
 * Author: CNR Consulting Services, Inc.
 * Author URI: https://cnrcode.com
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.2
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: shipedit
 *
 * Copyright (C) 2026 CNR Consulting Services, Inc.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SHIPEDIT_WOO_VERSION', '0.3.1');
define('SHIPEDIT_WOO_PLUGIN_FILE', __FILE__);
define('SHIPEDIT_WOO_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SHIPEDIT_WOO_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-settings.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-api.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-storefront.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-claims-admin.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-claims-order.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-claims-storefront.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-privacy.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-label-jobs.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-label-nudge.php';
require_once SHIPEDIT_WOO_PLUGIN_DIR . 'includes/class-shipedit-woo-labels.php';

add_action('plugins_loaded', static function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    \ShipEdit\WooCommerce\Settings::init();
    \ShipEdit\WooCommerce\Storefront::init();
    \ShipEdit\WooCommerce\Claims_Admin::init();
    \ShipEdit\WooCommerce\Claims_Order::init();
    \ShipEdit\WooCommerce\Claims_Storefront::init();
    \ShipEdit\WooCommerce\Privacy::init();
    \ShipEdit\WooCommerce\Labels_Admin::init();
});

add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            SHIPEDIT_WOO_PLUGIN_FILE,
            true
        );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            SHIPEDIT_WOO_PLUGIN_FILE,
            true
        );
    }
});
