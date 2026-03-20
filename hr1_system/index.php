<?php
require_once 'includes/db.php';
// if visitor not logged in go to public landing page
if (!isset($_SESSION['user_id'])) {
    header('Location: landing.php');
    exit;
}
$page_title = 'Dashboard';
$db = getDB();

// helper to avoid errors when a table hasn't been created yet
function tableExists($db, $name) {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($name) . "'");
    return $r && $r->num_rows > 0;
}

$stats = [];
$stats['applicants']  = $db->query("SELECT COUNT(*) as c FROM applicants")->fetch_assoc()['c'] ?? 0;
$stats['vacancies']   = $db->query("SELECT COUNT(*) as c FROM job_vacancies WHERE status='published'")->fetch_assoc()['c'] ?? 0;

if (tableExists($db, 'jobs')) {
    $stats['jobs'] = $db->query("SELECT COUNT(*) as c FROM jobs WHERE status='published'")->fetch_assoc()['c'] ?? 0;
} else {
    $stats['jobs'] = 0;
}
if (tableExists($db, 'job_applications')) {
    $stats['applications'] = $db->query("SELECT COUNT(*) as c FROM job_applications")->fetch_assoc()['c'] ?? 0;
} else {
    $stats['applications'] = 0;
}

$stats['employees']   = $db->query("SELECT COUNT(*) as c FROM employees WHERE status='active'")->fetch_assoc()['c'] ?? 0;
$stats['onboarding']  = $db->query("SELECT COUNT(*) as c FROM onboarding_records WHERE onboarding_status='in_progress'")->fetch_assoc()['c'] ?? 0;
$stats['reviews']     = $db->query("SELECT COUNT(*) as c FROM performance_reviews WHERE review_status='ongoing'")->fetch_assoc()['c'] ?? 0;
$stats['nominations'] = $db->query("SELECT COUNT(*) as c FROM recognition_nominations WHERE review_status='pending'")->fetch_assoc()['c'] ?? 0;

$recent_apps  = $db->query("SELECT a.*, d.dept_name FROM applicants a LEFT JOIN departments d ON a.department_id=d.id ORDER BY a.created_at DESC LIMIT 5");
$recent_hires = $db->query("SELECT e.*, d.dept_name FROM employees e LEFT JOIN departments d ON e.department_id=d.id ORDER BY e.date_hired DESC LIMIT 5");

// flag if job portal tables are not present
$missingJobTables = !tableExists($db,'jobs') || !tableExists($db,'job_applications');

function statusBadgeClass($s) {
    $map = ['pending'=>'badge-yellow','shortlisted'=>'badge-blue','rejected'=>'badge-red','for_hiring'=>'badge-cyan','hired'=>'badge-green','active'=>'badge-green'];
    return $map[$s] ?? 'badge-gray';
}

require_once 'includes/header.php';
?>

<style>
/* ═══════════════════════════════════════════
   HR1 DASHBOARD — Refined Indigo Theme
   Sora Display · DM Sans Body
   ═══════════════════════════════════════════ */

@import url('https://fonts.googleapis.com/css2?family=Sora:wght@400;500;600;700;800&family=DM+Sans:ital,opsz,wght@0,9..40,300;0,9..40,400;0,9..40,500;0,9..40,600;0,9..40,700&display=swap');

:root {
  --ind-950: #0f0e2a;
  --ind-900: #1a1756;
  --ind-800: #241f7a;
  --ind-700: #312aab;
  --ind-600: #4338ca;
  --ind-500: #6366f1;
  --ind-400: #818cf8;
  --ind-300: #a5b4fc;
  --ind-200: #c7d2fe;
  --ind-100: #e0e7ff;
  --ind-50 : #eef2ff;

  --vio-600: #7c3aed;
  --vio-500: #8b5cf6;
  --vio-400: #a78bfa;
  --vio-100: #ede9fe;

  --teal-500: #14b8a6;
  --teal-100: #ccfbf1;

  --ok:    #10b981; --ok-lt:  #d1fae5;
  --warn:  #f59e0b; --warn-lt:#fef3c7;
  --err:   #ef4444; --err-lt: #fee2e2;
  --info:  #06b6d4; --info-lt:#cffafe;

  --bg:      #f0f2f9;
  --surface: #ffffff;
  --glass:   rgba(255,255,255,.72);
  --bdr:     #e2e8f0;
  --bdr2:    rgba(99,102,241,.12);

  --txt:  #1e293b;
  --txt2: #475569;
  --txt3: #94a3b8;

  --r-sm: 8px;
  --r:    12px;
  --r-md: 16px;
  --r-lg: 20px;

  --sh-sm: 0 2px 8px rgba(15,14,42,.06), 0 1px 3px rgba(15,14,42,.04);
  --sh:    0 4px 20px rgba(15,14,42,.09), 0 1px 4px rgba(15,14,42,.05);
  --sh-md: 0 8px 30px rgba(15,14,42,.12);
  --sh-lg: 0 16px 50px rgba(15,14,42,.16);
  --glow:  0 0 0 3px rgba(99,102,241,.2);

  --ease: cubic-bezier(.4,0,.2,1);
  --bounce: cubic-bezier(.34,1.56,.64,1);
  --t: .22s;
}

/* ── Base ────────────────────────────────── */
*, *::before, *::after { box-sizing: border-box; margin:0; padding:0; }
body {
  font-family: 'DM Sans', -apple-system, sans-serif;
  background: var(--bg);
  color: var(--txt);
  font-size: 14px;
  line-height: 1.6;
  -webkit-font-smoothing: antialiased;
}
a { text-decoration: none; color: inherit; }

/* ── Alert Banner ────────────────────────── */
.dash-alert {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 13px 18px;
  background: var(--err-lt);
  border-left: 3px solid var(--err);
  border-radius: var(--r-sm);
  color: #991b1b;
  font-size: 13.5px;
  font-weight: 500;
  margin-bottom: 24px;
}
.dash-alert svg { flex-shrink: 0; margin-top: 1px; }
.dash-alert code {
  background: rgba(153,27,27,.12);
  padding: 1px 6px;
  border-radius: 4px;
  font-family: monospace;
  font-size: 12px;
}

/* ── Section Heading ─────────────────────── */
.dash-section-head {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 32px 0 18px;
}
.dash-section-head h2 {
  font-family: 'Sora', sans-serif;
  font-size: 16px;
  font-weight: 700;
  color: var(--txt);
  letter-spacing: -.2px;
}
.dash-section-head .head-line {
  flex: 1;
  height: 1px;
  background: linear-gradient(90deg, var(--bdr) 0%, transparent 100%);
}
.dash-section-head .head-badge {
  font-size: 11px;
  font-weight: 600;
  color: var(--ind-600);
  background: var(--ind-50);
  padding: 3px 10px;
  border-radius: 9999px;
  border: 1px solid var(--ind-200);
}

/* ── KPI Grid ────────────────────────────── */
.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 16px;
  margin-bottom: 6px;
}

.kpi-card {
  background: var(--surface);
  border-radius: var(--r-md);
  padding: 20px 20px 18px;
  box-shadow: var(--sh-sm);
  border: 1px solid rgba(255,255,255,.9);
  display: flex;
  flex-direction: column;
  gap: 14px;
  position: relative;
  overflow: hidden;
  transition: transform var(--t) var(--ease), box-shadow var(--t) var(--ease);
  animation: kpiIn .4s var(--ease) both;
}
.kpi-card:nth-child(1) { animation-delay:.05s }
.kpi-card:nth-child(2) { animation-delay:.10s }
.kpi-card:nth-child(3) { animation-delay:.15s }
.kpi-card:nth-child(4) { animation-delay:.20s }
.kpi-card:nth-child(5) { animation-delay:.25s }
.kpi-card:nth-child(6) { animation-delay:.30s }
.kpi-card:nth-child(7) { animation-delay:.35s }
.kpi-card:nth-child(8) { animation-delay:.40s }

@keyframes kpiIn {
  from { opacity:0; transform: translateY(16px); }
  to   { opacity:1; transform: translateY(0); }
}

.kpi-card:hover {
  transform: translateY(-4px);
  box-shadow: var(--sh-md);
}

/* colored top accent */
.kpi-card::before {
  content: '';
  position: absolute;
  top: 0; left: 0; right: 0;
  height: 3px;
  border-radius: var(--r-md) var(--r-md) 0 0;
  background: linear-gradient(90deg, var(--ind-500), var(--vio-400));
  opacity: 0;
  transition: opacity var(--t) var(--ease);
}
.kpi-card:hover::before { opacity: 1; }
.kpi-card.kpi-green::before  { background: linear-gradient(90deg, var(--ok), #34d399); opacity: .6; }
.kpi-card.kpi-orange::before { background: linear-gradient(90deg, var(--warn), #fbbf24); opacity: .6; }
.kpi-card.kpi-teal::before   { background: linear-gradient(90deg, var(--teal-500), #2dd4bf); opacity: .6; }

/* decorative bg circle */
.kpi-card::after {
  content: '';
  position: absolute;
  bottom: -24px; right: -20px;
  width: 90px; height: 90px;
  border-radius: 50%;
  background: radial-gradient(circle, var(--ind-100) 0%, transparent 70%);
  opacity: .5;
  transition: opacity var(--t);
}
.kpi-card:hover::after { opacity: .9; }
.kpi-card.kpi-green::after  { background: radial-gradient(circle, var(--ok-lt) 0%, transparent 70%); }
.kpi-card.kpi-orange::after { background: radial-gradient(circle, var(--warn-lt) 0%, transparent 70%); }

.kpi-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
}
.kpi-icon {
  width: 44px; height: 44px;
  border-radius: var(--r);
  background: var(--ind-50);
  display: grid; place-items: center;
  flex-shrink: 0;
  transition: transform var(--t) var(--bounce);
}
.kpi-icon svg { width: 20px; height: 20px; stroke: var(--ind-500); }
.kpi-card:hover .kpi-icon { transform: scale(1.1) rotate(-4deg); }
.kpi-card.kpi-green  .kpi-icon { background: var(--ok-lt);  }
.kpi-card.kpi-green  .kpi-icon svg { stroke: var(--ok); }
.kpi-card.kpi-orange .kpi-icon { background: var(--warn-lt); }
.kpi-card.kpi-orange .kpi-icon svg { stroke: var(--warn); }
.kpi-card.kpi-teal   .kpi-icon { background: var(--teal-100); }
.kpi-card.kpi-teal   .kpi-icon svg { stroke: var(--teal-500); }

.kpi-trend {
  font-size: 11px;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 9999px;
}
.kpi-trend.up   { background: var(--ok-lt);   color: #065f46; }
.kpi-trend.down { background: var(--err-lt);  color: #991b1b; }
.kpi-trend.neu  { background: var(--ind-100); color: var(--ind-700); }

.kpi-val {
  font-family: 'Sora', sans-serif;
  font-size: 32px;
  font-weight: 800;
  color: var(--txt);
  letter-spacing: -1px;
  line-height: 1;
  position: relative;
  z-index: 1;
}
.kpi-label {
  font-size: 12.5px;
  color: var(--txt3);
  font-weight: 500;
  margin-top: 2px;
  position: relative;
  z-index: 1;
}

/* ── Module Cards Grid ───────────────────── */
.module-grid {
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 14px;
  margin-bottom: 4px;
}

.mod-card {
  background: var(--surface);
  border-radius: var(--r-md);
  padding: 20px 18px 18px;
  box-shadow: var(--sh-sm);
  border: 1px solid var(--bdr);
  display: flex;
  flex-direction: column;
  gap: 10px;
  transition: all var(--t) var(--ease);
  position: relative;
  overflow: hidden;
  cursor: pointer;
}
.mod-card:hover {
  transform: translateY(-4px);
  box-shadow: var(--sh-md);
  border-color: var(--ind-200);
}

/* animated left border */
.mod-card::before {
  content: '';
  position: absolute;
  left: 0; top: 0; bottom: 0;
  width: 3px;
  background: linear-gradient(180deg, var(--ind-500), var(--vio-400));
  border-radius: 0 2px 2px 0;
  transform: scaleY(0);
  transform-origin: top;
  transition: transform .3s var(--ease);
}
.mod-card:hover::before { transform: scaleY(1); }

.mod-icon {
  width: 40px; height: 40px;
  border-radius: var(--r-sm);
  background: var(--ind-50);
  display: grid; place-items: center;
  transition: all var(--t) var(--bounce);
}
.mod-icon svg { width: 18px; height: 18px; stroke: var(--ind-500); }
.mod-card:hover .mod-icon {
  background: linear-gradient(135deg, var(--ind-600), var(--vio-500));
}
.mod-card:hover .mod-icon svg { stroke: #fff; }

.mod-title {
  font-family: 'Sora', sans-serif;
  font-size: 13px;
  font-weight: 700;
  color: var(--txt);
  line-height: 1.3;
}
.mod-desc {
  font-size: 12px;
  color: var(--txt3);
  line-height: 1.5;
  flex: 1;
}
.mod-count {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 11.5px;
  font-weight: 700;
  color: var(--ind-600);
  background: var(--ind-50);
  padding: 3px 10px;
  border-radius: 9999px;
  border: 1px solid var(--ind-200);
  width: fit-content;
  transition: all var(--t) var(--ease);
}
.mod-card:hover .mod-count {
  background: var(--ind-600);
  color: #fff;
  border-color: var(--ind-600);
}

/* ── Tables Section ──────────────────────── */
.tables-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 22px;
  margin-top: 6px;
}

.dash-card {
  background: var(--surface);
  border-radius: var(--r-md);
  box-shadow: var(--sh-sm);
  border: 1px solid rgba(255,255,255,.9);
  overflow: hidden;
}

.dash-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 20px 14px;
  border-bottom: 1px solid var(--bdr);
}
.dash-card-title {
  font-family: 'Sora', sans-serif;
  font-size: 14px;
  font-weight: 700;
  color: var(--txt);
  letter-spacing: -.1px;
  display: flex;
  align-items: center;
  gap: 8px;
}
.dash-card-title .title-dot {
  width: 7px; height: 7px;
  border-radius: 50%;
  background: linear-gradient(135deg, var(--ind-500), var(--vio-400));
}

.btn-view {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  font-weight: 600;
  color: var(--ind-600);
  background: var(--ind-50);
  border: 1px solid var(--ind-200);
  padding: 5px 12px;
  border-radius: 9999px;
  transition: all var(--t) var(--ease);
  font-family: inherit;
  cursor: pointer;
  text-decoration: none;
}
.btn-view:hover {
  background: var(--ind-600);
  color: #fff;
  border-color: var(--ind-600);
  box-shadow: 0 4px 12px rgba(99,102,241,.3);
  transform: translateY(-1px);
}
.btn-view svg { width: 12px; height: 12px; }

/* Table styles */
.dash-table { width: 100%; border-collapse: separate; border-spacing: 0; }
.dash-table thead th {
  padding: 10px 16px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: .07em;
  color: var(--txt3);
  background: #f8fafc;
  border-bottom: 1px solid var(--bdr);
  text-align: left;
  white-space: nowrap;
}
.dash-table tbody tr {
  transition: background var(--t) var(--ease);
}
.dash-table tbody tr:hover { background: var(--ind-50); }
.dash-table tbody tr + tr td { border-top: 1px solid #f1f5f9; }
.dash-table td {
  padding: 11px 16px;
  font-size: 13px;
  color: var(--txt2);
  vertical-align: middle;
}
.dash-table td .name-cell {
  font-weight: 600;
  color: var(--txt);
  display: flex;
  align-items: center;
  gap: 9px;
}
.dash-table td .mini-avatar {
  width: 28px; height: 28px;
  border-radius: 50%;
  display: grid; place-items: center;
  font-size: 11px;
  font-weight: 800;
  color: #fff;
  flex-shrink: 0;
  background: linear-gradient(135deg, var(--ind-500), var(--vio-400));
}
.dash-table td .pos-text {
  font-size: 12.5px;
  color: var(--txt2);
}
.dash-table td .date-text {
  font-size: 12px;
  color: var(--txt3);
  font-weight: 500;
}

/* Badges */
.badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 9px;
  border-radius: 9999px;
  font-size: 11.5px;
  font-weight: 600;
  white-space: nowrap;
}
.badge::before {
  content: '';
  width: 5px; height: 5px;
  border-radius: 50%;
  background: currentColor;
  opacity: .65;
  flex-shrink: 0;
}
.badge-blue   { background: var(--ind-100);  color: var(--ind-700); }
.badge-green  { background: var(--ok-lt);    color: #065f46; }
.badge-yellow { background: var(--warn-lt);  color: #92400e; }
.badge-red    { background: var(--err-lt);   color: #991b1b; }
.badge-cyan   { background: var(--info-lt);  color: #155e75; }
.badge-gray   { background: #f1f5f9;         color: #64748b; }

/* Empty row */
.empty-row td {
  text-align: center;
  padding: 28px;
  color: var(--txt3);
  font-size: 13px;
}

/* ── Responsive ──────────────────────────── */
@media (max-width: 1280px) {
  .kpi-grid     { grid-template-columns: repeat(4, 1fr); }
  .module-grid  { grid-template-columns: repeat(3, 1fr); }
}
@media (max-width: 1024px) {
  .kpi-grid     { grid-template-columns: repeat(2, 1fr); }
  .tables-row   { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
  .kpi-grid     { grid-template-columns: 1fr 1fr; }
  .module-grid  { grid-template-columns: 1fr 1fr; }
  .tables-row   { grid-template-columns: 1fr; }
}
</style>

<?php if ($missingJobTables): ?>
<div class="dash-alert">
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
    <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
  </svg>
  <div>Job portal tables are not found in the database. Please run <code>database.sql</code> or execute the CREATE TABLE statements to initialize the job posting module.</div>
</div>
<?php endif; ?>



<div class="kpi-grid">

  <div class="kpi-card">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
          <circle cx="9" cy="7" r="4"/>
          <path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
        </svg>
      </div>
      <span class="kpi-trend neu">All</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['applicants'] ?></div>
      <div class="kpi-label">Total Applicants</div>
    </div>
  </div>

  <div class="kpi-card kpi-orange">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
        </svg>
      </div>
      <span class="kpi-trend up">Open</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['vacancies'] ?></div>
      <div class="kpi-label">Open Vacancies</div>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <rect x="2" y="7" width="20" height="14" rx="2"/>
          <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>
        </svg>
      </div>
      <span class="kpi-trend neu">Live</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['jobs'] ?></div>
      <div class="kpi-label">Published Jobs</div>
    </div>
  </div>

  <div class="kpi-card kpi-orange">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
          <polyline points="14 2 14 8 20 8"/>
        </svg>
      </div>
      <span class="kpi-trend up">New</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['applications'] ?></div>
      <div class="kpi-label">Applications</div>
    </div>
  </div>

  <div class="kpi-card kpi-green">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
          <circle cx="12" cy="7" r="4"/>
        </svg>
      </div>
      <span class="kpi-trend up">Active</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['employees'] ?></div>
      <div class="kpi-label">Active Employees</div>
    </div>
  </div>

  <div class="kpi-card">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <polyline points="9 11 12 14 22 4"/>
          <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>
        </svg>
      </div>
      <span class="kpi-trend neu">WIP</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['onboarding'] ?></div>
      <div class="kpi-label">In Onboarding</div>
    </div>
  </div>

  <div class="kpi-card kpi-orange">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
        </svg>
      </div>
      <span class="kpi-trend down">Pending</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['reviews'] ?></div>
      <div class="kpi-label">Pending Reviews</div>
    </div>
  </div>

  <div class="kpi-card kpi-green">
    <div class="kpi-top">
      <div class="kpi-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
        </svg>
      </div>
      <span class="kpi-trend neu">Queue</span>
    </div>
    <div>
      <div class="kpi-val"><?= $stats['nominations'] ?></div>
      <div class="kpi-label">Pending Awards</div>
    </div>
  </div>

</div>

<!-- ═══════════════════════════════════
     MODULE QUICK-NAV
     ═══════════════════════════════════ -->




<!-- ═══════════════════════════════════
     RECENT ACTIVITY TABLES
     ═══════════════════════════════════ -->
<div class="dash-section-head">
  <h2>Recent Activity</h2>
  <div class="head-line"></div>
  <span class="head-badge">Latest 5</span>
</div>

<div class="tables-row">

  <!-- Recent Applicants -->
  <div class="dash-card">
    <div class="dash-card-head">
      <span class="dash-card-title">
        <span class="title-dot"></span>
        Recent Applicants
      </span>
      <a href="modules/applicants.php" class="btn-view">
        View All
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>
        </svg>
      </a>
    </div>
    <div style="overflow-x:auto">
      <table class="dash-table">
        <thead>
          <tr>
            <th>Applicant</th>
            <th>Position</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php
          $hasRows = false;
          while ($row = $recent_apps->fetch_assoc()):
            $hasRows = true;
            $initials = strtoupper(substr($row['first_name'] ?? 'U', 0, 1));
            $fullName = e(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
          ?>
          <tr>
            <td>
              <div class="name-cell">
                <div class="mini-avatar"><?= $initials ?></div>
                <span><?= $fullName ?></span>
              </div>
            </td>
            <td><span class="pos-text"><?= e($row['position_applied']) ?></span></td>
            <td>
              <span class="badge <?= statusBadgeClass($row['status']) ?>">
                <?= ucfirst(str_replace('_', ' ', $row['status'])) ?>
              </span>
            </td>
          </tr>
          <?php endwhile; ?>
          <?php if (!$hasRows): ?>
          <tr class="empty-row">
            <td colspan="3">No applicants yet</td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Recent Hires -->
  <div class="dash-card">
    <div class="dash-card-head">
      <span class="dash-card-title">
        <span class="title-dot"></span>
        Recent Hires
      </span>
      <a href="modules/onboarding.php" class="btn-view">
        View All
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>
        </svg>
      </a>
    </div>
    <div style="overflow-x:auto">
      <table class="dash-table">
        <thead>
          <tr>
            <th>Employee</th>
            <th>Position</th>
            <th>Date Hired</th>
          </tr>
        </thead>
        <tbody>
          <?php
          $hasHires = false;
          while ($row = $recent_hires->fetch_assoc()):
            $hasHires = true;
            $initials = strtoupper(substr($row['first_name'] ?? 'U', 0, 1));
            $fullName = e(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
          ?>
          <tr>
            <td>
              <div class="name-cell">
                <div class="mini-avatar" style="background:linear-gradient(135deg,var(--teal-500),#2dd4bf)">
                  <?= $initials ?>
                </div>
                <span><?= $fullName ?></span>
              </div>
            </td>
            <td><span class="pos-text"><?= e($row['position']) ?></span></td>
            <td><span class="date-text"><?= date('M d, Y', strtotime($row['date_hired'])) ?></span></td>
          </tr>
          <?php endwhile; ?>
          <?php if (!$hasHires): ?>
          <tr class="empty-row">
            <td colspan="3">No recent hires</td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</div>

<?php require_once 'includes/footer.php'; ?>