<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Product editor: optional manual reference price field (simple products and variations)
 * and a "Price history" box with the recorded changes.
 */
final class Smartsite_Omnibus_Product_Fields {

    public static function init() {
        if (!is_admin()) {
            return;
        }
        add_action('woocommerce_product_options_pricing', [__CLASS__, 'simple_field']);
        add_action('woocommerce_admin_process_product_object', [__CLASS__, 'save_simple']);
        add_action('woocommerce_variation_options_pricing', [__CLASS__, 'variation_field'], 20, 3);
        add_action('woocommerce_save_product_variation', [__CLASS__, 'save_variation'], 20, 2);
        add_action('add_meta_boxes_product', [__CLASS__, 'meta_box']);
    }

    private static function field_help() {
        return __('Only fill this in if you know the lowest price from before the current promotion and Price Ledger has no history for that time (for example for a promotion that started before the plugin was installed). Leave empty to use the recorded history.', 'smartsite-omnibus-price-ledger');
    }

    public static function simple_field() {
        global $product_object;
        $value = $product_object instanceof WC_Product ? $product_object->get_meta(Smartsite_Omnibus_Calculator::MANUAL_META, true) : '';
        echo '<div class="options_group ssomnibus-manual">';
        woocommerce_wp_text_input([
            'id'          => 'smartsite_omnibus_manual_reference',
            'value'       => wc_format_localized_price((string) $value),
            /* translators: %s: currency symbol */
            'label'       => sprintf(__('Omnibus reference price (%s)', 'smartsite-omnibus-price-ledger'), get_woocommerce_currency_symbol()),
            'data_type'   => 'price',
            'desc_tip'    => true,
            'description' => self::field_help(),
        ]);
        wp_nonce_field('smartsite_omnibus_manual_reference', 'smartsite_omnibus_manual_nonce');
        echo '</div>';
    }

    public static function save_simple($product) {
        if (!isset($_POST['smartsite_omnibus_manual_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['smartsite_omnibus_manual_nonce'])), 'smartsite_omnibus_manual_reference')) {
            return;
        }
        $raw = isset($_POST['smartsite_omnibus_manual_reference']) ? sanitize_text_field(wp_unslash($_POST['smartsite_omnibus_manual_reference'])) : '';
        self::store($product, $raw);
    }

    public static function variation_field($loop, $variation_data, $variation) {
        $value = get_post_meta($variation->ID, Smartsite_Omnibus_Calculator::MANUAL_META, true);
        woocommerce_wp_text_input([
            'id'            => 'smartsite_omnibus_manual_reference_' . $loop,
            'name'          => 'smartsite_omnibus_manual_reference[' . $loop . ']',
            'value'         => wc_format_localized_price((string) $value),
            /* translators: %s: currency symbol */
            'label'         => sprintf(__('Omnibus reference price (%s)', 'smartsite-omnibus-price-ledger'), get_woocommerce_currency_symbol()),
            'data_type'     => 'price',
            'wrapper_class' => 'form-row form-row-full',
            'desc_tip'      => true,
            'description'   => self::field_help(),
        ]);
    }

    public static function save_variation($variation_id, $loop) {
        $ajax_ok = wp_doing_ajax() && false !== check_ajax_referer('save-variations', 'security', false);
        $form_ok = isset($_POST['woocommerce_meta_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data');
        if (!$ajax_ok && !$form_ok) {
            return;
        }
        $all = isset($_POST['smartsite_omnibus_manual_reference']) && is_array($_POST['smartsite_omnibus_manual_reference']) ? map_deep(wp_unslash($_POST['smartsite_omnibus_manual_reference']), 'sanitize_text_field') : [];
        if (!array_key_exists($loop, $all)) {
            return;
        }
        $variation = wc_get_product($variation_id);
        if ($variation) {
            self::store($variation, (string) $all[$loop]);
            $variation->save_meta_data();
        }
    }

    private static function store($product, $raw) {
        $raw = trim((string) $raw);
        if ('' === $raw) {
            $product->delete_meta_data(Smartsite_Omnibus_Calculator::MANUAL_META);
        } else {
            $product->update_meta_data(Smartsite_Omnibus_Calculator::MANUAL_META, wc_format_decimal($raw));
        }
        Smartsite_Omnibus_Calculator::forget();
    }

    public static function meta_box() {
        add_meta_box('ssomnibus-history', __('Price history (Omnibus)', 'smartsite-omnibus-price-ledger'), [__CLASS__, 'render_box'], 'product', 'normal', 'low');
    }

    public static function render_box($post) {
        $product = wc_get_product($post->ID);
        if (!$product) {
            return;
        }
        $ids = $product->is_type('variable') ? $product->get_children() : [$product->get_id()];
        if (!$ids) {
            echo '<p>' . esc_html__('No variations yet.', 'smartsite-omnibus-price-ledger') . '</p>';
            return;
        }
        foreach (array_slice($ids, 0, 30) as $id) {
            $item = wc_get_product($id);
            if (!$item) {
                continue;
            }
            if (count($ids) > 1 || $product->is_type('variable')) {
                echo '<h4 style="margin:1em 0 .4em">' . esc_html(wp_strip_all_tags($item->get_formatted_name())) . '</h4>';
            }
            Smartsite_Omnibus_Admin::render_reference_line($id);
            Smartsite_Omnibus_Admin::render_history_table($id, 15);
        }
        if (count($ids) > 30) {
            echo '<p class="description">' . esc_html__('Only the first 30 variations are shown here. Use WP-CLI or the CSV export for the rest.', 'smartsite-omnibus-price-ledger') . '</p>';
        }
    }
}
