<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$resetId = (int)($_SESSION['password_reset_id'] ?? 0);
$userId = (int)($_SESSION['password_reset_user_id'] ?? 0);
$email = (string)($_SESSION['password_reset_email'] ?? '');

if ($resetId <= 0 || $userId <= 0 || $email === '') {
    redirect('forgot-password.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $code = preg_replace('/\D+/', '', (string)($_POST['code'] ?? ''));

    if (strlen($code) !== 6) {
        $error = 'Enter the 6-digit verification code.';
    } else {
        $stmt = $pdo->prepare(
            "SELECT *
             FROM password_reset_codes
             WHERE id = ?
               AND user_id = ?
               AND used_at IS NULL
             LIMIT 1"
        );
        $stmt->execute([$resetId, $userId]);
        $reset = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$reset || strtotime((string)$reset['expires_at']) < time()) {
            $error = 'This verification code has expired. Please request a new one.';
        } elseif ((int)$reset['attempts'] >= 5) {
            $error = 'Too many incorrect attempts. Please request a new verification code.';
        } elseif (!password_verify($code, (string)$reset['code_hash'])) {
            $pdo->prepare(
                "UPDATE password_reset_codes SET attempts = attempts + 1 WHERE id = ?"
            )->execute([$resetId]);

            $error = 'The verification code is incorrect.';
        } else {
            $_SESSION['password_reset_verified'] = true;
            redirect('reset-password.php');
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Verify Code | Smart Parish</title>
<link rel="stylesheet" href="../assets/css/style.css">
<link rel="stylesheet" href="../assets/css/auth.css">
<style>
.code-input{text-align:center!important;font-size:25px!important;font-weight:800;letter-spacing:.35em!important}
</style>
</head>
<body class="login-page lp-auth">
<main class="auth-shell auth-shell-login">
    <aside class="auth-art" aria-hidden="true">
        <a class="auth-brand" href="../index.php"><span class="lp-emblem"></span><span>Smart Parish</span></a>
        <div class="auth-halo"><i class="gold"></i><i class="wood"></i></div>
    </aside>
    <section class="auth-panel">
        <header class="auth-head">
            <div class="eyebrow">Security verification</div>
            <h1>Check your email</h1>
            <p class="muted">Enter the 6-digit code sent to <?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>. It expires in 10 minutes.</p>
        </header>

        <?php if ($error): ?><div class="notice error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

        <form method="post" class="form-grid single">
            <?= csrf_field() ?>
            <label class="field">
                <span>Verification code</span>
                <input class="code-input" type="text" name="code" maxlength="6" inputmode="numeric"
                       autocomplete="one-time-code" pattern="[0-9]{6}" required
                       oninput="this.value=this.value.replace(/\D/g,'').slice(0,6)">
            </label>
            <button class="btn" type="submit">Verify code</button>
        </form>

        <div class="back-home"><a href="forgot-password.php">&larr; Request a new code</a></div>
    </section>
</main>
</body>
</html>
