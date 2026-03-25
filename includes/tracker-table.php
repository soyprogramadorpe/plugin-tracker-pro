<?php
function pt_render_plugins_table() {
    include_once(ABSPATH . 'wp-admin/includes/plugin.php');
    $all_plugins = get_plugins();
    
    // Multisite: Only track network-activated plugins
    // Single Site: Track all active plugins
    if (is_multisite()) {
        $active = array_keys(get_site_option('active_sitewide_plugins', []));
    } else {
        $active = get_option('active_plugins', []);
    }

    // Count for tab badges
    $count_active   = 0;
    $count_inactive = 0;
    foreach ($all_plugins as $path => $plugin) {
        if (in_array($path, $active)) $count_active++; else $count_inactive++;
    }
    $count_all = $count_active + $count_inactive;

    echo '<h2>Plugins</h2>';

    // Tab bar — filtering is handled in tracker-compare-modal.js
    echo '<div class="pt-tab-bar" id="pt-plugin-tabs">';
    echo '<button class="pt-tab" data-filter="active">Active <span class="pt-tab-count">' . $count_active . '</span></button>';
    echo '<button class="pt-tab" data-filter="inactive">Inactive <span class="pt-tab-count">' . $count_inactive . '</span></button>';
    echo '<button class="pt-tab" data-filter="all">All <span class="pt-tab-count">' . $count_all . '</span></button>';
    echo '</div>';

    echo '<table class="widefat striped" id="pt-plugins-table">';
    echo '<thead><tr><th>Name</th><th>Version</th><th>Status</th><th>History</th></tr></thead>';
    echo '<tbody>';

    $data = pt_get_data();
    foreach ($all_plugins as $path => $plugin) {
        $is_active   = in_array($path, $active);
        $status_val  = $is_active ? 'active' : 'inactive';
        $plugin_data = $data['plugins'][$path]['updates'] ?? [];

        echo '<tr data-status="' . $status_val . '">';
        echo '<td><strong>' . esc_html($plugin['Name']) . '</strong></td>';
        echo '<td>' . esc_html($plugin['Version']) . '</td>';
        echo '<td>' . ($is_active
            ? '<span class="pt-status-active">&#9679; Active</span>'
            : '<span class="pt-status-inactive">&#9675; Inactive</span>') . '</td>';
        echo '<td><button class="button" onclick="ptShowHistory(\'' . esc_js($plugin['Name']) . '\', ' . esc_attr(wp_json_encode($plugin_data)) . ')">View History</button></td>';
        echo '</tr>';
    }

    echo '</tbody></table>';
}

function pt_render_themes_table() {
    $active = get_option('stylesheet');
    $theme = wp_get_theme($active);
    $data = pt_get_data();
    $theme_updates = $data['themes'][$active]['updates'] ?? [];
    echo '<h2>Active Theme</h2>';
    echo '<table class="widefat striped"><thead><tr><th>Name</th><th>Version</th><th>Status</th><th>History</th></tr></thead><tbody>';
    echo '<tr><td><strong>' . esc_html($theme->get('Name')) . '</strong></td><td>' . esc_html($theme->get('Version')) . '</td><td>🟢 Active</td>';
    echo '<td><button class="button" onclick="ptShowHistory(\'' . esc_js($theme->get('Name')) . '\', ' . esc_attr(wp_json_encode($theme_updates)) . ')">View History</button></td></tr>';
    echo '</tbody></table>';
}

function pt_render_core_version() {
    $core = get_bloginfo('version');
    $data = pt_get_data();
    $core_updates = $data['core']['updates'] ?? [];
    echo '<h2>WordPress Core</h2>';
    echo '<table class="widefat striped"><thead><tr><th>Current Version</th><th>History</th></tr></thead><tbody>';
    echo '<tr><td>' . esc_html($core) . '</td>';
    echo '<td><button class="button" onclick="ptShowHistory(\'WordPress Core\', ' . esc_attr(wp_json_encode($core_updates)) . ')">View History</button></td></tr>';
    echo '</tbody></table>';
}

function pt_render_compare_section() {
    echo '<div class="pt-compare-section">';
    echo '<h2>Compare with Production</h2>';
    echo '<p>Compare plugins installed on this Staging environment with your Production server via REST API.</p>';
    echo '<button id="pt-compare-btn" class="button button-primary">Compare with Production</button>';
    echo '<span id="pt-compare-spinner" class="spinner" style="float:none;visibility:hidden;margin-left:8px;"></span>';
    echo '<div id="pt-compare-results"></div>';
    echo '</div>';
}
