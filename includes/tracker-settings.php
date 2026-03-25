<?php
if (!defined('ABSPATH')) exit;

/**
 * Register Settings API fields for REST API configuration.
 * This plugin is for Staging only. Production uses a simple code snippet (see prd-api-snippet.php).
 * Option key: pt_api_settings (array)
 */
add_action('admin_init', 'pt_register_api_settings');

function pt_register_api_settings() {
    register_setting(
        'pt_api_settings_group',
        'pt_api_settings',
        [
            'sanitize_callback' => 'pt_sanitize_api_settings',
            'default'           => [],
        ]
    );

    add_settings_section(
        'pt_api_main_section',
        'REST API Connection to Production Server',
        function() {
            echo '<p><strong>Configure the connection to your Production server.</strong></p>';
            echo '<p>Your Production server should have the API snippet installed (see documentation for setup instructions).</p>';
        },
        'plugin-tracker-settings'
    );

    add_settings_field('pt_api_remote_url', 'Production Server URL', 'pt_field_api_remote_url', 'plugin-tracker-settings', 'pt_api_main_section');
    add_settings_field('pt_api_token', 'API Token', 'pt_field_api_token', 'plugin-tracker-settings', 'pt_api_main_section');
}

function pt_sanitize_api_settings($input): array {
    if (!is_array($input)) $input = [];
    
    $output = [];
    $output['remote_url'] = esc_url_raw($input['remote_url'] ?? '');
    $output['api_token'] = sanitize_text_field($input['api_token'] ?? '');
    
    return $output;
}

function pt_field_api_remote_url() {
    $s = pt_get_option('pt_api_settings', []);
    printf(
        '<input type="url" name="pt_api_settings[remote_url]" value="%s" class="large-text" placeholder="https://your-production-site.com">',
        esc_attr($s['remote_url'] ?? '')
    );
    echo '<p class="description">Full URL of your Production server (e.g., <code>https://qzar.com</code>). Do not include trailing slash.</p>';
}

function pt_field_api_token() {
    $s = pt_get_option('pt_api_settings', []);
    printf(
        '<input type="text" name="pt_api_settings[api_token]" value="%s" class="large-text" placeholder="Enter token from Production server">',
        esc_attr($s['api_token'] ?? '')
    );
    echo '<p class="description">The API token generated on your Production server (you will get this from the snippet on Production).</p>';
}

function pt_render_settings_page() {
    $required_cap = is_multisite() ? 'manage_network_options' : 'manage_options';
    if (!current_user_can($required_cap)) {
        wp_die(__('You do not have sufficient permissions.'));
    }
    
    // Handle form submission for multisite (network admin doesn't use options.php)
    if (is_multisite() && isset($_POST['pt_save_settings']) && check_admin_referer('pt_api_settings_nonce')) {
        $settings = pt_sanitize_api_settings($_POST['pt_api_settings'] ?? []);
        pt_update_option('pt_api_settings', $settings);
        echo '<div class="notice notice-success"><p>Settings saved successfully!</p></div>';
    }
    
    $form_action = is_multisite() ? '' : 'options.php';
    
    ?>
    <div class="wrap">
        <h1>Plugin Tracker &mdash; API Settings</h1>
        
        <?php if (is_multisite()): ?>
            <div style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin: 20px 0;">
                <p><strong>🌐 Multisite Mode:</strong> This dashboard tracks plugins at the network level (where updates actually happen).</p>
            </div>
        <?php endif; ?>
        
        <div style="background: #e7f5fe; border-left: 4px solid #0073aa; padding: 15px; margin: 20px 0;">
            <h3 style="margin-top: 0;">📘 Setup Instructions</h3>
            <ol style="margin-left: 20px;">
                <li><strong>On your Production server:</strong> Add the API snippet code to theme's functions.php or use Code Snippets plugin</li>
                <li><strong>Generate token on Production:</strong> The snippet will show a token in WordPress admin</li>
                <li><strong>On this Staging server:</strong> Enter the Production URL and token below</li>
                <li><strong>Test:</strong> Click "Compare with Production" from the dashboard</li>
            </ol>
            <p><strong>📄 Find the API snippet code in:</strong> <code>prd-api-snippet.php</code> (in the plugin folder)</p>
        </div>
        
        <form method="post" action="<?php echo esc_attr($form_action); ?>">
            <?php
            if (is_multisite()) {
                wp_nonce_field('pt_api_settings_nonce');
            } else {
                settings_fields('pt_api_settings_group');
            }
            do_settings_sections('plugin-tracker-settings');
            ?>
            <input type="hidden" name="pt_save_settings" value="1">
            <?php submit_button('Save API Settings'); ?>
        </form>
        
        <hr style="margin: 40px 0;">
        
        <div class="pt-settings-notice">
            <h3>🔒 Security Information</h3>
            <p><strong>REST API Endpoint:</strong> Read-only (GET only) - No write operations possible</p>
            <p><strong>Authentication:</strong> Bearer Token required</p>
            <p><strong>Data Transmitted:</strong> Only plugin names, versions, and active/inactive status</p>
            <p><strong>Safe for Production:</strong> The API snippet on PRD is completely safe - it only reads plugin information, never modifies anything.</p>
        </div>
    </div>
    <?php
}

/**
 * Render PRD-only settings page (minimal - just API token generation)
 * This is displayed when plugin detects it's running in PRD mode
 */
function pt_render_prd_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die(__('You do not have sufficient permissions.'));
    }
    
    ?>
    <div class="wrap">
        <h1>Plugin Tracker &mdash; PRD Mode</h1>
        
        <div class="notice notice-info" style="padding: 15px;">
            <h3 style="margin-top: 0;">🔵 Production Server Mode</h3>
            <p><strong>This server is configured as PRD (Production).</strong></p>
            <p>The plugin is running in minimal mode: Only the REST API endpoint is active for remote queries from STG.</p>
            <p>The full dashboard is disabled on PRD for security and performance.</p>
        </div>
        
        <h2>API Token Configuration</h2>
        <p>Generate an API token below and share it with your <strong>Staging (STG)</strong> server.</p>
        <p>Your STG server will use this token to securely query the plugin list from this PRD server.</p>
        
        <form method="post" action="options.php">
            <?php
            settings_fields('pt_api_settings_group');
            ?>
            <table class="form-table">
                <tr>
                    <th scope="row">Your API Token</th>
                    <td>
                        <?php pt_field_api_secret_token(); ?>
                    </td>
                </tr>
            </table>
        </form>
        
        <hr style="margin: 40px 0;">
        
        <h3>Security Information</h3>
        <div class="pt-settings-notice">
            <p><strong>REST API Endpoint Status:</strong> ✅ Active at <code><?php echo esc_url(rest_url('plugin-tracker/v1/plugins')); ?></code></p>
            <p><strong>Access:</strong> Read-only (GET only) - No write operations possible</p>
            <p><strong>Authentication:</strong> Bearer Token required</p>
            <p><strong>Dashboard:</strong> Disabled in PRD mode</p>
        </div>
        
        <h3>How to Use</h3>
        <ol>
            <li><strong>Generate token:</strong> Click "Generate API Token" above (if not already generated)</li>
            <li><strong>Copy token:</strong> Copy the token that appears</li>
            <li><strong>Configure STG:</strong> On your STG server, go to Plugin Tracker → Settings</li>
            <li><strong>Paste token:</strong> Enter this PRD URL (<code><?php echo esc_url(home_url()); ?></code>) and paste the token</li>
            <li><strong>Test:</strong> On STG, click "Compare with PRD" to verify it works</li>
        </ol>
        
        <hr style="margin: 40px 0;">
        
        <div class="notice notice-warning" style="padding: 15px;">
            <h3 style="margin-top: 0;">💡 Want to use the full dashboard on this server?</h3>
            <p>If you need to use the tracking dashboard on this server (to track plugin history or compare with another server), you can switch modes:</p>
            <ol>
                <li>Go to Plugin Tracker settings</li>
                <li>Remove the API token (leave it empty) and save</li>
                <li>Configure the "PRD Server URL" field to point to a different server</li>
                <li>The plugin will automatically switch to STG mode and show the full dashboard</li>
            </ol>
            <p><strong>Note:</strong> This would convert this server to STG mode, making it query another PRD server.</p>
        </div>
    </div>
    <?php
}

/**
 * Sanitize callback — security-critical function.
 * Validates/sanitizes all fields.
 * Password: if blank, keeps existing encrypted value; if provided, encrypts it.
 * Plaintext password is NEVER stored.
 */
function pt_sanitize_ssh_settings($input): array {
    if (!is_array($input)) $input = [];
    $existing = get_option('pt_ssh_settings', []);

    $output = [];
    $output['host']           = sanitize_text_field($input['host'] ?? '');
    $output['port']           = absint($input['port'] ?? 22);
    if ($output['port'] < 1 || $output['port'] > 65535) $output['port'] = 22;
    $output['user']           = sanitize_text_field($input['user'] ?? '');
    $output['key_path']       = sanitize_text_field($input['key_path'] ?? '');
    $output['remote_wp_path'] = sanitize_text_field($input['remote_wp_path'] ?? '/var/www/html');

    // Password: handle both visible and hidden password field cases
    // When password exists and user doesn't click "Change Password", the field won't be in the POST
    $submitted_password = $input['password_plain'] ?? '';
    if ($submitted_password === '') {
        // User left it blank OR field was hidden — preserve existing encrypted value
        $output['password_enc'] = $existing['password_enc'] ?? '';
    } else {
        // User typed a new password — encrypt and store
        $encrypted = pt_encrypt_value($submitted_password);
        if ($encrypted === false) {
            add_settings_error('pt_ssh_settings', 'encrypt_fail', 'Password encryption failed. The previous password was kept.', 'error');
            $output['password_enc'] = $existing['password_enc'] ?? '';
        } else {
            $output['password_enc'] = $encrypted;
        }
    }

    return $output;
}

// ---- Field renderer functions ----

function pt_field_ssh_host() {
    $s = pt_get_ssh_settings();
    printf(
        '<input type="text" name="pt_ssh_settings[host]" value="%s" class="regular-text" placeholder="e.g. prd.example.com">',
        esc_attr($s['host'])
    );
}

function pt_field_ssh_port() {
    $s = pt_get_ssh_settings();
    printf(
        '<input type="number" name="pt_ssh_settings[port]" value="%s" class="small-text" min="1" max="65535">',
        esc_attr($s['port'])
    );
}

function pt_field_ssh_user() {
    $s = pt_get_ssh_settings();
    printf(
        '<input type="text" name="pt_ssh_settings[user]" value="%s" class="regular-text" placeholder="e.g. deploy">',
        esc_attr($s['user'])
    );
}

function pt_field_ssh_password() {
    $s            = pt_get_ssh_settings();
    $has_password = !empty($s['password_enc']);
    // CRITICAL: type is always "password", value is always empty string.
    // The existing encrypted password is never sent to the browser or page source.
    if ($has_password) {
        // Show a visual indicator that a password is stored (uneditable)
        echo '<input type="text" value="••••••••" class="regular-text" disabled style="background:#f0f0f1;color:#787c82;">';
        echo ' <button type="button" id="pt-change-pass-btn" class="button" onclick="document.getElementById(\'pt-pass-field\').style.display=\'block\'; this.style.display=\'none\'">Change Password</button>';
        echo '<div id="pt-pass-field" style="display:none;margin-top:8px;">';
        echo '<input type="password" name="pt_ssh_settings[password_plain]" value="" class="regular-text" placeholder="Enter new password" autocomplete="new-password">';
        echo '<p class="description">Leave blank to keep the existing password, or enter a new one to replace it.</p>';
        echo '</div>';
    } else {
        echo '<input type="password" name="pt_ssh_settings[password_plain]" value="" class="regular-text" placeholder="Enter password" autocomplete="new-password">';
        echo '<p class="description">No password stored. Leave blank if using SSH key authentication.</p>';
    }
}

function pt_field_ssh_key_path() {
    $s = pt_get_ssh_settings();
    $is_windows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    $placeholder = $is_windows ? 'C:\\Users\\username\\.ssh\\id_rsa' : '/home/user/.ssh/id_rsa';
    printf(
        '<input type="text" name="pt_ssh_settings[key_path]" value="%s" class="large-text" placeholder="%s">',
        esc_attr($s['key_path']),
        esc_attr($placeholder)
    );
    if ($is_windows) {
        echo '<p class="description">Absolute path to your private SSH key on this Windows server (e.g., <code>C:\\Users\\username\\.ssh\\id_rsa</code>). Leave blank to use password auth.</p>';
    } else {
        echo '<p class="description">Absolute path to the private SSH key on this server. Leave blank to use password auth.</p>';
    }
}

function pt_field_remote_wp_path() {
    $s = pt_get_ssh_settings();
    printf(
        '<input type="text" name="pt_ssh_settings[remote_wp_path]" value="%s" class="large-text" placeholder="/var/www/html">',
        esc_attr($s['remote_wp_path'])
    );
    echo '<p class="description">Absolute path to the WordPress root on the PRD server (used for WP-CLI commands).</p>';
}
