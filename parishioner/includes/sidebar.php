<?php
$page = basename($_SERVER['PHP_SELF']);

$parishionerUnreadMessages = 0;
$sidebarCurrentUser = function_exists('current_user') ? current_user() : null;
$sidebarUserId = (int)($sidebarCurrentUser['id'] ?? 0);
if ($sidebarUserId > 0 && isset($pdo) && $pdo instanceof PDO) {
    try {
        $qUnread = $pdo->prepare("SELECT COUNT(*) FROM conversation_messages cm INNER JOIN conversations c ON c.id=cm.conversation_id INNER JOIN users sender ON sender.id=cm.sender_id WHERE c.parishioner_id=? AND cm.read_at IS NULL AND sender.role='admin'");
        $qUnread->execute([$sidebarUserId]);
        $parishionerUnreadMessages = (int)$qUnread->fetchColumn();
    } catch (Throwable $ignored) { $parishionerUnreadMessages = 0; }
}

if (!function_exists('nav_icon')) {
    function nav_icon(string $name): string {
        static $paths = [
            'home' => '<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v9.5h13V10"/><path d="M10 19.5v-5h4v5"/>',

            'doc' => '<path d="M7 3h7l4 4v14H7z"/><path d="M14 3v4h4"/><path d="M10 12h5M10 16h5"/>',

            'book' => '<rect x="4" y="5" width="16" height="15" rx="3"/><path d="M4 10h16M8 3v4M16 3v4M12 13v5M9.5 15.5h5"/>',

            /* RESOURCES ICON */
            'resources' => '<rect x="4" y="5" width="16" height="14" rx="2"/>
                            <path d="M8 9h8M8 13h8M8 17h5"/>',

            'rules' => '<path d="M12 3 4.5 6v5.5c0 4.5 3 8 7.5 9.5 4.5-1.5 7.5-5 7.5-9.5V6z"/><path d="m9 12 2 2 4-4"/>',

            'clock' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',

            'calendar' => '<rect x="4" y="5" width="16" height="15" rx="3"/><path d="M4 10h16M8 3v4M16 3v4"/><path d="m9 15 2 2 4-4"/>',

            'megaphone' => '<path d="M4 10v4h3l8 4V6L7 10z"/><path d="M18.5 9.5a4 4 0 0 1 0 5"/><path d="M7 14l1.5 5H11l-1-3.5"/>',

            'message' => '<path d="M4 5h16v12H8l-4 4z"/><path d="M8 9h8M8 13h5"/>',

            'bell' => '<path d="M6 17v-6a6 6 0 0 1 12 0v6l1.5 2h-15z"/><path d="M10 21h4"/>',

            'user' => '<circle cx="12" cy="8.5" r="3.8"/><path d="M4.5 20c.8-4 3.7-6 7.5-6s6.7 2 7.5 6"/>',

            'logout' => '<path d="M10 4H5v16h5"/><path d="m14 8 4 4-4 4M18 12H9"/>',
        ];

        return '<svg class="ico" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
             . 'stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
             . ($paths[$name] ?? '') . '</svg>';
    }
}

$link = static function (
    string $href,
    string $icon,
    string $label,
    bool $active,
    string $extra = ''
): string {
    return '<a class="' . trim(($active ? 'active ' : '') . $extra) . '" href="' . $href . '">'
         . nav_icon($icon)
         . '<span>' . $label . '</span>'
         . '</a>';
};
?>

<style>
/* =========================================================
   PARISHIONER SIDEBAR
   ========================================================= */

.sidebar .brand {
    gap: 14px;
    padding-inline: 6px;
}

.sidebar .brand-text strong {
    font-size: 22px;
    white-space: nowrap;
}

.sidebar .brand-text small {
    white-space: nowrap;
    letter-spacing: .1em;
}

.sidebar .brand-mark > svg {
    display: none;
}


/* =========================================================
   NAVIGATION ICONS
   ========================================================= */

.sidebar .nav a .ico {
    width: 22px;
    height: 22px;
    flex: 0 0 22px;
    fill: none;
    stroke: currentColor;
}

.sidebar .nav a span {
    min-width: 0;
}


/* =========================================================
   CERTIFICATE REQUESTS
   Smaller text + compact height
   ========================================================= */

.sidebar .nav a[href="certificate-request.php"] {
    min-height: 48px;
    padding-top: 10px;
    padding-bottom: 10px;
}

.sidebar .nav a[href="certificate-request.php"] span {
    font-size: 14px;
    line-height: 1.2;
    white-space: nowrap;
}


/* =========================================================
   NAVIGATION HEADINGS
   ========================================================= */

.sidebar .nav-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 14px 12px 4px;
    padding-top: 14px;
    font-size: 9px;
    font-weight: 600;
    letter-spacing: .18em;
    text-transform: uppercase;
    color: var(--gold-deep, #8F6A24);
}

.sidebar .nav-heading::after {
    content: "";
    flex: 1;
    height: 1px;
    background: linear-gradient(
        90deg,
        rgba(184, 138, 58, .5),
        transparent
    );
}


/* =========================================================
   RESPONSIVE
   ========================================================= */

@media (max-width: 768px) {

    .sidebar .nav a[href="certificate-request.php"] {
        min-height: 46px;
        padding-top: 9px;
        padding-bottom: 9px;
    }

    .sidebar .nav a[href="certificate-request.php"] span {
        font-size: 13px;
        line-height: 1.15;
        white-space: nowrap;
    }
}

/* =========================================================
   MESSAGES BADGE (updated live by chat-widget.js)
   ========================================================= */

.sidebar .nav a .sidebar-message-badge{display:inline-flex;align-items:center;justify-content:center;min-width:21px;height:21px;margin-left:auto;padding:0 6px;border-radius:999px;background:#B58B2A;color:#FFFEFA;font-size:10px;line-height:1;font-weight:800;box-sizing:border-box}
.sidebar .nav a .sidebar-message-badge[hidden]{display:none !important}
.sidebar .nav a.active .sidebar-message-badge{background:#3B2A1F;color:#FFF9ED}


/* =========================================================
   PINNED SIDEBAR (desktop)
   The sidebar stays in place while the page scrolls. It is exactly
   one screen tall; if the menu is longer than the screen, the menu
   itself scrolls INSIDE the sidebar.

   The class "sidebar-pinned" is added by the script below ONLY when
   the theme stylesheet has not already fixed the sidebar in place,
   so a layout that already works is never disturbed.
   ========================================================= */

@media (min-width: 901px) {

    .sidebar.parishioner-sidebar.sidebar-pinned {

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


<aside class="sidebar parishioner-sidebar" id="parishionerSidebar">

    <!-- =====================================================
         BRAND
         ===================================================== -->

    <a class="brand" href="dashboard.php">

        <span class="brand-mark">

            <svg
                width="28"
                height="28"
                viewBox="0 0 64 64"
                aria-hidden="true"
            >
                <path
                    fill-rule="evenodd"
                    d="M31 2h2v10h-2zM28 5h8v2h-8zM32 14l11 12v6h13v26H8V32h13v-6zM28 58V48a4 4 0 0 1 8 0v10zM32 31a3 3 0 1 0 0 6 3 3 0 1 0 0-6zM13 40h4v8h-4zM47 40h4v8h-4z"
                />

            </svg>

        </span>


        <span class="brand-text">

            <strong>Smart Parish</strong>

            <small>
                Parishioner portal
            </small>

        </span>

    </a>


    <!-- =====================================================
         NAVIGATION
         ===================================================== -->

    <nav class="nav">


        <!-- DASHBOARD -->

        <?= $link(
            'dashboard.php',
            'home',
            'Dashboard',
            $page === 'dashboard.php'
        ) ?>



        <!-- =================================================
             PARISH SERVICES
             ================================================= -->

        <div class="nav-heading">
            Parish services
        </div>




        <!-- BOOK SERVICE -->

        <?= $link(
            'book-service.php',
            'book',
            'Book Service',
            $page === 'book-service.php'
        ) ?>


        <!-- RESOURCES -->

        <?= $link(
            'resources.php',
            'resources',
            'Resources',
            $page === 'resources.php'
        ) ?>


        <!-- GUIDELINES -->

        <?= $link(
            'guidelines.php',
            'rules',
            'Guidelines',
            $page === 'guidelines.php'
        ) ?>


        <!-- MY APPOINTMENTS -->

        <?= $link(
            'my-appointments.php',
            'clock',
            'My Appointments',
            in_array(
                $page,
                [
                    'my-appointments.php',
                    'appointment-details.php'
                ],
                true
            )
        ) ?>



        <!-- =================================================
             PARISH LIFE
             ================================================= -->

        <div class="nav-heading">
            Parish life
        </div>


        <!-- CALENDAR -->

        <?= $link(
            'calendar.php',
            'calendar',
            'Calendar',
            $page === 'calendar.php'
        ) ?>


        <!-- ANNOUNCEMENTS -->

        <?= $link(
            'announcements.php',
            'megaphone',
            'Announcements',
            in_array(
                $page,
                [
                    'announcements.php',
                    'announcement-details.php'
                ],
                true
            )
        ) ?>


        <!-- MESSAGES
             The badge is ALWAYS rendered (hidden when 0) so chat-widget.js
             can find #sidebarMsgBadge and update it live. -->

        <a class="<?= $page === 'messages.php' ? 'active' : '' ?>" href="messages.php">
            <?= nav_icon('message') ?>
            <span>Messages</span>
            <span
                id="sidebarMsgBadge"
                class="sidebar-message-badge"
                <?= $parishionerUnreadMessages > 0 ? '' : 'hidden' ?>
            ><?= $parishionerUnreadMessages > 99 ? '99+' : $parishionerUnreadMessages ?></span>
        </a>


        <!-- NOTIFICATIONS -->

        <?= $link(
            'notifications.php',
            'bell',
            'Notifications',
            $page === 'notifications.php'
        ) ?>



        <!-- =================================================
             ACCOUNT
             ================================================= -->

        <div class="nav-heading">
            Account
        </div>


        <!-- PROFILE -->

        <?= $link(
            'profile.php',
            'user',
            'Profile',
            $page === 'profile.php'
        ) ?>


        <!-- LOGOUT -->

        <?= $link(
            'logout.php',
            'logout',
            'Logout',
            false,
            'bottom'
        ) ?>


    </nav>


    <!-- =====================================================
         SIDEBAR VERSE
         ===================================================== -->

    <div class="sidebar-verse">

        “For where two or three are gathered in my name,
        there am I in the midst of them.”

        <cite>
            Matthew 18:20
        </cite>

    </div>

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

    var sidebar = document.getElementById('parishionerSidebar');

    if (!sidebar) {
        return;
    }

    var KEY = 'smartParishParishionerSidebarScroll';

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
        var active = sidebar.querySelector('.nav a.active');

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

    /* Save right before navigating to another page. */
    sidebar.addEventListener('click', function (event) {
        if (event.target.closest('a')) {
            save();
        }
    });

})();
</script>

<?php
/* =========================================================
   FLOATING MESSAGE BUBBLE
   Placed after </aside> so the fixed-position widget is not
   affected by the sidebar's layout. It hides itself on
   messages.php, which already has the full chat.
   ========================================================= */
include __DIR__ . '/chat_widget.php';
?>