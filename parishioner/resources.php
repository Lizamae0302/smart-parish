<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/mass_schedule.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

date_default_timezone_set('Asia/Manila');

$u = current_user();

/* ============================================================
   SAFE BOOKING TEXT / PERSON-NAME VALIDATION
   ============================================================ */

function resource_clean_text(string $value, int $maxLength = 150): string
{
    $value = str_replace("\0", '', $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    $value = strip_tags($value);
    $value = trim($value);
    return mb_substr($value, 0, $maxLength);
}

function resource_valid_person_name(string $value): bool
{
    return $value !== ''
        && preg_match('/^[\p{L}\s]+$/u', $value) === 1;
}

function resource_valid_plain_text(string $value): bool
{
    return $value !== ''
        && preg_match('/^[\p{L}\p{N}\s,.\-\/#()]+$/u', $value) === 1;
}



/*
|--------------------------------------------------------------------------
| PAYMENT SETTINGS
|--------------------------------------------------------------------------
| Uses the same payment settings configured by the admin.
|--------------------------------------------------------------------------
*/

$pdo->exec("INSERT IGNORE INTO payment_settings(id) VALUES(1)");

$paymentSettings = $pdo->query(
    "SELECT * FROM payment_settings WHERE id=1"
)->fetch(PDO::FETCH_ASSOC) ?: [];


/*
|--------------------------------------------------------------------------
| UPLOAD PAYMENT PROOF
|--------------------------------------------------------------------------
*/

function resource_booking_upload(
    array $file,
    string $referenceNo
): string {

    if (
        !isset($file['error']) ||
        $file['error'] !== UPLOAD_ERR_OK
    ) {
        throw new Exception(
            'Proof of payment is required.'
        );
    }


    if (
        ($file['size'] ?? 0)
        > 5 * 1024 * 1024
    ) {
        throw new Exception(
            'Proof of payment must not exceed 5 MB.'
        );
    }


    $finfo = new finfo(
        FILEINFO_MIME_TYPE
    );


    $mime = $finfo->file(
        $file['tmp_name']
    );


    $allowed = [

        'image/jpeg' => 'jpg',

        'image/png' => 'png',

        'image/webp' => 'webp'

    ];


    if (
        !isset(
            $allowed[$mime]
        )
    ) {

        throw new Exception(
            'Proof of payment must be JPG, JPEG, PNG, or WEBP.'
        );

    }


    $uploadDir =
        dirname(__DIR__)
        . '/uploads/payment_receipts/';


    if (
        !is_dir($uploadDir) &&
        !mkdir(
            $uploadDir,
            0775,
            true
        ) &&
        !is_dir($uploadDir)
    ) {

        throw new Exception(
            'Unable to create the payment receipt upload folder.'
        );

    }


    $filename =
        $referenceNo
        . '-'
        . bin2hex(
            random_bytes(5)
        )
        . '.'
        . $allowed[$mime];


    $target =
        $uploadDir
        . $filename;


    if (
        !move_uploaded_file(
            $file['tmp_name'],
            $target
        )
    ) {

        throw new Exception(
            'Unable to upload the proof of payment.'
        );

    }


    return
        'uploads/payment_receipts/'
        . $filename;
}


/*
|--------------------------------------------------------------------------
| AJAX - GET BOOKED TIMES
|--------------------------------------------------------------------------
| This checks ALL active bookings for the selected resource.
|
| Important:
| A parishioner does not need to know who booked the resource.
| They only receive the occupied time slots.
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['ajax'] ?? '')
        === 'booked_resource_times'
) {

    header(
        'Content-Type: application/json; charset=utf-8'
    );


    $resourceId =
        (int)(
            $_GET['resource_id']
            ?? 0
        );


    $bookingDate =
        trim(
            $_GET['date']
            ?? ''
        );


    if (
        $resourceId < 1 ||
        !preg_match(
            '/^\d{4}-\d{2}-\d{2}$/',
            $bookingDate
        )
    ) {

        echo json_encode([

            'ok' => false,

            'bookings' => []

        ]);

        exit;

    }


    $stmt = $pdo->prepare(

        "SELECT
            start_time,
            end_time,
            status

         FROM appointments

         WHERE resource_id = ?

           AND appointment_date = ?

           AND status NOT IN (
                'completed',
                'rejected',
                'cancelled'
           )

         ORDER BY start_time ASC"

    );


    $stmt->execute([

        $resourceId,

        $bookingDate

    ]);


    $bookings = [];


    foreach (
        $stmt->fetchAll(
            PDO::FETCH_ASSOC
        ) as $row
    ) {

        $bookings[] = [

            'block_start' => date('H:i', strtotime('-2 hours', strtotime((string)$row['start_time']))),

            'start' =>
                substr(
                    (string)$row['start_time'],
                    0,
                    5
                ),

            'end' =>
                substr(
                    (string)$row['end_time'],
                    0,
                    5
                ),

            'start_label' =>
                date(
                    'g:i A',
                    strtotime(
                        $row['start_time']
                    )
                ),

            'end_label' =>
                date(
                    'g:i A',
                    strtotime(
                        $row['end_time']
                    )
                ),

            'status' =>
                ucfirst(
                    (string)$row['status']
                )

        ];

    }


    // Add parish events to the blocked schedules shown to the parishioner.
    $eventStmt = $pdo->prepare(
        "SELECT title, start_time, end_time FROM events
         WHERE event_date = ?
           AND start_time IS NOT NULL
           AND end_time IS NOT NULL
         ORDER BY start_time"
    );
    $eventStmt->execute([$bookingDate]);
    foreach ($eventStmt->fetchAll(PDO::FETCH_ASSOC) as $event) {
        $bookings[] = [
            'block_start' => substr((string)$event['start_time'], 0, 5),
            'start' => substr((string)$event['start_time'], 0, 5),
            'end' => substr((string)$event['end_time'], 0, 5),
            'start_label' => date('g:i A', strtotime($event['start_time'])),
            'end_label' => date('g:i A', strtotime($event['end_time'])),
            'status' => (string)($event['title'] ?: 'Parish Event')
        ];
    }

    // Add Holy Mass schedules to the blocked schedules shown to the parishioner.
    foreach (blessing_masses_for_date($pdo, $bookingDate) as $mass) {
        $bookings[] = [
            'block_start' => substr((string)$mass['start_time'], 0, 5),
            'start' => substr((string)$mass['start_time'], 0, 5),
            'end' => substr((string)$mass['end_time'], 0, 5),
            'start_label' => date('g:i A', strtotime($mass['start_time'])),
            'end_label' => date('g:i A', strtotime($mass['end_time'])),
            'status' => (string)($mass['title'] ?: 'Holy Mass')
        ];
    }

    echo json_encode([

        'ok' => true,

        'bookings' => $bookings

    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| BOOK RESOURCE
|--------------------------------------------------------------------------
| Parishioners are ONLY allowed to create bookings here.
|
| They cannot:
| - add resources
| - edit resources
| - activate/deactivate resources
| - delete resources
| - approve bookings
| - reject bookings
| - complete bookings
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD']
    === 'POST'
) {

    verify_csrf();


    $action =
        $_POST['action']
        ?? '';


    if (
        $action === 'book'
    ) {

        $resourceId =
            (int)(
                $_POST['resource_id']
                ?? 0
            );


        $celebrationType =
            resource_clean_text(
                (string)($_POST['celebration_type'] ?? ''),
                150
            );


        $requestorName =
            resource_clean_text(
                (string)($_POST['requestor_name'] ?? ''),
                150
            );


        $contactNumber =
            trim(
                $_POST['contact_number']
                ?? ''
            );


        $emailAddress =
            trim(
                $_POST['email_address']
                ?? ''
            );


        $bookingDate =
            trim(
                $_POST['booking_date']
                ?? ''
            );


        $startTime =
            trim(
                $_POST['start_time']
                ?? ''
            );


        $endTime =
            trim(
                $_POST['end_time']
                ?? ''
            );


        /*
         * Resource reservation fee is fixed at ₱1,000.
         * Do not trust a browser-submitted amount.
         */
        $amount = '1000.00';


        $paymentMethod =
            'online';


        /*
        |--------------------------------------------------------------------------
        | GET RESOURCE DIRECTLY FROM ADMIN RESOURCE TABLE
        |--------------------------------------------------------------------------
        */

        $resourceStmt =
            $pdo->prepare(

                "SELECT *

                 FROM resources

                 WHERE id = ?

                   AND is_deleted = 0

                 LIMIT 1"

            );


        $resourceStmt->execute([

            $resourceId

        ]);


        $resource =
            $resourceStmt->fetch(
                PDO::FETCH_ASSOC
            );


        try {


            /*
            |--------------------------------------------------------------------------
            | VALIDATE RESOURCE
            |--------------------------------------------------------------------------
            */

            if (!$resource) {

                throw new Exception(
                    'This resource is no longer available.'
                );

            }


            /*
            |--------------------------------------------------------------------------
            | ADMIN DEACTIVATED RESOURCE
            |--------------------------------------------------------------------------
            */

            if (
                $resource['status']
                !== 'available'
            ) {

                throw new Exception(
                    'This resource is currently unavailable for booking.'
                );

            }


            /*
            |--------------------------------------------------------------------------
            | VALIDATE INFORMATION
            |--------------------------------------------------------------------------
            */

            if (
                $celebrationType === ''
            ) {

                throw new Exception(
                    'Type of celebration is required.'
                );

            }

            if (
                !resource_valid_plain_text($celebrationType)
            ) {

                throw new Exception(
                    'Type of celebration contains unsupported special characters.'
                );

            }


            if (
                $requestorName === ''
            ) {

                throw new Exception(
                    'Requestor name is required.'
                );

            }

            if (
                !resource_valid_person_name($requestorName)
            ) {

                throw new Exception(
                    'Requestor name may contain letters and spaces only.'
                );

            }


            if (
                $contactNumber === ''
            ) {

                throw new Exception(
                    'Contact number is required.'
                );

            }


            if (
                !preg_match(
                    '/^\d{11}$/',
                    $contactNumber
                )
            ) {

                throw new Exception(
                    'Contact number must contain exactly 11 digits.'
                );

            }


            if (
                $emailAddress !== '' &&
                !filter_var(
                    $emailAddress,
                    FILTER_VALIDATE_EMAIL
                )
            ) {

                throw new Exception(
                    'Please enter a valid email address.'
                );

            }


            if (
                $bookingDate === ''
            ) {

                throw new Exception(
                    'Booking date is required.'
                );

            }


            if (
                $startTime === '' ||
                $endTime === ''
            ) {

                throw new Exception(
                    'Start time and end time are required.'
                );

            }


            if (
                strtotime($bookingDate)
                <
                strtotime(
                    date('Y-m-d')
                )
            ) {

                throw new Exception(
                    'You cannot book a resource for a past date.'
                );

            }

            if (
                $bookingDate < date('Y-m-d', strtotime('+7 days'))
            ) {

                throw new Exception(
                    'Event hall/resource bookings must be booked at least 1 week in advance.'
                );

            }


            $start =
                new DateTime(
                    $bookingDate
                    . ' '
                    . $startTime
                );


            $end =
                new DateTime(
                    $bookingDate
                    . ' '
                    . $endTime
                );


            if (
                $end <= $start
            ) {

                throw new Exception(
                    'End time must be later than start time.'
                );

            }


            if (
                $amount === '' ||
                !is_numeric($amount) ||
                (float)$amount <= 0
            ) {

                throw new Exception(
                    'Please enter a valid payment amount.'
                );

            }


            /*
            |--------------------------------------------------------------------------
            | NO DOUBLE BOOKING
            |--------------------------------------------------------------------------
            |
            | Example:
            |
            | Existing:
            | October 18
            | 8:00 AM - 9:00 AM
            |
            | Another user cannot choose:
            | 8:00 AM - 9:00 AM
            | 8:30 AM - 9:30 AM
            | 7:30 AM - 8:30 AM
            |
            | until the old booking becomes:
            | completed / rejected / cancelled
            |--------------------------------------------------------------------------
            */

            // Both halls/resources reserve a 2-hour preparation period before the event.
            $preparationStart = (clone $start)->modify('-2 hours');
            $blockedStartTime = $preparationStart->format('H:i:s');
            $blockedEndTime = $end->format('H:i:s');

            // Block parish events that overlap either preparation or the actual event.
            $eventConflict = $pdo->prepare(
                "SELECT title, start_time, end_time
                 FROM events
                 WHERE event_date = ?
                   AND start_time IS NOT NULL
                   AND end_time IS NOT NULL
                   AND start_time < ?
                   AND end_time > ?
                 ORDER BY start_time
                 LIMIT 1"
            );
            $eventConflict->execute([
                $bookingDate,
                $blockedEndTime,
                $blockedStartTime
            ]);
            if ($event = $eventConflict->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception(
                    'This schedule is unavailable because the preparation/event period overlaps the parish event "' .
                    ($event['title'] ?: 'Scheduled Event') . '" (' .
                    date('g:i A', strtotime($event['start_time'])) . ' - ' .
                    date('g:i A', strtotime($event['end_time'])) . ').'
                );
            }

            // Block Holy Masses that overlap either preparation or the actual event.
            if ($mass = mass_conflict($pdo, $bookingDate, $blockedStartTime, $blockedEndTime)) {
                throw new Exception(
                    'This schedule is unavailable because the preparation/event period overlaps ' .
                    ($mass['title'] ?: 'Holy Mass') . ' (' .
                    date('g:i A', strtotime($mass['start_time'])) . ' - ' .
                    date('g:i A', strtotime($mass['end_time'])) . ').'
                );
            }

            // Fetch active bookings for this resource/date and compare in PHP.
            // This avoids MariaDB TIME_SUB/INTERVAL compatibility problems.
            $conflictStmt = $pdo->prepare(
                "SELECT id, reference_no, start_time, end_time, status
                 FROM appointments
                 WHERE resource_id = ?
                   AND appointment_date = ?
                   AND status NOT IN ('completed','rejected','cancelled')
                 ORDER BY start_time"
            );
            $conflictStmt->execute([$resourceId, $bookingDate]);

            $existingBooking = null;
            foreach ($conflictStmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                $existingStart = new DateTime($bookingDate . ' ' . $candidate['start_time']);
                $existingPrepStart = (clone $existingStart)->modify('-2 hours');
                $existingEnd = new DateTime($bookingDate . ' ' . $candidate['end_time']);

                if ($preparationStart < $existingEnd && $end > $existingPrepStart) {
                    $existingBooking = $candidate;
                    break;
                }
            }


            if (
                $existingBooking
            ) {

                $busyFrom =
                    date(
                        'g:i A',
                        strtotime(
                            $existingBooking[
                                'start_time'
                            ]
                        )
                    );


                $busyTo =
                    date(
                        'g:i A',
                        strtotime(
                            $existingBooking[
                                'end_time'
                            ]
                        )
                    );


                throw new Exception(

                    'This resource is already booked on '

                    . date(
                        'F j, Y',
                        strtotime(
                            $bookingDate
                        )
                    )

                    . ' from '

                    . $busyFrom

                    . ' to '

                    . $busyTo

                    . '. Please choose another available time.'

                );

            }


            /*
            |--------------------------------------------------------------------------
            | REFERENCE NUMBER
            |--------------------------------------------------------------------------
            */

            $referenceNo =

                'RB-'

                . date('Ymd')

                . '-'

                . strtoupper(
                    bin2hex(
                        random_bytes(3)
                    )
                );


            /*
            |--------------------------------------------------------------------------
            | PAYMENT PROOF
            |--------------------------------------------------------------------------
            */

            $receiptPath =
                resource_booking_upload(

                    $_FILES[
                        'payment_proof'
                    ] ?? [],

                    $referenceNo

                );


            try {


                $pdo->beginTransaction();


                /*
                |--------------------------------------------------------------------------
                | CREATE APPOINTMENT
                |--------------------------------------------------------------------------
                */

                $stmt =
                    $pdo->prepare(

                        "INSERT INTO appointments

                        (
                            reference_no,
                            user_id,
                            service_id,
                            resource_id,
                            requestor_name,
                            contact_number,
                            email_address,
                            celebration_type,
                            booking_amount,
                            appointment_date,
                            start_time,
                            end_time,
                            notes,
                            status,
                            payment_method,
                            receipt_path,
                            payment_status
                        )

                        VALUES
                        (
                            ?,
                            ?,
                            NULL,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            ?,
                            'pending',
                            ?,
                            ?,
                            'pending'
                        )"

                    );


                $stmt->execute([

                    $referenceNo,

                    $u['id'],

                    $resourceId,

                    $requestorName,

                    $contactNumber,

                    $emailAddress !== ''
                        ? $emailAddress
                        : null,

                    $celebrationType,

                    number_format(
                        (float)$amount,
                        2,
                        '.',
                        ''
                    ),

                    $bookingDate,

                    $start->format(
                        'H:i:s'
                    ),

                    $end->format(
                        'H:i:s'
                    ),

                    'Resource booking for '
                    . $resource['name'],

                    $paymentMethod,

                    $receiptPath

                ]);


                $createdBookingId = (int)$pdo->lastInsertId();
                $_SESSION['resource_booking_success_id'] = $createdBookingId;


                log_activity(

                    $pdo,

                    $u['id'],

                    'Booked resource',

                    $resource['name']
                    . ' - '
                    . $referenceNo

                );


                $pdo->commit();


                flash(

                    'success',

                    'Resource booked successfully. '
                    . 'Reference: '
                    . $referenceNo
                    . '. Your booking is now pending approval.'

                );


            } catch (
                Throwable $dbError
            ) {


                if (
                    $pdo->inTransaction()
                ) {

                    $pdo->rollBack();

                }


                $diskPath =

                    dirname(__DIR__)

                    . '/'

                    . $receiptPath;


                if (
                    is_file($diskPath)
                ) {

                    @unlink(
                        $diskPath
                    );

                }


                throw $dbError;

            }


        } catch (
            Throwable $e
        ) {

            flash(

                'error',

                $e->getMessage()

            );

        }


    } else {


        /*
        |--------------------------------------------------------------------------
        | SECURITY
        |--------------------------------------------------------------------------
        | Parishioners cannot send admin resource actions manually.
        |--------------------------------------------------------------------------
        */

        flash(

            'error',

            'You are not allowed to perform that resource action.'

        );

    }


    redirect(
        'resources.php'
    );

}


/*
|--------------------------------------------------------------------------
| GET RESOURCES
|--------------------------------------------------------------------------
|
| THIS IS THE ADMIN -> PARISHIONER CONNECTION.
|
| The admin resources.php uses the SAME "resources" table.
|
| Therefore:
|
| Admin adds       -> appears here
| Admin edits      -> changes here
| Admin deactivates-> unavailable here
| Admin activates  -> available here
| Admin deletes    -> disappears here
|--------------------------------------------------------------------------
*/

$rows =
    $pdo->query(

        "SELECT
            r.*,

            (
                SELECT COUNT(*)

                FROM appointments a

                WHERE
                    a.resource_id = r.id

                    AND
                    a.appointment_date = CURDATE()

                    AND
                    a.status = 'approved'

            ) AS today_count

         FROM resources r

         WHERE r.is_deleted = 0

         ORDER BY r.name ASC"

    )->fetchAll(
        PDO::FETCH_ASSOC
    );


/*
|--------------------------------------------------------------------------
| PARISHIONER'S OWN BOOKINGS ONLY
|--------------------------------------------------------------------------
|
| IMPORTANT:
| Do NOT show everybody's resource bookings to parishioners.
|--------------------------------------------------------------------------
*/

$bookingStmt =
    $pdo->prepare(

        "SELECT
            a.*,
            r.name AS resource_name

         FROM appointments a

         INNER JOIN resources r
            ON r.id = a.resource_id

         WHERE
            a.resource_id IS NOT NULL

            AND
            a.service_id IS NULL

            AND
            a.user_id = ?

         ORDER BY
            a.created_at DESC"

    );


$bookingStmt->execute([

    $u['id']

]);


$resourceBookings =
    $bookingStmt->fetchAll(
        PDO::FETCH_ASSOC
    );


/* ============================================================
   JUST-SUBMITTED RESOURCE BOOKING
   ============================================================ */

$submittedResourceBooking = null;

if (!empty($_SESSION['resource_booking_success_id'])) {

    $submittedBookingId = (int)$_SESSION['resource_booking_success_id'];
    unset($_SESSION['resource_booking_success_id']);

    $submittedStmt = $pdo->prepare(
        "SELECT
            a.*,
            r.name AS resource_name,
            r.capacity AS resource_capacity
         FROM appointments a
         INNER JOIN resources r ON r.id = a.resource_id
         WHERE a.id = ?
           AND a.user_id = ?
           AND a.resource_id IS NOT NULL
           AND a.service_id IS NULL
         LIMIT 1"
    );

    $submittedStmt->execute([
        $submittedBookingId,
        $u['id']
    ]);

    $submittedResourceBooking =
        $submittedStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}


$pageTitle =
    'Resources';


$eyebrow =
    'Parish Facilities';

?>
<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width,initial-scale=1"
>

<title>
    Resources | Smart Parish
</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css?v=parishioner-resources-20261016"
>


<style>

:root {

    --ivory: #FFF9ED;

    --gold: #D4AF37;

    --soft: #E7CF82;

    --brown: #3B2A1F;

    --brown2: #5A4030;

    --cream: #F6E8C8;

    --white: #FFFEFA;

}


/* ============================================================
   BODY
   ============================================================ */

body.modal-open {

    overflow: hidden;

}


/* ============================================================
   RESOURCE CARDS
   ============================================================ */

.parish-resource-card {

    position: relative;

    display: flex;

    flex-direction: column;

    min-height: 230px;

}


.parish-resource-card h2 {

    margin-bottom: 8px;

}


.parish-resource-description {

    flex: 1;

    line-height: 1.65;

}


.resource-information {

    display: flex;

    align-items: center;

    gap: 10px;

    flex-wrap: wrap;

    margin-top: 14px;

    padding-top: 14px;

    border-top:
        1px solid
        #F0DFA5;

}


.resource-capacity {

    color: var(--brown2);

    font-size: 13px;

}


.resource-card-actions {

    display: flex;

    gap: 8px;

    margin-top: 16px;

}


/* ============================================================
   STATUS
   ============================================================ */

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

    border:
        1px solid
        #B8DDBB;

}


.resource-status.unavailable {

    color: #A13C34;

    background: #FCEBE9;

    border:
        1px solid
        #F2C5C1;

}


/* ============================================================
   BOOK BUTTON
   ============================================================ */

.resource-book-btn {

    width: 100%;

    background:
        var(--gold)
        !important;

    color:
        var(--brown)
        !important;

    border-color:
        var(--gold)
        !important;

}


.resource-book-btn:disabled {

    cursor: not-allowed;

    opacity: .55;

    background:
        #E8E0D1
        !important;

    color:
        #8B8174
        !important;

    border-color:
        #D8CEBE
        !important;

}


/* ============================================================
   BOOKING MODAL
   ============================================================ */

.booking-modal {

    position: fixed;

    inset: 0;

    z-index: 6000;

    display: none;

    align-items: center;

    justify-content: center;

    padding: 22px;

    background:
        rgba(
            255,
            254,
            250,
            .70
        );

    backdrop-filter:
        blur(10px);

    -webkit-backdrop-filter:
        blur(10px);

}


.booking-modal.open {

    display: flex;

}


.booking-modal-dialog {

    width:
        min(
            760px,
            calc(
                100vw - 32px
            )
        );

    max-height:
        calc(
            100dvh - 44px
        );

    overflow-y: auto;

    padding: 28px;

    background:
        var(--white);

    border:
        1px solid
        var(--soft);

    border-radius: 24px;

    box-shadow:
        0 28px 80px
        rgba(
            59,
            42,
            31,
            .18
        );

}


.booking-modal-head {

    display: flex;

    align-items: flex-start;

    justify-content: space-between;

    gap: 16px;

    margin-bottom: 18px;

}


.booking-modal-head h2 {

    margin-bottom: 4px;

}


.resource-modal-close {

    flex: 0 0 40px;

    width: 40px;

    height: 40px;

    border: 0;

    border-radius: 50%;

    background:
        var(--cream);

    color:
        var(--brown);

    font-size: 24px;

    cursor: pointer;

}


/* ============================================================
   RESOURCE INFORMATION
   ============================================================ */

.booking-resource-info {

    display: grid;

    grid-template-columns:
        minmax(0, 1fr)
        auto;

    align-items: center;

    gap: 24px;

    padding: 16px 18px;

    margin-bottom: 22px;

    background:
        linear-gradient(
            135deg,
            #FFFDF7 0%,
            #FFF9ED 100%
        );

    border:
        1px solid
        #E4C96E;

    border-radius: 14px;

}


.booking-resource-info small {

    display: block;

    margin-bottom: 4px;

    color: #8B7965;

    font-size: 11px;

}


.booking-resource-info strong {

    color:
        var(--brown);

}


/* ============================================================
   STEPS
   ============================================================ */

.booking-steps {

    display: flex;

    align-items: center;

    margin-bottom: 25px;

    padding-bottom: 18px;

    border-bottom:
        1px solid
        #EEE3CD;

    overflow-x: auto;

}


.booking-step {

    display: flex;

    align-items: center;

    gap: 10px;

    color: #7B6A57;

    font-size: 13px;

    white-space: nowrap;

}


.booking-step:not(:last-child) {

    flex: 1;

}


.booking-step:not(:last-child)::after {

    content: "";

    flex: 1;

    min-width: 25px;

    height: 1px;

    margin: 0 14px;

    background: #DDD0B8;

}


.step-number {

    flex: 0 0 34px;

    display: grid;

    place-items: center;

    width: 34px;

    height: 34px;

    border-radius: 50%;

    background: #F1EADF;

    font-weight: 800;

}


.booking-step.active {

    color:
        var(--brown);

    font-weight: 800;

}


.booking-step.active
.step-number {

    background:
        var(--brown);

    color: #FFFFFF;

}


.booking-step.done
.step-number {

    background:
        var(--gold);

    color:
        var(--brown);

}


/* ============================================================
   WIZARD
   ============================================================ */

.wizard-panel {

    display: none;

}


.wizard-panel.active {

    display: block;

}


.wizard-panel h3 {

    margin:
        0
        0
        20px;

    color:
        var(--brown);

}


.step-grid {

    display: grid;

    grid-template-columns:
        repeat(
            2,
            minmax(
                0,
                1fr
            )
        );

    gap:
        20px
        16px;

}


.full {

    grid-column:
        1 / -1;

}


/* ============================================================
   FORM FIELDS
   ============================================================ */

.booking-field {

    display: block;

}


.booking-label-text {

    display: block;

    margin-bottom: 8px;

    color:
        var(--brown);

    font-size: 14px;

    font-weight: 700;

}


.required-star {

    color: #B94D46;

}


.booking-optional {

    color: #8B7D70;

    font-size: 12px;

    font-weight: 500;

}


.booking-field > input,
.booking-field > select {

    display: block;

    box-sizing: border-box;

    width: 100%;

    height: 48px;

    padding:
        0
        15px;

    border:
        1px solid
        #DFC56F;

    border-radius: 12px;

    background:
        var(--white);

    color:
        var(--brown);

    font: inherit;

    outline: none;

}


.booking-field > input:focus,
.booking-field > select:focus {

    border-color:
        var(--gold);

    box-shadow:
        0
        0
        0
        3px
        rgba(
            212,
            175,
            55,
            .14
        );

}


/* ============================================================
   DURATION
   ============================================================ */

.booking-duration-card {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 18px;

    padding: 15px 17px;

    margin-bottom: 14px;

    border:
        1px solid
        var(--soft);

    border-radius: 13px;

    background:
        var(--ivory);

}


.duration-label {

    display: block;

    margin-bottom: 3px;

    color:
        var(--brown);

    font-size: 14px;

    font-weight: 800;

}


.booking-duration-card small {

    color: #827567;

    font-size: 12px;

}


.booking-duration-card > strong {

    flex: 0 0 auto;

    padding: 8px 13px;

    border:
        1px solid
        #DFC56F;

    border-radius: 10px;

    background:
        var(--white);

    color: #755719;

}


/* ============================================================
   BOOKED TIMES
   ============================================================ */

.booked-date-panel {

    margin-top: 14px;

    padding: 15px 16px;

    border:
        1px solid
        var(--soft);

    border-radius: 14px;

    background:
        var(--ivory);

}


.booked-date-panel > strong {

    display: block;

    margin-bottom: 10px;

}


.booked-date-chips {

    display: flex;

    flex-wrap: wrap;

    gap: 8px;

    margin-bottom: 10px;

}


.booked-time-chip {

    display: inline-flex;

    padding:
        7px
        11px;

    border:
        1px solid
        var(--soft);

    border-radius: 999px;

    background: #FFF5D8;

    color: #755719;

    font-size: 11px;

    font-weight: 800;

}


.booking-overlap-warning {

    margin-top: 12px;

    padding: 12px 14px;

    border:
        1px solid
        #F1C8C3;

    border-radius: 12px;

    background: #FFF0EF;

    color: #A13C34;

    font-size: 12px;

}


/* ============================================================
   PAYMENT
   ============================================================ */

.online-payment-card {

    grid-column:
        1 / -1;

    padding: 20px;

    border:
        1px solid
        var(--soft);

    border-radius: 16px;

    background:
        linear-gradient(
            180deg,
            #FFFDF8,
            var(--ivory)
        );

    text-align: center;

}


.online-payment-card h4 {

    margin:
        0
        0
        6px;

}


.payment-subtext {

    color: #766B5F;

    font-size: 13px;

}


.online-payment-account {

    display: flex;

    justify-content: center;

    gap: 24px;

    flex-wrap: wrap;

    margin: 15px 0;

}


.gcash-qr-wrapper {

    display: flex;

    justify-content: center;

    margin-top: 15px;

}


.gcash-qr-image {

    display: block;

    width:
        min(
            230px,
            70vw
        );

    max-height: 280px;

    padding: 10px;

    object-fit: contain;

    background:
        var(--white);

    border:
        1px solid
        var(--soft);

    border-radius: 16px;

}


.payment-not-configured {

    padding: 12px;

    background: #FFF4E8;

    border:
        1px solid
        #EDC998;

    border-radius: 12px;

}


.payment-reminder {

    padding: 13px 15px;

    background: #FFF7DB;

    border:
        1px solid
        var(--soft);

    border-radius: 13px;

    color: #755719;

    font-size: 13px;

    line-height: 1.5;

}


/* ============================================================
   PAYMENT UPLOAD
   ============================================================ */

.upload-box {

    display: block;

    padding: 20px;

    border:
        2px dashed
        var(--soft);

    border-radius: 16px;

    background:
        var(--ivory);

}


.payment-upload-box {

    display: grid;

    grid-template-columns:
        minmax(0,1fr)
        auto;

    align-items: center;

    gap: 16px;

}


.payment-upload-copy strong {

    display: block;

    margin-bottom: 5px;

}


.payment-upload-copy small {

    color: #766B5F;

    font-size: 12px;

}


.payment-upload-control input {

    max-width: 100%;

}


.proof-preview {

    display: none;

    grid-column:
        1 / -1;

    margin-top: 12px;

}


.proof-preview img {

    display: block;

    max-width: 100%;

    max-height: 230px;

    margin: auto;

    border-radius: 12px;

}


/* ============================================================
   ADDITIONAL TIME
   ============================================================ */

.additional-time-reminder {

    display: flex;

    align-items: flex-start;

    gap: 12px;

    margin-top: 20px;

    padding: 15px 16px;

    background: #FFF5D8;

    border:
        1px solid
        var(--soft);

    border-radius: 14px;

}


.additional-time-reminder-icon {

    flex: 0 0 28px;

    display: grid;

    place-items: center;

    width: 28px;

    height: 28px;

    background:
        var(--gold);

    border-radius: 50%;

    font-weight: 900;

}


.additional-time-reminder p {

    margin: 4px 0 0;

    color: #755719;

    font-size: 12px;

    line-height: 1.55;

}


/* ============================================================
   ACTIONS
   ============================================================ */

.wizard-actions {

    display: flex;

    justify-content: flex-end;

    gap: 10px;

    margin-top: 26px;

    padding-top: 18px;

    border-top:
        1px solid
        #F0E7D6;

}


/* ============================================================
   POST-SUBMISSION SUCCESS + BOOKING SUMMARY
   ============================================================ */

.resource-success-modal {
    position: fixed;
    inset: 0;
    z-index: 9000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 24px;
    background: rgba(35, 31, 28, .58);
    backdrop-filter: blur(7px);
    -webkit-backdrop-filter: blur(7px);
}

.resource-success-modal.open { display: flex; }

.resource-success-dialog {
    width: min(1180px, calc(100vw - 32px));
    height: min(780px, calc(100dvh - 40px));
    max-height: calc(100dvh - 40px);
    display: grid;
    grid-template-columns: 42% 58%;
    position: relative;
    overflow: hidden;
    background: #FFFEFA;
    border: 1px solid #D4AF37;
    border-radius: 24px;
    box-shadow: 0 28px 90px rgba(35, 28, 20, .28);
}

.resource-success-close {
    position: absolute;
    top: 14px;
    right: 14px;
    z-index: 5;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    padding: 0;
    border: 1px solid #E7CF82;
    border-radius: 50%;
    background: #FFFEFA;
    color: #3B2A1F;
    font-size: 26px;
    line-height: 1;
    cursor: pointer;
    box-shadow: 0 2px 8px rgba(59,42,31,.10);
}
.resource-success-close:hover,
.resource-success-close:focus-visible {
    background: #F6E8C8;
    outline-offset: 3px;
}

.resource-success-panel,
.resource-summary-panel {
    min-width: 0;
    min-height: 0;
    padding: 44px 46px;
}

.resource-success-panel {
    display: flex;
    flex-direction: column;
    justify-content: center;
    overflow-y: auto;
    text-align: center;
    background: #FFFEFA;
    border-right: 1px solid #E7CF82;
}

.resource-success-check {
    width: 78px;
    height: 78px;
    display: grid;
    place-items: center;
    margin: 0 auto 22px;
    border-radius: 50%;
    background: #E4F3EA;
    color: #16764D;
    font-size: 42px;
    font-weight: 900;
}

.resource-success-kicker,
.resource-summary-kicker,
.resource-summary-section-title {
    color: #95701F;
    font-size: 12px;
    font-weight: 900;
    letter-spacing: .13em;
    text-transform: uppercase;
}

.resource-success-panel h2 {
    margin: 14px 0 18px;
    color: #3B2A1F;
    font-size: clamp(31px, 3vw, 43px);
    line-height: 1.03;
}

.resource-success-copy {
    margin: 0 auto 24px;
    max-width: 420px;
    color: #5A4030;
    font-size: 16px;
    line-height: 1.7;
}

.resource-success-reference {
    margin: 0 auto 18px;
    width: 100%;
    max-width: 420px;
    padding: 18px 20px;
    border: 1px solid #DFC56F;
    border-radius: 15px;
    background: #F9EBC4;
}

.resource-success-reference span {
    display: block;
    margin-bottom: 7px;
    color: #95701F;
    font-size: 11px;
    letter-spacing: .12em;
    text-transform: uppercase;
}

.resource-success-reference strong {
    color: #3B2A1F;
    font-size: 20px;
    overflow-wrap: anywhere;
}

.resource-success-actions {
    display: grid;
    gap: 10px;
    width: 100%;
    max-width: 420px;
    margin: 0 auto;
}

.resource-success-actions .btn { width: 100%; }

#viewResourceBookingSummary { display: none; }

.resource-summary-panel {
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable;
    background: #FFF9ED;
}

.resource-summary-back {
    display: none;
    margin: 0 0 28px;
    padding: 0;
    border: 0;
    background: transparent;
    color: #755719;
    font: inherit;
    font-weight: 800;
    cursor: pointer;
}

.resource-summary-panel h2 {
    margin: 16px 0 10px;
    color: #3B2A1F;
    font-size: clamp(30px, 3vw, 42px);
}

.resource-summary-intro {
    margin: 0 0 18px;
    color: #6F5C4C;
    line-height: 1.6;
}

.resource-summary-chip {
    display: inline-flex;
    margin-bottom: 26px;
    padding: 9px 14px;
    border: 1px solid #DFC56F;
    border-radius: 999px;
    background: #FFF1C9;
    color: #5A4030;
    font-weight: 800;
}

.resource-summary-reference {
    display: none;
    margin-bottom: 26px;
    padding: 18px 20px;
    border: 1px solid #DFC56F;
    border-radius: 14px;
    background: #F9EBC4;
}

.resource-summary-reference span {
    display: block;
    margin-bottom: 6px;
    color: #95701F;
    font-size: 11px;
    letter-spacing: .12em;
    text-transform: uppercase;
}

.resource-summary-reference strong {
    color: #3B2A1F;
    font-size: 20px;
    overflow-wrap: anywhere;
}

.resource-summary-section {
    padding-top: 22px;
    margin-top: 22px;
    border-top: 1px solid #E7CF82;
}

.resource-summary-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px 32px;
    margin-top: 18px;
}

.resource-summary-item small {
    display: block;
    margin-bottom: 6px;
    color: #95701F;
    font-size: 11px;
}

.resource-summary-item strong {
    display: block;
    color: #3B2A1F;
    font-size: 15px;
    line-height: 1.45;
    overflow-wrap: anywhere;
}

.resource-summary-status {
    display: inline-flex !important;
    width: fit-content;
    padding: 6px 10px;
    border: 1px solid #E7CF82;
    border-radius: 999px;
    background: #FFF1C9;
    text-transform: capitalize;
}

/* ============================================================
   MY BOOKINGS
   ============================================================ */

.resource-bookings-section {

    margin-top: 34px;

    padding-bottom: 35px;

}


.resource-bookings-header {

    display: flex;

    align-items: flex-end;

    justify-content: space-between;

    gap: 15px;

    margin-bottom: 16px;

}


.resource-bookings-count {

    padding:
        7px
        12px;

    background:
        var(--ivory);

    border:
        1px solid
        var(--soft);

    border-radius: 999px;

}


.resource-bookings-card {

    overflow: hidden;

    background:
        var(--white);

    border:
        1px solid
        var(--soft);

    border-radius: 20px;

}


.resource-bookings-scroll {

    overflow-x: auto;

}


.resource-bookings-table {

    width: 100%;

    min-width: 900px;

    border-collapse: collapse;

}


.resource-bookings-table th {

    padding: 12px 10px;

    background:
        var(--ivory);

    color: #755719;

    font-size: 11px;

    text-align: left;

    text-transform: uppercase;

}


.resource-bookings-table td {

    padding: 13px 10px;

    border-top:
        1px solid
        #F0E4C5;

    vertical-align: top;

    font-size: 12px;

}


.status-pill {

    display: inline-flex;

    padding:
        6px
        10px;

    border:
        1px solid
        var(--soft);

    border-radius: 999px;

    background: #FFF4CC;

    font-weight: 800;

    text-transform: capitalize;

}


.status-pill.approved {

    color: #256029;

    background: #EAF7EA;

    border-color: #B8DDBB;

}


.status-pill.rejected {

    color: #A13C34;

    background: #FCEBE9;

    border-color: #F2C5C1;

}


.status-pill.completed {

    color: #35557D;

    background: #EEF4FF;

    border-color: #C8D7EF;

}


.empty-bookings {

    padding: 40px 20px;

    color: #756B61;

    text-align: center;

}


/* ============================================================
   RESPONSIVE
   ============================================================ */

@media (
    max-width: 700px
) {

    /* Mobile: keep the floating chat out of the Resource Booking modal. */
    body.modal-open .cw,
    body.modal-open .cw-fab,
    body.modal-open .cw-widget,
    body.modal-open [data-chat-widget],
    body.modal-open [data-chat-toggle] {
        display: none !important;
    }

    .booking-modal {

        align-items: flex-end;

        padding: 0;

    }


    .booking-modal-dialog {

        width: 100%;

        max-height: 94dvh;

        padding:
            20px
            16px;

        border-radius:
            24px
            24px
            0
            0;

    }


    .step-grid {

        grid-template-columns:
            1fr;

    }


    .full {

        grid-column: auto;

    }


    .booking-resource-info {

        grid-template-columns:
            1fr;

    }


    .wizard-actions {

        flex-direction:
            column-reverse;

    }


    .wizard-actions .btn {

        width: 100%;

    }


    .payment-upload-box {

        grid-template-columns:
            1fr;

    }


    .proof-preview {

        grid-column: auto;

    }


    #viewResourceBookingSummary { display: inline-flex; justify-content: center; }

    .resource-success-modal {
        align-items: center;
        padding: 18px;
    }

    .resource-success-dialog {
        display: block;
        width: 100%;
        height: auto;
        max-height: 90dvh;
        border-radius: 24px;
    }

    .resource-success-panel,
    .resource-summary-panel {
        min-height: 0;
        padding: 34px 24px;
    }

    .resource-success-panel {
        border-right: 0;
    }

    .resource-success-check {
        width: 72px;
        height: 72px;
        margin-bottom: 18px;
        font-size: 38px;
    }

    .resource-success-panel h2 {
        font-size: 34px;
    }

    .resource-success-copy {
        font-size: 15px;
    }

    .resource-summary-panel {
        display: none;
        max-height: 90dvh;
        overflow-y: auto;
    }

    .resource-success-dialog.show-summary .resource-success-panel {
        display: none;
    }

    .resource-success-dialog.show-summary .resource-summary-panel {
        display: block;
    }

    .resource-summary-back,
    .resource-summary-reference {
        display: block;
    }

    .resource-summary-panel h2 {
        font-size: 34px;
    }

    .resource-summary-grid {
        grid-template-columns: 1fr;
        gap: 18px;
    }

    .resource-bookings-header {

        align-items:
            flex-start;

        flex-direction:
            column;

    }


    .booking-step {

        font-size: 12px;

    }


    .booking-step:not(:last-child)::after {

        margin:
            0
            7px;

    }

}


@media (
    max-width: 430px
) {

    .booking-step span:last-child {

        display: none;

    }


    .booking-duration-card {

        align-items:
            flex-start;

        flex-direction:
            column;

    }

}



/* ============================================================
   WIZARD NEXT BUTTON VALIDITY STATE
   ============================================================ */

.wizard-actions .btn[data-next]:disabled {
    opacity: .42 !important;
    cursor: not-allowed !important;
    pointer-events: none !important;
    filter: grayscale(.25);
    box-shadow: none !important;
    transform: none !important;
}

.wizard-actions .btn[data-next]:not(:disabled) {
    transition:
        opacity .18s ease,
        filter .18s ease,
        box-shadow .18s ease,
        transform .18s ease;
}



/* ============================================================
   RESOURCE BOOKING CONFIRMATION MODAL
   ============================================================ */

.resource-confirm-modal {
    position: fixed;
    inset: 0;
    z-index: 12000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(34, 24, 14, .52);
    backdrop-filter: blur(3px);
}

.resource-confirm-modal.open {
    display: flex;
}

.resource-confirm-dialog {
    width: min(720px, 100%);
    max-height: 90vh;
    overflow: auto;
    background: #fffdf8;
    border: 1px solid #e5b85c;
    border-radius: 24px;
    box-shadow: 0 24px 70px rgba(55, 35, 10, .22);
    padding: 26px;
}

.resource-confirm-kicker {
    color: #9a6515;
    font-weight: 700;
    font-size: .86rem;
    margin-bottom: 6px;
}

.resource-confirm-dialog h2 {
    margin: 0 0 8px;
}

.resource-confirm-intro {
    margin: 0 0 20px;
    color: #6c5843;
    line-height: 1.55;
}

.resource-confirm-summary {
    display: grid;
    gap: 0;
    border: 1px solid #ead7ae;
    border-radius: 16px;
    overflow: hidden;
    background: #fffaf0;
}

.resource-confirm-row {
    display: flex;
    justify-content: space-between;
    gap: 24px;
    padding: 12px 15px;
    border-bottom: 1px solid #ead7ae;
}

.resource-confirm-row:last-child {
    border-bottom: 0;
}

.resource-confirm-row span {
    color: #755f48;
}

.resource-confirm-row strong {
    text-align: right;
    color: #332417;
    overflow-wrap: anywhere;
}

.resource-confirm-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 22px;
}

.resource-confirm-actions .btn:disabled {
    opacity: .48;
    cursor: not-allowed;
    pointer-events: none;
}

@media (max-width: 620px) {
    .resource-confirm-modal {
        padding: 12px;
    }

    .resource-confirm-dialog {
        padding: 20px 16px;
        border-radius: 20px;
    }

    .resource-confirm-row {
        display: grid;
        gap: 4px;
    }

    .resource-confirm-row strong {
        text-align: left;
    }

    .resource-confirm-actions {
        display: grid;
        grid-template-columns: 1fr 1fr;
    }

    .resource-confirm-actions .btn {
        width: 100%;
    }
}



#bookingAmount[readonly] {
    background: #f8f1e4;
    color: #4b321f;
    font-weight: 800;
    cursor: not-allowed;
}



/* ============================================================
   STEP 3 PAYMENT SUMMARY
   ============================================================ */

.resource-payment-summary {
    border: 1px solid #e7bd67;
    border-radius: 18px;
    overflow: hidden;
    background: #fffdf8;
    margin-bottom: 18px;
}

.resource-payment-summary-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 16px 18px;
    background: linear-gradient(180deg, #fff5dc, #f9ebc9);
    border-bottom: 1px solid #ead3a2;
}

.resource-payment-summary-head small {
    display: block;
    color: #947041;
    margin-bottom: 2px;
}

.resource-payment-summary-head h4 {
    margin: 0;
    font-size: 1.08rem;
}

.resource-payment-summary-head > span {
    font-weight: 800;
    text-align: right;
}

.resource-payment-summary-details {
    padding: 12px 18px 0;
}

.resource-payment-summary-details > div,
.resource-charge-row,
.resource-payment-total,
.resource-payment-breakdown > div {
    display: flex;
    justify-content: space-between;
    gap: 18px;
    align-items: flex-start;
}

.resource-payment-summary-details span,
.resource-charge-row span,
.resource-payment-breakdown span {
    color: #6f5943;
}

.resource-charge-list {
    padding: 8px 18px 12px;
}

.resource-charge-row {
    padding: 7px 0;
    border-bottom: 1px dashed #ead9b7;
}

.resource-charge-row:last-child {
    border-bottom: 0;
}

.resource-charge-row strong {
    white-space: nowrap;
}

.resource-payment-total {
    margin: 0 18px;
    padding: 13px 0;
    border-top: 1px solid #dfbd76;
    border-bottom: 1px solid #dfbd76;
    font-weight: 800;
}

.resource-payment-total strong {
    font-size: 1.15rem;
}

.resource-payment-breakdown {
    display: grid;
    gap: 0;
    padding: 10px 18px;
}

.resource-payment-breakdown > div {
    padding: 9px 0;
}

.resource-payment-breakdown small {
    display: block;
    color: #8a745c;
    margin-top: 2px;
}

.resource-payment-breakdown strong {
    white-space: nowrap;
}

.resource-payment-summary-note {
    margin: 0 18px 18px;
    padding: 12px 14px;
    border-radius: 12px;
    background: #fff5dd;
    border: 1px solid #efd08b;
    color: #624b34;
    line-height: 1.5;
}

@media (max-width: 620px) {
    .resource-payment-summary-head,
    .resource-payment-summary-details > div,
    .resource-charge-row,
    .resource-payment-total,
    .resource-payment-breakdown > div {
        gap: 8px;
    }

    .resource-payment-summary-head {
        align-items: flex-start;
    }
}

</style>

</head>


<body>


<div class="shell">


<?php

include 'includes/sidebar.php';

?>


<main class="main">


<?php

include 'includes/header.php';

?>


<!-- ============================================================
     FLASH MESSAGES
     ============================================================ -->

<?php if (
    ($m = flash('success')) &&
    !$submittedResourceBooking
): ?>


<div class="notice">

    <?= e($m) ?>

</div>


<?php endif; ?>


<?php if (
    $m = flash('error')
): ?>


<div class="notice error">

    <?= e($m) ?>

</div>


<?php endif; ?>



<!-- ============================================================
     RESOURCES
     ============================================================ -->

<section
    class="parish-resources"
    data-live-scope
>


<div class="live-filter-bar">


    <label
        class="
            field
            live-search-field
        "
    >

        Search resources


        <input

            class="search"

            type="search"

            data-live-search

            placeholder="
                Search available parish resources...
            "

        >

    </label>


    <button

        type="button"

        class="btn light"

        data-live-clear

    >

        Clear

    </button>


    <span
        class="live-filter-meta"
        data-live-count
    ></span>


</div>



<div
    class="grid three"
    data-live-list
>


<div
    class="card live-empty"
    data-live-empty
    hidden
>

    No resources match your search.

</div>



<?php if (!$rows): ?>


<div class="card">

    <p class="muted">

        No parish resources are currently available.

    </p>

</div>


<?php endif; ?>



<?php foreach (
    $rows as $r
): ?>


<?php

$isAvailable =
    $r['status']
    === 'available';

?>


<article

    class="
        card
        parish-resource-card
    "

    data-live-item

    data-search="<?=
        e(
            strtolower(
                $r['name']
                . ' '
                . (
                    $r['description']
                    ?? ''
                )
                . ' '
                . $r['status']
            )
        )
    ?>"

>


<div
    class="
        resource-status
        <?= $isAvailable
            ? 'available'
            : 'unavailable'
        ?>
    "
>

    <?= $isAvailable
        ? 'Available'
        : 'Unavailable'
    ?>

</div>


<h2>

    <?= e(
        $r['name']
    ) ?>

</h2>


<p
    class="
        muted
        parish-resource-description
    "
>

    <?=
        e(
            $r['description']
            ?: 'No description provided.'
        )
    ?>

</p>


<div class="resource-information">


<span class="resource-capacity">

    Capacity

    <strong>

        <?= (int)$r['capacity'] ?>

    </strong>

    people

</span>


</div>


<div
    class="
        actions
        resource-card-actions
    "
>


<button

    type="button"

    class="
        btn
        small
        resource-book-btn
    "

    data-id="<?=
        (int)$r['id']
    ?>"

    data-name="<?=
        e(
            $r['name']
        )
    ?>"

    data-capacity="<?=
        (int)$r['capacity']
    ?>"

    <?= !$isAvailable
        ? 'disabled'
        : ''
    ?>

>

    <?= $isAvailable
        ? 'Book'
        : 'Unavailable'
    ?>

</button>


</div>


</article>


<?php endforeach; ?>


</div>


</section>



<!-- ============================================================
     BOOK RESOURCE MODAL
     ============================================================ -->

<div
    class="booking-modal"
    id="bookingModal"
    aria-hidden="true"
>


<div class="booking-modal-dialog">


<div class="booking-modal-head">


<div>

    <div class="eyebrow">

        Resource Booking

    </div>


    <h2>

        Book Resource

    </h2>


    <p
        class="muted"
        id="bookingResourceName"
    >

        Select a resource

    </p>

</div>


<button

    type="button"

    class="resource-modal-close"

    data-close-booking

    aria-label="Close"

>

    ×

</button>


</div>



<div class="booking-resource-info">


<div>

    <small>
        Resource
    </small>

    <strong
        id="bookingResourceDisplay"
    >
        —
    </strong>

</div>


<div>

    <small>
        Maximum Capacity
    </small>

    <strong
        id="bookingCapacityDisplay"
    >
        —
    </strong>

</div>


</div>



<!-- STEPS -->

<div class="booking-steps">


<div
    class="
        booking-step
        active
    "
    data-step-indicator="1"
>

    <span class="step-number">
        1
    </span>

    <span>
        Information
    </span>

</div>


<div
    class="booking-step"
    data-step-indicator="2"
>

    <span class="step-number">
        2
    </span>

    <span>
        Schedule
    </span>

</div>


<div
    class="booking-step"
    data-step-indicator="3"
>

    <span class="step-number">
        3
    </span>

    <span>
        Payment
    </span>

</div>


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




<!-- ============================================================
     RESOURCE BOOKING CONFIRMATION
     ============================================================ -->

<div
    class="resource-confirm-modal"
    id="resourceConfirmModal"
    aria-hidden="true"
>
    <div
        class="resource-confirm-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="resourceConfirmTitle"
    >
        <div class="resource-confirm-kicker">
            Review Before Submitting
        </div>

        <h2 id="resourceConfirmTitle">
            Confirm Resource Booking
        </h2>

        <p class="resource-confirm-intro">
            Are you sure you want to submit this resource booking?
            Please make sure the information, schedule and payment proof are correct.
        </p>

        <div class="resource-confirm-actions">
            <button
                type="button"
                class="btn light"
                id="editResourceBooking"
            >
                ← Edit Details
            </button>

            <button
                type="button"
                class="btn"
                id="confirmResourceBooking"
            >
                Confirm Booking
            </button>
        </div>
    </div>
</div>


<?php if ($submittedResourceBooking): ?>
<?php
$summaryStart = strtotime((string)$submittedResourceBooking['start_time']);
$summaryEnd = strtotime((string)$submittedResourceBooking['end_time']);
$summaryMinutes = max(0, (int)(($summaryEnd - $summaryStart) / 60));
$summaryHours = intdiv($summaryMinutes, 60);
$summaryRemainder = $summaryMinutes % 60;
$summaryDuration = [];
if ($summaryHours > 0) {
    $summaryDuration[] = $summaryHours . ' ' . ($summaryHours === 1 ? 'hour' : 'hours');
}
if ($summaryRemainder > 0) {
    $summaryDuration[] = $summaryRemainder . ' ' . ($summaryRemainder === 1 ? 'minute' : 'minutes');
}
$summaryDurationLabel = $summaryDuration ? implode(' ', $summaryDuration) : '—';
?>

<div class="resource-success-modal open" id="resourceSuccessModal" aria-hidden="false">
    <div class="resource-success-dialog" id="resourceSuccessDialog" role="dialog" aria-modal="true" aria-labelledby="resourceSuccessTitle">
        <button type="button" class="resource-success-close" data-close-resource-success aria-label="Close successful booking modal" title="Close">&times;</button>

        <section class="resource-success-panel">
            <div class="resource-success-check">✓</div>
            <div class="resource-success-kicker">Request Received</div>
            <h2 id="resourceSuccessTitle">Resource booked successfully.</h2>
            <p class="resource-success-copy">
                Your booking has been sent to the parish office.<br>
                Please wait for administrator approval.
            </p>

            <div class="resource-success-reference">
                <span>Reference Number</span>
                <strong><?= e($submittedResourceBooking['reference_no']) ?></strong>
            </div>

            <div class="resource-success-actions">
                <button type="button" class="btn" id="viewResourceBookingSummary">
                    View Booking Summary
                </button>
                <button type="button" class="btn light" data-go-resource-appointments>
                    Go to My Appointments
                </button>
            </div>
        </section>

        <section class="resource-summary-panel" id="resourceSummaryPanel">
            <button type="button" class="resource-summary-back" id="resourceSummaryBack">‹ Back</button>

            <div class="resource-summary-kicker">Your Submitted Details</div>
            <h2>Booking Summary</h2>
            <p class="resource-summary-intro">
                Please review the information submitted with this resource reservation.
            </p>

            <div class="resource-summary-chip">
                <?= e($submittedResourceBooking['resource_name']) ?>
            </div>

            <div class="resource-summary-reference">
                <span>Reference Number</span>
                <strong><?= e($submittedResourceBooking['reference_no']) ?></strong>
            </div>

            <div class="resource-summary-section">
                <div class="resource-summary-section-title">Reservation Details</div>
                <div class="resource-summary-grid">
                    <div class="resource-summary-item">
                        <small>Resource</small>
                        <strong><?= e($submittedResourceBooking['resource_name']) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Type of Celebration</small>
                        <strong><?= e($submittedResourceBooking['celebration_type'] ?: '—') ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Requestor</small>
                        <strong><?= e($submittedResourceBooking['requestor_name'] ?: '—') ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Contact Number</small>
                        <strong><?= e($submittedResourceBooking['contact_number'] ?: '—') ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Email</small>
                        <strong><?= e($submittedResourceBooking['email_address'] ?: 'Not provided') ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Maximum Capacity</small>
                        <strong><?= (int)$submittedResourceBooking['resource_capacity'] ?> people</strong>
                    </div>
                </div>
            </div>

            <div class="resource-summary-section">
                <div class="resource-summary-section-title">Schedule</div>
                <div class="resource-summary-grid">
                    <div class="resource-summary-item">
                        <small>Date</small>
                        <strong><?= date('F j, Y', strtotime((string)$submittedResourceBooking['appointment_date'])) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Time</small>
                        <strong><?= date('g:i A', $summaryStart) ?> – <?= date('g:i A', $summaryEnd) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Duration</small>
                        <strong><?= e($summaryDurationLabel) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Status</small>
                        <strong class="resource-summary-status"><?= e(ucfirst((string)$submittedResourceBooking['status'])) ?></strong>
                    </div>
                </div>
            </div>

            <div class="resource-summary-section">
                <div class="resource-summary-section-title">Payment</div>
                <div class="resource-summary-grid">
                    <div class="resource-summary-item">
                        <small>Amount Submitted</small>
                        <strong>₱<?= number_format((float)($submittedResourceBooking['booking_amount'] ?? 0), 2) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Payment Method</small>
                        <strong><?= e(ucfirst((string)($submittedResourceBooking['payment_method'] ?? 'online'))) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Payment Status</small>
                        <strong><?= e(ucfirst((string)($submittedResourceBooking['payment_status'] ?? 'pending'))) ?></strong>
                    </div>
                    <div class="resource-summary-item">
                        <small>Proof of Payment</small>
                        <strong><?= !empty($submittedResourceBooking['receipt_path']) ? 'Uploaded' : 'Not available' ?></strong>
                    </div>
                </div>
            </div>
        </section>

    </div>
</div>
<?php endif; ?>


</main>


</div>



<script>


(() => {


/* ============================================================
   POST-SUBMISSION SUCCESS / SUMMARY
   ============================================================ */

const resourceSuccessModal = document.getElementById('resourceSuccessModal');
const resourceSuccessDialog = document.getElementById('resourceSuccessDialog');
const viewResourceBookingSummary = document.getElementById('viewResourceBookingSummary');
const resourceSummaryBack = document.getElementById('resourceSummaryBack');

function closeResourceSuccess() {
    if (!resourceSuccessModal) return;

    resourceSuccessModal.classList.remove('open');
    resourceSuccessModal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('modal-open');
}

if (resourceSuccessModal) {
    document.body.classList.add('modal-open');

    resourceSuccessModal
        .querySelectorAll('[data-go-resource-appointments]')
        .forEach(button => {
            button.addEventListener(
                'click',
                () => {
                    window.location.href = 'my-appointments.php?view=resources';
                }
            );
        });

    resourceSuccessModal.querySelectorAll('[data-close-resource-success]').forEach(button => {
        button.addEventListener('click', closeResourceSuccess);
    });

    resourceSuccessModal.addEventListener('click', event => {
        if (event.target === resourceSuccessModal) {
            closeResourceSuccess();
        }
    });
}

if (viewResourceBookingSummary && resourceSuccessDialog) {
    viewResourceBookingSummary.addEventListener('click', () => {
        if (window.matchMedia('(max-width: 700px)').matches) {
            resourceSuccessDialog.classList.add('show-summary');
        } else {
            const panel = document.getElementById('resourceSummaryPanel');
            panel?.scrollTo({ top: 0, behavior: 'smooth' });
        }
    });
}

if (resourceSummaryBack && resourceSuccessDialog) {
    resourceSummaryBack.addEventListener('click', () => {
        resourceSuccessDialog.classList.remove('show-summary');
    });
}


/* ============================================================
   VARIABLES
   ============================================================ */

const body =
    document.body;


const bookingModal =
    document.getElementById(
        'bookingModal'
    );


const bookingForm =
    document.getElementById(
        'bookingForm'
    );


const resourceBookingId =
    document.getElementById(
        'bookingResourceId'
    );


const resourceBookingName =
    document.getElementById(
        'bookingResourceName'
    );


const resourceBookingDisplay =
    document.getElementById(
        'bookingResourceDisplay'
    );


const resourceBookingCapacity =
    document.getElementById(
        'bookingCapacityDisplay'
    );


const bookingDate =
    document.getElementById(
        'bookingDate'
    );


const startInput =
    document.getElementById(
        'startTime'
    );


const endInput =
    document.getElementById(
        'endTime'
    );


const durationOutput =
    document.getElementById(
        'bookingDuration'
    );


const bookedDatePanel =
    document.getElementById(
        'bookedDatePanel'
    );


const bookedDateChips =
    document.getElementById(
        'bookedDateChips'
    );


const bookingOverlapWarning =
    document.getElementById(
        'bookingOverlapWarning'
    );


let selectedDateBookings = [];
let bookedTimesLoading = false;


/* ============================================================
   CONTACT NUMBER
   ============================================================ */

const contactNumber =
    document.getElementById(
        'contactNumber'
    );


if (
    contactNumber
) {

    contactNumber.addEventListener(

        'input',

        function () {

            this.value =
                this.value
                    .replace(
                        /\D/g,
                        ''
                    )
                    .slice(
                        0,
                        11
                    );

            this.setCustomValidity(
                ''
            );

        }

    );

}


/* ============================================================
   WIZARD
   ============================================================ */

function setStep(
    step
) {

    document
        .querySelectorAll(
            '[data-step-panel]'
        )
        .forEach(
            panel => {

                panel.classList.toggle(

                    'active',

                    Number(
                        panel.dataset.stepPanel
                    )
                    === step

                );

            }
        );


    document
        .querySelectorAll(
            '[data-step-indicator]'
        )
        .forEach(
            indicator => {

                const number =
                    Number(
                        indicator.dataset
                            .stepIndicator
                    );


                indicator.classList.toggle(

                    'active',

                    number === step

                );


                indicator.classList.toggle(

                    'done',

                    number < step

                );

            }
        );


    updateNextButtons();

}


/* ============================================================
   VALIDATION
   ============================================================ */

function timeToMinutes(
    value
) {

    if (!value) {
        return null;
    }


    const parts =
        String(value)
            .split(':');


    if (
        parts.length < 2
    ) {

        return null;

    }


    return (

        Number(parts[0])
        * 60

    ) + Number(parts[1]);

}



function panelIsReady(step) {

    const panel =
        document.querySelector(
            `[data-step-panel="${step}"]`
        );

    if (!panel) {
        return false;
    }

    const fields =
        panel.querySelectorAll(
            'input, select, textarea'
        );

    for (const field of fields) {

        if (field.disabled) {
            continue;
        }

        if (!field.checkValidity()) {
            return false;
        }
    }

    if (step === 2) {

        if (bookedTimesLoading) {
            return false;
        }

        if (
            !bookingDate.value ||
            !startInput.value ||
            !endInput.value
        ) {
            return false;
        }

        const start =
            timeToMinutes(startInput.value);

        const end =
            timeToMinutes(endInput.value);

        if (
            start === null ||
            end === null ||
            end <= start
        ) {
            return false;
        }

        if (checkSelectedTimeOverlap()) {
            return false;
        }
    }

    return true;
}


function updateNextButtons() {

    document
        .querySelectorAll('[data-next]')
        .forEach(button => {

            const panel =
                button.closest(
                    '[data-step-panel]'
                );

            if (!panel) {
                return;
            }

            const step =
                Number(
                    panel.dataset.stepPanel
                );

            const ready =
                panelIsReady(step);

            button.disabled =
                !ready;

            button.setAttribute(
                'aria-disabled',
                ready ? 'false' : 'true'
            );

            button.title =
                ready
                    ? ''
                    : 'Complete the required fields and fix any schedule conflict before continuing.';
        });
}


function validatePanel(
    step
) {

    const panel =
        document.querySelector(

            `[data-step-panel="${step}"]`

        );


    if (!panel) {

        return false;

    }


    endInput.setCustomValidity(
        ''
    );


    const fields =
        panel.querySelectorAll(

            'input, select, textarea'

        );


    for (
        const field
        of fields
    ) {

        if (
            field.disabled
        ) {

            continue;

        }


        if (
            !field.checkValidity()
        ) {

            field.reportValidity();

            return false;

        }

    }


    if (
        step === 2 &&
        startInput.value &&
        endInput.value
    ) {

        const start =
            timeToMinutes(
                startInput.value
            );


        const end =
            timeToMinutes(
                endInput.value
            );


        if (
            end <= start
        ) {

            endInput.setCustomValidity(

                'End time must be later than start time.'

            );


            endInput.reportValidity();


            return false;

        }


        if (
            checkSelectedTimeOverlap()
        ) {

            bookingOverlapWarning
                .scrollIntoView({

                    behavior:
                        'smooth',

                    block:
                        'nearest'

                });


            return false;

        }

    }


    return true;

}


/* ============================================================
   DURATION
   ============================================================ */

function updateBookingDuration() {


    const start =
        timeToMinutes(
            startInput.value
        );


    const end =
        timeToMinutes(
            endInput.value
        );


    if (
        start === null ||
        end === null ||
        end <= start
    ) {

        durationOutput.textContent =
            '—';

        return;

    }


    const totalMinutes =
        end - start;


    const hours =
        Math.floor(
            totalMinutes / 60
        );


    const minutes =
        totalMinutes % 60;


    let label = '';


    if (
        hours > 0
    ) {

        label +=
            hours
            + (
                hours === 1
                    ? ' hour'
                    : ' hours'
            );

    }


    if (
        minutes > 0
    ) {

        if (label) {

            label += ' ';

        }


        label +=
            minutes
            + (
                minutes === 1
                    ? ' minute'
                    : ' minutes'
            );

    }


    durationOutput.textContent =
        label || '—';

}


/* ============================================================
   OVERLAP
   ============================================================ */

function checkSelectedTimeOverlap() {


    bookingOverlapWarning.hidden =
        true;


    bookingOverlapWarning.textContent =
        '';


    if (
        !startInput.value ||
        !endInput.value ||
        !selectedDateBookings.length
    ) {

        return false;

    }


    const selectedStart =
        timeToMinutes(
            startInput.value
        );

    const selectedBlockStart = selectedStart - 120;


    const selectedEnd =
        timeToMinutes(
            endInput.value
        );


    for (
        const booking
        of selectedDateBookings
    ) {

        const busyStart =
            timeToMinutes(
                booking.block_start || booking.start
            );


        const busyEnd =
            timeToMinutes(
                booking.end
            );


        if (

            selectedBlockStart < busyEnd

            &&

            selectedEnd > busyStart

        ) {


            bookingOverlapWarning.textContent =

                'This event or its 2-hour preparation period overlaps a blocked schedule ('

                + booking.start_label

                + ' – '

                + booking.end_label

                + '). Please choose a different time.';


            bookingOverlapWarning.hidden =
                false;


            return true;

        }

    }


    return false;

}


/* ============================================================
   LOAD BOOKED TIMES
   ============================================================ */

async function loadBookedTimesForDate() {

    bookedTimesLoading = true;
    updateNextButtons();


    const date =
        bookingDate.value;


    const resourceId =
        resourceBookingId.value;


    selectedDateBookings = [];


    bookedDateChips.innerHTML =
        '';


    bookedDatePanel.hidden =
        true;


    bookingOverlapWarning.hidden =
        true;


    if (
        !date ||
        !resourceId
    ) {

        bookedTimesLoading = false;
        updateNextButtons();
        return;

    }


    try {


        const query =
            new URLSearchParams({

                ajax:
                    'booked_resource_times',

                resource_id:
                    resourceId,

                date:
                    date

            });


        const response =
            await fetch(

                'resources.php?'
                + query.toString(),

                {

                    headers: {

                        'X-Requested-With':
                            'XMLHttpRequest'

                    }

                }

            );


        const data =
            await response.json();


        if (
            !data.ok
        ) {

            bookedTimesLoading = false;
            updateNextButtons();
            return;

        }


        selectedDateBookings =
            Array.isArray(
                data.bookings
            )
                ? data.bookings
                : [];


        if (
            selectedDateBookings.length
            === 0
        ) {

            bookedTimesLoading = false;
            updateNextButtons();
            return;

        }


        selectedDateBookings
            .forEach(
                booking => {


                    const chip =
                        document.createElement(
                            'span'
                        );


                    chip.className =
                        'booked-time-chip';


                    chip.textContent =
                        booking.start_label
                        + ' – '
                        + booking.end_label;


                    bookedDateChips
                        .appendChild(
                            chip
                        );

                }
            );


        bookedDatePanel.hidden =
            false;


        checkSelectedTimeOverlap();

        bookedTimesLoading = false;
        updateNextButtons();


    } catch (
        error
    ) {


        console.error(
            'Unable to load booked times:',
            error
        );

        bookedTimesLoading = false;
        updateNextButtons();

    }

}


/* ============================================================
   OPEN BOOKING
   ============================================================ */

function openBooking(
    button
) {


    bookingForm.reset();

    const bookingAmount =
        document.getElementById(
            'bookingAmount'
        );

    if (bookingAmount) {
        bookingAmount.value =
            '1000.00';
    }

    const chairQuantityInput =
        document.getElementById(
            'chairQuantity'
        );

    const tableQuantityInput =
        document.getElementById(
            'tableQuantity'
        );

    if (chairQuantityInput) {
        chairQuantityInput.value = '0';
    }

    if (tableQuantityInput) {
        tableQuantityInput.value = '0';
    }


    setStep(1);


    resourceBookingId.value =
        button.dataset.id;


    resourceBookingName.textContent =
        'Booking: '
        + button.dataset.name;


    resourceBookingDisplay.textContent =
        button.dataset.name;


    resourceBookingCapacity.textContent =
        button.dataset.capacity
        + ' people';


    if (
        typeof updateResourcePaymentSummary
        === 'function'
    ) {
        updateResourcePaymentSummary();
    }


    bookingDate.min =
        '<?= date('Y-m-d', strtotime('+7 days')) ?>';


    selectedDateBookings =
        [];


    bookedDateChips.innerHTML =
        '';


    bookedDatePanel.hidden =
        true;


    bookingOverlapWarning.hidden =
        true;


    durationOutput.textContent =
        '—';

    bookedTimesLoading = false;
    updateNextButtons();


    const proofPreview =
        document.getElementById(
            'proofPreview'
        );


    proofPreview.style.display =
        'none';


    bookingModal.classList.add(
        'open'
    );


    bookingModal.setAttribute(
        'aria-hidden',
        'false'
    );


    body.classList.add(
        'modal-open'
    );


    setTimeout(
        () => {

            document
                .getElementById(
                    'celebrationType'
                )
                .focus();

        },
        60
    );

}


/* ============================================================
   CLOSE BOOKING
   ============================================================ */

function closeBooking() {


    bookingModal.classList.remove(
        'open'
    );


    bookingModal.setAttribute(
        'aria-hidden',
        'true'
    );


    body.classList.remove(
        'modal-open'
    );

}


/* ============================================================
   BOOK BUTTONS
   ============================================================ */

document
    .querySelectorAll(
        '.resource-book-btn'
    )
    .forEach(
        button => {


            if (
                !button.disabled
            ) {

                button.addEventListener(

                    'click',

                    () => {

                        openBooking(
                            button
                        );

                    }

                );

            }

        }
    );


document
    .querySelectorAll(
        '[data-close-booking]'
    )
    .forEach(
        button => {

            button.addEventListener(

                'click',

                closeBooking

            );

        }
    );


bookingModal.addEventListener(

    'click',

    event => {

        if (
            event.target
            === bookingModal
        ) {

            closeBooking();

        }

    }

);


/* ============================================================
   NEXT / BACK
   ============================================================ */

document
    .querySelectorAll(
        '[data-next]'
    )
    .forEach(
        button => {


            button.addEventListener(

                'click',

                () => {


                    const current =
                        Number(

                            button
                                .closest(
                                    '[data-step-panel]'
                                )
                                .dataset
                                .stepPanel

                        );


                    if (
                        validatePanel(
                            current
                        )
                    ) {

                        setStep(

                            Number(
                                button.dataset.next
                            )

                        );

                    }

                }

            );

        }
    );


document
    .querySelectorAll(
        '[data-back]'
    )
    .forEach(
        button => {


            button.addEventListener(

                'click',

                () => {

                    setStep(

                        Number(
                            button.dataset.back
                        )

                    );

                }

            );

        }
    );



/* ============================================================
   LIVE WIZARD VALIDATION
   ============================================================ */

bookingForm.addEventListener(
    'input',
    () => {
        updateNextButtons();
    }
);

bookingForm.addEventListener(
    'change',
    () => {
        updateNextButtons();
    }
);


/* ============================================================
   DATE
   ============================================================ */

bookingDate.addEventListener(

    'change',

    loadBookedTimesForDate

);


/* ============================================================
   TIME
   ============================================================ */

function timeChanged() {


    endInput.setCustomValidity(
        ''
    );


    updateBookingDuration();


    checkSelectedTimeOverlap();

    updateNextButtons();

}


startInput.addEventListener(
    'input',
    timeChanged
);


startInput.addEventListener(
    'change',
    timeChanged
);


endInput.addEventListener(
    'input',
    timeChanged
);


endInput.addEventListener(
    'change',
    timeChanged
);


/* ============================================================
   PAYMENT PROOF PREVIEW
   ============================================================ */

document
    .getElementById(
        'paymentProof'
    )
    .addEventListener(

        'change',

        function () {


            const file =
                this.files
                && this.files[0];


            const wrap =
                document.getElementById(
                    'proofPreview'
                );


            const image =
                document.getElementById(
                    'proofPreviewImage'
                );


            if (!file) {


                wrap.style.display =
                    'none';


                image.removeAttribute(
                    'src'
                );


                return;

            }


            if (
                file.size
                >
                5 * 1024 * 1024
            ) {


                alert(
                    'Proof of payment must not exceed 5 MB.'
                );


                this.value = '';


                wrap.style.display =
                    'none';


                return;

            }


            const allowed = [

                'image/jpeg',

                'image/png',

                'image/webp'

            ];


            if (
                !allowed.includes(
                    file.type
                )
            ) {


                alert(
                    'Please upload JPG, JPEG, PNG, or WEBP only.'
                );


                this.value = '';


                wrap.style.display =
                    'none';


                return;

            }


            const reader =
                new FileReader();


            reader.onload =
                event => {


                    image.src =
                        event.target.result;


                    wrap.style.display =
                        'block';

                };


            reader.readAsDataURL(
                file
            );

        }

    );


/* ============================================================
   SUBMIT
   ============================================================ */


const chairQuantity =
    document.getElementById(
        'chairQuantity'
    );

const tableQuantity =
    document.getElementById(
        'tableQuantity'
    );

const paymentSummaryResource =
    document.getElementById(
        'paymentSummaryResource'
    );

const paymentSummaryDuration =
    document.getElementById(
        'paymentSummaryDuration'
    );

const resourceChargeList =
    document.getElementById(
        'resourceChargeList'
    );

const estimatedHallTotal =
    document.getElementById(
        'estimatedHallTotal'
    );

const estimatedRemainingBalance =
    document.getElementById(
        'estimatedRemainingBalance'
    );


function resourceMoney(value) {

    return '₱'
        + Number(value || 0)
            .toLocaleString(
                'en-PH',
                {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                }
            );
}


function resourceEventHours() {

    const start =
        timeToMinutes(
            startInput.value
        );

    const end =
        timeToMinutes(
            endInput.value
        );

    if (
        start === null
        || end === null
        || end <= start
    ) {
        return 0;
    }

    return (end - start) / 60;
}


function updateResourcePaymentSummary() {

    if (
        !resourceChargeList
        || !estimatedHallTotal
    ) {
        return;
    }

    const resourceName =
        resourceBookingDisplay
            .textContent
            .trim();

    const lowerName =
        resourceName
            .toLowerCase();

    const eventHours =
        resourceEventHours();

    const chairs =
        Math.max(
            0,
            parseInt(
                chairQuantity?.value || '0',
                10
            ) || 0
        );

    const tables =
        Math.max(
            0,
            parseInt(
                tableQuantity?.value || '0',
                10
            ) || 0
        );

    const rows = [];

    let total = 0;


    if (
        lowerName.includes('4th')
        || lowerName.includes('open hall')
    ) {

        const preparation = 300;
        const hallUse =
            eventHours * 1500;
        const soundSystem = 1500;
        const chairCost =
            chairs * 10;
        const tableCost =
            tables * 50;
        const cleaning = 1000;

        rows.push(
            ['Preparation (2 hours)', preparation],
            [
                `Hall use (${eventHours || 0} hour${eventHours === 1 ? '' : 's'} × ₱1,500)`,
                hallUse
            ],
            ['Sound System', soundSystem],
            [`Chairs (${chairs} × ₱10)`, chairCost],
            [`Tables (${tables} × ₱50)`, tableCost],
            ['Cleaning Fee', cleaning]
        );

        total =
            preparation
            + hallUse
            + soundSystem
            + chairCost
            + tableCost
            + cleaning;

    } else if (
        lowerName.includes('2nd')
        || lowerName.includes('social hall')
    ) {

        const preparation = 500;
        const baseHallUse = 5000;
        const exceedingHours =
            Math.max(
                0,
                Math.ceil(
                    eventHours - 3
                )
            );
        const exceedingCost =
            exceedingHours * 1000;
        const soundSystem = 1500;
        const chairCost =
            chairs * 10;
        const tableCost =
            tables * 50;
        const cleaning = 1000;

        rows.push(
            [
                'Preparation (2 hours, without aircon)',
                preparation
            ],
            [
                'Hall use (up to 3 hours)',
                baseHallUse
            ]
        );

        if (exceedingHours > 0) {
            rows.push([
                `Exceeding time (${exceedingHours} hour${exceedingHours === 1 ? '' : 's'} × ₱1,000)`,
                exceedingCost
            ]);
        }

        rows.push(
            ['Sound System', soundSystem],
            [`Chairs (${chairs} × ₱10)`, chairCost],
            [`Tables (${tables} × ₱50)`, tableCost],
            ['Cleaning Fee', cleaning]
        );

        total =
            preparation
            + baseHallUse
            + exceedingCost
            + soundSystem
            + chairCost
            + tableCost
            + cleaning;

    } else {

        /*
         * Unknown/new resources keep the reservation fee,
         * but we do not invent hall charges for them.
         */
        rows.push([
            'Hall charges',
            0
        ]);
    }


    if (paymentSummaryResource) {
        paymentSummaryResource.textContent =
            resourceName || '—';
    }


    if (paymentSummaryDuration) {
        paymentSummaryDuration.textContent =
            eventHours > 0
                ? `${eventHours} hour${eventHours === 1 ? '' : 's'}`
                : 'Select a valid schedule';
    }


    resourceChargeList.innerHTML =
        rows
            .map(
                ([label, amount]) => `
                    <div class="resource-charge-row">
                        <span>${escapeResourceSummary(label)}</span>
                        <strong>${resourceMoney(amount)}</strong>
                    </div>
                `
            )
            .join('');


    estimatedHallTotal.textContent =
        resourceMoney(total);


    if (estimatedRemainingBalance) {

        estimatedRemainingBalance.textContent =
            resourceMoney(
                Math.max(
                    0,
                    total - 1000
                )
            );
    }
}


chairQuantity
    ?.addEventListener(
        'input',
        updateResourcePaymentSummary
    );

tableQuantity
    ?.addEventListener(
        'input',
        updateResourcePaymentSummary
    );

startInput
    ?.addEventListener(
        'change',
        updateResourcePaymentSummary
    );

endInput
    ?.addEventListener(
        'change',
        updateResourcePaymentSummary
    );

const resourceConfirmModal =
    document.getElementById(
        'resourceConfirmModal'
    );

const editResourceBooking =
    document.getElementById(
        'editResourceBooking'
    );

const confirmResourceBooking =
    document.getElementById(
        'confirmResourceBooking'
    );

let resourceBookingConfirmed = false;


function escapeResourceSummary(value) {

    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}


function formatResourceDate(value) {

    if (!value) {
        return '—';
    }

    const date =
        new Date(
            value + 'T00:00:00'
        );

    return date.toLocaleDateString(
        'en-PH',
        {
            month: 'long',
            day: 'numeric',
            year: 'numeric'
        }
    );
}


function formatResourceTime(value) {

    if (!value) {
        return '—';
    }

    const parts =
        value.split(':');

    let hour =
        Number(parts[0]);

    const minute =
        String(parts[1] || '00')
            .padStart(2, '0');

    const suffix =
        hour >= 12
            ? 'PM'
            : 'AM';

    hour =
        hour % 12 || 12;

    return `${hour}:${minute} ${suffix}`;
}


function openResourceConfirmation() {

    resourceConfirmModal
        ?.classList
        .add('open');

    resourceConfirmModal
        ?.setAttribute(
            'aria-hidden',
            'false'
        );

    document.body
        .classList
        .add('modal-open');

    confirmResourceBooking
        ?.focus();
}


function closeResourceConfirmation() {

    resourceConfirmModal
        ?.classList
        .remove('open');

    resourceConfirmModal
        ?.setAttribute(
            'aria-hidden',
            'true'
        );

    /*
     * The resource booking wizard is still open,
     * so keep the page body locked.
     */
    document.body
        .classList
        .add('modal-open');
}


editResourceBooking
    ?.addEventListener(
        'click',
        closeResourceConfirmation
    );


resourceConfirmModal
    ?.addEventListener(
        'click',
        event => {

            if (
                event.target
                === resourceConfirmModal
            ) {
                closeResourceConfirmation();
            }
        }
    );


confirmResourceBooking
    ?.addEventListener(
        'click',
        () => {

            /*
             * Re-check ALL conditions immediately before
             * the final POST.
             */
            if (
                checkSelectedTimeOverlap()
                ||
                !validatePanel(1)
                ||
                !validatePanel(2)
                ||
                !validatePanel(3)
            ) {
                closeResourceConfirmation();
                return;
            }

            resourceBookingConfirmed = true;

            confirmResourceBooking.disabled = true;
            confirmResourceBooking.textContent =
                'Submitting…';

            bookingForm.requestSubmit();
        }
    );


bookingForm.addEventListener(

    'submit',

    event => {

        /*
         * Never allow submission if any step has become invalid.
         */
        if (
            checkSelectedTimeOverlap()
            ||
            !validatePanel(1)
            ||
            !validatePanel(2)
            ||
            !validatePanel(3)
        ) {

            event.preventDefault();
            resourceBookingConfirmed = false;
            return;

        }

        /*
         * First submit click opens the confirmation summary.
         * Only the Confirm Booking button performs the real POST.
         */
        if (!resourceBookingConfirmed) {

            event.preventDefault();

            openResourceConfirmation();

        }

    }

);


/* ============================================================
   ESCAPE
   ============================================================ */

document.addEventListener(

    'keydown',

    event => {


        if (
            event.key === 'Escape'
            &&
            bookingModal
                .classList
                .contains('open')
        ) {

            closeBooking();

        }

    }

);


})();


</script>


<script src="../assets/js/script.js"></script>

<script>

/* ============================================================
   RESOURCE BOOKING INPUT PROTECTION
   ============================================================ */

const resourcePersonNameSelector = '[data-person-name]';
const resourceSafeTextSelector =
    '#bookingForm input[type="text"]:not([data-person-name])';

function cleanResourcePersonName(value) {
    return String(value || '')
        .replace(/[^\p{L}\s]/gu, '')
        .replace(/\s{2,}/g, ' ');
}

function cleanResourceSafeText(value) {
    return String(value || '')
        .replace(/[^\p{L}\p{N}\s,.\-\/#()]/gu, '')
        .replace(/\s{2,}/g, ' ');
}

function cleanResourceInput(input) {
    if (!input) return;

    const isName = input.matches(resourcePersonNameSelector);
    const isSafeText = input.matches(resourceSafeTextSelector);

    if (!isName && !isSafeText) return;

    const cleaner = isName
        ? cleanResourcePersonName
        : cleanResourceSafeText;

    const original = input.value;
    const caret = input.selectionStart ?? original.length;
    const cleaned = cleaner(original);
    const cleanedBeforeCaret = cleaner(original.slice(0, caret));

    if (original !== cleaned) {
        input.value = cleaned;

        if (input.setSelectionRange) {
            const next = cleanedBeforeCaret.length;
            input.setSelectionRange(next, next);
        }
    }

    if (isName) {
        input.setCustomValidity(
            input.value.trim() !== '' &&
            !/^[\p{L}\s]+$/u.test(input.value)
                ? 'Please use letters and spaces only.'
                : ''
        );
    } else {
        input.setCustomValidity(
            input.value.trim() !== '' &&
            !/^[\p{L}\p{N}\s,.\-\/#()]+$/u.test(input.value)
                ? 'Please remove unsupported special characters.'
                : ''
        );
    }

    if (typeof updateNextButtons === 'function') {
        updateNextButtons();
    }
}

document.addEventListener('keydown', event => {
    const input = event.target;

    if (!(input instanceof HTMLInputElement)) return;

    const isName = input.matches(resourcePersonNameSelector);
    const isSafeText = input.matches(resourceSafeTextSelector);

    if (!isName && !isSafeText) return;

    if (
        event.ctrlKey ||
        event.metaKey ||
        event.altKey ||
        event.key.length !== 1
    ) {
        return;
    }

    const allowed = isName
        ? /^[\p{L}\s]$/u
        : /^[\p{L}\p{N}\s,.\-\/#()]$/u;

    if (!allowed.test(event.key)) {
        event.preventDefault();
    }
});

document.addEventListener('input', event => {
    const input = event.target;

    if (
        input instanceof HTMLInputElement &&
        (
            input.matches(resourcePersonNameSelector) ||
            input.matches(resourceSafeTextSelector)
        )
    ) {
        cleanResourceInput(input);
    }
});

document.addEventListener('paste', event => {
    const input = event.target;

    if (!(input instanceof HTMLInputElement)) return;

    const isName = input.matches(resourcePersonNameSelector);
    const isSafeText = input.matches(resourceSafeTextSelector);

    if (!isName && !isSafeText) return;

    const cleaner = isName
        ? cleanResourcePersonName
        : cleanResourceSafeText;

    const pasted =
        (event.clipboardData || window.clipboardData)
            .getData('text');

    event.preventDefault();

    const cleaned = cleaner(pasted);
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? start;

    input.value =
        input.value.slice(0, start) +
        cleaned +
        input.value.slice(end);

    const next = start + cleaned.length;

    if (input.setSelectionRange) {
        input.setSelectionRange(next, next);
    }

    cleanResourceInput(input);
    input.dispatchEvent(new Event('change', { bubbles: true }));
});

document
    .querySelectorAll(
        resourcePersonNameSelector + ',' + resourceSafeTextSelector
    )
    .forEach(cleanResourceInput);


</script>


</body>

</html>