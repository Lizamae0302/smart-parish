<?php

declare(strict_types=1);



require '../config/db.php';

require '../config/auth.php';



require_role('admin', 'login.php');



$u = current_user();

$errors = [];



/* =========================================================

   POST ACTIONS

   ========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();



    $id = (int)($_POST['id'] ?? 0);

    $action = $_POST['action'] ?? '';



    /* ACTIVATE / DEACTIVATE + 90-DAY RETENTION */
    if ($action === 'toggle' && $id > 0) {
        $q = $pdo->prepare("SELECT id, full_name, status FROM users WHERE id=? AND role='parishioner' LIMIT 1");
        $q->execute([$id]);
        $target = $q->fetch(PDO::FETCH_ASSOC);

        if (!$target) {
            flash('error', 'Parishioner account was not found.');
            redirect('users.php');
        }

        if (($target['status'] ?? '') === 'active') {
            $reason = trim($_POST['deactivation_reason'] ?? '');
            if ($reason === '') {
                flash('error', 'Please provide a reason for deactivation.');
                redirect('users.php');
            }

            $stmt = $pdo->prepare("UPDATE users SET status='inactive', deactivated_at=NOW(), deactivated_by=?, deactivation_reason=? WHERE id=? AND role='parishioner'");
            $stmt->execute([(int)$u['id'], $reason, $id]);

            log_activity($pdo, $u['id'], 'Deactivated parishioner account', ($target['full_name'] ?: 'User #' . $id) . ' — ' . $reason);
            flash('success', 'Parishioner deactivated. The 90-day retention period has started.');
        } else {
            $stmt = $pdo->prepare("UPDATE users SET status='active', deactivated_at=NULL, deactivated_by=NULL, deactivation_reason=NULL WHERE id=? AND role='parishioner'");
            $stmt->execute([$id]);

            log_activity($pdo, $u['id'], 'Restored parishioner account', $target['full_name'] ?: 'User #' . $id);
            flash('success', 'Parishioner account restored successfully.');
        }

        redirect('users.php');
    }

    /* DELETE ONLY AFTER 90-DAY RETENTION */
    if ($action === 'delete' && $id > 0) {
        $check = $pdo->prepare("SELECT id, full_name, status, deactivated_at FROM users WHERE id=? AND role='parishioner' LIMIT 1");
        $check->execute([$id]);
        $parishionerToDelete = $check->fetch(PDO::FETCH_ASSOC);

        if (!$parishionerToDelete) {
            flash('error', 'Parishioner account was not found.');
            redirect('users.php');
        }

        if (($parishionerToDelete['status'] ?? '') === 'active' || empty($parishionerToDelete['deactivated_at'])) {
            flash('error', 'Deactivate this account first before permanent deletion.');
            redirect('users.php');
        }

        $eligibleAt = (new DateTime($parishionerToDelete['deactivated_at']))->modify('+90 days');
        $now = new DateTime();
        if ($now < $eligibleAt) {
            $days = max(1, (int)$now->diff($eligibleAt)->format('%a'));
            flash('error', 'This account is still within the 90-day retention period. ' . $days . ' day(s) remaining.');
            redirect('users.php');
        }

        try {
            $pdo->beginTransaction();
            $delete = $pdo->prepare("DELETE FROM users WHERE id=? AND role='parishioner' LIMIT 1");
            $delete->execute([$id]);
            if ($delete->rowCount() !== 1) throw new RuntimeException('The parishioner account could not be deleted.');
            $pdo->commit();

            log_activity($pdo, $u['id'], 'Deleted parishioner after 90-day retention', $parishionerToDelete['full_name'] ?: 'User #' . $id);
            flash('success', 'Parishioner permanently deleted after the 90-day retention period.');
        } catch (Throwable $deleteError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Parishioner delete failed for user #' . $id . ': ' . $deleteError->getMessage());
            flash('error', 'Permanent deletion was stopped because this account is still linked to protected parish records.');
        }
        redirect('users.php');
    }

    /* EDIT PARISHIONER */

    if ($action === 'edit' && $id > 0) {



        $check = $pdo->prepare(

            "SELECT * FROM users

             WHERE id=? AND role='parishioner'

             LIMIT 1"

        );

        $check->execute([$id]);

        $existing = $check->fetch(PDO::FETCH_ASSOC);



        if (!$existing) {

            $errors[] = 'Parishioner account was not found.';

        } else {



            $first = normalize_person_name($_POST['first_name'] ?? '');

            $middle = normalize_person_name($_POST['middle_name'] ?? '');

            $last = normalize_person_name($_POST['last_name'] ?? '');



            $fullName = trim(

                implode(' ', array_filter([

                    $first,

                    $middle,

                    $last

                ]))

            );



            $email = strtolower(trim($_POST['email'] ?? ''));

            $contact = trim($_POST['contact_number'] ?? '');



            $provinceCode = trim($_POST['province_code'] ?? '');

            $province = trim($_POST['province'] ?? '');



            $cityCode = trim($_POST['city_municipality_code'] ?? '');

            $city = trim($_POST['city_municipality'] ?? '');



            $barangayCode = trim($_POST['barangay_code'] ?? '');

            $barangay = trim($_POST['barangay'] ?? '');



            $street = trim($_POST['street_purok'] ?? '');



            $birthday = trim($_POST['birthday'] ?? '');

            $gender = trim($_POST['gender'] ?? '');



            /* VALIDATION */

            if (strlen($first) < 2) {

                $errors[] = 'Enter a valid first name.';

            }



            if (strlen($last) < 2) {

                $errors[] = 'Enter a valid last name.';

            }



            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

                $errors[] = 'Enter a valid email address.';

            } elseif (

                !preg_match(

                    '/^[A-Z0-9._%+-]+@(gmai&#x6C;**\\.**&#x63;om|yaho&#x6F;**\\.**&#x63;om|outloo&#x6B;**\\.**&#x63;om)$/i',

                    $email

                )

            ) {

                $errors[] =

                    'Email must use @gmail.com, @yahoo.com, or @outlook.com.';

            }



            if (!preg_match('/^0&#x39;**\d**{9}$/', $contact)) {

                $errors[] =

                    'Contact number must be exactly 11 digits and start with 09.';

            }



            if (!$provinceCode || !$province) {

                $errors[] = 'Select the province.';

            }



            if (!$cityCode || !$city) {

                $errors[] = 'Select the city or municipality.';

            }



            if (!$barangayCode || !$barangay) {

                $errors[] = 'Select the barangay.';

            }



            if (!$street) {

                $errors[] = 'Enter the purok, street, or house address.';

            }



            if (

                !in_array(

                    $gender,

                    ['Male', 'Female', 'Other'],

                    true

                )

            ) {

                $errors[] = 'Select a valid gender.';

            }



            if (!$birthday) {

                $errors[] = 'Select the birthday.';

            } else {

                $dob = DateTime::createFromFormat('Y-m-d', $birthday);



                if (

                    !$dob ||

                    $dob->format('Y-m-d') !== $birthday ||

                    $dob > new DateTime('today')

                ) {

                    $errors[] = 'Enter a valid birthday.';

                }

            }



            /* CHECK EMAIL DUPLICATE */

            $emailCheck = $pdo->prepare(

                "SELECT id

                 FROM users

                 WHERE email=? AND id<>?

                 LIMIT 1"

            );



            $emailCheck->execute([$email, $id]);



            if ($emailCheck->fetch()) {

                $errors[] =

                    'That email address is already used by another account.';

            }



            /* UPDATE SAME USERS TABLE */

            if (!$errors) {



                $address = implode(

                    ', ',

                    array_filter([

                        $street,

                        $barangay,

                        $city,

                        $province

                    ])

                );



                $update = $pdo->prepare(

                    "UPDATE users SET

                        first_name=?,

                        middle_name=?,

                        last_name=?,

                        full_name=?,

                        email=?,

                        contact_number=?,

                        province_code=?,

                        province=?,

                        city_municipality_code=?,

                        city_municipality=?,

                        barangay_code=?,

                        barangay=?,

                        street_purok=?,

                        address=?,

                        birthday=?,

                        gender=?

                     WHERE id=?

                     AND role='parishioner'"

                );



                $update->execute([

                    $first,

                    $middle ?: null,

                    $last,

                    $fullName,

                    $email,

                    $contact,

                    $provinceCode,

                    $province,

                    $cityCode,

                    $city,

                    $barangayCode,

                    $barangay,

                    $street,

                    $address,

                    $birthday,

                    $gender,

                    $id

                ]);



                log_activity(

                    $pdo,

                    $u['id'],

                    'Updated parishioner profile',

                    'User #' . $id

                );



                flash(

                    'success',

                    'Parishioner profile updated successfully.'

                );



                redirect('users.php');

            }

        }

    }

}



/* =========================================================

   GET PARISHIONERS

   ========================================================= */



$sql = "

    SELECT

        u.*,

        (

            SELECT COUNT(*)

            FROM appointments a

            WHERE a.user_id = u.id

        ) AS appointment_count

    FROM users u

    WHERE u.role='parishioner'

    ORDER BY u.created_at DESC

";



$stmt = $pdo->prepare($sql);

$stmt->execute();



$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);



$success = flash('success');

?>



<!doctype html>

<html lang="en">



<head>



<meta charset="utf-8">



<meta

    name="viewport"

    content="width=device-width,initial-scale=1"

>



<title>Parishioners</title>



<link

    rel="stylesheet"

    href="../assets/css/style.css"

>



<style>



/* =========================================================

   HEADER

   ========================================================= */



.admin-dashboard-mobile .topbar .dashboard-heading {

    position: relative;

    flex: 1 1 auto;

    min-width: 0;

}



.admin-dashboard-mobile .dashboard-heading h1 {

    margin-bottom: 10px;

}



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

    font-family: Georgia, "Times New Roman", serif;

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

   PARISHIONER

   ========================================================= */



.parishioner-name {

    display: flex;

    align-items: center;

    gap: 10px;

}



.parishioner-avatar {

    width: 42px;

    height: 42px;

    flex: 0 0 42px;



    border-radius: 50%;

    object-fit: cover;



    border: 2px solid #E7CF82;



    background: #F6E8C8;

}



.parishioner-avatar-fallback {

    display: grid;

    place-items: center;



    font-weight: 700;

    color: #755719;

}



/* =========================================================

   ACTIONS

   ========================================================= */



.user-actions {

    display: flex;

    align-items: center;

    gap: 6px;

    flex-wrap: wrap;

}



.user-actions form {

    margin: 0;

}

/* Equal-size buttons in the Actions column */
.user-actions > .btn,
.user-actions > form > .btn {
    width: 96px;
    min-width: 96px;
    height: 38px;
    min-height: 38px;
    padding: 0 10px !important;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
    white-space: nowrap;
    box-sizing: border-box;
}
.user-actions > form { display: flex; }




/* =========================================================

   EDIT MODAL

   ========================================================= */



.user-edit-modal {

    position: fixed;

    inset: 0;



    display: none;

    align-items: center;

    justify-content: center;



    padding: 20px;



    background: rgba(59, 42, 31, .38);

    backdrop-filter: blur(7px);

    -webkit-backdrop-filter: blur(7px);



    z-index: 99999;

}



.user-edit-modal.is-open {

    display: flex;

}



.user-edit-dialog {

    position: relative;



    width: min(100%, 720px);

    max-height: calc(100vh - 40px);



    overflow-y: auto;



    padding: 28px;



    background: #FFFEFA;



    border: 1px solid #E7CF82;

    border-radius: 22px;



    box-shadow:

        0 24px 70px rgba(59, 42, 31, .22);

}



.user-edit-close {

    position: absolute;

    top: 14px;

    right: 14px;



    width: 38px;

    height: 38px;



    display: grid;

    place-items: center;



    padding: 0;



    border: 1px solid #E7CF82;

    border-radius: 50%;



    background: #FFF9ED;

    color: #3B2A1F;



    font-size: 24px;

    cursor: pointer;

}



.user-edit-dialog h2 {

    margin: 4px 45px 6px 0;

    color: #3B2A1F;

}



.user-edit-description {

    margin: 0 0 22px;

    color: #5A4030;

}



.user-edit-actions {

    display: flex;

    justify-content: flex-end;

    gap: 10px;



    margin-top: 8px;

}



/* =========================================================

   NOTICES

   ========================================================= */



.users-notice {

    margin-bottom: 16px;

}



/* =========================================================

   RESPONSIVE

   ========================================================= */





/* ACCOUNT DEACTIVATION / 90-DAY RETENTION */
.retention-info{margin-top:7px;font-size:12px;line-height:1.5;color:#756b61}.retention-info strong{color:#755719}.retention-ready{color:#9A3F38;font-weight:700}.retention-soon{color:#9A5D23;font-weight:600}
.user-deactivate-modal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(59,42,31,.34);backdrop-filter:blur(7px);-webkit-backdrop-filter:blur(7px);z-index:100001}.user-deactivate-modal.is-open{display:flex}.user-deactivate-dialog{position:relative;width:min(100%,520px);padding:28px;background:#FFFEFA;border:1px solid #E7CF82;border-radius:22px;box-shadow:0 24px 70px rgba(59,42,31,.22)}.user-deactivate-dialog h2{margin:4px 42px 8px 0;color:#3B2A1F}.user-deactivate-dialog p{color:#5A4030;line-height:1.6}.user-deactivate-dialog textarea{width:100%;min-height:105px;resize:vertical}.user-deactivate-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:18px}@media(max-width:600px){.user-deactivate-dialog{padding:22px 16px}.user-deactivate-actions{flex-direction:column-reverse}.user-deactivate-actions .btn{width:100%}}

/* DELETE PARISHIONER MODAL */
.user-delete-button{border-color:#E8C8C3!important;background:#FFF7F5!important;color:#A13C34!important}
.user-delete-button:hover{background:#FCEBE9!important;border-color:#DDAAA4!important}
.user-delete-modal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;padding:20px;background:rgba(59,42,31,.34);backdrop-filter:blur(7px);-webkit-backdrop-filter:blur(7px);z-index:100000}
.user-delete-modal.is-open{display:flex}
.user-delete-dialog{position:relative;width:min(100%,500px);padding:28px;background:#FFFEFA;border:1px solid #E7CF82;border-radius:22px;box-shadow:0 24px 70px rgba(59,42,31,.22)}
.user-delete-dialog h2{margin:4px 42px 8px 0;color:#3B2A1F}
.user-delete-description{margin:0;color:#5A4030;line-height:1.6}
.user-delete-name{margin:18px 0 0;padding:14px 16px;border:1px solid #E7CF82;border-radius:13px;background:#FFF9ED;color:#3B2A1F;font-weight:700}
.user-delete-warning{margin:12px 0 0;color:#8A5B54;font-size:13px;line-height:1.5}
.user-delete-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:24px}
.user-delete-confirm{border-color:#B94D46!important;background:#B94D46!important;color:#fff!important}
@media(max-width:600px){.user-delete-dialog{padding:22px 16px;border-radius:18px}.user-delete-actions{flex-direction:column-reverse}.user-delete-actions .btn{width:100%}}

@media (max-width: 600px) {



    .admin-dashboard-mobile .topbar .dashboard-heading {

        flex-basis: 100%;

    }



    .admin-dashboard-mobile .dashboard-bible-verse {

        position: static;



        width: auto;

        max-width: 100%;



        margin: 3px 0 0;

    }



    .admin-dashboard-mobile .verse-quote,

    .admin-dashboard-mobile .verse-reference {

        font-size: 14px;

    }



    .user-edit-modal {

        padding: 12px;

    }



    .user-edit-dialog {

        padding: 22px 16px;

        border-radius: 18px;



        max-height: calc(100dvh - 24px);

    }



    .user-edit-actions {

        flex-direction: column-reverse;

    }



    .user-edit-actions .btn {

        width: 100%;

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



    <!-- HEADER -->



    <header class="topbar">



        <div class="dashboard-heading">



            <div class="eyebrow">

                Directory

            </div>



            <h1>

                Parishioners

            </h1>



            <div class="dashboard-bible-verse">



                <span

                    class="verse-ornament"

                    aria-hidden="true"

                >

                    ✦

                </span>



                <span class="verse-quote">

                    “And whatsoever ye do, do it heartily,

                    as to the Lord.”

                </span>



                <span class="verse-reference">

                    — Colossians 3:23

                </span>



            </div>



        </div>



        <div

            style="

                display:flex;

                gap:10px;

                align-items:center;

                flex-wrap:wrap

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



    <!-- SUCCESS -->



    <?php if ($success): ?>



        <div class="notice success users-notice">

            <?= e($success) ?>

        </div>



    <?php endif; ?>



    <!-- ERRORS -->



    <?php if ($errors): ?>



        <div class="notice error users-notice">



            <?php foreach (array_unique($errors) as $error): ?>



                <div>

                    • <?= e($error) ?>

                </div>



            <?php endforeach; ?>



        </div>



    <?php endif; ?>



    <!-- PARISHIONERS -->



    <section

        class="card table-wrap"

        data-live-scope

    >



        <div class="live-filter-bar">



            <label class="field live-search-field">



                Search



                <input

                    class="search"

                    type="search"

                    data-live-search

                    placeholder="Search name, email, phone, address..."

                >



            </label>



            <label class="field">



                Status



                <select data-live-filter="status">



                    <option value="">

                        All statuses

                    </option>



                    <option value="active">

                        Active

                    </option>



                    <option value="inactive">

                        Inactive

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



        <table class="table">



            <thead>



                <tr>

                    <th>Name</th>

                    <th>Contact</th>

                    <th>Birthday / Gender</th>

                    <th>Joined</th>

                    <th>Appointments</th>

                    <th>Status</th>

                    <th>Actions</th>

                </tr>



            </thead>



            <tbody data-live-list>



                <tr

                    data-live-empty

                    class="live-empty"

                    hidden

                >

                    <td colspan="7">

                        No parishioners match your search.

                    </td>

                </tr>



                <?php foreach ($rows as $r): ?>



                    <?php

                    $profileImage =

                        !empty($r['profile_image'])

                            ? '../' . $r['profile_image']

                            : '';



                    $initial = strtoupper(

                        substr(

                            $r['first_name']

                            ?? $r['full_name']

                            ?? 'P',

                            0,

                            1

                        )

                    );

                    /* 90-DAY ACCOUNT RETENTION */
                    $retentionEligible = false;
                    $retentionDaysRemaining = null;
                    $retentionEligibleDate = null;

                    if (($r['status'] ?? '') !== 'active' && !empty($r['deactivated_at'])) {
                        try {
                            $deactivatedDate = new DateTime($r['deactivated_at']);
                            $eligibleDate = clone $deactivatedDate;
                            $eligibleDate->modify('+90 days');
                            $today = new DateTime();
                            $retentionEligibleDate = $eligibleDate->format('M j, Y');

                            if ($today >= $eligibleDate) {
                                $retentionEligible = true;
                                $retentionDaysRemaining = 0;
                            } else {
                                $retentionDaysRemaining = max(1, (int)$today->diff($eligibleDate)->format('%a'));
                            }
                        } catch (Throwable $retentionError) {
                            $retentionEligible = false;
                            $retentionDaysRemaining = null;
                            $retentionEligibleDate = null;
                        }
                    }

                    ?>



                    <tr

                        data-live-item

                        data-status="<?= e(strtolower($r['status'])) ?>"

                        data-search="<?= e(strtolower(

                            ($r['full_name'] ?? '') . ' ' .

                            ($r['email'] ?? '') . ' ' .

                            ($r['contact_number'] ?? '') . ' ' .

                            ($r['address'] ?? '')

                        )) ?>"

                    >



                        <!-- NAME -->



                        <td>



                            <div class="parishioner-name">



                                <?php if ($profileImage): ?>



                                    <img

                                        class="parishioner-avatar"

                                        src="<?= e($profileImage) ?>"

                                        alt=""

                                    >



                                <?php else: ?>



                                    <div

                                        class="

                                            parishioner-avatar

                                            parishioner-avatar-fallback

                                        "

                                    >

                                        <?= e($initial) ?>

                                    </div>



                                <?php endif; ?>



                                <div>



                                    <b>

                                        <?= e($r['full_name']) ?>

                                    </b>



                                    <br>



                                    <span class="muted">

                                        <?= e($r['address'] ?? '') ?>

                                    </span>



                                </div>



                            </div>



                        </td>



                        <!-- CONTACT -->



                        <td>



                            <?= e($r['email']) ?>



                            <br>



                            <?= e($r['contact_number']) ?>



                        </td>



                        <!-- BIRTHDAY -->



                        <td>



                            <?php if (!empty($r['birthday'])): ?>



                                <?= e(

                                    date(

                                        'M j, Y',

                                        strtotime($r['birthday'])

                                    )

                                ) ?>



                            <?php else: ?>



                                <span class="muted">

                                    Not provided

                                </span>



                            <?php endif; ?>



                            <br>



                            <?= e($r['gender'] ?? '') ?>



                        </td>



                        <!-- JOINED -->



                        <td>



                            <?= e(

                                date(

                                    'M j, Y',

                                    strtotime($r['created_at'])

                                )

                            ) ?>



                        </td>



                        <!-- APPOINTMENTS -->



                        <td>

                            <?= (int)$r['appointment_count'] ?>

                        </td>



                        <!-- STATUS -->



                        <td>



                            <span class="badge">

                                <?= e($r['status']) ?>

                            </span>

                            <?php if (($r['status'] ?? '') !== 'active' && !empty($r['deactivated_at'])): ?>
                                <div class="retention-info">
                                    Deactivated: <strong><?= e(date('M j, Y', strtotime($r['deactivated_at']))) ?></strong><br>
                                    <?php if ($retentionEligible): ?>
                                        <span class="retention-ready">90-day retention completed — eligible for deletion.</span>
                                    <?php else: ?>
                                        <span class="<?= $retentionDaysRemaining <= 14 ? 'retention-soon' : '' ?>">
                                            <?= (int)$retentionDaysRemaining ?> day(s) remaining · eligible <?= e($retentionEligibleDate ?? '') ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if (!empty($r['deactivation_reason'])): ?><br>Reason: <?= e($r['deactivation_reason']) ?><?php endif; ?>
                                </div>
                            <?php endif; ?>



                        </td>



                        <!-- ACTIONS -->



                        <td>



                            <div class="user-actions">



                                <button

                                    type="button"

                                    class="btn light small user-edit-button"



                                    data-id="<?= (int)$r['id'] ?>"



                                    data-first="<?= e(

                                        $r['first_name'] ?? ''

                                    ) ?>"



                                    data-middle="<?= e(

                                        $r['middle_name'] ?? ''

                                    ) ?>"



                                    data-last="<?= e(

                                        $r['last_name'] ?? ''

                                    ) ?>"



                                    data-email="<?= e(

                                        $r['email'] ?? ''

                                    ) ?>"



                                    data-contact="<?= e(

                                        $r['contact_number'] ?? ''

                                    ) ?>"



                                    data-province-code="<?= e(

                                        $r['province_code'] ?? ''

                                    ) ?>"



                                    data-province="<?= e(

                                        $r['province'] ?? ''

                                    ) ?>"



                                    data-city-code="<?= e(

                                        $r['city_municipality_code'] ?? ''

                                    ) ?>"



                                    data-city="<?= e(

                                        $r['city_municipality'] ?? ''

                                    ) ?>"



                                    data-barangay-code="<?= e(

                                        $r['barangay_code'] ?? ''

                                    ) ?>"



                                    data-barangay="<?= e(

                                        $r['barangay'] ?? ''

                                    ) ?>"



                                    data-street="<?= e(

                                        $r['street_purok'] ?? ''

                                    ) ?>"



                                    data-birthday="<?= e(

                                        $r['birthday'] ?? ''

                                    ) ?>"



                                    data-gender="<?= e(

                                        $r['gender'] ?? ''

                                    ) ?>"

                                >

                                    Edit

                                </button>



                                <?php if (($r['status'] ?? '') === 'active'): ?>
                                    <button type="button" class="btn light small user-deactivate-button" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['full_name'] ?? 'Parishioner') ?>">Deactivate</button>
                                <?php else: ?>
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <button type="submit" class="btn light small">Restore</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($retentionEligible): ?>
                                    <button type="button" class="btn light small user-delete-button" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['full_name'] ?? 'Parishioner') ?>">Delete</button>
                                <?php elseif (($r['status'] ?? '') !== 'active'): ?>
                                    <button type="button" class="btn light small" disabled title="Available after the 90-day retention period">Delete</button>
                                <?php endif; ?>
                            </div>

                        </td>



                    </tr>



                <?php endforeach; ?>



            </tbody>



        </table>



    </section>



</main>

</div>



<!-- =========================================================

     EDIT PARISHIONER MODAL

     ========================================================= -->



<div

    class="user-edit-modal"

    id="userEditModal"

    aria-hidden="true"

>



    <div class="user-edit-dialog">



        <button

            type="button"

            class="user-edit-close"

            id="userEditClose"

            aria-label="Close"

        >

            ×

        </button>



        <div class="eyebrow">

            Parishioner account

        </div>



        <h2>

            Edit parishioner

        </h2>



        <p class="user-edit-description">

            Changes made here will also appear in the

            parishioner's profile.

        </p>



        <form

            method="post"

            class="form-grid"

            id="userEditForm"

        >



            <?= csrf_field() ?>



            <input

                type="hidden"

                name="action"

                value="edit"

            >



            <input

                type="hidden"

                name="id"

                id="editUserId"

            >



            <!-- NAME -->



            <label class="field">



                <span>

                    First name *

                </span>



                <input

                    type="text"

                    name="first_name"

                    id="editFirstName"

                    required

                >



            </label>



            <label class="field">



                <span>

                    Middle name

                </span>



                <input

                    type="text"

                    name="middle_name"

                    id="editMiddleName"

                >



            </label>



            <label class="field full">



                <span>

                    Last name *

                </span>



                <input

                    type="text"

                    name="last_name"

                    id="editLastName"

                    required

                >



            </label>



            <!-- CONTACT -->



            <label class="field">



                <span>

                    Email *

                </span>



                <input

                    type="email"

                    name="email"

                    id="editEmail"

                    required

                    pattern="[A-Za-z0-9._%+\\-]+@(gmail\\.com|yahoo\\.com|outlook\\.com)"

                >



            </label>



            <label class="field">



                <span>

                    Contact number *

                </span>



                <input

                    type="tel"

                    name="contact_number"

                    id="editContact"

                    required

                    inputmode="numeric"

                    maxlength="11"

                    pattern="09[0-9]{9}"

                >



            </label>



            <!-- ADDRESS -->



            <div class="field full">



                <span>

                    Address

                </span>



                <div

                    class="address-fields"

                    id="editAddressSelector"

                    data-address-selector

                >



                    <label class="field">



                        <span>

                            Province *

                        </span>



                        <select

                            name="province_code"

                            id="editProvinceCode"

                            data-province

                            required

                        >

                            <option value="">

                                Select province

                            </option>

                        </select>



                    </label>



                    <label class="field">



                        <span>

                            City / Municipality *

                        </span>



                        <select

                            name="city_municipality_code"

                            id="editCityCode"

                            data-city

                            required

                        >

                            <option value="">

                                Select city / municipality

                            </option>

                        </select>



                    </label>



                    <label class="field">



                        <span>

                            Barangay *

                        </span>



                        <select

                            name="barangay_code"

                            id="editBarangayCode"

                            data-barangay

                            required

                        >

                            <option value="">

                                Select barangay

                            </option>

                        </select>



                    </label>



                    <label class="field">



                        <span>

                            Purok / Street / House No. *

                        </span>



                        <input

                            type="text"

                            name="street_purok"

                            id="editStreet"

                            required

                        >



                    </label>



                    <input

                        type="hidden"

                        name="province"

                        id="editProvince"

                        data-province-name

                    >



                    <input

                        type="hidden"

                        name="city_municipality"

                        id="editCity"

                        data-city-name

                    >



                    <input

                        type="hidden"

                        name="barangay"

                        id="editBarangay"

                        data-barangay-name

                    >



                    <div

                        class="address-help"

                        data-address-status

                    ></div>



                </div>



            </div>



            <!-- PERSONAL DETAILS -->



            <label class="field">



                <span>

                    Birthday *

                </span>



                <input

                    type="date"

                    name="birthday"

                    id="editBirthday"

                    max="<?= date('Y-m-d') ?>"

                    required

                >



            </label>



            <label class="field">



                <span>

                    Gender *

                </span>



                <select

                    name="gender"

                    id="editGender"

                    required

                >



                    <option value="">

                        Select gender

                    </option>



                    <option value="Male">

                        Male

                    </option>



                    <option value="Female">

                        Female

                    </option>



                    <option value="Other">

                        Other

                    </option>



                </select>



            </label>



            <div class="field full user-edit-actions">



                <button

                    type="button"

                    class="btn light"

                    id="userEditCancel"

                >

                    Cancel

                </button>



                <button

                    type="submit"

                    class="btn"

                >

                    Save changes

                </button>



            </div>



        </form>



    </div>



</div>



<!-- DEACTIVATE PARISHIONER MODAL -->
<div class="user-deactivate-modal" id="userDeactivateModal" aria-hidden="true">
  <div class="user-deactivate-dialog">
    <button type="button" class="user-edit-close" id="userDeactivateClose" aria-label="Close">×</button>
    <div class="eyebrow">Parishioner account</div>
    <h2>Deactivate parishioner?</h2>
    <p>The parishioner will no longer be able to sign in. Their information will be retained for 90 days and the account can be restored during the retention period.</p>
    <div class="user-delete-name" id="userDeactivateName">Parishioner</div>
    <form method="post" id="userDeactivateForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="toggle">
      <input type="hidden" name="id" id="deactivateUserId">
      <label class="field" style="margin-top:16px"><span>Reason for deactivation *</span><textarea name="deactivation_reason" id="deactivationReason" required maxlength="255" placeholder="Enter the reason for deactivating this account..."></textarea></label>
      <div class="user-deactivate-actions"><button type="button" class="btn light" id="userDeactivateCancel">Cancel</button><button type="submit" class="btn" id="userDeactivateConfirm">Deactivate account</button></div>
    </form>
  </div>
</div>

<!-- DELETE PARISHIONER MODAL -->
<div class="user-delete-modal" id="userDeleteModal" aria-hidden="true">
  <div class="user-delete-dialog">
    <button type="button" class="user-edit-close" id="userDeleteClose" aria-label="Close">×</button>
    <div class="eyebrow">Parishioner account</div>
    <h2>Delete parishioner?</h2>
    <p class="user-delete-description">This account has completed the 90-day retention period. Confirm permanent deletion below.</p>
    <div class="user-delete-name" id="userDeleteName">Parishioner</div>
    <p class="user-delete-warning">If the account is still linked to protected parish records, deletion will be stopped safely and the account will remain deactivated.</p>
    <form method="post" id="userDeleteForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" id="deleteUserId">
      <div class="user-delete-actions">
        <button type="button" class="btn light" id="userDeleteCancel">Cancel</button>
        <button type="submit" class="btn user-delete-confirm" id="userDeleteConfirm">Delete parishioner</button>
      </div>
    </form>
  </div>
</div>

<script src="../assets/js/script.js"></script>



<script src="../assets/js/address-selector.js"></script>



<script>

document.addEventListener('DOMContentLoaded', function () {



    const modal = document.getElementById('userEditModal');



    const closeButton =

        document.getElementById('userEditClose');



    const cancelButton =

        document.getElementById('userEditCancel');



    const buttons =

        document.querySelectorAll('.user-edit-button');



    const id =

        document.getElementById('editUserId');



    const first =

        document.getElementById('editFirstName');



    const middle =

        document.getElementById('editMiddleName');



    const last =

        document.getElementById('editLastName');



    const email =

        document.getElementById('editEmail');



    const contact =

        document.getElementById('editContact');



    const provinceCode =

        document.getElementById('editProvinceCode');



    const province =

        document.getElementById('editProvince');



    const cityCode =

        document.getElementById('editCityCode');



    const city =

        document.getElementById('editCity');



    const barangayCode =

        document.getElementById('editBarangayCode');



    const barangay =

        document.getElementById('editBarangay');



    const street =

        document.getElementById('editStreet');



    const birthday =

        document.getElementById('editBirthday');



    const gender =

        document.getElementById('editGender');



    const addressSelector =

        document.getElementById('editAddressSelector');



    function closeModal() {



        modal.classList.remove('is-open');



        modal.setAttribute(

            'aria-hidden',

            'true'

        );



        document.body.style.overflow = '';

    }



    buttons.forEach(function (button) {



        button.addEventListener(

            'click',

            function () {



                id.value =

                    button.dataset.id || '';



                first.value =

                    button.dataset.first || '';



                middle.value =

                    button.dataset.middle || '';



                last.value =

                    button.dataset.last || '';



                email.value =

                    button.dataset.email || '';



                contact.value =

                    button.dataset.contact || '';



                street.value =

                    button.dataset.street || '';



                birthday.value =

                    button.dataset.birthday || '';



                gender.value =

                    button.dataset.gender || '';



                province.value =

                    button.dataset.province || '';



                city.value =

                    button.dataset.city || '';



                barangay.value =

                    button.dataset.barangay || '';



                /*

                 * Address selector script reads these values.

                 */

                addressSelector.dataset.provinceCode =

                    button.dataset.provinceCode || '';



                addressSelector.dataset.cityCode =

                    button.dataset.cityCode || '';



                addressSelector.dataset.barangayCode =

                    button.dataset.barangayCode || '';



                /*

                 * Set values directly too.

                 * address-selector.js can then refresh them.

                 */

                provinceCode.value =

                    button.dataset.provinceCode || '';



                cityCode.value =

                    button.dataset.cityCode || '';



                barangayCode.value =

                    button.dataset.barangayCode || '';



                modal.classList.add('is-open');



                modal.setAttribute(

                    'aria-hidden',

                    'false'

                );



                document.body.style.overflow =

                    'hidden';

            }

        );

    });



    closeButton.addEventListener(

        'click',

        closeModal

    );



    cancelButton.addEventListener(

        'click',

        closeModal

    );



    modal.addEventListener(

        'click',

        function (event) {



            if (event.target === modal) {

                closeModal();

            }

        }

    );



    document.addEventListener(

        'keydown',

        function (event) {



            if (

                event.key === 'Escape' &&

                modal.classList.contains('is-open')

            ) {

                closeModal();

            }

        }

    );



    contact.addEventListener(

        'input',

        function () {



            this.value =

                this.value

                    .replace(/[^0-9]/g, '')

                    .slice(0, 11);

        }

    );



});

</script>



<script>
document.addEventListener('DOMContentLoaded',function(){
 const modal=document.getElementById('userDeactivateModal'),idField=document.getElementById('deactivateUserId'),nameBox=document.getElementById('userDeactivateName'),reason=document.getElementById('deactivationReason'),closeButton=document.getElementById('userDeactivateClose'),cancelButton=document.getElementById('userDeactivateCancel'),form=document.getElementById('userDeactivateForm'),confirmButton=document.getElementById('userDeactivateConfirm');
 function closeDeactivate(){modal.classList.remove('is-open');modal.setAttribute('aria-hidden','true');document.body.style.overflow='';reason.value='';}
 document.querySelectorAll('.user-deactivate-button').forEach(function(btn){btn.addEventListener('click',function(){idField.value=btn.dataset.id||'';nameBox.textContent=btn.dataset.name||'Parishioner';modal.classList.add('is-open');modal.setAttribute('aria-hidden','false');document.body.style.overflow='hidden';setTimeout(function(){reason.focus();},50);});});
 closeButton.addEventListener('click',closeDeactivate);cancelButton.addEventListener('click',closeDeactivate);modal.addEventListener('click',function(e){if(e.target===modal)closeDeactivate();});document.addEventListener('keydown',function(e){if(e.key==='Escape'&&modal.classList.contains('is-open'))closeDeactivate();});form.addEventListener('submit',function(){confirmButton.disabled=true;confirmButton.textContent='Deactivating...';});
});
</script>

<script>
document.addEventListener('DOMContentLoaded',function(){
 const modal=document.getElementById('userDeleteModal'),idField=document.getElementById('deleteUserId'),nameBox=document.getElementById('userDeleteName'),closeButton=document.getElementById('userDeleteClose'),cancelButton=document.getElementById('userDeleteCancel'),form=document.getElementById('userDeleteForm'),confirmButton=document.getElementById('userDeleteConfirm');
 function closeDelete(){modal.classList.remove('is-open');modal.setAttribute('aria-hidden','true');document.body.style.overflow='';}
 document.querySelectorAll('.user-delete-button').forEach(function(btn){btn.addEventListener('click',function(){idField.value=btn.dataset.id||'';nameBox.textContent=btn.dataset.name||'Parishioner';modal.classList.add('is-open');modal.setAttribute('aria-hidden','false');document.body.style.overflow='hidden';});});
 closeButton.addEventListener('click',closeDelete);cancelButton.addEventListener('click',closeDelete);modal.addEventListener('click',function(e){if(e.target===modal)closeDelete();});document.addEventListener('keydown',function(e){if(e.key==='Escape'&&modal.classList.contains('is-open'))closeDelete();});
 form.addEventListener('submit',function(){confirmButton.disabled=true;confirmButton.textContent='Deleting...';});
});
</script>

</body>

</html>