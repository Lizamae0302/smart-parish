
<?php
/* Real (local) time for this page */
date_default_timezone_set('Asia/Manila');

require '../config/db.php';
require '../config/auth.php';
require_role('admin','login.php');

/* Make MySQL TIMESTAMP columns display in Manila time (UTC+8) */
try { $pdo->exec("SET time_zone = '+08:00'"); } catch (Throwable $ignored) {}

$u = current_user();

function time_ago(int $ts): string {
    $d = max(0, time() - $ts);
    if ($d < 60) return 'just now';
    if ($d < 3600) return floor($d / 60) . ' min ago';
    if ($d < 86400) return floor($d / 3600) . ' hr ago';
    if ($d < 604800) return floor($d / 86400) . ' day(s) ago';
    return '';
}

function al_fetch_rows(PDO $pdo): array {
    $s = $pdo->prepare(
        'SELECT l.*, u.full_name person
         FROM activity_logs l
         LEFT JOIN users u ON u.id = l.user_id
         ORDER BY l.id DESC
         LIMIT 500'
    );
    $s->execute();
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function al_stats(array $rows): array {
    $today = 0; $admin = 0; $system = 0;
    $todayKey = date('Y-m-d');
    foreach ($rows as $r) {
        $created = (string)($r['created_at'] ?? '');
        if ($created !== '' && substr($created, 0, 10) === $todayKey) $today++;
        if (trim((string)($r['person'] ?? '')) === '') $system++;
        $actionName = strtolower((string)($r['action'] ?? ''));
        if (str_contains($actionName, 'admin')) $admin++;
    }
    return ['total' => count($rows), 'today' => $today, 'admin' => $admin, 'system' => $system];
}

function al_render_rows(array $rows): string {
    ob_start();
    ?>
<tr data-live-empty class="live-empty" hidden><td colspan="6">No activity matches your search.</td></tr>
<?php foreach ($rows as $r): ?>
<?php
    $person  = $r['person'] ?? 'System';
    $details = $r['details'] ?? '';
    $ip      = $r['ip_address'] ?? '';
    $ts      = strtotime((string)$r['created_at']);
?>
<tr data-live-item data-search="<?=e(strtolower($person.' '.($r['action']??'').' '.$details.' '.$ip.' '.($r['created_at']??'')))?>">
<td><?=date('M j, Y g:i A', $ts)?><br><small class="muted"><?=e(time_ago($ts))?></small></td>
<td><?=e($person)?></td>
<td><?=e($r['action'])?></td>
<td><?=e($details)?></td>
<td><?=e($ip)?></td>
<td><div class="activity-actions"><button type="button" class="btn light small activity-delete-btn" data-id="<?=(int)$r['id']?>" data-action="<?=e($r['action']??'Activity')?>" data-details="<?=e($details)?>">Delete</button></div></td>
</tr>
<?php endforeach;
    return (string)ob_get_clean();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'clear_all_logs') {
        try {
            $pdo->beginTransaction();
            $pdo->exec('DELETE FROM activity_logs');
            $pdo->commit();
            log_activity($pdo, $u['id'], 'Cleared activity logs', 'Administrator cleared all activity logs.');
            flash('success', 'All activity logs were cleared successfully.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Clear all activity logs failed: ' . $e->getMessage());
            flash('error', 'Activity logs could not be cleared.');
        }
        redirect('activity-logs.php');
    }

    if ($action === 'delete_log' && $id > 0) {
        try {
            $check = $pdo->prepare('SELECT id, action FROM activity_logs WHERE id=? LIMIT 1');
            $check->execute([$id]);
            $log = $check->fetch(PDO::FETCH_ASSOC);

            if (!$log) {
                flash('error', 'Activity log was not found.');
                redirect('activity-logs.php');
            }

            $delete = $pdo->prepare('DELETE FROM activity_logs WHERE id=? LIMIT 1');
            $delete->execute([$id]);

            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('Activity log could not be deleted.');
            }

            log_activity($pdo, $u['id'], 'Deleted activity log', 'Deleted log #' . $id . ' (' . ($log['action'] ?? 'Activity') . ')');
            flash('success', 'Activity log deleted successfully.');
        } catch (Throwable $e) {
            error_log('Activity log delete failed for #' . $id . ': ' . $e->getMessage());
            flash('error', 'The activity log could not be deleted.');
        }
        redirect('activity-logs.php');
    }
}

/* LIVE FEED: returns the latest activity as JSON for auto-refresh (does not touch flash messages) */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['feed'])) {
    $feedRows = al_fetch_rows($pdo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'html'    => al_render_rows($feedRows),
        'stats'   => al_stats($feedRows),
        'updated' => date('g:i:s A'),
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$rows = al_fetch_rows($pdo);
$stats = al_stats($rows);
$success = flash('success');
$error = flash('error');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Activity Logs</title>
<link rel="stylesheet" href="../assets/css/style.css">
<style>
.admin-dashboard-mobile .topbar .dashboard-heading{position:relative;flex:1 1 auto;min-width:0}.admin-dashboard-mobile .dashboard-heading h1{margin-bottom:10px}.admin-dashboard-mobile .dashboard-bible-verse{position:absolute;top:100%;left:0;display:flex;align-items:center;flex-wrap:wrap;gap:5px 7px;width:max-content;max-width:min(650px,100%);margin:0;padding:0;background:transparent;border:0;border-radius:0;box-shadow:none;line-height:1.5;z-index:1}.admin-dashboard-mobile .verse-ornament{color:#c49a4a;font-size:14px;flex-shrink:0}.admin-dashboard-mobile .verse-quote{color:#756b61;font-family:Georgia,"Times New Roman",serif;font-size:14px;font-style:italic;line-height:1.5}.admin-dashboard-mobile .verse-reference{color:#8c6b36;font-size:14px;font-weight:600;white-space:nowrap}.admin-dashboard-mobile .topbar>div:last-child{flex-shrink:0}
.activity-notice{margin-bottom:16px}.activity-summary{display:grid;grid-template-columns:repeat(4,minmax(150px,1fr));gap:12px;margin-bottom:14px}.activity-summary-card{padding:16px;background:#FFFEFA;border:1px solid #E7CF82;border-radius:16px;box-shadow:0 8px 24px rgba(59,42,31,.05)}.activity-summary-card span{display:block;color:#95701F;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.06em}.activity-summary-card strong{display:block;margin-top:5px;color:#3B2A1F;font-size:24px}.activity-summary-card small{display:block;margin-top:3px;color:#756b61}.activity-audit-note{margin:0 0 14px;padding:12px 14px;border:1px solid #F0DFA5;border-radius:13px;background:#FFF9ED;color:#5A4030;font-size:13px;line-height:1.55}.activity-filter-actions{display:flex;align-items:end;gap:8px;flex-wrap:wrap}.activity-clear-all-btn{white-space:nowrap;border-color:#e4bbb5!important;background:#fff7f5!important;color:#9f3f37!important}.activity-clear-all-btn:hover{background:#fceae7!important;border-color:#d79d96!important}.activity-table-scroll{width:100%;overflow-x:auto}.activity-table{width:100%;min-width:900px}.activity-table th:last-child,.activity-table td:last-child{width:100px;text-align:center}.activity-actions{display:flex;justify-content:center;align-items:center}.activity-delete-btn{white-space:nowrap;border-color:#e4bbb5!important;background:#fff7f5!important;color:#9f3f37!important}.activity-delete-btn:hover{background:#fceae7!important;border-color:#d79d96!important}
.activity-live{display:inline-flex;align-items:center;gap:7px;margin:0 0 12px;color:#756b61;font-size:12px}.activity-live-dot{width:9px;height:9px;border-radius:50%;background:#3a9a5b;box-shadow:0 0 0 0 rgba(58,154,91,.6);animation:activityPulse 2s infinite}.activity-live.is-paused .activity-live-dot{background:#b9a98f;animation:none}.activity-live.is-error .activity-live-dot{background:#b94d46;animation:none}@keyframes activityPulse{0%{box-shadow:0 0 0 0 rgba(58,154,91,.55)}70%{box-shadow:0 0 0 8px rgba(58,154,91,0)}100%{box-shadow:0 0 0 0 rgba(58,154,91,0)}}
.activity-delete-modal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;padding:18px;background:rgba(59,42,31,.34);backdrop-filter:blur(7px);-webkit-backdrop-filter:blur(7px);z-index:100000}.activity-delete-modal.is-open{display:flex}.activity-delete-dialog{position:relative;width:min(100%,500px);padding:28px;background:#FFFEFA;border:1px solid #E7CF82;border-radius:22px;box-shadow:0 24px 70px rgba(59,42,31,.22)}.activity-delete-close{position:absolute;top:14px;right:14px;width:38px;height:38px;display:grid;place-items:center;padding:0;border:1px solid #E7CF82;border-radius:50%;background:#FFF9ED;color:#3B2A1F;font-size:24px;cursor:pointer}.activity-delete-dialog h2{margin:4px 46px 8px 0;color:#3B2A1F}.activity-delete-description{margin:0;color:#5A4030;line-height:1.6}.activity-delete-summary{margin:18px 0 0;padding:14px 16px;border:1px solid #E7CF82;border-radius:13px;background:#FFF9ED}.activity-delete-summary strong{display:block;color:#3B2A1F;margin-bottom:4px}.activity-delete-summary span{display:block;color:#5A4030;font-size:13px;line-height:1.5;overflow-wrap:anywhere}.activity-delete-warning{margin:12px 0 0;color:#8a5b54;font-size:13px}.activity-delete-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:24px}.activity-delete-confirm{border-color:#B94D46!important;background:#B94D46!important;color:#fff!important}.activity-delete-confirm:hover{background:#A8403A!important}
@media(max-width:900px){.activity-summary{grid-template-columns:1fr 1fr}}@media(max-width:600px){.activity-summary{grid-template-columns:1fr}.admin-dashboard-mobile .topbar .dashboard-heading{flex-basis:100%}.admin-dashboard-mobile .dashboard-bible-verse{position:static;width:auto;max-width:100%;margin:3px 0 0}.admin-dashboard-mobile .verse-quote,.admin-dashboard-mobile .verse-reference{font-size:14px}.activity-delete-modal{padding:12px}.activity-delete-dialog{padding:22px 16px;border-radius:18px}.activity-delete-actions{flex-direction:column-reverse}.activity-delete-actions .btn{width:100%}}
</style>
</head>
<body data-live-role="admin" data-live-page="dashboard" class="admin-dashboard-mobile">
<div class="shell">
<?php include 'includes/sidebar.php'; ?>
<main class="main">
<header class="topbar">
<div class="dashboard-heading">
<div class="eyebrow">System Management · Audit Trail</div>
<h1>Activity Logs</h1>
<div class="dashboard-bible-verse"><span class="verse-ornament" aria-hidden="true">✦</span><span class="verse-quote">“Let us not be weary in well doing: for in due season we shall reap, if we faint not.”</span><span class="verse-reference">— Galatians 6:9</span></div>
</div>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><a class="btn light" href="dashboard.php">← Back to dashboard</a></div>
</header>

<?php if($success): ?><div class="notice success activity-notice"><?=e($success)?></div><?php endif; ?>
<?php if($error): ?><div class="notice error activity-notice"><?=e($error)?></div><?php endif; ?>

<section class="activity-summary">
    <div class="activity-summary-card"><span>Recent logs</span><strong id="statTotal"><?=$stats['total']?></strong><small>Latest 500 maximum</small></div>
    <div class="activity-summary-card"><span>Today</span><strong id="statToday"><?=$stats['today']?></strong><small>Activities recorded today</small></div>
    <div class="activity-summary-card"><span>Admin-related</span><strong id="statAdmin"><?=$stats['admin']?></strong><small>Recent admin actions</small></div>
    <div class="activity-summary-card"><span>System / unknown</span><strong id="statSystem"><?=$stats['system']?></strong><small>No matched user record</small></div>
</section>

<div class="activity-audit-note">
    <strong>Audit trail:</strong> activity logs help administrators review important system actions, users involved, details, IP addresses, and timestamps. The newest activity is shown first and the list refreshes automatically.
</div>

<section class="card table-wrap" data-live-scope>
<div class="live-filter-bar">
<label class="field live-search-field">Search logs<input class="search" type="search" data-live-search placeholder="Search user, action, details or IP..."></label>
<div class="activity-filter-actions"><button type="button" class="btn light" data-live-clear>Clear</button><button type="button" class="btn light activity-clear-all-btn" id="activityClearAllOpen">Clear all</button></div>
<span class="live-filter-meta" data-live-count></span>
</div>
<div class="activity-live" id="activityLive"><span class="activity-live-dot" aria-hidden="true"></span><span id="activityLiveText">Live · updated <?=e(date('g:i:s A'))?> (Manila time)</span></div>
<div class="activity-table-scroll">
<table class="table activity-table">
<thead><tr><th>Date</th><th>User</th><th>Action</th><th>Details</th><th>IP</th><th>Actions</th></tr></thead>
<tbody data-live-list id="activityBody">
<?=al_render_rows($rows)?>
</tbody>
</table>
</div>
</section>
</main>
</div>

<div class="activity-delete-modal" id="activityDeleteModal" aria-hidden="true">
<div class="activity-delete-dialog">
<button type="button" class="activity-delete-close" id="activityDeleteClose" aria-label="Close">×</button>
<div class="eyebrow">Activity log</div>
<h2>Delete this log?</h2>
<p class="activity-delete-description">This activity log will be permanently removed from the audit trail.</p>
<div class="activity-delete-summary"><strong id="activityDeleteAction">Activity</strong><span id="activityDeleteDetails"></span></div>
<p class="activity-delete-warning">This action cannot be undone.</p>
<form method="post" id="activityDeleteForm">
<?=csrf_field()?>
<input type="hidden" name="action" value="delete_log">
<input type="hidden" name="id" id="activityDeleteId">
<div class="activity-delete-actions">
<button type="button" class="btn light" id="activityDeleteCancel">Cancel</button>
<button type="submit" class="btn activity-delete-confirm" id="activityDeleteConfirm">Delete log</button>
</div>
</form>
</div>
</div>

<div class="activity-delete-modal" id="activityClearAllModal" aria-hidden="true">
<div class="activity-delete-dialog">
<button type="button" class="activity-delete-close" id="activityClearAllClose" aria-label="Close">×</button>
<div class="eyebrow">Activity logs</div>
<h2>Clear all activity logs?</h2>
<p class="activity-delete-description">This will permanently remove all current activity logs from the audit trail.</p>
<p class="activity-delete-warning">This action cannot be undone.</p>
<form method="post" id="activityClearAllForm">
<?=csrf_field()?>
<input type="hidden" name="action" value="clear_all_logs">
<div class="activity-delete-actions">
<button type="button" class="btn light" id="activityClearAllCancel">Cancel</button>
<button type="submit" class="btn activity-delete-confirm" id="activityClearAllConfirm">Clear all logs</button>
</div>
</form>
</div>
</div>

<script src="../assets/js/script.js"></script>
<script>
document.addEventListener('DOMContentLoaded',function(){
const modal=document.getElementById('activityDeleteModal'),idField=document.getElementById('activityDeleteId'),actionText=document.getElementById('activityDeleteAction'),detailsText=document.getElementById('activityDeleteDetails'),closeButton=document.getElementById('activityDeleteClose'),cancelButton=document.getElementById('activityDeleteCancel'),form=document.getElementById('activityDeleteForm'),confirmButton=document.getElementById('activityDeleteConfirm');
function closeModal(){modal.classList.remove('is-open');modal.setAttribute('aria-hidden','true');document.body.style.overflow=''}
/* event delegation, so rows added by the live refresh keep working */
document.getElementById('activityBody').addEventListener('click',function(e){
 const button=e.target.closest('.activity-delete-btn');
 if(!button)return;
 idField.value=button.dataset.id||'';actionText.textContent=button.dataset.action||'Activity';detailsText.textContent=button.dataset.details||'No additional details.';modal.classList.add('is-open');modal.setAttribute('aria-hidden','false');document.body.style.overflow='hidden';
});
closeButton.addEventListener('click',closeModal);cancelButton.addEventListener('click',closeModal);modal.addEventListener('click',function(e){if(e.target===modal)closeModal()});document.addEventListener('keydown',function(e){if(e.key==='Escape'&&modal.classList.contains('is-open'))closeModal()});form.addEventListener('submit',function(){confirmButton.disabled=true;confirmButton.textContent='Deleting...'})
});
</script>
<script>
document.addEventListener('DOMContentLoaded',function(){
 const modal=document.getElementById('activityClearAllModal'),open=document.getElementById('activityClearAllOpen'),close=document.getElementById('activityClearAllClose'),cancel=document.getElementById('activityClearAllCancel'),form=document.getElementById('activityClearAllForm'),confirm=document.getElementById('activityClearAllConfirm');
 function hide(){modal.classList.remove('is-open');modal.setAttribute('aria-hidden','true');document.body.style.overflow='';}
 open.addEventListener('click',function(){modal.classList.add('is-open');modal.setAttribute('aria-hidden','false');document.body.style.overflow='hidden';});
 close.addEventListener('click',hide); cancel.addEventListener('click',hide); modal.addEventListener('click',function(e){if(e.target===modal)hide();}); document.addEventListener('keydown',function(e){if(e.key==='Escape'&&modal.classList.contains('is-open'))hide();});
 form.addEventListener('submit',function(){confirm.disabled=true;confirm.textContent='Clearing...';});
});
</script>
<script>
/* LIVE REFRESH: newest activity first, updates every 10 seconds */
document.addEventListener('DOMContentLoaded',function(){
 const body=document.getElementById('activityBody'),
       live=document.getElementById('activityLive'),
       liveText=document.getElementById('activityLiveText'),
       search=document.querySelector('[data-live-search]'),
       INTERVAL=10000;
 let busy=false;

 function setStat(id,v){const el=document.getElementById(id);if(el)el.textContent=v}

 async function refresh(){
  if(busy||document.hidden)return;
  /* do not replace rows while a dialog is open */
  if(document.querySelector('.activity-delete-modal.is-open'))return;
  busy=true;
  try{
   const res=await fetch('activity-logs.php?feed=1',{credentials:'same-origin',headers:{'Accept':'application/json'},cache:'no-store'});
   if(!res.ok)throw new Error('HTTP '+res.status);
   const data=await res.json();
   body.innerHTML=data.html;
   setStat('statTotal',data.stats.total);setStat('statToday',data.stats.today);setStat('statAdmin',data.stats.admin);setStat('statSystem',data.stats.system);
   live.classList.remove('is-error','is-paused');
   liveText.textContent='Live · updated '+data.updated+' (Manila time)';
   /* re-apply the current search filter to the new rows */
   if(search&&search.value!==''){search.dispatchEvent(new Event('input',{bubbles:true}))}
  }catch(err){
   live.classList.add('is-error');
   liveText.textContent='Live updates paused — could not reach the server. Retrying…';
  }finally{busy=false}
 }

 setInterval(refresh,INTERVAL);
 document.addEventListener('visibilitychange',function(){
  if(document.hidden){live.classList.add('is-paused');liveText.textContent='Live updates paused while this tab is hidden';}
  else{refresh()}
 });
});
</script>

</body>
</html>
