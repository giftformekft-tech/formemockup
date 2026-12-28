<?php
/**
 * php tests/cart-price-guard-test.php
 * A kosár árait nem döntheti el a látogató: sem az URL-ben küldött típus, sem
 * egy magára hagyott cross-sell tétel. Az egyedi mezők felára nem veszhet el.
 */
define('ABSPATH', __DIR__ . '/');
$checks = 0;
$state = array('page' => 0, 'wp' => 1, 'doing' => '', 'options' => array());
function check($value, $message) { $GLOBALS['checks']++; if (!$value) throw new RuntimeException($message); }
function __($text) { return $text; }
function is_admin() { return false; }
function did_action($hook) { return $GLOBALS['state']['wp']; }
function doing_action($hook) { return $GLOBALS['state']['doing'] === $hook; }
function is_product() { return $GLOBALS['state']['page'] > 0; }
function get_queried_object_id() { return $GLOBALS['state']['page']; }
function get_option($key, $default = false) { return $GLOBALS['state']['options'][$key] ?? $default; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_title($value) { return strtolower(trim((string) $value)); }
function wp_list_pluck($list, $field) { return array_column($list, $field); }
function WC() { return $GLOBALS['wc']; }
class WC_Product {
    public $id; public $price;
    public function __construct($id, $price) { $this->id = $id; $this->price = $price; }
    public function get_id() { return $this->id; }
    public function get_parent_id() { return 0; }
    public function get_price() { return $this->price; }
}
class FakeCart {
    public $cart_contents = array(); public $fees = array();
    public function get_cart() { return $this->cart_contents; }
    public function add_fee($name, $amount, $taxable) {
        // A WooCommerce azonos névből csak az elsőt fogadja el.
        if (!isset($this->fees[$name])) $this->fees[$name] = $amount;
    }
}
class MG_Variant_Display_Manager {
    public static function get_catalog_index() { return array('sapka' => array('label' => 'Sapka')); }
}
class MG_Crosssell_Manager {
    public static $active = array('r1', 'r2');
    public static function get_matching_rules($item) {
        return array_map(function ($id) { return array('id' => $id); }, ($item['mg_product_type'] ?? '') === 'polo' ? self::$active : array());
    }
}
require dirname(__DIR__) . '/includes/class-price-override.php';
require dirname(__DIR__) . '/includes/class-crosssell-frontend.php';

/* --- Az URL-ben küldött típus csak a megnyitott termékoldalon számít --- */
$applies = new ReflectionMethod('MG_Price_Override', 'applies_to_url_type');
$applies->setAccessible(true);
$wc = (object) array('cart' => new FakeCart());
$page_product = new WC_Product(10, 5990);
$cart_product = new WC_Product(10, 5990);
$wc->cart->cart_contents = array('a' => array('product_id' => 10, 'data' => $cart_product, 'mg_custom_fields_base_price' => 5990));
$_GET['mg_type'] = 'vaszontaska';
check(!$applies->invoke(null, $page_product), 'cart, checkout and Store API ignore the URL type');
check(MG_Price_Override::override_price(5990, $cart_product) === 5990, 'price stays outside product pages');
$state['page'] = 10;
check($applies->invoke(null, $page_product), 'the opened product page follows the URL type');
check(!$applies->invoke(null, $cart_product), 'the cart copy of the opened product does not');
check(!$applies->invoke(null, new WC_Product(11, 5990)), 'another product on the page does not');
$state['wp'] = 0;
check(!$applies->invoke(null, $page_product), 'nothing applies before the main query');
$state['wp'] = 1;
unset($_GET['mg_type']);
check(!$applies->invoke(null, $page_product), 'no parameter, no override');
$state['page'] = 0;

/* --- Egyedi mező felára --- */
$stored = new ReflectionMethod('MG_Price_Override', 'stored_cart_price');
$stored->setAccessible(true);
$line = array('mg_custom_fields_base_price' => 5990, 'mg_custom_fields_total_surcharge' => 700);
check($stored->invoke(null, $line) === 6690.0, 'surcharge is part of the cart price');
$state['doing'] = 'woocommerce_before_calculate_totals';
check($stored->invoke(null, $line) === 5990.0, 'surcharge is not added twice while totals are computed');
$state['doing'] = '';
check($stored->invoke(null, array('mg_custom_fields_base_price' => 5990)) === 5990.0, 'plain item keeps its price');
check($stored->invoke(null, array()) === 0.0, 'unknown price is not overridden');

/* --- Cross-sell kedvezmény --- */
function fees($items) {
    $cart = new FakeCart();
    $cart->cart_contents = $items;
    MG_Crosssell_Frontend::apply_crosssell_discount($cart);
    return array_values($cart->fees);
}
function source($quantity, $design = 1) { return array('product_id' => 10, 'mg_design_id' => $design, 'mg_product_type' => 'polo', 'quantity' => $quantity, 'data' => new WC_Product(10, 5990)); }
function cross($quantity, $rule = 'r1', $discount = 1000, $price = 4990) {
    return array('product_id' => 10, 'mg_design_id' => 1, 'mg_product_type' => 'sapka', 'quantity' => $quantity, 'data' => new WC_Product(10, $price),
        'mg_crosssell_rule_id' => $rule, 'mg_crosssell_discount_amount' => $discount);
}
check(fees(array(source(1), cross(1))) === array(-1000.0), 'one source, one discount');
check(fees(array(source(1), cross(5))) === array(-1000.0), 'discount limited to the number of source items');
check(fees(array(source(2), cross(5))) === array(-2000.0), 'two sources, two discounts');
check(fees(array(cross(1))) === array(), 'no discount once the source is removed');
check(fees(array(source(1, 2), cross(1))) === array(), 'another design is not a source');
check(fees(array(source(1), cross(1), cross(1, 'r2', 500))) === array(-1500.0), 'same-named discounts are summed');
check(fees(array(source(1), cross(1, 'r1', 9000, 4990))) === array(-4990.0), 'discount never exceeds the item price');
MG_Crosssell_Manager::$active = array('r2');
check(fees(array(source(1), cross(1))) === array(), 'a removed rule gives no discount');

echo "Cart price guard: $checks assertions passed\n";
