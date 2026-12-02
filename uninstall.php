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
delete_option('shipedit_woo_label_jobs');
delete_option('shipedit_woo_label_nudge');
