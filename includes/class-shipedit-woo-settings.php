<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

final class Settings
{
    public const OPTION_KEY = 'shipedit_woo_settings';

    public const COMPANY_LOGIN_URL = 'https://shipeditapp.com/company/login';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu']);
        add_action('admin_init', [self::class, 'register_settings']);
        // options.php defaults to manage_options; match the menu capability so shop managers can save.
        add_filter('option_page_capability_shipedit_woo', [self::class, 'option_page_capability']);
        add_filter(
            'plugin_action_links_' . plugin_basename(SHIPEDIT_WOO_PLUGIN_FILE),
            [self::class, 'plugin_action_links']
        );
    }

    /**
     * @param array<string, string> $links
     * @return array<string, string>
     */
    public static function plugin_action_links(array $links): array
    {
        $extra = [
            'settings' => '<a href="' . esc_url(admin_url('admin.php?page=shipedit-woo')) . '">' . esc_html__('Settings', 'shipedit') . '</a>',
            'claims' => '<a href="' . esc_url(admin_url('admin.php?page=shipedit-woo-claims')) . '">' . esc_html__('Claims', 'shipedit') . '</a>',
            'get_started' => '<a href="' . esc_url(self::COMPANY_LOGIN_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Get started', 'shipedit') . '</a>',
        ];
        return array_merge($extra, $links);
    }

    public static function option_page_capability(): string
    {
        return 'manage_woocommerce';
    }

    public static function get(): array
    {
        $defaults = [
            'api_base_url' => '',
            'integration_key' => '',
        ];
        $stored = get_option(self::OPTION_KEY, []);
        if (!is_array($stored)) {
            $stored = [];
        }
        return array_merge($defaults, $stored);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            'woocommerce',
            'ShipEdit',
            'ShipEdit',
            'manage_woocommerce',
            'shipedit-woo',
            [self::class, 'render_page']
        );
    }

    public static function register_settings(): void
    {
        register_setting('shipedit_woo', self::OPTION_KEY, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'default' => [],
        ]);
    }

    public static function sanitize($input): array
    {
        // Drop entitlement cache keyed to the previous connection before overwrite.
        if (class_exists(Api::class)) {
            Api::clear_entitlement_cache();
            Api::clear_barcode_labels_cache();
        }
        $input = is_array($input) ? $input : [];
        return [
            'api_base_url' => isset($input['api_base_url'])
                ? esc_url_raw(untrailingslashit(trim((string) $input['api_base_url'])))
                : '',
            'integration_key' => isset($input['integration_key'])
                ? sanitize_text_field(trim((string) $input['integration_key']))
                : '',
        ];
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $settings = self::get();
        $configured = $settings['api_base_url'] !== '' && $settings['integration_key'] !== '';
        ?>
        <div class="wrap">
            <h1>ShipEdit</h1>
            <?php
            // WooCommerce submenu (not Settings): show the options.php "Settings saved." notice once.
            settings_errors();
            ?>
            <p>Connect this store to your ShipEdit company. Create the company and connect WooCommerce in the ShipEdit company admin, then paste the values here.</p>
            <?php if (!$configured) : ?>
                <p>
                    <a
                        class="button button-primary"
                        href="<?php echo esc_url(self::COMPANY_LOGIN_URL); ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                    >Create your ShipEdit account</a>
                </p>
            <?php else : ?>
                <p>
                    <a
                        href="<?php echo esc_url(self::COMPANY_LOGIN_URL); ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                    >Open ShipEdit company admin</a>
                </p>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields('shipedit_woo'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="shipedit_api_base_url">API base URL</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[api_base_url]"
                                id="shipedit_api_base_url"
                                type="url"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['api_base_url']); ?>"
                                placeholder="https://shipeditapp.com"
                            />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="shipedit_integration_key">Integration key</label></th>
                        <td>
                            <input
                                name="<?php echo esc_attr(self::OPTION_KEY); ?>[integration_key]"
                                id="shipedit_integration_key"
                                type="text"
                                class="regular-text"
                                value="<?php echo esc_attr($settings['integration_key']); ?>"
                                autocomplete="off"
                            />
                            <p class="description">Store identifier from ShipEdit company admin. It appears in storefront page source and is not a secret.</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Save settings'); ?>
            </form>
            <p>Customers see change-address / cancel on the <strong>order received</strong> page and <strong>My Account > View order</strong>, while the edit window is open and the order is unfulfilled.</p>
            <p>After an order is fulfilled, logged-in customers can use <strong>Report damage</strong> on My Account > View order. Merchants manage claims under <a href="<?php echo esc_url(admin_url('admin.php?page=shipedit-woo-claims')); ?>">WooCommerce > ShipEdit Claims</a>. The integration key stays on the server for claims admin calls and is never exposed in that browser UI.</p>
        </div>
        <?php
    }
}
