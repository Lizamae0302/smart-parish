<?php
declare(strict_types=1);

/**
 * Smart Parish — Roles and Page Permissions
 *
 * super_admin:
 * - Full system access
 *
 * admin:
 * - Daily parish operations
 * - Appointments
 * - Messages
 * - Certificate requests
 * - Certificate management
 * - Event calendar
 * - Mass manager
 * - Resources
 * - QR/reference verification
 *
 * IMPORTANT:
 * Certificates are available to BOTH Admin and Super Admin.
 */

const ROLE_SUPER_ADMIN = 'super_admin';
const ROLE_ADMIN       = 'admin';


/*
|--------------------------------------------------------------------------
| SUPER ADMIN ONLY PAGES
|--------------------------------------------------------------------------
|
| Any page listed here is hidden from regular Admin and blocked
| if a regular Admin manually enters the URL.
|
| Certificates are NOT listed because both roles need access.
|
*/

const SUPER_ADMIN_ONLY_PAGES = [

    // Parish content management
    'services.php',
    'announcements.php',
    'guidelines.php',

    // Accounts, reports and financial settings
    'users.php',
    'admins.php',
    'reports.php',
    'payment-settings.php',

    // System management
    'health-check.php',
    'backup-recovery.php',
    'error-logs.php',
    'activity-logs.php',
    'system-requirements.php',
];


/*
|--------------------------------------------------------------------------
| CHECK SUPER ADMIN
|--------------------------------------------------------------------------
*/

function is_super_admin(?array $user = null): bool
{
    $user = $user ?? current_user();

    return ($user['role'] ?? '') === ROLE_SUPER_ADMIN;
}


/*
|--------------------------------------------------------------------------
| CHECK STAFF
|--------------------------------------------------------------------------
*/

function is_staff(?array $user = null): bool
{
    $user = $user ?? current_user();

    return in_array(
        $user['role'] ?? '',
        [
            ROLE_ADMIN,
            ROLE_SUPER_ADMIN
        ],
        true
    );
}


/*
|--------------------------------------------------------------------------
| ROLE LABEL
|--------------------------------------------------------------------------
*/

function role_label(?array $user = null): string
{
    return is_super_admin($user)
        ? 'Super Administrator'
        : 'Administrator';
}


/*
|--------------------------------------------------------------------------
| PAGE ACCESS
|--------------------------------------------------------------------------
|
| Super Admin:
| - Can access every admin page.
|
| Admin:
| - Can access every admin page EXCEPT the pages listed inside
|   SUPER_ADMIN_ONLY_PAGES.
|
*/

function can_access_page(
    string $page,
    ?array $user = null
): bool {

    if (is_super_admin($user)) {
        return true;
    }

    return !in_array(
        basename($page),
        SUPER_ADMIN_ONLY_PAGES,
        true
    );
}


/*
|--------------------------------------------------------------------------
| ENFORCE ADMIN PAGE ACCESS
|--------------------------------------------------------------------------
|
| Called from require_role('admin').
|
| This also protects restricted pages when a regular Admin manually
| enters the URL instead of using the sidebar.
|
*/

function enforce_admin_page_access(
    ?array $user = null
): void {

    $page = basename(
        $_SERVER['PHP_SELF'] ?? ''
    );

    if (can_access_page($page, $user)) {
        return;
    }


    /*
    |--------------------------------------------------------------------------
    | LOG BLOCKED ACCESS
    |--------------------------------------------------------------------------
    */

    global $pdo;

    if (
        isset($pdo) &&
        $pdo instanceof PDO &&
        function_exists('log_activity')
    ) {

        try {

            $user = $user ?? current_user();

            log_activity(
                $pdo,
                (int)($user['id'] ?? 0),
                'Blocked restricted page',
                $page
            );

        } catch (Throwable $ignored) {

            // Logging failure must not interrupt access control.

        }
    }


    /*
    |--------------------------------------------------------------------------
    | BLOCK ACCESS
    |--------------------------------------------------------------------------
    */

    http_response_code(403);

    flash(
        'error',
        'You do not have permission to open that page. Please contact the super administrator.'
    );

    redirect('dashboard.php');

    exit;
}


/*
|--------------------------------------------------------------------------
| SUPER ADMIN ONLY ACTION
|--------------------------------------------------------------------------
|
| Use this inside sensitive POST handlers that must only be performed
| by the Super Administrator.
|
*/

function require_super_admin(): void
{
    if (!is_super_admin()) {

        http_response_code(403);

        exit(
            'Only the super administrator can perform this action.'
        );
    }
}