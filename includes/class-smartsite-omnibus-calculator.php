<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Works out the Omnibus reference price ("prior price") from the recorded history.
 *
 * Default mode "before_sale": the lowest price applied in the N days before the current
 * reduction started. While the same promotion continues (also when it is deepened) the
 * reference stays fixed, as Article 6a(5) of Directive 98/6/EC allows for progressive reductions.
 * Mode "rolling": the lowest price in the last N days up to now.
 */
final class Smartsite_Omnibus_Calculator {

    const MANUAL_META = '_smartsite_omnibus_manual_reference';

    private static $memo = [];

    /**
     * @param int      $product_id Simple product or variation ID.
     * @param int|null $now        Unix time, for tests.
     * @return array {
     *     status: ok | partial | manual | no_presale_history | no_history,
     *     lowest: float|null, reference_time: int, window_start: int, covered_from: int|null,
     *     sale_start: int|null, covered_days: int
     * }
     */
    public static function reference($product_id, $now = null) {
        $product_id = (int) $product_id;
        $now        = null === $now ? time() : (int) $now;
        $days       = Smartsite_Omnibus_Settings::days();
        $mode       = Smartsite_Omnibus_Settings::get('mode');
        $memo_key   = $product_id . ':' . $now . ':' . $days . ':' . $mode;
        if (isset(self::$memo[$memo_key])) {
            return self::$memo[$memo_key];
        }

        $result = [
            'status'         => 'no_history',
            'lowest'         => null,
            'reference_time' => $now,
            'window_start'   => $now - $days * DAY_IN_SECONDS,
            'covered_from'   => null,
            'sale_start'     => null,
            'covered_days'   => 0,
        ];

        $rows = array_values(array_filter(
            Smartsite_Omnibus_History::rows($product_id),
            static function ($row) use ($now) {
                return $row['time'] <= $now;
            }
        ));

        if ($rows) {
            $current = end($rows);

            // Find when the current reduction started (first row of the trailing run of sale rows).
            $sale_start = null;
            if ($current['on_sale']) {
                for ($i = count($rows) - 1; $i >= 0 && $rows[$i]['on_sale']; $i--) {
                    $sale_start = $rows[$i]['time'];
                }
            }
            $result['sale_start'] = $sale_start;

            $t = $now;
            if ('before_sale' === $mode && null !== $sale_start) {
                $t = $sale_start;
            }
            $window_start             = $t - $days * DAY_IN_SECONDS;
            $result['reference_time'] = $t;
            $result['window_start']   = $window_start;

            $carry_in   = null;
            $candidates = [];
            foreach ($rows as $row) {
                $before_t = ('before_sale' === $mode && null !== $sale_start) ? $row['time'] < $t : $row['time'] <= $t;
                if (!$before_t || null === $row['price']) {
                    continue;
                }
                if ($row['time'] < $window_start) {
                    $carry_in = $row; // Price that was still valid when the window opened.
                } else {
                    $candidates[] = $row;
                }
            }
            if ($carry_in) {
                $candidates[] = $carry_in;
            }

            if (!$candidates) {
                $result['status'] = 'no_presale_history';
            } else {
                $result['lowest']       = min(array_column($candidates, 'price'));
                $first                  = $rows[0]['time'];
                $result['covered_from'] = $carry_in ? $window_start : $first;
                $result['covered_days'] = (int) floor(($t - max($first, $window_start)) / DAY_IN_SECONDS);
                $result['status']       = ($carry_in || $first <= $window_start) ? 'ok' : 'partial';
            }
        }

        $manual = get_post_meta($product_id, self::MANUAL_META, true);
        if ('' !== $manual && is_numeric($manual)) {
            $result['lowest'] = (float) $manual;
            $result['status'] = 'manual';
        }

        $result = apply_filters('smartsite_omnibus_reference', $result, $product_id, $now);
        self::$memo[$memo_key] = $result;
        return $result;
    }

    public static function forget() {
        self::$memo = [];
    }
}
