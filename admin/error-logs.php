<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';
require_role('admin', 'login.php');

$root = dirname(__DIR__);
$page = basename($_SERVER['PHP_SELF']);

/*
|--------------------------------------------------------------------------
| Smart Parish Error Logs
|--------------------------------------------------------------------------
| This page is READ-ONLY. It never changes or clears PHP/Apache logs.
| It checks common XAMPP/PHP log locations and safely displays the latest
| lines from the first readable log file it finds.
|--------------------------------------------------------------------------
*/

function el_e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function el_format_bytes(int $bytes): string {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}

function el_tail(string $file, int $maxLines = 300, int $maxBytes = 524288): array {
    if (!is_file($file) || !is_readable($file)) return [];

    $size = filesize($file);
    if ($size === false || $size <= 0) return [];

    $readBytes = min($size, $maxBytes);
    $fh = fopen($file, 'rb');
    if (!$fh) return [];

    if ($size > $readBytes) {
        fseek($fh, -$readBytes, SEEK_END);
    }

    $data = stream_get_contents($fh);
    fclose($fh);

    if ($data === false || $data === '') return [];

    $data = str_replace(["\r\n", "\r"], "\n", $data);
    $lines = explode("\n", $data);

    if ($size > $readBytes && count($lines) > 1) {
        array_shift($lines);
    }

    $lines = array_values(array_filter($lines, static fn($line) => trim((string)$line) !== ''));

    if (count($lines) > $maxLines) {
        $lines = array_slice($lines, -$maxLines);
    }

    return $lines;
}

function el_level(string $line): string {
    $lower = strtolower($line);

    if (
        str_contains($lower, 'fatal error') ||
        str_contains($lower, 'uncaught') ||
        str_contains($lower, 'parse error')
    ) return 'critical';

    if (
        str_contains($lower, 'warning') ||
        str_contains($lower, 'deprecated') ||
        str_contains($lower, 'notice')
    ) return 'warning';

    if (
        str_contains($lower, 'error') ||
        str_contains($lower, 'exception')
    ) return 'error';

    return 'info';
}

/* Find possible PHP / Apache error logs without exposing configuration secrets. */
$iniErrorLog = trim((string)ini_get('error_log'));
$candidates = [];

if ($iniErrorLog !== '' && strtolower($iniErrorLog) !== 'syslog') {
    $candidates[] = $iniErrorLog;
}

/* XAMPP / common local locations */
$candidates[] = 'C:/xampp/apache/logs/error.log';
$candidates[] = 'C:/xampp/php/logs/php_error_log';
$candidates[] = 'C:/xampp/php/php_error_log';

/* Project-local optional log locations */
$candidates[] = $root . '/storage/logs/error.log';
$candidates[] = $root . '/logs/error.log';

$candidates = array_values(array_unique($candidates));

$availableLogs = [];
foreach ($candidates as $candidate) {
    if (is_file($candidate) && is_readable($candidate)) {
        $availableLogs[] = $candidate;
    }
}

$selectedLog = $availableLogs[0] ?? null;
$lines = $selectedLog ? el_tail($selectedLog) : [];

/* Optional search/filter */
$search = trim((string)($_GET['q'] ?? ''));
$levelFilter = strtolower(trim((string)($_GET['level'] ?? 'all')));
$allowedLevels = ['all', 'critical', 'error', 'warning', 'info'];
if (!in_array($levelFilter, $allowedLevels, true)) {
    $levelFilter = 'all';
}

$entries = [];
$counts = [
    'critical' => 0,
    'error' => 0,
    'warning' => 0,
    'info' => 0,
];

foreach ($lines as $index => $line) {
    $level = el_level((string)$line);
    $counts[$level]++;

    if ($levelFilter !== 'all' && $level !== $levelFilter) continue;
    if ($search !== '' && stripos((string)$line, $search) === false) continue;

    $entries[] = [
        'number' => $index + 1,
        'level' => $level,
        'text' => (string)$line,
    ];
}

$logSize = ($selectedLog && is_file($selectedLog)) ? (int)(filesize($selectedLog) ?: 0) : 0;
$logModified = ($selectedLog && is_file($selectedLog)) ? (int)(filemtime($selectedLog) ?: 0) : 0;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Error Logs</title>
<link rel="stylesheet" href="../assets/css/style.css">

<style>
.el-summary{
    display:grid;
    grid-template-columns:repeat(4,minmax(130px,1fr));
    gap:12px;
    margin-bottom:16px
}
.el-stat,.el-card{
    background:#FFFEFA;
    border:1px solid #E7CF82;
    border-radius:17px;
    box-shadow:0 8px 26px rgba(59,42,31,.055)
}
.el-stat{padding:16px}
.el-stat span{
    display:block;
    color:#95701F;
    text-transform:uppercase;
    letter-spacing:.07em;
    font-size:11px;
    font-weight:800
}
.el-stat strong{
    display:block;
    margin-top:6px;
    color:#3B2A1F;
    font-size:25px
}
.el-card{padding:18px;margin-bottom:16px}
.el-card h2{margin:2px 0 6px;color:#3B2A1F}
.el-card p{margin:0;color:#5A4030;line-height:1.55}
.el-source{
    display:grid;
    grid-template-columns:1fr auto;
    gap:14px;
    align-items:center
}
.el-path{
    margin-top:10px;
    padding:10px 12px;
    background:#FFF9ED;
    border:1px solid #F0DFA5;
    border-radius:11px;
    color:#594217;
    font-family:ui-monospace,SFMono-Regular,Consolas,monospace;
    font-size:12px;
    overflow-wrap:anywhere
}
.el-meta{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.el-chip{
    display:inline-flex;
    padding:6px 9px;
    border-radius:999px;
    background:#F6E8C8;
    color:#755719;
    font-size:11px;
    font-weight:800
}
.el-filter{
    display:grid;
    grid-template-columns:minmax(220px,1fr) 180px auto auto;
    gap:9px;
    align-items:end
}
.el-filter label span{
    display:block;
    margin-bottom:6px;
    color:#5A4030;
    font-size:12px;
    font-weight:700
}
.el-filter input,.el-filter select{
    width:100%;
    min-height:42px;
    box-sizing:border-box;
    border:1px solid #DFC56F;
    border-radius:11px;
    background:#FFFEFA;
    color:#3B2A1F;
    padding:9px 11px
}
.el-log{
    border:1px solid #E7CF82;
    border-radius:15px;
    overflow:hidden;
    background:#FFFEFA
}
.el-log-head{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
    padding:14px 16px;
    background:#FFF9ED;
    border-bottom:1px solid #F0DFA5
}
.el-log-head h2{margin:0;color:#3B2A1F;font-size:17px}
.el-list{
    max-height:620px;
    overflow:auto
}
.el-row{
    display:grid;
    grid-template-columns:72px minmax(0,1fr);
    border-bottom:1px solid #F6E8C8
}
.el-row:last-child{border-bottom:0}
.el-level{
    padding:12px 8px;
    display:flex;
    align-items:flex-start;
    justify-content:center
}
.el-badge{
    display:inline-flex;
    justify-content:center;
    min-width:52px;
    padding:5px 7px;
    border-radius:999px;
    font-size:9px;
    font-weight:900;
    text-transform:uppercase
}
.el-badge.critical,.el-badge.error{background:#FDECEA;color:#9A3F38}
.el-badge.warning{background:#FFF5DC;color:#8A6418}
.el-badge.info{background:#EEF3F4;color:#53666A}
.el-message{
    padding:12px 14px 12px 0;
    white-space:pre-wrap;
    overflow-wrap:anywhere;
    color:#4D4036;
    font:12px/1.55 ui-monospace,SFMono-Regular,Consolas,monospace
}
.el-empty{
    padding:35px 18px;
    text-align:center;
    color:#756B61
}
.el-note{
    margin-top:14px;
    padding:13px 15px;
    border:1px solid #F0DFA5;
    border-radius:13px;
    background:#FFF9ED;
    color:#5A4030;
    font-size:13px;
    line-height:1.55
}
@media(max-width:850px){
    .el-summary{grid-template-columns:1fr 1fr}
    .el-filter{grid-template-columns:1fr}
    .el-source{grid-template-columns:1fr}
}
@media(max-width:520px){
    .el-summary{grid-template-columns:1fr}
    .el-row{grid-template-columns:1fr}
    .el-level{justify-content:flex-start;padding-bottom:3px}
    .el-message{padding:5px 12px 12px}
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
        <h1>Error Logs</h1>
        <p class="muted">Review recent PHP and server errors without changing the log files.</p>
    </div>

    <div style="display:flex;gap:9px;flex-wrap:wrap">
        <a class="btn light" href="error-logs.php">↻ Refresh</a>
        <a class="btn light" href="health-check.php">Health Check</a>
    </div>
</header>

<section class="el-summary">
    <div class="el-stat">
        <span>Critical</span>
        <strong><?= $counts['critical'] ?></strong>
    </div>
    <div class="el-stat">
        <span>Errors</span>
        <strong><?= $counts['error'] ?></strong>
    </div>
    <div class="el-stat">
        <span>Warnings</span>
        <strong><?= $counts['warning'] ?></strong>
    </div>
    <div class="el-stat">
        <span>Other entries</span>
        <strong><?= $counts['info'] ?></strong>
    </div>
</section>

<section class="el-card">
    <div class="el-source">
        <div>
            <div class="eyebrow">Current source</div>
            <h2><?= $selectedLog ? 'Server error log detected' : 'No readable error log detected' ?></h2>

            <?php if ($selectedLog): ?>
                <p>The latest readable log entries are shown below.</p>
                <div class="el-path"><?= el_e($selectedLog) ?></div>

                <div class="el-meta">
                    <span class="el-chip"><?= el_e(el_format_bytes($logSize)) ?></span>
                    <?php if ($logModified > 0): ?>
                        <span class="el-chip">Updated <?= el_e(date('M j, Y g:i A', $logModified)) ?></span>
                    <?php endif; ?>
                    <span class="el-chip"><?= count($lines) ?> recent line(s) loaded</span>
                </div>
            <?php else: ?>
                <p>
                    Smart Parish could not find a readable PHP/Apache error log in the
                    common XAMPP or project log locations.
                </p>
                <div class="el-note">
                    On a standard XAMPP installation, check
                    <strong>C:\xampp\apache\logs\error.log</strong>.
                    Your hosting provider may store PHP errors somewhere else.
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="el-card">
    <form method="get" class="el-filter">
        <label>
            <span>Search log</span>
            <input
                type="search"
                name="q"
                value="<?= el_e($search) ?>"
                placeholder="Search error text..."
            >
        </label>

        <label>
            <span>Level</span>
            <select name="level">
                <option value="all" <?= $levelFilter === 'all' ? 'selected' : '' ?>>All levels</option>
                <option value="critical" <?= $levelFilter === 'critical' ? 'selected' : '' ?>>Critical</option>
                <option value="error" <?= $levelFilter === 'error' ? 'selected' : '' ?>>Error</option>
                <option value="warning" <?= $levelFilter === 'warning' ? 'selected' : '' ?>>Warning</option>
                <option value="info" <?= $levelFilter === 'info' ? 'selected' : '' ?>>Other</option>
            </select>
        </label>

        <button type="submit" class="btn">Filter</button>
        <a href="error-logs.php" class="btn light">Clear</a>
    </form>
</section>

<section class="el-log">
    <div class="el-log-head">
        <h2>Recent log entries</h2>
        <span class="muted"><?= count($entries) ?> shown</span>
    </div>

    <div class="el-list">
        <?php if (!$selectedLog): ?>
            <div class="el-empty">
                No readable error log is currently available.
            </div>
        <?php elseif (!$entries): ?>
            <div class="el-empty">
                No log entries match the current filter.
            </div>
        <?php else: ?>
            <?php foreach (array_reverse($entries) as $entry): ?>
                <div class="el-row">
                    <div class="el-level">
                        <span class="el-badge <?= el_e($entry['level']) ?>">
                            <?= el_e($entry['level']) ?>
                        </span>
                    </div>

                    <div class="el-message"><?= el_e($entry['text']) ?></div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

<div class="el-note">
    <strong>Read-only page:</strong>
    this screen does not delete, clear, or edit the server error log.
    Error logs can contain technical paths and debugging information, so this
    page is restricted to authenticated administrators.
</div>

</main>
</div>

<script src="../assets/js/script.js"></script>
</body>
</html>
