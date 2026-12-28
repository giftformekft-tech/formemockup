<?php
/**
 * php tests/cart-abandonment-texts-test.php
 * Az elhagyott kosár bővítmény két pénztári felirata magyarul jelenik meg, a többi szövege változatlan.
 */
define('ABSPATH', __DIR__ . '/');
$filters = array();
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$hook] = $callback; }
function check($value, $message) { if (!$value) { fwrite(STDERR, "HIBA: $message\n"); exit(1); } }

require __DIR__ . '/../includes/class-cart-abandonment-texts.php';
MG_Cart_Abandonment_Texts::init();

check(array_keys($filters) === array('gettext_woo-cart-abandonment-recovery'), 'csak az elhagyott kosár bővítmény szövegeit érintheti');
$translate = $filters['gettext_woo-cart-abandonment-recovery'];
check($translate('No Thanks', 'No Thanks') === 'Nem kérem', 'az elutasító hivatkozás nem magyar');
check($translate("You won't receive further emails from us, thank you!", "You won't receive further emails from us, thank you!") === 'Rendben, nem küldünk emlékeztetőt.', 'a visszajelzés nem magyar');
check($translate('Beállítások', 'Settings') === 'Beállítások', 'más szöveg is megváltozott');

$main = file_get_contents(__DIR__ . '/../mockup-generator.php');
check(strpos($main, "'includes/class-cart-abandonment-texts.php'") !== false && strpos($main, 'MG_Cart_Abandonment_Texts::init()') !== false, 'a bővítmény nem tölti be a fordítást');
echo "OK: az elhagyott kosár feliratai\n";
