<?php
/**
 * Mayhob WP Connector - File system.
 * Path containment is enforced via lexical normalization + realpath (symlink-safe),
 * NOT by string-stripping "../". mu-plugins PHP writes are opt-in only.
 */
if (!defined('ABSPATH')) exit;

class MAYHOB_FileSystem {

    private $allowed_dirs = [
        'wp-content/themes',
        'wp-content/plugins',
        'wp-content/uploads',
        'wp-content/mu-plugins',
    ];
    private $allowed_extensions = [
        'php','js','css','scss','json','html','htm','xml','txt','md','svg','jpg','jpeg','png','gif','webp','avif','mp4','webm','woff','woff2',
    ];
    private $max_file_size = 10485760; // 10 MB
    private $list_cap      = 5000;     // max entries returned by a listing
    private $list_time     = 10;       // seconds budget for a recursive walk
    private $backup_dir;

    public function __construct() {
        $this->backup_dir = WP_CONTENT_DIR . '/mayhob-backups';
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('init', [$this, 'ensure_backup_dir']);
    }

    public function ensure_backup_dir() {
        if (!file_exists($this->backup_dir)) {
            wp_mkdir_p($this->backup_dir);
            @file_put_contents($this->backup_dir . '/.htaccess', "Require all denied\nDeny from all\n");
            @file_put_contents($this->backup_dir . '/index.php', "<?php // silence\n");
        }
    }

    public function register_routes() {
        $ns = MAYHOB_NS;
        $perm = ['MAYHOB_Auth', 'guard'];
        $route = function ($path, $method, $cb) use ($ns, $perm) {
            register_rest_route($ns, $path, [
                'methods'             => $method,
                'callback'            => [$this, $cb],
                'permission_callback' => $perm,
            ]);
        };
        $route('/file/read',   'POST', 'read_file');
        $route('/file/list',   'POST', 'list_files');
        $route('/file/info',   'POST', 'file_info');
        $route('/file/write',  'POST', 'write_file');
        $route('/file/delete', 'POST', 'delete_file');
        $route('/file/copy',   'POST', 'copy_file');
        $route('/file/move',   'POST', 'move_file');
    }

    /* ---------------- path containment ---------------- */

    /** Resolve . and .. lexically without touching the filesystem. Cross-platform. */
    private function lexical_normalize($p) {
        $p = str_replace('\\', '/', $p);
        $win  = (bool) preg_match('#^[A-Za-z]:/#', $p);
        $unix = isset($p[0]) && $p[0] === '/';
        $out = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') { array_pop($out); continue; }
            $out[] = $seg;
        }
        if ($win)  return array_shift($out) . '/' . implode('/', $out);
        if ($unix) return '/' . implode('/', $out);
        return implode('/', $out);
    }

    private function contained($path, $base) {
        $a = rtrim(str_replace('\\', '/', $path), '/');
        $b = rtrim(str_replace('\\', '/', $base), '/');
        if ($a === '' || $b === '') return false;
        // Case-insensitive on Windows, where the filesystem is.
        if (DIRECTORY_SEPARATOR === '\\') { $a = strtolower($a); $b = strtolower($b); }
        return $a === $b || strpos($a, $b . '/') === 0;
    }

    /**
     * @param string $path       caller-supplied, relative to ABSPATH
     * @param bool   $must_exist read ops require existence; write ops do not
     * @return string|WP_Error   absolute normalized path on success
     */
    private function validate_path($path, $must_exist = true) {
        if (!is_string($path) || $path === '') {
            return new WP_Error('invalid_path', 'Path must be a non-empty string', ['status' => 400]);
        }
        if (strpos($path, "\0") !== false) {
            return new WP_Error('invalid_path', 'Null byte in path', ['status' => 400]);
        }
        $rel = ltrim(str_replace('\\', '/', $path), '/');

        foreach ($this->allowed_dirs as $dir) {
            if (!($rel === $dir || strpos($rel, $dir . '/') === 0)) continue;

            $base = realpath(ABSPATH . $dir);
            if ($base === false) continue; // allowed dir not present on this install

            $candidate = ABSPATH . $rel;
            $norm = $this->lexical_normalize($candidate);

            if (!$this->contained($norm, $base)) {
                return new WP_Error('path_escape', 'Path escapes allowed directory', ['status' => 403]);
            }

            if ($must_exist) {
                $real = realpath($candidate);
                if ($real === false) {
                    return new WP_Error('file_not_found', 'File not found', ['status' => 404]);
                }
                if (!$this->contained($real, $base)) { // symlink escape guard
                    return new WP_Error('path_escape', 'Resolved path escapes allowed directory', ['status' => 403]);
                }
                $norm = $real;
            } else {
                // Guard against a symlinked existing ancestor pointing outside the base.
                $anc = $candidate;
                while (!file_exists($anc) && dirname($anc) !== $anc) $anc = dirname($anc);
                $realAnc = realpath($anc);
                if ($realAnc !== false && !$this->contained($realAnc, $base)) {
                    return new WP_Error('path_escape', 'Ancestor escapes allowed directory', ['status' => 403]);
                }
            }

            // Extension gate.
            $ext = strtolower(pathinfo($norm, PATHINFO_EXTENSION));
            if ($ext && !in_array($ext, $this->allowed_extensions, true)) {
                return new WP_Error('invalid_extension', 'Extension not allowed: ' . $ext, ['status' => 403]);
            }

            // Executable-write locks (reads are always fine).
            if (!$must_exist && $ext === 'php') {
                // mu-plugins: auto-executes with no activation -> opt-in only.
                if (strpos($dir, 'wp-content/mu-plugins') === 0
                    && !MAYHOB_Flags::enabled('muplugins_write')) {
                    return new WP_Error('muplugins_locked',
                        'Writing PHP into mu-plugins is disabled. Set MAYHOB_ALLOW_MUPLUGINS_WRITE to enable.',
                        ['status' => 403]);
                }
                // uploads is web-reachable and holds media, not code -> never a PHP target.
                if (strpos($dir, 'wp-content/uploads') === 0) {
                    return new WP_Error('uploads_php_locked',
                        'Writing PHP into uploads is not allowed.',
                        ['status' => 403]);
                }
            }

            return $norm;
        }

        return new WP_Error('invalid_path', 'Path not within an allowed directory', ['status' => 403]);
    }

    private function rel($abs) {
        $abs  = str_replace('\\', '/', $abs);
        $root = rtrim(str_replace('\\', '/', ABSPATH), '/') . '/';
        // Case-insensitive strip on Windows, where realpath() may differ in case.
        if (DIRECTORY_SEPARATOR === '\\' && stripos($abs, $root) === 0) {
            return ltrim(substr($abs, strlen($root)), '/');
        }
        if (strpos($abs, $root) === 0) {
            return ltrim(substr($abs, strlen($root)), '/');
        }
        return ltrim(str_replace($root, '', $abs), '/');
    }

    private function create_backup($file_path) {
        if (!file_exists($file_path)) return null;
        $this->ensure_backup_dir();
        $backup_id = uniqid('backup_', true);
        $backup_file = $this->backup_dir . '/' . $backup_id . '.bak';
        if (copy($file_path, $backup_file)) {
            $meta = [
                'original_path' => $this->rel($file_path),
                'timestamp'     => current_time('mysql'),
                'user_id'       => get_current_user_id(),
            ];
            @file_put_contents($backup_file . '.meta', wp_json_encode($meta));
            return $backup_id;
        }
        return null;
    }

    /* ---------------- endpoints ---------------- */

    public function read_file($request) {
        $fp = $this->validate_path($request->get_param('path'), true);
        if (is_wp_error($fp)) return $fp;
        if (!is_file($fp)) return new WP_Error('not_a_file', 'Not a file', ['status' => 400]);

        $raw = file_get_contents($fp);
        if ($raw === false) return new WP_Error('read_failed', 'Read failed', ['status' => 500]);

        // Binary-safe: if it isn't valid UTF-8, hand back base64 instead of corrupting JSON.
        $is_text = mb_check_encoding($raw, 'UTF-8');
        MAYHOB_Audit::log('file.read', ['path' => $this->rel($fp), 'bytes' => strlen($raw)]);

        return [
            'path'     => $this->rel($fp),
            'encoding' => $is_text ? 'utf8' : 'base64',
            'content'  => $is_text ? $raw : base64_encode($raw),
            'size'     => strlen($raw),
            'modified' => gmdate('Y-m-d H:i:s', filemtime($fp)),
        ];
    }

    public function list_files($request) {
        $dp = $this->validate_path($request->get_param('path'), true);
        if (is_wp_error($dp)) return $dp;
        if (!is_dir($dp)) return new WP_Error('not_directory', 'Not a directory', ['status' => 400]);

        $recursive = rest_sanitize_boolean($request->get_param('recursive'));
        $files = [];
        $truncated = false;
        $deadline = microtime(true) + $this->list_time;

        try {
            if ($recursive) {
                // SKIP_DOTS only: do NOT follow symlinks out of the tree.
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($dp, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($it as $info) {
                    if (count($files) >= $this->list_cap || microtime(true) > $deadline) { $truncated = true; break; }
                    $files[] = $this->describe($info);
                }
            } else {
                $it = new DirectoryIterator($dp);
                foreach ($it as $info) {
                    if ($info->isDot()) continue;
                    if (count($files) >= $this->list_cap) { $truncated = true; break; }
                    $files[] = $this->describe($info);
                }
            }
        } catch (Throwable $e) {
            return new WP_Error('list_failed', 'Listing failed: ' . $e->getMessage(), ['status' => 500]);
        }

        MAYHOB_Audit::log('file.list', ['path' => $this->rel($dp), 'count' => count($files), 'recursive' => $recursive]);
        return ['files' => $files, 'count' => count($files), 'truncated' => $truncated];
    }

    private function describe($info) {
        return [
            'path'     => $this->rel($info->getPathname()),
            'name'     => $info->getFilename(),
            'type'     => $info->isDir() ? 'directory' : 'file',
            'size'     => $info->isFile() ? $info->getSize() : 0,
            'modified' => gmdate('Y-m-d H:i:s', $info->getMTime()),
        ];
    }

    public function file_info($request) {
        $fp = $this->validate_path($request->get_param('path'), true);
        if (is_wp_error($fp)) return $fp;
        return [
            'path'        => $this->rel($fp),
            'size'        => is_file($fp) ? filesize($fp) : 0,
            'modified'    => gmdate('Y-m-d H:i:s', filemtime($fp)),
            'permissions' => substr(sprintf('%o', fileperms($fp)), -4),
            'type'        => is_dir($fp) ? 'directory' : 'file',
        ];
    }

    public function write_file($request) {
        $fp = $this->validate_path($request->get_param('path'), false);
        if (is_wp_error($fp)) return $fp;

        $content = $request->get_param('content');
        if (!is_string($content)) {
            // Accept base64 wrapper for binary uploads.
            if (is_array($content) && isset($content['base64']) && is_string($content['base64'])) {
                $content = base64_decode($content['base64'], true);
                if ($content === false) return new WP_Error('bad_base64', 'Invalid base64 content', ['status' => 400]);
            } else {
                return new WP_Error('invalid_content', 'Content must be a string', ['status' => 400]);
            }
        }
        if (strlen($content) > $this->max_file_size) {
            return new WP_Error('file_too_large', 'File too large', ['status' => 413]);
        }

        $backup_id = null;
        $do_backup = $request->get_param('createBackup');
        $do_backup = $do_backup === null ? true : rest_sanitize_boolean($do_backup); // default on
        if ($do_backup && file_exists($fp)) $backup_id = $this->create_backup($fp);

        $dir = dirname($fp);
        if (!is_dir($dir)) wp_mkdir_p($dir);

        $result = file_put_contents($fp, $content, LOCK_EX);
        if ($result === false) return new WP_Error('write_failed', 'Write failed', ['status' => 500]);

        MAYHOB_Audit::log('file.write', ['path' => $this->rel($fp), 'bytes' => $result, 'backup' => $backup_id]);
        return ['success' => true, 'path' => $this->rel($fp), 'backup' => $backup_id, 'bytes_written' => $result];
    }

    public function delete_file($request) {
        $fp = $this->validate_path($request->get_param('path'), true);
        if (is_wp_error($fp)) return $fp;
        if (is_dir($fp)) return new WP_Error('is_directory', 'Refusing to delete a directory', ['status' => 400]);

        $do_backup = $request->get_param('createBackup');
        $do_backup = $do_backup === null ? true : rest_sanitize_boolean($do_backup);
        $backup_id = $do_backup ? $this->create_backup($fp) : null;

        if (!unlink($fp)) return new WP_Error('delete_failed', 'Delete failed', ['status' => 500]);
        MAYHOB_Audit::log('file.delete', ['path' => $this->rel($fp), 'backup' => $backup_id]);
        return ['success' => true, 'backup' => $backup_id];
    }

    public function copy_file($request) {
        $src = $this->validate_path($request->get_param('source'), true);
        if (is_wp_error($src)) return $src;
        $dst = $this->validate_path($request->get_param('destination'), false);
        if (is_wp_error($dst)) return $dst;

        $dir = dirname($dst);
        if (!is_dir($dir)) wp_mkdir_p($dir);
        if (!copy($src, $dst)) return new WP_Error('copy_failed', 'Copy failed', ['status' => 500]);
        MAYHOB_Audit::log('file.copy', ['from' => $this->rel($src), 'to' => $this->rel($dst)]);
        return ['success' => true];
    }

    public function move_file($request) {
        $src = $this->validate_path($request->get_param('source'), true);
        if (is_wp_error($src)) return $src;
        $dst = $this->validate_path($request->get_param('destination'), false);
        if (is_wp_error($dst)) return $dst;

        $dir = dirname($dst);
        if (!is_dir($dir)) wp_mkdir_p($dir);
        if (!rename($src, $dst)) return new WP_Error('move_failed', 'Move failed', ['status' => 500]);
        MAYHOB_Audit::log('file.move', ['from' => $this->rel($src), 'to' => $this->rel($dst)]);
        return ['success' => true];
    }
}
