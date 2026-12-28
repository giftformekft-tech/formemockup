<?php
/**
 * php tests/checkout-order-button-test.php
 * A pénztár gombja kimondja a fizetési kötelezettséget, és más bővítmény felirata sem írja felül.
 */
define('ABSPATH', __DIR__ . '/');
$filters = array();
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$hook][$priority][] = $callback; }
function apply_filters($hook, $value) {
    $list = $GLOBALS['filters'][$hook] ?? array();
    ksort($list);
    foreach ($list as $callbacks) foreach ($callbacks as $callback) $value = call_user_func($callback, $value);
    return $value;
}
function add_action($hook, $callback, $priority = 10, $args = 1) { add_filter($hook, $callback, $priority, $args); }
function is_checkout() { return $GLOBALS['is_checkout']; }
function check($value, $message) { if (!$value) { fwrite(STDERR, "HIBA: $message\n"); exit(1); } }

require __DIR__ . '/../includes/class-checkout-order-button.php';

MG_Checkout_Order_Button::init();
add_filter('woocommerce_order_button_text', function () { return 'Sablon felirata'; }, 10);
check(apply_filters('woocommerce_order_button_text', 'Megrendelem') === 'Megrendelés fizetési kötelezettséggel', 'rossz felirat a gombon');

foreach (array(true, false) as $is_checkout) {
    ob_start();
    MG_Checkout_Order_Button::print_style();
    check((strpos(ob_get_clean(), '#place_order') !== false) === $is_checkout, 'a gomb sorköze csak a pénztárban kell');
}

$main = file_get_contents(__DIR__ . '/../mockup-generator.php');
check(strpos($main, "'includes/class-checkout-order-button.php'") !== false && strpos($main, 'MG_Checkout_Order_Button::init()') !== false, 'a bővítmény nem tölti be a gomb feliratát');
echo "OK: a megrendelő gomb felirata\n";
