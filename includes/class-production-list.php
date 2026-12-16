<?php
if (!defined('ABSPATH')) exit;

/**
 * "Gyártási lista (PDF)" bulk action on the orders list.
 *
 * Prints the selected orders as a table for the workshop: one row per order
 * line with the order number, a small preview of the design, the garment
 * (type, color, size), the quantity and a box to tick when it is done,
 * closed by a summary of how many garments are needed of each kind.
 * It only reads the orders - no status change, no stock movement.
 */
class MG_Production_List {

    const ACTION = 'mg_production_list_pdf';

    const CAPABILITY = 'edit_shop_orders';

    const NOTICE_TRANSIENT = 'mg_production_list_notice_';

    /** New design previews are made for at most this many seconds per list. */
    const PREVIEW_TIME_BUDGET = 60.0;

    /** Longest side of a picture embedded in the PDF, in pixels. */
    const PREVIEW_MAX_SIDE = 256;

    /** Shown behind a design whose garment color is unknown. */
    const PREVIEW_FALLBACK_HEX = '#9aa0a6';

    /* Page geometry in millimetres (A4 portrait). */
    const MARGIN = 10.0;
    const HEADER_HEIGHT = 12.0;
    const TABLE_HEAD_HEIGHT = 7.0;
    const FOOTER_HEIGHT = 8.0;
    const ROW_MIN_HEIGHT = 14.0;

    /** Column widths, 190 mm in total. */
    const COLUMNS = array(
        'order'   => 25.0,
        'image'   => 16.0,
        'product' => 73.0,
        'color'   => 34.0,
        'size'    => 18.0,
        'qty'     => 11.0,
        'done'    => 13.0,
    );

    /** Columns of the closing summary table, 140 mm in total. */
    const SUMMARY_COLUMNS = array(
        'type'  => 62.0,
        'color' => 42.0,
        'size'  => 20.0,
        'qty'   => 16.0,
    );

    public static function init() {
        // Legacy (post type) orders
        add_filter('bulk_actions-edit-shop_order', array(__CLASS__, 'register_bulk_action'), 99);
        add_filter('handle_bulk_actions-edit-shop_order', array(__CLASS__, 'handle_bulk_action'), 10, 3);

        // HPOS orders
        add_filter('bulk_actions-woocommerce_page_wc-orders', array(__CLASS__, 'register_bulk_action'), 99);
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', array(__CLASS__, 'handle_bulk_action'), 10, 3);

        add_action('admin_notices', array(__CLASS__, 'show_notice'));
    }

    public static function register_bulk_action($actions) {
        $actions[self::ACTION] = __('Gyártási lista (PDF)', 'mgdtp');
        return $actions;
    }

    public static function handle_bulk_action($redirect_to, $action, $order_ids) {
        if ($action !== self::ACTION) {
            return $redirect_to;
        }
        if (!current_user_can(self::CAPABILITY)) {
            return self::fail($redirect_to, __('Nincs jogosultságod a gyártási lista letöltéséhez.', 'mgdtp'));
        }

        $order_ids = array_values(array_unique(array_filter(array_map('absint', (array) $order_ids))));
        if (!$order_ids) {
            return self::fail($redirect_to, __('Nem voltak rendelések kiválasztva.', 'mgdtp'));
        }

        // Room for the first run of a long list, when most previews are new.
        if (function_exists('set_time_limit')) {
            @set_time_limit(150);
        }

        $orders = self::collect($order_ids);
        if (!$orders) {
            return self::fail($redirect_to, __('A kiválasztott rendelésekben nincs gyártandó tétel.', 'mgdtp'));
        }

        $pdf = self::render_pdf($orders);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="gyartasi-lista-' . wp_date('Y-m-d-His') . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    private static function fail($redirect_to, $message) {
        set_transient(self::NOTICE_TRANSIENT . get_current_user_id(), $message, 60);
        return $redirect_to;
    }

    public static function show_notice() {
        $key = self::NOTICE_TRANSIENT . get_current_user_id();
        $notice = get_transient($key);
        if (!$notice) {
            return;
        }
        delete_transient($key);
        echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__('Gyártási lista:', 'mgdtp') . '</strong> ' . esc_html($notice) . '</p></div>';
    }

    /* ----------------------------------------------------------------- data */

    /**
     * Reads the orders into plain rows, oldest order first - the same order
     * the "Minták letöltése (ZIP)" export numbers its files in.
     *
     * @param int[] $order_ids
     * @return array<int,array{id:int,number:string,date:string,note:string,items:array<int,array<string,mixed>>}>
     */
    public static function collect(array $order_ids) {
        $orders = array();
        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $orders[] = $order;
            }
        }
        usort($orders, static function ($a, $b) {
            $a_time = self::order_time($a);
            $b_time = self::order_time($b);
            return $a_time === $b_time ? $a->get_id() <=> $b->get_id() : $a_time <=> $b_time;
        });

        $catalog = class_exists('MG_Variant_Display_Manager') ? (array) MG_Variant_Display_Manager::get_catalog_index() : array();
        $surcharge_names = self::surcharge_names();

        $result = array();
        foreach ($orders as $order) {
            $items = array();
            foreach ($order->get_items() as $item) {
                if (!$item instanceof WC_Order_Item_Product) {
                    continue;
                }
                $qty = (int) $item->get_quantity();
                if ($qty <= 0) {
                    continue;
                }
                $items[] = self::describe_item($item, $qty, $catalog, $surcharge_names);
            }
            if (!$items) {
                continue;
            }
            $date = $order->get_date_created();
            $result[] = array(
                'id'     => (int) $order->get_id(),
                'number' => (string) $order->get_order_number(),
                'date'   => $date ? $date->format('Y.m.d.') : '',
                'note'   => self::plain($order->get_customer_note()),
                'items'  => $items,
            );
        }
        return $result;
    }

    private static function order_time($order) {
        $date = $order->get_date_created();
        return $date ? $date->getTimestamp() : 0;
    }

    /**
     * @return array{type:string,name:string,color:string,color_hex:string,size:string,size_rank:int,qty:int,notes:string[],outlet:bool,design_path:string,mockup_path:string}
     */
    private static function describe_item($item, $qty, array $catalog, array $surcharge_names) {
        $context = class_exists('MG_Order_Design_Download')
            ? MG_Order_Design_Download::resolve_item_context($item)
            : array('type' => '', 'size' => '', 'color' => '');

        $type_slug = (string) $context['type'];
        $color_slug = (string) $context['color'];

        // The catalog label is the current name; the label saved on the
        // order line covers types and colors deleted since.
        $type = isset($catalog[$type_slug]['label']) ? (string) $catalog[$type_slug]['label'] : '';
        if ($type === '') {
            $type = trim((string) $item->get_meta('Terméktípus')) ?: $type_slug;
        }
        $color = isset($catalog[$type_slug]['colors'][$color_slug]['label']) ? (string) $catalog[$type_slug]['colors'][$color_slug]['label'] : '';
        if ($color === '') {
            $color = trim((string) $item->get_meta('Szín')) ?: $color_slug;
        }
        $color_hex = isset($catalog[$type_slug]['colors'][$color_slug]['hex']) ? (string) $catalog[$type_slug]['colors'][$color_slug]['hex'] : '';

        $notes = array();
        $outlet = class_exists('MG_Outlet') && MG_Outlet::is_outlet_item($item);
        if ($outlet) {
            $notes[] = __('OUTLET – kész termék, nem kell gyártani', 'mgdtp');
        }
        foreach ($item->get_meta_data() as $meta) {
            $data = $meta->get_data();
            $key = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $data['key'])) : strtolower(trim((string) $data['key']));
            if (isset($surcharge_names[$key])) {
                $notes[] = $surcharge_names[$key];
            }
        }
        $fields = $item->get_meta('_mg_custom_fields');
        if (is_array($fields)) {
            foreach ($fields as $field) {
                if (!is_array($field) || empty($field['label'])) {
                    continue;
                }
                $value = isset($field['value']) ? trim(wp_strip_all_tags((string) $field['value'])) : '';
                $notes[] = trim(wp_strip_all_tags((string) $field['label'])) . ($value !== '' ? ': ' . $value : '');
            }
        }

        return array(
            'type'        => self::plain($type),
            'name'        => self::plain($item->get_name()),
            'color'       => self::plain($color),
            'color_hex'   => $color_hex,
            'size'        => self::size_label($context['size']),
            'size_rank'   => self::size_rank($context['size'], isset($catalog[$type_slug]['sizes']) ? (array) $catalog[$type_slug]['sizes'] : array()),
            'qty'         => $qty,
            'notes'       => array_values(array_unique(array_map(array(__CLASS__, 'plain'), $notes))),
            'outlet'      => $outlet,
            'design_path' => $outlet ? '' : self::design_path($item),
            'mockup_path' => self::mockup_path($item),
        );
    }

    /**
     * Where a size stands among the sizes of its type (S before M before
     * XL), so the summary lists them the way they hang on the shelf.
     */
    private static function size_rank($size, array $type_sizes) {
        $size = strtolower(trim((string) $size));
        foreach (array_values($type_sizes) as $index => $label) {
            if (strtolower(trim((string) $label)) === $size) {
                return $index;
            }
        }
        // Not in the catalog (any more): the usual order of clothing sizes.
        $usual = array('xxs' => 0, 'xs' => 1, 's' => 2, 'm' => 3, 'l' => 4, 'xl' => 5, 'xxl' => 6, '2xl' => 6,
            'xxxl' => 7, '3xl' => 7, 'xxxxl' => 8, '4xl' => 8, '5xl' => 9);
        if (isset($usual[$size])) {
            return 1000 + $usual[$size];
        }
        return preg_match('/^\d+/', $size, $m) ? 2000 + (int) $m[0] : 3000;
    }

    /**
     * How many garments the list needs of each type, color and size.
     * Outlet lines are finished products, so they are only counted apart.
     *
     * @param array $orders Result of collect().
     * @return array{rows:array<int,array{type:string,color:string,size:string,qty:int}>,pieces:int,outlet:int}
     */
    public static function summarize(array $orders) {
        $rows = array();
        $pieces = 0;
        $outlet = 0;
        foreach ($orders as $order) {
            foreach ($order['items'] as $item) {
                if (!empty($item['outlet'])) {
                    $outlet += $item['qty'];
                    continue;
                }
                $key = $item['type'] . "\n" . $item['color'] . "\n" . $item['size'];
                if (!isset($rows[$key])) {
                    $rows[$key] = array(
                        'type'  => $item['type'],
                        'color' => $item['color'],
                        'size'  => $item['size'],
                        'qty'   => 0,
                        'rank'  => isset($item['size_rank']) ? (int) $item['size_rank'] : 3000,
                    );
                }
                $rows[$key]['qty'] += $item['qty'];
                $pieces += $item['qty'];
            }
        }
        $rows = array_values($rows);
        usort($rows, static function ($a, $b) {
            return strnatcasecmp($a['type'], $b['type'])
                ?: strnatcasecmp($a['color'], $b['color'])
                ?: $a['rank'] <=> $b['rank']
                ?: strnatcasecmp($a['size'], $b['size']);
        });
        foreach ($rows as $i => $row) {
            unset($rows[$i]['rank']);
        }
        return array('rows' => $rows, 'pieces' => $pieces, 'outlet' => $outlet);
    }

    /**
     * Active or not, every configured surcharge option an order line may
     * carry (Express, large print, premium material...), keyed lowercase.
     *
     * @return array<string,string>
     */
    private static function surcharge_names() {
        $names = array();
        if (!class_exists('MG_Surcharge_Manager')) {
            return $names;
        }
        foreach ((array) MG_Surcharge_Manager::get_surcharges(false) as $surcharge) {
            $name = isset($surcharge['name']) ? trim((string) $surcharge['name']) : '';
            if ($name !== '') {
                $names[function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name)] = $name;
            }
        }
        return $names;
    }

    private static function design_path($item) {
        $path = '';
        $product_id = (int) $item->get_product_id();
        if ($product_id > 0 && class_exists('MG_Order_Design_Download')) {
            $path = MG_Order_Design_Download::resolve_design_path($product_id);
        }
        if ($path === '') {
            // The product or its design is gone: the copy noted at checkout.
            $reference = $item->get_meta('_mg_print_design_reference');
            if (is_array($reference) && !empty($reference['design_path']) && is_file($reference['design_path'])) {
                $path = (string) $reference['design_path'];
            }
        }
        return $path;
    }

    /**
     * The mockup picture saved on the order line at checkout, as a file in
     * uploads. It stands in when the design itself has no preview.
     */
    private static function mockup_path($item) {
        $url = (string) ($item->get_meta('mg_preview_url') ?: $item->get_meta('preview_image_url'));
        if ($url === '') {
            return '';
        }
        $uploads = wp_upload_dir();
        $basedir = isset($uploads['basedir']) ? rtrim(wp_normalize_path($uploads['basedir']), '/') : '';
        $base_path = isset($uploads['baseurl']) ? rtrim((string) parse_url($uploads['baseurl'], PHP_URL_PATH), '/') : '';
        $url_path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        // Compared by path only: the saved URL may be http or without www.
        if ($basedir === '' || $base_path === '' || strpos($url_path, $base_path . '/') !== 0 || strpos($url_path, '..') !== false) {
            return '';
        }
        $file = $basedir . substr($url_path, strlen($base_path));
        return is_file($file) ? $file : '';
    }

    /** "xl" and "2xl" read better as XL and 2XL; real labels stay as they are. */
    private static function size_label($size) {
        $size = trim((string) $size);
        return preg_match('/^(\d?x{0,4}[sml]|\d+)$/i', $size) ? strtoupper($size) : $size;
    }

    private static function plain($text) {
        $text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /* ------------------------------------------------------------- previews */

    /** The garment's color as #rrggbb, a neutral gray when it is unknown. */
    private static function preview_hex($hex) {
        return preg_match('/^#[0-9a-f]{6}$/i', (string) $hex) ? strtolower($hex) : self::PREVIEW_FALLBACK_HEX;
    }

    /**
     * Seconds this request may spend on making new design previews. Kept
     * well inside the PHP time limit, so a big first list still downloads.
     */
    private static function preview_budget() {
        $budget = self::PREVIEW_TIME_BUDGET;
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0) {
            $budget = max(10.0, min($budget, $limit * 0.6));
        }
        return (float) apply_filters('mg_production_list_preview_budget', $budget);
    }

    /**
     * The small picture of an order line for the PDF.
     *
     * The design on the garment's color when it has a preview: one made
     * earlier is always used, a new one is made while the time budget
     * lasts. Otherwise the line's mockup picture, so a row is not left
     * without a picture just because the list is long.
     *
     * @param float $spent Seconds spent on new previews so far, added to.
     * @return array{jpeg:string,hex:string}|null JPEG bytes and the color to put behind them.
     */
    private static function preview(array $item, &$spent) {
        static $cache = array();

        $design = isset($item['design_path']) ? (string) $item['design_path'] : '';
        $hex = self::preview_hex(isset($item['color_hex']) ? $item['color_hex'] : '');
        if ($design !== '' && class_exists('MG_Dashboard_Page')) {
            $key = $design . '|' . $hex;
            if (!isset($cache[$key])) {
                $thumb = MG_Dashboard_Page::design_preview_file($design, MG_Dashboard_Page::DESIGN_THUMB_SIZE, false);
                if ($thumb === '' && $spent < self::preview_budget()) {
                    $started = microtime(true);
                    $thumb = MG_Dashboard_Page::design_preview_file($design);
                    $spent += microtime(true) - $started;
                }
                // A miss is not remembered: a later row may find the preview made.
                $jpeg = $thumb !== '' ? self::flatten_to_jpeg($thumb, $hex) : '';
                if ($jpeg !== '') {
                    $cache[$key] = $jpeg;
                }
            }
            if (isset($cache[$key])) {
                return array('jpeg' => $cache[$key], 'hex' => $hex);
            }
        }

        $mockup = isset($item['mockup_path']) ? (string) $item['mockup_path'] : '';
        if ($mockup !== '') {
            if (!isset($cache[$mockup])) {
                $cache[$mockup] = self::flatten_to_jpeg($mockup, '#ffffff');
            }
            if ($cache[$mockup] !== '') {
                return array('jpeg' => $cache[$mockup], 'hex' => '#ffffff');
            }
        }

        return null;
    }

    /**
     * A picture (transparent or not) on a solid background, scaled down to
     * PREVIEW_MAX_SIDE, as JPEG bytes. '' when it cannot be read.
     */
    public static function flatten_to_jpeg($path, $hex) {
        $rgb = array(hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));

        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $source = @imagecreatefromstring((string) @file_get_contents($path));
            if ($source) {
                $width = imagesx($source);
                $height = imagesy($source);
                $scale = min(1.0, self::PREVIEW_MAX_SIDE / max($width, $height));
                $new_width = max(1, (int) round($width * $scale));
                $new_height = max(1, (int) round($height * $scale));
                $canvas = imagecreatetruecolor($new_width, $new_height);
                imagefill($canvas, 0, 0, imagecolorallocate($canvas, $rgb[0], $rgb[1], $rgb[2]));
                imagealphablending($canvas, true);
                imagecopyresampled($canvas, $source, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
                ob_start();
                imagejpeg($canvas, null, 85);
                $jpeg = (string) ob_get_clean();
                imagedestroy($source);
                imagedestroy($canvas);
                return $jpeg;
            }
        }

        if (class_exists('Imagick')) {
            try {
                $image = new Imagick($path);
                $image->setImageBackgroundColor($hex);
                $flat = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                if (max($flat->getImageWidth(), $flat->getImageHeight()) > self::PREVIEW_MAX_SIDE) {
                    $flat->thumbnailImage(self::PREVIEW_MAX_SIDE, self::PREVIEW_MAX_SIDE, true);
                }
                $flat->setImageFormat('jpeg');
                $flat->setImageCompressionQuality(85);
                $jpeg = (string) $flat->getImageBlob();
                $flat->clear();
                $image->clear();
                return $jpeg;
            } catch (Throwable $e) {
                return '';
            }
        }

        return '';
    }

    /* ------------------------------------------------------------------ pdf */

    /**
     * @param array $orders Result of collect().
     * @return string PDF bytes.
     */
    public static function render_pdf(array $orders) {
        $pdf = new MG_Pdf_Writer();
        $left = self::MARGIN;
        $right = $pdf->width() - self::MARGIN;
        $body_top = self::MARGIN + self::HEADER_HEIGHT + self::TABLE_HEAD_HEIGHT;
        $body_bottom = $pdf->height() - self::MARGIN - self::FOOTER_HEIGHT;

        $item_count = 0;
        $piece_count = 0;
        foreach ($orders as $order) {
            $item_count += count($order['items']);
            foreach ($order['items'] as $item) {
                $piece_count += $item['qty'];
            }
        }
        $summary = sprintf(
            /* translators: 1: order count, 2: line count, 3: piece count */
            __('%1$d rendelés · %2$d tétel · %3$d db', 'mgdtp'),
            count($orders),
            $item_count,
            $piece_count
        );
        $printed = wp_date('Y.m.d. H:i');

        $y = 0.0;
        $new_page = static function ($with_table_head = true) use ($pdf, $left, $right, $body_top, $summary, $printed, &$y) {
            $pdf->add_page();
            $pdf->text($left, self::MARGIN + 6.5, __('Gyártási lista', 'mgdtp'), 16, 'bold');
            $pdf->text($right, self::MARGIN + 4.0, $summary, 9, 'bold', 0.0, 'right');
            $pdf->text($right, self::MARGIN + 8.2, $printed, 8, 'regular', 0.35, 'right');

            $top = self::MARGIN + self::HEADER_HEIGHT;
            if (!$with_table_head) {
                $y = $top;
                return;
            }
            $pdf->rect($left, $top, $right - $left, self::TABLE_HEAD_HEIGHT, 0.88, null);
            $heads = array(
                'order'   => array(__('Rendelés', 'mgdtp'), 'left'),
                'image'   => array(__('Minta', 'mgdtp'), 'center'),
                'product' => array(__('Termék', 'mgdtp'), 'left'),
                'color'   => array(__('Szín', 'mgdtp'), 'left'),
                'size'    => array(__('Méret', 'mgdtp'), 'center'),
                'qty'     => array(__('Db', 'mgdtp'), 'center'),
                'done'    => array(__('Kész', 'mgdtp'), 'center'),
            );
            $x = $left;
            foreach (self::COLUMNS as $key => $width) {
                $anchor = $heads[$key][1] === 'center' ? $x + $width / 2 : $x + 1.5;
                $pdf->text($anchor, $top + 4.8, $heads[$key][0], 8, 'bold', 0.0, $heads[$key][1]);
                $x += $width;
            }
            $pdf->line($left, $body_top, $right, $body_top, 1.0);
            $y = $body_top;
        };

        $spent = 0.0;
        $new_page();

        foreach ($orders as $order) {
            $rows = array();
            $block_height = 0.0;
            foreach ($order['items'] as $item) {
                $row = self::layout_row($pdf, $item);
                $block_height += $row['height'];
                $rows[] = $row;
            }

            // What the customer wrote at checkout closes the order's block.
            $note_width = $right - $left - self::COLUMNS['order'] - 3.0;
            $note_lines = !empty($order['note']) ? $pdf->wrap($order['note'], $note_width, 9, 'regular', 5) : array();
            $note_height = $note_lines ? 2.0 + count($note_lines) * 4.0 + 1.4 : 0.0;
            $block_height += $note_height;

            // An order stays on one page whenever it can.
            if ($y > $body_top && $y + $block_height > $body_bottom && $block_height <= $body_bottom - $body_top) {
                $new_page();
            }

            $total = count($rows);
            foreach ($rows as $index => $row) {
                if ($y > $body_top && $y + $row['height'] > $body_bottom) {
                    $new_page();
                }
                self::draw_row($pdf, $order, $row, $index, $total, $left, $y, $spent);
                $y += $row['height'];
                $last = $index === $total - 1 && !$note_lines;
                $pdf->line($left, $y, $right, $y, $last ? 1.0 : 0.3, $last ? 0.0 : 0.6);
            }

            if ($note_lines) {
                if ($y > $body_top && $y + $note_height > $body_bottom) {
                    $new_page();
                }
                $pdf->rect($left, $y, $right - $left, $note_height, 0.93, null);
                // Carried over to a new page, the note says whose it is.
                $label = $y <= $body_top ? '#' . $order['number'] . ' ' . __('megj.', 'mgdtp') : __('Megjegyzés', 'mgdtp');
                $pdf->text($left + 1.5, $y + 5.0, $pdf->fit($label, self::COLUMNS['order'] - 2.0, 8, 'bold'), 8, 'bold');
                $text_y = $y + 2.0 + 3.0;
                foreach ($note_lines as $line) {
                    $pdf->text($left + self::COLUMNS['order'] + 1.5, $text_y, $line, 9, 'regular');
                    $text_y += 4.0;
                }
                $y += $note_height;
                $pdf->line($left, $y, $right, $y, 1.0);
            }
        }

        self::draw_summary($pdf, self::summarize($orders), $new_page, $y, $body_top, $body_bottom);

        $pages = $pdf->page_count();
        for ($page = 1; $page <= $pages; $page++) {
            $pdf->select_page($page);
            $pdf->text($pdf->width() / 2, $pdf->height() - self::MARGIN - 1.0, $page . ' / ' . $pages, 8, 'regular', 0.35, 'center');
        }

        return $pdf->output(__('Gyártási lista', 'mgdtp') . ' ' . $printed);
    }

    /**
     * The closing table: how many garments are needed of each kind.
     *
     * @param callable $new_page Starts a page; false = without the item table's head.
     * @param float    $y        Current position, moved along.
     */
    private static function draw_summary(MG_Pdf_Writer $pdf, array $summary, callable $new_page, &$y, $body_top, $body_bottom) {
        if (!$summary['rows']) {
            return;
        }
        $left = self::MARGIN;
        $width = array_sum(self::SUMMARY_COLUMNS);
        $row_height = 6.0;

        $head = static function ($title) use ($pdf, $left, $width, $summary, &$y) {
            $pdf->text($left, $y + 5.0, $title, 12, 'bold');
            $pdf->text($left + $width, $y + 5.0, sprintf(__('Összesen %d db', 'mgdtp'), $summary['pieces']), 10, 'bold', 0.0, 'right');
            $y += 7.5;
            $pdf->rect($left, $y, $width, 6.0, 0.88, null);
            $x = $left;
            foreach (array(
                'type'  => __('Termék', 'mgdtp'),
                'color' => __('Szín', 'mgdtp'),
                'size'  => __('Méret', 'mgdtp'),
                'qty'   => __('Db', 'mgdtp'),
            ) as $key => $label) {
                $column = self::SUMMARY_COLUMNS[$key];
                if ($key === 'qty') {
                    $pdf->text($x + $column - 2.0, $y + 4.2, $label, 8, 'bold', 0.0, 'right');
                } else {
                    $pdf->text($x + 1.5, $y + 4.2, $label, 8, 'bold');
                }
                $x += $column;
            }
            $y += 6.0;
            $pdf->line($left, $y, $left + $width, $y, 1.0);
        };

        // The title never stands alone at the foot of a page.
        $gap = $y > $body_top ? 9.0 : 2.0;
        if ($y + $gap + 13.5 + min(3, count($summary['rows'])) * $row_height > $body_bottom) {
            $new_page(false);
            $gap = 2.0;
        }
        $y += $gap;
        $title = __('Összesítő – miből mennyi kell', 'mgdtp');
        $head($title);

        $rows = $summary['rows'];
        foreach ($rows as $index => $row) {
            if ($y + $row_height > $body_bottom) {
                $new_page(false);
                $y += 2.0;
                $head($title . ' ' . __('(folytatás)', 'mgdtp'));
            }
            $x = $left;
            $baseline = $y + 4.2;
            $pdf->text($x + 1.5, $baseline, $pdf->fit($row['type'] !== '' ? $row['type'] : '—', self::SUMMARY_COLUMNS['type'] - 3.0, 9.5, 'bold'), 9.5, 'bold');
            $x += self::SUMMARY_COLUMNS['type'];
            $pdf->text($x + 1.5, $baseline, $pdf->fit($row['color'] !== '' ? $row['color'] : '—', self::SUMMARY_COLUMNS['color'] - 3.0, 9.5), 9.5);
            $x += self::SUMMARY_COLUMNS['color'];
            $pdf->text($x + 1.5, $baseline, $pdf->fit($row['size'] !== '' ? $row['size'] : '—', self::SUMMARY_COLUMNS['size'] - 3.0, 9.5, 'bold'), 9.5, 'bold');
            $x += self::SUMMARY_COLUMNS['size'];
            $pdf->text($x + self::SUMMARY_COLUMNS['qty'] - 2.0, $baseline + 0.2, (string) $row['qty'], 11, 'bold', 0.0, 'right');
            $y += $row_height;

            // A stronger line where the type or the color changes.
            $next = isset($rows[$index + 1]) ? $rows[$index + 1] : null;
            $same = $next && $next['type'] === $row['type'] && $next['color'] === $row['color'];
            $pdf->line($left, $y, $left + $width, $y, $same ? 0.3 : 0.7, $same ? 0.7 : 0.0);
        }

        if ($summary['outlet'] > 0) {
            $pdf->text($left, $y + 4.0, sprintf(__('Outlet (kész) termék: %d db – nincs az összesítőben.', 'mgdtp'), $summary['outlet']), 7.5, 'regular', 0.35);
            $y += 5.0;
        }
    }

    /**
     * Wraps the texts of one row and works out how tall it has to be.
     */
    private static function layout_row(MG_Pdf_Writer $pdf, array $item) {
        $product_width = self::COLUMNS['product'] - 3.0;
        $color_width = self::COLUMNS['color'] - 3.0;

        $name_lines = $item['name'] !== '' ? $pdf->wrap($item['name'], $product_width, 8, 'regular', 2) : array();
        $note_lines = array();
        foreach (array_slice($item['notes'], 0, 4) as $note) {
            $note_lines[] = $pdf->fit('• ' . $note, $product_width, 7.5, 'bold');
        }
        if (count($item['notes']) > 4) {
            $note_lines[] = '• …';
        }

        $height = 3.0 + 4.2 + count($name_lines) * 3.4 + count($note_lines) * 3.3 + 1.6;

        return array(
            'item'        => $item,
            'type'        => $pdf->fit($item['type'] !== '' ? $item['type'] : '—', $product_width, 10.5, 'bold'),
            'name_lines'  => $name_lines,
            'note_lines'  => $note_lines,
            'color_lines' => $pdf->wrap($item['color'] !== '' ? $item['color'] : '—', $color_width, 10, 'regular', 2),
            'height'      => max(self::ROW_MIN_HEIGHT, $height),
        );
    }

    private static function draw_row(MG_Pdf_Writer $pdf, array $order, array $row, $index, $total, $left, $top, &$spent) {
        $item = $row['item'];
        $height = $row['height'];
        $middle = $top + $height / 2;
        $x = $left;

        // Order number: on every row, so a row still says where it belongs
        // after the sheet is cut or the order runs over to the next page.
        $number = $pdf->fit('#' . $order['number'], self::COLUMNS['order'] - 2.5, 11, 'bold');
        $pdf->text($x + 1.5, $top + 6.0, $number, 11, 'bold', $index === 0 ? 0.0 : 0.45);
        if ($index === 0 && $order['date'] !== '') {
            $pdf->text($x + 1.5, $top + 9.6, $order['date'], 7, 'regular', 0.35);
        }
        if ($total > 1) {
            $pdf->text($x + 1.5, $top + ($index === 0 ? 12.6 : 9.6), sprintf(__('tétel %1$d/%2$d', 'mgdtp'), $index + 1, $total), 7, 'regular', 0.35);
        }
        $x += self::COLUMNS['order'];

        // Design preview
        $box = 11.5;
        $box_x = $x + (self::COLUMNS['image'] - $box) / 2;
        $box_y = $middle - $box / 2;
        $preview = self::preview($item, $spent);
        if ($preview) {
            // The garment color fills the whole box, the design sits in it.
            $hex = $preview['hex'];
            $pdf->rect($box_x, $box_y, $box, $box, array(
                hexdec(substr($hex, 1, 2)) / 255,
                hexdec(substr($hex, 3, 2)) / 255,
                hexdec(substr($hex, 5, 2)) / 255,
            ), null);
            $pdf->image_jpeg($preview['jpeg'], $box_x, $box_y, $box, $box);
            $pdf->rect($box_x, $box_y, $box, $box, null, 0.6, 0.3);
        } else {
            $pdf->text($x + self::COLUMNS['image'] / 2, $middle + 1.2, '—', 9, 'regular', 0.6, 'center');
        }
        $x += self::COLUMNS['image'];

        // Garment type, design name, notes
        $text_y = $top + 3.0 + 3.6;
        $pdf->text($x + 1.5, $text_y, $row['type'], 10.5, 'bold');
        foreach ($row['name_lines'] as $line) {
            $text_y += 3.4;
            $pdf->text($x + 1.5, $text_y, $line, 8, 'regular', 0.3);
        }
        foreach ($row['note_lines'] as $line) {
            $text_y += 3.3;
            $pdf->text($x + 1.5, $text_y, $line, 7.5, 'bold');
        }
        $x += self::COLUMNS['product'];

        // Color
        $color_y = $middle + 1.3 - (count($row['color_lines']) - 1) * 2.1;
        foreach ($row['color_lines'] as $line) {
            $pdf->text($x + 1.5, $color_y, $line, 10, 'regular');
            $color_y += 4.2;
        }
        $x += self::COLUMNS['color'];

        // Size
        $size = $item['size'] !== '' ? $item['size'] : '—';
        $size_pt = 13.0;
        while ($size_pt > 7.0 && $pdf->text_width($size, $size_pt, 'bold') > self::COLUMNS['size'] - 2.0) {
            $size_pt -= 0.5;
        }
        $pdf->text($x + self::COLUMNS['size'] / 2, $middle + $size_pt * 0.13, $pdf->fit($size, self::COLUMNS['size'] - 2.0, $size_pt, 'bold'), $size_pt, 'bold', 0.0, 'center');
        $x += self::COLUMNS['size'];

        // Quantity - more than one piece is easy to miss, so it is inverted.
        $qty = (string) $item['qty'];
        $qty_x = $x + self::COLUMNS['qty'] / 2;
        if ($item['qty'] > 1) {
            $pdf->rect($qty_x - 4.2, $middle - 3.6, 8.4, 7.2, 0.0, null);
            $pdf->text($qty_x, $middle + 1.7, $qty, 13, 'bold', 1.0, 'center');
        } else {
            $pdf->text($qty_x, $middle + 1.7, $qty, 13, 'bold', 0.0, 'center');
        }
        $x += self::COLUMNS['qty'];

        // Done box
        $tick = 6.5;
        $pdf->rect($x + (self::COLUMNS['done'] - $tick) / 2, $middle - $tick / 2, $tick, $tick, null, 0.0, 0.9);
    }
}
