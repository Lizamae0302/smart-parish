<?php
declare(strict_types=1);

/**
 * Smart Parish Management System
 * File: parishioner/dashboard.php
 *
 * Layout:
 *   1. Summary (Upcoming, Pending, New notifications)
 *   2. Action required   (only shown when something needs attention)
 *   3. Next appointment  |  Quick actions
 *   4. Latest announcements
 */

require '../config/db.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

$u   = current_user();
$uid = (int)$u['id'];

/* Page that lets a parishioner reserve a resource (hall, venue, etc.).
   Change this to match your actual file name. */
$resourceBookingPage = 'book-resource.php';

/* ---------- Helpers ---------- */

// Run a query and return all rows; returns [] if a table/column is missing.
function rows(PDO $pdo, string $sql, array $params = []): array
{
    try {
        $q = $pdo->prepare($sql);
        $q->execute($params);
        return $q->fetchAll();
    } catch (Throwable $ex) {
        return [];
    }
}

// Resource bookings and normal appointments use different detail pages.
function booking_url(array $row): string
{
    $page = !empty($row['resource_id']) ? 'view-booking-details.php' : 'appointment-details.php';
    return $page . '?id=' . (int)$row['id'];
}

function nice_date(string $date, string $format = 'F j, Y'): string
{
    return date($format, strtotime($date));
}

function item_name(array $a): string
{
    return $a['resource_name'] ?: ($a['service_name'] ?: 'Parish Booking');
}

/* ---------- Summary counts ---------- */

$pendingCount = (int)(rows(
    $pdo,
    "SELECT COUNT(*) AS n FROM appointments WHERE user_id = ? AND status = 'pending'",
    [$uid]
)[0]['n'] ?? 0);

// Announcements published in the last 30 days
$recentAnnouncements = (int)(rows(
    $pdo,
    "SELECT COUNT(*) AS n FROM announcements WHERE published_at >= (NOW() - INTERVAL 30 DAY)"
)[0]['n'] ?? 0);

$notifications = (int)(rows(
    $pdo,
    "SELECT COUNT(*) AS n FROM notifications WHERE user_id = ? AND is_read = 0",
    [$uid]
)[0]['n'] ?? 0);

$stats = [
    ['Recent announcements', $recentAnnouncements, 'announcements.php'],
    ['Pending',           $pendingCount,           'my-appointments.php?status=pending'],
    ['New notifications', $notifications,             'notifications.php'],
];

/* ---------- Next appointment ----------
   LEFT JOIN on purpose: resource bookings have no service_id. */

$next = rows(
    $pdo,
    "SELECT a.*, s.name AS service_name, r.name AS resource_name
     FROM appointments a
     LEFT JOIN services  s ON s.id = a.service_id
     LEFT JOIN resources r ON r.id = a.resource_id
     WHERE a.user_id = ?
       AND a.appointment_date >= CURDATE()
       AND a.status IN ('pending','approved')
     ORDER BY a.appointment_date, a.start_time
     LIMIT 1",
    [$uid]
)[0] ?? null;

/* ---------- Action required ----------
   Only things the parishioner must act on or read:
   rejected payments, wedding documents to resubmit, rejected resource bookings.
   Approved bookings are NOT listed here; they appear under "Next appointment". */

$actionItems = [];

// 1. Rejected online payments
foreach (rows(
    $pdo,
    "SELECT id, reference_no, resource_id FROM appointments
     WHERE user_id = ? AND payment_method = 'online'
       AND payment_status = 'rejected' AND status = 'pending'
     ORDER BY created_at DESC LIMIT 3",
    [$uid]
) as $i) {
    $actionItems[] = [
        'type'   => 'payment',
        'label'  => 'Payment needs attention · ' . $i['reference_no'],
        'desc'   => 'The parish office flagged a problem with your online payment.',
        'href'   => booking_url($i),
        'button' => 'Review',
    ];
}

// 2. Wedding documents that must be resubmitted
foreach (rows(
    $pdo,
    "SELECT DISTINCT a.id, a.reference_no, a.created_at
     FROM appointments a
     JOIN wedding_document_reviews w ON w.appointment_id = a.id
     WHERE a.user_id = ? AND w.status = 'needs_resubmission'
     ORDER BY a.created_at DESC LIMIT 3",
    [$uid]
) as $i) {
    $actionItems[] = [
        'type'   => 'document',
        'label'  => 'Wedding document needs resubmission · ' . $i['reference_no'],
        'desc'   => 'One or more wedding documents need to be submitted again.',
        'href'   => 'appointment-details.php?id=' . (int)$i['id'],
        'button' => 'Review',
    ];
}

// 3. Rejected resource bookings (future dates only, so old ones clear themselves)
foreach (rows(
    $pdo,
    "SELECT a.id, a.reference_no, a.admin_note, a.appointment_date, a.resource_id,
            r.name AS resource_name
     FROM appointments a
     JOIN resources r ON r.id = a.resource_id
     WHERE a.user_id = ? AND a.service_id IS NULL
       AND a.status = 'rejected'
       AND a.appointment_date >= CURDATE()
     ORDER BY a.created_at DESC, a.id DESC LIMIT 3",
    [$uid]
) as $i) {
    $name = trim((string)$i['resource_name']) ?: 'Parish Resource';
    $note = trim((string)($i['admin_note'] ?? ''));

    $actionItems[] = [
        'type'   => 'resource-rejected',
        'label'  => $name . ' booking rejected · ' . $i['reference_no'],
        'desc'   => 'Your resource reservation for ' . nice_date($i['appointment_date']) . ' was rejected.'
                    . ($note !== '' ? ' Parish office note: ' . $note : ''),
        'href'   => booking_url($i),
        'button' => 'Review',
    ];
}

/* ---------- Announcements ---------- */

$ann = rows($pdo, "SELECT * FROM announcements ORDER BY published_at DESC LIMIT 3");

/* ---------- Page heading (used by includes/header.php) ---------- */

$firstName = explode(' ', trim((string)$u['full_name']))[0];
$pageTitle = 'Welcome, ' . $firstName . '.';
$eyebrow   = 'Parishioner Dashboard';
$pageVerse = [
    'text' => 'I was glad when they said unto me, Let us go into the house of the LORD.',
    'ref'  => 'Psalm 122:1',
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dashboard</title>
<link rel="stylesheet" href="../assets/css/style.css">
<style>
:root{
  --dash-ivory:#FFF9ED;
  --dash-white:#FFFEFA;
  --dash-cream:#F6E8C8;
  --dash-gold:#D4AF37;
  --dash-soft-gold:#E7CF82;
  --dash-brown:#3B2A1F;
  --dash-mid-brown:#5A4030;
  --dash-muted:#806F61;
  --dash-line:rgba(212,175,55,.28);
  --dash-shadow:0 12px 34px rgba(59,42,31,.07);
}

/* Dashboard content spacing */
.parish-dashboard-content{
  display:grid;
  gap:20px;
  padding-bottom:28px;
}

/* Summary cards */
.parish-dashboard-stats{
  display:grid;
  grid-template-columns:repeat(3,minmax(0,1fr));
  gap:16px;
}
.dashboard-stat-link{
  position:relative;
  display:flex;
  flex-direction:column;
  justify-content:space-between;
  min-height:128px;
  padding:22px !important;
  overflow:hidden;
  text-decoration:none !important;
  border:1px solid var(--dash-line) !important;
  border-radius:18px !important;
  background:linear-gradient(145deg,#FFFEFA 0%,#FFF9ED 100%) !important;
  box-shadow:var(--dash-shadow);
  transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease;
}
.dashboard-stat-link::after{
  content:"";
  position:absolute;
  right:-28px;
  top:-38px;
  width:105px;
  height:105px;
  border-radius:50%;
  background:rgba(212,175,55,.10);
}
.dashboard-stat-link:hover{
  transform:translateY(-2px);
  border-color:var(--dash-gold) !important;
  box-shadow:0 16px 38px rgba(59,42,31,.10);
}
.dashboard-stat-label{
  position:relative;
  z-index:1;
  color:var(--dash-mid-brown);
  font-size:13px;
  font-weight:700;
  letter-spacing:.01em;
}
.dashboard-stat-value{
  position:relative;
  z-index:1;
  margin-top:16px;
  color:var(--dash-brown);
  font-family:Georgia,"Times New Roman",serif;
  font-size:38px;
  line-height:1;
}
.dashboard-stat-link::before{
  content:"";
  position:absolute;
  left:22px;
  bottom:16px;
  width:34px;
  height:3px;
  border-radius:999px;
  background:var(--dash-gold);
}

/* Shared panels */
.dashboard-card{
  padding:24px !important;
  border:1px solid var(--dash-line) !important;
  border-radius:20px !important;
  background:var(--dash-white) !important;
  box-shadow:var(--dash-shadow);
}
.dashboard-panel-heading{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:16px;
  margin-bottom:20px;
  padding-bottom:15px;
  border-bottom:1px solid rgba(212,175,55,.20);
}
.dashboard-panel-heading h2{
  margin:0;
  color:var(--dash-brown);
  font-family:Georgia,"Times New Roman",serif;
  font-size:22px;
  line-height:1.2;
}
.dashboard-panel-link{
  flex:0 0 auto;
  color:#755719 !important;
  font-size:12px;
  font-weight:800;
  text-decoration:none;
}
.dashboard-panel-link:hover{text-decoration:underline}

/* Action required */
.dashboard-action-list{display:grid;gap:11px}
.dashboard-task{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:18px;
  padding:15px 16px;
  border:1px solid var(--dash-soft-gold);
  border-left:4px solid var(--dash-gold);
  border-radius:13px;
  background:#FFFDF8;
  color:var(--dash-brown);
  text-decoration:none;
  transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease;
}
.dashboard-task:hover{
  transform:translateY(-1px);
  border-color:var(--dash-gold);
  box-shadow:0 8px 22px rgba(59,42,31,.07);
}
.dashboard-task-content{min-width:0}
.dashboard-task-title{
  display:block;
  margin-bottom:4px;
  font-weight:800;
  line-height:1.4;
}
.dashboard-task-description{
  display:block;
  color:var(--dash-mid-brown);
  font-size:13px;
  line-height:1.55;
}
.dashboard-task-action{
  flex-shrink:0;
  color:#755719;
  font-size:12px;
  white-space:nowrap;
}
.dashboard-task.document{border-left-color:#95701F}
.dashboard-task.resource-rejected{border-left-color:#B95A50}

/* Main two-column area */
.parish-dashboard-panels{
  display:grid;
  grid-template-columns:minmax(0,1.55fr) minmax(260px,.75fr);
  gap:18px;
  align-items:stretch;
}
.parish-dashboard-panels > .card{
  height:100%;
  box-sizing:border-box;
}

/* Next appointment */
.next-appointment-body{
  display:grid;
  gap:16px;
}
.dashboard-next-title{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:14px;
  color:var(--dash-brown);
  font-family:Georgia,"Times New Roman",serif;
  font-size:24px;
  font-weight:700;
}
.next-appointment-meta{
  display:grid;
  grid-template-columns:repeat(2,minmax(0,1fr));
  gap:12px;
}
.next-meta-item{
  padding:13px 14px;
  border:1px solid rgba(212,175,55,.20);
  border-radius:12px;
  background:#FFFDF8;
}
.next-meta-label{
  display:block;
  margin-bottom:4px;
  color:#95701F;
  font-size:10px;
  font-weight:800;
  letter-spacing:.09em;
  text-transform:uppercase;
}
.next-meta-value{
  color:var(--dash-brown);
  font-size:13px;
  font-weight:700;
  line-height:1.45;
}
.next-appointment-note{
  margin:0;
  color:var(--dash-mid-brown);
  font-size:13px;
  line-height:1.55;
}
.dashboard-primary-link{
  display:inline-flex;
  align-items:center;
  justify-content:center;
  width:max-content;
  min-height:40px;
  padding:0 15px;
  border:1px solid #C9A646;
  border-radius:10px;
  background:#C9A646;
  color:#fff !important;
  font-size:12px;
  font-weight:800;
  text-decoration:none;
  box-shadow:0 5px 14px rgba(181,139,42,.14);
}
.dashboard-primary-link:hover{background:#B58B2A}

/* Quick actions */
.quick-actions{
  display:grid;
  gap:10px;
}
.quick-action-link{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:12px;
  min-height:48px;
  padding:0 15px;
  border:1px solid rgba(212,175,55,.32);
  border-radius:12px;
  background:#FFFDF8;
  color:var(--dash-brown) !important;
  font-size:13px;
  font-weight:800;
  text-decoration:none;
  transition:background .18s ease,border-color .18s ease,transform .18s ease;
}
.quick-action-link::after{
  content:"›";
  color:#B58B2A;
  font-family:Arial,sans-serif;
  font-size:22px;
  font-weight:400;
}
.quick-action-link:hover{
  transform:translateX(2px);
  border-color:var(--dash-gold);
  background:var(--dash-ivory);
}

/* Announcements */
.dashboard-announcements{
  display:grid;
  grid-template-columns:repeat(3,minmax(0,1fr));
  gap:14px;
}
.dashboard-announcement{
  position:relative;
  min-width:0;
  padding:18px;
  border:1px solid rgba(212,175,55,.24);
  border-radius:15px;
  background:#FFFDF8;
}
.dashboard-announcement::before{
  content:"";
  display:block;
  width:30px;
  height:3px;
  margin-bottom:13px;
  border-radius:999px;
  background:var(--dash-gold);
}
.dashboard-announcement-title{
  display:block;
  margin-bottom:6px;
  color:var(--dash-brown) !important;
  font-family:Georgia,"Times New Roman",serif;
  font-size:17px;
  font-weight:700;
  line-height:1.35;
  text-decoration:none;
}
.dashboard-announcement-title:hover{text-decoration:underline}
.dashboard-announcement-date{
  color:#95701F;
  font-size:11px;
  font-weight:700;
}
.dashboard-announcement p{
  margin:10px 0 0;
  color:var(--dash-mid-brown);
  font-size:13px;
  line-height:1.6;
}
.dashboard-empty{
  padding:20px;
  border:1px dashed var(--dash-soft-gold);
  border-radius:14px;
  background:#FFFDF8;
  color:var(--dash-muted);
  text-align:center;
}

/* Responsive */
@media(max-width:1050px){
  .parish-dashboard-panels{grid-template-columns:1fr}
  .dashboard-announcements{grid-template-columns:1fr 1fr}
}
@media(max-width:760px){
  .parish-dashboard-content{gap:15px}
  .parish-dashboard-stats{grid-template-columns:1fr}
  .dashboard-stat-link{min-height:105px;padding:18px !important}
  .dashboard-stat-value{font-size:32px}
  .dashboard-card{padding:18px !important;border-radius:16px !important}
  .dashboard-panel-heading{align-items:flex-start;margin-bottom:16px}
  .dashboard-panel-heading h2{font-size:20px}
  .dashboard-announcements{grid-template-columns:1fr}
  .next-appointment-meta{grid-template-columns:1fr}
}
@media(max-width:650px){
  .dashboard-task{flex-direction:column;align-items:flex-start;gap:10px}
  .dashboard-task-action{align-self:flex-end}
  .dashboard-next-title{align-items:flex-start;flex-direction:column;font-size:21px}
}
</style>
</head>

<body data-live-role="parishioner" data-live-page="dashboard">
<div class="shell">
<?php include 'includes/sidebar.php'; ?>

<main class="main">
<?php include 'includes/header.php'; ?>

<div class="parish-dashboard-content">

<!-- 1. Summary -->
<section class="grid stats parish-dashboard-stats">
<?php foreach ($stats as [$label, $count, $href]): ?>
  <a href="<?= e($href) ?>" class="card stat dashboard-stat-link">
    <span class="dashboard-stat-label"><?= e($label) ?></span>
    <strong class="dashboard-stat-value"><?= $count ?></strong>
  </a>
<?php endforeach; ?>
</section>

<!-- 2. Action required (only when something needs attention) -->
<?php if ($actionItems): ?>
<section class="card dashboard-card">
  <div class="dashboard-panel-heading">
    <h2>Action required</h2>
    <a class="dashboard-panel-link" href="notifications.php">Notifications →</a>
  </div>

  <div class="dashboard-action-list">
  <?php foreach ($actionItems as $i): ?>
    <a class="dashboard-task <?= e($i['type']) ?>" href="<?= e($i['href']) ?>">
      <span class="dashboard-task-content">
        <span class="dashboard-task-title"><?= e($i['label']) ?></span>
        <span class="dashboard-task-description"><?= e($i['desc']) ?></span>
      </span>
      <strong class="dashboard-task-action"><?= e($i['button']) ?> →</strong>
    </a>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- 3. Next appointment + Quick actions -->
<div class="dashboard-panels parish-dashboard-panels dashboard-gap">

  <section class="card dashboard-card">
    <div class="dashboard-panel-heading">
      <h2>Next appointment</h2>
      <a class="dashboard-panel-link" href="my-appointments.php">View all →</a>
    </div>

    <?php if ($next): ?>
      <div class="next-appointment-body">
        <div class="dashboard-next-title">
          <span><?= e(item_name($next)) ?></span>
          <span class="badge <?= e($next['status']) ?>"><?= e(ucfirst($next['status'])) ?></span>
        </div>

        <div class="next-appointment-meta">
          <div class="next-meta-item">
            <span class="next-meta-label">Schedule</span>
            <span class="next-meta-value">
              <?= nice_date($next['appointment_date']) ?><br>
              <?= nice_date($next['start_time'], 'g:i A') ?> – <?= nice_date($next['end_time'], 'g:i A') ?>
            </span>
          </div>
          <div class="next-meta-item">
            <span class="next-meta-label">Reference</span>
            <span class="next-meta-value"><?= e($next['reference_no']) ?></span>
          </div>
        </div>

        <p class="next-appointment-note">
          <?= $next['status'] === 'approved'
              ? 'Confirmed by the parish office.'
              : 'Waiting for parish office approval.' ?>
        </p>

        <a class="dashboard-primary-link" href="<?= e(booking_url($next)) ?>">
          <?= !empty($next['resource_id']) ? 'View booking →' : 'View appointment →' ?>
        </a>
      </div>
    <?php else: ?>
      <div class="dashboard-empty">No upcoming appointments or resource bookings.</div>
      <div style="margin-top:14px">
        <a class="dashboard-primary-link" href="book-service.php">Book service →</a>
      </div>
    <?php endif; ?>
  </section>

  <section class="card dashboard-card">
    <div class="dashboard-panel-heading">
      <h2>Quick actions</h2>
    </div>
    <div class="quick-actions">
      <a class="quick-action-link" href="book-service.php">Book a service</a>
      <a class="quick-action-link" href="<?= e($resourceBookingPage) ?>">Reserve a resource</a>
      <a class="quick-action-link" href="my-appointments.php">View all appointments</a>
    </div>
  </section>

</div>

<!-- 4. Announcements -->
<section class="card dashboard-card">
  <div class="dashboard-panel-heading">
    <h2>Latest announcements</h2>
    <a class="dashboard-panel-link" href="announcements.php">View all →</a>
  </div>

  <?php if (!$ann): ?>
    <div class="dashboard-empty">No announcements.</div>
  <?php else: ?>
    <div class="dashboard-announcements">
      <?php foreach ($ann as $n): ?>
        <article class="dashboard-announcement">
          <a class="dashboard-announcement-title" href="announcement-details.php?id=<?= (int)$n['id'] ?>">
            <?= e($n['title']) ?>
          </a>
          <div class="dashboard-announcement-date"><?= nice_date($n['published_at'], 'M j, Y') ?></div>
          <p><?= e(mb_strimwidth($n['content'], 0, 140, '…')) ?></p>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

</div>

</main>
</div>

<script src="../assets/js/script.js"></script>
<script src="../assets/js/live-updates.js"></script>
</body>
</html>