<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * A pénztár megrendelő gombjának felirata.
 *
 * A 45/2014. (II. 26.) Korm. rendelet 15. § (2) bekezdése szerint magának a gombnak kell
 * jeleznie, hogy a megrendelés fizetési kötelezettséggel jár; a WooCommerce „Megrendelem”
 * felirata ehhez nem elég, és a gomb fölötti szöveg vagy jelölőnégyzet sem pótolja.
 */
class MG_Checkout_Order_Button {

    const LABEL = 'Megrendelés fizetési kötelezettséggel';

    public static function init() {
        // Késői prioritás, hogy a sablon vagy más bővítmény felirata ne írja felül.
        add_filter('woocommerce_order_button_text', array(__CLASS__, 'label'), 999);
        add_action('wp_head', array(__CLASS__, 'print_style'), 99);
    }

    public static function label() {
        return self::LABEL;
    }

    /** Telefonon a felirat két sorba tör; a sablon sorköze mellett a sorok összeérnének. */
    public static function print_style() {
        if (function_exists('is_checkout') && is_checkout()) {
            echo '<style id="mg-order-button">.woocommerce-checkout form.checkout #place_order{line-height:1.4;}</style>' . "\n";
        }
    }
}
