<?php
/**
 * Helper functions for multisite compatibility
 */
function pt_get_option($key, $default = []) {
    return is_multisite() ? get_site_option($key, $default) : get_option($key, $default);
}

function pt_update_option($key, $value) {
    return is_multisite() ? update_site_option($key, $value) : update_option($key, $value);
}

function pt_get_data() {
    if (!file_exists(PT_JSON_FILE)) return ["plugins" => [], "themes" => [], "core" => []];
    $json = file_get_contents(PT_JSON_FILE);
    return json_decode($json, true) ?: ["plugins" => [], "themes" => [], "core" => []];
}

function pt_save_data($data) {
    if (!file_exists(PT_UPLOADS_DIR)) wp_mkdir_p(PT_UPLOADS_DIR);

    // Create rolling backup before overwriting (keeps last 3 backups)
    if (file_exists(PT_JSON_FILE)) {
        $backup_dir = PT_UPLOADS_DIR . '/backups';
        if (!file_exists($backup_dir)) wp_mkdir_p($backup_dir);

        $timestamp = date('Y-m-d_His');
        $backup_file = $backup_dir . '/plugin-history_' . $timestamp . '.json';
        @copy(PT_JSON_FILE, $backup_file);

        // Keep only the last 5 backups
        $backups = glob($backup_dir . '/plugin-history_*.json');
        if ($backups && count($backups) > 5) {
            usort($backups, function($a, $b) { return filemtime($a) - filemtime($b); });
            $to_delete = array_slice($backups, 0, count($backups) - 5);
            foreach ($to_delete as $old_backup) {
                @unlink($old_backup);
            }
        }
    }

    // Atomic write: write to temp file first, then rename
    $json_content = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $temp_file = PT_JSON_FILE . '.tmp';
    $written = file_put_contents($temp_file, $json_content, LOCK_EX);

    if ($written !== false) {
        // On Windows, rename fails if target exists, so remove first
        if (file_exists(PT_JSON_FILE)) {
            @unlink(PT_JSON_FILE);
        }
        rename($temp_file, PT_JSON_FILE);
    } else {
        // If temp write failed, fall back to direct write
        file_put_contents(PT_JSON_FILE, $json_content, LOCK_EX);
        @unlink($temp_file);
    }
}

function pt_auto_scan_versions() {
    include_once(ABSPATH . 'wp-admin/includes/plugin.php');
    $data = pt_get_data();
    $plugins = get_plugins();
    $themes = wp_get_themes();
    $core_version = get_bloginfo('version');
    $user = wp_get_current_user()->user_login;

    // PLUGINS
    foreach ($plugins as $path => $plugin) {
        $version = $plugin['Version'];
        if (!isset($data['plugins'][$path])) {
            $data['plugins'][$path] = [
                'name' => $plugin['Name'],
                'initial_version' => $version,
                'uninstalled' => null,
                'updates' => []
            ];
        } else {
            $last = end($data['plugins'][$path]['updates']);
            $last_version = $last['new_version'] ?? $last['version'] ?? $data['plugins'][$path]['initial_version'];
            if ($last_version !== $version) {
                $data['plugins'][$path]['updates'][] = [
                    'date'        => current_time('mysql'),
                    'old_version' => $last_version,
                    'new_version' => $version,
                    'user'        => $user
                ];
            }
        }
    }

    // THEMES
    $active = get_option('stylesheet');
    if ($active && isset($themes[$active])) {
        $theme = $themes[$active];
        $slug = $theme->get_stylesheet();
        $version = $theme->get('Version');
        if (!isset($data['themes'][$slug])) {
            $data['themes'][$slug] = [
                'name' => $theme->get('Name'),
                'initial_version' => $version,
                'uninstalled' => null,
                'updates' => []
            ];
        } else {
            $last = end($data['themes'][$slug]['updates']);
            $last_version = $last['new_version'] ?? $last['version'] ?? $data['themes'][$slug]['initial_version'];
            if ($last_version !== $version) {
                $data['themes'][$slug]['updates'][] = [
                    'date'        => current_time('mysql'),
                    'old_version' => $last_version,
                    'new_version' => $version,
                    'user'        => $user
                ];
            }
        }
    }

    // CORE
    if (!isset($data['core']['version'])) {
        $data['core'] = [
            'version' => $core_version,
            'updates' => []
        ];
    } else {
        $last_version = $data['core']['version'];
        if ($last_version !== $core_version) {
            $data['core']['updates'][] = [
                'date'        => current_time('mysql'),
                'old_version' => $last_version,
                'new_version' => $core_version,
                'user'        => $user
            ];
            $data['core']['version'] = $core_version;
        }
    }

    // Save daily snapshot of ALL current versions
    pt_save_daily_snapshot($data, $plugins, $themes, $core_version, $user);

    pt_save_data($data);
}

/**
 * Save a daily snapshot of ALL current plugin/theme/core versions.
 * This ensures we have a complete record for every day the dashboard is opened,
 * not just when versions change.
 */
function pt_save_daily_snapshot(&$data, $plugins, $themes, $core_version, $user) {
    $today = current_time('Y-m-d');

    if (!isset($data['snapshots'])) {
        $data['snapshots'] = [];
    }

    // Only create one snapshot per day (don't overwrite if already exists)
    if (isset($data['snapshots'][$today])) {
        return;
    }

    $plugin_versions = [];
    foreach ($plugins as $path => $plugin) {
        $plugin_versions[$path] = [
            'name'    => $plugin['Name'],
            'version' => $plugin['Version'],
        ];
    }

    $theme_versions = [];
    foreach ($themes as $slug => $theme) {
        $theme_versions[$slug] = [
            'name'    => $theme->get('Name'),
            'version' => $theme->get('Version'),
        ];
    }

    $data['snapshots'][$today] = [
        'user'    => $user,
        'plugins' => $plugin_versions,
        'themes'  => $theme_versions,
        'core'    => $core_version,
    ];
}

// ---- SSH Credential Encryption Helpers (v3.2.0) ----

/**
 * Encrypt a plaintext string with AES-256-CBC.
 * Key is derived from WordPress AUTH_KEY so it never needs to be stored separately.
 * Returns base64-encoded IV+ciphertext, or false on failure.
 */
function pt_encrypt_value(string $plaintext) {
    $method = 'AES-256-CBC';
    $key    = hash('sha256', AUTH_KEY . 'pt_ssh_salt', true); // 32 bytes
    $iv     = openssl_random_pseudo_bytes(openssl_cipher_iv_length($method));
    $cipher = openssl_encrypt($plaintext, $method, $key, OPENSSL_RAW_DATA, $iv);
    if ($cipher === false) return false;
    return base64_encode($iv . $cipher);
}

/**
 * Decrypt a value encrypted by pt_encrypt_value().
 * Returns decrypted plaintext or false on failure.
 */
function pt_decrypt_value(string $encoded) {
    $method    = 'AES-256-CBC';
    $key       = hash('sha256', AUTH_KEY . 'pt_ssh_salt', true);
    $raw       = base64_decode($encoded);
    $iv_length = openssl_cipher_iv_length($method);
    if (strlen($raw) <= $iv_length) return false;
    $iv     = substr($raw, 0, $iv_length);
    $cipher = substr($raw, $iv_length);
    return openssl_decrypt($cipher, $method, $key, OPENSSL_RAW_DATA, $iv);
}

/**
 * Retrieve SSH settings with password decrypted in-memory.
 * Returns array with: host, port, user, password, password_enc, key_path, remote_wp_path.
 * The plaintext password is only available to the calling PHP scope.
 */
function pt_get_ssh_settings(): array {
    $raw      = get_option('pt_ssh_settings', []);
    $settings = wp_parse_args($raw, [
        'host'           => '',
        'port'           => '22',
        'user'           => '',
        'password_enc'   => '',
        'key_path'       => '',
        'remote_wp_path' => '/var/www/html',
    ]);
    $settings['password'] = '';
    if (!empty($settings['password_enc'])) {
        $decrypted = pt_decrypt_value($settings['password_enc']);
        $settings['password'] = ($decrypted !== false) ? $decrypted : '';
    }
    return $settings;
}
