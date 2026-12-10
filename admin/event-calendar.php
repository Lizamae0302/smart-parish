<?php

require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');
$u = current_user();

$parishTz = new DateTimeZone('Asia/Manila');
$parishNow = new DateTimeImmutable('now', $parishTz);
$parishToday = $parishNow->format('Y-m-d');
$parishMonth = $parishNow->format('Y-m');

/*
|--------------------------------------------------------------------------
| ADD / EDIT / DELETE EVENT
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? 'add';
    $id = (int)($_POST['id'] ?? 0);

    /*
    |--------------------------------------------------------------------------
    | DELETE EVENT
    |--------------------------------------------------------------------------
    */

    if ($action === 'delete' && $id) {

        $stmt = $pdo->prepare("SELECT title FROM events WHERE id = ?");
        $stmt->execute([$id]);
        $event = $stmt->fetch();

        if ($event) {

            $pdo->prepare("DELETE FROM events WHERE id = ?")
                ->execute([$id]);

            log_activity(
                $pdo,
                $u['id'],
                'Deleted event',
                $event['title'] . ' - Event #' . $id
            );

            flash('success', 'Event deleted successfully.');

        } else {

            flash('error', 'Event not found.');

        }

    }

    /*
    |--------------------------------------------------------------------------
    | ADD / EDIT EVENT
    |--------------------------------------------------------------------------
    */

    else {

        $title = trim($_POST['title'] ?? '');
        $date = trim($_POST['event_date'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $description = trim($_POST['description'] ?? '');

        $startTime = trim($_POST['start_time'] ?? '');
        $endTime = trim($_POST['end_time'] ?? '');

        if (!$title || !$date) {

            flash(
                'error',
                'Title and event date are required.'
            );

        } elseif (
            ($startTime && !$endTime) ||
            (!$startTime && $endTime)
        ) {

            flash(
                'error',
                'Enter both a start and end time so booking availability can be protected.'
            );

        } elseif (
            $startTime &&
            $endTime &&
            $endTime <= $startTime
        ) {

            flash(
                'error',
                'Event end time must be later than its start time.'
            );

        } else {

            /*
            |--------------------------------------------------------------------------
            | CHECK APPOINTMENT CONFLICT
            |--------------------------------------------------------------------------
            */

            $conflict = null;

            if ($startTime && $endTime) {

                $q = $pdo->prepare("
                    SELECT
                        a.reference_no,
                        a.start_time,
                        a.end_time,
                        s.name AS service_name
                    FROM appointments a
                    JOIN services s
                        ON s.id = a.service_id
                    WHERE
                        a.appointment_date = ?
                        AND a.status IN ('pending','approved')
                        AND a.start_time < ?
                        AND a.end_time > ?
                    ORDER BY a.start_time
                    LIMIT 1
                ");

                $q->execute([
                    $date,
                    $endTime,
                    $startTime
                ]);

                $conflict = $q->fetch();
            }

            if ($conflict) {

                flash(
                    'error',
                    'Cannot save this event because it overlaps appointment ' .
                    $conflict['reference_no'] .
                    ' (' . $conflict['service_name'] . ') from ' .
                    date(
                        'g:i A',
                        strtotime($conflict['start_time'])
                    ) .
                    ' to ' .
                    date(
                        'g:i A',
                        strtotime($conflict['end_time'])
                    ) .
                    '.'
                );

            } else {

                /*
                |--------------------------------------------------------------------------
                | EDIT EVENT
                |--------------------------------------------------------------------------
                */

                if ($action === 'edit' && $id) {

                    $stmt = $pdo->prepare("
                        UPDATE events
                        SET
                            title = ?,
                            description = ?,
                            event_date = ?,
                            start_time = ?,
                            end_time = ?,
                            category = ?
                        WHERE id = ?
                    ");

                    $stmt->execute([
                        $title,
                        $description,
                        $date,
                        $startTime ?: null,
                        $endTime ?: null,
                        $category,
                        $id
                    ]);

                    log_activity(
                        $pdo,
                        $u['id'],
                        'Updated event',
                        $title . ' - Event #' . $id
                    );

                    flash(
                        'success',
                        'Event updated successfully.'
                    );

                }

                /*
                |--------------------------------------------------------------------------
                | ADD EVENT
                |--------------------------------------------------------------------------
                */

                else {

                    $stmt = $pdo->prepare("
                        INSERT INTO events (
                            title,
                            description,
                            event_date,
                            start_time,
                            end_time,
                            category
                        )
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");

                    $stmt->execute([
                        $title,
                        $description,
                        $date,
                        $startTime ?: null,
                        $endTime ?: null,
                        $category
                    ]);

                    log_activity(
                        $pdo,
                        $u['id'],
                        'Added event',
                        $title
                    );

                    flash(
                        'success',
                        'Event added. Its scheduled time is now blocked from parishioner bookings.'
                    );
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | REDIRECT
    |--------------------------------------------------------------------------
    */

    $redirectMonth = $_GET['month'] ?? '';

    if (
        !preg_match('/^\d{4}-\d{2}$/', $redirectMonth)
    ) {
        $redirectMonth = $parishMonth;
    }

    redirect(
        'event-calendar.php?month=' .
        urlencode($redirectMonth)
    );
}


/*
|--------------------------------------------------------------------------
| MONTH
|--------------------------------------------------------------------------
*/

$month = $_GET['month'] ?? $parishMonth;

/*
 * Validate both the format and the actual month value.
 * This prevents invalid dates from being interpreted as a
 * Unix timestamp (which can cause the calendar to show 1970).
 */
if (
    !is_string($month) ||
    !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)
) {
    $month = $parishMonth;
}

$calendarMonth = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $month . '-01',
    $parishTz
);

$dateErrors = DateTimeImmutable::getLastErrors();

if (
    $calendarMonth === false ||
    ($dateErrors !== false &&
        ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
) {
    $month = $parishMonth;
    $calendarMonth = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $month . '-01',
        $parishTz
    );
}

$first = $calendarMonth->format('Y-m-d');
$days = (int)$calendarMonth->format('t');
$offset = (int)$calendarMonth->format('N');
$start = $first;
$end = $calendarMonth->format('Y-m-t');


/*
|--------------------------------------------------------------------------
| PARISH EVENTS
|--------------------------------------------------------------------------
*/

$s = $pdo->prepare("
    SELECT *
    FROM events
    WHERE event_date BETWEEN ? AND ?
    ORDER BY event_date, start_time, title
");

$s->execute([
    $start,
    $end
]);

$all = $s->fetchAll();

$ev = [];

foreach ($all as $r) {
    $ev[$r['event_date']][] = $r;
}


/*
|--------------------------------------------------------------------------
| MASS SCHEDULES
|--------------------------------------------------------------------------
*/

require_once '../config/calendar_mass.php';

$masses = calendar_mass_entries(
    $pdo,
    $start,
    $end
);


/*
|--------------------------------------------------------------------------
| CALENDAR NAVIGATION
|--------------------------------------------------------------------------
*/

$prev = $calendarMonth->modify('-1 month')->format('Y-m');
$next = $calendarMonth->modify('+1 month')->format('Y-m');

$today = $parishToday;


/*
|--------------------------------------------------------------------------
| TIME LABEL
|--------------------------------------------------------------------------
*/

function tlabel($start, $end = null)
{
    if (!$start) {
        return 'Time not specified';
    }

    $value = date(
        'g:i A',
        strtotime($start)
    );

    if ($end) {
        $value .= ' – ' . date(
            'g:i A',
            strtotime($end)
        );
    }

    return $value;
}

?>

<!doctype html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width,initial-scale=1"
>

<title>Event Calendar</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css"
>

<style>

/* =========================================================
   CALENDAR ACTIONS
========================================================= */

.calendar-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 16px;
}

.calendar-nav {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.calendar-add {
    margin-left: auto;
    white-space: nowrap;
}


/* =========================================================
   CALENDAR
========================================================= */

.calendar-grid .day {
    position: relative;
    min-height: 125px;
    cursor: pointer;
    transition: .18s ease;
}

.calendar-grid .day:not(.empty):hover {
    border-color: #9b8d79;
    box-shadow: 0 7px 18px rgba(26,35,50,.08);
    transform: translateY(-1px);

}

.calendar-grid .day.is-today {
    background: #f1eadf;
    border-color: #1a2332;
}

.cal-count {
    position: absolute;
    right: 8px;
    top: 8px;
    font-size: 10px;
    padding: 4px 7px;
    border-radius: 999px;
    background: #1a2332;
    color: #fff;
}

.event-dot {
    display: block;
    margin-top: 6px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.event-dot.parish-event {
    background: #e5ece8;
}

.event-dot.booking {
    background: #eee6d8;
}

.event-dot.mass-event {
    background: #dce8f3;
    color: #173653;
}

.today-number {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 31px;
    height: 31px;
    border-radius: 50%;
    background: #1a2332;
    color: #fff;
}


/* =========================================================
   CALENDAR KEY
========================================================= */

.calendar-key {
    display: flex;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 14px;
    font-size: 12px;
    color: #77736c;
}

.calendar-key span {
    display: flex;
    align-items: center;
    gap: 6px;
}

.calendar-key i {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #e5ece8;
    border: 1px solid #c9d4ce;
}

.calendar-key i.mass {
    background: #dce8f3;
    border-color: #b6cede;
}

.calendar-key i.booking {
    background: #eee6d8;
    border-color: #d9cbb6;
}


/* =========================================================
   LAYOUT
========================================================= */

.schedule-layout {
    display: grid;
    grid-template-columns:
        minmax(300px, 380px)
        minmax(0, 1fr);
    gap: 18px;
    align-items: start;
}

.schedule-calendar,
.events-panel {
    min-width: 0;
}


/* =========================================================
   EVENTS PANEL
========================================================= */

.events-panel-head {
    display: flex;
    align-items: end;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}

.events-panel-head h2 {
    margin: 0;
}

.event-list {
    display: grid;
    gap: 12px;
    margin-top: 14px;
}

.event-card {
    border: 1px solid #e8dfd2;
    border-radius: 16px;
    padding: 16px;
    background: #fffdf9;
    transition:
        transform .2s ease,
        box-shadow .2s ease,
        border-color .2s ease;
}

.event-card:hover {
    border-color: #dbcba9;
    box-shadow: 0 7px 20px rgba(90,64,48,.07);
    
}

.event-card-top {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    align-items: start;
}

.event-card h3 {
    margin: 0 0 4px;
    font-size: 16px;
}

.event-card .event-time {
    font-weight: 700;
    font-size: 13px;
}

.event-card .event-category {
    font-size: 12px;
    color: #77736c;
    margin-top: 3px;
}

.event-card .event-desc {
    font-size: 13px;
    color: #6f6a63;
    margin: 8px 0 0;
    line-height: 1.55;
}


/* =========================================================
   EVENT ACTION BUTTONS
========================================================= */

.event-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 14px;
}

.event-actions form {
    margin: 0;
}

.event-actions .btn {
    min-width: 86px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

/* Edit button */

.event-edit-btn {
    background: #b4872d;
    border-color: #b4872d;
    color: #fff;
}

.event-edit-btn:hover {
    background: #98701f;
    border-color: #98701f;
    color: #fff;
}


/* =========================================================
   SEARCH
========================================================= */

.events-panel .live-filter-bar {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 8px;
    align-items: end;
}

.events-panel .live-search-field {
    grid-column: 1 / -1;
}

.events-panel .live-filter-meta {
    align-self: center;
}

.events-panel .live-empty-card {
    padding: 18px;
    border: 1px dashed #ddd2c3;
    border-radius: 14px;
    color: #77736c;
    text-align: center;
}


/* =========================================================
   ADD / EDIT MODALS
========================================================= */

.event-modal {
    position: fixed;
    inset: 0;
    background: rgba(255, 254, 254, 0.57);
    backdrop-filter: blur(3px);
  -webkit-backdrop-filter: blur(3px); 
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    z-index: 11000;
}



.event-modal.open {
    display: flex;
}

.event-dialog {
    width: min(720px, 100%);
    max-height: 90vh;
    overflow-y: auto;
    background: #fffdf9;
    border: 1px solid #e5dccf;
    border-radius: 22px;
    padding: 24px;
    box-shadow:
        0 24px 70px rgba(0,0,0,.22);
    animation: eventModalOpen .2s ease;
}

@keyframes eventModalOpen {
    from {
        opacity: 0;
        transform: translateY(12px) scale(.98);
    }

    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.event-modal-head {
    display: flex;
    align-items: start;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 18px;
}

.event-modal-head h2 {
    margin: 3px 0 0;
}

.event-modal-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    flex-wrap: wrap;
}


/* =========================================================
   CLOSE BUTTON
========================================================= */

.day-close {
    border: 0;
    background: #f1eadf;
    width: 38px;
    height: 38px;
    min-width: 38px;
    border-radius: 50%;
    cursor: pointer;
    font-size: 20px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}


/* =========================================================
   DAY MODAL
========================================================= */

.day-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(18,24,33,.48);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    z-index: 1000;
   
}

.day-modal-backdrop.open {
    display: flex;
}

.day-modal {
    width: min(680px,100%);
    max-height: 85vh;
    overflow: auto;
    background: #fffdf9;
    border: 1px solid #e5dccf;
    border-radius: 22px;
    padding: 24px;
    box-shadow:
        0 24px 70px rgba(0,0,0,.22);
}

.day-modal-head {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    align-items: start;
}

.day-modal-head h2 {
    margin: 3px 0 0;
}

.schedule-item {
    padding: 14px 0;
    border-top: 1px solid #eee5d9;
}

.schedule-item:first-child {
    border-top: 0;
}

.schedule-meta {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin: 6px 0;
    color: #6f6a63;
    font-size: 13px;
}

.schedule-type {
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .08em;
    font-weight: 700;
    background: #e5ece8;
    padding: 4px 7px;
    border-radius: 999px;
}

.schedule-type.booking {
    background: #eee6d8;
}

.schedule-type.mass {
    background: #dce8f3;
    color: #173653;
}

.schedule-item p {
    margin: 7px 0 0;
}

.empty-schedule {
    padding: 20px 0;
    color: #77736c;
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
   RESPONSIVE
========================================================= */

.mobile-cal-dots {
    display: none;
}

@media (max-width:1050px) {

    .schedule-layout {
        grid-template-columns:
            320px
            minmax(0,1fr);
    }
}

@media (max-width:900px) {

    .schedule-layout {
        display: flex;
        flex-direction: column;
    }

    .schedule-calendar {
        order: 1;
        width: 100%;
    }

    .events-panel {
        order: 2;
        width: 100%;
    }
}

@media (max-width:760px) {

    .calendar-grid {
        grid-template-columns:
            repeat(7,minmax(0,1fr));
        gap: 4px;
    }

    .calendar-grid .day {
        min-width: 0;
        min-height: 62px;
        height: 62px;
        padding: 5px 2px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: flex-start;
        gap: 5px;
        overflow: hidden;
        border-radius: 9px;
    }

    .calendar-grid .day.empty {
        background: transparent;
        border-color: transparent;
        box-shadow: none;
    }

    .calendar-grid .day strong {
        font-size: 12px;
        line-height: 24px;
        min-height: 24px;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .calendar-grid .day .today-number {
        width: 25px;
        min-width: 25px;
        height: 25px;
        padding: 0;
        border-radius: 50%;
        font-size: 12px;
    }

    .calendar-grid .day .event-dot,
    .calendar-grid .day .cal-count,
    .calendar-grid .day .today-badge {
        display: none !important;
    }

    .calendar-grid .day .mobile-cal-dots {
        display: flex;
        justify-content: center;
        align-items: center;
        gap: 3px;
        min-height: 7px;
        margin: 0;
        width: 100%;
    }

    .mobile-cal-dots i {
        display: block;
        width: 6px;
        height: 6px;
        flex: 0 0 6px;
        border-radius: 50%;
        background: #9db9ad;
    }

    .mobile-cal-dots i.mass {
        background: #9cbdd9;
    }

    .mobile-cal-dots i.parish {
        background: #9db9ad;
    }

    .mobile-cal-dots i.booked {
        background: #d4bb91;
    }
}

@media (max-width:700px) {

    .calendar-actions {
        align-items: stretch;
        flex-direction: column;
    }

    .calendar-nav {
        width: 100%;
    }

    .calendar-nav .btn {
        flex: 1;
        text-align: center;
        padding-left: 10px;
        padding-right: 10px;
    }

    .calendar-add {
        margin-left: 0;
        width: 100%;
    }

    .day-modal {
        padding: 18px;
        border-radius: 18px;
    }

    .event-dialog {
        padding: 18px;
        border-radius: 18px;
    }
}

@media (max-width:600px) {

    .admin-dashboard-mobile
    .topbar
    .dashboard-heading {
        flex-basis: 100%;
    }

    .admin-dashboard-mobile
    .dashboard-bible-verse {
        position: static;
        width: auto;
        max-width: 100%;
        margin: 3px 0 0;
    }

    .admin-dashboard-mobile
    .verse-quote,
    .admin-dashboard-mobile
    .verse-reference {
        font-size: 14px;
    }

    .event-card {
        padding: 15px;
    }

    .event-actions {
        display: grid;
        grid-template-columns: 1fr 1fr;
        width: 100%;
        gap: 8px;
    }

    .event-actions form {
        width: 100%;
    }

    .event-actions .btn {
        width: 100%;
        min-width: 0;
    }

    .event-modal {
        padding: 10px;
    }

    .event-dialog {
        width: 100%;
        max-height: calc(100vh - 20px);
        padding: 17px;
        border-radius: 16px;
    }

    .event-modal-actions {
        display: grid;
        grid-template-columns: 1fr 1fr;
    }

    .event-modal-actions .btn {
        width: 100%;
    }
}

@media (max-width:390px) {

    .event-actions {
        grid-template-columns: 1fr;
    }

    .event-modal-actions {
        grid-template-columns: 1fr;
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
===================================================== -->

<header class="topbar">

    <div class="dashboard-heading">

        <div class="eyebrow">
            Parish Schedules
        </div>

        <h1>
            <?= e($calendarMonth->format('F Y')) ?>
        </h1>

        <div class="dashboard-bible-verse">

            <span
                class="verse-ornament"
                aria-hidden="true"
            >
                ✦
            </span>

            <span class="verse-quote">
                “Let all your things be done with charity.”
            </span>

            <span class="verse-reference">
                — 1 Corinthians 16:14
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


<!-- =====================================================
     FLASH MESSAGES
===================================================== -->

<?php if ($m = flash('success')): ?>

    <div class="notice">
        <?= e($m) ?>
    </div>

<?php endif; ?>


<?php if ($m = flash('error')): ?>

    <div class="notice error">
        <?= e($m) ?>
    </div>

<?php endif; ?>


<!-- =====================================================
     CALENDAR ACTIONS
===================================================== -->

<div class="calendar-actions">

    <div class="calendar-nav">

        <a
            class="btn light"
            href="?month=<?= e($prev) ?>"
        >
            <span class="calendar-arrow">
                ←
            </span>

            Previous
        </a>

        <a
            class="btn"
            href="?month=<?= e($parishMonth) ?>"
        >
            Today
        </a>

        <a
            class="btn light"
            href="?month=<?= e($next) ?>"
        >
            Next

            <span class="calendar-arrow">
                →
            </span>
        </a>

    </div>

    <button
        class="btn calendar-add"
        type="button"
        id="openAddEvent"
    >
        + Add Event
    </button>

</div>


<!-- =====================================================
     MAIN LAYOUT
===================================================== -->

<div class="schedule-layout">


<!-- =====================================================
     EVENT LIST
===================================================== -->

<section
    class="card events-panel"
    data-live-scope
>

    <div class="events-panel-head">

        <div>

            <div class="eyebrow">
                This month
            </div>

            <h2>
                Parish events
            </h2>

        </div>

        <span class="muted">

            <?= count($all) ?>

            event<?= count($all) === 1 ? '' : 's' ?>

        </span>

    </div>


    <!-- SEARCH -->

    <div class="live-filter-bar">

        <label class="field live-search-field">

            Search events

            <input
                class="search"
                type="search"
                data-live-search
                placeholder="Search title, category or date..."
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


    <!-- EVENT CARDS -->

    <div
        class="event-list"
        data-live-list
    >

        <div
            data-live-empty
            class="live-empty-card"
            hidden
        >
            No events match your search.
        </div>


        <?php foreach ($all as $x): ?>

            <article
                class="event-card"
                data-live-item
                data-search="<?= e(
                    strtolower(
                        $x['title'] . ' ' .
                        ($x['category'] ?? '') . ' ' .
                        $x['event_date'] . ' ' .
                        ($x['description'] ?? '')
                    )
                ) ?>"
            >

                <div class="event-card-top">

                    <div>

                        <h3>
                            <?= e($x['title']) ?>
                        </h3>

                        <div class="event-time">

                            <?= date(
                                'M j',
                                strtotime($x['event_date'])
                            ) ?>

                            ·

                            <?= e(
                                tlabel(
                                    $x['start_time'],
                                    $x['end_time']
                                )
                            ) ?>

                        </div>

                        <?php if (!empty($x['category'])): ?>

                            <div class="event-category">
                                <?= e($x['category']) ?>
                            </div>

                        <?php endif; ?>

                    </div>

                </div>


                <?php if (!empty($x['description'])): ?>

                    <p class="event-desc">
                        <?= e($x['description']) ?>
                    </p>

                <?php endif; ?>


                <!-- ACTIONS -->

                <div class="event-actions">

                    <!-- EDIT -->

                    <button
                        type="button"
                        class="btn small event-edit-btn js-edit-event"

                        data-id="<?= (int)$x['id'] ?>"

                        data-title="<?= e(
                            $x['title']
                        ) ?>"

                        data-date="<?= e(
                            $x['event_date']
                        ) ?>"

                        data-category="<?= e(
                            $x['category'] ?? ''
                        ) ?>"

                        data-start="<?= e(
                            $x['start_time'] ?? ''
                        ) ?>"

                        data-end="<?= e(
                            $x['end_time'] ?? ''
                        ) ?>"

                        data-description="<?= e(
                            $x['description'] ?? ''
                        ) ?>"
                    >
                        Edit
                    </button>


                    <!-- DELETE -->

                    <button
                        type="button"
                        class="btn danger small js-delete-event"
                        data-id="<?= (int)$x['id'] ?>"
                        data-title="<?= e($x['title']) ?>"
                    >
                        Delete
                    </button>

                </div>

            </article>

        <?php endforeach; ?>

    </div>

</section>


<!-- =====================================================
     CALENDAR
===================================================== -->

<div class="schedule-calendar">

<section class="card">

    <div class="calendar-key">

        <span>
            <i></i>
            Parish event
        </span>

        <span>
            <i class="mass"></i>
            Holy Mass
        </span>

        <span>
            Click any day to view its schedule
        </span>

    </div>


    <div class="calendar-grid">

        <?php
        foreach (
            [
                'Mon',
                'Tue',
                'Wed',
                'Thu',
                'Fri',
                'Sat',
                'Sun'
            ] as $d
        ):
        ?>

            <b
                class="muted"
                style="text-align:center"
            >
                <?= $d ?>
            </b>

        <?php endforeach; ?>


        <?php
        for ($i = 1; $i < $offset; $i++):
        ?>

            <div class="day empty"></div>

        <?php endfor; ?>


        <?php
        for ($d = 1; $d <= $days; $d++):

            $date =
                $month . '-' .
                str_pad(
                    (string)$d,
                    2,
                    '0',
                    STR_PAD_LEFT
                );

            $count =
                count($ev[$date] ?? []) +
                count($masses[$date] ?? []);
        ?>

        <div
            class="day <?= $date === $today
                ? 'is-today'
                : '' ?>"
            data-date="<?= e($date) ?>"
        >

            <strong
                class="<?= $date === $today
                    ? 'today-number'
                    : '' ?>"
            >
                <?= $d ?>
            </strong>


            <?php if ($count): ?>

                <span class="cal-count">
                    <?= $count ?>
                </span>

            <?php endif; ?>


            <!-- MASS -->

            <?php
            foreach (
                array_slice(
                    $masses[$date] ?? [],
                    0,
                    2
                ) as $x
            ):
            ?>

                <span class="event-dot mass-event">

                    <?= e(
                        date(
                            'g:i A',
                            strtotime($x['start_time'])
                        ) .
                        ' · ' .
                        $x['title']
                    ) ?>

                </span>

            <?php endforeach; ?>


            <!-- PARISH EVENT -->

            <?php
            foreach (
                array_slice(
                    $ev[$date] ?? [],
                    0,
                    max(
                        0,
                        2 -
                        count(
                            $masses[$date] ?? []
                        )
                    )
                ) as $x
            ):
            ?>

                <span class="event-dot parish-event">

                    <?= e(
                        (
                            $x['start_time']
                            ? date(
                                'g:i A',
                                strtotime(
                                    $x['start_time']
                                )
                            ) . ' · '
                            : ''
                        ) .
                        $x['title']
                    ) ?>

                </span>

            <?php endforeach; ?>


<!-- MOBILE DOTS -->

            <span
                class="mobile-cal-dots"
                aria-hidden="true"
            >

                <?php
                if (!empty($masses[$date])):
                ?>

                    <i class="mass"></i>

                <?php endif; ?>


                <?php
                if (!empty($ev[$date])):
                ?>

                    <i class="parish"></i>

                <?php endif; ?>


            </span>


            <?php if ($count > 2): ?>

                <span
                    class="muted"
                    style="font-size:11px"
                >
                    +<?= $count - 2 ?> more
                </span>

            <?php endif; ?>

        </div>

        <?php endfor; ?>

    </div>

</section>

</div>

</div>


<!-- =====================================================
     ADD EVENT MODAL
===================================================== -->

<div
    class="event-modal"
    id="addEventModal"
    aria-hidden="true"
>

<div
    class="event-dialog"
    role="dialog"
    aria-modal="true"
    aria-labelledby="addEventTitle"
>

    <div class="event-modal-head">

        <div>

            <div class="eyebrow">
                New parish schedule
            </div>

            <h2 id="addEventTitle">
                Add event
            </h2>

        </div>

        <button
            class="day-close"
            type="button"
            id="closeAddEvent"
            aria-label="Close"
        >
            ×
        </button>

    </div>


    <form
        method="post"
        class="form-grid"
    >

        <?= csrf_field() ?>

        <input
            type="hidden"
            name="action"
            value="add"
        >


        <label class="field full">

            Title

            <input
                name="title"
                required
            >

        </label>


        <label class="field">

            Date

            <input
                type="date"
                name="event_date"
                required
            >

        </label>


        <label class="field">

            Category

            <input
                name="category"
                placeholder="Mass, meeting, feast..."
            >

        </label>


        <label class="field">

            Start

            <input
                type="time"
                name="start_time"
            >

        </label>


        <label class="field">

            End

            <input
                type="time"
                name="end_time"
            >

        </label>


        <label class="field full">

            Description

            <textarea
                name="description"
                rows="5"
            ></textarea>

        </label>


        <div class="full event-modal-actions">

            <button
                class="btn light"
                type="button"
                id="cancelAddEvent"
            >
                Cancel
            </button>

            <button
                class="btn"
                type="submit"
            >
                Add event
            </button>

        </div>

    </form>

</div>

</div>


<!-- =====================================================
     EDIT EVENT MODAL
===================================================== -->

<div
    class="event-modal"
    id="editEventModal"
    aria-hidden="true"
>

<div
    class="event-dialog"
    role="dialog"
    aria-modal="true"
    aria-labelledby="editEventTitle"
>

    <div class="event-modal-head">

        <div>

            <div class="eyebrow">
                Update parish schedule
            </div>

            <h2 id="editEventTitle">
                Edit event
            </h2>

        </div>

        <button
            class="day-close"
            type="button"
            id="closeEditEvent"
            aria-label="Close"
        >
            ×
        </button>

    </div>


    <form
        method="post"
        class="form-grid"
        id="editEventForm"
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
            id="editEventId"
        >


        <label class="field full">

            Title

            <input
                name="title"
                id="editEventTitleInput"
                required
            >

        </label>


        <label class="field">

            Date

            <input
                type="date"
                name="event_date"
                id="editEventDate"
                required
            >

        </label>


        <label class="field">

            Category

            <input
                name="category"
                id="editEventCategory"
                placeholder="Mass, meeting, feast..."
            >

        </label>


        <label class="field">

            Start

            <input
                type="time"
                name="start_time"
                id="editEventStart"
            >

        </label>


        <label class="field">

            End

            <input
                type="time"
                name="end_time"
                id="editEventEnd"
            >

        </label>


        <label class="field full">

            Description

            <textarea
                name="description"
                id="editEventDescription"
                rows="5"
            ></textarea>

        </label>


        <div class="full event-modal-actions">

            <button
                class="btn light"
                type="button"
                id="cancelEditEvent"
            >
                Cancel
            </button>

            <button
                class="btn"
                type="submit"
            >
                Save Changes
            </button>

        </div>

    </form>

</div>

</div>


<!-- =====================================================
     DELETE EVENT MODAL
===================================================== -->

<div
    class="event-modal"
    id="deleteEventModal"
    aria-hidden="true"
>

<div
    class="event-dialog"
    role="dialog"
    aria-modal="true"
    aria-labelledby="deleteEventTitle"
>

    <div class="event-modal-head">

        <div>

            <div class="eyebrow">
                Delete parish schedule
            </div>

            <h2 id="deleteEventTitle">
                Delete event?
            </h2>

        </div>

        <button
            class="day-close"
            type="button"
            id="closeDeleteEvent"
            aria-label="Close"
        >
            ×
        </button>

    </div>

    <p>
        Are you sure you want to delete
        <strong id="deleteEventName"></strong>?
        This action cannot be undone.
    </p>

    <form method="post" id="deleteEventForm">

        <?= csrf_field() ?>

        <input
            type="hidden"
            name="action"
            value="delete"
        >

        <input
            type="hidden"
            name="id"
            id="deleteEventId"
        >

        <div class="event-modal-actions">

            <button
                class="btn light"
                type="button"
                id="cancelDeleteEvent"
            >
                Cancel
            </button>

            <button
                class="btn danger"
                type="submit"
            >
                Delete Event
            </button>

        </div>

    </form>

</div>

</div>


<!-- =====================================================
     DAY SCHEDULE MODAL
===================================================== -->

<div
    class="day-modal-backdrop"
    id="dayModal"
    aria-hidden="true"
>

<div
    class="day-modal"
    role="dialog"
    aria-modal="true"
>

    <div class="day-modal-head">

        <div>

            <div class="eyebrow">
                Daily schedule
            </div>

            <h2 id="dayModalTitle"></h2>

        </div>

        <button
            class="day-close"
            type="button"
            aria-label="Close"
        >
            ×
        </button>

    </div>

    <div id="dayModalBody"></div>

</div>

</div>


</main>
</div>


<script src="../assets/js/script.js"></script>

<script>

/* =========================================================
   ADD EVENT MODAL
========================================================= */

const addEventModal =
    document.getElementById('addEventModal');

const openAddEvent =
    document.getElementById('openAddEvent');

function showAddEvent() {

    addEventModal.classList.add('open');

    addEventModal.setAttribute(
        'aria-hidden',
        'false'
    );

    const dateInput =
        addEventModal.querySelector(
            'input[name="event_date"]'
        );

    if (!dateInput.value) {
        dateInput.value =
            <?= json_encode($today) ?>;
    }

    setTimeout(() => {

        const titleInput =
            addEventModal.querySelector(
                'input[name="title"]'
            );

        if (titleInput) {
            titleInput.focus();
        }

    }, 50);
}


function hideAddEvent() {

    addEventModal.classList.remove('open');

    addEventModal.setAttribute(
        'aria-hidden',
        'true'
    );
}


openAddEvent.addEventListener(
    'click',
    showAddEvent
);


document
    .getElementById('closeAddEvent')
    .addEventListener(
        'click',
        hideAddEvent
    );


document
    .getElementById('cancelAddEvent')
    .addEventListener(
        'click',
        hideAddEvent
    );


addEventModal.addEventListener(
    'click',
    function (e) {

        if (e.target === addEventModal) {
            hideAddEvent();
        }

    }
);


/* =========================================================
   EDIT EVENT MODAL
========================================================= */

const editEventModal =
    document.getElementById(
        'editEventModal'
    );

const editEventId =
    document.getElementById(
        'editEventId'
    );

const editEventTitleInput =
    document.getElementById(
        'editEventTitleInput'
    );

const editEventDate =
    document.getElementById(
        'editEventDate'
    );

const editEventCategory =
    document.getElementById(
        'editEventCategory'
    );

const editEventStart =
    document.getElementById(
        'editEventStart'
    );

const editEventEnd =
    document.getElementById(
        'editEventEnd'
    );

const editEventDescription =
    document.getElementById(
        'editEventDescription'
    );


function normalizeTime(value) {

    if (!value) {
        return '';
    }

    /*
     * Database values may be:
     * 09:30
     * 09:30:00
     *
     * HTML time input needs HH:MM.
     */

    return String(value).substring(0, 5);
}


function showEditEvent(button) {

    editEventId.value =
        button.dataset.id || '';

    editEventTitleInput.value =
        button.dataset.title || '';

    editEventDate.value =
        button.dataset.date || '';

    editEventCategory.value =
        button.dataset.category || '';

    editEventStart.value =
        normalizeTime(
            button.dataset.start
        );

    editEventEnd.value =
        normalizeTime(
            button.dataset.end
        );

    editEventDescription.value =
        button.dataset.description || '';


    editEventModal.classList.add(
        'open'
    );

    editEventModal.setAttribute(
        'aria-hidden',
        'false'
    );


    document.body.style.overflow =
        'hidden';


    setTimeout(() => {

        editEventTitleInput.focus();

        editEventTitleInput.select();

    }, 80);
}


function hideEditEvent() {

    editEventModal.classList.remove(
        'open'
    );

    editEventModal.setAttribute(
        'aria-hidden',
        'true'
    );

    document.body.style.overflow = '';
}


document
    .querySelectorAll(
        '.js-edit-event'
    )
    .forEach(function (button) {

        button.addEventListener(
            'click',
            function () {

                showEditEvent(
                    button
                );

            }
        );

    });


document
    .getElementById(
        'closeEditEvent'
    )
    .addEventListener(
        'click',
        hideEditEvent
    );


document
    .getElementById(
        'cancelEditEvent'
    )
    .addEventListener(
        'click',
        hideEditEvent
    );


editEventModal.addEventListener(
    'click',
    function (e) {

        if (
            e.target === editEventModal
        ) {
            hideEditEvent();
            hideDeleteEvent();
        }

    }
);


/* =========================================================
   DELETE EVENT MODAL
========================================================= */

const deleteEventModal =
    document.getElementById('deleteEventModal');

const deleteEventId =
    document.getElementById('deleteEventId');

const deleteEventName =
    document.getElementById('deleteEventName');

function showDeleteEvent(button) {

    deleteEventId.value =
        button.dataset.id || '';

    deleteEventName.textContent =
        button.dataset.title || 'this event';

    deleteEventModal.classList.add('open');

    deleteEventModal.setAttribute(
        'aria-hidden',
        'false'
    );

    document.body.style.overflow = 'hidden';
}

function hideDeleteEvent() {

    deleteEventModal.classList.remove('open');

    deleteEventModal.setAttribute(
        'aria-hidden',
        'true'
    );

    document.body.style.overflow = '';
}

document
    .querySelectorAll('.js-delete-event')
    .forEach(function (button) {

        button.addEventListener(
            'click',
            function () {
                showDeleteEvent(button);
            }
        );

    });

document
    .getElementById('closeDeleteEvent')
    .addEventListener(
        'click',
        hideDeleteEvent
    );

document
    .getElementById('cancelDeleteEvent')
    .addEventListener(
        'click',
        hideDeleteEvent
    );

deleteEventModal.addEventListener(
    'click',
    function (e) {
        if (e.target === deleteEventModal) {
            hideDeleteEvent();
        }
    }
);


/* =========================================================
   DAY SCHEDULE DATA
========================================================= */

const scheduleData =
<?= json_encode(
    array_reduce(
        array_unique(
            array_merge(
                array_keys($ev),
                array_keys($masses)
            )
        ),
        function ($out, $date)
        use ($ev, $masses) {

            $out[$date] = [];

            foreach (
                $masses[$date] ?? []
                as $x
            ) {

                $out[$date][] = [
                    'type' => 'mass',
                    'title' => $x['title'],
                    'time' => tlabel(
                        $x['start_time'],
                        $x['end_time']
                    ),
                    'category' =>
                        'Holy Mass · ' .
                        $x['language'],
                    'description' =>
                        'Mass Manager schedule · Booking unavailable during this time'
                ];
            }

            foreach (
                $ev[$date] ?? []
                as $x
            ) {

                $out[$date][] = [
                    'type' => 'event',
                    'title' => $x['title'],
                    'time' => tlabel(
                        $x['start_time'],
                        $x['end_time']
                    ),
                    'category' =>
                        $x['category']
                        ?: 'Parish event',
                    'description' =>
                        $x['description']
                        ?: ''
                ];
            }

            return $out;
        },
        []
    ),
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT
) ?>;


/* =========================================================
   DAY MODAL
========================================================= */

const modal =
    document.getElementById(
        'dayModal'
    );

const dayModalTitle =
    document.getElementById(
        'dayModalTitle'
    );

const dayModalBody =
    document.getElementById(
        'dayModalBody'
    );


function esc(value) {

    const div =
        document.createElement('div');

    div.textContent =
        value ?? '';

    return div.innerHTML;
}


function openDay(date) {

    const rows =
        scheduleData[date] || [];


    dayModalTitle.textContent =
        new Date(
            date + 'T00:00:00'
        ).toLocaleDateString(
            undefined,
            {
                weekday: 'long',
                month: 'long',
                day: 'numeric',
                year: 'numeric'
            }
        );


    dayModalBody.innerHTML =
        rows.length

        ? rows.map(function (x) {

            let typeClass = '';

            if (x.type === 'mass') {
                typeClass = 'mass';
            }


            let typeName =
                'Parish event';

            if (x.type === 'mass') {
                typeName =
                    'Holy Mass';
            }


            return `
                <div class="schedule-item">

                    <span
                        class="schedule-type ${typeClass}"
                    >
                        ${typeName}
                    </span>

                    <h3>
                        ${esc(x.title)}
                    </h3>

                    <div class="schedule-meta">

                        <b>
                            ${esc(x.time)}
                        </b>

                        <span>
                            ${esc(x.category)}
                        </span>

                    </div>

                    ${
                        x.description
                        ? `
                            <p>
                                ${esc(
                                    x.description
                                )}
                            </p>
                        `
                        : ''
                    }

                    ${
                        x.url
                        ? `
                            <p>
                                <a
                                    class="btn light small"
                                    href="${x.url}"
                                >
                                    Open appointment list
                                </a>
                            </p>
                        `
                        : ''
                    }

                </div>
            `;

        }).join('')

        : `
            <div class="empty-schedule">
                No parish events or approved
                appointments scheduled for
                this day.
            </div>
        `;


    modal.classList.add('open');

    modal.setAttribute(
        'aria-hidden',
        'false'
    );
}


function closeDay() {

    modal.classList.remove('open');

    modal.setAttribute(
        'aria-hidden',
        'true'
    );
}


document
    .querySelectorAll(
        '.calendar-grid .day[data-date]'
    )
    .forEach(function (day) {

        day.addEventListener(
            'click',
            function () {

                openDay(
                    day.dataset.date
                );

            }
        );

    });


modal
    .querySelector('.day-close')
    .addEventListener(
        'click',
        closeDay
    );


modal.addEventListener(
    'click',
    function (e) {

        if (e.target === modal) {
            closeDay();
        }

    }
);


/* =========================================================
   MANILA TODAY MARKER
========================================================= */

function manilaToday() {

    const parts =
        new Intl.DateTimeFormat(
            'en-CA',
            {
                timeZone:
                    'Asia/Manila',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit'
            }
        )
        .formatToParts(
            new Date()
        );

    const value = {};

    parts.forEach(function (part) {
        value[part.type] =
            part.value;
    });

    return (
        value.year +
        '-' +
        value.month +
        '-' +
        value.day
    );
}


function syncTodayMarker() {

    const actual =
        manilaToday();


    document
        .querySelectorAll(
            '.calendar-grid .day[data-date]'
        )
        .forEach(function (day) {

            const isToday =
                day.dataset.date ===
                actual;

            day.classList.toggle(
                'is-today',
                isToday
            );

            const number =
                day.querySelector(
                    'strong'
                );

            if (number) {

                number.classList.toggle(
                    'today-number',
                    isToday
                );

            }

        });


    const todayLink =
        document.querySelector(
            '.calendar-nav a:nth-child(2)'
        );

    if (todayLink) {

        todayLink.href =
            '?month=' +
            actual.slice(0, 7);

    }
}


syncTodayMarker();

setInterval(
    syncTodayMarker,
    60000
);


/* =========================================================
   ESCAPE KEY
========================================================= */

document.addEventListener(
    'keydown',
    function (e) {

        if (e.key === 'Escape') {

            closeDay();
            hideAddEvent();
            hideEditEvent();

        }

    }
);

</script>

</body>
</html>