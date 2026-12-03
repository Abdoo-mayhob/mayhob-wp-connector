<?php
/**
 * Mayhob WP Connector - Feature flags.
 *
 * One place that answers "is this capability on?". Modules call MAYHOB_Flags::enabled().
 *
 * Two levels, both set under Tools -> Mayhob Connector (or pinned in wp-config.php):
 *   1. Individual flags, each enabling one capability.
 *   2. Full access, which enables every flagged capability and lifts the built-in
 *      guards on raw SQL (WHERE requirement, row cap).
 *
 * Hard limits are NOT affected by either level: PHP in uploads, file-I/O and locking
 * SQL, schema changes (DROP/ALTER/CREATE/TRUNCATE/RENAME), grants, multi-statement SQL,
 * and the token, HTTPS, and lockout checks always apply.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Flags {

    const FULL_ACCESS_CONSTANT = 'MAYHOB_FULL_ACCESS';

    /** feature => [constant, default] */
    const FEATURES = [
        'raw_sql_read'    => ['MAYHOB_ALLOW_RAW_SQL_READ',    false],
        'raw_sql_write'   => ['MAYHOB_ALLOW_RAW_SQL_WRITE',   false],
        'muplugins_write' => ['MAYHOB_ALLOW_MUPLUGINS_WRITE', false],
        'cron_write'      => ['MAYHOB_ALLOW_CRON_WRITE',      true],
        'shortcode_exec'  => ['MAYHOB_ALLOW_SHORTCODE_EXEC',  true],
    ];

    /** feature => [label, description], for the admin screen. */
    public static function labels() {
        return [
            'raw_sql_read'    => [__('Raw SQL reads', 'mayhob-wp-connector'),       __('Read any data in the database, including password hashes.', 'mayhob-wp-connector')],
            'raw_sql_write'   => [__('Raw SQL writes', 'mayhob-wp-connector'),      __('Insert, update and delete rows in any table.', 'mayhob-wp-connector')],
            'muplugins_write' => [__('Write to mu-plugins', 'mayhob-wp-connector'), __('Add PHP that runs automatically, without activation.', 'mayhob-wp-connector')],
            'cron_write'      => [__('Cron scheduling', 'mayhob-wp-connector'),     __('Schedule and unschedule WP-Cron events.', 'mayhob-wp-connector')],
            'shortcode_exec'  => [__('Shortcode execution', 'mayhob-wp-connector'), __('Run shortcodes through the API.', 'mayhob-wp-connector')],
        ];
    }

    public static function full_access() {
        if (defined(self::FULL_ACCESS_CONSTANT)) return constant(self::FULL_ACCESS_CONSTANT) === true;
        return (bool) MAYHOB_Settings::get('full_access');
    }

    /** Is a feature on? Full access overrides every individual flag. */
    public static function enabled($feature) {
        if (!isset(self::FEATURES[$feature])) return false;
        return self::full_access() || self::own_value($feature);
    }

    /** The feature's own switch, ignoring full access. */
    public static function own_value($feature) {
        [$const, $default] = self::FEATURES[$feature];
        if (defined($const)) return (bool) constant($const);
        $saved = (array) MAYHOB_Settings::get('flags');
        return array_key_exists($feature, $saved) ? (bool) $saved[$feature] : $default;
    }

    /** Lifts the raw-SQL guards (WHERE requirement, row cap). Only full access does this. */
    public static function unrestricted_sql() {
        return self::full_access();
    }

    /** Snapshot for the status endpoint. Shows what is effectively on, and why. */
    public static function report() {
        $saved = (array) MAYHOB_Settings::get('flags');
        $out = ['full_access' => self::full_access(), 'features' => []];
        foreach (array_keys(self::FEATURES) as $f) {
            $const = self::FEATURES[$f][0];
            if (self::full_access())              $source = 'full_access';
            elseif (defined($const))              $source = 'wp-config';
            elseif (array_key_exists($f, $saved)) $source = 'admin';
            else                                  $source = 'default';
            $out['features'][$f] = ['enabled' => self::enabled($f), 'source' => $source];
        }
        return $out;
    }
}
