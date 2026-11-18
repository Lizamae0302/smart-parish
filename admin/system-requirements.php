<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';
require_role('admin', 'login.php');

$root = dirname(__DIR__);

function sr_e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function sr_yesno(bool $ok): string {
    return $ok ? 'Available' : 'Not detected';
}

$dbName = 'Unknown';
$dbVersion = 'Unknown';
$dbOk = false;

try {
    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $dbVersion = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    $dbOk = true;
} catch (Throwable $e) {
    error_log('System requirements database check failed: ' . $e->getMessage());
}

$runtime = [
    ['PHP version', PHP_VERSION, version_compare(PHP_VERSION, '8.0.0', '>=')],
    ['PDO extension', sr_yesno(extension_loaded('pdo')), extension_loaded('pdo')],
    ['PDO MySQL', sr_yesno(extension_loaded('pdo_mysql')), extension_loaded('pdo_mysql')],
    ['JSON extension', sr_yesno(extension_loaded('json')), extension_loaded('json')],
    ['OpenSSL', sr_yesno(extension_loaded('openssl')), extension_loaded('openssl')],
    ['cURL', sr_yesno(extension_loaded('curl')), extension_loaded('curl')],
    ['Fileinfo', sr_yesno(extension_loaded('fileinfo')), extension_loaded('fileinfo')],
    ['Database connection', $dbOk ? 'Connected' : 'Unavailable', $dbOk],
];

$projectChecks = [
    ['Database configuration', is_file($root . '/config/db.php')],
    ['Authentication configuration', is_file($root . '/config/auth.php')],
    ['Main stylesheet', is_file($root . '/assets/css/style.css')],
    ['Admin appointments', is_file($root . '/admin/appointments.php')],
    ['Admin messages', is_file($root . '/admin/messages.php')],
    ['Admin users', is_file($root . '/admin/users.php')],
    ['Health Check', is_file($root . '/admin/health-check.php')],
    ['Backup & Recovery', is_file($root . '/admin/backup-recovery.php')],
    ['Error Logs', is_file($root . '/admin/error-logs.php')],
    ['Activity Logs', is_file($root . '/admin/activity-logs.php')],
];

$passed = 0;
$total = count($runtime) + count($projectChecks);
foreach ($runtime as $item) if ($item[2]) $passed++;
foreach ($projectChecks as $item) if ($item[1]) $passed++;
$percent = $total ? (int)round(($passed / $total) * 100) : 0;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>System Requirements</title>
<link rel="stylesheet" href="../assets/css/style.css">
<style>
.sr-hero,.sr-card{background:#FFFEFA;border:1px solid #E7CF82;border-radius:18px;box-shadow:0 8px 28px rgba(59,42,31,.055)}
.sr-hero{padding:22px;margin-bottom:16px;display:grid;grid-template-columns:1fr auto;gap:20px;align-items:center}
.sr-score{width:105px;height:105px;border-radius:50%;display:grid;place-items:center;background:#FFF9ED;border:9px solid #D4AF37;color:#3B2A1F;font-weight:900;font-size:23px}
.sr-hero h2{margin:4px 0 7px;color:#3B2A1F}.sr-hero p{margin:0;color:#5A4030;line-height:1.6}
.sr-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px}
.sr-card{padding:19px}.sr-card h2{margin:3px 0 13px;color:#3B2A1F;font-size:19px}
.sr-table{width:100%;border-collapse:collapse}.sr-table td{padding:10px 7px;border-bottom:1px solid #F6E8C8;color:#5A4030;vertical-align:top}
.sr-table td:first-child{font-weight:700;color:#3B2A1F}.sr-table tr:last-child td{border-bottom:0}
.sr-badge{display:inline-flex;padding:5px 8px;border-radius:999px;font-size:10px;font-weight:900;text-transform:uppercase}
.sr-ok{background:#EDF6E9;color:#4D6B42}.sr-warn{background:#FFF0E9;color:#9B5541}
.sr-section{margin-bottom:16px}.sr-section h3{margin:0 0 8px;color:#3B2A1F}.sr-section p,.sr-section li{color:#5A4030;line-height:1.65}
.sr-section ul{margin:8px 0 0;padding-left:20px}
.sr-note{padding:14px 16px;background:#FFF9ED;border:1px solid #F0DFA5;border-radius:13px;color:#5A4030;line-height:1.6}
.sr-spec-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.sr-spec{padding:16px;background:#FFF9ED;border:1px solid #F0DFA5;border-radius:14px}
.sr-spec h3{margin:0 0 10px;color:#755719}
.sr-spec p{margin:6px 0;color:#5A4030;line-height:1.5}
@media(max-width:850px){.sr-grid,.sr-spec-grid{grid-template-columns:1fr}.sr-hero{grid-template-columns:1fr}.sr-score{width:90px;height:90px}}
</style>
</head>
<body class="admin-dashboard-mobile">
<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">
<header class="topbar">
    <div>
        <div class="eyebrow">System Management</div>
        <h1>System Requirements</h1>
        <p class="muted">Technical requirements and current environment checks for Smart Parish.</p>
    </div>
    <div style="display:flex;gap:9px;flex-wrap:wrap">
        <a class="btn light" href="health-check.php">Health Check</a>
        <a class="btn light" href="dashboard.php">← Dashboard</a>
    </div>
</header>

<section class="sr-hero">
    <div>
        <div class="eyebrow">Environment readiness</div>
        <h2><?= $passed ?> of <?= $total ?> checks detected</h2>
        <p>
            This page documents the recommended client and server requirements
            for operating the Smart Parish web-based management system and
            compares key requirements with the current server.
        </p>
    </div>
    <div class="sr-score"><?= $percent ?>%</div>
</section>

<section class="sr-grid">
    <div class="sr-card">
        <div class="eyebrow">Current server</div>
        <h2>Runtime Environment</h2>
        <table class="sr-table">
            <?php foreach ($runtime as $item): ?>
                <tr>
                    <td><?= sr_e($item[0]) ?></td>
                    <td><?= sr_e((string)$item[1]) ?></td>
                    <td><span class="sr-badge <?= $item[2] ? 'sr-ok' : 'sr-warn' ?>"><?= $item[2] ? 'OK' : 'Check' ?></span></td>
                </tr>
            <?php endforeach; ?>
            <tr>
                <td>Database</td>
                <td><?= sr_e($dbName) ?></td>
                <td></td>
            </tr>
            <tr>
                <td>Database server</td>
                <td><?= sr_e($dbVersion) ?></td>
                <td></td>
            </tr>
        </table>
    </div>

    <div class="sr-card">
        <div class="eyebrow">Installation</div>
        <h2>Smart Parish Components</h2>
        <table class="sr-table">
            <?php foreach ($projectChecks as $item): ?>
                <tr>
                    <td><?= sr_e($item[0]) ?></td>
                    <td><span class="sr-badge <?= $item[1] ? 'sr-ok' : 'sr-warn' ?>"><?= $item[1] ? 'Detected' : 'Missing' ?></span></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
</section>

<section class="sr-card sr-section">
    <div class="eyebrow">Deployment specification</div>
    <h2>Recommended System Requirements</h2>

    <div class="sr-spec-grid">
        <div class="sr-spec">
            <h3>Client Requirements</h3>
            <p><strong>Device:</strong> Desktop, laptop, tablet, or smartphone</p>
            <p><strong>Browser:</strong> Current Chrome, Edge, Firefox, or Safari</p>
            <p><strong>Internet:</strong> Stable internet or local network connection</p>
            <p><strong>Display:</strong> Responsive interface; 360 px mobile width or greater recommended</p>
            <p><strong>JavaScript:</strong> Enabled for interactive forms, modals, filters, and booking functions</p>
        </div>

        <div class="sr-spec">
            <h3>Server Requirements</h3>
            <p><strong>Web server:</strong> Apache 2.4+ or compatible PHP web server</p>
            <p><strong>PHP:</strong> PHP 8.0 or newer; PHP 8.2 recommended</p>
            <p><strong>Database:</strong> MariaDB 10.4+ or compatible MySQL/MariaDB server</p>
            <p><strong>PHP extensions:</strong> PDO, PDO MySQL, JSON, OpenSSL, cURL, Fileinfo</p>
            <p><strong>Storage:</strong> Writable upload/backup directories with sufficient free space</p>
        </div>

        <div class="sr-spec">
            <h3>Development / Local Setup</h3>
            <p><strong>Environment:</strong> XAMPP with Apache and MariaDB/MySQL</p>
            <p><strong>Database management:</strong> phpMyAdmin or equivalent database administration tool</p>
            <p><strong>Dependencies:</strong> Composer dependencies must be included when required by email services such as PHPMailer</p>
            <p><strong>Timezone:</strong> Asia/Manila recommended for parish scheduling and records</p>
        </div>

        <div class="sr-spec">
            <h3>Operational Requirements</h3>
            <p><strong>Accounts:</strong> Separate authenticated Admin and Parishioner roles</p>
            <p><strong>Backups:</strong> Create backups before database migrations or major system changes</p>
            <p><strong>Error monitoring:</strong> PHP/server error logging should remain enabled for troubleshooting</p>
            <p><strong>Security:</strong> HTTPS is recommended for production deployment, especially for logins and personal information</p>
        </div>
    </div>
</section>

<section class="sr-card sr-section">
    <div class="eyebrow">Core architecture</div>
    <h2>Smart Parish Technology Stack</h2>
    <ul>
        <li><strong>Front end:</strong> HTML5, CSS3, responsive layouts, and JavaScript.</li>
        <li><strong>Back end:</strong> PHP with PDO database access.</li>
        <li><strong>Database:</strong> MySQL/MariaDB database named <strong><?= sr_e($dbName) ?></strong>.</li>
        <li><strong>Authentication:</strong> Role-based access for administrators and parishioners.</li>
        <li><strong>Communication:</strong> Email/SMS integrations depend on their configured third-party service and network availability.</li>
        <li><strong>System management:</strong> Health Check, Backup & Recovery, Error Logs, Activity Logs, and this System Requirements page.</li>
    </ul>
</section>

<div class="sr-note">
    <strong>Note:</strong> hosting providers may use different PHP, database,
    storage, file-permission, and error-log configurations. Before deploying
    Smart Parish to production, verify these requirements against the selected
    hosting environment.
</div>

</main>
</div>
<script src="../assets/js/script.js"></script>
</body>
</html>
