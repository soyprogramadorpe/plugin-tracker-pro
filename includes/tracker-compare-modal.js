/* Plugin Tracker Dashboard Pro v3.3.0 - Compare & Tab Logic */
document.addEventListener('DOMContentLoaded', function () {

    // ---- Tab filtering for the plugins table ----
    const tabs   = document.querySelectorAll('#pt-plugin-tabs .pt-tab');
    const ptRows = document.querySelectorAll('#pt-plugins-table tbody tr');

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            tabs.forEach(function (t) { t.classList.remove('pt-tab-active'); });
            this.classList.add('pt-tab-active');
            var filter = this.dataset.filter;
            ptRows.forEach(function (row) {
                row.style.display = (filter === 'all' || row.dataset.status === filter) ? '' : 'none';
            });
        });
    });

    // Default: show only Active plugins on page load
    var defaultTab = document.querySelector('[data-filter="active"]');
    if (defaultTab) defaultTab.click();


    // ---- Compare with Production ----
    var compareBtn     = document.getElementById('pt-compare-btn');
    var compareSpinner = document.getElementById('pt-compare-spinner');
    var compareResults = document.getElementById('pt-compare-results');

    if (!compareBtn) return;

    compareBtn.addEventListener('click', function () {
        console.log('[Plugin Tracker] Starting Production comparison...');
        compareBtn.disabled = true;
        compareSpinner.style.visibility = 'visible';
        compareResults.innerHTML = '';

        var data = new URLSearchParams({
            action: 'pt_compare_prd',
            nonce:  ptAjax.nonce,
        });

        console.log('[Plugin Tracker] Sending AJAX request to:', ptAjax.ajaxurl);

        fetch(ptAjax.ajaxurl, {
            method:  'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body:    data.toString(),
        })
        .then(function (r) {
            console.log('[Plugin Tracker] Response status:', r.status, r.statusText);
            return r.json();
        })
        .then(function (response) {
            console.log('[Plugin Tracker] Response data:', response);
            compareSpinner.style.visibility = 'hidden';
            compareBtn.disabled = false;
            if (!response.success) {
                console.error('[Plugin Tracker] Error:', response.data);
                var errorMsg = response.data.message || 'Unknown error';
                if (response.data.debug_info) {
                    console.group('[Plugin Tracker] Debug Information');
                    var debug = response.data.debug_info;
                    for (var key in debug) {
                        if (debug.hasOwnProperty(key)) {
                            console.log(key + ':', debug[key]);
                        }
                    }
                    console.groupEnd();
                    
                    // Add detailed error information to the UI
                    if (debug.error === 'proc_open is disabled in php.ini') {
                        errorMsg += '\n\n⚠️ CRITICAL: proc_open() is disabled on your server. This is required for SSH connections. Contact your hosting provider to enable it.';
                    } else if (debug.error === 'SSH binary not found') {
                        errorMsg = '❌ SSH Not Available on This Server\n\n';
                        errorMsg += 'The SSH client is not installed or accessible from PHP on this staging server.\n\n';
                        errorMsg += '📋 Possible Solutions:\n';
                        errorMsg += '1. Contact your hosting provider (Pressable) to enable SSH client access\n';
                        errorMsg += '2. Ask them to install the PHP ssh2 extension\n';
                        errorMsg += '3. Use a different staging environment that supports SSH\n\n';
                        errorMsg += '💡 Note: Many managed hosting providers restrict SSH client access from PHP for security reasons.';
                        
                        if (debug.paths_checked) {
                            console.log('Paths checked for SSH:', debug.paths_checked);
                        }
                    } else if (debug.php_error && debug.php_error !== 'No PHP error captured') {
                        errorMsg += '\n\nPHP Error: ' + debug.php_error;
                    }
                }
                compareResults.innerHTML = ptErrorBox(errorMsg);
                return;
            }
            console.log('[Plugin Tracker] Comparison successful, rendering results');
            renderCompareResults(response.data);
        })
        .catch(function (err) {
            console.error('[Plugin Tracker] Request failed:', err);
            compareSpinner.style.visibility = 'hidden';
            compareBtn.disabled = false;
            compareResults.innerHTML = ptErrorBox('Request failed: ' + err.message);
        });
    });


    // ---- Render diff results ----
    function renderCompareResults(diff) {
        var wrap = document.createElement('div');
        wrap.className = 'pt-compare-results-wrap';

        var sections = [
            {
                key:     'prd_only',
                title:   'In Production but not in Staging',
                desc:    'These plugins are installed/active on production but missing from this environment.',
                columns: ['Plugin Name', 'Slug', 'Author', 'Production Version', 'Production Status'],
                render:  renderPrdOnlyRow,
            },
            {
                key:     'stg_only',
                title:   'In Staging but not in Production',
                desc:    'These plugins are installed here but not present on production.',
                columns: ['Name', 'Slug', 'Staging Version', 'Staging Status'],
                render:  renderStgOnlyRow,
            },
            {
                key:     'version_diff',
                title:   'Version Differences',
                desc:    'Same plugin installed on both environments but with different versions.',
                columns: ['Name', 'Staging Version', 'Production Version', 'Staging Status', 'Production Status'],
                render:  renderVersionDiffRow,
            },
            {
                key:     'status_diff',
                title:   'Status Differences',
                desc:    'Same version installed on both, but active/inactive status differs.',
                columns: ['Name', 'Version', 'Staging Status', 'Production Status'],
                render:  renderStatusDiffRow,
            },
        ];

        var hasAnyDiff = false;

        sections.forEach(function (section) {
            var items = diff[section.key] || [];
            var container = document.createElement('div');
            container.className = 'pt-diff-section';

            var h3 = document.createElement('h3');
            h3.textContent = section.title + ' (' + items.length + ')';
            container.appendChild(h3);

            if (items.length === 0) {
                var p = document.createElement('p');
                p.className = 'pt-diff-none';
                p.textContent = 'None';
                container.appendChild(p);
            } else {
                hasAnyDiff = true;
                var desc = document.createElement('p');
                desc.textContent = section.desc;
                container.appendChild(desc);

                var table = document.createElement('table');
                table.className = 'widefat striped pt-diff-table';

                var thead = document.createElement('thead');
                thead.innerHTML = '<tr>' + section.columns.map(function (c) {
                    return '<th>' + esc(c) + '</th>';
                }).join('') + '</tr>';
                table.appendChild(thead);

                var tbody = document.createElement('tbody');
                items.forEach(function (item) {
                    tbody.appendChild(section.render(item));
                });
                table.appendChild(tbody);
                container.appendChild(table);
            }

            wrap.appendChild(container);
        });

        if (!hasAnyDiff) {
            var msg = document.createElement('p');
            msg.className = 'pt-diff-perfect';
            msg.innerHTML = '<strong>STG and PRD are in sync.</strong> No differences found.';
            wrap.prepend(msg);
        }

        compareResults.appendChild(wrap);
    }

    function renderPrdOnlyRow(item) {
        var tr = document.createElement('tr');
        tr.innerHTML = '<td><strong>' + esc(item.name || item.slug) + '</strong></td>' +
                       '<td><code>' + esc(item.slug) + '</code></td>' +
                       '<td>' + esc(item.prd_author || 'N/A') + '</td>' +
                       '<td>' + esc(item.prd_version) + '</td>' +
                       '<td>' + statusBadge(item.prd_status) + '</td>';
        return tr;
    }

    function renderStgOnlyRow(item) {
        var tr = document.createElement('tr');
        tr.innerHTML = '<td>' + esc(item.name) + '</td>' +
                       '<td>' + esc(item.slug) + '</td>' +
                       '<td>' + esc(item.stg_version) + '</td>' +
                       '<td>' + statusBadge(item.stg_status) + '</td>';
        return tr;
    }

    function renderVersionDiffRow(item) {
        var tr = document.createElement('tr');
        tr.innerHTML = '<td>' + esc(item.name) + '</td>' +
                       '<td>' + esc(item.stg_version) + '</td>' +
                       '<td>' + esc(item.prd_version) + '</td>' +
                       '<td>' + statusBadge(item.stg_status) + '</td>' +
                       '<td>' + statusBadge(item.prd_status) + '</td>';
        return tr;
    }

    function renderStatusDiffRow(item) {
        var tr = document.createElement('tr');
        tr.innerHTML = '<td>' + esc(item.name) + '</td>' +
                       '<td>' + esc(item.version) + '</td>' +
                       '<td>' + statusBadge(item.stg_status) + '</td>' +
                       '<td>' + statusBadge(item.prd_status) + '</td>';
        return tr;
    }

    function handleInstall(e) {
        var btn  = e.currentTarget;
        var slug = btn.dataset.slug;

        if (!confirm('Install plugin "' + slug + '" from WordPress.org onto this STG server?\n\nThe plugin will be installed but NOT activated.')) {
            return;
        }

        btn.disabled    = true;
        btn.textContent = 'Installing...';

        var data = new URLSearchParams({
            action: 'pt_install_from_prd',
            nonce:  ptAjax.installNonce,
            slug:   slug,
        });

        fetch(ptAjax.ajaxurl, {
            method:  'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body:    data.toString(),
        })
        .then(function (r) { return r.json(); })
        .then(function (response) {
            if (response.success) {
                btn.textContent              = 'Installed';
                btn.style.backgroundColor   = '#46b450';
                btn.style.borderColor       = '#3a9a44';
                btn.style.color             = '#fff';
            } else {
                btn.disabled    = false;
                btn.textContent = 'Download & Install';
                alert('Install failed: ' + (response.data.message || 'Unknown error'));
            }
        })
        .catch(function (err) {
            btn.disabled    = false;
            btn.textContent = 'Download & Install';
            alert('Request failed: ' + err.message);
        });
    }

    // ---- Helpers ----
    function esc(str) {
        var d = document.createElement('div');
        d.textContent = str || '';
        return d.innerHTML;
    }

    function statusBadge(status) {
        if (status === 'active') {
            return '<span class="pt-badge pt-badge-active">Active</span>';
        }
        return '<span class="pt-badge pt-badge-inactive">Inactive</span>';
    }

    function ptErrorBox(msg) {
        return '<div class="notice notice-error inline" style="margin-top:12px"><p><strong>Error:</strong> ' +
               esc(msg) + '</p></div>';
    }

    // ---- Export CSV functionality ----
    var exportBtn = document.getElementById('pt-export-csv-btn');
    if (exportBtn) {
        exportBtn.addEventListener('click', function() {
            var fromDate = document.getElementById('pt-export-from').value;
            var toDate = document.getElementById('pt-export-to').value;
            
            exportBtn.disabled = true;
            exportBtn.textContent = '⏳ Generating...';
            
            var data = new URLSearchParams({
                action: 'pt_export_csv',
                nonce: ptAjax.exportNonce,
                from_date: fromDate,
                to_date: toDate
            });
            
            fetch(ptAjax.ajaxurl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: data.toString()
            })
            .then(function(r) { return r.json(); })
            .then(function(response) {
                exportBtn.disabled = false;
                exportBtn.textContent = '📥 Export to CSV';
                
                if (!response.success) {
                    alert('Error: ' + (response.data.message || 'Failed to generate CSV'));
                    return;
                }
                
                // Download CSV file
                var blob = new Blob([response.data.csv], { type: 'text/csv;charset=utf-8;' });
                var link = document.createElement('a');
                var url = URL.createObjectURL(blob);
                link.setAttribute('href', url);
                link.setAttribute('download', response.data.filename);
                link.style.visibility = 'hidden';
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
            })
            .catch(function(err) {
                exportBtn.disabled = false;
                exportBtn.textContent = '📥 Export to CSV';
                alert('Export failed: ' + err.message);
            });
        });
    }
});
