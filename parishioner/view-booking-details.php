<?php
require '../config/db.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

$u = current_user();

$id = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    http_response_code(400);
    exit('Invalid booking request.');
}

$stmt = $pdo->prepare(
    "SELECT
        a.*,
        r.name AS resource_name,
        r.capacity AS resource_capacity
     FROM appointments a
     INNER JOIN resources r ON r.id = a.resource_id
     WHERE a.id = ?
       AND a.user_id = ?
       AND a.resource_id IS NOT NULL
     LIMIT 1"
);
$stmt->execute([$id, $u['id']]);
$b = $stmt->fetch();

if (!$b) {
    http_response_code(404);
    exit('Booking not found.');
}

function money_value($value): string {
    return '₱' . number_format((float)$value, 2);
}

function display_value($value, string $fallback = '—'): string {
    $value = trim((string)$value);
    return $value !== '' ? $value : $fallback;
}

/*
|--------------------------------------------------------------------------
| LOAD PAYMENT PROOF DIRECTLY
|--------------------------------------------------------------------------
| The uploads folder is blocked by Apache, so the details page reads the
| image from disk and embeds it as a data URI. This avoids the broken-image
| problem while keeping the upload folder private.
*/

$proofDataUri = '';
$proofMime = '';
$proofFileName = '';

if (!empty($b['receipt_path'])) {
    $storedPath = str_replace('\\', '/', trim((string)$b['receipt_path']));
    $allowedPrefix = 'uploads/payment_receipts/';

    if (strpos($storedPath, $allowedPrefix) === 0) {
        $projectRoot = realpath(dirname(__DIR__));
        $receiptDir = $projectRoot
            ? realpath($projectRoot . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'payment_receipts')
            : false;

        if ($receiptDir !== false) {
            $proofFileName = basename($storedPath);
            $candidate = realpath($receiptDir . DIRECTORY_SEPARATOR . $proofFileName);

            if (
                $candidate !== false &&
                is_file($candidate) &&
                strpos($candidate, $receiptDir . DIRECTORY_SEPARATOR) === 0
            ) {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($candidate);

                if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    $bytes = file_get_contents($candidate);

                    if ($bytes !== false) {
                        $proofMime = $mime;
                        $proofDataUri = 'data:' . $mime . ';base64,' . base64_encode($bytes);
                    }
                }
            }
        }
    }
}

/* Back link: resource bookings live under My Appointments > Resources tab. */
$backUrl = 'my-appointments.php?view=resources';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Booking Details</title>
<link rel="stylesheet" href="../assets/css/style.css?v=booking-details-20261014">
<style>
:root{
    --ivory:#FFF9ED;
    --gold:#D4AF37;
    --soft:#E7CF82;
    --brown:#3B2A1F;
    --brown2:#5A4030;
    --cream:#F6E8C8;
    --white:#FFFEFA;
}
.details-wrap{max-width:1050px;margin:0 auto;padding:8px 0 40px}
.details-top{display:flex;align-items:flex-start;justify-content:space-between;gap:18px;margin-bottom:20px}
.details-top h1{margin:4px 0 5px;color:var(--brown)}
.details-card{background:var(--white);border:1px solid var(--soft);border-radius:22px;overflow:hidden;box-shadow:0 16px 40px rgba(59,42,31,.07)}
.details-section{padding:24px}
.details-section + .details-section{border-top:1px solid #efe2c4}
.details-section h2{margin:0 0 16px;color:var(--brown);font-size:20px}
.details-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.detail-item{padding:14px 15px;border:1px solid #eadbb7;border-radius:14px;background:var(--ivory);min-width:0}
.detail-item.full{grid-column:1/-1}
.detail-label{display:block;margin-bottom:5px;color:#8b6c38;font-size:12px;font-weight:800;text-transform:uppercase;letter-spacing:.035em}
.detail-value{color:var(--brown);font-weight:650;overflow-wrap:anywhere}
.status-pill{display:inline-flex;padding:6px 11px;border-radius:999px;background:#fff4cc;border:1px solid var(--soft);font-weight:800;text-transform:capitalize}
.proof-frame{display:flex;align-items:center;justify-content:center;min-height:280px;padding:16px;border:1px solid var(--soft);border-radius:16px;background:var(--ivory)}
.proof-frame img{display:block;max-width:100%;max-height:650px;object-fit:contain;border-radius:10px;box-shadow:0 8px 24px rgba(59,42,31,.10)}
.no-proof{text-align:center;color:#756b61;padding:40px 10px}
.proof-actions{display:flex;justify-content:flex-end;margin-top:12px}
@media(max-width:700px){
    .details-top{flex-direction:column}
    .details-top-actions{width:100%;display:grid;grid-template-columns:1fr 1fr;gap:10px}
    .details-top-actions .btn{width:100%;box-sizing:border-box;text-align:center}
    .details-grid{grid-template-columns:1fr}.detail-item.full{grid-column:auto}
    .details-section{padding:17px}.proof-frame{min-height:180px;padding:10px}
}
@media(max-width:480px){
    .details-top-actions{grid-template-columns:1fr}
}

/* Printable booking slip */
.print-slip{display:none}

@media print{
    @page{size:A4;margin:12mm}

    html,body{
        background:#fff!important;
        color:#2b2119!important;
        font-family:Georgia,"Times New Roman",serif!important;
    }

    body *{visibility:hidden!important}

    .print-slip,.print-slip *{visibility:visible!important}

    .print-slip{
        display:block!important;
        position:absolute;
        inset:0;
        width:100%;
        box-sizing:border-box;
        background:#fff;
        color:#2b2119;
    }

    .print-slip-card{
        border:1.5px solid #b98a2e;
        padding:22px 24px;
        min-height:245mm;
        box-sizing:border-box;
    }

    .print-slip-header{
        text-align:center;
        padding-bottom:16px;
        margin-bottom:18px;
        border-bottom:2px solid #b98a2e;
    }

    .print-slip-cross{
        font-size:24px;
        line-height:1;
        margin-bottom:5px;
    }

    .print-slip-header h1{
        margin:0;
        font-size:22px;
        letter-spacing:.04em;
        text-transform:uppercase;
    }

    .print-slip-header h2{
        margin:5px 0 0;
        font-size:15px;
        font-weight:normal;
        letter-spacing:.12em;
        text-transform:uppercase;
    }

    .print-slip-reference{
        margin-top:10px;
        font-size:12px;
    }

    .print-slip-section{
        margin-top:18px;
        break-inside:avoid;
    }

    .print-slip-section h3{
        margin:0 0 9px;
        padding-bottom:5px;
        border-bottom:1px solid #d9c59a;
        font-size:14px;
        text-transform:uppercase;
        letter-spacing:.05em;
    }

    .print-slip-grid{
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:0 24px;
    }

    .print-slip-row{
        display:flex;
        justify-content:space-between;
        gap:14px;
        padding:7px 0;
        border-bottom:1px dotted #d8cdbb;
        font-size:12px;
    }

    .print-slip-row span:first-child{
        color:#6c5842;
        white-space:nowrap;
    }

    .print-slip-row strong{
        text-align:right;
        overflow-wrap:anywhere;
    }

    .print-slip-note{
        margin-top:24px;
        padding:11px 13px;
        border:1px solid #d9c59a;
        font-size:11px;
        line-height:1.5;
        text-align:center;
    }

    .print-slip-signatures{
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:50px;
        margin-top:42px;
        text-align:center;
        font-size:11px;
    }

    .print-slip-signature-line{
        border-top:1px solid #2b2119;
        padding-top:6px;
    }

    .print-slip-footer{
        margin-top:26px;
        text-align:center;
        font-size:10px;
        color:#6c5842;
    }
}
</style>
</head>
<body class="parishioner-dashboard-mobile">
<div class="shell">
<?php include 'includes/sidebar.php'; ?>
<main class="main">

<div class="details-wrap">
    <div class="details-top">
        <div>
            <div class="eyebrow">Resource Reservation</div>
            <h1>Booking Details</h1>
            <p class="muted">Reference <?= e($b['reference_no']) ?></p>
        </div>
        <div class="details-top-actions" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <button type="button" class="btn" onclick="window.print()">🖨 Print Slip</button>
            <a class="btn light" href="<?= e($backUrl) ?>">← Back to My Appointments</a>
        </div>
    </div>

    <div class="details-card">
        <section class="details-section">
            <h2>Requestor Information</h2>
            <div class="details-grid">
                <div class="detail-item">
                    <span class="detail-label">Requestor's Name</span>
                    <div class="detail-value"><?= e(display_value($b['requestor_name'])) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Type of Celebration</span>
                    <div class="detail-value"><?= e(display_value($b['celebration_type'])) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Contact Number</span>
                    <div class="detail-value"><?= e(display_value($b['contact_number'])) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Email Address</span>
                    <div class="detail-value"><?= e(display_value($b['email_address'], 'No email provided')) ?></div>
                </div>
            </div>
        </section>

        <section class="details-section">
            <h2>Schedule & Resource</h2>
            <div class="details-grid">
                <div class="detail-item">
                    <span class="detail-label">Resource</span>
                    <div class="detail-value"><?= e($b['resource_name']) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Resource Capacity</span>
                    <div class="detail-value"><?= (int)$b['resource_capacity'] ?> people</div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Date Booked</span>
                    <div class="detail-value"><?= date('F d, Y', strtotime($b['appointment_date'])) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Time</span>
                    <div class="detail-value"><?= date('g:i A', strtotime($b['start_time'])) ?> – <?= date('g:i A', strtotime($b['end_time'])) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Booking Status</span>
                    <div class="detail-value"><span class="status-pill"><?= e($b['status']) ?></span></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Created</span>
                    <div class="detail-value"><?= !empty($b['created_at']) ? date('F d, Y g:i A', strtotime($b['created_at'])) : '—' ?></div>
                </div>
            </div>
        </section>

        <section class="details-section">
            <h2>Payment Information</h2>
            <div class="details-grid">
                <div class="detail-item">
                    <span class="detail-label">Amount</span>
                    <div class="detail-value"><?= money_value($b['booking_amount'] ?? 0) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Payment Option</span>
                    <div class="detail-value"><?= e(ucfirst(display_value($b['payment_method'], 'Online'))) ?></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Payment Status</span>
                    <div class="detail-value"><span class="status-pill"><?= e(display_value($b['payment_status'], 'Pending')) ?></span></div>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Reference Number</span>
                    <div class="detail-value"><?= e($b['reference_no']) ?></div>
                </div>
            </div>
        </section>

        <section class="details-section">
            <h2>Proof of Payment</h2>
            <?php if ($proofDataUri !== ''): ?>
                <div class="proof-frame">
                    <img src="<?= e($proofDataUri) ?>" alt="Uploaded proof of payment">
                </div>
                <div class="proof-actions">
                    <a class="btn light"
                       href="<?= e($proofDataUri) ?>"
                       target="_blank"
                       rel="noopener"
                       download="<?= e($proofFileName) ?>">
                        Open Full Image
                    </a>
                </div>
            <?php elseif (!empty($b['receipt_path'])): ?>
                <div class="no-proof">
                    The payment proof is recorded in the database, but the image file could not be read.
                    <br><small><?= e($b['receipt_path']) ?></small>
                </div>
            <?php else: ?>
                <div class="no-proof">No proof of payment was uploaded for this booking.</div>
            <?php endif; ?>
        </section>
    </div>

    <!-- PRINT-ONLY BOOKING SLIP -->
    <section class="print-slip" aria-hidden="true">
        <div class="print-slip-card">
            <header class="print-slip-header">
                <div class="print-slip-cross">✝</div>
                <h1>San Vicente Ferrer Parish</h1>
                <h2>Resource Booking Slip</h2>
                <div class="print-slip-reference">
                    Reference No.: <strong><?= e($b['reference_no']) ?></strong>
                </div>
            </header>

            <div class="print-slip-section">
                <h3>Requestor Information</h3>
                <div class="print-slip-grid">
                    <div class="print-slip-row"><span>Requestor</span><strong><?= e(display_value($b['requestor_name'])) ?></strong></div>
                    <div class="print-slip-row"><span>Celebration</span><strong><?= e(display_value($b['celebration_type'])) ?></strong></div>
                    <div class="print-slip-row"><span>Contact No.</span><strong><?= e(display_value($b['contact_number'])) ?></strong></div>
                    <div class="print-slip-row"><span>Email</span><strong><?= e(display_value($b['email_address'], 'No email provided')) ?></strong></div>
                </div>
            </div>

            <div class="print-slip-section">
                <h3>Booking Information</h3>
                <div class="print-slip-grid">
                    <div class="print-slip-row"><span>Resource</span><strong><?= e($b['resource_name']) ?></strong></div>
                    <div class="print-slip-row"><span>Capacity</span><strong><?= (int)$b['resource_capacity'] ?> people</strong></div>
                    <div class="print-slip-row"><span>Date</span><strong><?= date('F d, Y', strtotime($b['appointment_date'])) ?></strong></div>
                    <div class="print-slip-row"><span>Time</span><strong><?= date('g:i A', strtotime($b['start_time'])) ?> – <?= date('g:i A', strtotime($b['end_time'])) ?></strong></div>
                    <div class="print-slip-row"><span>Booking Status</span><strong><?= e(ucfirst(display_value($b['status'], 'Pending'))) ?></strong></div>
                    <div class="print-slip-row"><span>Date Created</span><strong><?= !empty($b['created_at']) ? date('F d, Y g:i A', strtotime($b['created_at'])) : '—' ?></strong></div>
                </div>
            </div>

            <div class="print-slip-section">
                <h3>Payment Information</h3>
                <div class="print-slip-grid">
                    <div class="print-slip-row"><span>Amount</span><strong><?= money_value($b['booking_amount'] ?? 0) ?></strong></div>
                    <div class="print-slip-row"><span>Payment Method</span><strong><?= e(ucfirst(display_value($b['payment_method'], 'Online'))) ?></strong></div>
                    <div class="print-slip-row"><span>Payment Status</span><strong><?= e(ucfirst(display_value($b['payment_status'], 'Pending'))) ?></strong></div>
                    <div class="print-slip-row"><span>Reference No.</span><strong><?= e($b['reference_no']) ?></strong></div>
                </div>
            </div>

            <div class="print-slip-note">
                Please present this booking slip at the Parish Office. Keep the reference number for verification and follow-up.
                Any remaining balance must be settled at the Parish Office.
            </div>

            <div class="print-slip-signatures">
                <div class="print-slip-signature-line">Requestor's Signature</div>
                <div class="print-slip-signature-line">Parish Authorized Personnel</div>
            </div>

            <div class="print-slip-footer">
                San Vicente Ferrer Parish • Resource Reservation
            </div>
        </div>
    </section>
</div>

</main>
</div>
<script src="../assets/js/script.js"></script>
</body>
</html>