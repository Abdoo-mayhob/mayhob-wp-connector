<?php
/**
 * Mayhob WP Connector - Performance / maintenance.
 * Destructive cleanups require an explicit confirm flag and are audited.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Performance {

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        $ns = MAYHOB_NS;
        $perm = ['MAYHOB_Auth', 'guard'];
        register_rest_route($ns, '/performance/clear-cache',    ['methods' => 'POST', 'callback' => [$this, 'clear_cache'],       'permission_callback' => $perm]);
        register_rest_route($ns, '/performance/optimize-db',    ['methods' => 'POST', 'callback' => [$this, 'optimize_database'],  'permission_callback' => $perm]);
        register_rest_route($ns, '/performance/cleanup',        ['methods' => 'POST', 'callback' => [$this, 'cleanup_database'],   'permission_callback' => $perm]);
        register_rest_route($ns, '/performance/flush-rewrites', ['methods' => 'POST', 'callback' => [$this, 'flush_rewrites'],     'permission_callback' => $perm]);
    }

    public function clear_cache() {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'");
        if (function_exists('wp_cache_flush')) wp_cache_flush();
        MAYHOB_Audit::log('perf.clear_cache', []);
        return ['cleared' => ['transients', 'object_cache'], 'success' => true];
    }

    public function optimize_database() {
        global $wpdb;
        $tables = $wpdb->get_results('SHOW TABLES', ARRAY_N);
        $optimized = 0;
        foreach ($tables as $t) {
            $name = str_replace('`', '', $t[0]);
            $wpdb->query("OPTIMIZE TABLE `$name`");
            $optimized++;
        }
        MAYHOB_Audit::log('perf.optimize_db', ['tables' => $optimized]);
        return ['tables' => $optimized, 'success' => true];
    }

    public function cleanup_database($request) {
        global $wpdb;
        $on = function ($key) use ($request) { return rest_sanitize_boolean($request->get_param($key)); };
        if (!$on('confirm')) {
            return new WP_Error('confirm_required', 'Pass confirm=true to run destructive cleanup.', ['status' => 400]);
        }
        $removed = ['revisions' => 0, 'auto_drafts' => 0, 'spam' => 0, 'trash' => 0];
        if ($on('revisions'))  $removed['revisions']   = (int) $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = 'revision'");
        if ($on('autodrafts')) $removed['auto_drafts'] = (int) $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_status = 'auto-draft'");
        if ($on('spam'))       $removed['spam']        = (int) $wpdb->query("DELETE FROM {$wpdb->comments} WHERE comment_approved = 'spam'");
        if ($on('trash'))      $removed['trash']       = (int) $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_status = 'trash'");
        MAYHOB_Audit::log('perf.cleanup', $removed);
        return ['removed' => $removed, 'total' => array_sum($removed)];
    }

    public function flush_rewrites() {
        flush_rewrite_rules();
        MAYHOB_Audit::log('perf.flush_rewrites', []);
        return ['success' => true];
    }
}
