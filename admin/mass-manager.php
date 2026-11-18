
<?php
require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');

date_default_timezone_set('Asia/Manila');

$days = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday'
];

/* =========================================================
   POST ACTIONS
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    try {
        if ($action === 'save') {
            $date = trim($_POST['mass_date'] ?? '');

            $weekday = ($_POST['weekday'] ?? '') === ''
                ? null
                : (int)$_POST['weekday'];

            $start = trim($_POST['start_time'] ?? '');
            $end = trim($_POST['end_time'] ?? '');

            $title = trim($_POST['title'] ?? 'Holy Mass');
            $lang = trim($_POST['language'] ?? 'Cebuano');

            if (
                ($date === '' &&
                    ($weekday === null || $weekday < 0 || $weekday > 6))
                ||
                ($date !== '' &&
                    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))
                ||
                !preg_match('/^\d{2}:\d{2}$/', $start)
                ||
                !preg_match('/^\d{2}:\d{2}$/', $end)
                ||
                $end <= $start
                ||
                !$title
            ) {
                throw new Exception(
                    'Enter a valid day, title, and time range.'
                );
            }

            if ($date !== '') {
                if (
                    !checkdate(
                        (int)substr($date, 5, 2),
                        (int)substr($date, 8, 2),
                        (int)substr($date, 0, 4)
                    )
                ) {
                    throw new Exception('Invalid calendar date.');
                }

                $weekday = null;

                $stmt = $pdo->prepare(
                    'INSERT IGNORE INTO mass_day_overrides (mass_date)
                     VALUES (?)'
                );

                $stmt->execute([$date]);
            }

            if ($id) {
                $exists = $pdo->prepare(
                    'SELECT id FROM mass_schedules WHERE id = ?'
                );

                $exists->execute([$id]);

                if (!$exists->fetchColumn()) {
                    throw new Exception('Mass schedule not found.');
                }
            }

            /*
             * Prevent overlapping active Masses on the same
             * weekday or the same special date.
             */
            $conflict = $pdo->prepare(
                'SELECT id
                 FROM mass_schedules
                 WHERE id <> ?
                   AND active = 1
                   AND (
                        (
                            mass_date IS NULL
                            AND ? IS NULL
                            AND weekday = ?
                        )
                        OR
                        (
                            mass_date = ?
                            AND ? IS NOT NULL
                        )
                   )
                   AND start_time < ?
                   AND end_time > ?
                 LIMIT 1'
            );

            $conflict->execute([
                $id,
                $date ?: null,
                $weekday,
                $date ?: null,
                $date ?: null,
                $end,
                $start
            ]);

            if ($conflict->fetchColumn()) {
                throw new Exception(
                    'This Mass overlaps another active Mass on the same schedule.'
                );
            }

            if ($id) {
                $stmt = $pdo->prepare(
                    'UPDATE mass_schedules
                     SET weekday = ?,
                         mass_date = ?,
                         title = ?,
                         language = ?,
                         start_time = ?,
                         end_time = ?
                     WHERE id = ?'
                );

                $stmt->execute([
                    $weekday,
                    $date ?: null,
                    $title,
                    $lang,
                    $start,
                    $end,
                    $id
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO mass_schedules
                     (
                         weekday,
                         mass_date,
                         title,
                         language,
                         start_time,
                         end_time
                     )
                     VALUES (?, ?, ?, ?, ?, ?)'
                );

                $stmt->execute([
                    $weekday,
                    $date ?: null,
                    $title,
                    $lang,
                    $start,
                    $end
                ]);
            }

            flash('success', 'Mass schedule saved.');

        } elseif ($action === 'toggle' && $id) {
            $stmt = $pdo->prepare(
                'UPDATE mass_schedules
                 SET active = 1 - active
                 WHERE id = ?'
            );

            $stmt->execute([$id]);

            flash('success', 'Mass status updated.');

        } elseif ($action === 'delete' && $id) {
            $stmt = $pdo->prepare(
                'DELETE FROM mass_schedules WHERE id = ?'
            );

            $stmt->execute([$id]);

            flash('success', 'Mass removed.');

        } elseif ($action === 'override') {
            $date = trim($_POST['mass_date'] ?? '');

            if (
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
                ||
                !checkdate(
                    (int)substr($date, 5, 2),
                    (int)substr($date, 8, 2),
                    (int)substr($date, 0, 4)
                )
            ) {
                throw new Exception('Choose a valid date.');
            }

            $stmt = $pdo->prepare(
                'INSERT IGNORE INTO mass_day_overrides (mass_date)
                 VALUES (?)'
            );

            $stmt->execute([$date]);

            flash(
                'success',
                'Special schedule activated. Regular weekly Masses are replaced on this date. Add special Mass times below.'
            );

        } elseif ($action === 'restore') {
            $date = trim($_POST['mass_date'] ?? '');

            if (
                !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
                ||
                !checkdate(
                    (int)substr($date, 5, 2),
                    (int)substr($date, 8, 2),
                    (int)substr($date, 0, 4)
                )
            ) {
                throw new Exception('Invalid override date.');
            }

            $stmt = $pdo->prepare(
                'DELETE FROM mass_schedules WHERE mass_date = ?'
            );

            $stmt->execute([$date]);

            $stmt = $pdo->prepare(
                'DELETE FROM mass_day_overrides WHERE mass_date = ?'
            );

            $stmt->execute([$date]);

            flash(
                'success',
                'Regular weekly Masses restored for that date.'
            );
        }

    } catch (Throwable $ex) {
        flash('error', $ex->getMessage());
    }

    redirect('mass-manager.php');
}

/* =========================================================
   LOAD SCHEDULES
========================================================= */

$weekly = $pdo->query(
    'SELECT *
     FROM mass_schedules
     WHERE mass_date IS NULL
     ORDER BY weekday, start_time'
)->fetchAll(PDO::FETCH_ASSOC);

$special = $pdo->query(
    'SELECT m.*, o.note
     FROM mass_day_overrides o
     LEFT JOIN mass_schedules m
       ON m.mass_date = o.mass_date
     ORDER BY o.mass_date DESC, m.start_time'
)->fetchAll(PDO::FETCH_ASSOC);

$overrides = $pdo->query(
    'SELECT mass_date
     FROM mass_day_overrides
     ORDER BY mass_date DESC'
)->fetchAll(PDO::FETCH_COLUMN);

/* Calculate each weekday's total for the heading. */
$dayCounts = array_fill(0, 7, 0);

foreach ($weekly as $schedule) {
    $dayNumber = (int)$schedule['weekday'];

    if ($dayNumber >= 0 && $dayNumber <= 6) {
        $dayCounts[$dayNumber]++;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Mass Manager | Smart Parish</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>
/* =========================================================
   SMART PARISH MASS MANAGER
   Elegant cream, brown and gold design
========================================================= */

.mass-manager-page {
    --mass-brown: #5B4636;
    --mass-dark: #3F3025;
    --mass-gold: #C49A4A;
    --mass-gold-light: #E4C77E;
    --mass-cream: #F7F4EE;
    --mass-white: #FFFFFF;
    --mass-text: #2F2924;
    --mass-muted: #756B61;
    --mass-border: #E5DED3;
    --mass-soft-gold: #F8F0E2;
    --mass-green: #477A5B;
    --mass-red: #A6534B;
}

.mass-manager-page [hidden] {
    display: none !important;
}

.mass-manager-page .main {
    min-width: 0;
}

/* ---------------- HEADER ---------------- */

.mass-manager-page .topbar {
    align-items: center;
    gap: 20px;
}

.mass-manager-page .topbar .dashboard-heading {
    position: relative;
    flex: 1 1 auto;
    min-width: 0;
}

.mass-manager-page .dashboard-heading h1 {
    margin: 3px 0 10px;
    color: var(--mass-light);
    font-weight: 800;
    letter-spacing: -.035em;
}

.mass-manager-page .dashboard-bible-verse {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 5px 7px;
    margin: 0;
    color: var(--mass-muted);
    line-height: 1.5;
}

.mass-manager-page .verse-ornament {
    color: var(--mass-gold);
    font-size: 14px;
}

.mass-manager-page .verse-quote {
    color: var(--mass-muted);
    font-family: Georgia, "Times New Roman", serif;
    font-size: 14px;
    font-style: italic;
}

.mass-manager-page .verse-reference {
    color: #8C6B36;
    font-size: 13px;
    font-weight: 700;
}

.mass-manager-page .topbar > div:last-child {
    flex-shrink: 0;
}

/* ---------------- PAGE LAYOUT ---------------- */

.mass-manager-page .mass-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 20px;
    margin-top: 22px;
}

.mass-manager-page .mass-manager-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 18px;
}

.mass-manager-page .mass-manager-head h2 {
    margin: 0;
    color: var(--mass-dark);
    font-size: 1.35rem;
    font-weight: 800;
    letter-spacing: -.025em;
}

.mass-manager-page .mass-manager-head p {
    margin: 7px 0 0;
    color: var(--mass-muted);
    line-height: 1.6;
}

.mass-manager-page .mass-head-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 9px;
}

/* ---------------- BUTTONS ---------------- */

.mass-manager-page .btn {
    border-radius: 10px;
    font-weight: 650;
    transition:
        background .2s ease,
        border-color .2s ease,
        color .2s ease,
        transform .2s ease;
}

.mass-manager-page .mass-head-actions .btn:not(.light) {
    background: var(--mass-brown);
    color: #fff;
    border: 1px solid var(--mass-brown);
}

.mass-manager-page .mass-head-actions .btn:not(.light):hover {
    background: var(--mass-dark);
    transform: translateY(-1px);
}

.mass-manager-page .mass-head-actions .btn.light,
.mass-manager-page .topbar .btn.light {
    background: #fff;
    color: var(--mass-brown);
    border: 1px solid var(--mass-border);
}

.mass-manager-page .mass-head-actions .btn.light:hover,
.mass-manager-page .topbar .btn.light:hover {
    background: var(--mass-soft-gold);
    border-color: var(--mass-gold);
}

/* ---------------- MAIN CARD ---------------- */

.mass-manager-page .mass-layout > .card {
    min-width: 0;
    padding: 25px;
    border: 1px solid var(--mass-border);
    border-radius: 19px;
    background: var(--mass-white);
    box-shadow: 0 5px 22px rgba(63, 48, 37, .045);
}

.mass-manager-page .mass-layout > .card > h2 {
    margin: 0 0 7px;
    color: var(--mass-dark);
    font-size: 1.25rem;
    font-weight: 800;
}

.mass-manager-page .mass-layout > .card > p.muted {
    color: var(--mass-muted);
    line-height: 1.65;
}

/* ---------------- SEARCH TOOLBAR ---------------- */

.mass-manager-page .mass-toolbar {
    display: grid;
    grid-template-columns:
        minmax(200px, 2fr)
        repeat(3, minmax(120px, 1fr))
        auto;
    align-items: end;
    gap: 12px;
    margin: 22px 0 15px;
    padding: 17px;
    border: 1px solid var(--mass-border);
    border-radius: 15px;
    background: #FAF8F3;
}

.mass-manager-page .mass-toolbar .field {
    min-width: 0;
    margin: 0;
    color: var(--mass-brown);
    font-size: .83rem;
    font-weight: 650;
}

.mass-manager-page .mass-toolbar input,
.mass-manager-page .mass-toolbar select {
    display: block;
    width: 100%;
    min-width: 0;
    min-height: 42px;
    margin-top: 7px;
    padding: 9px 11px;
    border: 1px solid #DDD4C8;
    border-radius: 9px;
    background: #fff;
    color: var(--mass-text);
    font: inherit;
    font-weight: 400;
}

.mass-manager-page .mass-toolbar input:focus,
.mass-manager-page .mass-toolbar select:focus {
    border-color: var(--mass-gold);
    outline: 2px solid #C49A4A25;
}

.mass-manager-page .mass-toolbar .btn {
    min-height: 42px;
    padding: 9px 13px;
    white-space: nowrap;
}

.mass-manager-page .mass-toolbar .btn.light {
    border: 1px solid var(--mass-border);
    background: #fff;
    color: var(--mass-brown);
}

.mass-manager-page .mass-toolbar .btn.light:hover {
    border-color: var(--mass-gold);
    background: var(--mass-soft-gold);
}

.mass-manager-page .mass-note {
    color: var(--mass-muted);
    font-size: .86rem;
    line-height: 1.55;
}

.mass-manager-page #massCount {
    margin: 0 0 8px;
    font-weight: 650;
}

.mass-manager-page .mass-empty {
    padding: 18px;
    border: 1px dashed var(--mass-border);
    border-radius: 12px;
    text-align: center;
    color: var(--mass-muted);
}

/* ---------------- WEEKDAY SECTIONS ---------------- */

.mass-manager-page .mass-day {
    margin-top: 23px;
    padding: 0;
    overflow: hidden;
    border: 1px solid var(--mass-border);
    border-radius: 14px;
    background: #fff;
}

.mass-manager-page .mass-day > h3 {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 9px;
    margin: 0;
    padding: 14px 17px;
    border-bottom: 1px solid var(--mass-border);
    background: var(--mass-cream);
    color: var(--mass-dark);
    font-size: 1rem;
    font-weight: 800;
    letter-spacing: .005em;
}

.mass-manager-page .mass-day > h3::before {
    content: "";
    width: 4px;
    height: 22px;
    flex: 0 0 4px;
    border-radius: 4px;
    background: var(--mass-gold);
}

/* ---------------- MASS COUNT AND LANGUAGE BADGES ---------------- */

.mass-manager-page .mass-tag {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: fit-content;
    padding: 4px 10px;
    border: 1px solid #E9DCC3;
    border-radius: 20px;
    background: var(--mass-soft-gold);
    color: #76572B;
    font-size: .75rem;
    font-weight: 700;
    line-height: 1.4;
    white-space: nowrap;
}

.mass-manager-page .mass-day > h3 .mass-tag {
    margin-left: auto;
    font-size: .72rem;
}

/* ---------------- MASS LIST ---------------- */

.mass-manager-page .mass-list {
    display: grid;
    gap: 0;
}

.mass-manager-page .mass-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 18px;
    margin: 0;
    padding: 16px 18px;
    border-bottom: 1px solid #F0EBE4;
    transition: background .2s ease;
}

.mass-manager-page .mass-list .mass-row:last-child {
    border-bottom: 0;
}

.mass-manager-page .mass-row:hover {
    background: #FCFAF6;
}

.mass-manager-page .mass-row > div:first-child {
    min-width: 0;
}

.mass-manager-page .mass-row > div:first-child > strong {
    display: inline-block;
    color: var(--mass-brown);
    font-size: .93rem;
    font-weight: 800;
    line-height: 1.6;
    font-variant-numeric: tabular-nums;
}

.mass-manager-page .mass-row > div:first-child > .mass-tag {
    margin-left: 7px;
    vertical-align: middle;
}

.mass-manager-page .mass-row .mass-note {
    margin-top: 5px;
    overflow-wrap: anywhere;
}

.mass-manager-page .mass-list > .mass-note {
    padding: 15px 18px;
    margin: 0;
    color: #91867A;
}

/* ---------------- MASS ACTIONS ---------------- */

.mass-manager-page .mass-actions {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
}

.mass-manager-page .mass-actions form {
    display: inline-flex;
    margin: 0;
}

.mass-manager-page .mass-actions .btn {
    min-height: 35px;
    padding: 7px 11px;
    border: 1px solid var(--mass-border);
    border-radius: 9px;
    background: #fff;
    color: var(--mass-brown);
    font-size: .77rem;
    font-weight: 700;
    line-height: 1.35;
    white-space: nowrap;
}

.mass-manager-page .mass-actions .btn:hover {
    border-color: var(--mass-gold);
    background: var(--mass-soft-gold);
}

.mass-manager-page .mass-actions .mass-edit {
    border-color: #DCC59D;
    background: var(--mass-soft-gold);
    color: #725329;
}

.mass-manager-page .mass-actions form:nth-child(2) .btn {
    color: var(--mass-brown);
}

.mass-manager-page .mass-actions form:nth-child(3) .btn {
    color: var(--mass-red);
}

.mass-manager-page .mass-actions form:nth-child(3) .btn:hover {
    border-color: #D9B0AB;
    background: #FBF0EE;
}

/* ---------------- SPECIAL DATE SECTIONS ---------------- */

.mass-manager-page .mass-day > .mass-row {
    background: #FCFAF6;
}

.mass-manager-page .mass-day > .mass-row h3 {
    margin: 0;
    color: var(--mass-dark);
    font-size: 1rem;
    font-weight: 800;
}

.mass-manager-page .mass-day > .mass-row form {
    margin: 0;
}

.mass-manager-page .mass-day > .mass-add-date {
    margin: 12px 18px 16px;
    border: 1px solid var(--mass-border);
    background: #fff;
    color: var(--mass-brown);
}

.mass-manager-page .mass-day > .mass-add-date:hover {
    border-color: var(--mass-gold);
    background: var(--mass-soft-gold);
}

/* ---------------- MODALS ---------------- */

.mass-manager-page .mass-modal {
    position: fixed;
    inset: 0;
    z-index: 5000;
    display: grid;
    place-items: center;
    padding: 18px;
    background: rgba(30, 24, 19, .60);
    backdrop-filter: blur(4px);
}

.mass-manager-page .mass-modal[hidden] {
    display: none !important;
}

.mass-manager-page .mass-modal-panel {
    width: min(100%, 510px);
    max-height: calc(100dvh - 36px);
    overflow: auto;
    padding: 25px;
    border: 1px solid var(--mass-border);
    border-radius: 19px;
    background: #FFFDFA;
    box-shadow: 0 22px 70px rgba(30, 24, 19, .20);
}

.mass-manager-page .mass-modal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
}

.mass-manager-page .mass-modal-head h2 {
    margin: 0;
    color: var(--mass-dark);
    font-size: 1.2rem;
    font-weight: 800;
}

.mass-manager-page .mass-modal-panel > p.muted {
    color: var(--mass-muted);
    line-height: 1.6;
}

.mass-manager-page .mass-form {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
}

.mass-manager-page .mass-form .field {
    display: block;
    min-width: 0;
    margin: 0;
    color: var(--mass-brown);
    font-size: .86rem;
    font-weight: 700;
}

.mass-manager-page .mass-form input,
.mass-manager-page .mass-form select {
    display: block;
    width: 100%;
    max-width: 100%;
    min-width: 0;
    min-height: 43px;
    margin-top: 6px;
    padding: 9px 11px;
    border: 1px solid #DDD4C8;
    border-radius: 9px;
    background: #fff;
    color: var(--mass-text);
    font: inherit;
    font-weight: 400;
}

.mass-manager-page .mass-form input:focus,
.mass-manager-page .mass-form select:focus {
    border-color: var(--mass-gold);
    outline: 2px solid #C49A4A25;
}

.mass-manager-page .mass-form > .btn,
.mass-manager-page .mass-modal-panel > .btn[data-close-add],
.mass-manager-page .mass-modal-panel > .btn[data-close-holiday] {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    min-height: 43px;
    margin: 0;
}

.mass-manager-page .mass-form > .btn:not(.light) {
    border: 1px solid var(--mass-brown);
    background: var(--mass-brown);
    color: #fff;
}

.mass-manager-page .mass-form > .btn:not(.light):hover {
    background: var(--mass-dark);
}

.mass-manager-page .mass-form > .btn.light,
.mass-manager-page .mass-modal-panel > .btn.light {
    border: 1px solid var(--mass-border);
    background: #fff;
    color: var(--mass-brown);
}

.mass-manager-page .mass-form > .btn.light:hover,
.mass-manager-page .mass-modal-panel > .btn.light:hover {
    background: var(--mass-soft-gold);
    border-color: var(--mass-gold);
}

.mass-manager-page .mass-modal-panel > .btn[data-close-add],
.mass-manager-page .mass-modal-panel > .btn[data-close-holiday] {
    margin-top: 10px;
}

.mass-manager-page .mass-modal-actions {
    display: flex;
    gap: 10px;
    margin-top: 5px;
}

.mass-manager-page .mass-modal-actions .btn {
    flex: 1;
    min-width: 0;
    min-height: 43px;
}

/* Prevent background scrolling when a modal is open. */
body.mass-modal-open {
    overflow: hidden;
}

.mass-manager-page .mass-restore-warning {
    margin: 16px 0 18px;
    padding: 13px 14px;
    border: 1px solid #E8D4B2;
    border-radius: 11px;
    background: #FFF8EA;
    color: #76572B;
    font-size: .88rem;
    line-height: 1.55;
}

.mass-manager-page .mass-restore-confirm {
    border: 1px solid var(--mass-brown) !important;
    background: var(--mass-brown) !important;
    color: #fff !important;
}

.mass-manager-page .mass-restore-confirm:hover {
    background: var(--mass-dark) !important;
}


/* ---------------- DELETE CONFIRMATION MODAL ---------------- */
.mass-manager-page .mass-delete-warning {
    margin: 16px 0 18px;
    padding: 13px 14px;
    border: 1px solid #E8D4B2;
    border-radius: 11px;
    background: #FFF8EA;
    color: #76572B;
    font-size: .88rem;
    line-height: 1.55;
}

.mass-manager-page .mass-delete-confirm {
    border: 1px solid var(--mass-red) !important;
    background: var(--mass-red) !important;
    color: #fff !important;
}

.mass-manager-page .mass-delete-confirm:hover {
    border-color: #8E443E !important;
    background: #8E443E !important;
}

/* ---------------- RESPONSIVE TABLET ---------------- */

@media (max-width: 1050px) {
    .mass-manager-page .mass-toolbar {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .mass-manager-page .mass-toolbar .mass-search-field {
        grid-column: 1 / -1;
    }

    .mass-manager-page .mass-toolbar > .btn {
        width: 100%;
    }
}

/* ---------------- RESPONSIVE MOBILE ---------------- */

@media (max-width: 760px) {
    .mass-manager-page .topbar {
        align-items: flex-start;
        flex-wrap: wrap;
    }

    .mass-manager-page .topbar .dashboard-heading {
        flex-basis: 100%;
        width: 100%;
    }

    .mass-manager-page .dashboard-bible-verse {
        position: static;
        width: auto;
        max-width: 100%;
        margin-top: 3px;
    }

    .mass-manager-page .topbar > div:last-child {
        width: 100%;
    }

    .mass-manager-page .topbar > div:last-child .btn {
        width: 100%;
        justify-content: center;
    }

    .mass-manager-page .mass-layout > .card {
        padding: 16px 12px;
        border-radius: 15px;
    }

    .mass-manager-page .mass-manager-head {
        align-items: flex-start;
        gap: 14px;
    }

    .mass-manager-page .mass-manager-head > div {
        min-width: 0;
        width: 100%;
    }

    .mass-manager-page .mass-head-actions {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 9px;
        width: 100%;
    }

    .mass-manager-page .mass-head-actions .btn {
        width: 100%;
        min-width: 0;
        min-height: 45px;
        padding: 9px 7px;
        text-align: center;
        white-space: normal;
    }

    .mass-manager-page .mass-toolbar {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        padding: 12px;
    }

    .mass-manager-page .mass-toolbar .mass-search-field,
    .mass-manager-page .mass-toolbar > .btn {
        grid-column: 1 / -1;
    }

    .mass-manager-page .mass-toolbar .btn {
        width: 100%;
    }

    .mass-manager-page .mass-day {
        margin-top: 18px;
        border-radius: 12px;
    }

    .mass-manager-page .mass-day > h3 {
        padding: 13px 13px;
    }

    .mass-manager-page .mass-row {
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        padding: 15px 13px;
    }

    .mass-manager-page .mass-row > div:first-child {
        width: 100%;
    }

    .mass-manager-page .mass-actions {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        width: 100%;
        gap: 7px;
    }

    .mass-manager-page .mass-actions form {
        display: flex;
        min-width: 0;
        width: 100%;
    }

    .mass-manager-page .mass-actions .btn {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        min-width: 0;
        min-height: 39px;
        padding: 7px 3px;
        white-space: normal;
        text-align: center;
        font-size: .75rem;
    }

    .mass-manager-page .mass-day > .mass-row {
        gap: 11px;
    }

    .mass-manager-page .mass-day > .mass-row form {
        width: 100%;
    }

    .mass-manager-page .mass-modal-panel {
        padding: 19px;
    }
}

@media (max-width: 390px) {
    .mass-manager-page .mass-head-actions {
        grid-template-columns: 1fr;
    }

    .mass-manager-page .mass-row > div:first-child > .mass-tag {
        margin: 5px 0 0;
    }

    .mass-manager-page .mass-actions {
        gap: 5px;
    }

    .mass-manager-page .mass-actions .btn {
        font-size: .70rem;
    }

    .mass-manager-page .mass-toolbar {
        grid-template-columns: minmax(0, 1fr);
    }

    .mass-manager-page .mass-toolbar .mass-search-field,
    .mass-manager-page .mass-toolbar > .btn {
        grid-column: auto;
    }
}
.admin-dashboard-mobile .topbar .btn.light {
    background: transparent !important;
    border: 1px solid #ffffff !important;
    color: #ffffff !important;
    box-shadow: none !important;
}

.admin-dashboard-mobile .topbar .btn.light:hover {
    background: rgba(255, 255, 255, 0.12) !important;
    border-color: #ffffff !important;
    color: #ffffff !important;
}
@media (prefers-reduced-motion: reduce) {
    .mass-manager-page *,
    .mass-manager-page *::before,
    .mass-manager-page *::after {
        transition: none !important;
    }
}
</style>
</head>

<body
    data-live-role="admin"
    data-live-page="dashboard"
    class="admin-dashboard-mobile mass-manager-page"
>

<div class="shell">

    <?php include 'includes/sidebar.php'; ?>

    <main class="main">

        <!-- PAGE HEADER -->
        
<header class="topbar">
    <div class="dashboard-heading">
        <div class="eyebrow">Parish Schedules</div>

        <h1>Mass Manager</h1>

        <div class="dashboard-bible-verse">
            <span class="verse-ornament" aria-hidden="true">✦</span>

            <span class="verse-quote">
                “The LORD is my shepherd; I shall not want.”
            </span>

            <span class="verse-reference">
                — Psalm 23:1
            </span>
        </div>
    </div>

    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <a class="btn light" href="admin-dashboard.php">← Back to dashboard</a>
</div>
</header>


        <!-- NOTIFICATIONS -->
        <?php if ($m = flash('success')): ?>
            <div class="notice" role="status">
                <?= e($m) ?>
            </div>
        <?php endif; ?>

        <?php if ($m = flash('error')): ?>
            <div class="notice error" role="alert">
                <?= e($m) ?>
            </div>
        <?php endif; ?>

        <div class="mass-layout">

            <!-- PAGE INTRODUCTION -->
            <div class="mass-manager-head">

                <div>
                    <h2>Mass schedules</h2>
                    <p class="muted">
                        Organize regular weekly celebrations and special
                        Mass schedules for holidays and parish occasions.
                    </p>
                </div>

                <div class="mass-head-actions">

                    <button
                        type="button"
                        class="btn"
                        id="openMassAdd"
                    >
                        + Add Mass
                    </button>

                    <button
                        type="button"
                        class="btn light"
                        id="openHoliday"
                    >
                        + Holiday override
                    </button>

                </div>

            </div>

            <!-- MAIN SCHEDULE CARD -->
            <section class="card">

                <h2>Regular weekly Masses</h2>

                <p class="muted">
                    Manage recurring Mass times from Sunday to Saturday.
                    A holiday override replaces the regular weekly
                    schedule for its selected date.
                </p>

                <!-- SEARCH AND FILTERS -->
                <div class="mass-toolbar">

                    <label class="field mass-search-field">
                        Search schedules

                        <input
                            type="search"
                            id="massSearch"
                            placeholder="Search Mass, time, language or day..."
                            aria-label="Search Mass schedules"
                        >
                    </label>

                    <label class="field">
                        Status

                        <select
                            id="massStatus"
                            aria-label="Filter Mass status"
                        >
                            <option value="all">All statuses</option>
                            <option value="active">Active</option>
                            <option value="disabled">Disabled</option>
                        </select>
                    </label>

                    <label class="field">
                        Schedule type

                        <select
                            id="massKind"
                            aria-label="Filter schedule type"
                        >
                            <option value="all">All schedules</option>
                            <option value="weekly">Weekly</option>
                            <option value="special">Special dates</option>
                        </select>
                    </label>

                    <label class="field">
                        Day

                        <select id="massDay">
                            <option value="all">All days</option>

                            <?php foreach ($days as $day): ?>
                                <option value="<?= e($day) ?>">
                                    <?= e($day) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <button
                        type="button"
                        class="btn light"
                        id="massClearFilters"
                    >
                        Clear filters
                    </button>

                </div>

                <p
                    class="mass-note"
                    id="massCount"
                    aria-live="polite"
                ></p>

                <p class="mass-empty" id="massEmpty" hidden>
                    No Mass schedules match your filters.
                </p>

                <!-- WEEKLY MASS SCHEDULES -->
                <?php foreach ($days as $n => $day): ?>

                    <section
                        class="mass-day"
                        data-mass-group
                        aria-label="<?= e($day) ?> Mass schedules"
                    >

                        <h3>
                            <?= e($day) ?>

                            <span class="mass-tag">
                                <?= (int)$dayCounts[$n] ?>
                                <?= $dayCounts[$n] === 1 ? 'Mass' : 'Masses' ?>
                            </span>
                        </h3>

                        <div class="mass-list">

                            <?php
                            $found = false;

                            foreach ($weekly as $m):
                                if ((int)$m['weekday'] !== $n) {
                                    continue;
                                }

                                $found = true;

                                $startLabel = date(
                                    'g:i A',
                                    strtotime($m['start_time'])
                                );

                                $endLabel = date(
                                    'g:i A',
                                    strtotime($m['end_time'])
                                );

                                $status = !empty($m['active'])
                                    ? 'active'
                                    : 'disabled';

                                $recordJson = json_encode(
                                    $m,
                                    JSON_HEX_APOS |
                                    JSON_HEX_QUOT |
                                    JSON_HEX_TAG |
                                    JSON_HEX_AMP
                                );
                            ?>

                                <article
                                    class="mass-row mass-filter-row"
                                    data-kind="weekly"
                                    data-day="<?= e($day) ?>"
                                    data-status="<?= e($status) ?>"
                                >

                                    <div>

                                        <strong>
                                            <?= e($startLabel) ?>
                                            –
                                            <?= e($endLabel) ?>
                                        </strong>

                                        <span class="mass-tag">
                                            <?= e($m['language']) ?>
                                        </span>

                                        <div class="mass-note">
                                            <?= e($m['title']) ?>

                                            <?php if (empty($m['active'])): ?>
                                                <span> · Disabled</span>
                                            <?php endif; ?>
                                        </div>

                                    </div>

                                    <div class="mass-actions">

                                        <button
                                            type="button"
                                            class="btn light small mass-edit"
                                            data-record="<?= e($recordJson) ?>"
                                        >
                                            Edit
                                        </button>

                                        <form method="post">
                                            <?= csrf_field() ?>

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="toggle"
                                            >

                                            <input
                                                type="hidden"
                                                name="id"
                                                value="<?= (int)$m['id'] ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn light small"
                                            >
                                                <?= !empty($m['active'])
                                                    ? 'Disable'
                                                    : 'Enable' ?>
                                            </button>
                                        </form>

                                        <button
                                            type="button"
                                            class="btn light small mass-delete-open"
                                            data-id="<?= (int)$m['id'] ?>"
                                            data-label="<?= e($m['title']) ?>"
                                        >
                                            Delete
                                        </button>

                                    </div>

                                </article>

                            <?php endforeach; ?>

                            <?php if (!$found): ?>
                                <p class="mass-note">
                                    No Mass scheduled for this day.
                                </p>
                            <?php endif; ?>

                        </div>

                    </section>

                <?php endforeach; ?>

                <!-- SPECIAL DATES AND HOLIDAYS -->
                <h2 style="margin-top:32px">
                    Special dates &amp; holidays
                </h2>

                <p class="muted">
                    Special-day schedules replace regular weekly Masses
                    for the selected date until the override is restored.
                </p>

                <?php foreach ($overrides as $date): ?>

                    <section
                        class="mass-day"
                        data-mass-group
                        aria-label="Special Masses for <?= e($date) ?>"
                    >

                        <div class="mass-row">

                            <h3>
                                <?= e(date('M j, Y', strtotime($date))) ?>

                                <span class="mass-tag">
                                    Override active
                                </span>
                            </h3>

                            <button
                                type="button"
                                class="btn light small mass-restore-open"
                                data-date="<?= e($date) ?>"
                                data-date-label="<?= e(date('F j, Y', strtotime($date))) ?>"
                            >
                                Restore weekly schedule
                            </button>

                        </div>

                        <?php
                        $has = false;

                        foreach ($special as $m):

                            if (
                                ($m['mass_date'] ?? '') !== $date
                                || empty($m['id'])
                            ) {
                                continue;
                            }

                            $has = true;

                            $startLabel = date(
                                'g:i A',
                                strtotime($m['start_time'])
                            );

                            $endLabel = date(
                                'g:i A',
                                strtotime($m['end_time'])
                            );

                            $status = !empty($m['active'])
                                ? 'active'
                                : 'disabled';

                            $recordJson = json_encode(
                                $m,
                                JSON_HEX_APOS |
                                JSON_HEX_QUOT |
                                JSON_HEX_TAG |
                                JSON_HEX_AMP
                            );
                        ?>

                            <article
                                class="mass-row mass-filter-row"
                                data-kind="special"
                                data-day="<?= e($date) ?>"
                                data-status="<?= e($status) ?>"
                            >

                                <div>

                                    <strong>
                                        <?= e($startLabel) ?>
                                        –
                                        <?= e($endLabel) ?>
                                    </strong>

                                    <span class="mass-tag">
                                        <?= e($m['language']) ?>
                                    </span>

                                    <div class="mass-note">
                                        <?= e($m['title']) ?>

                                        <?php if (empty($m['active'])): ?>
                                            <span> · Disabled</span>
                                        <?php endif; ?>
                                    </div>

                                </div>

                                <div class="mass-actions">

                                    <button
                                        type="button"
                                        class="btn light small mass-edit"
                                        data-record="<?= e($recordJson) ?>"
                                    >
                                        Edit
                                    </button>

                                    <form method="post">
                                        <?= csrf_field() ?>

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="toggle"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$m['id'] ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="btn light small"
                                        >
                                            <?= !empty($m['active'])
                                                ? 'Disable'
                                                : 'Enable' ?>
                                        </button>
                                    </form>

                                    <button
                                        type="button"
                                        class="btn light small mass-delete-open"
                                        data-id="<?= (int)$m['id'] ?>"
                                        data-label="<?= e($m['title']) ?>"
                                    >
                                        Delete
                                    </button>

                                </div>

                            </article>

                        <?php endforeach; ?>

                        <?php if (!$has): ?>

                            <p class="mass-note" style="padding:15px 18px">
                                No special Masses have been added yet.
                                Regular weekly Masses are suspended for
                                this date until the schedule is restored.
                            </p>

                        <?php endif; ?>

                        <button
                            class="btn light small mass-add-date"
                            data-date="<?= e($date) ?>"
                            type="button"
                        >
                            + Add Mass on this date
                        </button>

                    </section>

                <?php endforeach; ?>

                <?php if (!$overrides): ?>

                    <p class="muted" style="margin-top:15px">
                        No holiday overrides have been configured.
                    </p>

                <?php endif; ?>

            </section>

        </div>

    </main>

</div>

<!-- =======================================================
     ADD MASS MODAL
======================================================= -->

<div
    class="mass-modal"
    id="massAddModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="massAddHeading"
    hidden
>
    <div class="mass-modal-panel">

        <div class="mass-modal-head">

            <h2 id="massAddHeading">Add a Mass</h2>

            <button
                type="button"
                class="btn light small"
                data-close-add
                aria-label="Close"
            >
                ✕
            </button>

        </div>

        <p class="muted">
            Add a recurring weekly Mass or a special holiday Mass.
        </p>

        <form method="post" class="mass-form" id="massForm">

            <?= csrf_field() ?>

            <input type="hidden" name="action" value="save">

            <label class="field">
                Schedule type

                <select id="massType">
                    <option value="weekly">Weekly recurring</option>
                    <option value="special">Special date / holiday</option>
                </select>
            </label>

            <label class="field" id="weekdayField">
                Day of week

                <select name="weekday" id="massWeekday">
                    <?php foreach ($days as $n => $day): ?>
                        <option value="<?= $n ?>">
                            <?= e($day) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="field" id="dateField" hidden>
                Special date

                <input
                    type="date"
                    name="mass_date"
                    id="massDate"
                    disabled
                >
            </label>

            <label class="field">
                Mass name

                <input
                    name="title"
                    id="massTitle"
                    maxlength="160"
                    required
                    value="Holy Mass"
                >
            </label>

            <label class="field">
                Language

                <select name="language" id="massLanguage">
                    <option>Cebuano</option>
                    <option>English</option>
                    <option>Latin</option>
                    <option>Other</option>
                </select>
            </label>

            <label class="field">
                Start time

                <input
                    type="time"
                    name="start_time"
                    id="massStart"
                    required
                >
            </label>

            <label class="field">
                End time

                <input
                    type="time"
                    name="end_time"
                    id="massEnd"
                    required
                >
            </label>

            <button class="btn" type="submit">
                Save Mass
            </button>

            <button
                class="btn light"
                type="reset"
                id="massReset"
            >
                Clear fields
            </button>

        </form>

        <button
            type="button"
            class="btn light"
            data-close-add
        >
            Cancel
        </button>

    </div>
</div>

<!-- =======================================================
     HOLIDAY OVERRIDE MODAL
======================================================= -->

<div
    class="mass-modal"
    id="massHolidayModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="massHolidayHeading"
    hidden
>
    <div class="mass-modal-panel">

        <div class="mass-modal-head">

            <h2 id="massHolidayHeading">Holiday override</h2>

            <button
                type="button"
                class="btn light small"
                data-close-holiday
                aria-label="Close"
            >
                ✕
            </button>

        </div>

        <p class="muted">
            This date replaces the normal weekly Mass schedule.
            Add the special Mass times after activating the override.
        </p>

        <form method="post" class="mass-form">

            <?= csrf_field() ?>

            <input type="hidden" name="action" value="override">

            <label class="field">
                Holiday date

                <input
                    type="date"
                    name="mass_date"
                    required
                >
            </label>

            <button class="btn" type="submit">
                Create special-day schedule
            </button>

        </form>

        <button
            type="button"
            class="btn light"
            data-close-holiday
        >
            Cancel
        </button>

    </div>
</div>

<!-- =======================================================
     RESTORE WEEKLY SCHEDULE MODAL
======================================================= -->

<div
    class="mass-modal"
    id="massRestoreModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="massRestoreHeading"
    hidden
>
    <div class="mass-modal-panel mass-restore-panel">
        <div class="mass-modal-head">
            <h2 id="massRestoreHeading">Restore weekly schedule?</h2>
            <button type="button" class="btn light small" data-close-restore aria-label="Close">✕</button>
        </div>

        <p class="muted">
            This will restore the regular weekly Mass schedule for
            <strong id="restoreDateLabel"></strong>. Any special Masses saved for this date will be deleted.
        </p>

        <div class="mass-restore-warning">
            <strong>Important:</strong> This action cannot be undone.
        </div>

        <form method="post" class="mass-form" id="massRestoreForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="mass_date" id="restoreMassDate">

            <div class="mass-modal-actions">
                <button class="btn light" type="button" data-close-restore>Cancel</button>
                <button class="btn mass-restore-confirm" type="submit">Restore schedule</button>
            </div>
        </form>
    </div>
</div>

<!-- =======================================================
     EDIT MASS MODAL
======================================================= -->

<div
    class="mass-modal"
    id="massEditModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="massEditHeading"
    hidden
>
    <div class="mass-modal-panel">

        <div class="mass-modal-head">

            <h2 id="massEditHeading">Edit Mass schedule</h2>

            <button
                class="btn light small"
                type="button"
                data-close-mass
                aria-label="Close edit dialog"
            >
                ✕
            </button>

        </div>

        <p class="muted">
            Update the Mass details below.
        </p>

        <form
            method="post"
            class="mass-form"
            id="massEditForm"
        >

            <?= csrf_field() ?>

            <input type="hidden" name="action" value="save">

            <input
                type="hidden"
                name="id"
                id="editMassId"
            >

            <label class="field">
                Schedule type

                <select id="editMassType">
                    <option value="weekly">Weekly recurring</option>
                    <option value="special">Special date / holiday</option>
                </select>
            </label>

            <label class="field" id="editWeekdayField">
                Day of week

                <select name="weekday" id="editMassWeekday">
                    <?php foreach ($days as $n => $day): ?>
                        <option value="<?= $n ?>">
                            <?= e($day) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="field" id="editDateField" hidden>
                Special date

                <input
                    type="date"
                    name="mass_date"
                    id="editMassDate"
                    disabled
                >
            </label>

            <label class="field">
                Mass name

                <input
                    name="title"
                    id="editMassTitle"
                    maxlength="160"
                    required
                >
            </label>

            <label class="field">
                Language

                <select name="language" id="editMassLanguage">
                    <option>Cebuano</option>
                    <option>English</option>
                    <option>Latin</option>
                    <option>Other</option>
                </select>
            </label>

            <label class="field">
                Start time

                <input
                    type="time"
                    name="start_time"
                    id="editMassStart"
                    required
                >
            </label>

            <label class="field">
                End time

                <input
                    type="time"
                    name="end_time"
                    id="editMassEnd"
                    required
                >
            </label>

            <div class="mass-modal-actions">

                <button
                    class="btn light"
                    type="button"
                    data-close-mass
                >
                    Cancel
                </button>

                <button class="btn" type="submit">
                    Save changes
                </button>

            </div>

        </form>

    </div>
</div>


<!-- =======================================================
     DELETE MASS MODAL
======================================================= -->
<div
    class="mass-modal"
    id="massDeleteModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="massDeleteHeading"
    hidden
>
    <div class="mass-modal-panel">
        <div class="mass-modal-head">
            <h2 id="massDeleteHeading">Delete Mass schedule?</h2>

            <button
                type="button"
                class="btn light small"
                data-close-delete
                aria-label="Close"
            >
                ✕
            </button>
        </div>

        <p class="muted">
            Are you sure you want to delete
            <strong id="deleteMassLabel">this Mass schedule</strong>?
        </p>

        <div class="mass-delete-warning">
            <strong>Important:</strong> This action cannot be undone.
        </div>

        <form method="post" class="mass-form" id="massDeleteForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="deleteMassId">

            <div class="mass-modal-actions">
                <button
                    class="btn light"
                    type="button"
                    data-close-delete
                >
                    Cancel
                </button>

                <button
                    class="btn mass-delete-confirm"
                    type="submit"
                >
                    Delete
                </button>
            </div>
        </form>
    </div>
</div>

<script src="../assets/js/script.js"></script>

<script>
(() => {

    /* DELETE MASS MODAL */
    const massDeleteModal = document.getElementById('massDeleteModal');
    const deleteMassId = document.getElementById('deleteMassId');
    const deleteMassLabel = document.getElementById('deleteMassLabel');

    const openDeleteModal = (button) => {
        if (!massDeleteModal || !deleteMassId) return;

        deleteMassId.value = button.dataset.id || '';

        if (deleteMassLabel) {
            deleteMassLabel.textContent =
                button.dataset.label || 'this Mass schedule';
        }

        massDeleteModal.hidden = false;
        document.body.classList.add('mass-modal-open');
    };

    const closeDeleteModal = () => {
        if (!massDeleteModal) return;

        massDeleteModal.hidden = true;
        document.body.classList.remove('mass-modal-open');

        if (deleteMassId) deleteMassId.value = '';
    };

    document.querySelectorAll('.mass-delete-open').forEach((button) => {
        button.addEventListener('click', () => openDeleteModal(button));
    });

    document.querySelectorAll('[data-close-delete]').forEach((button) => {
        button.addEventListener('click', closeDeleteModal);
    });

    if (massDeleteModal) {
        massDeleteModal.addEventListener('click', (event) => {
            if (event.target === massDeleteModal) {
                closeDeleteModal();
            }
        });
    }

    'use strict';

    const $ = id => document.getElementById(id);

    const addModal = $('massAddModal');
    const holidayModal = $('massHolidayModal');
    const editModal = $('massEditModal');
    const restoreModal = $('massRestoreModal');

    let priorFocus = null;

    /* =====================================================
       ADD FORM: WEEKLY OR SPECIAL DATE
    ===================================================== */

    const addType = $('massType');
    const addWeek = $('massWeekday');
    const addDate = $('massDate');

    function syncAdd() {
        const special = addType.value === 'special';

        $('weekdayField').hidden = special;
        $('dateField').hidden = !special;

        addWeek.disabled = special;
        addDate.disabled = !special;
        addDate.required = special;
    }

    addType.addEventListener('change', syncAdd);

    $('massReset').addEventListener('click', () => {
        setTimeout(() => {
            addType.value = 'weekly';
            syncAdd();
        }, 0);
    });

    syncAdd();

    /* =====================================================
       EDIT FORM: WEEKLY OR SPECIAL DATE
    ===================================================== */

    const editType = $('editMassType');
    const editWeek = $('editMassWeekday');
    const editDate = $('editMassDate');

    function syncEdit() {
        const special = editType.value === 'special';

        $('editWeekdayField').hidden = special;
        $('editDateField').hidden = !special;

        editWeek.disabled = special;
        editDate.disabled = !special;
        editDate.required = special;
    }

    editType.addEventListener('change', syncEdit);

    syncEdit();

    /* =====================================================
       MODAL ACCESSIBILITY AND FOCUS
    ===================================================== */

    function openModal(modal, trigger) {
        priorFocus = trigger || document.activeElement;

        modal.hidden = false;
        document.body.classList.add('mass-modal-open');

        const firstField = modal.querySelector(
            'input:not([type="hidden"]):not([disabled]), select:not([disabled])'
        );

        if (firstField) {
            firstField.focus();
        }
    }

    function closeModal(modal) {
        modal.hidden = true;

        const anotherOpen = [
            addModal,
            holidayModal,
            editModal,
            restoreModal
        ].some(item => !item.hidden);

        if (!anotherOpen) {
            document.body.classList.remove('mass-modal-open');
        }

        if (priorFocus && typeof priorFocus.focus === 'function') {
            priorFocus.focus();
        }
    }

    $('openMassAdd').addEventListener('click', event => {
        openModal(addModal, event.currentTarget);
    });

    $('openHoliday').addEventListener('click', event => {
        openModal(holidayModal, event.currentTarget);
    });

    document.querySelectorAll('[data-close-add]').forEach(button => {
        button.addEventListener('click', () => {
            closeModal(addModal);
        });
    });

    document.querySelectorAll('[data-close-holiday]').forEach(button => {
        button.addEventListener('click', () => {
            closeModal(holidayModal);
        });
    });

    document.querySelectorAll('[data-close-mass]').forEach(button => {
        button.addEventListener('click', () => {
            closeModal(editModal);
        });
    });

    document.querySelectorAll('[data-close-restore]').forEach(button => {
        button.addEventListener('click', () => {
            closeModal(restoreModal);
        });
    });

    document.querySelectorAll('.mass-restore-open').forEach(button => {
        button.addEventListener('click', () => {
            $('restoreMassDate').value = button.dataset.date || '';
            $('restoreDateLabel').textContent = button.dataset.dateLabel || button.dataset.date || '';
            openModal(restoreModal, button);
        });
    });

    [addModal, holidayModal, editModal, restoreModal].forEach(modal => {
        modal.addEventListener('click', event => {
            if (event.target === modal) {
                closeModal(modal);
            }
        });
    });

    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') {
            return;
        }

        const open = [
            restoreModal,
            editModal,
            holidayModal,
            addModal
        ].find(modal => !modal.hidden);

        if (open) {
            closeModal(open);
        }
    });

    /* =====================================================
       OPEN EDIT MODAL
    ===================================================== */

    document.querySelectorAll('.mass-edit').forEach(button => {
        button.addEventListener('click', () => {
            let record;

            try {
                record = JSON.parse(button.dataset.record);
            } catch (error) {
                alert('Unable to load this Mass schedule.');
                return;
            }

            priorFocus = button;

            $('editMassId').value = record.id;

            editType.value = record.mass_date
                ? 'special'
                : 'weekly';

            syncEdit();

            editWeek.value = record.weekday ?? 0;
            editDate.value = record.mass_date || '';

            $('editMassTitle').value = record.title || 'Holy Mass';

            $('editMassLanguage').value = record.language || 'Cebuano';

            $('editMassStart').value =
                (record.start_time || '').slice(0, 5);

            $('editMassEnd').value =
                (record.end_time || '').slice(0, 5);

            openModal(editModal, button);

            $('editMassTitle').focus();
        });
    });

    /* =====================================================
       ADD MASS TO AN EXISTING SPECIAL DATE
    ===================================================== */

    document.querySelectorAll('.mass-add-date').forEach(button => {
        button.addEventListener('click', () => {
            addType.value = 'special';

            syncAdd();

            addDate.value = button.dataset.date;

            $('massTitle').value = 'Holy Mass';
            $('massLanguage').value = 'Cebuano';
            $('massStart').value = '';
            $('massEnd').value = '';

            openModal(addModal, button);

            $('massTitle').focus();
        });
    });

    /* =====================================================
       LIVE SEARCH AND FILTERS
    ===================================================== */

    function filterSchedules() {
        const query = $('massSearch').value.trim().toLowerCase();

        const status = $('massStatus').value;
        const kind = $('massKind').value;
        const day = $('massDay').value;

        let shown = 0;

        document.querySelectorAll('.mass-filter-row').forEach(row => {
            const matchesQuery =
                !query ||
                (
                    row.textContent + ' ' + row.dataset.day
                ).toLowerCase().includes(query);

            const matchesStatus =
                status === 'all' ||
                row.dataset.status === status;

            const matchesKind =
                kind === 'all' ||
                row.dataset.kind === kind;

            /*
             * The day filter applies to weekly weekday names.
             * Special dates use full calendar dates instead.
             */
            const matchesDay =
                day === 'all' ||
                (
                    row.dataset.kind === 'weekly' &&
                    row.dataset.day === day
                );

            const visible =
                matchesQuery &&
                matchesStatus &&
                matchesKind &&
                matchesDay;

            row.hidden = !visible;

            if (visible) {
                shown++;
            }
        });

        $('massCount').textContent =
            shown + ' Mass schedule' + (shown === 1 ? '' : 's') +
            ' shown';

        $('massEmpty').hidden = shown !== 0;

        /*
         * Hide weekday and special-date sections when all
         * their Mass entries are filtered out.
         */
        document.querySelectorAll('[data-mass-group]').forEach(group => {
            const rows = group.querySelectorAll('.mass-filter-row');

            if (rows.length) {
                group.hidden = !Array.from(rows).some(
                    row => !row.hidden
                );
            } else {
                /*
                 * Preserve the empty-weekday message when
                 * the filters allow weekly schedules.
                 */
                const isSpecial = group.querySelector(
                    '.mass-add-date'
                );

                if (isSpecial) {
                    group.hidden =
                        kind === 'weekly' ||
                        (day !== 'all');
                } else {
                    group.hidden =
                        kind === 'special';
                }
            }
        });
    }

    $('massClearFilters').addEventListener('click', () => {
        $('massSearch').value = '';
        $('massStatus').value = 'all';
        $('massKind').value = 'all';
        $('massDay').value = 'all';

        filterSchedules();
    });

    $('massSearch').addEventListener('input', filterSchedules);

    $('massStatus').addEventListener('change', filterSchedules);

    $('massKind').addEventListener('change', filterSchedules);

    $('massDay').addEventListener('change', filterSchedules);

    filterSchedules();

})();
</script>

</body>
</html>
