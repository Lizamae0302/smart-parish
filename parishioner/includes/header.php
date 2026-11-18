<?php

$displayName = (string)($u['full_name'] ?? 'Parishioner');

$initial = strtoupper(
    substr(
        trim($displayName),
        0,
        1
    )
) ?: 'P';


// Optional per-page subtitle:
// set $pageSubtitle before including this file to override.


// Optional Bible verse override:
// set:
// $pageVerse = [
//     'text' => '...',
//     'ref'  => 'Book 1:1'
// ];
// before including this file.


$heroSub =
    $pageSubtitle
    ?? ($heroLines[basename($_SERVER['PHP_SELF'])] ?? '');


// ==========================================================
// AUTOMATIC VERSE FOR EVERY PAGE
// ==========================================================

$currentPage = basename($_SERVER['PHP_SELF']);


$pageVerses = [

    'dashboard.php' => [
        'text' => 'I was glad when they said unto me, Let us go into the house of the LORD.',
        'ref'  => 'Psalm 122:1'
    ],

    'certificate-request.php' => [
        'text' => 'Fear not: for I have redeemed thee, I have called thee by thy name; thou art mine.',
        'ref'  => 'Isaiah 43:1'
    ],

    'certificate-details.php' => [
        'text' => 'Rejoice, because your names are written in heaven.',
        'ref'  => 'Luke 10:20'
    ],

    'my-appointments.php' => [
        'text' => 'To every thing there is a season, and a time to every purpose under the heaven.',
        'ref'  => 'Ecclesiastes 3:1'
    ],

    'appointment-details.php' => [
        'text' => 'My times are in thy hand.',
        'ref'  => 'Psalm 31:15'
    ],

    'book-service.php' => [
        'text' => 'Ask, and it shall be given you; seek, and ye shall find; knock, and it shall be opened unto you.',
        'ref'  => 'Matthew 7:7'
    ],

    'notifications.php' => [
        'text' => 'Thy word is a lamp unto my feet, and a light unto my path.',
        'ref'  => 'Psalm 119:105'
    ],

    'announcements.php' => [
        'text' => 'Sing unto the LORD, bless his name; shew forth his salvation from day to day.',
        'ref'  => 'Psalm 96:2'
    ],

    'announcement-details.php' => [
        'text' => 'As cold waters to a thirsty soul, so is good news from a far country.',
        'ref'  => 'Proverbs 25:25'
    ],

    'profile.php' => [
        'text' => 'I will praise thee; for I am fearfully and wonderfully made.',
        'ref'  => 'Psalm 139:14'
    ],

];


// ==========================================================
// FALLBACK VERSES
// ==========================================================

$verseFallback = [

    [
        'text' => 'The LORD is my shepherd; I shall not want.',
        'ref'  => 'Psalm 23:1'
    ],

    [
        'text' => 'Be still, and know that I am God.',
        'ref'  => 'Psalm 46:10'
    ],

    [
        'text' => 'I can do all things through Christ which strengtheneth me.',
        'ref'  => 'Philippians 4:13'
    ],

    [
        'text' => 'Let all your things be done with charity.',
        'ref'  => '1 Corinthians 16:14'
    ],

    [
        'text' => 'Come unto me, all ye that labour and are heavy laden, and I will give you rest.',
        'ref'  => 'Matthew 11:28'
    ],

];


if (empty($pageVerse['text'])) {

    $pageVerse =
        $pageVerses[$currentPage]
        ?? $verseFallback[
            crc32($currentPage) % count($verseFallback)
        ];
}


// ==========================================================
// UNREAD NOTIFICATIONS
// ==========================================================

$unreadCount = 0;

try {

    if (
        isset($pdo)
        && $pdo instanceof PDO
        && !empty($u['id'])
    ) {

        $hdrQuery = $pdo->prepare(
            'SELECT COUNT(*)
             FROM notifications
             WHERE user_id = ?
             AND is_read = 0'
        );

        $hdrQuery->execute([
            (int)$u['id']
        ]);

        $unreadCount =
            (int)$hdrQuery->fetchColumn();

    }

} catch (Throwable $hdrError) {

    // Bell simply shows no badge.

}

?>


<style>

/* ==========================================================
   PARISHIONER HEADER
   ========================================================== */

.parishioner-topbar {
    position: relative;
}


/* ==========================================================
   EMBLEM
   ========================================================== */

.parishioner-topbar .hero-emblem {

    width: 76px;
    height: 80px;

    flex: none;

    color: #E4D3A2;

    opacity: .95;

    filter:
        drop-shadow(
            0 2px 8px rgba(0,0,0,.35)
        );
}


.parishioner-topbar .hero-sub {
    max-width: 620px;
}


/* ==========================================================
   BIBLE VERSE
   ========================================================== */

.parishioner-topbar .hero-verse {

    display: flex;

    align-items: baseline;

    flex-wrap: wrap;

    gap: 4px 8px;

    max-width: 640px;

    margin-top: 14px;

    line-height: 1.5;
}


.parishioner-topbar .verse-ornament {

    flex: none;

    color: #E4D3A2;

    font-size: 14px;
}


.parishioner-topbar .verse-quote {

    font-family:
        Georgia,
        "Times New Roman",
        serif;

    font-style: italic;

    font-size: 15px;

    color:
        rgba(
            255,
            255,
            255,
            .86
        );
}


.parishioner-topbar .verse-reference {

    color: #E4D3A2;

    font-size: 14px;

    font-weight: 600;

    white-space: nowrap;
}


/* ==========================================================
   DESKTOP TITLE LAYOUT
   ========================================================== */

@media (min-width: 761px) {

    .parishioner-topbar
    .parishioner-title-group {

        display: grid;

        grid-template-columns:
            auto
            minmax(0, 1fr);

        column-gap: 20px;

        align-items: center;

        min-width: 0;
    }


    .parishioner-topbar
    .parishioner-title-group
    > :not(.hero-emblem):not(.mobile-toggle) {

        grid-column: 2;
    }


    .parishioner-topbar
    .parishioner-title-group
    > .hero-emblem {

        grid-column: 1;

        grid-row: 1 / span 4;
    }

}


/* ==========================================================
   GOLD ORNAMENT LINE
   ========================================================== */

.parishioner-topbar .hero-ornament {

    position: relative;

    display: block;

    width:
        min(
            300px,
            70%
        );

    height: 1px;

    margin-top: 20px;

    background:
        linear-gradient(
            90deg,
            transparent,
            #E4D3A2 18%,
            #E4D3A2 82%,
            transparent
        );
}


.parishioner-topbar .hero-ornament i {

    position: absolute;

    left: 50%;
    top: 50%;

    width: 8px;
    height: 8px;

    background: #E4D3A2;

    transform:
        translate(
            -50%,
            -50%
        )
        rotate(45deg);

    box-shadow:
        -18px 0 0 -2px #E4D3A2,
        18px 0 0 -2px #E4D3A2;
}


/* ==========================================================
   BELL + USER AREA
   ========================================================== */

.parishioner-topbar .topbar-tools {

    display: flex;

    align-items: center;

    flex: none;
}


/* ==========================================================
   NOTIFICATION BELL
   ========================================================== */

.parishioner-topbar .bell {

    position: relative;

    display: grid;

    place-items: center;

    width: 44px;
    height: 44px;

    margin-right: 14px;

    border-radius: 50%;

    color: #fff;

    text-decoration: none;
}


.parishioner-topbar .bell:hover {

    background:
        rgba(
            255,
            255,
            255,
            .14
        );
}


.parishioner-topbar .bell svg {

    width: 26px;
    height: 26px;
}


/* ==========================================================
   NOTIFICATION BADGE
   ========================================================== */

.parishioner-topbar .bell b {

    position: absolute;

    top: 1px;
    right: -2px;

    min-width: 19px;
    height: 19px;

    padding: 0 5px;

    border:
        1.5px solid
        rgba(
            255,
            255,
            255,
            .85
        );

    border-radius: 999px;

    background:
        linear-gradient(
            135deg,
            #D9B15A,
            #B88A3A
        );

    color: #fff;

    font:
        700
        11px/16px
        "EB Garamond",
        Georgia,
        serif;

    text-align: center;
}


/* ==========================================================
   USER CHIP
   ========================================================== */

.parishioner-topbar
.parishioner-user-chip {

    flex: none;

    color: inherit;

    text-decoration: none;

    cursor: pointer;

    transition:
        transform .18s ease,
        box-shadow .18s ease,
        background .18s ease;
}


.parishioner-topbar
.parishioner-user-chip:hover {

    text-decoration: none;

    transform: translateY(-1px);

    box-shadow:
        0 7px 18px
        rgba(59, 42, 31, .13);
}


.parishioner-topbar
.parishioner-user-chip:active {

    transform: translateY(0);
}


.parishioner-topbar
.parishioner-user-chip:focus-visible {

    outline: 3px solid rgba(212, 175, 55, .42);

    outline-offset: 3px;
}


.parishioner-topbar
.parishioner-display-name {

    font-weight: 600;

    font-size: 16px;

    white-space: nowrap;

    color: #2E1F14;
}


/* ==========================================================
   MOBILE VIEW
   ========================================================== */

@media (max-width: 760px) {


    /* ======================================================
       HEADER
       ====================================================== */

    .parishioner-topbar {

        position: relative !important;

    }


    /* ======================================================
       TITLE AREA

       IMPORTANT:
       Reserve space on the right so the title cannot
       overlap the bell and profile picture.
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group {

        width: 100% !important;

        max-width: 100% !important;

        min-width: 0 !important;

        padding-right: 105px !important;

        box-sizing: border-box !important;

    }


    /* ======================================================
       HIDE DESKTOP EMBLEM + CHEVRON
       ====================================================== */

    .parishioner-topbar
    .hero-emblem,

    .parishioner-topbar
    .hero-chevron {

        display: none !important;

    }


    /* ======================================================
       EYEBROW
       "PARISHIONER DASHBOARD"
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group
    .eyebrow {

        display: block;

        width: 100%;

        max-width: 100%;

        margin: 0;

        padding: 0;

        font-size: 11px !important;

        line-height: 1.25 !important;

        letter-spacing: 2.6px !important;

        white-space: normal !important;

        overflow-wrap: break-word;

        word-break: normal;

    }


    /* ======================================================
       MAIN TITLE
       "WELCOME, KANNA."
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group
    h1 {

        display: block;

        width: 100%;

        max-width: 100%;

        margin-top: 7px !important;

        margin-right: 0 !important;

        margin-bottom: 0 !important;

        padding: 0 !important;

        font-size:
            clamp(
                34px,
                8.5vw,
                45px
            ) !important;

        line-height: 1 !important;

        letter-spacing: -1px !important;

        white-space: normal !important;

        overflow-wrap: normal;

        word-break: normal;

    }


    /* ======================================================
       SUBTITLE / VERSE / ORNAMENT
       These can use the full header width below the title.
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group
    .hero-sub,

    .parishioner-topbar
    .parishioner-title-group
    .hero-verse,

    .parishioner-topbar
    .parishioner-title-group
    .hero-ornament {

        grid-column: 1 / -1;

    }


    .parishioner-topbar
    .hero-sub {

        margin-top: 8px;

        font-size: 14px;

        line-height: 1.45;

    }


    .parishioner-topbar
    .hero-verse {

        max-width: 100%;

        margin-top: 26px;

        gap: 3px 6px;

        line-height: 1.45;

    }


    .parishioner-topbar
    .verse-ornament {

        font-size: 12px;

    }


    .parishioner-topbar
    .verse-quote {

        font-size: 13px;

        line-height: 1.5;

    }


    .parishioner-topbar
    .verse-reference {

        font-size: 13px;

        line-height: 1.4;

    }


    .parishioner-topbar
    .hero-ornament {

        width: min(280px, 82%);

        margin-top: 15px;

    }


    /* ======================================================
       BELL + PROFILE
       UPPER RIGHT
       ====================================================== */

    .parishioner-topbar
    .topbar-tools {

        position: absolute !important;

        top: 18px !important;

        right: 14px !important;

        left: auto !important;

        bottom: auto !important;

        display: flex !important;

        flex-direction: row !important;

        align-items: center !important;

        justify-content: flex-end !important;

        gap: 5px !important;

        width: auto !important;

        height: auto !important;

        margin: 0 !important;

        padding: 0 !important;

        transform: none !important;

        z-index: 100 !important;

    }


    /* ======================================================
       BELL
       ====================================================== */

    .parishioner-topbar
    .bell {

        position: relative;

        display: grid !important;

        place-items: center;

        width: 40px !important;

        height: 40px !important;

        min-width: 40px !important;

        margin: 0 !important;

        padding: 0 !important;

        border-radius: 50%;

        color: #fff;

    }


    .parishioner-topbar
    .bell svg {

        width: 23px !important;

        height: 23px !important;

    }


    /* ======================================================
       PROFILE CIRCLE
       ====================================================== */

    .parishioner-topbar
    .parishioner-user-chip {

        display: flex !important;

        align-items: center !important;

        justify-content: center !important;

        gap: 0 !important;

        width: 46px !important;

        height: 46px !important;

        min-width: 46px !important;

        min-height: 46px !important;

        margin: 0 !important;

        padding: 0 !important;

        border-radius: 50% !important;

        background: transparent !important;

    }


    /* ======================================================
       PROFILE IMAGE / INITIAL
       ====================================================== */

    .parishioner-topbar
    .parishioner-user-chip
    .user-avatar {

        display: flex;

        align-items: center;

        justify-content: center;

        width: 46px !important;

        height: 46px !important;

        min-width: 46px !important;

        max-width: 46px !important;

        margin: 0 !important;

        padding: 0 !important;

        border-radius: 50% !important;

        object-fit: cover;

        box-sizing: border-box;

    }


    /* ======================================================
       HIDE NAME ON MOBILE
       ====================================================== */

    .parishioner-topbar
    .parishioner-display-name {

        display: none !important;

    }

}


/* ==========================================================
   SMALL PHONES
   ========================================================== */

@media (max-width: 480px) {


    /* ======================================================
       RESERVE SMALLER BUT SAFE ICON AREA
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group {

        padding-right: 94px !important;

    }


    /* ======================================================
       SMALLER EYEBROW
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group
    .eyebrow {

        font-size: 9.5px !important;

        line-height: 1.25 !important;

        letter-spacing: 2.1px !important;

    }


    /* ======================================================
       SMALLER MAIN TITLE
       ====================================================== */

    .parishioner-topbar
    .parishioner-title-group
    h1 {

        margin-top: 6px !important;

        font-size:
            clamp(
                30px,
                8.5vw,
                39px
            ) !important;

        line-height: 1 !important;

        letter-spacing: -.7px !important;

    }


    /* ======================================================
       ICON POSITION
       ====================================================== */

    .parishioner-topbar
    .topbar-tools {

        top: 15px !important;

        right: 12px !important;

        gap: 3px !important;

    }


    /* ======================================================
       SMALLER BELL
       ====================================================== */

    .parishioner-topbar
    .bell {

        width: 36px !important;

        height: 36px !important;

        min-width: 36px !important;

    }


    .parishioner-topbar
    .bell svg {

        width: 21px !important;

        height: 21px !important;

    }


    /* ======================================================
       SMALLER PROFILE
       ====================================================== */

    .parishioner-topbar
    .parishioner-user-chip {

        width: 42px !important;

        height: 42px !important;

        min-width: 42px !important;

        min-height: 42px !important;

    }


    .parishioner-topbar
    .parishioner-user-chip
    .user-avatar {

        width: 42px !important;

        height: 42px !important;

        min-width: 42px !important;

        max-width: 42px !important;

    }


    /* ======================================================
       VERSE
       ====================================================== */

    .parishioner-topbar
    .hero-verse {

        margin-top: 24px;

    }


    .parishioner-topbar
    .verse-quote {

        font-size: 12.5px;

    }


    .parishioner-topbar
    .verse-reference {

        font-size: 12.5px;

    }

}


/* ==========================================================
   VERY SMALL PHONES
   ========================================================== */

@media (max-width: 380px) {


    .parishioner-topbar
    .parishioner-title-group {

        padding-right: 86px !important;

    }


    .parishioner-topbar
    .parishioner-title-group
    .eyebrow {

        font-size: 8.5px !important;

        letter-spacing: 1.6px !important;

    }


    .parishioner-topbar
    .parishioner-title-group
    h1 {

        font-size:
            clamp(
                28px,
                8vw,
                35px
            ) !important;

        letter-spacing: -.5px !important;

    }


    .parishioner-topbar
    .topbar-tools {

        right: 9px !important;

        gap: 2px !important;

    }


    .parishioner-topbar
    .bell {

        width: 33px !important;

        height: 33px !important;

        min-width: 33px !important;

    }


    .parishioner-topbar
    .bell svg {

        width: 19px !important;

        height: 19px !important;

    }


    .parishioner-topbar
    .parishioner-user-chip {

        width: 38px !important;

        height: 38px !important;

        min-width: 38px !important;

        min-height: 38px !important;

    }


    .parishioner-topbar
    .parishioner-user-chip
    .user-avatar {

        width: 38px !important;

        height: 38px !important;

        min-width: 38px !important;

        max-width: 38px !important;

    }

}

</style>



<!-- ==========================================================
     HEADER
     ========================================================== -->

<header class="topbar parishioner-topbar">


    <!-- ======================================================
         LEFT / MAIN CONTENT
         ====================================================== -->

    <div class="parishioner-title-group">


        <!-- MOBILE MENU -->

        <button
            class="btn light mobile-toggle"
            type="button"
            data-nav-toggle
            aria-label="Open navigation menu"
            aria-expanded="false"
        >
            ☰
        </button>



        <!-- DECORATIVE PARISH EMBLEM -->

        <svg
            class="hero-emblem"
            width="76"
            height="96"
            viewBox="0 0 100 100"
            aria-hidden="true"
        >

            <defs>

                <g id="hl">

                    <ellipse
                        cx="50"
                        cy="9"
                        rx="7"
                        ry="3"
                    />

                </g>

            </defs>


            <g
                fill="currentColor"
                fill-opacity=".9"
            >

                <use
                    href="#hl"
                    transform="rotate(-40 50 50) rotate(-28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(-65 50 50) rotate(-28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(-90 50 50) rotate(-28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(-115 50 50) rotate(-28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(-140 50 50) rotate(-28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(-165 50 50) rotate(-28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(40 50 50) rotate(28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(65 50 50) rotate(28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(90 50 50) rotate(28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(115 50 50) rotate(28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(140 50 50) rotate(28 50 9)"
                />

                <use
                    href="#hl"
                    transform="rotate(165 50 50) rotate(28 50 9)"
                />

            </g>


            <g fill="currentColor">

                <rect
                    x="48"
                    y="24"
                    width="4"
                    height="46"
                    rx="1"
                />

                <rect
                    x="38"
                    y="35"
                    width="24"
                    height="4"
                    rx="1"
                />

            </g>

        </svg>



        <!-- EYEBROW -->

        <div class="eyebrow">

            <?= e(
                $eyebrow
                ?? 'Parishioner Portal'
            ) ?>

        </div>



        <!-- PAGE TITLE -->

        <h1>

            <?= e(
                $pageTitle
                ?? 'Smart Parish'
            ) ?>

        </h1>



        <!-- OPTIONAL SUBTITLE -->

        <?php if ($heroSub !== ''): ?>

            <p class="hero-sub">

                <?= e($heroSub) ?>

            </p>

        <?php endif; ?>



        <!-- BIBLE VERSE -->

        <?php if (!empty($pageVerse['text'])): ?>


            <div class="hero-verse">


                <span
                    class="verse-ornament"
                    aria-hidden="true"
                >
                    ✦
                </span>


                <span class="verse-quote">

                    “<?= e($pageVerse['text']) ?>”

                </span>


                <?php if (!empty($pageVerse['ref'])): ?>

                    <span class="verse-reference">

                        — <?= e($pageVerse['ref']) ?>

                    </span>

                <?php endif; ?>


            </div>


        <?php endif; ?>



        <!-- GOLD DECORATIVE LINE -->

        <span
            class="hero-ornament"
            aria-hidden="true"
        >
            <i></i>
        </span>


    </div>



    <!-- ======================================================
         UPPER-RIGHT ICONS
         ====================================================== -->

    <div class="topbar-tools">


        <!-- NOTIFICATION BELL -->

        <a
            class="bell"
            href="notifications.php"
            aria-label="Notifications<?= $unreadCount ? ' (' . $unreadCount . ' unread)' : '' ?>"
        >

            <svg
                width="26"
                height="26"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.6"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >

                <path
                    d="M6 17v-6a6 6 0 0 1 12 0v6l1.5 2h-15z"
                />

                <path
                    d="M10 21h4"
                />

            </svg>


            <?php if ($unreadCount > 0): ?>

                <b>

                    <?= $unreadCount > 9
                        ? '9+'
                        : $unreadCount ?>

                </b>

            <?php endif; ?>


        </a>



        <!-- PROFILE -->

        <a
            href="profile.php"
            class="user-chip parishioner-user-chip"
            title="View my profile"
            aria-label="View my profile"
        >


            <?php if (!empty($u['profile_image'])): ?>


                <img
                    class="user-avatar"
                    src="../<?= e($u['profile_image']) ?>"
                    alt="<?= e($displayName) ?>"
                    onerror="
                        this.hidden=true;
                        this.nextElementSibling.hidden=false
                    "
                >


                <span
                    class="user-avatar user-avatar-fallback"
                    hidden
                >
                    <?= e($initial) ?>
                </span>


            <?php else: ?>


                <span
                    class="user-avatar user-avatar-fallback"
                >
                    <?= e($initial) ?>
                </span>


            <?php endif; ?>



            <!-- USER NAME -->

            <span class="parishioner-display-name">

                <?= e($displayName) ?>

            </span>


        </a>


    </div>


    <?php
    /*
        The large vector chalice (.hero-art) was removed.
        The banner photo already shows a chalice.
    */
    ?>


</header>