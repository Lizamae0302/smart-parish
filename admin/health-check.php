<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');

$u = current_user();
$page = basename($_SERVER['PHP_SELF']);
$root = dirname(__DIR__);

function health_item(string $label, bool $ok, string $details, string $group = 'System'): array {
    return [
        'label' => $label,
        'ok' => $ok,
        'details' => $details,
        'group' => $group,
    ];
}

$checks = [];

/* DATABASE */
try {
    $pdo->query('SELECT 1')->fetchColumn();
    $checks[] = health_item('Database connection', true, 'Connected successfully.', 'Database');

    $databaseName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $checks[] = health_item(
        'Database selected',
        $databaseName !== '',
        $databaseName !== '' ? $databaseName : 'No database selected.',
        'Database'
    );

    $tableCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
    )->fetchColumn();
    $checks[] = health_item(
        'Database tables',
        $tableCount > 0,
        $tableCount . ' table(s) detected.',
        'Database'
    );
} catch (Throwable $e) {
    $checks[] = health_item('Database connection', false, 'Database check failed.', 'Database');
}

/* PHP / SERVER */
$phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
$checks[] = health_item(
    'PHP version',
    $phpOk,
    'PHP ' . PHP_VERSION . ($phpOk ? ' is supported by this health check.' : ' — PHP 8.0+ is recommended.'),
    'Server'
);

$checks[] = health_item(
    'PDO MySQL extension',
    extension_loaded('pdo_mysql'),
    extension_loaded('pdo_mysql') ? 'pdo_mysql is loaded.' : 'pdo_mysql is not loaded.',
    'Server'
);

$checks[] = health_item(
    'OpenSSL extension',
    extension_loaded('openssl'),
    extension_loaded('openssl') ? 'OpenSSL is available.' : 'OpenSSL is not available.',
    'Server'
);

$checks[] = health_item(
    'cURL extension',
    extension_loaded('curl'),
    extension_loaded('curl') ? 'cURL is available for external services such as SMS/API requests.' : 'cURL is not available.',
    'Server'
);

$checks[] = health_item(
    'JSON extension',
    extension_loaded('json'),
    extension_loaded('json') ? 'JSON support is available.' : 'JSON support is unavailable.',
    'Server'
);

$checks[] = health_item(
    'Session',
    session_status() === PHP_SESSION_ACTIVE,
    session_status() === PHP_SESSION_ACTIVE ? 'PHP session is active.' : 'PHP session is not active.',
    'Server'
);

/* PROJECT FILES */
$requiredFiles = [
    'Database configuration' => $root . '/config/db.php',
    'Authentication configuration' => $root . '/config/auth.php',
    'Main stylesheet' => $root . '/assets/css/style.css',
    'Main JavaScript' => $root . '/assets/js/script.js',
];

foreach ($requiredFiles as $label => $path) {
    $exists = is_file($path);
    $checks[] = health_item(
        $label,
        $exists,
        $exists ? 'Found: ' . str_replace($root . '/', '', $path) : 'Missing: ' . str_replace($root . '/', '', $path),
        'Project files'
    );
}

/* COMPOSER / PHPMAILER */
$autoloadCandidates = [
    $root . '/vendor/autoload.php',
    $root . '/config/vendor/autoload.php',
];

$autoloadPath = null;
foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        $autoloadPath = $candidate;
        break;
    }
}

$checks[] = health_item(
    'Composer autoloader',
    $autoloadPath !== null,
    $autoloadPath
        ? 'Found: ' . str_replace($root . '/', '', $autoloadPath)
        : 'vendor/autoload.php was not found in the checked locations.',
    'Email / dependencies'
);

$phpMailerAvailable = false;
if ($autoloadPath !== null) {
    try {
        require_once $autoloadPath;
        $phpMailerAvailable = class_exists(\PHPMailer\PHPMailer\PHPMailer::class);
    } catch (Throwable $e) {
        $phpMailerAvailable = false;
    }
}

$checks[] = health_item(
    'PHPMailer',
    $phpMailerAvailable,
    $phpMailerAvailable ? 'PHPMailer is available.' : 'PHPMailer class was not detected.',
    'Email / dependencies'
);

/* WRITABLE DIRECTORIES */
$directoryCandidates = [
    'Uploads' => $root . '/uploads',
    'Assets' => $root . '/assets',
];

foreach ($directoryCandidates as $label => $path) {
    if (!is_dir($path)) {
        $checks[] = health_item(
            $label . ' directory',
            false,
            'Directory not found: ' . str_replace($root . '/', '', $path),
            'Storage'
        );
        continue;
    }

    $writable = is_writable($path);
    $checks[] = health_item(
        $label . ' directory',
        $writable,
        $writable ? 'Directory exists and is writable.' : 'Directory exists but is not writable.',
        'Storage'
    );
}

/* IMPORTANT SMART PARISH PAGES */
$importantPages = [
    'Admin appointments' => $root . '/admin/appointments.php',
    'Admin messages' => $root . '/admin/messages.php',
    'Admin users' => $root . '/admin/users.php',
    'Activity logs' => $root . '/admin/activity-logs.php',
];

foreach ($importantPages as $label => $path) {
    $exists = is_file($path);
    $checks[] = health_item(
        $label,
        $exists,
        $exists ? 'Page found.' : 'Page not found.',
        'Smart Parish modules'
    );
}

$total = count($checks);
$passed = count(array_filter($checks, fn(array $item): bool => $item['ok']));
$failed = $total - $passed;
$percent = $total > 0 ? (int)round(($passed / $total) * 100) : 0;

if ($failed === 0) {
    $overallClass = 'healthy';
    $overallLabel = 'Healthy';
    $overallText = 'All health checks passed.';
} elseif ($percent >= 75) {
    $overallClass = 'warning';
    $overallLabel = 'Needs attention';
    $overallText = 'Most components are working, but some checks need attention.';
} else {
    $overallClass = 'critical';
    $overallLabel = 'Action required';
    $overallText = 'Several important system checks failed.';
}

$groups = [];
foreach ($checks as $check) {
    $groups[$check['group']][] = $check;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>System Health Check</title>
<link rel="stylesheet" href="../assets/css/style.css">

<style>
.health-summary{
    display:grid;
    grid-template-columns:minmax(0,1.5fr) repeat(3,minmax(120px,.5fr));
    gap:14px;
    margin-bottom:18px;
}
.health-card,.health-group{
    background:#FFFEFA;
    border:1px solid #E7CF82;
    border-radius:18px;
    box-shadow:0 8px 28px rgba(59,42,31,.06);
}
.health-card{padding:20px}
.health-main{display:flex;align-items:center;gap:16px}
.health-score{
    width:76px;height:76px;flex:0 0 76px;border-radius:50%;
    display:grid;place-items:center;background:#F6E8C8;color:#755719;
    border:5px solid #DFC56F;font-weight:800;font-size:19px
}
.health-card h2{margin:0 0 5px;color:#3B2A1F}
.health-card p{margin:0;color:#5A4030;line-height:1.5}
.health-stat-label{font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:#95701F;font-weight:700}
.health-stat-value{display:block;margin-top:6px;color:#3B2A1F;font-size:28px;font-weight:800}
.health-status{
    display:inline-flex;align-items:center;gap:7px;margin-top:10px;
    padding:7px 10px;border-radius:999px;font-size:12px;font-weight:800
}
.health-status.healthy{background:#EDF7EE;color:#397448}
.health-status.warning{background:#FFF5DC;color:#8A6418}
.health-status.critical{background:#FDECEA;color:#9A3F38}
.health-groups{display:grid;gap:16px}
.health-group{overflow:hidden}
.health-group-head{
    padding:16px 18px;background:#FFF9ED;border-bottom:1px solid #F0DFA5;
    display:flex;align-items:center;justify-content:space-between;gap:12px
}
.health-group-head h2{margin:0;color:#3B2A1F;font-size:17px}
.health-list{display:grid}
.health-row{
    display:grid;grid-template-columns:36px minmax(180px,.8fr) minmax(0,1.6fr);
    gap:12px;align-items:center;padding:14px 18px;border-bottom:1px solid #F6E8C8
}
.health-row:last-child{border-bottom:0}
.health-icon{
    width:30px;height:30px;border-radius:50%;display:grid;place-items:center;
    font-weight:900
}
.health-icon.ok{background:#EDF7EE;color:#397448}
.health-icon.fail{background:#FDECEA;color:#9A3F38}
.health-name{font-weight:700;color:#3B2A1F}
.health-details{color:#756B61;font-size:13px;line-height:1.5;overflow-wrap:anywhere}
.health-note{
    margin-top:16px;padding:14px 16px;border:1px solid #F0DFA5;border-radius:14px;
    background:#FFF9ED;color:#5A4030;font-size:13px;line-height:1.55
}
@media(max-width:900px){
    .health-summary{grid-template-columns:1fr 1fr}
    .health-summary .health-card:first-child{grid-column:1/-1}
}
@media(max-width:600px){
    .health-summary{grid-template-columns:1fr}
    .health-summary .health-card:first-child{grid-column:auto}
    .health-main{align-items:flex-start}
    .health-row{grid-template-columns:34px 1fr}
    .health-details{grid-column:2}
}
</style>
</head>

<body class="admin-dashboard-mobile">
<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">

<header class="topbar">
    <div>
        <div class="eyebrow">System Management</div>
        <h1>Health Check</h1>
        <p class="muted">Review the current condition of important Smart Parish components.</p>
    </div>

    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <a class="btn light" href="health-check.php">↻ Run checks again</a>
        <a class="btn light" href="dashboard.php">← Dashboard</a>
    </div>
</header>

<section class="health-summary">

    <div class="health-card">
        <div class="health-main">
            <div class="health-score"><?= $percent ?>%</div>
            <div>
                <div class="eyebrow">Overall system status</div>
                <h2><?= htmlspecialchars($overallLabel, ENT_QUOTES, 'UTF-8') ?></h2>
                <p><?= htmlspecialchars($overallText, ENT_QUOTES, 'UTF-8') ?></p>
                <span class="health-status <?= $overallClass ?>">
                    <?= $failed === 0 ? '✓' : '!' ?>
                    <?= htmlspecialchars($overallLabel, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        </div>
    </div>

    <div class="health-card">
        <span class="health-stat-label">Checks</span>
        <span class="health-stat-value"><?= $total ?></span>
    </div>

    <div class="health-card">
        <span class="health-stat-label">Passed</span>
        <span class="health-stat-value"><?= $passed ?></span>
    </div>

    <div class="health-card">
        <span class="health-stat-label">Attention</span>
        <span class="health-stat-value"><?= $failed ?></span>
    </div>

</section>

<div class="health-groups">
<?php foreach ($groups as $groupName => $items): ?>
    <?php $groupPassed = count(array_filter($items, fn(array $item): bool => $item['ok'])); ?>

    <section class="health-group">
        <div class="health-group-head">
            <h2><?= htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8') ?></h2>
            <span class="muted"><?= $groupPassed ?>/<?= count($items) ?> passed</span>
        </div>

        <div class="health-list">
            <?php foreach ($items as $item): ?>
                <div class="health-row">
                    <span class="health-icon <?= $item['ok'] ? 'ok' : 'fail' ?>">
                        <?= $item['ok'] ? '✓' : '!' ?>
                    </span>

                    <div class="health-name">
                        <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                    </div>

                    <div class="health-details">
                        <?= htmlspecialchars($item['details'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>
</div>

<div class="health-note">
    <strong>Note:</strong>
    Health Check is diagnostic only. It does not modify parishioner records,
    appointments, certificates, payments, or system settings. A failed check
    means that component should be reviewed; it does not automatically mean
    the entire Smart Parish system is unavailable.
</div>

</main>
</div>

<script src="../assets/js/script.js"></script>
</body>
</html>
