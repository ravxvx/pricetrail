<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads and writes the price history table. Only changes are stored, not daily copies,
 * so the table stays small even for large stores.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; results are cached per request where it matters.
 */
final class Smartsite_Omnibus_History {

    const PRUNE_HOOK  = 'smartsite_omnibus_prune';
    const CACHE_GROUP = 'smartsite-omnibus-price-ledger';

    public static function init() {
        add_action(self::PRUNE_HOOK, [__CLASS__, 'prune']);
        if (!wp_next_scheduled(self::PRUNE_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::PRUNE_HOOK);
        }
    }

    /**
     * Newest row for a product, or null.
     */
    public static function last($product_id) {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE product_id = %d ORDER BY recorded_at DESC, id DESC LIMIT 1',
                Smartsite_Omnibus_Install::table(),
                $product_id
            ),
            ARRAY_A
        );
        return $row ? self::normalize($row) : null;
    }

    /**
     * All rows of a product, oldest first.
     */
    public static function rows($product_id) {
        $product_id = (int) $product_id;
        $cached     = wp_cache_get('rows_' . $product_id, self::CACHE_GROUP);
        if (is_array($cached)) {
            return $cached;
        }
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE product_id = %d ORDER BY recorded_at ASC, id ASC',
                Smartsite_Omnibus_Install::table(),
                $product_id
            ),
            ARRAY_A
        );
        $rows = array_map([__CLASS__, 'normalize'], (array) $rows);
        wp_cache_set('rows_' . $product_id, $rows, self::CACHE_GROUP, HOUR_IN_SECONDS);
        return $rows;
    }

    public static function insert($product_id, array $state, $source) {
        global $wpdb;
        $ok = $wpdb->insert(
            Smartsite_Omnibus_Install::table(),
            [
                'product_id'    => (int) $product_id,
                'price'         => $state['price'],
                'regular_price' => $state['regular_price'],
                'sale_price'    => $state['sale_price'],
                'on_sale'       => $state['on_sale'] ? 1 : 0,
                'source'        => substr(sanitize_key($source), 0, 20),
                'recorded_at'   => gmdate('Y-m-d H:i:s'),
            ],
            ['%d', '%s', '%s', '%s', '%d', '%s', '%s']
        );
        self::forget($product_id);
        return (bool) $ok;
    }

    public static function forget($product_id) {
        wp_cache_delete('rows_' . (int) $product_id, self::CACHE_GROUP);
        Smartsite_Omnibus_Calculator::forget();
    }

    public static function delete_product($product_id) {
        global $wpdb;
        $wpdb->delete(Smartsite_Omnibus_Install::table(), ['product_id' => (int) $product_id], ['%d']);
        self::forget($product_id);
    }

    public static function stats() {
        global $wpdb;
        $table = Smartsite_Omnibus_Install::table();
        return [
            'rows'     => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)),
            'products' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(DISTINCT product_id) FROM %i', $table)),
            'first'    => $wpdb->get_var($wpdb->prepare('SELECT MIN(recorded_at) FROM %i', $table)),
        ];
    }

    /**
     * Rows for CSV export, newest first, in pages.
     */
    public static function export_page($product_id, $limit, $offset) {
        global $wpdb;
        $table = Smartsite_Omnibus_Install::table();
        if ($product_id > 0) {
            return (array) $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i WHERE product_id = %d ORDER BY recorded_at DESC, id DESC LIMIT %d OFFSET %d', $table, $product_id, $limit, $offset),
                ARRAY_A
            );
        }
        return (array) $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i ORDER BY recorded_at DESC, id DESC LIMIT %d OFFSET %d', $table, $limit, $offset),
            ARRAY_A
        );
    }

    /**
     * Removes rows older than the retention period. For every product the newest row older than the
     * cut-off is kept (it is the price that was valid when the window starts), and nothing that the
     * current reference price still depends on is removed.
     *
     * @return int Number of deleted rows.
     */
    public static function prune() {
        global $wpdb;
        $table     = Smartsite_Omnibus_Install::table();
        $retention = max(Smartsite_Omnibus_Settings::days() + 31, (int) Smartsite_Omnibus_Settings::get('retention_days'));
        $cutoff    = time() - $retention * DAY_IN_SECONDS;
        $deleted   = 0;
        $last_id   = 0;

        for ($round = 0; $round < 50; $round++) {
            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT DISTINCT product_id FROM %i WHERE recorded_at < %s AND product_id > %d ORDER BY product_id ASC LIMIT 200',
                    $table,
                    gmdate('Y-m-d H:i:s', $cutoff),
                    $last_id
                )
            );
            if (!$ids) {
                break;
            }
            foreach ($ids as $product_id) {
                $product_id = (int) $product_id;
                $last_id    = $product_id;
                $ref        = Smartsite_Omnibus_Calculator::reference($product_id);
                $safe       = $cutoff;
                if (!empty($ref['window_start'])) {
                    $safe = min($safe, (int) $ref['window_start']);
                }
                $safe_date = gmdate('Y-m-d H:i:s', $safe);
                $keep      = $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT id FROM %i WHERE product_id = %d AND recorded_at < %s ORDER BY recorded_at DESC, id DESC LIMIT 1',
                        $table,
                        $product_id,
                        $safe_date
                    )
                );
                if (!$keep) {
                    continue;
                }
                $deleted += (int) $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM %i WHERE product_id = %d AND recorded_at < %s AND id <> %d',
                        $table,
                        $product_id,
                        $safe_date,
                        (int) $keep
                    )
                );
                self::forget($product_id);
            }
        }
        update_option('smartsite_omnibus_last_prune', ['time' => time(), 'deleted' => $deleted], false);
        return $deleted;
    }

    private static function normalize(array $row) {
        return [
            'id'            => (int) $row['id'],
            'product_id'    => (int) $row['product_id'],
            'price'         => null === $row['price'] ? null : (float) $row['price'],
            'regular_price' => null === $row['regular_price'] ? null : (float) $row['regular_price'],
            'sale_price'    => null === $row['sale_price'] ? null : (float) $row['sale_price'],
            'on_sale'       => (bool) $row['on_sale'],
            'source'        => (string) $row['source'],
            'time'          => (int) strtotime($row['recorded_at'] . ' UTC'),
        ];
    }
}
