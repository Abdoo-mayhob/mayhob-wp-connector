<?php
/**
 * Mayhob WP Connector - Plugin updates from GitHub releases.
 *
 * Wraps Plugin Update Checker 5.7 (plugin-update-checker-5.7/, unmodified vendor code) so the
 * plugin updates the normal WordPress way ("Update now", optional auto-updates).
 *
 * How a release reaches a site:
 *   1. A version bump pushed to main triggers .github/workflows/release.yml, which tags it,
 *      builds mayhob-wp-connector.zip and publishes a release.
 *   2. Every 12 h (or "Check now") this class asks GitHub for the latest release, compares
 *      versions, and WordPress downloads the attached zip.
 *
 * Decisions:
 * - Releases only. PUC would otherwise fall back to tags or the main branch, shipping code
 *   before the workflow checked it. The attached zip is required for the same reason.
 * - A GitHub token is optional (MAYHOB_UPDATE_TOKEN in wp-config.php).
 * - A git working copy (this folder has .git) can check but never install: an update would
 *   overwrite uncommitted work.
 * - Loaded only in admin, cron and WP-CLI requests.
 */
if (!defined('ABSPATH')) exit;

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;
use YahnisElsts\PluginUpdateChecker\v5p7\Vcs\Api as PucVcsApi;

class MAYHOB_Updater {

    const REPOSITORY   = 'https://github.com/Abdoo-mayhob/mayhob-wp-connector/';
    const SLUG         = 'mayhob-wp-connector';
    const ASSET_REGEX  = '/^mayhob-wp-connector\.zip$/i';
    const CHECK_PERIOD = 12; // hours
    const ERROR_OPTION = 'mayhob_update_error';

    private $checker   = null;
    private $had_error = false;

    public function __construct() {
        if (!(is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI))) return;

        $library = MAYHOB_DIR . 'plugin-update-checker-5.7/plugin-update-checker.php';
        if (!file_exists($library)) return;
        require_once $library;

        $this->checker = PucFactory::buildUpdateChecker(self::REPOSITORY, MAYHOB_FILE, self::SLUG, self::CHECK_PERIOD);
        $this->checker->setBranch('main');

        $token = MAYHOB_Settings::github_token();
        if ($token !== '') $this->checker->setAuthentication($token);

        $this->checker->getVcsApi()->enableReleaseAssets(self::ASSET_REGEX, PucVcsApi::REQUIRE_RELEASE_ASSETS);

        // Releases only: drop the "latest tag" and "branch" fallbacks.
        add_filter($this->checker->getUniqueName('vcs_update_detection_strategies'), function ($strategies) {
            return array_intersect_key($strategies, [PucVcsApi::STRATEGY_LATEST_RELEASE => true]);
        });

        // PUC only keeps API errors for the current request, so remember the last one for the admin screen.
        add_action('puc_api_error', [$this, 'record_error'], 10, 4);
        add_filter($this->checker->getUniqueName('request_update_result'), [$this, 'clear_error_after_check']);

        add_filter('upgrader_pre_download', [$this, 'protect_working_copy'], 10, 2);
    }

    public function check_now() {
        if ($this->checker) $this->checker->checkForUpdates();
    }

    public function is_working_copy() {
        return is_dir(MAYHOB_DIR . '.git');
    }

    public function record_error($error, $http_response = null, $url = null, $slug = null) {
        if ($slug !== null && $slug !== self::SLUG) return; // another plugin's checker

        $code = is_array($http_response) ? (int) wp_remote_retrieve_response_code($http_response) : 0;
        // PUC follows a failed request with a generic error. Keep the one that has the HTTP status.
        if ($this->had_error && $code === 0) return;

        $this->had_error = true;
        update_option(self::ERROR_OPTION, [
            'http'    => $code,
            'message' => is_wp_error($error) ? $error->get_error_message() : (string) $error,
        ], false);
    }

    public function clear_error_after_check($update) {
        if (!$this->had_error) delete_option(self::ERROR_OPTION);
        return $update;
    }

    /** Refuse to install over a git checkout. Runs for manual and automatic updates. */
    public function protect_working_copy($reply, $package) {
        if ($reply !== false || !$this->is_working_copy()) return $reply;
        if (stripos((string) $package, 'Abdoo-mayhob/mayhob-wp-connector') === false) return $reply;

        return new WP_Error('mayhob_working_copy',
            __('Mayhob WP Connector is a git working copy on this site. Updating is blocked so local work is not overwritten. Use git instead.', 'mayhob-wp-connector'));
    }

    /** Everything the admin screen shows, as plain data. */
    public function status() {
        $status = [
            'installed'    => MAYHOB_VERSION,
            'loaded'       => $this->checker !== null,
            'last_check'   => 0,
            'latest'       => null,
            'error'        => $this->explain_error(get_option(self::ERROR_OPTION)),
            'working_copy' => $this->is_working_copy(),
        ];
        if ($this->checker) {
            $status['last_check'] = (int) $this->checker->getUpdateState()->getLastCheck();
            $update = $this->checker->getUpdate();
            if ($update) $status['latest'] = $update->version;
        }
        return $status;
    }

    private function explain_error($error) {
        if (!is_array($error)) return '';
        switch ((int) $error['http']) {
            case 401: return __('GitHub refused the update token (expired or revoked).', 'mayhob-wp-connector');
            case 403:
            case 429: return __('GitHub rate limit reached. It retries on its own; a GitHub token avoids it.', 'mayhob-wp-connector');
            case 404: return __('No release found. The repository may have no release yet, or be private and need a token.', 'mayhob-wp-connector');
            default:  return $error['message'] ?: __('Could not reach GitHub.', 'mayhob-wp-connector');
        }
    }
}
