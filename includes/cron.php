<?php
/**
 * Mayhob WP Connector - Cron.
 * Scheduling an arbitrary hook can be abused; scheduling can be switched off (cron_write flag).
 * Listing and manual run are always available (read / trigger only).
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Cron {

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        $ns = MAYHOB_NS;
        $perm = ['MAYHOB_Auth', 'guard'];
        register_rest_route($ns, '/cron/list',       ['methods' => 'GET',  'callback' => [$this, 'list_cron_jobs'],   'permission_callback' => $perm]);
        register_rest_route($ns, '/cron/schedule',   ['methods' => 'POST', 'callback' => [$this, 'schedule_event'],   'permission_callback' => $perm]);
        register_rest_route($ns, '/cron/unschedule', ['methods' => 'POST', 'callback' => [$this, 'unschedule_event'], 'permission_callback' => $perm]);
        register_rest_route($ns, '/cron/run',        ['methods' => 'POST', 'callback' => [$this, 'run_cron'],         'permission_callback' => $perm]);
    }

    private function cron_write_allowed() {
        return MAYHOB_Flags::enabled('cron_write');
    }

    public function list_cron_jobs() {
        $cron = _get_cron_array();
        $jobs = [];
        if (is_array($cron)) {
            foreach ($cron as $timestamp => $hooks) {
                foreach ($hooks as $hook => $events) {
                    foreach ($events as $event) {
                        $jobs[] = [
                            'hook'      => $hook,
                            'timestamp' => $timestamp,
                            'schedule'  => $event['schedule'] ?? 'once',
                            'args'      => $event['args'] ?? [],
                            'next_run'  => gmdate('Y-m-d H:i:s', $timestamp),
                        ];
                    }
                }
            }
        }
        return ['jobs' => $jobs, 'total' => count($jobs)];
    }

    public function schedule_event($request) {
        if (!$this->cron_write_allowed()) {
            return new WP_Error('cron_write_disabled', 'Cron scheduling is disabled.', ['status' => 403]);
        }
        $hook = $request->get_param('hook');
        if (!is_string($hook) || $hook === '') return new WP_Error('missing_hook', 'Hook required', ['status' => 400]);

        $time = $request->get_param('timestamp') ? strtotime((string) $request->get_param('timestamp')) : time();
        if (!$time) $time = time();
        $recurrence = $request->get_param('recurrence');
        $args = $request->get_param('args');
        if (!is_array($args)) $args = [];

        if ($recurrence && $recurrence !== 'once') {
            $schedules = wp_get_schedules();
            if (!isset($schedules[$recurrence])) {
                return new WP_Error('bad_recurrence', 'Unknown recurrence', ['status' => 400]);
            }
            wp_schedule_event($time, $recurrence, $hook, $args);
        } else {
            wp_schedule_single_event($time, $hook, $args);
        }
        MAYHOB_Audit::log('cron.schedule', ['hook' => $hook, 'recurrence' => $recurrence ?: 'once']);
        return ['success' => true, 'hook' => $hook, 'next_run' => gmdate('Y-m-d H:i:s', $time), 'recurrence' => $recurrence ?: 'once'];
    }

    public function unschedule_event($request) {
        if (!$this->cron_write_allowed()) {
            return new WP_Error('cron_write_disabled', 'Cron scheduling is disabled.', ['status' => 403]);
        }
        $hook = $request->get_param('hook');
        if (!is_string($hook) || $hook === '') return new WP_Error('missing_hook', 'Hook required', ['status' => 400]);
        $args = $request->get_param('args');
        if (!is_array($args)) $args = [];

        $timestamp = wp_next_scheduled($hook, $args);
        if ($timestamp) {
            wp_unschedule_event($timestamp, $hook, $args);
            MAYHOB_Audit::log('cron.unschedule', ['hook' => $hook]);
            return ['success' => true, 'hook' => $hook];
        }
        return new WP_Error('not_scheduled', 'Event not found', ['status' => 404]);
    }

    public function run_cron() {
        spawn_cron();
        MAYHOB_Audit::log('cron.run', []);
        return ['success' => true, 'message' => 'Cron triggered'];
    }
}
