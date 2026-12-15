<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * MG_Order_Design_Download
 *
 * Adds a "Minták letöltése" bulk action to the WooCommerce orders list.
 * For each selected order it finds the base design PNG for every line item
 * (stored in _mg_last_design_path on the parent product), trims its
 * transparent margins, optionally resizes it to the configured production
 * print width (cm, per product type + size), and packs the result into a
 * ZIP file, repeating each file as many times as the ordered quantity.
 *
 * Files are numbered sequentially in order-age order (oldest order's items
 * get the lowest numbers) so the printer can process the batch in the
 * order the orders came in.
 *
 * The export itself runs as a chunked background job driven by AJAX
 * polling (see ajax_export_start/step/download below) instead of a single
 * synchronous request, so large batches don't hit reverse-proxy timeouts
 * (e.g. Cloudflare's 524) — the admin sees a progress-bar popup instead.
 *
 * Supports both legacy orders (CPT) and HPOS.
 */
class MG_Order_Design_Download {

    /**
     * Fixed export resolution used to convert a configured print width
     * (cm) into a target pixel width for the production PNG.
     */
    const EXPORT_DPI = 300;

    /**
     * Fixed shorter-side print size (cm) used for designs whose order item
     * has the "nagy méret PNG" surcharge option enabled. Such designs are
     * always exported landscape, regardless of the source orientation or
     * any per-type/size configured print height.
     */
    const LARGE_PRINT_SHORT_SIDE_CM = 30;

    /**
     * Tasks (one PNG copy each) processed per AJAX step. Kept small so a
     * single request never approaches the ~100s proxy timeout (e.g.
     * Cloudflare's 524), no matter how many orders are selected.
     */
    const EXPORT_BATCH_SIZE = 3;
    const STEP_TIME_BUDGET = 20;

    const JOB_TRANSIENT_PREFIX = 'mg_design_export_job_';
    const REVIEW_TRANSIENT_PREFIX = 'mg_design_export_review_';
    const JOB_TTL = HOUR_IN_SECONDS;
    // A finished export may wait for the admin's image review much longer.
    const REVIEW_TTL = 6 * HOUR_IN_SECONDS;

    /**
     * Order IDs pending export, set by maybe_prepare_export_modal() during
     * admin_init so maybe_enqueue_export_assets() can pick them up later in
     * the same request.
     *
     * @var int[]|null
     */
    protected static $pending_export_order_ids = null;

    public static function init() {
        // Register bulk action – HPOS list table
        add_filter('bulk_actions-woocommerce_page_wc-orders', array(__CLASS__, 'register_bulk_action'));
        // Register bulk action – legacy CPT list table
        add_filter('bulk_actions-edit-shop_order', array(__CLASS__, 'register_bulk_action'));

        // Handle the action – HPOS
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', array(__CLASS__, 'handle_bulk_action'), 10, 3);
        // Handle the action – legacy
        add_filter('handle_bulk_actions-edit-shop_order', array(__CLASS__, 'handle_bulk_action'), 10, 3);

        // Picks up the pending order IDs so the progress-bar modal's assets
        // can be enqueued further down in the same request.
        add_action('admin_init', array(__CLASS__, 'maybe_prepare_export_modal'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_export_assets'));

        // Chunked export AJAX endpoints (start a job, process a small batch,
        // stream the finished ZIP) – this is what avoids the request-timeout
        // a single synchronous export hit on larger order batches.
        add_action('wp_ajax_mg_design_export_start', array(__CLASS__, 'ajax_export_start'));
        add_action('wp_ajax_mg_design_export_review', array(__CLASS__, 'ajax_export_review'));
        add_action('wp_ajax_mg_design_export_preview', array(__CLASS__, 'ajax_export_preview'));
        add_action('wp_ajax_mg_design_export_step', array(__CLASS__, 'ajax_export_step'));
        add_action('wp_ajax_mg_design_export_retry', array(__CLASS__, 'ajax_export_retry'));
        add_action('wp_ajax_mg_design_export_run_ai', array(__CLASS__, 'ajax_export_run_ai'));
        add_action('wp_ajax_mg_design_export_ai_decision', array(__CLASS__, 'ajax_export_ai_decision'));
        add_action('wp_ajax_mg_design_export_ai_preview', array(__CLASS__, 'ajax_export_ai_preview'));
        add_action('wp_ajax_mg_design_export_download', array(__CLASS__, 'ajax_export_download'));

        // Order quick-view: add a download link per line item
        add_action('woocommerce_admin_order_preview_line_item_html', array(__CLASS__, 'preview_line_item_download_btn'), 10, 3);

        // Single PNG download via AJAX (used by the preview button)
        add_action('wp_ajax_mg_download_design_single', array(__CLASS__, 'ajax_download_single'));
    }

    /* ------------------------------------------------------------------ */

    public static function register_bulk_action($actions) {
        $actions['mg_download_designs'] = __('Minták letöltése (ZIP)', 'mg');
        return $actions;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Called by WooCommerce after the bulk action. We store the order IDs in
     * a transient and redirect back; maybe_prepare_export_modal() picks them
     * up on the next page load and hands them to the frontend, which then
     * drives the export through the chunked AJAX endpoints below (instead of
     * a single long-running synchronous request).
     */
    public static function handle_bulk_action($redirect_to, $action, $order_ids) {
        if ($action !== 'mg_download_designs') {
            return $redirect_to;
        }

        if (empty($order_ids) || !is_array($order_ids)) {
            return $redirect_to;
        }

        $transient_key = 'mg_design_export_pending_' . get_current_user_id();
        set_transient($transient_key, array_map('intval', $order_ids), 120);

        $redirect_to = add_query_arg('mg_design_export', '1', $redirect_to);
        return $redirect_to;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Runs early on admin_init. If the trigger query arg is present and a
     * valid transient exists, stashes the order IDs for
     * maybe_enqueue_export_assets() to localize into the progress-bar modal
     * script later in the same request.
     */
    public static function maybe_prepare_export_modal() {
        if (empty($_GET['mg_design_export'])) {
            return;
        }

        if (!current_user_can('edit_shop_orders')) {
            return;
        }

        $transient_key = 'mg_design_export_pending_' . get_current_user_id();
        $order_ids     = get_transient($transient_key);
        if (!is_array($order_ids) || empty($order_ids)) {
            return;
        }
        delete_transient($transient_key);

        self::$pending_export_order_ids = array_values(array_map('intval', $order_ids));
    }

    /* ------------------------------------------------------------------ */

    public static function maybe_enqueue_export_assets() {
        if (empty(self::$pending_export_order_ids)) {
            return;
        }

        $base_file = dirname(__DIR__) . '/mockup-generator.php';

        wp_enqueue_style('mg-order-export', plugins_url('assets/css/order-export.css', $base_file), array(), (string) filemtime(dirname(__DIR__) . '/assets/css/order-export.css'));
        wp_enqueue_script('mg-order-export', plugins_url('assets/js/order-export.js', $base_file), array(), (string) filemtime(dirname(__DIR__) . '/assets/js/order-export.js'), true);

        wp_localize_script('mg-order-export', 'MG_ORDER_EXPORT', array(
            'ajax_url'  => admin_url('admin-ajax.php'),
            'nonce'     => wp_create_nonce('mg_design_export_nonce'),
            'order_ids' => self::$pending_export_order_ids,
            'i18n'      => array(
                'title'           => __('Minták exportálása', 'mg'),
                'choice_question' => __('Fekete szín kivételével exportáljon (átlátszóvá tesz minden fekete részt), vagy normál módon?', 'mg'),
                'choice_strip'    => __('Fekete nélkül', 'mg'),
                'choice_normal'   => __('Normál export', 'mg'),
                'processing'      => __('Feldolgozás…', 'mg'),
                'done'            => __('Kész!', 'mg'),
                'download'        => __('ZIP letöltése', 'mg'),
                'error'           => __('Hiba történt az export közben.', 'mg'),
                'close'           => __('Bezárás', 'mg'),
            ),
        ));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Builds the full, sequence-numbered list of PNG export tasks (one per
     * ordered quantity copy) for the given orders. Cheap metadata-only work
     * (no Imagick involved) so it can run in a single request even for
     * large batches; the actual image processing happens later, a few tasks
     * at a time, in ajax_export_step().
     *
     * @param int[] $order_ids
     * @return array<int, array{design_path:string,type:string,size:string,zip_name:string}>
     */
    protected static function build_export_tasks(array $order_ids, $check_ai_available = true) {
        $orders   = self::sort_orders_by_date($order_ids);
        $tasks    = array();
        $sequence = 0;

        foreach ($orders as $order) {
            $order_id = $order->get_id();

            foreach ($order->get_items() as $item) {
                if (class_exists('MG_Outlet') && MG_Outlet::is_outlet_item($item)) continue;
                /** @var WC_Order_Item_Product $item */
                $quantity   = max(1, (int) $item->get_quantity());
                $product_id = (int) $item->get_product_id(); // parent product
                if ($product_id <= 0) {
                    continue;
                }

                try {
                    $ai_instructions = MG_AI_Print_Generator::instructions_for_item($item);
                    $ai_prompt = MG_AI_Print_Generator::build_prompt($ai_instructions);
                } catch (Throwable $e) {
                    throw new RuntimeException(sprintf(__('Rendelés #%d, tétel #%d: %s', 'mg'), $order_id, $item->get_id(), $e->getMessage()));
                }
                $design_path = self::resolve_design_path($product_id);
                $ai_model = '';
                $review_fields = array();
                if ($ai_prompt !== '') {
                    if ($check_ai_available) {
                        MG_AI_Print_Generator::assert_available();
                    }
                    $ai_model = MG_AI_Print_Generator::get_model();
                    $values = MG_AI_Print_Generator::values_for_item($item);
                    foreach (MG_AI_Print_Generator::fields_for_product($product_id) as $field) {
                        if (!empty($field['ai_print_enabled'])) {
                            $review_fields[] = array('label' => $field['label'], 'value' => $values[$field['id']] ?? '');
                        }
                    }
                    $reference = $item->get_meta('_mg_print_design_reference', true);
                    if (is_array($reference) && !empty($reference['design_path'])) {
                        $design_path = $reference['design_path'];
                    }
                    if ($design_path === '' || !is_file($design_path)) {
                        throw new RuntimeException(sprintf(__('Rendelés #%d, tétel #%d: az AI nyomat alapmintája nem található.', 'mg'), $order_id, $item->get_id()));
                    }
                }
                if ($design_path === '' || !file_exists($design_path)) {
                    continue;
                }

                $context          = self::resolve_item_context($item);
                $large_size       = self::item_has_large_size_png_option($item);
                // Types flagged "kizárás a fekete kivételből" never get their
                // black parts stripped (dark colors like sötétzöld would be
                // caught by the fuzz tolerance too).
                $is_black_garment = ($context['color'] === 'fekete') && !self::type_excluded_from_black_strip($context['type']);

                $product_name = sanitize_file_name(get_the_title($product_id));
                if ($product_name === '') {
                    $product_name = 'product_' . $product_id;
                }
                $size_segment = $context['size'] !== '' ? sanitize_file_name($context['size']) : 'na';

                for ($i = 1; $i <= $quantity; $i++) {
                    $sequence++;
                    $tasks[] = array(
                        'design_path'      => $design_path,
                        'order_id'         => $order_id,
                        'item_id'          => $item->get_id(),
                        'ai_prompt'        => $ai_prompt,
                        'ai_instructions'  => $ai_prompt !== '' ? $ai_instructions : '',
                        'ai_model'         => $ai_model,
                        'ai_defringe'      => $ai_prompt !== '' && MG_AI_Print_Generator::get_defringe_enabled(),
                        'review_fields'    => $review_fields,
                        'product_name'     => get_the_title($product_id),
                        'quantity'         => $quantity,
                        'type'             => $context['type'],
                        'size'             => $context['size'],
                        'large_size'       => $large_size,
                        'is_black_garment' => $is_black_garment,
                        'zip_name'         => sprintf('%04d_%d_%s_%s.png', $sequence, $order_id, $product_name, $size_segment),
                    );
                }
            }
        }

        return $tasks;
    }

    /* ------------------------------------------------------------------ */

    /** An owner-bound review is metadata only: no ZIP, worker or paid AI request. */
    protected static function create_export_review(array $order_ids, $strip_black) {
        $order_ids = array_values(array_unique(array_filter(array_map('intval', $order_ids), function($id) { return $id > 0; })));
        if (!$order_ids) {
            throw new RuntimeException(__('Nincsenek kiválasztott rendelések.', 'mg'));
        }
        $tasks = self::build_export_tasks($order_ids, false);
        if (!$tasks) {
            throw new RuntimeException(__('Nem találhatók minta PNG fájlok a kijelölt rendelésekhez.', 'mg'));
        }
        $items = array();
        $hashes = array();
        foreach ($tasks as $task) {
            if ($task['ai_prompt'] === '') continue;
            $key = $task['order_id'] . '_' . $task['item_id'];
            if (isset($items[$key])) continue;
            $path = self::review_image_path($task['design_path']);
            if (!isset($hashes[$path])) {
                $hashes[$path] = hash_file('sha256', $path);
                if ($hashes[$path] === false) throw new RuntimeException(__('Az alapminta nem olvasható.', 'mg'));
            }
            $items[$key] = array(
                'key' => $key,
                'order_id' => $task['order_id'],
                'item_id' => $task['item_id'],
                'product_name' => $task['product_name'],
                'quantity' => $task['quantity'],
                'fields' => $task['review_fields'],
                'design_path' => $path,
            );
        }
        $id = 'mgr_' . wp_generate_uuid4();
        set_transient(self::REVIEW_TRANSIENT_PREFIX . $id, array(
            'user_id' => get_current_user_id(), 'order_ids' => $order_ids,
            'tasks' => $tasks, 'items' => $items, 'hashes' => $hashes,
            'strip_black' => (bool) $strip_black,
        ), self::JOB_TTL);
        foreach ($items as &$item) unset($item['design_path']);
        unset($item);
        return array('review_id' => $id, 'items' => array_values($items), 'total' => count($tasks));
    }

    protected static function get_export_review($id) {
        $review = is_string($id) && preg_match('/^mgr_[a-f0-9-]+$/', $id) ? get_transient(self::REVIEW_TRANSIENT_PREFIX . $id) : false;
        if (!is_array($review) || (int) $review['user_id'] !== get_current_user_id()) {
            throw new RuntimeException(__('Az ellenőrzés lejárt vagy más felhasználóhoz tartozik. Indíts új exportot.', 'mg'));
        }
        return $review;
    }

    /** Preview only a server-resolved PNG inside uploads, never a browser-supplied path. */
    protected static function review_image_path($path) {
        $uploads = wp_upload_dir();
        $base = realpath($uploads['basedir']);
        $source = realpath($path);
        if (!$base || !$source || strpos(wp_normalize_path($source), trailingslashit(wp_normalize_path($base))) !== 0 || !is_readable($source)) {
            throw new RuntimeException(__('Az ellenőrizendő alapminta nem érhető el a feltöltések könyvtárában.', 'mg'));
        }
        $info = @getimagesize($source);
        if (!$info || $info[2] !== IMAGETYPE_PNG) {
            throw new RuntimeException(__('Az ellenőrizendő alapminta nem érvényes PNG.', 'mg'));
        }
        return $source;
    }

    protected static function review_preview_path($id, $key) {
        $review = self::get_export_review($id);
        if (!isset($review['items'][$key])) throw new RuntimeException(__('A tétel nem része az ellenőrzésnek.', 'mg'));
        $path = self::review_image_path($review['items'][$key]['design_path']);
        if (!isset($review['hashes'][$path]) || hash_file('sha256', $path) !== $review['hashes'][$path]) {
            throw new RuntimeException(__('Az alapminta megváltozott. Indíts új ellenőrzést.', 'mg'));
        }
        return $path;
    }

    public static function ajax_export_preview() {
        if (!current_user_can('edit_shop_orders') || !isset($_GET['nonce']) || !wp_verify_nonce($_GET['nonce'], 'mg_design_export_nonce')) {
            wp_die(__('Jogosultság vagy érvényes biztonsági token hiányzik.', 'mg'), '', array('response' => 403));
        }
        try {
            $path = self::review_preview_path(sanitize_text_field($_GET['review_id'] ?? ''), sanitize_text_field($_GET['item_key'] ?? ''));
        } catch (Throwable $e) {
            wp_die(esc_html($e->getMessage()), '', array('response' => 404));
        }
        nocache_headers();
        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="alapminta.png"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public static function ajax_export_review() {
        try {
            if (!current_user_can('edit_shop_orders')) {
                wp_send_json_error(array('message' => __('Jogosultság hiányzik.', 'mg')), 403);
            }
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mg_design_export_nonce')) {
                wp_send_json_error(array('message' => __('Érvénytelen kérés (nonce).', 'mg')), 401);
            }
            $order_ids = isset($_POST['order_ids']) ? array_map('intval', (array) $_POST['order_ids']) : array();
            $strip_black = !empty($_POST['strip_black']) && $_POST['strip_black'] === '1';
            wp_send_json_success(self::create_export_review($order_ids, $strip_black));
        } catch (Throwable $e) {
            wp_send_json_error(array('message' => $e->getMessage()), 500);
        }
    }

    /** Validate every item decision before any export work. Duplicate starts reuse the job. */
    protected static function start_reviewed_export($id, array $decisions) {
        $review = self::get_export_review($id);
        if (count($decisions) !== count($review['items'])) {
            throw new RuntimeException(__('Minden egyedi tételnél dönts az AI-generálásról az export előtt.', 'mg'));
        }
        foreach ($review['items'] as $key => $item) {
            if (!isset($decisions[$key]) || !in_array($decisions[$key], array('generate', 'original'), true)) {
                throw new RuntimeException(__('Minden egyedi tételnél válassz: AI-generálás vagy alapminta.', 'mg'));
            }
        }
        ksort($decisions);
        $lock = 'mg_review_start_' . hash('sha256', $id);
        if (!add_option($lock, time(), '', false)) {
            throw new RuntimeException(__('Az export indítása folyamatban van. Próbáld újra néhány másodperc múlva.', 'mg'));
        }
        $zip_path = null;
        try {
            $review = self::get_export_review($id);
            if (isset($review['job_id'])) {
                if ($review['decisions'] !== $decisions) throw new RuntimeException(__('Ez az export már más döntésekkel elindult.', 'mg'));
                $job = get_transient(self::JOB_TRANSIENT_PREFIX . $review['job_id']);
                if (!$job) throw new RuntimeException(__('Az export lejárt. Indíts új ellenőrzést.', 'mg'));
                return array('job_id' => $review['job_id'], 'total' => $job['total']);
            }
            // Prevent applying decisions to changed order values, prompts or source images.
            if (self::build_export_tasks($review['order_ids'], false) !== $review['tasks']) {
                throw new RuntimeException(__('A rendelés vagy a nyomat beállításai megváltoztak. Indíts új ellenőrzést.', 'mg'));
            }
            foreach ($review['tasks'] as $task) {
                if ($task['ai_prompt'] !== '' && self::review_image_path($task['design_path']) !== $review['items'][$task['order_id'] . '_' . $task['item_id']]['design_path']) {
                    throw new RuntimeException(__('Az alapminta megváltozott. Indíts új ellenőrzést.', 'mg'));
                }
            }
            foreach ($review['hashes'] as $path => $hash) {
                if (hash_file('sha256', self::review_image_path($path)) !== $hash) {
                    throw new RuntimeException(__('Az alapminta megváltozott. Indíts új ellenőrzést.', 'mg'));
                }
            }
            $tasks = $review['tasks'];
            if (in_array('generate', $decisions, true)) MG_AI_Print_Generator::assert_available();
            foreach ($tasks as &$task) {
                if ($task['ai_prompt'] === '') continue;
                $decision = $decisions[$task['order_id'] . '_' . $task['item_id']];
                $task['ai_decision'] = $decision;
                if ($decision === 'original') {
                    $task['ai_prompt'] = '';
                    $task['ai_model'] = '';
                    $task['ai_defringe'] = false;
                }
            }
            unset($task);
            if (!class_exists('ZipArchive')) throw new RuntimeException(__('A ZIP letöltés nem támogatott a szerveren (ZipArchive hiányzik).', 'mg'));

            $zip_path = self::create_zip_file();
            if ($zip_path === false) {
                throw new RuntimeException(__('Nem sikerült ideiglenes ZIP fájlt létrehozni.', 'mg'));
            }
            $zip      = new ZipArchive();
            if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException(__('Nem sikerült létrehozni a ZIP fájlt.', 'mg'));
            }
            $zip->close();

            $job_id = 'mgexp_' . wp_generate_uuid4();
            $job    = array(
                'tasks'       => $tasks,
                'next_index'  => 0,
                'total'       => count($tasks),
                'completed'   => 0,
                'zip_path'    => $zip_path,
                'strip_black' => $review['strip_black'],
                'cache'       => array(),
                'temp_files'  => array(),
                'status'      => 'processing',
                'user_id'     => get_current_user_id(),
            );
            set_transient(self::JOB_TRANSIENT_PREFIX . $job_id, $job, self::JOB_TTL);
            $review['job_id'] = $job_id;
            $review['decisions'] = $decisions;
            set_transient(self::REVIEW_TRANSIENT_PREFIX . $id, $review, self::JOB_TTL);
            return array('job_id' => $job_id, 'total' => $job['total']);
        } catch (Throwable $e) {
            if ($zip_path && is_file($zip_path)) @unlink($zip_path);
            throw $e;
        } finally {
            delete_option($lock);
        }
    }

    public static function ajax_export_start() {
        try {
            if (!current_user_can('edit_shop_orders')) {
                wp_send_json_error(array('message' => __('Jogosultság hiányzik.', 'mg')), 403);
            }
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mg_design_export_nonce')) {
                wp_send_json_error(array('message' => __('Érvénytelen kérés (nonce).', 'mg')), 401);
            }
            $raw = isset($_POST['decisions']) && is_string($_POST['decisions']) ? wp_unslash($_POST['decisions']) : '';
            $decisions = json_decode($raw, true);
            if (!is_array($decisions)) throw new RuntimeException(__('Hiányoznak az ellenőrzési döntések.', 'mg'));
            wp_send_json_success(self::start_reviewed_export(sanitize_text_field($_POST['review_id'] ?? ''), $decisions));
        } catch (Throwable $e) {
            wp_send_json_error(array('message' => $e->getMessage()), 500);
        }
    }

    /* ------------------------------------------------------------------ */

    public static function ajax_export_retry() {
        if (!current_user_can('edit_shop_orders') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mg_design_export_nonce')) {
            wp_send_json_error(array('message' => __('Jogosultság vagy érvényes biztonsági token hiányzik.', 'mg')), 403);
            return;
        }
        try {
            wp_send_json_success(self::retry_export(sanitize_text_field($_POST['job_id'] ?? '')));
        } catch (Throwable $e) {
            wp_send_json_error(array('message' => $e->getMessage()), 500);
        }
    }

    /** Rebuild the ZIP locally, retaining every available, already-paid AI image. */
    protected static function retry_export($job_id) {
        $transient_key = self::JOB_TRANSIENT_PREFIX . $job_id;
        $job = get_transient($transient_key);
        if (!is_array($job) || (int) $job['user_id'] !== get_current_user_id()) {
            throw new RuntimeException(__('A feladat lejárt, nem található vagy más felhasználóhoz tartozik. Indíts új exportot.', 'mg'));
        }
        $lock = 'mg_export_lock_' . hash('sha256', $job_id);
        if (!add_option($lock, time(), '', false)) {
            throw new RuntimeException(__('Az export feldolgozása még folyamatban van. Próbáld újra később; tartós elakadásnál indíts új exportot.', 'mg'));
        }
        try {
            $job = get_transient($transient_key);
            if (!is_array($job)) throw new RuntimeException(__('A feladat lejárt. Indíts új exportot.', 'mg'));
            // Lost AJAX responses and duplicate retry clicks must only resume polling.
            if ($job['status'] === 'error') {
                $attempt = wp_generate_uuid4();
                $needs_ai = false;
                foreach ($job['tasks'] as &$task) {
                    if (!empty($task['ai_prompt']) && MG_AI_Print_Generator::ready_path($job_id, $task) === '') {
                        $task['ai_attempt'] = $attempt;
                        $needs_ai = true;
                    }
                }
                unset($task);
                if ($needs_ai) MG_AI_Print_Generator::assert_available();
                // The error handler removed the incomplete ZIP. Old failed worker
                // keys stay isolated, even when their scheduler delivery arrives late.
                if (is_file($job['zip_path']) && !@unlink($job['zip_path'])) {
                    throw new RuntimeException(__('Nem sikerült újrakezdeni a ZIP összeállítását.', 'mg'));
                }
                $job['next_index'] = $job['completed'] = 0;
                $job['cache'] = array();
                $job['review'] = array();
                $job['status'] = 'processing';
                unset($job['message']);
                set_transient($transient_key, $job, self::JOB_TTL);
            }
            return array('job_id' => $job_id, 'total' => $job['total']);
        } finally {
            delete_option($lock);
        }
    }

    /** Dedicated fallback when the scheduled queue is not being serviced. */
    public static function ajax_export_run_ai() {
        if (!current_user_can('edit_shop_orders') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mg_design_export_nonce')) {
            wp_send_json_error(array('message' => __('Jogosultság vagy érvényes biztonsági token hiányzik.', 'mg')), 403);
            return;
        }
        try {
            ignore_user_abort(true);
            self::run_export_ai(sanitize_text_field($_POST['job_id'] ?? ''), sanitize_text_field($_POST['worker_key'] ?? ''));
            wp_send_json_success();
        } catch (Throwable $e) {
            wp_send_json_error(array('message' => $e->getMessage()), 500);
        }
    }

    /** The review entry whose current attempt the browser saw. */
    protected static function &review_item(array &$job, $key) {
        foreach ($job['review'] as &$item) {
            if ($item['key'] === $key) return $item;
        }
        throw new RuntimeException(__('Ez az AI-kép már nem az aktuális változat. Frissítsd az oldalt.', 'mg'));
    }

    public static function ajax_export_ai_decision() {
        if (!current_user_can('edit_shop_orders') || !isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mg_design_export_nonce')) {
            wp_send_json_error(array('message' => __('Jogosultság vagy érvényes biztonsági token hiányzik.', 'mg')), 403);
            return;
        }
        try {
            $instructions = isset($_POST['instructions']) && is_string($_POST['instructions']) ? sanitize_textarea_field(wp_unslash($_POST['instructions'])) : '';
            self::decide_ai_image(sanitize_text_field($_POST['job_id'] ?? ''), sanitize_text_field($_POST['key'] ?? ''), sanitize_key($_POST['decision'] ?? ''), $instructions);
            wp_send_json_success();
        } catch (Throwable $e) {
            wp_send_json_error(array('message' => $e->getMessage()), 500);
        }
    }

    /**
     * Review decisions after the full export: accept an image (or all), or
     * regenerate one item with the admin's edited instructions.
     */
    protected static function decide_ai_image($job_id, $key, $decision, $instructions) {
        $transient_key = self::JOB_TRANSIENT_PREFIX . $job_id;
        $job = get_transient($transient_key);
        if (!is_array($job) || (int) $job['user_id'] !== get_current_user_id()) {
            throw new RuntimeException(__('A feladat lejárt, nem található vagy más felhasználóhoz tartozik.', 'mg'));
        }
        $lock = 'mg_export_lock_' . hash('sha256', $job_id);
        if (!add_option($lock, time(), '', false)) {
            throw new RuntimeException(__('Az export éppen feldolgoz egy lépést. Próbáld újra pár másodperc múlva.', 'mg'));
        }
        try {
            $job = get_transient($transient_key);
            if (!is_array($job) || $job['status'] !== 'review') {
                throw new RuntimeException(__('Az AI-képek ellenőrzése nem aktív ennél az exportnál.', 'mg'));
            }
            if ($decision === 'approve_all') {
                foreach ($job['review'] as &$each) {
                    if ($each['state'] === 'pending') $each['state'] = 'approved';
                }
                unset($each);
            } else {
                $item = &self::review_item($job, $key);
                if ($decision === 'approve') {
                    if ($item['state'] !== 'pending' && $item['state'] !== 'approved') {
                        throw new RuntimeException(__('Ez a kép most nem fogadható el.', 'mg'));
                    }
                    $item['state'] = 'approved';
                } elseif ($decision === 'regenerate') {
                    if ($item['state'] === 'regenerating') {
                        throw new RuntimeException(__('Ennek a képnek az újragenerálása már folyamatban van.', 'mg'));
                    }
                    $instructions = trim($instructions);
                    if ($instructions === '') {
                        throw new RuntimeException(__('Az AI-utasítás nem lehet üres.', 'mg'));
                    }
                    $prompt = MG_AI_Print_Generator::build_prompt($instructions);
                    MG_AI_Print_Generator::assert_available();
                    MG_AI_Print_Generator::discard($job_id, $job['tasks'][$item['indexes'][0]]);
                    $attempt = wp_generate_uuid4();
                    foreach ($item['indexes'] as $index) {
                        $job['tasks'][$index]['ai_attempt'] = $attempt;
                        $job['tasks'][$index]['ai_prompt'] = $prompt;
                        $job['tasks'][$index]['ai_instructions'] = $instructions;
                    }
                    $item['key'] = MG_AI_Print_Generator::task_key($job_id, $job['tasks'][$item['indexes'][0]]);
                    $item['instructions'] = $instructions;
                    $item['state'] = 'regenerating';
                    unset($item['message'], $item['stage']);
                } else {
                    throw new RuntimeException(__('Ismeretlen döntés.', 'mg'));
                }
                unset($item);
            }
            set_transient($transient_key, $job, self::job_ttl($job));
        } finally {
            delete_option($lock);
        }
    }

    /** Streams the base design or the print actually stored in the ZIP. */
    public static function ajax_export_ai_preview() {
        if (!current_user_can('edit_shop_orders') || !isset($_GET['nonce']) || !wp_verify_nonce($_GET['nonce'], 'mg_design_export_nonce')) {
            wp_die(__('Jogosultság vagy érvényes biztonsági token hiányzik.', 'mg'), '', array('response' => 403));
        }
        try {
            $bytes = self::ai_preview_bytes(sanitize_text_field($_GET['job_id'] ?? ''), sanitize_text_field($_GET['key'] ?? ''), ($_GET['which'] ?? '') === 'original');
        } catch (Throwable $e) {
            wp_die(esc_html($e->getMessage()), '', array('response' => 404));
        }
        nocache_headers();
        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="ai-ellenorzes.png"');
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
        exit;
    }

    protected static function ai_preview_bytes($job_id, $key, $original) {
        $job = get_transient(self::JOB_TRANSIENT_PREFIX . $job_id);
        if (!is_array($job) || (int) $job['user_id'] !== get_current_user_id() || empty($job['review'])) {
            throw new RuntimeException(__('A feladat lejárt, nem található vagy más felhasználóhoz tartozik.', 'mg'));
        }
        $item = self::review_item($job, $key);
        $task = $job['tasks'][$item['indexes'][0]];
        if ($original) {
            $bytes = file_get_contents(self::review_image_path($task['design_path']));
        } else {
            $zip = new ZipArchive();
            if ($zip->open($job['zip_path']) !== true) throw new RuntimeException(__('Nem sikerült megnyitni a ZIP fájlt.', 'mg'));
            $bytes = $zip->getFromName($task['zip_name']);
            $zip->close();
        }
        if (!is_string($bytes) || $bytes === '') throw new RuntimeException(__('A kép nem érhető el.', 'mg'));
        return $bytes;
    }

    protected static function run_export_ai($job_id, $key) {
        $job = get_transient(self::JOB_TRANSIENT_PREFIX . $job_id);
        if (!is_array($job) || (int) $job['user_id'] !== get_current_user_id()) {
            throw new RuntimeException(__('A feladat lejárt, nem található vagy más felhasználóhoz tartozik.', 'mg'));
        }
        if ($job['status'] === 'review') {
            // Final review: several regenerations may run side by side.
            $regenerating = false;
            foreach ((array) $job['review'] as $item) {
                if ($item['state'] === 'regenerating' && $item['key'] === $key) $regenerating = true;
            }
            if (!$regenerating) return;
        } else {
            $task = $job['tasks'][$job['next_index']] ?? null;
            if ($job['status'] !== 'processing' || !$task || empty($task['ai_prompt']) || MG_AI_Print_Generator::task_key($job_id, $task) !== $key) return;
        }
        // Uses the same atomic worker lock as Action Scheduler; the two paths
        // cannot issue a second paid request for the same attempt.
        MG_AI_Print_Generator::run($key, 'browser');
    }

    /**
     * AJAX: processes the next small batch of tasks (self::EXPORT_BATCH_SIZE)
     * for a job, appending each finished PNG into the job's ZIP. Designed to
     * be called repeatedly until the response reports done=true, so no
     * single request ever has to process the whole batch.
     */
    public static function ajax_export_step() {
        try {
            if (!current_user_can('edit_shop_orders')) {
                wp_send_json_error(array('message' => __('Jogosultság hiányzik.', 'mg')), 403);
            }
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'mg_design_export_nonce')) {
                wp_send_json_error(array('message' => __('Érvénytelen kérés (nonce).', 'mg')), 401);
            }

            @set_time_limit(120);
            @ini_set('memory_limit', '512M');

            $job_id        = isset($_POST['job_id']) ? sanitize_text_field($_POST['job_id']) : '';
            $result = self::process_export_step($job_id);
            wp_send_json_success($result);
        } catch (Throwable $e) {
            wp_send_json_error(array('message' => $e->getMessage()), 500);
        }
    }

    /** Keep browser requests short while Action Scheduler performs the image edit. */
    protected static function process_export_step($job_id) {
        $transient_key = self::JOB_TRANSIENT_PREFIX . $job_id;
        $job = $job_id !== '' ? get_transient($transient_key) : false;
        if (!is_array($job) || (int) $job['user_id'] !== get_current_user_id()) {
            throw new RuntimeException(__('A feladat lejárt, nem található vagy más felhasználóhoz tartozik.', 'mg'));
        }
        $lock = 'mg_export_lock_' . hash('sha256', $job_id);
        if (!add_option($lock, time(), '', false)) {
            if (time() - (int) get_option($lock) > 300) {
                throw new RuntimeException(__('Az export feldolgozása megszakadt. Indíts új exportot.', 'mg'));
            }
            return self::progress_payload($job, true, __('A ZIP előző feldolgozási lépésére vár.', 'mg'));
        }
        $zip = null;
        try {
            // Re-read after acquiring the lock: another poll may have just committed.
            $job = get_transient($transient_key);
            if (!is_array($job)) {
                throw new RuntimeException(__('A feladat lejárt vagy már letöltötték.', 'mg'));
            }
            if ($job['status'] === 'completed') {
                return self::progress_payload($job);
            }
            if ($job['status'] === 'error') {
                throw new RuntimeException($job['message']);
            }
            if ($job['status'] === 'review') {
                $payload = self::process_review_step($job_id, $job);
                set_transient($transient_key, $job, self::job_ttl($job));
                return $payload;
            }
            $waiting = false;
            $message = '';
            $ai_progress = array();
            $in_batch = 0;
            $step_started = microtime(true);
            // Stay well inside the browser's step timeout on slow hosts: after the
            // first print, start another only while the step is still short.
            while ($in_batch < self::EXPORT_BATCH_SIZE && $job['next_index'] < $job['total'] && ($in_batch === 0 || microtime(true) - $step_started < self::STEP_TIME_BUDGET)) {
                $task = $job['tasks'][$job['next_index']];
                $design_path = $task['design_path'];
                if (!empty($task['ai_prompt'])) {
                    try {
                        $design_path = MG_AI_Print_Generator::poll($job_id, $task, $ai_progress);
                    } catch (Throwable $e) {
                        throw new RuntimeException(sprintf(__('Rendelés #%d, tétel #%d: %s', 'mg'), $task['order_id'], $task['item_id'], $e->getMessage()));
                    }
                    if ($design_path === '') {
                        $waiting = true;
                        $message = sprintf(__('%1$s – rendelés #%2$d, tétel #%3$d.', 'mg'), MG_AI_Print_Generator::stage_label($ai_progress['ai_stage']), $task['order_id'], $task['item_id']);
                        break;
                    }
                    if (!in_array($design_path, $job['temp_files'], true)) {
                        $job['temp_files'][] = $design_path;
                    }
                }
                if ($zip === null) {
                    $zip = new ZipArchive();
                    if ($zip->open($job['zip_path'], ZipArchive::CREATE) !== true) {
                        $zip = null;
                        throw new RuntimeException(__('Nem sikerült megnyitni a ZIP fájlt.', 'mg'));
                    }
                }
                $strip_black = !empty($job['strip_black']) && !empty($task['is_black_garment']);
                $export_path = self::prepare_export_png($design_path, $task['type'], $task['size'], $job['cache'], $job['temp_files'], !empty($task['large_size']), $strip_black);
                if (!$zip->addFile($export_path, $task['zip_name'])) {
                    throw new RuntimeException(__('Nem sikerült a nyomatot a ZIP fájlba írni.', 'mg'));
                }
                // PNGs are already compressed; deflating them again only slows close().
                if (method_exists($zip, 'setCompressionName')) {
                    $zip->setCompressionName($task['zip_name'], ZipArchive::CM_STORE);
                }
                if (!empty($task['ai_prompt'])) {
                    self::register_review_item($job, $job_id, $task, $job['next_index']);
                }
                $job['next_index']++;
                $job['completed']++;
                $in_batch++;
            }
            if ($zip !== null) {
                $closed = $zip->close();
                $zip = null;
                if (!$closed) {
                    throw new RuntimeException(__('Nem sikerült menteni a ZIP fájlt.', 'mg'));
                }
            }
            if ($job['next_index'] >= $job['total']) {
                // Every print is in the ZIP; generated images still need the admin's OK.
                $job['status'] = self::review_pending($job) ? 'review' : 'completed';
                if ($job['status'] === 'completed') self::finish_job($job);
            }
            set_transient($transient_key, $job, self::job_ttl($job));
            if ($job['status'] === 'review') {
                return array_merge(self::progress_payload($job), self::review_payload($job));
            }
            return array_merge(self::progress_payload($job, $waiting, $message), $waiting ? $ai_progress : array());
        } catch (Throwable $e) {
            if (!is_array($job)) {
                throw $e;
            }
            if ($zip !== null) {
                $zip->close();
                $zip = null;
            }
            $keep = array();
            foreach ($job['tasks'] as $task) {
                if (empty($task['ai_prompt'])) continue;
                $path = MG_AI_Print_Generator::ready_path($job_id, $task);
                if ($path !== '') $keep[] = $path;
            }
            foreach (array_diff(array_unique($job['temp_files']), $keep) as $temp_file) @unlink($temp_file);
            // AI cleanup still expires these files; retry can reuse them meanwhile.
            $job['temp_files'] = array_values(array_unique($keep));
            if (is_file($job['zip_path'])) {
                @unlink($job['zip_path']);
            }
            $job['status'] = 'error';
            $job['message'] = $e->getMessage();
            set_transient($transient_key, $job, self::JOB_TTL);
            throw $e;
        } finally {
            if ($zip !== null) {
                $zip->close();
            }
            delete_option($lock);
        }
    }

    /**
     * A reviewed export can wait for hours. The system temp directory is often
     * purged (service restarts, tmp cleaners) in the meantime, so the ZIP lives
     * in a protected uploads folder; the system temp directory is the fallback.
     */
    protected static function create_zip_file() {
        $uploads = wp_upload_dir();
        $dir = !empty($uploads['basedir']) ? trailingslashit($uploads['basedir']) . 'mg-design-exports' : '';
        if ($dir !== '' && (is_dir($dir) || @mkdir($dir, 0755, true))) {
            if (!is_file($dir . '/index.php')) @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
            if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            // Abandoned exports never get downloaded; drop them after twice the review time.
            foreach ((array) glob($dir . '/mg_designs_*') as $old) {
                if (is_file($old) && filemtime($old) < time() - 2 * self::REVIEW_TTL) @unlink($old);
            }
            $path = tempnam($dir, 'mg_designs_');
            if ($path !== false) return $path;
        }
        return tempnam(sys_get_temp_dir(), 'mg_designs_');
    }

    protected static function job_ttl(array $job) {
        return $job['status'] === 'review' ? self::REVIEW_TTL : self::JOB_TTL;
    }

    protected static function finish_job(array &$job) {
        $job['status'] = 'completed';
        foreach (array_unique($job['temp_files']) as $temp_file) {
            @unlink($temp_file);
        }
        $job['temp_files'] = array();
    }

    /** One review entry per ordered item; quantity copies share its image. */
    protected static function register_review_item(array &$job, $job_id, array $task, $index) {
        $item_key = $task['order_id'] . '_' . $task['item_id'];
        if (!isset($job['review'][$item_key])) {
            $job['review'][$item_key] = array(
                'key' => MG_AI_Print_Generator::task_key($job_id, $task),
                'order_id' => $task['order_id'], 'item_id' => $task['item_id'],
                'product_name' => $task['product_name'] ?? '',
                'fields' => $task['review_fields'] ?? array(),
                'instructions' => $task['ai_instructions'] ?? '',
                'state' => 'pending', 'indexes' => array(),
            );
        }
        if (!in_array($index, $job['review'][$item_key]['indexes'], true)) {
            $job['review'][$item_key]['indexes'][] = $index;
        }
    }

    protected static function review_pending(array $job) {
        foreach ((array) ($job['review'] ?? array()) as $item) {
            if ($item['state'] !== 'approved') return true;
        }
        return false;
    }

    protected static function review_payload(array $job, array $worker_keys = array()) {
        $items = array();
        $approved = $regenerating = 0;
        foreach ((array) ($job['review'] ?? array()) as $item) {
            $approved += $item['state'] === 'approved' ? 1 : 0;
            $regenerating += $item['state'] === 'regenerating' ? 1 : 0;
            $items[] = array_intersect_key($item, array_flip(array('key', 'order_id', 'item_id', 'product_name', 'fields', 'instructions', 'state', 'message', 'stage')));
        }
        return array(
            'review' => $items,
            'waiting' => $regenerating > 0,
            'ai_worker_keys' => $worker_keys,
            'message' => sprintf(__('AI-képek ellenőrzése: %1$d / %2$d elfogadva.', 'mg'), $approved, count($items)),
        );
    }

    /** After the full export: finish regenerations and swap their prints in the ZIP. */
    protected static function process_review_step($job_id, array &$job) {
        $zip = null;
        $worker_keys = array();
        try {
            foreach ($job['review'] as &$item) {
                if ($item['state'] !== 'regenerating') continue;
                $first = $job['tasks'][$item['indexes'][0]];
                $progress = array();
                try {
                    $path = MG_AI_Print_Generator::poll($job_id, $first, $progress);
                } catch (Throwable $e) {
                    // One failed attempt must not discard the rest of the finished export.
                    $item['state'] = 'failed';
                    $item['message'] = $e->getMessage();
                    unset($item['stage']);
                    continue;
                }
                if ($path === '') {
                    $item['stage'] = MG_AI_Print_Generator::stage_label($progress['ai_stage'] ?? 'queued');
                    if (!empty($progress['ai_worker_key'])) $worker_keys[] = $progress['ai_worker_key'];
                    continue;
                }
                if (!in_array($path, $job['temp_files'], true)) {
                    $job['temp_files'][] = $path;
                }
                if ($zip === null) {
                    $zip = new ZipArchive();
                    if ($zip->open($job['zip_path']) !== true) {
                        $zip = null;
                        throw new RuntimeException(__('Nem sikerült megnyitni a ZIP fájlt.', 'mg'));
                    }
                }
                foreach ($item['indexes'] as $index) {
                    $task = $job['tasks'][$index];
                    $strip_black = !empty($job['strip_black']) && !empty($task['is_black_garment']);
                    $export_path = self::prepare_export_png($path, $task['type'], $task['size'], $job['cache'], $job['temp_files'], !empty($task['large_size']), $strip_black);
                    if (!$zip->addFile($export_path, $task['zip_name'])) {
                        throw new RuntimeException(__('Nem sikerült a nyomatot a ZIP fájlba írni.', 'mg'));
                    }
                    if (method_exists($zip, 'setCompressionName')) {
                        $zip->setCompressionName($task['zip_name'], ZipArchive::CM_STORE);
                    }
                }
                $item['state'] = 'pending';
                unset($item['stage'], $item['message']);
            }
            unset($item);
            if ($zip !== null) {
                $closed = $zip->close();
                $zip = null;
                if (!$closed) throw new RuntimeException(__('Nem sikerült menteni a ZIP fájlt.', 'mg'));
            }
        } finally {
            if ($zip !== null) $zip->close();
        }
        if (!self::review_pending($job)) {
            self::finish_job($job);
            return self::progress_payload($job);
        }
        return array_merge(self::progress_payload($job), self::review_payload($job, $worker_keys));
    }

    protected static function progress_payload(array $job, $waiting = false, $message = '') {
        return array(
            'completed' => $job['completed'],
            'total' => $job['total'],
            'percent' => $job['total'] > 0 ? (int) round($job['completed'] / $job['total'] * 100) : 100,
            'done' => $job['status'] === 'completed',
            'waiting' => $waiting,
            'message' => $message,
        );
    }

    /* ------------------------------------------------------------------ */

    /**
     * Streams the finished ZIP for a completed job, then deletes the job and
     * its temp file. URL: admin-ajax.php?action=mg_design_export_download&job_id=...&nonce=...
     */
    public static function ajax_export_download() {
        if (!current_user_can('edit_shop_orders')) {
            wp_die(__('Jogosultság hiányzik.', 'mg'), '', array('response' => 403));
        }
        if (!isset($_GET['nonce']) || !wp_verify_nonce($_GET['nonce'], 'mg_design_export_nonce')) {
            wp_die(__('Érvénytelen biztonsági token.', 'mg'), '', array('response' => 403));
        }

        $job_id        = isset($_GET['job_id']) ? sanitize_text_field($_GET['job_id']) : '';
        $transient_key = self::JOB_TRANSIENT_PREFIX . $job_id;
        $job           = $job_id !== '' ? get_transient($transient_key) : false;
        if (!is_array($job) || (int) $job['user_id'] !== get_current_user_id()) {
            wp_die(__('Az export feladata lejárt vagy már törölve lett. Indíts új exportot.', 'mg'), '', array('response' => 404));
        }
        if ($job['status'] !== 'completed') {
            wp_die(__('Az export még nem fejeződött be (az AI-képek ellenőrzése vagy a feldolgozás folyamatban van).', 'mg'), '', array('response' => 409));
        }
        if (!file_exists($job['zip_path'])) {
            wp_die(__('A kész ZIP fájl eltűnt a szerverről (ideiglenes mappa takarítása). Indíts új exportot.', 'mg'), '', array('response' => 404));
        }

        // The job stays until the whole file is sent, so an interrupted or
        // repeated download request can be retried while the job is valid.
        $zip_path = $job['zip_path'];

        $filename = 'mintak_' . date('Ymd_His') . '.zip';

        status_header(200);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($zip_path));
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: no-cache');

        $sent = readfile($zip_path);
        if ($sent !== false && $sent === (int) filesize($zip_path) && !connection_aborted()) {
            delete_transient($transient_key);
            @unlink($zip_path);
        }
        exit;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Loads each order and sorts them oldest-first, so a global per-file
     * sequence number assigned while iterating reflects order age.
     *
     * @param int[] $order_ids
     * @return WC_Order[]
     */
    protected static function sort_orders_by_date(array $order_ids) {
        $orders = array();
        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $orders[] = $order;
            }
        }

        usort($orders, function($a, $b) {
            $a_date = $a->get_date_created();
            $b_date = $b->get_date_created();
            $a_time = $a_date ? $a_date->getTimestamp() : 0;
            $b_time = $b_date ? $b_date->getTimestamp() : 0;
            if ($a_time === $b_time) {
                return $a->get_id() <=> $b->get_id();
            }
            return $a_time <=> $b_time;
        });

        return $orders;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Resolves the product type (slug), size (label, as configured in the
     * product type's "sizes" list), and garment color (slug) for an order
     * line item, trying the order item meta first and falling back to the
     * variation/product attributes — same fallback chain used by the
     * supplier CSV export.
     *
     * @return array{type:string,size:string,color:string}
     */
    public static function resolve_item_context($item) {
        if (!($item instanceof WC_Order_Item_Product)) {
            return array('type' => '', 'size' => '', 'color' => '');
        }

        $type_slug  = $item->get_meta('mg_product_type') ?: $item->get_meta('product_type') ?: $item->get_meta('termektipus') ?: $item->get_meta('pa_termektipus');
        $size_label = $item->get_meta('mg_size') ?: $item->get_meta('Méret') ?: $item->get_meta('size') ?: $item->get_meta('meret');
        $color_slug = $item->get_meta('mg_color') ?: $item->get_meta('color') ?: $item->get_meta('Szín') ?: $item->get_meta('pa_szin');

        if (empty($type_slug) || empty($size_label) || empty($color_slug)) {
            $variation_id = $item->get_variation_id();
            $wc_product   = $variation_id > 0 ? wc_get_product($variation_id) : wc_get_product($item->get_product_id());
            if ($wc_product) {
                $attributes = $wc_product->get_attributes();
                if (empty($type_slug)) {
                    $type_slug = $attributes['pa_termektipus'] ?? ($attributes['pa_product_type'] ?? '');
                }
                if (empty($size_label)) {
                    $size_label = $attributes['pa_meret'] ?? ($attributes['pa_size'] ?? ($attributes['meret'] ?? ''));
                }
                if (empty($color_slug)) {
                    $color_slug = $attributes['pa_szin'] ?? ($attributes['pa_color'] ?? '');
                }
            }
        }

        return array(
            'type'  => sanitize_title((string) $type_slug),
            'size'  => sanitize_text_field((string) $size_label),
            'color' => sanitize_title((string) $color_slug),
        );
    }

    /* ------------------------------------------------------------------ */

    /**
     * Whether the product type is configured (Terméktípus beállítások →
     * "Kizárás a fekete szín kivételből") to keep its prints untouched even
     * when the admin chooses the black-removal export.
     */
    protected static function type_excluded_from_black_strip($type_slug) {
        $type_slug = sanitize_title((string) $type_slug);
        if ($type_slug === '') {
            return false;
        }
        $products = get_option('mg_products', array());
        if (!is_array($products)) {
            return false;
        }
        foreach ($products as $product) {
            if (is_array($product) && isset($product['key']) && sanitize_title($product['key']) === $type_slug) {
                return !empty($product['exclude_black_strip']);
            }
        }
        return false;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Whether the given order line item has a "nagy méret PNG" surcharge
     * option enabled. Mirrors MG_Express_Order_Flag's name-matching
     * approach: enabled surcharges are stored as order item meta keyed by
     * the surcharge's name (see MG_Surcharge_Frontend::add_order_item_meta()).
     */
    protected static function item_has_large_size_png_option($item) {
        if (!($item instanceof WC_Order_Item_Product)) {
            return false;
        }
        $names = self::get_large_size_png_surcharge_names();
        if (empty($names)) {
            return false;
        }
        foreach ($item->get_meta_data() as $meta) {
            $data = $meta->get_data();
            if (in_array(mb_strtolower(trim((string) $data['key'])), $names, true)) {
                return true;
            }
        }
        return false;
    }

    protected static function get_large_size_png_surcharge_names() {
        static $names = null;
        if ($names !== null) {
            return $names;
        }
        $names = array();
        if (!class_exists('MG_Surcharge_Manager')) {
            return $names;
        }
        foreach (MG_Surcharge_Manager::get_surcharges(false) as $surcharge) {
            if (!empty($surcharge['is_large_size_png']) && !empty($surcharge['name'])) {
                $names[] = mb_strtolower(trim($surcharge['name']));
            }
        }
        return $names;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Produces the production-ready PNG for a design: always trims the
     * transparent margins, and resizes to the configured print width (cm,
     * at self::EXPORT_DPI) for the given type+size, if one is set in the
     * product type settings. If no print width is configured, only the
     * trim is applied.
     *
     * The original file on disk is never modified — a temporary copy is
     * written and returned instead. Export fails if Imagick processing is
     * unavailable or incomplete, so an unprocessed PNG can never silently
     * bypass the production requirements.
     *
     * Results are cached per (design path, type, size, large-size flag) so
     * repeated items (multiple quantities, or identical designs across
     * orders) are only processed once.
     *
     * @param bool $large_size_png Whether the order item has the "nagy
     *     méret PNG" surcharge option enabled. When true, the configured
     *     per-type/size print height is ignored entirely: the design is
     *     always forced landscape and sized so its shorter side is exactly
     *     self::LARGE_PRINT_SHORT_SIDE_CM.
     * @param bool $strip_black Admin's per-export choice (asked before the
     *     bulk ZIP job starts): if true, black pixels in the design are
     *     made transparent so they don't get printed on black garments.
     * @return string Path to the file to add to the ZIP.
     */
    protected static function prepare_export_png($design_path, $type_slug, $size_label, array &$cache, array &$temp_files, $large_size_png = false, $strip_black = false) {
        $cache_key = $design_path . '|' . $type_slug . '|' . $size_label . '|' . ($large_size_png ? 'large' : 'normal') . '|' . ($strip_black ? 'noblack' : 'asis');
        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        if (!class_exists('Imagick')) {
            throw new RuntimeException(__('A PNG exporthoz szükséges Imagick nem érhető el a szerveren.', 'mg'));
        }

        $image     = null;
        $temp_path = null;

        try {
            $image = new Imagick($design_path);
            if (method_exists($image, 'stripImage')) {
                $image->stripImage();
            }
            $black_strip = $strip_black ? MG_Image_Utils::black_strip_settings() : null;
            if ($black_strip) {
                MG_Image_Utils::strip_neutral_black_to_transparent($image, $black_strip['threshold'], $black_strip['saturation']);
            }
            // stripImage() above removes the original upload's resolution tag
            // (often 96 DPI), which RIP software like CADlink can rely on to
            // compute physical print size instead of just the pixel count.
            // Always stamp 300 DPI explicitly so pixel dimensions and embedded
            // metadata agree, regardless of whether a cm-based resize ran.
            if (method_exists($image, 'setImageResolution')) {
                $image->setImageResolution(self::EXPORT_DPI, self::EXPORT_DPI);
            }
            if (method_exists($image, 'setImageUnits')) {
                $image->setImageUnits(Imagick::RESOLUTION_PIXELSPERINCH);
            }

            // Expose partially transparent dark remnants before the second
            // black-removal pass and the final bounds calculation.
            MG_Image_Utils::threshold_alpha_binary($image, 128);

            if ($black_strip) {
                // Clear dark remnants revealed by binary alpha.
                MG_Image_Utils::strip_neutral_black_to_transparent($image, $black_strip['threshold'], $black_strip['saturation'], true);
                MG_Image_Utils::threshold_alpha_binary($image, 128);
            }

            // Remove margins from the cleaned artwork before choosing its
            // orientation and exact physical print size.
            MG_Image_Utils::trim_transparent_bounds($image);

            if ($large_size_png) {
                MG_Image_Utils::rotate_portrait_to_landscape($image);
                $target_height_px = (int) round(self::LARGE_PRINT_SHORT_SIDE_CM * self::EXPORT_DPI / 2.54);
                if ($target_height_px > 0 && method_exists($image, 'thumbnailImage')) {
                    $image->thumbnailImage(0, $target_height_px);
                }
            } else {
                MG_Image_Utils::rotate_landscape_to_portrait($image);

                $print_height_cm = ($type_slug !== '' && $size_label !== '' && function_exists('mgsc_get_print_height_cm'))
                    ? floatval(mgsc_get_print_height_cm($type_slug, $size_label))
                    : 0.0;

                if ($print_height_cm > 0) {
                    $target_height_px = (int) round($print_height_cm * self::EXPORT_DPI / 2.54);
                    if ($target_height_px > 0 && method_exists($image, 'thumbnailImage')) {
                        $image->thumbnailImage(0, $target_height_px);
                    }
                }
            }

            // Final sizing may introduce partial alpha. Keep the exact canvas
            // dimensions while restoring binary transparency; do not crop again.
            MG_Image_Utils::threshold_alpha_binary($image, 128);

            // Simple monochrome designs otherwise become 1-bit grayscale PNGs
            // with tRNS transparency, which some production RIPs cannot read.
            // Use the same explicit 8-bit RGBA encoding for every design.
            $image->setImageFormat('png32');
            $image->setImageDepth(8);
            $image->setOption('png:color-type', '6');
            $image->setOption('png:bit-depth', '8');

            $temp_path = tempnam(sys_get_temp_dir(), 'mg_design_export_');
            if ($temp_path === false) {
                throw new RuntimeException(__('Nem sikerült ideiglenes PNG fájlt létrehozni.', 'mg'));
            }
            $image->writeImage($temp_path);
            $image->clear();
            $image->destroy();

            // Belt-and-suspenders: setImageResolution()/setImageUnits() above
            // don't reliably survive into the written file across all
            // Imagick/libpng builds, so stamp the pHYs chunk directly on the
            // final file too — this is what guarantees the embedded DPI.
            MG_Image_Utils::force_png_dpi($temp_path, self::EXPORT_DPI);

            $cache[$cache_key] = $temp_path;
            $temp_files[]      = $temp_path;
            return $temp_path;
        } catch (Throwable $e) {
            if ($image instanceof Imagick) {
                $image->clear();
                $image->destroy();
            }
            if (is_string($temp_path) && file_exists($temp_path)) {
                @unlink($temp_path);
            }
            throw new RuntimeException(
                sprintf(__('Nem sikerült előkészíteni a PNG exportot: %s', 'mg'), $e->getMessage()),
                0,
                $e
            );
        }
    }

    /* ------------------------------------------------------------------ */

    /**
     * Renders a small "⬇ Minta letöltése" link in each line item row of the
     * WooCommerce order quick-view popup.
     *
     * Hook: woocommerce_admin_order_preview_line_item_html
     *
     * @param string                  $product_html  Existing line-item HTML.
     * @param WC_Order_Item_Product   $item
     * @param WC_Order                $order
     */
    public static function preview_line_item_download_btn($product_html, $item, $order) {
        if (!($item instanceof WC_Order_Item_Product)) {
            return $product_html;
        }

        $product_id  = (int) $item->get_product_id();
        if ($product_id <= 0) {
            return $product_html;
        }

        $design_path = self::resolve_design_path($product_id);
        if ($design_path === '') {
            return $product_html; // no design – nothing to add
        }

        $context    = self::resolve_item_context($item);
        $large_size = self::item_has_large_size_png_option($item);

        $nonce = wp_create_nonce('mg_dl_design_' . $product_id);
        $url   = add_query_arg(array(
            'action'     => 'mg_download_design_single',
            'product_id' => $product_id,
            'type'       => $context['type'],
            'size'       => $context['size'],
            'large_size' => $large_size ? '1' : '0',
            '_wpnonce'   => $nonce,
        ), admin_url('admin-ajax.php'));

        $btn = sprintf(
            '<a href="%s" class="button button-small" style="margin-top:6px;display:inline-block;" target="_blank">&#8595; %s</a>',
            esc_url($url),
            esc_html(MG_AI_Print_Generator::has_enabled_fields($product_id) ? __('Alapminta (AI a ZIP-exportban)', 'mg') : __('Minta letöltése', 'mg'))
        );

        return $product_html . $btn;
    }

    /* ------------------------------------------------------------------ */

    /**
     * AJAX endpoint: streams a single product design PNG to the browser.
     * URL: admin-ajax.php?action=mg_download_design_single&product_id=X&_wpnonce=Y
     */
    public static function ajax_download_single() {
        $product_id = isset($_GET['product_id']) ? absint($_GET['product_id']) : 0;
        if ($product_id <= 0) {
            wp_die(__('Érvénytelen termék azonosító.', 'mg'), '', array('response' => 400));
        }

        if (!wp_verify_nonce(isset($_GET['_wpnonce']) ? $_GET['_wpnonce'] : '', 'mg_dl_design_' . $product_id)) {
            wp_die(__('Érvénytelen biztonsági token.', 'mg'), '', array('response' => 403));
        }

        if (!current_user_can('edit_shop_orders')) {
            wp_die(__('Nincs jogosultság.', 'mg'), '', array('response' => 403));
        }

        $design_path = self::resolve_design_path($product_id);
        if ($design_path === '' || !file_exists($design_path)) {
            wp_die(__('A mintafájl nem található.', 'mg'), '', array('response' => 404));
        }

        $type_slug  = isset($_GET['type']) ? sanitize_title(wp_unslash($_GET['type'])) : '';
        $size_label = isset($_GET['size']) ? sanitize_text_field(wp_unslash($_GET['size'])) : '';
        $large_size = isset($_GET['large_size']) && $_GET['large_size'] === '1';

        $cache      = array();
        $temp_files = array();
        try {
            $export_path = self::prepare_export_png($design_path, $type_slug, $size_label, $cache, $temp_files, $large_size);
        } catch (Throwable $e) {
            wp_die(esc_html($e->getMessage()), '', array('response' => 500));
        }

        $filename = sanitize_file_name(get_the_title($product_id));
        if ($size_label !== '') {
            $filename .= '_' . sanitize_file_name($size_label);
        }
        $filename .= '.png';

        status_header(200);
        header('Content-Type: image/png');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($export_path));
        header('Cache-Control: no-cache');

        readfile($export_path);

        foreach ($temp_files as $temp_file) {
            @unlink($temp_file);
        }
        exit;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Resolves the base design PNG path for a product.
     *
     * @param  int    $product_id
     * @return string Absolute file path, or '' if not found.
     */
    public static function resolve_design_path(int $product_id): string {
        // 1. Direct path meta
        $path = get_post_meta($product_id, '_mg_last_design_path', true);
        if (is_string($path)) {
            $path = wp_normalize_path($path);
            if ($path !== '' && file_exists($path)) {
                return $path;
            }
        }

        // 2. Attachment meta → file on disk
        $attachment_id = absint(get_post_meta($product_id, '_mg_last_design_attachment', true));
        if ($attachment_id > 0) {
            $file = get_attached_file($attachment_id);
            if ($file && file_exists($file)) {
                return wp_normalize_path($file);
            }
        }

        return '';
    }
}
