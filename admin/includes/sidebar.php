<?php

require_once dirname(__DIR__, 2) . '/config/permissions.php';

$page = basename(
    $_SERVER['PHP_SELF'] ?? ''
);

$isSuper = is_super_admin();


/*
|--------------------------------------------------------------------------
| UNREAD ADMIN MESSAGES
|--------------------------------------------------------------------------
*/

$adminUnreadMessages = 0;

if (
    isset($pdo) &&
    $pdo instanceof PDO
) {

    try {

        $qUnread = $pdo->query(
            "
            SELECT COUNT(*)
            FROM conversation_messages cm

            INNER JOIN users sender
                ON sender.id = cm.sender_id

            WHERE cm.read_at IS NULL
              AND sender.role = 'parishioner'
            "
        );

        $adminUnreadMessages = (int)$qUnread->fetchColumn();

    } catch (Throwable $ignored) {

        $adminUnreadMessages = 0;

    }
}


/*
|--------------------------------------------------------------------------
| ADMIN NAVIGATION
|--------------------------------------------------------------------------
|
| IMPORTANT:
|
| Group Weddings has been removed.
|
| Certificate Requests:
|     Available to Admin and Super Admin.
|
| Certificates:
|     Available to Admin and Super Admin.
|
| can_access_page() will automatically hide pages that are restricted
| inside config/permissions.php.
|
*/

$navGroups = [

    /*
    |--------------------------------------------------------------------------
    | DAILY OPERATIONS
    |--------------------------------------------------------------------------
    */

    'Daily operations' => [

        'appointments.php'
            => '◷ Appointments',

        'messages.php'
            => '✉ Messages',
            
        'event-calendar.php'
            => '▦ Event Calendar',

        'mass-manager.php'
            => '✝ Mass Manager',

        'verify-appointment.php'
            => '▣ Verify QR / Reference',

    ],


    /*
    |--------------------------------------------------------------------------
    | PARISH MANAGEMENT
    |--------------------------------------------------------------------------
    */

    'Parish management' => [

        'services.php'
            => '✦ Services',

        'resources.php'
            => '□ Resources',

        'announcements.php'
            => '◇ Announcements',

        'guidelines.php'
            => '☷ Guidelines & Rules',

        'certificates.php'
            => '▣ Certificates',

    ],


    /*
    |--------------------------------------------------------------------------
    | ADMINISTRATION
    |--------------------------------------------------------------------------
    */

    'Administration' => [

        'users.php'
            => '○ Users',

        'admins.php'
            => '♙ Administrators',

        'reports.php'
            => '↗ Reports',

        'payment-settings.php'
            => '₱ Payment Settings',

    ],


    /*
    |--------------------------------------------------------------------------
    | SYSTEM MANAGEMENT
    |--------------------------------------------------------------------------
    */

    'System management' => [

        'health-check.php'
            => '✓ Health Check',

        'backup-recovery.php'
            => '↻ Backup & Recovery',

        'error-logs.php'
            => '! Error Logs',

        'activity-logs.php'
            => '≡ Activity Logs',

        'system-requirements.php'
            => '⌘ System Requirements',

    ],

];

?>

<style>

/*
|--------------------------------------------------------------------------
| ADMIN SIDEBAR
|--------------------------------------------------------------------------
*/

.admin-nav a {
    display: flex;
    align-items: center;
    gap: 8px;
}


/*
|--------------------------------------------------------------------------
| NAVIGATION LABEL
|--------------------------------------------------------------------------
*/

.admin-nav-label {
    min-width: 0;
}


/*
|--------------------------------------------------------------------------
| MESSAGE BADGE
|--------------------------------------------------------------------------
*/

.sidebar-message-badge {

    display: inline-flex;

    align-items: center;
    justify-content: center;

    min-width: 21px;
    height: 21px;

    margin-left: auto;

    padding: 0 6px;

    border-radius: 999px;

    background: #B58B2A;

    color: #FFFEFA;

    font-size: 10px;
    line-height: 1;
    font-weight: 800;

    box-sizing: border-box;
}


/*
|--------------------------------------------------------------------------
| HIDDEN BADGE
|--------------------------------------------------------------------------
*/

.sidebar-message-badge[hidden] {
    display: none;
}


/*
|--------------------------------------------------------------------------
| ACTIVE PAGE BADGE
|--------------------------------------------------------------------------
*/

.admin-nav a.active .sidebar-message-badge {

    background: #3B2A1F;

    color: #FFF9ED;

}

</style>


<aside class="sidebar admin-sidebar">


    <!-- =====================================================
         BRAND
         ===================================================== -->

    <div class="brand">

        <span class="brand-mark">
            ✦
        </span>

        <span>
            <?= $isSuper ? 'Super Admin' : 'Parish Admin' ?>
        </span>

    </div>



    <!-- =====================================================
         NAVIGATION
         ===================================================== -->

    <nav
        class="nav admin-nav"
        aria-label="Admin navigation"
    >


        <!-- DASHBOARD -->

        <a
            class="<?= $page === 'dashboard.php' ? 'active' : '' ?>"
            href="dashboard.php"
        >

            ⌂ Dashboard

        </a>



        <!-- =================================================
             NAVIGATION GROUPS
             ================================================= -->

        <?php foreach ($navGroups as $heading => $links): ?>


            <?php

            /*
             * Filter links according to config/permissions.php.
             *
             * Super Admin:
             *     Everything remains visible.
             *
             * Admin:
             *     Restricted pages disappear automatically.
             */

            $visible = array_filter(
                $links,
                fn(string $href): bool => can_access_page($href),
                ARRAY_FILTER_USE_KEY
            );


            /*
             * Don't display an empty navigation heading.
             */

            if (!$visible) {
                continue;
            }

            ?>


            <!-- GROUP HEADING -->

            <div class="admin-nav-heading">

                <?= htmlspecialchars(
                    $heading,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>

            </div>



            <!-- GROUP LINKS -->

            <?php foreach ($visible as $href => $label): ?>


                <a
                    class="<?= $page === $href ? 'active' : '' ?>"
                    href="<?= htmlspecialchars(
                        $href,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                >


                    <span class="admin-nav-label">

                        <?= $label ?>

                    </span>



                    <!-- =====================================
                         MESSAGE UNREAD BADGE
                         ===================================== -->

                    <?php if ($href === 'messages.php'): ?>


                        <!--
                            Always keep this element in the DOM.

                            chat-widget.js can update the badge live
                            when new parishioner messages arrive.
                        -->

                        <span
                            id="sidebarMsgBadge"
                            class="sidebar-message-badge"
                            <?= $adminUnreadMessages > 0
                                ? ''
                                : 'hidden'
                            ?>
                        >

                            <?= $adminUnreadMessages > 99
                                ? '99+'
                                : $adminUnreadMessages
                            ?>

                        </span>


                    <?php endif; ?>


                </a>


            <?php endforeach; ?>


        <?php endforeach; ?>



        <!-- =================================================
             SIGN OUT
             ================================================= -->

        <a
            class="bottom admin-signout"
            href="logout.php"
        >

            ↪ Sign out

        </a>


    </nav>


</aside>


<?php

/*
|--------------------------------------------------------------------------
| FLOATING CHAT WIDGET
|--------------------------------------------------------------------------
|
| IMPORTANT:
|
| The floating chat widget stays OUTSIDE the <aside>.
|
| Because it uses position: fixed, putting it inside the sidebar could
| interfere with its positioning.
|
| The guard also prevents errors on pages that load this sidebar without
| config/auth.php.
|
*/

if (function_exists('csrf_field')) {

    include __DIR__ . '/chat_widget.php';

}

?>