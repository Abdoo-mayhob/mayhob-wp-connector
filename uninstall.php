<?php
/**
 * Removes the connector's settings (including the token hash) when the plugin is deleted.
 * Audit logs and file backups in wp-content are kept on purpose.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

delete_option('mayhob_settings');
delete_option('mayhob_update_error');
