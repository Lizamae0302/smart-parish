<?php
declare(strict_types=1);

/* Real (local) time for file names, "Created" column and dump headers */
date_default_timezone_set('Asia/Manila');
@set_time_limit(0);
@ini_set('memory_limit', '512M');
ignore_user_abort(true);

require '../config/db.php';
require '../config/auth.php';
require_role('admin', 'login.php');

/* Make MySQL TIMESTAMP columns display in Manila time (UTC+8) for this page */
try {
    $pdo->exec("SET time_zone = '+08:00'");
} catch (Throwable $ignored) {}

$u = current_user();
$root = dirname(__DIR__);
$backupDir = $root . '/storage/backups';
$maxUploadBytes = 25 * 1024 * 1024;

if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0775, true);
}

function br_e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function br_redirect(string $url = 'backup-recovery.php'): never {
    header('Location: ' . $url);
    exit;
}

function br_flash_set(string $type, string $message): void {
    $_SESSION['backup_recovery_flash'] = ['type' => $type, 'message' => $message];
}

function br_flash_get(): ?array {
    $flash = $_SESSION['backup_recovery_flash'] ?? null;
    unset($_SESSION['backup_recovery_flash']);
    return is_array($flash) ? $flash : null;
}

function br_safe_backup_name(string $name): bool {
    return (bool)preg_match('/^smart_parish_backup_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}\.sql$/', $name);
}

function br_sql_value(PDO $pdo, mixed $value): string {
    if ($value === null) return 'NULL';
    if (is_int($value) || is_float($value)) return (string)$value;
    return $pdo->quote((string)$value);
}

function br_create_backup(PDO $pdo, string $backupDir): array {
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true)) {
        throw new RuntimeException('Backup directory could not be created.');
    }
    if (!is_writable($backupDir)) {
        throw new RuntimeException('Backup directory is not writable.');
    }

    $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($dbName === '') throw new RuntimeException('No database is selected.');

    /* Read TIMESTAMP values in UTC, matching the SET time_zone line written in the file */
    $origTz = (string)$pdo->query('SELECT @@session.time_zone')->fetchColumn();
    $pdo->exec("SET time_zone = '+00:00'");

    try {
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        $filename = 'smart_parish_backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
        $path = $backupDir . '/' . $filename;

        $fh = fopen($path, 'wb');
        if (!$fh) throw new RuntimeException('Could not create the backup file.');

        $write = static function ($fh, string $text): void {
            if (fwrite($fh, $text) === false) throw new RuntimeException('Could not write the backup file.');
        };

        try {
            $write($fh, "-- Smart Parish database backup\n");
            $write($fh, "-- Database: `" . str_replace('`', '``', $dbName) . "`\n");
            $write($fh, "-- Generated: " . date('Y-m-d H:i:s') . " (Asia/Manila)\n");
            $write($fh, "-- TIMESTAMP values below are stored in UTC\n\n");
            $write($fh, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
            $write($fh, "SET time_zone = \"+00:00\";\n");
            $write($fh, "SET FOREIGN_KEY_CHECKS=0;\n");
            $write($fh, "SET NAMES utf8mb4;\n\n");

            foreach ($tables as $row) {
                $table = (string)$row[0];
                $quotedTable = '`' . str_replace('`', '``', $table) . '`';

                $createRow = $pdo->query("SHOW CREATE TABLE {$quotedTable}")->fetch(PDO::FETCH_NUM);
                if (!$createRow || empty($createRow[1])) continue;

                $write($fh, "-- --------------------------------------------------------\n");
                $write($fh, "-- Table structure for table {$quotedTable}\n\n");
                $write($fh, "DROP TABLE IF EXISTS {$quotedTable};\n");
                $write($fh, $createRow[1] . ";\n\n");

                $stmt = $pdo->query("SELECT * FROM {$quotedTable}");
                $columnCount = $stmt->columnCount();

                while ($data = $stmt->fetch(PDO::FETCH_NUM)) {
                    $values = [];
                    for ($i = 0; $i < $columnCount; $i++) {
                        $values[] = br_sql_value($pdo, $data[$i]);
                    }
                    $write(
                        $fh,
                        "INSERT INTO {$quotedTable} VALUES (" . implode(',', $values) . ");\n"
                    );
                }
                $write($fh, "\n");
            }

            $write($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
            fclose($fh);
        } catch (Throwable $e) {
            fclose($fh);
            @unlink($path);
            throw $e;
        }

        return ['name' => $filename, 'path' => $path];
    } finally {
        $pdo->exec('SET time_zone = ' . $pdo->quote($origTz));
    }
}

function br_split_sql(string $sql): array {
    $statements = [];
    $buffer = '';
    $length = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $escape = false;
    $lineComment = false;
    $blockComment = false;

    for ($i = 0; $i < $length; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';

        if ($lineComment) {
            if ($ch === "\n") {
                $lineComment = false;
                $buffer .= $ch;
            }
            continue;
        }

        if ($blockComment) {
            if ($ch === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) {
                $lineComment = true;
                $i++;
                continue;
            }
            if ($ch === '#') {
                $lineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $blockComment = true;
                $i++;
                continue;
            }
        }

        if ($escape) {
            $buffer .= $ch;
            $escape = false;
            continue;
        }

        if (($inSingle || $inDouble) && $ch === '\\') {
            $buffer .= $ch;
            $escape = true;
            continue;
        }

        if (!$inDouble && !$inBacktick && $ch === "'") $inSingle = !$inSingle;
        elseif (!$inSingle && !$inBacktick && $ch === '"') $inDouble = !$inDouble;
        elseif (!$inSingle && !$inDouble && $ch === '`') $inBacktick = !$inBacktick;

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $statement = trim($buffer);
            if ($statement !== '') $statements[] = $statement;
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $last = trim($buffer);
    if ($last !== '') $statements[] = $last;
    return $statements;
}

function br_upload_error(int $code): string {
    return match ($code) {
        UPLOAD_ERR_INI_SIZE   => 'The file is larger than upload_max_filesize (' . ini_get('upload_max_filesize') . ') in php.ini.',
        UPLOAD_ERR_FORM_SIZE  => 'The file is larger than the form allows.',
        UPLOAD_ERR_PARTIAL    => 'The file was only partially uploaded. Try again.',
        UPLOAD_ERR_NO_FILE    => 'No file was selected.',
        UPLOAD_ERR_NO_TMP_DIR => 'PHP has no temporary folder for uploads (upload_tmp_dir).',
        UPLOAD_ERR_CANT_WRITE => 'PHP could not write the uploaded file to disk.',
        default               => 'Upload failed (error code ' . $code . ').',
    };
}

function br_restore_sql(PDO $pdo, string $sql): array {
    if (stripos($sql, 'CREATE TABLE') === false && stripos($sql, 'INSERT INTO') === false) {
        throw new RuntimeException('The selected file does not look like a database SQL backup.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $statements = br_split_sql($sql);
    if (!$statements) throw new RuntimeException('No executable SQL statements were found.');

    $origTz = (string)$pdo->query('SELECT @@session.time_zone')->fetchColumn();
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec("SET time_zone = '+00:00'"); /* backups store TIMESTAMP values in UTC */
    $executed = 0;
    $errors = [];

    try {
        foreach ($statements as $statement) {
            $trim = ltrim($statement);
            if ($trim === '') continue;

            /* Skip statements that must not run from the web restore */
            if (preg_match('/^(CREATE\s+DATABASE|DROP\s+DATABASE|USE\s|START\s+TRANSACTION|COMMIT|BEGIN)/i', $trim)) {
                continue;
            }

            try {
                /* phpMyAdmin dumps have no DROP TABLE, so drop the table before re-creating it */
                if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(`(?:[^`]|``)+`)/i', $trim, $m)) {
                    $pdo->exec('DROP TABLE IF EXISTS ' . $m[1]);
                }
                $pdo->exec($statement);
                $executed++;
            } catch (Throwable $e) {
                $errors[] = $e->getMessage() . ' [' . mb_substr(preg_replace('/\s+/', ' ', $statement), 0, 120) . ']';
                if (count($errors) >= 25) break;
            }
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $pdo->exec('SET time_zone = ' . $pdo->quote($origTz));
    }

    return ['executed' => $executed, 'errors' => $errors];
}

/* DOWNLOAD */
if (isset($_GET['download'])) {
    $name = basename((string)$_GET['download']);
    if (!br_safe_backup_name($name)) {
        http_response_code(400);
        exit('Invalid backup file.');
    }

    $path = $backupDir . '/' . $name;
    if (!is_file($path)) {
        http_response_code(404);
        exit('Backup file not found.');
    }

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . (string)filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

/* POST ACTIONS */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    /* When the upload is bigger than post_max_size, PHP throws away $_POST and $_FILES completely */
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        br_flash_set(
            'error',
            'The file is larger than this server allows (post_max_size = ' . ini_get('post_max_size') .
            ', upload_max_filesize = ' . ini_get('upload_max_filesize') .
            '). Increase both in php.ini and restart Apache.'
        );
        br_redirect();
    }

    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_backup') {
        try {
            $created = br_create_backup($pdo, $backupDir);
            try {
                if (function_exists('log_activity')) {
                    log_activity($pdo, $u['id'], 'Created database backup', $created['name']);
                }
            } catch (Throwable $ignored) {}
            br_flash_set('success', 'Database backup created successfully.');
        } catch (Throwable $e) {
            error_log('Backup creation failed: ' . $e->getMessage());
            br_flash_set('error', 'Backup could not be created: ' . $e->getMessage());
        }
        br_redirect();
    }

    if ($action === 'delete_backup') {
        $name = basename((string)($_POST['backup_name'] ?? ''));
        if (!br_safe_backup_name($name)) {
            br_flash_set('error', 'Invalid backup file.');
            br_redirect();
        }

        $path = $backupDir . '/' . $name;
        if (is_file($path) && @unlink($path)) {
            try {
                if (function_exists('log_activity')) {
                    log_activity($pdo, $u['id'], 'Deleted database backup', $name);
                }
            } catch (Throwable $ignored) {}
            br_flash_set('success', 'Backup file deleted.');
        } else {
            br_flash_set('error', 'Backup file could not be deleted.');
        }
        br_redirect();
    }

    if ($action === 'restore_backup') {
        /* the input is shown in capitals by CSS, but the typed value may be lowercase */
        $confirm = strtoupper(trim((string)($_POST['restore_confirmation'] ?? '')));
        if ($confirm !== 'RESTORE') {
            br_flash_set('error', 'Type RESTORE exactly to confirm database recovery.');
            br_redirect();
        }

        if (!isset($_FILES['restore_file']) || !is_array($_FILES['restore_file'])) {
            br_flash_set('error', 'Select an SQL backup file.');
            br_redirect();
        }

        $file = $_FILES['restore_file'];
        $uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            br_flash_set('error', br_upload_error($uploadError));
            br_redirect();
        }

        if ((int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > $maxUploadBytes) {
            br_flash_set('error', 'Backup file must be between 1 byte and 25 MB.');
            br_redirect();
        }

        $originalName = (string)($file['name'] ?? '');
        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'sql') {
            br_flash_set('error', 'Only .sql backup files can be restored.');
            br_redirect();
        }

        $tmp = (string)($file['tmp_name'] ?? '');
        $sql = is_uploaded_file($tmp) ? file_get_contents($tmp) : false;
        if ($sql === false) {
            br_flash_set('error', 'The uploaded SQL file could not be read.');
            br_redirect();
        }

        try {
            /* Safety backup before restore */
            $before = br_create_backup($pdo, $backupDir);

            $result = br_restore_sql($pdo, $sql);

            /* Logging must never turn a successful restore into an error */
            try {
                if (function_exists('log_activity')) {
                    log_activity(
                        $pdo,
                        $u['id'],
                        'Restored database backup',
                        $originalName . ' — safety backup: ' . $before['name']
                    );
                }
            } catch (Throwable $ignored) {}

            if ($result['errors']) {
                @file_put_contents(
                    $backupDir . '/restore-errors.log',
                    date('c') . ' ' . $originalName . "\n" . implode("\n", $result['errors']) . "\n\n",
                    FILE_APPEND
                );
                br_flash_set(
                    'error',
                    'Restore finished with ' . count($result['errors']) . ' error(s) (' .
                    $result['executed'] . ' statements succeeded). First errors: ' .
                    implode(' || ', array_slice($result['errors'], 0, 3)) .
                    ' — safety backup: ' . $before['name']
                );
            } else {
                br_flash_set(
                    'success',
                    'Database restore completed. A safety backup was created first. ' .
                    $result['executed'] . ' SQL statement(s) were processed.'
                );
            }
        } catch (Throwable $e) {
            error_log('Database restore failed: ' . $e->getMessage());
            br_flash_set('error', 'Restore stopped: ' . $e->getMessage());
        }

        br_redirect();
    }
}

$flash = br_flash_get();
$databaseName = '';
$tableCount = 0;
try {
    $databaseName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $tableCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type='BASE TABLE'"
    )->fetchColumn();
} catch (Throwable $ignored) {}

$backups = [];
if (is_dir($backupDir)) {
    foreach (glob($backupDir . '/smart_parish_backup_*.sql') ?: [] as $file) {
        $name = basename($file);
        if (!br_safe_backup_name($name)) continue;
        $backups[] = [
            'name' => $name,
            'size' => filesize($file) ?: 0,
            'modified' => filemtime($file) ?: 0,
        ];
    }
}
usort($backups, fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);

function br_format_bytes(int $bytes): string {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Backup & Recovery</title>
<link rel="stylesheet" href="../assets/css/style.css">
<style>
.br-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:18px}
.br-card{background:#FFFEFA;border:1px solid #E7CF82;border-radius:18px;padding:20px;box-shadow:0 8px 28px rgba(59,42,31,.06)}
.br-card h2{margin:3px 0 8px;color:#3B2A1F}.br-card p{margin:0;color:#5A4030;line-height:1.6}
.br-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-top:18px}
.br-stat{padding:14px;border:1px solid #F0DFA5;border-radius:14px;background:#FFF9ED}
.br-stat span{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:#95701F;font-weight:800}
.br-stat strong{display:block;margin-top:5px;color:#3B2A1F;font-size:18px}
.br-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
.br-warning{margin-top:15px;padding:13px 15px;border:1px solid #E7CF82;border-radius:13px;background:#FFF9ED;color:#5A4030;font-size:13px;line-height:1.55}
.br-danger{border-color:#E8C8C3;background:#FFF7F5;color:#8A4A44}
.br-upload{margin-top:15px}.br-upload input[type=file]{width:100%}
.br-confirm{margin-top:12px}.br-confirm input{text-transform:uppercase}
.br-table-wrap{overflow:auto}.br-table{width:100%;border-collapse:collapse}
.br-table th,.br-table td{padding:13px 12px;border-bottom:1px solid #F0DFA5;text-align:left;white-space:nowrap}
.br-table th{color:#755719;font-size:12px;text-transform:uppercase;letter-spacing:.05em}
.br-table td{color:#3B2A1F}.br-file{font-weight:700}
.br-row-actions{display:flex;gap:7px;align-items:center}.br-row-actions form{margin:0}
.br-empty{padding:24px;text-align:center;color:#756B61}
.br-notice{margin-bottom:16px}
.br-delete{border-color:#E8C8C3!important;background:#FFF7F5!important;color:#A13C34!important}
@media(max-width:850px){.br-grid{grid-template-columns:1fr}.br-stats{grid-template-columns:1fr}}
</style>
</head>
<body class="admin-dashboard-mobile">
<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">

<header class="topbar">
    <div>
        <div class="eyebrow">System Management</div>
        <h1>Backup & Recovery</h1>
        <p class="muted">Create database backups and restore Smart Parish when recovery is necessary.</p>
    </div>
    <a class="btn light" href="dashboard.php">← Dashboard</a>
</header>

<?php if ($flash): ?>
    <div class="notice <?= br_e($flash['type']) ?> br-notice">
        <?= br_e($flash['message']) ?>
    </div>
<?php endif; ?>

<section class="br-grid">

    <div class="br-card">
        <div class="eyebrow">Database backup</div>
        <h2>Create a new backup</h2>
        <p>
            Creates an SQL copy of the current database and stores it inside
            <strong>storage/backups</strong>.
        </p>

        <div class="br-stats">
            <div class="br-stat">
                <span>Database</span>
                <strong><?= br_e($databaseName ?: 'Unknown') ?></strong>
            </div>
            <div class="br-stat">
                <span>Tables</span>
                <strong><?= $tableCount ?></strong>
            </div>
            <div class="br-stat">
                <span>Saved backups</span>
                <strong><?= count($backups) ?></strong>
            </div>
        </div>

        <form method="post" class="br-actions">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_backup">
            <button type="submit" class="btn">Create database backup</button>
        </form>

        <div class="br-warning">
            Backups may contain personal information, appointment records,
            certificate data, payment information, and account data. Keep
            downloaded backup files private and secure.
        </div>
    </div>

    <div class="br-card">
        <div class="eyebrow">Recovery</div>
        <h2>Restore an SQL backup</h2>
        <p>
            Recovery can replace existing database structures and records.
            Smart Parish automatically creates a safety backup immediately
            before attempting the restore. Only tables contained in the
            selected file are replaced.
        </p>

        <form method="post" enctype="multipart/form-data" id="restoreForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore_backup">

            <label class="field br-upload">
                <span>SQL backup file *</span>
                <input type="file" name="restore_file" accept=".sql,text/sql" required>
            </label>

            <label class="field br-confirm">
                <span>Type <strong>RESTORE</strong> to confirm *</span>
                <input
                    type="text"
                    name="restore_confirmation"
                    id="restoreConfirmation"
                    autocomplete="off"
                    placeholder="RESTORE"
                    required
                >
            </label>

            <div class="br-warning br-danger">
                <strong>Important:</strong>
                only restore a trusted Smart Parish SQL backup. Do not close
                the page while the recovery process is running.
            </div>

            <div class="br-actions">
                <button type="submit" class="btn" id="restoreButton">
                    Restore database
                </button>
            </div>
        </form>
    </div>

</section>

<section class="br-card">
    <div class="eyebrow">Backup history</div>
    <h2>Saved database backups</h2>

    <div class="br-table-wrap">
        <?php if (!$backups): ?>
            <div class="br-empty">
                No locally generated backups yet.
            </div>
        <?php else: ?>
            <table class="br-table">
                <thead>
                    <tr>
                        <th>Backup file</th>
                        <th>Created</th>
                        <th>Size</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td class="br-file"><?= br_e($backup['name']) ?></td>
                        <td><?= br_e(date('M j, Y g:i A', $backup['modified'])) ?></td>
                        <td><?= br_e(br_format_bytes((int)$backup['size'])) ?></td>
                        <td>
                            <div class="br-row-actions">
                                <a
                                    class="btn light small"
                                    href="backup-recovery.php?download=<?= rawurlencode($backup['name']) ?>"
                                >
                                    Download
                                </a>

                                <form
                                    method="post"
                                    onsubmit="return confirm('Delete this backup file? This does not delete the live database.');"
                                >
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_backup">
                                    <input type="hidden" name="backup_name" value="<?= br_e($backup['name']) ?>">
                                    <button type="submit" class="btn light small br-delete">
                                        Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>

<div class="br-warning" style="margin-bottom:20px">
    <strong>Recovery recommendation:</strong>
    create a fresh backup before major database changes or migrations.
    Restoring should normally be used only when a known-good backup is needed
    after accidental deletion, corruption, or a failed database change.
</div>

</main>
</div>

<script src="../assets/js/script.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('restoreForm');
    const confirmation = document.getElementById('restoreConfirmation');
    const button = document.getElementById('restoreButton');

    form.addEventListener('submit', function (event) {
        if (confirmation.value.trim().toUpperCase() !== 'RESTORE') {
            event.preventDefault();
            alert('Type RESTORE exactly before continuing.');
            confirmation.focus();
            return;
        }

        if (!confirm(
            'Restore this SQL backup? Smart Parish will create a safety backup first, then apply the selected SQL file.'
        )) {
            event.preventDefault();
            return;
        }

        button.disabled = true;
        button.textContent = 'Restoring...';
    });
});
</script>
</body>
</html>