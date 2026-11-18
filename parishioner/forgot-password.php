<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/mailer.php';

$error = '';
$success = '';
$email = trim((string)($_POST['email'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        try {
            $stmt = $pdo->prepare(
                "SELECT id, full_name, email, status
                 FROM users
                 WHERE email = ?
                   AND role = 'parishioner'
                 LIMIT 1"
            );
            $stmt->execute([$email]);
            $account = $stmt->fetch(PDO::FETCH_ASSOC);

            /*
             * Neutral response prevents account/email enumeration.
             */
            if (!$account || strtolower((string)($account['status'] ?? '')) !== 'active') {
                $success = 'If that email belongs to an active parishioner account, a verification code has been sent.';
            } else {
                $userId = (int)$account['id'];

                // Allow one reset-code request per minute.
                $rate = $pdo->prepare(
                    "SELECT created_at
                     FROM password_reset_codes
                     WHERE user_id = ?
                     ORDER BY id DESC
                     LIMIT 1"
                );
                $rate->execute([$userId]);
                $last = $rate->fetchColumn();

                if ($last && strtotime((string)$last) > time() - 60) {
                    $error = 'Please wait one minute before requesting another verification code.';
                } else {
                    $code = (string)random_int(100000, 999999);
                    $codeHash = password_hash($code, PASSWORD_DEFAULT);
                    $expiresAt = date('Y-m-d H:i:s', time() + (10 * 60));

                    $pdo->beginTransaction();

                    $pdo->prepare(
                        "UPDATE password_reset_codes
                         SET used_at = NOW()
                         WHERE user_id = ?
                           AND used_at IS NULL"
                    )->execute([$userId]);

                    $insert = $pdo->prepare(
                        "INSERT INTO password_reset_codes
                            (user_id, code_hash, expires_at, attempts, created_at)
                         VALUES (?, ?, ?, 0, NOW())"
                    );
                    $insert->execute([$userId, $codeHash, $expiresAt]);

                    $resetId = (int)$pdo->lastInsertId();

                    $pdo->commit();

                    $message =
                        "We received a request to reset your Smart Parish password.\n\n" .
                        "Your verification code is: {$code}\n\n" .
                        "This code expires in 10 minutes.\n\n" .
                        "For your security, never share this verification code with anyone.\n" .
                        "If you did not request a password reset, you may safely ignore this email.";

                    if (sendEmail(
                        (string)$account['email'],
                        (string)($account['full_name'] ?: 'Parishioner'),
                        'Password Reset Verification Code',
                        $message
                    )) {
                        $_SESSION['password_reset_id'] = $resetId;
                        $_SESSION['password_reset_user_id'] = $userId;
                        $_SESSION['password_reset_email'] = (string)$account['email'];

                        redirect('verify-reset-code.php');
                        exit;
                    }

                    $pdo->prepare(
                        "UPDATE password_reset_codes
                         SET used_at = NOW()
                         WHERE id = ?"
                    )->execute([$resetId]);

                    $error = 'We could not send the verification email. Please try again later.';
                }
            }
        } catch (Throwable $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Forgot password error: ' . $e->getMessage());
            $error = 'Unable to process the request right now. Please try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">

<title>Forgot Password | Smart Parish</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link
    href="https://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&display=swap"
    rel="stylesheet"
>

<link rel="stylesheet" href="../assets/css/style.css">
<link rel="stylesheet" href="../assets/css/auth.css">

<style>
/* ==========================================================
   FORGOT PASSWORD — RECOVERY CONTENT
   ========================================================== */

.recovery-intro {
    margin-bottom: 22px;
}

.recovery-intro .muted {
    max-width: 520px;
}

/* Step indicator */
.recovery-steps {
    display: grid;
    grid-template-columns: 1fr 28px 1fr 28px 1fr;
    align-items: center;
    margin: 4px 0 26px;
}

.recovery-step {
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 9px;
    color: #8A7768;
}

.recovery-step-number {
    flex: 0 0 30px;
    width: 30px;
    height: 30px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #DFC56F;
    border-radius: 50%;
    background: #FFFEFA;
    color: #755719;
    font-family: Arial, sans-serif;
    font-size: 12px;
    font-weight: 800;
}

.recovery-step-label {
    min-width: 0;
    font-family: Arial, sans-serif;
    font-size: 12px;
    font-weight: 700;
    line-height: 1.2;
}

.recovery-step.active {
    color: #3B2A1F;
}

.recovery-step.active .recovery-step-number {
    border-color: #B58B2A;
    background: #D4AF37;
    color: #3B2A1F;
    box-shadow: 0 5px 14px rgba(181, 139, 42, .20);
}

.recovery-line {
    height: 1px;
    background: #E7CF82;
}

/* Small helper below the email */
.email-helper {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin-top: 8px;
    color: #806F61;
    font-family: Arial, sans-serif;
    font-size: 12px;
    line-height: 1.45;
}

.email-helper-icon {
    flex: 0 0 auto;
    margin-top: 1px;
    color: #95701F;
}

/* Security note */
.recovery-security {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-top: 22px;
    padding: 15px 16px;
    border: 1px solid #E7CF82;
    border-radius: 13px;
    background: #FFF9ED;
}

.recovery-security-icon {
    flex: 0 0 34px;
    width: 34px;
    height: 34px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #DFC56F;
    border-radius: 50%;
    background: #FFFEFA;
    color: #755719;
    font-family: Arial, sans-serif;
    font-size: 16px;
    font-weight: 700;
}

.recovery-security-copy {
    min-width: 0;
}

.recovery-security-title {
    margin: 0 0 3px;
    color: #3B2A1F;
    font-family: Arial, sans-serif;
    font-size: 13px;
    font-weight: 800;
}

.recovery-security-text {
    margin: 0;
    color: #6F5949;
    font-family: Arial, sans-serif;
    font-size: 12px;
    line-height: 1.55;
}

.recovery-security-text strong {
    color: #594217;
}

/* Back link area */
.recovery-back {
    margin-top: 22px;
    padding-top: 18px;
    border-top: 1px solid rgba(231, 207, 130, .65);
    text-align: center;
}

.recovery-back a {
    color: #755719;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
}

.recovery-back a:hover,
.recovery-back a:focus-visible {
    color: #594217;
    text-decoration: underline;
}

/* Improve button readability */
.recovery-submit {
    margin-top: 3px;
}

/* ==========================================================
   RESPONSIVE
   ========================================================== */

@media (max-width: 600px) {
    .recovery-steps {
        grid-template-columns: 1fr 18px 1fr 18px 1fr;
        margin-bottom: 22px;
    }

    .recovery-step {
        flex-direction: column;
        justify-content: center;
        gap: 5px;
        text-align: center;
    }

    .recovery-step-number {
        width: 28px;
        height: 28px;
        flex-basis: 28px;
    }

    .recovery-step-label {
        font-size: 10px;
    }

    .recovery-security {
        padding: 13px;
    }
}
</style>
</head>

<body class="login-page lp-auth">

<main class="auth-shell auth-shell-login">

    <!-- LEFT ART -->
    <aside class="auth-art" aria-hidden="true">

        <a class="auth-brand" href="../index.php">
            <span class="lp-emblem" aria-hidden="true"></span>
            <span>Smart Parish</span>
        </a>

        <div class="auth-halo">
            <i class="gold"></i>
            <i class="wood"></i>
        </div>

        <div class="auth-art-copy">
            <blockquote>
                &ldquo;Ask, and it will be given to you;
                seek, and you will find.&rdquo;
            </blockquote>

            <cite>Matthew 7:7</cite>
        </div>

    </aside>


    <!-- ACCOUNT RECOVERY PANEL -->
    <section class="auth-panel">

        <!-- Mobile brand -->
        <a class="auth-brand auth-brand-mobile" href="../index.php">
            <span class="lp-emblem" aria-hidden="true"></span>
            <span>Smart Parish</span>
        </a>


        <header class="auth-head recovery-intro">

            <div class="eyebrow">
                Account recovery
            </div>

            <h1>Forgot your password?</h1>

            <p class="muted">
                No worries. Enter the email connected to your Smart Parish
                account and we will send you a secure verification code.
            </p>

        </header>


        <!-- RECOVERY PROGRESS -->
        <div class="recovery-steps" aria-label="Password recovery progress">

            <div class="recovery-step active" aria-current="step">
                <span class="recovery-step-number">1</span>
                <span class="recovery-step-label">Email</span>
            </div>

            <span class="recovery-line" aria-hidden="true"></span>

            <div class="recovery-step">
                <span class="recovery-step-number">2</span>
                <span class="recovery-step-label">Verify</span>
            </div>

            <span class="recovery-line" aria-hidden="true"></span>

            <div class="recovery-step">
                <span class="recovery-step-number">3</span>
                <span class="recovery-step-label">New Password</span>
            </div>

        </div>


        <!-- ERROR -->
        <?php if ($error !== ''): ?>

            <div class="notice error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>

        <?php endif; ?>


        <!-- NEUTRAL SUCCESS -->
        <?php if ($success !== ''): ?>

            <div class="notice" role="status">
                <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            </div>

        <?php endif; ?>


        <!-- EMAIL FORM -->
        <form method="post" class="form-grid single">

            <?= csrf_field() ?>

            <label class="field">

                <span>Email address</span>

                <input
                    type="email"
                    name="email"
                    value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                    required
                    autocomplete="email"
                    inputmode="email"
                    placeholder="you@gmail.com"
                >

                <small class="email-helper">
                    <span class="email-helper-icon" aria-hidden="true">✉</span>
                    <span>
                        Use the same email address you used when creating
                        your Smart Parish account.
                    </span>
                </small>

            </label>


            <button class="btn recovery-submit" type="submit">
                Send verification code
            </button>

        </form>


        <!-- SECURITY INFORMATION -->
        <div class="recovery-security">

            <div class="recovery-security-icon" aria-hidden="true">
                🔒
            </div>

            <div class="recovery-security-copy">

                <p class="recovery-security-title">
                    Secure account recovery
                </p>

                <p class="recovery-security-text">
                    We will send a <strong>6-digit verification code</strong>
                    to your registered email. The code expires after
                    <strong>10 minutes</strong>. Never share your verification
                    code with anyone.
                </p>

            </div>

        </div>


        <!-- BACK -->
        <div class="recovery-back">

            <a href="login.php">
                &larr; Back to login
            </a>

        </div>

    </section>

</main>

</body>
</html>
