<?php
// Real Imagick required. Optional first argument: an exported PNG to inspect in memory.
define('ABSPATH', __DIR__);
define('HOUR_IN_SECONDS', 3600);
function __($value, $domain = '') { return $value; }
$mg_options = array();
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['mg_options']) ? $GLOBALS['mg_options'][$name] : $default; }
$target_cm = 1.016;
function mgsc_get_print_height_cm($type, $size) { return $GLOBALS['target_cm']; }
require_once dirname(__DIR__) . '/includes/class-image-utils.php';
require_once dirname(__DIR__) . '/admin/class-order-design-download.php';
if (!extension_loaded('imagick')) { fwrite(STDERR, "Real Imagick required.\n"); exit(1); }
$checks = 0;
function verify($ok, $label) {
    $GLOBALS['checks']++;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'ok - ' . $label . "\n";
}
function dark_pixels($image) {
    $count = 0;
    for ($y = 0; $y < $image->getImageHeight(); $y++) {
        $row = $image->exportImagePixels(0, $y, $image->getImageWidth(), 1, 'RGBA', Imagick::PIXEL_FLOAT);
        for ($x = 0; $x < count($row); $x += 4) {
            if ($row[$x + 3] > 0.99 && max($row[$x], $row[$x + 1], $row[$x + 2]) < 0.12) $count++;
        }
    }
    return $count;
}
$dir = sys_get_temp_dir() . '/mg-black-edge-' . bin2hex(random_bytes(5));
mkdir($dir);
$temps = $cache = array();
try {
    $source = new Imagick();
    $source->newImage(32, 40, new ImagickPixel('transparent'), 'png');
    $rgba = array();
    for ($y = 0; $y < 40; $y++) {
        for ($x = 0; $x < 32; $x++) {
            $pixel = array(0, 0, 0, 0);
            if ($x >= 6 && $x <= 25 && $y >= 5 && $y <= 34) $pixel = array(0.02, 0.02, 0.02, 0.6);
            if ($x >= 7 && $x <= 24 && $y >= 6 && $y <= 33) $pixel = array(0.02, 0.02, 0.02, 1);
            if ($x >= 10 && $x <= 21 && $y >= 9 && $y <= 30) $pixel = array(1, 1, 1, 1);
            foreach ($pixel as $v) $rgba[] = $v;
        }
    }
    $source->importImagePixels(0, 0, 32, 40, 'RGBA', Imagick::PIXEL_FLOAT, $rgba);
    $path = $dir . '/source.png';
    $source->writeImage($path);
    $original_hash = hash_file('sha256', $path);
    $prepare = new ReflectionMethod('MG_Order_Design_Download', 'prepare_export_png');
    foreach (array(0.0, 1.016) as $target_cm) {
        $cache = array();
        $plain_path = $prepare->invokeArgs(null, array($path, 'polo', 'M', &$cache, &$temps, false, false));
        $plain = new Imagick($plain_path);
        verify(dark_pixels($plain) > 0, 'normal export retains the black outline, print height ' . $target_cm);
        $clean_path = $prepare->invokeArgs(null, array($path, 'polo', 'M', &$cache, &$temps, false, true));
        $clean = new Imagick($clean_path);
        foreach (array($plain_path, $clean_path) as $export_path) {
            $header = file_get_contents($export_path, false, null, 0, 33);
            verify(ord($header[24]) === 8 && ord($header[25]) === 6, 'serialized export is always 8-bit RGBA, including monochrome art');
        }
        verify(dark_pixels($clean) === 0, 'second black removal clears dark remnants after final alpha, print height ' . $target_cm);
        $white = $clean->getImagePixelColor((int) ($clean->getImageWidth() / 2), (int) ($clean->getImageHeight() / 2))->getColor(true);
        verify($white['r'] > 0.99 && $white['g'] > 0.99 && $white['b'] > 0.99 && $white['a'] > 0.99, 'white letter interior stays opaque white');
        $alpha = $clean->exportImagePixels(0, 0, $clean->getImageWidth(), $clean->getImageHeight(), 'A', Imagick::PIXEL_FLOAT);
        verify(count(array_filter($alpha, fn($v) => $v > 0.00002 && $v < 0.99998)) === 0, 'final mask remains binary');
        if ($target_cm > 0) verify($clean->getImageHeight() === 120 && $plain->getImageHeight() === 120, 'both export modes use the configured physical height after cropping');
        $resolution = $clean->getImageResolution();
        verify(abs($resolution['y'] * 2.54 - 300) < 0.01, 'serialized PNG retains 300 DPI for the exact physical print size');
        $w = $clean->getImageWidth(); $h = $clean->getImageHeight();
        foreach (array(array(0,0,$w,1), array(0,$h-1,$w,1), array(0,0,1,$h), array($w-1,0,1,$h)) as $edge) {
            verify(max($clean->exportImagePixels($edge[0],$edge[1],$edge[2],$edge[3],'A',Imagick::PIXEL_FLOAT)) > 0,
                'final export has no fully transparent outer row or column');
        }
        if ($target_cm === 0.0) verify($w === 12 && $h === 22, 'crop uses surviving white artwork after the second black removal');
        $plain->clear(); $clean->clear();
    }
    verify(hash_file('sha256', $path) === $original_hash, 'source file is unchanged');
    $large_path = $prepare->invokeArgs(null, array($path, 'polo', 'M', &$cache, &$temps, true, true));
    $large = new Imagick($large_path);
    verify($large->getImageWidth() > $large->getImageHeight() &&
        $large->getImageHeight() === (int) round(MG_Order_Design_Download::LARGE_PRINT_SHORT_SIDE_CM * MG_Order_Design_Download::EXPORT_DPI / 2.54),
        'large print rotates cropped artwork and sets its exact configured short side');
    $large->clear();
    // Reproduce the failing RIP format: 1-bit gray + tRNS. No resizing is
    // requested here, so decoded pixels must survive the format conversion.
    $mono = new Imagick();
    $mono->newImage(2, 2, new ImagickPixel('transparent'), 'png');
    $mono->importImagePixels(0, 0, 2, 2, 'RGBA', Imagick::PIXEL_CHAR,
        array(255,255,255,255, 0,0,0,0, 0,0,0,0, 255,255,255,255));
    $mono->setOption('png:color-type', '0');
    $mono->setOption('png:bit-depth', '1');
    $mono_path = $dir . '/mono.png';
    $mono->writeImage($mono_path);
    $header = file_get_contents($mono_path, false, null, 0, 33);
    verify(ord($header[24]) === 1 && ord($header[25]) === 0, 'fixture reproduces reported 1-bit grayscale source');
    $target_cm = 0.0;
    $mono_export = $prepare->invokeArgs(null, array($mono_path, 'polo', 'M', &$cache, &$temps, false, false));
    $header = file_get_contents($mono_export, false, null, 0, 33);
    verify(ord($header[24]) === 8 && ord($header[25]) === 6, '1-bit source is exported as explicit 8-bit RGBA');
    $roundtrip = new Imagick($mono_export);
    verify($roundtrip->getImageWidth() === 2 && $roundtrip->getImageHeight() === 2 &&
        $roundtrip->exportImagePixels(0,0,2,2,'RGBA',Imagick::PIXEL_CHAR) ===
        $mono->exportImagePixels(0,0,2,2,'RGBA',Imagick::PIXEL_CHAR), 'format conversion preserves every decoded pixel and transparency');
    $roundtrip->clear(); $mono->clear();
    // Default tuning (12% threshold, 25% relative saturation): only true
    // near-blacks go. Dark grays, near-black tinted colors and saturated dark
    // colors (dark green, navy, burgundy, brown) are kept.
    $strip_swatch = function (array $keep, array $drop, array $args, $label) {
        $count = count($keep) + count($drop);
        $swatch = new Imagick();
        $swatch->newImage($count, 1, new ImagickPixel('transparent'), 'png');
        $bytes = array();
        foreach (array_merge($keep, $drop) as $rgb) array_push($bytes, $rgb[0], $rgb[1], $rgb[2], 255);
        $swatch->importImagePixels(0, 0, $count, 1, 'RGBA', Imagick::PIXEL_CHAR, $bytes);
        MG_Image_Utils::strip_neutral_black_to_transparent($swatch, ...$args);
        $after = $swatch->exportImagePixels(0, 0, $count, 1, 'RGBA', Imagick::PIXEL_CHAR);
        for ($i = 0; $i < $count; $i++) {
            $rgb = sprintf('#%02x%02x%02x', $bytes[$i * 4], $bytes[$i * 4 + 1], $bytes[$i * 4 + 2]);
            verify(array_slice($after, $i * 4, 3) === array_slice($bytes, $i * 4, 3), $label . ': black removal never alters RGB of ' . $rgb);
            verify($i < count($keep) ? $after[$i * 4 + 3] === 255 : $after[$i * 4 + 3] === 0, $label . ': ' . ($i < count($keep) ? 'kept ' : 'removed ') . $rgb);
        }
        $swatch->clear();
    };
    $defaults = MG_Image_Utils::black_strip_settings();
    verify($defaults === array('threshold' => 12.0, 'saturation' => 25.0), 'unsaved settings use the 12% / 25% defaults');
    $strip_swatch(
        array(array(1,50,32), array(0,77,0), array(0,86,63), array(11,61,11), array(27,77,27), array(47,79,47), array(0,51,0), array(0,64,0), array(25,25,112), array(0,0,128), array(75,0,0), array(61,43,31),
            array(32,32,32), array(51,51,51), array(63,63,63), array(35,31,32), array(16,16,30), array(0,0,51)),
        array(array(0,0,0), array(10,10,10), array(26,26,26), array(30,30,30), array(20,28,22), array(8,4,12)),
        array($defaults['threshold'], $defaults['saturation'], true),
        'default'
    );
    // A higher threshold reaches the dark grays again; relative saturation
    // still protects tinted dark colors the old fixed 10% chroma removed.
    $strip_swatch(
        array(array(0,51,0), array(42,42,64), array(48,36,30)),
        array(array(51,51,51), array(63,63,63), array(35,31,32), array(58,52,52)),
        array(25.0, 25.0, true),
        '25% threshold'
    );
    $mg_options['mg_black_strip_settings'] = array('threshold' => '18', 'saturation' => '40');
    verify(MG_Image_Utils::black_strip_settings() === array('threshold' => 18.0, 'saturation' => 40.0), 'saved settings are used');
    $mg_options['mg_black_strip_settings'] = array('threshold' => '500', 'saturation' => '-3');
    verify(MG_Image_Utils::black_strip_settings() === array('threshold' => 50.0, 'saturation' => 0.0), 'saved settings are clamped to safe ranges');
    $mg_options['mg_black_strip_settings'] = 'garbage';
    verify(MG_Image_Utils::black_strip_settings() === $defaults, 'invalid saved settings fall back to defaults');
    $mg_options['mg_black_strip_settings'] = array('threshold' => '30', 'saturation' => '25');
    $target_cm = 0.0;
    $gray = new Imagick();
    $gray->newImage(3, 1, new ImagickPixel('transparent'), 'png');
    $gray->importImagePixels(0, 0, 3, 1, 'RGBA', Imagick::PIXEL_CHAR, array(255,255,255,255, 60,60,60,255, 255,255,255,255));
    $gray_path = $dir . '/gray.png';
    $gray->writeImage($gray_path);
    $gray->clear();
    $cache = array();
    $gray_export = new Imagick($prepare->invokeArgs(null, array($gray_path, 'polo', 'M', &$cache, &$temps, false, true)));
    verify($gray_export->getImagePixelColor(1, 0)->getColor(true)['a'] < 0.01, 'export applies the saved threshold (#3c3c3c removed at 30%)');
    $gray_export->clear();
    $mg_options['mg_black_strip_settings'] = array();
    $cache = array();
    $gray_export = new Imagick($prepare->invokeArgs(null, array($gray_path, 'polo', 'M', &$cache, &$temps, false, true)));
    verify($gray_export->getImagePixelColor(1, 0)->getColor(true)['a'] > 0.99, 'default export keeps the #3c3c3c dark gray');
    $gray_export->clear();
    $rgb_only = new Imagick();
    $rgb_only->newImage(2, 1, new ImagickPixel('black'), 'png');
    $rgb_only->setImageAlphaChannel(Imagick::ALPHACHANNEL_DEACTIVATE);
    MG_Image_Utils::strip_neutral_black_to_transparent($rgb_only, 12.0, 25.0, true);
    verify(max($rgb_only->exportImagePixels(0, 0, 2, 1, 'A', Imagick::PIXEL_CHAR)) === 0, 'images without alpha channel get black removed too');
    $rgb_only->clear();
    try {
        MG_Image_Utils::strip_neutral_black_to_transparent(new Imagick(), 12.0, 25.0, true);
        throw new Exception('Empty image should fail the strict final color pass');
    } catch (RuntimeException $e) {
        verify(str_contains($e->getMessage(), 'Nem sikerült'), 'final color pass reports native failures instead of silently exporting');
    }
    if (!empty($argv[1])) {
        $actual = new Imagick($argv[1]);
        $before_dark = dark_pixels($actual);
        $before_signature = $actual->getImageSignature();
        $original = clone $actual;
        MG_Image_Utils::threshold_alpha_binary($actual);
        $tuning = MG_Image_Utils::black_strip_settings();
        MG_Image_Utils::strip_neutral_black_to_transparent($actual, $tuning['threshold'], $tuning['saturation'], true);
        MG_Image_Utils::threshold_alpha_binary($actual);
        verify($before_dark > 0 && dark_pixels($actual) === 0, 'attached export: all ' . $before_dark . ' near-black opaque pixels removed in memory');
        $preserved = true;
        for ($y = 0; $y < $actual->getImageHeight(); $y++) {
            $old = $original->exportImagePixels(0, $y, $actual->getImageWidth(), 1, 'RGBA', Imagick::PIXEL_CHAR);
            $row = $actual->exportImagePixels(0, $y, $actual->getImageWidth(), 1, 'RGBA', Imagick::PIXEL_CHAR);
            for ($i = 0; $i < count($old); $i += 4) {
                if ($old[$i + 3] === 255 && min($old[$i], $old[$i + 1], $old[$i + 2]) >= 128 && array_slice($old, $i, 4) !== array_slice($row, $i, 4)) $preserved = false;
            }
        }
        verify($preserved, 'attached export: opaque light/white pixels unchanged');
        verify((new Imagick($argv[1]))->getImageSignature() === $before_signature, 'attached original is never overwritten');
        $actual->clear(); $original->clear();
    }
    echo "\n" . $checks . " real Imagick checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    foreach (array_unique($temps) as $temp) if (is_file($temp)) unlink($temp);
    foreach (glob($dir . '/*') as $temp) unlink($temp);
    rmdir($dir);
}
