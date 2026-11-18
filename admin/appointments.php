<?php
declare(strict_types=1);
require '../config/db.php';
require '../config/auth.php';
require_once '../config/notification_messages.php';
require_once '../config/mailer.php';
require_once '../config/env.php';


define('TEXTBEE_API_KEY', (string) env('TEXTBEE_API_KEY', ''));

define('TEXTBEE_DEVICE_ID', (string) env('TEXTBEE_DEVICE_ID', ''));

define(
    'TEXTBEE_API_URL',
    (string) env('TEXTBEE_API_URL', 'https://api.textbee.dev/api/v1/gateway/send-sms')
);



function normalizePhilippineMobile(string $phone): ?string

{

    $phone = trim($phone);



    if ($phone === '') {

        return null;

    }



    // Keep digits only so formats like 0912-345-6789, +63 912 345 6789,
    // and 639123456789 all normalize consistently.
    $digits = preg_replace('/\D+/', '', $phone) ?? '';



    // 09XXXXXXXXX -> +639XXXXXXXXX
    if (preg_match('/^09\d{9}$/', $digits)) {

        return '+63' . substr($digits, 1);

    }



    // 639XXXXXXXXX -> +639XXXXXXXXX
    if (preg_match('/^639\d{9}$/', $digits)) {

        return '+' . $digits;

    }



    // 9XXXXXXXXX -> +639XXXXXXXXX
    if (preg_match('/^9\d{9}$/', $digits)) {

        return '+63' . $digits;

    }



    return null;

}



function sendTextBeeSMS(string $phone, string $message): bool

{

    $recipient = normalizePhilippineMobile($phone);



    if ($recipient === null) {

        error_log('Smart Parish TextBee SMS skipped: invalid Philippine mobile number: ' . $phone);

        return false;

    }



    if (

        TEXTBEE_API_KEY === '' ||

        TEXTBEE_API_KEY === 'PUT_YOUR_TEXTBEE_API_KEY_HERE'

    ) {

        error_log('Smart Parish TextBee SMS skipped: API key is not configured.');

        return false;

    }



    if (

        TEXTBEE_DEVICE_ID === '' ||

        TEXTBEE_DEVICE_ID === 'PUT_YOUR_TEXTBEE_DEVICE_ID_HERE'

    ) {

        error_log('Smart Parish TextBee SMS skipped: Device ID is not configured.');

        return false;

    }



    if (!function_exists('curl_init')) {

        error_log('Smart Parish TextBee SMS failed: PHP cURL extension is not enabled.');

        return false;

    }



    $payload = [

        'recipients' => [$recipient],

        'message'    => $message,

        'deviceId'   => TEXTBEE_DEVICE_ID

    ];



    $jsonPayload = json_encode(

        $payload,

        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES

    );



    if ($jsonPayload === false) {

        error_log('Smart Parish TextBee SMS failed: unable to encode JSON payload.');

        return false;

    }



    $ch = curl_init(TEXTBEE_API_URL);



    if ($ch === false) {

        error_log('Smart Parish TextBee SMS failed: curl_init returned false.');

        return false;

    }



    curl_setopt_array($ch, [

        CURLOPT_POST            => true,

        CURLOPT_RETURNTRANSFER  => true,

        CURLOPT_CONNECTTIMEOUT  => 15,

        CURLOPT_TIMEOUT         => 30,

        CURLOPT_FOLLOWLOCATION  => true,

        CURLOPT_MAXREDIRS       => 3,

        CURLOPT_HTTPHEADER      => [

            'Content-Type: application/json',

            'Accept: application/json',

            'x-api-key: ' . TEXTBEE_API_KEY

        ],

        CURLOPT_POSTFIELDS      => $jsonPayload

    ]);



    $response = curl_exec($ch);

    $curlError = curl_error($ch);

    $curlErrNo = curl_errno($ch);

    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);



    curl_close($ch);



    if ($response === false || $curlErrNo !== 0) {

        error_log(

            'Smart Parish TextBee SMS cURL error #' .

            $curlErrNo .

            ': ' .

            $curlError

        );

        return false;

    }



    $responseText = trim((string)$response);

    $decoded = json_decode($responseText, true);



    if ($httpCode < 200 || $httpCode >= 300) {

        $apiError = '';



        if (is_array($decoded)) {

            $apiError = (string)(

                $decoded['error'] ??

                $decoded['message'] ??

                $decoded['data']['message'] ??

                ''

            );

        }



        error_log(

            'Smart Parish TextBee SMS failed. HTTP ' .

            $httpCode .

            ($apiError !== '' ? ' - ' . $apiError : '') .

            ' Response: ' .

            $responseText

        );



        return false;

    }



    // TextBee may return a normal 2xx HTTP response while the JSON body
    // reports a failed request. Treat explicit success=false as failure.
    if (is_array($decoded)) {

        $explicitSuccess = null;



        if (array_key_exists('success', $decoded)) {

            $explicitSuccess = (bool)$decoded['success'];

        } elseif (

            isset($decoded['data']) &&

            is_array($decoded['data']) &&

            array_key_exists('success', $decoded['data'])

        ) {

            $explicitSuccess = (bool)$decoded['data']['success'];

        }



        if ($explicitSuccess === false) {

            $apiError = (string)(

                $decoded['error'] ??

                $decoded['message'] ??

                $decoded['data']['message'] ??

                'TextBee returned success=false.'

            );



            error_log(

                'Smart Parish TextBee SMS rejected: ' .

                $apiError .

                ' Response: ' .

                $responseText

            );



            return false;

        }

    }



    error_log(

        'Smart Parish TextBee SMS queued successfully for ' .

        $recipient .

        '. HTTP ' .

        $httpCode .

        ($responseText !== '' ? ' Response: ' . $responseText : '')

    );



    return true;

}







require_role('admin', 'login.php');







$u = current_user();

/*
 * Appointment list mode.
 * Services and Resources coexist on this page, but are separated by tabs
 * just like the parishioner's My Appointments page.
 */
$view = (($_GET['view'] ?? $_POST['view'] ?? 'services') === 'resources')
    ? 'resources'
    : 'services';
$isResources = $view === 'resources';

function adminAppointmentsUrl(string $view): string
{
    return 'appointments.php?view=' . ($view === 'resources' ? 'resources' : 'services');
}












/*



\|--------------------------------------------------------------------------



\| APPOINTMENT ACTIONS



\|--------------------------------------------------------------------------



*/







if ($_SERVER['REQUEST_METHOD'] === 'POST') {







    verify_csrf();







    $id = (int)($_POST['id'] ?? 0);



    $action = $_POST['action'] ?? '';



    $adminNote = trim($_POST['admin_note'] ?? '');
    $rejectionAction = trim((string)($_POST['rejection_action'] ?? 'final'));
    if (!in_array($rejectionAction, ['comply','reschedule','final'], true)) { $rejectionAction = 'final'; }


    /* OPEN / CREATE APPOINTMENT CONVERSATION */
    if ($action === 'open_message') {
        if ($id <= 0) {
            flash('error', 'Invalid appointment.');
            redirect(adminAppointmentsUrl($view));
        }

        $messageLookup = $pdo->prepare("SELECT id, user_id, reference_no FROM appointments WHERE id = ? LIMIT 1");
        $messageLookup->execute([$id]);
        $messageAppointment = $messageLookup->fetch(PDO::FETCH_ASSOC);

        if (!$messageAppointment) {
            flash('error', 'Appointment not found.');
            redirect(adminAppointmentsUrl($view));
        }

        try {
            $conversationLookup = $pdo->prepare("
                SELECT id
                FROM conversations
                WHERE appointment_id = ?
                  AND parishioner_id = ?
                LIMIT 1
            ");
            $conversationLookup->execute([
                $messageAppointment['id'],
                $messageAppointment['user_id']
            ]);

            $conversationId = (int)($conversationLookup->fetchColumn() ?: 0);

            if ($conversationId <= 0) {
                $createConversation = $pdo->prepare("
                    INSERT INTO conversations
                        (parishioner_id, appointment_id, created_at, updated_at)
                    VALUES
                        (?, ?, NOW(), NOW())
                ");
                $createConversation->execute([
                    $messageAppointment['user_id'],
                    $messageAppointment['id']
                ]);
                $conversationId = (int)$pdo->lastInsertId();
            }

            redirect('messages.php?conversation=' . $conversationId);

        } catch (Throwable $messageError) {
            error_log(
                'Smart Parish open conversation failed for appointment ' .
                $messageAppointment['reference_no'] . ': ' .
                $messageError->getMessage()
            );
            flash('error', 'Unable to open the conversation. Make sure messaging.sql has been imported.');
            redirect(adminAppointmentsUrl($view));
        }
    }

    /* DELETE APPOINTMENT */
    if ($action === 'delete') {
        if ($id <= 0) { flash('error', 'Invalid appointment.'); redirect(adminAppointmentsUrl($view)); }
        $lookup = $pdo->prepare("SELECT a.id, a.reference_no, u.full_name AS person FROM appointments a JOIN users u ON u.id = a.user_id WHERE a.id = ? LIMIT 1");
        $lookup->execute([$id]);
        $deleteItem = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$deleteItem) { flash('error', 'Appointment not found.'); redirect(adminAppointmentsUrl($view)); }
        try {
            $pdo->beginTransaction();
            $tableExists = static function (PDO $pdo, string $table): bool {
                $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
                $check->execute([$table]);
                return (bool)$check->fetchColumn();
            };
            foreach (['baptism_booking_details','wedding_booking_details','mass_intention_details','blessing_booking_details','funeral_booking_details','appointment_history','parish_certificate_records'] as $relatedTable) {
                if ($tableExists($pdo, $relatedTable)) {
                    $pdo->prepare("DELETE FROM `$relatedTable` WHERE appointment_id = ?")->execute([$id]);
                }
            }
            $del = $pdo->prepare("DELETE FROM appointments WHERE id = ? LIMIT 1");
            $del->execute([$id]);
            if ($del->rowCount() !== 1) { throw new RuntimeException('The appointment could not be deleted.'); }
            $pdo->commit();
            log_activity($pdo, $u['id'], 'Appointment deleted', (string)$deleteItem['reference_no'] . ' — ' . (string)$deleteItem['person']);
            flash('success', 'Appointment ' . (string)$deleteItem['reference_no'] . ' was deleted successfully.');
        } catch (Throwable $deleteError) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('Smart Parish appointment delete failed for ID ' . $id . ': ' . $deleteError->getMessage());
            flash('error', 'The appointment could not be deleted because it is still linked to another record.');
        }
        redirect(adminAppointmentsUrl($view));
    }








    /* ADMIN DIRECT RESCHEDULE */
    if ($action === 'admin_reschedule') {
        $newDate = trim((string)($_POST['appointment_date'] ?? ''));
        $newStart = trim((string)($_POST['start_time'] ?? ''));
        $newEnd = trim((string)($_POST['end_time'] ?? ''));
        $reason = trim((string)($_POST['reschedule_reason'] ?? ''));

        $lookup = $pdo->prepare("
            SELECT
                a.*,
                s.name AS service_name,
                r.name AS resource_name,
                u.full_name AS person,
                u.id AS parishioner_id
            FROM appointments a
            LEFT JOIN services s ON s.id = a.service_id
            LEFT JOIN resources r ON r.id = a.resource_id
            JOIN users u ON u.id = a.user_id
            WHERE a.id = ?
            LIMIT 1
        ");
        $lookup->execute([$id]);
        $appt = $lookup->fetch(PDO::FETCH_ASSOC);

        if (!$appt) { flash('error','Appointment not found.'); redirect(adminAppointmentsUrl($view)); }
        if (!in_array((string)$appt['status'], ['pending','resubmitted','approved'], true)) { flash('error','This appointment cannot be rescheduled in its current status.'); redirect(adminAppointmentsUrl($view)); }
        if ($newDate==='' || $newStart==='' || $newEnd==='' || $reason==='') { flash('error','New date, start time, end time, and reason are required.'); redirect(adminAppointmentsUrl($view)); }
        if ($newEnd <= $newStart) { flash('error','End time must be later than start time.'); redirect(adminAppointmentsUrl($view)); }

        $conflict = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE id<>? AND appointment_date=? AND status IN ('pending','needs_action','resubmitted','approved','rescheduled_pending') AND start_time < ? AND end_time > ? AND (service_id=? OR (? IS NOT NULL AND resource_id=?))");
        $conflict->execute([$id,$newDate,$newEnd,$newStart,$appt['service_id'],$appt['resource_id'],$appt['resource_id']]);
        if ((int)$conflict->fetchColumn() > 0) { flash('error','The new schedule conflicts with another active booking. Please choose another date or time.'); redirect(adminAppointmentsUrl($view)); }

        $oldDate=(string)$appt['appointment_date']; $oldStart=(string)$appt['start_time']; $oldEnd=(string)$appt['end_time'];
        try {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE appointments SET previous_appointment_date=?, previous_start_time=?, previous_end_time=?, appointment_date=?, start_time=?, end_time=?, admin_reschedule_reason=?, rescheduled_by=?, rescheduled_at=NOW(), status='rescheduled_pending', admin_note=? WHERE id=?")
                ->execute([$oldDate,$oldStart,$oldEnd,$newDate,$newStart,$newEnd,$reason,$u['id'],$reason,$id]);
            $historyNote='Admin rescheduled appointment. Previous: '.date('M j, Y',strtotime($oldDate)).' '.date('g:i A',strtotime($oldStart)).'-'.date('g:i A',strtotime($oldEnd)).'. New: '.date('M j, Y',strtotime($newDate)).' '.date('g:i A',strtotime($newStart)).'-'.date('g:i A',strtotime($newEnd)).'. Reason: '.$reason;
            $pdo->prepare("INSERT INTO appointment_history(appointment_id,status,note,changed_by) VALUES(?,'rescheduled_pending',?,?)")->execute([$id,$historyNote,$u['id']]);
            $pdo->prepare("INSERT INTO notifications(user_id,title,message) VALUES(?,'Appointment schedule changed',?)")->execute([$appt['parishioner_id'],'Your '.(($appt['service_name'] ?? '') !== '' ? $appt['service_name'] : ($appt['resource_name'] ?? 'resource')).' appointment '.$appt['reference_no'].' was rescheduled by the parish office. Please review and confirm the new schedule.']);
            $pdo->commit();
            log_activity($pdo,$u['id'],'Appointment rescheduled',$appt['reference_no'].' — '.$historyNote);
            flash('success','Appointment rescheduled. The parishioner must confirm the new schedule.');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Admin appointment reschedule failed: '.$ex->getMessage());
            flash('error','Unable to reschedule the appointment. Please try again.');
        }
        redirect(adminAppointmentsUrl($view));
    }

    $allowed = [



        'approve'  => 'approved',



        'reject'   => 'rejected',



        'complete' => 'completed'



    ];











    /*



    |--------------------------------------------------------------------------



    | VERIFY ONLINE PAYMENT



    |--------------------------------------------------------------------------



    */







    if ($action === 'verify_payment') {







        $s = $pdo->prepare("



            SELECT *



            FROM appointments



            WHERE id = ?



            AND payment_method = 'online'



            AND receipt_path IS NOT NULL



        ");







        $s->execute([$id]);



        $pay = $s->fetch();







        if ($pay) {







            $pdo->prepare("



                UPDATE appointments



                SET payment_status = 'verified',



                    payment_verified_at = NOW(),



                    payment_verified_by = ?



                WHERE id = ?



            ")->execute([



                $u['id'],



                $id



            ]);







            $pdo->prepare("



                INSERT INTO notifications



                (user_id, title, message)



                VALUES (?, ?, ?)



            ")->execute([



                $pay['user_id'],



                'Payment verified',



                'Your payment receipt for appointment ' .



                $pay['reference_no'] .



                ' has been verified by the parish office. Next step: Await appointment approval.'



            ]);







            log_activity(



                $pdo,



                $u['id'],



                'Online payment verified',



                $pay['reference_no']



            );







            flash(



                'success',



                'Payment receipt verified.'



            );







        } else {







            flash(



                'error',



                'No online payment receipt was found.'



            );



        }







        redirect(adminAppointmentsUrl($view));



    }











    /*



    |--------------------------------------------------------------------------



    | APPROVE / REJECT / COMPLETE



    |--------------------------------------------------------------------------



    */







    if (isset($allowed[$action])) {







        $s = $pdo->prepare("



            SELECT

                a.*,

                u.full_name AS person,

                u.email AS user_email,

                s.name AS service_name,
                r.name AS resource_name

            FROM appointments a

            JOIN users u

                ON u.id = a.user_id

            LEFT JOIN services s

                ON s.id = a.service_id

            LEFT JOIN resources r

                ON r.id = a.resource_id

            WHERE a.id = ?



        ");







        $s->execute([$id]);



        $a = $s->fetch();







        if ($a) {







            /*



            |--------------------------------------------------------------------------



            | REQUIRE REJECTION REASON



            |--------------------------------------------------------------------------



            */







            if ($action === 'reject' && $adminNote === '') {







                flash(



                    'error',



                    'A rejection reason is required before rejecting an appointment.'



                );







                redirect(adminAppointmentsUrl($view));



            }











            /*



            |--------------------------------------------------------------------------



            | ONLINE PAYMENT MUST BE VERIFIED



            |--------------------------------------------------------------------------



            */







            if (



                $action === 'approve' &&



                $a['payment_method'] === 'online' &&



                $a['payment_status'] !== 'verified'



            ) {







                flash(



                    'error',



                    'Verify the online payment receipt before approving this booking.'



                );







                redirect(adminAppointmentsUrl($view));



            }











            /*



            |--------------------------------------------------------------------------



            | CHECK RESOURCE CONFLICT



            |--------------------------------------------------------------------------



            */







            if (



                $action === 'approve' &&



                $a['resource_id']



            ) {







                $c = $pdo->prepare("



                    SELECT COUNT(*)



                    FROM appointments



                    WHERE id <> ?



                    AND resource_id = ?



                    AND appointment_date = ?



                    AND status = 'approved'



                    AND start_time < ?



                    AND end_time > ?



                ");







                $c->execute([



                    $id,



                    $a['resource_id'],



                    $a['appointment_date'],



                    $a['end_time'],



                    $a['start_time']



                ]);







                if ($c->fetchColumn()) {







                    flash(



                        'error',



                        'Conflict detected: this resource already has an approved appointment in that time range.'



                    );







                    redirect(adminAppointmentsUrl($view));



                }



            }











            /*



            |--------------------------------------------------------------------------



            | UPDATE STATUS



            |--------------------------------------------------------------------------



            */







            $status = $allowed[$action];

            // A rejection can either be final or returned to the parishioner for action.
            if ($action === 'reject' && in_array($rejectionAction, ['comply','reschedule'], true)) {
                $status = 'needs_action';
            }







            $noteToStore =



                $action === 'reject'



                    ? $adminNote



                    : ($adminNote !== '' ? $adminNote : null);







            $pdo->prepare("
                UPDATE appointments
                SET status = ?,
                    admin_note = ?
                WHERE id = ?
            ")->execute([
                $status,
                $noteToStore,
                $id
            ]);











            /*



            |--------------------------------------------------------------------------



            | CERTIFICATE ARCHIVE WHEN COMPLETED



            |--------------------------------------------------------------------------



            */







            if ($action === 'complete' && !empty($a['service_id'])) {







                require_once __DIR__ . '/includes/certificate-archive.php';







                $pdo->exec("



                    CREATE TABLE IF NOT EXISTS parish_certificate_records (



                        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,



                        appointment_id BIGINT UNSIGNED NULL UNIQUE,



                        category VARCHAR(25) NOT NULL,



                        person_name VARCHAR(245) NOT NULL,



                        secondary_name VARCHAR(245) NULL,



                        event_date DATE NULL,



                        reference_no VARCHAR(100) NULL,



                        details_json LONGTEXT NOT NULL,



                        reviewed_at DATETIME NULL,



                        reviewed_by BIGINT UNSIGNED NULL,



                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,



                        INDEX(category, person_name)



                    )



                    ENGINE=InnoDB



                    DEFAULT CHARSET=utf8mb4



                ");







                $info = $pdo->prepare("



                    SELECT



                        a.id,



                        a.reference_no,



                        a.appointment_date,



                        a.start_time,



                        a.end_time,



                        u.full_name AS person,



                        s.name AS service_name



                    FROM appointments a



                    JOIN users u



                        ON u.id = a.user_id



                    JOIN services s



                        ON s.id = a.service_id



                    WHERE a.id = ?



                ");







                $info->execute([$id]);



                $item = $info->fetch();







                if ($item) {



                    capture_certificate($pdo, $item);



                }



            }











            /*



            |--------------------------------------------------------------------------



            | APPOINTMENT HISTORY



            |--------------------------------------------------------------------------



            */







            $pdo->prepare("



                INSERT INTO appointment_history



                (appointment_id, status, note, changed_by)



                VALUES (?, ?, ?, ?)



            ")->execute([



                $id,



                $status,



                $noteToStore,



                $u['id']



            ]);











            /*



            |--------------------------------------------------------------------------



            | NOTIFICATION



            |--------------------------------------------------------------------------



            */







            [$notificationTitle, $message] =



                parish_appointment_notification(



                    $pdo,



                    $a,



                    $status,



                    $noteToStore



                );







            $pdo->prepare("



                INSERT INTO notifications



                (user_id, title, message)



                VALUES (?, ?, ?)



            ")->execute([



                $a['user_id'],



                $notificationTitle,



                $message



            ]);







            /*

            |--------------------------------------------------------------------------

            | EMAIL NOTIFICATION

            |--------------------------------------------------------------------------

            */



            // Prefer the email entered for this appointment.

            // If it is empty, fall back to the parishioner's account email.

            $recipientEmail = trim((string)($a['email_address'] ?? ''));



            if ($recipientEmail === '') {

                $recipientEmail = trim((string)($a['user_email'] ?? ''));

            }



            // Prefer the requestor name entered in the booking.

            // Otherwise use the parishioner's account name.

            $recipientName = trim((string)($a['requestor_name'] ?? ''));



            if ($recipientName === '') {

                $recipientName = trim((string)($a['person'] ?? 'Parishioner'));

            }



            if (

                $recipientEmail !== '' &&

                filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)

            ) {



                $emailSubject = $notificationTitle;



                $emailMessage =

                    $message . "\n\n" .

                    "Reference No.: " . $a['reference_no'] . "\n" .

                    "Service: " . (($a['service_name'] ?? '') !== '' ? $a['service_name'] : ($a['resource_name'] ?? 'Parish Resource')) . "\n" .

                    "Date: " . date(

                        'F j, Y',

                        strtotime($a['appointment_date'])

                    ) . "\n" .

                    "Time: " . date(

                        'g:i A',

                        strtotime($a['start_time'])

                    ) .

                    " - " .

                    date(

                        'g:i A',

                        strtotime($a['end_time'])

                    );



                $emailSent = sendEmail(

                    $recipientEmail,

                    $recipientName,

                    $emailSubject,

                    $emailMessage

                );



                // Do not undo the appointment update if Gmail temporarily fails.

                if (!$emailSent) {

                    error_log(

                        'Smart Parish email failed for appointment ' .

                        $a['reference_no'] .

                        ' to ' .

                        $recipientEmail

                    );

                }



            } else {



                error_log(

                    'Smart Parish email skipped: no valid email for appointment ' .

                    $a['reference_no']

                );

            }











            /*

            |--------------------------------------------------------------------------

            | TEXTBEE SMS NOTIFICATION

            |--------------------------------------------------------------------------

            | Uses the phone number saved with the appointment. Several common field

            | names are checked so this remains compatible with existing/custom

            | service booking forms. If none is present, it tries users.phone.

            */



            /*

             * Contact numbers are stored in each service's detail table,

             * not in the main appointments table.

             */

            $recipientPhone = '';



            $serviceName = strtolower(trim((string)($a['service_name'] ?? '')));



            try {

                if ($serviceName === 'baptism') {



                    $phoneQuery = $pdo->prepare("

                        SELECT contact_number

                        FROM baptism_booking_details

                        WHERE appointment_id = ?

                        LIMIT 1

                    ");



                } elseif ($serviceName === 'wedding') {



                    $phoneQuery = $pdo->prepare("

                        SELECT contact_number

                        FROM wedding_booking_details

                        WHERE appointment_id = ?

                        LIMIT 1

                    ");



                } elseif ($serviceName === 'mass intention') {



                    $phoneQuery = $pdo->prepare("

                        SELECT contact_number

                        FROM mass_intention_details

                        WHERE appointment_id = ?

                        LIMIT 1

                    ");



                } elseif ($serviceName === 'blessing') {



                    $phoneQuery = $pdo->prepare("

                        SELECT contact_number

                        FROM blessing_booking_details

                        WHERE appointment_id = ?

                        LIMIT 1

                    ");



                } elseif ($serviceName === 'funeral') {



                    $phoneQuery = $pdo->prepare("

                        SELECT kin_phone

                        FROM funeral_booking_details

                        WHERE appointment_id = ?

                        LIMIT 1

                    ");



                } else {



                    $phoneQuery = null;

                }



                if ($phoneQuery !== null) {

                    $phoneQuery->execute([$a['id']]);

                    $recipientPhone = trim(

                        (string)($phoneQuery->fetchColumn() ?: '')

                    );

                }



            } catch (Throwable $phoneError) {



                error_log(

                    'Smart Parish appointment phone lookup failed for ' .

                    $a['reference_no'] .

                    ': ' .

                    $phoneError->getMessage()

                );

            }



            /*

             * Optional fallback for custom/general services if a contact number

             * exists on the user's account.

             */

            if ($recipientPhone === '') {

                try {

                    $phoneQuery = $pdo->prepare("

                        SELECT contact_number

                        FROM users

                        WHERE id = ?

                        LIMIT 1

                    ");



                    $phoneQuery->execute([$a['user_id']]);



                    $recipientPhone = trim(

                        (string)($phoneQuery->fetchColumn() ?: '')

                    );



                } catch (Throwable $ignored) {

                    // Do not interrupt the appointment update if the profile

                    // does not have a contact_number column.

                }

            }







            $smsStatusLabel = match ($status) {

                'approved'  => 'approved',

                'rejected'  => 'rejected',

                'completed' => 'completed',

                default     => $status

            };



            $smsMessage =

                'Smart Parish: Your ' .

                (($a['service_name'] ?? '') !== '' ? $a['service_name'] : ($a['resource_name'] ?? 'parish resource')) .

                ' appointment ' .

                $a['reference_no'] .

                ' is now ' .

                $smsStatusLabel .

                '.';



            if ($status === 'approved') {



                $smsMessage .=

                    ' Schedule: ' .

                    date('M j, Y', strtotime($a['appointment_date'])) .

                    ', ' .

                    date('g:i A', strtotime($a['start_time'])) .

                    '-' .

                    date('g:i A', strtotime($a['end_time'])) .

                    '. Please log in to Smart Parish for details.';



            } elseif ($status === 'rejected') {



                $smsMessage .=

                    ' Please log in to Smart Parish to view the reason and next steps.';



            } elseif ($status === 'completed') {



                $smsMessage .=

                    ' Thank you. Please log in to Smart Parish for details.';



            } else {



                $smsMessage .=

                    ' Please log in to Smart Parish for details.';

            }



            $smsSent = false;



            if ($recipientPhone !== '') {



                $smsSent = sendTextBeeSMS(

                    $recipientPhone,

                    $smsMessage

                );



                if (!$smsSent) {

                    error_log(

                        'Smart Parish appointment SMS failed for ' .

                        $a['reference_no'] .

                        ' to ' .

                        $recipientPhone

                    );

                }



            } else {



                error_log(

                    'Smart Parish appointment SMS skipped: no mobile number for ' .

                    $a['reference_no']

                );

            }







            /*



            |--------------------------------------------------------------------------



            | ACTIVITY LOG



            |--------------------------------------------------------------------------



            */







            log_activity(



                $pdo,



                $u['id'],



                'Appointment ' . $status,



                $a['reference_no'] .



                (



                    $action === 'reject'



                        ? ' — Reason: ' . $adminNote



                        : ''



                )



            );











            /*



            |--------------------------------------------------------------------------



            | SUCCESS MESSAGE



            |--------------------------------------------------------------------------



            */







            $baseSuccessMessage =

                $action === 'reject'

                    ? ($status === 'needs_action' ? 'Appointment returned to the parishioner for action.' : 'Appointment rejected and the reason was sent to the parishioner.')

                    : 'Appointment updated.';



            flash(

                'success',

                $baseSuccessMessage .

                (

                    $smsSent

                        ? ' SMS notification queued.'

                        : ' SMS notification was not sent; check TextBee or the mobile number.'

                )

            );



        }



    }







    redirect(adminAppointmentsUrl($view));



}











/*



\|--------------------------------------------------------------------------



\| LOAD APPOINTMENTS



\|--------------------------------------------------------------------------



*/







$q = trim((string)($_GET['q'] ?? ''));
$status = ''; // Filtering is handled by the visible Status dropdown.

$sql = "
    SELECT
        a.*,
        s.name AS service_name,
        r.name AS resource_name,
        u.full_name AS person,
        u.email
    FROM appointments a
    LEFT JOIN services s
        ON s.id = a.service_id
    LEFT JOIN resources r
        ON r.id = a.resource_id
    JOIN users u
        ON u.id = a.user_id
    WHERE 1
";

$params = [];

/* Keep Services and Resources in the same page, but show one list at a time. */
if ($isResources) {
    $sql .= " AND a.resource_id IS NOT NULL AND a.service_id IS NULL";
} else {
    $sql .= " AND a.service_id IS NOT NULL";
}

if ($q !== '') {
    $sql .= "
        AND (
            a.reference_no LIKE ?
            OR u.full_name LIKE ?
            OR COALESCE(s.name, '') LIKE ?
            OR COALESCE(r.name, '') LIKE ?
            OR COALESCE(a.celebration_type, '') LIKE ?
        )
    ";
    $like = "%$q%";
    array_push($params, $like, $like, $like, $like, $like);
}

$allowedStatuses = [
    'pending',
    'needs_action',
    'resubmitted',
    'rescheduled_pending',
    'approved',
    'rejected',
    'completed',
    'cancelled'
];

if (in_array($status, $allowedStatuses, true)) {
    $sql .= " AND a.status = ?";
    $params[] = $status;
}

/*
 * First come, first served:
 * active bookings are queued oldest first.
 * Historical/final bookings remain below them, newest first.
 */
$sql .= "
    ORDER BY
        CASE
            WHEN a.status IN (
                'pending',
                'needs_action',
                'resubmitted',
                'rescheduled_pending',
                'approved'
            ) THEN 0
            ELSE 1
        END ASC,
        CASE
            WHEN a.status IN (
                'pending',
                'needs_action',
                'resubmitted',
                'rescheduled_pending',
                'approved'
            ) THEN a.id
        END ASC,
        CASE
            WHEN a.status NOT IN (
                'pending',
                'needs_action',
                'resubmitted',
                'rescheduled_pending',
                'approved'
            ) THEN a.id
        END DESC
";

$s = $pdo->prepare($sql);
$s->execute($params);
$rows = $s->fetchAll();

/* Counts shown on the switch buttons. */
$countServices = (int)$pdo->query(
    "SELECT COUNT(*) FROM appointments WHERE service_id IS NOT NULL"
)->fetchColumn();

$countResources = (int)$pdo->query(
    "SELECT COUNT(*) FROM appointments
     WHERE resource_id IS NOT NULL AND service_id IS NULL"
)->fetchColumn();







?>







<!doctype html>







<html lang="en">







<head>







<meta charset="utf-8">







<meta



    name="viewport"



    content="width=device-width, initial-scale=1"



>







<title>Appointments</title>







<link



    rel="stylesheet"



    href="../assets/css/style.css"



>











<style>







/* =========================================================



   HEADER



\========================================================= */







.admin-dashboard-mobile .topbar .dashboard-heading {



    position: relative;



    flex: 1 1 auto;



    min-width: 0;



}







.admin-dashboard-mobile .dashboard-heading h1 {



    margin-bottom: 10px;



}











/* =========================================================



   BIBLE VERSE



\========================================================= */







.admin-dashboard-mobile .dashboard-bible-verse {



    position: absolute;



    top: 100%;



    left: 0;







    display: flex;



    align-items: center;



    flex-wrap: wrap;







    gap: 5px 7px;







    width: max-content;



    max-width: min(650px, 100%);







    margin: 0;



    padding: 0;







    background: transparent;



    border: 0;



    border-radius: 0;



    box-shadow: none;







    line-height: 1.5;



    z-index: 1;



}







.admin-dashboard-mobile .verse-ornament {



    color: #c49a4a;



    font-size: 14px;



    flex-shrink: 0;



}







.admin-dashboard-mobile .verse-quote {



    color: #756b61;







    font-family:



        Georgia,



        "Times New Roman",



        serif;







    font-size: 14px;



    font-style: italic;



    line-height: 1.5;



}







.admin-dashboard-mobile .verse-reference {



    color: #8c6b36;







    font-size: 14px;



    font-weight: 600;







    white-space: nowrap;



}







.admin-dashboard-mobile .topbar > div:last-child {



    flex-shrink: 0;



}











/* =========================================================



   STATUS BADGES



\========================================================= */







.admin-dashboard-mobile .table .badge {



    display: inline-flex !important;



    align-items: center !important;



    justify-content: center !important;







    width: auto !important;



    min-width: 0 !important;



    max-width: max-content !important;







    height: 30px !important;



    min-height: 30px !important;







    margin: 0 !important;



    padding: 0 12px !important;







    border-radius: 999px !important;







    font-size: 12px !important;



    font-weight: 700 !important;



    line-height: 1 !important;







    text-transform: capitalize;



    white-space: nowrap;







    box-sizing: border-box !important;



    box-shadow: none !important;



}











/* Status dot */







.admin-dashboard-mobile .table .badge::before {



    content: "";







    display: inline-block;







    width: 7px;



    height: 7px;







    min-width: 7px;



    min-height: 7px;







    margin-right: 7px;







    border-radius: 50%;







    background: currentColor;



}











/* Pending */







.admin-dashboard-mobile .table .badge.pending {



    color: #95701F !important;



    background: #FAF3D7 !important;



    border: 1px solid #DFC56F !important;



}











/* Approved */







.admin-dashboard-mobile .table .badge.approved {



    color: #26734D !important;



    background: #EAF5ED !important;



    border: 1px solid #C6E2CF !important;



}











/* Rejected */







.admin-dashboard-mobile .table .badge.rejected {



    color: #A33A3A !important;



    background: #FDECEC !important;



    border: 1px solid #F2CACA !important;



}











/* Completed */







.admin-dashboard-mobile .table .badge.completed {



    color: #755719 !important;



    background: #F8F0D9 !important;



    border: 1px solid #DFC56F !important;



}











/* Cancelled */







.admin-dashboard-mobile .table .badge.cancelled {



    color: #665E55 !important;



    background: #F2EFEB !important;



    border: 1px solid #DDD6CE !important;



}











/* =========================================================



   STATUS / ACTION TABLE ALIGNMENT



\========================================================= */







.admin-dashboard-mobile .table td:nth-child(6),



.admin-dashboard-mobile .table td:nth-child(7) {



    vertical-align: middle !important;



}











/* =========================================================

   APPOINTMENT TABLE / ACTION LAYOUT

\========================================================= */



.admin-dashboard-mobile .table-wrap {

    width: 100% !important;

    overflow-x: auto !important;

    -webkit-overflow-scrolling: touch;

}



.admin-dashboard-mobile .table {

    width: 100% !important;

    min-width: 1120px !important;

    table-layout: auto !important;

}



.admin-dashboard-mobile .table th:nth-child(5),

.admin-dashboard-mobile .table td:nth-child(5) {

    min-width: 145px !important;

}



.admin-dashboard-mobile .table th:nth-child(6),

.admin-dashboard-mobile .table td:nth-child(6) {

    min-width: 118px !important;

    width: 118px !important;

    vertical-align: middle !important;

    white-space: nowrap !important;

}



.admin-dashboard-mobile .table th:nth-child(7),

.admin-dashboard-mobile .table td:nth-child(7) {

    min-width: 190px !important;

    width: 190px !important;

    vertical-align: middle !important;

    white-space: nowrap !important;

}



/* Override global .actions styling only for appointment actions. */

.admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions {

    display: inline-flex !important;

    flex-direction: row !important;

    flex-wrap: nowrap !important;

    align-items: center !important;

    justify-content: flex-start !important;

    gap: 8px !important;

    width: max-content !important;

    min-width: max-content !important;

    max-width: none !important;

    margin: 0 !important;

    padding: 0 !important;

}



.admin-dashboard-mobile .table td:nth-child(7)

form.appointment-actions > .btn.small {

    display: inline-flex !important;

    align-items: center !important;

    justify-content: center !important;

    flex: 0 0 auto !important;

    width: auto !important;

    min-width: 78px !important;

    max-width: none !important;

    height: 38px !important;

    min-height: 38px !important;

    margin: 0 !important;

    padding: 0 14px !important;

    border-radius: 10px !important;

    box-sizing: border-box !important;

    font-family: inherit !important;

    font-size: 12px !important;

    font-weight: 600 !important;

    line-height: 1 !important;

    text-align: center !important;

    white-space: nowrap !important;

    cursor: pointer;

    transition:

        background-color .18s ease,

        border-color .18s ease,

        color .18s ease,

        box-shadow .18s ease,

        transform .18s ease;

}



/* Approve / Complete */

.admin-dashboard-mobile .table td:nth-child(7)

form.appointment-actions > .btn.small:not(.danger) {

    color: #594217 !important;

    background: #FFFEFA !important;

    border: 1px solid #DFC56F !important;

    box-shadow: 0 2px 6px rgba(89, 66, 23, .06) !important;

}



.admin-dashboard-mobile .table td:nth-child(7)

form.appointment-actions > .btn.small:not(.danger):hover {

    color: #3E3015 !important;

    background: #FAF3D7 !important;

    border-color: #C9A646 !important;

    transform: translateY(-1px);

    box-shadow: 0 4px 10px rgba(89, 66, 23, .10) !important;

}



/* Reject */

.admin-dashboard-mobile .table td:nth-child(7)

form.appointment-actions > .btn.danger.small {

    color: #A84444 !important;

    background: #FDEEEE !important;

    border: 1px solid #F1CCCC !important;

    box-shadow: 0 2px 6px rgba(168, 68, 68, .05) !important;

}



.admin-dashboard-mobile .table td:nth-child(7)

form.appointment-actions > .btn.danger.small:hover {

    color: #913838 !important;

    background: #F9DEDE !important;

    border-color: #E6B5B5 !important;

    transform: translateY(-1px);

    box-shadow: 0 4px 10px rgba(168, 68, 68, .10) !important;

}



@media (max-width: 900px) {

    .admin-dashboard-mobile .table {

        min-width: 1120px !important;

    }



    .admin-dashboard-mobile .table th:nth-child(7),

    .admin-dashboard-mobile .table td:nth-child(7) {

        min-width: 180px !important;

        width: 180px !important;

    }



    .admin-dashboard-mobile .table td:nth-child(7)

    form.appointment-actions {

        display: inline-flex !important;

        flex-direction: row !important;

        flex-wrap: nowrap !important;

        gap: 7px !important;

    }



    .admin-dashboard-mobile .table td:nth-child(7)

    form.appointment-actions > .btn.small {

        min-width: 74px !important;

        height: 36px !important;

        min-height: 36px !important;

        padding: 0 12px !important;

        font-size: 11px !important;

    }

}





/* =========================================================



   REJECTION MODAL BACKDROP



\========================================================= */







.reject-backdrop {



    position: fixed !important;







    inset: 0 !important;







    z-index: 99999 !important;







    display: flex !important;







    align-items: center !important;



    justify-content: center !important;







    padding: 20px !important;







    background:



        rgba(59, 42, 31, .48) !important;







    backdrop-filter: blur(4px);



    -webkit-backdrop-filter: blur(4px);







    opacity: 0;



    visibility: hidden;







    pointer-events: none;







    box-sizing: border-box;







    transition:



        opacity .2s ease,



        visibility .2s ease;



}











/* Open modal */







.reject-backdrop.open {



    opacity: 1 !important;



    visibility: visible !important;







    pointer-events: auto !important;



}











/* =========================================================



   REJECTION MODAL BOX



\========================================================= */







.reject-modal {



    position: relative !important;







    width: min(520px, 100%) !important;







    max-height:



        calc(100vh - 40px);







    overflow-y: auto;







    margin: 0 !important;



    padding: 28px !important;







    background:



        #FFFEFA !important;







    border:



        1px solid



        #E7CF82 !important;







    border-radius:



        18px !important;







    box-shadow:



        0 25px 70px



            rgba(59, 42, 31, .25),



        0 8px 25px



            rgba(59, 42, 31, .12)



        !important;







    box-sizing:



        border-box !important;







    opacity: 0;







    transform:



        translateY(18px)



        scale(.97);







    transition:



        opacity .22s ease,



        transform .22s ease;



}











/* Modal animation */







.reject-backdrop.open



.reject-modal {







    opacity: 1;







    transform:



        translateY(0)



        scale(1);



}











/* =========================================================



   MODAL EYEBROW



\========================================================= */







.reject-modal .eyebrow {



    display: flex;







    align-items: center;







    gap: 8px;







    margin:



        0 0 8px !important;







    color:



        #95701F !important;







    font-size:



        11px !important;







    font-weight:



        700 !important;







    letter-spacing:



        .08em;







    text-transform:



        uppercase;



}











/* Gold decorative line */







.reject-modal



.eyebrow::before {







    content: "";







    display: block;







    width: 24px;



    height: 2px;







    border-radius:



        999px;







    background:



        #C9A646;



}











/* =========================================================



   MODAL TITLE



\========================================================= */







.reject-modal h2 {



    margin:



        0 0 8px !important;







    color:



        #3B2A1F !important;







    font-size:



        25px !important;







    font-weight:



        700 !important;







    line-height:



        1.25 !important;



}











/* Reference + person */







.reject-modal > .muted {



    margin:



        0 0 22px !important;







    color:



        #755719 !important;







    font-size:



        13px !important;







    line-height:



        1.5 !important;



}











/* =========================================================



   MODAL FORM



\========================================================= */







.reject-modal form {



    margin: 0 !important;



}







.reject-modal .field {



    display: block !important;







    margin: 0 !important;







    color:



        #3B2A1F !important;



}







.reject-modal .field b {



    display: block;







    margin-bottom:



        8px;







    color:



        #3B2A1F !important;







    font-size:



        13px !important;







    font-weight:



        700 !important;



}











/* =========================================================



   REJECTION TEXTAREA



\========================================================= */







.reject-modal textarea {



    display: block !important;







    width: 100% !important;



    max-width: 100% !important;







    min-height:



        125px !important;







    padding:



        13px 14px !important;







    color:



        #3B2A1F !important;







    background:



        #FFFDF8 !important;







    border:



        1px solid



        #DFC56F !important;







    border-radius:



        10px !important;







    outline:



        none !important;







    font-family:



        inherit !important;







    font-size:



        13px !important;







    line-height:



        1.6 !important;







    resize:



        vertical;







    box-sizing:



        border-box !important;







    transition:



        border-color .2s ease,



        box-shadow .2s ease,



        *background* .2s ease;



}







.reject-modal



textarea::placeholder {







    color:



        #A59787 !important;







    opacity: 1;



}







.reject-modal



textarea:focus {







    background:



        #FFFFFF !important;







    border-color:



        #C9A646 !important;







    box-shadow:



        0 0 0 3px



        rgba(201, 166, 70, .14)



        !important;



}











/* =========================================================



   MODAL HELP TEXT



\========================================================= */







.reject-modal



.reject-help {







    margin-top:



        8px !important;







    color:



        #756B61 !important;







    font-size:



        11px !important;







    line-height:



        1.5 !important;



}











/* =========================================================



   MODAL BUTTONS



\========================================================= */







.reject-modal



.actions {







    display: flex !important;







    align-items:



        center !important;







    justify-content:



        flex-end !important;







    gap:



        9px !important;







    margin-top:



        22px !important;







    padding:



        0 !important;



}











.reject-modal



.actions



.btn {







    display:



        inline-flex !important;







    align-items:



        center !important;







    justify-content:



        center !important;







    width:



        auto !important;







    min-width:



        90px !important;







    height:



        38px !important;







    min-height:



        38px !important;







    margin:



        0 !important;







    padding:



        0 15px !important;







    border-radius:



        9px !important;







    font-family:



        inherit !important;







    font-size:



        12px !important;







    font-weight:



        600 !important;







    line-height:



        1 !important;







    cursor:



        pointer;







    box-sizing:



        border-box !important;







    transition:



        *background* .18s ease,



        border-color .18s ease,



        color .18s ease,



        transform .18s ease,



        box-shadow .18s ease;



}











/* Cancel */







.reject-modal



.actions



.btn.light {







    color:



        #594217 !important;







    background:



        #FFFEFA !important;







    border:



        1px solid



        #DFC56F !important;







    box-shadow:



        none !important;



}







.reject-modal



.actions



.btn.light:hover {







    color:



        #3E3015 !important;







    background:



        #FAF3D7 !important;







    border-color:



        #C9A646 !important;



}











/* Confirm rejection */







.reject-modal



.actions



.btn.danger {







    min-width:



        135px !important;







    color:



        #FFFFFF !important;







    background:



        #B04A45 !important;







    border:



        1px solid



        #B04A45 !important;







    box-shadow:



        0 3px 8px



        rgba(176, 74, 69, .15)



        !important;



}







.reject-modal



.actions



.btn.danger:hover {







    background:



        #983D39 !important;







    border-color:



        #983D39 !important;







    transform:



        translateY(-1px);







    box-shadow:



        0 5px 12px



        rgba(176, 74, 69, .22)



        !important;



}











/* =========================================================



   MOBILE



\========================================================= */







@media (max-width: 600px) {







    .admin-dashboard-mobile



    .topbar



    .dashboard-heading {







        flex-basis:



            100%;



    }











    .admin-dashboard-mobile



    .dashboard-bible-verse {







        position:



            static;







        width:



            auto;







        max-width:



            100%;







        margin:



            3px 0 0;



    }











    .admin-dashboard-mobile



    .verse-quote,



    .admin-dashboard-mobile



    .verse-reference {







        font-size:



            14px;



    }











    /* Status badge */







    .admin-dashboard-mobile



    .table



    .badge {







        height:



            28px !important;







        min-height:



            28px !important;







        padding:



            0 10px !important;







        font-size:



            11px !important;



    }











    /* Modal */







    .reject-backdrop {



        padding:



            14px !important;



    }











    .reject-modal {



        width:



            100% !important;







        max-height:



            calc(100vh - 28px);







        padding:



            22px 18px !important;







        border-radius:



            15px !important;



    }











    .reject-modal h2 {



        font-size:



            21px !important;



    }











    .reject-modal



    > .muted {







        margin-bottom:



            18px !important;







        font-size:



            12px !important;



    }











    .reject-modal



    textarea {







        min-height:



            115px !important;







        font-size:



            12px !important;



    }











    .reject-modal



    .actions {







        gap:



            7px !important;







        margin-top:



            18px !important;



    }











    .reject-modal



    .actions



    .btn {







        height:



            36px !important;







        min-height:



            36px !important;







        padding:



            0 13px !important;







        font-size:



            11px !important;



    }











    .reject-modal



    .actions



    .btn.danger {







        min-width:



            125px !important;



    }



}









/* =========================================================
   FINAL TABLE FIT FIX
   Keeps all seven columns, including Actions, inside the card
   on desktop. Small screens keep horizontal scrolling.
========================================================= */
@media (min-width: 901px) {
    .admin-dashboard-mobile .table-wrap {
        width: 100% !important;
        max-width: 100% !important;
        overflow-x: hidden !important;
    }

    .admin-dashboard-mobile .table {
        width: 100% !important;
        min-width: 0 !important;
        table-layout: fixed !important;
    }

    .admin-dashboard-mobile .table th,
    .admin-dashboard-mobile .table td {
        min-width: 0 !important;
        width: auto !important;
        padding: 16px 11px !important;
        box-sizing: border-box !important;
        vertical-align: middle !important;
        overflow-wrap: anywhere;
    }

    .admin-dashboard-mobile .table th:nth-child(1),
    .admin-dashboard-mobile .table td:nth-child(1) { width: 25% !important; }
    .admin-dashboard-mobile .table th:nth-child(2),
    .admin-dashboard-mobile .table td:nth-child(2) { width: 15% !important; }
    .admin-dashboard-mobile .table th:nth-child(3),
    .admin-dashboard-mobile .table td:nth-child(3) { width: 13% !important; }
    .admin-dashboard-mobile .table th:nth-child(4),
    .admin-dashboard-mobile .table td:nth-child(4) { width: 12% !important; }
    .admin-dashboard-mobile .table th:nth-child(5),
    .admin-dashboard-mobile .table td:nth-child(5) { width: 14% !important; }
    .admin-dashboard-mobile .table th:nth-child(6),
    .admin-dashboard-mobile .table td:nth-child(6) { width: 10% !important; }
    .admin-dashboard-mobile .table th:nth-child(7),
    .admin-dashboard-mobile .table td:nth-child(7) { width: 11% !important; }

    .admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions {
        display: flex !important;
        flex-direction: column !important;
        flex-wrap: nowrap !important;
        align-items: stretch !important;
        gap: 6px !important;
        width: 100% !important;
        min-width: 0 !important;
        max-width: 100% !important;
    }

    .admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions > .btn.small,
    .admin-dashboard-mobile .table td:nth-child(7) .btn.small {
        width: 100% !important;
        min-width: 0 !important;
        max-width: 100% !important;
        height: auto !important;
        min-height: 34px !important;
        padding: 7px 8px !important;
        white-space: normal !important;
        line-height: 1.15 !important;
        font-size: 11px !important;
    }

    .admin-dashboard-mobile .table td:nth-child(2) .btn,
    .admin-dashboard-mobile .table td:nth-child(5) .btn {
        max-width: 100% !important;
        white-space: normal !important;
    }
}

@media (max-width: 900px) {
    .admin-dashboard-mobile .table-wrap {
        overflow-x: auto !important;
        -webkit-overflow-scrolling: touch;
    }
    .admin-dashboard-mobile .table {
        min-width: 980px !important;
    }
}

/* DELETE APPOINTMENT MODAL */
.delete-backdrop{position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(59,42,31,.48);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);opacity:0;visibility:hidden;pointer-events:none;transition:opacity .2s ease,visibility .2s ease;box-sizing:border-box}.delete-backdrop.open{opacity:1;visibility:visible;pointer-events:auto}.delete-modal{width:min(470px,100%);padding:28px;background:#FFFEFA;border:1px solid #E7CF82;border-radius:18px;box-shadow:0 25px 70px rgba(59,42,31,.25),0 8px 25px rgba(59,42,31,.12);box-sizing:border-box;transform:translateY(16px) scale(.98);transition:transform .2s ease}.delete-backdrop.open .delete-modal{transform:none}.delete-modal .eyebrow{margin:0 0 8px;color:#95701F;font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}.delete-modal h2{margin:0 0 8px;color:#3B2A1F;font-size:24px}.delete-context{margin:0 0 16px;color:#755719;font-size:13px}.delete-warning{margin:0;padding:13px 14px;color:#7C3D39;background:#FDF1F0;border:1px solid #F1CCCC;border-radius:10px;font-size:12px;line-height:1.55}.delete-modal .actions{display:flex!important;align-items:center!important;justify-content:flex-end!important;gap:9px!important;margin-top:22px!important;padding:0!important}.delete-modal .actions .btn{width:auto!important;min-width:100px!important;min-height:38px!important;margin:0!important}.delete-modal .actions .btn.danger{color:#fff!important;background:#B04A45!important;border:1px solid #B04A45!important}.admin-dashboard-mobile .table td:nth-child(7)>.delete-open{display:flex!important;width:100%!important;min-width:0!important;min-height:34px!important;margin-top:6px!important;align-items:center!important;justify-content:center!important;padding:7px 8px!important;font-size:11px!important;box-sizing:border-box!important}@media(max-width:600px){.delete-backdrop{padding:14px}.delete-modal{padding:22px 18px;border-radius:15px}.delete-modal h2{font-size:21px}}

.rejection-action-box{margin:16px 0;padding:14px;border:1px solid #E7CF82;border-radius:14px;background:#FFF9ED}.rejection-action-box>b{display:block;margin-bottom:10px;color:#3B2A1F}.rejection-option{display:flex;gap:10px;align-items:flex-start;padding:10px;border-radius:10px;cursor:pointer}.rejection-option:hover{background:#F6E8C8}.rejection-option input{margin-top:4px}.rejection-option span{display:block}.rejection-option strong{display:block;color:#3B2A1F}.rejection-option small{display:block;margin-top:3px;color:#755719;line-height:1.4}


/* =========================================================
   APPOINTMENTS — CLEAN LAYOUT / DESIGN ONLY
   No PHP logic, actions, fields, or appointment behavior changed.
========================================================= */
.admin-dashboard-mobile .card.table-wrap {
    padding: 24px !important;
    border: 1px solid #E7CF82 !important;
    border-radius: 20px !important;
    background: #FFFEFA !important;
    box-shadow: 0 10px 30px rgba(89, 66, 23, .07) !important;
}

/* Filter area */
.admin-dashboard-mobile .live-filter-bar {
    display: grid !important;
    grid-template-columns: minmax(280px, 2fr) minmax(150px, 1fr) minmax(150px, 1fr) auto auto !important;
    align-items: end !important;
    gap: 12px !important;
    width: 100% !important;
    margin: 0 0 18px !important;
    padding: 18px !important;
    border: 1px solid #E7CF82 !important;
    border-radius: 16px !important;
    background: #FFF9ED !important;
    box-sizing: border-box !important;
}
.admin-dashboard-mobile .live-filter-bar .field {
    display: flex !important;
    flex-direction: column !important;
    gap: 7px !important;
    min-width: 0 !important;
    margin: 0 !important;
    color: #3B2A1F !important;
    font-size: 13px !important;
    font-weight: 700 !important;
}
.admin-dashboard-mobile .live-filter-bar input,
.admin-dashboard-mobile .live-filter-bar select {
    width: 100% !important;
    height: 46px !important;
    min-height: 46px !important;
    margin: 0 !important;
    padding: 0 14px !important;
    color: #3B2A1F !important;
    background: #FFFEFA !important;
    border: 1px solid #E7CF82 !important;
    border-radius: 11px !important;
    box-shadow: none !important;
    box-sizing: border-box !important;
    font: inherit !important;
    font-weight: 500 !important;
    outline: none !important;
}
.admin-dashboard-mobile .live-filter-bar input:focus,
.admin-dashboard-mobile .live-filter-bar select:focus {
    border-color: #C9A646 !important;
    box-shadow: 0 0 0 3px rgba(201, 166, 70, .12) !important;
}
.admin-dashboard-mobile .live-filter-bar [data-live-clear] {
    height: 46px !important;
    min-height: 46px !important;
    min-width: 86px !important;
    margin: 0 !important;
    padding: 0 18px !important;
    border-radius: 11px !important;
    align-self: end !important;
}
.admin-dashboard-mobile .live-filter-meta {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    min-width: 68px !important;
    height: 46px !important;
    color: #755719 !important;
    font-size: 12px !important;
    white-space: nowrap !important;
}

/* Table shell */
.admin-dashboard-mobile .table-wrap > .table {
    border-collapse: separate !important;
    border-spacing: 0 !important;
    overflow: hidden !important;
    border: 1px solid #F0DFA5 !important;
    border-radius: 14px !important;
    background: #FFFEFA !important;
}
.admin-dashboard-mobile .table thead th {
    padding: 14px 12px !important;
    color: #755719 !important;
    background: #F6E8C8 !important;
    border-bottom: 1px solid #DFC56F !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    line-height: 1.25 !important;
    text-align: left !important;
    white-space: nowrap !important;
}
.admin-dashboard-mobile .table tbody td {
    padding: 18px 12px !important;
    border-bottom: 1px solid #F0DFA5 !important;
    color: #3B2A1F !important;
    line-height: 1.55 !important;
    vertical-align: middle !important;
}
.admin-dashboard-mobile .table tbody tr:last-child td {
    border-bottom: 0 !important;
}
.admin-dashboard-mobile .table tbody tr:hover td {
    background: #FFFCF4 !important;
}

/* Give important content a little more breathing room */
@media (min-width: 1101px) {
    .admin-dashboard-mobile .table th:nth-child(1),
    .admin-dashboard-mobile .table td:nth-child(1) { width: 22% !important; }
    .admin-dashboard-mobile .table th:nth-child(2),
    .admin-dashboard-mobile .table td:nth-child(2) { width: 14% !important; }
    .admin-dashboard-mobile .table th:nth-child(3),
    .admin-dashboard-mobile .table td:nth-child(3) { width: 13% !important; }
    .admin-dashboard-mobile .table th:nth-child(4),
    .admin-dashboard-mobile .table td:nth-child(4) { width: 10% !important; }
    .admin-dashboard-mobile .table th:nth-child(5),
    .admin-dashboard-mobile .table td:nth-child(5) { width: 13% !important; }
    .admin-dashboard-mobile .table th:nth-child(6),
    .admin-dashboard-mobile .table td:nth-child(6) { width: 11% !important; }
    .admin-dashboard-mobile .table th:nth-child(7),
    .admin-dashboard-mobile .table td:nth-child(7) { width: 17% !important; }
}

/* Service/payment detail buttons */
.admin-dashboard-mobile .table td:nth-child(2) .btn,
.admin-dashboard-mobile .table td:nth-child(5) .btn {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: auto !important;
    min-width: 96px !important;
    min-height: 36px !important;
    margin-top: 7px !important;
    padding: 7px 11px !important;
    border-radius: 10px !important;
    font-size: 11px !important;
    line-height: 1.25 !important;
}

/* Clean, compact action grid instead of one long vertical stack */
@media (min-width: 901px) {
    .admin-dashboard-mobile .table td:nth-child(7) {
        padding-left: 10px !important;
        padding-right: 10px !important;
    }
    .admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 7px !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 0 7px !important;
    }
    .admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions[style] {
        display: grid !important;
        margin: 0 0 7px !important;
    }
    .admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions > .btn.small,
    .admin-dashboard-mobile .table td:nth-child(7) > .btn.small {
        width: 100% !important;
        min-width: 0 !important;
        min-height: 35px !important;
        height: 35px !important;
        margin: 0 !important;
        padding: 0 8px !important;
        border-radius: 9px !important;
        font-size: 10.5px !important;
        line-height: 1 !important;
        white-space: nowrap !important;
    }
    .admin-dashboard-mobile .table td:nth-child(7) > .delete-open {
        display: flex !important;
        width: 100% !important;
        min-height: 35px !important;
        margin: 0 !important;
    }
}

/* Tablet: keep table usable without crushing columns */
@media (max-width: 1100px) and (min-width: 901px) {
    .admin-dashboard-mobile .card.table-wrap { padding: 18px !important; }
    .admin-dashboard-mobile .live-filter-bar {
        grid-template-columns: minmax(220px, 2fr) minmax(130px, 1fr) minmax(130px, 1fr) auto !important;
    }
    .admin-dashboard-mobile .live-filter-meta {
        grid-column: 1 / -1 !important;
        justify-content: flex-start !important;
        height: auto !important;
        min-height: 0 !important;
    }
}

/* Phones */
@media (max-width: 900px) {
    .admin-dashboard-mobile .card.table-wrap {
        padding: 14px !important;
        border-radius: 16px !important;
    }
    .admin-dashboard-mobile .live-filter-bar {
        grid-template-columns: 1fr 1fr !important;
        padding: 14px !important;
    }
    .admin-dashboard-mobile .live-search-field { grid-column: 1 / -1 !important; }
    .admin-dashboard-mobile .live-filter-bar [data-live-clear] { width: 100% !important; }
    .admin-dashboard-mobile .live-filter-meta {
        justify-content: flex-start !important;
        min-width: 0 !important;
    }
    .admin-dashboard-mobile .table {
        min-width: 1040px !important;
    }
}

@media (max-width: 520px) {
    .admin-dashboard-mobile .live-filter-bar {
        grid-template-columns: 1fr !important;
    }
    .admin-dashboard-mobile .live-search-field,
    .admin-dashboard-mobile .live-filter-meta {
        grid-column: auto !important;
    }
}


/* CLEAN ACTION STACK */
.admin-dashboard-mobile .table td:nth-child(7) { min-width:190px !important; width:190px !important; }
.admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions {
 display:grid !important; grid-template-columns:repeat(2,minmax(78px,1fr)) !important; gap:8px !important; width:100% !important; min-width:0 !important;
}
.admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions > .btn.small { width:100% !important; min-width:0 !important; margin:0 !important; }
.admin-dashboard-mobile .appointment-secondary-actions { display:grid !important; grid-template-columns:repeat(2,minmax(78px,1fr)); gap:8px; width:100%; margin-top:8px; }
.admin-dashboard-mobile .appointment-secondary-actions > .delete-open { grid-column:2; grid-row:1; width:100% !important; min-width:0 !important; height:38px !important; margin:0 !important; }
.admin-dashboard-mobile .appointment-message-form { grid-column:1 / -1; grid-row:2; width:100%; margin:0 !important; }
.admin-dashboard-mobile .appointment-message-btn { width:100% !important; min-width:0 !important; height:38px !important; margin:0 !important; }
.admin-dashboard-mobile .table td:nth-child(7) form.appointment-actions .reject-open { grid-column:1; }

/* =========================================================
   CLEAN APPOINTMENT ACTION BUTTON LAYOUT
   Row 1: Approve + Reschedule
   Row 2: Reject + Delete
   Row 3: Message
   ========================================================= */
.admin-dashboard-mobile .appointment-action-stack {
    width: 184px;
    max-width: 100%;
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 0 auto;
}

.admin-dashboard-mobile .appointment-actions-grid {
    display: grid !important;
    grid-template-columns: repeat(2, minmax(82px, 1fr)) !important;
    gap: 8px !important;
    width: 100% !important;
    margin: 0 !important;
}

.admin-dashboard-mobile .appointment-actions-grid > .btn,
.admin-dashboard-mobile .appointment-action-stack > .btn,
.admin-dashboard-mobile .appointment-message-btn {
    width: 100% !important;
    min-width: 0 !important;
    min-height: 38px !important;
    height: 38px !important;
    margin: 0 !important;
    padding: 7px 8px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    text-align: center !important;
    line-height: 1.15 !important;
    white-space: nowrap !important;
    box-sizing: border-box !important;
}

.admin-dashboard-mobile .appointment-message-form {
    width: 100% !important;
    margin: 0 !important;
}

.admin-dashboard-mobile .approved-actions-grid .delete-open {
    grid-column: 1 / -1;
}

@media (max-width: 760px) {
    .admin-dashboard-mobile .appointment-action-stack {
        width: 100%;
        min-width: 174px;
    }
}


/* =========================================================
   FINAL APPOINTMENT TABLE FIT + ACTIONS LAYOUT
   Fits the desktop content area without cutting off Actions.
   Row 1: Approve + Reschedule
   Row 2: Reject  + Delete
   Row 3: Message
   ========================================================= */
.admin-dashboard-mobile .table-wrap {
    width: 100% !important;
    max-width: 100% !important;
    overflow-x: auto !important;
    overflow-y: visible !important;
    -webkit-overflow-scrolling: touch;
}

.admin-dashboard-mobile .table {
    width: 100% !important;
    min-width: 980px !important;
    table-layout: fixed !important;
}

/* Balanced widths so every column fits, including Actions. */
.admin-dashboard-mobile .table th:nth-child(1),
.admin-dashboard-mobile .table td:nth-child(1) { width: 22% !important; }
.admin-dashboard-mobile .table th:nth-child(2),
.admin-dashboard-mobile .table td:nth-child(2) { width: 15% !important; }
.admin-dashboard-mobile .table th:nth-child(3),
.admin-dashboard-mobile .table td:nth-child(3) { width: 13% !important; }
.admin-dashboard-mobile .table th:nth-child(4),
.admin-dashboard-mobile .table td:nth-child(4) { width: 10% !important; }
.admin-dashboard-mobile .table th:nth-child(5),
.admin-dashboard-mobile .table td:nth-child(5) { width: 13% !important; min-width: 0 !important; }
.admin-dashboard-mobile .table th:nth-child(6),
.admin-dashboard-mobile .table td:nth-child(6) { width: 10% !important; min-width: 0 !important; }
.admin-dashboard-mobile .table th:nth-child(7),
.admin-dashboard-mobile .table td:nth-child(7) {
    width: 17% !important;
    min-width: 0 !important;
    max-width: none !important;
    padding-left: 8px !important;
    padding-right: 8px !important;
    vertical-align: middle !important;
    white-space: normal !important;
    box-sizing: border-box !important;
    overflow: hidden !important;
}

.admin-dashboard-mobile .appointment-action-stack {
    display: flex !important;
    flex-direction: column !important;
    gap: 7px !important;
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    box-sizing: border-box !important;
}

.admin-dashboard-mobile .appointment-actions-grid {
    display: grid !important;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) !important;
    gap: 6px !important;
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
    box-sizing: border-box !important;
}

/* csrf + hidden id are children 1 and 2; visible buttons begin at 3. */
.admin-dashboard-mobile .appointment-actions-grid > :nth-child(3) { grid-column: 1 !important; grid-row: 1 !important; }
.admin-dashboard-mobile .appointment-actions-grid > :nth-child(4) { grid-column: 2 !important; grid-row: 1 !important; }
.admin-dashboard-mobile .appointment-actions-grid > :nth-child(5) { grid-column: 1 !important; grid-row: 2 !important; }
.admin-dashboard-mobile .appointment-actions-grid > :nth-child(6) { grid-column: 2 !important; grid-row: 2 !important; }

.admin-dashboard-mobile .appointment-actions-grid > .btn,
.admin-dashboard-mobile .appointment-action-stack > .btn,
.admin-dashboard-mobile .appointment-message-btn {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    height: 36px !important;
    min-height: 36px !important;
    margin: 0 !important;
    padding: 0 5px !important;
    border-radius: 10px !important;
    box-sizing: border-box !important;
    font-family: inherit !important;
    font-size: 10px !important;
    font-weight: 600 !important;
    line-height: 1 !important;
    text-align: center !important;
    white-space: nowrap !important;
    overflow: hidden !important;
}

.admin-dashboard-mobile .appointment-message-form {
    display: block !important;
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    margin: 0 !important;
    padding: 0 !important;
}

.admin-dashboard-mobile .appointment-message-btn { width: 100% !important; }

/* Approved rows remain contained inside the same Actions width. */
.admin-dashboard-mobile .approved-actions-grid > :nth-child(3) { grid-column: 1 !important; grid-row: 1 !important; }
.admin-dashboard-mobile .approved-actions-grid > :nth-child(4) { grid-column: 2 !important; grid-row: 1 !important; }
.admin-dashboard-mobile .approved-actions-grid > :nth-child(5) { grid-column: 1 / -1 !important; grid-row: 2 !important; }

/* Keep cell content from forcing the table wider than intended. */
.admin-dashboard-mobile .table td {
    overflow-wrap: anywhere;
}

@media (max-width: 1100px) {
    .admin-dashboard-mobile .table {
        min-width: 940px !important;
    }

    .admin-dashboard-mobile .appointment-actions-grid {
        gap: 5px !important;
    }

    .admin-dashboard-mobile .appointment-actions-grid > .btn,
    .admin-dashboard-mobile .appointment-message-btn {
        height: 34px !important;
        min-height: 34px !important;
        padding: 0 4px !important;
        font-size: 9px !important;
    }
}


/* FINAL DESKTOP FIT — layout/design only */
@media (min-width: 1101px) {
  .admin-dashboard-mobile .table-wrap { width:100% !important; max-width:100% !important; overflow-x:hidden !important; box-sizing:border-box !important; }
  .admin-dashboard-mobile .table { width:100% !important; min-width:0 !important; max-width:100% !important; table-layout:fixed !important; }
  .admin-dashboard-mobile .table th:nth-child(1), .admin-dashboard-mobile .table td:nth-child(1) { width:21% !important; }
  .admin-dashboard-mobile .table th:nth-child(2), .admin-dashboard-mobile .table td:nth-child(2) { width:13% !important; }
  .admin-dashboard-mobile .table th:nth-child(3), .admin-dashboard-mobile .table td:nth-child(3) { width:13% !important; }
  .admin-dashboard-mobile .table th:nth-child(4), .admin-dashboard-mobile .table td:nth-child(4) { width:10% !important; }
  .admin-dashboard-mobile .table th:nth-child(5), .admin-dashboard-mobile .table td:nth-child(5) { width:13% !important; }
  .admin-dashboard-mobile .table th:nth-child(6), .admin-dashboard-mobile .table td:nth-child(6) { width:10% !important; }
  .admin-dashboard-mobile .table th:nth-child(7), .admin-dashboard-mobile .table td:nth-child(7) { width:20% !important; min-width:0 !important; padding-left:7px !important; padding-right:7px !important; overflow:visible !important; }
  .admin-dashboard-mobile .appointment-action-stack, .admin-dashboard-mobile .appointment-actions-grid, .admin-dashboard-mobile .appointment-message-form { width:100% !important; min-width:0 !important; max-width:100% !important; box-sizing:border-box !important; }
  .admin-dashboard-mobile .appointment-actions-grid { display:grid !important; grid-template-columns:repeat(2,minmax(0,1fr)) !important; gap:7px !important; }
  .admin-dashboard-mobile .appointment-actions-grid > .btn, .admin-dashboard-mobile .appointment-message-btn { width:100% !important; min-width:0 !important; max-width:100% !important; height:36px !important; min-height:36px !important; padding:0 4px !important; font-size:9.5px !important; white-space:nowrap !important; overflow:visible !important; box-sizing:border-box !important; }
}

/* =========================================================
   SERVICES / RESOURCES SWITCH
========================================================= */
.appointment-type-tabs{
    display:inline-flex;
    align-items:center;
    gap:4px;
    margin:0 0 18px;
    padding:4px;
    background:#FAF3D7;
    border:1px solid #E7CF82;
    border-radius:999px;
}
.appointment-type-tab{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    min-height:40px;
    padding:0 18px;
    border-radius:999px;
    color:#594217;
    text-decoration:none;
    font-size:13px;
    font-weight:700;
    transition:background .18s ease,color .18s ease,box-shadow .18s ease;
}
.appointment-type-tab:hover{background:#F0DFA5;}
.appointment-type-tab.is-active{
    color:#FFFEFA;
    background:#3B2A1F;
    box-shadow:0 2px 7px rgba(59,42,31,.18);
}
.appointment-type-count{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-width:23px;
    height:23px;
    padding:0 7px;
    border-radius:999px;
    background:rgba(255,255,255,.2);
    font-size:11px;
}
.appointment-type-tab:not(.is-active) .appointment-type-count{
    color:#755719;
    background:#FFF9ED;
}
@media(max-width:600px){
    .appointment-type-tabs{display:flex;width:100%;}
    .appointment-type-tab{flex:1;padding:0 12px;}
}


</style>

<style>
/* =========================================================
   APPOINTMENT ACTIONS — AUTO ORGANIZED
   Buttons wrap automatically instead of overlapping.
========================================================= */
.appointments-table th:last-child,
.appointments-table td:last-child {
    min-width: 235px;
    width: 235px;
    vertical-align: middle;
}

.appointment-actions {
    display: flex !important;
    flex-wrap: wrap !important;
    align-items: center;
    justify-content: flex-start;
    gap: 8px !important;
    width: 100%;
    min-width: 0;
}

.appointment-actions > form,
.appointment-actions > a,
.appointment-actions > button {
    flex: 1 1 calc(50% - 4px);
    width: auto !important;
    min-width: 92px;
    max-width: none;
    margin: 0 !important;
}

.appointment-actions > form {
    display: flex;
}

.appointment-actions > form > button {
    width: 100% !important;
    margin: 0 !important;
}

.appointment-actions .btn,
.appointment-actions button,
.appointment-actions a {
    box-sizing: border-box;
    min-height: 38px;
    padding: 8px 10px;
    white-space: nowrap;
    text-align: center;
    align-items: center;
    justify-content: center;
}

/* Message uses a clean full row after the paired action buttons. */
.appointment-actions .message-btn,
.appointment-actions a[href*="messages"] {
    flex-basis: 100%;
    width: 100% !important;
}

/*
 * On approved rows the natural wrapping becomes:
 * Reschedule | Delete
 * Complete   | (next available slot)
 * Message on its own row.
 *
 * If more/less buttons exist, flex-wrap automatically reorganizes them.
 */
@media (max-width: 1250px) {
    .appointments-table th:last-child,
    .appointments-table td:last-child {
        min-width: 220px;
        width: 220px;
    }
}

@media (max-width: 760px) {
    .appointments-table th:last-child,
    .appointments-table td:last-child {
        min-width: 200px;
        width: 200px;
    }

    .appointment-actions > form,
    .appointment-actions > a,
    .appointment-actions > button {
        flex: 1 1 100%;
    }
}
</style>









<style>
/* Preferred visual order without changing any PHP action logic. */
.appointment-actions .action-reschedule { order: 10; }
.appointment-actions .action-delete     { order: 20; }
.appointment-actions .action-complete   { order: 30; }
.appointment-actions .action-approve    { order: 10; }
.appointment-actions .action-reject     { order: 20; }
.appointment-actions .message-btn,
.appointment-actions .action-message    { order: 100; }
</style>


<style>
/* FINAL APPROVED-APPOINTMENT ACTION LAYOUT
   Pending/resubmitted rows are intentionally left unchanged. */
.admin-dashboard-mobile .approved-actions-grid {
    display: grid !important;
    grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    gap: 8px !important;
    width: 100% !important;
}

/* Delete first, Reschedule second */
.admin-dashboard-mobile .approved-actions-grid .delete-open {
    grid-column: 1 !important;
    grid-row: 1 !important;
    width: 100% !important;
    margin: 0 !important;
}

.admin-dashboard-mobile .approved-actions-grid .reschedule-open {
    grid-column: 2 !important;
    grid-row: 1 !important;
    width: 100% !important;
    margin: 0 !important;
}

/* Complete gets its own clean full-width row */
.admin-dashboard-mobile .approved-actions-grid .action-complete {
    grid-column: 1 / -1 !important;
    grid-row: 2 !important;
    width: 100% !important;
    margin: 0 !important;
}

/* Message remains below the approved action grid */
.admin-dashboard-mobile .approved-actions-grid + .appointment-message-form {
    width: 100% !important;
    margin-top: 8px !important;
}

.admin-dashboard-mobile .approved-actions-grid + .appointment-message-form .appointment-message-btn {
    width: 100% !important;
    margin: 0 !important;
}

/* Small screens: keep the same organized structure without overlap. */
@media (max-width: 520px) {
    .admin-dashboard-mobile .approved-actions-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    }
}
</style>

</head>











<body



    data-live-role="admin"



    data-live-page="dashboard"



    class="admin-dashboard-mobile"



>











<div class="shell">











<?php include 'includes/sidebar.php'; ?>











<main class="main">











<!-- =====================================================



     HEADER



\===================================================== -->







<header class="topbar">







    <div class="dashboard-heading">







        <div class="eyebrow">



            Management



        </div>







        <h1>



            Appointments



        </h1>











        <div class="dashboard-bible-verse">







            <span



                class="verse-ornament"



                aria-hidden="true"



            >



                ✦



            </span>







            <span class="verse-quote">



                “Let all things be done decently and in order.”



            </span>







            <span class="verse-reference">



                — 1 Corinthians 14:40



            </span>







        </div>







    </div>











    <div



        style="



            display:flex;



            gap:10px;



            align-items:center;



            flex-wrap:wrap;



        "



    >







        <a



            class="btn light"



            href="admin-dashboard.php"



        >



            ← Back to dashboard



        </a>







    </div>







</header>











<!-- =====================================================



     FLASH MESSAGES



\===================================================== -->







<?php if ($m = flash('success')): ?>







    <div class="notice">



        <?=e($m)?>



    </div>







<?php endif; ?>











<?php if ($m = flash('error')): ?>







    <div class="notice error">



        <?=e($m)?>



    </div>







<?php endif; ?>















<!-- =====================================================



     APPOINTMENTS TABLE



\===================================================== -->







<section

    class="card table-wrap"

    data-live-scope

>

<nav class="appointment-type-tabs" aria-label="Appointment type">
    <a
        class="appointment-type-tab <?= !$isResources ? 'is-active' : '' ?>"
        href="appointments.php?view=services"
        <?= !$isResources ? 'aria-current="page"' : '' ?>
    >
        Services
        <span class="appointment-type-count"><?= $countServices ?></span>
    </a>

    <a
        class="appointment-type-tab <?= $isResources ? 'is-active' : '' ?>"
        href="appointments.php?view=resources"
        <?= $isResources ? 'aria-current="page"' : '' ?>
    >
        Resources
        <span class="appointment-type-count"><?= $countResources ?></span>
    </a>
</nav>











<!-- FILTERS -->







<div class="live-filter-bar">







    <label



        class="field live-search-field"



    >







        Search







        <input



            class="search"



            type="search"



            data-live-search



            placeholder="<?= $isResources
                ? 'Search reference, parishioner, resource, celebration...'
                : 'Search reference, parishioner, service...' ?>" 



        >







    </label>











    <label class="field">







        Status







        <select



            data-live-filter="status"



        >







            <option value="">



                All statuses



            </option>







            <?php



            foreach (



                [



                    'pending',



                    'approved',



                    'rejected',



                    'completed',



                    'cancelled'



                ] as $x



            ):



            ?>







                <option value="<?=$x?>">



                    <?=ucfirst($x)?>



                </option>







            <?php endforeach; ?>







        </select>







    </label>











    <label class="field">







        Payment







        <select



            data-live-filter="payment"



        >







            <option value="">



                All payments



            </option>







            <option value="cash">



                Cash



            </option>







            <option value="online">



                Online



            </option>







        </select>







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















<!-- TABLE -->







<table class="appointments-table table">







<thead>







<tr>







    <th>



        Reference / Person



    </th>







    <th>



        <?= $isResources ? 'Resource' : 'Service' ?>



    </th>







    <th>



        Schedule



    </th>







    <th>



        <?= $isResources ? 'Celebration' : 'Resource' ?>



    </th>







    <th>



        Payment



    </th>







    <th>



        Status



    </th>







    <th>



        Actions



    </th>







</tr>







</thead>











<tbody data-live-list>











<tr



    data-live-empty



    class="live-empty"



    hidden



>







    <td colspan="7">



        No appointments match your search or filters.



    </td>







</tr>















<?php foreach ($rows as $a): ?>











<tr



    data-live-item
    data-appointment-type="<?= $isResources ? 'resource' : 'service' ?>"







    data-status="<?= e(strtolower(trim((string)($a['status'] ?? '')))) ?>"







    data-payment="<?= e(strtolower(trim((string)($a['payment_method'] ?? 'cash')))) ?>"







    data-search="



        <?=e(strtolower(



            $a['reference_no'] . ' ' .



            $a['person'] . ' ' .



            $a['email'] . ' ' .



            ($a['service_name'] ?? '') . ' ' .



            ($a['resource_name'] ?? '') . ' ' .



            ($a['celebration_type'] ?? '') . ' ' .



            $a['appointment_date']



        ))?>



    "



>











<!-- REFERENCE / PERSON -->







<td>







    <b>



        <?=e($a['reference_no'])?>



    </b>







    <br>







    <?=e($a['person'])?>











    <?php



    if (



        $a['status'] === 'rejected' &&



        $a['admin_note']



    ):



    ?>







        <div class="reason-preview">







            <b>



                Reason:



            </b>







            <?=e($a['admin_note'])?>







        </div>







    <?php endif; ?>







</td>















<!-- SERVICE / RESOURCE -->

<td>
    <?php if ($isResources): ?>
        <b><?= e((string)($a['resource_name'] ?? 'Resource')) ?></b>
        <br>
        <small class="muted">Resource booking</small>
    <?php else: ?>
        <?= e((string)($a['service_name'] ?? '—')) ?>

        <?php
        $serviceKey = strtolower(trim((string)($a['service_name'] ?? '')));
        $serviceDetailsPages = [
            'wedding'        => 'wedding-details.php',
            'baptism'        => 'baptism-details.php',
            'mass intention' => 'mass-intention-details.php',
            'funeral'        => 'funeral-details.php',
            'blessing'       => 'blessing-details.php',
        ];
        $detailsFile = $serviceDetailsPages[$serviceKey] ?? 'appointment-details.php';
        $detailsLabel = trim((string)($a['service_name'] ?? '')) !== ''
            ? trim((string)$a['service_name']) . ' details'
            : 'View details';
        ?>

        <br>
        <a
            class="btn light small"
            href="<?= e($detailsFile) ?>?id=<?= (int)$a['id'] ?>"
        >
            <?= e($detailsLabel) ?>
        </a>
    <?php endif; ?>
</td>



<!-- SCHEDULE -->







<td>







    <?=date(



        'M j, Y',



        strtotime($a['appointment_date'])



    )?>







    <br>







    <?=date(



        'g:i A',



        strtotime($a['start_time'])



    )?>







    –







    <?=date(



        'g:i A',



        strtotime($a['end_time'])



    )?>







</td>















<!-- RESOURCE / CELEBRATION -->

<td>
    <?php if ($isResources): ?>
        <?= e(trim((string)($a['celebration_type'] ?? '')) !== ''
            ? (string)$a['celebration_type']
            : '—') ?>
    <?php else: ?>
        <?= e((string)($a['resource_name'] ?? '—')) ?>
    <?php endif; ?>
</td>



<!-- PAYMENT -->







<td>







    <?php if ($isResources && isset($a['booking_amount'])): ?>
        <b>₱<?= number_format((float)$a['booking_amount'], 2) ?></b>
        <br>
    <?php endif; ?>

    <b>







        <?=ucfirst(



            e(



                $a['payment_method']



                ?? 'cash'



            )



        )?>







    </b>







    <br>











    <small class="muted">







        <?=e(



            $a['payment_status']



            ?? 'not_required'



        )?>







    </small>











    <?php if (!empty($a['receipt_path'])): ?>







        <br>







        <a



            class="btn light small"



            target="_blank"



            href="receipt.php?id=<?=$a['id']?>"



        >



            View receipt



        </a>







    <?php endif; ?>











    <?php



    if (



        ($a['payment_method'] ?? '') === 'online' &&



        ($a['payment_status'] ?? '') === 'pending'



    ):



    ?>







        <form



            method="post"



            style="margin-top:6px"



        >







            <?=csrf_field()?>
            <input type="hidden" name="view" value="<?= e($view) ?>">







            <input



                type="hidden"



                name="id"



                value="<?=$a['id']?>"



            >







            <button



                class="btn small"



                name="action"



                value="verify_payment"



            >



                Verify payment



            </button>







        </form>







    <?php endif; ?>







</td>















<!-- STATUS -->







<td>







    <span



        class="badge <?=e($a['status'])?>"



    >



        <?=e($a['status'])?>



    </span>







</td>















<!-- ACTIONS -->







<td>











<?php if (in_array($a['status'], ['pending','resubmitted'], true)): ?>

<div class="appointment-action-stack">
    <form method="post" class="appointment-actions-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">

        <button type="submit" class="action-approve btn small" name="action" value="approve">
            Approve
        </button>

        <button type="button" class="btn light small reschedule-open"
            data-id="<?= (int)$a['id'] ?>"
            data-ref="<?= e((string)$a['reference_no']) ?>"
            data-person="<?= e((string)$a['person']) ?>"
            data-date="<?= e((string)$a['appointment_date']) ?>"
            data-start="<?= e(substr((string)$a['start_time'], 0, 5)) ?>"
            data-end="<?= e(substr((string)$a['end_time'], 0, 5)) ?>">
            Reschedule
        </button>

        <button type="button" class="btn danger small reject-open"
            data-id="<?= (int)$a['id'] ?>"
            data-ref="<?= e((string)$a['reference_no']) ?>"
            data-person="<?= e((string)$a['person']) ?>">
            Reject
        </button>

        <button type="button" class="btn danger small delete-open"
            data-id="<?= (int)$a['id'] ?>"
            data-ref="<?= e((string)$a['reference_no']) ?>"
            data-person="<?= e((string)$a['person']) ?>">
            Delete
        </button>
    </form>

    <form method="post" class="appointment-message-form">
        <?= csrf_field() ?>
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
        <button type="submit" class="action-message btn light small appointment-message-btn"
            name="action" value="open_message">
            Message
        </button>
    </form>
</div>

<?php elseif ($a['status'] === 'approved'): ?>

<div class="appointment-action-stack">
    <form method="post" class="appointment-actions-grid approved-actions-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">

        <button type="button" class="btn light small reschedule-open"
            data-id="<?= (int)$a['id'] ?>"
            data-ref="<?= e((string)$a['reference_no']) ?>"
            data-person="<?= e((string)$a['person']) ?>"
            data-date="<?= e((string)$a['appointment_date']) ?>"
            data-start="<?= e(substr((string)$a['start_time'], 0, 5)) ?>"
            data-end="<?= e(substr((string)$a['end_time'], 0, 5)) ?>">
            Reschedule
        </button>

        <button type="submit" class="action-complete btn small" name="action" value="complete">
            Complete
        </button>

        <button type="button" class="btn danger small delete-open"
            data-id="<?= (int)$a['id'] ?>"
            data-ref="<?= e((string)$a['reference_no']) ?>"
            data-person="<?= e((string)$a['person']) ?>">
            Delete
        </button>
    </form>

    <form method="post" class="appointment-message-form">
        <?= csrf_field() ?>
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
        <button type="submit" class="action-message btn light small appointment-message-btn"
            name="action" value="open_message">
            Message
        </button>
    </form>
</div>

<?php else: ?>

<div class="appointment-action-stack">
    <button type="button" class="action-delete btn danger small delete-open"
        data-id="<?= (int)$a['id'] ?>"
        data-ref="<?= e((string)$a['reference_no']) ?>"
        data-person="<?= e((string)$a['person']) ?>">
        Delete
    </button>

    <form method="post" class="appointment-message-form">
        <?= csrf_field() ?>
        <input type="hidden" name="view" value="<?= e($view) ?>">
        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
        <button type="submit" class="action-message btn light small appointment-message-btn"
            name="action" value="open_message">
            Message
        </button>
    </form>
</div>

<?php endif; ?>

</td>











</tr>











<?php endforeach; ?>











</tbody>







</table>











</section>











</main>







</div>















<!-- =====================================================



     REJECT APPOINTMENT FLOATING MODAL



\===================================================== -->







<div



    class="reject-backdrop"



    id="rejectBackdrop"



    aria-hidden="true"



>











<div



    class="reject-modal"



    role="dialog"



    aria-modal="true"



    aria-labelledby="rejectTitle"



>











<!-- MODAL HEADER -->







<div class="eyebrow">



    Appointment decision



</div>











<h2 id="rejectTitle">



    Reject appointment



</h2>











<p



    class="muted"



    id="rejectContext"



></p>















<!-- REJECTION FORM -->







<form



    method="post"



    id="rejectForm"



>







    <?=csrf_field()?>
            <input type="hidden" name="view" value="<?= e($view) ?>">











    <input



        type="hidden"



        name="id"



        id="rejectId"



    >











    <input



        type="hidden"



        name="action"



        value="reject"



    >











    <label class="field">







        <b>



            Reason for rejection



        </b>











        <textarea



            name="admin_note"



            id="rejectReason"



            required



            maxlength="1000"



            placeholder="Explain why this appointment cannot be approved, and when possible, tell the parishioner what they should do next."



        ></textarea>







    </label>











    <div class="rejection-action-box">
        <b>What can the parishioner do?</b>
        <label class="rejection-option"><input type="radio" name="rejection_action" value="comply" required> <span><strong>Comply / Correct Information</strong><small>Return the same appointment to the parishioner so they can correct or complete the requested information.</small></span></label>
        <label class="rejection-option"><input type="radio" name="rejection_action" value="reschedule" required> <span><strong>Resubmit / Select Another Schedule</strong><small>Ask the parishioner to choose another available schedule and resubmit the same reference.</small></span></label>
        <label class="rejection-option"><input type="radio" name="rejection_action" value="final" required checked> <span><strong>Final Rejection</strong><small>Close the request. The parishioner can view the reason but cannot resubmit this appointment.</small></span></label>
    </div>

    <div class="reject-help">







        The reason and selected next action will be visible to the parishioner

        in Appointment Details and their status timeline.







    </div>















    <!-- MODAL BUTTONS -->







    <div class="actions">











        <button



            type="button"



            class="btn light"



            id="rejectCancel"



        >



            Cancel



        </button>











        <button



            type="submit"



            class="action-reject btn danger"



        >



            Confirm rejection



        </button>











    </div>











</form>











</div>







</div>















<!-- DELETE APPOINTMENT CONFIRMATION MODAL -->
<div class="delete-backdrop" id="deleteBackdrop" aria-hidden="true">
  <div class="delete-modal" role="dialog" aria-modal="true" aria-labelledby="deleteTitle">
    <div class="eyebrow">Appointment management</div><h2 id="deleteTitle">Delete appointment?</h2>
    <p class="delete-context" id="deleteContext"></p>
    <p class="delete-warning">This will permanently remove this appointment and its related booking details. This action cannot be undone.</p>
    <form method="post" id="deleteForm"><?=csrf_field()?>
            <input type="hidden" name="view" value="<?= e($view) ?>">
      <input type="hidden" name="id" id="deleteId"><input type="hidden" name="action" value="delete">
      <div class="actions"><button type="button" class="action-delete btn light" id="deleteCancel">Cancel</button><button type="submit" class="btn danger">Delete appointment</button></div>
    </form>
  </div>
</div>

<!-- =====================================================



     JAVASCRIPT



\===================================================== -->







<script src="../assets/js/script.js"></script>

<script>
/* DELETE APPOINTMENT MODAL */
(() => {
    const backdrop = document.getElementById('deleteBackdrop');
    const deleteId = document.getElementById('deleteId');
    const context = document.getElementById('deleteContext');
    const cancel = document.getElementById('deleteCancel');

    if (!backdrop || !deleteId || !context || !cancel) return;

    function closeDeleteModal() {
        backdrop.classList.remove('open');
        backdrop.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        deleteId.value = '';
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('.delete-open');
        if (!button) return;

        event.preventDefault();
        deleteId.value = button.dataset.id || '';

        const ref = button.dataset.ref || 'Appointment';
        const person = button.dataset.person || '';
        context.textContent = person ? `${ref} • ${person}` : ref;

        backdrop.classList.add('open');
        backdrop.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    });

    cancel.addEventListener('click', closeDeleteModal);

    backdrop.addEventListener('click', (event) => {
        if (event.target === backdrop) closeDeleteModal();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && backdrop.classList.contains('open')) {
            closeDeleteModal();
        }
    });
})();
</script>







<script src="../assets/js/live-updates.js"></script>











<script>







/* =========================================================



   REJECTION MODAL



\========================================================= */







const rejectBackdrop =



    document.getElementById(



        'rejectBackdrop'



    );







const rejectId =



    document.getElementById(



        'rejectId'



    );







const rejectReason =



    document.getElementById(



        'rejectReason'



    );







const rejectContext =



    document.getElementById(



        'rejectContext'



    );







const rejectCancel =



    document.getElementById(



        'rejectCancel'



    );











/*



\|--------------------------------------------------------------------------



\| OPEN MODAL



\|--------------------------------------------------------------------------



*/







document



    .querySelectorAll('.reject-open')



    .forEach(button => {







        button.addEventListener(



            'click',



            () => {







                rejectId.value =



                    button.dataset.id;







                rejectContext.textContent =



                    button.dataset.ref +



                    ' • ' +



                    button.dataset.person;







                rejectReason.value = '';
                const finalChoice = document.querySelector('#rejectForm input[name="rejection_action"][value="final"]');
                if (finalChoice) finalChoice.checked = true;







                rejectBackdrop



                    .classList



                    .add('open');







                rejectBackdrop



                    .setAttribute(



                        'aria-hidden',



                        'false'



                    );







                /*



                 * Prevent page behind modal



                 * from scrolling.



                 */







                document.body.style.overflow =



                    'hidden';











                setTimeout(



                    () => {



                        rejectReason.focus();



                    },



                    100



                );



            }



        );







    });















/*



\|--------------------------------------------------------------------------



\| CLOSE MODAL



\|--------------------------------------------------------------------------



*/







function closeRejectModal() {







    rejectBackdrop



        .classList



        .remove('open');







    rejectBackdrop



        .setAttribute(



            'aria-hidden',



            'true'



        );







    document.body.style.overflow = '';







}















/*



\|--------------------------------------------------------------------------



\| CANCEL BUTTON



\|--------------------------------------------------------------------------



*/







rejectCancel.addEventListener(



    'click',



    closeRejectModal



);















/*



\|--------------------------------------------------------------------------



\| CLICK OUTSIDE MODAL



\|--------------------------------------------------------------------------



*/







rejectBackdrop.addEventListener(



    'click',



    event => {







        if (



            event.target ===



            rejectBackdrop



        ) {







            closeRejectModal();



        }







    }



);















/*



\|--------------------------------------------------------------------------



\| ESCAPE KEY



\|--------------------------------------------------------------------------



*/







document.addEventListener(



    'keydown',



    event => {







        if (



            event.key === 'Escape' &&



            rejectBackdrop



                .classList



                .contains('open')



        ) {







            closeRejectModal();



        }







    }



);











</script>












<!-- ADMIN RESCHEDULE MODAL -->
<div class="reject-backdrop" id="rescheduleBackdrop" aria-hidden="true">
  <div class="reject-modal" role="dialog" aria-modal="true" aria-labelledby="rescheduleTitle">
    <div class="eyebrow">Schedule management</div>
    <h2 id="rescheduleTitle">Reschedule appointment</h2>
    <p class="muted" id="rescheduleContext"></p>
    <form method="post" id="rescheduleForm">
      <?=csrf_field()?>
            <input type="hidden" name="view" value="<?= e($view) ?>">
      <input type="hidden" name="id" id="rescheduleId">
      <input type="hidden" name="action" value="admin_reschedule">
      <div class="notice"><b>Current schedule</b><br><span id="rescheduleCurrent"></span></div>
      <label class="field"><b>Reason for rescheduling *</b><textarea name="reschedule_reason" required maxlength="1000" placeholder="Explain why the parish office needs to change this schedule."></textarea></label>
      <div class="form-grid" style="margin-top:14px">
        <label class="field full"><b>New date *</b><input type="date" name="appointment_date" id="rescheduleDate" required></label>
        <label class="field"><b>New start time *</b><input type="time" name="start_time" id="rescheduleStart" required></label>
        <label class="field"><b>New end time *</b><input type="time" name="end_time" id="rescheduleEnd" required></label>
      </div>
      <div class="reject-help">The new schedule is checked for conflicts. The parishioner will be asked to accept it or request another schedule.</div>
      <div class="actions" style="margin-top:16px"><button type="button" class="action-reschedule btn light" id="rescheduleCancel">Cancel</button><button type="submit" class="btn">Confirm reschedule</button></div>
    </form>
  </div>
</div>
<script>
(function(){
 const modal=document.getElementById('rescheduleBackdrop'); if(!modal)return;
 const id=document.getElementById('rescheduleId'), ctx=document.getElementById('rescheduleContext'), cur=document.getElementById('rescheduleCurrent');
 const date=document.getElementById('rescheduleDate'), start=document.getElementById('rescheduleStart'), end=document.getElementById('rescheduleEnd');
 function close(){modal.classList.remove('open');modal.setAttribute('aria-hidden','true');document.body.classList.remove('modal-open');}
 document.querySelectorAll('.reschedule-open').forEach(b=>b.addEventListener('click',()=>{id.value=b.dataset.id;ctx.textContent=b.dataset.ref+' — '+b.dataset.person;cur.textContent=b.dataset.date+' · '+b.dataset.start+'–'+b.dataset.end;date.value=b.dataset.date;start.value=b.dataset.start;end.value=b.dataset.end;modal.classList.add('open');modal.setAttribute('aria-hidden','false');document.body.classList.add('modal-open');}));
 document.getElementById('rescheduleCancel').addEventListener('click',close); modal.addEventListener('click',e=>{if(e.target===modal)close();});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&modal.classList.contains('open'))close();});
})();

</script>
</body>
</html>