<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Attaches the terms and the privacy policy as PDF to the customer's order
 * confirmation.
 *
 * The PDFs are made from the very pages WooCommerce links at the checkout
 * (WooCommerce → Settings → Advanced: terms page; Settings → Privacy: privacy
 * page), so the buyer gets the text they accepted and nobody has to upload a
 * new file after an edit. Each version of a page is written once into
 * uploads/mg_legal_docs/<hash>/ and reused by later emails.
 *
 * A failure here must never stop an order email: it is logged and the email
 * goes out without the document.
 */
class MG_Legal_Email_Documents {

    /** Raise it when the layout changes, so stored PDFs are made again. */
    const LAYOUT_VERSION = 1;

    /** A page with less text than this is not a legal document (empty or broken). */
    const MIN_TEXT_LENGTH = 200;

    /** Emails that confirm the order to the customer. */
    const EMAIL_IDS = array('customer_on_hold_order', 'customer_processing_order');

    const MARGIN = 18.0;
    const FONT_SIZE = 9.0;
    const LINE_HEIGHT = 4.5;

    public static function init() {
        add_filter('woocommerce_email_attachments', array(__CLASS__, 'attach'), 20, 3);
    }

    /**
     * @param mixed  $attachments
     * @param string $email_id
     * @param mixed  $order
     * @return mixed
     */
    public static function attach($attachments, $email_id = '', $order = null) {
        $email_ids = (array) apply_filters('mg_legal_document_email_ids', self::EMAIL_IDS);
        if (!in_array($email_id, $email_ids, true) || !($order instanceof WC_Order)) {
            return $attachments;
        }
        if (!is_array($attachments)) {
            $attachments = array_filter(array($attachments));
        }
        foreach (self::documents() as $file_name => $page_id) {
            try {
                $attachments[] = self::pdf_path($page_id, $file_name);
            } catch (Throwable $e) {
                self::log(sprintf('%s: %s', $file_name, $e->getMessage()));
            }
        }
        return $attachments;
    }

    /**
     * @return array<string,int> Page id by the attached file's name.
     */
    protected static function documents() {
        $terms = function_exists('wc_terms_and_conditions_page_id') ? (int) wc_terms_and_conditions_page_id() : 0;
        return array(
            'ASZF.pdf' => $terms,
            'Adatkezelesi-tajekoztato.pdf' => (int) get_option('wp_page_for_privacy_policy'),
        );
    }

    /**
     * Path of the PDF of a page's current version, made on first use.
     *
     * @throws RuntimeException When the page or the file cannot be used.
     */
    public static function pdf_path($page_id, $file_name) {
        $page = $page_id > 0 ? get_post($page_id) : null;
        if (!$page || $page->post_status !== 'publish') {
            throw new RuntimeException('nincs beállítva közzétett oldal ehhez a dokumentumhoz');
        }

        $uploads = wp_upload_dir();
        if (!empty($uploads['error'])) {
            throw new RuntimeException((string) $uploads['error']);
        }
        $hash = md5(implode('|', array(self::LAYOUT_VERSION, $page->ID, $page->post_title, $page->post_modified, $page->post_content)));
        $dir = trailingslashit($uploads['basedir']) . 'mg_legal_docs/' . $hash;
        $path = $dir . '/' . $file_name;
        if (is_file($path) && filesize($path) > 0) {
            return $path;
        }

        $lines = self::parse(self::render_content($page));
        $length = 0;
        foreach ($lines as $line) {
            $length += strlen($line['text']);
        }
        if ($length < self::MIN_TEXT_LENGTH) {
            throw new RuntimeException('az oldalon nincs elég szöveg (' . $page->ID . ')');
        }

        $pdf = self::build_pdf(
            html_entity_decode(wp_strip_all_tags($page->post_title), ENT_QUOTES, 'UTF-8'),
            (string) get_permalink($page),
            (string) get_post_modified_time('Y.m.d.', false, $page),
            $lines
        );

        // Written under a temporary name first: two orders may arrive together.
        $temp = $dir . '/' . uniqid('tmp-', true);
        if (!wp_mkdir_p($dir) || file_put_contents($temp, $pdf) !== strlen($pdf) || !rename($temp, $path)) {
            if (is_file($temp)) {
                unlink($temp);
            }
            throw new RuntimeException('a PDF nem írható ide: ' . $dir);
        }
        return $path;
    }

    /**
     * The page's own content as HTML. The_content is left out on purpose: it
     * runs inside a checkout request, where other plugins' additions (share
     * buttons, banners) have no place in a legal document.
     */
    protected static function render_content($page) {
        $content = (string) $page->post_content;
        $content = has_blocks($content) ? do_blocks($content) : wpautop($content);
        return do_shortcode($content);
    }

    /**
     * Turns HTML into printable lines.
     *
     * @return array<int,array{type:string,text:string,gap:bool,marker:string}>
     *         type: heading, item or text; gap: a paragraph starts here.
     */
    public static function parse($html) {
        $html = preg_replace('#<!--.*?-->#s', '', (string) $html);
        $html = preg_replace('#<(script|style|noscript|svg|form)\b.*?</\1>#is', '', $html);
        $html = preg_replace('/\s+/u', ' ', $html);

        // <li><p>…</p></li>: the text belongs on the marker's line.
        $html = preg_replace('#(<li\b[^>]*>)(?:\s*<(?:p|div)\b[^>]*>)+#i', '$1', $html);

        // Numbered lists keep their numbers.
        $html = preg_replace_callback('#<ol\b[^>]*>(.*?)</ol>#is', static function ($list) {
            $number = 0;
            return '<ul>' . preg_replace_callback('#<li\b[^>]*>#i', static function () use (&$number) {
                $number++;
                return "\n\n\x02" . $number . ".\x05";
            }, $list[1]) . '</ul>';
        }, $html);

        $html = preg_replace('#<h[1-6]\b[^>]*>#i', "\n\n\x01", $html);
        $html = preg_replace('#<li\b[^>]*>#i', "\n\n\x02•\x05", $html);
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#</?(?:p|div|h[1-6]|li|ul|ol|table|tr|section|article|blockquote|figure|hr)\b[^>]*>#i', "\n\n", $html);
        $html = preg_replace('#</t[dh]>#i', ' ', $html);
        $html = preg_replace('#<(?:strong|b)(?:\s[^>]*)?>#i', "\x03", $html);
        $html = preg_replace('#</(?:strong|b)>#i', "\x04", $html);
        $text = html_entity_decode(wp_strip_all_tags($html, false), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = array();
        $gap = true;
        foreach (explode("\n", $text) as $raw) {
            $raw = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $raw));
            $marker = '';
            if (preg_match('/^\x02([^\x05]*)\x05(.*)$/su', $raw, $item)) {
                $marker = $item[1];
                $raw = trim($item[2]);
            }
            $heading = strpos($raw, "\x01") !== false;
            // A line that is bold from end to end is a heading in these pages.
            if (!$heading && $marker === '' && preg_match('/^\x03[^\x04]*\x04[\s:]*$/u', $raw)) {
                $heading = true;
            }
            $clean = trim(preg_replace('/ {2,}/', ' ', str_replace(array("\x01", "\x02", "\x03", "\x04", "\x05"), '', $raw)));
            if ($clean === '') {
                $gap = true;
                continue;
            }
            $lines[] = array(
                'type' => $heading ? 'heading' : ($marker !== '' ? 'item' : 'text'),
                'text' => $clean,
                'gap' => $gap || $heading,
                'marker' => $marker,
            );
            $gap = $heading;
        }
        return $lines;
    }

    protected static function build_pdf($title, $url, $modified, array $lines) {
        if (!class_exists('MG_Pdf_Writer')) {
            require_once __DIR__ . '/class-pdf-writer.php';
        }
        $pdf = new MG_Pdf_Writer();
        $width = $pdf->width() - 2 * self::MARGIN;
        $bottom = $pdf->height() - self::MARGIN - 6.0;

        $pdf->add_page();
        $y = self::MARGIN + 5.0;
        foreach (self::wrap($pdf, $title, $width, 15, 'bold') as $row) {
            $pdf->text(self::MARGIN, $y, $row, 15, 'bold');
            $y += 7.0;
        }
        $pdf->text(self::MARGIN, $y, sprintf(__('Forrás: %1$s – utolsó módosítás: %2$s', 'mgdtp'), $url, $modified), 7.5, 'regular', 0.35);
        $y += 3.0;
        $pdf->line(self::MARGIN, $y, self::MARGIN + $width, $y, 0.5, 0.6);
        $y += 6.0;

        foreach ($lines as $line) {
            $style = $line['type'] === 'heading' ? 'bold' : 'regular';
            $size = $line['type'] === 'heading' ? self::FONT_SIZE + 1.0 : self::FONT_SIZE;
            $indent = $line['type'] === 'item' ? 6.0 : 0.0;
            $rows = self::wrap($pdf, $line['text'], $width - $indent, $size, $style);
            if ($line['gap']) {
                $y += $line['type'] === 'heading' ? 2.6 : 1.5;
            }
            // A heading stays with at least two lines of its text.
            $needed = $line['type'] === 'heading' ? (count($rows) + 2) * self::LINE_HEIGHT : 0.0;
            foreach ($rows as $i => $row) {
                if ($y > $bottom || ($i === 0 && $y + $needed > $bottom)) {
                    $pdf->add_page();
                    $y = self::MARGIN + 3.0;
                }
                if ($i === 0 && $line['marker'] !== '') {
                    $pdf->text(self::MARGIN + 1.0, $y, $line['marker'], $size, $style);
                }
                $pdf->text(self::MARGIN + $indent, $y, $row, $size, $style);
                $y += self::LINE_HEIGHT;
            }
        }

        $pages = $pdf->page_count();
        for ($page = 1; $page <= $pages; $page++) {
            $pdf->select_page($page);
            $pdf->text($pdf->width() / 2, $pdf->height() - self::MARGIN + 4.0, sprintf('%s – %d / %d', $title, $page, $pages), 7.5, 'regular', 0.35, 'center');
        }
        return $pdf->output($title);
    }

    /**
     * Wraps without losing a character: a word wider than the line (a long
     * web address) is broken instead of being cut with an ellipsis.
     *
     * @return string[]
     */
    protected static function wrap(MG_Pdf_Writer $pdf, $text, $max, $size, $style) {
        $space = $pdf->text_width(' ', $size, $style);
        $rows = array();
        $row = '';
        $used = 0.0;
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $word_width = $pdf->text_width($word, $size, $style);
            if ($row !== '' && $used + $space + $word_width <= $max) {
                $row .= ' ' . $word;
                $used += $space + $word_width;
                continue;
            }
            if ($row !== '') {
                $rows[] = $row;
            }
            while ($word_width > $max) {
                $part = '';
                foreach (preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) as $char) {
                    if ($part !== '' && $pdf->text_width($part . $char, $size, $style) > $max) {
                        break;
                    }
                    $part .= $char;
                }
                $rows[] = $part;
                $word = (string) substr($word, strlen($part));
                $word_width = $pdf->text_width($word, $size, $style);
            }
            $row = $word;
            $used = $word_width;
        }
        if ($row !== '') {
            $rows[] = $row;
        }
        return $rows;
    }

    protected static function log($message) {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, array('source' => 'mg-legal-documents'));
        }
    }
}
