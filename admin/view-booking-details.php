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

/* Accept a new schedule proposed by the parish office. */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'accept_new_schedule'
) {
    verify_csrf();

    if (($b['status'] ?? '') !== 'rescheduled_pending') {
        flash('error', 'This schedule is no longer waiting for confirmation.');
        redirect('view-booking-details.php?id=' . $id);
    }

    try {
        $acceptedSchedule = date('F j, Y', strtotime((string)$b['appointment_date']))
            . ' at ' . date('g:i A', strtotime((string)$b['start_time']))
            . ' - ' . date('g:i A', strtotime((string)$b['end_time']));

        $update = $pdo->prepare(
            "UPDATE appointments
             SET status = 'approved'
             WHERE id = ?
               AND user_id = ?
               AND resource_id IS NOT NULL
               AND status = 'rescheduled_pending'"
        );
        $update->execute([$id, $u['id']]);

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The schedule was already updated or could not be found.');
        }

        // Save acceptance in the appointment history when the table is available.
        try {
            $history = $pdo->prepare(
                "INSERT INTO appointment_history (appointment_id, status, note, changed_by)
                 VALUES (?, 'approved', ?, ?)"
            );
            $history->execute([
                $id,
                'Parishioner accepted the new resource booking schedule: ' . $acceptedSchedule . '.',
                $u['id']
            ]);
        } catch (Throwable $historyError) {
            error_log('Resource booking acceptance history failed: ' . $historyError->getMessage());
        }

        // Notify parish administrators. A notification failure must not undo acceptance.
        try {
            $notify = $pdo->prepare(
                "INSERT INTO notifications (user_id, title, message)
                 SELECT id, ?, ? FROM users WHERE role IN ('admin', 'superadmin')"
            );
            $notify->execute([
                'New Schedule Accepted',
                'The parishioner accepted the new schedule for resource booking '
                    . $b['reference_no'] . '. Confirmed schedule: ' . $acceptedSchedule . '. Status: Approved.'
            ]);
        } catch (Throwable $notificationError) {
            error_log('Resource booking acceptance notification failed: ' . $notificationError->getMessage());
        }

        redirect('view-booking-details.php?id=' . $id . '&schedule_accepted=1');
    } catch (Throwable $ex) {
        error_log('Accept resource booking schedule failed: ' . $ex->getMessage());
        flash('error', 'Unable to accept the new schedule. Please try again.');
        redirect('view-booking-details.php?id=' . $id);
    }
}



/*
|--------------------------------------------------------------------------
| PARISHIONER RESUBMISSION AFTER RESOURCE BOOKING REJECTION
|--------------------------------------------------------------------------
| The admin can return a resource booking for correction or another schedule.
| The original appointment ID and reference number are retained.
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'resubmit_resource_booking'
) {
    verify_csrf();

    $mode = (string)($b['rejection_action'] ?? 'comply');
    if (($b['status'] ?? '') !== 'needs_action' || !in_array($mode, ['comply', 'reschedule'], true)) {
        flash('error', 'This resource booking is not currently waiting for your action.');
        redirect('view-booking-details.php?id=' . $id);
    }

    $response = trim((string)($_POST['parishioner_response'] ?? ''));
    $newDate = trim((string)($_POST['appointment_date'] ?? ''));
    $newStart = trim((string)($_POST['start_time'] ?? ''));
    $newEnd = trim((string)($_POST['end_time'] ?? ''));

    // Editable booking information is accepted only in the comply workflow.
    $celebrationType = trim((string)($_POST['celebration_type'] ?? ''));
    $requestorName = trim((string)($_POST['requestor_name'] ?? ''));
    $contactNumber = trim((string)($_POST['contact_number'] ?? ''));
    $emailAddress = trim((string)($_POST['email_address'] ?? ''));

    $uploadedAttachmentPath = null;

    try {
        if ($mode === 'comply') {
            if ($response === '') {
                throw new Exception('Please explain what you corrected or complied with.');
            }
            if ($celebrationType === '' || mb_strlen($celebrationType) > 150 ||
                preg_match('/^[\\p{L}\\p{N}\\s,.\\-\/#()]+$/u', $celebrationType) !== 1) {
                throw new Exception('Enter a valid type of celebration.');
            }
            if ($requestorName === '' || mb_strlen($requestorName) > 150 ||
                preg_match('/^[\\p{L}\\s]+$/u', $requestorName) !== 1) {
                throw new Exception('Requestor name may contain letters and spaces only.');
            }
            if (!preg_match('/^09\\d{9}$/', $contactNumber)) {
                throw new Exception('Contact number must start with 09 and contain exactly 11 digits.');
            }
            if ($emailAddress !== '' && !filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Please enter a valid email address.');
            }
        }

        // Optional supporting attachment for either comply or reschedule.
        if (isset($_FILES['resubmission_attachment']) &&
            ($_FILES['resubmission_attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['resubmission_attachment'];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new Exception('The attachment could not be uploaded. Please try again.');
            }
            if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
                throw new Exception('The attachment must not exceed 5 MB.');
            }
            if (!is_uploaded_file($file['tmp_name'] ?? '')) {
                throw new Exception('Invalid attachment upload.');
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);
            $allowed = [
                'application/pdf' => 'pdf',
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp'
            ];
            if (!isset($allowed[$mime])) {
                throw new Exception('Attachment must be a PDF, JPG, JPEG, PNG, or WEBP file.');
            }
            $uploadDir = dirname(__DIR__) . '/uploads/resource_resubmissions/';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                throw new Exception('Unable to create the attachment upload folder.');
            }
            $fileName = 'RB-' . $id . '-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
            if (!move_uploaded_file($file['tmp_name'], $uploadDir . $fileName)) {
                throw new Exception('Unable to save the attachment.');
            }
            $uploadedAttachmentPath = 'uploads/resource_resubmissions/' . $fileName;
        }

        $scheduleText = '';
        if ($mode === 'reschedule') {
            if ($newDate === '' || $newStart === '' || $newEnd === '') {
                throw new Exception('Please select a new date, start time, and end time.');
            }
            $dateObj = DateTime::createFromFormat('!Y-m-d', $newDate);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $newDate) {
                throw new Exception('Please select a valid booking date.');
            }
            if ($newDate < date('Y-m-d', strtotime('+7 days'))) {
                throw new Exception('Resource bookings must be resubmitted at least 1 week before the event.');
            }

            $start = new DateTime($newDate . ' ' . $newStart);
            $end = new DateTime($newDate . ' ' . $newEnd);
            $openAt = new DateTime($newDate . ' 10:00:00');
            $closeAt = new DateTime($newDate . ' 20:00:00');

            if ($end <= $start) {
                throw new Exception('End time must be later than start time.');
            }
            if ($start < $openAt || $end > $closeAt) {
                throw new Exception('Resource bookings are only allowed between 10:00 AM and 8:00 PM.');
            }

            // A two-hour preparation buffer is reserved before the booking.
            $blockedStart = (clone $start)->modify('-2 hours');
            $blockedEnd = clone $end;

            $conflict = $pdo->prepare("
                SELECT COUNT(*)
                FROM appointments
                WHERE id <> ?
                  AND resource_id = ?
                  AND appointment_date = ?
                  AND status IN ('pending','needs_action','resubmitted','rescheduled_pending','scheduled_pending','approved')
                  AND start_time < ?
                  AND end_time > ?
            ");
            $conflict->execute([
                $id, $b['resource_id'], $newDate,
                $blockedEnd->format('H:i:s'), $blockedStart->format('H:i:s')
            ]);
            if ((int)$conflict->fetchColumn() > 0) {
                throw new Exception('That resource is already occupied during the selected time or its 2-hour preparation period. Please choose another schedule.');
            }

            $weekday = (int)date('w', strtotime($newDate));
            $mass = $pdo->prepare("
                SELECT title FROM mass_schedules
                WHERE active = 1
                  AND ((mass_date = ?) OR (mass_date IS NULL AND weekday = ?))
                  AND start_time < ? AND end_time > ?
                LIMIT 1
            ");
            $mass->execute([$newDate, $weekday, $blockedEnd->format('H:i:s'), $blockedStart->format('H:i:s')]);
            if ($mass->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception('The selected schedule overlaps with a Holy Mass or its preparation period. Please choose another time.');
            }

            $event = $pdo->prepare("
                SELECT title FROM events
                WHERE event_date = ?
                  AND start_time IS NOT NULL AND end_time IS NOT NULL
                  AND start_time < ? AND end_time > ?
                LIMIT 1
            ");
            $event->execute([$newDate, $blockedEnd->format('H:i:s'), $blockedStart->format('H:i:s')]);
            if ($event->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception('The selected schedule overlaps with a parish event or its preparation period. Please choose another time.');
            }

            $scheduleText = ' New schedule: ' . date('F j, Y', strtotime($newDate))
                . ', ' . date('g:i A', strtotime($newStart))
                . '–' . date('g:i A', strtotime($newEnd)) . '.';
        }

        $pdo->beginTransaction();

        if ($mode === 'reschedule') {
            $update = $pdo->prepare("
                UPDATE appointments
                SET appointment_date = ?, start_time = ?, end_time = ?,
                    resubmission_attachment_path = COALESCE(?, resubmission_attachment_path),
                    status = 'resubmitted',
                    resubmitted_at = NOW(),
                    resubmission_count = COALESCE(resubmission_count, 0) + 1
                WHERE id = ? AND user_id = ? AND resource_id IS NOT NULL AND status = 'needs_action'
            ");
            $update->execute([$newDate, $newStart, $newEnd, $uploadedAttachmentPath, $id, $u['id']]);
        } else {
            $update = $pdo->prepare("
                UPDATE appointments
                SET celebration_type = ?, requestor_name = ?, contact_number = ?, email_address = ?,
                    resubmission_attachment_path = COALESCE(?, resubmission_attachment_path),
                    status = 'resubmitted',
                    resubmitted_at = NOW(),
                    resubmission_count = COALESCE(resubmission_count, 0) + 1
                WHERE id = ? AND user_id = ? AND resource_id IS NOT NULL AND status = 'needs_action'
            ");
            $update->execute([
                $celebrationType, $requestorName, $contactNumber,
                $emailAddress !== '' ? $emailAddress : null,
                $uploadedAttachmentPath, $id, $u['id']
            ]);
        }

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('This resource booking has already been resubmitted or is no longer awaiting action.');
        }

        $historyNote = $mode === 'reschedule'
            ? 'Parishioner selected another resource booking schedule and resubmitted the same reference.'
            : 'Parishioner complied with the requested correction and resubmitted the same resource booking.';
        if ($response !== '') {
            $historyNote .= ' Parishioner response: ' . $response;
        }
        $historyNote .= $scheduleText;
        if ($uploadedAttachmentPath !== null) {
            $historyNote .= ' Supporting attachment uploaded: ' . $uploadedAttachmentPath;
        }

        $history = $pdo->prepare("
            INSERT INTO appointment_history (appointment_id, status, note, changed_by)
            VALUES (?, 'resubmitted', ?, ?)
        ");
        $history->execute([$id, $historyNote, $u['id']]);

        $notificationMessage = 'Resource booking ' . $b['reference_no']
            . ' has been resubmitted by the parishioner and is ready for review.';
        if ($response !== '') {
            $notificationMessage .= ' Response: ' . $response;
        }
        $notificationMessage .= $scheduleText;
        if ($uploadedAttachmentPath !== null) {
            $notificationMessage .= ' A supporting attachment was uploaded.';
        }

        $notify = $pdo->prepare("
            INSERT INTO notifications (user_id, title, message)
            SELECT id, 'Resource Booking Resubmitted', ?
            FROM users WHERE role IN ('admin', 'superadmin')
        ");
        $notify->execute([$notificationMessage]);

        $pdo->commit();
        redirect('view-booking-details.php?id=' . $id . '&resubmitted=1');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Resource booking resubmission failed: ' . $ex->getMessage());
        flash('error', $ex instanceof Exception ? $ex->getMessage() : 'Unable to resubmit the resource booking. Please try again.');
        redirect('view-booking-details.php?id=' . $id . '#resource-action-required');
    }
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
.resource-action-card{margin-bottom:20px;border:2px solid var(--gold)}
.resource-action-card .action-note{padding:14px 16px;border:1px solid #e8c7c2;border-radius:13px;background:#fff4f2;color:#6f302a;line-height:1.55;margin:14px 0}
.resource-action-card .field{display:flex;flex-direction:column;gap:7px;margin-top:13px;color:var(--brown);font-weight:700}
.resource-action-card input,.resource-action-card textarea{width:100%;box-sizing:border-box;border:1px solid #dfd2b7;border-radius:11px;padding:12px;font:inherit;background:#fffefa;color:var(--brown)}
.resource-action-card textarea{min-height:100px;resize:vertical}
.resource-action-card .action-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.resource-action-card .action-submit{margin-top:16px}
@media(max-width:700px){.resource-action-card .action-grid{grid-template-columns:1fr}}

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


/* Schedule confirmation and success modals */
.schedule-modal-backdrop{
    display:none;position:fixed;inset:0;z-index:9999;
    background:rgba(25,20,16,.58);backdrop-filter:blur(5px);
    align-items:center;justify-content:center;padding:18px;
}
.schedule-modal-backdrop.is-open{display:flex}
.schedule-modal{
    width:min(100%,520px);background:var(--white);border:1px solid var(--soft);
    border-radius:22px;padding:30px;box-shadow:0 24px 70px rgba(0,0,0,.24);
    text-align:center;animation:scheduleModalIn .18s ease-out;
}
.schedule-modal-icon{
    width:58px;height:58px;margin:0 auto 16px;border-radius:50%;
    display:flex;align-items:center;justify-content:center;
    background:#fff2d2;color:#946b20;font-size:28px;font-weight:800;
}
.schedule-modal h2{margin:0 0 10px;color:var(--brown);font-size:25px}
.schedule-modal p{color:var(--brown2);line-height:1.6;margin:0 0 20px}
.schedule-modal-actions{display:flex;gap:10px;justify-content:center;flex-wrap:wrap}
.schedule-modal-actions .btn{min-width:150px}
.schedule-modal-close{
    position:absolute;right:14px;top:14px;border:0;background:#f5eddf;
    color:var(--brown);width:36px;height:36px;border-radius:50%;font-size:22px;cursor:pointer;
}
.schedule-modal-success .schedule-modal-icon{background:#e9f6e9;color:#28733a}
@keyframes scheduleModalIn{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:translateY(0) scale(1)}}
@media(max-width:480px){.schedule-modal{padding:25px 19px}.schedule-modal-actions{flex-direction:column}.schedule-modal-actions .btn{width:100%}}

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


    <?php if (($b['status'] ?? '') === 'rescheduled_pending'): ?>
        <div class="details-card" style="margin-bottom:20px;border:2px solid var(--gold)">
            <section class="details-section">
                <div class="eyebrow">Schedule changed by parish office</div>
                <h2>Please Confirm Your New Schedule</h2>
                <p>The parish office has proposed a new schedule for your resource reservation. Please review the updated details below.</p>

                <?php if (!empty($b['previous_appointment_date'])): ?>
                    <div class="detail-item" style="margin-bottom:14px">
                        <span class="detail-label">Previous Schedule</span>
                        <div class="detail-value">
                            <?= date('F d, Y', strtotime($b['previous_appointment_date'])) ?><br>
                            <?= date('g:i A', strtotime($b['previous_start_time'])) ?> – <?= date('g:i A', strtotime($b['previous_end_time'])) ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="detail-item" style="margin-bottom:16px">
                    <span class="detail-label">Proposed New Schedule</span>
                    <div class="detail-value">
                        <?= date('F d, Y', strtotime($b['appointment_date'])) ?><br>
                        <?= date('g:i A', strtotime($b['start_time'])) ?> – <?= date('g:i A', strtotime($b['end_time'])) ?>
                    </div>
                </div>

                <?php if (!empty($b['admin_reschedule_reason'])): ?>
                    <p><strong>Reason for rescheduling:</strong> <?= e($b['admin_reschedule_reason']) ?></p>
                <?php endif; ?>

                <button type="button" class="btn" style="width:100%;margin-top:10px"
                    onclick="openScheduleModal('acceptScheduleModal')">
                    ✓ Accept New Schedule
                </button>
            </section>
        </div>
    <?php endif; ?>

    <!-- Accept schedule confirmation modal -->
    <?php if (($b['status'] ?? '') === 'rescheduled_pending'): ?>
    <div class="schedule-modal-backdrop" id="acceptScheduleModal" role="dialog" aria-modal="true" aria-labelledby="acceptScheduleTitle">
        <div class="schedule-modal" style="position:relative">
            <button type="button" class="schedule-modal-close" aria-label="Close" onclick="closeScheduleModal('acceptScheduleModal')">&times;</button>
            <div class="schedule-modal-icon">?</div>
            <h2 id="acceptScheduleTitle">Accept New Schedule?</h2>
            <p>Please confirm that you agree to the new resource booking date and time proposed by the parish office.</p>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="accept_new_schedule">
                <div class="schedule-modal-actions">
                    <button type="button" class="btn light" onclick="closeScheduleModal('acceptScheduleModal')">Review Again</button>
                    <button type="submit" class="btn">Yes, Accept Schedule</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Schedule accepted success modal -->
    <?php if (isset($_GET['schedule_accepted'])): ?>
    <div class="schedule-modal-backdrop is-open" id="scheduleAcceptedModal" role="dialog" aria-modal="true" aria-labelledby="scheduleAcceptedTitle">
        <div class="schedule-modal schedule-modal-success" style="position:relative">
            <button type="button" class="schedule-modal-close" aria-label="Close" onclick="closeScheduleModal('scheduleAcceptedModal')">&times;</button>
            <div class="schedule-modal-icon">&#10003;</div>
            <h2 id="scheduleAcceptedTitle">New Schedule Accepted!</h2>
            <p>You have successfully accepted the new schedule. Your resource booking is now approved.</p>
            <div class="schedule-modal-actions">
                <button type="button" class="btn" onclick="closeScheduleModal('scheduleAcceptedModal'); window.history.replaceState({}, document.title, window.location.pathname + window.location.search.replace(/([?&])schedule_accepted=1(&|$)/, '$1').replace(/[?&]$/, ''))">Okay</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if (($b['status'] ?? '') === 'needs_action'): ?>
        <div class="details-card resource-action-card" id="resource-action-required">
            <section class="details-section">
                <div class="eyebrow">Action required by parish office</div>
                <h2><?= (($b['rejection_action'] ?? 'comply') === 'reschedule') ? 'Choose Another Resource Schedule' : 'Comply and Resubmit Your Booking' ?></h2>
                <p>The parish office returned this resource booking. Review the reason below, complete the requested action, and resubmit using the same reference number.</p>
                <?php if (!empty($b['admin_note'])): ?>
                    <div class="action-note"><strong>Admin's reason / instructions</strong><br><?= nl2br(e($b['admin_note'])) ?></div>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data" id="resourceResubmitForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="resubmit_resource_booking">

                    <?php if (($b['rejection_action'] ?? 'comply') === 'reschedule'): ?>
                        <div class="action-grid">
                            <label class="field">New booking date *
                                <input type="date" name="appointment_date" min="<?= e(date('Y-m-d', strtotime('+7 days'))) ?>" required>
                            </label>
                            <label class="field">Your response (optional)
                                <textarea name="parishioner_response" maxlength="1000" placeholder="Add a note for the parish office."></textarea>
                            </label>
                            <label class="field">New start time *
                                <select name="start_time" id="resubmitStartTime" required>
                                    <option value="">Tap to choose start time</option>
                                    <?php for ($minutes = 600; $minutes < 1200; $minutes += 30): ?>
                                        <?php $value = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60); ?>
                                        <option value="<?= e($value) ?>"><?= e(date('g:i A', strtotime($value))) ?></option>
                                    <?php endfor; ?>
                                </select>
                            </label>
                            <label class="field">New end time *
                                <select name="end_time" id="resubmitEndTime" required>
                                    <option value="">Choose start time first</option>
                                </select>
                            </label>
                        </div>
                        <p class="muted" style="margin-top:10px">Resource bookings must be made at least 1 week in advance, between 10:00 AM and 8:00 PM. The 2-hour preparation buffer and parish schedules will also be checked.</p>
                    <?php else: ?>
                        <h3 style="margin:14px 0 8px">Edit Booking Information</h3>
                        <div class="action-grid">
                            <label class="field">Type of celebration *
                                <input type="text" name="celebration_type" maxlength="150" required value="<?= e($b['celebration_type'] ?? '') ?>">
                            </label>
                            <label class="field">Requestor's name *
                                <input type="text" name="requestor_name" maxlength="150" required value="<?= e($b['requestor_name'] ?? '') ?>">
                            </label>
                            <label class="field">Contact number *
                                <input type="tel" name="contact_number" inputmode="numeric" minlength="11" maxlength="11" pattern="09[0-9]{9}" required value="<?= e($b['contact_number'] ?? '') ?>" placeholder="09XXXXXXXXX">
                            </label>
                            <label class="field">Email address
                                <input type="email" name="email_address" maxlength="190" value="<?= e($b['email_address'] ?? '') ?>" placeholder="example@email.com">
                            </label>
                        </div>
                        <label class="field">Your response / correction *
                            <textarea name="parishioner_response" maxlength="1000" required placeholder="Explain what you corrected or complied with, as requested by the parish office."></textarea>
                        </label>
                    <?php endif; ?>

                    <label class="field" style="margin-top:14px">Supporting attachment (optional)
                        <input type="file" name="resubmission_attachment" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp">
                        <small>Accepted formats: PDF, JPG, JPEG, PNG, WEBP. Maximum file size: 5 MB.</small>
                    </label>

                    <button type="submit" class="btn action-submit">Resubmit Resource Booking</button>
                </form>
            </section>
        </div>
    <?php elseif (($b['status'] ?? '') === 'resubmitted'): ?>
        <div class="details-card resource-action-card">
            <section class="details-section">
                <div class="eyebrow">Resubmitted</div>
                <h2>Booking Sent Back for Review</h2>
                <p>Your resource booking has been resubmitted to the parish office. Your reference number remains the same. Please wait for the administrator's next decision.</p>
            </section>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['resubmitted'])): ?>
        <div class="schedule-modal-backdrop is-open" id="resourceResubmittedModal" role="dialog" aria-modal="true">
            <div class="schedule-modal schedule-modal-success" style="position:relative">
                <div class="schedule-modal-icon">&#10003;</div>
                <h2>Resource Booking Resubmitted!</h2>
                <p>Your updated booking has been sent to the parish office for review.</p>
                <div class="schedule-modal-actions">
                    <button type="button" class="btn" onclick="closeScheduleModal('resourceResubmittedModal'); window.history.replaceState({}, document.title, window.location.pathname + '?id=<?= (int)$id ?>')">Okay</button>
                </div>
            </div>
        </div>
    <?php endif; ?>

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
<script>
function openScheduleModal(id) {
    const modal = document.getElementById(id);
    if (modal) {
        modal.classList.add('is-open');
        document.body.style.overflow = 'hidden';
    }
}
function closeScheduleModal(id) {
    const modal = document.getElementById(id);
    if (modal) {
        modal.classList.remove('is-open');
        document.body.style.overflow = '';
    }
}
document.querySelectorAll('.schedule-modal-backdrop').forEach(function (backdrop) {
    backdrop.addEventListener('click', function (event) {
        if (event.target === backdrop) closeScheduleModal(backdrop.id);
    });
});
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('.schedule-modal-backdrop.is-open').forEach(function (modal) {
            if (modal.id !== 'scheduleAcceptedModal') closeScheduleModal(modal.id);
        });
    }
});
</script>
<script src="../assets/js/script.js"></script>

<script>
/* Match the resource booking form: 30-minute start/end dropdowns. */
document.addEventListener('DOMContentLoaded', function () {
    const start = document.getElementById('resubmitStartTime');
    const end = document.getElementById('resubmitEndTime');
    if (!start || !end) return;

    const slots = [];
    for (let minutes = 600; minutes <= 1200; minutes += 30) {
        const h = Math.floor(minutes / 60);
        const m = minutes % 60;
        const value = String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0');
        const date = new Date(2000, 0, 1, h, m);
        const label = date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
        slots.push({ value, label });
    }

    function rebuildEndOptions() {
        const previous = end.value;
        end.innerHTML = '<option value="">' + (start.value ? 'Tap to choose end time' : 'Choose start time first') + '</option>';
        if (start.value) {
            slots.forEach(function (slot) {
                if (slot.value > start.value) {
                    const option = document.createElement('option');
                    option.value = slot.value;
                    option.textContent = slot.label;
                    end.appendChild(option);
                }
            });
        }
        end.value = Array.from(end.options).some(option => option.value === previous) ? previous : '';
    }

    start.addEventListener('change', rebuildEndOptions);
    rebuildEndOptions();
});
</script>

</body>
</html>