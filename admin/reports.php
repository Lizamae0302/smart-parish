<?php

require '../config/db.php';

require '../config/auth.php';

require_role('admin','login.php');



$period = (string)($_GET['period'] ?? 'month');

if (!in_array($period, ['month','year','custom','all'], true)) $period = 'month';

$today = new DateTimeImmutable('today');

$defaultStart = $period === 'year' ? $today->format('Y-01-01') : $today->format('Y-m-01');

$start = (string)($_GET['start'] ?? $defaultStart);

$end = (string)($_GET['end'] ?? $today->format('Y-m-d'));

$validDate = static function (string $value): bool { $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value); return $date !== false && $date->format('Y-m-d') === $value; };

if (!$validDate($start)) $start = $defaultStart;

if (!$validDate($end)) $end = $today->format('Y-m-d');

if ($period === 'month') { $start = $today->format('Y-m-01'); $end = $today->format('Y-m-t'); }

if ($period === 'year') { $start = $today->format('Y-01-01'); $end = $today->format('Y-12-31'); }

if ($start > $end) [$start, $end] = [$end, $start];

$service = filter_input(INPUT_GET, 'service', FILTER_VALIDATE_INT);

$service = $service === false || $service === null ? 0 : (int)$service;

$services = $pdo->query('SELECT id, name FROM services ORDER BY name')->fetchAll();

$resources = $pdo->query("SELECT id, name FROM resources WHERE COALESCE(is_deleted,0)=0 ORDER BY name")->fetchAll();

$serviceIds = array_map('intval', array_column($services, 'id'));

$resourceIds = array_map('intval', array_column($resources, 'id'));



// Positive values = parish services. Negative values = resource bookings.

if ($service > 0 && !in_array($service, $serviceIds, true)) $service = 0;

if ($service < 0 && !in_array(abs($service), $resourceIds, true)) $service = 0;



// Report counts refer to ceremony/resource booking dates, not submission dates.

$where = [];

$params = [];

if ($period !== 'all') { $where[] = 'a.appointment_date BETWEEN :start AND :end'; $params['start'] = $start; $params['end'] = $end; }

if ($service > 0) {

    $where[] = 'a.service_id = :service';

    $params['service'] = $service;

} elseif ($service < 0) {

    $where[] = 'a.service_id IS NULL AND a.resource_id = :resource';

    $params['resource'] = abs($service);

}

$filter = $where ? ' WHERE '.implode(' AND ', $where) : '';

$run = static function (PDO $pdo, string $sql, array $args): array { $stmt = $pdo->prepare($sql); $stmt->execute($args); return $stmt->fetchAll(); };



if (($_GET['export'] ?? '') === 'excel') {

    $exportSql = "SELECT

        a.reference_no,

        COALESCE(s.name, CONCAT('Resource: ', r.name)) AS service,

        a.appointment_date,

        a.start_time,

        a.end_time,

        r.name AS resource,

        a.status,

        a.payment_method,

        a.payment_status,

        a.created_at

        FROM appointments a

        LEFT JOIN services s ON s.id = a.service_id

        LEFT JOIN resources r ON r.id = a.resource_id"

        . $filter .

        " ORDER BY a.appointment_date DESC, a.start_time DESC";



    $exportRows = $run($pdo, $exportSql, $params);



    $scopeLabel = $period === 'all'

        ? 'All ceremony dates'

        : date('F j, Y', strtotime($start)) . ' to ' . date('F j, Y', strtotime($end));



    if ($service > 0) {

        $selectedName = 'Selected service';

        foreach ($services as $item) {

            if ((int)$item['id'] === $service) {

                $selectedName = 'Service: ' . $item['name'];

                break;

            }

        }

    } elseif ($service < 0) {

        $selectedName = 'Selected resource';

        foreach ($resources as $item) {

            if ((int)$item['id'] === abs($service)) {

                $selectedName = 'Resource: ' . $item['name'];

                break;

            }

        }

    } else {

        $selectedName = 'All services & resources';

    }



    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');

    header('Content-Disposition: attachment; filename="smart-parish-report-' . date('Y-m-d') . '.xls"');

    header('Pragma: no-cache');

    header('Expires: 0');



    echo "\xEF\xBB\xBF";

    ?>

<!doctype html>

<html>

<head>

<meta charset="UTF-8">

<!--[if gte mso 9]>

<xml>

<x:ExcelWorkbook>

  <x:ExcelWorksheets>

    <x:ExcelWorksheet>

      <x:Name>Smart Parish Report</x:Name>

      <x:WorksheetOptions>

        <x:Selected/>

        <x:Print>

          <x:ValidPrinterInfo/>

          <x:HorizontalResolution>600</x:HorizontalResolution>

          <x:VerticalResolution>600</x:VerticalResolution>

        </x:Print>

        <x:PageSetup>

          <x:Layout x:Orientation="Landscape"/>

          <x:FitToPage/>

          <x:PageMargins x:Bottom="0.5" x:Left="0.25" x:Right="0.25" x:Top="0.5"/>

        </x:PageSetup>

        <x:FitToPage/>

        <x:Print>

          <x:FitWidth>1</x:FitWidth>

          <x:FitHeight>0</x:FitHeight>

        </x:Print>

      </x:WorksheetOptions>

    </x:ExcelWorksheet>

  </x:ExcelWorksheets>

</x:ExcelWorkbook>

</xml>

<![endif]-->

<style>

    body{

        font-family: Arial, Helvetica, sans-serif;

        color:#3B2A1F;

        background:#fff;

    }

    table{

        border-collapse:collapse;

        width:100%;

    }

    .cross{

        font-family:Georgia, "Times New Roman", serif;

        font-size:20px;

        text-align:center;

        vertical-align:middle;

        font-weight:bold;

    }

    .excel-report-header{

        text-align:center;

        vertical-align:middle;

    }

    .excel-report-header td{

        text-align:center !important;

        vertical-align:middle !important;

    }

    .parish{

        font-family:Georgia, "Times New Roman", serif;

        font-size:20px;

        font-weight:bold;

        text-align:center;

        letter-spacing:1px;

    }

    .report-title{

        font-family:Georgia, "Times New Roman", serif;

        font-size:13px;

        font-weight:bold;

        text-align:center;

        letter-spacing:1px;

    }

    .meta{

        font-size:10px;

        text-align:center;

        color:#755719;

    }

    .spacer{

        height:10px;

    }

    .column-header th{

        background:#D4AF37;

        color:#3B2A1F;

        border:1px solid #B58B2A;

        padding:8px 7px;

        font-size:10px;

        font-weight:bold;

        text-align:center;

        vertical-align:middle;

    }

    .data td{

        border:1px solid #E7CF82;

        padding:7px 6px;

        font-size:9px;

        vertical-align:middle;

    }

    .data:nth-child(even) td{

        background:#FFF9ED;

    }

    .center{

        text-align:center;

    }

    .reference{

        font-weight:bold;

        white-space:nowrap;

    }

    .footer{

        text-align:center;

        color:#95701F;

        font-size:9px;

        padding-top:12px;

    }



    @page{

        size: landscape;

        margin: 0.25in;

    }



    @media print{

        table{

            width:100% !important;

        }

    }

/* FINAL PRINT OVERRIDE: print ONLY the formal report, with signatures after all data. */
@media print {
  body.admin-dashboard-mobile .shell .main > .report-panels,
  body.admin-dashboard-mobile .shell .main > .report-kpis,
  body.admin-dashboard-mobile .shell .main > .report-print-slip,
  body.admin-dashboard-mobile .shell .main > .report-print-footer,
  body.admin-dashboard-mobile .shell .main > .card,
  body.admin-dashboard-mobile .shell .main > .topbar,
  body.admin-dashboard-mobile .shell .sidebar,
  body.admin-dashboard-mobile .shell .mobile-toggle,
  body.admin-dashboard-mobile .shell .main > script {
    display:none!important;
  }
  body.admin-dashboard-mobile .shell .main > .formal-print-report {
    display:block!important;
    position:static!important;
    min-height:0!important;
    height:auto!important;
    margin:0!important;
    padding:0!important;
    overflow:visible!important;
  }
  body.admin-dashboard-mobile .formal-print-report .formal-report-footer {
    position:static!important;
    display:grid!important;
    grid-template-columns:1fr 1fr!important;
    margin:42px 0 0!important;
    padding:0!important;
    clear:both!important;
    break-inside:avoid!important;
    page-break-inside:avoid!important;
  }
  body.admin-dashboard-mobile .formal-print-report h3,
  body.admin-dashboard-mobile .formal-print-report table {position:static!important;}
}
/* FINAL GOLD REPORT PRINT STYLING — applies only to the dedicated report */
@media print {
  .formal-print-report .formal-report-head {border-bottom:2px solid #D4AF37!important}
  .formal-print-report .formal-report-logo {border:0!important;background:transparent!important}
  .formal-print-report .formal-report-identity h2 {color:#95701F!important}
  .formal-print-report h3 {color:#3B2A1F!important;border-bottom:1px solid #E7CF82!important;padding-bottom:5px!important;margin:17px 0 7px!important}
  .formal-print-report .simple-report-table {font-size:8pt!important}
  .formal-print-report .simple-report-table th {background:#F6E8C8!important;color:#3B2A1F!important;border:1px solid #D4AF37!important;font-weight:700!important;-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}
  .formal-print-report .simple-report-table td {border:1px solid #E7CF82!important;color:#3B2A1F!important;background:white!important}
  .formal-print-report .formal-report-footer {position:static!important;margin:42px 0 0!important;padding:0!important;break-inside:avoid!important;page-break-inside:avoid!important}
  .formal-print-report .formal-report-footer span {border-color:#95701F!important}
}
</style>

</head>

<body>

<table>

    <colgroup>

        <col style="width:145px">

        <col style="width:155px">

        <col style="width:115px">

        <col style="width:85px">

        <col style="width:85px">

        <col style="width:175px">

        <col style="width:95px">

        <col style="width:115px">

        <col style="width:115px">

        <col style="width:155px">

    </colgroup>



    <tr class="excel-report-header"><td colspan="10" class="cross">†</td></tr>

    <tr class="excel-report-header"><td colspan="10" class="parish">SAN VICENTE FERRER PARISH</td></tr>

    <tr class="excel-report-header"><td colspan="10" class="report-title">REPORTS &amp; ANALYTICS</td></tr>

    <tr class="excel-report-header"><td colspan="10" class="meta"><?= e($scopeLabel) ?> · <?= e($selectedName) ?></td></tr>

    <tr class="excel-report-header"><td colspan="10" class="meta">Generated <?= e(date('F j, Y')) ?></td></tr>

    <tr><td colspan="10" class="spacer"></td></tr>



    <tr class="column-header">

        <th>Reference No.</th>

        <th>Service / Resource</th>

        <th>Ceremony Date</th>

        <th>Start</th>

        <th>End</th>

        <th>Resource</th>

        <th>Status</th>

        <th>Payment Method</th>

        <th>Payment Status</th>

        <th>Submitted On</th>

    </tr>



    <?php foreach ($exportRows as $row): ?>

    <tr class="data">

        <td class="reference"><?= e((string)$row['reference_no']) ?></td>

        <td><?= e((string)$row['service']) ?></td>

        <td class="center"><?= !empty($row['appointment_date']) ? e(date('M j, Y', strtotime((string)$row['appointment_date']))) : '—' ?></td>

        <td class="center"><?= !empty($row['start_time']) ? e(date('g:i A', strtotime((string)$row['start_time']))) : '—' ?></td>

        <td class="center"><?= !empty($row['end_time']) ? e(date('g:i A', strtotime((string)$row['end_time']))) : '—' ?></td>

        <td><?= e((string)($row['resource'] ?: '—')) ?></td>

        <td class="center"><?= e(ucfirst((string)$row['status'])) ?></td>

        <td class="center"><?= e(ucfirst(str_replace('_', ' ', (string)$row['payment_method']))) ?></td>

        <td class="center"><?= e(ucfirst(str_replace('_', ' ', (string)$row['payment_status']))) ?></td>

        <td class="center"><?= !empty($row['created_at']) ? e(date('M j, Y g:i A', strtotime((string)$row['created_at']))) : '—' ?></td>

    </tr>

    <?php endforeach; ?>



    <?php if (!$exportRows): ?>

    <tr class="data">

        <td colspan="10" class="center">No records match the selected report filters.</td>

    </tr>

    <?php endif; ?>



    <tr><td colspan="10" class="footer">San Vicente Ferrer Parish · Smart Parish Report</td></tr>

</table>

</body>

</html>

    <?php

    exit;

}



if (($_GET['export'] ?? '') === 'csv') {

    header('Content-Type: text/csv; charset=utf-8');

    header('Content-Disposition: attachment; filename="smart-parish-report-'.date('Y-m-d').'.csv"');

    $out = fopen('php://output', 'w');

    fputcsv($out, ['Reference','Service','Ceremony date','Start','End','Resource','Status','Payment method','Payment status','Submitted on']);

    $sql = "SELECT a.reference_no,COALESCE(s.name,CONCAT('Resource: ',r.name)) AS service,a.appointment_date,a.start_time,a.end_time,r.name AS resource,a.status,a.payment_method,a.payment_status,a.created_at FROM appointments a LEFT JOIN services s ON s.id=a.service_id LEFT JOIN resources r ON r.id=a.resource_id".$filter.' ORDER BY a.appointment_date DESC,a.start_time DESC';

    foreach ($run($pdo,$sql,$params) as $r) fputcsv($out,[$r['reference_no'],$r['service'],$r['appointment_date'],$r['start_time'],$r['end_time'],$r['resource'],$r['status'],$r['payment_method'],$r['payment_status'],$r['created_at']]);

    fclose($out); exit;

}

$totals = ['pending'=>0,'approved'=>0,'rejected'=>0,'completed'=>0,'cancelled'=>0];

foreach ($run($pdo,'SELECT a.status,COUNT(*) total FROM appointments a'.$filter.' GROUP BY a.status',$params) as $r) $totals[$r['status']] = (int)$r['total'];

$total = array_sum($totals);

$approvalRate = $total ? round(100*$totals['approved']/$total,1) : 0;

$monthly = $run($pdo,"SELECT DATE_FORMAT(a.appointment_date,'%Y-%m') month,COUNT(*) total,SUM(a.status='completed') completed,SUM(a.status='cancelled') cancelled FROM appointments a".$filter." GROUP BY DATE_FORMAT(a.appointment_date,'%Y-%m') ORDER BY month ASC",$params);

$popular = $run($pdo,"SELECT CASE WHEN a.service_id IS NOT NULL THEN s.name ELSE CONCAT('Resource: ',COALESCE(r.name,'Resource Booking')) END AS name, COUNT(a.id) total FROM appointments a LEFT JOIN services s ON s.id=a.service_id LEFT JOIN resources r ON r.id=a.resource_id".$filter." GROUP BY CASE WHEN a.service_id IS NOT NULL THEN CONCAT('S:',a.service_id) ELSE CONCAT('R:',COALESCE(a.resource_id,0)) END, name ORDER BY total DESC,name",$params);

// Print-only summaries use the same appointment date and service/resource filters.
$printServiceStatuses = $run($pdo, "SELECT CASE WHEN a.service_id IS NOT NULL THEN s.name ELSE CONCAT('Resource: ',COALESCE(r.name,'Resource Booking')) END AS name, COUNT(*) AS total, SUM(a.status='pending') AS pending, SUM(a.status='approved') AS approved, SUM(a.status='completed') AS completed, SUM(a.status='rejected') AS rejected, SUM(a.status='cancelled') AS cancelled FROM appointments a LEFT JOIN services s ON s.id=a.service_id LEFT JOIN resources r ON r.id=a.resource_id".$filter." GROUP BY CASE WHEN a.service_id IS NOT NULL THEN CONCAT('S:',a.service_id) ELSE CONCAT('R:',COALESCE(a.resource_id,0)) END, name ORDER BY total DESC,name", $params);
$printPaymentStatuses = $run($pdo, "SELECT COALESCE(NULLIF(TRIM(a.payment_status),''),'not_specified') AS payment_status, COUNT(*) AS total FROM appointments a".$filter." GROUP BY COALESCE(NULLIF(TRIM(a.payment_status),''),'not_specified') ORDER BY total DESC, payment_status", $params);
$monthlyTotals = array_map(static fn($r) => (int)$r['total'], $monthly);

$popularTotals = array_map(static fn($r) => (int)$r['total'], $popular);



$maxMonthly = $monthlyTotals ? max(1, max($monthlyTotals)) : 1;

$maxPopular = $popularTotals ? max(1, max($popularTotals)) : 1;

// Action queue uses the same reporting scope, so counts match the visible filters.

$actions = $run($pdo,"SELECT SUM(a.status='pending') pending, SUM(a.payment_method='online' AND a.payment_status='pending') payments FROM appointments a".$filter,$params)[0] ?? [];

// Detailed rows for the print/PDF report, respecting the active filters.
$printRows = $run($pdo, "SELECT a.reference_no, COALESCE(s.name, CONCAT('Resource: ', COALESCE(r.name,'Resource Booking'))) AS booking_name, a.appointment_date, a.start_time, a.status, a.payment_method, a.payment_status FROM appointments a LEFT JOIN services s ON s.id=a.service_id LEFT JOIN resources r ON r.id=a.resource_id".$filter." ORDER BY a.appointment_date DESC, a.start_time DESC", $params);
// Diocese logo on left, parish logo on right (relative to admin/reports.php).
// Missing files are intentionally not replaced with invented logos.
$printLogoLeft = '../assets/img/logo1.png';
$printLogoRight = '../assets/img/logo2.png';
$printLogoExists = static function (string $relative): bool { return is_file(__DIR__ . '/' . $relative); };
$printScope = $period === 'all' ? 'All ceremony dates' : date('M j, Y', strtotime($start)) . ' – ' . date('M j, Y', strtotime($end));
$printSelection = 'All services and resources';
if ($service > 0) { foreach ($services as $item) { if ((int)$item['id'] === $service) { $printSelection = $item['name']; break; } } }
elseif ($service < 0) { foreach ($resources as $item) { if ((int)$item['id'] === abs($service)) { $printSelection = 'Resource: '.$item['name']; break; } } }
$query = http_build_query(['period'=>$period,'start'=>$start,'end'=>$end,'service'=>$service]);

?>

<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Reports | Smart Parish</title><link rel="stylesheet" href="../assets/css/style.css">

<style>

.report-filters{display:grid;grid-template-columns:minmax(150px,1fr) minmax(145px,1fr) minmax(145px,1fr) minmax(220px,1.25fr) auto auto;gap:12px;align-items:end}.report-filters .actions{display:contents}.report-filters .actions .btn{white-space:nowrap;min-height:48px;display:inline-flex;align-items:center;justify-content:center;padding:0 16px}.report-filters label{display:block;font-size:12px;color:#776f65;margin-bottom:6px}.report-filters select,.report-filters input{width:100%;min-width:0;border:1px solid #e4d8c8;background:#fff;border-radius:10px;padding:12px;color:#192536}.report-filters .actions{display:contents}.report-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin:20px 0}.report-kpis .card{padding:18px}.report-kpis .card strong{display:block;font-size:28px;margin-top:8px;color:#172235}.report-kpis .card span{color:#766e65;font-size:13px}.report-panels{display:grid;grid-template-columns:1.4fr 1fr;gap:16px;margin-bottom:16px}.report-panels .card{min-width:0}.report-bars{display:grid;gap:12px;margin-top:18px}.report-bar-head{display:flex;justify-content:space-between;gap:12px;font-size:13px;margin-bottom:6px}.report-track{height:12px;background:#f1e9dd;border-radius:30px;overflow:hidden}.report-fill{height:100%;background:#182437;border-radius:30px}.report-hint{font-size:13px;color:#777067}.report-table-wrap{overflow-x:auto}.report-table-wrap table{width:100%}.report-actions{display:grid;gap:12px}.report-action{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:12px;border:1px solid #e9ded0;border-radius:12px}.report-action p{margin:4px 0 0;font-size:12px;color:#766e65}.report-action strong{font-size:20px}.report-top-actions{display:flex;gap:8px;flex-wrap:wrap}.report-service-links{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}.report-service-links a{padding:9px 12px;border:1px solid #e6dacc;border-radius:9px;text-decoration:none;color:#192536;font-size:13px}.report-service-links a:hover{background:#f2eadf}@media(max-width:1050px){.report-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.report-filters .actions{display:flex;gap:8px;flex-wrap:nowrap;grid-column:1/-1}.report-filters .actions .btn{flex:0 0 auto}.report-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.report-panels{grid-template-columns:1fr}}@media(max-width:600px){.report-filters{grid-template-columns:1fr}.report-filters .actions{display:flex;gap:8px;flex-wrap:nowrap;grid-column:1/-1}.report-filters .actions .btn{flex:1 1 0}.report-kpis{gap:8px}.report-kpis .card{padding:13px}.report-kpis .card strong{font-size:23px}.report-top-actions .btn{font-size:12px}}@media print{.sidebar,.mobile-toggle,.report-top-actions,.report-filters button,.report-service-links{display:none!important}.shell{display:block!important}.main{margin:0!important;padding:0!important;width:100%!important}.card{box-shadow:none!important;break-inside:avoid}.report-panels{grid-template-columns:1fr 1fr}.report-kpis{grid-template-columns:repeat(4,1fr)}body{background:white!important}}

 <style>

        /* =========================================

           BIBLE VERSE — EXISTING HEADER SPACE

           No additional header spacing

        ========================================= */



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



        /* Keep the original header controls in place */

        .admin-dashboard-mobile .topbar > div:last-child {

            flex-shrink: 0;

        }



        /* Small screens */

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



            .admin-dashboard-mobile .verse-quote {

                font-size: 14px;

            }



            .admin-dashboard-mobile .verse-reference {

                font-size: 14px;

            }

        }



        /* =========================================

           REPORTS — SMART PARISH GOLD THEME

           Matches the Certificates Compiler styling

        ========================================= */

        :root{

            --sp-ivory:#FFF9ED;

            --sp-gold:#D4AF37;

            --sp-soft-gold:#E7CF82;

            --sp-brown:#3B2A1F;

            --sp-medium-brown:#5A4030;

            --sp-cream:#F6E8C8;

            --sp-white:#FFFEFA;

            --sp-dark-gold:#95701F;

        }



        .admin-dashboard-mobile,

        .admin-dashboard-mobile input,

        .admin-dashboard-mobile select,

        .admin-dashboard-mobile button,

        .admin-dashboard-mobile table{

            font-family: Georgia, "Times New Roman", serif;

            color: var(--sp-brown);

        }



        /* Dark/gold header: use light text for contrast */

        .admin-dashboard-mobile .dashboard-heading .eyebrow{

            color: var(--sp-soft-gold) !important;

        }



        .admin-dashboard-mobile .dashboard-heading h1{

            color: var(--sp-ivory) !important;

            font-family: Georgia, "Times New Roman", serif;

        }



        .admin-dashboard-mobile .dashboard-heading > .muted{

            color: #F6E8C8 !important;

        }



        .admin-dashboard-mobile .verse-ornament{

            color: var(--sp-soft-gold) !important;

        }



        .admin-dashboard-mobile .verse-quote{

            color: var(--sp-ivory) !important;

            font-family: Georgia, "Times New Roman", serif;

        }



        .admin-dashboard-mobile .verse-reference{

            color: var(--sp-soft-gold) !important;

        }



        /* Main cards */

        .admin-dashboard-mobile .card{

            background: var(--sp-white);

            border-color: var(--sp-soft-gold);

            color: var(--sp-brown);

            box-shadow: 0 10px 28px rgba(59,42,31,.07);

        }



        .admin-dashboard-mobile .card h2,

        .admin-dashboard-mobile .card h3{

            color: var(--sp-brown);

            font-family: Georgia, "Times New Roman", serif;

        }



        /* Filters */

        .report-filters label{

            color: var(--sp-medium-brown);

            font-weight: 600;

        }



        .report-filters select,

        .report-filters input{

            border-color: var(--sp-soft-gold);

            background: var(--sp-white);

            color: var(--sp-brown);

            font-family: Georgia, "Times New Roman", serif;

        }



        .report-filters select:focus,

        .report-filters input:focus{

            outline: none;

            border-color: var(--sp-gold);

            box-shadow: 0 0 0 3px rgba(212,175,55,.14);

        }



        .report-hint,

        .report-kpis .card span,

        .report-action p,

        .admin-dashboard-mobile .muted{

            color: var(--sp-medium-brown);

        }



        /* KPI cards */

        .report-kpis .card{

            border-color: var(--sp-soft-gold);

            background: linear-gradient(180deg,var(--sp-white),var(--sp-ivory));

        }



        .report-kpis .card strong{

            color: var(--sp-brown);

            font-family: Georgia, "Times New Roman", serif;

        }



        /* Graph bars */

        .report-bar-head{

            color: var(--sp-brown);

        }



        .report-bar-head b{

            color: var(--sp-dark-gold);

        }



        .report-track{

            background: var(--sp-cream);

        }



        .report-fill{

            background: linear-gradient(90deg,var(--sp-gold),#B58B2A);

        }



        /* Action required */

        .report-action{

            border-color: var(--sp-soft-gold);

            background: var(--sp-ivory);

        }



        .report-action b,

        .report-action strong{

            color: var(--sp-brown);

        }



        /* Service links */

        .report-service-links a{

            border-color: var(--sp-soft-gold);

            background: var(--sp-white);

            color: var(--sp-brown);

            font-family: Georgia, "Times New Roman", serif;

            transition: *background* .18s ease,border-color .18s ease,color .18s ease;

        }



        .report-service-links a:hover{

            background: var(--sp-cream);

            border-color: var(--sp-gold);

            color: var(--sp-dark-gold);

        }



        /* Tables */

        .report-table-wrap table{

            color: var(--sp-brown);

        }



        .report-table-wrap th{

            color: var(--sp-brown);

            background: var(--sp-cream);

        }



        .report-table-wrap th,

        .report-table-wrap td{

            border-color: rgba(212,175,55,.35);

        }



        .report-table-wrap tbody tr:hover{

            background: var(--sp-ivory);

        }



        /* Buttons in reports */

        .report-top-actions .btn:not(.light),

        .report-filters .btn:not(.light){

            background: linear-gradient(135deg,#D4AF37,#B58B2A);

            border-color: #B58B2A;

            color: #fff;

            font-family: Georgia, "Times New Roman", serif;

            box-shadow: 0 8px 18px rgba(149,112,31,.18);

        }



        .report-top-actions .btn:not(.light):hover,

        .report-filters .btn:not(.light):hover{

            background: linear-gradient(135deg,#C9A646,#95701F);

            border-color: #95701F;

        }



        .report-top-actions .btn.light,

        .report-filters .btn.light{

            background: var(--sp-white);

            border-color: var(--sp-soft-gold);

            color: var(--sp-brown);

            font-family: Georgia, "Times New Roman", serif;

        }



        .report-top-actions .btn.light:hover,

        .report-filters .btn.light:hover{

            background: var(--sp-cream);

            border-color: var(--sp-gold);

        }



        @media print{

            .admin-dashboard-mobile .dashboard-heading h1,

            .admin-dashboard-mobile .dashboard-heading .eyebrow,

            .admin-dashboard-mobile .dashboard-heading > .muted,

            .admin-dashboard-mobile .verse-quote,

            .admin-dashboard-mobile .verse-reference{

                color:#3B2A1F !important;

            }

        }





/* ============================================================

   PRINT / PDF ONLY — parish report slip

   Screen layout is unchanged.

   ============================================================ */

.report-print-slip,

.report-print-footer{display:none}



@media print{

    @page{size:A4 portrait;margin:10mm}



    html,body{

        background:#fff!important;

        color:#2f2119!important;

        font-family:Georgia,"Times New Roman",serif!important;

        font-size:8pt!important;

    }



    .sidebar,

    .mobile-toggle,

    .topbar,

    .report-filters,

    .report-service-links{

        display:none!important;

    }



    .shell,.main{

        display:block!important;

        width:100%!important;

        max-width:none!important;

        margin:0!important;

        padding:0!important;

    }



    .report-print-slip{

        display:block!important;

        text-align:center;

        padding:0 0 9px;

        margin:0 0 9px;

        border-bottom:1.5px solid #b58b2a;

    }



    .report-print-cross{

        font-size:18pt;

        line-height:1;

        margin-bottom:2px;

    }



    .report-print-parish{

        font-size:14pt;

        font-weight:700;

        letter-spacing:.7px;

    }



    .report-print-title{

        margin-top:1px;

        font-size:9pt;

        letter-spacing:1.2px;

    }



    .report-print-meta{

        margin-top:4px;

        font-size:7.5pt;

        font-weight:600;

    }



    .report-print-generated{

        margin-top:2px;

        font-size:6.5pt;

        color:#72512e;

    }



    /* Hide the now-empty filter card when printing. */

    .report-print-slip + .card{

        display:none!important;

    }



    .card{

        box-shadow:none!important;

        border:0!important;

        border-radius:0!important;

        background:#fff!important;

        padding:0!important;

        break-inside:avoid;

    }



    .report-kpis{

        display:grid!important;

        grid-template-columns:repeat(4,1fr)!important;

        gap:0 14px!important;

        margin:8px 0 10px!important;

        border-top:1px solid #d6b76a;

        border-bottom:1px solid #d6b76a;

    }



    .report-kpis .card{

        padding:7px 0!important;

        border-bottom:1px dotted #cdbf9f!important;

    }



    .report-kpis .card span{

        display:block!important;

        color:#72512e!important;

        font-size:6.5pt!important;

        text-transform:uppercase;

        letter-spacing:.25px;

    }



    .report-kpis .card strong{

        margin-top:2px!important;

        color:#2f2119!important;

        font-size:12pt!important;

    }



    .report-panels{

        display:grid!important;

        grid-template-columns:1fr 1fr!important;

        gap:18px!important;

        margin:0 0 10px!important;

    }



    .report-panels .card h2{

        margin:7px 0 3px!important;

        padding:0 0 4px!important;

        border-bottom:1px solid #d6b76a!important;

        color:#4a3426!important;

        font-size:8.5pt!important;

        text-transform:uppercase;

        letter-spacing:.35px;

    }



    .report-hint,

    .muted{

        margin:2px 0 5px!important;

        color:#72512e!important;

        font-size:6.5pt!important;

    }



    .report-bars{

        gap:6px!important;

        margin-top:6px!important;

    }



    .report-bar-head{

        margin-bottom:2px!important;

        font-size:7pt!important;

    }



    .report-track{

        height:5px!important;

        background:#f2ead6!important;

    }



    .report-fill{

        background:#b58b2a!important;

        print-color-adjust:exact;

        -webkit-print-color-adjust:exact;

    }



    .report-table-wrap{

        overflow:visible!important;

    }



    .report-table-wrap table{

        width:100%!important;

        border-collapse:collapse!important;

        font-size:6.8pt!important;

    }



    .report-table-wrap th{

        padding:4px!important;

        background:#f6e8c8!important;

        color:#4a3426!important;

        border-bottom:1px solid #d6b76a!important;

        print-color-adjust:exact;

        -webkit-print-color-adjust:exact;

    }



    .report-table-wrap td{

        padding:4px!important;

        border-bottom:1px dotted #cdbf9f!important;

    }



    .report-actions{

        gap:5px!important;

    }



    .report-action{

        padding:6px 0!important;

        border:0!important;

        border-bottom:1px dotted #cdbf9f!important;

        border-radius:0!important;

        background:#fff!important;

    }



    .report-action b{

        font-size:7pt!important;

    }



    .report-action p{

        margin:1px 0 0!important;

        font-size:6.2pt!important;

    }



    .report-action strong{

        font-size:11pt!important;

    }



    .report-print-footer{

        display:block!important;

        margin-top:12px;

        break-inside:avoid;

    }



    .report-print-note{

        padding:7px 10px;

        border:1px solid #d6b76a;

        text-align:center;

        font-size:6.5pt;

        line-height:1.35;

    }



    .report-print-signatures{

        display:grid;

        grid-template-columns:1fr 1fr;

        gap:34px;

        margin-top:22px;

    }



    .report-print-signatures div{

        text-align:center;

    }



    .report-print-signatures span{

        display:block;

        border-top:1px solid #2f2119;

        margin-bottom:3px;

    }



    .report-print-signatures small{

        font-size:6.5pt;

    }



    .report-print-brand{

        margin-top:20px;

        text-align:center;

        color:#8a6b43;

        font-size:5.8pt;

    }

}





/* ============================================================

   CLEANER PRINT / PDF ONLY

   Screen report is unchanged.

   ============================================================ */

@media print{

    /* Keep only the most important summary cards. */

    .report-kpis .card:nth-child(n+5){

        display:none!important;

    }



    .report-kpis{

        grid-template-columns:repeat(4,1fr)!important;

        gap:0 18px!important;

        margin:10px 0 16px!important;

        padding:2px 0!important;

    }



    .report-kpis .card{

        border-bottom:0!important;

        padding:8px 0!important;

    }



    /* Give the two useful charts a little more breathing room. */

    .report-panels{

        gap:22px!important;

        margin-bottom:16px!important;

    }



    .report-panels .card h2{

        margin-top:4px!important;

        padding-bottom:5px!important;

    }



    .report-bars{

        margin-top:8px!important;

        gap:8px!important;

    }



    /* Remove Action Required from PDF only. */

    .report-panels:nth-of-type(6) > .card:nth-child(2){

        display:none!important;

    }



    /* Monthly breakdown becomes a clean full-width section. */

    .report-panels:nth-of-type(6){

        display:block!important;

        width:100%!important;

        margin-top:4px!important;

    }



    .report-panels:nth-of-type(6) > .card:first-child{

        display:block!important;

        width:100%!important;

        max-width:100%!important;

    }



    .report-table-wrap table{

        width:100%!important;

        table-layout:fixed!important;

    }



    .report-table-wrap th,

    .report-table-wrap td{

        padding:6px 8px!important;

    }



    /* Remove the extra explanatory box for a cleaner ending. */

    .report-print-note{

        display:none!important;

    }



    .report-print-footer{

        margin-top:30px!important;

        padding-top:0!important;

    }



    .report-print-signatures{

        margin-top:0!important;

        gap:44px!important;

    }



    .report-print-brand{

        margin-top:24px!important;

    }

}





/* ============================================================

   FINAL CLEAN PDF LAYOUT — PRINT ONLY

   ============================================================ */

@media print{

    @page{size:A4 portrait;margin:13mm 15mm}



    body{

        font-size:8pt!important;

    }



    .report-print-slip{

        padding-bottom:11px!important;

        margin-bottom:14px!important;

    }



    .report-print-cross{font-size:16pt!important}

    .report-print-parish{font-size:13pt!important}

    .report-print-title{font-size:8.5pt!important}

    .report-print-meta{margin-top:5px!important}

    .report-print-generated{margin-top:3px!important}



    /* Summary: ONLY Total, Pending, Approved, Completed */

    .report-kpis{

        display:grid!important;

        grid-template-columns:repeat(4,1fr)!important;

        gap:0 20px!important;

        margin:0 0 20px!important;

        padding:7px 0 10px!important;

        border-top:1px solid #d6b76a!important;

        border-bottom:1px solid #d6b76a!important;

    }



    .report-kpis .card{

        display:none!important;

        margin:0!important;

        padding:0!important;

        border:0!important;

    }



    .report-kpis .card:nth-child(1),

    .report-kpis .card:nth-child(2),

    .report-kpis .card:nth-child(3),

    .report-kpis .card:nth-child(4){

        display:block!important;

    }



    .report-kpis .card span{

        font-size:6.4pt!important;

    }



    .report-kpis .card strong{

        font-size:13pt!important;

        margin-top:4px!important;

    }



    /* First report row: Monthly Trends + Services/Resources Demand */

    .report-kpis + .report-panels{

        display:grid!important;

        grid-template-columns:1fr 1fr!important;

        gap:26px!important;

        width:100%!important;

        margin:0 0 22px!important;

    }



    .report-kpis + .report-panels > .card{

        display:block!important;

        width:auto!important;

        margin:0!important;

        padding:0!important;

        break-inside:avoid!important;

    }



    .report-panels .card h2{

        margin:0 0 4px!important;

        padding:0 0 5px!important;

        font-size:8.5pt!important;

        border-bottom:1px solid #d6b76a!important;

    }



    .report-hint{

        margin:0 0 8px!important;

        line-height:1.35!important;

    }



    .report-bars{

        margin-top:7px!important;

        gap:8px!important;

    }



    .report-track{

        height:4px!important;

    }



    /* Second report row:

       keep ONLY Monthly Breakdown; remove Action Required completely. */

    .report-kpis + .report-panels + .report-panels{

        display:block!important;

        width:100%!important;

        margin:0!important;

    }



    .report-kpis + .report-panels + .report-panels > .card:first-child{

        display:block!important;

        width:100%!important;

        max-width:100%!important;

        margin:0!important;

        padding:0!important;

    }



    .report-kpis + .report-panels + .report-panels > .card:nth-child(2){

        display:none!important;

    }



    .report-table-wrap{

        width:100%!important;

        overflow:visible!important;

    }



    .report-table-wrap table{

        width:100%!important;

        table-layout:fixed!important;

        border-collapse:collapse!important;

    }



    .report-table-wrap th{

        padding:6px 8px!important;

        font-size:7pt!important;

    }



    .report-table-wrap td{

        padding:6px 8px!important;

        font-size:7pt!important;

    }



    /* Never print Action Required content even if markup order changes. */

    .report-action,

    .report-actions{

        display:none!important;

    }



    /* Cleaner ending */

    .report-print-note{

        display:none!important;

    }



    .report-print-footer{

        display:block!important;

        width:100%!important;

        margin:42px 0 0!important;

        padding:0!important;

        break-inside:avoid!important;

    }



    .report-print-signatures{

        display:grid!important;

        grid-template-columns:1fr 1fr!important;

        gap:54px!important;

        margin:0!important;

    }



    .report-print-signatures span{

        border-top:1px solid #2f2119!important;

        margin-bottom:4px!important;

    }



    .report-print-signatures small{

        font-size:6.2pt!important;

    }



    .report-print-brand{

        margin-top:25px!important;

        font-size:5.7pt!important;

        text-align:center!important;

    }

}





/* ONLY REMOVE MONTHLY BREAKDOWN HEADER BACKGROUND IN PRINT/PDF */

@media print{

    .report-table-wrap th{

        background:#fff !important;

    }

}




/* Separate, readable A4 report. This does not affect the dashboard. */
.formal-print-report{display:none}
@media print {
 @page { size:A4 portrait; margin:15mm 14mm; }
 body,html{background:white!important}
 .formal-print-report{display:block!important;color:#30251b!important;font-family:Arial,Helvetica,sans-serif!important;font-size:9pt!important;line-height:1.42!important}
 .report-print-slip,.report-print-footer,.report-kpis,.report-panels,.main>.card,.topbar,.sidebar,.mobile-toggle,.cw,.cw-toggle,.chat-widget,.floating-chat,.floating-chat-btn{display:none!important}
 .shell,.main{display:block!important;margin:0!important;padding:0!important;width:100%!important;max-width:none!important}
 .formal-report-head{display:grid;grid-template-columns:75px 1fr 75px;align-items:center;gap:12px;border-bottom:2px solid #b58b2a;padding-bottom:13px;margin-bottom:9px;text-align:center}
 .formal-report-logo{height:70px;display:flex;align-items:center;justify-content:center;border:1px dashed #b9a77e;border-radius:50%;color:#947f56;font-size:8pt;text-align:center}
 .formal-report-logo img{width:70px;height:70px;object-fit:contain}
 .formal-report-kicker{font-size:7pt;letter-spacing:1.7px;color:#8c6b36;font-weight:bold}
 .formal-report-identity h1{font-size:16pt!important;margin:4px 0!important;letter-spacing:.4px;color:#3b2a1f!important}
 .formal-report-identity h2{font-size:9pt!important;margin:0 0 7px!important;letter-spacing:.6px;color:#6c4e29!important}
 .formal-report-identity p{font-size:8pt;margin:0;color:#594b3b}
 .formal-report-meta{display:flex;justify-content:space-between;gap:12px;font-size:7.5pt;color:#6a5b48;margin-bottom:15px}
 .formal-print-report h3{font-size:10pt!important;color:#4a3426!important;margin:16px 0 8px!important;padding-bottom:5px;border-bottom:1px solid #cdb77b;break-after:avoid}
 .formal-print-report h3 small{font-size:8pt;font-weight:normal}
 .formal-report-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
 .formal-report-stats>div{border:1px solid #dfd0ae;padding:9px 12px;break-inside:avoid}
 .formal-report-stats small{display:block;font-size:7.5pt;color:#6c5b44;text-transform:uppercase;letter-spacing:.3px}
 .formal-report-stats strong{display:block;font-size:17pt;margin-top:3px;color:#3b2a1f}
 .formal-report-two{display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start}
 .formal-print-report table{width:100%;border-collapse:collapse;font-size:8pt;table-layout:auto}
 .formal-print-report th{background:#f4ecd7!important;-webkit-print-color-adjust:exact;print-color-adjust:exact;text-align:left;color:#4a3426;font-weight:bold;border-bottom:1px solid #c9b77e;padding:7px 6px}
 .formal-print-report td{padding:6px;border-bottom:1px solid #e5ddca;vertical-align:top;overflow-wrap:anywhere}
 .formal-print-report tr{break-inside:avoid;page-break-inside:avoid}
 .formal-print-report thead{display:table-header-group}
 .formal-print-report .num{text-align:right}
 .formal-detail-table{font-size:7.5pt!important}
 .formal-detail-table th,.formal-detail-table td{padding:7px 5px!important}
 .formal-detail-table small{color:#74614b}
 .formal-report-footer{display:grid;grid-template-columns:1fr 1fr;gap:55px;margin:40px 0 0;break-inside:avoid}
 .formal-report-footer div{text-align:center;font-size:8pt}
 .formal-report-footer span{display:block;border-top:1px solid #4a3426;margin-bottom:5px}
 .formal-report-footer b,.formal-report-footer small{display:block}
 .formal-report-footer small{color:#6b5b49;margin-top:2px}
 .formal-report-footnote{text-align:center;font-size:7pt;color:#847056;border-top:1px solid #dfd0ae;margin-top:24px;padding-top:8px}
 /* Print-only refinements: no floating assistant, and signatures at the bottom of a short final page. */
 .formal-print-report{display:flex!important;flex-direction:column!important;min-height:267mm!important;box-sizing:border-box!important}
 .formal-report-footer{margin-top:auto!important;padding-top:28px!important;break-inside:avoid!important;page-break-inside:avoid!important}
 .formal-report-footnote{margin-top:18px!important;break-inside:avoid!important}
 .cw,.cw-toggle,.cw-panel,.chat-widget,.chat-toggle,.chat-button,.chat-bubble,
 .floating-chat,.floating-chat-btn,.floating-chat-button,.floating-message,
 .chat-assistant,.chat-assistant-toggle,.chatbot-widget,.chatbot-toggle,
 [id="chat-widget"],[id="chatbot-widget"],[id="floating-chat"],
 [id="chat-toggle"],[id="chatbot-toggle"],
 iframe[src*="chat"],button[aria-label*="chat" i],button[title*="chat" i]{
   display:none!important;visibility:hidden!important;opacity:0!important;
 }
}

/* Simplified, print-only report: natural pagination and no filler pages. */
@media print {
 @page {size:A4 portrait;margin:16mm 17mm}
 .formal-print-report {display:block!important;min-height:0!important;height:auto!important;page-break-before:auto!important;break-before:auto!important;font-family:Arial,Helvetica,sans-serif!important;font-size:10pt!important;line-height:1.4!important}
 .formal-report-head {display:grid!important;grid-template-columns:64px 1fr 64px!important;gap:10px!important;padding-bottom:10px!important;margin-bottom:10px!important;border-bottom:1px solid #8c7445!important}
 .formal-report-logo {border:0!important;height:60px!important}
 .formal-report-logo img {height:60px!important;width:60px!important}
 .formal-report-identity h1 {font-size:13pt!important;margin:0 0 3px!important}
 .formal-report-identity h2 {font-size:10pt!important;margin:0 0 4px!important}
 .formal-report-identity p {font-size:8pt!important}
 .formal-report-meta {font-size:8pt!important;margin:5px 0 12px!important}
 .formal-print-report h3 {font-size:10pt!important;margin:15px 0 6px!important;border:0!important;padding:0!important}
 .simple-report-table {width:100%!important;border-collapse:collapse!important;table-layout:auto!important;font-size:9pt!important}
 .simple-report-table th,.simple-report-table td {border:1px solid #cfcfcf!important;padding:7px 8px!important;text-align:left!important;background:#fff!important;color:#222!important}
 .simple-report-table th {font-weight:700!important;background:#f4f4f4!important}
 .simple-report-table tr {break-inside:avoid!important}
 .formal-report-footer {display:grid!important;grid-template-columns:1fr 1fr!important;gap:45px!important;margin:36px 0 0!important;padding:0!important;break-inside:avoid!important}
 .formal-report-footer span {border-top:1px solid #333!important}
 .formal-report-footer b {font-size:8pt!important;font-weight:normal!important}
 .cw,.cw-toggle,.cw-panel,.chat-widget,.chat-toggle,.chat-button,.chat-bubble,.floating-chat,.floating-chat-btn,.floating-chat-button,.chat-assistant,.chatbot-widget,iframe[src*="chat"] {display:none!important}
}
/* FINAL OVERRIDE: print the dedicated report only; never print dashboard sections. */
@media print {
  body.admin-dashboard-mobile .shell .main > :not(.formal-print-report) { display:none !important; }
  body.admin-dashboard-mobile .shell > .sidebar { display:none !important; }
  body.admin-dashboard-mobile .shell .main > section.formal-print-report {
    display:block !important;
    position:static !important;
    width:100% !important;
    height:auto !important;
    min-height:0 !important;
    overflow:visible !important;
    margin:0 !important;
    padding:0 !important;
    transform:none !important;
  }
  body.admin-dashboard-mobile .formal-print-report > .formal-report-footer {
    display:grid !important;
    position:static !important;
    grid-template-columns:1fr 1fr !important;
    gap:45px !important;
    margin:40px 0 0 !important;
    padding:0 !important;
    clear:both !important;
    transform:none !important;
    break-inside:avoid !important;
  }
  body.admin-dashboard-mobile .formal-print-report > .formal-report-footer > div {
    position:static !important;
    text-align:center !important;
  }
  body.admin-dashboard-mobile .formal-print-report > .formal-report-footer span {
    display:block !important;
    border-top:1px solid #333 !important;
    margin-bottom:7px !important;
  }
  body.admin-dashboard-mobile .formal-print-report > .formal-report-footer b {
    display:block !important;
    font-size:9pt !important;
  }
  body.admin-dashboard-mobile .formal-print-report > h3,
  body.admin-dashboard-mobile .formal-print-report > table {
    position:static !important;
    float:none !important;
    clear:both !important;
  }
  body.admin-dashboard-mobile .formal-print-report > table { margin-bottom:14px !important; }
  body.admin-dashboard-mobile .cw,body.admin-dashboard-mobile .cw-toggle,
  body.admin-dashboard-mobile [class*="chat-widget"],
  body.admin-dashboard-mobile [class*="floating-chat"] { display:none !important; }
}

/* Reference-matched gold A4 report. Print-only; dashboard remains unchanged. */
@media print {
  @page { size:A4 portrait; margin:14mm 15mm; }
  html,body { background:#fff!important; }
  body.admin-dashboard-mobile .shell .main > :not(.formal-print-report),
  body.admin-dashboard-mobile .shell > .sidebar { display:none!important; }
  body.admin-dashboard-mobile .shell .main > section.formal-print-report {
    display:block!important; position:static!important; width:100%!important;
    height:auto!important; min-height:0!important; margin:0!important; padding:0!important;
    font:9pt/1.45 Arial,Helvetica,sans-serif!important; color:#3B2A1F!important;
  }
  .formal-print-report .formal-report-head {
    display:grid!important; grid-template-columns:56px 1fr 56px!important; align-items:center!important;
    gap:12px!important; border-bottom:2px solid #D4AF37!important;
    padding:0 0 12px!important; margin:0 0 11px!important; text-align:center!important;
  }
  .formal-print-report .formal-report-logo {width:56px!important;height:56px!important;border:0!important;display:flex!important;align-items:center!important;justify-content:center!important;}
  .formal-print-report .formal-report-logo img {width:56px!important;height:56px!important;object-fit:contain!important;}
  .formal-print-report .formal-report-identity h1 {font:700 13pt Arial,Helvetica,sans-serif!important;letter-spacing:.25px!important;color:#3B2A1F!important;margin:0 0 4px!important;}
  .formal-print-report .formal-report-identity h2 {font:700 9pt Arial,Helvetica,sans-serif!important;color:#95701F!important;margin:0 0 3px!important;}
  .formal-print-report .formal-report-identity p {font:9pt Arial,Helvetica,sans-serif!important;margin:0!important;color:#5A4030!important;}
  .formal-print-report .formal-report-meta {display:flex!important;justify-content:space-between!important;gap:12px!important;border-bottom:1px solid #E7CF82!important;padding:0 0 12px!important;margin:0 0 15px!important;color:#3B2A1F!important;font-size:9pt!important;}
  .formal-print-report .formal-report-meta small {display:block!important;font-size:7.5pt!important;color:#5A4030!important;margin-bottom:3px!important;}
  .formal-print-report .formal-report-meta strong {display:block!important;font-weight:600!important;}
  .formal-print-report .report-generated {text-align:right!important;}
  .formal-print-report h3 {font:700 10pt Arial,Helvetica,sans-serif!important;color:#3B2A1F!important;border:0!important;padding:0!important;margin:15px 0 8px!important;break-after:avoid!important;}
  .formal-print-report .formal-summary-grid {display:grid!important;grid-template-columns:repeat(3,minmax(0,1fr))!important;gap:7px!important;margin:0 0 10px!important;}
  .formal-print-report .formal-summary-stat {border:1px solid #E7CF82!important;border-radius:5px!important;background:#FFF9ED!important;text-align:center!important;padding:9px 5px!important;break-inside:avoid!important;print-color-adjust:exact!important;-webkit-print-color-adjust:exact!important;}
  .formal-print-report .formal-summary-stat small {display:block!important;font-size:7.5pt!important;color:#5A4030!important;}
  .formal-print-report .formal-summary-stat strong {display:block!important;font-size:14pt!important;color:#95701F!important;margin-top:3px!important;}
  .formal-print-report .simple-report-table {width:100%!important;table-layout:fixed!important;border-collapse:separate!important;border-spacing:0!important;border:1px solid #D4AF37!important;border-radius:4px!important;font-size:8pt!important;margin:0 0 10px!important;overflow:hidden!important;}
  .formal-print-report .simple-report-table th,.formal-print-report .simple-report-table td {background:#fff!important;color:#3B2A1F!important;text-align:left!important;padding:7px 8px!important;border:0!important;border-bottom:1px solid #EAE2D5!important;overflow-wrap:anywhere!important;}
  .formal-print-report .simple-report-table th {font-size:7.5pt!important;font-weight:700!important;color:#755719!important;background:#FFF9ED!important;print-color-adjust:exact!important;-webkit-print-color-adjust:exact!important;}
  .formal-print-report .simple-report-table tr:last-child td {border-bottom:0!important;}
  .formal-print-report .simple-report-table th:not(:first-child),.formal-print-report .simple-report-table td:not(:first-child) {text-align:center!important;}
  .formal-print-report .formal-services-table th:first-child {width:33%!important;}
  .formal-print-report .formal-services-table th,.formal-print-report .formal-services-table td {font-size:7pt!important;padding:6px 4px!important;}
  .formal-print-report .formal-payment-table th:last-child,.formal-print-report .formal-payment-table td:last-child {text-align:right!important;}
  body.admin-dashboard-mobile .formal-print-report > .formal-report-footer {display:grid!important;grid-template-columns:1fr 1fr!important;gap:45px!important;position:static!important;margin:40px 0 0!important;padding:0!important;break-inside:avoid!important;}
  .formal-print-report .formal-report-footer span {border-top:1px solid #3B2A1F!important;margin-bottom:5px!important;}
  .formal-print-report .formal-report-footer b {font:8pt Arial,Helvetica,sans-serif!important;color:#3B2A1F!important;}
  .formal-print-report .formal-report-footer small {font:8pt Arial,Helvetica,sans-serif!important;color:#5A4030!important;margin-top:3px!important;}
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



            <!-- Original left header area -->

            <div class="dashboard-heading">



                <div class="eyebrow">Parish Analytics</div>



                <h1>Reports & Analytics</h1>



                <p class="muted">Ceremony dates · Generated <?=e(date('F j, Y'))?></p>

                <!-- Compact Bible verse -->

                <div class="dashboard-bible-verse">

                    <span class="verse-ornament" aria-hidden="true">✦</span>



                    <span class="verse-quote">

                        “Be kindly affectioned one to another with brotherly love.”

                    </span>



                    <span class="verse-reference">

                        — Romans 12:10

                    </span>

                </div>



            </div>



           <div class="report-top-actions"><a class="btn" href="?<?=e($query)?>&amp;export=excel">Export Excel</a><button type="button" class="btn light" onclick="window.print()">Print / PDF</button></div></header>

<section class="formal-print-report" aria-label="Printable parish report">
  <header class="formal-report-head">
    <div class="formal-report-logo"><?php if ($printLogoExists($printLogoLeft)): ?><img src="<?=e($printLogoLeft)?>" alt="Diocese logo"><?php endif; ?></div>
    <div class="formal-report-identity"><h1>SAN VICENTE FERRER PARISH</h1><h2>BOOKING SUMMARY REPORT</h2><p><?=e($printScope)?></p></div>
    <div class="formal-report-logo"><?php if ($printLogoExists($printLogoRight)): ?><img src="<?=e($printLogoRight)?>" alt="Parish logo"><?php endif; ?></div>
  </header>
  <div class="formal-report-meta"><div><small>Report Scope</small><strong><?=e($printSelection)?></strong></div><div class="report-generated"><small>Date Generated</small><strong><?=e(date('F j, Y'))?></strong></div></div>
  <h3>I. Booking Summary</h3>
  <div class="formal-summary-grid">
    <?php foreach (['Total'=>$total,'Pending'=>$totals['pending'],'Approved'=>$totals['approved'],'Completed'=>$totals['completed'],'Rejected'=>$totals['rejected'],'Cancelled'=>$totals['cancelled']] as $label=>$count): ?>
    <div class="formal-summary-stat"><small><?=e($label)?></small><strong><?=(int)$count?></strong></div>
    <?php endforeach; ?>
  </div>
  <h3>II. Monthly Breakdown</h3>
  <table class="simple-report-table"><thead><tr><th>Month</th><th>Total</th><th>Completed</th><th>Cancelled</th></tr></thead><tbody><?php foreach ($monthly as $m): ?><tr><td><?=e(date('M Y',strtotime($m['month'].'-01')))?></td><td><?=(int)$m['total']?></td><td><?=(int)$m['completed']?></td><td><?=(int)$m['cancelled']?></td></tr><?php endforeach; ?><?php if (!$monthly): ?><tr><td colspan="4">No bookings for this period.</td></tr><?php endif; ?></tbody></table>
  <h3>III. Services and Resources</h3>
  <table class="simple-report-table formal-services-table"><thead><tr><th>Service / Resource</th><th>Total</th><th>Pending</th><th>Approved</th><th>Completed</th><th>Rejected</th><th>Cancelled</th></tr></thead><tbody><?php foreach ($printServiceStatuses as $item): ?><tr><td><?=e((string)$item['name'])?></td><td><?=(int)$item['total']?></td><td><?=(int)$item['pending']?></td><td><?=(int)$item['approved']?></td><td><?=(int)$item['completed']?></td><td><?=(int)$item['rejected']?></td><td><?=(int)$item['cancelled']?></td></tr><?php endforeach; ?><?php if (!$printServiceStatuses): ?><tr><td colspan="7">No bookings for this period.</td></tr><?php endif; ?></tbody></table>
  <h3>IV. Payment Summary</h3>
  <table class="simple-report-table formal-payment-table"><thead><tr><th>Payment Status</th><th>Number of Bookings</th></tr></thead><tbody><?php foreach ($printPaymentStatuses as $payment): ?><tr><td><?=e(ucwords(str_replace('_',' ',(string)$payment['payment_status'])))?></td><td><?=(int)$payment['total']?></td></tr><?php endforeach; ?><?php if (!$printPaymentStatuses): ?><tr><td colspan="2">No payment records for this period.</td></tr><?php endif; ?></tbody></table>
  <footer class="formal-report-footer"><div><span></span><b>Prepared by</b><small>Parish Staff / Administrator</small></div><div><span></span><b>Reviewed / Approved by</b><small>Authorized Parish Personnel</small></div></footer>
</section>
<section class="report-print-slip">

    <div class="report-print-cross">†</div>

    <div class="report-print-parish">SAN VICENTE FERRER PARISH</div>

    <div class="report-print-title">REPORTS &amp; ANALYTICS</div>

    <div class="report-print-meta">

        <?= $period==='all' ? 'All ceremony dates' : e($start.' to '.$end) ?>

        · <?= $service ? ($service < 0 ? 'Selected resource' : 'Selected service') : 'All services & resources' ?>

    </div>

    <div class="report-print-generated">Generated <?=e(date('F j, Y'))?></div>

</section>

<section class="card"><h2>Report filters</h2><form class="report-filters" method="get" id="reportFilters"><div><label for="period">Reporting period</label><select name="period" id="period"><option value="month" <?=$period==='month'?'selected':''?>>This month</option><option value="year" <?=$period==='year'?'selected':''?>>This year</option><option value="custom" <?=$period==='custom'?'selected':''?>>Custom dates</option><option value="all" <?=$period==='all'?'selected':''?>>All dates</option></select></div><div><label for="start">From</label><input type="date" id="start" name="start" value="<?=e($start)?>" <?=$period!=='custom'?'disabled':''?>></div><div><label for="end">To</label><input type="date" id="end" name="end" value="<?=e($end)?>" <?=$period!=='custom'?'disabled':''?>></div><div><label for="service">Service / Resource</label><select name="service" id="service"><option value="0">All services &amp; resources</option><optgroup label="Parish Services"><?php foreach($services as $s):?><option value="<?=(int)$s['id']?>" <?=$service===(int)$s['id']?'selected':''?>><?=e($s['name'])?></option><?php endforeach?></optgroup><optgroup label="Resources"><?php foreach($resources as $r): $resourceFilterId=-(int)$r['id']; ?><option value="<?=$resourceFilterId?>" <?=$service===$resourceFilterId?'selected':''?>>Resource: <?=e($r['name'])?></option><?php endforeach?></optgroup></select></div><div class="actions"><button class="btn" type="submit">Apply filters</button><a class="btn light" href="reports.php">Reset</a></div></form><p class="report-hint" style="margin:12px 0 0"><?= $period==='all'?'All ceremony dates':e($start.' to '.$end) ?> · <?= $service ? ($service < 0 ? 'Selected resource' : 'Selected service') : 'All services & resources' ?>. Booking submission dates are not used for these totals.</p></section>

<section class="report-kpis"><?php foreach ([['Total bookings',$total],['Pending',$totals['pending']],['Approved',$totals['approved']],['Completed',$totals['completed']],['Rejected',$totals['rejected']],['Cancelled',$totals['cancelled']],['Approval rate',$approvalRate.'%'],['Online payment pending',(int)($actions['payments']??0)]] as $stat):?><div class="card"><span><?=e($stat[0])?></span><strong><?=e((string)$stat[1])?></strong></div><?php endforeach?></section>

<section class="report-panels"><div class="card"><h2>Monthly appointment trends</h2><p class="report-hint">Scheduled ceremonies by month</p><?php if(!$monthly):?><p class="muted">No appointments match the selected filters.</p><?php else:?><div class="report-bars"><?php foreach($monthly as $m):?><div><div class="report-bar-head"><span><?=e($m['month'])?></span><b><?=(int)$m['total']?> booking(s)</b></div><div class="report-track"><div class="report-fill" style="width:<?=round(100*(int)$m['total']/$maxMonthly,2)?>%"></div></div></div><?php endforeach?></div><?php endif?></div><div class="card"><h2>Services & resources by demand</h2><p class="report-hint">Most requested parish services and resource bookings in the selected period</p><?php if(!$popular):?><p class="muted">No service or resource bookings found.</p><?php else:?><div class="report-bars"><?php foreach($popular as $s):?><div><div class="report-bar-head"><span><?=e($s['name'])?></span><b><?=(int)$s['total']?></b></div><div class="report-track"><div class="report-fill" style="width:<?=round(100*(int)$s['total']/$maxPopular,2)?>%"></div></div></div><?php endforeach?></div><?php endif?></div></section>

<section class="report-panels"><div class="card"><h2>Monthly breakdown</h2><div class="report-table-wrap"><table class="table"><thead><tr><th>Month</th><th>Total</th><th>Completed</th><th>Cancelled</th></tr></thead><tbody><?php foreach($monthly as $m):?><tr><td><?=e($m['month'])?></td><td><?=(int)$m['total']?></td><td><?=(int)$m['completed']?></td><td><?=(int)$m['cancelled']?></td></tr><?php endforeach?><?php if(!$monthly):?><tr><td colspan="4">No data for this period.</td></tr><?php endif?></tbody></table></div></div><div class="card"><h2>Action required</h2><p class="report-hint">Items needing attention within this reporting scope</p><div class="report-actions"><div class="report-action"><div><b>Pending appointment reviews</b><p>Open the appointments management page to review.</p></div><strong><?=(int)($actions['pending']??0)?></strong></div><div class="report-action"><div><b>Online payments awaiting verification</b><p>Review uploaded payment receipts before approval.</p></div><strong><?=(int)($actions['payments']??0)?></strong></div></div><div class="report-service-links"><a href="appointments.php">Manage appointments →</a><a href="wedding-schedules.php">Group weddings →</a><a href="certificate-requests.php">Certificate requests →</a></div></div></section>

<div class="report-print-footer">

    <div class="report-print-note">

        This report summarizes Smart Parish appointment activity for the selected reporting period.

        Ceremony dates are used for report totals.

    </div>

    <div class="report-print-signatures">

        <div><span></span><small>Prepared by</small></div>

        <div><span></span><small>Parish Authorized Personnel</small></div>

    </div>

    <div class="report-print-brand">San Vicente Ferrer Parish · Smart Parish Report</div>

</div>

</main></div><script>const reportPeriod=document.getElementById('period');function toggleDates(){const custom=reportPeriod.value==='custom';document.getElementById('start').disabled=!custom;document.getElementById('end').disabled=!custom}reportPeriod.addEventListener('change',toggleDates);toggleDates();</script><script src="../assets/js/script.js"></script></body></html>
