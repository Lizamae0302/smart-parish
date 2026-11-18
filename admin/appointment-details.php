<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';
require_once '../config/helpers.php';
require_role('admin', 'login.php');
date_default_timezone_set('Asia/Manila');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    http_response_code(400);
    exit('Invalid appointment ID.');
}

$stmt = $pdo->prepare("
    SELECT
        a.*,
        s.name AS service_name,
        s.description AS service_description,
        s.duration_minutes AS service_duration,
        s.fee AS service_fee,
        r.name AS resource_name,
        u.full_name AS parishioner_name,
        u.email AS parishioner_email
    FROM appointments a
    LEFT JOIN services s ON s.id = a.service_id
    LEFT JOIN resources r ON r.id = a.resource_id
    LEFT JOIN users u ON u.id = a.user_id
    WHERE a.id = ?
    LIMIT 1
");
$stmt->execute([$id]);
$a = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$a) {
    http_response_code(404);
    exit('Appointment not found.');
}

function display_value($value, string $fallback = '—'): string {
    $value = trim((string)$value);
    return $value !== '' ? e($value) : $fallback;
}

$serviceName = trim((string)($a['service_name'] ?? '')) ?: 'Parish Service';
$reference = trim((string)($a['reference_no'] ?? ''));
$status = strtolower(trim((string)($a['status'] ?? 'pending')));

$date = !empty($a['appointment_date'])
    ? date('F j, Y', strtotime((string)$a['appointment_date']))
    : '—';

$start = !empty($a['start_time'])
    ? date('g:i A', strtotime((string)$a['start_time']))
    : '—';

$end = !empty($a['end_time'])
    ? date('g:i A', strtotime((string)$a['end_time']))
    : '—';

$notes = trim((string)($a['notes'] ?? ''));
$paymentMethod = trim((string)($a['payment_method'] ?? ''));
$paymentStatus = trim((string)($a['payment_status'] ?? ''));
$receiptPath = trim((string)($a['receipt_path'] ?? ''));
$adminNote = trim((string)($a['admin_note'] ?? ''));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($serviceName) ?> Details</title>
<link rel="stylesheet" href="../assets/css/style.css">
<link rel="stylesheet" href="../assets/css/admin-booking-details.css">

<style>
.details-page{
    max-width:1100px;
    margin:0 auto;
    padding-bottom:40px;
}

.details-header{
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:18px;
    margin-bottom:20px;
}

.details-header h1{
    margin:5px 0 6px;
    color:#3B2A1F;
    font-size:clamp(26px,4vw,38px);
}

.reference{
    color:#95701F;
    font-weight:800;
}

.details-actions{
    display:flex;
    gap:10px;
    flex-wrap:wrap;
}

.details-card{
    background:#FFFEFA;
    border:1px solid #E7CF82;
    border-radius:18px;
    padding:22px;
    margin-bottom:18px;
    box-shadow:0 8px 24px rgba(59,42,31,.06);
}

.details-card h2{
    margin:0 0 16px;
    color:#3B2A1F;
    font-size:20px;
}

.details-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:0 24px;
}

.detail{
    padding:13px 0;
    border-bottom:1px solid #F0DFA5;
    min-width:0;
}

.detail.full{
    grid-column:1/-1;
}

.detail small{
    display:block;
    color:#95701F;
    font-size:11px;
    font-weight:800;
    letter-spacing:.08em;
    text-transform:uppercase;
    margin-bottom:5px;
}

.detail strong,
.detail span{
    display:block;
    color:#3B2A1F;
    line-height:1.55;
    overflow-wrap:anywhere;
}

.status{
    display:inline-flex !important;
    width:auto !important;
    padding:7px 11px;
    border-radius:999px;
    background:#F6E8C8;
    color:#594217 !important;
    font-weight:800;
    font-size:13px;
}

.status.approved{
    background:#e8f5ea;
    color:#27653a !important;
}

.status.rejected{
    background:#fdeaea;
    color:#9a2d2d !important;
}

.status.completed{
    background:#e9eef9;
    color:#334f83 !important;
}

.receipt{
    display:block;
    max-width:min(100%,460px);
    max-height:440px;
    object-fit:contain;
    border:1px solid #E7CF82;
    border-radius:14px;
    padding:8px;
    background:#fff;
    margin-top:12px;
}

@media(max-width:700px){
    .details-header{
        flex-direction:column;
    }

    .details-grid{
        grid-template-columns:1fr;
    }

    .detail.full{
        grid-column:auto;
    }

    .details-card{
        padding:17px;
    }
}

@media print{
    .sidebar,
    .topbar,
    .details-actions{
        display:none !important;
    }

    .shell,
    .main{
        display:block !important;
        margin:0 !important;
        padding:0 !important;
    }

    .details-page{
        max-width:none;
        padding:0;
    }

    .details-card{
        box-shadow:none;
        break-inside:avoid;
    }

    body{
        background:#fff !important;
    }
}
</style>
</head>

<body class="booking-detail-page">
<div class="shell">

<?php
if (file_exists(__DIR__ . '/includes/sidebar.php')) {
    include __DIR__ . '/includes/sidebar.php';
}
?>

<main class="main">

<?php
if (file_exists(__DIR__ . '/includes/header.php')) {
    include __DIR__ . '/includes/header.php';
}
?>

<header class="topbar">
    <div>
        <div class="eyebrow"><?= e($reference !== '' ? $reference : 'Appointment #' . $id) ?></div>
        <h1><?= e($serviceName) ?> details.</h1>
        <p class="muted">Review the <?= e(strtolower($serviceName)) ?> request and documents.</p>
    </div>
</header>

<div class="details-page">

    <div class="details-actions" style="justify-content:flex-end;margin-bottom:18px">
        <a href="appointments.php" class="btn light">← Back</a>
    </div>

    <section class="details-card">
        <h2>Booking summary</h2>

        <div class="details-grid">

            <div class="detail">
                <small>Reference Number</small>
                <strong><?= display_value($reference) ?></strong>
            </div>

            <div class="detail">
                <small>Status</small>
                <span class="status <?= e($status) ?>">
                    <?= e(ucfirst(str_replace('_',' ',$status))) ?>
                </span>
            </div>

            <div class="detail">
                <small>Service</small>
                <strong><?= e($serviceName) ?></strong>
            </div>

            <div class="detail">
                <small>Parishioner / Requestor</small>
                <span><?= display_value($a['parishioner_name'] ?? '') ?></span>
            </div>

            <div class="detail">
                <small>Date</small>
                <span><?= e($date) ?></span>
            </div>

            <div class="detail">
                <small>Time</small>
                <span><?= e($start) ?> – <?= e($end) ?></span>
            </div>

            <div class="detail">
                <small>Resource / Room</small>
                <span><?= display_value($a['resource_name'] ?? '', 'No specific resource') ?></span>
            </div>

            <div class="detail">
                <small>Account Email</small>
                <span><?= display_value($a['parishioner_email'] ?? '') ?></span>
            </div>

            <?php if (!empty($a['service_description'])): ?>
            <div class="detail full">
                <small>Service Description</small>
                <span><?= e($a['service_description']) ?></span>
            </div>
            <?php endif; ?>

        </div>
    </section>

    <section class="details-card">
        <h2>Submitted details</h2>

        <div class="details-grid">

            <div class="detail">
                <small>Duration</small>
                <span>
                    <?= isset($a['service_duration'])
                        ? (int)$a['service_duration'] . ' minutes'
                        : '—' ?>
                </span>
            </div>

            <div class="detail">
                <small>Service Fee</small>
                <span>
                    <?= isset($a['service_fee'])
                        ? '₱' . number_format((float)$a['service_fee'],2)
                        : '—' ?>
                </span>
            </div>

            <div class="detail full">
                <small>Notes / Special Details</small>
                <span>
                    <?= $notes !== ''
                        ? nl2br(e($notes))
                        : 'No additional notes.' ?>
                </span>
            </div>

        </div>
    </section>

    <section class="details-card">
        <h2>Payment information</h2>

        <div class="details-grid">

            <div class="detail">
                <small>Payment Method</small>
                <span><?= display_value($paymentMethod) ?></span>
            </div>

            <div class="detail">
                <small>Payment Status</small>
                <span><?= display_value($paymentStatus) ?></span>
            </div>

            <?php if ($receiptPath !== ''): ?>
            <div class="detail full">
                <small>Payment Receipt</small>

                <a
                    class="btn light"
                    href="../<?= e($receiptPath) ?>"
                    target="_blank"
                    rel="noopener"
                >
                    Open receipt
                </a>

                <?php if (preg_match('/\.(jpg|jpeg|png|webp)$/i',$receiptPath)): ?>
                    <img
                        class="receipt"
                        src="../<?= e($receiptPath) ?>"
                        alt="Payment receipt"
                    >
                <?php endif; ?>
            </div>
            <?php endif; ?>

        </div>
    </section>

    <?php if ($adminNote !== ''): ?>
    <section class="details-card">
        <h2>
            <?= $status === 'rejected'
                ? 'Rejection reason'
                : 'Administrator note' ?>
        </h2>

        <div class="detail full" style="border-bottom:0">
            <span><?= nl2br(e($adminNote)) ?></span>
        </div>
    </section>
    <?php endif; ?>

</div>
</main>
</div>

<script src="../assets/js/script.js"></script>
</body>
</html>
