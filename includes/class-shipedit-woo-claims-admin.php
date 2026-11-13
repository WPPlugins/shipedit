<?php

namespace ShipEdit\WooCommerce;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce admin claims list and detail screens.
 */
final class Claims_Admin
{
    public const PAGE_SLUG = 'shipedit-woo-claims';

    /** @var array<string, string> */
    private static $status_labels = [
        'new' => 'New',
        'under_review' => 'Under review',
        'waiting_on_customer' => 'Waiting on customer',
        'approved' => 'Approved',
        'rejected' => 'Denied',
        'resolved' => 'Resolved',
    ];

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 60);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_shipedit_claims_set_status', [self::class, 'handle_set_status']);
        add_action('admin_post_shipedit_claims_invite', [self::class, 'handle_invite']);
        add_action('admin_post_shipedit_claims_resend', [self::class, 'handle_resend']);
        add_action('admin_post_shipedit_claims_add_note', [self::class, 'handle_add_note']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            'woocommerce',
            __('ShipEdit Claims', 'shipedit'),
            __('ShipEdit Claims', 'shipedit'),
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
        wp_enqueue_style(
            'shipedit-woo-claims-admin',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-claims-admin.css',
            [],
            SHIPEDIT_WOO_VERSION
        );
        wp_enqueue_script(
            'shipedit-woo-claims-admin',
            SHIPEDIT_WOO_PLUGIN_URL . 'assets/shipedit-claims-admin.js',
            [],
            SHIPEDIT_WOO_VERSION,
            true
        );
    }

    public static function status_label(string $status): string
    {
        $key = strtolower($status);
        if (isset(self::$status_labels[$key])) {
            return self::$status_labels[$key];
        }
        $human = str_replace(['_', '-'], ' ', $key);
        return $human !== '' ? ucfirst($human) : '-';
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        echo '<div class="wrap shipedit-claims-wrap">';
        echo '<h1>' . esc_html__('ShipEdit Claims', 'shipedit') . '</h1>';

        if (!Api::is_configured()) {
            echo '<div class="notice notice-warning"><p>';
            echo esc_html__('Connect ShipEdit first: open WooCommerce > ShipEdit and paste the API base URL and integration key.', 'shipedit');
            echo '</p></div></div>';
            return;
        }

        $ent = Api::get('/api/woo/claims/entitlement');
        if (is_wp_error($ent)) {
            echo '<div class="notice notice-error"><p>' . esc_html($ent->get_error_message()) . '</p></div></div>';
            return;
        }

        $damage = !empty($ent['damageClaims']);
        if (!$damage) {
            $notice = isset($ent['upgradeNotice']) && is_string($ent['upgradeNotice'])
                ? $ent['upgradeNotice']
                : __('Damage claims are not included in this plan.', 'shipedit');
            echo '<div class="notice notice-info"><p>' . esc_html($notice) . ' ';
            echo '<a href="' . esc_url(Settings::COMPANY_LOGIN_URL) . '" target="_blank" rel="noopener noreferrer">';
            echo esc_html__('Open ShipEdit billing', 'shipedit');
            echo '</a></p></div>';
        } elseif (!empty($ent['upgradeNotice']) && is_string($ent['upgradeNotice'])) {
            echo '<div class="notice notice-warning"><p>' . esc_html($ent['upgradeNotice']) . '</p></div>';
        }

        self::render_flash();

        $claim_id = isset($_GET['claim_id']) ? sanitize_text_field(wp_unslash((string) $_GET['claim_id'])) : '';
        if ($claim_id !== '') {
            self::render_detail($claim_id, $damage);
        } else {
            self::render_list($damage);
        }
        echo '</div>';
    }

    private static function render_flash(): void
    {
        if (empty($_GET['shipedit_msg'])) {
            return;
        }
        $msg = sanitize_text_field(wp_unslash((string) $_GET['shipedit_msg']));
        $type = isset($_GET['shipedit_msg_type']) ? sanitize_key(wp_unslash((string) $_GET['shipedit_msg_type'])) : 'success';
        $class = $type === 'error' ? 'notice-error' : 'notice-success';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }

    private static function render_list(bool $damage_entitled): void
    {
        $q = isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '';
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $limit = 25;
        $offset = ($paged - 1) * $limit;

        if ($damage_entitled) {
            self::render_invite_form();
        }

        echo '<form method="get" class="shipedit-claims-search">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '" />';
        echo '<p class="search-box">';
        echo '<label class="screen-reader-text" for="shipedit-claims-search-input">' . esc_html__('Search claims', 'shipedit') . '</label>';
        echo '<input type="search" id="shipedit-claims-search-input" name="s" value="' . esc_attr($q) . '" />';
        submit_button(__('Search claims', 'shipedit'), '', '', false);
        echo '</p></form>';

        $list = Api::get('/api/woo/claims', [
            'q' => $q,
            'limit' => $limit,
            'offset' => $offset,
        ]);
        if (is_wp_error($list)) {
            echo '<div class="notice notice-error"><p>' . esc_html($list->get_error_message()) . '</p></div>';
            return;
        }

        $claims = isset($list['claims']) && is_array($list['claims']) ? $list['claims'] : [];
        $total = isset($list['total']) ? (int) $list['total'] : count($claims);

        echo '<table class="widefat striped shipedit-claims-table"><thead><tr>';
        echo '<th>' . esc_html__('Code', 'shipedit') . '</th>';
        echo '<th>' . esc_html__('Order', 'shipedit') . '</th>';
        echo '<th>' . esc_html__('Buyer', 'shipedit') . '</th>';
        echo '<th>' . esc_html__('Status', 'shipedit') . '</th>';
        echo '<th>' . esc_html__('Created', 'shipedit') . '</th>';
        echo '</tr></thead><tbody>';

        if (!$claims) {
            echo '<tr><td colspan="5">' . esc_html__('No claims yet.', 'shipedit') . '</td></tr>';
        } else {
            foreach ($claims as $claim) {
                if (!is_array($claim)) {
                    continue;
                }
                $id = isset($claim['id']) ? (string) $claim['id'] : '';
                $code = isset($claim['public_id']) ? (string) $claim['public_id'] : $id;
                $order = isset($claim['order_number']) && $claim['order_number'] !== null && $claim['order_number'] !== ''
                    ? (string) $claim['order_number']
                    : (isset($claim['shopify_order_id']) ? (string) $claim['shopify_order_id'] : '-');
                $buyer = isset($claim['customer_email']) ? (string) $claim['customer_email'] : '-';
                $status = isset($claim['status']) ? (string) $claim['status'] : '';
                $created = isset($claim['created_at']) ? (string) $claim['created_at'] : '';
                $url = admin_url('admin.php?page=' . self::PAGE_SLUG . '&claim_id=' . rawurlencode($id));
                echo '<tr>';
                echo '<td><a href="' . esc_url($url) . '"><code>' . esc_html($code) . '</code></a></td>';
                echo '<td>' . esc_html($order) . '</td>';
                echo '<td>' . esc_html($buyer) . '</td>';
                echo '<td>' . esc_html(self::status_label($status)) . '</td>';
                echo '<td>' . esc_html($created) . '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table>';

        $pages = (int) ceil(max(1, $total) / $limit);
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo wp_kses_post(
                paginate_links([
                    'base' => add_query_arg('paged', '%#%'),
                    'format' => '',
                    'current' => $paged,
                    'total' => $pages,
                ])
            );
            echo '</div></div>';
        }
    }

    private static function render_invite_form(): void
    {
        $action = admin_url('admin-post.php');
        echo '<div class="card shipedit-claims-invite">';
        echo '<h2>' . esc_html__('Start a claim invite', 'shipedit') . '</h2>';
        echo '<form method="post" action="' . esc_url($action) . '">';
        echo '<input type="hidden" name="action" value="shipedit_claims_invite" />';
        wp_nonce_field('shipedit_claims_invite');
        echo '<p><label for="shipedit-invite-order">' . esc_html__('Order ID or number', 'shipedit') . '</label><br />';
        echo '<input type="text" class="regular-text" id="shipedit-invite-order" name="order_id" required /></p>';
        echo '<p><label for="shipedit-invite-email">' . esc_html__('Customer email (optional)', 'shipedit') . '</label><br />';
        echo '<input type="email" class="regular-text" id="shipedit-invite-email" name="customer_email" /></p>';
        submit_button(__('Send invite', 'shipedit'), 'primary', 'submit', false);
        echo '</form></div>';
    }

    private static function render_detail(string $claim_id, bool $damage_entitled): void
    {
        $back = admin_url('admin.php?page=' . self::PAGE_SLUG);
        echo '<p><a href="' . esc_url($back) . '">&larr; ' . esc_html__('Back to claims', 'shipedit') . '</a></p>';

        $detail = Api::get('/api/woo/claims/' . rawurlencode($claim_id));
        if (is_wp_error($detail)) {
            echo '<div class="notice notice-error"><p>' . esc_html($detail->get_error_message()) . '</p></div>';
            return;
        }

        $claim = isset($detail['claim']) && is_array($detail['claim']) ? $detail['claim'] : [];
        $images = isset($detail['images']) && is_array($detail['images']) ? $detail['images'] : [];
        $timeline = isset($detail['timeline']) && is_array($detail['timeline']) ? $detail['timeline'] : [];
        $history = isset($detail['statusHistory']) && is_array($detail['statusHistory']) ? $detail['statusHistory'] : [];
        $messages = isset($detail['messages']) && is_array($detail['messages']) ? $detail['messages'] : [];

        $code = isset($claim['public_id']) ? (string) $claim['public_id'] : $claim_id;
        $status = isset($claim['status']) ? (string) $claim['status'] : '';
        $order = isset($claim['order_number']) && $claim['order_number'] !== ''
            ? (string) $claim['order_number']
            : (isset($claim['shopify_order_id']) ? (string) $claim['shopify_order_id'] : '-');
        $buyer_name = isset($claim['customer_name']) ? (string) $claim['customer_name'] : '';
        $buyer_email = isset($claim['customer_email']) ? (string) $claim['customer_email'] : '';
        $description = isset($claim['description']) ? (string) $claim['description'] : '';

        echo '<h2>' . esc_html(sprintf(/* translators: %s: claim public code */ __('Claim %s', 'shipedit'), $code)) . '</h2>';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th>' . esc_html__('Status', 'shipedit') . '</th><td>' . esc_html(self::status_label($status)) . '</td></tr>';
        echo '<tr><th>' . esc_html__('Order', 'shipedit') . '</th><td>' . esc_html($order) . '</td></tr>';
        echo '<tr><th>' . esc_html__('Buyer', 'shipedit') . '</th><td>' . esc_html(trim($buyer_name . ' ' . $buyer_email)) . '</td></tr>';
        echo '<tr><th>' . esc_html__('Description', 'shipedit') . '</th><td>' . ($description !== '' ? esc_html($description) : esc_html__('No description yet.', 'shipedit')) . '</td></tr>';
        echo '</table>';

        echo '<h3>' . esc_html__('Photos', 'shipedit') . '</h3>';
        if (!$images) {
            echo '<p>' . esc_html__('No photos yet.', 'shipedit') . '</p>';
        } else {
            echo '<div class="shipedit-claims-photos">';
            foreach ($images as $img) {
                if (!is_array($img)) {
                    continue;
                }
                $href = '';
                if (!empty($img['previewUrl'])) {
                    $href = (string) $img['previewUrl'];
                } elseif (!empty($img['url'])) {
                    $href = (string) $img['url'];
                }
                $src = '';
                if (!empty($img['thumbUrl'])) {
                    $src = (string) $img['thumbUrl'];
                } elseif (!empty($img['previewUrl'])) {
                    $src = (string) $img['previewUrl'];
                } elseif (!empty($img['url'])) {
                    $src = (string) $img['url'];
                }
                if ($href === '' || $src === '') {
                    continue;
                }
                echo '<a href="' . esc_url($href) . '" target="_blank" rel="noopener noreferrer">';
                echo '<img src="' . esc_url($src) . '" alt="' . esc_attr__('Claim photo', 'shipedit') . '" width="72" height="72" />';
                echo '</a>';
            }
            echo '</div>';
        }

        $action = admin_url('admin-post.php');
        echo '<h3>' . esc_html__('Change status', 'shipedit') . '</h3>';
        echo '<form method="post" action="' . esc_url($action) . '" class="shipedit-claims-status-form">';
        echo '<input type="hidden" name="action" value="shipedit_claims_set_status" />';
        echo '<input type="hidden" name="claim_id" value="' . esc_attr($claim_id) . '" />';
        wp_nonce_field('shipedit_claims_set_status_' . $claim_id);
        echo '<select name="status" id="shipedit-claim-status" data-current-status="' . esc_attr($status) . '">';
        foreach (self::$status_labels as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($status, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select> ';
        submit_button(
            __('Update status', 'shipedit'),
            'primary',
            'submit',
            false,
            [
                'id' => 'shipedit-claim-status-save',
                'disabled' => 'disabled',
            ]
        );
        echo '</form>';

        echo '<h3>' . esc_html__('Buyer portal link', 'shipedit') . '</h3>';
        $link = Api::post('/api/woo/claims/' . rawurlencode($claim_id) . '/link', []);
        $portal_url = (!is_wp_error($link) && !empty($link['portalUrl'])) ? (string) $link['portalUrl'] : '';
        if ($portal_url !== '') {
            echo '<p class="shipedit-claims-portal-row">';
            echo '<code class="shipedit-claims-portal-url" id="shipedit-portal-url">' . esc_html($portal_url) . '</code> ';
            echo '<button type="button" class="button shipedit-copy-portal" data-url="' . esc_attr($portal_url) . '">' . esc_html__('Copy link', 'shipedit') . '</button> ';
            echo '<a class="button" href="' . esc_url($portal_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Open portal', 'shipedit') . '</a>';
            echo '</p>';
        } else {
            echo '<p>' . esc_html__('Portal link is not available yet.', 'shipedit') . '</p>';
        }

        if ($damage_entitled) {
            echo '<form method="post" action="' . esc_url($action) . '" style="margin-top:0.5rem">';
            echo '<input type="hidden" name="action" value="shipedit_claims_resend" />';
            echo '<input type="hidden" name="claim_id" value="' . esc_attr($claim_id) . '" />';
            wp_nonce_field('shipedit_claims_resend_' . $claim_id);
            submit_button(__('Resend invite', 'shipedit'), 'secondary', 'submit', false);
            echo '</form>';
        }

        echo '<h3>' . esc_html__('Internal note', 'shipedit') . '</h3>';
        echo '<form method="post" action="' . esc_url($action) . '">';
        echo '<input type="hidden" name="action" value="shipedit_claims_add_note" />';
        echo '<input type="hidden" name="claim_id" value="' . esc_attr($claim_id) . '" />';
        wp_nonce_field('shipedit_claims_add_note_' . $claim_id);
        echo '<textarea name="note_body" rows="3" class="large-text" placeholder="' . esc_attr__('Private staff note', 'shipedit') . '"></textarea>';
        submit_button(__('Add note', 'shipedit'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<h3>' . esc_html__('Messages and notes', 'shipedit') . '</h3>';
        if (!$messages) {
            echo '<p>' . esc_html__('No messages yet.', 'shipedit') . '</p>';
        } else {
            echo '<ul class="shipedit-claims-messages">';
            foreach ($messages as $msg) {
                if (!is_array($msg)) {
                    continue;
                }
                $vis = isset($msg['visibility']) ? (string) $msg['visibility'] : '';
                $label = $vis === 'internal' ? __('Internal note', 'shipedit') : __('Message', 'shipedit');
                $author = isset($msg['author_name']) ? (string) $msg['author_name'] : (isset($msg['author_type']) ? (string) $msg['author_type'] : '');
                $body = isset($msg['body']) ? (string) $msg['body'] : '';
                echo '<li><strong>' . esc_html($label) . '</strong>';
                if ($author !== '') {
                    echo ' <span class="description">&middot; ' . esc_html($author) . '</span>';
                }
                echo '<p>' . esc_html($body) . '</p></li>';
            }
            echo '</ul>';
        }

        echo '<h3>' . esc_html__('Timeline', 'shipedit') . '</h3>';
        $rows = self::build_timeline($timeline, $history);
        if (!$rows) {
            echo '<p>' . esc_html__('No timeline events yet.', 'shipedit') . '</p>';
        } else {
            echo '<ul class="shipedit-claims-timeline">';
            foreach ($rows as $row) {
                echo '<li><strong>' . esc_html($row['label']) . '</strong>';
                if ($row['at'] !== '') {
                    echo ' <span class="description">&middot; ' . esc_html($row['at']) . '</span>';
                }
                echo '</li>';
            }
            echo '</ul>';
        }
    }

    /**
     * @param array<int, mixed> $events
     * @param array<int, mixed> $history
     * @return array<int, array{label:string,at:string}>
     */
    private static function build_timeline(array $events, array $history): array
    {
        $hidden = [
            'image_thumb_ready' => true,
            'image_preview_ready' => true,
            'email_retry' => true,
            'webhook_retry' => true,
            'webhook_delivered' => true,
            'status_changed' => true,
        ];
        $labels = [
            'claim_created' => 'Claim created',
            'claim_edited' => 'Claim updated',
            'claim_submitted' => 'Claim submitted',
            'image_uploaded' => 'Photo uploaded',
            'message_added' => 'Message sent',
            'internal_note_added' => 'Internal note added',
            'access_token_minted' => 'Claim link created',
            'email_sent' => 'Email notification sent',
            'email_failed' => 'Email notification failed',
        ];
        $rows = [];
        foreach ($events as $e) {
            if (!is_array($e)) {
                continue;
            }
            $type = isset($e['event_type']) ? (string) $e['event_type'] : '';
            if ($type === '' || isset($hidden[$type])) {
                continue;
            }
            if (strpos($type, 'webhook_') === 0 && $type !== 'webhook_failed') {
                continue;
            }
            $label = isset($labels[$type]) ? $labels[$type] : ucfirst(str_replace(['_', '-'], ' ', $type));
            $rows[] = [
                'label' => $label,
                'at' => isset($e['created_at']) ? (string) $e['created_at'] : '',
                'sort' => isset($e['created_at']) ? (string) $e['created_at'] : '',
            ];
        }
        foreach ($history as $h) {
            if (!is_array($h)) {
                continue;
            }
            $to = isset($h['to_status']) ? (string) $h['to_status'] : '';
            $rows[] = [
                'label' => sprintf(
                    /* translators: %s: status label */
                    __('Status changed to %s', 'shipedit'),
                    self::status_label($to)
                ),
                'at' => isset($h['created_at']) ? (string) $h['created_at'] : '',
                'sort' => isset($h['created_at']) ? (string) $h['created_at'] : '',
            ];
        }
        usort(
            $rows,
            static function ($a, $b) {
                return strcmp((string) $a['sort'], (string) $b['sort']);
            }
        );
        return array_map(
            static function ($row) {
                return [
                    'label' => (string) $row['label'],
                    'at' => (string) $row['at'],
                ];
            },
            $rows
        );
    }

    public static function handle_set_status(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Forbidden', 'shipedit'), 403);
        }
        $claim_id = isset($_POST['claim_id']) ? sanitize_text_field(wp_unslash((string) $_POST['claim_id'])) : '';
        check_admin_referer('shipedit_claims_set_status_' . $claim_id);
        $status = isset($_POST['status']) ? sanitize_key(wp_unslash((string) $_POST['status'])) : '';
        $result = Api::post('/api/woo/claims/' . rawurlencode($claim_id) . '/status', [
            'status' => $status,
        ]);
        $redirect = admin_url('admin.php?page=' . self::PAGE_SLUG . '&claim_id=' . rawurlencode($claim_id));
        if (is_wp_error($result)) {
            self::redirect_with_msg($redirect, $result->get_error_message(), 'error');
        }
        if (!empty($result['unchanged'])) {
            self::redirect_with_msg($redirect, __('Nothing changed.', 'shipedit'), 'success');
        }
        self::redirect_with_msg(
            $redirect,
            sprintf(
                /* translators: %s: status label */
                __('Status updated to %s.', 'shipedit'),
                self::status_label($status)
            ),
            'success'
        );
    }

    public static function handle_invite(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Forbidden', 'shipedit'), 403);
        }
        check_admin_referer('shipedit_claims_invite');
        $order_id = isset($_POST['order_id']) ? sanitize_text_field(wp_unslash((string) $_POST['order_id'])) : '';
        $email = isset($_POST['customer_email']) ? sanitize_email(wp_unslash((string) $_POST['customer_email'])) : '';
        $body = ['orderId' => $order_id];
        if ($email !== '') {
            $body['customerEmail'] = $email;
        }
        $result = Api::post('/api/woo/claims/invite', $body);
        $redirect = admin_url('admin.php?page=' . self::PAGE_SLUG);
        if (is_wp_error($result)) {
            self::redirect_with_msg($redirect, $result->get_error_message(), 'error');
        }
        $claim = isset($result['claim']) && is_array($result['claim']) ? $result['claim'] : [];
        $id = isset($claim['id']) ? (string) $claim['id'] : '';
        if ($id !== '') {
            $redirect = admin_url('admin.php?page=' . self::PAGE_SLUG . '&claim_id=' . rawurlencode($id));
        }
        self::redirect_with_msg($redirect, __('Claim invite created.', 'shipedit'), 'success');
    }

    public static function handle_resend(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Forbidden', 'shipedit'), 403);
        }
        $claim_id = isset($_POST['claim_id']) ? sanitize_text_field(wp_unslash((string) $_POST['claim_id'])) : '';
        check_admin_referer('shipedit_claims_resend_' . $claim_id);
        $result = Api::post('/api/woo/claims/' . rawurlencode($claim_id) . '/resend-invite', []);
        $redirect = admin_url('admin.php?page=' . self::PAGE_SLUG . '&claim_id=' . rawurlencode($claim_id));
        if (is_wp_error($result)) {
            self::redirect_with_msg($redirect, $result->get_error_message(), 'error');
        }
        $msg = !empty($result['buyerEmailQueued'])
            ? __('New invite minted. Buyer email queued.', 'shipedit')
            : __('New invite minted. Share the portal link below.', 'shipedit');
        self::redirect_with_msg($redirect, $msg, 'success');
    }

    public static function handle_add_note(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Forbidden', 'shipedit'), 403);
        }
        $claim_id = isset($_POST['claim_id']) ? sanitize_text_field(wp_unslash((string) $_POST['claim_id'])) : '';
        check_admin_referer('shipedit_claims_add_note_' . $claim_id);
        $body = isset($_POST['note_body']) ? sanitize_textarea_field(wp_unslash((string) $_POST['note_body'])) : '';
        $redirect = admin_url('admin.php?page=' . self::PAGE_SLUG . '&claim_id=' . rawurlencode($claim_id));
        if ($body === '') {
            self::redirect_with_msg($redirect, __('Note required.', 'shipedit'), 'error');
        }
        $user = wp_get_current_user();
        $result = Api::post('/api/woo/claims/' . rawurlencode($claim_id) . '/messages', [
            'visibility' => 'internal',
            'body' => $body,
            'authorName' => $user && $user->display_name ? $user->display_name : 'staff',
        ]);
        if (is_wp_error($result)) {
            self::redirect_with_msg($redirect, $result->get_error_message(), 'error');
        }
        self::redirect_with_msg($redirect, __('Note added.', 'shipedit'), 'success');
    }

    private static function redirect_with_msg(string $url, string $msg, string $type): void
    {
        wp_safe_redirect(
            add_query_arg(
                [
                    'shipedit_msg' => $msg,
                    'shipedit_msg_type' => $type,
                ],
                $url
            )
        );
        exit;
    }
}
