<?php
/*
Plugin Name: Mockup Generator – FAST WebP SAFE
Description: WebP kimenet (alfa megőrzés), 100× bulk, szín × nézet mockup, és biztonságos hibakezelés (nincs fatal).
Version: 2.46.11
Author: Shannon
*/
require_once __DIR__ . '/includes/type-description-applier.php';

if (!defined('ABSPATH')) exit;

// Plugin version constant — used for asset cache-busting across all enqueue calls.
// Increment this when deploying CSS/JS changes instead of relying on filemtime().
if (!defined('MG_VERSION')) {
    define('MG_VERSION', '2.46.11');
}

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('mg_openai_feeds_daily_refresh');
});

add_action('plugins_loaded', function(){
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function(){
            echo '<div class="notice notice-error"><p><strong>Mockup Generator – FAST WebP SAFE:</strong> A WooCommerce nincs aktiválva.</p></div>';
        });
        return;
    }
    // SAFE includes
    $files = [
        'includes/class-outlet.php',
        'includes/class-media-privacy.php',
        'includes/class-bulk-batch.php',
        'includes/class-bulk-queue.php',
        'includes/class-design-flow-rest.php',
        'includes/class-cart-name-cleaner.php',
        'includes/class-cart-pricing.php',
        'includes/class-bundle-discount.php',
        'includes/class-bundle-discount-banner.php',
        'includes/class-crosssell-manager.php',
        'includes/class-crosssell-frontend.php',
        'includes/class-gift-finder.php',
        'includes/class-gift-finder-facets.php',
        'includes/global-catalog.php',
        'includes/class-image-utils.php',
        'includes/class-category-toggle.php',
        'includes/class-category-popup.php',
        'admin/class-admin-page.php',
        'admin/class-menu-manager.php',
        'admin/class-settings-page.php',
        'admin/class-product-settings-page.php',
        'admin/class-variant-display-page.php',
        'admin/class-bundle-discount-page.php',
        'admin/class-crosssell-page.php',
        'admin/class-gift-finder-page.php',
        'admin/class-gift-finder-transfer.php',
        'admin/upload-handler.php',
        'admin/bulk-handler.php',
        'admin/class-custom-fields-page.php',
        'admin/class-surcharge-options-page.php',
        'admin/class-migration-page.php',
        'admin/migrate-design-paths.php',
        'admin/class-dedup-products-page.php',
        'admin/class-design-replace.php',


        'admin/class-maintenance-tools.php', // Bulk Delete Tools
        'includes/class-generator.php',
        'includes/class-product-creator.php',
        'includes/class-custom-fields-manager.php',
        'includes/class-personalization-import.php',
        'includes/class-variant-name-inflector.php',
        'includes/class-custom-field-product-variants.php',
        'includes/class-custom-fields-frontend.php',
        'includes/class-size-selection.php',
        'includes/class-delivery-estimate.php',
        'includes/class-variant-display-manager.php',
        'includes/class-local-stock.php',
        'admin/class-local-stock-page.php',
        'includes/class-product-image-performance.php',
        'includes/class-surcharge-manager.php',
        'includes/class-surcharge-frontend.php',
        'includes/variant-surcharge-applier.php',
        'includes/class-virtual-variant-manager.php',
        'includes/class-design-gallery.php',
        'includes/class-designer-button.php',
        'includes/class-designer-profiles.php',
        'admin/class-designer-profiles-page.php',
        'includes/class-temu-xlsx-writer.php',
        'includes/class-temu-name-filter.php',
        'includes/class-allegro-exporter.php',
        'admin/class-temu-api-image-field.php',
        'includes/class-temu-api-exporter.php',
        'admin/class-temu-export-page.php',
        'admin/class-temu-api-export-page.php',
        'admin/class-allegro-export-page.php',
        'admin/class-order-design-download.php',
        'includes/class-ai-print-generator.php',
        'includes/class-ai-redesign.php',
        'includes/class-ai-duplicate.php',
        'admin/class-order-item-editor.php',
        'admin/class-order-add-item.php',
        'admin/class-express-order-flag.php',
        'includes/class-google-merchant-feed.php',
        'includes/class-facebook-catalog-feed.php',
        'includes/class-custom-feed-manager.php',
        'includes/class-product-structured-data.php',
        'includes/class-analytics-price-fix.php',
        'includes/class-order-attribution-report.php',
        'admin/class-order-attribution-page.php',
        'includes/class-server-side-price.php',
        'includes/class-price-override.php',
        'includes/class-google-customer-reviews.php',
        'includes/class-consent-bridge.php',
        'includes/class-openai-pixel.php',
        'includes/class-purchase-recovery.php',
        'includes/class-google-ads-tracking.php',
        'includes/class-google-ads-reliability.php',
        'includes/class-google-ads-settings.php',
        'includes/class-google-ads-product-performance.php',
        'admin/class-google-ads-product-performance-page.php',
        'includes/class-facebook-pixel.php',
        'includes/class-facebook-pixel-reliability.php',
        'includes/class-facebook-pixel-settings.php',
        'includes/class-ai-seo-generator.php',
        'includes/class-ai-tag-generator.php',
        'admin/class-ai-seo-page.php',

        'includes/class-email-footer.php',
        'includes/class-legal-email-documents.php',
        'includes/class-risky-order.php',
        'includes/class-registration-bot-guard.php',
        'includes/class-checkout-order-button.php',
        'includes/class-legal-guarantee-notice.php',
        'includes/class-cart-abandonment-texts.php',
        'includes/class-catalog-integration.php',
        'includes/class-seo-meta.php',
        'includes/class-seo-category-content.php',
        'includes/class-seo-ai-visibility.php',
        'includes/class-indexnow.php',
        'admin/class-seo-settings-page.php',
        'includes/class-gmc-seo-optimizer.php',
        'includes/class-category-popularity-pins.php',
    ];
    foreach ($files as $rel) {
        $abs = plugin_dir_path(__FILE__) . $rel;
        if (!file_exists($abs)) {
            add_action('admin_notices', function() use ($rel){
                echo '<div class="notice notice-error"><p><strong>Mockup Generator – SAFE:</strong> Hiányzó fájl: '.esc_html($rel).'</p></div>';
            });
            return;
        }
        require_once $abs;
    }

    MG_Outlet::init();
    MG_Media_Privacy::init();

    add_action('wp_head', function() {
        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        echo '<script>window.isMovingMobileSummary = window.isMovingMobileSummary || false;</script>';
    }, 1);

    add_action('admin_menu', function() {
        MG_Admin_Page::add_menu_page();
        MG_Settings_Page::add_submenu_page();
        MG_Product_Settings_Page::register_dynamic_product_submenus();
        if (class_exists('MG_Custom_Fields_Page')) {
            MG_Custom_Fields_Page::add_submenu_page();
        }
        if (class_exists('MG_Variant_Display_Page')) {
            MG_Variant_Display_Page::add_submenu_page();
        }
        if (class_exists('MG_Surcharge_Options_Page')) {
            MG_Surcharge_Options_Page::add_submenu_page();
        }
        if (class_exists('MG_Bundle_Discount_Page')) {
            MG_Bundle_Discount_Page::add_submenu_page();
        }
        if (class_exists('MG_Crosssell_Page')) {
            MG_Crosssell_Page::add_submenu_page();
        }
        if (class_exists('MG_Gift_Finder_Page')) {
            MG_Gift_Finder_Page::add_submenu_page();
        }
        if (class_exists('MG_Dedup_Products_Page')) {
            MG_Dedup_Products_Page::add_submenu_page();
        }
        if (class_exists('MG_AI_SEO_Page')) {
            MG_AI_SEO_Page::add_submenu_page();
        }
        });

    if (class_exists('MG_Menu_Manager')) {
        MG_Menu_Manager::init();
    }

    if (class_exists('MG_Dedup_Products_Page')) {
        MG_Dedup_Products_Page::register_ajax();
    }

    if (class_exists('MG_Design_Replace')) {
        MG_Design_Replace::init();
    }

    add_action('add_meta_boxes', function($post_type) {
        if ($post_type !== 'product') {
            return;
        }
        remove_meta_box('postimagediv', 'product', 'side');
    }, 99);

    add_action('admin_enqueue_scripts', function($hook){
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab  = isset($_GET['mg_tab']) ? sanitize_key(wp_unslash($_GET['mg_tab'])) : '';
        $is_shell = ($hook === 'toplevel_page_mockup-generator') || ($page === 'mockup-generator');

        if (strpos($hook, 'mockup-generator') !== false || $is_shell) {
            wp_enqueue_style('mg-admin', plugins_url('assets/css/admin.css', __FILE__), [], '1.2.55');
            wp_enqueue_script('mg-admin', plugins_url('assets/js/admin.js', __FILE__), ['jquery'], '1.2.55', true);
            wp_localize_script('mg-admin', 'MG_AJAX', array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('mg_ajax_nonce')
            ));
        }

        if ($is_shell && $tab === 'variants' && class_exists('MG_Variant_Display_Page')) {
            MG_Variant_Display_Page::enqueue_assets($hook);
        }
    });

    if (class_exists('MG_Custom_Fields_Frontend')) {
        MG_Custom_Fields_Frontend::init();
    }
    if (class_exists('MG_Custom_Fields_Page')) {
        MG_Custom_Fields_Page::init();
    }
    if (class_exists('MG_Size_Selection')) {
        MG_Size_Selection::init();
    }
    if (class_exists('MG_Delivery_Estimate')) {
        MG_Delivery_Estimate::init();
    }
    if (class_exists('MG_Cart_Name_Cleaner')) {
        MG_Cart_Name_Cleaner::init();
    }
    if (class_exists('MG_Cart_Pricing')) {
        MG_Cart_Pricing::init();
    }
    if (class_exists('MG_Bundle_Discount')) {
        MG_Bundle_Discount::init();
    }
    if (class_exists('MG_Bundle_Discount_Banner')) {
        MG_Bundle_Discount_Banner::init();
    }
    if (class_exists('MG_Category_Popup')) {
        MG_Category_Popup::init();
    }
    if (class_exists('MG_Crosssell_Frontend')) {
        MG_Crosssell_Frontend::init();
    }
    if (class_exists('MG_Gift_Finder')) {
        MG_Gift_Finder::init();
    }
    if (class_exists('MG_Gift_Finder_Transfer')) {
        MG_Gift_Finder_Transfer::init();
    }
    if (class_exists('MG_Variant_Display_Manager')) {
        MG_Variant_Display_Manager::init();
    }
    if (class_exists('MG_Virtual_Variant_Manager')) {
        MG_Virtual_Variant_Manager::init();
    }
    if (class_exists('MG_Local_Stock')) {
        MG_Local_Stock::init();
    }
    if (class_exists('MG_Local_Stock_Page')) {
        MG_Local_Stock_Page::init();
    }
    if (class_exists('MG_Product_Image_Performance')) {
        MG_Product_Image_Performance::init();
    }
    if (class_exists('MG_Surcharge_Frontend')) {
        MG_Surcharge_Frontend::init();
    }
    if (class_exists('MG_Design_Gallery')) {
        MG_Design_Gallery::init();
    }
    if (class_exists('MG_Designer_Button')) {
        MG_Designer_Button::init();
    }
    if (class_exists('MG_Designer_Profiles')) {
        MG_Designer_Profiles::init();
    }
    if (class_exists('MG_Designer_Profiles_Page')) {
        MG_Designer_Profiles_Page::init();
    }
    if (class_exists('MG_Bulk_Queue')) {
        MG_Bulk_Queue::init();
    }
    if (class_exists('MG_Design_Flow_Rest')) {
        MG_Design_Flow_Rest::init();
    }
    if (class_exists('MG_Migration_Admin_Page')) {
        MG_Migration_Admin_Page::init_auto_migration();
    }
    if (class_exists('MG_Temu_Export_Page')) {
        MG_Temu_Export_Page::init();
    }
    if (class_exists('MG_Temu_API_Image_Field')) {
        MG_Temu_API_Image_Field::init();
    }
    if (class_exists('MG_Temu_API_Export_Page')) {
        MG_Temu_API_Export_Page::init();
    }
    if (class_exists('MG_Allegro_Export_Page')) {
        MG_Allegro_Export_Page::init();
    }
    if (class_exists('MG_Order_Design_Download')) {
        MG_Order_Design_Download::init();
        MG_AI_Print_Generator::init();
    }
    if (class_exists('MG_AI_Redesign')) {
        MG_AI_Redesign::init();
    }
    if (class_exists('MG_AI_Duplicate')) {
        MG_AI_Duplicate::init();
    }
    if (class_exists('MG_Order_Item_Editor')) {
        MG_Order_Item_Editor::init();
    }
    if (class_exists('MG_Order_Add_Item')) {
        MG_Order_Add_Item::init();
    }
    if (class_exists('MG_Express_Order_Flag')) {
        MG_Express_Order_Flag::init();
    }
    if (class_exists('MG_Google_Merchant_Feed')) {
        MG_Google_Merchant_Feed::init();
    }
    if (class_exists('MG_Facebook_Catalog_Feed')) {
        MG_Facebook_Catalog_Feed::init();
    }
    if (class_exists('MG_Custom_Feed_Manager')) {
        MG_Custom_Feed_Manager::init();
    }
    if (class_exists('MG_Product_Structured_Data')) {
        MG_Product_Structured_Data::init();
    }
    if (class_exists('MG_Analytics_Price_Fix')) {
        MG_Analytics_Price_Fix::init();
    }
    if (class_exists('MG_Server_Side_Price')) {
        MG_Server_Side_Price::init();
    }
    if (class_exists('MG_Price_Override')) {
        MG_Price_Override::init();
    }
    if (class_exists('MG_Google_Customer_Reviews')) {
        MG_Google_Customer_Reviews::init();
    }
    if (class_exists('MG_Consent_Bridge')) {
        MG_Consent_Bridge::init();
    }
    MG_OpenAI_Pixel::init();
    MG_Order_Attribution_Report::init();
    MG_Order_Attribution_Page::init();
    if (class_exists('MG_Purchase_Recovery')) {
        MG_Purchase_Recovery::init();
    }
    if (class_exists('MG_Google_Ads_Tracking')) {
        MG_Google_Ads_Tracking::init();
    }
    if (class_exists('MG_Google_Ads_Reliability')) {
        MG_Google_Ads_Reliability::init();
    }
    if (class_exists('MG_Google_Ads_Settings')) {
        MG_Google_Ads_Settings::init();
    }
    if (class_exists('MG_Google_Ads_Product_Performance')) {
        MG_Google_Ads_Product_Performance::init();
    }
    if (class_exists('MG_Google_Ads_Product_Performance_Page')) {
        MG_Google_Ads_Product_Performance_Page::init();
    }
    if (class_exists('MG_Facebook_Pixel')) {
        MG_Facebook_Pixel::init();
    }
    if (class_exists('MG_Facebook_Pixel_Reliability')) {
        MG_Facebook_Pixel_Reliability::init();
    }
    if (class_exists('MG_Facebook_Pixel_Settings')) {
        MG_Facebook_Pixel_Settings::init();
    }
    if (class_exists('MG_AI_SEO_Generator')) {
        MG_AI_SEO_Generator::init();
    }
    if (class_exists('MG_AI_Tag_Generator')) {
        MG_AI_Tag_Generator::init();
    }
    if (class_exists('MG_AI_SEO_Page')) {
        MG_AI_SEO_Page::init();
    }
    if (class_exists('MG_Email_Footer')) {
        MG_Email_Footer::init();
    }
    if (class_exists('MG_Legal_Email_Documents')) {
        MG_Legal_Email_Documents::init();
    }
    if (class_exists('MG_Risky_Order')) {
        MG_Risky_Order::init();
    }
    if (class_exists('MG_Registration_Bot_Guard')) {
        MG_Registration_Bot_Guard::init();
    }
    if (class_exists('MG_Checkout_Order_Button')) {
        MG_Checkout_Order_Button::init();
    }
    if (class_exists('MG_Legal_Guarantee_Notice')) {
        MG_Legal_Guarantee_Notice::init();
    }
    if (class_exists('MG_Cart_Abandonment_Texts')) {
        MG_Cart_Abandonment_Texts::init();
    }

    // Ensure WooCommerce boots the email system when an order moves to "manufacturing".
    // Without this, WC never instantiates WC_Emails on that status change, so the
    // MG_Manufacturing_Email constructor (which hooks its trigger) never runs and no mail is sent.
    add_filter('woocommerce_email_actions', function($actions) {
        $actions[] = 'woocommerce_order_status_manufacturing';
        return $actions;
    });

    // Manufacturing email – registered inside the filter so WC_Email is guaranteed to be loaded
    add_filter('woocommerce_email_classes', function($email_classes) {
        $file = plugin_dir_path(__FILE__) . 'includes/class-manufacturing-email.php';
        if (file_exists($file) && !class_exists('MG_Manufacturing_Email')) {
            require_once $file;
        }
        if (class_exists('MG_Manufacturing_Email')) {
            $email_classes['MG_Manufacturing_Email'] = new MG_Manufacturing_Email();
        }
        return $email_classes;
    });
    if (class_exists('MG_Catalog_Integration')) {
        MG_Catalog_Integration::init();
    }
    if (class_exists('MG_Category_Toggle')) {
        MG_Category_Toggle::init();
    }
    if (class_exists('MG_GMC_SEO_Optimizer')) {
        MG_GMC_SEO_Optimizer::init();
    }
    if (class_exists('MG_SEO_Meta')) {
        MG_SEO_Meta::init();
        foreach (array('MG_SEO_Category_Content', 'MG_SEO_AI_Visibility', 'MG_IndexNow', 'MG_SEO_Settings_Page') as $mg_seo_class) {
            if (class_exists($mg_seo_class)) {
                $mg_seo_class::init();
            }
        }
    }
    if (class_exists('MG_Category_Popularity_Pins')) {
        MG_Category_Popularity_Pins::init();
    }
    // Supplier Export — loaded separately so a missing file won't kill the plugin
    $supplier_export_file = plugin_dir_path(__FILE__) . 'includes/class-supplier-export.php';
    if (file_exists($supplier_export_file)) {
        require_once $supplier_export_file;
        if (class_exists('MG_Supplier_Export')) {
            MG_Supplier_Export::init();
        }
    }
    // Production list (PDF) — optional the same way: only the orders list uses it
    $production_list_files = array(
        plugin_dir_path(__FILE__) . 'includes/class-pdf-writer.php',
        plugin_dir_path(__FILE__) . 'includes/class-production-list.php',
    );
    if (is_admin() && count(array_filter($production_list_files, 'file_exists')) === count($production_list_files)) {
        foreach ($production_list_files as $production_list_file) {
            require_once $production_list_file;
        }
        MG_Production_List::init();
    }
}, 20);

if (class_exists('MG_Variant_Display_Page')) {
    add_action('admin_enqueue_scripts', array('MG_Variant_Display_Page', 'enqueue_assets'));
}
