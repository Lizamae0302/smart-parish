<?php

declare(strict_types=1);



require '../config/db.php';

require '../config/auth.php';



require_role('parishioner', 'login.php');



$u = current_user();



/* Which list is being viewed: 'services' (default) or 'resources'. */

$view = (($_GET['view'] ?? $_POST['view'] ?? 'services') === 'resources')

    ? 'resources'

    : 'services';



if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();



    $id = (int)($_POST['id'] ?? 0);



    $s = $pdo->prepare(

        "UPDATE appointments

         SET status='cancelled'

         WHERE id=?

           AND user_id=?

           AND status IN ('pending', 'needs_action')"

    );

    $s->execute([$id, $u['id']]);



    if ($s->rowCount()) {

        $pdo->prepare(

            "INSERT INTO appointment_history

                (appointment_id, status, note, changed_by)

             VALUES

                (?, 'cancelled', 'Cancelled by parishioner', ?)"

        )->execute([$id, $u['id']]);



        flash('success', 'Appointment cancelled.');

    }



    redirect('my-appointments.php?view=' . $view);

}



/*

 * LEFT JOIN services: resource bookings made on resources.php are saved

 * with service_id = NULL, so an INNER JOIN would hide them completely.

 */

$s = $pdo->prepare(

    "SELECT

        a.*,

        s.name AS service_name,

        r.name AS resource_name

     FROM appointments a

     LEFT JOIN services s ON s.id = a.service_id

     LEFT JOIN resources r ON r.id = a.resource_id

     WHERE a.user_id = ?

     ORDER BY
         CASE
             WHEN a.status IN (
                 'pending',
                 'needs_action',
                 'resubmitted',
                 'rescheduled_pending',
                 'scheduled_pending',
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
                 'scheduled_pending',
                 'approved'
             ) THEN a.id
         END ASC,
         CASE
             WHEN a.status NOT IN (
                 'pending',
                 'needs_action',
                 'resubmitted',
                 'rescheduled_pending',
                 'scheduled_pending',
                 'approved'
             ) THEN a.id
         END DESC"

);

$s->execute([$u['id']]);

$allRows = $s->fetchAll();



/*

 * Same rule resources.php uses for "My Resource Bookings":

 * resource_id is set AND service_id is NULL.

 * Everything else is a service appointment.

 */

$serviceRows  = [];

$resourceRows = [];



foreach ($allRows as $r) {

    if (!empty($r['resource_id']) && empty($r['service_id'])) {

        $resourceRows[] = $r;

    } else {

        $serviceRows[] = $r;

    }

}



$isResources = $view === 'resources';

$rows = $isResources ? $resourceRows : $serviceRows;

$colCount = $isResources ? 7 : 5;



/* Values for the second filter dropdown (service names or resource names). */

$filterNames = array_values(

    array_unique(

        array_filter(

            array_map(

                static fn(array $r): string => trim(

                    (string)($isResources ? ($r['resource_name'] ?? '') : ($r['service_name'] ?? ''))

                ),

                $rows

            ),

            static fn(string $v): bool => $v !== ''

        )

    )

);



$pageTitle = 'My appointments.';

$eyebrow = 'Bookings';

?>

<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width,initial-scale=1">

<title>My Appointments</title>

<link rel="stylesheet" href="../assets/css/style.css?v=20261013">



<style>

/* ---------- Tokens (scoped to this page) ---------- */

.appointments-page-card{

    --ink:#3b2a1f;

    --ink-soft:#8b7965;

    --paper:#fffefa;

    --wash:#faf6ea;

    --line:#eadfc4;

    --gold:#dfc56f;

    --gold-deep:#755719;

    --danger:#a13c34;

    --radius:14px;

    padding:24px;

}



/* ---------- Tabs: segmented control ---------- */

.appointments-page-card .appt-tabs{

    display:inline-flex;

    gap:4px;

    padding:4px;

    margin:0 0 20px;

    background:var(--wash);

    border:1px solid var(--line);

    border-radius:999px

}



.appointments-page-card .appt-tab{

    display:inline-flex;

    align-items:center;

    gap:8px;

    padding:8px 18px;

    border-radius:999px;

    color:var(--ink);

    font-weight:600;

    font-size:14px;

    text-decoration:none;

    transition:*background* .15s,color .15s

}



.appointments-page-card .appt-tab:hover{

    background:#f3e9c6

}



.appointments-page-card .appt-tab.is-active{

    background:var(--ink);

    color:var(--paper);

    box-shadow:0 1px 3px rgba(59,42,31,.25)

}



.appointments-page-card .appt-tab-count{

    min-width:22px;

    padding:1px 7px;

    border-radius:999px;

    background:#f0e2b4;

    color:var(--gold-deep);

    font-size:12px;

    font-weight:700;

    text-align:center

}



.appointments-page-card .appt-tab.is-active .appt-tab-count{

    background:rgba(255,255,255,.2);

    color:var(--paper)

}



/* ---------- Filter bar ---------- */

.appointments-page-card .live-filter-bar{

    display:grid;

    grid-template-columns:minmax(220px,2fr) repeat(2,minmax(150px,1fr)) auto;

    gap:14px;

    align-items:end;

    margin:0 0 20px;

    padding:16px;

    background:var(--wash);

    border:1px solid var(--line);

    border-radius:var(--radius)

}



.appointments-page-card .live-filter-bar .field{

    margin:0;

    font-size:13px;

    font-weight:600;

    color:var(--ink-soft)

}



.appointments-page-card .live-filter-bar input,

.appointments-page-card .live-filter-bar select{

    width:100%;

    height:42px;

    margin-top:6px;

    padding:0 12px;

    background:var(--paper);

    border:1px solid var(--line);

    border-radius:10px;

    color:var(--ink);

    font:inherit;

    font-weight:400

}



.appointments-page-card .live-filter-bar .btn{

    height:42px

}



.appointments-page-card .live-filter-meta{

    grid-column:1 / -1;

    font-size:13px;

    color:var(--ink-soft)

}



.appointments-page-card .live-filter-meta:empty{

    display:none

}



/* ---------- Table ---------- */

.appointments-page-card .appointments-table{

    width:100%;

    border-collapse:separate;

    border-spacing:0

}



.appointments-page-card .appointments-table thead th{

    padding:10px 14px;

    border-bottom:2px solid var(--line);

    color:var(--ink-soft);

    font-size:13px;

    font-weight:600;

    text-align:left;

    white-space:nowrap

}



.appointments-page-card .appointments-table tbody td{

    padding:16px 14px;

    border-bottom:1px solid var(--line);

    vertical-align:middle

}



.appointments-page-card .appointments-table tbody tr[data-live-item]:hover td{

    background:var(--wash)

}



.appointments-page-card .appointments-table tbody tr:last-child td{

    border-bottom:0

}



.appointments-page-card .appt-reference b{

    font-variant-numeric:tabular-nums;

    letter-spacing:.01em

}



.appointments-page-card .appt-service{

    font-weight:600

}



.appointments-page-card .appt-date{

    display:block;

    font-weight:600

}



.appointments-page-card .appt-time,

.appointments-page-card .appt-sub{

    display:block;

    margin-top:3px;

    color:var(--ink-soft);

    font-size:13px;

    font-weight:400

}



.appointments-page-card .appt-amount{

    font-weight:600;

    font-variant-numeric:tabular-nums

}



.appointments-page-card .appt-reason{

    display:block;

    max-width:240px;

    margin-top:8px;

    padding:6px 10px;

    background:#fbeceb;

    border-left:3px solid var(--danger);

    border-radius:6px;

    color:var(--danger);

    font-size:12px;

    line-height:1.4

}



/* ---------- Status badges ---------- */

.appointments-page-card .badge{

    display:inline-flex;

    align-items:center;

    gap:6px;

    padding:4px 12px;

    border-radius:999px;

    background:#efe9dc;

    color:#5b4a3b;

    font-size:12px;

    font-weight:700;

    white-space:nowrap

}



.appointments-page-card .badge::before{

    content:"";

    width:7px;

    height:7px;

    border-radius:50%;

    background:currentColor

}



.appointments-page-card .badge.pending,

.appointments-page-card .badge.resubmitted{background:#fdf1cf;color:#8a6410}

.appointments-page-card .badge.needs_action,

.appointments-page-card .badge.rescheduled_pending{background:#fde6d3;color:#a24d12}
.appointments-page-card .badge.scheduled_pending{background:#fdf1cf;color:#8a6410}

.appointments-page-card .badge.approved{background:#dff1e1;color:#256a3a}

.appointments-page-card .badge.completed{background:#dce9f7;color:#2a5a8c}

.appointments-page-card .badge.rejected{background:#fbeceb;color:var(--danger)}

.appointments-page-card .badge.cancelled{background:#ece8e2;color:#7a6e62}



/* ---------- Actions ---------- */

.appointments-page-card .actions{

    display:flex;

    flex-wrap:wrap;

    gap:8px;

    align-items:center

}



.appointments-page-card .actions form{

    margin:0

}



/* ---------- Empty state ---------- */

.appointments-page-card .appt-empty{

    padding:48px 16px !important;

    text-align:center;

    color:var(--ink-soft)

}



.appointments-page-card .appt-empty strong{

    display:block;

    margin-bottom:4px;

    color:var(--ink);

    font-size:16px

}



/* ---------- Keyboard focus ---------- */

.appointments-page-card a:focus-visible,

.appointments-page-card button:focus-visible,

.appointments-page-card input:focus-visible,

.appointments-page-card select:focus-visible{

    outline:2px solid var(--ink);

    outline-offset:2px

}



/* ---------- Tablet ---------- */

@media (max-width:980px){

    .appointments-page-card .live-filter-bar{

        grid-template-columns:1fr 1fr

    }

    .appointments-page-card .live-search-field{

        grid-column:1 / -1

    }

}



/* ---------- Mobile: rows become cards ---------- */

@media (max-width:760px){

    .appointments-page-card{

        padding:16px

    }



    .appointments-page-card .appt-tabs{

        display:flex

    }



    .appointments-page-card .appt-tab{

        flex:1;

        justify-content:center

    }



    .appointments-page-card .live-filter-bar{

        grid-template-columns:1fr

    }



    .appointments-page-card .appointments-table,

    .appointments-page-card .appointments-table tbody{

        display:block

    }



    .appointments-page-card .appointments-table thead{

        position:absolute;

        width:1px;

        height:1px;

        overflow:hidden;

        clip:rect(0 0 0 0)

    }



    .appointments-page-card .appointments-table tr[data-live-item]{

        display:block;

        margin:0 0 14px;

        padding:6px 16px 14px;

        background:var(--paper);

        border:1px solid var(--line);

        border-radius:var(--radius)

    }



    .appointments-page-card .appointments-table tr[data-live-item] td{

        display:flex;

        justify-content:space-between;

        align-items:flex-start;

        gap:16px;

        padding:10px 0;

        border-bottom:1px solid var(--line);

        text-align:right

    }



    .appointments-page-card .appointments-table tr[data-live-item] td::before{

        content:attr(data-label);

        flex:none;

        color:var(--ink-soft);

        font-size:13px;

        font-weight:600;

        text-align:left

    }



    .appointments-page-card .appointments-table tr[data-live-item] td.appt-action{

        display:block;

        border-bottom:0;

        padding-bottom:0;

        text-align:left

    }



    .appointments-page-card .appointments-table tr[data-live-item] td.appt-action::before{

        display:none

    }



    .appointments-page-card .appointments-table tr[data-live-item]:hover td{

        background:transparent

    }



    .appointments-page-card .appointments-table tr:not([data-live-item]) td{

        display:block

    }

}



@media (prefers-reduced-motion:reduce){

    .appointments-page-card *{

        transition:none !important

    }

}


/* Custom cancel confirmation dialog */
.appt-cancel-overlay[hidden]{display:none!important}
.appt-cancel-overlay{position:fixed;inset:0;z-index:100000;background:rgba(35,26,20,.62);display:flex;align-items:center;justify-content:center;padding:18px;overflow-y:auto}
.appt-cancel-dialog{position:relative;width:min(100%,440px);background:#fffefa;border:1px solid #eadfc4;border-radius:20px;box-shadow:0 22px 65px rgba(35,26,20,.28);padding:30px 26px;text-align:center;color:#3b2a1f}
.appt-cancel-close{position:absolute;right:14px;top:12px;border:0;background:transparent;color:#66594b;font-size:27px;line-height:1;cursor:pointer;padding:5px 9px;border-radius:8px}
.appt-cancel-close:hover{background:#f6e8c8}
.appt-cancel-icon{display:grid;place-items:center;width:58px;height:58px;margin:0 auto 15px;border-radius:50%;background:#fbeceb;color:#a13c34;font-size:29px;font-weight:700}
.appt-cancel-dialog h2{font-size:22px;margin:0 0 10px;color:#3b2a1f}
.appt-cancel-dialog p{margin:0 0 14px;color:#6b5a49;line-height:1.6;font-size:14px}
.appt-cancel-info{background:#faf6ea;border:1px solid #eadfc4;border-radius:12px;padding:12px;margin:16px 0 22px;text-align:left;overflow-wrap:anywhere}
.appt-cancel-info span{display:block;color:#8b7965;font-size:12px}
.appt-cancel-info strong{display:block;margin:2px 0 9px;font-size:15px}
.appt-cancel-info strong:last-child{margin-bottom:0}
.appt-cancel-actions{display:flex;gap:10px;justify-content:center}
.appt-cancel-actions button{flex:1;min-height:44px;cursor:pointer}
.appt-cancel-dialog button:focus-visible{outline:3px solid #755719;outline-offset:3px}
@media(max-width:480px){.appt-cancel-dialog{padding:27px 18px}.appt-cancel-actions{flex-direction:column}.appt-cancel-actions button{width:100%}}


/* Accepted schedule success modal */
.schedule-accepted-overlay[hidden]{display:none!important}
.schedule-accepted-overlay{position:fixed;inset:0;z-index:100001;display:flex;align-items:center;justify-content:center;padding:18px;background:rgba(35,26,20,.62);overflow-y:auto}
.schedule-accepted-dialog{position:relative;width:min(100%,460px);padding:32px 26px;text-align:center;color:#3b2a1f;background:#fffefa;border:1px solid #dfc56f;border-radius:20px;box-shadow:0 22px 65px rgba(35,26,20,.28)}
.schedule-accepted-icon{display:grid;place-items:center;width:66px;height:66px;margin:0 auto 17px;border-radius:50%;background:#e6f4e8;color:#26734d;font-size:34px;font-weight:700}
.schedule-accepted-dialog h2{margin:0 0 10px;color:#3b2a1f;font-size:23px;line-height:1.25}
.schedule-accepted-dialog p{margin:0 0 14px;color:#6b5a49;font-size:14px;line-height:1.65}
.schedule-accepted-status{display:inline-block;margin:4px 0 20px;padding:7px 13px;border:1px solid #dfc56f;border-radius:999px;background:#fdf1cf;color:#8a6410;font-size:12px;font-weight:700}
.schedule-accepted-dialog .btn{min-width:150px;min-height:44px;cursor:pointer}
@media(max-width:480px){.schedule-accepted-dialog{padding:28px 19px}.schedule-accepted-dialog h2{font-size:21px}}

</style>

</head>



<body data-live-role="parishioner" data-live-page="appointments">



<div class="shell">



    <?php include 'includes/sidebar.php'; ?>



    <main class="main">



        <?php include 'includes/header.php'; ?>



        <section class="card table-wrap appointments-page-card" data-live-scope>



            <nav class="appt-tabs" aria-label="Appointment type">



                <a

                    class="appt-tab<?= !$isResources ? ' is-active' : '' ?>"

                    href="my-appointments.php?view=services"

                    <?= !$isResources ? 'aria-current="page"' : '' ?>

                >

                    Services

                    <span class="appt-tab-count"><?= count($serviceRows) ?></span>

                </a>



                <a

                    class="appt-tab<?= $isResources ? ' is-active' : '' ?>"

                    href="my-appointments.php?view=resources"

                    <?= $isResources ? 'aria-current="page"' : '' ?>

                >

                    Resources

                    <span class="appt-tab-count"><?= count($resourceRows) ?></span>

                </a>



            </nav>



            <div class="live-filter-bar">



                <label class="field live-search-field">

                    Search

                    <input

                        class="search"

                        type="search"

                        data-live-search

                        placeholder="<?= $isResources

                            ? 'Search reference, resource, celebration, date...'

                            : 'Search reference, service, date...' ?>"

                    >

                </label>



                <label class="field">

                    Status

                    <select data-live-filter="status">

                        <option value="">All statuses</option>



                        <?php foreach ([

                            'pending',

                            'needs_action',

                            'resubmitted',

                            'rescheduled_pending',

                            'scheduled_pending',

                            'approved',

                            'rejected',

                            'completed',

                            'cancelled'

                        ] as $x): ?>

                            <option value="<?= e($x) ?>">

                                <?= e(ucwords(str_replace('_', ' ', $x))) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>



                <?php /* Keeps the same data-live-filter="service" hook; on the Resources tab it filters by resource name. */ ?>

                <label class="field">

                    <?= $isResources ? 'Resource' : 'Service' ?>

                    <select data-live-filter="service">

                        <option value="">

                            <?= $isResources ? 'All resources' : 'All services' ?>

                        </option>



                        <?php foreach ($filterNames as $x): ?>

                            <option value="<?= e(strtolower($x)) ?>">

                                <?= e($x) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>



                <button type="button" class="btn light" data-live-clear>

                    Clear filters

                </button>



                <span class="live-filter-meta" data-live-count></span>



            </div>



            <table class="table appointments-table">



                <thead>

                    <?php if ($isResources): ?>

                        <tr>

                            <th>Reference</th>

                            <th>Resource</th>

                            <th>Celebration</th>

                            <th>Schedule</th>

                            <th>Amount / Payment</th>

                            <th>Status</th>

                            <th>Action</th>

                        </tr>

                    <?php else: ?>

                        <tr>

                            <th>Reference</th>

                            <th>Service</th>

                            <th>Schedule</th>

                            <th>Status</th>

                            <th>Action</th>

                        </tr>

                    <?php endif; ?>

                </thead>



                <tbody data-live-list>



                    <tr data-live-empty class="live-empty" hidden>

                        <td colspan="<?= $colCount ?>" class="appt-empty">

                            <strong>No matches</strong>

                            Try a different search or clear the filters.

                        </td>

                    </tr>



                    <?php if (!$rows): ?>

                        <tr>

                            <td colspan="<?= $colCount ?>" class="appt-empty">

                                <?php if ($isResources): ?>

                                    <strong>No resource bookings yet</strong>

                                    Bookings you make for parish resources will appear here.

                                <?php else: ?>

                                    <strong>No service appointments yet</strong>

                                    Appointments you request will appear here.

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endif; ?>



                    <?php foreach ($rows as $a): ?>



                        <?php

                        $status = strtolower((string)$a['status']);

                        $serviceName = (string)($a['service_name'] ?? '');

                        $resourceName = (string)($a['resource_name'] ?? '');

                        $celebration = trim((string)($a['celebration_type'] ?? ''));



                        /* Name used by the second filter dropdown. */

                        $filterName = $isResources ? $resourceName : $serviceName;



                        $searchText = strtolower(

                            (string)$a['reference_no'] . ' ' .

                            $filterName . ' ' .

                            $celebration . ' ' .

                            (string)($a['requestor_name'] ?? '') . ' ' .

                            (string)$a['appointment_date'] . ' ' .

                            $status

                        );



                        $detailsUrl = $isResources

                            ? 'view-booking-details.php?id=' . (int)$a['id']

                            : 'appointment-details.php?id=' . (int)$a['id'];

                        ?>



                        <tr

                            data-live-item

                            data-status="<?= e($status) ?>"

                            data-service="<?= e(strtolower($filterName)) ?>"

                            data-search="<?= e($searchText) ?>"

                        >



                            <td class="appt-reference" data-label="Reference">

                                <b><?= e((string)$a['reference_no']) ?></b>

                            </td>



                            <?php if ($isResources): ?>



                                <td class="appt-service" data-label="Resource">

                                    <?= e($resourceName !== '' ? $resourceName : '—') ?>

                                </td>



                                <td class="appt-celebration" data-label="Celebration">

                                    <?= e($celebration !== '' ? $celebration : '—') ?>

                                </td>



                            <?php else: ?>



                                <td class="appt-service" data-label="Service">

                                    <?= e($serviceName !== '' ? $serviceName : '—') ?>

                                </td>



                            <?php endif; ?>



                            <td class="appt-schedule" data-label="Schedule">

                                <span class="appt-date">

                                    <?= date('M j, Y', strtotime((string)$a['appointment_date'])) ?>

                                </span>

                                <span class="appt-time">

                                    <?= date('g:i A', strtotime((string)$a['start_time'])) ?>

                                    –

                                    <?= date('g:i A', strtotime((string)$a['end_time'])) ?>

                                </span>

                            </td>



                            <?php if ($isResources): ?>



                                <td class="appt-payment" data-label="Amount / Payment">

                                    <span class="appt-amount">

                                        ₱<?= number_format((float)($a['booking_amount'] ?? 0), 2) ?>

                                    </span>

                                    <span class="appt-sub">

                                        <?= e(ucfirst((string)($a['payment_method'] ?? 'online'))) ?>,

                                        <?= e(ucfirst((string)($a['payment_status'] ?? 'pending'))) ?>

                                    </span>

                                </td>



                            <?php endif; ?>



                            <td class="appt-status" data-label="Status">

                                <div>

                                    <span class="badge <?= e($status) ?>">

                                        <?= e(ucwords(str_replace('_', ' ', $status))) ?>

                                    </span>



                                    <?php if ($isResources && $status === 'rejected' && !empty($a['admin_note'])): ?>

                                        <span class="appt-reason">

                                            Reason: <?= e((string)$a['admin_note']) ?>

                                        </span>

                                    <?php endif; ?>

                                </div>

                            </td>



                            <td class="appt-action" data-label="Action">



                                <div class="actions">



                                    <a

                                        class="btn light small"

                                        href="<?= e($detailsUrl) ?>"

                                    >

                                        View details

                                    </a>



                                    <?php if (!$isResources && in_array($status, ['needs_action', 'rescheduled_pending'], true)): ?>



                                        <a

                                            class="btn small"

                                            href="appointment-details.php?id=<?= (int)$a['id'] ?>#action-required"

                                        >

                                            <?= $status === 'rescheduled_pending'

                                                ? 'Confirm schedule'

                                                : 'Take action' ?>

                                        </a>



                                    <?php endif; ?>



                                    <?php if (in_array($status, ['pending', 'needs_action'], true)): ?>



                                        <form

                                            method="post"

                                            class="appt-cancel-form"

                                        >

                                            <?= csrf_field() ?>



                                            <input

                                                type="hidden"

                                                name="id"

                                                value="<?= (int)$a['id'] ?>"

                                            >



                                            <input

                                                type="hidden"

                                                name="view"

                                                value="<?= e($view) ?>"

                                            >



                                            <button

                                                type="button"

                                                class="btn danger small appt-cancel-trigger"

                                                data-reference="<?= e((string)$a['reference_no']) ?>"

                                                data-booking="<?= e($isResources ? ($resourceName ?: 'Resource booking') : ($serviceName ?: 'Service appointment')) ?>"

                                            >

                                                Cancel

                                            </button>

                                        </form>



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





<?php if (($_GET['schedule_accepted'] ?? '') === '1'): ?>
<div class="schedule-accepted-overlay" id="scheduleAcceptedOverlay">
    <div class="schedule-accepted-dialog" role="dialog" aria-modal="true"
         aria-labelledby="scheduleAcceptedTitle" aria-describedby="scheduleAcceptedDescription" tabindex="-1">
        <div class="schedule-accepted-icon" aria-hidden="true">&#10003;</div>
        <h2 id="scheduleAcceptedTitle">Your new schedule has been accepted!</h2>
        <p id="scheduleAcceptedDescription">
            Thank you for confirming your new appointment schedule.
            Your appointment has returned to Pending and is waiting for the parish office to review it.
        </p>
        <div class="schedule-accepted-status">Pending · Awaiting parish office approval</div>
        <p>You will see the final status here once the parish office approves your appointment.</p>
        <button type="button" class="btn" id="scheduleAcceptedOkay">Okay, got it</button>
    </div>
</div>
<?php endif; ?>

<!-- One accessible confirmation modal, shared by service and resource bookings. -->
<div class="appt-cancel-overlay" id="apptCancelOverlay" hidden>
    <div class="appt-cancel-dialog" role="dialog" aria-modal="true" aria-labelledby="apptCancelTitle" aria-describedby="apptCancelDescription" tabindex="-1">
        <button type="button" class="appt-cancel-close" id="apptCancelClose" aria-label="Close cancellation dialog">&times;</button>
        <div class="appt-cancel-icon" aria-hidden="true">!</div>
        <h2 id="apptCancelTitle">Cancel this booking?</h2>
        <p id="apptCancelDescription">Are you sure you want to cancel this booking? This action cannot be undone.</p>
        <div class="appt-cancel-info">
            <span>Booking reference</span><strong id="apptCancelReference"></strong>
            <span>Booking type</span><strong id="apptCancelBooking"></strong>
        </div>
        <div class="appt-cancel-actions">
            <button type="button" class="btn light" id="apptCancelKeep">Keep Booking</button>
            <button type="button" class="btn danger" id="apptCancelConfirm">Yes, Cancel Booking</button>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';
    const overlay = document.getElementById('scheduleAcceptedOverlay');
    if (!overlay) return;
    const dialog = overlay.querySelector('.schedule-accepted-dialog');
    const okay = document.getElementById('scheduleAcceptedOkay');
    function closeAcceptedModal() {
        overlay.hidden = true;
        document.body.style.overflow = '';
        try {
            const url = new URL(window.location.href);
            url.searchParams.delete('schedule_accepted');
            window.history.replaceState({}, '', url.pathname + url.search + url.hash);
        } catch (e) {}
    }
    document.body.style.overflow = 'hidden';
    okay.addEventListener('click', closeAcceptedModal);
    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) closeAcceptedModal();
    });
    document.addEventListener('keydown', function (event) {
        if (overlay.hidden) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeAcceptedModal();
        }
    });
    dialog.focus();
})();
</script>

<script>
(function () {
    'use strict';
    const overlay = document.getElementById('apptCancelOverlay');
    const dialog = overlay.querySelector('.appt-cancel-dialog');
    const closeBtn = document.getElementById('apptCancelClose');
    const keepBtn = document.getElementById('apptCancelKeep');
    const confirmBtn = document.getElementById('apptCancelConfirm');
    let selectedForm = null;
    let previousFocus = null;
    let submitting = false;

    function closeModal() {
        if (submitting) return;
        overlay.hidden = true;
        document.body.style.overflow = '';
        selectedForm = null;
        if (previousFocus && previousFocus.isConnected) previousFocus.focus();
    }
    document.addEventListener('click', function (event) {
        const trigger = event.target.closest('.appt-cancel-trigger');
        if (!trigger) return;
        selectedForm = trigger.closest('form');
        previousFocus = trigger;
        document.getElementById('apptCancelReference').textContent = trigger.dataset.reference || '—';
        document.getElementById('apptCancelBooking').textContent = trigger.dataset.booking || 'Booking';
        overlay.hidden = false;
        document.body.style.overflow = 'hidden';
        closeBtn.focus();
    });
    closeBtn.addEventListener('click', closeModal);
    keepBtn.addEventListener('click', closeModal);
    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) closeModal();
    });
    document.addEventListener('keydown', function (event) {
        if (overlay.hidden) return;
        if (event.key === 'Escape') { event.preventDefault(); closeModal(); }
        if (event.key === 'Tab') {
            const focusable = [closeBtn, keepBtn, confirmBtn];
            const index = focusable.indexOf(document.activeElement);
            if (event.shiftKey && index <= 0) { event.preventDefault(); confirmBtn.focus(); }
            else if (!event.shiftKey && index === focusable.length - 1) { event.preventDefault(); closeBtn.focus(); }
        }
    });
    confirmBtn.addEventListener('click', function () {
        if (!selectedForm || submitting) return;
        submitting = true;
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Cancelling...';
        selectedForm.submit();
    });
})();
</script>

<script src="../assets/js/script.js"></script>

<script src="../assets/js/live-updates.js"></script>



</body>

</html>