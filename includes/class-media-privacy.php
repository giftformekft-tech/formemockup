<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * A nyomdai mintafájlok és a naplók ne legyenek nyilvánosan megtalálhatók.
 *
 * A WordPress média API-ja bejelentkezés nélkül kilistázza a teljes médiatárat,
 * benne a nyomtatásra kész AI-mintákkal. A bolt felülete nem használja ezt a
 * listát, ezért látogatónak nem adjuk ki, a mintafájlok pedig azonosító alapján
 * sem kérhetők le. A mockupképeket ez nem érinti.
 */
class MG_Media_Privacy {
    /** Nyomdai mintafájlt jelöl a mellékleten. */
    const META_DESIGN = '_mg_design_file';
    const LOGS_OPTION = 'mg_public_logs_removed';

    public static function init() {
        add_filter('rest_request_before_callbacks', array(__CLASS__, 'guard_rest_media'), 10, 3);
        add_action('template_redirect', array(__CLASS__, 'guard_attachment_page'), 0);
        add_action('admin_init', array(__CLASS__, 'remove_public_logs'));
    }

    public static function mark_design($attachment_id) {
        $attachment_id = absint($attachment_id);
        if ($attachment_id > 0) {
            update_post_meta($attachment_id, self::META_DESIGN, 1);
        }
    }

    /** True, ha a melléklet nyomdai mintafájl. */
    public static function is_design($attachment_id) {
        global $wpdb;
        $attachment_id = absint($attachment_id);
        if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment') {
            return false;
        }
        if (get_post_meta($attachment_id, self::META_DESIGN, true)) {
            return true;
        }
        $file = (string) get_post_meta($attachment_id, '_wp_attached_file', true);
        if (strpos($file, 'mg_mockups/') === 0) {
            return false;
        }
        // A jelölés bevezetése előtt készült AI-minták a fájlnevükről ismerhetők fel.
        if (preg_match('/-ai-(?:ujraterv|duplikatum)-\d{14}-[0-9a-f]{6}/', $file)) {
            return true;
        }
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = '_mg_last_design_attachment' AND meta_value = %s LIMIT 1",
            (string) $attachment_id
        ));
    }

    public static function guard_rest_media($response, $handler, $request) {
        if (is_wp_error($response) || !$request instanceof WP_REST_Request
            || !preg_match('#^/wp/v2/media(?:/(\d+))?/?$#', (string) $request->get_route(), $match)
            || !in_array($request->get_method(), array('GET', 'HEAD'), true)
            || current_user_can('upload_files')) {
            return $response;
        }
        if (!empty($match[1]) && !self::is_design($match[1])) {
            return $response;
        }
        return new WP_Error(
            'mg_media_private',
            __('A médiatár listája nem nyilvános.', 'mgdtp'),
            array('status' => rest_authorization_required_code())
        );
    }

    /** Az /?attachment_id=… cím különben átirányítana a mintafájlra. */
    public static function guard_attachment_page() {
        if (!is_attachment() || current_user_can('upload_files') || !self::is_design(get_queried_object_id())) {
            return;
        }
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /** A régi verziók által a nyilvános uploads mappába írt naplók törlése, egyszer. */
    public static function remove_public_logs() {
        if (get_option(self::LOGS_OPTION)) {
            return;
        }
        $uploads = wp_upload_dir();
        if (empty($uploads['basedir'])) {
            return;
        }
        $remaining = false;
        foreach (array('mg-supplier-export-debug.log', 'migration_debug.txt') as $name) {
            $path = trailingslashit($uploads['basedir']) . $name;
            if (is_file($path) && !@unlink($path)) {
                $remaining = true;
            }
        }
        if (!$remaining) {
            update_option(self::LOGS_OPTION, 1, true);
        }
    }
}
