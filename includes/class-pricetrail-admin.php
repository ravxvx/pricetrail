<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce › Omnibus prices: overview of discounted products, settings and tools.
 */
final class Pricetrail_Admin {

    const CAP = 'manage_woocommerce';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu'], 60);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('admin_post_pricetrail_snapshot', [__CLASS__, 'action_snapshot']);
        add_action('admin_post_pricetrail_prune', [__CLASS__, 'action_prune']);
        add_action('admin_post_pricetrail_export', [__CLASS__, 'action_export']);
    }

    public static function menu() {
        add_submenu_page(
            'woocommerce',
            __('Omnibus price history', 'pricetrail'),
            __('Omnibus prices', 'pricetrail'),
            self::CAP,
            'pricetrail',
            [__CLASS__, 'page']
        );
    }

    public static function assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $is_ours = false !== strpos((string) $hook, 'pricetrail') || ($screen && 'product' === $screen->post_type);
        if ($is_ours) {
            wp_enqueue_style('pricetrail-admin', PRICETRAIL_URL . 'assets/admin.css', [], PRICETRAIL_VERSION);
        }
    }

    public static function register_settings() {
        register_setting('pricetrail', Pricetrail_Settings::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => ['Pricetrail_Settings', 'sanitize'],
            'default'           => Pricetrail_Settings::defaults(),
        ]);
    }

    private static function tabs() {
        return [
            'overview' => __('Overview', 'pricetrail'),
            'settings' => __('Settings', 'pricetrail'),
            'tools'    => __('Tools', 'pricetrail'),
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

        echo '<div class="wrap pricetrail-wrap">';
        echo '<h1>' . esc_html__('Omnibus price history', 'pricetrail') . '</h1>';
        self::notices();
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            $url = admin_url('admin.php?page=pricetrail&tab=' . $key);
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
        $done = isset($_GET['pricetrail_done']) ? sanitize_key(wp_unslash($_GET['pricetrail_done'])) : '';
        if ('snapshot' === $done) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Recording the current price of every product has started in the background.', 'pricetrail') . '</p></div>';
        } elseif ('prune' === $done) {
            $last = get_option('pricetrail_last_prune', []);
            /* translators: %d: number of removed history rows */
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(__('Clean-up finished. Removed rows: %d.', 'pricetrail'), (int) ($last['deleted'] ?? 0))) . '</p></div>';
        }

        $snap = get_option('pricetrail_snapshot', []);
        if (!empty($snap['running'])) {
            /* translators: %d: number of products processed so far */
            echo '<div class="notice notice-info"><p>' . esc_html(sprintf(__('Recording current prices of all products… %d done so far. This runs in the background through WP-Cron.', 'pricetrail'), (int) $snap['done'])) . '</p></div>';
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
                return ['ok', sprintf(__('Full %d-day history', 'pricetrail'), $days)];
            case 'partial':
                /* translators: %d: number of days */
                return ['warn', sprintf(_n('History covers only %d day', 'History covers only %d days', (int) $ref['covered_days'], 'pricetrail'), (int) $ref['covered_days'])];
            case 'manual':
                return ['info', __('Manual reference price', 'pricetrail')];
            case 'no_presale_history':
                return ['bad', __('No price recorded before this promotion. Enter the reference price in the product, or nothing is shown.', 'pricetrail')];
            default:
                return ['bad', __('Not recorded yet', 'pricetrail')];
        }
    }

    private static function tab_overview() {
        $days  = Pricetrail_Settings::days();
        $stats = Pricetrail_History::stats();
        $ids   = self::on_sale_ids();
        $limit = 2000;

        $counts = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'info' => 0, 'fake' => 0];
        $items  = [];
        foreach (array_slice($ids, 0, $limit) as $id) {
            $product = wc_get_product($id);
            if (!$product) {
                continue;
            }
            $ref   = Pricetrail_Calculator::reference($id);
            $label = self::status_label($ref, $days);
            $counts[$label[0]]++;
            $price = (float) $product->get_price('edit');
            $fake  = null !== $ref['lowest'] && $price >= (float) $ref['lowest'] - 0.000001;
            if ($fake) {
                $counts['fake']++;
            }
            $items[] = [$product, $ref, $label, $fake];
        }

        echo '<div class="pricetrail-cards">';
        self::card(count($ids), __('Discounted products and variations', 'pricetrail'));
        self::card($counts['ok'] + $counts['info'], __('With a reference price', 'pricetrail'));
        self::card($counts['warn'], __('History shorter than the period', 'pricetrail'), $counts['warn'] ? 'warn' : '');
        self::card($counts['bad'], __('No reference price – message hidden', 'pricetrail'), $counts['bad'] ? 'bad' : '');
        self::card($counts['fake'], __('"Discount" not below the reference price', 'pricetrail'), $counts['fake'] ? 'bad' : '');
        echo '</div>';

        echo '<p class="description">';
        if ($stats['first']) {
            printf(
                /* translators: 1: date, 2: number of products, 3: number of rows */
                esc_html__('Tracking since %1$s · %2$d products and variations · %3$d recorded price changes.', 'pricetrail'),
                esc_html(wp_date(get_option('date_format'), (int) strtotime($stats['first'] . ' UTC'))),
                (int) $stats['products'],
                (int) $stats['rows']
            );
            echo ' ';
            esc_html_e('Pricetrail only knows prices from the moment it was installed. It never invents earlier prices.', 'pricetrail');
        } else {
            esc_html_e('No prices recorded yet. Use Tools › Record current prices now.', 'pricetrail');
        }
        echo '</p>';

        if (count($ids) > $limit) {
            /* translators: %d: number of products */
            echo '<p>' . esc_html(sprintf(__('Showing the first %d discounted items.', 'pricetrail'), $limit)) . '</p>';
        }

        if (!$items) {
            echo '<p>' . esc_html__('No products are on sale right now.', 'pricetrail') . '</p>';
            return;
        }

        // Problems first.
        $order = ['bad' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3];
        usort($items, static function ($a, $b) use ($order) {
            $x = ($a[3] ? -1 : 0) + $order[$a[2][0]];
            $y = ($b[3] ? -1 : 0) + $order[$b[2][0]];
            return $x <=> $y;
        });

        echo '<table class="widefat striped pricetrail-table"><thead><tr>';
        echo '<th>' . esc_html__('Product', 'pricetrail') . '</th>';
        echo '<th>' . esc_html__('Regular price', 'pricetrail') . '</th>';
        echo '<th>' . esc_html__('Sale price', 'pricetrail') . '</th>';
        /* translators: %d: number of days */
        echo '<th>' . esc_html(sprintf(__('Lowest price (%d days)', 'pricetrail'), $days)) . '</th>';
        echo '<th>' . esc_html__('Real reduction', 'pricetrail') . '</th>';
        echo '<th>' . esc_html__('Sale started', 'pricetrail') . '</th>';
        echo '<th>' . esc_html__('Status', 'pricetrail') . '</th>';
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
                echo '<td class="' . ($fake ? 'pricetrail-bad' : '') . '">' . esc_html(number_format_i18n($pct, 1)) . '%</td>';
            }
            echo '<td>' . ($ref['sale_start'] ? esc_html(wp_date(get_option('date_format'), (int) $ref['sale_start'])) : '—') . '</td>';
            echo '<td><span class="pricetrail-badge pricetrail-' . esc_attr($label[0]) . '">' . esc_html($label[1]) . '</span>';
            if ($fake) {
                echo '<br><span class="pricetrail-badge pricetrail-bad">' . esc_html__('The sale price is not lower than the reference price, so under the Omnibus rules this is not a price reduction.', 'pricetrail') . '</span>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function card($number, $label, $class = '') {
        echo '<div class="pricetrail-card ' . esc_attr($class ? 'pricetrail-' . $class : '') . '"><strong>' . esc_html(number_format_i18n((int) $number)) . '</strong><span>' . esc_html($label) . '</span></div>';
    }

    private static function tab_settings() {
        $s   = Pricetrail_Settings::all();
        $opt = Pricetrail_Settings::OPTION;
        echo '<form method="post" action="options.php">';
        settings_fields('pricetrail');
        echo '<table class="form-table" role="presentation">';

        echo '<tr><th scope="row"><label for="pt-days">' . esc_html__('Period (days)', 'pricetrail') . '</label></th><td>';
        echo '<input id="pt-days" type="number" min="1" max="365" name="' . esc_attr($opt) . '[days]" value="' . esc_attr((string) $s['days']) . '" class="small-text">';
        echo '<p class="description">' . esc_html__('The EU Omnibus Directive requires at least 30 days. Some countries allow shorter periods for perishable goods or products on the market for less than 30 days.', 'pricetrail') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Reference period', 'pricetrail') . '</th><td><fieldset>';
        self::radio($opt . '[mode]', 'before_sale', $s['mode'], __('Days before the promotion started (recommended). The reference stays the same for the whole promotion, also when you deepen the discount.', 'pricetrail'));
        self::radio($opt . '[mode]', 'rolling', $s['mode'], __('Rolling: the last days up to today, including the current sale price.', 'pricetrail'));
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('When to show', 'pricetrail') . '</th><td><fieldset>';
        self::radio($opt . '[show_when]', 'on_sale', $s['show_when'], __('Only for products on sale (what the law requires)', 'pricetrail'));
        self::radio($opt . '[show_when]', 'always', $s['show_when'], __('For every product with a known price history', 'pricetrail'));
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Where to show', 'pricetrail') . '</th><td><fieldset>';
        self::checkbox($opt . '[show_single]', $s['show_single'], __('Single product page (also for the selected variation)', 'pricetrail'));
        self::checkbox($opt . '[show_loop]', $s['show_loop'], __('Shop, category and search lists, related products and blocks with product prices', 'pricetrail'));
        echo '<p class="description">' . esc_html__('You can also place the [pricetrail_lowest_price] shortcode or the "Omnibus lowest price" block anywhere. Under EU rules the prior price has to be shown wherever the price reduction is announced.', 'pricetrail') . '</p>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row"><label for="pt-text">' . esc_html__('Message', 'pricetrail') . '</label></th><td>';
        echo '<input id="pt-text" type="text" class="large-text" name="' . esc_attr($opt) . '[text]" value="' . esc_attr($s['text']) . '" placeholder="' . esc_attr(Pricetrail_Settings::text()) . '">';
        echo '<p class="description">' . esc_html__('Leave empty for the default text in the site language. Placeholders: {price}, {days}.', 'pricetrail') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('History shorter than the period', 'pricetrail') . '</th><td><fieldset>';
        self::radio($opt . '[partial]', 'since', $s['partial'], __('Show the lowest known price with the date tracking started (honest, recommended)', 'pricetrail'));
        self::radio($opt . '[partial]', 'full', $s['partial'], __('Show the normal message', 'pricetrail'));
        self::radio($opt . '[partial]', 'hide', $s['partial'], __('Hide the message', 'pricetrail'));
        echo '<input type="text" class="large-text" name="' . esc_attr($opt) . '[text_partial]" value="' . esc_attr($s['text_partial']) . '" placeholder="' . esc_attr(Pricetrail_Settings::text_partial()) . '">';
        echo '<p class="description">' . esc_html__('This happens in the first weeks after installing Pricetrail, or for new products. Placeholders: {price}, {date}.', 'pricetrail') . '</p>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row"><label for="pt-ret">' . esc_html__('Keep history for (days)', 'pricetrail') . '</label></th><td>';
        echo '<input id="pt-ret" type="number" min="61" max="3650" name="' . esc_attr($opt) . '[retention_days]" value="' . esc_attr((string) $s['retention_days']) . '" class="small-text">';
        echo '<p class="description">' . esc_html__('Older changes are removed every day, except the ones still needed for a running promotion. Only changes are stored, so the table stays small.', 'pricetrail') . '</p></td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Uninstall', 'pricetrail') . '</th><td>';
        self::checkbox($opt . '[delete_on_uninstall]', $s['delete_on_uninstall'], __('Delete the price history and settings when the plugin is deleted', 'pricetrail'));
        echo '<p class="description">' . esc_html__('Keep this off if you may need the history as evidence of your past prices.', 'pricetrail') . '</p></td></tr>';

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

        echo '<div class="pricetrail-tool"><h2>' . esc_html__('Record current prices now', 'pricetrail') . '</h2>';
        echo '<p>' . esc_html__('Checks every product and variation and records its price if it changed since the last record. This also runs automatically after activation and every hour for a batch of products.', 'pricetrail') . '</p>';
        echo '<form method="post" action="' . esc_url($post) . '"><input type="hidden" name="action" value="pricetrail_snapshot">';
        wp_nonce_field('pricetrail_snapshot');
        submit_button(__('Record current prices', 'pricetrail'), 'secondary', 'submit', false);
        echo '</form></div>';

        echo '<div class="pricetrail-tool"><h2>' . esc_html__('Export history (CSV)', 'pricetrail') . '</h2>';
        echo '<p>' . esc_html__('Download the recorded price changes, for example as evidence for a consumer authority. Leave the product ID empty to export everything.', 'pricetrail') . '</p>';
        echo '<form method="post" action="' . esc_url($post) . '"><input type="hidden" name="action" value="pricetrail_export">';
        wp_nonce_field('pricetrail_export');
        echo '<label>' . esc_html__('Product or variation ID', 'pricetrail') . ' <input type="number" min="0" name="product_id" class="small-text"></label> ';
        submit_button(__('Download CSV', 'pricetrail'), 'secondary', 'submit', false);
        echo '</form></div>';

        $last = get_option('pricetrail_last_prune', []);
        echo '<div class="pricetrail-tool"><h2>' . esc_html__('Clean up old history', 'pricetrail') . '</h2>';
        echo '<p>' . esc_html__('Runs daily. Removes changes older than the retention period you set, keeping what running promotions still need.', 'pricetrail') . '</p>';
        if (!empty($last['time'])) {
            /* translators: 1: date and time, 2: number of rows */
            echo '<p class="description">' . esc_html(sprintf(__('Last run: %1$s, removed rows: %2$d.', 'pricetrail'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last['time']), (int) $last['deleted'])) . '</p>';
        }
        echo '<form method="post" action="' . esc_url($post) . '"><input type="hidden" name="action" value="pricetrail_prune">';
        wp_nonce_field('pricetrail_prune');
        submit_button(__('Clean up now', 'pricetrail'), 'secondary', 'submit', false);
        echo '</form></div>';

        echo '<div class="pricetrail-tool"><h2>WP-CLI</h2><p><code>wp pricetrail status</code> · <code>wp pricetrail show &lt;id&gt;</code> · <code>wp pricetrail snapshot</code> · <code>wp pricetrail prune</code></p></div>';
    }

    private static function guard($action) {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You are not allowed to do this.', 'pricetrail'), 403);
        }
        check_admin_referer($action);
    }

    public static function action_snapshot() {
        self::guard('pricetrail_snapshot');
        Pricetrail_Tracker::start_snapshot();
        wp_safe_redirect(admin_url('admin.php?page=pricetrail&tab=tools&pricetrail_done=snapshot'));
        exit;
    }

    public static function action_prune() {
        self::guard('pricetrail_prune');
        Pricetrail_History::prune();
        wp_safe_redirect(admin_url('admin.php?page=pricetrail&tab=tools&pricetrail_done=prune'));
        exit;
    }

    public static function action_export() {
        self::guard('pricetrail_export');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard() above.
        $product_id = isset($_POST['product_id']) ? absint(wp_unslash($_POST['product_id'])) : 0;
        $filename   = 'pricetrail-history-' . ($product_id ? $product_id . '-' : '') . gmdate('Y-m-d') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['recorded_at_utc', 'product_id', 'sku', 'price', 'regular_price', 'sale_price', 'on_sale', 'source', 'currency']);
        $currency = get_woocommerce_currency();
        $skus     = [];
        $offset   = 0;
        do {
            $rows = Pricetrail_History::export_page($product_id, 1000, $offset);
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
        $ref   = Pricetrail_Calculator::reference($product_id);
        $label = self::status_label($ref, Pricetrail_Settings::days());
        echo '<p>';
        if (null !== $ref['lowest']) {
            echo esc_html__('Current reference (lowest) price:', 'pricetrail') . ' <strong>' . wp_kses_post(wc_price($ref['lowest'])) . '</strong> ';
        }
        echo '<span class="pricetrail-badge pricetrail-' . esc_attr($label[0]) . '">' . esc_html($label[1]) . '</span>';
        echo '</p>';
    }

    public static function render_history_table($product_id, $limit = 15) {
        $rows = array_reverse(Pricetrail_History::rows($product_id));
        if (!$rows) {
            echo '<p class="description">' . esc_html__('No price changes recorded yet.', 'pricetrail') . '</p>';
            return;
        }
        self::render_chart(array_reverse($rows));
        echo '<table class="widefat striped pricetrail-history"><thead><tr>';
        echo '<th>' . esc_html__('Date', 'pricetrail') . '</th><th>' . esc_html__('Price', 'pricetrail') . '</th><th>' . esc_html__('Regular', 'pricetrail') . '</th><th>' . esc_html__('Sale', 'pricetrail') . '</th><th>' . esc_html__('Source', 'pricetrail') . '</th>';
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
            echo '<p class="description">' . esc_html(sprintf(__('%d older changes are not shown. Use the CSV export to see all.', 'pricetrail'), count($rows) - $limit)) . '</p>';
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
        $label = sprintf(__('Price over time: lowest %1$s, highest %2$s', 'pricetrail'), wp_strip_all_tags(wc_price($min)), wp_strip_all_tags(wc_price($max)));
        echo '<svg class="pricetrail-chart" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr($label) . '"><path d="' . esc_attr($path) . '" fill="none" stroke="currentColor" stroke-width="2" vector-effect="non-scaling-stroke"/></svg>';
        echo '<p class="description">' . esc_html($label) . '</p>';
    }
}
