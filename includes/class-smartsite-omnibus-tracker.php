<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Captures price changes from every source: the product editor, quick/bulk edit, REST API,
 * CSV import, scheduled sales and spreadsheet-style bulk editors that write post meta directly.
 * An hourly background check also catches changes made straight in the database.
 */
final class Smartsite_Omnibus_Tracker {

    const RECONCILE_HOOK = 'smartsite_omnibus_reconcile';
    const SNAPSHOT_HOOK  = 'smartsite_omnibus_snapshot_batch';

    private static $queue = [];

    private static $price_keys = ['_price', '_regular_price', '_sale_price'];

    public static function init() {
        add_action('woocommerce_new_product', [__CLASS__, 'queue_product'], 20);
        add_action('woocommerce_update_product', [__CLASS__, 'queue_product'], 20);
        add_action('woocommerce_new_product_variation', [__CLASS__, 'queue_product'], 20);
        add_action('woocommerce_update_product_variation', [__CLASS__, 'queue_product'], 20);
        add_action('added_post_meta', [__CLASS__, 'meta_changed'], 20, 3);
        add_action('updated_post_meta', [__CLASS__, 'meta_changed'], 20, 3);
        add_action('deleted_post_meta', [__CLASS__, 'meta_deleted'], 20, 3);
        add_action('before_delete_post', [__CLASS__, 'product_deleted']);
        add_action('shutdown', [__CLASS__, 'flush_queue'], 5);

        add_action(self::RECONCILE_HOOK, [__CLASS__, 'reconcile']);
        add_action(self::SNAPSHOT_HOOK, [__CLASS__, 'snapshot_batch']);
        self::schedule_events();
    }

    public static function schedule_events() {
        if (!wp_next_scheduled(self::RECONCILE_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::RECONCILE_HOOK);
        }
    }

    public static function queue_product($product_id) {
        $product_id = (int) $product_id;
        if ($product_id > 0) {
            self::$queue[$product_id] = true;
        }
    }

    public static function meta_changed($meta_id, $object_id, $meta_key) {
        if (in_array($meta_key, self::$price_keys, true)) {
            self::queue_product($object_id);
        }
    }

    public static function meta_deleted($meta_ids, $object_id, $meta_key) {
        self::meta_changed(0, $object_id, $meta_key);
    }

    public static function product_deleted($post_id) {
        $type = get_post_type($post_id);
        if ('product' === $type || 'product_variation' === $type) {
            unset(self::$queue[(int) $post_id]);
            Smartsite_Omnibus_History::delete_product($post_id);
        }
    }

    /**
     * Records the queued products once per request, after all meta writes are done.
     */
    public static function flush_queue() {
        if (!self::$queue) {
            return;
        }
        $ids         = array_keys(self::$queue);
        self::$queue = [];
        $source      = self::detect_source();
        foreach ($ids as $id) {
            self::record($id, $source);
        }
    }

    /**
     * Current stored price state of a simple product or a variation, read straight from post meta
     * so it is correct no matter which tool changed it. Returns null for products without own price
     * (variable and grouped parents) and non-products.
     */
    public static function state($product_id) {
        $product_id = (int) $product_id;
        $post_type  = get_post_type($product_id);
        if ('product' !== $post_type && 'product_variation' !== $post_type) {
            return null;
        }
        if ('product' === $post_type) {
            $type = WC_Product_Factory::get_product_type($product_id);
            if (in_array($type, ['variable', 'grouped'], true)) {
                return null;
            }
        }
        $status = get_post_status($product_id);
        if (in_array($status, ['trash', 'auto-draft'], true)) {
            return null;
        }

        $price   = self::decimal(get_post_meta($product_id, '_price', true));
        $regular = self::decimal(get_post_meta($product_id, '_regular_price', true));
        $sale    = self::decimal(get_post_meta($product_id, '_sale_price', true));
        $on_sale = null !== $sale && null !== $price && null !== $regular && (float) $price < (float) $regular;

        return [
            'price'         => $price,
            'regular_price' => $regular,
            'sale_price'    => $sale,
            'on_sale'       => $on_sale,
        ];
    }

    /**
     * Stores a new history row if the price state differs from the last one.
     *
     * @return bool True if a row was written.
     */
    public static function record($product_id, $source = 'save') {
        $state = self::state($product_id);
        if (null === $state) {
            return false;
        }
        $last = Smartsite_Omnibus_History::last($product_id);
        if ($last && self::same($last, $state)) {
            return false;
        }
        if (!$last && null === $state['price']) {
            return false; // Nothing to remember yet.
        }
        $written = Smartsite_Omnibus_History::insert($product_id, $state, $source);
        if ($written) {
            do_action('smartsite_omnibus_price_recorded', (int) $product_id, $state, $source);
        }
        return $written;
    }

    /**
     * Hourly safety net: checks a batch of products against their last recorded state.
     */
    public static function reconcile() {
        $batch  = (int) apply_filters('smartsite_omnibus_reconcile_batch_size', 300);
        $cursor = (int) get_option('smartsite_omnibus_reconcile_cursor', 0);
        $ids    = self::product_ids_after($cursor, $batch);
        foreach ($ids as $id) {
            self::record($id, 'check');
        }
        update_option('smartsite_omnibus_reconcile_cursor', $ids ? (int) end($ids) : 0, false);
    }

    /**
     * Starts recording the current price of every product (run after activation and from Tools).
     */
    public static function start_snapshot() {
        update_option('smartsite_omnibus_snapshot', ['cursor' => 0, 'done' => 0, 'running' => 1, 'started' => time()], false);
        wp_clear_scheduled_hook(self::SNAPSHOT_HOOK);
        wp_schedule_single_event(time(), self::SNAPSHOT_HOOK);
    }

    public static function snapshot_batch() {
        $state = get_option('smartsite_omnibus_snapshot', []);
        if (empty($state['running'])) {
            return;
        }
        $ids = self::product_ids_after((int) $state['cursor'], 250);
        foreach ($ids as $id) {
            self::record($id, 'snapshot');
        }
        if ($ids) {
            $state['cursor'] = (int) end($ids);
            $state['done']   = (int) $state['done'] + count($ids);
            update_option('smartsite_omnibus_snapshot', $state, false);
            wp_schedule_single_event(time() + 5, self::SNAPSHOT_HOOK);
        } else {
            $state['running']  = 0;
            $state['finished'] = time();
            update_option('smartsite_omnibus_snapshot', $state, false);
        }
    }

    /**
     * Runs the full snapshot synchronously (WP-CLI).
     *
     * @return int Products checked.
     */
    public static function snapshot_all($source = 'snapshot') {
        $cursor = 0;
        $count  = 0;
        do {
            $ids = self::product_ids_after($cursor, 500);
            foreach ($ids as $id) {
                self::record($id, $source);
                $count++;
            }
            $cursor = $ids ? (int) end($ids) : 0;
        } while ($ids);
        return $count;
    }

    private static function product_ids_after($cursor, $limit) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lightweight ID walk over products, not cacheable.
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM %i WHERE post_type IN ('product','product_variation') AND post_status NOT IN ('trash','auto-draft') AND ID > %d ORDER BY ID ASC LIMIT %d",
                $wpdb->posts,
                $cursor,
                $limit
            )
        );
        return array_map('intval', (array) $ids);
    }

    private static function same(array $last, array $state) {
        foreach (['price', 'regular_price', 'sale_price'] as $key) {
            $a = $last[$key];
            $b = $state[$key];
            if (null === $a || null === $b) {
                if ($a !== (null === $b ? null : (float) $b)) {
                    return false;
                }
                continue;
            }
            if (abs((float) $a - (float) $b) > 0.000001) {
                return false;
            }
        }
        return (bool) $last['on_sale'] === (bool) $state['on_sale'];
    }

    private static function decimal($value) {
        if (is_array($value)) {
            $value = reset($value);
        }
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ('' === $value || !is_numeric($value)) {
            return null;
        }
        return wc_format_decimal($value, 8);
    }

    private static function detect_source() {
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }
        if (wp_doing_cron()) {
            return 'cron';
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return 'rest';
        }
        if (wp_doing_ajax()) {
            return 'ajax';
        }
        return is_admin() ? 'admin' : 'save';
    }
}
