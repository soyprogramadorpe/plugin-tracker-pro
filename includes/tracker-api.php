<?php
if (!defined('ABSPATH')) exit;

/**
 * REST API endpoint for remote plugin comparison (SSH alternative)
 * This allows STG to query PRD's plugin list via HTTP instead of SSH.
 * 
 * SECURITY NOTES:
 * - This endpoint is READ-ONLY (GET requests only)
 * - NO write operations: no update, delete, install, or activate
 * - Only returns plugin list information (names, versions, status)
 * - Requires Bearer Token authentication (prevents unauthorized access)
 * - Uses constant-time comparison to prevent timing attacks
 * - Safe to expose on PRD server
 * 
 * IMPORTANT: This file should be installed on BOTH PRD and STG servers.
 */

/**
 * Register REST API endpoint on plugin activation
 * 
 * SECURITY: Endpoint is GET-only (read-only)
 * POST, PUT, DELETE, PATCH are automatically blocked by WordPress REST API
 */
add_action('rest_api_init', function() {
    register_rest_route('plugin-tracker/v1', '/plugins', [
        'methods'             => 'GET', // SECURITY: Read-only, no write operations allowed
        'callback'            => 'pt_api_get_plugins_list',
        'permission_callback' => 'pt_api_verify_auth',
    ]);
});

/**
 * Verify authentication for the REST endpoint.
 * Uses a secret token stored in settings.
 */
function pt_api_verify_auth(WP_REST_Request $request): bool {
    $settings = pt_get_option('pt_api_settings', []);
    $stored_token = $settings['api_secret_token'] ?? '';
    
    // If no token is set, endpoint is disabled
    if (empty($stored_token)) {
        return false;
    }
    
    // Check Authorization header
    $auth_header = $request->get_header('authorization');
    if (empty($auth_header)) {
        return false;
    }
    
    // Expected format: "Bearer <token>"
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth_header, $matches)) {
        return false;
    }
    
    $provided_token = $matches[1];
    
    // Constant-time comparison to prevent timing attacks
    return hash_equals($stored_token, $provided_token);
}

/**
 * REST API callback: return the list of installed plugins.
 * Same format as SSH-based wp plugin list --format=json
 * 
 * SECURITY: This function is READ-ONLY
 * - Only uses get_plugins() and get_option() (read operations)
 * - NEVER modifies database or installs/updates/deletes plugins
 * - Safe to expose via authenticated API
 */
function pt_api_get_plugins_list(WP_REST_Request $request): WP_REST_Response {
    include_once(ABSPATH . 'wp-admin/includes/plugin.php');
    
    $all_plugins = get_plugins();
    
    // Multisite: Only track network-activated plugins
    // Single Site: Track all active plugins
    if (is_multisite()) {
        $active_plugins = array_keys(get_site_option('active_sitewide_plugins', []));
    } else {
        $active_plugins = get_option('active_plugins', []);
    }
    
    $plugins_list = [];
    
    foreach ($all_plugins as $path => $plugin_data) {
        $slug = dirname($path);
        if ($slug === '.') {
            $slug = basename($path, '.php'); // single-file plugins
        }
        
        $is_active = in_array($path, $active_plugins);
        
        $plugins_list[] = [
            'name'    => $slug,
            'status'  => $is_active ? 'active' : 'inactive',
            'version' => $plugin_data['Version'],
            'title'   => $plugin_data['Name'],
        ];
    }
    
    return new WP_REST_Response([
        'success' => true,
        'plugins' => $plugins_list,
        'server'  => $_SERVER['HTTP_HOST'] ?? 'unknown',
        'wp_version' => get_bloginfo('version'),
    ], 200);
}

/**
 * Fetch plugin list from remote server via REST API (SSH alternative)
 */
function pt_fetch_via_rest_api(array $api_settings): mixed {
    $remote_url = trailingslashit($api_settings['remote_url']) . 'wp-json/plugin-tracker/v1/plugins';
    $api_token  = $api_settings['api_token'] ?? '';
    
    if (empty($remote_url) || empty($api_token)) {
        return new WP_Error('api_settings_incomplete', 'API settings are incomplete. Configure remote URL and API token in Settings.');
    }
    
    $response = wp_remote_get($remote_url, [
        'timeout' => 30,
        'headers' => [
            'Authorization' => 'Bearer ' . $api_token,
            'Accept'        => 'application/json',
        ],
    ]);
    
    if (is_wp_error($response)) {
        return new WP_Error('api_request_failed', 'API request failed: ' . $response->get_error_message(), [
            'remote_url' => $remote_url,
            'error_code' => $response->get_error_code(),
        ]);
    }
    
    $status_code = wp_remote_retrieve_response_code($response);
    $body        = wp_remote_retrieve_body($response);
    
    if ($status_code === 401 || $status_code === 403) {
        return new WP_Error('api_auth_failed', 'API authentication failed. Check that the API token is correct.', [
            'remote_url' => $remote_url,
            'status_code' => $status_code,
        ]);
    }
    
    if ($status_code !== 200) {
        return new WP_Error('api_error', 'API returned error status: ' . $status_code, [
            'remote_url' => $remote_url,
            'status_code' => $status_code,
            'body' => substr($body, 0, 500),
        ]);
    }
    
    $data = json_decode($body, true);
    
    if (!is_array($data) || !isset($data['plugins'])) {
        return new WP_Error('api_parse_error', 'Could not parse API response.', [
            'remote_url' => $remote_url,
            'body' => substr($body, 0, 500),
        ]);
    }
    
    return $data['plugins'];
}

/**
 * Generate a secure random token for API authentication
 */
function pt_generate_api_token(): string {
    return bin2hex(random_bytes(32)); // 64-character hex string
}

/**
 * AJAX handler for comparing PRD vs STG plugins
 * Uses REST API to fetch remote plugin list
 */
function pt_ajax_compare_prd() {
    check_ajax_referer('pt_api_compare', 'nonce');
    if (!current_user_can('manage_options') && !current_user_can('manage_network_options')) {
        wp_send_json_error(['message' => 'Unauthorized'], 403);
    }

    // Get API settings
    $api_settings = pt_get_option('pt_api_settings', []);
    
    if (empty($api_settings['remote_url']) || empty($api_settings['api_token'])) {
        wp_send_json_error([
            'message' => 'API not configured. Please configure PRD Server URL and API Token in Settings.',
            'debug_info' => [
                'has_url' => !empty($api_settings['remote_url']),
                'has_token' => !empty($api_settings['api_token']),
            ]
        ]);
    }

    // Fetch plugins from PRD via REST API
    $result = pt_fetch_via_rest_api($api_settings);

    if (is_wp_error($result)) {
        wp_send_json_error([
            'message' => $result->get_error_message(),
            'debug_info' => $result->get_error_data()
        ]);
    }

    $prd_plugins_raw = $result;

    if (!is_array($prd_plugins_raw)) {
        wp_send_json_error([
            'message' => 'Invalid response from PRD server.',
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
 * AJAX handler for installing a plugin from PRD
 */
function pt_ajax_install_from_prd() {
    check_ajax_referer('pt_install_plugin', 'nonce');
    if (!current_user_can('install_plugins')) {
        wp_send_json_error(['message' => 'Unauthorized'], 403);
    }

    $slug = sanitize_text_field($_POST['slug'] ?? '');
    if (empty($slug)) {
        wp_send_json_error(['message' => 'Plugin slug is required.']);
    }

    include_once ABSPATH . 'wp-admin/includes/plugin.php';
    include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    include_once ABSPATH . 'wp-admin/includes/file.php';
    include_once ABSPATH . 'wp-admin/includes/misc.php';

    $api = plugins_api('plugin_information', ['slug' => $slug]);
    if (is_wp_error($api)) {
        wp_send_json_error(['message' => 'Could not find plugin in WordPress.org: ' . $api->get_error_message()]);
    }

    $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());

    $install_result = $upgrader->install($api->download_link);
    if (is_wp_error($install_result)) {
        wp_send_json_error(['message' => 'Installation failed: ' . $install_result->get_error_message()]);
    }

    if (!$install_result) {
        wp_send_json_error(['message' => 'Plugin installation failed.']);
    }

    wp_send_json_success(['message' => 'Plugin installed successfully. You can activate it from the Plugins page.']);
}
