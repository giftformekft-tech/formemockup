<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class MG_Server_Side_Price
 * 
 * Simple CSS-based solution: Hide price until JavaScript sets the correct value.
 * Structured data (JSON-LD) already provides correct prices to Google bot.
 */
class MG_Server_Side_Price {

    public static function init() {
        // ALWAYS hook logic that handles the price display if parameter is present
        add_filter('woocommerce_get_price_html', array(__CLASS__, 'modify_price_html'), 10, 2);

        // Output inline CSS to hide price until JS loads (fallback for direct links without param)
        add_action('wp_head', array(__CLASS__, 'output_price_hiding_css'), 1);
        
        // Output inline JS to immediately show price after variant-display.js runs
        add_action('wp_footer', array(__CLASS__, 'output_price_reveal_js'), 999);
    }

    /**
     * Modifies the price HTML server-side if a specific variant type is requested.
     * 
     * @param string $price_html
     * @param WC_Product $product
     * @return string
     */
    public static function modify_price_html($price_html, $product) {
        if (class_exists('MG_Outlet') && MG_Outlet::is_outlet($product)) return $price_html;
        if (is_admin() && !defined('DOING_AJAX')) {
            return $price_html;
        }

        // A termékoldal saját ára rögtön a megnyíló terméktípusé, ne a termék
        // (legolcsóbb típushoz tartozó) alapára.
        $initial_price = self::get_page_price($product);
        if ($initial_price > 0) {
            return wc_price($initial_price);
        }

        // Check for mg_type parameter or Virtual Permalink type
        $type_slug = class_exists('MG_Virtual_Variant_Manager') ? MG_Virtual_Variant_Manager::get_type_from_request() : (isset($_GET['mg_type']) ? sanitize_text_field($_GET['mg_type']) : '');
        
        if (empty($type_slug)) {
            return $price_html;
        }

        // Get functionality to retrieve catalog price
        if (!function_exists('mg_get_global_catalog')) {
            return $price_html;
        }

        $catalog = mg_get_global_catalog();
        if (empty($catalog) || !isset($catalog[$type_slug])) {
            return $price_html;
        }

        $type_data = $catalog[$type_slug];
        $price = isset($type_data['price']) ? (float) $type_data['price'] : 0.0;

        if ($price > 0) {
            // We return the formatted price for this variant
            return wc_price($price);
        }

        return $price_html;
    }

    /** A megnyitott termékoldal kezdő ára, vagy 0, ha a termék nem ezé az oldalé. */
    private static function get_page_price($product) {
        if (!$product instanceof WC_Product || !did_action('wp') || !function_exists('is_product') || !is_product()
            || (int) $product->get_id() !== (int) get_queried_object_id()
            || !class_exists('MG_Virtual_Variant_Manager')) {
            return 0.0;
        }
        $selection = MG_Virtual_Variant_Manager::get_initial_selection($product);
        return floatval($selection['price'] ?? 0);
    }

    public static function output_price_hiding_css() {
        if (class_exists('MG_Outlet') && MG_Outlet::is_outlet(get_queried_object_id())) return;

        if (!function_exists('is_product') || !is_product()) {
            return;
        }

        // A szerver már a helyes árat írja ki, nincs mit elrejteni.
        if (self::get_page_price(wc_get_product(get_queried_object_id())) > 0) {
            return;
        }
        
        $requested_type = class_exists('MG_Virtual_Variant_Manager') ? MG_Virtual_Variant_Manager::get_type_from_request() : (isset($_GET['mg_type']) ? sanitize_text_field($_GET['mg_type']) : '');
        if ($requested_type) {
            return;
        }
        ?>
        <style id="mg-price-hide">
            /* Hide price until JavaScript sets correct variant price */
            .product .price,
            .product_meta { 
                opacity: 0 !important;
            }
            /* Show after JS marks ready */
            .mg-variant-ready .price,
            .mg-variant-ready .product_meta {
                opacity: 1 !important;
                transition: opacity 0.2s;
            }
        </style>
        <?php
    }

    public static function output_price_reveal_js() {
        if (class_exists('MG_Outlet') && MG_Outlet::is_outlet(get_queried_object_id())) return;
        if (!is_product()) {
            return;
        }
        ?>
        <script>
        (function() {
            // Force immediate variant sync if mg_type parameter present
            var urlParams = new URLSearchParams(window.location.search);
            var mgType = urlParams.get('mg_type');
            
            // Always ensure price is revealed eventually
            // Wait for variant-display.js to load and mark ready
            var checkReady = setInterval(function() {
                if (document.querySelector('.mg-variant-ready')) {
                    clearInterval(checkReady);
                }
                // Fallback: show price after 1 second even if not marked ready
            }, 50);
            
            setTimeout(function() {
                clearInterval(checkReady);
                // Force show if still hidden
                var priceEl = document.querySelector('.product .price');
                if (priceEl && window.getComputedStyle(priceEl).opacity === '0') {
                    document.querySelector('.product').classList.add('mg-variant-ready');
                    // Also force opacity style just in case
                    priceEl.style.opacity = '1';
                    var metaEl = document.querySelector('.product_meta');
                    if (metaEl) metaEl.style.opacity = '1';
                }
            }, 1000);
            
            if (mgType) {
                 // Additional logic for mgType if needed (syncing)
            }
        })();
        </script>
        <?php
    }
}
