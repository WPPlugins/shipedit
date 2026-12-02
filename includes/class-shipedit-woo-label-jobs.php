<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Label print history for WooCommerce > ShipEdit Labels.
 *
 * No PDFs are stored. Each job is a small record of the label items so the
 * browser can build the PDF again. Jobs live in one option (autoload off, so it
 * never loads on normal page views); the newest MAX_JOBS are kept and older ones
 * are pruned on every save. Removed by uninstall.php.
 */
final class Label_Jobs
{
    public const OPTION = 'shipedit_woo_label_jobs';
    public const MAX_JOBS = 50;
    public const MAX_ITEMS = 200;
    public const MAX_COPIES = 500;
    public const MAX_ITEMS_JSON_BYTES = 90000;
    public const PRESETS = ['2.25x1.25', '2x1', 'dymo-30334', 'avery-5160'];
    public const SYMBOLOGIES = ['code128', 'upca', 'ean13'];

    public static function init(): void
    {
        add_action('wp_ajax_shipedit_labels_job_save', [self::class, 'ajax_save']);
        add_action('wp_ajax_shipedit_labels_jobs', [self::class, 'ajax_list']);
        add_action('wp_ajax_shipedit_labels_job', [self::class, 'ajax_get']);
        add_action('wp_ajax_shipedit_labels_job_refresh', [self::class, 'ajax_refresh']);
    }

    private static function text($value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $t = trim((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $value));
        if ($t === '') {
            return null;
        }
        return function_exists('mb_substr') ? mb_substr($t, 0, $max) : substr($t, 0, $max);
    }

    /**
     * Validate and trim a client payload.
     *
     * @param mixed $raw Decoded JSON.
     * @return array<string, mixed>
     * @throws \InvalidArgumentException With a message that is safe to show.
     */
    public static function normalize($raw): array
    {
        $o = is_array($raw) ? $raw : [];
        $preset = isset($o['preset']) && is_string($o['preset']) ? $o['preset'] : '';
        if (!in_array($preset, self::PRESETS, true)) {
            throw new \InvalidArgumentException('Unknown label size.');
        }
        $items_raw = isset($o['items']) && is_array($o['items']) ? array_values($o['items']) : [];
        if (count($items_raw) === 0) {
            throw new \InvalidArgumentException('Add at least one label item.');
        }
        if (count($items_raw) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('A saved print job can hold up to ' . self::MAX_ITEMS . ' items.');
        }
        $items = [];
        foreach ($items_raw as $entry) {
            $it = is_array($entry) ? $entry : [];
            $barcode = self::text($it['barcode'] ?? null, 64);
            $title = self::text($it['title'] ?? null, 200);
            $symbology = isset($it['symbology']) && is_string($it['symbology']) && in_array($it['symbology'], self::SYMBOLOGIES, true)
                ? $it['symbology'] : null;
            $qty = isset($it['qty']) && is_numeric($it['qty']) ? (int) floor((float) $it['qty']) : 0;
            if ($barcode === null || $title === null || $symbology === null || $qty < 1) {
                throw new \InvalidArgumentException('A label item is not valid.');
            }
            $items[] = [
                'variantId' => self::text($it['variantId'] ?? null, 40),
                'barcode' => $barcode,
                'symbology' => $symbology,
                'title' => $title,
                'variant' => self::text($it['variant'] ?? null, 200),
                'sku' => self::text($it['sku'] ?? null, 64) ?? $barcode,
                'price' => self::text($it['price'] ?? null, 32),
                'qty' => min($qty, self::MAX_COPIES),
            ];
        }
        if (strlen((string) wp_json_encode($items)) > self::MAX_ITEMS_JSON_BYTES) {
            throw new \InvalidArgumentException('This print job is too large to save.');
        }
        $kind = isset($o['sourceKind']) && in_array($o['sourceKind'], ['order', 'mixed'], true) ? $o['sourceKind'] : 'manual';
        $start = isset($o['startPosition']) && is_numeric($o['startPosition']) ? (int) floor((float) $o['startPosition']) : 0;
        return [
            'sourceKind' => $kind,
            'sourceName' => self::text($o['sourceName'] ?? null, 120),
            'sourceId' => self::text($o['sourceId'] ?? null, 120),
            'preset' => $preset,
            'barcodeSource' => isset($o['barcodeSource']) && $o['barcodeSource'] === 'gtin' ? 'gtin' : 'sku',
            'showPrice' => isset($o['showPrice']) && $o['showPrice'] === true,
            'startPosition' => $preset === 'avery-5160' && $start >= 1 && $start <= 30 ? $start : null,
            'items' => $items,
        ];
    }

    /** @return array<int, array<string, mixed>> Newest first. */
    public static function all(): array
    {
        $jobs = get_option(self::OPTION, []);
        return is_array($jobs) ? array_values($jobs) : [];
    }

    /**
     * Save a job and keep only the newest MAX_JOBS.
     *
     * @param array<string, mixed> $input Output of normalize().
     * @return array<string, mixed> The saved job summary.
     */
    public static function save(array $input, ?string $now = null): array
    {
        $count = 0;
        foreach ($input['items'] as $item) {
            $count += (int) $item['qty'];
        }
        $job = $input + [
            'id' => wp_generate_uuid4(),
            'createdAt' => $now ?? gmdate('Y-m-d H:i:s'),
            'itemCount' => count($input['items']),
            'labelCount' => $count,
        ];
        $jobs = self::all();
        array_unshift($jobs, $job);
        $jobs = array_slice($jobs, 0, self::MAX_JOBS);
        // autoload = false: this option is only read on the Labels page.
        update_option(self::OPTION, $jobs, false);
        return self::summary($job);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public static function summary(array $job): array
    {
        unset($job['items']);
        return $job;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $job) {
            if (isset($job['id']) && $job['id'] === $id) {
                return $job;
            }
        }
        return null;
    }

    public static function erase_all(): void
    {
        delete_option(self::OPTION);
    }

    private static function guard(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You do not have permission to do this.', 'shipedit')], 403);
        }
        if (!check_ajax_referer(Labels_Admin::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => __('Your session expired. Reload the page.', 'shipedit')], 403);
        }
        Labels_Admin::require_enabled();
    }

    public static function ajax_save(): void
    {
        self::guard();
        $raw = isset($_POST['job']) ? wp_unslash($_POST['job']) : '';
        if (!is_string($raw) || strlen($raw) > 200000) {
            wp_send_json_error(['message' => __('Invalid print job.', 'shipedit'), 'code' => 'invalid_job'], 400);
        }
        try {
            $input = self::normalize(json_decode($raw, true));
        } catch (\InvalidArgumentException $e) {
            wp_send_json_error(['message' => $e->getMessage(), 'code' => 'invalid_job'], 400);
        }
        wp_send_json_success(['job' => self::save($input)]);
    }

    public static function ajax_list(): void
    {
        self::guard();
        wp_send_json_success(['jobs' => array_map([self::class, 'summary'], self::all())]);
    }

    private static function requested_job(): array
    {
        $id = isset($_GET['id']) ? sanitize_text_field(wp_unslash($_GET['id'])) : '';
        $job = $id !== '' ? self::find($id) : null;
        if (!$job) {
            wp_send_json_error(['message' => __('Print job not found.', 'shipedit'), 'code' => 'job_not_found'], 404);
        }
        return $job;
    }

    public static function ajax_get(): void
    {
        self::guard();
        wp_send_json_success(['job' => self::requested_job()]);
    }

    /** Current titles, prices and barcodes for each saved item (null when the product is gone). */
    public static function ajax_refresh(): void
    {
        self::guard();
        $job = self::requested_job();
        $currency = get_woocommerce_currency();
        $rows = [];
        foreach ($job['items'] as $item) {
            $id = isset($item['variantId']) ? absint($item['variantId']) : 0;
            $product = $id > 0 ? wc_get_product($id) : false;
            $rows[] = $product ? Labels_Admin::product_row($product, 1, (string) $product->get_price(), $currency) : null;
        }
        wp_send_json_success(['job' => $job, 'rows' => $rows]);
    }
}
