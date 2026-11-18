<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');   // super admins and admins both pass; admins are limited by config/permissions.php

$u       = current_user();
$isSuper = is_super_admin($u);

/* Run a COUNT query; returns $fallback if the table/column does not exist. */
function count_of(PDO $pdo, string $sql, ?int $fallback = 0): ?int
{
    try {
        return (int)$pdo->query($sql)->fetchColumn();
    } catch (Throwable $ex) {
        return $fallback;
    }
}

/* ---------- Counts ---------- */
$counts = [
    'users'    => count_of($pdo, "SELECT COUNT(*) FROM users WHERE role = 'parishioner'"),
    'pending'  => count_of($pdo, "SELECT COUNT(*) FROM appointments WHERE status = 'pending'"),
    'today'    => count_of($pdo, "SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status IN ('pending','approved')"),
    'services' => count_of($pdo, "SELECT COUNT(*) FROM services WHERE status = 'active'"),
    'unread'   => count_of($pdo, "SELECT COUNT(*) FROM conversation_messages cm INNER JOIN users sender ON sender.id = cm.sender_id WHERE cm.read_at IS NULL AND sender.role = 'parishioner'"),
];

/* The 4th tile depends on the role: super admin sees services, admin sees unread messages. */
$fourthTile = $isSuper
    ? ['Active services', $counts['services'], null]
    : ['Unread messages', $counts['unread'], 'messages.php'];

/* ---------- Needs attention ---------- */
$tasks = [
    'appointments' => count_of($pdo, "SELECT COUNT(*) FROM appointments WHERE status = 'pending' AND service_id IS NOT NULL"),
    'resources'    => count_of($pdo, "SELECT COUNT(*) FROM appointments WHERE status = 'pending' AND resource_id IS NOT NULL"),
    'payments'     => count_of($pdo, "SELECT COUNT(*) FROM appointments WHERE payment_method = 'online' AND payment_status = 'pending' AND receipt_path IS NOT NULL", null),
    'documents'    => count_of($pdo, "SELECT COUNT(*) FROM wedding_document_reviews WHERE status IN ('submitted','needs_resubmission')", null),
];

$attention = [
    ['Pending service appointments', $tasks['appointments'], 'appointments.php?status=pending'],
    ['Pending resource bookings',    $tasks['resources'],    'appointments.php?view=resources&status=pending'],
    ['Online payments to verify',    $tasks['payments'],     'appointments.php'],
    ['Wedding documents to review',  $tasks['documents'],    'appointments.php'],
];

/* ---------- Today's bookings and recent requests ----------
   LEFT JOIN on services/resources so BOTH appointments and resource bookings appear. */
$todaySchedule = [];
$recent        = [];

try {
    $todaySchedule = $pdo->query(
        "SELECT a.id, a.reference_no, a.service_id, a.resource_id, a.start_time, a.end_time, a.status,
                s.name AS service_name, r.name AS resource_name, u.full_name AS person
         FROM appointments a
         LEFT JOIN services s  ON s.id = a.service_id
         LEFT JOIN resources r ON r.id = a.resource_id
         JOIN users u          ON u.id = a.user_id
         WHERE a.appointment_date = CURDATE() AND a.status IN ('pending','approved')
         ORDER BY a.start_time ASC
         LIMIT 8"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {}

try {
    $recent = $pdo->query(
        "SELECT a.*, s.name AS service_name, r.name AS resource_name, u.full_name AS person
         FROM appointments a
         LEFT JOIN services s  ON s.id = a.service_id
         LEFT JOIN resources r ON r.id = a.resource_id
         JOIN users u          ON u.id = a.user_id
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {}

function booking_name(array $row): string
{
    return !empty($row['resource_id'])
        ? ($row['resource_name'] ?: 'Parish Resource')
        : ($row['service_name'] ?: 'Parish Service');
}

/* Quick links under "Needs attention": only the ones this role may open. */
$quickLinks = array_filter([
    'announcements.php' => 'Announcements',
    'mass-manager.php'  => 'Mass schedules',
    'reports.php'       => 'Reports',
], fn(string $href): bool => can_access_page($href), ARRAY_FILTER_USE_KEY);

$errorFlash = flash('error');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $isSuper ? 'Super Admin Dashboard' : 'Admin Dashboard' ?></title>
<link rel="stylesheet" href="../assets/css/style.css">

<style>
/* Bible verse */
.admin-dashboard-mobile .topbar .dashboard-heading{position:relative;flex:1 1 auto;min-width:0}
.admin-dashboard-mobile .dashboard-heading h1{margin-bottom:10px;color:#FFFEFA}
.admin-dashboard-mobile .dashboard-bible-verse{position:static;display:flex;align-items:center;flex-wrap:wrap;gap:5px 7px;width:auto;max-width:min(650px,100%);margin:0 0 28px;padding:0;background:transparent;border:0;border-radius:0;box-shadow:none;line-height:1.5}
.admin-dashboard-mobile .verse-ornament{color:#c49a4a;font-size:14px;flex-shrink:0}
.admin-dashboard-mobile .verse-quote{color:#E9DFCB;font-family:Georgia,"Times New Roman",serif;font-size:14px;font-style:italic;line-height:1.5}
.admin-dashboard-mobile .verse-reference{color:#E7CF82;font-size:14px;font-weight:600;white-space:nowrap}
.admin-dashboard-mobile .topbar>div:last-child{flex-shrink:0}

/* Booking type badges */
.booking-type{display:inline-flex;align-items:center;width:fit-content;margin-top:6px;padding:4px 8px;border-radius:999px;font-size:10px;font-weight:700;line-height:1}
.booking-type.service{color:#755719;background:#FFF4CC;border:1px solid #E7CF82}
.booking-type.resource{color:#5A4030;background:#F6E8C8;border:1px solid #DFC56F}

/* Today's bookings */
.dashboard-schedule-information{min-width:0}
.dashboard-schedule-title{margin-top:4px;color:#5A4030}
.dashboard-schedule-reference{display:block;margin-top:4px;color:#8b7c6c;font-size:11px}
.recent-booking-name{display:flex;align-items:flex-start;flex-direction:column;gap:4px}

/* Role badge + clickable stat tile */
.role-chip-super{background:#3B2A1F!important;color:#FFF9ED!important}
a.card.stat{color:inherit;text-decoration:none}

@media(max-width:600px){
  .admin-dashboard-mobile .topbar .dashboard-heading{flex-basis:100%}
  .admin-dashboard-mobile .dashboard-bible-verse{position:static;width:auto;max-width:100%;margin:3px 0 0}
}

/* ============================================================
   RECENT BOOKINGS — DASHBOARD PREVIEW
   All management is centralized in Appointments.
============================================================ */
.recent-bookings-overview{
    padding:0 !important;
    overflow:hidden;
    border:1px solid #E7CF82;
    background:#FFFEFA;
}

.recent-overview-head{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:24px;
    padding:24px 26px 20px;
    border-bottom:1px solid #F0DFA5;
    background:linear-gradient(180deg,#FFFEFA 0%,#FFF9ED 100%);
}

.recent-overview-head > div:first-child{min-width:0}
.recent-overview-eyebrow{
    display:block;
    margin-bottom:5px;
    color:#95701F;
    font-size:11px;
    font-weight:800;
    letter-spacing:.09em;
    text-transform:uppercase;
}
.recent-overview-head h2{
    margin:0 0 5px;
    color:#3B2A1F;
    font-size:24px;
    line-height:1.2;
}
.recent-overview-head p{
    max-width:680px;
    margin:0;
    color:#7C6C5E;
    font-size:13px;
    line-height:1.5;
}
.recent-overview-primary{
    flex:0 0 auto;
    background:#3B2A1F !important;
    border-color:#3B2A1F !important;
    color:#FFF9ED !important;
    text-decoration:none !important;
}

.recent-overview-list{display:block}
.recent-overview-item{
    display:grid;
    grid-template-columns:44px minmax(0,1fr) minmax(155px,190px) minmax(105px,130px);
    align-items:center;
    gap:16px;
    padding:17px 26px;
    color:inherit;
    text-decoration:none;
    border-bottom:1px solid #F3E7CA;
    transition:background .18s ease, transform .18s ease;
}
.recent-overview-item:hover{
    background:#FFF9ED;
}
.recent-overview-item:last-child{border-bottom:0}

.recent-overview-icon{
    width:42px;
    height:42px;
    display:grid;
    place-items:center;
    border-radius:13px;
    font-size:13px;
    font-weight:900;
}
.recent-overview-icon.service{
    background:#FFF4CC;
    border:1px solid #E7CF82;
    color:#755719;
}
.recent-overview-icon.resource{
    background:#F6E8C8;
    border:1px solid #DFC56F;
    color:#5A4030;
}

.recent-overview-main{min-width:0}
.recent-overview-title-row{
    display:flex;
    align-items:center;
    gap:9px;
    flex-wrap:wrap;
    margin-bottom:5px;
}
.recent-overview-title-row strong{
    color:#3B2A1F;
    font-size:14px;
    line-height:1.35;
}
.recent-overview-title-row .booking-type{margin-top:0}
.recent-overview-meta{
    display:flex;
    align-items:center;
    flex-wrap:wrap;
    gap:6px;
    color:#8A796A;
    font-size:11px;
    line-height:1.4;
}
.recent-meta-dot{color:#C9A646}

.recent-overview-schedule{
    display:flex;
    flex-direction:column;
    gap:4px;
}
.recent-overview-schedule strong{
    color:#5A4030;
    font-size:12px;
}
.recent-overview-schedule span{
    color:#8A796A;
    font-size:11px;
}

.recent-overview-status{
    display:flex;
    align-items:flex-end;
    flex-direction:column;
    gap:7px;
}
.recent-open-label{
    color:#95701F;
    font-size:11px;
    font-weight:700;
}

.recent-overview-footer{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:16px;
    padding:14px 26px;
    background:#FFF9ED;
    border-top:1px solid #F0DFA5;
    color:#8A796A;
    font-size:11px;
}
.recent-overview-footer a{
    color:#755719;
    font-weight:800;
    text-decoration:none;
}
.recent-overview-footer a:hover{text-decoration:underline}

.recent-overview-empty{
    display:flex;
    flex-direction:column;
    gap:5px;
    padding:30px 26px;
    text-align:center;
    color:#8A796A;
}
.recent-overview-empty strong{color:#3B2A1F}

@media(max-width:850px){
    .recent-overview-item{
        grid-template-columns:42px minmax(0,1fr) auto;
    }
    .recent-overview-schedule{
        grid-column:2;
        grid-row:2;
    }
    .recent-overview-status{
        grid-column:3;
        grid-row:1 / span 2;
    }
}

@media(max-width:600px){
    .recent-overview-head{
        align-items:flex-start;
        flex-direction:column;
        padding:20px;
    }
    .recent-overview-primary{width:100%;text-align:center}
    .recent-overview-item{
        grid-template-columns:40px minmax(0,1fr);
        gap:12px;
        padding:16px 20px;
    }
    .recent-overview-schedule{
        grid-column:2;
        grid-row:auto;
    }
    .recent-overview-status{
        grid-column:2;
        grid-row:auto;
        align-items:flex-start;
        flex-direction:row;
        justify-content:space-between;
    }
    .recent-overview-footer{
        align-items:flex-start;
        flex-direction:column;
        padding:14px 20px;
    }
}

</style>
</head>

<body data-live-role="admin" data-live-page="dashboard" class="admin-dashboard-mobile">
<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">

<!-- HEADER -->
<header class="topbar">
  <div class="dashboard-heading">
    <div class="eyebrow"><?= $isSuper ? 'Super administration' : 'Administration' ?></div>
    <h1>Parish overview</h1>
    <div class="dashboard-bible-verse">
      <span class="verse-ornament" aria-hidden="true">✦</span>
      <span class="verse-quote">“Commit thy works unto the LORD, and thy thoughts shall be established.”</span>
      <span class="verse-reference">— Proverbs 16:3</span>
    </div>
  </div>

  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <div class="user-chip <?= $isSuper ? 'role-chip-super' : '' ?>">
      <?= e($u['full_name']) ?> · <?= e(role_label($u)) ?>
    </div>
  </div>
</header>

<?php if ($errorFlash): ?>
  <div class="alert error"><?= e($errorFlash) ?></div>
<?php endif; ?>

<!-- STATISTICS -->
<section class="grid stats">
  <div class="card stat"><span class="muted">Parishioners</span><strong><?= $counts['users'] ?></strong></div>
  <div class="card stat"><span class="muted">Pending requests</span><strong><?= $counts['pending'] ?></strong></div>
  <div class="card stat"><span class="muted">Bookings today</span><strong><?= $counts['today'] ?></strong></div>

  <?php [$fourthLabel, $fourthValue, $fourthHref] = $fourthTile; ?>
  <?php if ($fourthHref): ?>
    <a class="card stat" href="<?= e($fourthHref) ?>">
  <?php else: ?>
    <div class="card stat">
  <?php endif; ?>
      <span class="muted"><?= e($fourthLabel) ?></span>
      <strong><?= $fourthValue ?></strong>
  <?php echo $fourthHref ? '</a>' : '</div>'; ?>
</section>

<!-- PANELS -->
<div class="dashboard-panels">

  <!-- NEEDS ATTENTION -->
  <section class="card">
    <div class="dashboard-panel-heading">
      <h2>Needs attention</h2>
      <span class="muted">Parishioner requests</span>
    </div>

    <?php foreach ($attention as [$label, $value, $href]): ?>
      <a class="dashboard-task" href="<?= e($href) ?>">
        <span><?= e($label) ?></span>
        <strong><?= $value === null ? 'View' : $value ?> →</strong>
      </a>
    <?php endforeach; ?>

    <div class="dashboard-actions">
      <?php foreach ($quickLinks as $href => $label): ?>
        <a class="btn light small" href="<?= e($href) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- TODAY'S BOOKINGS -->
  <section class="card">
    <div class="dashboard-panel-heading">
      <h2>Today's bookings</h2>
      <a href="event-calendar.php" class="btn light small">Calendar →</a>
    </div>

    <?php if (!$todaySchedule): ?>
      <p class="muted">No active appointments or resource bookings scheduled today.</p>
    <?php endif; ?>

    <?php foreach ($todaySchedule as $item): $isResource = !empty($item['resource_id']); ?>
      <div class="dashboard-schedule-row">
        <div class="dashboard-schedule-information">
          <b><?= !empty($item['start_time']) ? date('g:i A', strtotime($item['start_time'])) : 'Time TBA' ?></b>
          <div class="dashboard-schedule-title"><?= e(booking_name($item)) ?> · <?= e($item['person']) ?></div>
          <span class="booking-type <?= $isResource ? 'resource' : 'service' ?>">
            <?= $isResource ? 'Resource Booking' : 'Service Appointment' ?>
          </span>
          <small class="dashboard-schedule-reference"><?= e($item['reference_no']) ?></small>
        </div>
        <span class="badge <?= e($item['status']) ?>"><?= e(ucfirst($item['status'])) ?></span>
      </div>
    <?php endforeach; ?>
  </section>

</div>

<br>

<!-- RECENT BOOKINGS OVERVIEW -->
<section class="card recent-bookings-overview">
  <div class="recent-overview-head">
    <div>
      <span class="recent-overview-eyebrow">Latest activity</span>
      <h2>Recent parishioner bookings</h2>
      <p>Quick overview only. Review and manage every service appointment and resource reservation from Appointments.</p>
    </div>
    <a class="btn recent-overview-primary" href="appointments.php">Open Appointments →</a>
  </div>

  <?php if (!$recent): ?>
    <div class="recent-overview-empty">
      <strong>No recent bookings yet.</strong>
      <span>New parishioner requests will appear here as a quick dashboard preview.</span>
    </div>
  <?php else: ?>
    <div class="recent-overview-list">
      <?php foreach (array_slice($recent, 0, 5) as $r):
          $isResource = !empty($r['resource_id']);
          $detailsUrl = $isResource
              ? 'appointments.php?view=resources&search=' . urlencode($r['reference_no'])
              : 'appointments.php?view=services&search=' . urlencode($r['reference_no']);
      ?>
        <a class="recent-overview-item" href="<?= e($detailsUrl) ?>">
          <div class="recent-overview-icon <?= $isResource ? 'resource' : 'service' ?>" aria-hidden="true">
            <?= $isResource ? 'R' : 'S' ?>
          </div>

          <div class="recent-overview-main">
            <div class="recent-overview-title-row">
              <strong><?= e(booking_name($r)) ?></strong>
              <span class="booking-type <?= $isResource ? 'resource' : 'service' ?>">
                <?= $isResource ? 'Resource' : 'Service' ?>
              </span>
            </div>
            <div class="recent-overview-meta">
              <span><?= e($r['person']) ?></span>
              <span class="recent-meta-dot">•</span>
              <span><?= e($r['reference_no']) ?></span>
            </div>
          </div>

          <div class="recent-overview-schedule">
            <strong><?= !empty($r['appointment_date']) ? date('M j, Y', strtotime($r['appointment_date'])) : 'Date TBA' ?></strong>
            <span>
              <?php if (!empty($r['start_time'])): ?>
                <?= date('g:i A', strtotime($r['start_time'])) ?>
                <?php if (!empty($r['end_time'])): ?> – <?= date('g:i A', strtotime($r['end_time'])) ?><?php endif; ?>
              <?php else: ?>
                Time TBA
              <?php endif; ?>
            </span>
          </div>

          <div class="recent-overview-status">
            <span class="badge <?= e($r['status']) ?>"><?= e(ucfirst($r['status'])) ?></span>
            <span class="recent-open-label">Open →</span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="recent-overview-footer">
      <span>Showing the 5 most recent requests</span>
      <a href="appointments.php">View all in Appointments →</a>
    </div>
  <?php endif; ?>
</section>

</main>
</div>

<script src="../assets/js/script.js"></script>
<script src="../assets/js/live-updates.js"></script>
</body>
</html>