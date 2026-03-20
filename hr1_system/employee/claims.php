<?php
require_once '_auth.php';
requireEmployee();

$eid   = empId();
$ename = empName();

// ── Use the central hr_system database — same DB that HR3 reads from ─────────
// Claims written here are immediately visible in HR3 for approval, and status
// changes made in HR3 are instantly reflected here. No more duplicates.
$db = empDB(); // empDB() → getDB() → hr_system  (same as hr3/includes/db.php)

// Upload dir shared with HR3 so receipts are viewable from both portals
$upload_dir = '../uploads/claims/';
if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

// ── File upload helper ─────────────────────────────────────────────────────
function handleUpload(string $dir, int $cid): ?string {
    if (empty($_FILES['receipt']['name']) || $_FILES['receipt']['error'] !== UPLOAD_ERR_OK) return null;
    $f   = $_FILES['receipt'];
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','gif','pdf','webp'])) return null;
    if ($f['size'] > 5 * 1024 * 1024) return null;
    $name = 'rcpt_' . $cid . '_' . time() . '.' . $ext;
    move_uploaded_file($f['tmp_name'], $dir . $name);
    return $name;
}

$flash = '';

// ── POST ACTIONS ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'mark_notifs_read') {
        $db->query("UPDATE notifications SET is_read=1 WHERE employee_id=$eid AND type IN('claim_approved','claim_rejected','claim_paid','claim_update')");
        header('Content-Type: application/json'); echo json_encode(['ok'=>true]); exit;
    }

    if ($action === 'submit_claim') {
        $ct_id  = (int)($_POST['claim_type_id'] ?? 0);
        $date   = $db->real_escape_string($_POST['claim_date']   ?? '');
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $desc   = $db->real_escape_string(trim($_POST['description'] ?? ''));
        $errors = [];
        if (!$ct_id)           $errors[] = 'Please select a claim type.';
        if (!$date)            $errors[] = 'Expense date is required.';
        if ($amount <= 0)      $errors[] = 'Amount must be greater than zero.';
        if (strlen($desc) < 5) $errors[] = 'Please enter a description (min 5 characters).';
        if ($ct_id && !$errors) {
            $ct = $db->query("SELECT * FROM claim_types WHERE id=$ct_id LIMIT 1")->fetch_assoc();
            if ($ct && $ct['max_amount'] && $amount > (float)$ct['max_amount'])
                $errors[] = 'Amount exceeds the limit of ₱' . number_format($ct['max_amount'], 2) . '.';
            if ($ct && $ct['requires_receipt'] && empty($_FILES['receipt']['name']))
                $errors[] = 'A receipt is required for this claim type.';
        }
        if (!empty($_FILES['receipt']['name']) && $_FILES['receipt']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['receipt']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg','jpeg','png','gif','pdf','webp'])) $errors[] = 'Invalid file. Allowed: JPG, PNG, PDF.';
            if ($_FILES['receipt']['size'] > 5*1024*1024)                 $errors[] = 'File too large. Max 5 MB.';
        }
        if ($errors) {
            $flash = 'error:' . implode(' ', $errors);
        } else {
            $db->query("INSERT INTO claims (employee_id,claim_type_id,claim_date,amount,description,status)
                        VALUES ($eid,$ct_id,'$date',$amount,'$desc','pending')");
            $cid = (int)$db->insert_id;
            $rec = handleUpload($upload_dir, $cid);
            if ($rec) {
                $rf = $db->real_escape_string($rec);
                $fn = $db->real_escape_string($_FILES['receipt']['name']);
                $db->query("UPDATE claims SET receipt_path='$rf' WHERE id=$cid");
                $db->query("INSERT INTO claim_attachments (claim_id,file_path,file_name) VALUES ($cid,'$rf','$fn')");
            }
            $flash = 'success:Claim submitted! HR will review it shortly.';
        }
    }

    if ($action === 'edit_claim') {
        $cid    = (int)($_POST['claim_id'] ?? 0);
        $ct_id  = (int)($_POST['claim_type_id'] ?? 0);
        $date   = $db->real_escape_string($_POST['claim_date'] ?? '');
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $desc   = $db->real_escape_string(trim($_POST['description'] ?? ''));
        $exists = $db->query("SELECT id FROM claims WHERE id=$cid AND employee_id=$eid AND status='pending' LIMIT 1")->fetch_assoc();
        if (!$exists) { $flash = 'error:Claim not found or cannot be edited.'; }
        else {
            $db->query("UPDATE claims SET claim_type_id=$ct_id,claim_date='$date',amount=$amount,description='$desc',updated_at=NOW() WHERE id=$cid");
            $rec = handleUpload($upload_dir, $cid);
            if ($rec) {
                $rf = $db->real_escape_string($rec);
                $fn = $db->real_escape_string($_FILES['receipt']['name']);
                $db->query("UPDATE claims SET receipt_path='$rf' WHERE id=$cid");
                $db->query("INSERT INTO claim_attachments (claim_id,file_path,file_name) VALUES ($cid,'$rf','$fn')");
            }
            $flash = 'success:Claim updated successfully.';
        }
    }

    if ($action === 'cancel_claim') {
        $cid = (int)($_POST['claim_id'] ?? 0);
        $ok  = $db->query("SELECT id FROM claims WHERE id=$cid AND employee_id=$eid AND status='pending' LIMIT 1")->fetch_assoc();
        if ($ok) { $db->query("UPDATE claims SET status='rejected',hr_note='Cancelled by employee',hr_acted_at=NOW() WHERE id=$cid"); $flash = 'success:Claim cancelled.'; }
        else { $flash = 'error:Cannot cancel this claim.'; }
    }
}

// ── FILTERS ────────────────────────────────────────────────────────────────
$sf = $db->real_escape_string($_GET['status']    ?? '');
$tf = (int)($_GET['type']      ?? 0);
$df = $db->real_escape_string($_GET['date_from'] ?? '');
$dt = $db->real_escape_string($_GET['date_to']   ?? '');
$where = "c.employee_id = $eid";
if ($sf) $where .= " AND c.status='$sf'";
if ($tf) $where .= " AND c.claim_type_id=$tf";
if ($df) $where .= " AND c.claim_date>='$df'";
if ($dt) $where .= " AND c.claim_date<='$dt'";

// ── LOAD ───────────────────────────────────────────────────────────────────
$claims = [];
$res = $db->query("SELECT c.*,ct.name AS type_name,ct.code AS type_code,ct.max_amount
                   FROM claims c LEFT JOIN claim_types ct ON ct.id=c.claim_type_id
                   WHERE $where ORDER BY c.created_at DESC");
if ($res) while ($r = $res->fetch_assoc()) $claims[] = $r;

$ctypes = [];
$ctr = $db->query("SELECT * FROM claim_types WHERE is_active=1 ORDER BY name");
if ($ctr) while ($r = $ctr->fetch_assoc()) $ctypes[] = $r;

$stats = ['total'=>0,'pending'=>0,'approved'=>0,'rejected'=>0,'paid'=>0,'total_amount'=>0];
$sr = $db->query("SELECT status,COUNT(*) c,SUM(amount) s FROM claims WHERE employee_id=$eid GROUP BY status");
if ($sr) while ($row=$sr->fetch_assoc()) {
    $stats['total']+=(int)$row['c']; $stats['total_amount']+=(float)$row['s'];
    if (isset($stats[$row['status']])) $stats[$row['status']]=(int)$row['c'];
}

$notif_count = 0; $notifs = [];
$nr = $db->query("SELECT * FROM notifications WHERE employee_id=$eid AND type IN('claim_approved','claim_rejected','claim_paid','claim_update') ORDER BY created_at DESC LIMIT 15");
if ($nr) while ($n=$nr->fetch_assoc()) { $notifs[]=$n; if(!$n['is_read']) $notif_count++; }

$status_map = [
    'pending'          => ['badge-yellow','⏳ Pending'],
    'manager_approved' => ['badge-blue',  '👔 Mgr Approved'],
    'hr_approved'      => ['badge-blue',  '✅ HR Approved'],
    'approved'         => ['badge-green', '✅ Approved'],
    'rejected'         => ['badge-red',   '❌ Rejected'],
    'paid'             => ['badge-blue',  '💳 Reimbursed'],
];

ob_start();
?>
<style>
.tab-c{background:transparent;border:none;padding:8px 18px;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;color:var(--sub);transition:all .15s;font-family:'Outfit',sans-serif;}
.active-c{background:#fff;color:var(--text);box-shadow:0 1px 4px rgba(0,0,0,.1);}
</style>

<?php if ($flash): [$ft,$fx]=explode(':',$flash,2); ?>
<div class="alert alert-<?= $ft==='success'?'success':'warn' ?>" id="flash-msg">
    <?= $ft==='success'?'✅':'⚠️' ?> <?= htmlspecialchars($fx) ?>
</div>
<?php endif; ?>

<?php if ($notif_count > 0): ?>
<div class="alert alert-info" style="cursor:pointer;justify-content:space-between;" onclick="toggleNotifs()">
    <span>🔔 You have <strong><?= $notif_count ?></strong> unread claim notification<?= $notif_count>1?'s':'' ?>.</span>
    <span style="font-size:12px;text-decoration:underline;">View ▾</span>
</div>
<div id="notif-panel" style="display:none;margin-bottom:18px;">
    <div class="card">
        <div class="card-hd"><h3>🔔 Claim Notifications</h3></div>
        <div style="padding:0;">
            <?php foreach ($notifs as $n): ?>
            <div style="display:flex;gap:12px;padding:13px 22px;border-bottom:1px solid #f1f5f9;background:<?= !$n['is_read']?'#eff6ff':'' ?>;">
                <span style="font-size:18px;flex-shrink:0;"><?= match($n['type']??'') {'claim_approved'=>'✅','claim_rejected'=>'❌','claim_paid'=>'💳',default=>'🔔'} ?></span>
                <div>
                    <div style="font-size:13px;font-weight:600;"><?= htmlspecialchars($n['title']) ?></div>
                    <div style="font-size:12px;color:var(--sub);margin-top:2px;"><?= htmlspecialchars($n['message']??'') ?></div>
                    <div style="font-size:11px;color:#94a3b8;margin-top:3px;"><?= date('M d, Y g:i A',strtotime($n['created_at'])) ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- STATS -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:14px;margin-bottom:22px;">
    <div class="stat-card"><div class="stat-ico">📋</div><div class="stat-val"><?= $stats['total'] ?></div><div class="stat-lbl">Total Claims</div></div>
    <div class="stat-card"><div class="stat-ico">⏳</div><div class="stat-val"><?= $stats['pending'] ?></div><div class="stat-lbl">Pending</div></div>
    <div class="stat-card"><div class="stat-ico">✅</div><div class="stat-val"><?= $stats['approved'] ?></div><div class="stat-lbl">Approved</div></div>
    <div class="stat-card"><div class="stat-ico">💳</div><div class="stat-val"><?= $stats['paid'] ?></div><div class="stat-lbl">Reimbursed</div></div>
    <div class="stat-card"><div class="stat-ico">💰</div><div class="stat-val" style="font-size:17px;">₱<?= number_format($stats['total_amount'],0) ?></div><div class="stat-lbl">Total Filed</div></div>
</div>

<!-- TABS -->
<div style="display:flex;gap:4px;margin-bottom:20px;background:#f1f5f9;border-radius:10px;padding:4px;width:fit-content;">
    <button onclick="switchTab('list')"   id="tab-list"   class="tab-c active-c">📋 My Claims</button>
    <button onclick="switchTab('submit')" id="tab-submit" class="tab-c">➕ Submit Claim</button>
</div>

<!-- TAB: LIST -->
<div id="pane-list">
    <div class="card" style="margin-bottom:16px;">
        <div class="card-bd" style="padding:14px 18px;">
            <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
                <div class="form-group" style="margin:0;min-width:130px;">
                    <label>Status</label>
                    <select name="status" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="pending"  <?= $sf==='pending' ?'selected':'' ?>>Pending</option>
                        <option value="approved" <?= $sf==='approved'?'selected':'' ?>>Approved</option>
                        <option value="rejected" <?= $sf==='rejected'?'selected':'' ?>>Rejected</option>
                        <option value="paid"     <?= $sf==='paid'    ?'selected':'' ?>>Reimbursed</option>
                    </select>
                </div>
                <div class="form-group" style="margin:0;min-width:160px;">
                    <label>Claim Type</label>
                    <select name="type" onchange="this.form.submit()">
                        <option value="">All Types</option>
                        <?php foreach ($ctypes as $ct): ?>
                        <option value="<?= $ct['id'] ?>" <?= $tf==$ct['id']?'selected':'' ?>><?= htmlspecialchars($ct['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="margin:0;"><label>From</label><input type="date" name="date_from" value="<?= htmlspecialchars($df) ?>" onchange="this.form.submit()"></div>
                <div class="form-group" style="margin:0;"><label>To</label><input type="date" name="date_to" value="<?= htmlspecialchars($dt) ?>" onchange="this.form.submit()"></div>
                <?php if ($sf||$tf||$df||$dt): ?><div style="display:flex;align-items:flex-end;"><a href="claims.php" class="btn btn-outline btn-sm">✕ Clear</a></div><?php endif; ?>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-hd">
            <h3>💼 My Claims <span style="font-size:12px;color:var(--sub);font-weight:400;">(<?= count($claims) ?> record<?= count($claims)!=1?'s':'' ?>)</span></h3>
            <button onclick="switchTab('submit')" class="btn btn-primary btn-sm">➕ New Claim</button>
        </div>
        <div class="card-bd" style="padding:0;">
            <?php if (empty($claims)): ?>
            <div class="empty"><div class="empty-ico">📭</div><h4>No claims yet</h4><p>Click "New Claim" to submit your first expense claim.</p></div>
            <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Type</th><th>Expense Date</th><th>Amount</th><th>Description</th><th>Status</th><th>Filed</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($claims as $cl): [$bc,$sl]=$status_map[$cl['status']]??['badge-gray',ucfirst($cl['status'])]; ?>
                <tr>
                    <td>
                        <span class="badge badge-blue" style="font-size:10px;"><?= htmlspecialchars($cl['type_code']??'—') ?></span>
                        <div style="font-size:11.5px;color:var(--sub);margin-top:2px;"><?= htmlspecialchars($cl['type_name']??'—') ?></div>
                    </td>
                    <td style="font-size:13px;"><?= date('M d, Y',strtotime($cl['claim_date'])) ?></td>
                    <td style="font-weight:700;color:#15803d;">₱<?= number_format($cl['amount'],2) ?></td>
                    <td style="font-size:12.5px;max-width:180px;color:var(--sub);"><?= htmlspecialchars(mb_strimwidth($cl['description'],0,55,'…')) ?></td>
                    <td>
                        <span class="badge <?= $bc ?>"><?= $sl ?></span>
                        <?php $note=$cl['hr_note']??($cl['manager_note']??''); if($cl['status']==='rejected'&&$note): ?>
                        <div style="font-size:11px;color:#dc2626;margin-top:3px;max-width:140px;"><?= htmlspecialchars($note) ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:12px;color:var(--sub);"><?= date('M d, Y',strtotime($cl['created_at'])) ?></td>
                    <td>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;">
                            <button class="btn btn-outline btn-sm" onclick='viewClaim(<?= htmlspecialchars(json_encode($cl),ENT_QUOTES) ?>)'>👁 View</button>
                            <?php if ($cl['status']==='pending'): ?>
                            <button class="btn btn-sm" style="background:#fef3c7;color:#92400e;border:1px solid #fde68a;" onclick='openEdit(<?= htmlspecialchars(json_encode($cl),ENT_QUOTES) ?>)'>✏️ Edit</button>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Cancel this claim?')">
                                <input type="hidden" name="action" value="cancel_claim">
                                <input type="hidden" name="claim_id" value="<?= $cl['id'] ?>">
                                <button type="submit" class="btn btn-sm" style="background:#fee2e2;color:#dc2626;border:1px solid #fca5a5;">✕ Cancel</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- TAB: SUBMIT -->
<div id="pane-submit" style="display:none;">
    <div class="card" style="max-width:700px;">
        <div class="card-hd"><h3>📝 Submit Expense Claim</h3></div>
        <div class="card-bd">
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="submit_claim">
                <div class="form-row">
                    <div class="form-group">
                        <label>Claim Type *</label>
                        <select name="claim_type_id" required onchange="onTypeChange(this)">
                            <option value="">Select type…</option>
                            <?php foreach ($ctypes as $ct): ?>
                            <option value="<?= $ct['id'] ?>" data-max="<?= $ct['max_amount']??'' ?>" data-req="<?= $ct['requires_receipt'] ?>">
                                <?= htmlspecialchars($ct['name']) ?><?= $ct['max_amount'] ? ' (max ₱'.number_format($ct['max_amount'],0).')' : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div id="max-hint" style="font-size:11px;color:#2563eb;margin-top:4px;min-height:14px;"></div>
                    </div>
                    <div class="form-group">
                        <label>Date of Expense *</label>
                        <input type="date" name="claim_date" required max="<?= date('Y-m-d') ?>">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Amount (₱) *</label>
                        <input type="number" name="amount" step="0.01" min="0.01" placeholder="0.00" required>
                    </div>
                    <div class="form-group">
                        <label>Receipt <span id="req-star" style="color:#dc2626;display:none;">*</span></label>
                        <input type="file" name="receipt" accept=".jpg,.jpeg,.png,.gif,.pdf,.webp" onchange="previewFile(this)">
                        <div style="font-size:11px;color:var(--sub);margin-top:3px;">JPG, PNG, PDF · Max 5 MB</div>
                        <div id="file-preview" style="display:none;margin-top:6px;padding:7px 11px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:7px;font-size:12px;color:#15803d;">📎 <span id="file-name"></span></div>
                    </div>
                </div>
                <div class="form-group">
                    <label>Description / Purpose *</label>
                    <textarea name="description" rows="3" placeholder="Describe the expense clearly…" required style="resize:vertical;"></textarea>
                </div>
                <div id="policy-box" style="display:none;margin-bottom:16px;padding:11px 15px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:9px;font-size:12.5px;color:#1e40af;">
                    ℹ️ <span id="policy-text"></span>
                </div>
                <div style="display:flex;gap:10px;">
                    <button type="submit" class="btn btn-primary">🚀 Submit Claim</button>
                    <button type="button" class="btn btn-outline" onclick="resetForm()">Clear</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: VIEW -->
<div id="modal-view" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center;padding:20px;">
    <div style="background:#fff;border-radius:16px;max-width:580px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 24px 64px rgba(0,0,0,.2);">
        <div style="padding:20px 24px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;">
            <span style="font-size:16px;font-weight:700;" id="modal-title">Claim Details</span>
            <button onclick="closeM('modal-view')" style="background:none;border:none;font-size:20px;cursor:pointer;color:#64748b;">✕</button>
        </div>
        <div id="modal-body" style="padding:24px;"></div>
        <div style="padding:14px 24px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;">
            <button onclick="closeM('modal-view')" class="btn btn-outline btn-sm">Close</button>
        </div>
    </div>
</div>

<!-- MODAL: EDIT -->
<div id="modal-edit" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center;padding:20px;">
    <div style="background:#fff;border-radius:16px;max-width:560px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 24px 64px rgba(0,0,0,.2);">
        <div style="padding:20px 24px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;">
            <span style="font-size:16px;font-weight:700;">✏️ Edit Claim</span>
            <button onclick="closeM('modal-edit')" style="background:none;border:none;font-size:20px;cursor:pointer;color:#64748b;">✕</button>
        </div>
        <div style="padding:24px;">
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="edit_claim">
                <input type="hidden" name="claim_id" id="edit-id">
                <div class="form-row">
                    <div class="form-group">
                        <label>Claim Type *</label>
                        <select name="claim_type_id" id="edit-type" required>
                            <?php foreach ($ctypes as $ct): ?><option value="<?= $ct['id'] ?>"><?= htmlspecialchars($ct['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Date of Expense *</label>
                        <input type="date" name="claim_date" id="edit-date" required max="<?= date('Y-m-d') ?>">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group"><label>Amount (₱) *</label><input type="number" name="amount" id="edit-amount" step="0.01" min="0.01" required></div>
                    <div class="form-group">
                        <label>New Receipt <small style="font-weight:400;">(optional)</small></label>
                        <input type="file" name="receipt" accept=".jpg,.jpeg,.png,.gif,.pdf,.webp">
                        <div style="font-size:11px;color:var(--sub);margin-top:3px;">Leave blank to keep existing</div>
                    </div>
                </div>
                <div class="form-group"><label>Description *</label><textarea name="description" id="edit-desc" rows="3" required style="resize:vertical;"></textarea></div>
                <div style="display:flex;gap:10px;">
                    <button type="submit" class="btn btn-primary btn-sm">💾 Save Changes</button>
                    <button type="button" onclick="closeM('modal-edit')" class="btn btn-outline btn-sm">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function switchTab(t){
    document.getElementById('pane-list').style.display   = t==='list'  ?'block':'none';
    document.getElementById('pane-submit').style.display = t==='submit'?'block':'none';
    document.getElementById('tab-list').classList.toggle('active-c',  t==='list');
    document.getElementById('tab-submit').classList.toggle('active-c',t==='submit');
}
function onTypeChange(sel){
    const o=sel.options[sel.selectedIndex];
    const max=o?.dataset?.max, req=o?.dataset?.req;
    document.getElementById('max-hint').textContent = max ? 'Max reimbursable: ₱'+parseFloat(max).toLocaleString('en-PH',{minimumFractionDigits:2}) : '';
    document.getElementById('req-star').style.display = req=='1'?'inline':'none';
    const pb=document.getElementById('policy-box');
    if(max){pb.style.display='block';document.getElementById('policy-text').textContent='Maximum reimbursable is ₱'+parseFloat(max).toLocaleString('en-PH',{minimumFractionDigits:2})+'. Claims above this limit will be rejected.';}
    else pb.style.display='none';
}
function previewFile(inp){
    const pv=document.getElementById('file-preview');
    if(inp.files?.[0]){document.getElementById('file-name').textContent=inp.files[0].name+' ('+(inp.files[0].size/1024).toFixed(1)+' KB)';pv.style.display='block';}
    else pv.style.display='none';
}
function resetForm(){document.getElementById('file-preview').style.display='none';document.getElementById('max-hint').textContent='';document.getElementById('policy-box').style.display='none';}
function openM(id){document.getElementById(id).style.display='flex';}
function closeM(id){document.getElementById(id).style.display='none';}
['modal-view','modal-edit'].forEach(id=>document.getElementById(id).addEventListener('click',e=>{if(e.target===e.currentTarget)closeM(id);}));
function toggleNotifs(){const p=document.getElementById('notif-panel');p.style.display=p.style.display==='none'?'block':'none';}

function viewClaim(cl){
    const sm={pending:'background:#fef9c3;color:#a16207',manager_approved:'background:#dbeafe;color:#1d4ed8',hr_approved:'background:#dbeafe;color:#1d4ed8',approved:'background:#dcfce7;color:#15803d',rejected:'background:#fee2e2;color:#dc2626',paid:'background:#dbeafe;color:#1d4ed8'};
    const sl={pending:'⏳ Pending',manager_approved:'👔 Mgr Approved',hr_approved:'✅ HR Approved',approved:'✅ Approved',rejected:'❌ Rejected',paid:'💳 Reimbursed'};
    let receiptHtml='';
    if(cl.receipt_path){
        const ext=cl.receipt_path.split('.').pop().toLowerCase();
        const url='../uploads/claims/'+cl.receipt_path;
        if(['jpg','jpeg','png','gif','webp'].includes(ext)){
            receiptHtml=`<div style="margin-top:16px;"><div style="font-size:10.5px;font-weight:700;text-transform:uppercase;color:#64748b;margin-bottom:6px;">Receipt</div><img src="${url}" style="max-width:100%;border-radius:8px;border:1px solid #e2e8f0;" onerror="this.style.display='none'"><div style="margin-top:8px;"><a href="${url}" target="_blank" class="btn btn-outline btn-sm">🔗 Open Full</a></div></div>`;
        } else {
            receiptHtml=`<div style="margin-top:16px;"><a href="${url}" target="_blank" class="btn btn-outline btn-sm">📄 View Receipt (PDF)</a></div>`;
        }
    }
    const note=cl.hr_note||(cl.manager_note||'');
    let reviewHtml='';
    if(note){const isRej=cl.status==='rejected';reviewHtml=`<div style="margin-top:12px;padding:10px 14px;background:${isRej?'#fee2e2':'#f0fdf4'};border-radius:8px;font-size:12.5px;"><strong>${isRej?'❌ Rejection Reason':'✅ Notes'}:</strong><br>${note}</div>`;}
    document.getElementById('modal-title').textContent=(cl.type_name||'Claim')+' Details';
    document.getElementById('modal-body').innerHTML=`
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;font-size:13px;">
            <div><div style="font-size:10.5px;font-weight:700;text-transform:uppercase;color:#64748b;">Type</div><div style="font-weight:600;margin-top:3px;">${cl.type_name||'—'}</div></div>
            <div><div style="font-size:10.5px;font-weight:700;text-transform:uppercase;color:#64748b;">Status</div><div style="margin-top:4px;"><span style="padding:3px 10px;border-radius:99px;font-size:12px;font-weight:600;${sm[cl.status]||''}">${sl[cl.status]||cl.status}</span></div></div>
            <div><div style="font-size:10.5px;font-weight:700;text-transform:uppercase;color:#64748b;">Expense Date</div><div style="margin-top:3px;">${cl.claim_date}</div></div>
            <div><div style="font-size:10.5px;font-weight:700;text-transform:uppercase;color:#64748b;">Amount</div><div style="font-weight:700;font-size:20px;color:#15803d;margin-top:2px;">₱${parseFloat(cl.amount).toLocaleString('en-PH',{minimumFractionDigits:2})}</div></div>
            <div style="grid-column:span 2;"><div style="font-size:10.5px;font-weight:700;text-transform:uppercase;color:#64748b;">Description</div><div style="margin-top:5px;padding:10px 12px;background:#f8fafc;border-radius:8px;line-height:1.6;">${cl.description}</div></div>
        </div>${reviewHtml}${receiptHtml}
        <div style="margin-top:12px;font-size:11px;color:#94a3b8;">Filed: ${cl.created_at}</div>`;
    openM('modal-view');
}
function openEdit(cl){
    document.getElementById('edit-id').value=cl.id;
    document.getElementById('edit-type').value=cl.claim_type_id;
    document.getElementById('edit-date').value=cl.claim_date;
    document.getElementById('edit-amount').value=cl.amount;
    document.getElementById('edit-desc').value=cl.description;
    openM('modal-edit');
}

const flash=document.getElementById('flash-msg');
if(flash) setTimeout(()=>{flash.style.transition='opacity .5s';flash.style.opacity='0';},4000);
<?php if($flash&&str_starts_with($flash,'error:')&&($_POST['action']??'')==='submit_claim'): ?>switchTab('submit');<?php endif; ?>

fetch('claims.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=mark_notifs_read'});
</script>
<?php
$content = ob_get_clean();
echo empLayout('Claims & Reimbursement', 'claims', $content);