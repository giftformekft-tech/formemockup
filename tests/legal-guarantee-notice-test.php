<?php
/**
 * php tests/legal-guarantee-notice-test.php            – az egységes uniós szavatossági értesítés megjelenése
 * php tests/legal-guarantee-notice-test.php --fixture  – a részletek JSON-ban (kézi megtekintéshez)
 */
define('ABSPATH', __DIR__ . '/');
define('MG_VERSION', 'teszt');
$actions = array();
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['actions'][$hook][$priority][] = $callback; }
function plugins_url($path, $file) { return 'https://forme.hu/wp-content/plugins/formemockup-main/' . $path; }
function esc_url($url) { return htmlspecialchars($url, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars($text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES); }
function run($hook) {
    $list = $GLOBALS['actions'][$hook] ?? array();
    ksort($list);
    ob_start();
    foreach ($list as $callbacks) foreach ($callbacks as $callback) call_user_func($callback);
    return ob_get_clean();
}
function check($value, $message) { if (!$value) { fwrite(STDERR, "HIBA: $message\n"); exit(1); } }

require __DIR__ . '/../includes/class-legal-guarantee-notice.php';
MG_Legal_Guarantee_Notice::init();

// Egy oldal kimenete a horgok valódi sorrendjében; az „egyszer jelenik meg” jelző oldalanként újraindul.
function page_html($hooks) {
    $flag = new ReflectionProperty('MG_Legal_Guarantee_Notice', 'done');
    $flag->setAccessible(true);
    $flag->setValue(null, false);
    $html = array();
    foreach ($hooks as $hook) $html[$hook] = run($hook);
    return $html;
}
$page = page_html(array('wp_head', 'woocommerce_after_add_to_cart_button', 'woocommerce_after_single_product', 'woocommerce_review_order_before_submit', 'astra_footer_before', 'wp_footer'));
$no_astra = page_html(array('wp_head', 'wp_footer'));
if (in_array('--fixture', $argv, true)) {
    echo json_encode($page, JSON_UNESCAPED_UNICODE);
    exit;
}

$root = dirname(__DIR__) . '/';
foreach (array('IMAGE', 'PREVIEW') as $name) {
    $size = getimagesize($root . constant('MG_Legal_Guarantee_Notice::' . $name));
    check($size && $size[0] === constant("MG_Legal_Guarantee_Notice::{$name}_WIDTH") && $size[1] === constant("MG_Legal_Guarantee_Notice::{$name}_HEIGHT"), "hiányzó kép vagy rossz méret: $name");
}

// A vásárlást indító gombok közelében és a termék alatt külön nem jelenik meg.
check($page['woocommerce_after_add_to_cart_button'] . $page['woocommerce_after_single_product'] . $page['woocommerce_review_order_before_submit'] === '', 'csak a lábléc fölött lehet');

// Minden oldalon ugyanaz a kis hivatkozás a lábléc fölött; a teljes kép csak a megnyitható ablakban van.
$image = 'formemockup-main/' . MG_Legal_Guarantee_Notice::IMAGE;
foreach (array($page['astra_footer_before'], $no_astra['wp_footer']) as $link) {
    check(substr_count($link, 'class="mg-guarantee-link"') === 1 && strpos($link, $image) !== false && strpos($link, 'Az Ön jogszabályi szavatossági jogai') !== false, 'nincs hivatkozás a lábléc fölött');
}
check(strpos($page['astra_footer_before'], '<img src="https://forme.hu/wp-content/plugins/' . $image) === false, 'a teljes kép kattintás nélkül látszik');
check(substr_count($page['wp_footer'], '<dialog') === 1 && strpos($page['wp_footer'], 'mg-guarantee-footer') === false, 'hiányzó ablak vagy dupla hivatkozás');
check(strpos($page['wp_footer'], 'Legalább kétéves szavatosság') !== false, 'a kép szövege hiányzik');

$main = file_get_contents($root . 'mockup-generator.php');
check(strpos($main, "'includes/class-legal-guarantee-notice.php'") !== false && strpos($main, 'MG_Legal_Guarantee_Notice::init()') !== false, 'a bővítmény nem tölti be az értesítést');
echo "OK: egységes uniós szavatossági értesítés\n";
