<?php
/**
 * php tests/order-email-custom-fields-test.php
 * A rendelési levélben a kitöltött egyedi mezők a méret és a szín mellett látszanak,
 * a technikai adatok és a kitöltetlen mezők nem.
 */
define('ABSPATH', __DIR__ . '/');
$checks = 0;
$is_admin = false;
function check($value, $message) { $GLOBALS['checks']++; if (!$value) throw new RuntimeException($message); }
function is_admin() { return $GLOBALS['is_admin']; }
function wp_doing_ajax() { return false; }
function wp_strip_all_tags($text) { return trim(strip_tags($text)); }

class Item {
    private $meta;
    public function __construct($meta) { $this->meta = $meta; }
    public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public function formatted() {
        $rows = array();
        foreach ($this->meta as $key => $value) {
            if (!is_array($value)) {
                $rows[] = (object) array('key' => $key, 'value' => $value, 'display_key' => $key, 'display_value' => $value);
            }
        }
        return $rows;
    }
}
require __DIR__ . '/../includes/class-virtual-variant-manager.php';

function shown($item) {
    $rows = MG_Virtual_Variant_Manager::filter_order_item_meta_display($item->formatted(), $item);
    return array_values(array_map(static function ($m) { return $m->key . '=' . $m->value; }, $rows));
}
$base = array('Terméktípus' => 'Férfi póló', 'Szín' => 'Fekete', 'Méret' => 'M', 'mg_size' => 'M', 'product_type' => 'ferfi-polo', 'preview_image_url' => 'https://x', 'Belső jegyzet' => 'titok');
$fields = array(array('label' => 'Évszám'), array('label' => 'Név'), array('label' => 'Felirat &amp; dátum'), array('label' => 'Üzenet'), 'hibás', array('label' => ''));
$item = new Item(array('Évszám' => '50 év', 'Név' => "O'Brien Ödön", 'Felirat & dátum' => '0', 'Üzenet' => '—') + $base + array('_mg_custom_fields' => $fields));
$expected = array('Évszám=50 év', "Név=O'Brien Ödön", 'Felirat & dátum=0', 'Terméktípus=Férfi póló', 'Szín=Fekete', 'Méret=M');

// Levél, a vevő rendelésekor és az adminból indított státuszváltáskor is.
foreach (array(false, true) as $is_admin) {
    MG_Virtual_Variant_Manager::start_email_rendering();
    check(shown($item) === $expected, 'levél: ' . json_encode(shown($item), JSON_UNESCAPED_UNICODE));
    // Egyedi mező nélküli tétel: a régi „Hónap” sor is marad.
    check(shown(new Item(array('Hónap' => 'Május') + $base)) === array('Hónap=Május', 'Terméktípus=Férfi póló', 'Szín=Fekete', 'Méret=M'), 'egyedi mező nélküli tétel');
    check(shown(new Item(array('Évszám' => '50') + $base + array('_mg_custom_fields' => 'sérült'))) === array('Terméktípus=Férfi póló', 'Szín=Fekete', 'Méret=M'), 'sérült adat');
    MG_Virtual_Variant_Manager::stop_email_rendering();
}
// Levélen kívül minden a régi.
check(count(shown($item)) === count($item->formatted()), 'az admin nézet változott');
$is_admin = false;
check(in_array('Üzenet=—', shown($item), true) && !in_array('mg_size=M', shown($item), true), 'a fiók rendelésnézete változott');
echo "OK – {$checks} ellenőrzés\n";
