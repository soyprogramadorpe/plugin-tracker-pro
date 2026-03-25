<?php
/**
 * Plugin Tracker API - Production Server Code
 * 
 * Installation Options:
 * 
 * OPTION A - Theme functions.php (RECOMMENDED for Multisite):
 *   - Copy this entire file content
 *   - Paste at the END of your theme's functions.php
 *   - Applies automatically to all sites in the network
 *   - See MULTISITE-SETUP.md for detailed instructions
 * 
 * OPTION B - Code Snippets Plugin (Single Site or if you prefer):
 *   - Install "Code Snippets" plugin from WordPress.org
 *   - Create new snippet and paste this code
 *   - Activate the snippet
 *   - See README.md for instructions
 * 
 * Compatible with: WordPress Single Site and Multisite
 */

if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    register_rest_route('plugin-tracker/v1', '/plugins', [
        'methods'             => 'GET',
        'callback'            => 'pt_prd_api_get_plugins',
        'permission_callback' => 'pt_prd_api_verify_auth',
    ]);
});

function pt_prd_api_verify_auth($request) {
    $stored_token = is_multisite() ? get_site_option('pt_prd_api_token', '') : get_option('pt_prd_api_token', '');
    if (empty($stored_token)) return false;
    
    $auth_header = $request->get_header('authorization');
    if (empty($auth_header)) return false;
    
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth_header, $matches)) return false;
    
    return hash_equals($stored_token, $matches[1]);
}

function pt_prd_api_get_plugins($request) {
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    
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
        if ($slug === '.') $slug = basename($path, '.php');
        
        $is_active = in_array($path, $active_plugins);
        
        $plugins_list[] = [
            'name'    => $slug,
            'status'  => $is_active ? 'active' : 'inactive',
            'version' => $plugin_data['Version'],
            'title'   => $plugin_data['Name'],
            'author'  => $plugin_data['Author'] ?? '',
        ];
    }
    
    return new WP_REST_Response([
        'success'    => true,
        'plugins'    => $plugins_list,
        'server'     => $_SERVER['HTTP_HOST'] ?? 'unknown',
        'wp_version' => get_bloginfo('version'),
        'multisite'  => is_multisite(),
    ], 200);
}

// Multisite: Add page in Network Admin, Single Site: Add in regular Settings
if (is_multisite()) {
    add_action('network_admin_menu', function() {
        add_submenu_page(
            'settings.php',
            'Plugin Tracker API',
            'Plugin Tracker API',
            'manage_network_options',
            'plugin-tracker-prd-api',
            'pt_prd_render_api_page'
        );
    });
} else {
    add_action('admin_menu', function() {
        add_options_page(
            'Plugin Tracker API',
            'Plugin Tracker API',
            'manage_options',
            'plugin-tracker-prd-api',
            'pt_prd_render_api_page'
        );
    });
}

function pt_prd_render_api_page() {
    $capability = is_multisite() ? 'manage_network_options' : 'manage_options';
    if (!current_user_can($capability)) wp_die('Unauthorized');
    
    if (isset($_POST['pt_generate_token']) && check_admin_referer('pt_prd_generate_token')) {
        $new_token = bin2hex(random_bytes(32));
        is_multisite() ? update_site_option('pt_prd_api_token', $new_token) : update_option('pt_prd_api_token', $new_token);
        echo '<div class="notice notice-success"><p>✅ Token generated!</p></div>';
    }
    
    $current_token = is_multisite() ? get_site_option('pt_prd_api_token', '') : get_option('pt_prd_api_token', '');
    $endpoint_url = rest_url('plugin-tracker/v1/plugins');
    
    ?>
    <div class="wrap">
        <h1>Plugin Tracker API</h1>
        <p><strong>Endpoint:</strong> <code><?php echo esc_url($endpoint_url); ?></code></p>
        
        <?php if (!empty($current_token)): ?>
            <h3>API Token</h3>
            <textarea readonly style="width:100%;font-family:monospace;padding:10px;"><?php echo esc_html($current_token); ?></textarea>
            <p style="color:#d63638;">⚠️ Keep this token secret!</p>
        <?php endif; ?>
        
        <form method="post" action="">
            <?php wp_nonce_field('pt_prd_generate_token'); ?>
            <button type="submit" name="pt_generate_token" class="button button-primary">
                <?php echo empty($current_token) ? 'Generate Token' : 'Regenerate Token'; ?>
            </button>
        </form>
    </div>
    <?php
}
