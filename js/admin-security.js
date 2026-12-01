/* Security Logs — Admin Dashboard */

let secCurrentPage = 1;

async function loadSecurityLogs() {
    try {
        const [summary, blocked] = await Promise.all([
            fetch('api/security-logs.php?action=summary&days=7').then(r => r.json()),
            fetch('api/security-logs.php?action=blocked&days=7').then(r => r.json())
        ]);

        document.getElementById('secTotal').textContent = summary.total || 0;
        document.getElementById('secBlocked').textContent = summary.blocked || 0;
        document.getElementById('secUniqueIps').textContent = summary.uniqueIps || 0;

        const failedLogins = (summary.breakdown || [])
            .filter(r => r.event_type === 'login_failed')
            .reduce((s, r) => s + parseInt(r.cnt), 0);
        document.getElementById('secFailedLogins').textContent = failedLogins;

        renderBlockedIps(blocked.ips || []);
    } catch (e) {
        console.error('Security logs load error:', e);
    }

    secCurrentPage = 1;
    loadSecurityLogList();
}

function renderBlockedIps(ips) {
    const el = document.getElementById('secBlockedIps');
    if (!ips.length) { el.innerHTML = '<p style="color:var(--text-muted);">No blocked IPs in the last 7 days.</p>'; return; }

    el.innerHTML = '<div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:.75rem;">' +
        ips.slice(0, 12).map(ip => `
            <div style="background:var(--surface); border:1px solid var(--border); border-radius:12px; padding:.85rem 1rem; display:flex; justify-content:space-between; align-items:center;">
                <div>
                    <strong style="font-family:monospace; font-size:.9rem;">${esc(ip.ip)}</strong>
                    <div style="font-size:.75rem; color:var(--text-muted); margin-top:.2rem;">${esc(ip.event_types)}</div>
                </div>
                <div style="text-align:right;">
                    <span style="background:rgba(239,68,68,.15); color:#ef4444; padding:.2rem .6rem; border-radius:999px; font-size:.75rem; font-weight:600;">${ip.blocked_count} blocked</span>
                    <div style="font-size:.7rem; color:var(--text-muted); margin-top:.2rem;">Last: ${timeAgo(ip.last_seen)}</div>
                </div>
            </div>
        `).join('') + '</div>';
}

async function loadSecurityLogList() {
    const type = document.getElementById('secFilterType').value;
    const severity = document.getElementById('secFilterSeverity').value;
    let url = `api/security-logs.php?action=list&page=${secCurrentPage}&limit=30`;
    if (type) url += `&type=${encodeURIComponent(type)}`;
    if (severity) url += `&severity=${encodeURIComponent(severity)}`;

    try {
        const data = await fetch(url).then(r => r.json());
        renderSecurityLogs(data.logs || []);
        renderSecPagination(data.page, data.pages, data.total);
    } catch (e) {
        document.getElementById('secLogsBody').innerHTML =
            '<tr><td colspan="6" style="text-align:center; padding:2rem; color:#ef4444;">Failed to load logs</td></tr>';
    }
}

function renderSecurityLogs(logs) {
    const tbody = document.getElementById('secLogsBody');
    if (!logs.length) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:2rem; color:var(--text-muted);">No security events found.</td></tr>';
        return;
    }

    tbody.innerHTML = logs.map(log => {
        const sevColor = { critical: '#ef4444', high: '#f97316', medium: '#eab308', low: '#22c55e' }[log.severity] || '#888';
        const typeIcon = {
            login_failed: 'fa-sign-in-alt', login_success: 'fa-check-circle',
            brute_force: 'fa-skull-crossbones', sqli_attempt: 'fa-database',
            xss_attempt: 'fa-code', traversal_attempt: 'fa-folder-open',
            scanner_probe: 'fa-search', overflow_attempt: 'fa-expand-arrows-alt'
        }[log.event_type] || 'fa-exclamation';

        return `<tr>
            <td style="white-space:nowrap; font-size:.82rem;">${formatDate(log.created_at)}</td>
            <td><i class="fas ${typeIcon}" style="color:${sevColor}; margin-right:.4rem;"></i>${esc(log.event_type.replace(/_/g, ' '))}</td>
            <td><span style="display:inline-block; padding:.15rem .5rem; border-radius:999px; font-size:.72rem; font-weight:600; background:${sevColor}22; color:${sevColor};">${log.severity}</span></td>
            <td style="font-family:monospace; font-size:.82rem;">${esc(log.ip)}</td>
            <td style="max-width:300px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:.82rem;" title="${esc(log.detail || '')}">${esc((log.detail || '').substring(0, 100))}</td>
            <td>${log.blocked == 1 ? '<i class="fas fa-ban" style="color:#ef4444;" title="Blocked"></i>' : ''}</td>
        </tr>`;
    }).join('');
}

function renderSecPagination(page, pages, total) {
    const el = document.getElementById('secPagination');
    if (pages <= 1) { el.innerHTML = ''; return; }

    let html = `<span style="color:var(--text-muted); font-size:.82rem; margin-right:.5rem;">${total} events</span>`;
    if (page > 1) html += `<button class="btn btn-secondary" style="padding:.3rem .7rem; font-size:.8rem;" onclick="secCurrentPage=${page-1}; loadSecurityLogList()">← Prev</button>`;
    html += `<span style="padding:.3rem .5rem; font-size:.85rem;">Page ${page} of ${pages}</span>`;
    if (page < pages) html += `<button class="btn btn-secondary" style="padding:.3rem .7rem; font-size:.8rem;" onclick="secCurrentPage=${page+1}; loadSecurityLogList()">Next →</button>`;
    el.innerHTML = html;
}

function esc(s) {
    if (typeof s !== 'string') return '';
    const d = document.createElement('div');
    d.textContent = s;
    return d.innerHTML;
}

function formatDate(d) {
    if (!d) return '';
    const dt = new Date(d + (d.includes('T') ? '' : 'T00:00:00'));
    return dt.toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }) + ' ' +
           dt.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true });
}

function timeAgo(d) {
    if (!d) return '';
    const diff = Date.now() - new Date(d + (d.includes('T') ? '' : 'T00:00:00')).getTime();
    const mins = Math.floor(diff / 60000);
    if (mins < 60) return mins + 'm ago';
    const hrs = Math.floor(mins / 60);
    if (hrs < 24) return hrs + 'h ago';
    return Math.floor(hrs / 24) + 'd ago';
}
