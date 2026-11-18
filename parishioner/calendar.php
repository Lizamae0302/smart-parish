<?php

declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

$u = current_user();

/*
|--------------------------------------------------------------------------
| TIMEZONE
|--------------------------------------------------------------------------
*/

date_default_timezone_set('Asia/Manila');

$parishToday = date('Y-m-d');
$parishMonth = date('Y-m');


/*
|--------------------------------------------------------------------------
| SELECTED MONTH
|--------------------------------------------------------------------------
*/

$ym = isset($_GET['month'])
    ? trim((string)$_GET['month'])
    : $parishMonth;

if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
    $ym = $parishMonth;
}

/*
|--------------------------------------------------------------------------
| VALIDATE MONTH
|--------------------------------------------------------------------------
*/

$monthTimestamp = strtotime($ym . '-01');

if ($monthTimestamp === false) {
    $ym = $parishMonth;
    $monthTimestamp = strtotime($ym . '-01');
}

if ($monthTimestamp === false) {
    $monthTimestamp = time();
    $ym = date('Y-m', $monthTimestamp);
}


/*
|--------------------------------------------------------------------------
| MONTH INFORMATION
|--------------------------------------------------------------------------
*/

$start = date(
    'Y-m-01',
    $monthTimestamp
);

$end = date(
    'Y-m-t',
    $monthTimestamp
);

$prev = date(
    'Y-m',
    strtotime('-1 month', $monthTimestamp)
);

$next = date(
    'Y-m',
    strtotime('+1 month', $monthTimestamp)
);

$days = (int)date(
    't',
    $monthTimestamp
);

$offset =
    (int)date(
        'N',
        $monthTimestamp
    ) - 1;

$pageTitle = date(
    'F Y',
    $monthTimestamp
);

$eyebrow = 'Calendar';

$today = $parishToday;

$viewingCurrentMonth =
    $ym === $parishMonth;


/*
|--------------------------------------------------------------------------
| HTML ESCAPE
|--------------------------------------------------------------------------
*/

if (!function_exists('e')) {

    function e(mixed $value): string
    {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES,
            'UTF-8'
        );
    }
}


/*
|--------------------------------------------------------------------------
| TIME FORMATTER
|--------------------------------------------------------------------------
*/

if (!function_exists('calTime')) {

    function calTime(
        mixed $startTime,
        mixed $endTime = null
    ): string {

        $startTime = trim(
            (string)$startTime
        );

        $endTime = trim(
            (string)$endTime
        );

        if ($startTime === '') {
            return 'Time not specified';
        }

        $startTimestamp =
            strtotime($startTime);

        if ($startTimestamp === false) {
            return $startTime;
        }

        $value = date(
            'g:i A',
            $startTimestamp
        );

        if ($endTime !== '') {

            $endTimestamp =
                strtotime($endTime);

            if ($endTimestamp !== false) {

                $value .=
                    ' – ' .
                    date(
                        'g:i A',
                        $endTimestamp
                    );
            }
        }

        return $value;
    }
}


/*
|--------------------------------------------------------------------------
| APPROVED APPOINTMENTS
|--------------------------------------------------------------------------
*/

$approved = [];

$stmt = $pdo->prepare("
    SELECT
        a.id,
        a.user_id,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.status,
        s.name AS title
    FROM appointments a
    INNER JOIN services s
        ON s.id = a.service_id
    WHERE a.appointment_date BETWEEN ? AND ?
      AND a.status = 'approved'
    ORDER BY
        a.appointment_date ASC,
        a.start_time ASC
");

$stmt->execute([
    $start,
    $end
]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

    $dateKey = trim(
        (string)(
            $row['appointment_date']
            ?? ''
        )
    );

    if ($dateKey === '') {
        continue;
    }

    $approved[$dateKey][] =
        $row;
}


/*
|--------------------------------------------------------------------------
| CURRENT USER PENDING APPOINTMENTS
|--------------------------------------------------------------------------
*/

$pending = [];

$stmt = $pdo->prepare("
    SELECT
        a.id,
        a.user_id,
        a.appointment_date,
        a.start_time,
        a.end_time,
        a.status,
        s.name AS title
    FROM appointments a
    INNER JOIN services s
        ON s.id = a.service_id
    WHERE a.user_id = ?
      AND a.appointment_date BETWEEN ? AND ?
      AND a.status = 'pending'
    ORDER BY
        a.appointment_date ASC,
        a.start_time ASC
");

$stmt->execute([
    (int)$u['id'],
    $start,
    $end
]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

    $dateKey = trim(
        (string)(
            $row['appointment_date']
            ?? ''
        )
    );

    if ($dateKey === '') {
        continue;
    }

    $pending[$dateKey][] =
        $row;
}


/*
|--------------------------------------------------------------------------
| PARISH EVENTS
|--------------------------------------------------------------------------
*/

$events = [];

$stmt = $pdo->prepare("
    SELECT
        id,
        event_date,
        title,
        start_time,
        end_time,
        category,
        description
    FROM events
    WHERE event_date BETWEEN ? AND ?
    ORDER BY
        event_date ASC,
        start_time ASC,
        title ASC
");

$stmt->execute([
    $start,
    $end
]);

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

    $dateKey = trim(
        (string)(
            $row['event_date']
            ?? ''
        )
    );

    if ($dateKey === '') {
        continue;
    }

    $events[$dateKey][] =
        $row;
}


/*
|--------------------------------------------------------------------------
| MASS SCHEDULE
|--------------------------------------------------------------------------
*/

require_once '../config/calendar_mass.php';

$masses = calendar_mass_entries(
    $pdo,
    $start,
    $end
);

if (!is_array($masses)) {
    $masses = [];
}


/*
|--------------------------------------------------------------------------
| BUILD COMPLETE SCHEDULE
|--------------------------------------------------------------------------
*/

$dates = array_unique(
    array_merge(
        array_keys($masses),
        array_keys($events),
        array_keys($approved),
        array_keys($pending)
    )
);

sort($dates);

$schedule = [];


foreach ($dates as $date) {

    $date = (string)$date;

    $schedule[$date] = [];


    /*
    |--------------------------------------------------------------------------
    | MASSES
    |--------------------------------------------------------------------------
    */

    foreach (
        $masses[$date] ?? []
        as $mass
    ) {

        $language = trim(
            (string)(
                $mass['language']
                ?? ''
            )
        );

        $schedule[$date][] = [

            'type' =>
                'mass',

            'title' =>
                trim(
                    (string)(
                        $mass['title']
                        ?? 'Holy Mass'
                    )
                ),

            'time' =>
                calTime(
                    $mass['start_time']
                    ?? '',
                    $mass['end_time']
                    ?? ''
                ),

            'meta' =>
                $language !== ''
                    ? 'Holy Mass · ' .
                        $language
                    : 'Holy Mass',

            'description' =>
                'Booking unavailable during this Mass',

            'url' =>
                ''
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | EVENTS
    |--------------------------------------------------------------------------
    */

    foreach (
        $events[$date] ?? []
        as $event
    ) {

        $category = trim(
            (string)(
                $event['category']
                ?? ''
            )
        );

        $description = trim(
            (string)(
                $event['description']
                ?? ''
            )
        );

        $schedule[$date][] = [

            'type' =>
                'event',

            'title' =>
                trim(
                    (string)(
                        $event['title']
                        ?? 'Parish event'
                    )
                ),

            'time' =>
                calTime(
                    $event['start_time']
                    ?? '',
                    $event['end_time']
                    ?? ''
                ),

            'meta' =>
                $category !== ''
                    ? $category
                    : 'Parish event',

            'description' =>
                $description,

            'url' =>
                ''
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | APPROVED APPOINTMENTS
    |--------------------------------------------------------------------------
    */

    foreach (
        $approved[$date] ?? []
        as $appointment
    ) {

        $mine =
            (int)(
                $appointment['user_id']
                ?? 0
            )
            ===
            (int)$u['id'];

        $schedule[$date][] = [

            'type' =>
                'approved',

            'title' =>
                trim(
                    (string)(
                        $appointment['title']
                        ?? 'Appointment'
                    )
                ),

            'time' =>
                calTime(
                    $appointment['start_time']
                    ?? '',
                    $appointment['end_time']
                    ?? ''
                ),

            'meta' =>
                $mine
                    ? 'Your approved appointment'
                    : 'Booked / unavailable',

            'description' =>
                '',

            'url' =>
                $mine
                    ? 'appointment-details.php?id=' .
                        (int)$appointment['id']
                    : ''
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | PENDING APPOINTMENTS
    |--------------------------------------------------------------------------
    */

    foreach (
        $pending[$date] ?? []
        as $appointment
    ) {

        $schedule[$date][] = [

            'type' =>
                'pending',

            'title' =>
                trim(
                    (string)(
                        $appointment['title']
                        ?? 'Appointment'
                    )
                ),

            'time' =>
                calTime(
                    $appointment['start_time']
                    ?? '',
                    $appointment['end_time']
                    ?? ''
                ),

            'meta' =>
                'Your appointment · Pending approval',

            'description' =>
                '',

            'url' =>
                'appointment-details.php?id=' .
                (int)$appointment['id']
        ];
    }
}

?>
<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>
    <?= e($pageTitle) ?> | Calendar
</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css?v=20261025"
>

<style>

/* =========================================================
   CALENDAR CARD
   ========================================================= */

.calendar-card {
    overflow: hidden;
}


/* =========================================================
   MONTH NAVIGATION
   ========================================================= */

.calendar-actions {
    display: flex;

    align-items: center;

    gap: 10px;

    flex-wrap: wrap;

    margin-bottom: 16px;
}


.calendar-actions .btn {
    text-decoration: none;
}


.btn.today-active {
    color: #FFFEFA;

    background: #B58B2A;

    border-color: #B58B2A;
}


/* =========================================================
   LEGEND
   ========================================================= */

.calendar-legend {
    display: flex;

    align-items: center;

    gap: 14px;

    flex-wrap: wrap;

    margin-bottom: 18px;

    color: #755719;

    font-size: 12px;
}


.calendar-legend span {
    display: flex;

    align-items: center;

    gap: 6px;
}


.calendar-legend i {
    display: inline-block;

    width: 11px;
    height: 11px;

    flex: 0 0 11px;

    background: #E5ECE8;

    border-radius: 50%;
}


.calendar-legend i.mass {
    background: #9CBDD9;
}


.calendar-legend i.booked {
    background: #D4BB91;
}


.calendar-legend i.pending {
    background: #E5CD74;
}


/* =========================================================
   CALENDAR GRID
   ========================================================= */

.calendar-grid {
    display: grid;

    grid-template-columns:
        repeat(
            7,
            minmax(0, 1fr)
        );

    gap: 8px;
}


.calendar-weekday {
    padding: 7px 4px;

    color: #755719;

    font-size: 12px;
    font-weight: 800;

    text-align: center;

    text-transform: uppercase;

    letter-spacing: .04em;
}


/* =========================================================
   DAY
   ========================================================= */

.calendar-grid .day {
    position: relative;

    min-width: 0;
    min-height: 112px;

    padding: 10px;

    overflow: hidden;

    background: #FFFEFA;

    border: 1px solid #F0DFA5;

    border-radius: 12px;

    cursor: pointer;

    box-sizing: border-box;

    transition:
        border-color .18s ease,
        box-shadow .18s ease,
        transform .18s ease,
        background .18s ease;
}


.calendar-grid .day:hover {
    border-color: #C9A646;

    box-shadow:
        0 7px 18px
        rgba(59, 42, 31, .08);

    transform:
        translateY(-1px);
}


.calendar-grid .day.empty {
    min-height: 112px;

    background: transparent;

    border-color: transparent;

    box-shadow: none;

    cursor: default;
}


.calendar-grid .day.empty:hover {
    transform: none;
}


/* =========================================================
   TODAY
   ========================================================= */

.calendar-grid .day.is-today {
    background: #FFF9ED;

    border-color: #B58B2A;

    box-shadow:
        0 8px 22px
        rgba(181, 139, 42, .12);
}


.day-number {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    min-width: 30px;
    height: 30px;

    padding: 0 7px;

    color: #3B2A1F;

    border-radius: 999px;

    box-sizing: border-box;

    font-size: 13px;
    font-weight: 800;
}


.today-number {
    color: #FFFEFA;

    background: #B58B2A;
}


.today-badge {
    position: absolute;

    top: 10px;
    right: 10px;

    padding: 4px 7px;

    color: #755719;

    background: #FFFEFA;

    border: 1px solid #DFC56F;

    border-radius: 999px;

    font-size: 9px;
    font-weight: 800;

    letter-spacing: .06em;

    text-transform: uppercase;
}


/* =========================================================
   EVENT LABELS
   ========================================================= */

.event-dot {
    display: block;

    margin-top: 6px;

    padding: 5px 7px;

    overflow: hidden;

    border-radius: 7px;

    color: #3B2A1F;

    font-size: 10px;
    font-weight: 600;

    line-height: 1.25;

    white-space: nowrap;

    text-overflow: ellipsis;
}


.event-dot.mass {
    color: #173653;

    background: #DCE8F3;
}


.event-dot.parish {
    background: #E5ECE8;
}


.event-dot.booked {
    background: #EEE6D8;
}


.event-dot.pending {
    background: #F5E8B9;
}


/* =========================================================
   MORE COUNT
   ========================================================= */

.cal-count {
    position: absolute;

    right: 8px;
    bottom: 7px;

    color: #755719;

    font-size: 9px;
    font-weight: 700;
}


/* =========================================================
   MOBILE DOTS
   ========================================================= */

.mobile-cal-dots {
    display: none;
}


/* =========================================================
   MODAL BACKDROP
   ========================================================= */

.day-modal-backdrop {
    position: fixed;

    inset: 0;

    display: none;

    align-items: center;
    justify-content: center;

    padding: 18px;

    background:
        rgba(
            255,
            254,
            250,
            .78
        );

    backdrop-filter:
        blur(8px);

    -webkit-backdrop-filter:
        blur(8px);

    z-index: 1200;
}


.day-modal-backdrop.open {
    display: flex;
}


/* =========================================================
   MODAL
   ========================================================= */

.day-modal {
    width:
        min(
            650px,
            100%
        );

    max-height:
        calc(
            100vh - 36px
        );

    padding: 24px;

    overflow-y: auto;

    background: #FFFEFA;

    border: 1px solid #E7CF82;

    border-radius: 22px;

    box-shadow:
        0 24px 70px
        rgba(59, 42, 31, .22);

    box-sizing: border-box;
}


.day-modal-head {
    display: flex;

    align-items: flex-start;
    justify-content: space-between;

    gap: 16px;

    margin-bottom: 10px;
}


.day-modal-head h2 {
    margin: 3px 0 0;

    color: #3B2A1F;
}


.day-close {
    display: flex;

    align-items: center;
    justify-content: center;

    width: 38px;
    height: 38px;

    flex: 0 0 38px;

    padding: 0;

    color: #3B2A1F;

    background: #F6E8C8;

    border: 0;

    border-radius: 50%;

    cursor: pointer;

    font-size: 20px;
}


.day-close:hover {
    background: #F0DFA5;
}


/* =========================================================
   MODAL SCHEDULE
   ========================================================= */

.schedule-item {
    padding: 15px 0;

    border-top: 1px solid #EEE5D9;
}


.schedule-item:first-child {
    border-top: 0;
}


.schedule-type {
    display: inline-flex;

    align-items: center;

    padding: 4px 8px;

    color: #3B2A1F;

    background: #E5ECE8;

    border-radius: 999px;

    font-size: 9px;
    font-weight: 800;

    letter-spacing: .07em;

    text-transform: uppercase;
}


.schedule-type.mass {
    color: #173653;

    background: #DCE8F3;
}


.schedule-type.event {
    background: #E5ECE8;
}


.schedule-type.approved {
    background: #EEE6D8;
}


.schedule-type.pending {
    background: #F5E8B9;
}


.schedule-item h3 {
    margin: 8px 0 5px;

    color: #3B2A1F;

    font-size: 16px;
}


.schedule-meta {
    display: flex;

    align-items: center;

    gap: 8px;

    flex-wrap: wrap;

    color: #6F6A63;

    font-size: 12px;
}


.schedule-item p {
    margin: 8px 0 0;

    color: #5A4030;

    font-size: 13px;

    line-height: 1.6;
}


.empty-schedule {
    padding: 25px 0;

    color: #77736C;

    text-align: center;
}


/* =========================================================
   TABLET / MOBILE
   ========================================================= */

@media (max-width: 760px) {

    .calendar-card {
        padding-left: 8px;
        padding-right: 8px;
    }


    .calendar-grid {
        gap: 4px;
    }


    .calendar-weekday {
        padding: 5px 0;

        font-size: 9px;
    }


    .calendar-grid .day {
        display: flex;

        flex-direction: column;

        align-items: center;
        justify-content: flex-start;

        gap: 5px;

        min-height: 62px;
        height: 62px;

        padding: 5px 2px;

        border-radius: 9px;
    }


    .calendar-grid .day.empty {
        min-height: 62px;
        height: 62px;
    }


    .day-number {
        min-width: 25px;
        width: 25px;
        height: 25px;

        padding: 0;

        font-size: 11px;
    }


    .calendar-grid .day .event-dot,
    .calendar-grid .day .cal-count,
    .calendar-grid .day .today-badge {
        display: none !important;
    }


    .calendar-grid
    .day
    .mobile-cal-dots {
        display: flex;

        align-items: center;
        justify-content: center;

        gap: 3px;

        width: 100%;

        min-height: 7px;
    }


    .mobile-cal-dots i {
        display: block;

        width: 6px;
        height: 6px;

        flex: 0 0 6px;

        background: #9DB9AD;

        border-radius: 50%;
    }


    .mobile-cal-dots i.mass {
        background: #9CBDD9;
    }


    .mobile-cal-dots i.parish {
        background: #9DB9AD;
    }


    .mobile-cal-dots i.booked {
        background: #D4BB91;
    }


    .mobile-cal-dots i.pending {
        background: #E5CD74;
    }


    .day-modal {
        padding: 18px;

        border-radius: 18px;
    }
}


/* =========================================================
   SMALL MOBILE
   ========================================================= */

@media (max-width: 520px) {

    .calendar-actions {
        gap: 6px;
    }


    .calendar-actions .btn {
        flex: 1;

        min-width: 0;

        padding: 9px 7px;

        font-size: 10px;

        text-align: center;
    }


    .calendar-legend {
        gap: 8px 10px;

        font-size: 9px;
    }


    .calendar-legend span:last-child {
        width: 100%;
    }


    .calendar-grid {
        gap: 3px;
    }


    .calendar-weekday {
        font-size: 8px;
    }


    .calendar-grid .day {
        min-height: 57px;
        height: 57px;

        border-radius: 7px;
    }


    .calendar-grid .day.empty {
        min-height: 57px;
        height: 57px;
    }


    .day-modal-backdrop {
        padding: 10px;
    }


    .day-modal {
        max-height:
            calc(
                100vh - 20px
            );

        padding: 16px;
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


        <!-- =================================================
             MONTH NAVIGATION
             ================================================= -->

        <div class="calendar-actions">

            <a
                class="btn light"
                href="?month=<?= e($prev) ?>"
            >
                ← Previous
            </a>


            <a
                class="btn light <?= $viewingCurrentMonth ? 'today-active' : '' ?>"
                href="?month=<?= e($parishMonth) ?>"
            >
                Today
            </a>


            <a
                class="btn light"
                href="?month=<?= e($next) ?>"
            >
                Next →
            </a>

        </div>


        <!-- =================================================
             CALENDAR
             ================================================= -->

        <section class="card calendar-card">


            <!-- =============================================
                 LEGEND
                 ============================================= -->

            <div class="calendar-legend">

                <span>

                    <i class="parish"></i>

                    Parish event

                </span>


                <span>

                    <i class="mass"></i>

                    Holy Mass

                </span>


                <span>

                    <i class="booked"></i>

                    Approved / booked

                </span>


                <span>

                    <i class="pending"></i>

                    Your pending request

                </span>


                <span>
                    Click a day to view the schedule
                </span>

            </div>


            <!-- =============================================
                 CALENDAR GRID
                 ============================================= -->

            <div class="calendar-grid">


                <?php

                $weekdays = [
                    'Mon',
                    'Tue',
                    'Wed',
                    'Thu',
                    'Fri',
                    'Sat',
                    'Sun'
                ];

                foreach ($weekdays as $weekday):

                ?>

                    <div class="calendar-weekday">

                        <?= e($weekday) ?>

                    </div>

                <?php endforeach; ?>


                <!-- =========================================
                     EMPTY DAYS BEFORE MONTH
                     ========================================= -->

                <?php

                for (
                    $i = 0;
                    $i < $offset;
                    $i++
                ):

                ?>

                    <div
                        class="day empty"
                        aria-hidden="true"
                    ></div>

                <?php endfor; ?>


                <!-- =========================================
                     MONTH DAYS
                     ========================================= -->

                <?php

                for (
                    $dayNumber = 1;
                    $dayNumber <= $days;
                    $dayNumber++
                ):

                    /*
                    |--------------------------------------------------------------------------
                    | IMPORTANT
                    |--------------------------------------------------------------------------
                    | No ->format() is used here.
                    |--------------------------------------------------------------------------
                    */

                    $date =
                        $ym .
                        '-' .
                        str_pad(
                            (string)$dayNumber,
                            2,
                            '0',
                            STR_PAD_LEFT
                        );

                    $isToday =
                        $date === $today;

                    $daySchedule =
                        $schedule[$date]
                        ?? [];

                    $count =
                        count(
                            $daySchedule
                        );

                ?>

                    <div
                        class="day <?= $isToday ? 'is-today' : '' ?>"
                        data-date="<?= e($date) ?>"
                        tabindex="0"
                        role="button"
                        aria-label="View schedule for <?= e($date) ?>"
                    >


                        <!-- ================================
                             DAY NUMBER
                             ================================ -->

                        <strong
                            class="day-number <?= $isToday ? 'today-number' : '' ?>"
                        >

                            <?= (int)$dayNumber ?>

                        </strong>


                        <?php if ($isToday): ?>

                            <span class="today-badge">
                                Today
                            </span>

                        <?php endif; ?>


                        <?php

                        $shown = 0;

                        ?>


                        <!-- ================================
                             MASSES
                             ================================ -->

                        <?php

                        foreach (
                            $masses[$date] ?? []
                            as $mass
                        ):

                            if ($shown >= 2) {
                                break;
                            }

                            $shown++;

                            $massTime =
                                calTime(
                                    $mass['start_time']
                                    ?? ''
                                );

                            $massTitle =
                                trim(
                                    (string)(
                                        $mass['title']
                                        ?? 'Holy Mass'
                                    )
                                );

                        ?>

                            <span class="event-dot mass">

                                <?= e(
                                    $massTime .
                                    ' · ' .
                                    $massTitle
                                ) ?>

                            </span>

                        <?php endforeach; ?>


                        <!-- ================================
                             EVENTS
                             ================================ -->

                        <?php

                        foreach (
                            $events[$date] ?? []
                            as $event
                        ):

                            if ($shown >= 2) {
                                break;
                            }

                            $shown++;

                            $eventStart =
                                trim(
                                    (string)(
                                        $event['start_time']
                                        ?? ''
                                    )
                                );

                            $eventPrefix =
                                '';

                            if ($eventStart !== '') {

                                $eventPrefix =
                                    calTime(
                                        $eventStart
                                    )
                                    .
                                    ' · ';
                            }

                            $eventTitle =
                                trim(
                                    (string)(
                                        $event['title']
                                        ?? 'Parish event'
                                    )
                                );

                        ?>

                            <span class="event-dot parish">

                                <?= e(
                                    $eventPrefix .
                                    $eventTitle
                                ) ?>

                            </span>

                        <?php endforeach; ?>


                        <!-- ================================
                             APPROVED
                             ================================ -->

                        <?php

                        foreach (
                            $approved[$date] ?? []
                            as $appointment
                        ):

                            if ($shown >= 2) {
                                break;
                            }

                            $shown++;

                        ?>

                            <span class="event-dot booked">

                                <?= e(
                                    calTime(
                                        $appointment['start_time']
                                        ?? ''
                                    )
                                    .
                                    ' · '
                                    .
                                    (
                                        $appointment['title']
                                        ?? 'Booked'
                                    )
                                ) ?>

                            </span>

                        <?php endforeach; ?>


                        <!-- ================================
                             PENDING
                             ================================ -->

                        <?php

                        foreach (
                            $pending[$date] ?? []
                            as $appointment
                        ):

                            if ($shown >= 2) {
                                break;
                            }

                            $shown++;

                        ?>

                            <span class="event-dot pending">

                                <?= e(
                                    calTime(
                                        $appointment['start_time']
                                        ?? ''
                                    )
                                    .
                                    ' · Pending'
                                ) ?>

                            </span>

                        <?php endforeach; ?>


                        <!-- ================================
                             MOBILE DOTS
                             ================================ -->

                        <span
                            class="mobile-cal-dots"
                            aria-hidden="true"
                        >

                            <?php
                            if (
                                !empty(
                                    $masses[$date]
                                )
                            ):
                            ?>

                                <i class="mass"></i>

                            <?php endif; ?>


                            <?php
                            if (
                                !empty(
                                    $events[$date]
                                )
                            ):
                            ?>

                                <i class="parish"></i>

                            <?php endif; ?>


                            <?php
                            if (
                                !empty(
                                    $approved[$date]
                                )
                            ):
                            ?>

                                <i class="booked"></i>

                            <?php endif; ?>


                            <?php
                            if (
                                !empty(
                                    $pending[$date]
                                )
                            ):
                            ?>

                                <i class="pending"></i>

                            <?php endif; ?>

                        </span>


                        <!-- ================================
                             MORE
                             ================================ -->

                        <?php if ($count > 2): ?>

                            <span class="cal-count">

                                +<?= (int)($count - 2) ?>
                                more

                            </span>

                        <?php endif; ?>


                    </div>

                <?php endfor; ?>


            </div>

        </section>


        <!-- =================================================
             DAY MODAL
             ================================================= -->

        <div
            class="day-modal-backdrop"
            id="dayModal"
            aria-hidden="true"
        >

            <div
                class="day-modal"
                role="dialog"
                aria-modal="true"
                aria-labelledby="dayModalTitle"
            >

                <div class="day-modal-head">

                    <div>

                        <div class="eyebrow">
                            Parish schedule
                        </div>

                        <h2 id="dayModalTitle"></h2>

                    </div>


                    <button
                        class="day-close"
                        id="dayModalClose"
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
   PHP SCHEDULE → JAVASCRIPT
   ========================================================= */

const scheduleData =
<?= json_encode(
    $schedule,
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT |
    JSON_UNESCAPED_UNICODE
) ?: '{}' ?>;


/* =========================================================
   ELEMENTS
   ========================================================= */

const dayModal =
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

const dayModalClose =
    document.getElementById(
        'dayModalClose'
    );


/* =========================================================
   ESCAPE HTML
   ========================================================= */

function escapeHtml(value) {

    const div =
        document.createElement(
            'div'
        );

    div.textContent =
        value ?? '';

    return div.innerHTML;
}


/* =========================================================
   TYPE LABEL
   ========================================================= */

function scheduleTypeLabel(type) {

    switch (type) {

        case 'mass':
            return 'Holy Mass';

        case 'event':
            return 'Parish event';

        case 'pending':
            return 'Pending';

        case 'approved':
            return 'Approved / booked';

        default:
            return 'Schedule';
    }
}


/* =========================================================
   FORMAT DATE TITLE
   ========================================================= */

function formatCalendarDate(date) {

    const parts =
        String(date)
            .split('-');

    if (parts.length !== 3) {
        return date;
    }

    const year =
        Number(parts[0]);

    const month =
        Number(parts[1]);

    const day =
        Number(parts[2]);

    const dateObject =
        new Date(
            year,
            month - 1,
            day
        );

    return dateObject.toLocaleDateString(
        undefined,
        {
            weekday: 'long',
            month: 'long',
            day: 'numeric',
            year: 'numeric'
        }
    );
}


/* =========================================================
   OPEN DAY MODAL
   ========================================================= */

function openDay(date) {

    if (
        !dayModal ||
        !dayModalTitle ||
        !dayModalBody
    ) {
        return;
    }


    const rows =
        scheduleData[date]
        || [];


    dayModalTitle.textContent =
        formatCalendarDate(
            date
        );


    if (!rows.length) {

        dayModalBody.innerHTML =
            '<div class="empty-schedule">' +
                'Nothing is scheduled for this day.' +
            '</div>';

    } else {

        dayModalBody.innerHTML =
            rows
                .map(
                    item => {

                        const type =
                            String(
                                item.type
                                || ''
                            );

                        const typeLabel =
                            scheduleTypeLabel(
                                type
                            );


                        const description =
                            item.description
                                ? (
                                    '<p>' +
                                    escapeHtml(
                                        item.description
                                    ) +
                                    '</p>'
                                )
                                : '';


                        const appointmentLink =
                            item.url
                                ? (
                                    '<p>' +
                                        '<a ' +
                                            'class="btn light small" ' +
                                            'href="' +
                                                escapeHtml(
                                                    item.url
                                                ) +
                                            '">' +
                                            'View appointment' +
                                        '</a>' +
                                    '</p>'
                                )
                                : '';


                        return (
                            '<div class="schedule-item">' +

                                '<span class="schedule-type ' +
                                    escapeHtml(
                                        type
                                    ) +
                                '">' +

                                    escapeHtml(
                                        typeLabel
                                    ) +

                                '</span>' +

                                '<h3>' +

                                    escapeHtml(
                                        item.title
                                        || 'Schedule'
                                    ) +

                                '</h3>' +

                                '<div class="schedule-meta">' +

                                    '<b>' +

                                        escapeHtml(
                                            item.time
                                            || 'Time not specified'
                                        ) +

                                    '</b>' +

                                    '<span>' +

                                        escapeHtml(
                                            item.meta
                                            || ''
                                        ) +

                                    '</span>' +

                                '</div>' +

                                description +

                                appointmentLink +

                            '</div>'
                        );
                    }
                )
                .join('');
    }


    dayModal.classList.add(
        'open'
    );


    dayModal.setAttribute(
        'aria-hidden',
        'false'
    );


    document.body.style.overflow =
        'hidden';
}


/* =========================================================
   CLOSE MODAL
   ========================================================= */

function closeDay() {

    if (!dayModal) {
        return;
    }


    dayModal.classList.remove(
        'open'
    );


    dayModal.setAttribute(
        'aria-hidden',
        'true'
    );


    document.body.style.overflow =
        '';
}


/* =========================================================
   DAY CLICK
   ========================================================= */

document
    .querySelectorAll(
        '.calendar-grid .day[data-date]'
    )
    .forEach(
        day => {

            day.addEventListener(
                'click',
                function () {

                    openDay(
                        this.dataset.date
                    );
                }
            );


            day.addEventListener(
                'keydown',
                function (event) {

                    if (
                        event.key === 'Enter' ||
                        event.key === ' '
                    ) {

                        event.preventDefault();

                        openDay(
                            this.dataset.date
                        );
                    }
                }
            );
        }
    );


/* =========================================================
   CLOSE BUTTON
   ========================================================= */

if (dayModalClose) {

    dayModalClose.addEventListener(
        'click',
        closeDay
    );
}


/* =========================================================
   BACKDROP CLICK
   ========================================================= */

if (dayModal) {

    dayModal.addEventListener(
        'click',
        function (event) {

            if (
                event.target ===
                dayModal
            ) {

                closeDay();
            }
        }
    );
}


/* =========================================================
   ESCAPE KEY
   ========================================================= */

document.addEventListener(
    'keydown',
    function (event) {

        if (
            event.key === 'Escape' &&
            dayModal &&
            dayModal.classList.contains(
                'open'
            )
        ) {

            closeDay();
        }
    }
);


/* =========================================================
   MANILA TODAY
   ========================================================= */

function getManilaToday() {

    const formatter =
        new Intl.DateTimeFormat(
            'en-CA',
            {
                timeZone:
                    'Asia/Manila',

                year:
                    'numeric',

                month:
                    '2-digit',

                day:
                    '2-digit'
            }
        );


    const parts =
        formatter.formatToParts(
            new Date()
        );


    const values = {};


    parts.forEach(
        part => {

            if (
                part.type !==
                'literal'
            ) {

                values[
                    part.type
                ] =
                    part.value;
            }
        }
    );


    return (
        values.year +
        '-' +
        values.month +
        '-' +
        values.day
    );
}


/* =========================================================
   SYNC TODAY MARKER
   ========================================================= */

function syncTodayMarker() {

    const actualToday =
        getManilaToday();


    document
        .querySelectorAll(
            '.calendar-grid .day[data-date]'
        )
        .forEach(
            day => {

                const isToday =
                    day.dataset.date
                    === actualToday;


                day.classList.toggle(
                    'is-today',
                    isToday
                );


                const number =
                    day.querySelector(
                        '.day-number'
                    );


                if (number) {

                    number.classList.toggle(
                        'today-number',
                        isToday
                    );
                }


                let badge =
                    day.querySelector(
                        '.today-badge'
                    );


                if (
                    isToday &&
                    !badge
                ) {

                    badge =
                        document.createElement(
                            'span'
                        );

                    badge.className =
                        'today-badge';

                    badge.textContent =
                        'Today';

                    day.appendChild(
                        badge
                    );

                } else if (
                    !isToday &&
                    badge
                ) {

                    badge.remove();
                }
            }
        );
}


syncTodayMarker();


setInterval(
    syncTodayMarker,
    60000
);

</script>


<?php

/*
|--------------------------------------------------------------------------
| FLOATING PARISHIONER CHAT WIDGET
|--------------------------------------------------------------------------
*/

$chatWidgetPath =
    __DIR__ .
    '/includes/chat_widget.php';

if (is_file($chatWidgetPath)) {

    include $chatWidgetPath;
}

?>


</body>

</html>