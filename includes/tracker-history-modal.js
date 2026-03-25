function ptShowHistory(name, updates) {
    const existing = document.getElementById('ptModal');
    if (existing) existing.remove();

    const modal = document.createElement('div');
    modal.id = 'ptModal';
    modal.style.position = 'fixed';
    modal.style.top = 0;
    modal.style.left = 0;
    modal.style.width = '100%';
    modal.style.height = '100%';
    modal.style.background = 'rgba(0,0,0,0.6)';
    modal.style.zIndex = 10000;
    modal.style.display = 'flex';
    modal.style.justifyContent = 'center';
    modal.style.alignItems = 'center';

    const box = document.createElement('div');
    box.style.background = '#fff';
    box.style.padding = '20px';
    box.style.borderRadius = '10px';
    box.style.width = '500px';
    box.style.maxHeight = '70%';
    box.style.overflowY = 'auto';

    const title = document.createElement('h2');
    title.textContent = 'History for ' + name;
    box.appendChild(title);

    if (!updates || updates.length === 0) {
        const msg = document.createElement('p');
        msg.textContent = 'No updates recorded.';
        box.appendChild(msg);
    } else {
        const table = document.createElement('table');
        table.className = 'widefat striped';
        const head = document.createElement('thead');
        head.innerHTML = '<tr><th>Date</th><th>Old Version</th><th>New Version</th><th>User</th></tr>';
        table.appendChild(head);
        const body = document.createElement('tbody');
        updates.forEach(u => {
            const row = document.createElement('tr');
            const oldVer = u.old_version || '—';
            const newVer = u.new_version || u.version || '—';
            row.innerHTML = '<td>' + u.date + '</td><td>' + oldVer + '</td><td>' + newVer + '</td><td>' + u.user + '</td>';
            body.appendChild(row);
        });
        table.appendChild(body);
        box.appendChild(table);
    }

    const close = document.createElement('button');
    close.textContent = 'Close';
    close.className = 'button';
    close.onclick = () => modal.remove();
    box.appendChild(document.createElement('br'));
    box.appendChild(close);

    modal.appendChild(box);
    document.body.appendChild(modal);
}
