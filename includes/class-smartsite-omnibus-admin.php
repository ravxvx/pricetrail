<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce › Omnibus prices: overview of discounted products, settings and tools.
 */
final class Smartsite_Omnibus_Admin {

    const CAP = 'manage_woocommerce';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu'], 60);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_post_smartsite_omnibus_snapshot', [__CLASS__, 'action_snapshot']);
        add_action('admin_post_smartsite_omnibus_prune', [__CLASS__, 'action_prune']);
        add_action('admin_post_smartsite_omnibus_export', [__CLASS__, 'action_export']);
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            __('Omnibus price history', 'smartsite-omnibus-price-ledger'),
            __('Omnibus prices', 'smartsite-omnibus-price-ledger'),
            self::CAP,
            'smartsite-omnibus-price-ledger',
            [__CLASS__, 'page']
        );
    }

    public static function assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $is_ours = false !== strpos((string) $hook, 'smartsite-omnibus-price-ledger') || ($screen && 'product' === $screen->post_type);
        if ($is_ours) {
            wp_enqueue_style('ssomnibus-admin', SMARTSITE_OMNIBUS_URL . 'assets/admin.css', [], SMARTSITE_OMNIBUS_VERSION);
        }
    }

    public static function register_settings() {
        register_setting('smartsite-omnibus-price-ledger', Smartsite_Omnibus_Settings::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => ['Smartsite_Omnibus_Settings', 'sanitize'],
            'default'           => Smartsite_Omnibus_Settings::defaults(),
        ]);
    }

    private static function tabs() {
        return [
            'overview' => __('Overview', 'smartsite-omnibus-price-ledger'),
            'settings' => __('Settings', 'smartsite-omnibus-price-ledger'),
            'tools'    => __('Tools', 'smartsite-omnibus-price-ledger'),
        ];
    }

    public static function page() {
        if (!current_user_can(self::CAP)) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch, read-only.
        $tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview';
        $tabs = self::tabs();
        if (!isset($tabs[$tab])) {
            $tab = 'overview';
        }

        echo '<div class="wrap ssomnibus-wrap">';
        echo '<h1>' . esc_html__('Omnibus price history', 'smartsite-omnibus-price-ledger') . '</h1>';
        self::notices();
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            $url = admin_url('admin.php?page=smartsite-omnibus-price-ledger&tab=' . $key);
            echo '<a class="nav-tab' . ($key === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';

        if ('settings' === $tab) {
            self::tab_settings();
        } elseif ('tools' === $tab) {
            self::tab_tools();
        } else {
            self::tab_overview();
        }
        echo '</div>';
    }

    private static function notices() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display of a result message only.
        $done = isset($_GET['smartsite_omnibus_done']) ? sanitize_key(wp_unslash($_GET['smartsite_omnibus_done'])) : '';
        if ('snapshot' === $done) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Recording the current price of every product has started in the background.', 'smartsite-omnibus-price-ledger') . '</p></div>';
        } elseif ('prune' === $done) {
            $last = get_option('smartsite_omnibus_last_prune', []);
            /* translators: %d: number of removed history rows */
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(__('Clean-up finished. Removed rows: %d.', 'smartsite-omnibus-price-ledger'), (int) ($last['deleted'] ?? 0))) . '</p></div>';
        }

        $snap = get_option('smartsite_omnibus_snapshot', []);
        if (!empty($snap['running'])) {
            /* translators: %d: number of products processed so far */
            echo '<div class="notice notice-info"><p>' . esc_html(sprintf(__('Recording current prices of all products… %d done so far. This runs in the background through WP-Cron.', 'smartsite-omnibus-price-ledger'), (int) $snap['done'])) . '</p></div>';
        }
    }

    /**
     * All on-sale products and variations that have their own price.
     */
    private static function on_sale_ids() {
        $ids = array_map('intval', (array) wc_get_product_ids_on_sale());
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        return array_values(array_filter($ids, static function ($id) {
            $type = get_post_type($id);
            if ('product_variation' === $type) {
                return true;
            }
            if ('product' !== $type) {
                return false;
            }
            return !in_array(WC_Product_Factory::get_product_type($id), ['variable', 'grouped'], true);
        }));
    }

    private static function status_label($ref, $days) {
        switch ($ref['status']) {
            case 'ok':
                /* translators: %d: number of days */
                return ['ok', sprintf(__('Full %d-day history', 'smartsite-omnibus-price-ledger'), $days)];
            case 'partial':
                /* translators: %d: number of days */
                return ['warn', sprintf(_n('History covers only %d day', 'History covers only %d days', (int) $ref['covered_days'], 'smartsite-omnibus-price-ledger'), (int) $ref['covered_days'])];
            case 'manual':
                return ['info', __('Manual reference price', 'smartsite-omnibus-price-ledger')];
            case 'no_presale_history':
                return ['bad', __('No price recorded before this promotion. Enter the reference price in the product, or nothing is shown.', 'smartsite-omnibus-price-ledger')];
            default:
                return ['bad', __('Not recorded yet', 'smartsite-omnibus-price-ledger')];
        }
    }

    private static function tab_overview() {
        $days  = Smartsite_Omnibus_Settings::days();
        $stats = Smartsite_Omnibus_History::stats();
        $ids   = self::on_sale_ids();
        $limit = 2000;

        $counts = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'info' => 0, 'fake' => 0];
        $items  = [];
        foreach (array_slice($ids, 0, $limit) as $id) {
            $product = wc_get_product($id);
            if (!$product) {
                continue;
            }
            $ref   = Smartsite_Omnibus_Calculator::reference($id);
            $label = self::status_label($ref, $days);
            $counts[$label[0]]++;
            $price = (float) $product->get_price('edit');
            $fake  = null !== $ref['lowest'] && $price >= (float) $ref['lowest'] - 0.000001;
            if ($fake) {
                $counts['fake']++;
            }
            $items[] = [$product, $ref, $label, $fake];
        }

        echo '<div class="ssomnibus-cards">';
        self::card(count($ids), __('Discounted products and variations', 'smartsite-omnibus-price-ledger'));
        self::card($counts['ok'] + $counts['info'], __('With a reference price', 'smartsite-omnibus-price-ledger'));
        self::card($counts['warn'], __('History shorter than the period', 'smartsite-omnibus-price-ledger'), $counts['warn'] ? 'warn' : '');
        self::card($counts['bad'], __('No reference price – message hidden', 'smartsite-omnibus-price-ledger'), $counts['bad'] ? 'bad' : '');
        self::card($counts['fake'], __('"Discount" not below the reference price', 'smartsite-omnibus-price-ledger'), $counts['fake'] ? 'bad' : '');
        echo '</div>';

        echo '<p class="description">';
        if ($stats['first']) {
            printf(
                /* translators: 1: date, 2: number of products, 3: number of rows */
                esc_html__('Tracking since %1$s · %2$d products and variations · %3$d recorded price changes.', 'smartsite-omnibus-price-ledger'),
                esc_html(wp_date(get_option('date_format'), (int) strtotime($stats['first'] . ' UTC'))),
                (int) $stats['products'],
                (int) $stats['rows']
            );
            echo ' ';
            esc_html_e('Price Ledger only knows prices from the moment it was installed. It never invents earlier prices.', 'smartsite-omnibus-price-ledger');
        } else {
            esc_html_e('No prices recorded yet. Use Tools › Record current prices now.', 'smartsite-omnibus-price-ledger');
        }
        echo '</p>';

        if (count($ids) > $limit) {
            /* translators: %d: number of products */
            echo '<p>' . esc_html(sprintf(__('Showing the first %d discounted items.', 'smartsite-omnibus-price-ledger'), $limit)) . '</p>';
        }

        if (!$items) {
            echo '<p>' . esc_html__('No products are on sale right now.', 'smartsite-omnibus-price-ledger') . '</p>';
            return;
        }

        // Problems first.
        $order = ['bad' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        usort($items, static function ($a, $b) use ($order) {
            $x = ($a[3] ? -1 : 0) + $order[$a[2][0]];
            $y = ($b[3] ? -1 : 0) + $order[$b[2][0]];
            return $x <=> $y;
        });

        echo '<table class="widefat striped ssomnibus-table"><thead><tr>';
        echo '<th>' . esc_html__('Product', 'smartsite-omnibus-price-ledger') . '</th>';
        echo '<th>' . esc_html__('Regular price', 'smartsite-omnibus-price-ledger') . '</th>';
        echo '<th>' . esc_html__('Sale price', 'smartsite-omnibus-price-ledger') . '</th>';
        /* translators: %d: number of days */
        echo '<th>' . esc_html(sprintf(__('Lowest price (%d days)', 'smartsite-omnibus-price-ledger'), $days)) . '</th>';
        echo '<th>' . esc_html__('Real reduction', 'smartsite-omnibus-price-ledger') . '</th>';
        echo '<th>' . esc_html__('Sale started', 'smartsite-omnibus-price-ledger') . '</th>';
        echo '<th>' . esc_html__('Status', 'smartsite-omnibus-price-ledger') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($items as $item) {
            list($product, $ref, $label, $fake) = $item;
            $edit_id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
            $price   = (float) $product->get_price('edit');
            echo '<tr>';
            echo '<td><a href="' . esc_url((string) get_edit_post_link($edit_id)) . '">' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</a></td>';
            echo '<td>' . wp_kses_post(wc_price((float) $product->get_regular_price('edit'))) . '</td>';
            echo '<td>' . wp_kses_post(wc_price($price)) . '</td>';
            echo '<td>' . (null === $ref['lowest'] ? '—' : wp_kses_post(wc_price($ref['lowest']))) . '</td>';
            if (null === $ref['lowest'] || $ref['lowest'] <= 0) {
                echo '<td>—</td>';
            } else {
                $pct = round((1 - $price / $ref['lowest']) * 100, 1);
                echo '<td class="' . ($fake ? 'ssomnibus-bad' : '') . '">' . esc_html(number_format_i18n($pct, 1)) . '%</td>';
            }
            echo '<td>' . ($ref['sale_start'] ? esc_html(wp_date(get_option('date_format'), (int) $ref['sale_start'])) : '—') . '</td>';
            echo '<td><span class="ssomnibus-badge ssomnibus-' . esc_attr($label[0]) . '">' . esc_html($label[1]) . '</span>';
            if ($fake) {
                echo '<br><span class="ssomnibus-badge ssomnibus-bad">' . esc_html__('The sale price is not lower than the reference price, so under the Omnibus rules this is not a price reduction.', 'smartsite-omnibus-price-ledger') . '</span>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function card($number, $label, $class = '') {
        echo '<div class="ssomnibus-card ' . esc_attr($class ? 'ssomnibus-' . $class : '') . '"><strong>' . esc_html(number_format_i18n((int) $number)) . '</strong><span>' . esc_html($label) . '</span></div>';
    }

    private static function tab_settings() {
        $s   = Smartsite_Omnibus_Settings::all();
        $opt = Smartsite_Omnibus_Settings::OPTION;
        echo '<form method="post" action="options.php">';
        settings_fields('smartsite-omnibus-price-ledger');
        echo '<table class="form-table" role="presentation">';

        echo '<tr><th scope="row"><label for="pt-days">' . esc_html__('Period (days)', 'smartsite-omnibus-price-ledger') . '</label></th><td>';
        echo '<input id="pt-days" type="number" min="1" max="365" name="' . esc_attr($opt) . '[days]" value="' . esc_attr((string) $s['days']) . '" class="small-text">';
        echo '<p class="description">' . esc_html__('The EU Omnibus Directive requires at least 30 days. Some countries allow shorter periods for perishable goods or products on the market for less than 30 days.', 'smartsite-omnibus-price-ledger') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Reference period', 'smartsite-omnibus-price-ledger') . '</th><td><fieldset>';
        self::radio($opt . '[mode]', 'before_sale', $s['mode'], __('Days before the promotion started (recommended). The reference stays the same for the whole promotion, also when you deepen the discount.', 'smartsite-omnibus-price-ledger'));
        self::radio($opt . '[mode]', 'rolling', $s['mode'], __('Rolling: the last days up to today, including the current sale price.', 'smartsite-omnibus-price-ledger'));
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('When to show', 'smartsite-omnibus-price-ledger') . '</th><td><fieldset>';
        self::radio($opt . '[show_when]', 'on_sale', $s['show_when'], __('Only for products on sale (what the law requires)', 'smartsite-omnibus-price-ledger'));
        self::radio($opt . '[show_when]', 'always', $s['show_when'], __('For every product with a known price history', 'smartsite-omnibus-price-ledger'));
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Where to show', 'smartsite-omnibus-price-ledger') . '</th><td><fieldset>';
        self::checkbox($opt . '[show_single]', $s['show_single'], __('Single product page (also for the selected variation)', 'smartsite-omnibus-price-ledger'));
        self::checkbox($opt . '[show_loop]', $s['show_loop'], __('Shop, category and search lists, related products and blocks with product prices', 'smartsite-omnibus-price-ledger'));
        echo '<p class="description">' . esc_html__('You can also place the [smartsite_omnibus_lowest_price] shortcode or the "Omnibus lowest price" block anywhere. Under EU rules the prior price has to be shown wherever the price reduction is announced.', 'smartsite-omnibus-price-ledger') . '</p>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row"><label for="pt-text">' . esc_html__('Message', 'smartsite-omnibus-price-ledger') . '</label></th><td>';
        echo '<input id="pt-text" type="text" class="large-text" name="' . esc_attr($opt) . '[text]" value="' . esc_attr($s['text']) . '" placeholder="' . esc_attr(Smartsite_Omnibus_Settings::text()) . '">';
        echo '<p class="description">' . esc_html__('Leave empty for the default text in the site language. Placeholders: {price}, {days}.', 'smartsite-omnibus-price-ledger') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('History shorter than the period', 'smartsite-omnibus-price-ledger') . '</th><td><fieldset>';
        self::radio($opt . '[partial]', 'since', $s['partial'], __('Show the lowest known price with the date tracking started (honest, recommended)', 'smartsite-omnibus-price-ledger'));
        self::radio($opt . '[partial]', 'full', $s['partial'], __('Show the normal message', 'smartsite-omnibus-price-ledger'));
        self::radio($opt . '[partial]', 'hide', $s['partial'], __('Hide the message', 'smartsite-omnibus-price-ledger'));
        echo '<input type="text" class="large-text" name="' . esc_attr($opt) . '[text_partial]" value="' . esc_attr($s['text_partial']) . '" placeholder="' . esc_attr(Smartsite_Omnibus_Settings::text_partial()) . '">';
        echo '<p class="description">' . esc_html__('This happens in the first weeks after installing Price Ledger, or for new products. Placeholders: {price}, {date}.', 'smartsite-omnibus-price-ledger') . '</p>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row"><label for="pt-ret">' . esc_html__('Keep history for (days)', 'smartsite-omnibus-price-ledger') . '</label></th><td>';
        echo '<input id="pt-ret" type="number" min="61" max="3650" name="' . esc_attr($opt) . '[retention_days]" value="' . esc_attr((string) $s['retention_days']) . '" class="small-text">';
        echo '<p class="description">' . esc_html__('Older changes are removed every day, except the ones still needed for a running promotion. Only changes are stored, so the table stays small.', 'smartsite-omnibus-price-ledger') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Uninstall', 'smartsite-omnibus-price-ledger') . '</th><td>';
        self::checkbox($opt . '[delete_on_uninstall]', $s['delete_on_uninstall'], __('Delete the price history and settings when the plugin is deleted', 'smartsite-omnibus-price-ledger'));
        echo '<p class="description">' . esc_html__('Keep this off if you may need the history as evidence of your past prices.', 'smartsite-omnibus-price-ledger') . '</p></td></tr>';

        echo '</table>';
        submit_button();
        echo '</form>';
    }

    private static function radio($name, $value, $current, $label) {
        echo '<label style="display:block;margin-bottom:6px"><input type="radio" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"' . checked($current, $value, false) . '> ' . esc_html($label) . '</label>';
    }

    private static function checkbox($name, $current, $label) {
        echo '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked((int) $current, 1, false) . '> ' . esc_html($label) . '</label>';
    }

    private static function tab_tools() {
        $post = admin_url('admin-post.php');

        echo '<div class="ssomnibus-tool"><h2>' . esc_html__('Record current prices now', 'smartsite-omnibus-price-ledger') . '</h2>';
        echo '<p>' . esc_html__('Checks every product and variation and records its price if it changed since the last record. This also runs automatically after activation and every hour for a batch of products.', 'smartsite-omnibus-price-ledger') . '</p>';
        echo '<form method="post" action="' . esc_url($post) . '"><input type="hidden" name="action" value="smartsite_omnibus_snapshot">';
        wp_nonce_field('smartsite_omnibus_snapshot');
        submit_button(__('Record current prices', 'smartsite-omnibus-price-ledger'), 'secondary', 'submit', false);
        echo '</form></div>';

        echo '<div class="ssomnibus-tool"><h2>' . esc_html__('Export history (CSV)', 'smartsite-omnibus-price-ledger') . '</h2>';
        echo '<p>' . esc_html__('Download the recorded price changes, for example as evidence for a consumer authority. Leave the product ID empty to export everything.', 'smartsite-omnibus-price-ledger') . '</p>';
        echo '<form method="post" action="' . esc_url($post) . '"><input type="hidden" name="action" value="smartsite_omnibus_export">';
        wp_nonce_field('smartsite_omnibus_export');
        echo '<label>' . esc_html__('Product or variation ID', 'smartsite-omnibus-price-ledger') . ' <input type="number" min="0" name="product_id" class="small-text"></label> ';
        submit_button(__('Download CSV', 'smartsite-omnibus-price-ledger'), 'secondary', 'submit', false);
        echo '</form></div>';

        $last = get_option('smartsite_omnibus_last_prune', []);
        echo '<div class="ssomnibus-tool"><h2>' . esc_html__('Clean up old history', 'smartsite-omnibus-price-ledger') . '</h2>';
        echo '<p>' . esc_html__('Runs daily. Removes changes older than the retention period you set, keeping what running promotions still need.', 'smartsite-omnibus-price-ledger') . '</p>';
        if (!empty($last['time'])) {
            /* translators: 1: date and time, 2: number of rows */
            echo '<p class="description">' . esc_html(sprintf(__('Last run: %1$s, removed rows: %2$d.', 'smartsite-omnibus-price-ledger'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last['time']), (int) $last['deleted'])) . '</p>';
        }
        echo '<form method="post" action="' . esc_url($post) . '"><input type="hidden" name="action" value="smartsite_omnibus_prune">';
        wp_nonce_field('smartsite_omnibus_prune');
        submit_button(__('Clean up now', 'smartsite-omnibus-price-ledger'), 'secondary', 'submit', false);
        echo '</form></div>';

        echo '<div class="ssomnibus-tool"><h2>WP-CLI</h2><p><code>wp ssomnibus status</code> · <code>wp ssomnibus show &lt;id&gt;</code> · <code>wp ssomnibus snapshot</code> · <code>wp ssomnibus prune</code></p></div>';
    }

    private static function guard($action) {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do this.', 'smartsite-omnibus-price-ledger'), 403);
        }
        check_admin_referer($action);
    }

    public static function action_snapshot() {
        self::guard('smartsite_omnibus_snapshot');
        Smartsite_Omnibus_Tracker::start_snapshot();
        wp_safe_redirect(admin_url('admin.php?page=smartsite-omnibus-price-ledger&tab=tools&smartsite_omnibus_done=snapshot'));
        exit;
    }

    public static function action_prune() {
        self::guard('smartsite_omnibus_prune');
        Smartsite_Omnibus_History::prune();
        wp_safe_redirect(admin_url('admin.php?page=smartsite-omnibus-price-ledger&tab=tools&smartsite_omnibus_done=prune'));
        exit;
    }

    public static function action_export() {
        self::guard('smartsite_omnibus_export');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard() above.
        $product_id = isset($_POST['product_id']) ? absint(wp_unslash($_POST['product_id'])) : 0;
        $filename   = 'ssomnibus-history-' . ($product_id ? $product_id . '-' : '') . gmdate('Y-m-d') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['recorded_at_utc', 'product_id', 'sku', 'price', 'regular_price', 'sale_price', 'on_sale', 'source', 'currency']);
        $currency = get_woocommerce_currency();
        $skus     = [];
        $offset   = 0;
        do {
            $rows = Smartsite_Omnibus_History::export_page($product_id, 1000, $offset);
            foreach ($rows as $row) {
                $pid = (int) $row['product_id'];
                if (!isset($skus[$pid])) {
                    $skus[$pid] = (string) get_post_meta($pid, '_sku', true);
                }
                fputcsv($out, [
                    $row['recorded_at'],
                    $pid,
                    self::csv_safe($skus[$pid]),
                    self::csv_price($row['price']),
                    self::csv_price($row['regular_price']),
                    self::csv_price($row['sale_price']),
                    (int) $row['on_sale'],
                    $row['source'],
                    $currency,
                ]);
            }
            $offset += 1000;
        } while (count($rows) === 1000);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream.
        fclose($out);
        exit;
    }

    private static function csv_price($value) {
        return null === $value || '' === $value ? '' : wc_format_decimal($value, wc_get_price_decimals());
    }

    /**
     * Prevents spreadsheet formula injection.
     */
    private static function csv_safe($value) {
        $value = (string) $value;
        return ('' !== $value && in_array($value[0], ['=', '+', '-', '@'], true)) ? "'" . $value : $value;
    }

    /**
     * One line with the current reference price for a product or variation.
     */
    public static function render_reference_line($product_id) {
        $ref   = Smartsite_Omnibus_Calculator::reference($product_id);
        $label = self::status_label($ref, Smartsite_Omnibus_Settings::days());
        echo '<p>';
        if (null !== $ref['lowest']) {
            echo esc_html__('Current reference (lowest) price:', 'smartsite-omnibus-price-ledger') . ' <strong>' . wp_kses_post(wc_price($ref['lowest'])) . '</strong> ';
        }
        echo '<span class="ssomnibus-badge ssomnibus-' . esc_attr($label[0]) . '">' . esc_html($label[1]) . '</span>';
        echo '</p>';
    }

    public static function render_history_table($product_id, $limit = 15) {
        $rows = array_reverse(Smartsite_Omnibus_History::rows($product_id));
        if (!$rows) {
            echo '<p class="description">' . esc_html__('No price changes recorded yet.', 'smartsite-omnibus-price-ledger') . '</p>';
            return;
        }
        self::render_chart(array_reverse($rows));
        echo '<table class="widefat striped ssomnibus-history"><thead><tr>';
        echo '<th>' . esc_html__('Date', 'smartsite-omnibus-price-ledger') . '</th><th>' . esc_html__('Price', 'smartsite-omnibus-price-ledger') . '</th><th>' . esc_html__('Regular', 'smartsite-omnibus-price-ledger') . '</th><th>' . esc_html__('Sale', 'smartsite-omnibus-price-ledger') . '</th><th>' . esc_html__('Source', 'smartsite-omnibus-price-ledger') . '</th>';
        echo '</tr></thead><tbody>';
        $format = get_option('date_format') . ' ' . get_option('time_format');
        foreach (array_slice($rows, 0, $limit) as $row) {
            echo '<tr><td>' . esc_html(wp_date($format, $row['time'])) . '</td>';
            echo '<td>' . (null === $row['price'] ? '—' : wp_kses_post(wc_price($row['price']))) . '</td>';
            echo '<td>' . (null === $row['regular_price'] ? '—' : wp_kses_post(wc_price($row['regular_price']))) . '</td>';
            echo '<td>' . (null === $row['sale_price'] ? '—' : wp_kses_post(wc_price($row['sale_price']))) . '</td>';
            echo '<td>' . esc_html($row['source']) . '</td></tr>';
        }
        echo '</tbody></table>';
        if (count($rows) > $limit) {
            /* translators: %d: number of older rows */
            echo '<p class="description">' . esc_html(sprintf(__('%d older changes are not shown. Use the CSV export to see all.', 'smartsite-omnibus-price-ledger'), count($rows) - $limit)) . '</p>';
        }
    }

    /**
     * Step chart of the active price over the last 90 days (inline SVG, no external library).
     */
    private static function render_chart(array $rows) {
        $now   = time();
        $start = $now - 90 * DAY_IN_SECONDS;
        $pts   = [];
        $carry = null;
        foreach ($rows as $row) {
            if (null === $row['price']) {
                continue;
            }
            if ($row['time'] < $start) {
                $carry = $row['price'];
                continue;
            }
            $pts[] = [$row['time'], $row['price']];
        }
        if (null !== $carry) {
            array_unshift($pts, [$start, $carry]);
        }
        if (count($pts) < 2) {
            return;
        }
        $pts[] = [$now, end($pts)[1]];
        $from  = $pts[0][0];
        $min   = min(array_column($pts, 1));
        $max   = max(array_column($pts, 1));
        $span  = max(0.01, $max - $min);
        $w     = 600;
        $h     = 80;
        $x     = static function ($t) use ($from, $now, $w) {
            return round(($t - $from) / max(1, $now - $from) * $w, 1);
        };
        $y     = static function ($p) use ($min, $span, $h) {
            return round($h - 6 - ($p - $min) / $span * ($h - 12), 1);
        };
        $path = 'M' . $x($pts[0][0]) . ' ' . $y($pts[0][1]);
        for ($i = 1, $n = count($pts); $i < $n; $i++) {
            $path .= ' H' . $x($pts[$i][0]) . ' V' . $y($pts[$i][1]);
        }
        /* translators: 1: lowest price, 2: highest price */
        $label = sprintf(__('Price over time: lowest %1$s, highest %2$s', 'smartsite-omnibus-price-ledger'), wp_strip_all_tags(wc_price($min)), wp_strip_all_tags(wc_price($max)));
        echo '<svg class="ssomnibus-chart" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr($label) . '"><path d="' . esc_attr($path) . '" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke"/></svg>';
        echo '<p class="description">' . esc_html($label) . '</p>';
    }
}
