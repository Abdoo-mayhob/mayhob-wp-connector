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
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Settings', 'mayhob-wp-connector') . '</a>');
        return $links;
    }

    /* ---------------- actions ---------------- */

    private function authorize_post() {
        if (!current_user_can(self::CAP)) wp_die(esc_html__('You are not allowed to change these settings.', 'mayhob-wp-connector'), 403);
        check_admin_referer(self::NONCE);
    }

    private function authorize_ajax() {
        check_ajax_referer(self::NONCE);
        if (!current_user_can(self::CAP)) wp_send_json_error(__('Not allowed.', 'mayhob-wp-connector'), 403);
        if (defined('MAYHOB_API_TOKEN')) wp_send_json_error(__('The token is set in wp-config.php.', 'mayhob-wp-connector'), 409);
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

        // With full access on, the individual boxes are disabled and not submitted:
        // keep the saved choices so they come back when it is turned off.
        $full  = $changes['full_access'] ?? MAYHOB_Flags::full_access();
        $flags = (array) MAYHOB_Settings::get('flags');
        if (!$full) {
            foreach (MAYHOB_Flags::FEATURES as $key => $feature) {
                if (!defined($feature[0])) $flags[$key] = !empty($post['flags'][$key]);
            }
            $changes['flags'] = $flags;
        }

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
            <p class="mayhob-lead"><?php esc_html_e('Lets your AI agent read and manage this site through a token-protected, audited REST API.', 'mayhob-wp-connector'); ?></p>

            <?php if (isset($_GET['saved']) && !$bad_ips) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'mayhob-wp-connector'); ?></p></div>
            <?php endif; ?>
            <?php if ($bad_ips) : ?>
                <div class="notice notice-error"><p><?php
                    /* translators: %s: list of rejected values. */
                    printf(esc_html__('The IP allowlist was not changed. These are not valid IP addresses: %s. Other settings were saved.', 'mayhob-wp-connector'), $this->code(implode(', ', (array) $bad_ips)));
                ?></p></div>
            <?php endif; ?>
            <?php if (!is_ssl()) : ?>
                <div class="notice notice-warning inline"><p><?php
                    /* translators: %s: list of local host names. */
                    printf(esc_html__('This page was loaded without HTTPS. The API refuses plain HTTP except on local hosts (%s).', 'mayhob-wp-connector'), $this->code('localhost, *.test, *.local'));
                ?></p></div>
            <?php endif; ?>

            <?php $this->render_token_card($source); ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="mayhob-settings">
                <input type="hidden" name="action" value="mayhob_save">
                <?php wp_nonce_field(self::NONCE); ?>
                <?php $this->render_access_card($ips); ?>
                <?php submit_button(__('Save settings', 'mayhob-wp-connector')); ?>
            </form>

            <?php $this->render_prompt_card($source); ?>
            <?php $this->render_update_status_card(); ?>

            <p class="description"><?php
                /* translators: 1: audit log path, 2: backups folder path. */
                printf(esc_html__('Audit log: %1$s. File backups: %2$s.', 'mayhob-wp-connector'), $this->code('wp-content/mayhob-logs/audit.log'), $this->code('wp-content/mayhob-backups/'));
            ?></p>
        </div>
        <?php
        $this->render_assets();
    }

    private function render_token_card($source) {
        $created = (int) MAYHOB_Settings::get('token_created');
        $active  = '<span class="mayhob-pill on">' . esc_html__('Active', 'mayhob-wp-connector') . '</span> ';
        $off     = '<span class="mayhob-pill off">' . esc_html__('API off', 'mayhob-wp-connector') . '</span> ';
        ?>
        <div class="mayhob-card">
            <h2><?php esc_html_e('Access token', 'mayhob-wp-connector'); ?></h2>
            <?php if ($source === 'config') : ?>
                <p><?php
                    echo $active;
                    /* translators: 1: constant name, 2: file name. */
                    printf(esc_html__('Set by %1$s in %2$s. Remove that line to manage the token here.', 'mayhob-wp-connector'), $this->code('MAYHOB_API_TOKEN'), $this->code('wp-config.php'));
                ?></p>
            <?php elseif (defined('MAYHOB_API_TOKEN')) : ?>
                <p><?php
                    echo $off;
                    /* translators: 1: constant name, 2: file name, 3: minimum length. */
                    printf(esc_html__('%1$s in %2$s is shorter than %3$d characters. Remove that line to manage the token here.', 'mayhob-wp-connector'), $this->code('MAYHOB_API_TOKEN'), $this->code('wp-config.php'), MAYHOB_Settings::MIN_TOKEN_LENGTH);
                ?></p>
            <?php else : ?>
                <p id="mayhob-state"><?php
                    if ($source === 'admin') {
                        echo $active;
                        /* translators: 1: last characters of the token, 2: date and time. */
                        printf(esc_html__('Token ending in %1$s, created %2$s.', 'mayhob-wp-connector'), $this->code(MAYHOB_Settings::get('token_hint')), esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $created)));
                    } else {
                        echo $off;
                        esc_html_e('No token yet. Every API request is refused until you generate one.', 'mayhob-wp-connector');
                    }
                ?></p>

                <div id="mayhob-new-token" hidden>
                    <p><strong><?php esc_html_e('Copy this token now. Only a hash of it is stored, so it cannot be shown again.', 'mayhob-wp-connector'); ?></strong></p>
                    <div class="mayhob-row">
                        <input type="text" id="mayhob-token" class="regular-text code" dir="ltr" readonly>
                        <button type="button" class="button button-primary" data-mayhob-copy="mayhob-token"><?php esc_html_e('Copy token', 'mayhob-wp-connector'); ?></button>
                        <a class="button" href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('Done', 'mayhob-wp-connector'); ?></a>
                    </div>
                </div>

                <p class="mayhob-row" id="mayhob-token-actions">
                    <button type="button" class="button button-primary" data-mayhob-token="generate" data-confirm="<?php echo esc_attr($source === 'admin' ? __('Replace the current token? Anything using it stops working immediately.', 'mayhob-wp-connector') : ''); ?>">
                        <?php echo esc_html($source === 'admin' ? __('Generate new token', 'mayhob-wp-connector') : __('Generate token', 'mayhob-wp-connector')); ?>
                    </button>
                    <?php if ($source === 'admin') : ?>
                        <button type="button" class="button mayhob-danger" data-mayhob-token="revoke" data-confirm="<?php esc_attr_e('Revoke the token? The API turns off until you generate a new one.', 'mayhob-wp-connector'); ?>"><?php esc_html_e('Revoke', 'mayhob-wp-connector'); ?></button>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <p class="description"><?php esc_html_e('The token is a root-level secret. Never paste it into a chat, a screenshot or a commit.', 'mayhob-wp-connector'); ?></p>
        </div>
        <?php
    }

    private function render_access_card($ips) {
        $full        = MAYHOB_Flags::full_access();
        $full_locked = defined(MAYHOB_Flags::FULL_ACCESS_CONSTANT);
        $ips_locked  = defined('MAYHOB_API_ALLOW_IPS');
        $labels      = MAYHOB_Flags::labels();
        ?>
        <div class="mayhob-card">
            <h2><?php esc_html_e('Permissions', 'mayhob-wp-connector'); ?></h2>

            <div class="mayhob-perm mayhob-full">
                <label>
                    <input type="checkbox" name="full_access" id="mayhob-full" value="1" <?php checked($full); ?> <?php disabled($full_locked); ?>>
                    <strong><?php esc_html_e('Full access', 'mayhob-wp-connector'); ?></strong>
                </label>
                <p class="description"><?php esc_html_e('Turns on everything below and removes the raw SQL safety limits.', 'mayhob-wp-connector'); ?></p>
                <?php if ($full_locked) $this->locked_note(MAYHOB_Flags::FULL_ACCESS_CONSTANT); ?>
            </div>

            <?php foreach (MAYHOB_Flags::FEATURES as $key => [$const, $default]) :
                [$label, $help] = $labels[$key];
                $pinned = defined($const);
                $own    = MAYHOB_Flags::own_value($key);
                ?>
                <div class="mayhob-perm">
                    <label>
                        <input type="checkbox" class="mayhob-flag" name="flags[<?php echo esc_attr($key); ?>]" value="1"
                            data-own="<?php echo $own ? '1' : '0'; ?>" data-pinned="<?php echo $pinned ? '1' : '0'; ?>"
                            <?php checked($full || $own); ?> <?php disabled($full || $pinned); ?>>
                        <?php echo esc_html($label); ?>
                    </label>
                    <p class="description"><?php echo esc_html($help); ?></p>
                    <?php if ($pinned) $this->locked_note($const); ?>
                </div>
            <?php endforeach; ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="mayhob-ips"><?php esc_html_e('IP allowlist', 'mayhob-wp-connector'); ?></label></th>
                    <td>
                        <input type="text" id="mayhob-ips" name="allow_ips" class="large-text code" dir="ltr" value="<?php echo esc_attr($ips); ?>" <?php disabled($ips_locked); ?>>
                        <p class="description"><?php
                            /* translators: %s: IP address. */
                            printf(esc_html__('Comma-separated IP addresses. Empty means any IP that has the token. Your current IP is %s.', 'mayhob-wp-connector'), $this->code(MAYHOB_Audit::client_ip()));
                        ?></p>
                        <?php if ($ips_locked) $this->locked_note('MAYHOB_API_ALLOW_IPS'); ?>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    private function render_prompt_card($source) {
        ?>
        <div class="mayhob-card">
            <h2><?php esc_html_e('Starter prompt for your AI agent', 'mayhob-wp-connector'); ?></h2>
            <p><?php esc_html_e('Paste this at the start of a session. It explains the API for this site and tells the agent how to ask you for the token safely. It does not contain the token.', 'mayhob-wp-connector'); ?></p>
            <?php if ($source === 'none') : ?>
                <p id="mayhob-need-token"><strong><?php esc_html_e('Generate a token first, otherwise the requests of the agent will be refused.', 'mayhob-wp-connector'); ?></strong></p>
            <?php endif; ?>
            <textarea id="mayhob-prompt" class="large-text code" rows="18" dir="ltr" readonly><?php echo esc_textarea(MAYHOB_Prompt::build()); ?></textarea>
            <p><button type="button" class="button button-primary" data-mayhob-copy="mayhob-prompt"><?php esc_html_e('Copy prompt', 'mayhob-wp-connector'); ?></button></p>
        </div>
        <?php
    }

    private function render_update_status_card() {
        $s = $this->updater->status();
        ?>
        <div class="mayhob-card" id="mayhob-updates">
            <h2><?php esc_html_e('Plugin updates', 'mayhob-wp-connector'); ?></h2>
            <?php if ($s['working_copy']) : ?>
                <p><span class="mayhob-pill"><?php esc_html_e('Git working copy', 'mayhob-wp-connector'); ?></span> <?php esc_html_e('Updates are detected but installing them is blocked here, so local work is never overwritten.', 'mayhob-wp-connector'); ?></p>
            <?php endif; ?>
            <?php if ($s['error']) : ?>
                <p class="mayhob-danger"><strong><?php esc_html_e('Last check failed.', 'mayhob-wp-connector'); ?></strong> <?php echo esc_html($s['error']); ?></p>
            <?php endif; ?>
            <p><?php
                /* translators: %s: version number. */
                printf(esc_html__('Installed version: %s.', 'mayhob-wp-connector'), $this->code($s['installed']));
                echo ' ';
                if ($s['latest']) {
                    /* translators: %s: version number. */
                    printf(esc_html__('Version %s is available.', 'mayhob-wp-connector'), $this->code($s['latest']));
                    echo ' <a href="' . esc_url(admin_url('plugins.php')) . '">' . esc_html__('Go to Plugins', 'mayhob-wp-connector') . '</a> ';
                } elseif ($s['last_check'] && !$s['error']) {
                    echo esc_html__('No newer release found.', 'mayhob-wp-connector') . ' ';
                }
                if ($s['last_check']) {
                    /* translators: %s: time span, such as "5 mins". */
                    printf(esc_html__('Last checked %s ago.', 'mayhob-wp-connector'), esc_html(human_time_diff($s['last_check'])));
                } else {
                    esc_html_e('Never checked.', 'mayhob-wp-connector');
                }
            ?></p>
            <p class="description"><a href="<?php echo esc_url(MAYHOB_Updater::REPOSITORY . 'releases'); ?>" target="_blank" rel="noopener"><?php esc_html_e('New versions come from GitHub releases and install like any other plugin update.', 'mayhob-wp-connector'); ?></a></p>
            <?php if ($s['loaded'] && current_user_can('update_plugins')) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="mayhob_check_updates">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <button class="button"><?php esc_html_e('Check now', 'mayhob-wp-connector'); ?></button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /** A technical value inside a sentence. Always left-to-right, also on Arabic screens. */
    private function code($text) {
        return '<code dir="ltr">' . esc_html($text) . '</code>';
    }

    private function locked_note($constant) {
        echo '<p class="description"><span class="dashicons dashicons-lock"></span> ';
        /* translators: 1: constant name, 2: file name. */
        printf(esc_html__('Set by %1$s in %2$s.', 'mayhob-wp-connector'), $this->code($constant), $this->code('wp-config.php'));
        echo '</p>';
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
            .mayhob-pill { display: inline-block; padding: 1px 9px; margin-inline-end: 6px; border-radius: 10px; background: #f0f0f1; font-size: 12px; font-weight: 600; }
            .mayhob-pill.on { background: #d5f2df; color: #005c1f; }
            .mayhob-pill.off { background: #fcf0f1; color: #8a1f1f; }
            .mayhob-danger, .button.mayhob-danger { color: #b32d2e; }
            .button.mayhob-danger { border-color: #b32d2e; }
            .mayhob-perm { margin: 10px 0; padding-inline-start: 24px; }
            .mayhob-perm .description { margin: 2px 0 0; }
            .mayhob-full { padding-bottom: 12px; border-bottom: 1px solid #dcdcde; }
            .mayhob-perm input[type=checkbox] { margin-inline-start: -24px; margin-inline-end: 6px; }
            .mayhob code { unicode-bidi: isolate; }
            #mayhob-prompt { font-size: 12px; background: #f6f7f7; }
        </style>
        <script>
        (function () {
            var nonce = <?php echo wp_json_encode(wp_create_nonce(self::NONCE)); ?>;
            var text  = <?php echo wp_json_encode([
                'copied'  => __('Copied', 'mayhob-wp-connector'),
                'press'   => __('Press Ctrl+C', 'mayhob-wp-connector'),
                'active'  => __('Active', 'mayhob-wp-connector'),
                'created' => __('New token created.', 'mayhob-wp-connector'),
                'failed'  => __('That did not work.', 'mayhob-wp-connector'),
                'reload'  => __('Reload the page and try again.', 'mayhob-wp-connector'),
                'full'    => __('Full access lets anyone holding the token run unrestricted data changes. Enable it?', 'mayhob-wp-connector'),
            ]); ?>;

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
                    var done = function (message) {
                        btn.textContent = message;
                        setTimeout(function () { btn.textContent = label; }, 2000);
                    };
                    copy(field).then(function () { done(text.copied); }, function () { field.select(); done(text.press); });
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
                        var pill = document.createElement('span');
                        pill.className = 'mayhob-pill on';
                        pill.textContent = text.active;
                        document.getElementById('mayhob-state').replaceChildren(pill, ' ' + text.created);
                        var need = document.getElementById('mayhob-need-token');
                        if (need) need.hidden = true;
                    })
                    .catch(function (err) { btn.disabled = false; window.alert(text.failed + ' ' + (err.message || text.reload)); });
            });

            // Full access ticks and locks every permission; turning it off brings the previous choices back.
            var full = document.getElementById('mayhob-full');
            if (full) full.addEventListener('change', function () {
                if (full.checked && !window.confirm(text.full)) full.checked = false;
                document.querySelectorAll('.mayhob-flag').forEach(function (box) {
                    var pinned = box.dataset.pinned === '1';
                    if (full.checked) {
                        if (!box.disabled) box.dataset.own = box.checked ? '1' : '0';
                        box.checked = true;
                    } else {
                        box.checked = box.dataset.own === '1';
                    }
                    box.disabled = full.checked || pinned;
                });
            });
        })();
        </script>
        <?php
    }
}
