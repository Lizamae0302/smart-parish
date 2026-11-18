<?php
require '../config/db.php';
require_once '../config/mass_schedule.php';
require '../config/auth.php';
require_once '../config/mailer.php';

/*
|--------------------------------------------------------------------------
| TEXTBEE SMS CONFIGURATION
|--------------------------------------------------------------------------
| TextBee credentials are loaded from the private .env file.
| Never place the real API key or Device ID directly in this PHP file.
*/
require_once '../config/env.php';

define('TEXTBEE_API_KEY', (string) env('TEXTBEE_API_KEY', ''));
define('TEXTBEE_DEVICE_ID', (string) env('TEXTBEE_DEVICE_ID', ''));
define(
    'TEXTBEE_API_URL',
    (string) env(
        'TEXTBEE_API_URL',
        'https://api.textbee.dev/api/v1/gateway/send-sms'
    )
);

function normalizePhilippineMobile(string $phone): ?string
{
    $phone = trim($phone);

    if ($phone === '') {
        return null;
    }

    $phone = preg_replace('/[^\d+]/', '', $phone) ?? '';

    if (preg_match('/^\+639\d{9}$/', $phone)) {
        return $phone;
    }

    if (preg_match('/^639\d{9}$/', $phone)) {
        return '+' . $phone;
    }

    if (preg_match('/^09\d{9}$/', $phone)) {
        return '+63' . substr($phone, 1);
    }

    return null;
}

function sendTextBeeSMS(string $phone, string $message): bool
{
    $recipient = normalizePhilippineMobile($phone);

    if ($recipient === null) {
        error_log('Smart Parish TextBee SMS skipped: invalid Philippine mobile number.');
        return false;
    }

    if (
        TEXTBEE_API_KEY === '' ||
        TEXTBEE_API_KEY === 'PUT_YOUR_TEXTBEE_API_KEY_HERE'
    ) {
        error_log('Smart Parish TextBee SMS skipped: API key is not configured.');
        return false;
    }

    if (!function_exists('curl_init')) {
        error_log('Smart Parish TextBee SMS failed: PHP cURL extension is not enabled.');
        return false;
    }

    $payload = [
        'recipients' => [$recipient],
        'message'    => $message
    ];

    if (
        TEXTBEE_DEVICE_ID !== '' &&
        TEXTBEE_DEVICE_ID !== 'PUT_YOUR_TEXTBEE_DEVICE_ID_HERE'
    ) {
        $payload['deviceId'] = TEXTBEE_DEVICE_ID;
    }

    $ch = curl_init(TEXTBEE_API_URL);

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'x-api-key: ' . TEXTBEE_API_KEY
        ],
        CURLOPT_POSTFIELDS     => json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($response === false || $curlError !== '') {
        error_log('Smart Parish TextBee SMS cURL error: ' . $curlError);
        return false;
    }

    $decoded = json_decode((string)$response, true);

    if ($httpCode < 200 || $httpCode >= 300) {
        $apiError = is_array($decoded)
            ? (string)($decoded['error'] ?? $decoded['message'] ?? '')
            : '';

        error_log(
            'Smart Parish TextBee SMS failed. HTTP ' .
            $httpCode .
            ($apiError !== '' ? ' - ' . $apiError : '') .
            ' Response: ' .
            $response
        );

        return false;
    }

    return true;
}




require_role('admin', 'login.php');

date_default_timezone_set('Asia/Manila');
$u = current_user();

// Load the GCash details configured in Admin > Payment Settings.
$pdo->exec("INSERT IGNORE INTO payment_settings(id) VALUES(1)");
$paymentSettings = $pdo->query("SELECT * FROM payment_settings WHERE id=1")->fetch(PDO::FETCH_ASSOC) ?: [];

function resource_booking_upload(array $file, string $referenceNo): string {
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Proof of payment is required.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new Exception('Proof of payment must not exceed 5 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($allowed[$mime])) {
        throw new Exception('Proof of payment must be JPG, JPEG, PNG, or WEBP.');
    }

    $uploadDir = dirname(__DIR__) . '/uploads/payment_receipts/';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new Exception('Unable to create the payment receipt upload folder.');
    }

    $filename = $referenceNo . '-' . bin2hex(random_bytes(5)) . '.' . $allowed[$mime];
    $target = $uploadDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $target)) {
        throw new Exception('Unable to upload the proof of payment.');
    }

    return 'uploads/payment_receipts/' . $filename;
}


/*
|--------------------------------------------------------------------------
| AJAX: BLOCKED RESOURCE TIMES FOR SELECTED DATE
|--------------------------------------------------------------------------
| Returns:
| - active bookings for the selected resource (including 2-hour preparation)
| - all active Mass schedules for the selected date
| - parish events for the selected date
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['ajax'] ?? '') === 'booked_resource_times'
) {
    header('Content-Type: application/json; charset=utf-8');

    $resourceId = (int)($_GET['resource_id'] ?? 0);
    $bookingDate = trim($_GET['date'] ?? '');

    if ($resourceId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate)) {
        echo json_encode(['ok' => false, 'bookings' => []]);
        exit;
    }

    $blocked = [];

    // Existing bookings for this resource. A hall is blocked beginning
    // two hours before the booked start time for preparation.
    $stmt = $pdo->prepare(
        "SELECT start_time, end_time, status
         FROM appointments
         WHERE resource_id=?
           AND appointment_date=?
           AND status NOT IN ('completed','rejected','cancelled')
         ORDER BY start_time ASC"
    );
    $stmt->execute([$resourceId, $bookingDate]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $actualStart = substr((string)$row['start_time'], 0, 5);
        $prepStart = date('H:i', strtotime($bookingDate . ' ' . $actualStart . ' -2 hours'));
        $end = substr((string)$row['end_time'], 0, 5);
        $blocked[] = [
            'start' => $actualStart,
            'block_start' => $prepStart,
            'end' => $end,
            'start_label' => date('g:i A', strtotime($prepStart)),
            'end_label' => date('g:i A', strtotime($end)),
            'status' => ucfirst((string)$row['status']),
            'type' => 'booking',
            'label' => 'Existing resource booking (includes 2-hour preparation)'
        ];
    }

    // Mass schedules are global blocks for every resource.
    $weekday = (int)date('w', strtotime($bookingDate)); // 0 Sunday ... 6 Saturday
    $massStmt = $pdo->prepare(
        "SELECT title, start_time, end_time
         FROM mass_schedules
         WHERE active=1
           AND ((mass_date = ?) OR (mass_date IS NULL AND weekday = ?))
         ORDER BY start_time ASC"
    );
    $massStmt->execute([$bookingDate, $weekday]);
    foreach ($massStmt->fetchAll(PDO::FETCH_ASSOC) as $mass) {
        $blocked[] = [
            'start' => substr((string)$mass['start_time'], 0, 5),
            'block_start' => substr((string)$mass['start_time'], 0, 5),
            'end' => substr((string)$mass['end_time'], 0, 5),
            'start_label' => date('g:i A', strtotime($mass['start_time'])),
            'end_label' => date('g:i A', strtotime($mass['end_time'])),
            'status' => 'Mass',
            'type' => 'mass',
            'label' => trim((string)($mass['title'] ?? '')) ?: 'Holy Mass'
        ];
    }

    // Parish events are also global blocks for every resource.
    $eventStmt = $pdo->prepare(
        "SELECT title, start_time, end_time
         FROM events
         WHERE event_date=?
           AND start_time IS NOT NULL
           AND end_time IS NOT NULL
         ORDER BY start_time ASC"
    );
    $eventStmt->execute([$bookingDate]);
    foreach ($eventStmt->fetchAll(PDO::FETCH_ASSOC) as $event) {
        $blocked[] = [
            'start' => substr((string)$event['start_time'], 0, 5),
            'block_start' => substr((string)$event['start_time'], 0, 5),
            'end' => substr((string)$event['end_time'], 0, 5),
            'start_label' => date('g:i A', strtotime($event['start_time'])),
            'end_label' => date('g:i A', strtotime($event['end_time'])),
            'status' => 'Event',
            'type' => 'event',
            'label' => trim((string)($event['title'] ?? '')) ?: 'Parish event'
        ];
    }

    usort($blocked, static function (array $a, array $b): int {
        return strcmp((string)$a['block_start'], (string)$b['block_start']);
    });

    echo json_encode(['ok' => true, 'bookings' => $blocked], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Send a resource-booking status notification to the parishioner.
 * Uses the same notifications table as the regular appointment notifications.
 */
function send_resource_booking_notification(PDO $pdo, int $appointmentId, string $status, string $adminNote = ''): void {
    $stmt = $pdo->prepare(
        "SELECT a.id, a.user_id, a.reference_no, a.appointment_date, a.start_time, a.end_time,
                a.requestor_name, a.celebration_type, a.email_address, a.contact_number,
                r.name AS resource_name, u.full_name AS user_name, u.email AS user_email
         FROM appointments a
         INNER JOIN resources r ON r.id = a.resource_id
         LEFT JOIN users u ON u.id = a.user_id
         WHERE a.id = ?
           AND a.resource_id IS NOT NULL
         LIMIT 1"
    );
    $stmt->execute([$appointmentId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$booking || empty($booking['user_id'])) {
        return;
    }

    $resourceName = trim((string)($booking['resource_name'] ?? 'Resource')) ?: 'Resource';
    $referenceNo = trim((string)($booking['reference_no'] ?? ''));
    $dateLabel = !empty($booking['appointment_date'])
        ? date('F j, Y', strtotime((string)$booking['appointment_date']))
        : '—';
    $startLabel = !empty($booking['start_time'])
        ? date('g:i A', strtotime((string)$booking['start_time']))
        : '—';
    $endLabel = !empty($booking['end_time'])
        ? date('g:i A', strtotime((string)$booking['end_time']))
        : '—';

    $status = strtolower(trim($status));
    $statusLabel = ucfirst($status);
    $title = $resourceName . ' — ' . $statusLabel;

    if ($status === 'approved') {
        $message =
            'Your resource booking ' . $referenceNo . ' for ' . $resourceName . " is now approved.\n" .
            'Schedule: ' . $dateLabel . ', ' . $startLabel . '–' . $endLabel . ".\n" .
            'Next step: Please follow the parish office instructions and keep your booking reference for your reservation.';
    } elseif ($status === 'rejected') {
        $message =
            'Your resource booking ' . $referenceNo . ' for ' . $resourceName . " is now rejected.\n" .
            'Schedule: ' . $dateLabel . ', ' . $startLabel . '–' . $endLabel . ".\n" .
            ($adminNote !== '' ? 'Parish office note: ' . $adminNote . "\n" : '') .
            'Next step: Review the rejection reason and contact the parish office before submitting another request.';
    } elseif ($status === 'completed') {
        $message =
            'Your resource booking ' . $referenceNo . ' for ' . $resourceName . " has been completed.\n" .
            'Schedule: ' . $dateLabel . ', ' . $startLabel . '–' . $endLabel . ".\n" .
            'Thank you for using the parish resource booking service.';
    } else {
        $message =
            'Your resource booking ' . $referenceNo . ' for ' . $resourceName . ' was updated to ' . $statusLabel . '.';
    }

    $insert = $pdo->prepare(
        'INSERT INTO notifications (user_id, title, message) VALUES (?, ?, ?)'
    );
    $insert->execute([
        (int)$booking['user_id'],
        $title,
        $message
    ]);

    /*
    |--------------------------------------------------------------------------
    | EMAIL NOTIFICATION
    |--------------------------------------------------------------------------
    | Prefer the email entered in the resource booking. If it is empty, use
    | the parishioner's account email, matching the regular appointments flow.
    */
    $recipientEmail = trim((string)($booking['email_address'] ?? ''));
    if ($recipientEmail === '') {
        $recipientEmail = trim((string)($booking['user_email'] ?? ''));
    }

    $recipientName = trim((string)($booking['requestor_name'] ?? ''));
    if ($recipientName === '') {
        $recipientName = trim((string)($booking['user_name'] ?? 'Parishioner'));
    }

    if ($recipientEmail !== '' && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        $emailMessage =
            $message . "\n\n" .
            'Reference No.: ' . ($referenceNo !== '' ? $referenceNo : '—') . "\n" .
            'Resource: ' . $resourceName . "\n" .
            'Celebration: ' . (trim((string)($booking['celebration_type'] ?? '')) ?: '—') . "\n" .
            'Date: ' . $dateLabel . "\n" .
            'Time: ' . $startLabel . ' - ' . $endLabel;

        $emailSent = sendEmail(
            $recipientEmail,
            $recipientName,
            $title,
            $emailMessage
        );

        // Do not undo the booking status update if Gmail temporarily fails.
        if (!$emailSent) {
            error_log(
                'Smart Parish resource booking email failed for ' .
                ($referenceNo !== '' ? $referenceNo : ('appointment #' . $appointmentId)) .
                ' to ' . $recipientEmail
            );
        }
    } else {
        error_log(
            'Smart Parish resource booking email skipped: no valid email for ' .
            ($referenceNo !== '' ? $referenceNo : ('appointment #' . $appointmentId))
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TEXTBEE SMS NOTIFICATION
    |--------------------------------------------------------------------------
    | Send the SMS ONLY to the contact number entered for this resource booking.
    | Do not fall back to the parishioner's account/profile number.
    */
    $recipientPhone = trim((string)($booking['contact_number'] ?? ''));

    if ($recipientPhone !== '') {
        $smsMessage =
            "SMART PARISH\n" .
            $message . "\n" .
            'Reference: ' . ($referenceNo !== '' ? $referenceNo : '—');

        $smsSent = sendTextBeeSMS($recipientPhone, $smsMessage);

        // Do not undo the booking status update if TextBee temporarily fails.
        if (!$smsSent) {
            error_log(
                'Smart Parish resource booking SMS failed for ' .
                ($referenceNo !== '' ? $referenceNo : ('appointment #' . $appointmentId)) .
                ' to ' . $recipientPhone
            );
        }
    } else {
        error_log(
            'Smart Parish resource booking SMS skipped: no booking contact number for ' .
            ($referenceNo !== '' ? $referenceNo : ('appointment #' . $appointmentId))
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $name = trim($_POST['name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $cap = max(1, (int)($_POST['capacity'] ?? 1));

        if ($name === '') {
            flash('error', 'Resource name is required.');
        } elseif ($id) {
            $pdo->prepare('UPDATE resources SET name=?, description=?, capacity=? WHERE id=?')
                ->execute([$name, $desc, $cap, $id]);
            log_activity($pdo, $u['id'], 'Updated resource', $name);
            flash('success', 'Resource updated successfully.');
        } else {
            $pdo->prepare('INSERT INTO resources(name,description,capacity) VALUES(?,?,?)')
                ->execute([$name, $desc, $cap]);
            log_activity($pdo, $u['id'], 'Added resource', $name);
            flash('success', 'Resource added successfully.');
        }

    } elseif ($action === 'book') {
        $resourceId = (int)($_POST['resource_id'] ?? 0);
        $celebrationType = trim($_POST['celebration_type'] ?? '');
        $requestorName = trim($_POST['requestor_name'] ?? '');
        $contactNumber = trim($_POST['contact_number'] ?? '');
        $emailAddress = trim($_POST['email_address'] ?? '');
        $bookingDate = trim($_POST['booking_date'] ?? '');
        $startTime = trim($_POST['start_time'] ?? '');
        $endTime = trim($_POST['end_time'] ?? '');
        $amount = '1000.00';
        $paymentMethod = 'online';

        $resourceStmt = $pdo->prepare('SELECT * FROM resources WHERE id=? AND is_deleted=0 LIMIT 1');
        $resourceStmt->execute([$resourceId]);
        $resource = $resourceStmt->fetch();

        try {
            if (!$resource || $resource['status'] !== 'available') {
                throw new Exception('Please select an available resource.');
            }
            if ($celebrationType === '') throw new Exception('Type of celebration is required.');
            if ($requestorName === '') throw new Exception('Requestor name is required.');
            if ($contactNumber === '') throw new Exception('Contact number is required.');
            if (!preg_match('/^\d{11}$/', $contactNumber)) {
                throw new Exception('Contact number must contain exactly 11 digits.');
            }
            if ($emailAddress !== '' && !filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Please enter a valid email address.');
            }
            if ($bookingDate === '') throw new Exception('Booking date is required.');
            if ($startTime === '' || $endTime === '') throw new Exception('Start time and end time are required.');
            if (strtotime($bookingDate) < strtotime(date('Y-m-d'))) {
                throw new Exception('You cannot book a resource for a past date.');
            }

            // Events Hall / resource reservations must be made at least 1 week before.
            $minimumBookingDate = date('Y-m-d', strtotime('+7 days'));
            if ($bookingDate < $minimumBookingDate) {
                throw new Exception('Events Hall/resource bookings must be made at least 1 week before the event.');
            }

            $start = new DateTime($bookingDate . ' ' . $startTime);
            $end = new DateTime($bookingDate . ' ' . $endTime);
            if ($end <= $start) throw new Exception('End time must be later than start time.');

            if ($amount === '' || !is_numeric($amount) || (float)$amount <= 0) {
                throw new Exception('Please enter a valid payment amount.');
            }

            /*
             * MASS / PARISH EVENT CONFLICT:
             * The hall is considered occupied starting 2 hours before the event
             * because both halls require preparation time.
             */
            $preparationStart = (clone $start)->modify('-2 hours');
            $blockedStart = $preparationStart->format('H:i:s');
            $blockedEnd = $end->format('H:i:s');

            if ($mass = mass_conflict($pdo, $bookingDate, $blockedStart, $blockedEnd)) {
                throw new Exception(
                    'This schedule, including the 2-hour preparation period, overlaps with ' .
                    (trim((string)($mass['title'] ?? '')) ?: 'Holy Mass') . ' (' .
                    date('g:i A', strtotime((string)$mass['start_time'])) . '–' .
                    date('g:i A', strtotime((string)$mass['end_time'])) .
                    '). Please choose another time.'
                );
            }

            $eventConflict = $pdo->prepare(
                "SELECT title, start_time, end_time
                 FROM events
                 WHERE event_date=?
                   AND start_time IS NOT NULL
                   AND end_time IS NOT NULL
                   AND start_time < ?
                   AND end_time > ?
                 ORDER BY start_time ASC
                 LIMIT 1"
            );
            $eventConflict->execute([$bookingDate, $blockedEnd, $blockedStart]);
            if ($event = $eventConflict->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception(
                    'This schedule, including the 2-hour preparation period, overlaps with the parish event "' .
                    (trim((string)($event['title'] ?? '')) ?: 'Scheduled event') . '" (' .
                    date('g:i A', strtotime((string)$event['start_time'])) . '–' .
                    date('g:i A', strtotime((string)$event['end_time'])) . ').'
                );
            }

            /*
             * NO DOUBLE BOOKING:
             * Keep the same resource/date/time occupied until the existing
             * booking is completed, rejected, or cancelled.
             */
            $conflict = $pdo->prepare(
                "SELECT id, reference_no, start_time, end_time, status
                 FROM appointments
                 WHERE resource_id=?
                   AND appointment_date=?
                   AND status NOT IN ('completed','rejected','cancelled')
                   AND start_time < ?
                   AND end_time > ?
                 LIMIT 1"
            );
            $conflict->execute([
                $resourceId,
                $bookingDate,
                $blockedEnd,
                $blockedStart
            ]);

            $existingBooking = $conflict->fetch(PDO::FETCH_ASSOC);

            if ($existingBooking) {
                $busyFrom = date('g:i A', strtotime($existingBooking['start_time']));
                $busyTo = date('g:i A', strtotime($existingBooking['end_time']));

                throw new Exception(
                    'This resource is already booked on ' .
                    date('F j, Y', strtotime($bookingDate)) .
                    ' from ' . $busyFrom . ' to ' . $busyTo .
                    '. This includes the required 2-hour preparation period. Please choose another available time. This schedule can be booked again after the existing booking is completed, rejected, or cancelled.'
                );
            }

            $referenceNo = 'RB-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $receiptPath = resource_booking_upload($_FILES['payment_proof'] ?? [], $referenceNo);

            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "INSERT INTO appointments
                    (reference_no,user_id,service_id,resource_id,requestor_name,contact_number,email_address,
                     celebration_type,booking_amount,appointment_date,start_time,end_time,notes,status,
                     payment_method,receipt_path,payment_status)
                    VALUES (?,?,NULL,?,?,?,?,?,?,?,?,?,?,'pending',?,?,'pending')"
                );

                $stmt->execute([
                    $referenceNo,
                    $u['id'],
                    $resourceId,
                    $requestorName,
                    $contactNumber,
                    $emailAddress !== '' ? $emailAddress : null,
                    $celebrationType,
                    number_format((float)$amount, 2, '.', ''),
                    $bookingDate,
                    $start->format('H:i:s'),
                    $end->format('H:i:s'),
                    'Resource booking for ' . $resource['name'],
                    $paymentMethod,
                    $receiptPath
                ]);

                log_activity($pdo, $u['id'], 'Booked resource', $resource['name'] . ' - ' . $referenceNo);
                $pdo->commit();
                flash('success', 'Resource booked successfully. Reference: ' . $referenceNo . '. It is now reflected in Booked Appointments below. Payment proof is pending verification.');
            } catch (Throwable $dbError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $diskPath = dirname(__DIR__) . '/' . $receiptPath;
                if (is_file($diskPath)) @unlink($diskPath);
                throw $dbError;
            }

        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }

    } elseif ($action === 'approve_booking' && $id) {
        $stmt = $pdo->prepare(
            "UPDATE appointments
             SET status='approved',
                 admin_note=NULL
             WHERE id=?
               AND resource_id IS NOT NULL
               AND status='pending'"
        );
        $stmt->execute([$id]);

        if ($stmt->rowCount()) {
            send_resource_booking_notification($pdo, $id, 'approved');
            log_activity($pdo, $u['id'], 'Approved resource booking', 'Appointment #' . $id);
            flash('success', 'Resource booking approved successfully.');
        } else {
            flash('error', 'The booking could not be approved or is no longer pending.');
        }

    } elseif ($action === 'reject_booking' && $id) {
        $reason = trim($_POST['rejection_reason'] ?? '');

        if ($reason === '') {
            flash('error', 'Please enter a reason for rejection.');
        } else {
            $stmt = $pdo->prepare(
                "UPDATE appointments
                 SET status='rejected',
                     admin_note=?
                 WHERE id=?
                   AND resource_id IS NOT NULL
                   AND status='pending'"
            );
            $stmt->execute([$reason, $id]);

            if ($stmt->rowCount()) {
                send_resource_booking_notification($pdo, $id, 'rejected', $reason);
                log_activity($pdo, $u['id'], 'Rejected resource booking', 'Appointment #' . $id . ' - ' . $reason);
                flash('success', 'Resource booking rejected.');
            } else {
                flash('error', 'The booking could not be rejected or is no longer pending.');
            }
        }

    } elseif ($action === 'complete_booking' && $id) {
        $stmt = $pdo->prepare(
            "UPDATE appointments
             SET status='completed'
             WHERE id=?
               AND resource_id IS NOT NULL
               AND status='approved'"
        );
        $stmt->execute([$id]);

        if ($stmt->rowCount()) {
            send_resource_booking_notification($pdo, $id, 'completed');
            log_activity($pdo, $u['id'], 'Completed resource booking', 'Appointment #' . $id);
            flash('success', 'Resource booking marked as completed. The schedule is available for booking again.');
        } else {
            flash('error', 'Only an approved resource booking can be marked as completed.');
        }

    } elseif ($action === 'delete_booking' && $id) {
        $bookingStmt = $pdo->prepare(
            "SELECT a.reference_no, r.name AS resource_name
             FROM appointments a
             LEFT JOIN resources r ON r.id=a.resource_id
             WHERE a.id=? AND a.resource_id IS NOT NULL AND a.service_id IS NULL
             LIMIT 1"
        );
        $bookingStmt->execute([$id]);
        $bookingToDelete = $bookingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$bookingToDelete) {
            flash('error', 'Resource booking not found or it has already been deleted.');
        } else {
            try {
                $pdo->beginTransaction();

                try {
                    $pdo->prepare('DELETE FROM appointment_history WHERE appointment_id=?')->execute([$id]);
                } catch (Throwable $ignored) {
                    // appointment_history is optional.
                }

                $deleteStmt = $pdo->prepare(
                    'DELETE FROM appointments WHERE id=? AND resource_id IS NOT NULL AND service_id IS NULL LIMIT 1'
                );
                $deleteStmt->execute([$id]);

                if ($deleteStmt->rowCount() !== 1) {
                    throw new RuntimeException('The resource booking could not be deleted.');
                }

                $pdo->commit();
                log_activity(
                    $pdo,
                    $u['id'],
                    'Deleted resource booking',
                    ($bookingToDelete['reference_no'] ?: ('Appointment #' . $id)) .
                    ' - ' . ($bookingToDelete['resource_name'] ?: 'Resource')
                );
                flash('success', 'Resource booking deleted successfully.');
            } catch (Throwable $deleteError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Resource booking delete failed for appointment #' . $id . ': ' . $deleteError->getMessage());
                flash('error', 'The resource booking could not be deleted because it is still linked to another record.');
            }
        }

    } elseif ($action === 'toggle' && $id) {
        $pdo->prepare("UPDATE resources SET status=IF(status='available','unavailable','available') WHERE id=? AND is_deleted=0")
            ->execute([$id]);

    } elseif ($action === 'delete' && $id) {
        /*
        |--------------------------------------------------------------------------
        | SOFT DELETE RESOURCE
        |--------------------------------------------------------------------------
        | Hide the resource from the Resources page and prevent new bookings,
        | but keep the database row so appointment history, requestor details,
        | payments, and uploaded payment proofs remain intact.
        */
        $resourceStmt = $pdo->prepare('SELECT name FROM resources WHERE id=? AND is_deleted=0 LIMIT 1');
        $resourceStmt->execute([$id]);
        $resourceToDelete = $resourceStmt->fetch();

        if (!$resourceToDelete) {
            flash('error', 'Resource not found or it has already been deleted.');
        } else {
            $pdo->prepare(
                "UPDATE resources
                 SET is_deleted=1,
                     status='unavailable'
                 WHERE id=?"
            )->execute([$id]);

            log_activity(
                $pdo,
                $u['id'],
                'Deleted resource',
                $resourceToDelete['name'] . ' (soft deleted; booking history preserved)'
            );

            flash('success', 'Resource deleted successfully. Existing booking history and payment records were preserved.');
        }
    }

    redirect('resources.php');
}

$rows = $pdo->query(
    "SELECT r.*,
       (SELECT COUNT(*) FROM appointments a WHERE a.resource_id=r.id AND a.appointment_date=CURDATE() AND a.status='approved') AS today_count,
       (SELECT COUNT(*) FROM appointments a WHERE a.resource_id=r.id) AS total_count
     FROM resources r
     WHERE r.is_deleted=0
     ORDER BY r.name"
)->fetchAll();

$resourceBookings = $pdo->query(
    "SELECT a.*, r.name AS resource_name
     FROM appointments a
     INNER JOIN resources r ON r.id=a.resource_id
     WHERE a.resource_id IS NOT NULL AND a.service_id IS NULL
     ORDER BY a.created_at DESC"
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Resources</title>
<link rel="stylesheet" href="../assets/css/style.css?v=resource-booking-wizard-20261014">
<style>
:root{--ivory:#FFF9ED;--gold:#D4AF37;--soft:#E7CF82;--brown:#3B2A1F;--brown2:#5A4030;--cream:#F6E8C8;--white:#FFFEFA}
body.modal-open{overflow:hidden}
.resource-card-actions{display:flex;gap:8px;flex-wrap:wrap}
.resource-book-btn{background:var(--gold)!important;color:var(--brown)!important;border-color:var(--gold)!important}
.resource-modal,.booking-modal{position:fixed;inset:0;z-index:6000;display:none;align-items:center;justify-content:center;padding:22px;background:rgba(59,42,31,.30);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px)}
.resource-modal.open,.booking-modal.open{display:flex}
.resource-modal-dialog,.booking-modal-dialog{width:min(780px,calc(100vw - 32px));max-height:calc(100dvh - 44px);overflow:auto;background:var(--white);border:1px solid var(--soft);border-radius:24px;padding:26px;box-shadow:0 28px 80px rgba(59,42,31,.22)}
.resource-modal-head,.booking-modal-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:18px}
.resource-modal-close{width:40px;height:40px;border:0;border-radius:50%;background:var(--cream);font-size:24px;cursor:pointer;color:var(--brown)}
.form-grid,.step-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}
.full{grid-column:1/-1}
.modal-actions,.wizard-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:18px}
.booking-resource-info{display:flex;justify-content:space-between;gap:15px;padding:13px 16px;margin-bottom:18px;background:var(--ivory);border:1px solid var(--soft);border-radius:14px}
.required-star{color:#b42318}
.booking-steps{display:flex;align-items:center;margin:8px 0 24px;border-bottom:1px solid #eadfc7;padding-bottom:16px;overflow-x:auto}
.booking-step{display:flex;align-items:center;gap:10px;white-space:nowrap;color:#7b6a57}
.booking-step:not(:last-child){flex:1}
.booking-step:not(:last-child)::after{content:"";height:1px;background:#ddd0b8;flex:1;margin:0 14px;min-width:25px}
.step-number{width:38px;height:38px;border-radius:50%;display:grid;place-items:center;background:#f1eadf;font-weight:800}
.booking-step.active{color:var(--brown);font-weight:800}.booking-step.active .step-number{background:#152235;color:#fff}
.booking-step.done .step-number{background:var(--gold);color:var(--brown)}
.wizard-panel{display:none}.wizard-panel.active{display:block}
.wizard-panel h3{margin:0 0 16px;color:var(--brown)}
.payment-reminder{padding:13px 15px;border-radius:13px;background:#fff7db;border:1px solid var(--soft);color:#755719;font-size:13px;line-height:1.5}
.upload-box{display:block;padding:20px;border:2px dashed var(--soft);border-radius:16px;background:var(--ivory);cursor:pointer;text-align:center}
.upload-box input{margin-top:12px;max-width:100%}.upload-box strong{display:block;color:var(--brown);margin-bottom:4px}.upload-box small{color:#766b5f}
.proof-preview{display:none;margin-top:12px}.proof-preview img{display:block;max-width:100%;max-height:230px;margin:auto;border-radius:12px;border:1px solid var(--soft)}
.online-payment-card{grid-column:1/-1;padding:20px;border:1px solid var(--soft);border-radius:16px;background:linear-gradient(180deg,#fffdf8 0%,var(--ivory) 100%);text-align:center}
.online-payment-card h4{margin:0 0 6px;color:var(--brown);font-size:18px}
.online-payment-card .payment-subtext{margin:0 0 15px;color:#766b5f;font-size:13px;line-height:1.5}
.online-payment-account{display:flex;justify-content:center;gap:24px;flex-wrap:wrap;margin:0 auto 14px;color:var(--brown2)}
.online-payment-account span{display:block}.online-payment-account strong{color:var(--brown)}
.gcash-qr-wrapper{width:100%;display:flex;justify-content:center;align-items:center;margin:16px 0 8px}
.gcash-qr-image{display:block;width:min(230px,70vw);height:auto;max-height:280px;object-fit:contain;border-radius:16px;border:1px solid var(--soft);padding:10px;background:var(--white);box-shadow:0 10px 30px rgba(59,42,31,.08)}
.payment-not-configured{margin:12px 0 0;padding:12px 14px;border-radius:12px;background:#fff4e8;border:1px solid #edc998;color:#805b2a;font-size:13px}
.resource-bookings-section{margin-top:32px;padding-bottom:35px}.resource-bookings-header{display:flex;align-items:end;justify-content:space-between;gap:15px;margin-bottom:16px}.resource-bookings-header h2{margin:4px 0 0}.resource-bookings-count{padding:7px 12px;border:1px solid var(--soft);border-radius:999px;background:var(--ivory)}
.resource-bookings-card{overflow:hidden;background:var(--white);border:1px solid var(--soft);border-radius:20px}
.resource-bookings-scroll{width:100%;overflow:visible}
.resource-bookings-table{width:100%;min-width:0;table-layout:fixed;border-collapse:collapse}
.resource-bookings-table th{background:var(--ivory);color:#755719;text-align:left;padding:12px 10px;font-size:11px;text-transform:uppercase;white-space:normal;overflow-wrap:anywhere}
.resource-bookings-table td{padding:13px 10px;border-top:1px solid #f0e4c5;vertical-align:top;font-size:12px;white-space:normal;overflow-wrap:anywhere;word-break:break-word}
.resource-bookings-table th:nth-child(1),.resource-bookings-table td:nth-child(1){width:10%}
.resource-bookings-table th:nth-child(2),.resource-bookings-table td:nth-child(2){width:11%}
.resource-bookings-table th:nth-child(3),.resource-bookings-table td:nth-child(3){width:10%}
.resource-bookings-table th:nth-child(4),.resource-bookings-table td:nth-child(4){width:12%}
.resource-bookings-table th:nth-child(5),.resource-bookings-table td:nth-child(5){width:11%}
.resource-bookings-table th:nth-child(6),.resource-bookings-table td:nth-child(6){width:8%}
.resource-bookings-table th:nth-child(7),.resource-bookings-table td:nth-child(7){width:8%}
.resource-bookings-table th:nth-child(8),.resource-bookings-table td:nth-child(8){width:10%}
.resource-bookings-table th:nth-child(9),.resource-bookings-table td:nth-child(9){width:20%}.status-pill{display:inline-flex;padding:6px 10px;border-radius:999px;font-weight:800;text-transform:capitalize;background:#fff4cc;border:1px solid var(--soft)}.proof-link{white-space:nowrap}.empty-bookings{padding:40px;text-align:center;color:#756b61}

.booking-status-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap;min-width:0}
.booking-status-actions form{margin:0}
.booking-status-actions .btn{padding:8px 10px;font-size:12px;white-space:nowrap}
.booking-status-dot{width:8px;height:8px;border-radius:50%;background:#ad7e20}
.booking-status-actions .status-pill{gap:7px}
.booking-approve-btn{background:#fff!important;color:#5f4927!important;border:1px solid #D4AF37!important}
.booking-reject-btn{background:#fff0ef!important;color:#b0443e!important;border:1px solid #efc5c1!important}
.booking-status-final{display:inline-flex;align-items:center;gap:7px}
.booking-status-final.approved{background:#eaf7ea;border-color:#b8ddbb;color:#256029}
.booking-status-final.rejected{background:#fcebe9;border-color:#f2c5c1;color:#a13c34}
.booking-status-final.completed{background:#eef4ff;border-color:#c8d7ef;color:#35557d}
.booking-complete-btn{background:#3B2A1F!important;color:#fff!important;border:1px solid #3B2A1F!important}
.booking-row-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.booking-row-actions .btn{padding:7px 9px;font-size:11px;white-space:nowrap}
.booking-delete-btn{background:#fff!important;color:#a13c34!important;border:1px solid #efc5c1!important}
.booking-delete-btn:hover{background:#fff0ef!important}

.reject-modal-dialog{width:min(650px,calc(100vw - 32px))!important}
.reject-booking-summary{color:#8b6c38;margin-top:5px}
.reject-reason-label{display:block;margin:18px 0 7px;color:#3B2A1F;font-weight:800}
.reject-textarea{width:100%;min-height:155px;resize:vertical;padding:16px 18px;border:1px solid #D4AF37;border-radius:14px;background:#fff;color:#3B2A1F;font:inherit;line-height:1.55;outline:none;box-sizing:border-box}
.reject-textarea:focus{box-shadow:0 0 0 3px rgba(212,175,55,.16)}
.reject-help{margin:8px 0 0;color:#827567;font-size:13px;line-height:1.45}
.reject-modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:26px}
.reject-confirm-btn{background:#b94d46!important;color:#fff!important;border-color:#b94d46!important}

@media(max-width:900px){
 .resource-bookings-card{overflow:visible;border:0;background:transparent}
 .resource-bookings-scroll{overflow:visible}
 .resource-bookings-table,.resource-bookings-table tbody,.resource-bookings-table tr,.resource-bookings-table td{display:block;width:100%}
 .resource-bookings-table{table-layout:auto}
 .resource-bookings-table thead{display:none}
 .resource-bookings-table tbody{display:grid;gap:14px}
 .resource-bookings-table tr{box-sizing:border-box;background:var(--white);border:1px solid var(--soft);border-radius:18px;padding:15px;box-shadow:0 8px 24px rgba(59,42,31,.05)}
 .resource-bookings-table td,
 .resource-bookings-table td:nth-child(n){box-sizing:border-box;width:100%;padding:9px 0;border-top:0;border-bottom:1px solid #f0e4c5;display:grid;grid-template-columns:120px minmax(0,1fr);gap:10px;align-items:start}
 .resource-bookings-table td:last-child{border-bottom:0}
 .resource-bookings-table td::before{content:attr(data-label);font-size:11px;font-weight:800;text-transform:uppercase;color:#8b6c38}
 .booking-status-actions{justify-content:flex-start}
}

@media(max-width:700px){
 .resource-modal,.booking-modal{padding:0;align-items:flex-end}.resource-modal-dialog,.booking-modal-dialog{width:100%;max-height:94dvh;border-radius:24px 24px 0 0;padding:20px 16px}
 .form-grid,.step-grid{grid-template-columns:1fr}.full{grid-column:auto}.modal-actions,.wizard-actions{flex-direction:column-reverse}.modal-actions .btn,.wizard-actions .btn{width:100%}
 .booking-steps{gap:4px}.booking-step{font-size:12px}.booking-step:not(:last-child)::after{margin:0 7px}.step-number{width:32px;height:32px}
 .resource-card-actions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}.resource-card-actions>*{width:100%}.resource-card-actions .btn{width:100%}
 .resource-bookings-header{align-items:flex-start;flex-direction:column}
}
@media(max-width:420px){.resource-card-actions{grid-template-columns:1fr}.booking-step span:last-child{display:none}}


/* =========================================================
   POLISHED BOOK RESOURCE FORM
   ========================================================= */
.booking-modal-dialog{
    width:min(760px,calc(100vw - 32px));
    padding:30px;
}
.booking-modal .wizard-panel h3{
    margin:0 0 22px;
    font-size:19px;
    font-weight:700;
    color:var(--brown);
    letter-spacing:-.2px;
}
.booking-modal .step-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:20px 16px;
}
.booking-modal .step-grid .full{grid-column:1/-1}
.booking-modal label.field{
    display:flex;
    flex-direction:column;
    gap:8px;
    margin:0;
    padding:0;
    font-size:13px;
    font-weight:650;
    line-height:1.4;
    color:var(--brown);
}
.booking-modal .required-star{
    color:#b94d46;
    font-weight:800;
    margin-left:2px;
}
.booking-modal label.field .muted{
    font-size:11px;
    font-weight:500;
    color:#8d8174;
}
.booking-modal .field input,
.booking-modal .field select,
.booking-modal .field textarea{
    width:100%;
    min-width:0;
    height:50px;
    box-sizing:border-box;
    margin:0;
    padding:0 15px;
    border:1px solid #dfd2b7;
    border-radius:12px;
    background:#FFFEFA;
    color:var(--brown);
    font-family:inherit;
    font-size:14px;
    font-weight:500;
    line-height:1.2;
    outline:none;
    box-shadow:0 1px 2px rgba(59,42,31,.025);
    transition:border-color .2s ease,box-shadow .2s ease,background .2s ease;
}
.booking-modal .field input::placeholder,
.booking-modal .field textarea::placeholder{
    color:#aaa095;
    font-weight:400;
    opacity:1;
}
.booking-modal .field input:hover,
.booking-modal .field select:hover,
.booking-modal .field textarea:hover{border-color:#cdb879}
.booking-modal .field input:focus,
.booking-modal .field select:focus,
.booking-modal .field textarea:focus{
    border-color:var(--gold);
    background:#fff;
    box-shadow:0 0 0 3px rgba(212,175,55,.13),0 3px 10px rgba(59,42,31,.04);
}
.booking-modal select:disabled{
    opacity:1;
    cursor:not-allowed;
    background:#f7f2e7;
    color:#655548;
}
.booking-modal .booking-resource-info{
    display:grid;
    grid-template-columns:minmax(0,1fr) auto;
    align-items:center;
    gap:24px;
    padding:16px 18px;
    margin:5px 0 22px;
    background:linear-gradient(135deg,#fffdf7 0%,#fff9ed 100%);
    border:1px solid #e4c96e;
    border-radius:14px;
}
.booking-modal .booking-resource-info>div:last-child{min-width:130px}
.booking-modal .booking-resource-info small{
    display:block;
    margin-bottom:4px;
    color:#8b7965;
    font-size:11px;
    font-weight:500;
}
.booking-modal .booking-resource-info strong{
    color:var(--brown);
    font-size:14px;
    font-weight:700;
}
.booking-modal .booking-steps{
    margin:0 0 25px;
    padding:0 0 18px;
    border-bottom:1px solid #eee3cd;
}
.booking-modal .booking-step{font-size:13px;font-weight:500}
.booking-modal .booking-step.active{color:var(--brown);font-weight:700}
.booking-modal .step-number{
    flex:0 0 auto;
    width:34px;
    height:34px;
    font-size:13px;
    font-weight:700;
}
.booking-modal .booking-step.active .step-number{background:var(--brown);color:#fff}
.booking-modal .wizard-actions{
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:10px;
    margin-top:26px;
    padding-top:18px;
    border-top:1px solid #f0e7d6;
}
.booking-modal .wizard-actions .btn{
    min-height:43px;
    padding:10px 18px;
    border-radius:11px;
    font-size:13px;
    font-weight:700;
}
@media(max-width:700px){
    .booking-modal-dialog{padding:22px 17px}
    .booking-modal .step-grid{grid-template-columns:1fr;gap:17px}
    .booking-modal .step-grid .full{grid-column:auto}
    .booking-modal .booking-resource-info{grid-template-columns:1fr;gap:10px}
    .booking-modal .booking-resource-info>div:last-child{min-width:0}
    .booking-modal .field input,
    .booking-modal .field select,
    .booking-modal .field textarea{height:50px;font-size:16px}
    .booking-modal .wizard-actions{flex-direction:column-reverse}
    .booking-modal .wizard-actions .btn{width:100%}
}

\n/* Booking form label alignment + clean fields */\n.booking-modal label.field{display:block!important;margin:0!important;padding:0!important;color:#3B2A1F!important;font-size:14px!important;font-weight:700!important;line-height:1.4!important}\n.booking-modal label.field .required-star{display:inline!important;position:static!important;margin-left:3px!important;padding:0!important;color:#b94d46!important;font-size:14px!important;font-weight:700!important;line-height:inherit!important}\n.booking-modal label.field .muted{display:inline!important;position:static!important;margin-left:4px!important;padding:0!important;color:#8b7d70!important;font-size:12px!important;font-weight:500!important;line-height:inherit!important}\n.booking-modal label.field>input,.booking-modal label.field>select,.booking-modal label.field>textarea{display:block!important;width:100%!important;height:48px!important;box-sizing:border-box!important;margin-top:8px!important;padding:0 15px!important;border:1px solid #DFC56F!important;border-radius:12px!important;background:#FFFEFA!important;color:#3B2A1F!important;font:inherit!important;font-size:14px!important;font-weight:400!important;outline:none!important;transition:border-color .2s ease,box-shadow .2s ease,background .2s ease!important}\n.booking-modal label.field>input::placeholder,.booking-modal label.field>textarea::placeholder{color:#aa9d91!important;opacity:1!important}\n.booking-modal label.field>input:focus,.booking-modal label.field>select:focus,.booking-modal label.field>textarea:focus{border-color:#D4AF37!important;background:#fff!important;box-shadow:0 0 0 3px rgba(212,175,55,.14)!important}\n.booking-modal .step-grid{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:20px 16px!important}\n.booking-modal .step-grid .full{grid-column:1/-1!important}\n@media(max-width:700px){.booking-modal .step-grid{grid-template-columns:1fr!important;gap:18px!important}.booking-modal .step-grid .full{grid-column:auto!important}.booking-modal label.field>input,.booking-modal label.field>select,.booking-modal label.field>textarea{height:50px!important;font-size:16px!important}}\n
/* =========================================================
   FINAL BOOKING INFORMATION LAYOUT OVERRIDE
   ========================================================= */
.booking-modal .booking-info-grid{
    display:grid !important;
    grid-template-columns:repeat(2,minmax(0,1fr)) !important;
    column-gap:16px !important;
    row-gap:20px !important;
}
.booking-modal .booking-info-grid .full{
    grid-column:1 / -1 !important;
}
.booking-modal .booking-field{
    display:block !important;
    margin:0 !important;
    padding:0 !important;
}
.booking-modal .booking-field .booking-label-text{
    display:block !important;
    width:auto !important;
    margin:0 0 8px 0 !important;
    padding:0 !important;
    position:static !important;
    color:#3B2A1F !important;
    font-size:14px !important;
    font-weight:700 !important;
    line-height:1.35 !important;
    white-space:normal !important;
}
.booking-modal .booking-field .booking-label-text .required-star{
    display:inline !important;
    width:auto !important;
    margin:0 0 0 3px !important;
    padding:0 !important;
    position:static !important;
    color:#B94D46 !important;
    font-size:14px !important;
    font-weight:800 !important;
    line-height:inherit !important;
}
.booking-modal .booking-field .booking-label-text .booking-optional{
    display:inline !important;
    width:auto !important;
    margin:0 0 0 4px !important;
    padding:0 !important;
    position:static !important;
    color:#8B7D70 !important;
    font-size:12px !important;
    font-weight:500 !important;
    line-height:inherit !important;
}
.booking-modal .booking-field > input{
    display:block !important;
    width:100% !important;
    height:48px !important;
    box-sizing:border-box !important;
    margin:0 !important;
    padding:0 15px !important;
    border:1px solid #DFC56F !important;
    border-radius:12px !important;
    background:#FFFEFA !important;
    color:#3B2A1F !important;
    font-family:inherit !important;
    font-size:14px !important;
    font-weight:400 !important;
    line-height:normal !important;
    outline:none !important;
}
.booking-modal .booking-field > input:focus{
    border-color:#D4AF37 !important;
    background:#FFFFFF !important;
    box-shadow:0 0 0 3px rgba(212,175,55,.14) !important;
}
.booking-modal .booking-field > input::placeholder{
    color:#AA9D91 !important;
    opacity:1 !important;
}
@media(max-width:700px){
    .booking-modal .booking-info-grid{
        grid-template-columns:1fr !important;
        row-gap:18px !important;
    }
    .booking-modal .booking-info-grid .full{
        grid-column:auto !important;
    }
    .booking-modal .booking-field > input{
        height:50px !important;
        font-size:16px !important;
    }
}


/* =========================================================
   SCHEDULE + PAYMENT FIELD LABEL FIX
   ========================================================= */
.booking-modal .booking-schedule-grid,
.booking-modal [data-step-panel="3"] .step-grid{
    column-gap:16px !important;
    row-gap:20px !important;
}
.booking-modal .booking-field{
    display:block !important;
}
.booking-modal .booking-field .booking-label-text{
    display:block !important;
    margin:0 0 8px !important;
    padding:0 !important;
    position:static !important;
    width:auto !important;
    color:#3B2A1F !important;
    font-size:14px !important;
    font-weight:700 !important;
    line-height:1.35 !important;
}
.booking-modal .booking-field .booking-label-text .required-star{
    display:inline !important;
    position:static !important;
    width:auto !important;
    margin-left:3px !important;
    padding:0 !important;
    color:#B94D46 !important;
}
.booking-modal .booking-field > input,
.booking-modal .booking-field > select{
    display:block !important;
    width:100% !important;
    height:48px !important;
    box-sizing:border-box !important;
    margin:0 !important;
    padding:0 15px !important;
    border:1px solid #DFC56F !important;
    border-radius:12px !important;
    background:#FFFEFA !important;
    color:#3B2A1F !important;
    font-family:inherit !important;
    font-size:14px !important;
    font-weight:400 !important;
    outline:none !important;
}
.booking-modal .booking-field > select{
    padding-right:40px !important;
}
.booking-modal .booking-field > input:focus,
.booking-modal .booking-field > select:focus{
    border-color:#D4AF37 !important;
    box-shadow:0 0 0 3px rgba(212,175,55,.14) !important;
}

/* Proof of payment: text on left, Choose File control on right */
.booking-modal .payment-upload-box{
    display:grid !important;
    grid-template-columns:minmax(0,1fr) auto !important;
    grid-template-areas:
        "copy control"
        "preview preview" !important;
    align-items:center !important;
    gap:16px 24px !important;
    padding:20px !important;
    text-align:left !important;
}
.booking-modal .payment-upload-copy{
    grid-area:copy !important;
    min-width:0 !important;
}
.booking-modal .payment-upload-copy strong{
    display:block !important;
    margin:0 0 5px !important;
    color:#3B2A1F !important;
    font-size:15px !important;
    line-height:1.35 !important;
}
.booking-modal .payment-upload-copy .required-star{
    display:inline !important;
    position:static !important;
    margin-left:3px !important;
}
.booking-modal .payment-upload-copy small{
    display:block !important;
    color:#766b5f !important;
    font-size:12px !important;
    line-height:1.45 !important;
}
.booking-modal .payment-upload-control{
    grid-area:control !important;
    justify-self:end !important;
    text-align:right !important;
}
.booking-modal .payment-upload-control input[type="file"]{
    display:block !important;
    width:auto !important;
    max-width:330px !important;
    margin:0 !important;
    color:#5A4030 !important;
    font-family:inherit !important;
    font-size:13px !important;
}
.booking-modal .payment-upload-control input[type="file"]::file-selector-button{
    margin-right:10px !important;
    padding:9px 13px !important;
    border:1px solid #D4AF37 !important;
    border-radius:9px !important;
    background:#FFF9ED !important;
    color:#3B2A1F !important;
    font-family:inherit !important;
    font-weight:700 !important;
    cursor:pointer !important;
}
.booking-modal .payment-upload-control input[type="file"]::file-selector-button:hover{
    background:#F6E8C8 !important;
}
.booking-modal .payment-upload-box .proof-preview{
    grid-area:preview !important;
    width:100% !important;
    margin-top:4px !important;
}

/* Payment option disabled but still visually clean */
.booking-modal [data-step-panel="3"] select:disabled{
    opacity:1 !important;
    cursor:not-allowed !important;
    background:#FFFDF8 !important;
    color:#3B2A1F !important;
}

@media(max-width:700px){
    .booking-modal .payment-upload-box{
        grid-template-columns:1fr !important;
        grid-template-areas:
            "copy"
            "control"
            "preview" !important;
        gap:14px !important;
    }
    .booking-modal .payment-upload-control{
        justify-self:stretch !important;
        width:100% !important;
        text-align:left !important;
    }
    .booking-modal .payment-upload-control input[type="file"]{
        width:100% !important;
        max-width:100% !important;
    }
}


/* =========================================================
   BOOKING DURATION + FINAL PAYMENT REMINDER
   ========================================================= */
.booking-modal .booking-duration-card{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:18px;
    padding:15px 17px;
    border:1px solid #E7CF82;
    border-radius:13px;
    background:#FFF9ED;
}
.booking-modal .booking-duration-card .duration-label{
    display:block;
    margin-bottom:3px;
    color:#3B2A1F;
    font-size:14px;
    font-weight:800;
}
.booking-modal .booking-duration-card small{
    display:block;
    color:#827567;
    font-size:12px;
    font-weight:400;
    line-height:1.4;
}
.booking-modal .booking-duration-card > strong{
    flex:0 0 auto;
    padding:8px 13px;
    border:1px solid #DFC56F;
    border-radius:10px;
    background:#FFFEFA;
    color:#755719;
    font-size:14px;
    white-space:nowrap;
}
.booking-modal .additional-time-reminder{
    display:flex;
    align-items:flex-start;
    gap:12px;
    margin-top:20px;
    padding:15px 16px;
    border:1px solid #E7CF82;
    border-radius:14px;
    background:#FFF5D8;
    color:#5A4030;
}
.booking-modal .additional-time-reminder-icon{
    flex:0 0 28px;
    width:28px;
    height:28px;
    display:grid;
    place-items:center;
    border-radius:50%;
    background:#D4AF37;
    color:#3B2A1F;
    font-weight:900;
}
.booking-modal .additional-time-reminder strong{
    display:block;
    margin:1px 0 4px;
    color:#3B2A1F;
    font-size:13px;
}
.booking-modal .additional-time-reminder p{
    margin:0;
    color:#755719;
    font-size:12px;
    line-height:1.55;
}
@media(max-width:520px){
    .booking-modal .booking-duration-card{
        align-items:flex-start;
        flex-direction:column;
    }
}


/* =========================================================
   EXISTING BOOKINGS BELOW HOURS DURATION
   ========================================================= */
.booking-modal .booked-date-panel{
    padding:15px 16px;
    border:1px solid #E7CF82;
    border-radius:14px;
    background:#FFF9ED;
    color:#3B2A1F;
}
.booking-modal .booked-date-panel > strong{
    display:block;
    margin-bottom:10px;
    font-size:13px;
    font-weight:800;
}
.booking-modal .booked-date-chips{
    display:flex;
    flex-wrap:wrap;
    gap:8px;
    margin-bottom:10px;
}
.booking-modal .booked-time-chip{
    display:inline-flex;
    align-items:center;
    padding:7px 11px;
    border:1px solid #E7CF82;
    border-radius:999px;
    background:#FFF5D8;
    color:#755719;
    font-size:11px;
    font-weight:800;
}
.booking-modal .booked-time-chip.pending{
    border-color:#F1C8C3;
    background:#FFF0EF;
    color:#A13C34;
}
.booking-modal .booked-date-panel > small{
    display:block;
    color:#827567;
    font-size:11px;
    line-height:1.5;
}
.booking-modal .booking-overlap-warning{
    padding:12px 14px;
    border:1px solid #F1C8C3;
    border-radius:12px;
    background:#FFF0EF;
    color:#A13C34;
    font-size:12px;
    line-height:1.45;
}


/* Small visual gap between Hours Duration and booked-times panel */
.booking-modal .booking-duration-card {
    margin-bottom: 14px !important;
}


/* =========================================================
   RESOURCE CARDS — MATCH PARISHIONER VIEW
========================================================= */
.parish-resource-card {
    position: relative;
    display: flex;
    flex-direction: column;
    min-height: 230px;
}
.parish-resource-card h2 { margin-bottom: 8px; }
.parish-resource-description { flex: 1; line-height: 1.65; }
.resource-information {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 14px;
    padding-top: 14px;
    border-top: 1px solid #F0DFA5;
}
.resource-capacity { color: #5A4030; font-size: 13px; }
.resource-status {
    display: inline-flex;
    align-items: center;
    width: fit-content;
    margin-bottom: 8px;
    padding: 6px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    text-transform: capitalize;
}
.resource-status.available {
    color: #256029;
    background: #EAF7EA;
    border: 1px solid #B8DDBB;
}
.resource-status.unavailable {
    color: #A13C34;
    background: #FCEBE9;
    border: 1px solid #F2C5C1;
}
.admin-resource-actions {
    display: grid !important;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px !important;
    margin-top: 16px;
}
.admin-resource-actions > form,
.admin-resource-actions > button,
.admin-resource-actions > a { width: 100%; margin: 0 !important; }
.admin-resource-actions > form button { width: 100%; }
@media (max-width: 760px) {
    .admin-resource-actions { grid-template-columns: 1fr; }
}


/* Admin keeps Book + management actions, while booking fields mirror parishioner Resources. */
.admin-resource-actions {
    grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
}
.admin-resource-actions > * { width:100% !important; }
.resource-payment-summary {
    margin: 0 0 18px;
    padding: 18px;
    border: 1px solid #E7CF82;
    border-radius: 16px;
    background: #FFF9ED;
}
.resource-payment-summary-head,
.resource-payment-lines > div,
.resource-payment-total,
.resource-payment-now,
.resource-payment-balance {
    display:flex;
    justify-content:space-between;
    gap:16px;
    align-items:center;
}
.resource-payment-summary-head { padding-bottom:12px; border-bottom:1px solid #E7CF82; }
.resource-payment-summary-head div { display:flex; flex-direction:column; gap:3px; }
.resource-payment-lines { display:grid; gap:8px; padding:12px 0; }
.resource-payment-total,
.resource-payment-now,
.resource-payment-balance { padding:10px 0; border-top:1px solid #E7CF82; }
.resource-payment-now strong { font-size:18px; }


/* Compact selected-resource information */
.booking-resource-info {
    grid-template-columns: minmax(0, 1fr) minmax(150px, 220px) !important;
    gap: 16px !important;
    padding: 14px 18px !important;
}

.booking-resource-info > div:last-child {
    text-align: left !important;
}

@media (max-width: 700px) {
    .booking-resource-info {
        grid-template-columns: 1fr 1fr !important;
        gap: 12px !important;
    }
}


/* ============================================================
   BOOKING VALIDATION UX
   - Next/Payment stays gray until the current step is valid.
   - Fields that already contain a valid value are highlighted.
============================================================ */
.wizard-actions .btn[data-next]:disabled,
.wizard-actions button[data-next]:disabled {
    background: #D9D9D9 !important;
    border-color: #C9C9C9 !important;
    color: #777777 !important;
    box-shadow: none !important;
    cursor: not-allowed !important;
    opacity: 1 !important;
    filter: none !important;
    pointer-events: none !important;
}


/* Clean selected-resource summary */
.booking-resource-info {
    display: grid !important;
    grid-template-columns: minmax(0, 1fr) auto !important;
    align-items: center !important;
    gap: 24px !important;
    padding: 14px 18px !important;
    margin-bottom: 20px !important;
}

.booking-resource-info > div {
    min-width: 0;
}

.booking-resource-info > div:last-child {
    min-width: 130px;
    text-align: right !important;
}

.booking-resource-info small {
    margin-bottom: 5px !important;
}

.booking-resource-info strong {
    display: block;
    line-height: 1.35;
}

@media (max-width: 700px) {
    .booking-resource-info {
        grid-template-columns: 1fr !important;
        gap: 12px !important;
    }

    .booking-resource-info > div:last-child {
        min-width: 0;
        text-align: left !important;
    }
}


/* Schedule -> Payment must visibly stay disabled while schedule is invalid/conflicting. */
.wizard-panel [data-next]:disabled {
    background: #D8D8D8 !important;
    border-color: #D8D8D8 !important;
    color: #777 !important;
    box-shadow: none !important;
    cursor: not-allowed !important;
    opacity: 1 !important;
    transform: none !important;
    pointer-events: none !important;
}


/* ============================================================
   FINAL PAYMENT SUMMARY LAYOUT
============================================================ */
.booking-modal .resource-payment-summary{
    margin:0 0 20px !important;
    padding:20px !important;
    border:1px solid #DFC56F !important;
    border-radius:16px !important;
    background:#FFF9ED !important;
}

.booking-modal .resource-payment-summary-head{
    display:flex !important;
    align-items:flex-start !important;
    justify-content:space-between !important;
    gap:20px !important;
    padding:0 0 14px !important;
    margin:0 0 4px !important;
    border-bottom:1px solid #E7CF82 !important;
}

.booking-modal .resource-payment-summary-head small{
    display:block !important;
    margin:0 0 5px !important;
    color:#8B7D70 !important;
    font-size:12px !important;
}

.booking-modal .resource-payment-summary-head h4{
    margin:0 !important;
    color:#3B2A1F !important;
    font-size:18px !important;
    line-height:1.3 !important;
}

.booking-modal #paymentSummaryResource{
    max-width:48% !important;
    text-align:right !important;
    color:#5A4030 !important;
    font-size:13px !important;
    line-height:1.4 !important;
}

.booking-modal .resource-payment-summary-details > div,
.booking-modal .resource-charge-list > div,
.booking-modal .resource-payment-total,
.booking-modal .resource-payment-breakdown > div{
    display:grid !important;
    grid-template-columns:minmax(0,1fr) auto !important;
    align-items:center !important;
    gap:16px !important;
}

.booking-modal .resource-payment-summary-details > div{
    padding:12px 0 !important;
    border-bottom:1px solid #E7CF82 !important;
}

.booking-modal .resource-charge-list{
    display:grid !important;
    gap:0 !important;
}

.booking-modal .resource-charge-list > div{
    padding:9px 0 !important;
    border-bottom:1px solid rgba(231,207,130,.65) !important;
}

.booking-modal .resource-charge-list span,
.booking-modal .resource-payment-summary-details span,
.booking-modal .resource-payment-total span,
.booking-modal .resource-payment-breakdown span{
    color:#5A4030 !important;
    line-height:1.4 !important;
}

.booking-modal .resource-charge-list strong,
.booking-modal .resource-payment-summary-details strong,
.booking-modal .resource-payment-total strong,
.booking-modal .resource-payment-breakdown strong{
    color:#3B2A1F !important;
    text-align:right !important;
    white-space:nowrap !important;
}

.booking-modal .resource-payment-total{
    padding:13px 0 !important;
    border-top:1px solid #DFC56F !important;
    border-bottom:1px solid #DFC56F !important;
    font-weight:700 !important;
}

.booking-modal .resource-payment-total strong{
    font-size:17px !important;
}

.booking-modal .resource-payment-breakdown{
    display:grid !important;
    grid-template-columns:1fr !important;
    gap:0 !important;
}

.booking-modal .resource-payment-breakdown > div{
    padding:12px 0 !important;
    border-bottom:1px solid rgba(231,207,130,.65) !important;
}

.booking-modal .resource-payment-breakdown > div{
    grid-template-columns:minmax(0,1fr) auto !important;
    grid-template-areas:
        "label amount"
        "help amount" !important;
}

.booking-modal .resource-payment-breakdown > div > span{
    grid-area:label !important;
    font-weight:600 !important;
}

.booking-modal .resource-payment-breakdown > div > small{
    grid-area:help !important;
    display:block !important;
    margin-top:3px !important;
    color:#8B7D70 !important;
    font-size:11px !important;
    line-height:1.35 !important;
}

.booking-modal .resource-payment-breakdown > div > strong{
    grid-area:amount !important;
    align-self:center !important;
    font-size:16px !important;
}

.booking-modal .resource-payment-summary-note{
    margin-top:14px !important;
    padding:12px 14px !important;
    border-radius:12px !important;
    background:#FFFDF8 !important;
    border:1px solid #F0DFA5 !important;
    color:#5A4030 !important;
    font-size:12px !important;
    line-height:1.55 !important;
}

.booking-modal .resource-payment-summary-note strong{
    color:#3B2A1F !important;
}

@media(max-width:700px){
    .booking-modal .resource-payment-summary-head{
        flex-direction:column !important;
        gap:6px !important;
    }
    .booking-modal #paymentSummaryResource{
        max-width:none !important;
        text-align:left !important;
    }
}

</style>
</head>
<body class="admin-dashboard-mobile">
<div class="shell">
<?php include 'includes/sidebar.php'; ?>
<main class="main">

<header class="topbar">
    <div class="dashboard-heading">
        <div class="eyebrow">Facilities</div>
        <h1>Resources</h1>
    </div>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <a class="btn light" href="admin-dashboard.php">← Back to dashboard</a>
        <button type="button" class="btn" id="openResourceModal">+ Add Resource</button>
    </div>
</header>

<?php if ($m=flash('success')): ?><div class="notice"><?=e($m)?></div><?php endif; ?>
<?php if ($m=flash('error')): ?><div class="notice error"><?=e($m)?></div><?php endif; ?>

<section class="admin-resources-mobile" data-live-scope>
    <div class="live-filter-bar">
        <label class="field live-search-field">Search resources
            <input class="search" type="search" data-live-search placeholder="Start typing to filter...">
        </label>
        <button type="button" class="btn light" data-live-clear>Clear</button>
        <span class="live-filter-meta" data-live-count></span>
    </div>

    <div class="grid three" data-live-list>
        <div class="card live-empty" data-live-empty hidden>No resources match your search.</div>
        <?php if (!$rows): ?>
        <div class="card">
            <p class="muted">No parish resources are currently available.</p>
        </div>
        <?php endif; ?>

        <?php foreach($rows as $r): ?>
        <?php $isAvailable = $r['status'] === 'available'; ?>
        <article class="card parish-resource-card"
                 data-live-item
                 data-search="<?=e(strtolower($r['name'].' '.($r['description']??'').' '.$r['status']))?>">

            <div class="resource-status <?= $isAvailable ? 'available' : 'unavailable' ?>">
                <?= $isAvailable ? 'Available' : 'Unavailable' ?>
            </div>

            <h2><?=e($r['name'])?></h2>

            <p class="muted parish-resource-description">
                <?=e($r['description'] ?: 'No description provided.')?>
            </p>

            <div class="resource-information">
                <span class="resource-capacity">
                    Capacity <strong><?= (int)$r['capacity'] ?></strong> people
                </span>
            </div>

            <div class="actions resource-card-actions admin-resource-actions">
                <button
                    type="button"
                    class="btn small resource-book-btn"
                    data-id="<?= (int)$r['id'] ?>"
                    data-name="<?= e($r['name']) ?>"
                    data-capacity="<?= (int)$r['capacity'] ?>"
                    data-resource-id="<?= (int)$r['id'] ?>"
                    data-resource-name="<?= e($r['name']) ?>"
                    data-resource-capacity="<?= (int)$r['capacity'] ?>"
                    <?= !$isAvailable ? 'disabled' : '' ?>
                >Book</button>
                <button type="button" class="btn light small resource-edit-btn"
                    data-id="<?= (int)$r['id'] ?>"
                    data-name="<?=e($r['name'])?>"
                    data-capacity="<?= (int)$r['capacity'] ?>"
                    data-description="<?=e($r['description'])?>">Edit</button>

                <form method="post"><?=csrf_field()?>
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button class="btn light small"><?= $isAvailable ? 'Deactivate' : 'Activate' ?></button>
                </form>

                <button type="button"
                    class="btn danger small resource-delete-btn"
                    data-id="<?= (int)$r['id'] ?>"
                    data-name="<?= e($r['name']) ?>">Delete</button>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
</section>

<div class="resource-modal" id="resourceModal" aria-hidden="true">
    <div class="resource-modal-dialog">
        <div class="resource-modal-head">
            <div><div class="eyebrow" id="resourceModalEyebrow">New resource</div><h2 id="resourceModalTitle">Add resource</h2></div>
            <button type="button" class="resource-modal-close" data-close-resource>×</button>
        </div>
        <form method="post" class="form-grid" id="resourceForm">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="resourceId" value="0">
            <label class="field">Name<input name="name" id="resourceName" required></label>
            <label class="field">Capacity<input type="number" name="capacity" id="resourceCapacity" min="1" required value="1"></label>
            <label class="field full">Description<textarea name="description" id="resourceDescription" rows="4"></textarea></label>
            <div class="modal-actions full">
                <button class="btn light" type="button" data-close-resource>Cancel</button>
                <button class="btn" id="resourceSubmit">Add resource</button>
            </div>
        </form>
    </div>
</div>



<div class="resource-modal" id="approveBookingModal" aria-hidden="true">
    <div class="resource-modal-dialog" style="width:min(560px,calc(100vw - 32px))">
        <div class="resource-modal-head">
            <div>
                <div class="eyebrow">Appointment Decision</div>
                <h2>Approve appointment?</h2>
                <p class="reject-booking-summary" id="approveBookingSummary">—</p>
            </div>
            <button type="button" class="resource-modal-close" data-close-approve>×</button>
        </div>

        <div style="padding:16px;border:1px solid #E7CF82;background:#FFF9ED;border-radius:15px;color:#5A4030;line-height:1.55">
            Are you sure you want to approve this resource booking? The parishioner will be notified and an email will be sent using the existing notification system.
        </div>

        <form method="post" id="approveBookingForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="approve_booking">
            <input type="hidden" name="id" id="approveBookingId">

            <div class="reject-modal-actions">
                <button type="button" class="btn light" data-close-approve>Cancel</button>
                <button type="submit" class="btn booking-approve-btn">Confirm approval</button>
            </div>
        </form>
    </div>
</div>

<div class="resource-modal" id="deleteBookingModal" aria-hidden="true">
    <div class="resource-modal-dialog reject-modal-dialog">
        <div class="resource-modal-head">
            <div>
                <div class="eyebrow">Delete Booking</div>
                <h2>Delete resource booking?</h2>
                <p class="reject-booking-summary" id="deleteBookingSummary">—</p>
            </div>
            <button type="button" class="resource-modal-close" data-close-booking-delete>×</button>
        </div>
        <p style="margin:0;color:#6f6256;line-height:1.6">This permanently removes only this booked appointment. The resource itself will not be deleted.</p>
        <form method="post" id="deleteBookingForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_booking">
            <input type="hidden" name="id" id="deleteBookingId">
            <div class="reject-modal-actions">
                <button type="button" class="btn light" data-close-booking-delete>Cancel</button>
                <button type="submit" class="btn reject-confirm-btn" id="confirmDeleteBookingBtn">Delete booking</button>
            </div>
        </form>
    </div>
</div>

<div class="resource-modal" id="rejectBookingModal" aria-hidden="true">
    <div class="resource-modal-dialog reject-modal-dialog">
        <div class="resource-modal-head">
            <div>
                <div class="eyebrow">Appointment Decision</div>
                <h2>Reject appointment</h2>
                <p class="reject-booking-summary" id="rejectBookingSummary">—</p>
            </div>
            <button type="button" class="resource-modal-close" data-close-reject>×</button>
        </div>

        <form method="post" id="rejectBookingForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reject_booking">
            <input type="hidden" name="id" id="rejectBookingId">

            <label class="reject-reason-label" for="rejectionReason">Reason for rejection</label>
            <textarea
                class="reject-textarea"
                id="rejectionReason"
                name="rejection_reason"
                required
                maxlength="1000"
                placeholder="Explain why this appointment cannot be approved, and when possible, tell the requestor what they should do next."></textarea>

            <p class="reject-help">
                This reason will be saved with the appointment so it can be shown in the appointment details/status information.
            </p>

            <div class="reject-modal-actions">
                <button type="button" class="btn light" data-close-reject>Cancel</button>
                <button type="submit" class="btn reject-confirm-btn">Confirm rejection</button>
            </div>
        </form>
    </div>
</div>

<div class="resource-modal" id="deleteResourceModal" aria-hidden="true">
    <div class="resource-modal-dialog" style="width:min(520px,calc(100vw - 32px))">
        <div class="resource-modal-head">
            <div>
                <div class="eyebrow">Delete Resource</div>
                <h2>Remove this resource?</h2>
            </div>
            <button type="button" class="resource-modal-close" data-close-delete>×</button>
        </div>

        <div style="padding:16px;border:1px solid #efc5bd;background:#fff1ee;border-radius:15px;margin-bottom:16px">
            <strong id="deleteResourceName" style="display:block;color:#3B2A1F;margin-bottom:7px">Resource</strong>
            <p style="margin:0;color:#6f5749;line-height:1.55">
                This resource will be removed from the active Resources list and will no longer be available for new bookings.
            </p>
        </div>

        <div style="padding:14px 16px;border:1px solid #E7CF82;background:#FFF9ED;border-radius:15px">
            <strong style="color:#755719">Your existing data will be preserved.</strong>
            <p style="margin:6px 0 0;color:#756b61;line-height:1.5;font-size:14px">
                Existing appointments, requestor information, payment details, and proof-of-payment files will not be deleted.
            </p>
        </div>

        <form method="post" id="deleteResourceForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="deleteResourceId">

            <div class="modal-actions">
                <button type="button" class="btn light" data-close-delete>Cancel</button>
                <button type="submit" class="btn danger">Yes, Delete Resource</button>
            </div>
        </form>
    </div>
</div>

<div class="booking-modal" id="bookingModal" aria-hidden="true">
    <div class="booking-modal-dialog">
        <div class="booking-modal-head">
            <div>
                <div class="eyebrow">Resource Booking</div>
                <h2>Book Resource</h2>
                <p class="muted" id="bookingResourceName">Select a resource</p>
            </div>
            <button type="button" class="resource-modal-close" data-close-booking>×</button>
        </div>

        <div class="booking-resource-info">
            <div><small>Resource</small><br><strong id="bookingResourceDisplay">—</strong></div>
            <div><small>Maximum Capacity</small><br><strong id="bookingCapacityDisplay">—</strong></div>
        </div>

        <div class="booking-steps">
            <div class="booking-step active" data-step-indicator="1"><span class="step-number">1</span><span>Information</span></div>
            <div class="booking-step" data-step-indicator="2"><span class="step-number">2</span><span>Schedule</span></div>
            <div class="booking-step" data-step-indicator="3"><span class="step-number">3</span><span>Payment</span></div>
        </div>

        <form

    method="post"

    enctype="multipart/form-data"

    id="bookingForm"

>


<?= csrf_field() ?>


<input

    type="hidden"

    name="action"

    value="book"

>


<input

    type="hidden"

    name="resource_id"

    id="bookingResourceId"

>



<!-- ========================================================
     STEP 1
     ======================================================== -->

<section
    class="
        wizard-panel
        active
    "
    data-step-panel="1"
>


<h3>
    Booking Information
</h3>


<div class="step-grid">


<label
    class="
        field
        full
        booking-field
    "
>

<span class="booking-label-text">

    Type of Celebration

    <span class="required-star">
        *
    </span>

</span>


<input

    type="text"

    name="celebration_type"

    id="celebrationType"

    data-safe-text

    required

    maxlength="150"

    placeholder="
        e.g. Birthday, Anniversary, Meeting
    "

>

</label>



<label
    class="
        field
        full
        booking-field
    "
>

<span class="booking-label-text">

    Requestor's Name

    <span class="required-star">
        *
    </span>

</span>


<input

    type="text"

    name="requestor_name"

    id="requestorName"

    data-person-name

    required

    maxlength="150"

    autocomplete="name"

    value="<?=
        e(
            $u['full_name']
            ?? ''
        )
    ?>"

    placeholder="
        Enter requestor's full name
    "

>

</label>


<label class="field booking-field">

<span class="booking-label-text">
    Number of Chairs
</span>

<input
    type="number"
    name="chair_quantity"
    id="chairQuantity"
    min="0"
    step="1"
    value="0"
    inputmode="numeric"
>

<small>
    ₱10 per chair. Enter 0 if no chairs are needed.
</small>

</label>


<label class="field booking-field">

<span class="booking-label-text">
    Number of Tables
</span>

<input
    type="number"
    name="table_quantity"
    id="tableQuantity"
    min="0"
    step="1"
    value="0"
    inputmode="numeric"
>

<small>
    ₱50 per table. Enter 0 if no tables are needed.
</small>

</label>




<label
    class="
        field
        booking-field
    "
>

<span class="booking-label-text">

    Contact Number

    <span class="required-star">
        *
    </span>

</span>


<input

    type="tel"

    name="contact_number"

    id="contactNumber"

    required

    inputmode="numeric"

    minlength="11"

    maxlength="11"

    pattern="[0-9]{11}"

    placeholder="09123456789"

>

</label>



<label
    class="
        field
        booking-field
    "
>

<span class="booking-label-text">

    Email Address

    <span class="booking-optional">

        (Optional)

    </span>

</span>


<input

    type="email"

    name="email_address"

    maxlength="190"

    autocomplete="email"

    value="<?=
        e(
            $u['email']
            ?? ''
        )
    ?>"

    placeholder="
        example@email.com
    "

>

</label>


</div>



<div class="wizard-actions">


<button

    type="button"

    class="btn light"

    data-close-booking

>

    Cancel

</button>


<button

    type="button"

    class="btn"

    data-next="2"

>

    Next: Schedule →

</button>


</div>


</section>



<!-- ========================================================
     STEP 2
     ======================================================== -->

<section
    class="wizard-panel"
    data-step-panel="2"
>


<h3>
    Schedule
</h3>


<div class="step-grid">


<label
    class="
        field
        full
        booking-field
    "
>

<span class="booking-label-text">

    Date to be Booked

    <span class="required-star">
        *
    </span>

</span>


<input

    type="date"

    name="booking_date"

    id="bookingDate"

    required

    min="<?= date('Y-m-d', strtotime('+7 days')) ?>"

>

</label>



<label
    class="
        field
        booking-field
    "
>

<span class="booking-label-text">

    Start Time

    <span class="required-star">
        *
    </span>

</span>


<input

    type="time"

    name="start_time"

    id="startTime"

    required

>

</label>



<label
    class="
        field
        booking-field
    "
>

<span class="booking-label-text">

    End Time

    <span class="required-star">
        *
    </span>

</span>


<input

    type="time"

    name="end_time"

    id="endTime"

    required

>

</label>



<div
    class="
        booking-duration-card
        full
    "
>


<div>

    <span class="duration-label">

        Hours Duration

    </span>

    <small>

        Automatically calculated from
        the selected start and end time.

    </small>

</div>


<strong id="bookingDuration">

    —

</strong>


</div>


</div>



<div

    class="
        booked-date-panel
        full
    "

    id="bookedDatePanel"

    hidden

>


<strong>

    Already booked on this date

</strong>


<div

    class="booked-date-chips"

    id="bookedDateChips"

></div>


<small>

    You may choose another time as long
    as it does not overlap any booked
    time above.

</small>


</div>



<div

    class="
        booking-overlap-warning
        full
    "

    id="bookingOverlapWarning"

    hidden

></div>



<div class="wizard-actions">


<button

    type="button"

    class="btn light"

    data-back="1"

>

    ← Back

</button>


<button

    type="button"

    class="btn"

    data-next="3"

>

    Next: Payment →

</button>


</div>


</section>



<!-- ========================================================
     STEP 3
     ======================================================== -->

<section
    class="wizard-panel"
    data-step-panel="3"
>


<h3>
    Payment
</h3>


<div class="step-grid">



<label
    class="
        field
        booking-field
    "
>

<span class="booking-label-text">

    Reservation Fee

    <span class="required-star">
        *
    </span>

</span>


<input

    type="number"

    name="booking_amount"

    id="bookingAmount"

    value="1000.00"

    required

    min="1000"

    step="0.01"

    readonly

    aria-readonly="true"

>

</label>



<label
    class="
        field
        booking-field
    "
>

<span class="booking-label-text">

    Payment Option

    <span class="required-star">
        *
    </span>

</span>


<select disabled>

    <option selected>

        Online Payment

    </option>

</select>

</label>




<div class="resource-payment-summary full" id="resourcePaymentSummary">

    <div class="resource-payment-summary-head">
        <div>
            <small>Booking Cost</small>
            <h4>Payment Summary</h4>
        </div>
        <span id="paymentSummaryResource">—</span>
    </div>

    <div class="resource-payment-summary-details">
        <div>
            <span>Event Duration</span>
            <strong id="paymentSummaryDuration">—</strong>
        </div>
    </div>

    <div class="resource-charge-list" id="resourceChargeList"></div>

    <div class="resource-payment-total">
        <span>Estimated Total Hall Cost</span>
        <strong id="estimatedHallTotal">₱0.00</strong>
    </div>

    <div class="resource-payment-breakdown">
        <div>
            <span>Amount to Pay Now</span>
            <small>Reservation Fee</small>
            <strong>₱1,000.00</strong>
        </div>

        <div>
            <span>Estimated Remaining Balance</span>
            <small>To be settled as advised by the parish</small>
            <strong id="estimatedRemainingBalance">₱0.00</strong>
        </div>
    </div>

    <div class="resource-payment-summary-note">
        <strong>Reminder:</strong>
        The ₱1,000 reservation fee is the amount paid online now.
        The estimated total may change if the event duration or the
        number of chairs/tables changes.
    </div>

</div>


<div class="online-payment-card">


<h4>

    Online Payment – GCash

</h4>


<p class="payment-subtext">

    The required reservation fee is automatically set to
    <strong>₱1,000.00</strong>. Pay this amount using the parish
    GCash account below.

</p>



<div class="online-payment-account">


<span>

    <small>
        Account Name
    </small>

    <br>

    <strong>

        <?= e(
            $paymentSettings[
                'gcash_account_name'
            ]
            ?? 'Not configured'
        ) ?>

    </strong>

</span>


<span>

    <small>
        GCash Number
    </small>

    <br>

    <strong>

        <?= e(
            $paymentSettings[
                'gcash_number'
            ]
            ?? 'Not configured'
        ) ?>

    </strong>

</span>


</div>



<?php if (
    !empty(
        $paymentSettings[
            'gcash_qr_path'
        ]
    )
): ?>


<div class="gcash-qr-wrapper">


<img

    src="../<?=
        e(
            $paymentSettings[
                'gcash_qr_path'
            ]
        )
    ?>"

    alt="GCash QR Code"

    class="gcash-qr-image"

>


</div>


<?php else: ?>


<div class="payment-not-configured">

    No GCash QR code has been uploaded yet.

</div>


<?php endif; ?>


</div>



<div
    class="
        payment-reminder
        full
    "
>

<strong>

    Payment reminder:

</strong>

Pay the first deposit through online payment
and settle the remaining payment at the
Parish Office. After paying, upload a clear
screenshot or photo of the successful payment.

</div>



<label
    class="
        upload-box
        full
        payment-upload-box
    "
>


<div class="payment-upload-copy">


<strong>

    Proof of Payment

    <span class="required-star">
        *
    </span>

</strong>


<small>

    JPG, JPEG, PNG or WEBP.
    Maximum size: 5 MB.

</small>


</div>


<div class="payment-upload-control">


<input

    type="file"

    name="payment_proof"

    id="paymentProof"

    accept="
        .jpg,
        .jpeg,
        .png,
        .webp,
        image/jpeg,
        image/png,
        image/webp
    "

    required

>


</div>



<div
    class="proof-preview"
    id="proofPreview"
>


<img

    id="proofPreviewImage"

    alt="Payment proof preview"

>


</div>


</label>


</div>



<div class="additional-time-reminder">


<div class="additional-time-reminder-icon">

    !

</div>


<div>


<strong>

    Additional Time Reminder

</strong>


<p>

    If you need to extend your reserved hours,
    additional charges may apply. Please notify
    or coordinate with the Parish Office first
    for the additional time and corresponding
    payment.

</p>


</div>


</div>



<div class="wizard-actions">


<button

    type="button"

    class="btn light"

    data-back="2"

>

    ← Back

</button>


<button

    type="submit"

    class="btn"

>

    Submit Booking

</button>


</div>


</section>


</form>
    </div>
</div>

</main>
</div>

<script>
(() => {
    const body=document.body;
    const resourceModal=document.getElementById('resourceModal');
    const bookingModal=document.getElementById('bookingModal');
    const deleteResourceModal=document.getElementById('deleteResourceModal');
    const deleteBookingModal=document.getElementById('deleteBookingModal');
    const rejectBookingModal=document.getElementById('rejectBookingModal');
    const approveBookingModal=document.getElementById('approveBookingModal');
    const resourceForm=document.getElementById('resourceForm');
    const resourceId=document.getElementById('resourceId');
    const resourceName=document.getElementById('resourceName');
    const resourceCapacity=document.getElementById('resourceCapacity');
    const resourceDescription=document.getElementById('resourceDescription');
    const resourceTitle=document.getElementById('resourceModalTitle');
    const resourceEyebrow=document.getElementById('resourceModalEyebrow');
    const resourceSubmit=document.getElementById('resourceSubmit');

    function lock(){body.classList.add('modal-open')}
    function unlock(){
        if(
            !resourceModal.classList.contains('open') &&
            !bookingModal.classList.contains('open') &&
            !deleteResourceModal.classList.contains('open') &&
            !deleteBookingModal.classList.contains('open') &&
            !rejectBookingModal.classList.contains('open') &&
            !approveBookingModal.classList.contains('open')
        ) body.classList.remove('modal-open');
    }

    function openResource(btn=null){
        resourceForm.reset(); resourceId.value='0'; resourceCapacity.value='1';
        resourceTitle.textContent='Add resource'; resourceEyebrow.textContent='New resource'; resourceSubmit.textContent='Add resource';
        if(btn){
            resourceId.value=btn.dataset.id; resourceName.value=btn.dataset.name||'';
            resourceCapacity.value=btn.dataset.capacity||1; resourceDescription.value=btn.dataset.description||'';
            resourceTitle.textContent='Edit resource'; resourceEyebrow.textContent='Editing resource'; resourceSubmit.textContent='Save changes';
        }
        resourceModal.classList.add('open'); resourceModal.setAttribute('aria-hidden','false'); lock();
    }
    function closeResource(){resourceModal.classList.remove('open');resourceModal.setAttribute('aria-hidden','true');unlock()}
    document.getElementById('openResourceModal').onclick=()=>openResource();
    document.querySelectorAll('.resource-edit-btn').forEach(b=>b.onclick=()=>openResource(b));
    document.querySelectorAll('[data-close-resource]').forEach(b=>b.onclick=closeResource);
    resourceModal.onclick=e=>{if(e.target===resourceModal)closeResource()};


    const approveBookingId=document.getElementById('approveBookingId');
    const approveBookingSummary=document.getElementById('approveBookingSummary');

    function openApproveBooking(btn){
        approveBookingId.value=btn.dataset.id;
        approveBookingSummary.textContent=(btn.dataset.reference || '') + ' • ' + (btn.dataset.requestor || 'Requestor') + ' • ' + (btn.dataset.resource || 'Resource');
        approveBookingModal.classList.add('open');
        approveBookingModal.setAttribute('aria-hidden','false');
        lock();
    }

    function closeApproveBooking(){
        approveBookingModal.classList.remove('open');
        approveBookingModal.setAttribute('aria-hidden','true');
        unlock();
    }

    document.querySelectorAll('.resource-approve-btn').forEach(btn=>{
        btn.addEventListener('click',()=>openApproveBooking(btn));
    });

    document.querySelectorAll('[data-close-approve]').forEach(btn=>{
        btn.addEventListener('click',closeApproveBooking);
    });

    approveBookingModal.addEventListener('click',e=>{
        if(e.target===approveBookingModal) closeApproveBooking();
    });


    const rejectBookingId=document.getElementById('rejectBookingId');
    const rejectBookingSummary=document.getElementById('rejectBookingSummary');
    const rejectionReason=document.getElementById('rejectionReason');

    function openRejectBooking(btn){
        rejectBookingId.value=btn.dataset.id;
        rejectBookingSummary.textContent=(btn.dataset.reference || '') + ' • ' + (btn.dataset.requestor || 'Requestor');
        rejectionReason.value='';
        rejectBookingModal.classList.add('open');
        rejectBookingModal.setAttribute('aria-hidden','false');
        lock();
        setTimeout(()=>rejectionReason.focus(),80);
    }

    function closeRejectBooking(){
        rejectBookingModal.classList.remove('open');
        rejectBookingModal.setAttribute('aria-hidden','true');
        rejectionReason.value='';
        unlock();
    }

    document.querySelectorAll('.resource-reject-btn').forEach(btn=>{
        btn.addEventListener('click',()=>openRejectBooking(btn));
    });

    document.querySelectorAll('[data-close-reject]').forEach(btn=>{
        btn.addEventListener('click',closeRejectBooking);
    });

    rejectBookingModal.addEventListener('click',e=>{
        if(e.target===rejectBookingModal) closeRejectBooking();
    });

    const deleteBookingId=document.getElementById('deleteBookingId');
    const deleteBookingSummary=document.getElementById('deleteBookingSummary');
    const deleteBookingForm=document.getElementById('deleteBookingForm');
    const confirmDeleteBookingBtn=document.getElementById('confirmDeleteBookingBtn');

    function openDeleteBooking(btn){
        deleteBookingId.value=btn.dataset.id;
        deleteBookingSummary.textContent=(btn.dataset.reference || '') + ' • ' + (btn.dataset.requestor || 'Requestor');
        deleteBookingModal.classList.add('open');
        deleteBookingModal.setAttribute('aria-hidden','false');
        lock();
    }
    function closeDeleteBooking(){
        deleteBookingModal.classList.remove('open');
        deleteBookingModal.setAttribute('aria-hidden','true');
        unlock();
    }
    document.querySelectorAll('.resource-booking-delete-btn').forEach(btn=>btn.addEventListener('click',()=>openDeleteBooking(btn)));
    document.querySelectorAll('[data-close-booking-delete]').forEach(btn=>btn.addEventListener('click',closeDeleteBooking));
    deleteBookingModal.addEventListener('click',e=>{if(e.target===deleteBookingModal)closeDeleteBooking()});
    deleteBookingForm.addEventListener('submit',()=>{
        confirmDeleteBookingBtn.disabled=true;
        confirmDeleteBookingBtn.textContent='Deleting...';
    });

    const deleteResourceId=document.getElementById('deleteResourceId');
    const deleteResourceName=document.getElementById('deleteResourceName');

    function openDeleteResource(btn){
        deleteResourceId.value=btn.dataset.id;
        deleteResourceName.textContent=btn.dataset.name || 'Resource';
        deleteResourceModal.classList.add('open');
        deleteResourceModal.setAttribute('aria-hidden','false');
        lock();
    }

    function closeDeleteResource(){
        deleteResourceModal.classList.remove('open');
        deleteResourceModal.setAttribute('aria-hidden','true');
        unlock();
    }

    document.querySelectorAll('.resource-delete-btn').forEach(btn=>{
        btn.addEventListener('click',()=>openDeleteResource(btn));
    });

    document.querySelectorAll('[data-close-delete]').forEach(btn=>{
        btn.addEventListener('click',closeDeleteResource);
    });

    deleteResourceModal.addEventListener('click',e=>{
        if(e.target===deleteResourceModal) closeDeleteResource();
    });


    const bookingForm=document.getElementById('bookingForm');
    const resourceBookingId=document.getElementById('bookingResourceId');
    const resourceBookingName=document.getElementById('bookingResourceName');
    const resourceBookingDisplay=document.getElementById('bookingResourceDisplay');
    const resourceBookingCapacity=document.getElementById('bookingCapacityDisplay');
    const bookingDate=document.getElementById('bookingDate');
    const contactNumber=document.getElementById('contactNumber');
    if(contactNumber){
        contactNumber.addEventListener('input',function(){
            this.value=this.value.replace(/\D/g,'').slice(0,11);
            this.setCustomValidity('');
        });
        contactNumber.addEventListener('invalid',function(){
            if(this.validity.valueMissing){
                this.setCustomValidity('Contact number is required.');
            }else if(!/^\d{11}$/.test(this.value)){
                this.setCustomValidity('Contact number must contain exactly 11 digits.');
            }
        });
    }
    const contactNumberInput=bookingForm.querySelector('input[name="contact_number"]');
    if(contactNumberInput){
        contactNumberInput.addEventListener('input',()=>{
            contactNumberInput.value=contactNumberInput.value.replace(/\D/g,'').slice(0,11);
        });
    }

    function setStep(step){
        document.querySelectorAll('[data-step-panel]').forEach(p=>p.classList.toggle('active',Number(p.dataset.stepPanel)===step));
        document.querySelectorAll('[data-step-indicator]').forEach(i=>{
            const n=Number(i.dataset.stepIndicator);
            i.classList.toggle('active',n===step); i.classList.toggle('done',n<step);
        });
    }
    function validatePanel(step){
        const panel=document.querySelector(`[data-step-panel="${step}"]`);

        /*
         * Clear our custom time error BEFORE running the browser's normal
         * validity check. Otherwise an old "end time" error can remain stuck
         * even after the user corrects the time.
         */
        const startInput=document.getElementById('startTime');
        const endInput=document.getElementById('endTime');
        if(endInput) endInput.setCustomValidity('');

        const fields=panel.querySelectorAll('input,select,textarea');
        for(const f of fields){
            if(!f.checkValidity()){
                f.reportValidity();
                return false;
            }
        }

        if(step===2){
            if(startInput.value && endInput.value){
                const startMinutes=timeToMinutes(startInput.value);
                const endMinutes=timeToMinutes(endInput.value);

                if(endMinutes<=startMinutes){
                    endInput.setCustomValidity('End time must be later than start time.');
                    endInput.reportValidity();
                    return false;
                }
            }
        }

        return true;
    }

    function timeToMinutes(value){
        const parts=String(value).split(':');
        if(parts.length<2) return -1;
        const hours=Number(parts[0]);
        const minutes=Number(parts[1]);
        if(!Number.isFinite(hours)||!Number.isFinite(minutes)) return -1;
        return (hours*60)+minutes;
    }

    function clearTimeValidity(){
        const endInput=document.getElementById('endTime');
        if(endInput) endInput.setCustomValidity('');
    }

    document.getElementById('startTime').addEventListener('input',clearTimeValidity);
    document.getElementById('startTime').addEventListener('change',clearTimeValidity);
    document.getElementById('endTime').addEventListener('input',clearTimeValidity);
    document.getElementById('endTime').addEventListener('change',clearTimeValidity);
    document.querySelectorAll('[data-next]').forEach(b=>b.onclick=()=>{const current=Number(b.closest('[data-step-panel]').dataset.stepPanel);if(current===2 && typeof checkSelectedTimeOverlap==='function' && checkSelectedTimeOverlap()){bookingOverlapWarning.scrollIntoView({behavior:'smooth',block:'nearest'});return;}if(validatePanel(current))setStep(Number(b.dataset.next))});
    document.querySelectorAll('[data-back]').forEach(b=>b.onclick=()=>setStep(Number(b.dataset.back)));

    function openBooking(btn){
        bookingForm.reset(); setStep(1);
        resourceBookingId.value=btn.dataset.id;
        resourceBookingName.textContent='Booking: '+btn.dataset.name;
        resourceBookingDisplay.textContent=btn.dataset.name;
        resourceBookingCapacity.textContent=btn.dataset.capacity+' people';
        bookingDate.min='<?=date('Y-m-d', strtotime('+7 days'))?>';
        if(typeof selectedDateBookings!=='undefined') selectedDateBookings=[];
        const bookedPanel=document.getElementById('bookedDatePanel'); if(bookedPanel) bookedPanel.hidden=true;
        const bookedChips=document.getElementById('bookedDateChips'); if(bookedChips) bookedChips.innerHTML='';
        const overlapWarning=document.getElementById('bookingOverlapWarning'); if(overlapWarning){overlapWarning.hidden=true;overlapWarning.textContent='';}
        const duration=document.getElementById('bookingDuration'); if(duration) duration.textContent='—';
        document.getElementById('proofPreview').style.display='none';
        bookingModal.classList.add('open');bookingModal.setAttribute('aria-hidden','false');lock();
        setTimeout(()=>document.getElementById('celebrationType').focus(),60);
    }
    function closeBooking(){bookingModal.classList.remove('open');bookingModal.setAttribute('aria-hidden','true');unlock()}
    document.querySelectorAll('.resource-book-btn').forEach(b=>{if(!b.disabled)b.onclick=()=>openBooking(b)});
    document.querySelectorAll('[data-close-booking]').forEach(b=>b.onclick=closeBooking);
    bookingModal.onclick=e=>{if(e.target===bookingModal)closeBooking()};

    document.getElementById('paymentProof').addEventListener('change',function(){
        const file=this.files && this.files[0], wrap=document.getElementById('proofPreview'), img=document.getElementById('proofPreviewImage');
        if(!file){wrap.style.display='none';img.removeAttribute('src');return}
        if(file.size>5*1024*1024){this.value='';alert('Proof of payment must not exceed 5 MB.');wrap.style.display='none';return}
        if(!['image/jpeg','image/png','image/webp'].includes(file.type)){this.value='';alert('Please upload JPG, JPEG, PNG, or WEBP only.');wrap.style.display='none';return}
        const reader=new FileReader();reader.onload=e=>{img.src=e.target.result;wrap.style.display='block'};reader.readAsDataURL(file);
    });

    bookingForm.addEventListener('submit',e=>{if((typeof checkSelectedTimeOverlap==='function' && checkSelectedTimeOverlap()) || !validatePanel(3))e.preventDefault()});
    document.addEventListener('keydown',e=>{
        if(e.key==='Escape'){
            if(approveBookingModal.classList.contains('open')) closeApproveBooking();
            else if(rejectBookingModal.classList.contains('open')) closeRejectBooking();
            else if(deleteBookingModal.classList.contains('open')) closeDeleteBooking();
            else if(deleteResourceModal.classList.contains('open')) closeDeleteResource();
            else if(bookingModal.classList.contains('open')) closeBooking();
            else if(resourceModal.classList.contains('open')) closeResource();
        }
    });
})();
</script>
<script src="../assets/js/script.js"></script>
<script>
    // Automatically show the total duration between Start Time and End Time.
    const durationOutput = document.getElementById('bookingDuration');

    function updateBookingDuration(){
        const startValue = document.getElementById('startTime').value;
        const endValue = document.getElementById('endTime').value;

        if(!startValue || !endValue){
            durationOutput.textContent = '—';
            return;
        }

        const [startHour,startMinute] = startValue.split(':').map(Number);
        const [endHour,endMinute] = endValue.split(':').map(Number);
        const startMinutes = startHour * 60 + startMinute;
        const endMinutes = endHour * 60 + endMinute;
        const totalMinutes = endMinutes - startMinutes;

        if(totalMinutes <= 0){
            durationOutput.textContent = '—';
            return;
        }

        const hours = Math.floor(totalMinutes / 60);
        const minutes = totalMinutes % 60;
        let label = '';

        if(hours > 0){
            label += hours + (hours === 1 ? ' hour' : ' hours');
        }
        if(minutes > 0){
            label += (label ? ' ' : '') + minutes + (minutes === 1 ? ' minute' : ' minutes');
        }

        durationOutput.textContent = label;
    }

    document.getElementById('startTime').addEventListener('input', updateBookingDuration);
    document.getElementById('startTime').addEventListener('change', updateBookingDuration);
    document.getElementById('endTime').addEventListener('input', updateBookingDuration);
    document.getElementById('endTime').addEventListener('change', updateBookingDuration);


    // Show existing active bookings below Hours Duration and warn on overlap.
    const bookedDatePanel = document.getElementById('bookedDatePanel');
    const bookedDateChips = document.getElementById('bookedDateChips');
    const bookingOverlapWarning = document.getElementById('bookingOverlapWarning');
    let selectedDateBookings = [];

    function minutesFromTime(value){
        if(!value) return null;
        const parts = value.split(':').map(Number);
        return parts[0] * 60 + parts[1];
    }

    function checkSelectedTimeOverlap(){
        bookingOverlapWarning.hidden = true;
        bookingOverlapWarning.textContent = '';

        const startValue = document.getElementById('startTime').value;
        const endValue = document.getElementById('endTime').value;
        if(!startValue || !endValue || !selectedDateBookings.length) return false;

        const selectedStart = minutesFromTime(startValue) - 120;
        const selectedEnd = minutesFromTime(endValue);

        for(const booking of selectedDateBookings){
            const busyStart = minutesFromTime(booking.start);
            const busyEnd = minutesFromTime(booking.end);

            if(selectedStart < busyEnd && selectedEnd > busyStart){
                const blockedLabel = booking.label || booking.status || 'blocked schedule';
                bookingOverlapWarning.textContent =
                    `This event or its 2-hour preparation period overlaps ${blockedLabel} (${booking.start_label} – ${booking.end_label}). Please choose a different time.`;
                bookingOverlapWarning.hidden = false;
                return true;
            }
        }
        return false;
    }

    async function loadBookedTimesForDate(){
        const date = document.getElementById('bookingDate').value;
        const resourceId = document.getElementById('bookingResourceId').value;

        selectedDateBookings = [];
        bookedDateChips.innerHTML = '';
        bookedDatePanel.hidden = true;
        bookingOverlapWarning.hidden = true;

        if(!date || !resourceId) return;

        try{
            const query = new URLSearchParams({
                ajax: 'booked_resource_times',
                resource_id: resourceId,
                date: date
            });

            const response = await fetch('resources.php?' + query.toString(), {
                headers: {'X-Requested-With':'XMLHttpRequest'},
                cache: 'no-store'
            });
            const data = await response.json();

            if(!data.ok) return;
            selectedDateBookings = Array.isArray(data.bookings) ? data.bookings : [];

            if(selectedDateBookings.length){
                bookedDatePanel.hidden = false;

                selectedDateBookings.forEach(booking => {
                    const chip = document.createElement('span');
                    chip.className = 'booked-time-chip ' + String(booking.status || '').toLowerCase();
                    chip.textContent = `${booking.start_label} – ${booking.end_label} · ${booking.label || booking.status}`;
                    bookedDateChips.appendChild(chip);
                });
            }

            checkSelectedTimeOverlap();
        }catch(error){
            console.error('Unable to load booked resource times:', error);
        }
    }

    document.getElementById('bookingDate').addEventListener('change', loadBookedTimesForDate);
    document.getElementById('startTime').addEventListener('input', checkSelectedTimeOverlap);
    document.getElementById('startTime').addEventListener('change', checkSelectedTimeOverlap);
    document.getElementById('endTime').addEventListener('input', checkSelectedTimeOverlap);
    document.getElementById('endTime').addEventListener('change', checkSelectedTimeOverlap);

</script>




<script>
document.addEventListener('DOMContentLoaded', function () {
    const bookingForm = document.getElementById('bookingForm');
    if (!bookingForm) return;

    function fieldHasValidValue(field) {
        if (!field || field.disabled || field.type === 'hidden' || field.type === 'file') {
            return false;
        }

        const value = String(field.value || '').trim();
        if (value === '') return false;

        if (field.name === 'contact_number') {
            return /^\d{11}$/.test(value);
        }

        if (field.type === 'email' || field.name === 'email_address') {
            if (value === '') return false;
            return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
        }

        if (field.type === 'number') {
            if (field.required && value === '') return false;
            return field.checkValidity();
        }

        return field.checkValidity();
    }

    function refreshAutoHighlights() {
        bookingForm.querySelectorAll(
            '.booking-field input:not([type="hidden"]):not([type="file"]), .booking-field select'
        ).forEach(function (field) {
            field.classList.toggle('auto-valid', fieldHasValidValue(field));
        });
    }

    function currentPanel() {
        return bookingForm.querySelector('.wizard-panel.active');
    }

    function currentStepIsValid() {
        const panel = currentPanel();
        if (!panel) return false;

        const requiredFields = Array.from(
            panel.querySelectorAll('input[required], select[required], textarea[required]')
        );

        return requiredFields.every(function (field) {
            if (field.type === 'file') {
                return field.files && field.files.length > 0;
            }
            return field.checkValidity() && String(field.value || '').trim() !== '';
        });
    }

    function refreshNextButton() {
        const panel = currentPanel();
        if (!panel) return;

        const nextButton = panel.querySelector('[data-next]');
        if (!nextButton) return;

        nextButton.disabled = !currentStepIsValid();
    }

    function refreshBookingValidationUI() {
        refreshAutoHighlights();
        refreshNextButton();
    }

    bookingForm.addEventListener('input', refreshBookingValidationUI);
    bookingForm.addEventListener('change', refreshBookingValidationUI);

    document.querySelectorAll('.resource-book-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            setTimeout(refreshBookingValidationUI, 0);
        });
    });

    bookingForm.querySelectorAll('[data-next], [data-prev]').forEach(function (button) {
        button.addEventListener('click', function () {
            setTimeout(refreshBookingValidationUI, 0);
        });
    });

    /* MutationObserver catches the wizard changing from Information -> Schedule -> Payment. */
    const observer = new MutationObserver(refreshBookingValidationUI);
    bookingForm.querySelectorAll('.wizard-panel').forEach(function (panel) {
        observer.observe(panel, { attributes: true, attributeFilter: ['class'] });
    });

    refreshBookingValidationUI();
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    ['chairQuantity', 'tableQuantity'].forEach(function (id) {
        const input = document.getElementById(id);
        if (!input) return;

        input.addEventListener('focus', function () {
            if (this.value === '0') {
                this.value = '';
            }
        });

        input.addEventListener('blur', function () {
            if (this.value.trim() === '') {
                this.value = '0';
                this.dispatchEvent(new Event('input', { bubbles: true }));
                this.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    });
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const bookingForm = document.getElementById('bookingForm');
    if (!bookingForm) return;

    function schedulePanel() {
        return bookingForm.querySelector('.wizard-panel[data-panel="2"]')
            || bookingForm.querySelectorAll('.wizard-panel')[1]
            || null;
    }

    function visibleConflictWarning(panel) {
        if (!panel) return false;

        const warning = panel.querySelector('.booking-overlap-warning');
        if (!warning) return false;

        const style = window.getComputedStyle(warning);
        const visible =
            style.display !== 'none' &&
            style.visibility !== 'hidden' &&
            warning.offsetParent !== null;

        return visible && warning.textContent.trim() !== '';
    }

    function scheduleFieldsValid(panel) {
        if (!panel) return false;

        const date = panel.querySelector('[name="booking_date"]');
        const start = panel.querySelector('[name="start_time"]');
        const end = panel.querySelector('[name="end_time"]');

        if (!date || !start || !end) return false;
        if (!date.value || !start.value || !end.value) return false;
        if (!date.checkValidity() || !start.checkValidity() || !end.checkValidity()) return false;

        const startMinutes = start.value.split(':').reduce((a, v, i) => i === 0 ? Number(v) * 60 : a + Number(v), 0);
        const endMinutes = end.value.split(':').reduce((a, v, i) => i === 0 ? Number(v) * 60 : a + Number(v), 0);

        return endMinutes > startMinutes;
    }

    function refreshScheduleNext() {
        const panel = schedulePanel();
        if (!panel) return;

        const next = panel.querySelector('[data-next]');
        if (!next) return;

        const valid =
            scheduleFieldsValid(panel) &&
            !visibleConflictWarning(panel);

        next.disabled = !valid;
        next.setAttribute('aria-disabled', valid ? 'false' : 'true');
    }

    ['input', 'change'].forEach(function (eventName) {
        bookingForm.addEventListener(eventName, function () {
            setTimeout(refreshScheduleNext, 0);
        });
    });

    const panel = schedulePanel();
    if (panel) {
        const observer = new MutationObserver(function () {
            refreshScheduleNext();
        });

        observer.observe(panel, {
            subtree: true,
            childList: true,
            characterData: true,
            attributes: true,
            attributeFilter: ['class', 'style', 'hidden']
        });
    }

    /* Run after the existing availability/conflict script has updated the UI. */
    setTimeout(refreshScheduleNext, 0);
    setTimeout(refreshScheduleNext, 100);
});
</script>


<script>
document.addEventListener('DOMContentLoaded', function () {
    const bookingForm = document.getElementById('bookingForm');
    if (!bookingForm) return;

    const resourceDisplay = document.getElementById('bookingResourceDisplay');
    const chairInput = document.getElementById('chairQuantity');
    const tableInput = document.getElementById('tableQuantity');
    const startInput = document.getElementById('startTime');
    const endInput = document.getElementById('endTime');

    const summaryResource = document.getElementById('paymentSummaryResource');
    const summaryDuration = document.getElementById('paymentSummaryDuration');
    const chargeList = document.getElementById('resourceChargeList');
    const totalOutput = document.getElementById('estimatedHallTotal');
    const balanceOutput = document.getElementById('estimatedRemainingBalance');

    function peso(value) {
        return '₱' + Number(value || 0).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function getDurationHours() {
        if (!startInput || !endInput || !startInput.value || !endInput.value) return 0;

        const [sh, sm] = startInput.value.split(':').map(Number);
        const [eh, em] = endInput.value.split(':').map(Number);
        const minutes = (eh * 60 + em) - (sh * 60 + sm);

        return minutes > 0 ? minutes / 60 : 0;
    }

    function durationLabel(hours) {
        if (!hours) return '—';

        const totalMinutes = Math.round(hours * 60);
        const h = Math.floor(totalMinutes / 60);
        const m = totalMinutes % 60;
        let parts = [];

        if (h) parts.push(h + (h === 1 ? ' hour' : ' hours'));
        if (m) parts.push(m + (m === 1 ? ' minute' : ' minutes'));

        return parts.join(' ');
    }

    function addCharge(items, label, amount) {
        items.push({ label: label, amount: Number(amount || 0) });
    }

    function updatePaymentSummary() {
        if (!chargeList || !totalOutput || !balanceOutput) return;

        const resourceName = resourceDisplay ? resourceDisplay.textContent.trim() : '';
        const lowerName = resourceName.toLowerCase();
        const duration = getDurationHours();
        const chairs = Math.max(0, parseInt(chairInput?.value || '0', 10) || 0);
        const tables = Math.max(0, parseInt(tableInput?.value || '0', 10) || 0);

        if (summaryResource) summaryResource.textContent = resourceName || '—';
        if (summaryDuration) summaryDuration.textContent = durationLabel(duration);

        let items = [];

        if (lowerName.includes('4th') || lowerName.includes('4f') || lowerName.includes('open hall')) {
            addCharge(items, 'Preparation (2 hours)', 300);
            addCharge(items, 'Hall use' + (duration ? ' (' + durationLabel(duration) + ')' : ''), duration * 1500);
            addCharge(items, 'Sound system', 1500);
            addCharge(items, 'Chairs (' + chairs + ')', chairs * 10);
            addCharge(items, 'Tables (' + tables + ')', tables * 50);
            addCharge(items, 'Cleaning', 1000);
        } else if (lowerName.includes('2nd') || lowerName.includes('2f') || lowerName.includes('social hall')) {
            addCharge(items, 'Preparation (2 hours, no aircon)', 500);

            let hallUse = 0;
            if (duration > 0) {
                hallUse = 5000;
                if (duration > 3) {
                    hallUse += Math.ceil(duration - 3) * 1000;
                }
            }
            addCharge(items, 'Hall use' + (duration ? ' (' + durationLabel(duration) + ')' : ''), hallUse);
            addCharge(items, 'Sound system', 1500);
            addCharge(items, 'Chairs (' + chairs + ')', chairs * 10);
            addCharge(items, 'Tables (' + tables + ')', tables * 50);
        }

        const total = items.reduce((sum, item) => sum + item.amount, 0);
        const reservationFee = 1000;
        const remaining = Math.max(0, total - reservationFee);

        chargeList.innerHTML = items.map(function (item) {
            return '<div><span>' + item.label + '</span><strong>' + peso(item.amount) + '</strong></div>';
        }).join('');

        totalOutput.textContent = peso(total);
        balanceOutput.textContent = peso(remaining);
    }

    [chairInput, tableInput, startInput, endInput].forEach(function (input) {
        if (!input) return;
        input.addEventListener('input', updatePaymentSummary);
        input.addEventListener('change', updatePaymentSummary);
    });

    document.querySelectorAll('.resource-book-btn').forEach(function (button) {
        button.addEventListener('click', function () {
            setTimeout(updatePaymentSummary, 0);
        });
    });

    bookingForm.querySelectorAll('[data-next], [data-back]').forEach(function (button) {
        button.addEventListener('click', function () {
            setTimeout(updatePaymentSummary, 0);
        });
    });

    updatePaymentSummary();
});
</script>

</body>
</html>
