<?php
if (!defined('ABSPATH')) exit;

/**
 * Minimal PDF writer for printable admin lists (text, lines, boxes, JPEG).
 *
 * Text is set in an embedded DejaVu Sans subset (includes/pdf-fonts/), so
 * Hungarian letters print the same on every machine. Coordinates are in
 * millimetres from the top-left corner of the page; a text's y is its
 * baseline.
 */
class MG_Pdf_Writer {

    const PT_PER_MM = 2.8346456693;

    private $width;
    private $height;

    /** @var string[] One content stream per page. */
    private $pages = array();

    /** @var int Index of the page being drawn on. */
    private $current = -1;

    /** @var array<string,array> Font metrics by style ('regular', 'bold'). */
    private $fonts = array();

    /** @var array<int,array{data:string,width:int,height:int,space:string}> */
    private $images = array();

    /** @var array<string,int> Image index by content hash. */
    private $image_index = array();

    public function __construct($width_mm = 210.0, $height_mm = 297.0) {
        $this->width = (float) $width_mm;
        $this->height = (float) $height_mm;
        $dir = __DIR__ . '/pdf-fonts/';
        $this->fonts['regular'] = require $dir . 'dejavusans.php';
        $this->fonts['bold'] = require $dir . 'dejavusans-bold.php';
        foreach ($this->fonts as $style => $font) {
            $this->fonts[$style]['path'] = $dir . $font['file'];
        }
    }

    public function width() {
        return $this->width;
    }

    public function height() {
        return $this->height;
    }

    public function page_count() {
        return count($this->pages);
    }

    public function add_page() {
        $this->pages[] = '';
        $this->current = count($this->pages) - 1;
    }

    /**
     * Goes back to an earlier page (1-based), e.g. to print "page 1 / 3"
     * once the page count is known.
     */
    public function select_page($number) {
        $index = (int) $number - 1;
        if (isset($this->pages[$index])) {
            $this->current = $index;
        }
    }

    /* ------------------------------------------------------------------ text */

    /**
     * Width of a text in millimetres.
     */
    public function text_width($text, $size, $style = 'regular') {
        $font = $this->font($style);
        $units = 0;
        foreach ($this->codepoints($text) as $code) {
            $units += $this->glyph($font, $code)[1];
        }
        return $units * $size / 1000 / self::PT_PER_MM;
    }

    /**
     * Shortens a text with an ellipsis until it fits the given width.
     */
    public function fit($text, $max_mm, $size, $style = 'regular') {
        $text = trim((string) $text);
        if ($text === '' || $this->text_width($text, $size, $style) <= $max_mm) {
            return $text;
        }
        $chars = $this->chars($text);
        while (count($chars) > 1) {
            array_pop($chars);
            $candidate = rtrim(implode('', $chars)) . '…';
            if ($this->text_width($candidate, $size, $style) <= $max_mm) {
                return $candidate;
            }
        }
        return '…';
    }

    /**
     * Breaks a text into at most $max_lines lines of the given width. What
     * does not fit ends with an ellipsis on the last line.
     *
     * @return string[]
     */
    public function wrap($text, $max_mm, $size, $style = 'regular', $max_lines = 2) {
        $words = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);
        $lines = array();
        $current = '';
        while ($words) {
            $word = array_shift($words);
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current === '' || $this->text_width($candidate, $size, $style) <= $max_mm) {
                $current = $candidate;
                continue;
            }
            if (count($lines) + 1 >= $max_lines) {
                // Last allowed line: keep everything that is left on it.
                $current = $current . ' ' . $word . ($words ? ' ' . implode(' ', $words) : '');
                $words = array();
                break;
            }
            $lines[] = $current;
            $current = $word;
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        foreach ($lines as $i => $line) {
            $lines[$i] = $this->fit($line, $max_mm, $size, $style);
        }
        return $lines;
    }

    /**
     * @param float        $x     Left edge, or the anchor for 'center' / 'right'.
     * @param float        $y     Baseline.
     * @param float        $size  Font size in points.
     * @param float|array  $color Gray level 0..1 or array(r, g, b) in 0..1.
     */
    public function text($x, $y, $text, $size, $style = 'regular', $color = 0.0, $align = 'left') {
        $text = (string) $text;
        if ($text === '' || !$this->pages) {
            return;
        }
        $font = $this->font($style);
        if ($align !== 'left') {
            $width = $this->text_width($text, $size, $style);
            $x -= $align === 'center' ? $width / 2 : $width;
        }
        $hex = '';
        foreach ($this->codepoints($text) as $code) {
            $hex .= sprintf('%04X', $this->glyph($font, $code)[0]);
        }
        $this->put(sprintf(
            "BT %s /F%d %s Tf %s %s Td <%s> Tj ET\n",
            $this->color($color, false),
            $style === 'bold' ? 2 : 1,
            $this->num($size),
            $this->num($x * self::PT_PER_MM),
            $this->num(($this->height - $y) * self::PT_PER_MM),
            $hex
        ));
    }

    /* --------------------------------------------------------------- shapes */

    public function line($x1, $y1, $x2, $y2, $width_pt = 0.5, $color = 0.0) {
        $this->put(sprintf(
            "%s %s w %s %s m %s %s l S\n",
            $this->color($color, true),
            $this->num($width_pt),
            $this->num($x1 * self::PT_PER_MM),
            $this->num(($this->height - $y1) * self::PT_PER_MM),
            $this->num($x2 * self::PT_PER_MM),
            $this->num(($this->height - $y2) * self::PT_PER_MM)
        ));
    }

    /**
     * @param float|array|null $fill   Fill color, null for none.
     * @param float|array|null $stroke Border color, null for none.
     */
    public function rect($x, $y, $w, $h, $fill = null, $stroke = 0.0, $width_pt = 0.5) {
        if ($fill === null && $stroke === null) {
            return;
        }
        $ops = '';
        if ($fill !== null) {
            $ops .= $this->color($fill, false) . ' ';
        }
        if ($stroke !== null) {
            $ops .= $this->color($stroke, true) . ' ' . $this->num($width_pt) . ' w ';
        }
        $this->put(sprintf(
            "%s%s %s %s %s re %s\n",
            $ops,
            $this->num($x * self::PT_PER_MM),
            $this->num(($this->height - $y - $h) * self::PT_PER_MM),
            $this->num($w * self::PT_PER_MM),
            $this->num($h * self::PT_PER_MM),
            $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S')
        ));
    }

    /**
     * Places a JPEG, scaled to fit inside the given box and centered in it.
     *
     * @param string $jpeg Raw JPEG bytes.
     * @return bool False when the bytes are not a usable JPEG.
     */
    public function image_jpeg($jpeg, $x, $y, $w, $h) {
        if (!$this->pages || !is_string($jpeg) || $jpeg === '') {
            return false;
        }
        $key = md5($jpeg);
        if (!isset($this->image_index[$key])) {
            $info = @getimagesizefromstring($jpeg);
            if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1) {
                return false;
            }
            $channels = isset($info['channels']) ? (int) $info['channels'] : 3;
            $this->images[] = array(
                'data'   => $jpeg,
                'width'  => (int) $info[0],
                'height' => (int) $info[1],
                'space'  => $channels === 1 ? 'DeviceGray' : ($channels === 4 ? 'DeviceCMYK' : 'DeviceRGB'),
            );
            $this->image_index[$key] = count($this->images) - 1;
        }
        $index = $this->image_index[$key];
        $image = $this->images[$index];

        $scale = min($w / $image['width'], $h / $image['height']);
        $draw_w = $image['width'] * $scale;
        $draw_h = $image['height'] * $scale;
        $x += ($w - $draw_w) / 2;
        $y += ($h - $draw_h) / 2;

        $this->put(sprintf(
            "q %s 0 0 %s %s %s cm /I%d Do Q\n",
            $this->num($draw_w * self::PT_PER_MM),
            $this->num($draw_h * self::PT_PER_MM),
            $this->num($x * self::PT_PER_MM),
            $this->num(($this->height - $y - $draw_h) * self::PT_PER_MM),
            $index + 1
        ));
        return true;
    }

    /* --------------------------------------------------------------- output */

    /**
     * @return string The finished PDF file.
     */
    public function output($title = '') {
        if (!$this->pages) {
            $this->add_page();
        }

        $objects = array();
        $add = static function ($body) use (&$objects) {
            $objects[] = $body;
            return count($objects);
        };

        // 1: catalog, 2: page tree - bodies are filled in at the end.
        $add('');
        $add('');

        $font_refs = array();
        foreach (array('regular', 'bold') as $style) {
            $font_refs[] = $this->write_font($this->fonts[$style], $add);
        }

        $image_refs = array();
        foreach ($this->images as $image) {
            $image_refs[] = $add(sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent 8 /Filter /DCTDecode%s /Length %d >>\nstream\n%s\nendstream",
                $image['width'],
                $image['height'],
                $image['space'],
                $image['space'] === 'DeviceCMYK' ? ' /Decode [1 0 1 0 1 0 1 0]' : '',
                strlen($image['data']),
                $image['data']
            ));
        }

        $resources = '<< /Font << /F1 ' . $font_refs[0] . ' 0 R /F2 ' . $font_refs[1] . ' 0 R >>';
        if ($image_refs) {
            $resources .= ' /XObject <<';
            foreach ($image_refs as $i => $ref) {
                $resources .= ' /I' . ($i + 1) . ' ' . $ref . ' 0 R';
            }
            $resources .= ' >>';
        }
        $resources .= ' >>';
        $resources_ref = $add($resources);

        $kids = array();
        $media = sprintf('[0 0 %s %s]', $this->num($this->width * self::PT_PER_MM), $this->num($this->height * self::PT_PER_MM));
        foreach ($this->pages as $content) {
            $content_ref = $add($this->stream($content));
            $kids[] = $add('<< /Type /Page /Parent 2 0 R /MediaBox ' . $media . ' /Resources ' . $resources_ref . ' 0 R /Contents ' . $content_ref . ' 0 R >>') . ' 0 R';
        }

        $info_ref = $add('<< /Title ' . $this->pdf_string($title) . ' /Producer ' . $this->pdf_string('Mockup Generator') . ' /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>');

        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = array();
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R /Info " . $info_ref . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

        return $pdf;
    }

    /* -------------------------------------------------------------- helpers */

    /**
     * Writes one embedded TrueType font (Type0 / Identity-H) and returns the
     * object number of its font dictionary.
     */
    private function write_font(array $font, callable $add) {
        $data = (string) file_get_contents($font['path']);
        $name = 'MGPDFA+' . $font['name'];

        $file_ref = $add($this->stream($data, ' /Length1 ' . strlen($data)));

        $descriptor_ref = $add(sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%s] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV %d /FontFile2 %d 0 R >>',
            $name,
            implode(' ', $font['bbox']),
            $font['ascent'],
            $font['descent'],
            $font['cap_height'],
            $font['stem_v'],
            $file_ref
        ));

        $cid_ref = $add(sprintf(
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW %d /W [0 [%s]] /CIDToGIDMap /Identity >>',
            $name,
            $descriptor_ref,
            $font['widths'][0],
            implode(' ', $font['widths'])
        ));

        // Glyph id -> Unicode, so the text can be searched and copied.
        $map = array();
        foreach ($font['glyphs'] as $code => $glyph) {
            if (!isset($map[$glyph[0]])) {
                $map[$glyph[0]] = sprintf('<%04X> <%04X>', $glyph[0], $code);
            }
        }
        ksort($map);
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($map, 100) as $chunk) {
            $cmap .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }
        $cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $unicode_ref = $add($this->stream($cmap));

        return $add(sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $name,
            $cid_ref,
            $unicode_ref
        ));
    }

    private function stream($data, $extra = '') {
        $filter = '';
        if (function_exists('gzcompress')) {
            $data = gzcompress($data, 6);
            $filter = ' /Filter /FlateDecode';
        }
        return '<<' . $filter . $extra . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
    }

    private function put($ops) {
        if (!$this->pages) {
            return;
        }
        $this->pages[$this->current] .= $ops;
    }

    private function font($style) {
        return $this->fonts[$style === 'bold' ? 'bold' : 'regular'];
    }

    /**
     * @return array{0:int,1:int} Glyph id and advance width (1/1000 em).
     */
    private function glyph(array $font, $code) {
        if (isset($font['glyphs'][$code])) {
            return $font['glyphs'][$code];
        }
        // Non-breaking and other odd spaces print as a plain space, anything
        // else the font does not have as a question mark.
        if ($code === 0x09 || $code === 0x202F || ($code >= 0x2000 && $code <= 0x200A)) {
            return $font['glyphs'][0x20];
        }
        return $font['glyphs'][0x3F];
    }

    /**
     * @return string[] The text as single UTF-8 characters.
     */
    private function chars($text) {
        $text = (string) $text;
        if (function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'ISO-8859-2');
        }
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($chars) ? $chars : array();
    }

    /**
     * @return int[] Unicode code points, control and invisible characters dropped.
     */
    private function codepoints($text) {
        $codes = array();
        foreach ($this->chars($text) as $char) {
            $code = $this->ord($char);
            // Zero-width characters and variation selectors take no room.
            if ($code < 0x20 && $code !== 0x09) {
                continue;
            }
            if (($code >= 0x200B && $code <= 0x200F) || ($code >= 0xFE00 && $code <= 0xFE0F) || $code === 0xFEFF) {
                continue;
            }
            $codes[] = $code;
        }
        return $codes;
    }

    private function ord($char) {
        $first = ord($char[0]);
        if ($first < 0x80) {
            return $first;
        }
        if ($first < 0xE0) {
            return (($first & 0x1F) << 6) | (ord($char[1]) & 0x3F);
        }
        if ($first < 0xF0) {
            return (($first & 0x0F) << 12) | ((ord($char[1]) & 0x3F) << 6) | (ord($char[2]) & 0x3F);
        }
        return (($first & 0x07) << 18) | ((ord($char[1]) & 0x3F) << 12) | ((ord($char[2]) & 0x3F) << 6) | (ord($char[3]) & 0x3F);
    }

    private function color($color, $stroke) {
        if (is_array($color)) {
            return $this->num($color[0]) . ' ' . $this->num($color[1]) . ' ' . $this->num($color[2]) . ($stroke ? ' RG' : ' rg');
        }
        return $this->num($color) . ($stroke ? ' G' : ' g');
    }

    /** Locale-independent number with at most three decimals. */
    private function num($value) {
        $text = number_format((float) $value, 3, '.', '');
        $text = rtrim(rtrim($text, '0'), '.');
        return $text === '' || $text === '-0' ? '0' : $text;
    }

    /** Text as a PDF string object (UTF-16BE with BOM, hex encoded). */
    private function pdf_string($text) {
        $hex = 'FEFF';
        foreach ($this->codepoints($text) as $code) {
            if ($code > 0xFFFF) {
                $code -= 0x10000;
                $hex .= sprintf('%04X%04X', 0xD800 | ($code >> 10), 0xDC00 | ($code & 0x3FF));
            } else {
                $hex .= sprintf('%04X', $code);
            }
        }
        return '<' . $hex . '>';
    }
}
