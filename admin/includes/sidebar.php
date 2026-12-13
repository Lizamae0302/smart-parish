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
| Group Weddings has been removed.
|
| Certificate Requests and Certificates are available to Admin and
| Super Admin.
|
| can_access_page() automatically hides pages that are restricted
| inside config/permissions.php.
|
*/

$navGroups = [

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


    'System management' => [

        'health-check.php'
            => '✓ System Integration',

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


.sidebar-message-badge[hidden] {
    display: none;
}


.admin-nav a.active .sidebar-message-badge {

    background: #3B2A1F;

    color: #FFF9ED;

}


/*
|--------------------------------------------------------------------------
| PINNED SIDEBAR (desktop)
|--------------------------------------------------------------------------
| The sidebar stays in place while the page scrolls. It is exactly one
| screen tall; if the menu is longer than the screen, the menu itself
| scrolls INSIDE the sidebar (the page does not move it).
|
| The class "sidebar-pinned" is added by the script below ONLY when the
| theme stylesheet has not already fixed the sidebar in place, so a
| layout that already works is never disturbed.
|--------------------------------------------------------------------------
*/

@media (min-width: 901px) {

    .admin-sidebar.sidebar-pinned {

        position: sticky;

        top: 0;

        align-self: flex-start;

        flex-shrink: 0;

        height: 100vh;
        height: 100dvh;

        overflow-y: auto;
        overflow-x: hidden;

        overscroll-behavior: contain;

        scrollbar-width: thin;

    }

}

</style>


<aside class="sidebar admin-sidebar" id="adminSidebar">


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
             * Super Admin: everything remains visible.
             * Admin: restricted pages disappear automatically.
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


<script>
/*
|--------------------------------------------------------------------------
| KEEP THE SIDEBAR STILL
|--------------------------------------------------------------------------
| 1. Pins the sidebar in place (only if the theme has not already fixed it).
| 2. Remembers how far the menu was scrolled and restores it immediately,
|    so the menu does not jump back to the top when the page is refreshed
|    or when another page is opened.
| This runs right after the sidebar is drawn, before the page is painted.
|--------------------------------------------------------------------------
*/
(function () {

    var sidebar = document.getElementById('adminSidebar');

    if (!sidebar) {
        return;
    }

    var KEY = 'smartParishAdminSidebarScroll';

    /* 1. Pin it, unless the theme already positions it. */
    var position = window.getComputedStyle(sidebar).position;

    if (position === 'static' || position === 'relative') {
        sidebar.classList.add('sidebar-pinned');
    }

    /* 2. Restore the saved menu scroll position. */
    var saved = null;

    try {
        saved = window.sessionStorage.getItem(KEY);
    } catch (error) {
        saved = null;
    }

    if (saved !== null && !isNaN(parseInt(saved, 10))) {

        sidebar.scrollTop = parseInt(saved, 10);

    } else {

        /* First visit: make sure the current page's link is visible. */
        var active = sidebar.querySelector('.admin-nav a.active');

        if (active) {

            var top = active.getBoundingClientRect().top
                    - sidebar.getBoundingClientRect().top
                    + sidebar.scrollTop;

            if (
                top < sidebar.scrollTop ||
                top > sidebar.scrollTop + sidebar.clientHeight - 60
            ) {
                sidebar.scrollTop = Math.max(
                    0,
                    top - (sidebar.clientHeight / 2)
                );
            }

        }

    }

    /* 3. Save the position whenever the menu is scrolled or the page closes. */
    function save() {
        try {
            window.sessionStorage.setItem(KEY, String(sidebar.scrollTop));
        } catch (error) {
            /* Storage unavailable: ignore. */
        }
    }

    sidebar.addEventListener('scroll', save, { passive: true });
    window.addEventListener('pagehide', save);

    /* Save right before navigating to another admin page. */
    sidebar.addEventListener('click', function (event) {
        if (event.target.closest('a')) {
            save();
        }
    });

})();
</script>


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