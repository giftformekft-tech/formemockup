<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * A megfelelőség szavatolásáról szóló egységes uniós („harmonizált”) értesítés.
 *
 * Az (EU) 2025/1960 végrehajtási rendelet I. melléklete szerinti, színes, magyar nyelvű kép.
 * A kép egyetlen eleme sem szerkeszthető, ezért csak a hivatalos fájl cserélhető ki.
 *
 * Megjelenés: mindig az oldal legalján, a lábléc fölött. A termékoldalon a teljes kép, a többi
 * oldalon (a pénztárban is) egy hivatkozás, amely megnyitja. A kosár- és a megrendelő gomb közelébe nem kerül.
 */
class MG_Legal_Guarantee_Notice {

    const IMAGE = 'assets/images/legal-guarantee-notice-hu.jpg';
    const IMAGE_WIDTH = 1186;
    const IMAGE_HEIGHT = 1671;

    const PREVIEW = 'assets/images/legal-guarantee-notice-hu-small.webp';
    const PREVIEW_WIDTH = 132;
    const PREVIEW_HEIGHT = 186;

    /** A képen lévő QR-kód címe. */
    const MORE_URL = 'https://europa.eu/youreurope/citizens/consumers/shopping/guarantees-returns/index_hu.htm';

    const LABEL = 'Az Ön jogszabályi szavatossági jogai';

    /** Egy oldalon csak egyszer jelenik meg. */
    private static $done = false;

    private static $has_link = false;

    public static function init() {
        add_action('wp_head', array(__CLASS__, 'print_style'), 99);
        add_action('woocommerce_after_single_product', array(__CLASS__, 'render_full'), 99);
        add_action('astra_footer_before', array(__CLASS__, 'render_link'));
        // Ha a sablon nem Astra, a hivatkozás az oldal végére kerül.
        add_action('wp_footer', array(__CLASS__, 'render_link'), 1);
        add_action('wp_footer', array(__CLASS__, 'render_dialog'), 20);
    }

    private static function url($file) {
        return plugins_url($file, dirname(__DIR__) . '/mockup-generator.php') . '?ver=' . (defined('MG_VERSION') ? MG_VERSION : '1');
    }

    /** A kép teljes szövege, hogy képernyőolvasóval és kép nélkül is elérhető legyen. */
    private static function alt() {
        return 'Jogszabályi szavatosság. Legalább kétéves szavatosság az Európai Unióban értékesített áruk esetében. '
            . 'A fogyasztók érvényesíthetik a megfelelőség szavatolására vonatkozó jogszabályi kötelezettség alapján őket megillető jogokat, például akkor, ha az általuk megvásárolt termék nem felel meg a leírásnak; nem rendeltetésszerűen működik. '
            . 'Az eladó felelős minden olyan hibáért, amely az áru átadásakor fennállt, és amely a szavatossági időn belül válik nyilvánvalóvá. '
            . 'Ilyen esetben az eladónak fel kell ajánlania a következőket: ingyenes javítás vagy ingyenes csere; egyes esetekben árcsökkentés vagy teljes árvisszatérítés. '
            . 'Egyes országokban hosszabb a jogszabályban előírt szavatossági idő. Használt cikkek esetében rövidebb időszak alkalmazható, de annak legalább egy évnek kell lennie. '
            . 'Ha szeretne többet megtudni arról, hogy milyen jogok illetik meg egy adott országban, olvassa be a QR-kódot, vagy kérdezze meg az eladót. '
            . 'Teendők abban az esetben, ha Ön olyan árut vett át, amely nem megfelelő: 1. A lehető leghamarabb vegye fel a kapcsolatot az eladóval, és közölje vele a hibát. '
            . '2. Mutassa be a vásárlást igazoló dokumentumot, amely lehet például nyugta, számla vagy bankszámlakivonat. '
            . 'Az eladók és a gyártók a jogszabályban előírt szavatosságtól függetlenül kereskedelmi jótállást is kínálhatnak. Például ez a GARAN címke a gyártó által többletköltségek nélkül kínált, tartósságra vonatkozó kereskedelmi jótállást jelöl, mely a termék egészére kiterjed.';
    }

    /** A teljes kép; kattintásra eredeti méretben nyílik meg. */
    private static function image() {
        return '<a href="' . esc_url(self::url(self::IMAGE)) . '" target="_blank" rel="noopener">'
            . '<img src="' . esc_url(self::url(self::IMAGE)) . '" width="' . self::IMAGE_WIDTH . '" height="' . self::IMAGE_HEIGHT . '" loading="lazy" decoding="async" data-no-lazy="1" alt="' . esc_attr(self::alt()) . '"></a>'
            . '<p><a href="' . esc_url(self::MORE_URL) . '" target="_blank" rel="noopener">További tudnivalók az Európai Unió honlapján</a></p>';
    }

    public static function render_full() {
        self::$done = true;
        echo '<section class="mg-guarantee-full" aria-label="' . esc_attr(self::LABEL) . '">' . self::image() . '</section>';
    }

    public static function render_link() {
        if (self::$done) {
            return;
        }
        self::$done = true;
        self::$has_link = true;
        echo '<div class="mg-guarantee-footer"><a class="mg-guarantee-link" data-mg-guarantee href="' . esc_url(self::url(self::IMAGE)) . '" target="_blank" rel="noopener">'
            . '<img src="' . esc_url(self::url(self::PREVIEW)) . '" width="' . self::PREVIEW_WIDTH . '" height="' . self::PREVIEW_HEIGHT . '" loading="lazy" decoding="async" data-no-lazy="1" alt="">'
            . '<span><strong>' . esc_html(self::LABEL) . '</strong><small>Hivatalos uniós tájékoztató megnyitása</small></span></a></div>';
    }

    public static function render_dialog() {
        if (!self::$has_link) {
            return;
        }
        ?>
<dialog id="mg-guarantee-dialog" class="mg-guarantee-dialog" aria-label="<?php echo esc_attr(self::LABEL); ?>">
    <button type="button" class="mg-guarantee-close" data-mg-guarantee-close>Bezárás</button>
    <?php echo self::image(); ?>
</dialog>
<script>
(function () {
    var dialog = document.getElementById('mg-guarantee-dialog');
    // Régi böngészőben a hivatkozás új lapon nyitja meg a képet.
    if (!dialog || !dialog.showModal) { return; }
    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target.closest) { return; }
        if (target.closest('[data-mg-guarantee]')) {
            if (event.ctrlKey || event.metaKey || event.shiftKey) { return; }
            event.preventDefault();
            if (!dialog.open) { dialog.showModal(); dialog.scrollTop = 0; }
        } else if (target === dialog || target.closest('[data-mg-guarantee-close]')) {
            dialog.close();
        }
    });
})();
</script>
        <?php
    }

    public static function print_style() {
        ?>
<style id="mg-guarantee-style">
.mg-guarantee-link{display:inline-flex;align-items:center;gap:12px;max-width:100%;box-sizing:border-box;padding:8px 12px;border:1px solid #d5dbe5;border-radius:10px;background:#fff;color:#1c2738;text-align:left;text-decoration:none}
.mg-guarantee-link:hover,.mg-guarantee-link:focus{border-color:#039;color:#1c2738}
.mg-guarantee-link img{flex:none;width:44px;height:auto;margin:0;border:1px solid #d5dbe5}
.mg-guarantee-link span{line-height:1.35;font-size:14px}
.mg-guarantee-link small{display:block;font-size:13px;color:#4b5768;text-decoration:underline}
.mg-guarantee-full{clear:both;max-width:440px;margin:32px auto;text-align:center;font-size:14px}
.mg-guarantee-full img,.mg-guarantee-dialog img{display:block;width:100%;height:auto;margin:0 auto 10px}
.mg-guarantee-footer{clear:both;padding:24px 20px;text-align:center}
.mg-guarantee-dialog{box-sizing:border-box;width:min(94vw,680px);max-width:none;max-height:94vh;margin:auto;padding:12px 14px;overflow:auto;border:0;border-radius:10px;background:#fff;color:#1c2738;text-align:center;font-size:14px}
.mg-guarantee-dialog::backdrop{background:rgba(15,23,42,.7)}
.mg-guarantee-dialog p{margin:0 0 4px}
button.mg-guarantee-close{position:sticky;top:0;z-index:1;display:block;margin:0 0 10px auto;padding:10px 16px;border:0;border-radius:8px;background:#1c2738;color:#fff;font-size:14px;line-height:1.2}
</style>
        <?php
    }
}
