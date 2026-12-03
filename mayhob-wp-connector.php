<?php
/**
 * Plugin Name:       Mayhob WP Connector
 * Plugin URI:        https://github.com/Abdoo-mayhob/mayhob-wp-connector
 * Description:       Token-gated, audited REST bridge that lets an AI agent read and manage a self-hosted WordPress site. Path-contained file access, raw SQL off by default, full audit log.
 * Version:           1.3.0
 * Author:            Abdullatif Al-Mayhob
 * Author URI:        https://mayhob.com
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Text Domain:       mayhob-wp-connector
 * Domain Path:       /languages
 * Update URI:        https://github.com/Abdoo-mayhob/mayhob-wp-connector
 *
 * Security rewrite of an MIT-licensed upstream project (RaheesAhmed/wordpress-mcp-server).
 * See LICENSE and readme.txt.
 */

if (!defined('ABSPATH')) exit;

define('MAYHOB_VERSION', '1.3.0');
define('MAYHOB_FILE', __FILE__);
define('MAYHOB_DIR', plugin_dir_path(__FILE__));
define('MAYHOB_NS', 'mayhob/v1');

require_once MAYHOB_DIR . 'includes/settings.php';
require_once MAYHOB_DIR . 'includes/flags.php';
require_once MAYHOB_DIR . 'includes/audit.php';
require_once MAYHOB_DIR . 'includes/auth.php';
require_once MAYHOB_DIR . 'includes/filesystem.php';
require_once MAYHOB_DIR . 'includes/database.php';
require_once MAYHOB_DIR . 'includes/cron.php';
require_once MAYHOB_DIR . 'includes/security.php';
require_once MAYHOB_DIR . 'includes/performance.php';
require_once MAYHOB_DIR . 'includes/shortcodes.php';
require_once MAYHOB_DIR . 'includes/updater.php';
require_once MAYHOB_DIR . 'includes/prompt.php';
require_once MAYHOB_DIR . 'includes/admin.php';

// Translations ship with the plugin (it is not hosted on wordpress.org).
add_action('init', function () {
    load_plugin_textdomain('mayhob-wp-connector', false, dirname(plugin_basename(MAYHOB_FILE)) . '/languages');
});

new MAYHOB_Auth();
new MAYHOB_FileSystem();
new MAYHOB_Database();
new MAYHOB_Cron();
new MAYHOB_Security();
new MAYHOB_Performance();
new MAYHOB_Shortcodes();

$mayhob_updater = new MAYHOB_Updater();
if (is_admin()) new MAYHOB_Admin($mayhob_updater);
