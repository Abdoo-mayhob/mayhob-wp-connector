<?php
/**
 * Mayhob WP Connector - Database.
 * Raw SQL has two separate switches (see MAYHOB_Flags), both OFF by default:
 *   MAYHOB_ALLOW_RAW_SQL_READ   SELECT / SHOW / DESCRIBE / EXPLAIN (row-capped)
 *   MAYHOB_ALLOW_RAW_SQL_WRITE  INSERT / UPDATE / DELETE / REPLACE (UPDATE and DELETE need a WHERE)
 * Both enforce a single statement and block file I/O, sleep/benchmark, locks, grants,
 * and schema changes (DROP/ALTER/CREATE/TRUNCATE/RENAME). Options reads redact secrets.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Database {

    private $row_cap = 500;

    // Always blocked, for reads and writes. Word-boundary patterns so column names
    // such as "create_date" or "is_set" are not caught.
    private $always_blocked = [
        '/\bload_file\s*\(/i'                       => 'load_file',
        '/\binto\s+(outfile|dumpfile)\b/i'          => 'into outfile/dumpfile',
        '/\bload\s+(data|xml)\b/i'                  => 'load data',
        '/\bsleep\s*\(/i'                           => 'sleep',
        '/\bbenchmark\s*\(/i'                       => 'benchmark',
        '/\b(get_lock|release_lock|is_free_lock|is_used_lock)\s*\(/i' => 'locks',
        '/\bfor\s+update\b/i'                       => 'for update',
        '/\b(grant|revoke)\b/i'                     => 'grant/revoke',
        '/\b(drop|alter|create|truncate|rename)\b/i' => 'schema change',
        '/^\s*(set|use|lock|unlock|call|handler)\b/i' => 'session/admin statement',
    ];

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        $ns = MAYHOB_NS;
        $perm = ['MAYHOB_Auth', 'guard'];
        register_rest_route($ns, '/database/tables', ['methods' => 'GET',  'callback' => [$this, 'list_tables'],         'permission_callback' => $perm]);
        register_rest_route($ns, '/database/query',  ['methods' => 'POST', 'callback' => [$this, 'execute_query'],       'permission_callback' => $perm]);
        register_rest_route($ns, '/database/option', ['methods' => 'GET',  'callback' => [$this, 'get_option_value'],    'permission_callback' => $perm]);
        register_rest_route($ns, '/database/option', ['methods' => 'POST', 'callback' => [$this, 'update_option_value'], 'permission_callback' => $perm]);
    }

    public function list_tables() {
        global $wpdb;
        $tables = $wpdb->get_results('SHOW TABLES', ARRAY_N);
        $out = [];
        foreach ($tables as $t) {
            $name = $t[0];
            $out[] = [
                'name'        => $name,
                'rows'        => (int) $wpdb->get_var("SELECT COUNT(*) FROM `" . str_replace('`', '', $name) . "`"),
                'is_wp_table' => strpos($name, $wpdb->prefix) === 0,
            ];
        }
        MAYHOB_Audit::log('db.list_tables', ['count' => count($out)]);
        return ['tables' => $out, 'total' => count($out), 'prefix' => $wpdb->prefix];
    }

    /**
     * One endpoint, two switches. The verb decides which switch applies:
     *   read verbs  -> needs MAYHOB_ALLOW_RAW_SQL_READ
     *   write verbs -> needs MAYHOB_ALLOW_RAW_SQL_WRITE
     */
    public function execute_query($request) {
        global $wpdb;

        $query = $request->get_param('query');
        if (!is_string($query) || trim($query) === '') {
            return new WP_Error('missing_query', 'Query required', ['status' => 400]);
        }

        // Single statement only. A trailing semicolon is tolerated, anything else is refused.
        $stmt = rtrim(trim($query), "; \t\n\r");
        if (strpos($stmt, ';') !== false) {
            return new WP_Error('multi_statement', 'Only a single statement is allowed', ['status' => 400]);
        }

        $is_read  = (bool) preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $stmt);
        $is_write = (bool) preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $stmt);
        if (!$is_read && !$is_write) {
            return new WP_Error('unsupported_statement',
                'Only SELECT/SHOW/DESCRIBE/EXPLAIN (read) and INSERT/UPDATE/DELETE/REPLACE (write) are allowed.',
                ['status' => 403]);
        }

        // Switches.
        if ($is_read && !MAYHOB_Flags::enabled('raw_sql_read')) {
            return new WP_Error('raw_sql_read_disabled',
                'Raw SQL reads are disabled. Enable them under Tools > Mayhob Connector.', ['status' => 403]);
        }
        if ($is_write && !MAYHOB_Flags::enabled('raw_sql_write')) {
            return new WP_Error('raw_sql_write_disabled',
                'Raw SQL writes are disabled. Enable them under Tools > Mayhob Connector.', ['status' => 403]);
        }

        // Always-blocked patterns, for both reads and writes.
        foreach ($this->always_blocked as $pattern => $label) {
            if (preg_match($pattern, $stmt)) {
                MAYHOB_Audit::log('db.query', ['blocked' => $label], 'denied');
                return new WP_Error('forbidden_token', 'Statement contains a blocked construct: ' . $label, ['status' => 403]);
            }
        }

        if ($is_write) {
            // A bare UPDATE or DELETE would touch every row. Require a WHERE clause.
            if (!MAYHOB_Flags::unrestricted_sql() && preg_match('/^\s*(UPDATE|DELETE)\b/i', $stmt) && !preg_match('/\bWHERE\b/i', $stmt)) {
                MAYHOB_Audit::log('db.query', ['blocked' => 'no WHERE'], 'denied');
                return new WP_Error('where_required', 'UPDATE and DELETE must include a WHERE clause.', ['status' => 400]);
            }

            $settings = $this->raw_settings();
            $affected = $wpdb->query($stmt);
            $error    = $wpdb->last_error;
            // The API must never change its own permissions or token, however the statement was written.
            if ($this->restore_settings($settings)) {
                wp_cache_flush();
                MAYHOB_Audit::log('db.query', ['blocked' => 'connector settings'], 'denied');
                return new WP_Error('protected_option', 'Changes to the connector settings were reverted.', ['status' => 403]);
            }
            $wpdb->last_error = $error;
            if ($wpdb->last_error) {
                MAYHOB_Audit::log('db.query', ['kind' => 'write', 'error' => $wpdb->last_error], 'error');
                return new WP_Error('query_error', $wpdb->last_error, ['status' => 400]);
            }
            // Writes can touch wp_options and post meta behind WordPress's object cache.
            wp_cache_flush();
            MAYHOB_Audit::log('db.query', ['kind' => 'write', 'rows_affected' => (int) $affected, 'statement' => substr($stmt, 0, 300)]);
            return ['kind' => 'write', 'rows_affected' => (int) $affected, 'query' => $stmt];
        }

        // Read path: force a LIMIT on SELECTs that lack one.
        $final = $stmt;
        if (!MAYHOB_Flags::unrestricted_sql() && preg_match('/^\s*SELECT\b/i', $final) && !preg_match('/\bLIMIT\s+\d/i', $final)) {
            $final .= ' LIMIT ' . $this->row_cap;
        }

        $results = $wpdb->get_results($final, ARRAY_A);
        if ($wpdb->last_error) {
            return new WP_Error('query_error', $wpdb->last_error, ['status' => 400]);
        }
        $count = is_array($results) ? count($results) : 0;
        MAYHOB_Audit::log('db.query', ['kind' => 'read', 'rows' => $count]);
        return ['kind' => 'read', 'results' => $results, 'rows' => $count, 'query' => $final];
    }


    private function raw_settings() {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", MAYHOB_Settings::OPTION));
    }

    /** Puts the settings row back if it differs from the snapshot. Returns true if it had to. */
    private function restore_settings($before) {
        global $wpdb;
        if ($this->raw_settings() === $before) return false;
        if ($before === null) {
            $wpdb->delete($wpdb->options, ['option_name' => MAYHOB_Settings::OPTION]);
        } else {
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value) VALUES (%s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                MAYHOB_Settings::OPTION, $before
            ));
        }
        return true;
    }

    public function get_option_value($request) {
        $name = $request->get_param('name');
        if (!is_string($name) || $name === '') return new WP_Error('missing_name', 'Name required', ['status' => 400]);

        if (stripos($name, 'mayhob') !== false) {
            return new WP_Error('protected_option', 'Connector settings cannot be read through the API', ['status' => 403]);
        }

        $value = get_option($name, null);
        $reveal = rest_sanitize_boolean($request->get_param('reveal'));
        if (!$reveal && $this->is_sensitive($name)) {
            $value = '«redacted — pass reveal=true to read»';
        }
        MAYHOB_Audit::log('db.get_option', ['name' => $name, 'revealed' => $reveal]);
        return ['name' => $name, 'value' => $value, 'exists' => get_option($name, null) !== null];
    }

    public function update_option_value($request) {
        $name = $request->get_param('name');
        if (!is_string($name) || $name === '') return new WP_Error('missing_name', 'Name required', ['status' => 400]);

        // Protect the plugin's own gate and other high-risk options from being clobbered via this generic setter.
        if ($this->is_protected($name)) {
            return new WP_Error('protected_option', 'This option cannot be modified through MAYHOB', ['status' => 403]);
        }

        $updated = update_option($name, $request->get_param('value'));
        MAYHOB_Audit::log('db.update_option', ['name' => $name, 'updated' => $updated]);
        return ['name' => $name, 'updated' => $updated];
    }

    private function is_sensitive($name) {
        return (bool) preg_match('/(pass|secret|token|api[_-]?key|salt|auth|private|smtp|_key$)/i', $name);
    }
    private function is_protected($name) {
        $exact = ['siteurl', 'home', 'active_plugins', 'template', 'stylesheet', 'users_can_register', 'default_role'];
        return in_array(strtolower($name), $exact, true) || stripos($name, 'MAYHOB') !== false;
    }
}
