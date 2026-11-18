<?php
require '../config/db.php';
require '../config/auth.php';
require '../config/mass_schedule.php';

require_role('admin', 'login.php');
date_default_timezone_set('Asia/Manila');

$error = '';
$success = '';

/* =========================================================
   POST ACTIONS
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (
            !isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf'] ?? '', (string)$_POST['csrf'])
        ) {
            throw new Exception(
                'Your form session expired. Refresh the page and try again.'
            );
        }

        $action = $_POST['action'] ?? '';

        /* -------------------------------------------------
           CREATE
        ------------------------------------------------- */
        if ($action === 'create') {

            $date = trim($_POST['date'] ?? '');
            $start = trim($_POST['start'] ?? '');
            $end = trim($_POST['end'] ?? '');
            $deadline = trim($_POST['deadline'] ?? '');
            $capacity = (int)($_POST['capacity'] ?? 0);

            if (
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ||
                $date < date('Y-m-d', strtotime('+30 days')) ||
                !preg_match('/^\d{2}:\d{2}$/', $start) ||
                !preg_match('/^\d{2}:\d{2}$/', $end) ||
                strtotime($end) - strtotime($start) !== 5400 ||
                $deadline < date('Y-m-d') ||
                $deadline > $date ||
                $capacity < 1 ||
                $capacity > 500
            ) {
                throw new Exception(
                    'Use a future date (30+ days), a 90-minute session, a valid registration deadline and capacity (1–500).'
                );
            }

            if (mass_conflict(
                $pdo,
                $date,
                $start . ':00',
                $end . ':00'
            )) {
                throw new Exception(
                    'This session overlaps Holy Mass.'
                );
            }

            $q = $pdo->prepare(
                'INSERT INTO wedding_group_schedules
                (
                    wedding_date,
                    start_time,
                    end_time,
                    capacity,
                    registration_deadline
                )
                VALUES (?, ?, ?, ?, ?)'
            );

            $q->execute([
                $date,
                $start,
                $end,
                $capacity,
                $deadline
            ]);

            $success = 'Group wedding session created.';
        }

        /* -------------------------------------------------
           UPDATE / EDIT
        ------------------------------------------------- */
        elseif ($action === 'update') {

            $id = (int)($_POST['id'] ?? 0);
            $date = trim($_POST['date'] ?? '');
            $start = trim($_POST['start'] ?? '');
            $end = trim($_POST['end'] ?? '');
            $deadline = trim($_POST['deadline'] ?? '');
            $capacity = (int)($_POST['capacity'] ?? 0);

            if ($id <= 0) {
                throw new Exception(
                    'Invalid wedding schedule.'
                );
            }

            if (
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ||
                !preg_match('/^\d{2}:\d{2}$/', $start) ||
                !preg_match('/^\d{2}:\d{2}$/', $end) ||
                strtotime($end) - strtotime($start) !== 5400 ||
                $deadline === '' ||
                $deadline > $date ||
                $capacity < 1 ||
                $capacity > 500
            ) {
                throw new Exception(
                    'Enter a valid wedding date, 90-minute session, deadline and capacity (1–500).'
                );
            }

            /*
             * Check whether the edited schedule overlaps Holy Mass.
             */
            if (mass_conflict(
                $pdo,
                $date,
                $start . ':00',
                $end . ':00'
            )) {
                throw new Exception(
                    'This session overlaps Holy Mass.'
                );
            }

            $check = $pdo->prepare(
                'SELECT id
                 FROM wedding_group_schedules
                 WHERE id = ?'
            );

            $check->execute([$id]);

            if (!$check->fetchColumn()) {
                throw new Exception(
                    'Wedding schedule not found.'
                );
            }

            $q = $pdo->prepare(
                'UPDATE wedding_group_schedules
                 SET wedding_date = ?,
                     start_time = ?,
                     end_time = ?,
                     capacity = ?,
                     registration_deadline = ?
                 WHERE id = ?'
            );

            $q->execute([
                $date,
                $start,
                $end,
                $capacity,
                $deadline,
                $id
            ]);

            $success = 'Wedding schedule updated successfully.';
        }

        /* -------------------------------------------------
           OPEN / CLOSE
        ------------------------------------------------- */
        elseif ($action === 'toggle') {

            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception(
                    'Invalid wedding schedule.'
                );
            }

            $q = $pdo->prepare(
                "UPDATE wedding_group_schedules
                 SET status =
                    IF(status = 'open', 'closed', 'open')
                 WHERE id = ?"
            );

            $q->execute([$id]);

            $success = 'Session status updated.';
        }

        /* -------------------------------------------------
           DELETE
        ------------------------------------------------- */
        elseif ($action === 'delete') {

            $id = (int)($_POST['id'] ?? 0);

            if ($id <= 0) {
                throw new Exception(
                    'Invalid wedding schedule.'
                );
            }

            $q = $pdo->prepare(
                'DELETE FROM wedding_group_schedules
                 WHERE id = ?'
            );

            $q->execute([$id]);

            $success = 'Wedding schedule deleted successfully.';
        }

    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

/* =========================================================
   LOAD WEDDING SCHEDULES
========================================================= */
$rows = $pdo->query(
    'SELECT *
     FROM wedding_group_schedules
     ORDER BY wedding_date DESC, start_time'
)->fetchAll(PDO::FETCH_ASSOC);

?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Group Wedding Schedules</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>
/* =========================================================
   PAGE COLORS
========================================================= */
.wedding-page {
    --wedding-brown: #5B4636;
    --wedding-dark: #3F3025;
    --wedding-gold: #C49A4A;
    --wedding-gold-light: #E4C77E;
    --wedding-cream: #F7F4EE;
    --wedding-white: #FFFFFF;
    --wedding-text: #2F2924;
    --wedding-muted: #756B61;
    --wedding-border: #E5DED3;
    --wedding-soft-gold: #F8F0E2;
    --wedding-red: #A6534B;
    --wedding-green: #477A5B;
}

.wedding-page [hidden] {
    display: none !important;
}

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

    line-height: 1.5;
    z-index: 1;
}

.admin-dashboard-mobile .verse-ornament {
    color: #C49A4A;
    font-size: 14px;
    flex-shrink: 0;
}

.admin-dashboard-mobile .verse-quote {
    color: #756B61;
    font-family: Georgia, "Times New Roman", serif;
    font-size: 14px;
    font-style: italic;
    line-height: 1.5;
}

.admin-dashboard-mobile .verse-reference {
    color: #8C6B36;
    font-size: 14px;
    font-weight: 600;
    white-space: nowrap;
}

.admin-dashboard-mobile .topbar > div:last-child {
    flex-shrink: 0;
}

/* =========================================================
   CARDS
========================================================= */
.wedding-admin-card {
    margin-top: 24px;
    border: 1px solid #E5D09E;
    border-radius: 22px;
    background: #FFFEFA;
    box-shadow: 0 12px 32px rgba(91, 70, 54, .08);
}

.wedding-admin-card h2 {
    color: var(--wedding-dark);
}

/* =========================================================
   CREATE FORM
========================================================= */
.wedding-admin-card .form-grid {
    gap: 16px;
}

.wedding-admin-card .field {
    color: var(--wedding-brown);
    font-weight: 700;
}

.wedding-admin-card input,
.wedding-admin-card select {
    width: 100%;
    min-height: 45px;
    margin-top: 7px;
    padding: 10px 12px;

    border: 1px solid #DDD4C8;
    border-radius: 10px;

    background: #fff;
    color: var(--wedding-text);

    font: inherit;
}

.wedding-admin-card input:focus,
.wedding-admin-card select:focus {
    border-color: var(--wedding-gold);
    outline: 3px solid rgba(196, 154, 74, .13);
}

.wedding-submit {
    min-height: 45px;
}

/* =========================================================
   TABLE
========================================================= */
.wedding-admin-card .table-wrap {
    width: 100%;
    overflow-x: auto;
}

.wedding-admin-card .table {
    width: 100%;
    min-width: 900px;
    border-collapse: collapse;
}

.wedding-admin-card .table th {
    padding: 17px 15px;

    background: #F6EBCB;
    color: #956B20;

    font-weight: 800;
    text-align: left;
}

.wedding-admin-card .table th:first-child {
    border-radius: 15px 0 0 0;
}

.wedding-admin-card .table th:last-child {
    border-radius: 0 15px 0 0;
}

.wedding-admin-card .table td {
    padding: 17px 15px;
    vertical-align: middle;

    border-bottom: 1px solid #EAD5A5;
    color: var(--wedding-text);
}

/* =========================================================
   STATUS
========================================================= */
.wedding-status {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    padding: 5px 11px;

    border-radius: 999px;

    font-size: .78rem;
    font-weight: 800;
    text-transform: capitalize;
}

.wedding-status.open {
    background: #EDF6EF;
    color: #3E7251;
}

.wedding-status.closed {
    background: #F9EEEE;
    color: #A6534B;
}

/* =========================================================
   ACTION BUTTONS
========================================================= */
.wedding-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
}

.wedding-actions form {
    display: inline-flex;
    margin: 0;
}

.wedding-actions .btn {
    min-height: 38px;
    padding: 8px 13px;

    border-radius: 10px;

    font-size: .8rem;
    font-weight: 750;

    white-space: nowrap;
}

.wedding-edit-btn {
    border: 1px solid #D8BD80 !important;
    background: #FFF9EA !important;
    color: #7A581D !important;
}

.wedding-edit-btn:hover {
    background: #F8EDCF !important;
}

.wedding-delete-btn {
    border: 1px solid #E0B7B2 !important;
    background: #FFF8F7 !important;
    color: #A6534B !important;
}

.wedding-delete-btn:hover {
    background: #FAECEA !important;
}

/* =========================================================
   MODAL BACKDROP
========================================================= */
.wedding-modal {
    position: fixed;
    inset: 0;

    z-index: 99999;

    display: flex;
    align-items: center;
    justify-content: center;

    width: 100%;
    min-height: 100dvh;

    padding: 20px;

    background: rgba(255, 253, 248, .72);

    -webkit-backdrop-filter: blur(10px);
    backdrop-filter: blur(10px);

    overflow-y: auto;
}

.wedding-modal[hidden] {
    display: none !important;
}

/* =========================================================
   MODAL PANEL
========================================================= */
.wedding-modal-panel {
    position: relative;

    width: min(100%, 540px);
    max-height: calc(100dvh - 40px);

    overflow-y: auto;

    padding: 26px;

    border: 1px solid #E2CA94;
    border-radius: 20px;

    background: #FFFEFA;

    box-shadow:
        0 25px 80px rgba(63, 48, 37, .20),
        0 5px 20px rgba(63, 48, 37, .08);
}

.wedding-modal-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;

    gap: 15px;

    margin-bottom: 8px;
}

.wedding-modal-head h2 {
    margin: 0;

    color: var(--wedding-dark);

    font-size: 1.35rem;
    font-weight: 800;
}

.wedding-modal-description {
    margin: 0 0 20px;

    color: var(--wedding-muted);

    line-height: 1.6;
}

/* =========================================================
   MODAL CLOSE X
========================================================= */
.wedding-modal-x {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    width: 38px;
    height: 38px;

    flex: 0 0 38px;

    padding: 0;

    border: 1px solid var(--wedding-border);
    border-radius: 10px;

    background: #fff;
    color: var(--wedding-brown);

    cursor: pointer;

    font-size: 18px;
}

.wedding-modal-x:hover {
    border-color: var(--wedding-gold);
    background: var(--wedding-soft-gold);
}

/* =========================================================
   EDIT FORM
========================================================= */
.wedding-modal-form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));

    gap: 15px;
}

.wedding-modal-form .field {
    display: block;

    min-width: 0;
    margin: 0;

    color: var(--wedding-brown);

    font-size: .87rem;
    font-weight: 700;
}

.wedding-modal-form .field.full {
    grid-column: 1 / -1;
}

.wedding-modal-form input {
    display: block;

    width: 100%;
    min-width: 0;
    min-height: 45px;

    margin-top: 7px;
    padding: 10px 12px;

    border: 1px solid #DDD4C8;
    border-radius: 10px;

    background: #fff;
    color: var(--wedding-text);

    font: inherit;
}

.wedding-modal-form input:focus {
    border-color: var(--wedding-gold);
    outline: 3px solid rgba(196, 154, 74, .13);
}

/* =========================================================
   MODAL BUTTONS
========================================================= */
.wedding-modal-actions {
    grid-column: 1 / -1;

    display: flex;
    justify-content: flex-end;

    gap: 10px;

    margin-top: 6px;
}

.wedding-modal-actions .btn {
    min-height: 44px;
    min-width: 115px;
}

.wedding-save-btn {
    border: 1px solid var(--wedding-brown) !important;
    background: var(--wedding-brown) !important;
    color: #fff !important;
}

.wedding-save-btn:hover {
    background: var(--wedding-dark) !important;
}

.wedding-confirm-delete {
    border: 1px solid var(--wedding-red) !important;
    background: var(--wedding-red) !important;
    color: #fff !important;
}

.wedding-confirm-delete:hover {
    background: #8F453F !important;
}

/* =========================================================
   DELETE MODAL
========================================================= */
.wedding-delete-panel {
    width: min(100%, 470px);
}

.wedding-delete-icon {
    display: flex;
    align-items: center;
    justify-content: center;

    width: 55px;
    height: 55px;

    margin-bottom: 16px;

    border-radius: 50%;

    background: #FAECEA;
    color: var(--wedding-red);

    font-size: 24px;
    font-weight: 800;
}

.wedding-delete-details {
    margin: 17px 0;
    padding: 14px 16px;

    border: 1px solid #E8D8C6;
    border-radius: 12px;

    background: #FAF7F1;
}

.wedding-delete-details strong {
    display: block;

    margin-bottom: 5px;

    color: var(--wedding-dark);
}

.wedding-delete-details span {
    color: var(--wedding-muted);
}

/* =========================================================
   NO BACKGROUND SCROLL
========================================================= */
body.wedding-modal-open {
    overflow: hidden;
}

/* =========================================================
   RESPONSIVE
========================================================= */
@media (max-width: 760px) {

    .admin-dashboard-mobile .topbar {
        align-items: flex-start;
        flex-wrap: wrap;
    }

    .admin-dashboard-mobile .topbar .dashboard-heading {
        flex-basis: 100%;
        width: 100%;
    }

    .admin-dashboard-mobile .dashboard-bible-verse {
        position: static;

        width: auto;
        max-width: 100%;

        margin: 3px 0 0;
    }

    .admin-dashboard-mobile .topbar > div:last-child {
        width: 100%;
    }

    .admin-dashboard-mobile .topbar > div:last-child .btn {
        width: 100%;
        justify-content: center;
    }

    .wedding-admin-card {
        padding: 17px 13px;
        border-radius: 17px;
    }

    .wedding-modal {
        align-items: center;
        padding: 14px;
    }

    .wedding-modal-panel {
        width: 100%;
        max-height: calc(100dvh - 28px);

        padding: 20px 17px;

        border-radius: 17px;
    }

    .wedding-modal-form {
        grid-template-columns: minmax(0, 1fr);
    }

    .wedding-modal-form .field.full,
    .wedding-modal-actions {
        grid-column: auto;
    }

    .wedding-modal-actions {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));

        width: 100%;
    }

    .wedding-modal-actions .btn {
        width: 100%;
        min-width: 0;
    }
}

@media (max-width: 430px) {

    .wedding-modal {
        padding: 10px;
    }

    .wedding-modal-panel {
        max-height: calc(100dvh - 20px);
        padding: 18px 14px;
    }

    .wedding-modal-head h2 {
        font-size: 1.15rem;
    }

    .wedding-modal-actions {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body
    data-live-role="admin"
    data-live-page="dashboard"
    class="admin-dashboard-mobile wedding-page"
>

<div class="shell">

    <?php include 'includes/sidebar.php'; ?>

    <main class="main">

        <!-- =================================================
             HEADER
        ================================================== -->
        <header class="topbar">

            <div class="dashboard-heading">

                <div class="eyebrow">
                    Wedding Management
                </div>

                <h1>Wedding Schedules</h1>

                <div class="dashboard-bible-verse">

                    <span
                        class="verse-ornament"
                        aria-hidden="true"
                    >
                        ✦
                    </span>

                    <span class="verse-quote">
                        “Be still, and know that I am God.”
                    </span>

                    <span class="verse-reference">
                        — Psalm 46:10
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

        <!-- =================================================
             NOTICES
        ================================================== -->
        <?php if ($error): ?>

            <div
                class="notice error"
                role="alert"
            >
                <?= htmlspecialchars($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($success): ?>

            <div
                class="notice"
                role="status"
            >
                <?= htmlspecialchars($success) ?>
            </div>

        <?php endif; ?>


        <!-- =================================================
             ADD GROUP WEDDING
        ================================================== -->
        <section class="card wedding-admin-card">

            <h2>Add group wedding schedule</h2>

            <form
                method="post"
                class="form-grid"
            >

                <input
                    type="hidden"
                    name="csrf"
                    value="<?= htmlspecialchars(csrf_token()) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="create"
                >

                <label class="field">
                    Wedding date

                    <input
                        type="date"
                        name="date"
                        required
                    >
                </label>

                <label class="field">
                    Start time

                    <input
                        type="time"
                        name="start"
                        required
                    >
                </label>

                <label class="field">
                    End time (90 minutes after start)

                    <input
                        type="time"
                        name="end"
                        required
                    >
                </label>

                <label class="field">
                    Couple capacity

                    <input
                        type="number"
                        name="capacity"
                        min="1"
                        max="500"
                        value="10"
                        required
                    >
                </label>

                <label class="field">
                    Registration deadline

                    <input
                        type="date"
                        name="deadline"
                        required
                    >
                </label>

                <button
                    class="btn wedding-submit"
                    type="submit"
                >
                    Create schedule
                </button>

            </form>

        </section>


        <!-- =================================================
             WEDDING SCHEDULE TABLE
        ================================================== -->
        <section class="card wedding-admin-card">

            <h2>Scheduled group weddings</h2>

            <div class="table-wrap">

                <table class="table">

                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Capacity</th>
                            <th>Deadline</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$rows): ?>

                        <tr>
                            <td
                                colspan="6"
                                class="muted"
                            >
                                No group wedding schedules yet.
                                Create one above.
                            </td>
                        </tr>

                    <?php endif; ?>


                    <?php foreach ($rows as $r): ?>

                        <?php
                        $record = [
                            'id' => (int)$r['id'],
                            'date' => $r['wedding_date'],
                            'start' => substr($r['start_time'], 0, 5),
                            'end' => substr($r['end_time'], 0, 5),
                            'capacity' => (int)$r['capacity'],
                            'deadline' => $r['registration_deadline'],
                            'status' => $r['status']
                        ];

                        $recordJson = htmlspecialchars(
                            json_encode(
                                $record,
                                JSON_HEX_APOS |
                                JSON_HEX_QUOT |
                                JSON_HEX_TAG |
                                JSON_HEX_AMP
                            ),
                            ENT_QUOTES,
                            'UTF-8'
                        );
                        ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars(
                                    $r['wedding_date']
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    substr($r['start_time'], 0, 5)
                                    . '–'
                                    . substr($r['end_time'], 0, 5)
                                ) ?>
                            </td>

                            <td>
                                <?= (int)$r['capacity'] ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $r['registration_deadline']
                                ) ?>
                            </td>

                            <td>

                                <span
                                    class="wedding-status <?= htmlspecialchars(
                                        $r['status']
                                    ) ?>"
                                >
                                    <?= htmlspecialchars(
                                        $r['status']
                                    ) ?>
                                </span>

                            </td>

                            <td>

                                <div class="wedding-actions">

                                    <!-- EDIT -->
                                    <button
                                        type="button"
                                        class="btn light wedding-edit-btn"
                                        data-wedding-edit
                                        data-record="<?= $recordJson ?>"
                                    >
                                        Edit
                                    </button>

                                    <!-- CLOSE / REOPEN -->
                                    <form method="post">

                                        <input
                                            type="hidden"
                                            name="csrf"
                                            value="<?= htmlspecialchars(
                                                csrf_token()
                                            ) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="toggle"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$r['id'] ?>"
                                        >

                                        <button
                                            class="btn light"
                                            type="submit"
                                        >
                                            <?= $r['status'] === 'open'
                                                ? 'Close'
                                                : 'Reopen' ?>
                                        </button>

                                    </form>

                                    <!-- DELETE -->
                                    <button
                                        type="button"
                                        class="btn light wedding-delete-btn"
                                        data-wedding-delete
                                        data-id="<?= (int)$r['id'] ?>"
                                        data-date="<?= htmlspecialchars(
                                            $r['wedding_date']
                                        ) ?>"
                                        data-time="<?= htmlspecialchars(
                                            substr(
                                                $r['start_time'],
                                                0,
                                                5
                                            )
                                            . ' – '
                                            . substr(
                                                $r['end_time'],
                                                0,
                                                5
                                            )
                                        ) ?>"
                                    >
                                        Delete
                                    </button>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</div>


<!-- =========================================================
     EDIT WEDDING MODAL
========================================================= -->
<div
    class="wedding-modal"
    id="weddingEditModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="weddingEditHeading"
    hidden
>

    <div class="wedding-modal-panel">

        <div class="wedding-modal-head">

            <div>
                <h2 id="weddingEditHeading">
                    Edit wedding schedule
                </h2>
            </div>

            <button
                type="button"
                class="wedding-modal-x"
                data-close-edit
                aria-label="Close edit modal"
            >
                ×
            </button>

        </div>

        <p class="wedding-modal-description">
            Update the group wedding schedule information below.
        </p>

        <form
            method="post"
            class="wedding-modal-form"
            id="weddingEditForm"
        >

            <input
                type="hidden"
                name="csrf"
                value="<?= htmlspecialchars(csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="update"
            >

            <input
                type="hidden"
                name="id"
                id="editWeddingId"
            >

            <label class="field full">
                Wedding date

                <input
                    type="date"
                    name="date"
                    id="editWeddingDate"
                    required
                >
            </label>

            <label class="field">
                Start time

                <input
                    type="time"
                    name="start"
                    id="editWeddingStart"
                    required
                >
            </label>

            <label class="field">
                End time

                <input
                    type="time"
                    name="end"
                    id="editWeddingEnd"
                    required
                >
            </label>

            <label class="field">
                Couple capacity

                <input
                    type="number"
                    name="capacity"
                    id="editWeddingCapacity"
                    min="1"
                    max="500"
                    required
                >
            </label>

            <label class="field">
                Registration deadline

                <input
                    type="date"
                    name="deadline"
                    id="editWeddingDeadline"
                    required
                >
            </label>

            <div class="wedding-modal-actions">

                <button
                    type="button"
                    class="btn light"
                    data-close-edit
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="btn wedding-save-btn"
                >
                    Save changes
                </button>

            </div>

        </form>

    </div>

</div>


<!-- =========================================================
     DELETE WEDDING MODAL
========================================================= -->
<div
    class="wedding-modal"
    id="weddingDeleteModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="weddingDeleteHeading"
    hidden
>

    <div class="wedding-modal-panel wedding-delete-panel">

        <div class="wedding-modal-head">

            <div>

                <div
                    class="wedding-delete-icon"
                    aria-hidden="true"
                >
                    !
                </div>

                <h2 id="weddingDeleteHeading">
                    Delete wedding schedule?
                </h2>

            </div>

            <button
                type="button"
                class="wedding-modal-x"
                data-close-delete
                aria-label="Close delete modal"
            >
                ×
            </button>

        </div>

        <p class="wedding-modal-description">
            Are you sure you want to delete this group wedding
            schedule? This action cannot be undone.
        </p>

        <div class="wedding-delete-details">

            <strong id="deleteWeddingDate">
                Wedding date
            </strong>

            <span id="deleteWeddingTime">
                Wedding time
            </span>

        </div>

        <form
            method="post"
            id="weddingDeleteForm"
        >

            <input
                type="hidden"
                name="csrf"
                value="<?= htmlspecialchars(csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="delete"
            >

            <input
                type="hidden"
                name="id"
                id="deleteWeddingId"
            >

            <div class="wedding-modal-actions">

                <button
                    type="button"
                    class="btn light"
                    data-close-delete
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="btn wedding-confirm-delete"
                >
                    Delete schedule
                </button>

            </div>

        </form>

    </div>

</div>


<script src="../assets/js/script.js"></script>

<script>
(() => {
    'use strict';

    /* =====================================================
       ELEMENTS
    ===================================================== */
    const editModal =
        document.getElementById('weddingEditModal');

    const deleteModal =
        document.getElementById('weddingDeleteModal');

    const editId =
        document.getElementById('editWeddingId');

    const editDate =
        document.getElementById('editWeddingDate');

    const editStart =
        document.getElementById('editWeddingStart');

    const editEnd =
        document.getElementById('editWeddingEnd');

    const editCapacity =
        document.getElementById('editWeddingCapacity');

    const editDeadline =
        document.getElementById('editWeddingDeadline');

    const deleteId =
        document.getElementById('deleteWeddingId');

    const deleteDate =
        document.getElementById('deleteWeddingDate');

    const deleteTime =
        document.getElementById('deleteWeddingTime');

    let lastFocusedElement = null;


    /* =====================================================
       OPEN MODAL
    ===================================================== */
    function openModal(modal, trigger) {

        if (!modal) {
            return;
        }

        lastFocusedElement =
            trigger || document.activeElement;

        modal.hidden = false;

        document.body.classList.add(
            'wedding-modal-open'
        );

        requestAnimationFrame(() => {

            const focusable =
                modal.querySelector(
                    'input:not([type="hidden"]), button'
                );

            if (focusable) {
                focusable.focus();
            }

        });
    }


    /* =====================================================
       CLOSE MODAL
    ===================================================== */
    function closeModal(modal) {

        if (!modal) {
            return;
        }

        modal.hidden = true;

        const anyOpen =
            !editModal.hidden ||
            !deleteModal.hidden;

        if (!anyOpen) {
            document.body.classList.remove(
                'wedding-modal-open'
            );
        }

        if (
            lastFocusedElement &&
            typeof lastFocusedElement.focus === 'function'
        ) {
            lastFocusedElement.focus();
        }
    }


    /* =====================================================
       EDIT BUTTON
    ===================================================== */
    document
        .querySelectorAll('[data-wedding-edit]')
        .forEach(button => {

            button.addEventListener('click', () => {

                let record;

                try {
                    record = JSON.parse(
                        button.dataset.record
                    );
                } catch (error) {
                    console.error(
                        'Unable to read wedding schedule.',
                        error
                    );

                    return;
                }

                editId.value =
                    record.id || '';

                editDate.value =
                    record.date || '';

                editStart.value =
                    record.start || '';

                editEnd.value =
                    record.end || '';

                editCapacity.value =
                    record.capacity || '';

                editDeadline.value =
                    record.deadline || '';

                openModal(
                    editModal,
                    button
                );

            });

        });


    /* =====================================================
       DELETE BUTTON
    ===================================================== */
    document
        .querySelectorAll('[data-wedding-delete]')
        .forEach(button => {

            button.addEventListener('click', () => {

                deleteId.value =
                    button.dataset.id || '';

                deleteDate.textContent =
                    button.dataset.date
                        ? 'Wedding date: ' +
                          button.dataset.date
                        : 'Wedding date';

                deleteTime.textContent =
                    button.dataset.time
                        ? 'Time: ' +
                          button.dataset.time
                        : '';

                openModal(
                    deleteModal,
                    button
                );

            });

        });


    /* =====================================================
       CLOSE EDIT MODAL BUTTONS
    ===================================================== */
    document
        .querySelectorAll('[data-close-edit]')
        .forEach(button => {

            button.addEventListener(
                'click',
                () => closeModal(editModal)
            );

        });


    /* =====================================================
       CLOSE DELETE MODAL BUTTONS
    ===================================================== */
    document
        .querySelectorAll('[data-close-delete]')
        .forEach(button => {

            button.addEventListener(
                'click',
                () => closeModal(deleteModal)
            );

        });


    /* =====================================================
       CLICK OUTSIDE MODAL
    ===================================================== */
    editModal.addEventListener(
        'click',
        event => {

            if (event.target === editModal) {
                closeModal(editModal);
            }

        }
    );

    deleteModal.addEventListener(
        'click',
        event => {

            if (event.target === deleteModal) {
                closeModal(deleteModal);
            }

        }
    );


    /* =====================================================
       ESCAPE KEY
    ===================================================== */
    document.addEventListener(
        'keydown',
        event => {

            if (event.key !== 'Escape') {
                return;
            }

            if (!deleteModal.hidden) {
                closeModal(deleteModal);
                return;
            }

            if (!editModal.hidden) {
                closeModal(editModal);
            }

        }
    );


    /* =====================================================
       AUTOMATICALLY SET END TIME TO +90 MINUTES
       WHEN START TIME IS CHANGED IN EDIT MODAL
    ===================================================== */
    editStart.addEventListener(
        'change',
        () => {

            if (!editStart.value) {
                return;
            }

            const parts =
                editStart.value.split(':');

            const hours =
                Number(parts[0]);

            const minutes =
                Number(parts[1]);

            if (
                Number.isNaN(hours) ||
                Number.isNaN(minutes)
            ) {
                return;
            }

            let totalMinutes =
                (hours * 60) +
                minutes +
                90;

            totalMinutes =
                totalMinutes % (24 * 60);

            const endHours =
                Math.floor(
                    totalMinutes / 60
                );

            const endMinutes =
                totalMinutes % 60;

            editEnd.value =
                String(endHours).padStart(2, '0') +
                ':' +
                String(endMinutes).padStart(2, '0');

        }
    );

})();
</script>

</body>
</html>