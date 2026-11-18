<?php

declare(strict_types=1);



require_once 'config/db.php';

require_once 'config/guidelines.php';



// Small inline-icon helper so the page stays a single file.

function lp_icon(string $name): string {

    static $paths = [

        'mass'     => '<path d="M12 3c2.5 3 3.5 4.8 3.5 6.5a3.5 3.5 0 0 1-7 0C8.5 7.8 9.5 6 12 3z"/><rect x="9" y="13" width="6" height="8" rx="1.5"/>',

        'doc'      => '<path d="M7 3h7l4 4v14H7z"/><path d="M14 3v4h4"/><path d="M10 12h5M10 16h5"/>',

        'calendar' => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/><path d="m9.5 15 2 2 3.5-3.5"/>',

        'portal'   => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.9 3.1-7 7-7s7 3.1 7 7"/>',

        'giving'   => '<path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/>',

        'records'  => '<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/><path d="M12 7v4M10 9h4"/>',

        'cross'    => '<path d="M12 3v18M7 9h10"/>',

    ];



    return '<svg viewBox="0 0 24 24" aria-hidden="true">' .

        ($paths[$name] ?? '') .

    '</svg>';

}



// Pick an icon for a guideline topic based on its name.

function lp_cat_icon(string $label): string {

    $map = [

        'wedding'      => 'giving',

        'marriage'     => 'giving',

        'matrimony'    => 'giving',

        'certificate'  => 'doc',

        'record'       => 'records',

        'mass'         => 'mass',

        'liturgy'      => 'mass',

        'baptism'      => 'portal',

        'confirmation' => 'portal',

        'communion'    => 'portal',

        'appointment'  => 'calendar',

        'booking'      => 'calendar',

        'schedule'     => 'calendar',

        'funeral'      => 'cross',

        'burial'       => 'cross',

        'blessing'     => 'cross',

    ];

    foreach ($map as $needle => $icon) {

        if (stripos($label, $needle) !== false) {

            return $icon;

        }

    }

    return 'records';

}





// =========================================================

// PARISH UPDATES + PUBLIC EVENT CALENDAR

// Live data from Admin > Announcements, Event Calendar and Mass Manager

// =========================================================



date_default_timezone_set('Asia/Manila');



$latestAnnouncements = [];



try {

    $latestAnnouncements = $pdo->query(

        "SELECT id, title, content, image, published_at, COALESCE(is_pinned, 0) AS is_pinned

         FROM announcements

         ORDER BY is_pinned DESC, published_at DESC

         LIMIT 6"

    )->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    $latestAnnouncements = [];

}



/* Calendar month */

$parishTz = new DateTimeZone('Asia/Manila');

$parishNow = new DateTimeImmutable('now', $parishTz);

$parishToday = $parishNow->format('Y-m-d');

$parishMonth = $parishNow->format('Y-m');



$month = $_GET['month'] ?? $parishMonth;

if (!preg_match('/^\d{4}-\d{2}$/', $month)) {

    $month = $parishMonth;

}



$first = $month . '-01';

$days = (int)date('t', strtotime($first));

$offset = (int)date('N', strtotime($first));

$startDate = $first;

$endDate = date('Y-m-t', strtotime($first));

$prevMonth = date('Y-m', strtotime($first . ' -1 month'));

$nextMonth = date('Y-m', strtotime($first . ' +1 month'));



/* Parish events */

$calendarEvents = [];

try {

    $stmt = $pdo->prepare(

        "SELECT id, title, description, event_date, start_time, end_time, category

         FROM events

         WHERE event_date BETWEEN ? AND ?

         ORDER BY event_date, start_time, title"

    );

    $stmt->execute([$startDate, $endDate]);



    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $calendarEvents[$row['event_date']][] = $row;

    }

} catch (Throwable $e) {

    $calendarEvents = [];

}



/*

 * Approved appointments.

 * IMPORTANT: no parishioner name, email, reference number or other

 * private information is exposed on the public landing page.

 */

$calendarAppointments = [];

try {

    $stmt = $pdo->prepare(

        "SELECT

            a.id,

            a.appointment_date,

            a.start_time,

            a.end_time,

            COALESCE(s.name, r.name, 'Parish booking') AS display_name

         FROM appointments a

         LEFT JOIN services s ON s.id = a.service_id

         LEFT JOIN resources r ON r.id = a.resource_id

         WHERE a.appointment_date BETWEEN ? AND ?

           AND a.status = 'approved'

         ORDER BY a.appointment_date, a.start_time"

    );

    $stmt->execute([$startDate, $endDate]);



    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $calendarAppointments[$row['appointment_date']][] = $row;

    }

} catch (Throwable $e) {

    $calendarAppointments = [];

}



/* Holy Mass schedules */

$calendarMasses = [];

try {

    require_once 'config/calendar_mass.php';

    $calendarMasses = calendar_mass_entries($pdo, $startDate, $endDate);

} catch (Throwable $e) {

    $calendarMasses = [];

}

/* Full public details used by the clickable calendar modal. */
$calendarModalData = [];
for ($dayNumber = 1; $dayNumber <= $days; $dayNumber++) {
    $modalDate = $month . '-' . str_pad((string)$dayNumber, 2, '0', STR_PAD_LEFT);
    $rows = [];

    foreach (($calendarMasses[$modalDate] ?? []) as $row) {
        $rows[] = [
            'type' => 'mass',
            'typeName' => 'Holy Mass',
            'title' => (string)($row['title'] ?? 'Holy Mass'),
            'time' => lp_time_label($row['start_time'] ?? null, $row['end_time'] ?? null),
            'category' => (string)($row['category'] ?? ''),
            'description' => (string)($row['description'] ?? ''),
        ];
    }

    foreach (($calendarEvents[$modalDate] ?? []) as $row) {
        $rows[] = [
            'type' => 'event',
            'typeName' => 'Parish Event',
            'title' => (string)($row['title'] ?? 'Parish Event'),
            'time' => lp_time_label($row['start_time'] ?? null, $row['end_time'] ?? null),
            'category' => (string)($row['category'] ?? ''),
            'description' => (string)($row['description'] ?? ''),
        ];
    }

    foreach (($calendarAppointments[$modalDate] ?? []) as $row) {
        $rows[] = [
            'type' => 'booking',
            'typeName' => 'Approved Booking',
            'title' => (string)($row['display_name'] ?? 'Parish booking'),
            'time' => lp_time_label($row['start_time'] ?? null, $row['end_time'] ?? null),
            'category' => '',
            'description' => 'This time is already reserved.',
        ];
    }

    $calendarModalData[$modalDate] = $rows;
}



function lp_time_label($start, $end = null): string {

    if (!$start) {

        return 'Time not specified';

    }



    $label = date('g:i A', strtotime((string)$start));



    if ($end) {

        $label .= ' – ' . date('g:i A', strtotime((string)$end));

    }



    return $label;

}



// =========================================================

// SERVICE GUIDELINES (only what is published in Admin > Guidelines & Rules)

// =========================================================



$guidelineGroups = [];   // category key => ['label' => ..., 'items' => [...]]

$totalGuidelines = 0;



try {

    guideline_setup($pdo);

    $categoryList = guideline_categories();



    $rows = $pdo->query(

        "SELECT title, category, body

         FROM guidelines

         WHERE status = 'published'

         ORDER BY sort_order, title"

    )->fetchAll(PDO::FETCH_ASSOC);



    // Keep categories in the same order as the admin page.

    foreach ($categoryList as $key => $label) {

        foreach ($rows as $row) {

            if ($row['category'] === $key) {

                $guidelineGroups[$key]['label'] = $label;

                $guidelineGroups[$key]['items'][] = $row;

                $totalGuidelines++;

            }

        }

    }

} catch (Throwable $e) {

    $guidelineGroups = [];

    $totalGuidelines = 0;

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



<title>Smart Parish Management System</title>



<meta

    name="description"

    content="Mass schedules, certificates, appointments and giving — everything your parish needs, in one reverent place."

>



<!-- Lets the CSS know JavaScript is available (animations are progressive enhancements) -->

<script>document.documentElement.classList.add('js');</script>



<!-- Google Fonts -->

<link rel="preconnect" href="https\://fonts.googleapis.com">

<link rel="preconnect" href="https\://fonts.gstatic.com" crossorigin>



<link

    href="https\://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&display=swap"

    rel="stylesheet"

>



<!-- Landing Page CSS -->

<link rel="stylesheet" href="assets/css/landing.css">



<style>

/* =========================================================

   SERVICE GUIDELINES  (managed from the admin panel)

\========================================================= */

.lp-guidelines{--gl-gold:#B88A3A;--gl-gold-soft:#E5D09E;--gl-brown:#5B4636;--gl-dark:#3F3025;--gl-text:#2F2924;--gl-muted:#756B61;--gl-cream:#FFFEFA}



/* ---------- Compact card grid ---------- */

.lp-g-grid{

    display:grid;grid-template-columns:repeat(3,minmax(0,1fr));

    gap:14px;margin-top:34px;

}



.lp-gcard{

    position:relative;overflow:hidden;

    border:1px solid var(--gl-gold-soft);border-radius:16px;

    background:var(--gl-cream);

    box-shadow:0 6px 18px rgba(91,70,54,.06);

    transition:transform .3s cubic-bezier(.22,.8,.3,1),box-shadow .3s ease,border-color .3s ease;

}

/* gold accent bar that grows on hover */

.lp-gcard::before{

    content:"";position:absolute;left:0;top:0;bottom:0;width:4px;

    background:linear-gradient(180deg,var(--gl-gold),#E6C77A);

    transform:scaleY(.3);transform-origin:top;

    transition:transform .4s cubic-bezier(.22,.8,.3,1);

}

.lp-gcard:hover{

    transform:translateY(-4px);border-color:var(--gl-gold);

    box-shadow:0 16px 32px rgba(91,70,54,.13);

}

.lp-gcard:hover::before{transform:scaleY(1)}



.lp-gc{

    display:flex;align-items:center;gap:13px;width:100%;min-height:78px;

    padding:14px 16px 14px 20px;border:0;background:none;

    color:inherit;font:inherit;text-align:left;cursor:pointer;

}

.lp-gc:focus-visible{outline:3px solid rgba(184,138,58,.4);outline-offset:-3px;border-radius:16px}



.lp-gc-badge{

    display:inline-flex;align-items:center;justify-content:center;flex:0 0 42px;

    width:42px;height:42px;border-radius:13px;

    background:linear-gradient(135deg,#F8EBC8,#EBD08A);

    border:1px solid var(--gl-gold-soft);color:#7A581D;

    box-shadow:0 6px 14px rgba(184,138,58,.18);

    transition:transform .45s cubic-bezier(.34,1.56,.64,1);

}

.lp-gcard:hover .lp-gc-badge{transform:rotate(-8deg) scale(1.08)}

.lp-gc-badge svg{width:21px;height:21px;fill:none;stroke:currentColor;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}



.lp-gc-text{flex:1;min-width:0}

.lp-gc-topic{

    display:block;margin-bottom:3px;

    color:var(--gl-gold);font-style:normal;font-size:.7rem;font-weight:700;

    letter-spacing:.12em;text-transform:uppercase;

    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;

}

.lp-gc-text strong{

    display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;

    color:var(--gl-dark);font-size:1rem;line-height:1.3;

}



.lp-gc-go{

    display:inline-flex;align-items:center;justify-content:center;flex:0 0 30px;

    width:30px;height:30px;border-radius:50%;

    border:1px solid var(--gl-gold-soft);background:#fff;color:var(--gl-brown);

    transition:*background* .3s ease,color .3s ease,transform .3s ease;

}

.lp-gc-go svg{width:15px;height:15px;fill:none;stroke:currentColor;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}

.lp-gcard:hover .lp-gc-go{background:var(--gl-brown);color:#fff;border-color:var(--gl-brown);transform:translateX(2px)}



/* ---------- Details popup ---------- */

.lp-gmodal{

    width:min(92vw,640px);max-height:86dvh;padding:0;border:0;border-radius:22px;

    background:transparent;color:var(--gl-text);overflow:visible;

}

.lp-gmodal::backdrop{background:rgba(63,48,37,.35);-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)}

.lp-gmodal[open]{animation:lpModalIn .35s cubic-bezier(.22,.8,.3,1)}

@keyframes lpModalIn{from{opacity:0;transform:translateY(18px) scale(.97)}to{opacity:1;transform:none}}



.lp-gm-panel{

    position:relative;max-height:86dvh;overflow-y:auto;

    padding:28px 28px 26px;border:1px solid var(--gl-gold-soft);border-radius:22px;

    background:linear-gradient(180deg,#FFFBF0,var(--gl-cream) 40%);

    box-shadow:0 30px 80px rgba(63,48,37,.28);

}

.lp-gm-topic{

    display:inline-block;margin-bottom:8px;padding:4px 12px;border-radius:999px;

    background:#F6EBCB;color:#8C6B36;font-size:.72rem;font-weight:700;

    letter-spacing:.1em;text-transform:uppercase;

}

.lp-gm-panel h3{

    margin:0 40px 16px 0;padding-bottom:14px;border-bottom:1px dashed #E2CA94;

    font-family:"Playfair Display",Georgia,serif;font-size:1.4rem;line-height:1.3;color:var(--gl-dark);

}

.lp-gm-x{

    position:absolute;top:16px;right:16px;display:inline-flex;align-items:center;justify-content:center;

    width:36px;height:36px;border:1px solid var(--gl-gold-soft);border-radius:50%;

    background:#fff;color:var(--gl-brown);font-size:20px;line-height:1;cursor:pointer;

    transition:*background* .25s ease,color .25s ease,transform .3s ease;

}

.lp-gm-x:hover{background:var(--gl-brown);color:#fff;transform:rotate(90deg)}



.lp-g-body{color:var(--gl-text);line-height:1.7;text-align:left}

.lp-g-body p{margin:0 0 10px}

.lp-g-body ul{margin:0 0 10px;padding-left:0;list-style:none}

.lp-g-body li{position:relative;margin-bottom:7px;padding-left:24px}

.lp-g-body li::before{content:"✦";position:absolute;left:2px;top:.05em;color:var(--gl-gold);font-size:.8em}

.lp-g-body p:last-child,.lp-g-body ul:last-child{margin-bottom:0}



/* ---------- Scroll reveal ---------- */

.js .lp-reveal{opacity:0;transform:translateY(22px)}

.js .lp-reveal.in{

    opacity:1;transform:none;

    transition:opacity .6s ease var(--d,0ms),transform .6s cubic-bezier(.22,.8,.3,1) var(--d,0ms),

               box-shadow .3s ease,border-color .3s ease;

}

.js .lp-gcard.in.settled{transition:transform .3s cubic-bezier(.22,.8,.3,1),box-shadow .3s ease,border-color .3s ease}



/* ---------- Empty state ---------- */

.lp-g-empty{

    margin-top:30px;padding:40px 20px;text-align:center;

    color:var(--gl-muted);border:1px dashed #E2CA94;border-radius:18px;background:var(--gl-cream);

}

.lp-g-empty .sparkle{display:block;margin-bottom:8px;color:var(--gl-gold);font-size:1.6rem;animation:lpFloat 3s ease-in-out infinite}

@keyframes lpFloat{0%,100%{transform:translateY(0)}50%{transform:translateY(-6px)}}



/* ---------- Responsive ---------- */

@media(max-width:980px){
    .lp-updates-grid{
        grid-template-columns:1fr;
    }

    .lp-update-panel{
        height:auto;
    }
}

@media(max-width:980px){.lp-g-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}

@media(max-width:620px){

    .lp-g-grid{grid-template-columns:minmax(0,1fr);gap:10px;margin-top:24px}

    .lp-gc{min-height:68px;padding:12px 14px 12px 18px}

    .lp-gm-panel{padding:22px 18px 20px}

    .lp-gm-panel h3{font-size:1.2rem}

}



@media(prefers-reduced-motion:reduce){

    .lp-guidelines *,.lp-guidelines *::before,.lp-guidelines *::after,

    .lp-gmodal,.lp-gmodal[open]{animation:none!important;transition-duration:.01ms!important;transition-delay:0ms!important}

    .js .lp-reveal{opacity:1;transform:none}

}





/* =========================================================

   PARISH UPDATES — ANNOUNCEMENTS + FULL EVENT CALENDAR

\========================================================= */

.lp-updates{background:#FFF9ED}

.lp-updates-grid{
    display:grid;
    grid-template-columns:minmax(300px,.72fr) minmax(0,1.65fr);
    gap:24px;
    margin-top:36px;
    align-items:stretch;
}

.lp-update-panel{

    min-width:0;

    padding:24px;

    border:1px solid #E5D09E;

    border-radius:22px;

    background:#FFFEFA;

    box-shadow:0 14px 36px rgba(91,70,54,.08);

}

.lp-update-panel:first-child{
    display:flex;
    flex-direction:column;
}

.lp-announcement-list{
    display:grid;
    gap:12px;
    align-content:start;
}

.lp-update-head{

    display:flex;align-items:center;justify-content:space-between;gap:14px;

    margin-bottom:20px;padding-bottom:15px;border-bottom:1px solid #F0DFA5

}

.lp-update-head h3{

    margin:0;color:#3F3025;font-family:"Playfair Display",Georgia,serif;

    font-size:clamp(1.3rem,2.3vw,1.75rem)

}

.lp-update-count{

    display:inline-flex;align-items:center;justify-content:center;

    min-width:32px;height:32px;padding:0 10px;border:1px solid #E5D09E;

    border-radius:999px;background:#F8EBC8;color:#755719;font-size:.78rem;font-weight:700

}


.lp-announcement-card{

    position:relative;padding:17px;border:1px solid #EFE0B8;border-radius:16px;

    background:#FFFDF7;transition:transform .2s ease,border-color .2s ease,box-shadow .2s ease;

    cursor:pointer

}

.lp-announcement-card:hover{

    transform:translateY(-2px);border-color:#D4AF37;

    box-shadow:0 10px 24px rgba(91,70,54,.08)

}

.lp-announcement-card.is-pinned{border-color:#D4AF37;background:#FFF9ED}

.lp-announcement-top{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;margin-bottom:7px}

.lp-announcement-card h4{margin:0;color:#3F3025;font-size:1.02rem;line-height:1.35}

.lp-pin{

    flex:0 0 auto;padding:4px 8px;border-radius:999px;background:#F6E8C8;color:#755719;

    font-size:.66rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em

}

.lp-update-meta{display:block;margin:0 0 8px;color:#95701F;font-size:.78rem;font-weight:600}

.lp-update-excerpt{

    margin:0;color:#5B4636;font-size:.91rem;line-height:1.55;

    display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden

}

.lp-update-empty{

    padding:28px 16px;text-align:center;border:1px dashed #E2CA94;border-radius:15px;

    background:#FFFDF7;color:#756B61;line-height:1.6

}

.lp-updates-note{margin-top:18px;text-align:center;color:#756B61;font-size:.86rem}



/* Calendar navigation */

.lp-calendar-nav{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:16px}

.lp-calendar-nav .btn{padding:9px 13px}

.lp-calendar-month{

    flex:1;text-align:center;color:#3F3025;font-family:"Playfair Display",Georgia,serif;

    font-size:1.12rem;font-weight:700;white-space:nowrap

}



/* Calendar legend */

.lp-calendar-key{

    display:flex;gap:13px;flex-wrap:wrap;align-items:center;

    margin-bottom:14px;color:#756B61;font-size:11px

}

.lp-calendar-key span{display:flex;align-items:center;gap:5px}

.lp-calendar-key i{

    display:inline-block;width:9px;height:9px;border-radius:50%;

    background:#e5ece8;border:1px solid #c9d4ce

}

.lp-calendar-key i.mass{background:#dce8f3;border-color:#b6cede}

.lp-calendar-key i.booking{background:#eee6d8;border-color:#d9cbb6}



/* Exact 7-column calendar */

.lp-calendar-grid{

    display:grid;

    grid-template-columns:repeat(7,minmax(0,1fr));

    gap:8px

}

.lp-calendar-weekday{

    text-align:center;color:#3F3025;font-family:"Playfair Display",Georgia,serif;

    font-size:.82rem;font-weight:700;padding:3px 0 5px

}

.lp-calendar-day{

    position:relative;

    min-width:0;

    min-height:116px;

    padding:9px 8px;

    border:1px solid #E5C878;

    border-radius:12px;

    background:#FFFDF8;

    overflow:hidden;

    cursor:pointer;

    transition:.18s ease

}

.lp-calendar-day:not(.empty):hover{

    border-color:#B88A3A;

    box-shadow:0 7px 18px rgba(91,70,54,.10);

    transform:translateY(-1px)

}

.lp-calendar-day.empty{cursor:default;background:#FFFDF8}

.lp-calendar-day.is-today{background:#F3EFE7;border-color:#3F3025}

.lp-calendar-number{

    display:inline-flex;align-items:center;justify-content:center;

    min-width:24px;height:24px;color:#3F3025;font-size:.78rem;font-weight:700

}

.lp-calendar-day.is-today .lp-calendar-number{

    width:30px;height:30px;border-radius:50%;background:#132033;color:#fff

}

.lp-cal-count{

    position:absolute;right:7px;top:7px;display:inline-flex;align-items:center;justify-content:center;

    min-width:21px;height:21px;padding:0 6px;border-radius:999px;

    background:#3F3025;color:#fff;font-size:9px;font-weight:700

}

.lp-cal-entry{

    display:block;margin-top:6px;padding:4px 6px;border-radius:6px;

    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;

    color:#3E3015;font-size:10px;line-height:1.25;border-left:2px solid #B88A3A

}

.lp-cal-entry.mass{background:#DCE8F3;color:#173653}

.lp-cal-entry.event{background:#E5ECE8}

.lp-cal-entry.booking{background:#EEE6D8}

.lp-cal-more{display:block;margin-top:5px;color:#756B61;font-size:9px}

.lp-mobile-dots{display:none}



/* Announcement + day details modal */

.lp-public-modal{

    width:min(92vw,680px);max-height:88dvh;padding:0;border:0;border-radius:22px;

    background:transparent;color:#2F2924;overflow:visible

}

.lp-public-modal::backdrop{

    background:rgba(63,48,37,.35);

    -webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)

}

.lp-public-modal-panel{

    position:relative;max-height:88dvh;overflow-y:auto;padding:28px;

    border:1px solid #E5D09E;border-radius:22px;

    background:linear-gradient(180deg,#FFFBF0,#FFFEFA 40%);

    box-shadow:0 30px 80px rgba(63,48,37,.28)

}

.lp-public-modal-x{

    position:absolute;top:15px;right:15px;display:inline-flex;align-items:center;justify-content:center;

    width:38px;height:38px;border:1px solid #E5D09E;border-radius:50%;

    background:#fff;color:#5B4636;font-size:21px;cursor:pointer

}

.lp-public-modal-x:hover{background:#5B4636;color:#fff}

.lp-public-modal-label{

    display:inline-block;margin-bottom:8px;padding:4px 11px;border-radius:999px;

    background:#F6E8C8;color:#755719;font-size:.7rem;font-weight:700;

    text-transform:uppercase;letter-spacing:.08em

}

.lp-public-modal h3{

    margin:0 42px 8px 0;color:#3F3025;font-family:"Playfair Display",Georgia,serif;

    font-size:1.5rem;line-height:1.3

}

.lp-modal-meta{margin-bottom:18px;color:#95701F;font-size:.85rem;font-weight:600}

.lp-announcement-image{

    display:block;width:100%;max-height:360px;object-fit:cover;

    margin:0 0 18px;border:1px solid #E5D09E;border-radius:15px

}

.lp-modal-content{color:#5B4636;line-height:1.75;white-space:pre-line}

.lp-day-row{padding:14px 0;border-top:1px solid #EFE0B8}

.lp-day-row:first-child{border-top:0}

.lp-day-type{

    display:inline-block;margin-bottom:7px;padding:4px 8px;border-radius:999px;

    background:#E5ECE8;color:#3F3025;font-size:.65rem;font-weight:700;

    text-transform:uppercase;letter-spacing:.06em

}

.lp-day-type.mass{background:#DCE8F3;color:#173653}

.lp-day-type.booking{background:#EEE6D8}

.lp-day-row h4{margin:0 0 5px;color:#3F3025;font-size:1rem}

.lp-day-row p{margin:5px 0 0;color:#5B4636;font-size:.9rem;line-height:1.55}

.lp-day-time{color:#95701F;font-size:.8rem;font-weight:700}



@media(max-width:1050px){

    .lp-updates-grid{grid-template-columns:minmax(250px,.62fr) minmax(0,1.38fr)}

    .lp-update-panel{padding:19px}

    .lp-calendar-day{min-height:102px;padding:7px 6px}

}

@media(max-width:860px){

    .lp-updates-grid{grid-template-columns:1fr}

}

@media(max-width:760px){

    .lp-calendar-grid{gap:4px}

    .lp-calendar-weekday{font-size:.7rem}

    .lp-calendar-day{

        min-height:62px;height:62px;padding:5px 2px;border-radius:9px;

        display:flex;flex-direction:column;align-items:center;justify-content:flex-start;gap:4px

    }

    .lp-calendar-day.empty{background:transparent;border-color:transparent}

    .lp-calendar-number{font-size:11px;line-height:24px;min-height:24px}

    .lp-calendar-day.is-today .lp-calendar-number{width:25px;min-width:25px;height:25px}

    .lp-cal-entry,.lp-cal-count,.lp-cal-more{display:none!important}

    .lp-mobile-dots{display:flex;justify-content:center;align-items:center;gap:3px;min-height:7px;width:100%}

    .lp-mobile-dots i{display:block;width:6px;height:6px;flex:0 0 6px;border-radius:50%;background:#9db9ad}

    .lp-mobile-dots i.mass{background:#9cbdd9}

    .lp-mobile-dots i.booking{background:#d4bb91}

}

@media(max-width:520px){

    .lp-update-panel{padding:16px 11px}

    .lp-calendar-nav{gap:5px}

    .lp-calendar-nav .btn{padding:8px 9px;font-size:.75rem}

    .lp-calendar-month{font-size:.9rem}

    .lp-calendar-key{gap:8px;font-size:9px}

    .lp-public-modal-panel{padding:22px 17px}

}



/* =========================================================

   PARISH LOCATION

\========================================================= */

.lp-location{background:#FFF9ED}

.lp-location-grid{display:grid;grid-template-columns:minmax(0,.8fr) minmax(0,1.2fr);gap:28px;align-items:stretch;margin-top:34px}

.lp-location-info,.lp-location-map{border:1px solid #E5D09E;border-radius:22px;background:#FFFEFA;box-shadow:0 12px 32px rgba(91,70,54,.08);overflow:hidden}

.lp-location-info{padding:34px}

.lp-location-info h3{margin:0 0 14px;color:#3F3025;font-family:"Playfair Display",Georgia,serif;font-size:clamp(1.6rem,3vw,2.25rem)}

.lp-location-info p{margin:0 0 16px;color:#5B4636;line-height:1.75}

.lp-location-address{padding:16px 18px;margin:22px 0;border-left:4px solid #B88A3A;border-radius:0 12px 12px 0;background:#F8EBC8;color:#3F3025}

.lp-location-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:22px}

.lp-location-map{min-height:430px}

.lp-location-map iframe{display:block;width:100%;height:100%;min-height:430px;border:0}

@media(max-width:800px){.lp-location-grid{grid-template-columns:1fr}.lp-location-info{padding:25px 20px}.lp-location-map,.lp-location-map iframe{min-height:340px}}





/* =========================================================
   LANDING PAGE SECTION EMPHASIS + ORGANIZED PARISH UPDATES
   Added 2026-10-18
========================================================= */
:root{
    --sp-ivory:#FFF9ED;
    --sp-warm-white:#FFFEFA;
    --sp-cream:#F6E8C8;
    --sp-gold:#D4AF37;
    --sp-soft-gold:#E7CF82;
    --sp-deep:#3B2A1F;
    --sp-brown:#5A4030;
}

/* Each landing section now has its own soft visual identity. */
.lp-updates{
    position:relative;
    isolation:isolate;
    overflow:hidden;
    background:
        radial-gradient(circle at 8% 18%, rgba(212,175,55,.13) 0 90px, transparent 91px),
        radial-gradient(circle at 92% 84%, rgba(231,207,130,.18) 0 150px, transparent 151px),
        linear-gradient(180deg,#FFF9ED 0%,#FAF3D7 52%,#FFF9ED 100%);
    border-top:1px solid rgba(212,175,55,.18);
    border-bottom:1px solid rgba(212,175,55,.18);
}
.lp-updates::before,.lp-updates::after{
    content:"";position:absolute;z-index:-1;border:1px solid rgba(184,138,58,.13);border-radius:50%;pointer-events:none;
}
.lp-updates::before{width:280px;height:280px;left:-170px;top:120px}
.lp-updates::after{width:360px;height:360px;right:-230px;bottom:80px}

.lp-how{
    position:relative;
    background:
        linear-gradient(rgba(255,254,250,.96),rgba(255,254,250,.96)),
        repeating-linear-gradient(135deg,rgba(212,175,55,.10) 0 1px,transparent 1px 22px);
    border-bottom:1px solid rgba(231,207,130,.45);
}
.lp-how .lp-step{
    background:rgba(255,255,255,.72);
    border:1px solid rgba(231,207,130,.72);
    border-radius:20px;
    box-shadow:0 12px 30px rgba(91,64,48,.06);
}

.lp-guidelines{
    background:
        radial-gradient(circle at 100% 0,rgba(212,175,55,.15),transparent 30%),
        radial-gradient(circle at 0 100%,rgba(231,207,130,.18),transparent 28%),
        #FAF3D7;
    border-top:1px solid rgba(212,175,55,.18);
    border-bottom:1px solid rgba(212,175,55,.18);
}

#portal{
    position:relative;
    background:
        linear-gradient(90deg,rgba(255,254,250,.98),rgba(255,249,237,.96)),
        radial-gradient(circle at 85% 20%,rgba(212,175,55,.14),transparent 25%);
}
#portal::before{
    content:"";position:absolute;left:0;top:0;bottom:0;width:5px;
    background:linear-gradient(180deg,transparent,var(--sp-gold),transparent);opacity:.65;
}

.lp-location{
    background:
        radial-gradient(circle at 12% 12%,rgba(255,255,255,.72),transparent 22%),
        linear-gradient(135deg,#F6E8C8 0%,#FFF9ED 48%,#F0DFA5 100%);
    border-top:1px solid rgba(212,175,55,.20);
}

/* ---------- Parish Updates: balanced desktop composition ---------- */
.lp-updates .lp-wrap{max-width:1180px}
.lp-updates-grid{
    grid-template-columns:minmax(260px,.68fr) minmax(0,1.55fr);
    gap:24px;
    margin-top:32px;
    align-items:start;
}
.lp-update-panel{
    position:relative;
    padding:22px;
    border:1px solid rgba(212,175,55,.46);
    border-radius:24px;
    background:rgba(255,254,250,.94);
    box-shadow:0 18px 45px rgba(91,64,48,.09);
    backdrop-filter:blur(3px);
}
.lp-update-panel::before{
    content:"";position:absolute;left:22px;right:22px;top:0;height:3px;border-radius:0 0 999px 999px;
    background:linear-gradient(90deg,transparent,var(--sp-gold),transparent);opacity:.75;
}
.lp-update-head{margin-bottom:16px;padding-bottom:13px}
.lp-update-head h3{font-size:clamp(1.35rem,2vw,1.7rem)}

/* Announcements remain easy to scan and no longer visually stretch the calendar. */
.lp-announcement-list{gap:10px}
.lp-announcement-card{padding:15px 16px;border-radius:14px;background:#FFFDF7}
.lp-announcement-card h4{font-size:.98rem}
.lp-update-excerpt{-webkit-line-clamp:2;font-size:.88rem;line-height:1.45}

/* Compact calendar: keeps all information while reducing vertical bulk. */
.lp-calendar-nav{
    padding:10px 12px;margin-bottom:12px;border:1px solid #EFE0B8;border-radius:14px;background:#FFF9ED;
}
.lp-calendar-nav .btn{padding:8px 11px;min-height:36px}
.lp-calendar-month{font-size:1.08rem}
.lp-calendar-key{
    gap:10px 14px;margin:0 0 12px;padding:0 2px 10px;border-bottom:1px dashed #E7CF82;font-size:10px;
}
.lp-calendar-grid{gap:6px}
.lp-calendar-weekday{font-size:.78rem;padding:2px 0 4px}
.lp-calendar-day{
    min-height:92px;
    padding:7px 6px;
    border-color:#E7CF82;
    border-radius:11px;
    background:linear-gradient(180deg,#FFFEFA,#FFFDF8);
}
.lp-calendar-day.empty{min-height:92px;background:rgba(255,255,255,.35);border-style:dashed;border-color:#F0DFA5}
.lp-calendar-day.is-today{background:#FFF4D6;border:2px solid #B88A3A}
.lp-calendar-number{min-width:22px;height:22px;font-size:.75rem}
.lp-calendar-day.is-today .lp-calendar-number{width:27px;min-width:27px;height:27px;background:#3B2A1F}
.lp-cal-count{right:6px;top:6px;min-width:20px;height:20px;font-size:8px}
.lp-cal-entry{margin-top:4px;padding:3px 5px;font-size:9px;border-radius:5px}
.lp-cal-more{margin-top:3px;font-size:8px}
.lp-updates-note{margin-top:15px;font-size:.82rem}

/* Make the left panel feel deliberate even with only one announcement. */
.lp-updates-grid > .lp-update-panel:first-child{
    background:linear-gradient(180deg,rgba(255,254,250,.98),rgba(255,249,237,.96));
}
.lp-updates-grid > .lp-update-panel:last-child{
    background:rgba(255,255,255,.96);
}

/* Section title breathing room and stronger separation. */
.lp-updates .lp-title,.lp-guidelines .lp-title,.lp-location .lp-title{position:relative;z-index:1}
.lp-updates .lp-title p,.lp-guidelines .lp-title p,.lp-location .lp-title p{max-width:720px;margin-left:auto;margin-right:auto}

@media(max-width:1050px){
    .lp-updates-grid{grid-template-columns:minmax(235px,.62fr) minmax(0,1.38fr);gap:18px}
    .lp-update-panel{padding:18px}
    .lp-calendar-day{min-height:84px}
    .lp-calendar-day.empty{min-height:84px}
}
@media(max-width:860px){
    .lp-updates-grid{grid-template-columns:1fr;gap:18px}
    .lp-updates-grid > .lp-update-panel:first-child{order:1}
    .lp-updates-grid > .lp-update-panel:last-child{order:2}
    .lp-announcement-list{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:760px){
    .lp-updates{background:linear-gradient(180deg,#FFF9ED,#FAF3D7 50%,#FFF9ED)}
    .lp-updates-grid{margin-top:24px}
    .lp-update-panel{padding:16px 12px;border-radius:18px}
    .lp-announcement-list{grid-template-columns:1fr}
    .lp-calendar-grid{gap:4px}
    .lp-calendar-day,.lp-calendar-day.empty{min-height:58px;height:58px;padding:5px 2px}
    .lp-calendar-day.empty{background:transparent;border-color:transparent}
    .lp-calendar-nav{padding:8px;margin-bottom:10px}
    .lp-calendar-key{justify-content:center;text-align:center}
}
@media(max-width:520px){
    .lp-update-panel{padding:14px 9px}
    .lp-calendar-nav .btn{padding:7px 8px;font-size:.72rem}
    .lp-calendar-month{font-size:.88rem}
    .lp-calendar-key{gap:7px 9px;font-size:8.5px}
    .lp-announcement-card{padding:14px}
}


/* =========================================================
   FINAL FIX — EQUAL ANNOUNCEMENTS + EVENT CALENDAR PANELS
========================================================= */
@media (min-width: 981px){
    .lp-updates-grid{
        display:grid !important;
        grid-template-columns:minmax(300px,.72fr) minmax(0,1.65fr) !important;
        gap:24px !important;
        align-items:stretch !important;
    }

    .lp-updates-grid > .lp-update-panel{
        height:auto !important;
        min-height:100% !important;
        align-self:stretch !important;
        box-sizing:border-box !important;
    }

    .lp-updates-grid > .lp-update-panel:first-child{
        display:flex !important;
        flex-direction:column !important;
    }

    .lp-updates-grid > .lp-update-panel:first-child .lp-announcement-list{
        display:grid;
        gap:12px;
        align-content:start;
    }
}

@media (max-width: 980px){
    .lp-updates-grid{
        grid-template-columns:1fr !important;
        align-items:start !important;
    }

    .lp-updates-grid > .lp-update-panel{
        height:auto !important;
        min-height:0 !important;
        align-self:auto !important;
    }
}


/* Announcement details button */
.lp-announcement-view{display:inline-flex;align-items:center;gap:7px;margin-top:14px;padding:0;border:0;background:transparent;color:#95701F;font:inherit;font-size:.82rem;font-weight:700;cursor:pointer}
.lp-announcement-view span{transition:transform .2s ease}
.lp-announcement-card:hover .lp-announcement-view span{transform:translateX(3px)}
.lp-announcement-view:focus-visible{outline:2px solid #D4AF37;outline-offset:4px;border-radius:4px}


/* Robust announcement details modal */
.lp-announcement-modal{
    position:fixed;inset:0;z-index:99999;display:none;align-items:center;justify-content:center;
    padding:20px;background:rgba(63,48,37,.30);-webkit-backdrop-filter:blur(7px);backdrop-filter:blur(7px);
}
.lp-announcement-modal.is-open{display:flex}
.lp-announcement-modal-panel{
    position:relative;width:min(92vw,680px);max-height:88dvh;overflow-y:auto;padding:30px;
    border:1px solid #E5D09E;border-radius:22px;background:linear-gradient(180deg,#FFFBF0,#FFFEFA 40%);
    box-shadow:0 30px 80px rgba(63,48,37,.28);
}
.lp-announcement-modal h3{
    margin:0 42px 8px 0;color:#3F3025;font-family:"Playfair Display",Georgia,serif;
    font-size:1.5rem;line-height:1.3;
}
.lp-announcement-modal .lp-modal-content{color:#3F3025;line-height:1.75;white-space:normal}
.lp-announcement-view{
    display:inline-flex;align-items:center;gap:7px;margin-top:14px;padding:8px 12px;
    border:1px solid #E5D09E;border-radius:999px;background:#FFF9ED;color:#755719;
    font:inherit;font-size:.82rem;font-weight:700;cursor:pointer;position:relative;z-index:2;
}
.lp-announcement-view:hover{background:#F6E8C8;border-color:#D4AF37}
@media(max-width:620px){.lp-announcement-modal{padding:12px}.lp-announcement-modal-panel{padding:24px 18px}}


/* FINAL CLICKABLE ANNOUNCEMENT + CALENDAR FIX */
.js-announcement,
.lp-calendar-day[data-date],
.lp-announcement-view{
    cursor:pointer !important;
    pointer-events:auto !important;
}
.lp-announcement-view{position:relative;z-index:2}
.lp-calendar-day[data-date]{position:relative;z-index:1}



/* =========================================================
   2026-10-18 — REFINED ANNOUNCEMENTS + CALENDAR DESIGN
   Visual enhancement only; existing click/modal logic preserved.
========================================================= */
.lp-updates .lp-title{max-width:820px;margin-inline:auto}
.lp-updates-grid{gap:28px!important}
.lp-update-panel{
    overflow:hidden;
    border:1px solid rgba(212,175,55,.48)!important;
    border-radius:26px!important;
    background:rgba(255,254,250,.96)!important;
    box-shadow:0 22px 55px rgba(59,42,31,.10)!important;
}
.lp-update-head{
    position:relative;
    margin:-4px 0 20px!important;
    padding:4px 0 16px!important;
    border-bottom:1px solid rgba(212,175,55,.28)!important;
}
.lp-update-head::after{
    content:"";position:absolute;left:0;bottom:-1px;width:54px;height:3px;
    border-radius:999px;background:linear-gradient(90deg,#B58B2A,#DFC56F);
}
.lp-update-head h3{font-size:clamp(1.4rem,2vw,1.8rem)!important;letter-spacing:-.02em}
.lp-update-count{box-shadow:0 5px 14px rgba(181,139,42,.13)}

/* Announcement cards */
.lp-announcement-list{gap:14px!important}
.lp-announcement-card{
    isolation:isolate;overflow:hidden;padding:18px!important;
    border:1px solid #EAD9A9!important;border-radius:18px!important;
    background:linear-gradient(145deg,#FFFEFA 0%,#FFF9ED 100%)!important;
    box-shadow:0 7px 20px rgba(59,42,31,.045);
}
.lp-announcement-card::before{
    content:"";position:absolute;z-index:-1;inset:0 auto 0 0;width:4px;
    background:linear-gradient(180deg,#D4AF37,#95701F);opacity:.65;
}
.lp-announcement-card::after{
    content:"";position:absolute;z-index:-1;width:90px;height:90px;right:-45px;top:-48px;
    border-radius:50%;background:rgba(212,175,55,.08);
}
.lp-announcement-card:hover{
    transform:translateY(-3px)!important;border-color:#C9A646!important;
    box-shadow:0 15px 32px rgba(59,42,31,.10)!important;
}
.lp-announcement-card h4{font-family:"Playfair Display",Georgia,serif;font-size:1.08rem!important;line-height:1.32}
.lp-update-meta{display:flex!important;align-items:center;gap:7px}
.lp-update-meta::before{content:"";width:6px;height:6px;border-radius:50%;background:#D4AF37}
.lp-update-excerpt{color:#665143!important;line-height:1.6!important}
.lp-announcement-view{
    margin-top:16px!important;padding:9px 14px!important;border:1px solid #E5D09E!important;
    border-radius:999px!important;background:#FFFDF7!important;color:#755719!important;
    box-shadow:0 4px 12px rgba(117,87,25,.06);transition:.22s ease!important;
}
.lp-announcement-view:hover{background:#3E3015!important;color:#fff!important;border-color:#3E3015!important;transform:translateY(-1px)}

/* Calendar shell */
.lp-calendar-nav{
    gap:10px!important;padding:11px 12px!important;border:1px solid #E8D49C!important;
    border-radius:16px!important;background:linear-gradient(180deg,#FFFDF8,#FFF8E7)!important;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.9);
}
.lp-calendar-nav .btn{border-radius:11px!important}
.lp-calendar-month{font-size:1.16rem!important;color:#3E3015!important}
.lp-calendar-key{
    padding:10px 4px 13px!important;margin-bottom:14px!important;
    border-bottom:1px dashed #DFC56F!important;color:#6F6258!important;
}
.lp-calendar-grid{gap:7px!important}
.lp-calendar-weekday{padding:5px 0 7px!important;color:#755719!important;font-size:.76rem!important;text-transform:uppercase;letter-spacing:.07em}
.lp-calendar-day{
    min-height:96px!important;border:1px solid #E7CF82!important;border-radius:13px!important;
    background:linear-gradient(160deg,#FFFEFA,#FFF9ED)!important;
    box-shadow:0 3px 9px rgba(59,42,31,.035);
}
.lp-calendar-day:not(.empty):hover{
    z-index:3!important;transform:translateY(-3px)!important;border-color:#B58B2A!important;
    box-shadow:0 13px 25px rgba(59,42,31,.11)!important;background:#fff!important;
}
.lp-calendar-day.empty{opacity:.48;box-shadow:none!important}
.lp-calendar-day.is-today{border:2px solid #B58B2A!important;background:linear-gradient(145deg,#FFF2C8,#FFF9ED)!important}
.lp-calendar-day.is-today::after{content:"Today";position:absolute;left:7px;bottom:6px;color:#95701F;font-size:7px;font-weight:800;text-transform:uppercase;letter-spacing:.08em}
.lp-cal-count{background:#3E3015!important;box-shadow:0 3px 8px rgba(62,48,21,.18)}
.lp-cal-entry{border-left-width:3px!important;border-radius:7px!important}
.lp-cal-entry.mass{background:#EAF3FA!important}
.lp-cal-entry.event{background:#EEF4EF!important}
.lp-cal-entry.booking{background:#F5EEE3!important}

/* Full announcement + calendar details modal */
.lp-public-modal::backdrop,.lp-gmodal::backdrop{background:rgba(59,42,31,.42)!important;-webkit-backdrop-filter:blur(9px)!important;backdrop-filter:blur(9px)!important}
.lp-public-modal-panel,.lp-announcement-modal-panel{
    padding:0!important;overflow:hidden!important;border:1px solid #DFC56F!important;
    border-radius:26px!important;background:#FFFEFA!important;
    box-shadow:0 34px 90px rgba(59,42,31,.30)!important;
}
.lp-public-modal-panel::before,.lp-announcement-modal-panel::before{
    content:"";display:block;height:8px;background:linear-gradient(90deg,#755719,#D4AF37,#F0DFA5,#D4AF37,#755719);
}
.lp-public-modal-panel > *:not(.lp-public-modal-x),
.lp-announcement-modal-panel > *:not(.lp-public-modal-x){margin-left:30px;margin-right:30px}
.lp-public-modal-panel > .lp-public-modal-label,
.lp-announcement-modal-panel > .lp-public-modal-label{margin-top:28px}
.lp-public-modal-x{
    top:21px!important;right:21px!important;width:40px!important;height:40px!important;
    border:1px solid #E5D09E!important;background:#FFF9ED!important;box-shadow:0 5px 15px rgba(59,42,31,.08);
    transition:.22s ease!important;
}
.lp-public-modal-x:hover{background:#3E3015!important;color:#fff!important;transform:rotate(90deg)}
.lp-public-modal-label{
    padding:6px 12px!important;background:#F6E8C8!important;border:1px solid #E7CF82;
    color:#755719!important;letter-spacing:.11em!important;
}
.lp-public-modal h3,.lp-announcement-modal h3{
    margin-top:9px!important;font-size:clamp(1.55rem,4vw,2rem)!important;line-height:1.2!important;color:#3B2A1F!important;
}
.lp-modal-meta{padding-bottom:16px;border-bottom:1px solid #F0DFA5}
.lp-announcement-image{
    width:calc(100% - 60px)!important;max-height:390px!important;margin:2px 30px 22px!important;
    border-radius:18px!important;box-shadow:0 10px 28px rgba(59,42,31,.12);
}
.lp-modal-content{padding-bottom:30px!important;font-size:.98rem;line-height:1.8!important;color:#514034!important}
.lp-day-row{
    margin:0 30px!important;padding:17px 16px!important;border-top:0!important;border-bottom:1px solid #EFE0B8!important;
    border-radius:14px;transition:background .2s ease;
}
.lp-day-row:hover{background:#FFF9ED}
.lp-day-row:last-child{margin-bottom:26px!important;border-bottom:0!important}
.lp-day-type{padding:5px 9px!important}
.lp-day-row h4{font-family:"Playfair Display",Georgia,serif;font-size:1.08rem!important}
.lp-day-time{display:inline-flex;align-items:center;gap:6px;margin-top:2px}
.lp-day-time::before{content:"◷";font-size:.9rem}

@media(max-width:760px){
    .lp-updates-grid{gap:18px!important}
    .lp-update-panel{border-radius:20px!important}
    .lp-calendar-day,.lp-calendar-day.empty{min-height:60px!important;height:60px!important}
    .lp-calendar-day.is-today::after{display:none}
    .lp-calendar-weekday{font-size:.62rem!important;letter-spacing:.03em}
    .lp-public-modal-panel > *:not(.lp-public-modal-x),
    .lp-announcement-modal-panel > *:not(.lp-public-modal-x){margin-left:18px;margin-right:18px}
    .lp-announcement-image{width:calc(100% - 36px)!important;margin-left:18px!important;margin-right:18px!important}
    .lp-day-row{margin-left:18px!important;margin-right:18px!important;padding:14px 10px!important}
}

/* MOCKUP-INSPIRED DESIGN + AUTOMATIC ANNOUNCEMENT ART */
.lp-announcement-layout{display:grid;grid-template-columns:118px minmax(0,1fr);gap:15px;align-items:stretch}
.lp-announcement-copy{min-width:0;padding:7px 5px 5px 0;display:flex;flex-direction:column}
.lp-announcement-thumb{position:relative;min-height:112px;border-radius:13px;overflow:hidden;border:1px solid #DFC56F;background-position:center;background-size:cover;transition:transform .25s ease}
.lp-announcement-thumb.is-generated{display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:12px;background:radial-gradient(circle at 75% 18%,rgba(255,255,255,.58),transparent 28%),linear-gradient(145deg,#F0DFA5,#B58B2A 72%,#755719);color:#fff}
.lp-announcement-thumb.is-generated::before{content:"";position:absolute;inset:8px;border:1px solid rgba(255,255,255,.46);border-radius:9px}
.lp-auto-cross{font-size:25px;line-height:1;margin-bottom:7px}.lp-auto-title{position:relative;z-index:1;font-family:"Playfair Display",Georgia,serif;font-size:.72rem;font-weight:700;line-height:1.15;letter-spacing:.04em;text-shadow:0 1px 3px rgba(0,0,0,.18)}
.lp-announcement-card{padding:10px!important;border:1px solid #E7CF82!important;border-radius:17px!important;background:linear-gradient(135deg,#FFFEFA,#FFF9ED)!important}.lp-announcement-card:hover .lp-announcement-thumb{transform:scale(1.015)}
.lp-announcement-card h4{font-family:"Playfair Display",Georgia,serif;font-size:1.08rem!important}.lp-announcement-view{margin-top:auto!important;align-self:flex-end!important}
.lp-calendar-nav{background:linear-gradient(180deg,#FFFDF8,#FFF7E5)!important;border-color:#E7CF82!important}.lp-calendar-day{border-color:#E7CF82!important;background:linear-gradient(180deg,#FFFEFA,#FFF9ED)!important}.lp-calendar-day:not(.empty):hover{background:#FFF4D6!important;box-shadow:0 9px 22px rgba(117,87,25,.13)!important}.lp-cal-entry.mass{background:#E8F2FA!important}.lp-cal-entry.event{background:#FFF0C9!important}.lp-cal-entry.booking{background:#E7F2E8!important;color:#275C31!important}
.lp-announcement-modal-panel,.lp-public-modal-panel{border:1px solid #DFC56F!important;border-radius:24px!important;background:radial-gradient(circle at 100% 0,rgba(223,197,111,.20),transparent 26%),linear-gradient(180deg,#FFFDF8,#FFF9ED 60%,#FFFEFA)!important;box-shadow:0 32px 90px rgba(40,29,18,.32)!important}.lp-public-modal-x{background:#B58B2A!important;color:#fff!important;border-color:#95701F!important}.lp-announcement-image{max-height:420px!important;border-radius:18px!important;border:1px solid #DFC56F!important}
.lp-generated-announcement-art{position:relative;min-height:245px;margin:0 0 20px;border-radius:18px;overflow:hidden;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:30px;border:1px solid #DFC56F;background:radial-gradient(circle at 20% 20%,rgba(255,255,255,.72),transparent 23%),linear-gradient(135deg,#F0DFA5,#C9A646 55%,#755719);color:#fff;box-shadow:0 12px 30px rgba(89,66,23,.14)}.lp-generated-announcement-art[hidden]{display:none!important}.lp-generated-cross{font-size:38px;margin-bottom:12px}.lp-generated-announcement-art strong{position:relative;z-index:1;max-width:500px;font-family:"Playfair Display",Georgia,serif;font-size:clamp(1.55rem,4vw,2.5rem);line-height:1.08;text-shadow:0 2px 6px rgba(62,48,21,.25)}.lp-generated-announcement-art small{position:relative;z-index:1;margin-top:13px;font-weight:700;letter-spacing:.12em}
@media(max-width:620px){.lp-announcement-layout{grid-template-columns:88px minmax(0,1fr);gap:11px}.lp-announcement-thumb{min-height:100px}.lp-announcement-card h4{font-size:.96rem!important}.lp-generated-announcement-art{min-height:190px;padding:22px}}


/* =========================================================
   CLEAN ELEGANT SMART PARISH — FINAL OVERRIDE
========================================================= */
:root{--clean-bg:#f8f5ef;--clean-card:#fffdfa;--clean-ink:#352920;--clean-text:#66584d;--clean-muted:#8b7d71;--clean-gold:#b58b3a;--clean-soft:#e6d7b2;--clean-line:#e9dfcd;--clean-shadow:0 14px 38px rgba(53,41,32,.07)}
.lp-updates{background:#f8f5ef!important;border-top:1px solid var(--clean-line)!important;border-bottom:1px solid var(--clean-line)!important}
.lp-updates::before,.lp-updates::after{display:none!important}
.lp-updates .lp-wrap{max-width:1200px!important}
.lp-updates-grid{grid-template-columns:minmax(320px,.82fr) minmax(0,1.55fr)!important;gap:22px!important;align-items:stretch!important}
.lp-update-panel{padding:24px!important;border:1px solid var(--clean-line)!important;border-radius:18px!important;background:var(--clean-card)!important;box-shadow:var(--clean-shadow)!important;backdrop-filter:none!important;overflow:hidden!important}
.lp-update-panel::before{display:none!important}
.lp-update-head{margin:0 0 18px!important;padding:0 0 14px!important;border-bottom:1px solid var(--clean-line)!important}
.lp-update-head::after{display:none!important}
.lp-update-head h3{color:var(--clean-ink)!important;font-family:"Playfair Display",Georgia,serif!important;font-size:1.48rem!important;letter-spacing:-.015em!important}
.lp-update-count{min-width:30px!important;height:30px!important;background:#f7f0df!important;border:1px solid var(--clean-soft)!important;color:#765a2c!important;box-shadow:none!important}
.lp-announcement-list{gap:11px!important}
.lp-announcement-card{padding:12px!important;border:1px solid var(--clean-line)!important;border-radius:14px!important;background:#fff!important;box-shadow:none!important;overflow:hidden!important}
.lp-announcement-card::before,.lp-announcement-card::after{display:none!important}
.lp-announcement-card:hover{transform:translateY(-2px)!important;border-color:#d7c18e!important;box-shadow:0 10px 24px rgba(53,41,32,.07)!important}
.lp-announcement-layout{display:grid!important;grid-template-columns:96px minmax(0,1fr)!important;gap:13px!important;align-items:stretch!important}
.lp-announcement-thumb{min-height:102px!important;border:0!important;border-radius:10px!important;background-color:#eee5d5!important;box-shadow:none!important}
.lp-announcement-thumb.is-generated{padding:10px!important;background:linear-gradient(145deg,#d4bc80,#987337)!important}
.lp-announcement-thumb.is-generated::before{inset:7px!important;border-color:rgba(255,255,255,.32)!important}
.lp-auto-cross{font-size:18px!important;margin-bottom:5px!important}.lp-auto-title{font-size:.62rem!important;letter-spacing:.025em!important}
.lp-announcement-copy{padding:3px 2px 2px 0!important}
.lp-announcement-card h4{color:var(--clean-ink)!important;font-family:"Playfair Display",Georgia,serif!important;font-size:1rem!important}
.lp-pin{padding:3px 7px!important;background:#f5ecd7!important;color:#765a2c!important;font-size:.59rem!important}
.lp-update-meta{margin:2px 0 6px!important;color:#94723a!important;font-size:.73rem!important}.lp-update-meta::before{display:none!important}
.lp-update-excerpt{color:var(--clean-text)!important;font-size:.84rem!important;line-height:1.45!important;-webkit-line-clamp:2!important}
.lp-announcement-view{align-self:flex-start!important;margin-top:auto!important;padding:0!important;border:0!important;border-radius:0!important;background:transparent!important;color:#8b672e!important;font-size:.76rem!important;box-shadow:none!important}
.lp-announcement-view:hover{background:transparent!important;color:var(--clean-ink)!important;border:0!important;transform:none!important}
.lp-calendar-nav{margin-bottom:13px!important;padding:8px!important;border:1px solid var(--clean-line)!important;border-radius:12px!important;background:#faf6ee!important;box-shadow:none!important}
.lp-calendar-nav .btn{min-height:34px!important;padding:7px 10px!important;border-radius:8px!important;box-shadow:none!important}.lp-calendar-month{font-size:1.08rem!important;color:var(--clean-ink)!important}
.lp-calendar-key{margin:0 0 12px!important;padding:0 2px 10px!important;border-bottom:1px solid var(--clean-line)!important;color:var(--clean-muted)!important;font-size:10px!important}
.lp-calendar-weekday{padding:3px 0 6px!important;color:#746459!important;font-size:.72rem!important;text-transform:none!important;letter-spacing:0!important}.lp-calendar-grid{gap:6px!important}
.lp-calendar-day{min-height:91px!important;padding:7px 6px!important;border:1px solid var(--clean-line)!important;border-radius:10px!important;background:#fff!important;box-shadow:none!important}
.lp-calendar-day.empty{background:#fbf8f2!important;opacity:.7!important;border-style:solid!important}.lp-calendar-day:not(.empty):hover{transform:translateY(-1px)!important;border-color:#d6be88!important;background:#fffdf8!important;box-shadow:0 7px 16px rgba(53,41,32,.06)!important}
.lp-calendar-day.is-today{border:1.5px solid var(--clean-gold)!important;background:#fffaf0!important}.lp-calendar-day.is-today::after{display:none!important}.lp-calendar-day.is-today .lp-calendar-number{background:var(--clean-ink)!important;color:#fff!important}.lp-cal-count{background:var(--clean-ink)!important;box-shadow:none!important}
.lp-cal-entry{margin-top:4px!important;padding:3px 5px!important;border-left-width:2px!important;border-radius:4px!important;font-size:9px!important}.lp-cal-entry.mass{background:#edf4f8!important;color:#31536a!important}.lp-cal-entry.event{background:#f6f0df!important;color:#725d32!important}.lp-cal-entry.booking{background:#edf4ee!important;color:#3f6245!important}
.lp-announcement-modal{background:rgba(38,30,25,.46)!important;backdrop-filter:blur(6px)!important}.lp-announcement-modal-panel,.lp-public-modal-panel{padding:28px!important;border:1px solid var(--clean-line)!important;border-radius:18px!important;background:#fffdfa!important;box-shadow:0 28px 70px rgba(35,27,22,.24)!important;overflow-y:auto!important}
.lp-announcement-modal-panel::before,.lp-public-modal-panel::before{display:none!important}.lp-public-modal-panel>*:not(.lp-public-modal-x),.lp-announcement-modal-panel>*:not(.lp-public-modal-x){margin-left:0!important;margin-right:0!important}.lp-public-modal-panel>.lp-public-modal-label,.lp-announcement-modal-panel>.lp-public-modal-label{margin-top:0!important}
.lp-public-modal-x{top:18px!important;right:18px!important;width:36px!important;height:36px!important;border:1px solid var(--clean-line)!important;background:#fff!important;color:var(--clean-text)!important;box-shadow:none!important}.lp-public-modal-x:hover{background:var(--clean-ink)!important;color:#fff!important;transform:none!important}
.lp-public-modal-label{padding:4px 9px!important;border:1px solid var(--clean-soft)!important;background:#f7f0df!important;color:#80612f!important;font-size:.65rem!important}.lp-public-modal h3,.lp-announcement-modal h3{margin:10px 48px 6px 0!important;color:var(--clean-ink)!important;font-size:clamp(1.45rem,4vw,1.9rem)!important}.lp-modal-meta{margin-bottom:18px!important;padding-bottom:13px!important;border-bottom:1px solid var(--clean-line)!important}
.lp-announcement-image{width:100%!important;max-height:390px!important;margin:0 0 20px!important;border:0!important;border-radius:12px!important;box-shadow:none!important}.lp-generated-announcement-art{min-height:220px!important;margin:0 0 20px!important;border:0!important;border-radius:12px!important;background:linear-gradient(145deg,#d4bc80,#987337)!important;box-shadow:none!important}.lp-generated-announcement-art::before,.lp-generated-announcement-art::after{display:none!important}.lp-modal-content{padding-bottom:0!important;color:var(--clean-text)!important;font-size:.95rem!important;line-height:1.72!important}
.lp-day-group{margin:12px 0!important;border-radius:12px!important;box-shadow:none!important}.lp-day-group.mass{background:#f5f9fb!important;border-color:#d9e6ed!important}.lp-day-group.event{background:#fbf8ef!important;border-color:#eadfca!important}.lp-day-group.booking{background:#f4f8f4!important;border-color:#dbe8dc!important}.lp-day-group-title{padding:10px 12px!important;font-size:.96rem!important}.lp-day-group-list{padding:0 11px!important}.lp-day-row{margin:0!important;padding:11px 2px!important;border-radius:0!important;grid-template-columns:100px minmax(0,1fr)!important}.lp-day-row:hover{background:transparent!important}.lp-day-row:last-child{margin-bottom:0!important}.lp-day-row .lp-day-time{background:#fff!important;border:1px solid rgba(0,0,0,.06)!important}
.lp-how,.lp-guidelines,#portal,.lp-location{background:#fffdfa!important;border-color:var(--clean-line)!important}.lp-how .lp-step{box-shadow:none!important;border-color:var(--clean-line)!important}#portal::before{display:none!important}
@media(max-width:860px){.lp-updates-grid{grid-template-columns:1fr!important}}@media(max-width:620px){.lp-update-panel{padding:15px!important;border-radius:15px!important}.lp-announcement-layout{grid-template-columns:78px minmax(0,1fr)!important;gap:10px!important}.lp-announcement-thumb{min-height:92px!important}.lp-calendar-day,.lp-calendar-day.empty{min-height:58px!important;height:58px!important}.lp-announcement-modal-panel,.lp-public-modal-panel{padding:20px 16px!important;border-radius:15px!important}.lp-day-row{grid-template-columns:1fr!important;gap:6px!important}}


/* =========================================================
   CEREMONIAL MODALS — based on the supplied references
========================================================= */
.ceremonial-modal{background:rgba(45,34,24,.30)!important;backdrop-filter:blur(7px)!important}
.ceremonial-calendar-dialog{width:min(94vw,760px)!important;max-height:94dvh!important;background:transparent!important}
.ceremonial-calendar-dialog::backdrop{background:rgba(45,34,24,.30)!important;backdrop-filter:blur(7px)!important}
.ceremonial-sheet{
    --cer-gold:#cf8e27;--cer-soft:#efb95d;--cer-ink:#56351f;--cer-ivory:#fffaf0;--cer-cream:#f8eedc;
    position:relative!important;width:min(94vw,720px)!important;max-height:92dvh!important;overflow-y:auto!important;
    padding:34px 38px 30px!important;border:1px solid #efb95d!important;border-radius:18px!important;
    background:var(--cer-ivory)!important;color:var(--cer-ink)!important;
    box-shadow:0 24px 70px rgba(61,42,24,.18)!important;text-align:center!important;
}
.ceremonial-sheet::before{content:"";position:absolute;inset:5px;border:1px solid rgba(239,185,93,.55);border-radius:13px;pointer-events:none}
.ceremonial-sheet::after{content:"";position:absolute;inset:10px;border:1px solid rgba(239,185,93,.18);border-radius:10px;pointer-events:none}
.ceremonial-sheet > *{position:relative;z-index:1}
.ceremonial-close{position:absolute!important;z-index:5!important;right:22px!important;top:22px!important;width:34px!important;height:34px!important;border:1px solid #efb95d!important;border-radius:50%!important;background:#fffaf0!important;color:#c7831d!important;font-size:20px!important;line-height:1!important;cursor:pointer!important;box-shadow:none!important}
.ceremonial-close:hover{background:#f7ead2!important;transform:none!important}
.ceremonial-eyebrow{margin-top:2px;color:#c7831d;font-family:Georgia,serif;font-size:.78rem;font-weight:700;letter-spacing:.22em;text-transform:uppercase}
.ceremonial-sheet h3{margin:8px 46px 5px!important;color:#c7831d!important;font-family:"Playfair Display",Georgia,serif!important;font-size:clamp(2rem,5vw,3rem)!important;font-weight:600!important;line-height:1.08!important;text-align:center!important}
.ceremonial-star{margin:8px 0 7px;color:#d99a36;font-size:.8rem}
.ceremonial-date{margin:0 0 20px!important;padding:0!important;border:0!important;color:#a77850!important;font-family:"EB Garamond",Georgia,serif;font-size:1.15rem!important;font-style:italic;font-weight:500!important;text-align:center!important}
.ceremonial-rule{display:flex;align-items:center;justify-content:center;gap:13px;margin:15px auto 8px;color:#d49530}
.ceremonial-rule::before,.ceremonial-rule::after{content:"";width:74px;height:1px;background:#efb95d}
.ceremonial-rule span{font-size:.72rem}
.ceremonial-subtitle{margin:0 0 18px;color:#a77850;font-family:"EB Garamond",Georgia,serif;font-size:1.18rem;font-style:italic}

/* announcement reference */
.ceremonial-window{width:92px;height:98px;margin:8px auto 14px;border:2px solid #d9962c;border-bottom-width:3px;border-radius:46px 46px 0 0;display:flex;align-items:center;justify-content:center;color:#d9962c;font-size:2rem;background:linear-gradient(180deg,rgba(255,255,255,.5),rgba(248,238,220,.35));box-shadow:inset 0 0 0 5px #fffaf0,inset 0 0 0 6px rgba(217,150,44,.42)}
.ceremonial-window span{transform:translateY(3px)}
.announcement-sheet{width:min(92vw,560px)!important;padding-top:36px!important}
.announcement-sheet h3{font-size:clamp(2.4rem,7vw,3.35rem)!important;text-transform:none!important}
.ceremonial-announcement-image{display:block;width:calc(100% - 36px)!important;max-height:300px!important;margin:0 18px 18px!important;border:1px solid #edc77f!important;border-radius:12px!important;object-fit:cover!important;box-shadow:none!important}
.ceremonial-message{position:relative;margin:14px 24px 18px!important;padding:22px 26px!important;border:0!important;border-radius:13px!important;background:#f7ecd8!important;color:#60412e!important;font-family:"EB Garamond",Georgia,serif!important;font-size:1.22rem!important;line-height:1.5!important;text-align:center!important;white-space:normal!important}
.ceremonial-message::before,.ceremonial-message::after{content:"";position:absolute;width:20px;height:20px}
.ceremonial-message::before{left:8px;top:8px;border-left:2px solid #efb14d;border-top:2px solid #efb14d;border-radius:6px 0 0 0}
.ceremonial-message::after{right:8px;bottom:8px;border-right:2px solid #efb14d;border-bottom:2px solid #efb14d;border-radius:0 0 6px 0}
.ceremonial-message p{margin:.15em 0 .6em}.ceremonial-message p:last-child{margin-bottom:0}
.ceremonial-message ul,.ceremonial-message ol{display:inline-block;text-align:left;margin:.4em auto;padding-left:1.4em}
.ceremonial-footer{margin:13px 0 0;color:#b28761;font-family:Georgia,serif;font-size:.78rem;letter-spacing:.08em}

/* daily schedule reference */
.calendar-sheet{width:min(94vw,760px)!important;padding-top:31px!important}
.calendar-sheet h3{font-size:clamp(2rem,5vw,2.85rem)!important}
.mass-timeline{position:relative;margin:8px 0 24px;padding-top:130px}
.timeline-arc{position:absolute;left:8%;right:8%;top:4px;height:128px;overflow:hidden}
.timeline-arc::before{content:"";position:absolute;left:5%;right:5%;bottom:-75px;height:150px;border:3px solid #dc9a32;border-bottom:0;border-radius:50% 50% 0 0;transform:scaleY(.9)}
.timeline-arc::after{content:"";position:absolute;left:50%;top:2px;width:30px;height:30px;margin-left:-15px;border-radius:50%;background:#dda13f;box-shadow:0 0 0 12px #f8e3b8}
.timeline-arc span::before,.timeline-arc span::after{content:"";position:absolute;bottom:3px;width:17px;height:17px;border:3px solid #c98923;border-radius:50%;background:#fffaf0}
.timeline-arc span::before{left:5%}.timeline-arc span::after{right:5%}
.mass-cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.mass-timeline.two .mass-cards{grid-template-columns:repeat(2,minmax(0,1fr));max-width:480px;margin:auto}.mass-timeline.one .mass-cards{grid-template-columns:minmax(0,280px);justify-content:center}
.mass-card{padding:15px 10px 16px;border-top:2px solid #efb653;border-radius:13px;background:#f8eedc;text-align:center}
.mass-card em{display:block;margin-bottom:2px;color:#a77b55;font-family:"EB Garamond",Georgia,serif;font-size:.86rem}
.mass-card strong{display:block;color:#d08b24;font-family:"Playfair Display",Georgia,serif;font-size:1.55rem;line-height:1.05}
.mass-card small{display:block;margin:2px 0 9px;color:#a77b55;font-family:Georgia,serif;font-size:.72rem;font-style:italic}
.mass-card h4{margin:0!important;color:#60402b!important;font-family:"Playfair Display",Georgia,serif!important;font-size:1rem!important}
.ceremonial-extra{margin:14px 0 0;padding:15px 18px;border:1px solid #ead6ae;border-radius:12px;background:rgba(248,238,220,.52);text-align:left}
.extra-heading{margin-bottom:7px;color:#bd7d20;font-family:Georgia,serif;font-size:.75rem;font-weight:700;letter-spacing:.13em;text-transform:uppercase}
.extra-heading span{margin-right:6px}.extra-row{display:grid;grid-template-columns:115px 1fr;gap:13px;padding:10px 0;border-top:1px solid #eadcc4}.extra-row:first-of-type{border-top:0}.extra-row time{color:#c38325;font-weight:700;font-size:.78rem}.extra-row strong{display:block;color:#5d3c28}.extra-row small{display:block;margin-top:2px;color:#9a7559}.extra-row p{margin:3px 0 0;color:#745945;font-size:.84rem;line-height:1.4}.ceremonial-empty{margin:24px 0 8px;padding:28px;border:1px solid #ead6ae;border-radius:12px;background:#f8eedc;color:#9b7658;font-family:Georgia,serif;font-style:italic}
@media(max-width:620px){.ceremonial-sheet{padding:28px 16px 22px!important}.ceremonial-close{right:15px!important;top:15px!important}.ceremonial-sheet h3{margin-left:30px!important;margin-right:30px!important}.ceremonial-window{width:74px;height:80px}.ceremonial-message{margin-left:5px!important;margin-right:5px!important;padding:20px 18px!important}.mass-timeline{padding-top:82px}.timeline-arc{height:84px}.timeline-arc::before{bottom:-55px;height:100px}.timeline-arc::after{width:23px;height:23px;margin-left:-11px;box-shadow:0 0 0 8px #f8e3b8}.mass-cards,.mass-timeline.two .mass-cards{grid-template-columns:1fr!important}.timeline-arc span::before,.timeline-arc span::after{display:none}.extra-row{grid-template-columns:1fr;gap:3px}}


/* ONE-POLAROID SCRAPBOOK MODALS */
.scrapbook-overlay{background:rgba(45,34,24,.28)!important;backdrop-filter:blur(7px)!important}.scrapbook-dialog{width:min(96vw,900px)!important;max-width:900px!important;max-height:92dvh!important;padding:0!important;border:0!important;background:transparent!important}.scrapbook-dialog::backdrop{background:rgba(45,34,24,.28)!important;backdrop-filter:blur(7px)!important}
.scrapbook-sheet{--bg:#fbf3e4;--ink:#4c2f1d;--gold:#d38d27;position:relative!important;width:min(96vw,900px)!important;min-height:500px!important;max-height:90dvh!important;overflow:auto!important;display:grid!important;grid-template-columns:minmax(0,1.22fr) minmax(260px,.78fr)!important;gap:34px!important;align-items:center!important;padding:40px 42px!important;border:1px solid #ead3a7!important;border-radius:0!important;background-color:var(--bg)!important;background-image:radial-gradient(circle,rgba(199,143,61,.16) 1px,transparent 1.15px)!important;background-size:15px 15px!important;box-shadow:0 28px 80px rgba(54,37,23,.20)!important;text-align:left!important}.scrapbook-sheet::before,.scrapbook-sheet::after{display:none!important}.scrapbook-sheet>*{position:relative;z-index:1}.scrap-right{display:flex;justify-content:center}.scrap-close{position:absolute!important;z-index:20!important;right:17px!important;top:15px!important;width:28px!important;height:28px!important;border:1px solid rgba(211,141,39,.22)!important;border-radius:50%!important;background:#fffdf8!important;color:#9a6a32!important;font-size:18px!important;cursor:pointer!important}
.scrap-date-stamp{width:76px;height:76px;margin:0 0 20px 4px;border:1.7px solid var(--gold);border-radius:50%;display:flex;flex-direction:column;align-items:center;justify-content:center;color:#bd771c;text-align:center;transform:rotate(-2deg);box-shadow:inset 0 0 0 4px var(--bg),inset 0 0 0 5px rgba(211,141,39,.48)}.scrap-date-stamp span{font:700 8px Georgia;letter-spacing:.15em}.scrap-date-stamp strong{font:700 25px 'Playfair Display',Georgia}.scrap-date-stamp small{font:700 7px Georgia;letter-spacing:.1em}.scrap-title{margin:0!important;color:var(--ink)!important;font-family:'Playfair Display',Georgia,serif!important;font-size:clamp(2.3rem,5vw,3.65rem)!important;font-weight:700!important;line-height:1.02!important;text-align:left!important}.scrap-squiggle{width:142px;height:13px;margin:7px 0 20px;background:radial-gradient(18px 7px at 18px 0,transparent 65%,#efbd69 68% 75%,transparent 78%) 0 0/36px 13px repeat-x}.scrap-copy{margin:0!important;padding:0!important;background:transparent!important;border:0!important;color:#5a402d!important;font:1rem/1.62 Arial,sans-serif!important;text-align:left!important}.scrap-copy::before,.scrap-copy::after{display:none!important}.scrap-kicker{margin-top:17px;color:#c47d22;font:italic .98rem 'EB Garamond',Georgia,serif}
.scrap-polaroid{position:relative;width:min(100%,280px);margin:0;padding:10px 10px 32px;background:#fffdf8;box-shadow:0 12px 24px rgba(67,45,28,.18);transform:rotate(-5deg)}.scrap-tape{position:absolute;z-index:5;left:50%;top:-14px;width:64px;height:25px;transform:translateX(-50%) rotate(-5deg);background:rgba(235,183,91,.58)}.scrap-polaroid>img,.scrap-scene{display:block;width:100%;height:285px;object-fit:cover;background:#d8a15e}.scrap-polaroid>img[hidden],.scrap-scene[hidden]{display:none!important}.scrap-polaroid figcaption{position:absolute;left:12px;right:12px;bottom:8px;color:#9b6b42;font:italic .86rem 'EB Garamond',Georgia,serif;text-align:center}
.scrap-scene{position:relative;overflow:hidden}.sky{position:absolute;inset:0;background:linear-gradient(#263b61,#566b8a 30%,#e0a45f 58%,#f2c66f 72%,#5f472b 73%)}.rays{position:absolute;left:50%;top:35%;width:150%;height:90%;transform:translate(-50%,-50%);background:repeating-conic-gradient(from 248deg at 50% 75%,rgba(255,220,130,.3) 0 7deg,transparent 7deg 15deg)}.hill{position:absolute;left:-12%;right:-12%;border-radius:50% 50% 0 0}.h1{height:105px;bottom:34px;background:#4d3c27;transform:rotate(-3deg)}.h2{height:82px;bottom:-15px;background:#2f271d;transform:rotate(4deg)}.church{position:absolute;left:50%;bottom:46px;width:96px;height:112px;transform:translateX(-50%)}.church em{position:absolute;left:14px;right:14px;bottom:0;height:62px;background:#4a321e;clip-path:polygon(0 24%,50% 0,100% 24%,100% 100%,0 100%)}.church i{position:absolute;left:36px;top:15px;width:25px;height:72px;background:#53361e;clip-path:polygon(50% 0,100% 27%,100% 100%,0 100%,0 27%)}.church b{position:absolute;z-index:4;left:42px;top:0;color:#f5cf76;font-size:18px}.church span{position:absolute;z-index:5;left:42px;bottom:0;width:15px;height:28px;border-radius:8px 8px 0 0;background:#e6a844;box-shadow:0 0 18px rgba(255,195,83,.65)}
.scrap-schedule-list{max-width:540px}.scrap-list-group{margin:0 0 15px}.scrap-group-label{margin:16px 0 7px;color:#c47d22;font:italic .92rem 'EB Garamond',Georgia}.scrap-schedule-row{display:grid;grid-template-columns:auto minmax(24px,1fr) auto;gap:7px;align-items:end;margin-bottom:9px;color:#503522;font-size:.96rem}.scrap-schedule-row strong,.scrap-schedule-row time{white-space:nowrap}.scrap-dots{height:1px;margin-bottom:5px;border-bottom:1px dotted #dda450}.scrap-row-note{margin:-4px 0 9px;color:#8a6c54;font-size:.78rem}.scrap-empty{padding:12px 0;color:#8a6c54;font:italic 1rem 'EB Garamond',Georgia}
@media(max-width:760px){.scrapbook-sheet{grid-template-columns:1fr!important;gap:25px!important;min-height:0!important;padding:32px 24px 28px!important}.scrap-right{order:-1}.scrap-polaroid{width:min(72vw,245px);transform:rotate(-3deg)}.scrap-polaroid>img,.scrap-scene{height:225px}.scrap-title{font-size:clamp(2rem,11vw,3rem)!important}}@media(max-width:460px){.scrapbook-sheet{padding:28px 18px 24px!important}.scrap-schedule-row{grid-template-columns:1fr auto}.scrap-dots{display:none}.scrap-schedule-row strong{white-space:normal}.scrap-polaroid{width:min(76vw,220px)}.scrap-polaroid>img,.scrap-scene{height:195px}}


/* ENHANCED DAILY SCHEDULE MODAL — NO PHOTO */
.schedule-dialog{width:min(94vw,760px)!important;max-width:760px!important;max-height:92dvh!important;padding:0!important;border:0!important;border-radius:26px!important;background:transparent!important;overflow:visible!important}.schedule-dialog::backdrop{background:rgba(48,35,24,.38)!important;backdrop-filter:blur(7px)!important}.schedule-sheet{--iv:#fffaf0;--card:#fbf0dc;--gold:#d99a32;--brown:#4a2f1e;--muted:#8c6b50;position:relative!important;width:100%!important;max-height:90dvh!important;overflow:auto!important;padding:34px 38px 26px!important;border:1px solid rgba(218,166,83,.46)!important;border-radius:26px!important;background:radial-gradient(circle at 1px 1px,rgba(205,155,75,.09) 1px,transparent 1.2px) 0 0/17px 17px,linear-gradient(180deg,#fffdf8,var(--iv))!important;box-shadow:0 30px 85px rgba(55,38,24,.25)!important;color:var(--brown)!important}.schedule-sheet::before{content:""!important;display:block!important;position:absolute!important;inset:8px!important;pointer-events:none!important;border:1px solid rgba(218,166,83,.24)!important;border-radius:20px!important}.schedule-sheet::after{display:none!important}.schedule-close{position:absolute!important;z-index:10!important;top:20px!important;right:20px!important;width:38px!important;height:38px!important;border:1px solid #ead8b9!important;border-radius:50%!important;background:#fff8eb!important;color:#a47b4e!important;font:400 24px/1 Arial,sans-serif!important;cursor:pointer!important;transition:.2s ease!important}.schedule-close:hover{background:var(--brown)!important;border-color:var(--brown)!important;color:#fff!important;transform:rotate(90deg)!important}.schedule-heading{display:grid!important;grid-template-columns:100px minmax(0,1fr)!important;gap:22px!important;align-items:center!important;padding:0 52px 26px 0!important;border-bottom:1px solid rgba(201,155,84,.20)!important}.schedule-date-card{position:relative!important;width:100px!important;height:118px!important;display:flex!important;flex-direction:column!important;align-items:center!important;justify-content:center!important;overflow:hidden!important;border-radius:19px!important;background:linear-gradient(180deg,#f4c86e,#e6a63b)!important;color:#fff!important;box-shadow:0 11px 24px rgba(184,119,24,.22)!important}.schedule-date-card::after{content:""!important;position:absolute!important;left:0!important;right:0!important;bottom:0!important;height:31px!important;background:rgba(154,94,11,.27)!important}.schedule-date-card span{position:relative!important;z-index:1!important;margin-bottom:4px!important;font-size:.70rem!important;font-weight:800!important;letter-spacing:.15em!important}.schedule-date-card strong{position:relative!important;z-index:1!important;font-family:"Playfair Display",Georgia,serif!important;font-size:2.75rem!important;line-height:.9!important}.schedule-date-card small{position:absolute!important;z-index:2!important;bottom:9px!important;font-size:.68rem!important;font-weight:800!important;letter-spacing:.09em!important}.schedule-eyebrow{display:inline-flex!important;padding:5px 12px!important;margin-bottom:8px!important;border-radius:999px!important;background:#fbefd8!important;color:#ca8423!important;font-size:.76rem!important;font-weight:800!important}.schedule-heading h3{margin:0!important;color:var(--brown)!important;font-family:"Playfair Display",Georgia,serif!important;font-size:clamp(2rem,5vw,2.75rem)!important;line-height:1.05!important;letter-spacing:-.025em!important}.schedule-gold-line{width:54px!important;height:4px!important;margin:12px 0 8px!important;border-radius:99px!important;background:linear-gradient(90deg,#eab758,#c98421)!important}#calendarFullDate{margin:0!important;color:var(--muted)!important;font-family:"EB Garamond",Georgia,serif!important;font-size:.96rem!important;font-style:italic!important}.schedule-body{padding:25px 0 4px!important}.schedule-section{margin:0 0 22px!important}.schedule-section-title{display:grid!important;grid-template-columns:1fr auto 1fr!important;gap:12px!important;align-items:center!important;margin:2px 3px 13px!important;color:#a8722f!important;font-family:"EB Garamond",Georgia,serif!important;font-size:.92rem!important;font-style:italic!important}.schedule-section-title span{height:1px!important;background:linear-gradient(90deg,transparent,#e3c185)!important}.schedule-section-title span:last-child{background:linear-gradient(90deg,#e3c185,transparent)!important}.schedule-items{display:grid!important;gap:12px!important}.schedule-item{display:grid!important;grid-template-columns:132px minmax(0,1fr)!important;gap:20px!important;align-items:center!important;min-height:100px!important;padding:14px 20px 14px 14px!important;border:1px solid rgba(221,188,131,.28)!important;border-radius:19px!important;background:linear-gradient(135deg,#fbf1df,#f9edd8)!important;box-shadow:0 6px 18px rgba(83,55,31,.045)!important;transition:.2s ease!important}.schedule-item:hover{transform:translateY(-2px)!important;border-color:rgba(211,154,50,.44)!important;box-shadow:0 11px 25px rgba(83,55,31,.075)!important}.schedule-time{min-height:70px!important;display:flex!important;align-items:center!important;justify-content:center!important;padding:10px!important;border-radius:14px!important;background:linear-gradient(145deg,#f4c76d,#e7a331)!important;color:#fff!important;text-align:center!important;box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 7px 15px rgba(190,125,28,.12)!important}.schedule-time span{font-family:"Playfair Display",Georgia,serif!important;font-size:1.05rem!important;font-weight:700!important;line-height:1.2!important}.schedule-item-copy h4{margin:0 0 7px!important;color:var(--brown)!important;font-family:"Playfair Display",Georgia,serif!important;font-size:1.28rem!important;line-height:1.15!important}.schedule-badge{display:inline-flex!important;padding:4px 9px!important;border:1px solid #efd9b0!important;border-radius:999px!important;background:#fffaf0!important;color:#c47f21!important;font-size:.68rem!important;font-weight:800!important}.schedule-event .schedule-time{background:linear-gradient(145deg,#d8b86e,#bd8f3b)!important}.schedule-booking .schedule-time{background:linear-gradient(145deg,#b7c79b,#84986b)!important}.schedule-category{margin:7px 0 0!important;color:#9a713e!important;font-size:.76rem!important;font-weight:700!important}.schedule-description{margin:6px 0 0!important;color:#78614f!important;font-size:.82rem!important;line-height:1.45!important}.schedule-empty{padding:45px 25px!important;border:1px dashed #e1c794!important;border-radius:18px!important;background:#fcf3e3!important;text-align:center!important}.schedule-empty-icon{margin-bottom:8px!important;color:#d59839!important;font-size:1.8rem!important}.schedule-empty h4{margin:0 0 5px!important;color:var(--brown)!important;font-family:"Playfair Display",Georgia,serif!important;font-size:1.25rem!important}.schedule-empty p{max-width:430px!important;margin:0 auto!important;color:var(--muted)!important;font-size:.86rem!important;line-height:1.5!important}.schedule-footer{display:flex!important;align-items:center!important;justify-content:center!important;gap:12px!important;margin-top:10px!important;padding-top:18px!important;border-top:1px solid rgba(201,155,84,.20)!important;color:#b67b2d!important}.schedule-footer p{margin:0!important;font-family:"EB Garamond",Georgia,serif!important;font-size:.82rem!important;font-style:italic!important;letter-spacing:.05em!important}@media(max-width:620px){.schedule-sheet{padding:26px 17px 20px!important;border-radius:20px!important}.schedule-heading{grid-template-columns:76px minmax(0,1fr)!important;gap:14px!important;padding:0 36px 20px 0!important}.schedule-date-card{width:76px!important;height:94px!important;border-radius:15px!important}.schedule-date-card strong{font-size:2.15rem!important}.schedule-date-card::after{height:27px!important}.schedule-heading h3{font-size:1.7rem!important}.schedule-eyebrow{font-size:.66rem!important;padding:4px 9px!important}.schedule-item{grid-template-columns:105px minmax(0,1fr)!important;gap:13px!important;min-height:88px!important;padding:11px!important;border-radius:15px!important}.schedule-time{min-height:64px!important;border-radius:11px!important}.schedule-time span{font-size:.88rem!important}.schedule-item-copy h4{font-size:1.04rem!important}}@media(max-width:420px){.schedule-heading{grid-template-columns:68px minmax(0,1fr)!important}.schedule-date-card{width:68px!important;height:88px!important}.schedule-item{grid-template-columns:1fr!important}.schedule-time{min-height:54px!important}.schedule-time span{font-size:1rem!important}}

/* =========================================================
   REFINED ANNOUNCEMENT DETAILS — EDITORIAL PARISH BULLETIN
   One photo only; dynamic title/content/date/image preserved.
========================================================= */
#announcementDialog.scrapbook-overlay{
  background:rgba(47,35,26,.38)!important;
  backdrop-filter:blur(8px)!important;
}
#announcementDialog .scrapbook-sheet{
  --an-bg:#fffaf0;--an-ink:#452d20;--an-body:#665044;--an-gold:#c98b32;--an-line:#ead5ad;
  width:min(94vw,880px)!important;min-height:480px!important;max-height:90dvh!important;
  grid-template-columns:minmax(0,1.18fr) minmax(250px,.82fr)!important;
  gap:46px!important;align-items:center!important;padding:54px 58px!important;
  border:1px solid rgba(201,139,50,.38)!important;border-radius:24px!important;
  background:
    radial-gradient(circle at 1px 1px,rgba(201,139,50,.10) 1px,transparent 1.15px) 0 0/18px 18px,
    linear-gradient(145deg,#fffdf7,#fff8e9)!important;
  box-shadow:0 32px 90px rgba(54,38,27,.24)!important;
}
#announcementDialog .scrapbook-sheet::before{
  content:""!important;display:block!important;position:absolute!important;inset:9px!important;
  border:1px solid rgba(201,139,50,.18)!important;border-radius:17px!important;pointer-events:none!important;
}
#announcementDialog .scrap-left{display:flex!important;flex-direction:column!important;align-items:flex-start!important;min-width:0!important}
#announcementDialog .scrap-date-stamp{display:none!important}
#announcementDialog .scrap-left::before{
  content:"PARISH ANNOUNCEMENT";display:inline-flex;margin:0 0 15px;padding:6px 11px;
  border:1px solid #ead4a9;border-radius:999px;background:#fff4dd;color:#b97825;
  font:800 .68rem/1 Arial,sans-serif;letter-spacing:.14em;
}
#announcementDialog .scrap-title{
  max-width:100%!important;margin:0!important;color:var(--an-ink)!important;
  font-family:'Playfair Display',Georgia,serif!important;font-size:clamp(2.5rem,5.5vw,4rem)!important;
  line-height:.98!important;letter-spacing:-.035em!important;
}
#announcementDialog .scrap-squiggle{display:none!important}
#announcementDialog .scrap-title::after{
  content:"";display:block;width:62px;height:3px;margin:17px 0 20px;border-radius:10px;
  background:linear-gradient(90deg,#e9b85f,#bd7824);
}
#announcementDialog .scrap-copy{
  position:relative!important;width:100%!important;max-width:500px!important;
  margin:0!important;padding:20px 22px!important;border:1px solid rgba(218,185,127,.42)!important;
  border-radius:16px!important;background:rgba(255,247,230,.76)!important;color:var(--an-body)!important;
  font-family:Arial,sans-serif!important;font-size:1rem!important;line-height:1.72!important;
  box-shadow:0 8px 24px rgba(77,51,31,.045)!important;
  overflow:visible!important;
}
#announcementDialog .scrap-copy > *{position:relative!important;z-index:2!important;}
#announcementDialog .scrap-copy::before{
  content:"“"!important;display:block!important;position:static!important;
  width:auto!important;height:28px!important;margin:-2px 0 4px!important;padding:0!important;
  color:#d7a24f!important;background:transparent!important;
  font:700 2.35rem/1 Georgia,serif!important;line-height:.8!important;
  pointer-events:none!important;
}
#announcementDialog .scrap-copy::after{display:none!important}
#announcementDialog .scrap-copy p:first-child{margin-top:0!important}
#announcementDialog .scrap-copy p:last-child{margin-bottom:0!important}
#announcementDialog .scrap-kicker{
  order:-1!important;margin:0 0 9px!important;color:#9b7b61!important;
  font:italic .94rem/1.3 'EB Garamond',Georgia,serif!important;
}
#announcementDialog .scrap-kicker::before{content:"Published • ";color:#c58a36;font-style:normal;font-weight:700}
#announcementDialog .scrap-right{align-self:center!important;padding:8px 5px!important}
#announcementDialog .scrap-polaroid{
  width:min(100%,255px)!important;padding:9px 9px 34px!important;
  border:1px solid #eee5d8!important;background:#fff!important;
  transform:rotate(2.2deg)!important;box-shadow:0 18px 38px rgba(58,40,27,.18)!important;
}
#announcementDialog .scrap-polaroid>img,#announcementDialog .scrap-scene{
  width:100%!important;height:260px!important;object-fit:cover!important;
}
#announcementDialog .scrap-tape{
  top:-13px!important;width:66px!important;height:24px!important;background:rgba(229,178,91,.55)!important;
  transform:translateX(-50%) rotate(-4deg)!important;
}
#announcementDialog .scrap-polaroid figcaption{
  bottom:9px!important;color:#9a704f!important;font-size:.82rem!important;
}
#announcementDialog .scrap-close{
  top:20px!important;right:20px!important;width:36px!important;height:36px!important;
  border:1px solid #ead9bd!important;background:#fff9ed!important;color:#98724f!important;
  box-shadow:none!important;transition:.2s ease!important;
}
#announcementDialog .scrap-close:hover{background:#4b3324!important;color:#fff!important;border-color:#4b3324!important;transform:rotate(90deg)!important}
@media(max-width:760px){
 #announcementDialog .scrapbook-sheet{grid-template-columns:1fr!important;gap:26px!important;padding:42px 25px 30px!important}
 #announcementDialog .scrap-right{order:0!important}
 #announcementDialog .scrap-polaroid{width:min(70vw,235px)!important;transform:rotate(1.5deg)!important}
 #announcementDialog .scrap-polaroid>img,#announcementDialog .scrap-scene{height:225px!important}
 #announcementDialog .scrap-title{font-size:clamp(2.25rem,11vw,3.25rem)!important}
 #announcementDialog .scrap-copy{padding:18px!important;font-size:.94rem!important}
}


/* =========================================================
   DAILY SCHEDULE — SMART PARISH PALETTE MATCH
   Warm Ivory #FFF9ED | Champagne Gold #D4AF37 | Soft Gold #E7CF82
   Deep Brown #3B2A1F | Medium Brown #5A4030 | Cream #F6E8C8
========================================================= */
.schedule-sheet{
  --iv:#FFF9ED!important;--card:#FFFEFA!important;--gold:#D4AF37!important;
  --brown:#3B2A1F!important;--muted:#5A4030!important;
  border-color:#E7CF82!important;
  background:radial-gradient(circle at 1px 1px,rgba(212,175,55,.075) 1px,transparent 1.15px) 0 0/17px 17px,linear-gradient(180deg,#FFFEFA,#FFF9ED)!important;
  box-shadow:0 26px 70px rgba(59,42,31,.18)!important;
}
.schedule-sheet::before{border-color:rgba(212,175,55,.30)!important}
.schedule-close{border-color:#E7CF82!important;background:#FFFEFA!important;color:#95701F!important}
.schedule-close:hover{background:#3B2A1F!important;border-color:#3B2A1F!important;color:#FFFEFA!important}
.schedule-heading{border-bottom-color:rgba(212,175,55,.22)!important}
.schedule-date-card{
  background:linear-gradient(180deg,#DFC56F 0%,#C9A646 72%,#B58B2A 100%)!important;
  box-shadow:0 10px 22px rgba(149,112,31,.18)!important;
}
.schedule-date-card::after{background:rgba(117,87,25,.25)!important}
.schedule-eyebrow{background:#F6E8C8!important;color:#95701F!important;border:1px solid #E7CF82!important}
.schedule-heading h3{color:#3B2A1F!important}
.schedule-gold-line{background:linear-gradient(90deg,#D4AF37,#95701F)!important}
#calendarFullDate{color:#5A4030!important}
.schedule-section-title{color:#95701F!important}
.schedule-section-title span{background:linear-gradient(90deg,transparent,#E7CF82)!important}
.schedule-section-title span:last-child{background:linear-gradient(90deg,#E7CF82,transparent)!important}
.schedule-item{
  border-color:#E7CF82!important;
  background:linear-gradient(135deg,#FFFEFA,#FFF9ED)!important;
  box-shadow:0 6px 16px rgba(59,42,31,.045)!important;
}
.schedule-item:hover{border-color:#D4AF37!important;box-shadow:0 10px 22px rgba(59,42,31,.075)!important}
.schedule-time{
  background:linear-gradient(145deg,#DFC56F,#C9A646)!important;
  color:#3B2A1F!important;
  box-shadow:inset 0 1px 0 rgba(255,255,255,.45),0 6px 14px rgba(149,112,31,.12)!important;
}
.schedule-event .schedule-time{background:linear-gradient(145deg,#E7CF82,#D4AF37)!important;color:#3B2A1F!important}
.schedule-booking .schedule-time{background:linear-gradient(145deg,#F0DFA5,#DFC56F)!important;color:#3B2A1F!important}
.schedule-item-copy h4{color:#3B2A1F!important}
.schedule-badge{border-color:#E7CF82!important;background:#FFF9ED!important;color:#95701F!important}
.schedule-category{color:#95701F!important}.schedule-description{color:#5A4030!important}
.schedule-empty{border-color:#E7CF82!important;background:#FFF9ED!important}
.schedule-empty-icon{color:#D4AF37!important}.schedule-empty h4{color:#3B2A1F!important}.schedule-empty p{color:#5A4030!important}
.schedule-footer{border-top-color:rgba(212,175,55,.22)!important;color:#95701F!important}

</style>




<style id="sp-fixed-responsive-header">
/* Keep navigation visible while the landing page scrolls. */
html{scroll-padding-top:100px}
body.lp{overflow-x:clip}
.lp-header{
 position:sticky!important;top:0!important;z-index:10000!important;
 width:100%;box-sizing:border-box;background:#FFF9ED!important;
 box-shadow:0 4px 20px rgba(59,42,31,.08);
}
.lp-header .lp-brand,.lp-header .lp-actions{flex-shrink:0}
.lp-header .lp-nav{min-width:0}
.lp-mobile-menu-button{display:none;align-items:center;justify-content:center;gap:8px;
 min-width:44px;min-height:44px;padding:8px 12px;border:1px solid #DCC58F;
 border-radius:12px;background:#FFFEFA;color:#3B2A1F;font:inherit;font-weight:700;cursor:pointer}
.lp-mobile-menu-button svg{width:21px;height:21px;stroke:currentColor;fill:none;stroke-width:2;stroke-linecap:round}
@media(max-width:1100px){
 .lp-header{padding:12px 22px!important;gap:12px!important}
 .lp-header .lp-nav{gap:12px!important}
 .lp-header .lp-nav a{font-size:.9rem!important}
 .lp-header .lp-actions{gap:8px!important}
 .lp-header .lp-actions .btn{padding:10px 13px!important;white-space:nowrap}
}
@media(max-width:850px){
 html{scroll-padding-top:82px}
 .lp-header{display:flex!important;flex-wrap:wrap!important;align-items:center!important;justify-content:space-between!important;padding:11px 16px!important;gap:10px!important}
 .lp-header .lp-brand{min-width:0;flex:1 1 auto;font-size:clamp(1.15rem,4.5vw,1.55rem)!important}
 .lp-header .lp-emblem{flex-shrink:0}
 .lp-mobile-menu-button{display:inline-flex;order:2}
 .lp-header .lp-actions{order:3;display:flex!important;align-items:center;gap:7px!important}
 .lp-header .lp-actions .btn{font-size:.82rem!important;padding:9px 11px!important}
 .lp-header .lp-nav{display:none!important;order:4;flex:0 0 100%;width:100%;margin:0!important;padding:10px 0 3px!important;
 border-top:1px solid #E7CF82;flex-direction:column!important;align-items:stretch!important;gap:2px!important}
 .lp-header .lp-nav.is-open{display:flex!important}
 .lp-header .lp-nav a{display:block!important;padding:12px 14px!important;border-radius:10px;font-size:1rem!important}
 .lp-header .lp-nav a:hover,.lp-header .lp-nav a:focus-visible{background:#F6E8C8}
}
@media(max-width:550px){
 .lp-header .lp-brand{order:1;flex:1 1 calc(100% - 65px)}
 .lp-mobile-menu-button{order:2}
 .lp-header .lp-actions{order:3;width:100%;justify-content:flex-end}
 .lp-header .lp-actions .btn{flex:1;text-align:center;justify-content:center}
 .lp-header .lp-nav{order:4}
}
/* Compact mobile header: only brand + menu until expanded. */
@media(max-width:850px){
 .lp-header{padding:10px 16px!important;gap:0 8px!important;align-content:start!important}
 .lp-header .lp-brand{order:1!important;flex:1 1 0!important;width:auto!important;min-width:0!important;margin:0!important;gap:9px!important;font-size:clamp(1.05rem,4.6vw,1.45rem)!important}
 .lp-header .lp-emblem{width:44px!important;height:48px!important;min-width:44px!important}
 .lp-mobile-menu-button{order:2!important;flex:0 0 auto!important;min-width:44px!important;min-height:42px!important;padding:8px 10px!important;margin:0!important;font-size:.88rem!important;gap:6px!important}
 .lp-header .lp-nav{order:3!important;flex:0 0 100%!important;width:100%!important;max-height:calc(100dvh - 180px);overflow-y:auto;margin-top:10px!important;padding:8px 0!important}
 .lp-header .lp-actions{display:none!important;order:4!important;flex:0 0 100%!important;width:100%!important;min-width:0!important;margin:0!important;padding:10px 0 4px!important;border-top:1px solid #E7CF82;gap:8px!important;justify-content:stretch!important}
 .lp-header.mobile-nav-open .lp-actions{display:flex!important}
 .lp-header .lp-actions .btn{flex:1 1 0!important;min-width:0!important;justify-content:center!important;text-align:center!important;padding:10px 7px!important;font-size:clamp(.76rem,2.7vw,.9rem)!important}
}
@media(max-width:390px){
 .lp-header{padding:9px 12px!important}
 .lp-header .lp-brand{font-size:1.08rem!important}
 .lp-mobile-menu-button span{display:none}
}
@media(prefers-reduced-motion:no-preference){html{scroll-behavior:smooth}}
</style>

</head>





<body class="lp">





<!-- =========================================================

     HEADER

\========================================================= -->



<header class="lp-header">



    <a class="lp-brand" href="index.php">



        <span class="lp-emblem" aria-hidden="true"></span>



        <span>Smart Parish</span>



    </a>





    <button class="lp-mobile-menu-button" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="sp-main-navigation">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg><span>Menu</span>
    </button>

    <nav class="lp-nav" id="sp-main-navigation" aria-label="Main">



        <a href="#services">Home</a>



        <a href="#how">How it works</a>



        <a href="#guidelines">Service Guidelines</a>



        <a href="#portal">Parishioners</a>



        <a href="#location">Location</a>



    </nav>





    <div class="lp-actions">



        <a class="btn lp-ghost" href="parishioner/login.php">Log in</a>



        <a class="btn btn-gold" href="parishioner/register.php">Create Account</a>



    </div>



</header>







<main>





<!-- =========================================================

     HERO

\========================================================= -->



<section class="lp-hero">



    <div class="lp-art" aria-hidden="true">



        <div class="lp-halo">



            <span class="disc gold"></span>



            <span class="disc wood"></span>



            <div class="mark">

                <i></i>

                <b></b>

                <i></i>

            </div>



            <div class="arches">

                <span></span>

                <span></span>

                <span></span>

            </div>



        </div>



    </div>





    <div class="lp-hero-inner">



        <div class="lp-hero-copy">



            <div class="lp-eyebrow">Smart Parish Management</div>



            <h1>Sacred Order. Seamless Stewardship.</h1>



            <p class="lp-lead">

                From Mass schedules to certificates and appointments —

                everything your parish needs, in one reverent place.

            </p>



            <div class="hero-cross" aria-hidden="true">

                <svg viewBox="0 0 24 24">

                    <path d="M12 3v18M7 9h10"/>

                </svg>

            </div>



            <div class="lp-hero-actions">



                <a class="btn btn-gold" href="parishioner/login.php">Sign In</a>



                <a class="btn lp-ghost" href="#how">See how it works</a>



            </div>



            <div class="lp-hero-note" aria-hidden="true">



                <span>Masses</span>

                <i></i>



                <span>Certificates</span>

                <i></i>



                <span>Appointments</span>

                <i></i>



                <span>Giving</span>



            </div>



        </div>



    </div>



</section>







<!-- =========================================================

     PARISH UPDATES — ANNOUNCEMENTS + FULL EVENT CALENDAR

\========================================================= -->



<section class="lp-section lp-updates" id="services">



    <div class="lp-wrap">



        <div class="lp-title">

            <div class="lp-eyebrow">Parish Updates</div>

            <h2>Announcements &amp; Event Calendar</h2>

            <div class="orn" aria-hidden="true"><i></i></div>

            <p>Stay informed with parish announcements, Holy Mass schedules, events and approved booking times.</p>

        </div>



        <div class="lp-updates-grid">



            <!-- ANNOUNCEMENTS -->

            <section class="lp-update-panel" aria-labelledby="homeAnnouncementsTitle">



                <div class="lp-update-head">

                    <h3 id="homeAnnouncementsTitle">Announcements</h3>

                    <span class="lp-update-count"><?= count($latestAnnouncements) ?></span>

                </div>



                <?php if (!$latestAnnouncements): ?>



                    <div class="lp-update-empty">

                        No announcements have been published yet. Please check back soon.

                    </div>



                <?php else: ?>



                    <div class="lp-announcement-list">



                        <?php foreach ($latestAnnouncements as $announcement): ?>

                            <?php

                            $announcementText = trim(

                                preg_replace(

                                    '/\s+/',

                                    ' ',

                                    strip_tags((string)($announcement['content'] ?? ''))

                                )

                            );



                            $announcementImage = trim((string)($announcement['image'] ?? ''));



                            if ($announcementImage !== '' &&

                                !preg_match('~^(?:https?:)?//|^data:~i', $announcementImage)) {

                                $announcementImage = ltrim($announcementImage, '/');



                                if (str_starts_with($announcementImage, '../')) {

                                    $announcementImage = preg_replace('~^(\.\./)+~', '', $announcementImage);

                                }

                            }

                            ?>



                            <article

                                class="lp-announcement-card<?= !empty($announcement['is_pinned']) ? ' is-pinned' : '' ?> js-announcement"

                                tabindex="0"

                                role="button"

                                aria-label="View announcement: <?= htmlspecialchars((string)$announcement['title'], ENT_QUOTES, 'UTF-8') ?>"

                                data-title="<?= htmlspecialchars((string)$announcement['title'], ENT_QUOTES, 'UTF-8') ?>"

                                data-date="<?= !empty($announcement['published_at']) ? htmlspecialchars(date('F j, Y', strtotime((string)$announcement['published_at'])), ENT_QUOTES, 'UTF-8') : '' ?>"

                                data-image="<?= htmlspecialchars($announcementImage, ENT_QUOTES, 'UTF-8') ?>"

                                data-content="<?= htmlspecialchars((string)($announcement['content'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"

                            >
                                <div class="lp-announcement-layout">
                                    <div class="lp-announcement-thumb<?= $announcementImage !== '' ? ' has-image' : ' is-generated' ?>"
                                         <?= $announcementImage !== '' ? 'style="background-image:url(\'' . htmlspecialchars($announcementImage, ENT_QUOTES, 'UTF-8') . '\')"' : '' ?> aria-hidden="true">
                                        <?php if ($announcementImage === ''): ?>
                                            <span class="lp-auto-cross">✦</span>
                                            <span class="lp-auto-title"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$announcement['title'], 0, 18)), ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="lp-announcement-copy">
                                <div class="lp-announcement-top">

                                    <h4><?= htmlspecialchars((string)$announcement['title'], ENT_QUOTES, 'UTF-8') ?></h4>



                                    <?php if (!empty($announcement['is_pinned'])): ?>

                                        <span class="lp-pin">Pinned</span>

                                    <?php endif; ?>

                                </div>



                                <?php if (!empty($announcement['published_at'])): ?>

                                    <span class="lp-update-meta">

                                        <?= date('F j, Y', strtotime((string)$announcement['published_at'])) ?>

                                    </span>

                                <?php endif; ?>



                                <?php if ($announcementText !== ''): ?>

                                    <p class="lp-update-excerpt">

                                        <?= htmlspecialchars($announcementText, ENT_QUOTES, 'UTF-8') ?>

                                    </p>

                                <?php endif; ?>

                                <button type="button" class="lp-announcement-view">
                                    View details <span aria-hidden="true">→</span>
                                </button>
                                    </div>
                                </div>
                            </article>



                        <?php endforeach; ?>



                    </div>



                <?php endif; ?>



            </section>





            <!-- EVENT CALENDAR -->

            <section class="lp-update-panel" aria-labelledby="homeEventsTitle">



                <div class="lp-update-head">

                    <h3 id="homeEventsTitle">Event Calendar</h3>

                </div>



                <div class="lp-calendar-nav">

                    <a class="btn lp-ghost" href="?month=<?= htmlspecialchars($prevMonth, ENT_QUOTES, 'UTF-8') ?>#services">← Previous</a>



                    <div class="lp-calendar-month">

                        <?= date('F Y', strtotime($first)) ?>

                    </div>



                    <a class="btn lp-ghost" href="?month=<?= htmlspecialchars($nextMonth, ENT_QUOTES, 'UTF-8') ?>#services">Next →</a>

                </div>



                <div class="lp-calendar-key">

                    <span><i></i> Parish event</span>

                    <span><i class="mass"></i> Holy Mass</span>

                    <span><i class="booking"></i> Approved appointment</span>

                    <span>Click any day to view its schedule</span>

                </div>



                <div class="lp-calendar-grid">



                    <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $weekday): ?>

                        <div class="lp-calendar-weekday"><?= $weekday ?></div>

                    <?php endforeach; ?>



                    <?php for ($i = 1; $i < $offset; $i++): ?>

                        <div class="lp-calendar-day empty" aria-hidden="true"></div>

                    <?php endfor; ?>



                    <?php for ($d = 1; $d <= $days; $d++): ?>

                        <?php

                        $date = $month . '-' . str_pad((string)$d, 2, '0', STR_PAD_LEFT);



                        $dayMasses = $calendarMasses[$date] ?? [];

                        $dayEvents = $calendarEvents[$date] ?? [];

                        $dayBookings = $calendarAppointments[$date] ?? [];



                        $count = count($dayMasses) + count($dayEvents) + count($dayBookings);



                        $visibleEntries = [];



                        foreach ($dayMasses as $x) {

                            $visibleEntries[] = [

                                'type' => 'mass',

                                'text' => date('g:i A', strtotime((string)$x['start_time'])) . ' · ' . $x['title']

                            ];

                        }



                        foreach ($dayEvents as $x) {

                            $visibleEntries[] = [

                                'type' => 'event',

                                'text' => (!empty($x['start_time']) ? date('g:i A', strtotime((string)$x['start_time'])) . ' · ' : '') . $x['title']

                            ];

                        }



                        foreach ($dayBookings as $x) {

                            $visibleEntries[] = [

                                'type' => 'booking',

                                'text' => date('g:i A', strtotime((string)$x['start_time'])) . ' · ' . $x['display_name']

                            ];

                        }



                        $visibleEntries = array_slice($visibleEntries, 0, 2);

                        ?>



                        <div

                            class="lp-calendar-day<?= $date === $parishToday ? ' is-today' : '' ?>"

                            data-date="<?= htmlspecialchars($date, ENT_QUOTES, 'UTF-8') ?>"

                            tabindex="0"

                            role="button"

                            aria-label="View schedule for <?= date('F j, Y', strtotime($date)) ?>"

                        >

                            <strong class="lp-calendar-number"><?= $d ?></strong>



                            <?php if ($count > 0): ?>

                                <span class="lp-cal-count"><?= $count ?></span>

                            <?php endif; ?>



                            <?php foreach ($visibleEntries as $entry): ?>

                                <span class="lp-cal-entry <?= htmlspecialchars($entry['type'], ENT_QUOTES, 'UTF-8') ?>">

                                    <?= htmlspecialchars($entry['text'], ENT_QUOTES, 'UTF-8') ?>

                                </span>

                            <?php endforeach; ?>



                            <span class="lp-mobile-dots" aria-hidden="true">

                                <?php if ($dayMasses): ?><i class="mass"></i><?php endif; ?>

                                <?php if ($dayEvents): ?><i></i><?php endif; ?>

                                <?php if ($dayBookings): ?><i class="booking"></i><?php endif; ?>

                            </span>



                            <?php if ($count > 2): ?>

                                <span class="lp-cal-more">+<?= $count - 2 ?> more</span>

                            <?php endif; ?>

                        </div>



                    <?php endfor; ?>



                </div>



            </section>



        </div>



        <p class="lp-updates-note">

            Announcements, events and Mass schedules shown here are managed by the parish office.

        </p>



    </div>



</section>





    </div>

</section>


<!-- =========================================================
     HOW IT WORKS
========================================================= -->

<section class="lp-section lp-how" id="how">

    <div class="lp-wrap">

        <div class="lp-title">

            <h2>How it works</h2>

            <div class="orn" aria-hidden="true"><i></i></div>

            <p>Three simple steps to connect with your parish online.</p>

        </div>


        <div class="lp-steps">

            <div class="lp-step">
                <div class="num">1</div>
                <h3>Create your account</h3>
                <p>
                    Register your parishioner account using your
                    basic information and contact details.
                </p>
            </div>

            <div class="lp-step">
                <div class="num">2</div>
                <h3>Choose a parish service</h3>
                <p>
                    Select the service, certificate or appointment
                    that you need and provide the required details.
                </p>
            </div>

            <div class="lp-step">
                <div class="num">3</div>
                <h3>Track your request</h3>
                <p>
                    View your appointment, request status and updates
                    directly from your parishioner dashboard.
                </p>
            </div>

        </div>

    </div>

</section>



<!-- =========================================================
     SERVICE GUIDELINES (managed from Admin > Guidelines & Rules)
========================================================= -->

<section class="lp-section lp-guidelines" id="guidelines">

    <div class="lp-wrap">

        <div class="lp-title">

            <div class="lp-eyebrow">Before You Book</div>

            <h2>Service Guidelines</h2>

            <div class="orn" aria-hidden="true"><i></i></div>

            <p>
                Please review these guidelines before requesting
                a parish service, appointment or certificate.
            </p>

        </div>


        <?php if (!$guidelineGroups): ?>

            <div class="lp-g-empty">
                <span class="sparkle" aria-hidden="true">✦</span>
                Guidelines will be posted here soon. Please check back later
                or contact the parish office if you have questions.
            </div>

        <?php else: ?>

            <!-- Compact guideline cards (details open in a popup) -->
            <div class="lp-g-grid">

            <?php $i = 0; ?>
            <?php foreach ($guidelineGroups as $key => $group): ?>
                <?php foreach ($group['items'] as $g): $i++; ?>

                    <article class="lp-gcard lp-reveal" style="--d:<?= (($i - 1) % 3) * 80 ?>ms">

                        <button
                            type="button"
                            class="lp-gc"
                            data-target="gb-<?= $i ?>"
                            data-title="<?= htmlspecialchars($g['title'], ENT_QUOTES) ?>"
                            data-topic="<?= htmlspecialchars($group['label'], ENT_QUOTES) ?>"
                            aria-haspopup="dialog"
                        >
                            <span class="lp-gc-badge"><?= lp_icon(lp_cat_icon($group['label'])) ?></span>

                            <span class="lp-gc-text">
                                <em class="lp-gc-topic"><?= htmlspecialchars($group['label']) ?></em>
                                <strong><?= htmlspecialchars($g['title']) ?></strong>
                            </span>

                            <span class="lp-gc-go" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                            </span>
                        </button>

                        <template id="gb-<?= $i ?>"><?= guideline_render($g['body']) ?></template>

                    </article>

                <?php endforeach; ?>
            <?php endforeach; ?>

            </div>

            <!-- Details popup -->
            <dialog class="lp-gmodal" id="gDialog" aria-labelledby="gDlgTitle">
                <div class="lp-gm-panel">
                    <button type="button" class="lp-gm-x" id="gDlgClose" aria-label="Close">×</button>
                    <span class="lp-gm-topic" id="gDlgTopic"></span>
                    <h3 id="gDlgTitle"></h3>
                    <div class="lp-g-body" id="gDlgBody"></div>
                </div>
            </dialog>

        <?php endif; ?>

    </div>

</section>



<!-- =========================================================
     PARISHIONER EXPERIENCE
========================================================= -->

<section class="lp-section" id="portal">

    <div class="lp-wrap lp-split">

        <!-- Left Side -->

        <div>

            <h2>A calm portal for every parishioner</h2>

            <p>
                Requests, schedules and news stay together,
                on desktop, tablet and phone.
            </p>

            <ul class="lp-checks">

                <li>
                    <div>
                        <b>Live schedule checks</b>
                        <span>
                            Times that overlap Holy Masses, events or
                            other bookings are never offered.
                        </span>
                    </div>
                </li>

                <li>
                    <div>
                        <b>Documents and payments</b>
                        <span>
                            Upload requirements and pay by cash or
                            GCash with a receipt.
                        </span>
                    </div>
                </li>

                <li>
                    <div>
                        <b>Clear status updates</b>
                        <span>
                            See every step and every note from the
                            parish office.
                        </span>
                    </div>
                </li>

                <li>
                    <div>
                        <b>QR pass for the office</b>
                        <span>
                            Show your pass when you arrive for a
                            confirmed appointment.
                        </span>
                    </div>
                </li>

            </ul>

        </div>


        <!-- Sample Portal -->

        <div class="lp-panel" aria-label="Sample portal view">

            <header>

                <h3>Your parish at a glance</h3>

                <span class="pill">Sample view</span>

            </header>


            <div class="lp-stats">

                <div class="lp-stat">
                    <span>Upcoming</span>
                    <strong>2</strong>
                </div>

                <div class="lp-stat">
                    <span>Pending</span>
                    <strong>1</strong>
                </div>

                <div class="lp-stat">
                    <span>Completed</span>
                    <strong>5</strong>
                </div>

            </div>


            <div class="lp-row">

                <div class="dot">✝</div>

                <div>
                    <b>Wedding</b>
                    <small>Saturday · 2:00 PM</small>
                </div>

                <span class="badge approved">Approved</span>

            </div>


            <div class="lp-row">

                <div class="dot">✝</div>

                <div>
                    <b>Certificate Request</b>
                    <small>Baptismal certificate</small>
                </div>

                <span class="badge pending">Pending</span>

            </div>

        </div>

    </div>

</section>



<!-- =========================================================
     PARISH LOCATION
========================================================= -->

<section class="lp-section lp-location" id="location">

    <div class="lp-wrap">

        <div class="lp-title">
            <div class="lp-eyebrow">Visit Our Parish</div>
            <h2>Find San Vicente Ferrer Parish</h2>
            <div class="orn" aria-hidden="true"><i></i></div>
            <p>Use the interactive map below to locate the parish and get directions for your visit.</p>
        </div>

        <div class="lp-location-grid">

            <div class="lp-location-info">
                <h3>San Vicente Ferrer Parish</h3>

                <p>Planning to visit the parish office, attend Mass, or come for a scheduled appointment? You can use the map to view the parish location and open turn-by-turn directions.</p>

                <div class="lp-location-address">
                    <strong>Parish Location</strong><br>
                    Liloan, Cebu, Philippines
                </div>

                <p>The map is interactive — you can zoom, move around, and open the location directly in Google Maps.</p>

                <div class="lp-location-actions">
                    <a class="btn btn-gold" href="https://maps.app.goo.gl/fcttffJ8BcJjCtn3A" target="_blank" rel="noopener noreferrer">Get Directions →</a>
                </div>
            </div>

            <div class="lp-location-map">
                <iframe
                    src="https://www.google.com/maps?q=San+Vicente+Ferrer+Parish,+Liloan,+Cebu&amp;ll=10.3997754,123.9742171&amp;z=17&amp;output=embed"
                    title="San Vicente Ferrer Parish location"
                    loading="lazy"
                    allowfullscreen
                    referrerpolicy="no-referrer-when-downgrade">
                </iframe>
            </div>

        </div>

    </div>

</section>


<!-- =========================================================


<!-- =========================================================
     SCRIPTURE
========================================================= -->

<section class="lp-verse">

    <div class="verse-inner">

        <blockquote>
            “Whatever you do, work at it with all your heart,
            as working for the Lord.”
        </blockquote>

        <cite>Colossians 3:23</cite>

        <a class="btn btn-gold" href="parishioner/login.php">Sign In</a>

    </div>

</section>


</main>



<!-- =========================================================
     FOOTER
========================================================= -->

<footer class="lp-footer">

    <a class="lp-brand" href="index.php">

        <span class="lp-emblem" aria-hidden="true"></span>

        <span>Smart Parish</span>

    </a>


    <nav aria-label="Footer">

        <a href="#services">Services</a>

        <a href="#guidelines">Guidelines</a>

        <a href="parishioner/login.php">Log in</a>

        <a href="parishioner/register.php">Create account</a>

    </nav>


    <span class="tag">Built for the Church</span>

    <span>© <?= date('Y') ?> Smart Parish</span>

</footer>



<!-- ANNOUNCEMENT DETAILS MODAL -->
<div class="lp-announcement-modal scrapbook-overlay" id="announcementDialog" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="announcementDialogTitle">
  <div class="lp-announcement-modal-panel scrapbook-sheet" role="document">
    <button type="button" class="scrap-close" data-close-announcement aria-label="Close">×</button>
    <div class="scrap-left">
      <div class="scrap-date-stamp" aria-hidden="true"><span id="announcementStampWeekday">SUN</span><strong id="announcementStampDay">1</strong><small id="announcementStampMonth">OCT 2026</small></div>
      <h3 class="scrap-title" id="announcementDialogTitle"></h3><div class="scrap-squiggle"></div>
      <div class="scrap-copy" id="announcementDialogContent"></div><div class="scrap-kicker" id="announcementPublishedDate">Published</div>
    </div>
    <div class="scrap-right"><figure class="scrap-polaroid"><i class="scrap-tape"></i><img id="announcementDialogImage" alt="" hidden><div class="scrap-scene" id="announcementGeneratedScene"><div class="sky"></div><div class="rays"></div><div class="hill h1"></div><div class="hill h2"></div><div class="church"><b>✦</b><i></i><em></em><span></span></div></div><figcaption id="announcementPolaroidCaption">Smart Parish</figcaption></figure></div>
  </div>
</div>
<!-- DAY SCHEDULE MODAL -->
<dialog class="lp-public-modal schedule-dialog" id="calendarDayDialog" aria-labelledby="calendarDayTitle">
  <div class="lp-public-modal-panel schedule-sheet">
    <button type="button" class="schedule-close" data-close-calendar aria-label="Close">×</button>
    <div class="schedule-heading">
      <div class="schedule-date-card" aria-hidden="true"><span id="calendarStampWeekday">SUN</span><strong id="calendarStampDay">1</strong><small id="calendarStampMonth">OCT 2026</small></div>
      <div class="schedule-heading-copy">
        <span class="schedule-eyebrow" id="calendarDaySubtitle">Daily schedule</span>
        <h3 id="calendarDayTitle">Today’s Masses</h3>
        <div class="schedule-gold-line" aria-hidden="true"></div>
        <p id="calendarFullDate"></p>
      </div>
    </div>
    <div class="schedule-body" id="calendarDayBody"></div>
    <div class="schedule-footer"><span>✦</span><p>San Vicente Ferrer Parish</p><span>✦</span></div>
  </div>
</dialog>

<script>

(() => {

    'use strict';



    const announcementDialog = document.getElementById('announcementDialog');
    const announcementTitle = document.getElementById('announcementDialogTitle');
    const announcementImage = document.getElementById('announcementDialogImage');
    const announcementGeneratedScene = document.getElementById('announcementGeneratedScene');
    const announcementPolaroidCaption = document.getElementById('announcementPolaroidCaption');
    const announcementContent = document.getElementById('announcementDialogContent');
    const announcementPublishedDate = document.getElementById('announcementPublishedDate');
    const announcementStampWeekday = document.getElementById('announcementStampWeekday');
    const announcementStampDay = document.getElementById('announcementStampDay');
    const announcementStampMonth = document.getElementById('announcementStampMonth');

    function setScrapStamp(value, w, d, m) {
        const x = new Date(value); if (Number.isNaN(x.getTime())) return;
        w.textContent=x.toLocaleDateString(undefined,{weekday:'short'}).toUpperCase(); d.textContent=x.getDate(); m.textContent=x.toLocaleDateString(undefined,{month:'short',year:'numeric'}).toUpperCase();
    }

    function openAnnouncement(card) {
        if (!announcementDialog || !card) return;

        announcementTitle.textContent = card.dataset.title || '';
        if (announcementPublishedDate) announcementPublishedDate.textContent = card.dataset.date || 'Published';
        setScrapStamp(card.dataset.date || '', announcementStampWeekday, announcementStampDay, announcementStampMonth);

        // Show the complete announcement and preserve admin bold/italic/list formatting.
        announcementContent.innerHTML = card.dataset.content || '<p>No additional details available.</p>';

        const image = card.dataset.image || '';
        if (image) {
            announcementImage.src = image;
            announcementImage.alt = card.dataset.title || 'Announcement image';
            announcementImage.hidden = false;
            if (announcementGeneratedScene) announcementGeneratedScene.hidden = true;
        } else {
            announcementImage.removeAttribute('src');
            announcementImage.alt = '';
            announcementImage.hidden = true;
            if (announcementGeneratedScene) announcementGeneratedScene.hidden = false;
        }
        if (announcementPolaroidCaption) announcementPolaroidCaption.textContent = card.dataset.date || 'Smart Parish';

        const panel = announcementDialog.querySelector('.lp-announcement-modal-panel');
        if (panel) panel.scrollTop = 0;
        announcementDialog.classList.add('is-open');
        announcementDialog.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }

    function closeAnnouncement() {
        if (!announcementDialog) return;
        announcementDialog.classList.remove('is-open');
        announcementDialog.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }

    document.querySelectorAll('.js-announcement').forEach(card => {
        card.addEventListener('click', () => openAnnouncement(card));
        card.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openAnnouncement(card);
            }
        });

        const detailsButton = card.querySelector('.lp-announcement-view');
        if (detailsButton) {
            detailsButton.addEventListener('click', event => {
                event.preventDefault();
                event.stopPropagation();
                openAnnouncement(card);
            });
        }
    });

    if (announcementDialog) {
        const closeButton = announcementDialog.querySelector('[data-close-announcement]');
        if (closeButton) closeButton.addEventListener('click', closeAnnouncement);

        announcementDialog.addEventListener('click', event => {
            if (event.target === announcementDialog) closeAnnouncement();
        });

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && announcementDialog.classList.contains('is-open')) {
                closeAnnouncement();
            }
        });
    }

    const calendarData = <?= json_encode($calendarModalData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    const calendarDialog = document.getElementById('calendarDayDialog');

    const calendarDayTitle = document.getElementById('calendarDayTitle');

    const calendarDayBody = document.getElementById('calendarDayBody');
    const calendarDaySubtitle = document.getElementById('calendarDaySubtitle');
    const calendarFullDate = document.getElementById('calendarFullDate');
    const calendarStampWeekday = document.getElementById('calendarStampWeekday');
    const calendarStampDay = document.getElementById('calendarStampDay');
    const calendarStampMonth = document.getElementById('calendarStampMonth');



    function escapeHtml(value) {

        const div = document.createElement('div');

        div.textContent = value ?? '';

        return div.innerHTML;

    }



    function openCalendarDay(date) {
        if (!calendarDialog) return;

        const rows = calendarData[date] || [];
        const dateObject = new Date(date + 'T00:00:00');
        const masses = rows.filter(row => row.type === 'mass');
        const events = rows.filter(row => row.type === 'event');
        const bookings = rows.filter(row => row.type === 'booking');

        setScrapStamp(date + 'T00:00:00', calendarStampWeekday, calendarStampDay, calendarStampMonth);
        if (calendarFullDate) calendarFullDate.textContent = dateObject.toLocaleDateString(undefined,{weekday:'long',month:'long',day:'numeric',year:'numeric'});
        const onlyMasses = masses.length > 0 && events.length === 0 && bookings.length === 0;
        calendarDayTitle.textContent = onlyMasses ? 'Today’s Masses' : 'Parish Schedule';
        if (calendarDaySubtitle) calendarDaySubtitle.textContent = onlyMasses ? `${masses.length} ${masses.length === 1 ? 'Mass' : 'Masses'} today` : 'Daily schedule';
        const renderCards=(items,type,label)=>{if(!items.length)return '';const cards=items.map(row=>`<article class="schedule-item schedule-${type}"><div class="schedule-time"><span>${escapeHtml(row.time || 'Time to be announced')}</span></div><div class="schedule-item-copy"><h4>${escapeHtml(row.title)}</h4><span class="schedule-badge">${type==='mass'?'Holy Mass':type==='event'?'Parish Event':'Approved Booking'}</span>${row.category?`<p class="schedule-category">${escapeHtml(row.category)}</p>`:''}${row.description?`<p class="schedule-description">${escapeHtml(row.description)}</p>`:''}</div></article>`).join('');return `<section class="schedule-section">${label?`<div class="schedule-section-title"><span></span><strong>${escapeHtml(label)}</strong><span></span></div>`:''}<div class="schedule-items">${cards}</div></section>`};
        calendarDayBody.innerHTML = rows.length ? renderCards(masses,'mass','')+renderCards(events,'event','Parish Events')+renderCards(bookings,'booking','Approved Bookings') : '<div class="schedule-empty"><div class="schedule-empty-icon">✦</div><h4>No schedule for this day</h4><p>The parish office has not posted a Mass, event, or approved booking for this date.</p></div>';

        calendarDialog.querySelector('.lp-public-modal-panel').scrollTop = 0;
        calendarDialog.showModal();
        document.body.style.overflow = 'hidden';
    }

    document.querySelectorAll('.lp-calendar-day[data-date]').forEach(day => {

        day.addEventListener('click', () => openCalendarDay(day.dataset.date));



        day.addEventListener('keydown', event => {

            if (event.key === 'Enter' || event.key === ' ') {

                event.preventDefault();

                openCalendarDay(day.dataset.date);

            }

        });

    });



    if (calendarDialog) {

        calendarDialog.querySelector('[data-close-calendar]')

            .addEventListener('click', () => calendarDialog.close());



        calendarDialog.addEventListener('click', event => {

            if (event.target === calendarDialog) {

                calendarDialog.close();

            }

        });



        calendarDialog.addEventListener('close', () => {

            document.body.style.overflow = '';

        });

    }

})();

</script>





<!-- =========================================================

     GUIDELINES: scroll reveal + details popup

\========================================================= -->

<script>

(() => {

  'use strict';



  const section = document.getElementById('guidelines');

  if (!section) return;



  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;



  /* ---------- Scroll reveal ---------- */

  const revealEls = section.querySelectorAll('.lp-reveal');



  function reveal(el) {

    el.classList.add('in');

    setTimeout(() => el.classList.add('settled'), 900);

  }



  if ('IntersectionObserver' in window && !reduceMotion) {

    const io = new IntersectionObserver((entries) => {

      entries.forEach(entry => {

        if (entry.isIntersecting) {

          reveal(entry.target);

          io.unobserve(entry.target);

        }

      });

    }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });

    revealEls.forEach(el => io.observe(el));

  } else {

    revealEls.forEach(el => el.classList.add('in', 'settled'));

  }



  /* ---------- Details popup ---------- */

  const dlg    = document.getElementById('gDialog');

  const dTitle = document.getElementById('gDlgTitle');

  const dTopic = document.getElementById('gDlgTopic');

  const dBody  = document.getElementById('gDlgBody');

  if (!dlg) return;



  section.querySelectorAll('.lp-gc').forEach(btn => {

    btn.addEventListener('click', () => {

      const tpl = document.getElementById(btn.dataset.target);

      dTitle.textContent = btn.dataset.title || '';

      dTopic.textContent = btn.dataset.topic || '';

      dBody.innerHTML    = tpl ? tpl.innerHTML : '';

      dlg.querySelector('.lp-gm-panel').scrollTop = 0;

      dlg.showModal();

      document.body.style.overflow = 'hidden';

    });

  });



  document.getElementById('gDlgClose').addEventListener('click', () => dlg.close());



  // Click on the dimmed background closes the popup

  dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });



  // Restores page scrolling for every way of closing (button, Esc, backdrop)

  dlg.addEventListener('close', () => { document.body.style.overflow = ''; });

})();

</script>






<script>
(() => {
 const grid=document.querySelector('.lp-updates-grid'); if(!grid)return;
 const panels=grid.querySelectorAll(':scope > .lp-update-panel'); if(panels.length<2)return;
 const left=panels[0], right=panels[1], desktop=window.matchMedia('(min-width: 981px)');
 function sync(){ left.style.minHeight=''; right.style.minHeight=''; if(!desktop.matches)return; requestAnimationFrame(()=>{ const h=Math.max(left.scrollHeight,right.scrollHeight,left.getBoundingClientRect().height,right.getBoundingClientRect().height); left.style.minHeight=Math.ceil(h)+'px'; right.style.minHeight=Math.ceil(h)+'px'; }); }
 window.addEventListener('load',sync); window.addEventListener('resize',sync); if(desktop.addEventListener)desktop.addEventListener('change',sync); if('ResizeObserver' in window){const ro=new ResizeObserver(sync); ro.observe(right);} sync();
})();
</script>

<script>
/* Mobile navigation: no page refresh and closes after selecting a section. */
(() => {
 const header=document.querySelector('.lp-header');
 const toggle=header?.querySelector('.lp-mobile-menu-button');
 const nav=header?.querySelector('#sp-main-navigation');
 if(!toggle||!nav)return;
 const close=()=>{nav.classList.remove('is-open');header.classList.remove('mobile-nav-open');toggle.setAttribute('aria-expanded','false')};
 toggle.addEventListener('click',()=>{const open=nav.classList.toggle('is-open');header.classList.toggle('mobile-nav-open',open);toggle.setAttribute('aria-expanded',String(open))});
 nav.querySelectorAll('a').forEach(link=>link.addEventListener('click',close));
 document.addEventListener('keydown',e=>{if(e.key==='Escape')close()});
 document.addEventListener('click',e=>{if(!header.contains(e.target))close()});
 window.matchMedia('(min-width: 851px)').addEventListener('change',close);
})();
</script>

</body>

</html>