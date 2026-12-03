<?php
/**
 * Mayhob WP Connector - Shortcodes.
 * Executing arbitrary shortcode markup can trigger side effects; execution is opt-in.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Shortcodes {

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        $ns = MAYHOB_NS;
        $perm = ['MAYHOB_Auth', 'guard'];
        register_rest_route($ns, '/shortcodes/list',    ['methods' => 'GET',  'callback' => [$this, 'list_shortcodes'],   'permission_callback' => $perm]);
        register_rest_route($ns, '/shortcodes/execute', ['methods' => 'POST', 'callback' => [$this, 'execute_shortcode'], 'permission_callback' => $perm]);
    }

    public function list_shortcodes() {
        global $shortcode_tags;
        $shortcodes = [];
        foreach ((array) $shortcode_tags as $tag => $callback) {
            $shortcodes[] = [
                'tag'      => $tag,
                'callback' => is_string($callback) ? $callback : (is_array($callback) ? 'array' : 'Closure'),
            ];
        }
        return ['shortcodes' => $shortcodes, 'total' => count($shortcodes)];
    }

    public function execute_shortcode($request) {
        if (!MAYHOB_Flags::enabled('shortcode_exec')) {
            return new WP_Error('shortcode_exec_disabled', 'Shortcode execution is disabled.', ['status' => 403]);
        }
        $content = $request->get_param('content');
        if (!is_string($content) || $content === '') return new WP_Error('missing_content', 'Content required', ['status' => 400]);
        MAYHOB_Audit::log('shortcode.execute', ['len' => strlen($content)]);
        return ['input' => $content, 'output' => do_shortcode($content)];
    }
}
