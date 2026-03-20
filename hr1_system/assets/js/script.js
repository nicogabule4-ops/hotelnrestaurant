// =============================================
// HR1 System - Main JavaScript
// =============================================

// Current date display
document.addEventListener('DOMContentLoaded', function () {
    const el = document.getElementById('currentDate');
    if (el) {
        const now = new Date();
        el.textContent = now.toLocaleDateString('en-US', {
            weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
        });
    }
    initTabs();
    initSearch();
});

// ---- Sidebar Toggle ----
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    sidebar && sidebar.classList.toggle('open');
}

// ---- Modal System ----
function openModal(id) {
    const modal = document.getElementById(id);
    const overlay = document.getElementById('modalOverlay');
    if (modal && overlay) {
        overlay.classList.add('show');
        modal.classList.add('show');
        document.body.style.overflow = 'hidden';
    }
}

function closeModal() {
    document.querySelectorAll('.modal.show').forEach(m => m.classList.remove('show'));
    const overlay = document.getElementById('modalOverlay');
    if (overlay) overlay.classList.remove('show');
    document.body.style.overflow = '';
}

// Close modal on Escape key
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });

// ---- Toast Notification ----
function showToast(msg, type = 'info') {
    const toast = document.getElementById('toast');
    if (!toast) return;
    toast.textContent = msg;
    toast.className = 'toast show ' + type;
    setTimeout(() => { toast.className = 'toast'; }, 3500);
}

function copyCredentials(username, password) {
    if (!navigator.clipboard) {
        showToast('Clipboard API not supported in this browser.', 'error');
        return;
    }
    const text = `Username: ${username}\nPassword: ${password}`;
    navigator.clipboard.writeText(text).then(() => {
        showToast('Credentials copied to clipboard!', 'success');
    }).catch(() => {
        showToast('Failed to copy credentials. Please copy manually.', 'error');
    });
}

function copyCredentialsForEmployee(empId) {
    const u = document.getElementById('empUsername_' + empId)?.textContent.trim() || '';
    const p = document.getElementById('empTempPass_' + empId)?.textContent.trim() || '';
    if (!u) return showToast('Unable to find username.', 'error');
    if (!p) return showToast('Unable to find password.', 'error');
    copyCredentials(u, p);
}

async function resetEmployeePassword(empId) {
    if (!confirm('Reset password to Welcome@' + new Date().getFullYear() + '? Employee will need to change it on next login.')) {
        return false;
    }

    try {
        const formData = new FormData();
        formData.append('action', 'reset_password');
        formData.append('emp_id', empId);
        formData.append('ajax', '1');

        const res = await fetch(window.location.href, {
            method: 'POST',
            body: formData
        });
        const data = await res.json();

        if (!data.success) {
            showToast(data.message || 'Unable to reset password.', 'error');
            return false;
        }

        // Update displayed password in modal
        const passEl = document.getElementById('empTempPass_' + empId);
        if (passEl) passEl.textContent = data.temp_password;

        showToast('Password reset: ' + data.temp_password, 'success');
        return false;
    } catch (err) {
        showToast('Request failed.', 'error');
        return false;
    }
}

// ---- Delete Confirm ----
function confirmDelete(url, message) {
    if (confirm(message || 'Are you sure you want to delete this record?')) {
        window.location.href = url;
    }
}

// ---- Tab System ----
function initTabs() {
    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const group = this.dataset.group || 'default';
            const target = this.dataset.tab;
            document.querySelectorAll(`.tab-btn[data-group="${group}"]`).forEach(b => b.classList.remove('active'));
            document.querySelectorAll(`.tab-pane[data-group="${group}"]`).forEach(p => p.classList.remove('active'));
            this.classList.add('active');
            const pane = document.querySelector(`.tab-pane[data-tab="${target}"][data-group="${group}"]`);
            if (pane) pane.classList.add('active');
        });
    });
}

function switchTab(tabId, group) {
    const btn = document.querySelector(`.tab-btn[data-tab="${tabId}"][data-group="${group}"]`);
    if (btn) btn.click();
}

// ---- Table Search ----
function initSearch() {
    document.querySelectorAll('.table-search').forEach(input => {
        input.addEventListener('input', function () {
            const table = document.querySelector(this.dataset.target);
            if (!table) return;
            const val = this.value.toLowerCase();
            table.querySelectorAll('tbody tr').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(val) ? '' : 'none';
            });
        });
    });
}

// ---- Score Bars Animation ----
function animateScoreBars() {
    document.querySelectorAll('.score-bar-fill').forEach(bar => {
        const width = bar.dataset.width || '0';
        bar.style.width = '0';
        setTimeout(() => { bar.style.width = width + '%'; }, 100);
    });
}

document.addEventListener('DOMContentLoaded', animateScoreBars);

// ---- Form Validation ----
function validateForm(formId) {
    const form = document.getElementById(formId);
    if (!form) return true;
    let valid = true;
    form.querySelectorAll('[required]').forEach(field => {
        field.style.borderColor = '';
        if (!field.value.trim()) {
            field.style.borderColor = '#DC2626';
            valid = false;
        }
    });
    if (!valid) showToast('Please fill in all required fields.', 'error');
    return valid;
}

// ---- Status Badge Helper ----
function statusBadge(status) {
    const map = {
        'pending':      'badge-yellow',
        'shortlisted':  'badge-blue',
        'rejected':     'badge-red',
        'for_hiring':   'badge-cyan',
        'hired':        'badge-green',
        'active':       'badge-green',
        'inactive':     'badge-gray',
        'approved':     'badge-green',
        'published':    'badge-green',
        'draft':        'badge-gray',
        'completed':    'badge-green',
        'in_progress':  'badge-blue',
        'regularization': 'badge-green',
        'termination':    'badge-red',
        'extend_probation': 'badge-yellow',
    };
    return map[status] || 'badge-gray';
}

// ---- Score color helper ----
function scoreColor(score) {
    if (score >= 8)  return 'good';
    if (score >= 6)  return 'average';
    return 'poor';
}

// ---- Print Helper ----
function printSection(id) {
    const el = document.getElementById(id);
    if (!el) return;
    const w = window.open('', '_blank');
    w.document.write(`<html><head><title>HR1 Print</title>
    <style>body{font-family:sans-serif;padding:24px}table{width:100%;border-collapse:collapse}td,th{border:1px solid #ccc;padding:8px}th{background:#E3F2FD}</style>
    </head><body>${el.innerHTML}</body></html>`);
    w.document.close();
    w.print();
}

// ---- AJAX Helper ----
async function postData(url, data) {
    const res = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data)
    });
    return res.json();
}