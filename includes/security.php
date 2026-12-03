<?php
/**
 * Mayhob WP Connector - Security info (read-only diagnostics).
 * debug.log reads are capped to the tail so a huge log can't OOM the request.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Security {

    private $log_tail_bytes = 262144; // 256 KB

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        $ns = MAYHOB_NS;
        $perm = ['MAYHOB_Auth', 'guard'];
        register_rest_route($ns, '/security/check-updates', ['methods' => 'GET', 'callback' => [$this, 'check_updates'],     'permission_callback' => $perm]);
        register_rest_route($ns, '/security/debug-log',     ['methods' => 'GET', 'callback' => [$this, 'get_debug_log'],     'permission_callback' => $perm]);
        register_rest_route($ns, '/security/verify-core',   ['methods' => 'GET', 'callback' => [$this, 'verify_core_files'], 'permission_callback' => $perm]);
        register_rest_route($ns, '/security/system-info',   ['methods' => 'GET', 'callback' => [$this, 'get_system_info'],   'permission_callback' => $perm]);
        register_rest_route($ns, '/status',                ['methods' => 'GET', 'callback' => [$this, 'status'],          'permission_callback' => $perm]);
        register_rest_route($ns, '/plugins/list',           ['methods' => 'GET', 'callback' => [$this, 'list_plugins'],      'permission_callback' => $perm]);
        register_rest_route($ns, '/themes/list',            ['methods' => 'GET', 'callback' => [$this, 'list_themes'],       'permission_callback' => $perm]);
    }

    /**
     * Connection check and capability report. Use this first, to confirm the token works
     * and to see which flags are effectively on. It never returns the token itself.
     */
    public function status() {
        global $wpdb;
        return [
            'plugin'         => 'mayhob-wp-connector',
            'plugin_version' => MAYHOB_VERSION,
            'namespace'      => MAYHOB_NS,
            'wp_version'     => get_bloginfo('version'),
            'php_version'    => PHP_VERSION,
            'db_version'     => $wpdb->db_version(),
            'https'          => is_ssl(),
            'ip_allowlist'   => MAYHOB_Settings::allow_ips() !== '',
            'site_url'       => home_url(),
            'capabilities'   => MAYHOB_Flags::report(),
        ];
    }
    /** Read-only: installed plugins with active state and version. Never changes anything. */
    public function list_plugins() {
        if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $active = (array) get_option('active_plugins', []);
        $out = [];
        foreach (get_plugins() as $file => $data) {
            $out[] = [
                'file'    => $file,
                'name'    => $data['Name'],
                'version' => $data['Version'],
                'active'  => in_array($file, $active, true),
                'author'  => wp_strip_all_tags($data['Author']),
            ];
        }
        MAYHOB_Audit::log('plugins.list', ['count' => count($out)]);
        return ['plugins' => $out, 'total' => count($out), 'active' => count(array_filter($out, fn($p) => $p['active']))];
    }

    /** Read-only: installed themes with the active one flagged. */
    public function list_themes() {
        $active = get_stylesheet();
        $out = [];
        foreach (wp_get_themes() as $slug => $theme) {
            $out[] = [
                'slug'    => $slug,
                'name'    => $theme->get('Name'),
                'version' => $theme->get('Version'),
                'active'  => $slug === $active,
            ];
        }
        MAYHOB_Audit::log('themes.list', ['count' => count($out)]);
        return ['themes' => $out, 'total' => count($out), 'active' => $active];
    }

    public function check_updates() {
        require_once ABSPATH . 'wp-admin/includes/update.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        wp_update_plugins();
        wp_update_themes();
        $core = get_core_updates();
        $plugins = get_plugin_updates();
        $themes = get_theme_updates();
        return [
            'core'         => $core,
            'plugins'      => $plugins,
            'themes'       => $themes,
            'totalUpdates' => (is_array($core) ? count($core) : 0) + count($plugins) + count($themes),
        ];
    }

    public function get_debug_log() {
        $debug_file = WP_CONTENT_DIR . '/debug.log';
        if (!file_exists($debug_file)) return ['exists' => false, 'content' => ''];

        $size = filesize($debug_file);
        $fh = fopen($debug_file, 'rb');
        if ($fh === false) return new WP_Error('read_failed', 'Could not open debug log', ['status' => 500]);
        if ($size > $this->log_tail_bytes) fseek($fh, -$this->log_tail_bytes, SEEK_END);
        $content = stream_get_contents($fh);
        fclose($fh);

        return [
            'exists'    => true,
            'size'      => $size,
            'truncated' => $size > $this->log_tail_bytes,
            'content'   => $content,
        ];
    }

    public function verify_core_files() {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (!function_exists('get_core_checksums')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
        $checksums = get_core_checksums(get_bloginfo('version'), get_locale());
        if (!$checksums) return ['verified' => false, 'message' => 'Could not get checksums'];
        $modified = [];
        foreach ($checksums as $file => $checksum) {
            $filepath = ABSPATH . $file;
            if (file_exists($filepath) && md5_file($filepath) !== $checksum) $modified[] = $file;
        }
        return ['verified' => count($modified) === 0, 'modified' => $modified, 'total' => count($checksums)];
    }

    public function get_system_info() {
        global $wpdb;
        return [
            'wp_version'      => get_bloginfo('version'),
            'php_version'     => PHP_VERSION,
            'mysql_version'   => $wpdb->db_version(),
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown',
            'max_upload'      => ini_get('upload_max_filesize'),
            'memory_limit'    => ini_get('memory_limit'),
            'timezone'        => wp_timezone_string(),
            'plugin_version'  => MAYHOB_VERSION,
        ];
    }
}
