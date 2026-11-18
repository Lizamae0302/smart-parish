<?php

require '../config/db.php';
require '../config/auth.php';
require_role('parishioner', 'login.php');
require '../config/certificate-requests.php';

ensure_certificate_requests($pdo);

$user = current_user();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    http_response_code(404);
    exit('Certificate request not found.');
}

$stmt = $pdo->prepare(
    'SELECT * FROM certificate_requests
     WHERE id = ? AND user_id = ?
     LIMIT 1'
);

$stmt->execute([$id, $user['id']]);
$r = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$r) {
    http_response_code(404);
    exit('Certificate request not found.');
}

$categories = [
    'baptism'      => 'Baptismal Certificate',
    'confirmation' => 'Confirmation Certificate',
    'marriage'     => 'Marriage Certificate / Contract',
    'funeral'      => 'Death / Funeral Certificate'
];

$display = static function ($value): string {
    return e(
        $value === null || $value === ''
            ? 'Not provided'
            : (string)$value
    );
};

$person = trim(
    implode(
        ' ',
        array_filter([
            $r['person_first'],
            $r['person_middle'],
            $r['person_last']
        ])
    )
);

$status = ucwords(
    str_replace('_', ' ', $r['status'])
);

$certificateType =
    $categories[$r['category']] ?? $r['category'];

$printDate = date('F j, Y');

?>

<!doctype html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Certificate Request Details</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css"
>

<link
    rel="stylesheet"
    href="../assets/css/certificate-request.css?v=20261014-print"
>

<style>

/* =========================================================
   PRINT DOCUMENT
   ========================================================= */

.print-request-document {
    display: none;
}


/* =========================================================
   PRINT STYLES
   ========================================================= */

@media print {

    @page {
        size: A4;
        margin: 14mm 16mm;
    }

    html,
    body {
        background: #ffffff !important;
        color: #241b15 !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        min-height: auto !important;
        font-family: Georgia, "Times New Roman", serif !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }


    /* =====================================================
       HIDE NORMAL WEBSITE
       ===================================================== */

    .shell,
    .sidebar,
    .main,
    .public-header,
    .cr-detail-page,
    .cr-detail-actions,
    script {
        display: none !important;
    }


    /* =====================================================
       SHOW PRINT DOCUMENT
       ===================================================== */

    .print-request-document {
        display: block !important;
        width: 100%;
        max-width: 100%;
        margin: 0;
        padding: 0;
        color: #211a15;
        background: #ffffff;
    }


    /* =====================================================
       PARISH HEADER
       ===================================================== */

    .print-header {
        text-align: center;
        padding-bottom: 15px;
        margin-bottom: 18px;
        border-bottom: 2px solid #b58b2a;
    }

    .print-cross {
        font-size: 25px;
        line-height: 1;
        color: #95701f;
        margin-bottom: 6px;
    }

    .print-parish-name {
        margin: 0;
        font-size: 21px;
        font-weight: 700;
        letter-spacing: .5px;
        text-transform: uppercase;
        color: #3e3015;
    }

    .print-parish-location {
        margin: 4px 0 0;
        font-size: 11px;
        color: #594217;
    }

    .print-system-name {
        margin-top: 6px;
        font-size: 9px;
        text-transform: uppercase;
        letter-spacing: 1.6px;
        color: #755719;
    }


    /* =====================================================
       DOCUMENT TITLE
       ===================================================== */

    .print-title-area {
        text-align: center;
        margin: 19px 0 16px;
    }

    .print-kicker {
        font-size: 9px;
        letter-spacing: 2px;
        text-transform: uppercase;
        color: #755719;
        margin-bottom: 5px;
    }

    .print-title-area h1 {
        margin: 0;
        font-size: 23px;
        color: #2f2417;
    }

    .print-title-area p {
        margin: 5px 0 0;
        font-size: 11px;
        color: #594217;
    }


    /* =====================================================
       REFERENCE NUMBER
       LEFT ALIGNED - NO BOX
       ===================================================== */

    .print-reference-simple {
        width: 100%;
        margin: 0 0 24px;
        padding: 0;
        text-align: left !important;
        font-family: Arial, sans-serif;
        font-size: 9px;
        color: #755719;
    }

    .print-reference-simple span {
        margin-right: 4px;
        text-transform: uppercase;
        letter-spacing: .6px;
    }

    .print-reference-simple strong {
        color: #3e3015;
        font-size: 9.5px;
        font-weight: 700;
        letter-spacing: .2px;
    }


    /* =====================================================
       SECTIONS
       ===================================================== */

    .print-section {
        margin-bottom: 18px;
        page-break-inside: avoid;
        break-inside: avoid;
    }

    .print-section-title {
        margin: 0 0 10px;
        padding: 0 0 6px;
        border-bottom: 1px solid #c9a646;
        font-size: 13px;
        text-transform: uppercase;
        letter-spacing: .5px;
        color: #3e3015;
    }


    /* =====================================================
       INFORMATION GRID
       ===================================================== */

    .print-grid {
        display: table;
        width: 100%;
        table-layout: fixed;
        border-collapse: collapse;
    }

    .print-row {
        display: table-row;
    }

    .print-field {
        display: table-cell;
        width: 50%;
        vertical-align: top;
        padding: 6px 14px 7px 0;
    }

    .print-field:nth-child(2) {
        padding-left: 14px;
        padding-right: 0;
    }

    .print-field small {
        display: block;
        margin-bottom: 3px;
        font-family: Arial, sans-serif;
        font-size: 8px;
        color: #755719;
    }

    .print-field strong {
        display: block;
        font-size: 10.5px;
        line-height: 1.4;
        font-weight: 600;
        color: #211a15;
        word-break: break-word;
    }


    /* =====================================================
       DECLARATION
       ===================================================== */

    .print-declaration {
        margin-top: 22px;
        padding: 11px 13px;
        border-left: 3px solid #b58b2a;
        background: #fffdf7 !important;
        font-size: 9.5px;
        line-height: 1.5;
        color: #4d3b2b;
        page-break-inside: avoid;
        break-inside: avoid;
    }


    /* =====================================================
       SIGNATURES
       ===================================================== */

    .print-signatures {
        display: table;
        width: 100%;
        table-layout: fixed;
        margin-top: 38px;
        page-break-inside: avoid;
        break-inside: avoid;
    }

    .print-signature {
        display: table-cell;
        width: 50%;
        text-align: center;
        vertical-align: bottom;
        padding: 0 25px;
    }

    .signature-line {
        display: block;
        border-top: 1px solid #3e3015;
        padding-top: 5px;
        font-family: Arial, sans-serif;
        font-size: 8px;
        color: #594217;
    }


    /* =====================================================
       FOOTER
       ===================================================== */

    .print-footer {
        margin-top: 27px;
        padding-top: 8px;
        border-top: 1px solid #e2d7bb;
        width: 100%;
        font-family: Arial, sans-serif;
        font-size: 7.5px;
        color: #755719;
        text-align: center;
    }

}

</style>

</head>


<body>


<!-- =========================================================
     NORMAL WEBSITE
     ========================================================= -->

<div class="shell">

    <?php include 'includes/sidebar.php'; ?>

    <main class="main">

        <?php

        $eyebrow = e($r['reference_no']);
        $pageTitle = 'Certificate request details.';

        include 'includes/header.php';

        ?>

        <div class="cr-detail-page">


            <!-- =================================================
                 HERO
                 ================================================= -->

            <div class="card cr-detail-hero">

                <div>

                    <div class="page-kicker">
                        PARISH RECORD REQUEST
                    </div>

                    <h2>
                        <?= e($certificateType) ?>
                    </h2>

                    <p class="muted">
                        Reference:
                        <strong>
                            <?= e($r['reference_no']) ?>
                        </strong>
                    </p>

                </div>


                <!-- STATUS REMAINS ON NORMAL WEBPAGE -->

                <span
                    class="cr-status cr-status-<?= e(
                        preg_replace(
                            '/[^a-z_]/',
                            '',
                            strtolower($r['status'])
                        )
                    ) ?>"
                >
                    <?= e($status) ?>
                </span>

            </div>



            <div class="cr-detail-layout">


                <!-- =================================================
                     MAIN INFORMATION
                     ================================================= -->

                <div class="cr-detail-main">


                    <!-- REQUESTED CERTIFICATE -->

                    <section class="card cr-detail-section">

                        <h3>
                            Requested certificate
                        </h3>

                        <div class="cr-detail-grid">


                            <div>

                                <small>
                                    Certificate holder
                                </small>

                                <strong>
                                    <?= e($person) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Certificate type
                                </small>

                                <strong>
                                    <?= e($certificateType) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Purpose
                                </small>

                                <strong>
                                    <?= e($r['purpose']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Number of copies
                                </small>

                                <strong>
                                    <?= (int)$r['copies'] ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Record date
                                </small>

                                <strong>
                                    <?= $display($r['event_date']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Approximate sacrament year
                                </small>

                                <strong>
                                    <?= $display($r['sacrament_year']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Father's name
                                </small>

                                <strong>
                                    <?= $display($r['father_name']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Mother's maiden name
                                </small>

                                <strong>
                                    <?= $display($r['mother_maiden_name']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Old registry reference
                                </small>

                                <strong>
                                    <?= $display($r['old_registry_ref']) ?>
                                </strong>

                            </div>


                        </div>

                    </section>



                    <!-- REQUESTER INFORMATION -->

                    <section class="card cr-detail-section">

                        <h3>
                            Requester information
                        </h3>

                        <div class="cr-detail-grid">


                            <div>

                                <small>
                                    Requester
                                </small>

                                <strong>
                                    <?= e($r['requester_name']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Relationship
                                </small>

                                <strong>
                                    <?= e($r['relationship']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Mobile number
                                </small>

                                <strong>
                                    <?= e($r['requester_phone']) ?>
                                </strong>

                            </div>


                            <div>

                                <small>
                                    Email
                                </small>

                                <strong>
                                    <?= e($r['requester_email']) ?>
                                </strong>

                            </div>


                        </div>

                    </section>



                    <!-- FULFILLMENT & PAYMENT -->

                    <section class="card cr-detail-section">

                        <h3>
                            Fulfillment &amp; payment
                        </h3>

                        <div class="cr-detail-grid">


                            <div>

                                <small>
                                    Fulfillment
                                </small>

                                <strong>

                                    <?= e(
                                        $r['fulfillment'] === 'courier'
                                            ? 'Courier delivery'
                                            : 'Parish office pickup'
                                    ) ?>

                                </strong>

                            </div>


                            <div>

                                <small>
                                    Payment method
                                </small>

                                <strong>

                                    <?= e(
                                        ucfirst(
                                            $r['payment_method']
                                        )
                                    ) ?>

                                </strong>

                            </div>


                            <div>

                                <small>
                                    Payment status
                                </small>

                                <strong>

                                    <?= e(
                                        ucwords(
                                            str_replace(
                                                '_',
                                                ' ',
                                                $r['payment_status']
                                            )
                                        )
                                    ) ?>

                                </strong>

                            </div>


                            <?php if ($r['fulfillment'] === 'courier'): ?>


                                <div>

                                    <small>
                                        Delivery address
                                    </small>

                                    <strong>

                                        <?= $display(
                                            $r['delivery_address']
                                        ) ?>

                                    </strong>

                                </div>


                                <div>

                                    <small>
                                        Delivery instructions
                                    </small>

                                    <strong>

                                        <?= $display(
                                            $r['delivery_landmark']
                                        ) ?>

                                    </strong>

                                </div>


                            <?php endif; ?>


                        </div>

                    </section>


                </div>



                <!-- =================================================
                     RIGHT SIDE
                     ================================================= -->

                <aside class="cr-detail-aside">


                    <!-- REQUEST STATUS - WEBPAGE ONLY -->

                    <section class="card cr-detail-section">

                        <h3>
                            Request status
                        </h3>


                        <div class="cr-detail-timeline">


                            <div class="cr-timeline-step">

                                <span class="cr-timeline-dot"></span>

                                <div>

                                    <strong>
                                        Submitted
                                    </strong>

                                    <small>

                                        <?= e(
                                            date(
                                                'M j, Y · g:i A',
                                                strtotime(
                                                    $r['created_at']
                                                )
                                            )
                                        ) ?>

                                    </small>

                                    <p>
                                        Your request was received by
                                        the parish office.
                                    </p>

                                </div>

                            </div>



                            <?php if ($r['status'] !== 'pending'): ?>


                                <div class="cr-timeline-step">

                                    <span class="cr-timeline-dot"></span>

                                    <div>

                                        <strong>
                                            <?= e($status) ?>
                                        </strong>

                                        <small>

                                            <?= e(
                                                date(
                                                    'M j, Y · g:i A',
                                                    strtotime(
                                                        (
                                                            $r['reviewed_at']
                                                            ?? null
                                                        )
                                                        ?: $r['updated_at']
                                                    )
                                                )
                                            ) ?>

                                        </small>

                                        <p>

                                            <?= e(
                                                $r['admin_note']
                                                ?:
                                                'The parish office updated your request status.'
                                            ) ?>

                                        </p>

                                    </div>

                                </div>


                            <?php endif; ?>


                        </div>



                        <?php if ($r['status'] === 'pending'): ?>

                            <p class="muted">
                                Awaiting review by the parish office.
                            </p>

                        <?php endif; ?>


                    </section>



                    <!-- PARISH OFFICE NOTE -->

                    <?php if (!empty($r['admin_note'])): ?>


                        <section class="card cr-detail-section">

                            <h3>
                                Parish office note
                            </h3>

                            <p>

                                <?= nl2br(
                                    e($r['admin_note'])
                                ) ?>

                            </p>

                        </section>


                    <?php endif; ?>



                    <!-- NEXT STEPS -->

                    <section class="card cr-detail-section">

                        <h3>
                            Next steps
                        </h3>

                        <p class="muted">

                            Please wait for confirmation from the parish
                            office. Submitting a request does not guarantee
                            a matching record or issuance. Check your
                            notifications for updates.

                        </p>

                    </section>


                </aside>


            </div>



            <!-- =================================================
                 ACTION BUTTONS
                 ================================================= -->

            <div class="cr-detail-actions">


                <a
                    href="certificate-request.php#certificate-history"
                    class="btn light"
                >
                    ← Back to requests
                </a>


                <button
                    type="button"
                    class="btn"
                    onclick="window.print()"
                >
                    Print request slip
                </button>


            </div>


        </div>

    </main>

</div>



<!-- =========================================================
     PRINT REQUEST SLIP
     ========================================================= -->

<div class="print-request-document">


    <!-- =====================================================
         PARISH HEADER
         ===================================================== -->

    <header class="print-header">


        <div class="print-cross">
            ✝
        </div>


        <h1 class="print-parish-name">
            San Vicente Ferrer Parish
        </h1>


        <p class="print-parish-location">
            Liloan, Cebu, Philippines
        </p>


        <div class="print-system-name">
            Smart Parish Management System
        </div>


    </header>



    <!-- =====================================================
         DOCUMENT TITLE
         ===================================================== -->

    <div class="print-title-area">


        <div class="print-kicker">
            Parish Record Request
        </div>


        <h1>
            <?= e($certificateType) ?>
        </h1>


        <p>
            Certificate Request Slip
        </p>


    </div>



    <!-- =====================================================
         REFERENCE NUMBER
         LEFT ALIGNED
         NO BOX
         NO REQUEST STATUS
         ===================================================== -->

    <div class="print-reference-simple">

        <span>
            Reference Number:
        </span>

        <strong>
            <?= e($r['reference_no']) ?>
        </strong>

    </div>



    <!-- =====================================================
         REQUESTED CERTIFICATE
         ===================================================== -->

    <section class="print-section">


        <h2 class="print-section-title">
            Requested Certificate
        </h2>


        <div class="print-grid">


            <!-- ROW 1 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Certificate Holder
                    </small>

                    <strong>
                        <?= e($person) ?>
                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Certificate Type
                    </small>

                    <strong>
                        <?= e($certificateType) ?>
                    </strong>

                </div>


            </div>



            <!-- ROW 2 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Purpose
                    </small>

                    <strong>
                        <?= e($r['purpose']) ?>
                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Number of Copies
                    </small>

                    <strong>
                        <?= (int)$r['copies'] ?>
                    </strong>

                </div>


            </div>



            <!-- ROW 3 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Record Date
                    </small>

                    <strong>

                        <?= $display(
                            $r['event_date']
                        ) ?>

                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Approximate Sacrament Year
                    </small>

                    <strong>

                        <?= $display(
                            $r['sacrament_year']
                        ) ?>

                    </strong>

                </div>


            </div>



            <!-- ROW 4 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Father's Name
                    </small>

                    <strong>

                        <?= $display(
                            $r['father_name']
                        ) ?>

                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Mother's Maiden Name
                    </small>

                    <strong>

                        <?= $display(
                            $r['mother_maiden_name']
                        ) ?>

                    </strong>

                </div>


            </div>



            <!-- ROW 5 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Old Registry Reference
                    </small>

                    <strong>

                        <?= $display(
                            $r['old_registry_ref']
                        ) ?>

                    </strong>

                </div>


                <div class="print-field"></div>


            </div>


        </div>


    </section>



    <!-- =====================================================
         REQUESTER INFORMATION
         ===================================================== -->

    <section class="print-section">


        <h2 class="print-section-title">
            Requester Information
        </h2>


        <div class="print-grid">


            <!-- ROW 1 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Requester
                    </small>

                    <strong>

                        <?= e(
                            $r['requester_name']
                        ) ?>

                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Relationship
                    </small>

                    <strong>

                        <?= e(
                            $r['relationship']
                        ) ?>

                    </strong>

                </div>


            </div>



            <!-- ROW 2 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Mobile Number
                    </small>

                    <strong>

                        <?= e(
                            $r['requester_phone']
                        ) ?>

                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Email Address
                    </small>

                    <strong>

                        <?= e(
                            $r['requester_email']
                        ) ?>

                    </strong>

                </div>


            </div>


        </div>


    </section>



    <!-- =====================================================
         FULFILLMENT & PAYMENT
         ===================================================== -->

    <section class="print-section">


        <h2 class="print-section-title">
            Fulfillment &amp; Payment
        </h2>


        <div class="print-grid">


            <!-- ROW 1 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Fulfillment Method
                    </small>

                    <strong>

                        <?= e(
                            $r['fulfillment'] === 'courier'
                                ? 'Courier Delivery'
                                : 'Parish Office Pickup'
                        ) ?>

                    </strong>

                </div>


                <div class="print-field">

                    <small>
                        Payment Method
                    </small>

                    <strong>

                        <?= e(
                            ucfirst(
                                $r['payment_method']
                            )
                        ) ?>

                    </strong>

                </div>


            </div>



            <!-- ROW 2 -->

            <div class="print-row">


                <div class="print-field">

                    <small>
                        Payment Status
                    </small>

                    <strong>

                        <?= e(
                            ucwords(
                                str_replace(
                                    '_',
                                    ' ',
                                    $r['payment_status']
                                )
                            )
                        ) ?>

                    </strong>

                </div>


                <div class="print-field"></div>


            </div>



            <!-- COURIER INFORMATION -->

            <?php if ($r['fulfillment'] === 'courier'): ?>


                <div class="print-row">


                    <div class="print-field">

                        <small>
                            Delivery Address
                        </small>

                        <strong>

                            <?= $display(
                                $r['delivery_address']
                            ) ?>

                        </strong>

                    </div>


                    <div class="print-field">

                        <small>
                            Delivery Instructions / Landmark
                        </small>

                        <strong>

                            <?= $display(
                                $r['delivery_landmark']
                            ) ?>

                        </strong>

                    </div>


                </div>


            <?php endif; ?>


        </div>


    </section>



    <!-- =====================================================
         DECLARATION
         ===================================================== -->

    <div class="print-declaration">

        I certify that the information provided in this request is
        complete and accurate to the best of my knowledge. This request
        is subject to verification and approval by the parish office.

    </div>



    <!-- =====================================================
         SIGNATURES
         ===================================================== -->

    <div class="print-signatures">


        <div class="print-signature">

            <span class="signature-line">
                Requester's Signature
            </span>

        </div>


        <div class="print-signature">

            <span class="signature-line">
                Parish Office / Authorized Staff
            </span>

        </div>


    </div>



    <!-- =====================================================
         FOOTER
         ===================================================== -->

    <footer class="print-footer">

        Printed:
        <?= e($printDate) ?>

    </footer>


</div>


<script src="../assets/js/script.js"></script>

</body>

</html>