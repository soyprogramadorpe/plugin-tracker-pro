<?php
/**
 * Plugin Name: Plugin Tracker Dashboard Pro
 * Description: Secure local-only dashboard that tracks plugins, themes, and WordPress core version history.
 * Version: 3.5.0
 * Author: SoyProgramador
 * Network: true
 */

if (!defined('ABSPATH')) exit;

define('PT_PATH', plugin_dir_path(__FILE__));

// Multisite: Use network-wide uploads directory
if (is_multisite()) {
    $upload_dir = wp_upload_dir();
    define('PT_UPLOADS_DIR', $upload_dir['basedir'] . '/plugin-tracker-network');
} else {
    define('PT_UPLOADS_DIR', wp_upload_dir()['basedir'] . '/plugin-tracker');
}
define('PT_JSON_FILE', PT_UPLOADS_DIR . '/plugin-history.json');

// Load all components (this plugin is for Staging only)
require_once PT_PATH . 'includes/tracker-utils.php';
require_once PT_PATH . 'includes/tracker-table.php';
require_once PT_PATH . 'includes/tracker-settings.php';
require_once PT_PATH . 'includes/tracker-api.php';
require_once PT_PATH . 'includes/tracker-export.php';

add_action('admin_enqueue_scripts', function($hook) {
    // Only load on Plugin Tracker admin pages
    if (strpos($hook, 'plugin-tracker') === false) return;

    wp_enqueue_style('pt-style', plugins_url('assets/style.css', __FILE__), [], '3.5.0');
    wp_enqueue_script('pt-modal', plugins_url('includes/tracker-history-modal.js', __FILE__), [], '3.5.0', true);
    wp_enqueue_script('pt-compare', plugins_url('includes/tracker-compare-modal.js', __FILE__), [], '3.5.0', true);

    // Pass AJAX URL and nonces to the compare JS
    wp_localize_script('pt-compare', 'ptAjax', [
        'ajaxurl'      => admin_url('admin-ajax.php'),
        'nonce'        => wp_create_nonce('pt_api_compare'),
        'installNonce' => wp_create_nonce('pt_install_plugin'),
        'exportNonce'  => wp_create_nonce('pt_export_csv'),
    ]);
});

// Multisite: Add menu to Network Admin, Single Site: Add to regular admin
if (is_multisite()) {
    add_action('network_admin_menu', function() {
        add_menu_page(
            'Plugin Tracker',
            'Plugin Tracker',
            'manage_network_options',
            'plugin-tracker',
            'pt_render_dashboard',
            'dashicons-clipboard',
            65
        );
        add_submenu_page(
            'plugin-tracker',
            'API Settings',
            'Settings',
            'manage_network_options',
            'plugin-tracker-settings',
            'pt_render_settings_page'
        );
    });
} else {
    add_action('admin_menu', function() {
        add_menu_page(
            'Plugin Tracker',
            'Plugin Tracker',
            'manage_options',
            'plugin-tracker',
            'pt_render_dashboard',
            'dashicons-clipboard',
            65
        );
        add_submenu_page(
            'plugin-tracker',
            'API Settings',
            'Settings',
            'manage_options',
            'plugin-tracker-settings',
            'pt_render_settings_page'
        );
    });
}

// AJAX handlers
add_action('wp_ajax_pt_compare_prd', 'pt_ajax_compare_prd');
add_action('wp_ajax_pt_install_from_prd', 'pt_ajax_install_from_prd');

function pt_render_dashboard() {
    echo '<div class="wrap">';
    echo '<h1>Plugin Tracker Dashboard</h1>';
    echo '<p>This dashboard shows the local version history of all installed plugins, the active theme, and WordPress core.</p>';
    echo '<hr>';
    pt_auto_scan_versions();
    pt_render_plugins_table();
    pt_render_compare_section();
    pt_render_export_section();
    pt_render_themes_table();
    pt_render_core_version();
    echo '</div>';
}
