<?php
declare(strict_types=1);
require '../config/db.php';
require '../config/auth.php';
require_role('parishioner', 'login.php');
require '../config/certificate-requests.php';

ensure_certificate_requests($pdo);

/* Extra certificate fields (Baptismal + Permit) */
foreach ([
    'birth_place'   => "VARCHAR(245) NULL",
    'residence'     => "VARCHAR(245) NULL",
    'baptism_date'  => "DATE NULL",
    'sponsor_names' => "TEXT NULL",
    'baptism_place' => "VARCHAR(245) NULL",

    /* Permit fields ("Permit valid until" is stored in event_date) */
    'permit_date_issued'     => "DATE NULL",
    'permit_parish'          => "VARCHAR(245) NULL",
    'permit_parish_address'  => "VARCHAR(245) NULL",
    'permit_reverend_father' => "VARCHAR(245) NULL",
    'permit_name'            => "VARCHAR(245) NULL",
    'permit_for'             => "VARCHAR(500) NULL",
    'permit_parish_priest'   => "VARCHAR(245) NULL"
] as $column => $definition) {
    $check = $pdo->query("SHOW COLUMNS FROM certificate_requests LIKE " . $pdo->quote($column));
    if (!$check->fetch(PDO::FETCH_ASSOC)) {
        $pdo->exec("ALTER TABLE certificate_requests ADD COLUMN `$column` $definition");
    }
}

$u = current_user();
$errors = [];

/* ==========================================================
   PAYMENT SETTINGS
   ========================================================== */

$gcash = $pdo->query(
    'SELECT gcash_account_name, gcash_number, gcash_qr_path
     FROM payment_settings
     WHERE id = 1'
)->fetch(PDO::FETCH_ASSOC) ?: [];

$onlineEnabled = !empty($gcash['gcash_account_name']) &&
    !empty($gcash['gcash_number']) &&
    !empty($gcash['gcash_qr_path']);


/* ==========================================================
   CERTIFICATE OPTIONS
   ========================================================== */

$categories = [
    'baptism'      => 'Baptismal Certificate',
    'confirmation' => 'Confirmation Certificate',
    'marriage'     => 'Marriage Certificate / Contract',
    'funeral'      => 'Death / Funeral Certificate',
    'permit'       => 'Parish Permit'
];

$purposes = [
    'Marriage purposes',
    'School / Academic Enrollment',
    'Godparent / Sponsor Eligibility',
    'First Communion / Confirmation Requirement',
    'Personal Record / Legal File',
    'Parish Event / Activity Permit',
    'Other'
];

$relationships = [
    'Self',
    'Parent',
    'Child',
    'Spouse',
    'Authorized Representative'
];


/* ==========================================================
   PROCESS REQUEST
   ========================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $v = fn($key) => trim((string)($_POST[$key] ?? ''));

    $category     = $v('category');
    $purpose      = $v('purpose');
    $copies       = (int)$v('copies');
    $relationship = $v('relationship');
    $fulfillment  = $v('fulfillment');
    $payment      = $v('payment_method');
    $isPermit     = $category === 'permit';

    // Baptismal / Confirmation sponsors are submitted as sponsor_names[].
    $sponsorNames = array_values(array_filter(
        array_map(
            static fn($name) => trim((string)$name),
            (array)($_POST['sponsor_names'] ?? [])
        ),
        static fn($name) => $name !== ''
    ));
    $sponsorNamesText = implode(', ', $sponsorNames);


    /* REQUIRED FIELDS
       A permit has no person first/last name, so those are only
       required for the other certificates. */

    $requiredFields = [
        'requester_name'  => 'Requester name',
        'requester_phone' => 'Phone',
        'requester_email' => 'Email'
    ];

    if (!$isPermit) {
        $requiredFields = [
            'person_first' => 'First name',
            'person_last'  => 'Last name'
        ] + $requiredFields;
    }

    foreach ($requiredFields as $key => $label) {
        if ($v($key) === '') {
            $errors[] = $label . ' is required.';
        }
    }


    if (!isset($categories[$category])) {
        $errors[] = 'Choose a certificate type.';
    }

    if (!in_array($purpose, $purposes, true)) {
        $errors[] = 'Choose a valid request purpose.';
    }

    if ($copies < 1 || $copies > 5) {
        $errors[] = 'Choose 1 to 5 copies.';
    }

    if (!in_array($relationship, $relationships, true)) {
        $errors[] = 'Choose a valid relationship.';
    }

    if (!preg_match('/^09\d{9}$/', $v('requester_phone'))) {
        $errors[] = 'Enter an 11-digit Philippine mobile number beginning with 09.';
    }

    if (!filter_var($v('requester_email'), FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }

    if ($fulfillment !== 'pickup') {
        $errors[] = 'Choose parish office pickup.';
    }


    /* ======================================================
       COURIER VALIDATION
       ====================================================== */

    if ($fulfillment === 'courier') {

        foreach ([
            'delivery_province' => 'Province',
            'delivery_city'     => 'City / municipality',
            'delivery_barangay' => 'Barangay',
            'delivery_street'   => 'House / street'
        ] as $key => $label) {
            if ($v($key) === '') {
                $errors[] = 'Delivery ' . $label . ' is required.';
            }
        }

        if (!preg_match('/^[0-9]{4}$/', $v('delivery_zip'))) {
            $errors[] = 'Enter a valid 4-digit delivery ZIP code.';
        }

        if (mb_strlen($v('delivery_street')) > 245) {
            $errors[] = 'Delivery street address is too long.';
        }
    }


    /* ======================================================
       PAYMENT
       ====================================================== */

    if (!in_array($payment, ['cash', 'online'], true)) {
        $errors[] = 'Choose a payment method.';
    }

    if ($payment === 'online' && !$onlineEnabled) {
        $errors[] = 'GCash payment is not configured. Choose cash.';
    }


    /* ======================================================
       RECORD DATE
       (For a permit this is the "Permit valid until" date,
        i.e. the date the event will happen.)
       ====================================================== */

    $eventDate = $isPermit ? $v('permit_valid_until') : $v('event_date');

    if (
        $eventDate !== ''
        && (
            !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)
            || !checkdate(
                (int)substr($eventDate, 5, 2),
                (int)substr($eventDate, 8, 2),
                (int)substr($eventDate, 0, 4)
            )
        )
    ) {
        $errors[] = 'Enter a valid record date.';
    }


    /* ======================================================
       SACRAMENT YEAR
       ====================================================== */

    $year = $v('sacrament_year');

    if (
        $year !== ''
        && (
            !ctype_digit($year)
            || (int)$year < 1800
            || (int)$year > (int)date('Y')
        )
    ) {
        $errors[] = 'Enter a valid sacrament year.';
    }

    if ($eventDate === '' && $year === '' && !$isPermit) {
        $errors[] = 'Provide the exact record date or approximate sacrament year.';
    }


    /* ======================================================
       BAPTISMAL CERTIFICATE DETAILS
       ====================================================== */

    if ($category === 'baptism') {
        foreach ([
            'birth_place'        => 'Place of birth',
            'residence'          => 'Residence',
            'baptism_date'       => 'Date of baptism',
            'father_name'        => "Father's full legal name",
            'mother_maiden_name' => "Mother's full maiden name"
        ] as $key => $label) {
            if ($v($key) === '') {
                $errors[] = $label . ' is required for a Baptismal Certificate.';
            }
        }

        if (!$sponsorNames) {
            $errors[] = 'Add at least one sponsor for a Baptismal Certificate.';
        }

        foreach ($sponsorNames as $sponsorName) {
            if (mb_strlen($sponsorName) > 245) {
                $errors[] = 'Each sponsor name must be 245 characters or fewer.';
                break;
            }
        }

        $baptismDate = $v('baptism_date');
        if ($baptismDate !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $baptismDate)
            || !checkdate((int)substr($baptismDate, 5, 2), (int)substr($baptismDate, 8, 2), (int)substr($baptismDate, 0, 4)))) {
            $errors[] = 'Enter a valid baptism date.';
        }
    }


    /* ======================================================
       CONFIRMATION CERTIFICATE DETAILS
       ====================================================== */

    if ($category === 'confirmation') {
        foreach ([
            'father_name'               => "Father's name",
            'mother_maiden_name'        => "Mother's name",
            'baptism_place'             => 'Where baptized',
            'confirmation_baptism_date' => 'Date baptized',
            'event_date'                => 'Date confirmed'
        ] as $key => $label) {
            if ($v($key) === '') {
                $errors[] = $label . ' is required for a Confirmation Certificate.';
            }
        }

        $confirmationBaptismDate = $v('confirmation_baptism_date');
        if ($confirmationBaptismDate !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $confirmationBaptismDate)
            || !checkdate((int)substr($confirmationBaptismDate, 5, 2), (int)substr($confirmationBaptismDate, 8, 2), (int)substr($confirmationBaptismDate, 0, 4)))) {
            $errors[] = 'Enter a valid baptism date.';
        }

        if (!$sponsorNames) {
            $errors[] = 'Sponsor name is required for a Confirmation Certificate.';
        }
    }


    /* ======================================================
       PERMIT DETAILS
       ====================================================== */

    if ($isPermit) {

        $validDate = static fn(string $d): bool =>
            (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
            && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

        foreach ([
            'permit_date_issued'     => 'Date issued',
            'permit_parish'          => 'Parish',
            'permit_parish_address'  => 'Parish address',
            'permit_reverend_father' => "Reverend Father's name",
            'permit_name'            => 'Permitted name, group, or company',
            'permit_for'             => 'Permit for',
            'permit_valid_until'     => 'Permit valid until',
            'permit_parish_priest'   => 'Parish Priest'
        ] as $key => $label) {
            if ($v($key) === '') {
                $errors[] = $label . ' is required for a Permit.';
            }
        }

        $issued = $v('permit_date_issued');
        $until  = $v('permit_valid_until');

        if ($issued !== '' && !$validDate($issued)) {
            $errors[] = 'Enter a valid date issued.';
        }

        if ($until !== '' && !$validDate($until)) {
            $errors[] = 'Enter a valid permit valid-until date.';
        }

        if (
            $issued !== '' && $until !== ''
            && $validDate($issued) && $validDate($until)
            && $until < $issued
        ) {
            $errors[] = 'Permit valid-until date cannot be earlier than the date issued.';
        }

        if (mb_strlen($v('permit_for')) > 500) {
            $errors[] = 'Permit purpose is too long (500 characters maximum).';
        }
    }


    /* ======================================================
       ID DOCUMENTS
       ====================================================== */

    $ids = $_FILES['id_document'] ?? [];
    $idErrors = $ids['error'] ?? [];

    if (
        !is_array($idErrors)
        || !count($idErrors)
        || $idErrors[0] === UPLOAD_ERR_NO_FILE
    ) {
        $errors[] = 'Upload at least one requester government-issued ID.';
    } else {
        foreach ($idErrors as $err) {
            if ($err !== UPLOAD_ERR_OK) {
                $errors[] = 'An ID upload failed. Check the server upload limits and try again.';
            }
        }
    }


    /* AUTHORIZED REPRESENTATIVE */

    if ($relationship === 'Authorized Representative') {

        foreach ([
            'authorization_document' => 'signed authorization letter',
            'owner_id_document'      => 'record owner’s government-issued ID'
        ] as $key => $label) {
            if (($_FILES[$key]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $errors[] = 'Upload the ' . $label . '.';
            }
        }
    }


    /* PAYMENT RECEIPT */

    if (
        $payment === 'online'
        && ($_FILES['payment_receipt']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    ) {
        $errors[] = 'Upload the GCash receipt.';
    }


    /* FIELD LENGTH */

    foreach ([
        'person_first',
        'person_middle',
        'person_last',
        'requester_name',
        'father_name',
        'mother_maiden_name',
        'baptism_place',
        'old_registry_ref',
        'permit_parish',
        'permit_parish_address',
        'permit_reverend_father',
        'permit_name',
        'permit_parish_priest'
    ] as $key) {
        if (mb_strlen($v($key)) > 245) {
            $errors[] = 'A name or record reference is too long.';
        }
    }


    /* ======================================================
       SAVE REQUEST
       ====================================================== */

    if (!$errors) {

        $uploaded = [];
        $idPaths = [];

        try {

            foreach ($ids['error'] as $i => $err) {

                $one = [
                    'name'     => $ids['name'][$i],
                    'type'     => $ids['type'][$i],
                    'tmp_name' => $ids['tmp_name'][$i],
                    'error'    => $err,
                    'size'     => $ids['size'][$i]
                ];

                $idPaths[] = cert_request_upload($one, 'id');
            }

            $uploaded['id_document'] = $idPaths[0];

            foreach ([
                'authorization_document' => 'authorization',
                'owner_id_document'      => 'owner-id',
                'payment_receipt'        => 'receipt'
            ] as $key => $prefix) {

                if (($_FILES[$key]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $uploaded[$key] = cert_request_upload($_FILES[$key], $prefix);
                }
            }


            /* DELIVERY ADDRESS */

            $deliveryAddress =
                $fulfillment === 'courier'
                ? implode(', ', array_filter([
                    $v('delivery_street'),
                    $v('delivery_barangay'),
                    $v('delivery_city'),
                    $v('delivery_province'),
                    'ZIP ' . $v('delivery_zip')
                ]))
                : '';


            /* REFERENCE NUMBER */

            $ref = 'CR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));


            /* INSERT */

            $data = [
                'reference_no'       => $ref,
                'user_id'            => $u['id'],
                'category'           => $category,
                'purpose'            => $purpose,
                'copies'             => $copies,

                // For permits, the permitted name is shown in the history list
                'person_first'       => $isPermit ? $v('permit_name') : $v('person_first'),
                'person_middle'      => $isPermit ? '' : $v('person_middle'),
                'person_last'        => $isPermit ? '' : $v('person_last'),

                'event_date'         => $eventDate ?: null,
                'sacrament_year'     => $year !== '' ? (int)$year : null,
                'father_name'        => $v('father_name'),
                'mother_maiden_name' => $v('mother_maiden_name'),
                'old_registry_ref'   => $v('old_registry_ref'),
                'birth_place'        => $v('birth_place'),
                'residence'          => $v('residence'),
                'baptism_date'       => ($category === 'confirmation'
                                            ? $v('confirmation_baptism_date')
                                            : $v('baptism_date')) ?: null,
                'baptism_place'      => $v('baptism_place'),
                'sponsor_names'      => $sponsorNamesText,

                'permit_date_issued'     => $isPermit ? ($v('permit_date_issued') ?: null) : null,
                'permit_parish'          => $isPermit ? $v('permit_parish') : null,
                'permit_parish_address'  => $isPermit ? $v('permit_parish_address') : null,
                'permit_reverend_father' => $isPermit ? $v('permit_reverend_father') : null,
                'permit_name'            => $isPermit ? $v('permit_name') : null,
                'permit_for'             => $isPermit ? $v('permit_for') : null,
                'permit_parish_priest'   => $isPermit ? $v('permit_parish_priest') : null,

                'requester_name'     => $v('requester_name'),
                'requester_phone'    => $v('requester_phone'),
                'requester_email'    => $v('requester_email'),
                'relationship'       => $relationship,
                'id_path'            => $uploaded['id_document'],
                'authorization_path' => $uploaded['authorization_document'] ?? null,
                'owner_id_path'      => $uploaded['owner_id_document'] ?? null,
                'fulfillment'        => $fulfillment,
                'delivery_address'   => $deliveryAddress,
                'delivery_landmark'  => $v('delivery_landmark'),
                'payment_method'     => $payment,
                'receipt_path'       => $uploaded['payment_receipt'] ?? null,
                'payment_status'     => $payment === 'online' ? 'awaiting_verification' : 'not_required'
            ];

            $pdo->prepare(
                'INSERT INTO certificate_requests(`'
                . implode('`,`', array_keys($data))
                . '`) VALUES ('
                . implode(',', array_fill(0, count($data), '?'))
                . ')'
            )->execute(array_values($data));


            /* EXTRA IDS */

            $requestId = (int)$pdo->lastInsertId();

            $addId = $pdo->prepare(
                'INSERT INTO certificate_request_ids(request_id, file_path) VALUES (?,?)'
            );

            foreach ($idPaths as $idPath) {
                $addId->execute([$requestId, $idPath]);
            }

            log_activity($pdo, (int)$u['id'], 'Certificate request submitted', $ref);

            flash('certificate_success', $ref);

            redirect('certificate-request.php');

        } catch (Throwable $ex) {

            foreach (array_unique(array_merge(array_values($uploaded), $idPaths)) as $path) {
                @unlink(__DIR__ . '/../' . $path);
            }

            $errors[] = 'Unable to save the request. Please check your uploads and try again.';
        }
    }
}


/* ==========================================================
   REQUEST HISTORY
   ========================================================== */

$rows = $pdo->prepare(
    'SELECT *
     FROM certificate_requests
     WHERE user_id = ?
     ORDER BY id DESC
     LIMIT 50'
);

$rows->execute([$u['id']]);

$rows = $rows->fetchAll();

?>

<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width,initial-scale=1">

<title>Certificate Request</title>

<link rel="stylesheet" href="../assets/css/style.css">

<link rel="stylesheet" href="../assets/css/certificate-request.css?v=20261014-gold-cards">


<style>

/* ==========================================================
   CERTIFICATE CARDS - SMART PARISH GOLD THEME
   ========================================================== */

.cr-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px 22px;
    width: 100%;
    margin: 0 0 28px;
}

.cr-grid .cr-tile {
    appearance: none;
    -webkit-appearance: none;
    position: relative;
    width: 100%;
    min-width: 0;
    min-height: 145px;
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 20px;
    padding: 30px 24px;
    margin: 0;
    background: linear-gradient(135deg, #FFFEFA 0%, #FFF9ED 100%);
    border: 1px solid rgba(212, 175, 55, .36);
    border-radius: 20px;
    box-shadow: 0 10px 28px rgba(59, 42, 31, .07), inset 0 1px 0 rgba(255, 255, 255, .85);
    color: #3B2A1F;
    text-align: left;
    font: inherit;
    cursor: pointer;
    overflow: hidden;
    isolation: isolate;
    transition: transform .25s ease, box-shadow .25s ease, border-color .25s ease, background .25s ease;
}

/* GOLD LIGHT EFFECT */
.cr-grid .cr-tile::before {
    content: "";
    position: absolute;
    inset: 0;
    z-index: -1;
    background: linear-gradient(120deg, rgba(212, 175, 55, .05), transparent 45%, rgba(231, 207, 130, .10));
    pointer-events: none;
}

/* SMALL GOLD ACCENT */
.cr-grid .cr-tile::after {
    content: "";
    position: absolute;
    top: 0;
    left: 26px;
    right: 26px;
    height: 2px;
    opacity: 0;
    background: linear-gradient(90deg, transparent, #D4AF37, transparent);
    transition: opacity .25s ease;
}

.cr-grid .cr-tile:hover {
    transform: translateY(-4px);
    border-color: #D4AF37;
    background: linear-gradient(135deg, #FFFEFA 0%, #FFF5D8 100%);
    box-shadow: 0 17px 36px rgba(181, 139, 42, .16), 0 5px 12px rgba(59, 42, 31, .06);
}

.cr-grid .cr-tile:hover::after { opacity: 1; }

.cr-grid .cr-tile:active { transform: translateY(-1px); }

.cr-grid .cr-tile:focus-visible {
    outline: 3px solid rgba(212, 175, 55, .25);
    outline-offset: 3px;
}

/* GOLD ICON BOX */
.cr-grid .cr-symbol {
    position: relative;
    flex: 0 0 80px;
    width: 80px;
    height: 80px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0;
    padding: 0;
    border: 1px solid rgba(212, 175, 55, .35);
    border-radius: 16px;
    background: linear-gradient(145deg, #F6E8C8 0%, #E7CF82 100%);
    color: #755719;
    font-size: 28px;
    line-height: 1;
    box-shadow: 0 6px 16px rgba(181, 139, 42, .14), inset 0 1px 0 rgba(255, 255, 255, .65);
    transition: transform .25s ease, background .25s ease, color .25s ease, box-shadow .25s ease;
}

.cr-grid .cr-tile:hover .cr-symbol {
    transform: scale(1.055);
    background: linear-gradient(145deg, #E7CF82 0%, #D4AF37 100%);
    color: #3B2A1F;
    box-shadow: 0 9px 22px rgba(181, 139, 42, .24);
}

/* TEXT AREA */
.cr-grid .cr-tile-content {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    gap: 8px;
    margin: 0;
    padding: 0;
}

/* TITLE */
.cr-grid .cr-tile-content strong {
    display: block;
    width: 100%;
    margin: 0;
    padding: 0;
    color: #3B2A1F;
    font-family: "EB Garamond", Georgia, "Times New Roman", serif;
    font-size: clamp(22px, 2vw, 29px);
    font-weight: 700;
    line-height: 1.12;
    letter-spacing: -.3px;
    transition: color .25s ease;
}

.cr-grid .cr-tile:hover .cr-tile-content strong { color: #755719; }

/* DESCRIPTION */
.cr-grid .cr-tile-content small {
    display: block;
    width: 100%;
    margin: 0;
    padding: 0;
    color: #755F4D;
    font-family: "EB Garamond", Georgia, "Times New Roman", serif;
    font-size: 15px;
    font-weight: 400;
    line-height: 1.4;
}

/* ARROW */
.cr-grid .cr-tile-content small span {
    display: inline-block;
    margin-left: 3px;
    color: #B58B2A;
    font-weight: 600;
    transition: transform .25s ease, color .25s ease;
}

.cr-grid .cr-tile:hover .cr-tile-content small span {
    transform: translateX(5px);
    color: #95701F;
}

/* TABLET */
@media (max-width: 1000px) {
    .cr-grid { gap: 16px; }
    .cr-grid .cr-tile { min-height: 130px; padding: 24px 20px; gap: 17px; }
    .cr-grid .cr-symbol { flex-basis: 70px; width: 70px; height: 70px; font-size: 24px; }
    .cr-grid .cr-tile-content strong { font-size: 23px; }
    .cr-grid .cr-tile-content small { font-size: 14px; }
}

/* MOBILE */
@media (max-width: 760px) {
    .cr-grid { grid-template-columns: 1fr; gap: 13px; margin-bottom: 22px; }
    .cr-grid .cr-tile { min-height: 108px; padding: 17px; gap: 15px; border-radius: 17px; }
    .cr-grid .cr-symbol { flex: 0 0 64px; width: 64px; height: 64px; border-radius: 14px; font-size: 22px; }
    .cr-grid .cr-tile-content { gap: 5px; }
    .cr-grid .cr-tile-content strong { font-size: 21px; line-height: 1.12; }
    .cr-grid .cr-tile-content small { font-size: 13px; line-height: 1.35; }
}

/* SMALL PHONES */
@media (max-width: 420px) {
    .cr-grid .cr-tile { min-height: 96px; padding: 14px; gap: 13px; }
    .cr-grid .cr-symbol { flex: 0 0 56px; width: 56px; height: 56px; border-radius: 12px; font-size: 20px; }
    .cr-grid .cr-tile-content strong { font-size: 19px; }
    .cr-grid .cr-tile-content small { font-size: 12.5px; }
}


/* Baptismal sponsor repeater */
.cr-sponsors-field {
    grid-column: 1 / -1;
    min-width: 0;
    width: 100%;
    margin-top: 2px;
}

.cr-sponsors-heading {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    flex-wrap: wrap;
    gap: 10px 12px;
    margin-bottom: 8px;
    color: #3B2A1F;
}

.cr-add-sponsor {
    appearance: none;
    border: 1px solid #D4AF37;
    border-radius: 10px;
    background: #FFFEFA;
    color: #755719;
    padding: 8px 11px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    white-space: nowrap;
}

.cr-add-sponsor:hover { background: #F6E8C8; }

.cr-sponsor-list { display: grid; gap: 8px; width: 100%; }

.cr-sponsor-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 44px;
    gap: 10px;
    width: 100%;
    align-items: center;
}

.cr-sponsor-row input { width: 100%; min-width: 0; }

.cr-remove-sponsor {
    width: 42px;
    height: 42px;
    border: 1px solid rgba(212, 175, 55, .5);
    border-radius: 10px;
    background: #FFF9ED;
    color: #755719;
    font-size: 22px;
    line-height: 1;
    cursor: pointer;
}

.cr-remove-sponsor:hover { background: #F6E8C8; }

.cr-sponsors-field > small { display: block; margin-top: 7px; }

@media (max-width: 760px) {
    .cr-sponsors-heading { align-items: center; flex-direction: row; }
    .cr-add-sponsor { width: auto; }
}

</style>

</head>


<body>

<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">

<?php
$eyebrow = 'PARISH RECORDS';
$pageTitle = 'Certificates';
include 'includes/header.php';
?>

<div class="cr-page">


<!-- ==========================================================
     SUCCESS
     ========================================================== -->

<?php if ($certificateReference = flash('certificate_success')): ?>

<div
    class="submission-success-overlay"
    data-submission-success
    role="dialog"
    aria-modal="true"
    aria-labelledby="certificateSuccessTitle"
>

    <div class="submission-success-card">

        <div class="submission-success-icon" aria-hidden="true">
            <span>✓</span>
        </div>

        <div class="eyebrow">Request received</div>

        <h2 id="certificateSuccessTitle">
            Certificate request submitted successfully.
        </h2>

        <p>
            Your certificate request has been sent to the
            parish office for record checking and review.
            You can track its status in your request history.
        </p>

        <div class="submission-reference">
            <span>Reference number</span>
            <strong><?= e($certificateReference) ?></strong>
        </div>

        <button type="button" class="btn submission-success-btn" data-submission-success-close>
            Okay
        </button>

    </div>

</div>

<?php endif; ?>


<!-- ==========================================================
     CATEGORY-SPECIFIC FIELD SWITCHING
     ========================================================== -->

<script>
document.addEventListener('DOMContentLoaded', function () {
    const hiddenCategory = document.getElementById('cr-category');
    const baptismWrap = document.querySelector('[data-baptism-fields]');
    const confirmationWrap = document.querySelector('[data-confirmation-fields]');
    const dateLabel = document.querySelector('[data-default-record-date]');

    if (!hiddenCategory || !baptismWrap || !confirmationWrap || !dateLabel) return;

    const standardWrap = document.querySelector('[data-standard-record]');
    const permitWrap = document.querySelector('[data-permit-fields]');

    const birthPlace = baptismWrap.querySelector('[name="birth_place"]');
    const residence = baptismWrap.querySelector('[name="residence"]');
    const baptismDate = baptismWrap.querySelector('[name="baptism_date"]');
    const confirmationBaptismPlace = confirmationWrap.querySelector('[name="baptism_place"]');
    const confirmationBaptismDate = confirmationWrap.querySelector('[name="confirmation_baptism_date"]');
    const confirmationSponsor = confirmationWrap.querySelector('input[name="sponsor_names[]"]');
    const fatherName = document.querySelector('[name="father_name"]');
    const motherName = document.querySelector('[name="mother_maiden_name"]');
    const sponsorList = document.getElementById('cr-sponsor-list');
    const addSponsorButton = document.getElementById('cr-add-sponsor');
    const eventDate = dateLabel.querySelector('[name="event_date"]');

    function syncBaptismFields() {
        const isPermit = hiddenCategory.value === 'permit';
        const isBaptism = hiddenCategory.value === 'baptism';
        const isConfirmation = hiddenCategory.value === 'confirmation';

        /* Permit uses its own field group; the standard record
           fields are disabled (not validated, not submitted). */
        if (standardWrap && permitWrap) {
            standardWrap.hidden = isPermit;
            permitWrap.hidden = !isPermit;

            standardWrap.querySelectorAll('input, select, textarea').forEach(function (el) {
                el.disabled = isPermit;
            });

            permitWrap.querySelectorAll('input, select, textarea').forEach(function (el) {
                el.disabled = !isPermit;
                el.required = isPermit;
            });
        }

        baptismWrap.hidden = !isBaptism;
        confirmationWrap.hidden = !isConfirmation;

        // The same event_date field means DOB for Baptism and Date Confirmed for Confirmation.
        const labelTextNode = Array.from(dateLabel.childNodes).find(
            node => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== ''
        );
        if (labelTextNode) {
            labelTextNode.textContent = isBaptism
                ? '\nDate of birth *\n'
                : (isConfirmation ? '\nDate confirmed *\n' : '\nRecord date\n');
        }

        if (eventDate) eventDate.required = !isPermit && (isBaptism || isConfirmation);
        [birthPlace, residence, baptismDate].forEach(function (el) {
            if (el) el.required = isBaptism;
        });
        [fatherName, motherName].forEach(function (el) {
            if (el) el.required = isBaptism || isConfirmation;
        });
        if (confirmationBaptismPlace) confirmationBaptismPlace.required = isConfirmation;
        if (confirmationBaptismDate) confirmationBaptismDate.required = isConfirmation;
        if (confirmationSponsor) confirmationSponsor.required = isConfirmation;

        const sponsorInputs = baptismWrap.querySelectorAll('input[name="sponsor_names[]"]');
        sponsorInputs.forEach(function (input, index) {
            input.required = isBaptism && index === 0;
        });
    }

    function addSponsorRow() {
        if (!sponsorList) return;

        const row = document.createElement('div');
        row.className = 'cr-sponsor-row';
        row.innerHTML = `
            <input
                name="sponsor_names[]"
                type="text"
                maxlength="245"
                placeholder="Sponsor full name"
                autocomplete="off"
            >
            <button type="button" class="cr-remove-sponsor" aria-label="Remove sponsor">×</button>
        `;
        sponsorList.appendChild(row);
        syncBaptismFields();
        row.querySelector('input').focus();
    }

    if (addSponsorButton) {
        addSponsorButton.addEventListener('click', addSponsorRow);
    }

    if (sponsorList) {
        sponsorList.addEventListener('click', function (event) {
            const removeButton = event.target.closest('.cr-remove-sponsor');
            if (!removeButton) return;

            const rows = sponsorList.querySelectorAll('.cr-sponsor-row');
            if (rows.length === 1) {
                const input = rows[0].querySelector('input');
                if (input) input.value = '';
                return;
            }

            removeButton.closest('.cr-sponsor-row').remove();
            syncBaptismFields();
        });
    }

    document.querySelectorAll('[data-category]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            window.setTimeout(syncBaptismFields, 0);
        });
    });

    hiddenCategory.addEventListener('change', syncBaptismFields);
    syncBaptismFields();
});
</script>


<!-- ==========================================================
     ERRORS
     ========================================================== -->

<?php if ($errors): ?>

<div class="cr-error" role="alert">

    <strong>Please correct the following:</strong>

    <ul>
    <?php foreach ($errors as $error): ?>
        <li><?= e($error) ?></li>
    <?php endforeach; ?>
    </ul>

</div>

<?php endif; ?>


<!-- ==========================================================
     GOLD CERTIFICATE CARDS
     ========================================================== -->

<div class="cr-grid">

<?php foreach ($categories as $key => $title): ?>

    <button class="cr-tile" type="button" data-category="<?= e($key) ?>">

        <span class="cr-symbol" aria-hidden="true">✦</span>

        <span class="cr-tile-content">

            <strong><?= e($title) ?></strong>

            <small>
                <?= $key === 'permit'
                    ? 'Request a parish permit'
                    : 'Request a copy of this parish record' ?>
                <span aria-hidden="true">→</span>
            </small>

        </span>

    </button>

<?php endforeach; ?>

</div>


<!-- ==========================================================
     REQUEST HISTORY
     ========================================================== -->

<section class="card cr-history" id="certificate-history">

    <div class="cr-history-heading">

        <div>
            <div class="page-kicker">REQUEST HISTORY</div>
            <h2>My certificate requests</h2>
        </div>

        <span class="cr-count">
            <?= count($rows) ?>
            <?= count($rows) === 1 ? 'request' : 'requests' ?>
        </span>

    </div>

    <?php if (!$rows): ?>
        <p class="muted">
            No requests submitted yet.
            Select a certificate above to begin.
        </p>
    <?php endif; ?>

    <div class="cr-history-filters">

        <label class="cr-history-search-label">

            <span>Search request history</span>

            <span class="cr-search-input-wrap">

                <svg viewBox="0 0 24 24" width="19" height="19" aria-hidden="true">
                    <circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/>
                    <path d="m16 16 5 5" fill="none" stroke="currentColor" stroke-width="2"/>
                </svg>

                <input
                    id="cr-history-search"
                    type="search"
                    placeholder="Search name, certificate or reference number"
                    autocomplete="off"
                >

            </span>

        </label>

        <label class="cr-filter-field">

            <span>Filter by status</span>

            <select id="cr-history-status">

                <option value="">All statuses</option>

                <?php foreach (array_unique(array_column($rows, 'status')) as $st): ?>
                    <option value="<?= e(strtolower($st)) ?>">
                        <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                    </option>
                <?php endforeach; ?>

            </select>

        </label>

    </div>

    <p class="muted cr-history-result-count" id="cr-history-count" aria-live="polite">
        <?= count($rows) ?> requests shown
    </p>

    <div class="cr-request-list">

    <?php foreach ($rows as $r): ?>

        <article
            class="cr-history-card"
            data-request-status="<?= e(strtolower($r['status'])) ?>"
            data-request-search="<?= e(strtolower(implode(' ', [
                $r['person_first'],
                $r['person_middle'],
                $r['person_last'],
                $r['reference_no'],
                $categories[$r['category']] ?? $r['category']
            ]))) ?>"
        >

            <div class="cr-history-card-top">

                <div>
                    <strong><?= e($categories[$r['category']] ?? $r['category']) ?></strong>
                    <p>
                        <?= e(trim($r['person_first'] . ' ' . $r['person_middle'] . ' ' . $r['person_last'])) ?>
                    </p>
                </div>

                <span class="cr-status cr-status-<?= e(preg_replace('/[^a-z_]/', '', strtolower($r['status']))) ?>">
                    <?= e(ucwords(str_replace('_', ' ', $r['status']))) ?>
                </span>

            </div>

            <div class="cr-history-card-bottom">

                <div>
                    <small class="cr-history-ref"><?= e($r['reference_no']) ?></small>
                    <small>
                        Submitted
                        <?= e(date('M j, Y', strtotime($r['created_at']))) ?>
                    </small>
                </div>

                <a class="btn cr-view-details" href="certificate-details.php?id=<?= (int)$r['id'] ?>">
                    View Details →
                </a>

            </div>

        </article>

    <?php endforeach; ?>

    </div>

    <p id="cr-history-empty" class="muted" hidden>
        No requests match your filters.
    </p>

    <script>
    document.addEventListener('DOMContentLoaded', () => {

        const search = document.getElementById('cr-history-search');
        const status = document.getElementById('cr-history-status');
        const cards = [...document.querySelectorAll('.cr-history-card')];
        const count = document.getElementById('cr-history-count');
        const empty = document.getElementById('cr-history-empty');

        function update() {

            let shown = 0;

            cards.forEach(card => {

                const match =
                    card.dataset.requestSearch.includes(search.value.trim().toLowerCase())
                    && (!status.value || card.dataset.requestStatus === status.value);

                card.hidden = !match;

                if (match) shown++;
            });

            count.textContent = shown + ' of ' + cards.length + ' requests shown';

            empty.hidden = shown !== 0 || cards.length === 0;
        }

        search.addEventListener('input', update);
        status.addEventListener('change', update);

        update();
    });
    </script>

</section>

</div>


<!-- ==========================================================
     REQUEST MODAL
     ========================================================== -->

<div class="cr-modal" id="cr-modal" hidden>

<div class="cr-backdrop" data-cr-close></div>

<section class="cr-dialog" role="dialog" aria-modal="true" aria-labelledby="cr-title">

<header class="cr-header">

    <button type="button" class="cr-x" data-cr-close aria-label="Close">×</button>

    <small>PARISH CERTIFICATE REQUEST</small>

    <h2 id="cr-title">Request Certificate</h2>

    <p class="muted">Complete each section before submitting your request.</p>

    <div class="cr-progress" aria-label="Request progress">

        <span><b>1</b><em>Certificate</em></span>
        <i aria-hidden="true"></i>
        <span><b>2</b><em>Record</em></span>
        <i aria-hidden="true"></i>
        <span><b>3</b><em>Identity</em></span>
        <i aria-hidden="true"></i>
        <span><b>4</b><em>Fulfillment</em></span>

    </div>

</header>


<form method="post" enctype="multipart/form-data" id="cr-form">

<?= csrf_field() ?>

<input type="hidden" name="category" id="cr-category">

<div class="cr-body">


<!-- STEP 1 -->

<section class="cr-step" data-step="0">

    <h3>Certificate selection &amp; purpose</h3>

    <label>
        Certificate category
        <select id="cr-category-view" disabled>
        <?php foreach ($categories as $key => $title): ?>
            <option value="<?= e($key) ?>"><?= e($title) ?></option>
        <?php endforeach; ?>
        </select>
    </label>

    <label>
        Purpose of request *
        <select name="purpose" required>
            <option value="">Choose purpose</option>
        <?php foreach ($purposes as $purpose): ?>
            <option><?= e($purpose) ?></option>
        <?php endforeach; ?>
        </select>
    </label>

    <label>
        Number of copies (1–5) *
        <input type="number" name="copies" min="1" max="5" value="1" required>
    </label>

    <p class="muted">
        Marriage-purpose annotations and their validity
        must be verified and approved by the parish
        office; they are not automatically issued.
    </p>

</section>


<!-- STEP 2 -->

<section class="cr-step cr-record-step" data-step="1" hidden>

    <div class="cr-section-kicker">SECTION 2 OF 4</div>

    <h3>Find the parish record</h3>

    <p class="muted cr-record-intro">
        Enter the person’s legal details and any
        information that may help the parish locate
        the original registry entry.
    </p>


    <!-- STANDARD RECORD FIELDS (Baptism, Confirmation, Marriage, Funeral) -->
    <div data-standard-record>

    <div class="cr-record-grid">

        <fieldset class="cr-record-card">

            <legend>
                <span class="cr-record-icon">P</span>
                <span>
                    <strong>Person’s legal information</strong>
                    <small>Name and important date</small>
                </span>
            </legend>

            <div class="cr-record-name-grid">

                <label>
                    First name *
                    <input name="person_first" required maxlength="100" placeholder="First Name">
                </label>

                <label>
                    Middle name (optional)
                    <input name="person_middle" maxlength="100" placeholder="Middle Name">
                </label>

                <label>
                    Last name *
                    <input name="person_last" required maxlength="100" placeholder="Last Name">
                </label>

                <label data-default-record-date>
                    Record date
                    <input name="event_date" type="date">
                </label>

                <div data-baptism-fields hidden style="grid-column:1/-1;">
                    <div class="cr-record-name-grid">

                        <label>
                            Place of birth *
                            <input name="birth_place" maxlength="245" placeholder="City / Municipality, Province">
                        </label>

                        <label>
                            Residence *
                            <input name="residence" maxlength="245" placeholder="Current / recorded residence">
                        </label>

                        <label>
                            Date baptized *
                            <input name="baptism_date" type="date">
                        </label>

                        <div class="cr-sponsors-field">
                            <div class="cr-sponsors-heading">
                                <span>Sponsors *</span>
                                <button type="button" class="cr-add-sponsor" id="cr-add-sponsor">+ Add Sponsor</button>
                            </div>

                            <div id="cr-sponsor-list" class="cr-sponsor-list">
                                <div class="cr-sponsor-row">
                                    <input
                                        name="sponsor_names[]"
                                        type="text"
                                        maxlength="245"
                                        placeholder="Sponsor full name"
                                        autocomplete="off"
                                    >
                                    <button type="button" class="cr-remove-sponsor" aria-label="Remove sponsor">×</button>
                                </div>
                            </div>

                            <small class="muted">Add each godparent/sponsor separately.</small>
                        </div>

                    </div>
                    <p class="muted" style="margin:8px 0 0;">For Baptismal Certificates, the Record date above is the baptized person's date of birth.</p>
                </div>

                <div data-confirmation-fields hidden style="grid-column:1/-1;">
                    <div class="cr-record-name-grid">

                        <label>
                            Where baptized *
                            <input name="baptism_place" maxlength="245" placeholder="Parish / Church, City or Municipality">
                        </label>

                        <label>
                            Date baptized *
                            <input name="confirmation_baptism_date" type="date">
                        </label>

                        <label>
                            Sponsor name *
                            <input name="sponsor_names[]" maxlength="245" placeholder="Sponsor full name" autocomplete="off">
                        </label>

                    </div>
                    <p class="muted" style="margin:8px 0 0;">For Confirmation Certificates, the Record date above is the date the person was confirmed.</p>
                </div>

            </div>

        </fieldset>


        <fieldset class="cr-record-card">

            <legend>
                <span class="cr-record-icon">R</span>
                <span>
                    <strong>Other record details</strong>
                    <small>Information to help locate the entry</small>
                </span>
            </legend>

            <label>
                Approximate sacrament year
                <input name="sacrament_year" type="number" min="1800" max="<?= date('Y') ?>" placeholder="e.g. 2015">
            </label>

            <label>
                Father’s full legal name *
                <input name="father_name" maxlength="245" placeholder="Father's full name">
            </label>

            <label>
                Mother’s full maiden name *
                <input name="mother_maiden_name" maxlength="245" placeholder="Mother's maiden name">
            </label>

            <label>
                Old book / page / line reference (optional)
                <input name="old_registry_ref" maxlength="245" placeholder="e.g. Book 12, Page 45, Line 7">
            </label>

        </fieldset>

    </div>

    <p class="muted cr-record-hint">
        Provide an exact date or approximate year
        to help locate the record. Use the date of
        birth, death, or sacrament as appropriate
        to the certificate.
    </p>

    </div>
    <!-- END STANDARD RECORD FIELDS -->


    <!-- PERMIT FIELDS -->
    <div data-permit-fields hidden>

        <fieldset class="cr-record-card">

            <legend>
                <span class="cr-record-icon">P</span>
                <span>
                    <strong>Permit details</strong>
                    <small>Information that will appear on the permit</small>
                </span>
            </legend>

            <div class="cr-record-name-grid">

                <label>
                    Date issued *
                    <input name="permit_date_issued" type="date" value="<?= date('Y-m-d') ?>" disabled>
                </label>

                <label>
                    Parish *
                    <input name="permit_parish" maxlength="245" placeholder="Name of the parish" disabled>
                </label>

                <label>
                    Parish address *
                    <input name="permit_parish_address" maxlength="245" placeholder="Parish address" disabled>
                </label>

                <label>
                    Reverend Father's name *
                    <input name="permit_reverend_father" maxlength="245" placeholder="Rev. Fr. ..." disabled>
                </label>

                <label>
                    Permitted name, group, or company *
                    <input name="permit_name" maxlength="245" placeholder="Name / group / company" disabled>
                </label>

                <label>
                    Permit for *
                    <input name="permit_for" maxlength="500" placeholder="e.g. Fiesta procession, Outreach activity" disabled>
                </label>

                <label>
                    Permit valid until *
                    <input name="permit_valid_until" type="date" disabled>
                    <small class="muted">Enter the date the event will take place.</small>
                </label>

                <label>
                    Parish Priest *
                    <input name="permit_parish_priest" maxlength="245" placeholder="Name of the Parish Priest" disabled>
                </label>

            </div>

            <p class="muted" style="margin:8px 0 0;">
                The permit's first line, "To the Parish Priest", is fixed and cannot be changed.
                The second line will show the parish name entered above.
            </p>

        </fieldset>

    </div>
    <!-- END PERMIT FIELDS -->

</section>


<!-- STEP 3 -->

<section class="cr-step" data-step="2" hidden>

    <h3>Requester identity &amp; authorization</h3>

    <div class="cr-fields">

        <label>
            Requester full name *
            <input name="requester_name" value="<?= e($u['full_name']) ?>" required maxlength="245">
        </label>

        <label>
            Mobile number *
            <input
                name="requester_phone"
                inputmode="numeric"
                pattern="09[0-9]{9}"
                maxlength="11"
                minlength="11"
                title="Enter exactly 11 digits starting with 09"
                placeholder="09XXXXXXXXX"
                required
            >
        </label>

        <label>
            Email address *
            <input name="requester_email" type="email" value="<?= e($u['email']) ?>" required>
        </label>

        <label>
            Relationship to record owner *
            <select name="relationship" id="cr-relationship" required>
                <option value="">Choose relationship</option>
            <?php foreach ($relationships as $rel): ?>
                <option><?= e($rel) ?></option>
            <?php endforeach; ?>
            </select>
        </label>

    </div>


    <label>

        Requester government-issued IDs *
        (PDF/JPG/PNG/WEBP; add files individually or select multiple)

        <input
            name="id_document[]"
            id="cr-id-files"
            type="file"
            accept=".pdf,.jpg,.jpeg,.png,.webp"
            multiple
            required
        >

        <div class="cr-upload-controls">

            <button type="button" id="cr-add-id" class="cr-add-id">
                + Add Another ID
            </button>

            <small class="muted">
                Choose additional files without replacing earlier selections.
            </small>

        </div>

        <div id="cr-id-selected" class="cr-id-list" aria-live="polite">
            <span class="muted">No files selected</span>
        </div>

    </label>


    <div id="cr-authorized" hidden>

        <label>
            Signed authorization letter *
            <input name="authorization_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp">
        </label>

        <label>
            Record owner's government-issued ID *
            <input name="owner_id_document" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp">
        </label>

    </div>


    <p class="muted">
        Sensitive identity documents are accessible
        only to authorized parish staff and are used
        for verification.
    </p>

</section>


<!-- STEP 4 -->

<section class="cr-step" data-step="3" hidden>

    <h3>Fulfillment &amp; payment</h3>

    <label>
        How would you like to receive it? *
        <select name="fulfillment" id="cr-fulfillment" required>
            <option value="pickup">Parish office pickup</option>
        </select>
    </label>


    <div id="cr-delivery" hidden>

        <div class="cr-delivery-panel">

            <h4>Recipient delivery address</h4>

            <div class="cr-delivery-address" data-address-selector>

                <label>
                    Province *
                    <select data-province>
                        <option value="">Select province</option>
                    </select>
                </label>

                <label>
                    City / Municipality *
                    <select data-city disabled>
                        <option value="">Select province first</option>
                    </select>
                </label>

                <label>
                    Barangay *
                    <select data-barangay disabled>
                        <option value="">Select city first</option>
                    </select>
                </label>

                <label>
                    House number / Street *
                    <input name="delivery_street" maxlength="245" placeholder="House no., Purok, Street">
                </label>

                <label>
                    ZIP code *
                    <input name="delivery_zip" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="e.g. 6015">
                </label>

                <label>
                    Landmark and delivery instructions
                    <input name="delivery_landmark" maxlength="245" placeholder="Nearby landmark / courier instructions">
                </label>

                <input type="hidden" name="delivery_province" data-province-name>
                <input type="hidden" name="delivery_city" data-city-name>
                <input type="hidden" name="delivery_barangay" data-barangay-name>

                <p class="muted cr-address-status" data-address-status aria-live="polite"></p>

            </div>

        </div>

    </div>


    <div class="cr-payment-section">

        <h4>Payment option</h4>

        <div class="cr-payment-options">

            <label>
                <input type="radio" name="payment_method" value="cash" checked>
                <span>
                    <strong>Cash</strong>
                    <small>Pay at the parish office.</small>
                </span>
            </label>

            <label class="<?= $onlineEnabled ? '' : 'cr-unavailable' ?>">
                <input
                    type="radio"
                    name="payment_method"
                    value="online"
                    <?= $onlineEnabled ? '' : 'disabled' ?>
                >
                <span>
                    <strong>Online payment (GCash)</strong>
                    <small>
                        <?= $onlineEnabled
                            ? 'Pay now and upload your receipt.'
                            : 'Unavailable — ask the parish office to configure GCash.' ?>
                    </small>
                </span>
            </label>

        </div>

    </div>


    <div id="cr-receipt" hidden>

    <?php if ($onlineEnabled): ?>

        <div class="cr-gcash-box">

            <button type="button" id="cr-qr-open" class="cr-qr-button" aria-label="Enlarge GCash QR">
                <img src="../<?= e($gcash['gcash_qr_path']) ?>" alt="GCash payment QR">
                <small>Click QR to enlarge</small>
            </button>

            <div>

                <small class="cr-gcash-heading">GCASH PAYMENT</small>

                <h4><?= e($gcash['gcash_account_name']) ?></h4>

                <div class="cr-gcash-number">
                    <strong><?= e($gcash['gcash_number']) ?></strong>
                    <button type="button" class="cr-copy-number" data-copy-gcash="<?= e($gcash['gcash_number']) ?>">
                        Copy
                    </button>
                </div>

                <p class="muted">
                    Scan the QR or send payment to the number above.
                    Upload a clear screenshot or photo of the successful transaction.
                </p>

            </div>

        </div>

        <label>
            Upload payment receipt *
            <input name="payment_receipt" type="file" accept="image/jpeg,image/png,image/webp">
        </label>

        <small class="muted">
            JPG, PNG or WEBP; maximum 10 MB for payment receipts.
        </small>

    <?php endif; ?>

    </div>


    <label class="cr-check">
        <input type="checkbox" id="cr-consent" required>
        I confirm these details are accurate and authorize
        the parish to process the request and verification documents.
    </label>

</section>


</div>


<footer class="cr-footer">

    <button class="btn light" type="button" data-cr-close>Cancel</button>

    <div>
        <button class="btn light" id="cr-back" type="button" hidden>← Back</button>
        <button class="btn" id="cr-next" type="button">Next →</button>
        <button class="btn" id="cr-submit" type="submit" hidden>Submit request</button>
    </div>

</footer>

</form>

</section>

</div>

</main>

</div>


<!-- ==========================================================
     FINAL CONFIRMATION
     ========================================================== -->

<div
    class="cr-confirm-overlay"
    id="cr-confirm-overlay"
    hidden
    role="dialog"
    aria-modal="true"
    aria-labelledby="cr-confirm-title"
>

    <div class="cr-confirm-card">

        <div class="cr-confirm-symbol" aria-hidden="true">✓</div>

        <div class="eyebrow">FINAL CONFIRMATION</div>

        <h2 id="cr-confirm-title">Submit certificate request?</h2>

        <p>
            Please confirm your information and uploaded
            documents are correct. The parish office will
            review your request.
        </p>

        <div class="cr-confirm-actions">
            <button type="button" class="btn light" id="cr-confirm-cancel">Cancel</button>
            <button type="button" class="btn" id="cr-confirm-accept">Confirm Submission</button>
        </div>

    </div>

</div>


<!-- ==========================================================
     QR LIGHTBOX
     ========================================================== -->

<div class="cr-qr-lightbox" id="cr-qr-lightbox" hidden>

    <div class="cr-qr-shade" data-cr-qr-close></div>

    <div class="cr-qr-large" role="dialog" aria-modal="true" aria-label="GCash QR code">

        <button type="button" data-cr-qr-close aria-label="Close QR">×</button>

    <?php if ($onlineEnabled): ?>

        <img src="../<?= e($gcash['gcash_qr_path']) ?>" alt="Enlarged GCash payment QR">

        <strong><?= e($gcash['gcash_account_name']) ?></strong>

        <p><?= e($gcash['gcash_number']) ?></p>

        <button type="button" class="cr-copy-number" data-copy-gcash="<?= e($gcash['gcash_number']) ?>">
            Copy number
        </button>

    <?php endif; ?>

    </div>

</div>


<!-- ==========================================================
     JAVASCRIPT
     ========================================================== -->

<script src="../assets/js/script.js"></script>

<script src="../assets/js/address-selector.js"></script>

<script src="../assets/js/certificate-request.js"></script>


<?php if ($errors): ?>

<script>
document
    .querySelector('[data-category="<?= e(
        in_array($_POST['category'] ?? '', array_keys($categories), true)
            ? $_POST['category']
            : 'baptism'
    ) ?>"]')
    ?.click();
</script>

<?php endif; ?>


</body>

</html>