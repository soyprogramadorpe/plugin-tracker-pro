<?php
if (!defined('ABSPATH')) exit;

/**
 * Render the "Compare with PRD" button and empty results container.
 * Called from pt_render_dashboard() in plugin-tracker.php.
 */
function pt_render_compare_section() {
    echo '<div class="pt-compare-section">';
    echo '<h2>Compare with PRD</h2>';
    echo '<p>Runs <code>wp plugin list</code> on the production server via SSH and compares it with this environment.</p>';
    echo '<button id="pt-compare-btn" class="button button-primary">Compare with PRD</button>';
    echo '<span id="pt-compare-spinner" class="spinner" style="float:none;visibility:hidden;margin-left:8px;"></span>';
    echo '<div id="pt-compare-results"></div>';
    echo '</div>';
}

/**
 * AJAX handler: compare STG plugins against PRD.
 * Prioritizes REST API over SSH (better for managed hosting without SSH).
 */
function pt_ajax_compare_prd() {
    check_ajax_referer('pt_ssh_compare', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Unauthorized'], 403);
    }

    // Try REST API first (recommended for environments without SSH)
    $api_settings = get_option('pt_api_settings', []);
    $use_api = !empty($api_settings['remote_url']) && !empty($api_settings['api_token']);
    
    if ($use_api) {
        $result = pt_fetch_via_rest_api($api_settings);
        
        if (!is_wp_error($result)) {
            // API succeeded, continue with comparison
            $prd_plugins_raw = $result;
        } else {
            // API failed, try SSH as fallback
            $ssh_settings = pt_get_ssh_settings();
            $use_ssh = !empty($ssh_settings['host']) && !empty($ssh_settings['user']);
            
            if ($use_ssh) {
                $wp_cli_cmd = 'wp plugin list --format=json --path=' . escapeshellarg($ssh_settings['remote_wp_path']);
                $ssh_result = pt_ssh_run_wp_cli_command($ssh_settings, $wp_cli_cmd);
                
                if (is_wp_error($ssh_result)) {
                    // Both API and SSH failed
                    wp_send_json_error([
                        'message' => 'Both API and SSH methods failed. API Error: ' . $result->get_error_message() . ' | SSH Error: ' . $ssh_result->get_error_message(),
                        'debug_info' => [
                            'api_error' => $result->get_error_data(),
                            'ssh_error' => $ssh_result->get_error_data(),
                        ]
                    ]);
                }
                
                $prd_plugins_raw = json_decode($ssh_result, true);
            } else {
                // API failed and no SSH configured
                wp_send_json_error([
                    'message' => $result->get_error_message(),
                    'debug_info' => $result->get_error_data()
                ]);
            }
        }
    } else {
        // No API configured, try SSH
        $ssh_settings = pt_get_ssh_settings();
        if (empty($ssh_settings['host']) || empty($ssh_settings['user'])) {
            wp_send_json_error([
                'message' => 'No connection method configured. Configure either REST API or SSH settings in Settings page.',
                'debug_info' => [
                    'api_configured' => false,
                    'ssh_configured' => false,
                ]
            ]);
        }

        $wp_cli_cmd = 'wp plugin list --format=json --path=' . escapeshellarg($ssh_settings['remote_wp_path']);
        $result     = pt_ssh_run_wp_cli_command($ssh_settings, $wp_cli_cmd);

        if (is_wp_error($result)) {
            wp_send_json_error([
                'message' => $result->get_error_message(),
                'debug_info' => $result->get_error_data()
            ]);
        }

        $prd_plugins_raw = json_decode($result, true);
    }
    
    if (!is_array($prd_plugins_raw)) {
        wp_send_json_error([
            'message' => 'Could not parse plugin list from PRD. Raw output (first 300 chars): ' . substr(json_encode($prd_plugins_raw), 0, 300),
        ]);
    }

    // Build PRD keyed array: slug => [version, status, name, author]
    $prd_plugins = [];
    foreach ($prd_plugins_raw as $p) {
        $prd_plugins[$p['name']] = [
            'version' => $p['version'],
            'status'  => $p['status'],
            'name'    => $p['title'] ?? $p['name'],
            'author'  => $p['author'] ?? '',
        ];
    }

    // Build STG plugin data
    include_once(ABSPATH . 'wp-admin/includes/plugin.php');
    $stg_all    = get_plugins();
    
    // Multisite: Only track network-activated plugins
    // Single Site: Track all active plugins
    if (is_multisite()) {
        $stg_active = array_keys(get_site_option('active_sitewide_plugins', []));
    } else {
        $stg_active = get_option('active_plugins', []);
    }
    
    $stg_plugins = [];
    foreach ($stg_all as $path => $data) {
        $slug = dirname($path);
        if ($slug === '.') $slug = basename($path, '.php'); // single-file plugins
        $stg_plugins[$slug] = [
            'version' => $data['Version'],
            'name'    => $data['Name'],
            'status'  => in_array($path, $stg_active) ? 'active' : 'inactive',
        ];
    }

    $diff = pt_build_plugin_diff($stg_plugins, $prd_plugins);
    wp_send_json_success($diff);
}

/**
 * Build the comparison diff between STG and PRD plugin lists.
 */
function pt_build_plugin_diff(array $stg, array $prd): array {
    $all_slugs = array_unique(array_merge(array_keys($stg), array_keys($prd)));
    $diff = [
        'prd_only'     => [],
        'stg_only'     => [],
        'version_diff' => [],
        'status_diff'  => [],
    ];

    foreach ($all_slugs as $slug) {
        $in_stg = isset($stg[$slug]);
        $in_prd = isset($prd[$slug]);

        if ($in_prd && !$in_stg) {
            $diff['prd_only'][] = [
                'slug'        => $slug,
                'name'        => $prd[$slug]['name'] ?? $slug,
                'prd_version' => $prd[$slug]['version'],
                'prd_status'  => $prd[$slug]['status'],
                'prd_author'  => $prd[$slug]['author'] ?? '',
            ];
        } elseif ($in_stg && !$in_prd) {
            $diff['stg_only'][] = [
                'slug'        => $slug,
                'name'        => $stg[$slug]['name'],
                'stg_version' => $stg[$slug]['version'],
                'stg_status'  => $stg[$slug]['status'],
            ];
        } else {
            $ver_diff    = version_compare($stg[$slug]['version'], $prd[$slug]['version']) !== 0;
            $status_diff = $stg[$slug]['status'] !== $prd[$slug]['status'];

            if ($ver_diff) {
                $diff['version_diff'][] = [
                    'slug'        => $slug,
                    'name'        => $stg[$slug]['name'],
                    'stg_version' => $stg[$slug]['version'],
                    'prd_version' => $prd[$slug]['version'],
                    'stg_status'  => $stg[$slug]['status'],
                    'prd_status'  => $prd[$slug]['status'],
                ];
            }
            if ($status_diff && !$ver_diff) {
                $diff['status_diff'][] = [
                    'slug'       => $slug,
                    'name'       => $stg[$slug]['name'],
                    'stg_status' => $stg[$slug]['status'],
                    'prd_status' => $prd[$slug]['status'],
                    'version'    => $stg[$slug]['version'],
                ];
            }
        }
    }

    return $diff;
}

/**
 * Find SSH binary in common paths.
 * Returns full path to ssh binary or empty string if not found.
 */
function pt_find_ssh_binary(): string {
    // Common paths where SSH might be installed
    $common_paths = [
        '/usr/bin/ssh',
        '/bin/ssh',
        '/usr/local/bin/ssh',
    ];
    
    // Check common paths first (faster than which)
    foreach ($common_paths as $path) {
        if (@is_executable($path)) {
            return $path;
        }
    }
    
    // Try 'which ssh' as fallback
    $which_result = @shell_exec('which ssh 2>/dev/null');
    if (!empty($which_result)) {
        $ssh_path = trim($which_result);
        if (@is_executable($ssh_path)) {
            return $ssh_path;
        }
    }
    
    // Try 'command -v ssh' as alternative
    $command_result = @shell_exec('command -v ssh 2>/dev/null');
    if (!empty($command_result)) {
        $ssh_path = trim($command_result);
        if (@is_executable($ssh_path)) {
            return $ssh_path;
        }
    }
    
    return '';
}

/**
 * Main SSH dispatch: tries ext-ssh2, falls back to proc_open + ssh binary.
 * Returns stdout string on success, WP_Error on failure.
 */
function pt_ssh_run_wp_cli_command(array $settings, string $remote_cmd) {
    if (extension_loaded('ssh2')) {
        return pt_ssh_via_extension($settings, $remote_cmd);
    }
    return pt_ssh_via_proc_open($settings, $remote_cmd);
}

/**
 * Execute a remote command via PHP ext-ssh2.
 * Password is used only in-memory via ssh2_auth_password() and unset immediately after.
 */
function pt_ssh_via_extension(array $settings, string $remote_cmd) {
    $use_key = !empty($settings['key_path']) && file_exists($settings['key_path']);
    
    $conn = @ssh2_connect($settings['host'], (int)$settings['port']);
    if (!$conn) {
        $debug_info = [
            'os' => PHP_OS,
            'method' => 'ext-ssh2',
            'host' => $settings['host'],
            'port' => $settings['port'],
        ];
        return new WP_Error('ssh_connect', 'SSH connection failed (ext-ssh2): ' . esc_html($settings['host']) . ':' . (int)$settings['port'], $debug_info);
    }

    $authed = false;
    if ($use_key) {
        $pub_key = $settings['key_path'] . '.pub';
        if (file_exists($pub_key)) {
            $authed = @ssh2_auth_pubkey_file($conn, $settings['user'], $pub_key, $settings['key_path']);
        }
    }
    if (!$authed && !empty($settings['password'])) {
        $authed = @ssh2_auth_password($conn, $settings['user'], $settings['password']);
    }
    unset($settings['password']); // wipe plaintext from scope immediately

    if (!$authed) {
        $debug_info = [
            'os' => PHP_OS,
            'method' => 'ext-ssh2',
            'use_key' => $use_key,
            'user' => $settings['user'],
        ];
        return new WP_Error('ssh_auth', 'SSH authentication failed for user: ' . esc_html($settings['user']), $debug_info);
    }

    $stream = @ssh2_exec($conn, $remote_cmd);
    if (!$stream) {
        $debug_info = [
            'os' => PHP_OS,
            'method' => 'ext-ssh2',
            'remote_cmd' => $remote_cmd,
        ];
        return new WP_Error('ssh_exec', 'Could not execute remote command via ext-ssh2.', $debug_info);
    }
    stream_set_blocking($stream, true);
    $stderr_stream = ssh2_fetch_stream($stream, SSH2_STREAM_STDERR);
    stream_set_blocking($stderr_stream, true);

    $output = stream_get_contents($stream);
    $stderr = stream_get_contents($stderr_stream);
    fclose($stream);
    fclose($stderr_stream);

    $debug_info = [
        'os' => PHP_OS,
        'method' => 'ext-ssh2',
        'stderr' => $stderr,
        'stdout_length' => strlen($output),
    ];

    if (trim($output) === '') {
        return new WP_Error('ssh_empty', 'Remote command returned no output. STDERR: ' . substr($stderr, 0, 500), $debug_info);
    }
    return $output;
}

/**
 * Execute a remote command via proc_open + ssh binary (fallback when ext-ssh2 is unavailable).
 *
 * Password auth priority (when no SSH key configured):
 *   Windows: Uses plink.exe (PuTTY) if available, falls back to OpenSSH with password via stdin
 *   Linux:   Uses sshpass or SSH_ASKPASS mechanisms
 *
 * SECURITY: The password is NEVER passed as a command-line argument.
 */
function pt_ssh_via_proc_open(array $settings, string $remote_cmd) {
    $is_windows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    $use_key    = !empty($settings['key_path']) && file_exists($settings['key_path']);
    $use_pass   = !$use_key && !empty($settings['password']);

    if ($is_windows) {
        return pt_ssh_windows($settings, $remote_cmd, $use_key, $use_pass);
    } else {
        return pt_ssh_linux($settings, $remote_cmd, $use_key, $use_pass);
    }
}

/**
 * Windows SSH implementation using OpenSSH for Windows (bundled with Windows 10+)
 */
function pt_ssh_windows(array $settings, string $remote_cmd, bool $use_key, bool $use_pass) {
    // Check if proc_open is available
    $disabled_functions = array_map('trim', explode(',', ini_get('disable_functions')));
    $proc_open_disabled = in_array('proc_open', $disabled_functions);
    
    if ($proc_open_disabled) {
        $debug_info = [
            'os' => 'Windows',
            'error' => 'proc_open is disabled in php.ini',
            'disabled_functions' => implode(', ', $disabled_functions),
        ];
        return new WP_Error('proc_open_disabled', 'proc_open() is disabled on this server. Contact your hosting provider to enable it for SSH functionality.', $debug_info);
    }
    
    // Try to find ssh.exe in PATH (Windows 10+ includes OpenSSH)
    $ssh_path = 'ssh'; // Will work if ssh.exe is in PATH
    
    $ssh_opts = [
        '-o', 'StrictHostKeyChecking=accept-new',
        '-o', 'BatchMode=' . ($use_key ? 'yes' : 'no'),
        '-o', 'ConnectTimeout=15',
        '-p', (string)(int)$settings['port'],
    ];
    
    if ($use_key) {
        // Convert Windows path format if needed
        $key_path = str_replace('\\', '/', $settings['key_path']);
        $ssh_opts[] = '-i';
        $ssh_opts[] = $key_path;
    }

    // Build command as a single string for Windows command line
    $ssh_cmd = $ssh_path;
    foreach ($ssh_opts as $opt) {
        $ssh_cmd .= ' ' . escapeshellarg($opt);
    }
    $ssh_cmd .= ' ' . escapeshellarg($settings['user'] . '@' . $settings['host']);
    $ssh_cmd .= ' ' . escapeshellarg($remote_cmd);

    $descriptors = [
        0 => ['pipe', 'r'], // stdin
        1 => ['pipe', 'w'], // stdout
        2 => ['pipe', 'w'], // stderr
    ];

    error_clear_last();
    $proc = @proc_open($ssh_cmd, $descriptors, $pipes, null, null);
    $last_error = error_get_last();

    if (!is_resource($proc)) {
        unset($settings['password']);
        $debug_info = [
            'os' => 'Windows',
            'use_key' => $use_key,
            'use_pass' => $use_pass,
            'ssh_cmd' => $ssh_cmd,
            'key_path' => $use_key ? $settings['key_path'] : 'N/A',
            'key_exists' => $use_key ? file_exists($settings['key_path']) : false,
            'php_error' => $last_error ? $last_error['message'] : 'No PHP error captured',
        ];
        return new WP_Error('proc_open', 'Failed to open SSH process. Make sure OpenSSH is installed (Windows 10+) or install it from Windows Optional Features.', $debug_info);
    }

    // If using password auth, write password to stdin (for -o BatchMode=no)
    if ($use_pass) {
        fwrite($pipes[0], $settings['password'] . "\n");
    }
    unset($settings['password']); // wipe plaintext immediately
    
    fclose($pipes[0]);
    $stdout    = stream_get_contents($pipes[1]);
    $stderr    = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($proc);

    $debug_info = [
        'os' => 'Windows',
        'use_key' => $use_key,
        'use_pass' => $use_pass,
        'ssh_cmd' => $ssh_cmd,
        'exit_code' => $exit_code,
        'stderr' => $stderr,
        'stdout_length' => strlen($stdout),
    ];

    if ($exit_code !== 0) {
        return new WP_Error('ssh_exit', 'SSH command exited with code ' . $exit_code . '. STDERR: ' . substr($stderr, 0, 500) . ' [Tip: For Pressable, use SSH key authentication instead of password]', $debug_info);
    }
    if (trim($stdout) === '') {
        return new WP_Error('ssh_empty', 'Remote command returned no output. STDERR: ' . substr($stderr, 0, 500), $debug_info);
    }
    return $stdout;
}

/**
 * Linux/Unix SSH implementation with sshpass and SSH_ASKPASS fallbacks
 */
function pt_ssh_linux(array $settings, string $remote_cmd, bool $use_key, bool $use_pass) {
    // Try to locate SSH binary in common paths
    $ssh_binary = pt_find_ssh_binary();
    
    if (empty($ssh_binary)) {
        $debug_info = [
            'os' => 'Linux',
            'error' => 'SSH binary not found',
            'paths_checked' => [
                '/usr/bin/ssh',
                '/bin/ssh',
                '/usr/local/bin/ssh',
                'which ssh',
            ],
            'hosting_note' => 'Some hosting providers (like Pressable STG) do not provide SSH client access from PHP.',
            'solutions' => [
                '1. Contact your hosting provider to enable SSH client',
                '2. Install the PHP ssh2 extension (if available)',
                '3. Use a different server environment that supports SSH',
            ],
        ];
        return new WP_Error('ssh_not_found', 'SSH is not available on this server. This feature requires the SSH client to be installed and accessible to PHP scripts.', $debug_info);
    }
    
    $ssh_opts = [
        '-o', 'StrictHostKeyChecking=accept-new',
        '-o', 'BatchMode=' . ($use_key ? 'yes' : 'no'),
        '-o', 'ConnectTimeout=15',
        '-p', (string)(int)$settings['port'],
    ];
    if ($use_key) {
        $ssh_opts[] = '-i';
        $ssh_opts[] = $settings['key_path'];
    }

    $cmd_parts = array_merge([$ssh_binary], $ssh_opts, [
        $settings['user'] . '@' . $settings['host'],
        $remote_cmd,
    ]);

    $env         = array_merge($_ENV ?: [], getenv() ?: []);
    $tmp_askpass = null;

    if ($use_pass) {
        $sshpass_bin = trim(shell_exec('which sshpass 2>/dev/null') ?? '');

        if (!empty($sshpass_bin)) {
            // Option 1: sshpass available — use SSHPASS env var
            array_unshift($cmd_parts, 'sshpass', '-e');
            $env['SSHPASS'] = $settings['password'];
        } else {
            // Option 2: SSH_ASKPASS — create a temp script that echoes the password.
            $tmp_askpass = tempnam(sys_get_temp_dir(), 'pt_ak_');
            if ($tmp_askpass === false) {
                unset($settings['password']);
                return new WP_Error('tmp_fail', 'Could not create temp file for SSH authentication.');
            }
            $safe_pass = str_replace("'", "'\\''", $settings['password']);
            file_put_contents($tmp_askpass, "#!/bin/sh\nprintf '%s' '" . $safe_pass . "'\n");
            chmod($tmp_askpass, 0700);

            $env['SSH_ASKPASS']         = $tmp_askpass;
            $env['SSH_ASKPASS_REQUIRE'] = 'force';
            $env['DISPLAY']             = $env['DISPLAY'] ?? ':0';

            $setsid_bin = trim(shell_exec('which setsid 2>/dev/null') ?? '');
            if (!empty($setsid_bin)) {
                array_unshift($cmd_parts, 'setsid');
            }
        }
    }

    unset($settings['password']); // wipe plaintext immediately

    // Check if proc_open is available
    $disabled_functions = array_map('trim', explode(',', ini_get('disable_functions')));
    $proc_open_disabled = in_array('proc_open', $disabled_functions);

    if ($proc_open_disabled) {
        if ($tmp_askpass && file_exists($tmp_askpass)) unlink($tmp_askpass);
        $debug_info = [
            'os' => 'Linux',
            'error' => 'proc_open is disabled in php.ini',
            'disabled_functions' => implode(', ', $disabled_functions),
            'ssh_cmd' => implode(' ', $cmd_parts),
        ];
        return new WP_Error('proc_open_disabled', 'proc_open() is disabled on this server. Contact your hosting provider to enable it for SSH functionality.', $debug_info);
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    // Clear last error before proc_open
    error_clear_last();
    $proc = @proc_open($cmd_parts, $descriptors, $pipes, null, $env);
    $last_error = error_get_last();

    // Wipe sensitive env values from local array right after proc_open
    unset($env['SSHPASS'], $env['SSH_ASKPASS'], $env['SSH_ASKPASS_REQUIRE']);

    if (!is_resource($proc)) {
        if ($tmp_askpass && file_exists($tmp_askpass)) unlink($tmp_askpass);
        $debug_info = [
            'os' => 'Linux',
            'use_key' => $use_key,
            'use_pass' => $use_pass,
            'ssh_cmd' => implode(' ', $cmd_parts),
            'ssh_binary' => $ssh_binary,
            'php_error' => $last_error ? $last_error['message'] : 'No PHP error captured',
            'tmp_askpass' => $tmp_askpass ?? 'N/A',
            'setsid_used' => isset($cmd_parts[0]) && ($cmd_parts[0] === 'setsid' || strpos($cmd_parts[0], 'setsid') !== false),
        ];
        return new WP_Error('proc_open', 'Failed to open SSH process. Check debug info for details.', $debug_info);
    }

    fclose($pipes[0]);
    $stdout    = stream_get_contents($pipes[1]);
    $stderr    = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($proc);

    // Always delete the temp askpass script
    if ($tmp_askpass && file_exists($tmp_askpass)) {
        unlink($tmp_askpass);
    }

    $debug_info = [
        'os' => 'Linux',
        'use_key' => $use_key,
        'use_pass' => $use_pass,
        'ssh_cmd' => implode(' ', $cmd_parts),
        'exit_code' => $exit_code,
        'stderr' => $stderr,
        'stdout_length' => strlen($stdout),
    ];

    if ($exit_code !== 0) {
        return new WP_Error('ssh_exit', 'SSH command exited with code ' . $exit_code . '. STDERR: ' . substr($stderr, 0, 500), $debug_info);
    }
    if (trim($stdout) === '') {
        return new WP_Error('ssh_empty', 'Remote command returned no output. STDERR: ' . substr($stderr, 0, 500), $debug_info);
    }
    return $stdout;
}

/**
 * AJAX handler: download and install a plugin from WordPress.org by slug.
 * Does NOT activate the plugin after install — admin decides when to activate.
 */
function pt_ajax_install_from_prd() {
    check_ajax_referer('pt_install_plugin', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Unauthorized'], 403);
    }

    $slug = sanitize_key($_POST['slug'] ?? '');
    if (empty($slug) || !preg_match('/^[a-z0-9\-]+$/', $slug)) {
        wp_send_json_error(['message' => 'Invalid plugin slug.']);
    }

    require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';

    $api = plugins_api('plugin_information', [
        'slug'   => $slug,
        'fields' => ['sections' => false, 'tags' => false],
    ]);

    if (is_wp_error($api)) {
        wp_send_json_error([
            'message' => 'Plugin "' . esc_html($slug) . '" was not found on WordPress.org. ' .
                         'Premium or private plugins must be installed manually from a zip file.',
        ]);
    }

    $skin     = new WP_Ajax_Upgrader_Skin();
    $upgrader = new Plugin_Upgrader($skin);
    $result   = $upgrader->install($api->download_link);

    if (is_wp_error($result)) {
        wp_send_json_error(['message' => 'Install failed: ' . $result->get_error_message()]);
    }
    if (!$result) {
        $errors = $skin->get_errors();
        $msg    = is_wp_error($errors) ? $errors->get_error_message() : 'Unknown installation error.';
        wp_send_json_error(['message' => 'Install failed: ' . $msg]);
    }

    wp_send_json_success([
        'message' => 'Plugin "' . esc_html($slug) . '" installed successfully. You can now activate it from the Plugins page.',
        'slug'    => $slug,
    ]);
}
