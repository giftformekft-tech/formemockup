<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Az elhagyott kosár bővítmény (Cart Abandonment Recovery) pénztári feliratai magyarul.
 *
 * A bővítménynek nincs magyar fordítása erre a két szövegre. Magát az üzenetet a bővítmény
 * beállításaiban lehet megadni (GDPR Settings → GDPR Message).
 */
class MG_Cart_Abandonment_Texts {

    const DOMAIN = 'woo-cart-abandonment-recovery';

    const TEXTS = array(
        'No Thanks' => 'Nem kérem',
        "You won't receive further emails from us, thank you!" => 'Rendben, nem küldünk emlékeztetőt.',
    );

    public static function init() {
        add_filter('gettext_' . self::DOMAIN, array(__CLASS__, 'translate'), 10, 2);
    }

    public static function translate($translation, $text) {
        return self::TEXTS[$text] ?? $translation;
    }
}
