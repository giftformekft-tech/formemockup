<?php
/**
 * php tests/production-list-test.php [output.pdf]
 * Production list with WordPress/WooCommerce doubles: rows read from the
 * orders, the bulk action's guards, and a real PDF (checked with pdftotext
 * when it is installed). Pass a path to keep the PDF for a look.
 */
define('ABSPATH', __DIR__);
$meta = $orders = $options = $transients = array();
$can = true;
$dir = sys_get_temp_dir() . '/mg-prodlist-' . bin2hex(random_bytes(4));
mkdir($dir);

function __($s) { return $s; }
function esc_html__($s) { return htmlspecialchars($s, ENT_QUOTES); }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function absint($v) { return abs((int) $v); }
$budget = null;
function apply_filters($hook, $value, ...$args) {
    return $hook === 'mg_production_list_preview_budget' && $GLOBALS['budget'] !== null ? $GLOBALS['budget'] : $value;
}
function add_filter(...$args) {}
function add_action(...$args) {}
function current_user_can($cap) { return $GLOBALS['can']; }
function get_current_user_id() { return 3; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function wp_date($format) { return date($format, 1797340320); }
function wp_strip_all_tags($s) { return strip_tags((string) $s); }
function sanitize_title($s) { return strtolower(trim((string) $s)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_normalize_path($p) { return str_replace('\\', '/', (string) $p); }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function wp_upload_dir() { return array('basedir' => $GLOBALS['dir'], 'baseurl' => 'https://shop.test/uploads'); }
function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function get_attached_file($id) { return ''; }
function is_wp_error($v) { return false; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function wc_get_product($id) { return false; }
function wp_get_image_editor($path) {
    $GLOBALS['editor_calls'][] = $path;
    return new class($path) {
        private $image;
        public function __construct($path) { $this->image = imagecreatefrompng($path); imagesavealpha($this->image, true); }
        public function resize($w, $h, $crop) {
            $scaled = imagescale($this->image, $w, (int) round(imagesy($this->image) * $w / imagesx($this->image)));
            imagesavealpha($scaled, true);
            $this->image = $scaled;
            return true;
        }
        public function save($file, $mime) { imagepng($this->image, $file); return array('path' => $file); }
    };
}

class WC_Order_Item_Product {
    public $id; public $name; public $qty; public $product_id; public $meta;
    public function __construct($id, $name, $qty, $product_id, array $meta) {
        $this->id = $id; $this->name = $name; $this->qty = $qty; $this->product_id = $product_id; $this->meta = $meta;
    }
    public function get_id() { return $this->id; }
    public function get_name() { return $this->name; }
    public function get_quantity() { return $this->qty; }
    public function get_product_id() { return $this->product_id; }
    public function get_variation_id() { return 0; }
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public function get_meta_data() {
        $list = array();
        foreach ($this->meta as $key => $value) {
            $list[] = new class($key, $value) {
                private $data;
                public function __construct($key, $value) { $this->data = array('key' => $key, 'value' => $value); }
                public function get_data() { return $this->data; }
            };
        }
        return $list;
    }
}
class Test_Order {
    public $id; public $created; public $items; public $note = '';
    public function __construct($id, $created, array $items) { $this->id = $id; $this->created = $created; $this->items = $items; }
    public function get_customer_note() { return $this->note; }
    public function get_id() { return $this->id; }
    public function get_order_number() { return (string) $this->id; }
    public function get_date_created() { return new DateTime($this->created); }
    public function get_items() { return $this->items; }
}
class MG_Variant_Display_Manager {
    public static function get_catalog_index() {
        return array(
            'ferfi-polo' => array('label' => 'Férfi póló', 'sizes' => array('S', 'M', 'L', 'XL', '2XL', '3XL'), 'colors' => array(
                'fekete' => array('label' => 'Fekete', 'hex' => '#111111'),
                'kiralykek' => array('label' => 'Királykék', 'hex' => '#1f3fa8'),
            )),
            'noi-pulcsi' => array('label' => 'Női kapucnis pulóver', 'colors' => array(
                'halvany-rozsaszin' => array('label' => 'Halvány rózsaszín', 'hex' => '#f4c6d0'),
            )),
        );
    }
}
class MG_Surcharge_Manager {
    public static function get_surcharges($only_active = false) {
        return array(array('name' => 'Expressz gyártás'), array('name' => 'Nagy méretű nyomat'));
    }
}
class MG_Outlet {
    public static function is_outlet_item($item) { return $item->get_meta('_mg_outlet') === 'yes'; }
}

require __DIR__ . '/../admin/class-dashboard-page.php';
require __DIR__ . '/../admin/class-order-design-download.php';
require __DIR__ . '/../includes/class-pdf-writer.php';
require __DIR__ . '/../includes/class-production-list.php';

$passed = 0;
function check($cond, $label) {
    if (!$cond) { fwrite(STDERR, "FAIL - $label\n"); exit(1); }
    $GLOBALS['passed']++;
}

/** A transparent print file with a colored shape, like a real design. */
function make_design($file, array $rgb) {
    $image = imagecreatetruecolor(600, 720);
    imagesavealpha($image, true);
    imagealphablending($image, false);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledellipse($image, 300, 360, 420, 520, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
    imagefilledrectangle($image, 200, 300, 400, 420, imagecolorallocate($image, 255, 255, 255));
    imagepng($image, $file);
}
make_design("$dir/macska.png", array(240, 170, 30));
make_design("$dir/anya.png", array(200, 40, 90));
$meta[11] = array('_mg_last_design_path' => "$dir/macska.png");
$meta[12] = array('_mg_last_design_path' => "$dir/anya.png");

$variant = function ($type, $type_label, $color, $color_label, $size) {
    return array(
        'Terméktípus' => $type_label, 'Szín' => $color_label, 'Méret' => $size,
        'mg_product_type' => $type, 'mg_color' => $color, 'mg_size' => $size,
    );
};
$orders[5002] = new Test_Order(5002, '2026-12-14 09:30:00', array(
    new WC_Order_Item_Product(1, 'Világ legjobb anyukája – ajándék póló anyák napjára és születésnapra', 2, 12,
        $variant('noi-pulcsi', 'Női kapucnis pulóver', 'halvany-rozsaszin', 'Halvány rózsaszín', 'xl') + array(
            'Expressz gyártás' => '990 Ft',
            '_mg_custom_fields' => array(array('id' => 'nev', 'label' => 'Név a mintán', 'value' => 'Erzsébet <b>néni</b>')),
        )),
    new WC_Order_Item_Product(2, 'Őrült macskás hölgy', 1, 11, $variant('ferfi-polo', 'Férfi póló', 'kiralykek', 'Királykék', '3XL')),
    new WC_Order_Item_Product(3, 'Törölt tétel', 0, 11, $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'M')),
));
$orders[5001] = new Test_Order(5001, '2026-12-13 18:00:00', array(
    new WC_Order_Item_Product(4, 'Őrült macskás hölgy', 1, 11, $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'M')),
));
$orders[5003] = new Test_Order(5003, '2026-12-14 11:00:00', array(
    // A type deleted from the catalog since: the labels saved on the line are used.
    new WC_Order_Item_Product(5, 'Horgász bögre', 1, 99, $variant('bogre', 'Bögre', 'feher', 'Fehér', '3 dl')),
    new WC_Order_Item_Product(6, 'Outlet póló', 1, 98, $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'L') + array('_mg_outlet' => 'yes')),
));

$orders[5004] = new Test_Order(5004, '2026-12-15 08:00:00', array(
    new WC_Order_Item_Product(7, 'Horgász póló', 3, 11, $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'M')),
    new WC_Order_Item_Product(8, 'Horgász póló', 2, 11, $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'XL')),
    new WC_Order_Item_Product(9, 'Horgász póló', 1, 11, $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'S')),
));

$orders[5002]->note = "Kérem péntekig küldjék el, szülinapra lesz!\n  Ha a rózsaszín nincs, jó a <b>fehér</b> is.";

// 1. Rows: oldest order first, labels from the catalog, notes, skipped lines.
$list = MG_Production_List::collect(array(5004, 5002, 5003, 5001, 4040));
check(array_column($list, 'number') === array('5001', '5002', '5003', '5004'), 'orders sorted by date, unknown order ignored');
check($list[1]['date'] === '2026.12.14.' && count($list[1]['items']) === 2, 'zero quantity line left out');
$row = $list[1]['items'][0];
check($row['type'] === 'Női kapucnis pulóver' && $row['color'] === 'Halvány rózsaszín' && $row['color_hex'] === '#f4c6d0', 'type and color labels from the catalog');
check($row['size'] === 'XL' && $list[1]['items'][1]['size'] === '3XL' && $row['qty'] === 2, 'size shown uppercase, quantity kept');
check($row['notes'] === array('Expressz gyártás', 'Név a mintán: Erzsébet néni'), 'surcharge and custom field as notes');
check($row['design_path'] === "$dir/anya.png", 'design file of the product');
$mug = $list[2]['items'][0];
check($mug['type'] === 'Bögre' && $mug['color'] === 'Fehér' && $mug['size'] === '3 dl' && $mug['design_path'] === '', 'deleted type falls back to the saved labels');
$outlet = $list[2]['items'][1];
check(strpos($outlet['notes'][0], 'OUTLET') === 0 && $outlet['design_path'] === '', 'outlet line marked, no design');

check($list[1]['note'] === 'Kérem péntekig küldjék el, szülinapra lesz! Ha a rózsaszín nincs, jó a fehér is.' && $list[0]['note'] === '', 'customer note kept as one plain line, empty when there is none');

// 1b. Summary: the same garment added up across orders, sizes in shelf order, outlet apart.
$summary = MG_Production_List::summarize($list);
$flat = array_map(static function ($r) { return $r['qty'] . ' ' . $r['type'] . ' ' . $r['color'] . ' ' . $r['size']; }, $summary['rows']);
check($flat === array(
    '1 Bögre Fehér 3 dl',
    '1 Férfi póló Fekete S',
    '4 Férfi póló Fekete M',
    '2 Férfi póló Fekete XL',
    '1 Férfi póló Királykék 3XL',
    '2 Női kapucnis pulóver Halvány rózsaszín XL',
), 'summary adds up type + color + size: ' . implode(' | ', $flat));
check($summary['pieces'] === 11 && $summary['outlet'] === 1, 'outlet piece counted apart from the garments needed');

// 2. PDF: valid file, every row and Hungarian letter readable.
$editor_calls = array();
$pdf = MG_Production_List::render_pdf($list);
check(strpos($pdf, '%PDF-1.4') === 0 && substr(rtrim($pdf), -5) === '%%EOF', 'PDF header and trailer');
check(substr_count($pdf, '/Subtype /Image') === 3, 'one preview per design and garment color');
check(count($editor_calls) === 2, 'each design scaled down once');
MG_Production_List::render_pdf($list);
check(count($editor_calls) === 2, 'previews reused from the cache');
preg_match('/startxref\n(\d+)/', $pdf, $m);
check(substr($pdf, (int) $m[1], 4) === 'xref', 'xref offset points at the table');
$file = $argv[1] ?? "$dir/list.pdf";
file_put_contents($file, $pdf);
$pdftotext = trim((string) shell_exec('command -v pdftotext 2>/dev/null'));
if ($pdftotext !== '') {
    $text = (string) shell_exec(escapeshellarg($pdftotext) . ' -layout ' . escapeshellarg($file) . ' - 2>&1');
    foreach (array('Gyártási lista', '4 rendelés · 8 tétel · 12 db', 'Összesítő – miből mennyi kell', 'Összesen 11 db', 'Outlet (kész) termék: 1 db', '#5001', '#5002', '#5003', 'Női kapucnis pulóver',
        'Halvány', 'rózsaszín', 'Királykék', 'Őrült macskás hölgy', '3XL', 'Expressz gyártás', 'Név a mintán: Erzsébet néni',
        'tétel 2/2', 'Kész') as $needle) {
        check(strpos($text, $needle) !== false, 'PDF text contains "' . $needle . '"');
    }
    check(preg_match('~^\s*1 ?/ ?1\s*$~m', $text) === 1, 'page number at the bottom');
    check(substr_count($text, 'Megjegyzés') === 1 && strpos($text, 'szülinapra lesz! Ha a rózsaszín nincs, jó a fehér is.') !== false, 'customer note printed once, only under its order');
    check(strpos($text, 'Syntax Error') === false && strpos($text, 'Syntax Warning') === false, 'no PDF syntax problems');
}

// 2b. Out of time for new previews: a preview made earlier is still used, the line's
// mockup stands in for a design without one, and nothing new is scaled down.
make_design("$dir/uj1.png", array(30, 160, 90));
make_design("$dir/uj2.png", array(90, 60, 200));
$meta[21] = array('_mg_last_design_path' => "$dir/uj1.png");
$meta[22] = array('_mg_last_design_path' => "$dir/uj2.png");
mkdir("$dir/mg_mockups/SKU22", 0777, true);
make_design("$dir/mg_mockups/SKU22/SKU22_ferfi-polo_fekete_front.png", array(10, 10, 10));
$black_tee = $variant('ferfi-polo', 'Férfi póló', 'fekete', 'Fekete', 'L');
$orders[6001] = new Test_Order(6001, '2026-12-16 08:00:00', array(
    new WC_Order_Item_Product(21, 'Új minta mockup nélkül', 1, 21, $black_tee),
    // Saved with another scheme and host than the uploads URL has today.
    new WC_Order_Item_Product(22, 'Új minta mockuppal', 1, 22, $black_tee + array('mg_preview_url' => 'http://www.shop.test/uploads/mg_mockups/SKU22/SKU22_ferfi-polo_fekete_front.png?v=5')),
    new WC_Order_Item_Product(23, 'Őrült macskás hölgy', 1, 11, $black_tee + array('mg_preview_url' => 'https://shop.test/uploads/mg_mockups/nincs/ilyen.webp')),
    new WC_Order_Item_Product(24, 'Kilógó útvonal', 1, 0, $black_tee + array('mg_preview_url' => 'https://shop.test/uploads/../macska.png')),
));
$late = MG_Production_List::collect(array(6001));
check(array_column($late[0]['items'], 'mockup_path') === array('', "$dir/mg_mockups/SKU22/SKU22_ferfi-polo_fekete_front.png", '', ''), 'mockup file found by its path under uploads only');
$budget = 0.0;
$editor_calls = array();
$pdf = MG_Production_List::render_pdf($late);
check($editor_calls === array(), 'no new preview once the time is up');
check(substr_count($pdf, '/Subtype /Image') === 2, 'earlier preview and mockup still printed, got ' . substr_count($pdf, '/Subtype /Image'));
$budget = null;
$pdf = MG_Production_List::render_pdf($late);
check($editor_calls === array("$dir/uj1.png", "$dir/uj2.png") && substr_count($pdf, '/Subtype /Image') === 3, 'with time left every design gets its own preview');

// 2c. A big mockup is scaled down before it goes into the PDF.
$big = imagecreatetruecolor(1200, 900);
imagepng($big, "$dir/big.png");
$info = getimagesizefromstring(MG_Production_List::flatten_to_jpeg("$dir/big.png", '#ffffff'));
check($info[0] === 256 && $info[1] === 192, 'pictures capped at 256 px');
check(MG_Production_List::flatten_to_jpeg("$dir/missing.png", '#ffffff') === '', 'unreadable picture gives no image');

// 3. Long lists break onto pages, an order is not split when it fits on one.
$many = array();
for ($i = 0; $i < 30; $i++) {
    $many[] = array('id' => 7000 + $i, 'number' => (string) (7000 + $i), 'date' => '2026.12.01.', 'items' => array_fill(0, 3, $list[0]['items'][0]));
}
$writer_pages = substr_count(MG_Production_List::render_pdf($many), '/Type /Page ');
check($writer_pages === 6, '30 orders of 3 rows take 6 pages (5 whole orders each), the summary fits under the last, got ' . $writer_pages);

// 3a. A long note is cut at five lines and stays with its order on the page.
$noted = $many;
foreach ($noted as $i => $order) {
    $noted[$i]['note'] = $i === 3 || $i === 4 ? str_repeat('Nagyon hosszú megjegyzés a vevőtől. ', 40) : '';
}
check(substr_count(MG_Production_List::render_pdf($noted), '/Type /Page ') === 7, 'an order that no longer fits with its note moves to the next page');

// 3b. The summary moves to a new page as a whole when there is no room for it, and runs on.
$tail = $many;
$tail[] = array('id' => 7100, 'number' => '7100', 'date' => '2026.12.01.', 'items' => array_fill(0, 2, $list[0]['items'][0]));
check(substr_count(MG_Production_List::render_pdf($tail), '/Type /Page ') === 7, 'no room left: summary starts a new page');
$variants = array();
for ($i = 0; $i < 60; $i++) {
    $variants[] = array('qty' => 1, 'size' => 'M', 'size_rank' => 1, 'color' => 'Szín ' . $i) + $list[0]['items'][0];
}
$long = MG_Production_List::render_pdf(array(array('id' => 1, 'number' => '1', 'date' => '', 'items' => $variants)));
check(substr_count($long, '/Type /Page ') === 6, '60 rows on 4 pages, 60 summary rows on 2 more');

// 4. PDF writer details.
$writer = new MG_Pdf_Writer();
check(abs($writer->text_width('őŰ', 10) - $writer->text_width('őŰ', 20) / 2) < 0.001 && $writer->text_width('őŰ', 10) > 2, 'text width scales with the size');
check($writer->text_width($writer->fit(str_repeat('Árvíztűrő tükörfúrógép ', 5), 40, 9), 9) <= 40, 'fit() shortens to the width');
check(count($writer->wrap(str_repeat('hosszú terméknév ', 20), 50, 8, 'regular', 2)) === 2, 'wrap() keeps to two lines');
check($writer->text_width("a\u{1F600}b", 10) === $writer->text_width('a?b', 10), 'unknown characters print as a question mark');
check($writer->image_jpeg('not a jpeg', 0, 0, 10, 10) === false, 'broken image refused');

// 5. Bulk action guards: other actions pass through, nothing selected or no rights -> notice.
check(MG_Production_List::register_bulk_action(array())[MG_Production_List::ACTION] === 'Gyártási lista (PDF)', 'bulk action registered');
check(MG_Production_List::handle_bulk_action('back', 'trash', array(5001)) === 'back' && !$transients, 'other bulk actions untouched');
check(MG_Production_List::handle_bulk_action('back', MG_Production_List::ACTION, array()) === 'back' && count($transients) === 1, 'empty selection reported');
$transients = array();
check(MG_Production_List::handle_bulk_action('back', MG_Production_List::ACTION, array(4040)) === 'back' && count($transients) === 1, 'orders without rows reported');
$transients = array();
$can = false;
check(MG_Production_List::handle_bulk_action('back', MG_Production_List::ACTION, array(5001)) === 'back' && count($transients) === 1, 'capability required');

echo "Production list: $passed checks passed.\n";
