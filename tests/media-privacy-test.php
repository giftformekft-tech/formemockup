<?php
/**
 * php tests/media-privacy-test.php
 * Látogató nem listázhatja a médiatárat és nem kérheti le a nyomdai mintákat;
 * a mockupképek és a bolt többi képe elérhető marad.
 */
define('ABSPATH', __DIR__ . '/');
$checks = 0;
$can_upload = false;
$meta = array(
    1 => array('_wp_attached_file' => '2026/12/minta-ai-ujraterv-20261201101500-a1b2c3.png'),
    2 => array('_wp_attached_file' => '2026/12/sajat.png', '_mg_design_file' => 1),
    3 => array('_wp_attached_file' => 'mg_mockups/SKU1/SKU1_polo_fekete_front.webp'),
    4 => array('_wp_attached_file' => '2026/12/blog.png'),
    5 => array('_wp_attached_file' => '2026/12/regi-minta.png'),
);
function check($value, $message) { $GLOBALS['checks']++; if (!$value) throw new RuntimeException($message); }
function __($text) { return $text; }
function absint($value) { return abs((int) $value); }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function get_post_type($id) { return isset($GLOBALS['meta'][$id]) ? 'attachment' : ''; }
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function current_user_can($cap) { return $GLOBALS['can_upload']; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function rest_authorization_required_code() { return 401; }
$options = array();
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['options'][$key] = $value; }
$basedir = sys_get_temp_dir() . '/mg-media-privacy-' . getmypid();
function wp_upload_dir() { return array('basedir' => $GLOBALS['basedir']); }
class WP_Error { public $data; public function __construct($code, $message, $data) { $this->data = $data; } }
class WP_REST_Request {
    private $route; private $method;
    public function __construct($route, $method = 'GET') { $this->route = $route; $this->method = $method; }
    public function get_route() { return $this->route; }
    public function get_method() { return $this->method; }
}
$wpdb = new class {
    public $postmeta = 'wp_postmeta';
    public function prepare($sql, $id) { return $id; }
    public function get_var($id) { return $id === '5' ? '1' : null; }
};
require dirname(__DIR__) . '/includes/class-media-privacy.php';

function blocked($route, $method = 'GET') {
    $result = MG_Media_Privacy::guard_rest_media(null, array(), new WP_REST_Request($route, $method));
    return $result instanceof WP_Error && $result->data['status'] === 401;
}
check(blocked('/wp/v2/media'), 'media list is not public');
check(blocked('/wp/v2/media/', 'HEAD'), 'nor its headers');
check(blocked('/wp/v2/media/1'), 'AI design recognised by its name');
check(blocked('/wp/v2/media/2'), 'marked design');
check(blocked('/wp/v2/media/5'), 'design referenced by a product');
check(!blocked('/wp/v2/media/3'), 'mockup stays public');
check(!blocked('/wp/v2/media/4'), 'ordinary picture stays public');
check(!blocked('/wp/v2/posts'), 'other endpoints untouched');
MG_Media_Privacy::mark_design(4);
check(blocked('/wp/v2/media/4'), 'marking takes effect');
$can_upload = true;
check(!blocked('/wp/v2/media') && !blocked('/wp/v2/media/1'), 'editors keep the media library');

mkdir($basedir);
foreach (array('mg-supplier-export-debug.log', 'migration_debug.txt', 'keep.txt') as $name) file_put_contents("$basedir/$name", 'x');
MG_Media_Privacy::remove_public_logs();
check(!file_exists("$basedir/mg-supplier-export-debug.log") && !file_exists("$basedir/migration_debug.txt"), 'public logs removed');
check(file_exists("$basedir/keep.txt"), 'other files kept');
file_put_contents("$basedir/migration_debug.txt", 'x');
MG_Media_Privacy::remove_public_logs();
check(file_exists("$basedir/migration_debug.txt"), 'cleanup runs only once');
array_map('unlink', glob("$basedir/*"));
rmdir($basedir);

echo "Media privacy: $checks assertions passed\n";
