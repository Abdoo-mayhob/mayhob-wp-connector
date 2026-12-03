<?php
/**
 * Mayhob WP Connector - Settings storage.
 *
 * Everything configurable lives in one option, edited under Tools -> Mayhob Connector.
 * A matching wp-config.php constant, when defined, always wins and locks that setting
 * in the admin screen. This keeps older installs working and lets a site pin its config in code.
 *
 * The API token is never stored in readable form: only its SHA-256 hash is saved.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Settings {

    const OPTION           = 'mayhob_settings';
    const MIN_TOKEN_LENGTH = 24;

    public static function defaults() {
        return [
            'token_hash'    => '',
            'token_hint'    => '',
            'token_created' => 0,
            'full_access'   => false,
            'flags'         => [],
            'allow_ips'     => '',
        ];
    }

    public static function all() {
        $saved = get_option(self::OPTION, []);
        return array_merge(self::defaults(), is_array($saved) ? $saved : []);
    }

    public static function get($key) {
        $all = self::all();
        return $all[$key] ?? null;
    }

    public static function update(array $changes) {
        update_option(self::OPTION, array_merge(self::all(), $changes));
    }

    /* ---------------- API token ---------------- */

    /** Where the active token comes from: 'config', 'admin' or 'none'. */
    public static function token_source() {
        if (defined('MAYHOB_API_TOKEN')) {
            return is_string(MAYHOB_API_TOKEN) && strlen(MAYHOB_API_TOKEN) >= self::MIN_TOKEN_LENGTH ? 'config' : 'none';
        }
        return self::get('token_hash') !== '' ? 'admin' : 'none';
    }

    public static function verify_token($provided) {
        if (!is_string($provided) || $provided === '') return false;
        switch (self::token_source()) {
            case 'config': return hash_equals((string) MAYHOB_API_TOKEN, $provided);
            case 'admin':  return hash_equals((string) self::get('token_hash'), hash('sha256', $provided));
        }
        return false;
    }

    /** Creates a new token, replacing any previous one. The plain value is returned once and not kept. */
    public static function generate_token() {
        $token = 'mayhob_' . bin2hex(random_bytes(24));
        self::update([
            'token_hash'    => hash('sha256', $token),
            'token_hint'    => substr($token, -4),
            'token_created' => time(),
        ]);
        return $token;
    }

    public static function revoke_token() {
        self::update(['token_hash' => '', 'token_hint' => '', 'token_created' => 0]);
    }

    /* ---------------- other settings ---------------- */

    public static function allow_ips() {
        return trim((string) (defined('MAYHOB_API_ALLOW_IPS') ? MAYHOB_API_ALLOW_IPS : self::get('allow_ips')));
    }

    /** Only needed for a private repository or rate limits, so it is wp-config.php only. */
    public static function github_token() {
        return defined('MAYHOB_UPDATE_TOKEN') ? trim((string) MAYHOB_UPDATE_TOKEN) : '';
    }
}
