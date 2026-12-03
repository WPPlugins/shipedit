<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce > ShipEdit Labels: free barcode labels for products, variations,
 * and order line items. The Worker flag BARCODE_LABELS_ENABLED must be on
 * (see Api::barcode_labels_enabled). Data is read from WooCommerce over
 * admin-ajax as JSON; the PDF is built in the browser by the bundled
 * @cnr/labels file (assets/vendor/cnr-labels.browser.min.js).
 */
final class Labels_Admin
{
    public const PAGE_SLUG = 'shipedit-woo-labels';
    public const NONCE_ACTION = 'shipedit_labels';
    public const SEARCH_LIMIT = 30;
    public const SEARCH_PAGE_SIZE = 25;
    public const SEARCH_FETCH_CAP = 200;
    public const MAX_ORDER_LINES = 250;

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 61);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_shipedit_labels_search', [self::class, 'ajax_search']);
        add_action('wp_ajax_shipedit_labels_order', [self::class, 'ajax_order']);
        Label_Jobs::init();
        Label_Nudge::init();
    }

    public static function enabled(): bool
    {
        return Api::barcode_labels_enabled();
    }

    /**
     * Refuse an AJAX request when the Worker flag is off (or hidden by default).
     */
    public static function require_enabled(): void
    {
        if (self::enabled()) {
            return;
        }
        wp_send_json_error([
            'message' => __('Barcode labels are not available.', 'shipedit'),
            'code' => 'feature_disabled',
        ], 403);
    }

    public static function register_menu(): void
    {
        if (!self::enabled()) {
            return;
        }
        add_submenu_page(
            'woocommerce',
            __('ShipEdit Labels', 'shipedit'),
            __('ShipEdit Labels', 'shipedit'),
            'manage_woocommerce',
            self::PAGE_SLUG,
            [self::class, 'render_page']
        );
    }

    public static function enqueue(string $hook): void
    {
        if ($hook !== 'woocommerce_page_' . self::PAGE_SLUG) {
            return;
        }
        if (!self::enabled()) {
            return;
        }
        wp_enqueue_style(
            'shipedit-woo-labels-admin',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-labels-admin.css',
            [],
            SHIPEDIT_WOO_VERSION
        );
        wp_enqueue_script(
            'shipedit-cnr-labels',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/vendor/cnr-labels.browser.min.js',
            [],
            SHIPEDIT_WOO_VERSION,
            true
        );
        wp_enqueue_script(
            'shipedit-labels-core',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-labels-core.js',
            [],
            SHIPEDIT_WOO_VERSION,
            true
        );
        wp_enqueue_script(
            'shipedit-woo-labels-admin',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-labels-admin.js',
            ['shipedit-cnr-labels', 'shipedit-labels-core'],
            SHIPEDIT_WOO_VERSION,
            true
        );
        wp_localize_script('shipedit-woo-labels-admin', 'ShipEditLabelsConfig', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
            'currency' => get_woocommerce_currency(),
            'nudge' => Label_Nudge::get(),
        ]);
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to view this page.', 'shipedit'));
        }
        if (!self::enabled()) {
            wp_die(esc_html__('Barcode labels are not available.', 'shipedit'));
        }
        ?>
        <div class="wrap shipedit-labels-wrap">
            <h1><?php esc_html_e('ShipEdit Labels', 'shipedit'); ?></h1>
            <p class="description">
                <?php esc_html_e('Free barcode labels for your products, or one label per item in an order. The PDF is made in your browser.', 'shipedit'); ?>
            </p>

            <div class="shipedit-labels-card">
                <fieldset class="shipedit-labels-mode">
                    <label><input type="radio" name="shipedit-labels-mode" value="search" checked /> <?php esc_html_e('Search products', 'shipedit'); ?></label>
                    <label><input type="radio" name="shipedit-labels-mode" value="order" /> <?php esc_html_e('Load an order', 'shipedit'); ?></label>
                </fieldset>
                <form id="shipedit-labels-search-form" class="shipedit-labels-inline">
                    <input type="search" id="shipedit-labels-q" class="regular-text" placeholder="<?php esc_attr_e('Product name or SKU', 'shipedit'); ?>" />
                    <button type="submit" class="button"><?php esc_html_e('Search', 'shipedit'); ?></button>
                </form>
                <form id="shipedit-labels-order-form" class="shipedit-labels-inline" hidden>
                    <input type="text" id="shipedit-labels-order-ref" class="regular-text" placeholder="<?php esc_attr_e('Order number, like 1234', 'shipedit'); ?>" />
                    <button type="submit" class="button"><?php esc_html_e('Load items', 'shipedit'); ?></button>
                </form>
                <table class="widefat striped shipedit-labels-results"><tbody id="shipedit-labels-results"></tbody></table>
                <p class="se-labels-pager shipedit-labels-inline" id="shipedit-labels-pager" hidden>
                    <button type="button" class="button" id="shipedit-labels-prev" hidden><?php esc_html_e('Previous', 'shipedit'); ?></button>
                    <button type="button" class="button" id="shipedit-labels-next" hidden><?php esc_html_e('Next', 'shipedit'); ?></button>
                </p>
                <p id="shipedit-labels-status" class="description" role="status"></p>
            </div>

            <div class="shipedit-labels-card">
                <h2><?php esc_html_e('Labels to print', 'shipedit'); ?>
                    <button type="button" class="button-link" id="shipedit-labels-clear"><?php esc_html_e('Clear all', 'shipedit'); ?></button></h2>
                <table class="widefat striped">
                    <thead><tr>
                        <th><?php esc_html_e('Product', 'shipedit'); ?></th>
                        <th><?php esc_html_e('SKU', 'shipedit'); ?></th>
                        <th><?php esc_html_e('GTIN / UPC / EAN', 'shipedit'); ?></th>
                        <th><?php esc_html_e('Labels', 'shipedit'); ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody id="shipedit-labels-rows"></tbody>
                </table>
                <p><span id="shipedit-labels-total" class="description"></span></p>
            </div>

            <div class="shipedit-labels-card">
                <h2><?php esc_html_e('Print options', 'shipedit'); ?></h2>
                <div class="se-labels-print-fields">
                    <label class="se-labels-field" for="shipedit-labels-preset"><?php esc_html_e('Label size', 'shipedit'); ?>
                        <select id="shipedit-labels-preset"></select>
                    </label>
                    <label class="se-labels-field se-labels-field-start" id="shipedit-labels-start-row" for="shipedit-labels-start" hidden><?php esc_html_e('Start at label (1-30)', 'shipedit'); ?>
                        <input type="number" id="shipedit-labels-start" min="1" max="30" value="1" />
                    </label>
                    <label class="se-labels-field" for="shipedit-labels-source"><?php esc_html_e('Barcode', 'shipedit'); ?>
                        <select id="shipedit-labels-source">
                            <option value="sku"><?php esc_html_e('SKU as Code 128', 'shipedit'); ?></option>
                            <option value="gtin"><?php esc_html_e('GTIN / UPC / EAN field (falls back to SKU)', 'shipedit'); ?></option>
                        </select>
                    </label>
                    <label class="se-labels-price"><input type="checkbox" id="shipedit-labels-show-price" /> <?php esc_html_e('Show price', 'shipedit'); ?></label>
                </div>
                <details class="se-labels-nudge" id="shipedit-labels-nudge">
                    <summary><?php esc_html_e('Position adjustment', 'shipedit'); ?> <span id="shipedit-labels-nudge-summary" class="se-labels-nudge-summary-text"></span></summary>
                    <p class="description se-labels-nudge-help"><?php esc_html_e('Nudge the print if it lands off the label. Saved for this store and used on every print.', 'shipedit'); ?></p>
                    <div class="se-labels-nudge-row">
                        <label><?php esc_html_e('Shift right (mm)', 'shipedit'); ?>
                            <input type="number" id="shipedit-labels-nudge-x" min="-5" max="5" step="0.1" value="0" />
                        </label>
                        <label><?php esc_html_e('Shift down (mm)', 'shipedit'); ?>
                            <input type="number" id="shipedit-labels-nudge-y" min="-5" max="5" step="0.1" value="0" />
                        </label>
                        <label><?php esc_html_e('Scale', 'shipedit'); ?>
                            <input type="number" id="shipedit-labels-nudge-scale" min="0.9" max="1.1" step="0.01" value="1" />
                        </label>
                        <button type="button" class="button se-labels-nudge-reset" id="shipedit-labels-nudge-reset"><?php esc_html_e('Reset', 'shipedit'); ?></button>
                    </div>
                    <p id="shipedit-labels-nudge-range" class="description se-labels-nudge-range"></p>
                    <p id="shipedit-labels-nudge-status" class="description se-labels-nudge-status" role="status"></p>
                </details>
                <ul id="shipedit-labels-notices" class="shipedit-labels-notices"></ul>
                <div id="shipedit-labels-error" class="notice notice-error inline" hidden><p></p></div>
                <p>
                    <button type="button" class="button button-primary" id="shipedit-labels-download"><?php esc_html_e('Download PDF', 'shipedit'); ?></button>
                    <button type="button" class="button" id="shipedit-labels-open"><?php esc_html_e('Open PDF', 'shipedit'); ?></button>
                    <button type="button" class="button" id="shipedit-labels-test-page"><?php esc_html_e('Print test page', 'shipedit'); ?></button>
                </p>
                <ul id="shipedit-labels-tips" class="shipedit-labels-tips"></ul>
                <p class="description"><?php esc_html_e('Test on plain paper first and scan a label before printing a full roll.', 'shipedit'); ?></p>
            </div>

            <div class="shipedit-labels-card">
                <h2><?php esc_html_e('History', 'shipedit'); ?></h2>
                <p class="description"><?php esc_html_e('Your last 50 print jobs. A small record of each job is kept, not the PDF, and the file is built again in your browser.', 'shipedit'); ?></p>
                <table class="widefat striped">
                    <thead><tr>
                        <th><?php esc_html_e('Date', 'shipedit'); ?></th>
                        <th><?php esc_html_e('Source', 'shipedit'); ?></th>
                        <th><?php esc_html_e('Size', 'shipedit'); ?></th>
                        <th><?php esc_html_e('Labels', 'shipedit'); ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody id="shipedit-labels-history"><tr><td colspan="5" class="description"><?php esc_html_e('No print jobs yet.', 'shipedit'); ?></td></tr></tbody>
                </table>
                <p id="shipedit-labels-history-status" class="description" role="status"></p>
            </div>
        </div>
        <?php
    }

    private static function guard(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You do not have permission to do this.', 'shipedit')], 403);
        }
        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => __('Your session expired. Reload the page.', 'shipedit')], 403);
        }
        self::require_enabled();
    }

    /**
     * GTIN from WooCommerce core (get_global_unique_id, 9.2+). Older WooCommerce
     * only has the _global_unique_id meta; reading that meta on newer versions
     * logs doing_it_wrong, so it is the fallback for old versions only.
     */
    private static function own_gtin($product): string
    {
        if (method_exists($product, 'get_global_unique_id')) {
            return trim((string) $product->get_global_unique_id());
        }
        return trim((string) $product->get_meta('_global_unique_id', true));
    }

    /** GTIN of a product; a variation with none of its own uses the parent product's. */
    public static function product_gtin($product): string
    {
        if (!$product) {
            return '';
        }
        $gtin = self::own_gtin($product);
        if ($gtin === '' && $product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent) {
                $gtin = self::own_gtin($parent);
            }
        }
        return $gtin;
    }

    /**
     * One label row in the same shape the Shopify page uses.
     *
     * @param \WC_Product $product
     * @return array<string, mixed>
     */
    public static function product_row($product, int $quantity, string $price, string $currency): array
    {
        $title = $product->get_name();
        $variant = '';
        $sku = (string) $product->get_sku();
        $gtin = self::product_gtin($product);
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent) {
                $title = $parent->get_name();
                if ($sku === '') {
                    $sku = (string) $parent->get_sku();
                }
            }
            $variant = wc_get_formatted_variation($product, true, false, false);
        }
        return [
            'variantId' => (string) $product->get_id(),
            'productId' => (string) ($product->get_parent_id() ?: $product->get_id()),
            'title' => wp_strip_all_tags((string) $title),
            'variantTitle' => $variant !== '' ? wp_strip_all_tags((string) $variant) : null,
            'sku' => $sku !== '' ? $sku : null,
            'barcode' => $gtin !== '' ? $gtin : null,
            'price' => $price !== '' ? $price : null,
            'currency' => $currency,
            'quantity' => max(0, $quantity),
        ];
    }

    /** 1-based page from a request value. */
    public static function search_page_number($raw): int
    {
        $page = (int) $raw;
        return $page < 1 ? 1 : $page;
    }

    /**
     * Slice unique search rows into a page. hasNextPage is true when more
     * collected rows exist, or when the caller already knows more products remain.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{rows: array<int, array<string, mixed>>, page: int, hasPrevPage: bool, hasNextPage: bool}
     */
    public static function paginate_rows(array $rows, int $page, int $per_page, bool $maybe_more = false): array
    {
        $page = self::search_page_number($page);
        $per_page = max(1, $per_page);
        $offset = ($page - 1) * $per_page;
        $slice = array_values(array_slice($rows, $offset, $per_page));
        return [
            'rows' => $slice,
            'page' => $page,
            'hasPrevPage' => $page > 1,
            'hasNextPage' => ($offset + $per_page < count($rows)) || ($maybe_more && count($slice) === $per_page),
        ];
    }

    /**
     * Expand product ids to unique printable rows (variations, not parents).
     *
     * @param array<int, mixed> $ids
     * @return array<int, array<string, mixed>>
     */
    public static function rows_from_product_ids(array $ids, string $currency): array
    {
        $rows = [];
        foreach (array_filter(array_map('absint', $ids)) as $id) {
            $product = wc_get_product($id);
            if (!$product) {
                continue;
            }
            if ($product->is_type('variable')) {
                // Print variations, not the parent.
                foreach (array_slice($product->get_children(), 0, self::SEARCH_LIMIT) as $child_id) {
                    $child = wc_get_product($child_id);
                    if ($child) {
                        $rows[] = self::product_row($child, 1, (string) $child->get_price(), $currency);
                    }
                }
                continue;
            }
            if ($product->is_type('grouped') || $product->is_type('external')) {
                continue;
            }
            $rows[] = self::product_row($product, 1, (string) $product->get_price(), $currency);
        }
        // search_products can return a variation and its parent: keep one row per id.
        $unique = [];
        foreach ($rows as $row) {
            $unique[$row['variantId']] = $row;
        }
        return array_values($unique);
    }

    public static function ajax_search(): void
    {
        self::guard();
        $term = isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
        $term = substr(trim($term), 0, 100);
        $page = self::search_page_number(isset($_GET['page']) ? wp_unslash($_GET['page']) : 1);
        $per = self::SEARCH_PAGE_SIZE;
        $need = min(self::SEARCH_FETCH_CAP, $page * $per + 1);
        $currency = get_woocommerce_currency();

        $unique = [];
        $maybe_more = false;
        if ($term === '') {
            $product_page = 1;
            $chunk = $per;
            do {
                $ids = wc_get_products([
                    'limit' => $chunk,
                    'page' => $product_page,
                    'orderby' => 'date',
                    'order' => 'DESC',
                    'return' => 'ids',
                    'status' => ['publish', 'private', 'draft'],
                ]);
                $ids = (array) $ids;
                $got = count($ids);
                foreach (self::rows_from_product_ids($ids, $currency) as $row) {
                    $unique[$row['variantId']] = $row;
                }
                $maybe_more = $got === $chunk;
                $product_page++;
            } while (count($unique) < $need && $maybe_more && (($product_page - 1) * $chunk) < self::SEARCH_FETCH_CAP);
        } else {
            $store = \WC_Data_Store::load('product');
            $id_limit = min(self::SEARCH_FETCH_CAP, max($need, $per));
            $ids = $store->search_products($term, '', true, false, $id_limit);
            $ids = (array) $ids;
            foreach (self::rows_from_product_ids($ids, $currency) as $row) {
                $unique[$row['variantId']] = $row;
            }
            $maybe_more = count($ids) >= $id_limit;
        }

        $paged = self::paginate_rows(array_values($unique), $page, $per, $maybe_more);
        wp_send_json_success([
            'rows' => $paged['rows'],
            'page' => $paged['page'],
            'hasPrevPage' => $paged['hasPrevPage'],
            'hasNextPage' => $paged['hasNextPage'],
            'nextCursor' => null,
        ]);
    }

    /** Order id from "1234" or "#1234"; sequential order number plugins can map it. */
    public static function order_id_from_ref(string $ref): int
    {
        $ref = trim(ltrim(trim($ref), '#'));
        if ($ref === '' || strlen($ref) > 40) {
            return 0;
        }
        $id = (int) apply_filters('woocommerce_shortcode_order_tracking_order_id', $ref);
        return $id > 0 ? $id : absint($ref);
    }

    public static function ajax_order(): void
    {
        self::guard();
        $ref = isset($_GET['ref']) ? sanitize_text_field(wp_unslash($_GET['ref'])) : '';
        $order_id = self::order_id_from_ref($ref);
        $order = $order_id ? wc_get_order($order_id) : false;
        if (!$order || !is_a($order, 'WC_Order')) {
            wp_send_json_error(['message' => __('Order not found. Check the order number.', 'shipedit'), 'code' => 'order_not_found'], 404);
        }
        $currency = $order->get_currency();
        $rows = [];
        $removed = 0;
        $count = 0;
        foreach ($order->get_items() as $item_id => $item) {
            if (++$count > self::MAX_ORDER_LINES) {
                break;
            }
            if (!is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }
            $qty = (int) $item->get_quantity() - abs((int) $order->get_qty_refunded_for_item($item_id));
            if ($qty <= 0) {
                $removed++;
                continue;
            }
            $unit = wc_format_decimal($order->get_item_total($item, false, false), wc_get_price_decimals());
            $product = $item->get_product();
            if ($product) {
                $rows[] = self::product_row($product, $qty, (string) $unit, $currency);
            } else {
                // Product was deleted: still print a label from the line item.
                $rows[] = [
                    'variantId' => null,
                    'productId' => null,
                    'title' => wp_strip_all_tags($item->get_name()),
                    'variantTitle' => null,
                    'sku' => null,
                    'barcode' => null,
                    'price' => (string) $unit,
                    'currency' => $currency,
                    'quantity' => $qty,
                ];
            }
        }
        wp_send_json_success([
            'order' => [
                'orderId' => (string) $order->get_id(),
                'name' => '#' . $order->get_order_number(),
                'rows' => $rows,
                'barcodesIncluded' => true,
                'removedLines' => $removed,
            ],
        ]);
    }
}
