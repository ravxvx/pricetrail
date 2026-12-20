<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin settings stored in one option.
 */
final class Smartsite_Omnibus_Settings {

    const OPTION = 'smartsite_omnibus_settings';

    private static $cache = null;

    public static function defaults() {
        return [
            'days'                => 30,
            'mode'                => 'before_sale', // before_sale | rolling.
            'show_when'           => 'on_sale',     // on_sale | always.
            'show_single'         => 1,
            'show_loop'           => 0,
            'text'                => '',
            'text_partial'        => '',
            'partial'             => 'since',       // since | full | hide.
            'retention_days'      => 400,
            'delete_on_uninstall' => 0,
        ];
    }

    public static function all() {
        if (null === self::$cache) {
            $saved       = get_option(self::OPTION, []);
            self::$cache = wp_parse_args(is_array($saved) ? $saved : [], self::defaults());
        }
        return self::$cache;
    }

    public static function get($key) {
        $all = self::all();
        return isset($all[$key]) ? $all[$key] : null;
    }

    public static function flush() {
        self::$cache = null;
    }

    public static function days() {
        return max(1, (int) self::get('days'));
    }

    /**
     * Message shown next to the price. Placeholders: {price}, {days}, {date}.
     */
    public static function text() {
        $text = trim((string) self::get('text'));
        if ('' === $text) {
            /* translators: {price} and {days} are placeholders replaced by the plugin, keep them untranslated. */
            $text = __('Lowest price in the {days} days before the discount: {price}', 'smartsite-omnibus-price-ledger');
        }
        return $text;
    }

    public static function text_partial() {
        $text = trim((string) self::get('text_partial'));
        if ('' === $text) {
            /* translators: {price} and {date} are placeholders replaced by the plugin, keep them untranslated. */
            $text = __('Lowest price since {date}: {price}', 'smartsite-omnibus-price-ledger');
        }
        return $text;
    }

    public static function sanitize($input) {
        $d   = self::defaults();
        $in  = is_array($input) ? $input : [];
        $out = [];

        $out['days']                = min(365, max(1, absint($in['days'] ?? $d['days'])));
        $out['mode']                = in_array($in['mode'] ?? '', ['before_sale', 'rolling'], true) ? $in['mode'] : $d['mode'];
        $out['show_when']           = in_array($in['show_when'] ?? '', ['on_sale', 'always'], true) ? $in['show_when'] : $d['show_when'];
        $out['show_single']         = empty($in['show_single']) ? 0 : 1;
        $out['show_loop']           = empty($in['show_loop']) ? 0 : 1;
        $out['text']                = sanitize_text_field(wp_unslash($in['text'] ?? ''));
        $out['text_partial']        = sanitize_text_field(wp_unslash($in['text_partial'] ?? ''));
        $out['partial']             = in_array($in['partial'] ?? '', ['since', 'full', 'hide'], true) ? $in['partial'] : $d['partial'];
        $out['retention_days']      = max($out['days'] + 31, min(3650, absint($in['retention_days'] ?? $d['retention_days'])));
        $out['delete_on_uninstall'] = empty($in['delete_on_uninstall']) ? 0 : 1;

        self::flush();
        return $out;
    }
}
