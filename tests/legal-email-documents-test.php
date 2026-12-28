<?php
/**
 * php tests/legal-email-documents-test.php
 * A rendelés visszaigazolásához csatolt ÁSZF és adatkezelési tájékoztató: csak a vevői
 * visszaigazoló levelekhez kerül, az oldal aktuális szövegéből készül, és hiba esetén a
 * levél dokumentum nélkül is kimegy.
 */
define('ABSPATH', __DIR__ . '/');
$checks = 0;
$log = array();
$basedir = sys_get_temp_dir() . '/mg-legal-' . getmypid();
$options = array('wp_page_for_privacy_policy' => 3);
$terms_id = 10;
$upload_error = false;
$pages = array();

function check($value, $message) { $GLOBALS['checks']++; if (!$value) throw new RuntimeException($message); }
function __($text) { return $text; }
function add_filter() {}
function apply_filters($hook, $value) { return $value; }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function wc_terms_and_conditions_page_id() { return $GLOBALS['terms_id']; }
function get_post($id) { return $GLOBALS['pages'][$id] ?? null; }
function get_permalink($page) { return 'https://bolt.test/' . $page->ID . '/'; }
function get_post_modified_time($format, $gmt, $page) { return date($format, strtotime($page->post_modified)); }
function wp_upload_dir() { return array('basedir' => $GLOBALS['basedir'], 'error' => $GLOBALS['upload_error']); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function has_blocks($content) { return strpos($content, '<!-- wp:') !== false; }
function do_blocks($content) { return $content; }
function wpautop($content) { return $content; }
function do_shortcode($content) { return str_replace('[ceg]', 'Próba Kft.', $content); }
function wp_strip_all_tags($text, $breaks = false) { return trim(strip_tags($text)); }
function wc_get_logger() { return new class { public function error($message) { $GLOBALS['log'][] = $message; } }; }
class WC_Order {}

require __DIR__ . '/../includes/class-legal-email-documents.php';

function page($id, $title, $content, $status = 'publish') {
    $GLOBALS['pages'][$id] = (object) array('ID' => $id, 'post_title' => $title, 'post_content' => $content, 'post_status' => $status, 'post_modified' => '2026-02-27 18:13:26');
}
$long = str_repeat('A vevő elfogadja a feltételeket, őrizze meg ezt a levelet. ', 60);
page(10, 'Általános Szerződési Feltételek', '<p>Szolgáltató: [ceg]</p><p>' . $long . '</p>');
page(3, 'Adatkezelés &amp; sütik', '<!-- wp:paragraph --><p>' . $long . '</p>');

try {
    // Csak a vevői visszaigazoló levelekhez, csak rendeléshez.
    $order = new WC_Order();
    foreach (array('customer_on_hold_order', 'customer_processing_order') as $email_id) {
        $files = MG_Legal_Email_Documents::attach(array('/tmp/szamla.pdf'), $email_id, $order);
        check(array_map('basename', $files) === array('szamla.pdf', 'ASZF.pdf', 'Adatkezelesi-tajekoztato.pdf'), $email_id . ': rossz csatolmányok');
        check(strpos(file_get_contents($files[1]), '%PDF-') === 0, 'az ÁSZF nem PDF');
    }
    foreach (array('new_order', 'customer_completed_order', 'customer_new_account', '') as $email_id) {
        check(MG_Legal_Email_Documents::attach(array(), $email_id, $order) === array(), $email_id . ': ide nem kell csatolmány');
    }
    check(MG_Legal_Email_Documents::attach(array(), 'customer_processing_order', null) === array(), 'rendelés nélkül nem kell');
    check(count(MG_Legal_Email_Documents::attach('', 'customer_processing_order', $order)) === 2, 'üres szöveg csatolmánylista');
    check($log === array(), 'nem várt napló: ' . implode(' | ', $log));

    // Ugyanaz a változat egyszer készül el, a módosított oldal új fájlt kap.
    $first = MG_Legal_Email_Documents::pdf_path(10, 'ASZF.pdf');
    touch($first, 1000);
    clearstatcache();
    check(filemtime(MG_Legal_Email_Documents::pdf_path(10, 'ASZF.pdf')) === 1000, 'a kész PDF-et újra legyártotta');
    $pages[10]->post_content .= '<p>Új pont.</p>';
    $second = MG_Legal_Email_Documents::pdf_path(10, 'ASZF.pdf');
    check($second !== $first && is_file($first), 'a módosított oldalnak új PDF kell');
    check(!glob(dirname($second) . '/tmp-*'), 'ideiglenes fájl maradt');

    // Hiányzó, piszkozat vagy üres oldal: a levél a többivel megy tovább.
    $pages[3]->post_status = 'draft';
    check(array_map('basename', MG_Legal_Email_Documents::attach(array(), 'customer_processing_order', $order)) === array('ASZF.pdf'), 'piszkozat nem csatolható');
    $terms_id = 0;
    check(MG_Legal_Email_Documents::attach(array('a'), 'customer_processing_order', $order) === array('a'), 'oldal nélkül a levél változatlan');
    page(3, 'Üres', '<p>rövid</p>');
    check(MG_Legal_Email_Documents::attach(array(), 'customer_processing_order', $order) === array(), 'üres oldal nem csatolható');
    page(3, 'Jó', '<p>' . $long . ' más</p>');
    $upload_error = 'nem írható';
    check(MG_Legal_Email_Documents::attach(array(), 'customer_processing_order', $order) === array(), 'írási hiba nem állíthatja meg a levelet');
    check(count($log) === 7, 'a hibák naplózása: ' . count($log));
    $upload_error = false;

    // HTML → sorok: semmi sem vész el, a lista és a címsor felismerhető.
    $lines = MG_Legal_Email_Documents::parse('<h2>Cím</h2><p>Első<br>sor &amp; „idézet” <strong>kiemelt</strong> vége</p><p><strong>Vastag cím:</strong></p><ul><li>egy</li><li><p>kettő</p></li></ul><ol><li>a</li><li>b</li></ol><script>alert(1)</script><style>p{}</style><!-- x -->');
    $flat = array_map(static function ($l) { return $l['type'] . '|' . $l['marker'] . '|' . $l['text']; }, $lines);
    check($flat === array('heading||Cím', 'text||Első', 'text||sor & „idézet” kiemelt vége', 'heading||Vastag cím:', 'item|•|egy', 'item|•|kettő', 'item|1.|a', 'item|2.|b'), 'sorok: ' . json_encode($flat, JSON_UNESCAPED_UNICODE));

    // Hosszú webcím: tördelés, nem levágás.
    $wrap = new ReflectionMethod('MG_Legal_Email_Documents', 'wrap');
    $wrap->setAccessible(true);
    $url = 'https://bolt.test/' . str_repeat('hosszú-útvonal/', 30);
    $rows = $wrap->invoke(null, new MG_Pdf_Writer(), 'Lásd: ' . $url . ' oldal', 100.0, 9.0, 'regular');
    check(implode('', array_map(static function ($r) { return str_replace(' ', '', $r); }, $rows)) === 'Lásd:' . $url . 'oldal', 'a hosszú webcím csonka');
    $writer = new MG_Pdf_Writer();
    foreach ($rows as $row) {
        check($writer->text_width($row, 9.0) <= 100.01, 'túl széles sor: ' . $row);
    }
    echo "OK – {$checks} ellenőrzés\n";
} finally {
    if (is_dir($basedir)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basedir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($basedir);
    }
}
