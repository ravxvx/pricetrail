<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Omnibus price history from the command line.
 */
final class Pricetrail_CLI {

    /**
     * Shows tracking statistics.
     *
     * ## EXAMPLES
     *
     *     wp pricetrail status
     */
    public function status() {
        $stats = Pricetrail_History::stats();
        WP_CLI::line(sprintf('Rows: %d', $stats['rows']));
        WP_CLI::line(sprintf('Products and variations: %d', $stats['products']));
        WP_CLI::line(sprintf('Tracking since (UTC): %s', $stats['first'] ? $stats['first'] : '-'));
        WP_CLI::line(sprintf('Period: %d days, mode: %s', Pricetrail_Settings::days(), Pricetrail_Settings::get('mode')));
    }

    /**
     * Shows the reference price and the recorded history of a product or variation.
     *
     * ## OPTIONS
     *
     * <id>
     * : Product or variation ID.
     *
     * [--format=<format>]
     * : table, json or csv.
     * ---
     * default: table
     * ---
     */
    public function show($args, $assoc) {
        $id  = (int) $args[0];
        $ref = Pricetrail_Calculator::reference($id);
        WP_CLI::line(sprintf('Status: %s', $ref['status']));
        WP_CLI::line(sprintf('Reference (lowest) price: %s', null === $ref['lowest'] ? '-' : wc_format_decimal($ref['lowest'], wc_get_price_decimals())));
        WP_CLI::line(sprintf('Sale started (UTC): %s', $ref['sale_start'] ? gmdate('Y-m-d H:i:s', $ref['sale_start']) : '-'));
        $rows = array_map(static function ($row) {
            return [
                'recorded_at_utc' => gmdate('Y-m-d H:i:s', $row['time']),
                'price'           => $row['price'],
                'regular_price'   => $row['regular_price'],
                'sale_price'      => $row['sale_price'],
                'on_sale'         => $row['on_sale'] ? 'yes' : 'no',
                'source'          => $row['source'],
            ];
        }, Pricetrail_History::rows($id));
        if ($rows) {
            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array_keys($rows[0]));
        }
    }

    /**
     * Records the current price of every product and variation (only changes are stored).
     */
    public function snapshot() {
        $count = Pricetrail_Tracker::snapshot_all('cli');
        WP_CLI::success(sprintf('Checked %d products and variations.', $count));
    }

    /**
     * Removes history older than the retention period.
     */
    public function prune() {
        $deleted = Pricetrail_History::prune();
        WP_CLI::success(sprintf('Removed %d rows.', $deleted));
    }
}
