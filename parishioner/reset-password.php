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
$verified = !empty($_SESSION['password_reset_verified']);

if ($resetId <= 0 || $userId <= 0 || !$verified) {
    redirect('forgot-password.php');
    exit;
}

$error = '';

$stmt = $pdo->prepare(
    "SELECT id, expires_at, used_at
     FROM password_reset_codes
     WHERE id = ? AND user_id = ?
     LIMIT 1"
);
$stmt->execute([$resetId, $userId]);
$reset = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$reset || !empty($reset['used_at']) || strtotime((string)$reset['expires_at']) < time()) {
    unset(
        $_SESSION['password_reset_id'],
        $_SESSION['password_reset_user_id'],
        $_SESSION['password_reset_email'],
        $_SESSION['password_reset_verified']
    );
    redirect('forgot-password.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    if (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif (!preg_match('/[A-Z]/', $password)) {
        $error = 'Password must contain at least one uppercase letter.';
    } elseif (!preg_match('/[^A-Za-z0-9]/', $password)) {
        $error = 'Password must contain at least one special character.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $pdo->beginTransaction();

            $hash = password_hash($password, PASSWORD_DEFAULT);

            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                ->execute([$hash, $userId]);

            $pdo->prepare(
                "UPDATE password_reset_codes SET used_at = NOW() WHERE id = ? AND user_id = ?"
            )->execute([$resetId, $userId]);

            if (function_exists('log_activity')) {
                log_activity($pdo, $userId, 'Parishioner password reset');
            }

            $pdo->commit();

            unset(
                $_SESSION['password_reset_id'],
                $_SESSION['password_reset_user_id'],
                $_SESSION['password_reset_email'],
                $_SESSION['password_reset_verified']
            );

            redirect('login.php?reset=success');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Reset password error: ' . $e->getMessage());
            $error = 'Unable to reset the password right now. Please try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>New Password | Smart Parish</title>
<link rel="stylesheet" href="../assets/css/style.css">
<link rel="stylesheet" href="../assets/css/auth.css">
<style>
.password-feedback{margin-top:7px;font-size:12px;color:#806F61}
.password-rules{display:flex;flex-wrap:wrap;gap:5px 12px}
.password-rule.valid{color:#52734D;font-weight:700}
.password-rule.valid::before{content:"✓ "}
.match-status.valid{color:#52734D;font-weight:700}
.match-status.invalid{color:#A34E45;font-weight:700}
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
            <div class="eyebrow">Create a new password</div>
            <h1>Reset password</h1>
            <p class="muted">Choose a strong password for your Smart Parish account.</p>
        </header>

        <?php if ($error): ?><div class="notice error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

        <form method="post" class="form-grid single">
            <?= csrf_field() ?>

            <label class="field">
                <span>New Password</span>
                <input id="newPassword" type="password" name="password" minlength="8" required
                       autocomplete="new-password" placeholder="8+ chars, uppercase & special">
                <div class="password-feedback password-rules">
                    <span class="password-rule" data-rule="length">8+ characters</span>
                    <span class="password-rule" data-rule="upper">1 uppercase</span>
                    <span class="password-rule" data-rule="special">1 special character</span>
                </div>
            </label>

            <label class="field">
                <span>Confirm Password</span>
                <input id="confirmPassword" type="password" name="confirm_password" minlength="8" required
                       autocomplete="new-password" placeholder="Repeat password">
                <div id="matchStatus" class="password-feedback match-status">Re-enter your password.</div>
            </label>

            <button class="btn" type="submit">Save new password</button>
        </form>
    </section>
</main>

<script src="../assets/js/password-eye.js?v=20261025-reset"></script>
<script>
(function(){
    const p = document.getElementById('newPassword');
    const c = document.getElementById('confirmPassword');
    const status = document.getElementById('matchStatus');
    const rules = {
        length: document.querySelector('[data-rule="length"]'),
        upper: document.querySelector('[data-rule="upper"]'),
        special: document.querySelector('[data-rule="special"]')
    };

    function update(){
        const state = {
            length: p.value.length >= 8,
            upper: /[A-Z]/.test(p.value),
            special: /[^A-Za-z0-9]/.test(p.value)
        };

        Object.keys(state).forEach(k => rules[k].classList.toggle('valid', state[k]));

        status.classList.remove('valid','invalid');
        if (!c.value) {
            status.textContent = 'Re-enter your password.';
        } else if (p.value === c.value) {
            status.textContent = '✓ Passwords match.';
            status.classList.add('valid');
        } else {
            status.textContent = 'Passwords do not match.';
            status.classList.add('invalid');
        }
    }

    p.addEventListener('input', update);
    c.addEventListener('input', update);
})();
</script>
</body>
</html>
