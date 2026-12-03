<?php
/**
 * Mayhob WP Connector - Audit log.
 * Append-only JSON-lines log, web-denied. Records every state-touching action.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Audit {

    private static $dir;

    private static function dir() {
        if (self::$dir) return self::$dir;
        $d = WP_CONTENT_DIR . '/mayhob-logs';
        if (!file_exists($d)) {
            wp_mkdir_p($d);
            @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($d . '/index.php', "<?php // silence\n");
        }
        return self::$dir = $d;
    }

    /**
     * @param string $action  e.g. file.write, db.query
     * @param array  $data    non-sensitive context
     * @param string $result  ok | denied | error
     */
    public static function log($action, $data = [], $result = 'ok') {
        $entry = [
            'ts'     => gmdate('c'),
            'action' => $action,
            'result' => $result,
            'user'   => get_current_user_id(),
            'ip'     => MAYHOB_Audit::client_ip(),
            'data'   => $data,
        ];
        @file_put_contents(
            self::dir() . '/audit.log',
            wp_json_encode($entry) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }

    public static function client_ip() {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        return is_string($ip) ? $ip : '';
    }
}
