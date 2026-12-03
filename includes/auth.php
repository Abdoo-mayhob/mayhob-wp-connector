<?php
/**
 * Mayhob WP Connector - Authentication / gatekeeper.
 *
 * Trust model (deliberately NOT WordPress users):
 *   - A single shared secret, generated under Tools -> Mayhob Connector (or MAYHOB_API_TOKEN
 *     in wp-config.php). See MAYHOB_Settings.
 *   - Checked with hash_equals() against the X-MAYHOB-Token header (or the token param).
 *   - Fails CLOSED: without a token, every route returns 503 and does nothing.
 *   - Optional IP allowlist (comma list).
 *   - HTTPS required unless host is localhost / *.test / 127.0.0.1.
 *   - Brute-force lockout: N bad tokens from one IP -> temporary 429 (transient-backed).
 *
 * This permission callback is attached ONLY to mayhob/v1 routes. It never touches
 * the global REST auth stack (unlike the original plugin's site-wide Basic Auth filter).
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Auth {

    const MAX_FAILS   = 10;     // bad tokens per IP
    const LOCK_WINDOW = 900;    // seconds

    public function __construct() {
        // Nothing to hook globally. Modules call MAYHOB_Auth::guard() as their permission_callback.
    }

    /** Is the plugin configured at all? */
    public static function configured() {
        return MAYHOB_Settings::token_source() !== 'none';
    }

    /** Permission callback used by every module. Returns true or a WP_Error with proper status. */
    public static function guard($request = null) {
        // 1. Configured?
        if (!self::configured()) {
            return new WP_Error('mayhob_unconfigured',
                'Not configured. Generate a token in wp-admin under Tools > Mayhob Connector.',
                ['status' => 503]);
        }

        $ip = MAYHOB_Audit::client_ip();

        // 2. Transport security (allow plain HTTP only on local hosts).
        if (!self::is_local_host() && !is_ssl()) {
            return new WP_Error('mayhob_insecure_transport',
                'HTTPS is required.', ['status' => 403]);
        }

        // 3. Lockout check.
        if (self::is_locked($ip)) {
            return new WP_Error('mayhob_locked',
                'Too many failed attempts. Try again later.', ['status' => 429]);
        }

        // 4. IP allowlist (optional).
        if (!self::ip_allowed($ip)) {
            MAYHOB_Audit::log('auth.ip_blocked', ['ip' => $ip], 'denied');
            return new WP_Error('mayhob_ip_blocked', 'IP not allowed.', ['status' => 403]);
        }

        // 5. Token.
        $provided = self::extract_token($request);
        if (!MAYHOB_Settings::verify_token($provided)) {
            self::register_fail($ip);
            MAYHOB_Audit::log('auth.bad_token', ['ip' => $ip], 'denied');
            return new WP_Error('mayhob_bad_token', 'Invalid or missing token.', ['status' => 401]);
        }

        self::clear_fails($ip);
        return true;
    }

    private static function extract_token($request) {
        // Header first (preferred), then explicit param. Never from cookies.
        $hdr = '';
        if ($request instanceof WP_REST_Request) {
            $hdr = $request->get_header('x_mayhob_token');
            if (!$hdr) {
                $p = $request->get_param('token');
                if (is_string($p)) $hdr = $p;
            }
        }
        if (!$hdr && isset($_SERVER['HTTP_X_MAYHOB_TOKEN'])) {
            $hdr = $_SERVER['HTTP_X_MAYHOB_TOKEN'];
        }
        return is_string($hdr) ? trim($hdr) : '';
    }

    private static function is_local_host() {
        $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
        $host = preg_replace('/:\d+$/', '', $host);
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') return true;
        if (substr($host, -5) === '.test' || substr($host, -6) === '.local') return true;
        return false;
    }

    private static function ip_allowed($ip) {
        $allowed = MAYHOB_Settings::allow_ips();
        if ($allowed === '') return true;
        $list = array_filter(array_map('trim', explode(',', $allowed)));
        return in_array($ip, $list, true);
    }

    private static function lock_key($ip) { return 'mayhob_fails_' . md5($ip); }

    private static function is_locked($ip) {
        return (int) get_transient(self::lock_key($ip)) >= self::MAX_FAILS;
    }
    private static function register_fail($ip) {
        $k = self::lock_key($ip);
        $n = (int) get_transient($k) + 1;
        set_transient($k, $n, self::LOCK_WINDOW);
    }
    private static function clear_fails($ip) {
        delete_transient(self::lock_key($ip));
    }
}
