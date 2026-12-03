<?php
/**
 * Mayhob WP Connector - Admin screen (Tools -> Mayhob Connector).
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_Admin {

    const PAGE  = 'mayhob-connector';
    const CAP   = 'manage_options';
    const NONCE = 'mayhob_admin';

    private $updater;

    public function __construct(MAYHOB_Updater $updater) {
        $this->updater = $updater;
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_mayhob_save', [$this, 'save']);
        add_action('admin_post_mayhob_check_updates', [$this, 'check_updates']);
        add_action('wp_ajax_mayhob_generate_token', [$this, 'ajax_generate']);
        add_action('wp_ajax_mayhob_revoke_token', [$this, 'ajax_revoke']);
        add_filter('plugin_action_links_' . plugin_basename(MAYHOB_FILE), [$this, 'action_links']);
    }

    public static function url($args = []) {
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('tools.php'));
    }

    public function menu() {
        add_management_page('Mayhob Connector', 'Mayhob Connector', self::CAP, self::PAGE, [$this, 'render']);
    }

    public function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">Settings</a>');
        return $links;
    }

    /* ---------------- actions ---------------- */

    private function authorize_post() {
        if (!current_user_can(self::CAP)) wp_die('You are not allowed to change these settings.', 403);
        check_admin_referer(self::NONCE);
    }

    private function authorize_ajax() {
        check_ajax_referer(self::NONCE);
        if (!current_user_can(self::CAP)) wp_send_json_error('Not allowed.', 403);
        if (defined('MAYHOB_API_TOKEN')) wp_send_json_error('The token is set in wp-config.php.', 409);
    }

    public function ajax_generate() {
        $this->authorize_ajax();
        $token = MAYHOB_Settings::generate_token();
        MAYHOB_Audit::log('settings.token_generated');
        wp_send_json_success(['token' => $token]);
    }

    public function ajax_revoke() {
        $this->authorize_ajax();
        MAYHOB_Settings::revoke_token();
        MAYHOB_Audit::log('settings.token_revoked');
        wp_send_json_success();
    }

    public function save() {
        $this->authorize_post();
        $post    = wp_unslash($_POST);
        $changes = [];

        // Settings pinned in wp-config.php are disabled in the form, so their saved value is left alone.
        if (!defined(MAYHOB_Flags::FULL_ACCESS_CONSTANT)) {
            $changes['full_access'] = !empty($post['full_access']);
        }

        $flags = (array) MAYHOB_Settings::get('flags');
        foreach (MAYHOB_Flags::FEATURES as $key => $feature) {
            if (!defined($feature[0])) $flags[$key] = !empty($post['flags'][$key]);
        }
        $changes['flags'] = $flags;

        $invalid = [];
        if (!defined('MAYHOB_API_ALLOW_IPS') && isset($post['allow_ips'])) {
            $valid = [];
            foreach (preg_split('/[\s,]+/', (string) $post['allow_ips'], -1, PREG_SPLIT_NO_EMPTY) as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP)) $valid[] = $ip;
                else $invalid[] = $ip;
            }
            // A typo must not silently widen access: keep the old list if anything is wrong.
            if (!$invalid) $changes['allow_ips'] = implode(', ', array_unique($valid));
        }

        // The GitHub token field is write-only: blank keeps the saved one.
        if (!defined('MAYHOB_UPDATE_TOKEN')) {
            if (!empty($post['github_token_clear']))   $changes['github_token'] = '';
            elseif (!empty($post['github_token']))     $changes['github_token'] = sanitize_text_field($post['github_token']);
        }

        MAYHOB_Settings::update($changes);
        MAYHOB_Audit::log('settings.update', [
            'full_access' => MAYHOB_Flags::full_access(),
            'flags'       => $flags,
            'allow_ips'   => MAYHOB_Settings::allow_ips(),
        ]);

        if ($invalid) {
            set_transient('mayhob_bad_ips_' . get_current_user_id(), $invalid, 60);
        }
        wp_safe_redirect(self::url(['saved' => 1]));
        exit;
    }

    public function check_updates() {
        $this->authorize_post();
        if (current_user_can('update_plugins')) $this->updater->check_now();
        wp_safe_redirect(self::url(['checked' => 1]) . '#mayhob-updates');
        exit;
    }

    /* ---------------- screen ---------------- */

    public function render() {
        if (!current_user_can(self::CAP)) return;

        $source  = MAYHOB_Settings::token_source();
        $ips     = MAYHOB_Settings::allow_ips();
        $bad_key = 'mayhob_bad_ips_' . get_current_user_id();
        $bad_ips = get_transient($bad_key);
        if ($bad_ips) delete_transient($bad_key);
        ?>
        <div class="wrap mayhob">
            <h1>Mayhob Connector <span class="mayhob-version">v<?php echo esc_html(MAYHOB_VERSION); ?></span></h1>
            <p class="mayhob-lead">Lets your AI agent read and manage this site through a token-protected, audited REST API.</p>

            <?php if (isset($_GET['saved']) && !$bad_ips) : ?>
                <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
            <?php endif; ?>
            <?php if ($bad_ips) : ?>
                <div class="notice notice-error"><p>The IP allowlist was <strong>not</strong> changed. These are not valid IP addresses: <code><?php echo esc_html(implode(', ', (array) $bad_ips)); ?></code>. Other settings were saved.</p></div>
            <?php endif; ?>
            <?php if (!is_ssl()) : ?>
                <div class="notice notice-warning inline"><p>This page was loaded without HTTPS. The API refuses plain HTTP except on local hosts (<code>localhost</code>, <code>*.test</code>, <code>*.local</code>).</p></div>
            <?php endif; ?>

            <?php $this->render_token_card($source); ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="mayhob-settings">
                <input type="hidden" name="action" value="mayhob_save">
                <?php wp_nonce_field(self::NONCE); ?>
                <?php $this->render_access_card($ips); ?>
                <?php $this->render_update_settings_card(); ?>
                <?php submit_button('Save settings'); ?>
            </form>

            <?php $this->render_prompt_card($source); ?>
            <?php $this->render_update_status_card(); ?>

            <p class="description">Audit log: <code>wp-content/mayhob-logs/audit.log</code>. File backups: <code>wp-content/mayhob-backups/</code>.</p>
        </div>
        <?php
        $this->render_assets();
    }

    private function render_token_card($source) {
        $created = (int) MAYHOB_Settings::get('token_created');
        ?>
        <div class="mayhob-card">
            <h2>Access token</h2>
            <?php if ($source === 'config') : ?>
                <p><span class="mayhob-pill on">Active</span> Set by <code>MAYHOB_API_TOKEN</code> in <code>wp-config.php</code>. Remove that line to manage the token here.</p>
            <?php elseif (defined('MAYHOB_API_TOKEN')) : ?>
                <p><span class="mayhob-pill off">API off</span> <code>MAYHOB_API_TOKEN</code> in <code>wp-config.php</code> is shorter than <?php echo (int) MAYHOB_Settings::MIN_TOKEN_LENGTH; ?> characters. Remove that line to manage the token here.</p>
            <?php else : ?>
                <?php if ($source === 'admin') : ?>
                    <p id="mayhob-state"><span class="mayhob-pill on">Active</span> Token ending in <code><?php echo esc_html(MAYHOB_Settings::get('token_hint')); ?></code>, created <?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $created)); ?>.</p>
                <?php else : ?>
                    <p id="mayhob-state"><span class="mayhob-pill off">API off</span> No token yet. Every API request is refused until you generate one.</p>
                <?php endif; ?>

                <div id="mayhob-new-token" hidden>
                    <p><strong>Copy this token now.</strong> Only a hash of it is stored, so it can't be shown again.</p>
                    <div class="mayhob-row">
                        <input type="text" id="mayhob-token" class="regular-text code" readonly>
                        <button type="button" class="button button-primary" data-mayhob-copy="mayhob-token">Copy token</button>
                        <a class="button" href="<?php echo esc_url(self::url()); ?>">Done</a>
                    </div>
                </div>

                <p class="mayhob-row" id="mayhob-token-actions">
                    <button type="button" class="button button-primary" data-mayhob-token="generate" data-confirm="<?php echo esc_attr($source === 'admin' ? 'Replace the current token? Anything using it stops working immediately.' : ''); ?>">
                        <?php echo $source === 'admin' ? 'Generate new token' : 'Generate token'; ?>
                    </button>
                    <?php if ($source === 'admin') : ?>
                        <button type="button" class="button mayhob-danger" data-mayhob-token="revoke" data-confirm="Revoke the token? The API turns off until you generate a new one.">Revoke</button>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <p class="description">The token is a root-level secret. Never paste it into a chat, a screenshot or a commit.</p>
        </div>
        <?php
    }

    private function render_access_card($ips) {
        $full_locked = defined(MAYHOB_Flags::FULL_ACCESS_CONSTANT);
        $ips_locked  = defined('MAYHOB_API_ALLOW_IPS');
        ?>
        <div class="mayhob-card">
            <h2>Permissions</h2>
            <p>File access, options, diagnostics and maintenance only need the token. These extra capabilities have their own switches.</p>
            <table class="form-table" role="presentation">
                <?php foreach (MAYHOB_Flags::FEATURES as $key => [$const, $default, $label, $help]) : ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($label); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="flags[<?php echo esc_attr($key); ?>]" value="1" <?php checked(MAYHOB_Flags::own_value($key)); ?> <?php disabled(defined($const)); ?>>
                                Allow
                            </label>
                            <p class="description"><?php echo esc_html($help); ?></p>
                            <?php if (defined($const)) $this->locked_note($const); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr class="mayhob-full">
                    <th scope="row">Full access</th>
                    <td>
                        <label>
                            <input type="checkbox" name="full_access" id="mayhob-full" value="1" <?php checked(MAYHOB_Flags::full_access()); ?> <?php disabled($full_locked); ?>>
                            Enable everything above
                        </label>
                        <p class="description">Also removes the raw SQL <code>WHERE</code> requirement and row cap. PHP in uploads, schema changes, file-reading SQL and the token and HTTPS checks stay blocked.</p>
                        <?php if ($full_locked) $this->locked_note(MAYHOB_Flags::FULL_ACCESS_CONSTANT); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="mayhob-ips">IP allowlist</label></th>
                    <td>
                        <input type="text" id="mayhob-ips" name="allow_ips" class="large-text code" value="<?php echo esc_attr($ips); ?>" placeholder="Empty = any IP that has the token" <?php disabled($ips_locked); ?>>
                        <p class="description">Comma-separated IP addresses. Your browser's current IP is <code><?php echo esc_html(MAYHOB_Audit::client_ip()); ?></code> (your agent may connect from a different one).</p>
                        <?php if ($ips_locked) $this->locked_note('MAYHOB_API_ALLOW_IPS'); ?>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    private function render_update_settings_card() {
        $locked = defined('MAYHOB_UPDATE_TOKEN');
        $saved  = MAYHOB_Settings::github_token() !== '';
        ?>
        <div class="mayhob-card">
            <h2>Update settings</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="mayhob-gh">GitHub token (optional)</label></th>
                    <td>
                        <input type="password" id="mayhob-gh" name="github_token" class="regular-text" autocomplete="new-password" placeholder="<?php echo $saved ? 'Saved. Leave blank to keep it' : 'Not set'; ?>" <?php disabled($locked); ?>>
                        <?php if ($saved && !$locked) : ?>
                            <label><input type="checkbox" name="github_token_clear" value="1"> Remove saved token</label>
                        <?php endif; ?>
                        <p class="description">Not needed for a public repository. It only helps if the server hits GitHub's anonymous rate limit. Use a read-only token.</p>
                        <?php if ($locked) $this->locked_note('MAYHOB_UPDATE_TOKEN'); ?>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    private function render_prompt_card($source) {
        ?>
        <div class="mayhob-card">
            <h2>Starter prompt for your AI agent</h2>
            <p>Paste this at the start of a session. It explains the API for this site and tells the agent how to ask you for the token safely. It does not contain the token.</p>
            <?php if ($source === 'none') : ?>
                <p id="mayhob-need-token"><strong>Generate a token first</strong>, otherwise the agent's requests will be refused.</p>
            <?php endif; ?>
            <textarea id="mayhob-prompt" class="large-text code" rows="18" readonly><?php echo esc_textarea(MAYHOB_Prompt::build()); ?></textarea>
            <p><button type="button" class="button button-primary" data-mayhob-copy="mayhob-prompt">Copy prompt</button></p>
        </div>
        <?php
    }

    private function render_update_status_card() {
        $s = $this->updater->status();
        ?>
        <div class="mayhob-card" id="mayhob-updates">
            <h2>Plugin updates</h2>
            <?php if ($s['working_copy']) : ?>
                <p><span class="mayhob-pill">Git working copy</span> Updates are detected but installing them is blocked here, so local work is never overwritten.</p>
            <?php endif; ?>
            <?php if ($s['error']) : ?>
                <p class="mayhob-danger"><strong>Last check failed.</strong> <?php echo esc_html($s['error']); ?></p>
            <?php endif; ?>
            <p>
                Installed: <strong><?php echo esc_html($s['installed']); ?></strong>.
                <?php if ($s['latest']) : ?>
                    Version <strong><?php echo esc_html($s['latest']); ?></strong> is available. <a href="<?php echo esc_url(admin_url('plugins.php')); ?>">Go to Plugins</a>.
                <?php elseif ($s['last_check'] && !$s['error']) : ?>
                    No newer release found.
                <?php endif; ?>
                Last checked: <?php echo $s['last_check'] ? esc_html(human_time_diff($s['last_check']) . ' ago') : 'never'; ?>.
            </p>
            <p class="description">New versions come from <a href="<?php echo esc_url(MAYHOB_Updater::REPOSITORY); ?>" target="_blank" rel="noopener">GitHub releases</a> and install like any other plugin update.</p>
            <?php if ($s['loaded'] && current_user_can('update_plugins')) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="mayhob_check_updates">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <button class="button">Check now</button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    private function locked_note($constant) {
        echo '<p class="description"><span class="dashicons dashicons-lock"></span> Set by <code>' . esc_html($constant) . '</code> in <code>wp-config.php</code>.</p>';
    }

    private function render_assets() {
        ?>
        <style>
            .mayhob { max-width: 900px; }
            .mayhob [hidden] { display: none !important; }
            .mayhob-version { font-size: 13px; color: #646970; }
            .mayhob-lead { font-size: 14px; }
            .mayhob-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 4px 20px 14px; margin: 16px 0; }
            .mayhob-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
            .mayhob-pill { display: inline-block; padding: 1px 9px; margin-right: 6px; border-radius: 10px; background: #f0f0f1; font-size: 12px; font-weight: 600; }
            .mayhob-pill.on { background: #d5f2df; color: #005c1f; }
            .mayhob-pill.off { background: #fcf0f1; color: #8a1f1f; }
            .mayhob-danger, .button.mayhob-danger { color: #b32d2e; }
            .button.mayhob-danger { border-color: #b32d2e; }
            .mayhob-full th, .mayhob-full td { border-top: 1px solid #dcdcde; }
            #mayhob-prompt { font-size: 12px; background: #f6f7f7; }
        </style>
        <script>
        (function () {
            var nonce = <?php echo wp_json_encode(wp_create_nonce(self::NONCE)); ?>;

            // navigator.clipboard needs a secure context and can be refused, so keep the old method as a fallback.
            function copy(field) {
                var legacy = function () {
                    field.select();
                    return document.execCommand('copy') ? Promise.resolve() : Promise.reject();
                };
                if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(field.value).catch(legacy);
                return legacy();
            }

            document.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-mayhob-copy], [data-mayhob-token]');
                if (!btn) return;

                if (btn.dataset.mayhobCopy) {
                    var field = document.getElementById(btn.dataset.mayhobCopy);
                    var label = btn.dataset.label || (btn.dataset.label = btn.textContent);
                    var done = function (text) {
                        btn.textContent = text;
                        setTimeout(function () { btn.textContent = label; }, 2000);
                    };
                    copy(field).then(function () { done('Copied'); }, function () { field.select(); done('Press Ctrl+C'); });
                    return;
                }

                if (btn.dataset.confirm && !window.confirm(btn.dataset.confirm)) return;
                var action = btn.dataset.mayhobToken;
                btn.disabled = true;
                fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'mayhob_' + action + '_token', _ajax_nonce: nonce }) })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (!res.success) throw new Error(res.data);
                        if (action === 'revoke') { window.location.reload(); return; }
                        document.getElementById('mayhob-token').value = res.data.token;
                        document.getElementById('mayhob-new-token').hidden = false;
                        document.getElementById('mayhob-token-actions').hidden = true;
                        document.getElementById('mayhob-state').innerHTML = '<span class="mayhob-pill on">Active</span> New token created.';
                        var need = document.getElementById('mayhob-need-token');
                        if (need) need.hidden = true;
                    })
                    .catch(function (err) { btn.disabled = false; window.alert('That did not work. ' + (err.message || 'Reload the page and try again.')); });
            });

            var full = document.getElementById('mayhob-full');
            if (full) full.addEventListener('change', function () {
                if (full.checked && !window.confirm('Full access lets anyone holding the token run unrestricted data changes. Enable it?')) full.checked = false;
            });
        })();
        </script>
        <?php
    }
}
