<?php
if (!defined('ABSPATH')) exit;

function pt_render_export_section() {
    echo '<div class="pt-export-section" style="margin: 30px 0; padding: 20px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 5px;">';
    echo '<h2>Export History</h2>';
    echo '<p>Export plugin version history to CSV format with date range filter.</p>';
    
    echo '<div style="display: flex; gap: 15px; align-items: end; margin: 15px 0;">';
    echo '<div>';
    echo '<label for="pt-export-from" style="display: block; margin-bottom: 5px;"><strong>From Date:</strong></label>';
    echo '<input type="date" id="pt-export-from" class="regular-text" />';
    echo '</div>';
    
    echo '<div>';
    echo '<label for="pt-export-to" style="display: block; margin-bottom: 5px;"><strong>To Date:</strong></label>';
    echo '<input type="date" id="pt-export-to" class="regular-text" value="' . date('Y-m-d') . '" />';
    echo '</div>';
    
    echo '<button id="pt-export-csv-btn" class="button button-primary">📥 Export to CSV</button>';
    echo '</div>';
    
    echo '<p style="color: #666; font-size: 12px; margin: 10px 0 0 0;">
        <em>💡 Tip: Leave "From Date" empty to export all history. CSV will show plugin versions across all recorded dates.</em>
    </p>';
    
    echo '</div>';
}

add_action('wp_ajax_pt_export_csv', 'pt_ajax_export_csv');

function pt_ajax_export_csv() {
    check_ajax_referer('pt_export_csv', 'nonce');
    
    if (!current_user_can('manage_options') && !current_user_can('manage_network_options')) {
        wp_send_json_error(['message' => 'Unauthorized'], 403);
    }
    
    $from_date = isset($_POST['from_date']) ? sanitize_text_field($_POST['from_date']) : '';
    $to_date = isset($_POST['to_date']) ? sanitize_text_field($_POST['to_date']) : date('Y-m-d');
    
    $data = pt_get_data();
    
    // Use snapshot-based export if snapshots exist, otherwise fall back to legacy
    if (!empty($data['snapshots'])) {
        $csv_output = pt_export_from_snapshots($data, $from_date, $to_date);
    } else {
        $csv_output = pt_export_from_updates($data, $from_date, $to_date);
    }

    if ($csv_output === false) {
        wp_send_json_error(['message' => 'No history data found for the selected date range. Try removing the "From Date" filter to see all history.']);
    }
    
    wp_send_json_success([
        'csv' => $csv_output,
        'filename' => 'plugin-history-' . date('Y-m-d') . '.csv'
    ]);
}

/**
 * Export CSV from daily snapshots.
 * First column = baseline (all versions at that date).
 * Subsequent columns = only show versions that CHANGED vs the previous snapshot.
 * Empty cell = version did not change (stayed the same).
 */
function pt_export_from_snapshots($data, $from_date, $to_date) {
    $snapshots = $data['snapshots'];
    
    // Filter and sort dates
    $all_dates = [];
    foreach (array_keys($snapshots) as $date) {
        if (!empty($from_date) && $date < $from_date) continue;
        if (!empty($to_date) && $date > $to_date) continue;
        $all_dates[] = $date;
    }
    sort($all_dates);
    
    if (empty($all_dates)) return false;
    
    // Helper to extract plugin version from snapshot entry
    $get_plugin_ver = function($snap, $path) {
        if (!isset($snap['plugins'][$path])) return null;
        $info = $snap['plugins'][$path];
        return is_array($info) ? ($info['version'] ?? null) : $info;
    };
    
    $get_theme_ver = function($snap, $slug) {
        if (!isset($snap['themes'][$slug])) return null;
        $info = $snap['themes'][$slug];
        return is_array($info) ? ($info['version'] ?? null) : $info;
    };
    
    // Collect all unique plugin/theme names across all filtered snapshots
    $all_plugins = [];
    $all_themes = [];
    $has_core = false;

    foreach ($all_dates as $date) {
        $snap = $snapshots[$date];
        if (!empty($snap['plugins'])) {
            foreach ($snap['plugins'] as $path => $info) {
                $name = is_array($info) ? ($info['name'] ?? basename(dirname($path))) : basename(dirname($path));
                $all_plugins[$path] = $name;
            }
        }
        if (!empty($snap['themes'])) {
            foreach ($snap['themes'] as $slug => $info) {
                $name = is_array($info) ? ($info['name'] ?? $slug) : $slug;
                $all_themes[$slug] = $name;
            }
        }
        if (!empty($snap['core'])) {
            $has_core = true;
        }
    }
    
    asort($all_plugins);
    asort($all_themes);
    
    $csv = '';
    
    // Row 1: FECHA
    $csv .= 'FECHA';
    foreach ($all_dates as $date) {
        $csv .= ',' . date('d/m/Y', strtotime($date));
    }
    $csv .= "\n";
    
    // Row 2: ENCARGADO
    $csv .= 'ENCARGADO';
    foreach ($all_dates as $date) {
        $user = strtoupper($snapshots[$date]['user'] ?? 'Unknown');
        $csv .= ',' . $user;
    }
    $csv .= "\n";
    
    // Row 3: PLUGINS header
    $csv .= 'PLUGINS';
    foreach ($all_dates as $date) { $csv .= ','; }
    $csv .= "\n";
    
    // Plugin rows: first date = baseline, subsequent = only if changed
    foreach ($all_plugins as $path => $name) {
        $csv .= '"' . str_replace('"', '""', $name) . '"';
        $prev_version = null;
        foreach ($all_dates as $i => $date) {
            $snap = $snapshots[$date];
            $version = $get_plugin_ver($snap, $path);
            
            if ($i === 0) {
                // First column: always show version (baseline)
                $csv .= ',' . ($version ?? '');
            } else {
                // Subsequent columns: only show if version changed
                if ($version !== null && $version !== $prev_version) {
                    $csv .= ',' . $version;
                } else {
                    $csv .= ',';
                }
            }
            if ($version !== null) $prev_version = $version;
        }
        $csv .= "\n";
    }
    
    // CORE section
    if ($has_core) {
        $csv .= 'CORE';
        foreach ($all_dates as $date) { $csv .= ','; }
        $csv .= "\n";
        
        $csv .= 'WordPress';
        $prev_core = null;
        foreach ($all_dates as $i => $date) {
            $core_ver = $snapshots[$date]['core'] ?? null;
            if ($i === 0) {
                $csv .= ',' . ($core_ver ?? '');
            } else {
                if ($core_ver !== null && $core_ver !== $prev_core) {
                    $csv .= ',' . $core_ver;
                } else {
                    $csv .= ',';
                }
            }
            if ($core_ver !== null) $prev_core = $core_ver;
        }
        $csv .= "\n";
    }
    
    // THEMES section
    if (!empty($all_themes)) {
        $csv .= 'THEMES';
        foreach ($all_dates as $date) { $csv .= ','; }
        $csv .= "\n";
        
        foreach ($all_themes as $slug => $name) {
            $csv .= '"' . str_replace('"', '""', $name) . '"';
            $prev_version = null;
            foreach ($all_dates as $i => $date) {
                $snap = $snapshots[$date];
                $version = $get_theme_ver($snap, $slug);
                
                if ($i === 0) {
                    $csv .= ',' . ($version ?? '');
                } else {
                    if ($version !== null && $version !== $prev_version) {
                        $csv .= ',' . $version;
                    } else {
                        $csv .= ',';
                    }
                }
                if ($version !== null) $prev_version = $version;
            }
            $csv .= "\n";
        }
    }
    
    return $csv;
}

/**
 * Legacy export from updates array (backward compatibility).
 * Only shows plugins/themes/core that had version changes.
 */
function pt_export_from_updates($data, $from_date, $to_date) {
    $all_dates = [];
    $all_items = [];
    
    // Process PLUGINS
    foreach ($data['plugins'] as $plugin_path => $plugin_info) {
        $plugin_name = $plugin_info['name'] ?? basename(dirname($plugin_path));
        $updates = $plugin_info['updates'] ?? [];
        
        if (empty($updates)) continue;
        
        foreach ($updates as $update) {
            $date_only = substr($update['date'], 0, 10);
            if (!empty($from_date) && $date_only < $from_date) continue;
            if (!empty($to_date) && $date_only > $to_date) continue;
            
            if (!in_array($date_only, $all_dates)) $all_dates[] = $date_only;
            
            if (!isset($all_items[$plugin_name])) {
                $all_items[$plugin_name] = ['type' => 'plugin', 'versions' => []];
            }
            $all_items[$plugin_name]['versions'][$date_only] = [
                'version' => $update['new_version'] ?? $update['version'],
                'user' => $update['user'] ?? 'Unknown'
            ];
        }
    }
    
    // Process CORE
    if (!empty($data['core']['updates'])) {
        foreach ($data['core']['updates'] as $update) {
            $date_only = substr($update['date'], 0, 10);
            if (!empty($from_date) && $date_only < $from_date) continue;
            if (!empty($to_date) && $date_only > $to_date) continue;
            
            if (!in_array($date_only, $all_dates)) $all_dates[] = $date_only;
            
            if (!isset($all_items['WordPress'])) {
                $all_items['WordPress'] = ['type' => 'core', 'versions' => []];
            }
            $all_items['WordPress']['versions'][$date_only] = [
                'version' => $update['new_version'] ?? $update['version'],
                'user' => $update['user'] ?? 'Unknown'
            ];
        }
    }
    
    // Process THEMES
    foreach ($data['themes'] as $theme_slug => $theme_info) {
        $theme_name = $theme_info['name'] ?? $theme_slug;
        $updates = $theme_info['updates'] ?? [];
        
        if (empty($updates)) continue;
        
        foreach ($updates as $update) {
            $date_only = substr($update['date'], 0, 10);
            if (!empty($from_date) && $date_only < $from_date) continue;
            if (!empty($to_date) && $date_only > $to_date) continue;
            
            if (!in_array($date_only, $all_dates)) $all_dates[] = $date_only;
            
            if (!isset($all_items[$theme_name])) {
                $all_items[$theme_name] = ['type' => 'theme', 'versions' => []];
            }
            $all_items[$theme_name]['versions'][$date_only] = [
                'version' => $update['new_version'] ?? $update['version'],
                'user' => $update['user'] ?? 'Unknown'
            ];
        }
    }
    
    sort($all_dates);
    if (empty($all_dates)) return false;
    
    $csv = '';
    
    // FECHA
    $csv .= 'FECHA';
    foreach ($all_dates as $date) {
        $csv .= ',' . date('d/m/Y', strtotime($date));
    }
    $csv .= "\n";
    
    // ENCARGADO
    $csv .= 'ENCARGADO';
    foreach ($all_dates as $date) {
        $user = 'Unknown';
        foreach ($all_items as $item) {
            if (isset($item['versions'][$date])) {
                $user = strtoupper($item['versions'][$date]['user']);
                break;
            }
        }
        $csv .= ',' . $user;
    }
    $csv .= "\n";
    
    // PLUGINS header
    $csv .= 'PLUGINS';
    foreach ($all_dates as $date) { $csv .= ','; }
    $csv .= "\n";
    
    // Plugin rows
    foreach ($all_items as $item_name => $item_data) {
        if ($item_data['type'] !== 'plugin') continue;
        $csv .= '"' . $item_name . '"';
        foreach ($all_dates as $date) {
            $csv .= isset($item_data['versions'][$date])
                ? ',' . $item_data['versions'][$date]['version']
                : ',';
        }
        $csv .= "\n";
    }
    
    // CORE
    if (isset($all_items['WordPress'])) {
        $csv .= 'CORE';
        foreach ($all_dates as $date) { $csv .= ','; }
        $csv .= "\n";
        $csv .= 'WordPress';
        foreach ($all_dates as $date) {
            $csv .= isset($all_items['WordPress']['versions'][$date])
                ? ',' . $all_items['WordPress']['versions'][$date]['version']
                : ',';
        }
        $csv .= "\n";
    }
    
    // THEMES
    $theme_items = array_filter($all_items, fn($i) => $i['type'] === 'theme');
    if (!empty($theme_items)) {
        $csv .= 'THEMES';
        foreach ($all_dates as $date) { $csv .= ','; }
        $csv .= "\n";
        foreach ($theme_items as $theme_name => $theme_data) {
            $csv .= '"' . $theme_name . '"';
            foreach ($all_dates as $date) {
                $csv .= isset($theme_data['versions'][$date])
                    ? ',' . $theme_data['versions'][$date]['version']
                    : ',';
            }
            $csv .= "\n";
        }
    }
    
    return $csv;
}
