<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shows the reference price on the storefront: next to the product price, in variation
 * details, through the [smartsite_omnibus_lowest_price] shortcode and the "Omnibus lowest price" block.
 */
final class Smartsite_Omnibus_Display {

    public static function init() {
        add_filter('woocommerce_get_price_html', [__CLASS__, 'price_html'], 20, 2);
        add_filter('woocommerce_available_variation', [__CLASS__, 'variation_data'], 20, 3);
        add_shortcode('smartsite_omnibus_lowest_price', [__CLASS__, 'shortcode']);
        add_action('init', [__CLASS__, 'register_block']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_style']);
    }

    public static function register_style() {
        wp_register_style('ssomnibus-front', SMARTSITE_OMNIBUS_URL . 'assets/front.css', [], SMARTSITE_OMNIBUS_VERSION);
        if (function_exists('is_woocommerce') && (is_woocommerce() || is_cart())) {
            wp_enqueue_style('ssomnibus-front');
        }
    }

    /**
     * The HTML message for one product, or an empty string when nothing should be shown.
     *
     * @param WC_Product $product Simple product or variation.
     * @param bool       $force   Show even if the product is not on sale (shortcode/block with show="always").
     */
    public static function message($product, $force = false) {
        if (!$product instanceof WC_Product || $product->is_type('grouped')) {
            return '';
        }
        if ($product->is_type('variable')) {
            return self::variable_message($product, $force);
        }
        $on_sale = $product->is_on_sale();
        if (!$force && !$on_sale && 'always' !== Smartsite_Omnibus_Settings::get('show_when')) {
            return '';
        }

        $ref = Smartsite_Omnibus_Calculator::reference($product->get_id());
        if (null === $ref['lowest'] || in_array($ref['status'], ['no_history', 'no_presale_history'], true)) {
            return '';
        }

        $template = Smartsite_Omnibus_Settings::text();
        if ('partial' === $ref['status']) {
            $partial = Smartsite_Omnibus_Settings::get('partial');
            if ('hide' === $partial) {
                return '';
            }
            if ('since' === $partial) {
                $template = Smartsite_Omnibus_Settings::text_partial();
            }
        }

        $display_price = wc_get_price_to_display($product, ['price' => $ref['lowest']]);
        $date          = $ref['covered_from'] ? wp_date(get_option('date_format'), $ref['covered_from']) : '';
        $text          = esc_html($template);
        $text          = str_replace(
            ['{price}', '{days}', '{date}'],
            [wc_price($display_price), esc_html((string) Smartsite_Omnibus_Settings::days()), esc_html($date)],
            $text
        );

        $html = '<span class="ssomnibus-lowest" data-status="' . esc_attr($ref['status']) . '">' . $text . '</span>';
        wp_enqueue_style('ssomnibus-front');

        return (string) apply_filters('smartsite_omnibus_message_html', $html, $product, $ref);
    }

    /**
     * Variable product: one message for the whole product only when every discounted variation
     * has the same reference price. Otherwise the message appears when a variation is selected.
     */
    private static function variable_message($product, $force) {
        $refs = [];
        foreach ($product->get_visible_children() as $child_id) {
            $child = wc_get_product($child_id);
            if (!$child || (!$force && !$child->is_on_sale() && 'always' !== Smartsite_Omnibus_Settings::get('show_when'))) {
                continue;
            }
            $message = self::message($child, $force);
            if ('' === $message) {
                return '';
            }
            $refs[(string) wp_strip_all_tags($message)] = $message;
            if (count($refs) > 1) {
                return '';
            }
        }
        return $refs ? reset($refs) : '';
    }

    public static function price_html($html, $product) {
        if ((is_admin() && !wp_doing_ajax()) || '' === (string) $html || !$product instanceof WC_Product) {
            return $html;
        }
        if (false !== strpos($html, 'ssomnibus-lowest')) {
            return $html;
        }
        if (!self::context_enabled($product)) {
            return $html;
        }
        $message = self::message($product);
        return '' === $message ? $html : $html . ' ' . $message;
    }

    /**
     * Variations whose prices are all equal get no price HTML from WooCommerce, so add the message.
     */
    public static function variation_data($data, $parent, $variation) {
        if (!Smartsite_Omnibus_Settings::get('show_single') || !$variation instanceof WC_Product) {
            return $data;
        }
        $current = isset($data['price_html']) ? (string) $data['price_html'] : '';
        if (false !== strpos($current, 'ssomnibus-lowest')) {
            return $data;
        }
        $message = self::message($variation);
        if ('' !== $message) {
            $data['price_html'] = $current . '<span class="price ssomnibus-variation">' . $message . '</span>';
        }
        return $data;
    }

    private static function context_enabled($product) {
        if ($product->is_type('variation')) {
            return (bool) Smartsite_Omnibus_Settings::get('show_single');
        }
        $is_main = is_singular('product') && (int) get_queried_object_id() === (int) $product->get_id();
        if ($is_main) {
            // Only the main price, not related products or upsells on the same page.
            return (bool) Smartsite_Omnibus_Settings::get('show_single') && !self::in_loop();
        }
        return (bool) Smartsite_Omnibus_Settings::get('show_loop');
    }

    private static function in_loop() {
        if (!function_exists('wc_get_loop_prop')) {
            return false;
        }
        $name = (string) wc_get_loop_prop('name');
        return in_array($name, ['related', 'up-sells', 'cross-sells'], true);
    }

    /**
     * [smartsite_omnibus_lowest_price id="123" show="sale|always"]
     */
    public static function shortcode($atts) {
        $atts = shortcode_atts(['id' => 0, 'show' => 'sale'], $atts, 'smartsite_omnibus_lowest_price');
        return self::render_for((int) $atts['id'], 'always' === $atts['show']);
    }

    public static function render_for($product_id, $force = false) {
        if ($product_id <= 0) {
            $product_id = (int) get_the_ID();
        }
        $product = $product_id > 0 ? wc_get_product($product_id) : null;
        if (!$product) {
            return '';
        }
        $message = self::message($product, $force);
        return '' === $message ? '' : '<p class="ssomnibus-block">' . $message . '</p>';
    }

    public static function register_block() {
        wp_register_script(
            'ssomnibus-block-editor',
            SMARTSITE_OMNIBUS_URL . 'blocks/lowest-price/index.js',
            ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components'],
            SMARTSITE_OMNIBUS_VERSION,
            true
        );
        wp_set_script_translations('ssomnibus-block-editor', 'smartsite-omnibus-price-ledger');
        register_block_type(
            SMARTSITE_OMNIBUS_DIR . 'blocks/lowest-price',
            [
                'render_callback' => [__CLASS__, 'render_block'],
            ]
        );
    }

    public static function render_block($attributes, $content, $block) {
        $product_id = !empty($attributes['productId']) ? (int) $attributes['productId'] : 0;
        if (!$product_id && isset($block->context['postId'])) {
            $product_id = (int) $block->context['postId'];
        }
        $html = self::render_for($product_id, !empty($attributes['alwaysShow']));
        if ('' === $html) {
            return '';
        }
        $wrapper = function_exists('get_block_wrapper_attributes') ? get_block_wrapper_attributes() : '';
        return '<div ' . $wrapper . '>' . $html . '</div>';
    }
}
