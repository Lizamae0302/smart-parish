<?php
/**
 * Smart Parish Management System
 * File: parishioner/login.php
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auth.php';

$error = '';
$email = '';

/*
|--------------------------------------------------------------------------
| Redirect authenticated users
|--------------------------------------------------------------------------
*/

$user = current_user();

if ($user) {
    $role = strtolower(trim((string)($user['role'] ?? '')));

    if (in_array($role, ['admin', 'administrator', 'super_admin'], true)) {
        redirect('../admin/dashboard.php');
        exit;
    }

    if ($role === 'parishioner') {
        redirect('dashboard.php');
        exit;
    }
}


/*
|--------------------------------------------------------------------------
| Login
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $email = strtolower(
        trim((string)($_POST['email'] ?? ''))
    );

    $password = (string)($_POST['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error = 'Please enter a valid email address.';

    } elseif ($password === '') {

        $error = 'Please enter your password.';

    } elseif (!isset($pdo) || !($pdo instanceof PDO)) {

        error_log(
            'Smart Parish login: config/db.php did not provide PDO in $pdo.'
        );

        $error = 'The database connection is not configured correctly.';

    } else {

        try {

            $stmt = $pdo->prepare(
                'SELECT * FROM users WHERE email = :email LIMIT 1'
            );

            $stmt->execute([
                ':email' => $email
            ]);

            $account = $stmt->fetch(PDO::FETCH_ASSOC);

            /*
            |--------------------------------------------------------------------------
            | Invalid account / password
            |--------------------------------------------------------------------------
            */

            if (
                !$account ||
                empty($account['password']) ||
                !password_verify(
                    $password,
                    (string)$account['password']
                )
            ) {

                $error = 'Invalid email address or password.';

            } else {

                $status = strtolower(
                    trim((string)($account['status'] ?? 'active'))
                );

                $role = strtolower(
                    trim((string)($account['role'] ?? ''))
                );


                /*
                |--------------------------------------------------------------------------
                | Check account status
                |--------------------------------------------------------------------------
                */

                if ($status !== 'active') {

                    if (
                        $role === 'parishioner' &&
                        !empty($account['deactivated_at'])
                    ) {

                        $timestamp = strtotime(
                            (string)$account['deactivated_at']
                        );

                        $date = $timestamp
                            ? date('F j, Y', $timestamp)
                            : '';

                        $error = $date !== ''
                            ? 'This account was deactivated on ' .
                              $date .
                              '. Please contact the parish office if you need the account restored.'
                            : 'This account is inactive. Please contact the parish office.';

                    } else {

                        $error =
                            'This account is inactive. Please contact the parish office.';

                    }

                /*
                |--------------------------------------------------------------------------
                | Validate account role
                |--------------------------------------------------------------------------
                */

                } elseif (
                    !in_array(
                        $role,
                        [
                            'admin',
                            'administrator',
                            'super_admin',
                            'parishioner'
                        ],
                        true
                    )
                ) {

                    $error =
                        'This account does not have a valid access role.';

                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | Successful login
                    |--------------------------------------------------------------------------
                    */

                    session_regenerate_id(true);

                    login_user($account);


                    /*
                    |--------------------------------------------------------------------------
                    | Activity log
                    |--------------------------------------------------------------------------
                    */

                    if (function_exists('log_activity')) {

                        try {

                            if ($role === 'super_admin') {

                                $roleLabel = 'Super admin';

                            } elseif ($role === 'administrator') {

                                $roleLabel = 'Administrator';

                            } else {

                                $roleLabel = ucfirst($role);

                            }

                            log_activity(
                                $pdo,
                                (int)$account['id'],
                                $roleLabel . ' login'
                            );

                        } catch (Throwable $logError) {

                            error_log(
                                'Smart Parish activity log error: ' .
                                $logError->getMessage()
                            );

                        }
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | Redirect by role
                    |--------------------------------------------------------------------------
                    */

                    if (
                        in_array(
                            $role,
                            [
                                'admin',
                                'administrator',
                                'super_admin'
                            ],
                            true
                        )
                    ) {

                        redirect('../admin/dashboard.php');
                        exit;

                    }

                    redirect('dashboard.php');
                    exit;
                }
            }

        } catch (Throwable $e) {

            error_log(
                'Smart Parish login error: ' .
                $e->getMessage()
            );

            $error =
                'Unable to sign in right now. Please try again.';
        }
    }
}


/*
|--------------------------------------------------------------------------
| Password-reset success message
|--------------------------------------------------------------------------
*/

$resetSuccess =
    isset($_GET['reset']) &&
    $_GET['reset'] === 'success';


/*
|--------------------------------------------------------------------------
| Registration success message
|--------------------------------------------------------------------------
|
| register.php stores the message inside:
|
| $_SESSION['registration_success']
|
| We display it once and immediately remove it from the session.
|
*/

$registrationSuccess = '';

if (!empty($_SESSION['registration_success'])) {

    $registrationSuccess =
        (string)$_SESSION['registration_success'];

    unset($_SESSION['registration_success']);
}

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Log in | Smart Parish</title>


    <!-- =====================================================
         GOOGLE FONTS
         ===================================================== -->

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&display=swap"
        rel="stylesheet"
    >


    <!-- =====================================================
         SMART PARISH CSS
         ===================================================== -->

    <link
        rel="stylesheet"
        href="../assets/css/style.css"
    >

    <link
        rel="stylesheet"
        href="../assets/css/auth.css"
    >


    <style>

        /*
        |--------------------------------------------------------------------------
        | FORGOT PASSWORD ROW
        |--------------------------------------------------------------------------
        */

        .login-extra-row {
            display: flex;
            align-items: center;
            justify-content: flex-end;

            margin-top: -5px;
            margin-bottom: 4px;
        }


        .forgot-password-link {
            color: #95701F;

            font-size: 13px;
            font-weight: 700;
            line-height: 1.4;

            text-decoration: none;

            transition:
                color .18s ease,
                text-decoration-color .18s ease;
        }


        .forgot-password-link:hover,
        .forgot-password-link:focus-visible {
            color: #755719;
            text-decoration: underline;
        }


        /*
        |--------------------------------------------------------------------------
        | SUCCESS NOTICE
        |--------------------------------------------------------------------------
        */

        .login-success {
            width: 100%;
            box-sizing: border-box;

            margin-bottom: 18px;
            padding: 13px 15px;

            border: 1px solid #B9CEAF;
            border-radius: 12px;

            background: #F4F8F1;

            color: #3F653B;

            font-size: 14px;
            line-height: 1.55;
        }


        .login-success strong {
            color: #31572F;
        }


        /*
        |--------------------------------------------------------------------------
        | MOBILE
        |--------------------------------------------------------------------------
        */

        @media (max-width: 768px) {

            html,
            body {
                width: 100%;
                max-width: 100%;
            }


            body {
                overflow-x: hidden;
            }


            .auth-shell {
                width: 100%;
                max-width: 100%;
            }


            .auth-panel {
                width: 100%;
                max-width: 100%;

                box-sizing: border-box;
            }


            .form-grid,
            .form-grid.single {
                width: 100%;
                max-width: 100%;
            }


            .field {
                width: 100%;
                min-width: 0;
            }


            .field input,
            .field select,
            .field textarea {
                width: 100%;
                max-width: 100%;

                box-sizing: border-box;

                /*
                 * 16px also prevents unwanted automatic zoom
                 * on several mobile browsers.
                 */
                font-size: 16px;
            }


            .btn {
                width: 100%;
                max-width: 100%;

                min-height: 48px;

                box-sizing: border-box;
            }


            .login-success,
            .notice {
                width: 100%;
                max-width: 100%;

                box-sizing: border-box;
            }


            .login-extra-row {
                width: 100%;

                margin-top: -2px;
            }


            .forgot-password-link {
                font-size: 13px;
            }
        }


        /*
        |--------------------------------------------------------------------------
        | SMALL PHONES
        |--------------------------------------------------------------------------
        */

        @media (max-width: 480px) {

            .auth-panel {
                padding-left: 18px;
                padding-right: 18px;
            }


            .auth-head h1 {
                font-size: clamp(
                    30px,
                    10vw,
                    42px
                );
            }


            .auth-head .muted {
                font-size: 14px;
                line-height: 1.6;
            }


            .login-success {
                padding: 12px 13px;

                font-size: 13px;
            }


            .forgot-password-link {
                min-height: 40px;

                display: inline-flex;
                align-items: center;
            }


            .back-home {
                text-align: center;
            }
        }

    </style>

</head>


<body class="login-page lp-auth">


<main class="auth-shell auth-shell-login">


    <!-- =====================================================
         LEFT ART
         ===================================================== -->

    <aside
        class="auth-art"
        aria-hidden="true"
    >

        <a
            class="auth-brand"
            href="../index.php"
        >

            <span
                class="lp-emblem"
                aria-hidden="true"
            ></span>

            <span>
                Smart Parish
            </span>

        </a>


        <div class="auth-halo">

            <i class="gold"></i>

            <i class="wood"></i>

        </div>


        <div class="auth-art-copy">

            <blockquote>

                &ldquo;Whatever you do, work at it with all your heart,
                as working for the Lord.&rdquo;

            </blockquote>

            <cite>
                Colossians 3:23
            </cite>

        </div>

    </aside>



    <!-- =====================================================
         LOGIN PANEL
         ===================================================== -->

    <section class="auth-panel">


        <!-- MOBILE BRAND -->

        <a
            class="auth-brand auth-brand-mobile"
            href="../index.php"
        >

            <span
                class="lp-emblem"
                aria-hidden="true"
            ></span>

            <span>
                Smart Parish
            </span>

        </a>



        <!-- =================================================
             LOGIN HEADER
             ================================================= -->

        <header class="auth-head">

            <div class="eyebrow">
                Secure account access
            </div>

            <h1>
                Welcome back
            </h1>

            <p class="muted">

                Sign in using your registered email address and password.
                Smart Parish will direct you to the appropriate dashboard.

            </p>

        </header>



        <!-- =================================================
             LOGIN ERROR
             ================================================= -->

        <?php if ($error !== ''): ?>

            <div
                class="notice error"
                role="alert"
            >

                <?= htmlspecialchars(
                    $error,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>

            </div>

        <?php endif; ?>



        <!-- =================================================
             REGISTRATION SUCCESS
             ================================================= -->

        <?php if ($registrationSuccess !== ''): ?>

            <div
                class="login-success"
                role="status"
                aria-live="polite"
            >

                <strong>
                    Account created successfully.
                </strong>

                <br>

                <?= htmlspecialchars(
                    $registrationSuccess,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>

            </div>

        <?php endif; ?>



        <!-- =================================================
             PASSWORD RESET SUCCESS
             ================================================= -->

        <?php if ($resetSuccess): ?>

            <div
                class="login-success"
                role="status"
                aria-live="polite"
            >

                <strong>
                    Password updated successfully.
                </strong>

                <br>

                Your password has been reset successfully.
                You may now sign in using your new password.

            </div>

        <?php endif; ?>



        <!-- =================================================
             LOGIN FORM
             ================================================= -->

        <form
            method="post"
            class="form-grid single"
        >

            <?= csrf_field() ?>


            <!-- EMAIL -->

            <label class="field">

                <span>
                    Email address
                </span>

                <input
                    type="email"
                    name="email"
                    value="<?= htmlspecialchars(
                        $email,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    required
                    autocomplete="username"
                    inputmode="email"
                    placeholder="you@example.com"
                >

            </label>



            <!-- PASSWORD -->

            <label class="field">

                <span>
                    Password
                </span>

                <input
                    type="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="Enter your password"
                >

            </label>



            <!-- =================================================
                 FORGOT PASSWORD
                 ================================================= -->

            <div class="login-extra-row">

                <a
                    class="forgot-password-link"
                    href="forgot-password.php"
                >

                    Forgot password?

                </a>

            </div>



            <!-- SIGN IN -->

            <button
                class="btn"
                type="submit"
            >

                Sign in

            </button>

        </form>



        <!-- =================================================
             REGISTRATION
             ================================================= -->

        <div class="auth-divider">

            <span>
                New to Smart Parish?
            </span>

        </div>


        <a
            class="btn light"
            href="register.php"
        >

            Create account

        </a>



        <!-- =================================================
             ACCOUNT INFORMATION
             ================================================= -->

        <p class="muted auth-note">

            Public registration is for parishioners only.
            Administrator access is assigned by the parish.

        </p>



        <!-- =================================================
             BACK HOME
             ================================================= -->

        <div class="back-home">

            <a href="../index.php">

                &larr; Back to home

            </a>

        </div>


    </section>


</main>



<!-- =========================================================
     PASSWORD VISIBILITY
     ========================================================= -->

<script src="../assets/js/password-eye.js?v=20261025-login"></script>


</body>
</html>