<?php
/**
 * Uninstall ShipEdit for WooCommerce.
 *
 * @package ShipEdit
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('shipedit_woo_settings');
