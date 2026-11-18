<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Smart Parish - Admin Floating Chat Widget
|--------------------------------------------------------------------------
*/

$currentPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));

/*
|--------------------------------------------------------------------------
| Do not show the floating widget on the full Messages page
|--------------------------------------------------------------------------
*/

if ($currentPage === 'messages.php') {
    return;
}


/*
|--------------------------------------------------------------------------
| Current user
|--------------------------------------------------------------------------
*/

$chatWidgetUser = null;

if (function_exists('current_user')) {
    try {
        $chatWidgetUser = current_user();
    } catch (Throwable $e) {
        $chatWidgetUser = null;
    }
}

if (!$chatWidgetUser || empty($chatWidgetUser['id'])) {
    return;
}

$chatWidgetUserId = (int)$chatWidgetUser['id'];

$chatWidgetName = trim(
    (string)($chatWidgetUser['full_name'] ?? '')
);

if ($chatWidgetName === '') {
    $chatWidgetName = trim(
        (string)($chatWidgetUser['name'] ?? '')
    );
}

if ($chatWidgetName === '') {
    $chatWidgetName = 'Administrator';
}


/*
|--------------------------------------------------------------------------
| Initials
|--------------------------------------------------------------------------
*/

$chatWidgetInitials = '';

$nameParts = preg_split(
    '/\s+/u',
    trim($chatWidgetName)
);

if (is_array($nameParts) && !empty($nameParts)) {

    $first = (string)($nameParts[0] ?? '');
    $last = (string)($nameParts[count($nameParts) - 1] ?? '');

    if ($first !== '') {
        $chatWidgetInitials .= mb_strtoupper(
            mb_substr($first, 0, 1)
        );
    }

    if ($last !== '' && $last !== $first) {
        $chatWidgetInitials .= mb_strtoupper(
            mb_substr($last, 0, 1)
        );
    }
}

if ($chatWidgetInitials === '') {
    $chatWidgetInitials = 'A';
}


/*
|--------------------------------------------------------------------------
| Escape helper
|--------------------------------------------------------------------------
*/

if (!function_exists('admin_chat_widget_h')) {

    function admin_chat_widget_h(mixed $value): string
    {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES,
            'UTF-8'
        );
    }
}


/*
|--------------------------------------------------------------------------
| Cache busting
|--------------------------------------------------------------------------
*/

$cssPath = __DIR__ . '/../../assets/css/chat-widget.css';
$jsPath  = __DIR__ . '/../../assets/js/chat-widget.js';

$cssVersion = is_file($cssPath)
    ? (string)filemtime($cssPath)
    : (string)time();

$jsVersion = is_file($jsPath)
    ? (string)filemtime($jsPath)
    : (string)time();

?>

<link
    rel="stylesheet"
    href="../assets/css/chat-widget.css?v=<?= admin_chat_widget_h($cssVersion) ?>"
>

<style>
/* ==========================================================
   ADMIN CHAT WIDGET COMPATIBILITY
   ========================================================== */

/*
 * The Admin widget must always float above the page.
 * It must never become part of .shell or .main layout.
 */

#cw {
    position: fixed !important;

    right: 22px !important;
    bottom: 22px !important;

    top: auto !important;
    left: auto !important;

    z-index: 10000 !important;

    width: auto !important;
    height: auto !important;

    min-width: 0 !important;
    min-height: 0 !important;

    margin: 0 !important;
    padding: 0 !important;

    display: flex !important;
    flex-direction: column !important;
    align-items: flex-end !important;

    gap: 12px !important;

    pointer-events: none;
}

#cw > * {
    pointer-events: auto;
}


/* ==========================================================
   FLOATING BUTTON
   ========================================================== */

#cwToggle {
    position: fixed !important;

    right: 22px !important;
    bottom: 22px !important;

    top: auto !important;
    left: auto !important;

    z-index: 10001 !important;

    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;

    width: 58px !important;
    height: 58px !important;

    min-width: 58px !important;
    min-height: 58px !important;

    margin: 0 !important;
    padding: 0 !important;

    color: #FFFEFA !important;
    background: #B58B2A !important;

    border: 1px solid #95701F !important;
    border-radius: 50% !important;

    box-shadow:
        0 10px 28px rgba(59, 42, 31, .28) !important;

    font-family: inherit !important;
    font-size: 22px !important;

    cursor: pointer !important;

    transition:
        background .15s ease,
        transform .15s ease,
        box-shadow .15s ease;
}

#cwToggle:hover {
    background: #95701F !important;

    transform: translateY(-2px);
}

#cwToggle:active {
    transform: translateY(0);
}


/* ==========================================================
   UNREAD BADGE
   ========================================================== */

#cwToggle .cw-badge {
    position: absolute !important;

    top: -5px !important;
    right: -5px !important;

    display: inline-flex;
    align-items: center;
    justify-content: center;

    min-width: 22px;
    height: 22px;

    padding: 0 6px;

    color: #FFFFFF;
    background: #C0392B;

    border: 2px solid #FFFEFA;
    border-radius: 999px;

    font-size: 11px;
    font-weight: 800;

    box-sizing: border-box;
}

#cwToggle .cw-badge[hidden] {
    display: none !important;
}


/* ==========================================================
   CHAT PANEL
   ========================================================== */

#cwPanel {
    position: fixed !important;

    right: 22px !important;
    bottom: 92px !important;

    top: auto !important;
    left: auto !important;

    z-index: 10000 !important;

    display: flex;
    flex-direction: column;

    width: 380px !important;
    max-width: calc(100vw - 44px) !important;

    height: 540px !important;
    max-height: calc(100vh - 120px) !important;

    min-width: 0 !important;
    min-height: 0 !important;

    margin: 0 !important;
    padding: 0 !important;

    color: #3B2A1F;
    background: #FFFEFA;

    border: 1px solid #DFC56F !important;
    border-radius: 18px !important;

    box-shadow:
        0 20px 50px rgba(59, 42, 31, .28) !important;

    overflow: hidden !important;

    box-sizing: border-box !important;
}

#cwPanel[hidden] {
    display: none !important;
}


/* ==========================================================
   PANEL HEADER
   ========================================================== */

#cwPanel .cw-head {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;

    flex: 0 0 auto !important;

    gap: 10px !important;

    width: 100% !important;

    margin: 0 !important;
    padding: 12px 13px !important;

    color: #3B2A1F !important;

    background:
        linear-gradient(
            135deg,
            #F6E8C8,
            #FFF9ED
        ) !important;

    border-bottom: 1px solid #DFC56F !important;

    box-sizing: border-box !important;
}

#cwPanel .cw-title {
    flex: 1 1 auto;

    min-width: 0;
}

#cwPanel .cw-title strong {
    display: block;

    overflow: hidden;

    color: #3B2A1F;

    font-size: 14px;
    font-weight: 800;

    text-overflow: ellipsis;
    white-space: nowrap;
}

#cwPanel .cw-title small {
    display: block;

    margin-top: 2px;

    overflow: hidden;

    color: #755719;

    font-size: 10px;

    text-overflow: ellipsis;
    white-space: nowrap;
}


/* ==========================================================
   HEADER BUTTONS
   ========================================================== */

#cwPanel .cw-icon {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;

    flex: 0 0 31px !important;

    width: 31px !important;
    height: 31px !important;

    margin: 0 !important;
    padding: 0 !important;

    color: #594217 !important;
    background: transparent !important;

    border: 1px solid transparent !important;
    border-radius: 8px !important;

    font-size: 15px !important;

    text-decoration: none !important;

    cursor: pointer !important;
}

#cwPanel .cw-icon:hover {
    background: #F0DFA5 !important;

    border-color: #DFC56F !important;
}


/* ==========================================================
   CONVERSATION LIST
   ========================================================== */

#cwList {
    display: block;

    flex: 1 1 auto;

    width: 100%;

    min-width: 0;
    min-height: 0;

    overflow-x: hidden;
    overflow-y: auto;

    background: #FFFEFA;
}

#cwList[hidden] {
    display: none !important;
}

#cwList .cw-item {
    display: block;

    width: 100%;

    margin: 0;
    padding: 13px 15px;

    color: #3B2A1F;
    background: transparent;

    border: 0;
    border-bottom: 1px solid #F0DFA5;

    font: inherit;

    text-align: left;

    cursor: pointer;

    box-sizing: border-box;
}

#cwList .cw-item:hover {
    background: #FAF3D7;
}

#cwList .cw-item-name {
    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 8px;

    margin-bottom: 4px;

    font-size: 12px;
    font-weight: 800;
}

#cwList .cw-item-ref {
    display: block;

    margin-bottom: 4px;

    color: #95701F;

    font-size: 10px;
    font-weight: 700;
}

#cwList .cw-item-preview {
    display: block;

    overflow: hidden;

    color: #756B61;

    font-size: 11px;

    text-overflow: ellipsis;
    white-space: nowrap;
}


/* ==========================================================
   ACTIVE CHAT
   ========================================================== */

#cwChat {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;

    width: 100%;

    min-width: 0;
    min-height: 0;

    overflow: hidden;

    background: #FFFEFA;
}

#cwChat[hidden] {
    display: none !important;
}


/* ==========================================================
   MESSAGES
   ========================================================== */

#cwBody {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;

    width: 100%;

    min-width: 0;
    min-height: 0;

    gap: 10px;

    padding: 13px;

    overflow-x: hidden;
    overflow-y: auto;

    background: #FFF9ED;

    box-sizing: border-box;
}

#cwBody .cw-row {
    display: flex;

    width: 100%;
}

#cwBody .cw-row.mine {
    justify-content: flex-end;
}

#cwBody .cw-row.theirs {
    justify-content: flex-start;
}

#cwBody .cw-bubble {
    position: relative;

    width: auto;
    max-width: 82%;

    padding: 9px 11px;

    color: #3B2A1F;
    background: #FFFFFF;

    border: 1px solid #E7CF82;

    border-radius:
        5px 13px 13px 13px;

    overflow-wrap: anywhere;

    box-sizing: border-box;
}

#cwBody .cw-row.mine .cw-bubble {
    background: #F6E8C8;

    border-color: #DFC56F;

    border-radius:
        13px 5px 13px 13px;
}

#cwBody .cw-text {
    font-size: 11px;
    line-height: 1.5;
}

#cwBody .cw-meta {
    display: flex;
    align-items: center;

    gap: 4px;

    margin-top: 5px;

    color: #8A796A;

    font-size: 8px;
}

#cwBody .cw-row.mine .cw-meta {
    justify-content: flex-end;

    text-align: right;
}


/* ==========================================================
   ERROR
   ========================================================== */

#cwError {
    flex: 0 0 auto;

    width: 100%;

    padding: 7px 12px;

    color: #8E2A1F;
    background: #FBE9E6;

    border-top: 1px solid #F2CBC5;

    font-size: 10px;

    box-sizing: border-box;
}

#cwError[hidden] {
    display: none !important;
}


/* ==========================================================
   MESSAGE FORM
   ========================================================== */

#cwForm {
    display: flex;
    align-items: flex-end;

    flex: 0 0 auto;

    width: 100%;

    gap: 7px;

    margin: 0;
    padding: 9px 10px;

    background: #FFFEFA;

    border-top: 1px solid #E7CF82;

    box-sizing: border-box;
}

#cwInput {
    flex: 1 1 auto;

    width: 100%;

    min-width: 0;
    min-height: 39px;
    max-height: 90px;

    margin: 0;
    padding: 9px 10px;

    color: #3B2A1F;
    background: #FFFFFF;

    border: 1px solid #DFC56F;
    border-radius: 10px;

    outline: none;

    resize: none;

    box-sizing: border-box;

    font: inherit;
    font-size: 11px;
}

#cwInput:focus {
    border-color: #C9A646;

    box-shadow:
        0 0 0 3px rgba(201, 166, 70, .14);
}

#cwForm .cw-send {
    flex: 0 0 auto;

    height: 39px;

    margin: 0;
    padding: 0 14px;

    color: #FFFEFA;
    background: #B58B2A;

    border: 0;
    border-radius: 10px;

    font-family: inherit;
    font-size: 10px;
    font-weight: 800;

    cursor: pointer;
}

#cwForm .cw-send:hover {
    background: #95701F;
}


/* ==========================================================
   REACTION PICKER
   ========================================================== */

#cwPicker {
    position: fixed !important;

    z-index: 10050 !important;

    display: flex;
    align-items: center;

    gap: 3px;

    width: auto !important;
    height: auto !important;

    margin: 0 !important;
    padding: 6px !important;

    background: #FFFEFA !important;

    border: 1px solid #E7CF82 !important;
    border-radius: 999px !important;

    box-shadow:
        0 8px 25px rgba(59, 42, 31, .22) !important;
}

#cwPicker[hidden] {
    display: none !important;
}

#cwPicker button {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    width: 33px;
    height: 33px;

    margin: 0;
    padding: 0;

    background: transparent;

    border: 0;
    border-radius: 50%;

    font-size: 17px;

    cursor: pointer;
}

#cwPicker button:hover,
#cwPicker button.active {
    background: #F6E8C8;

    transform: scale(1.1);
}


/* ==========================================================
   MOBILE
   ========================================================== */

@media (max-width: 520px) {

    #cw {
        right: 14px !important;
        bottom: 14px !important;
    }

    #cwToggle {
        right: 14px !important;
        bottom: 14px !important;

        width: 54px !important;
        height: 54px !important;

        min-width: 54px !important;
        min-height: 54px !important;
    }

    #cwPanel {
        right: 14px !important;
        bottom: 80px !important;

        width: calc(100vw - 28px) !important;
        max-width: calc(100vw - 28px) !important;

        height: min(
            540px,
            calc(100vh - 100px)
        ) !important;

        max-height: calc(100vh - 100px) !important;

        border-radius: 15px !important;
    }

    #cwBody .cw-bubble {
        max-width: 88%;
    }
}
</style>


<!-- =========================================================
     ADMIN FLOATING CHAT
     ========================================================= -->

<div
    class="cw"
    id="cw"
    data-api="chat_api.php"
    data-user-id="<?= (int)$chatWidgetUserId ?>"
    data-user-name="<?= admin_chat_widget_h($chatWidgetName) ?>"
    data-sub="Admin ↔ Parishioner"
>


    <!-- =====================================================
         CHAT PANEL
         ===================================================== -->

    <section
        class="cw-panel cw-widget"
        id="cwPanel"
        aria-hidden="true"
        hidden
    >


        <!-- =================================================
             HEADER
             ================================================= -->

        <header class="cw-head">

            <div class="cw-title">

                <strong>
                    Messages
                </strong>

                <small id="cwSub">
                    Admin ↔ Parishioner
                </small>

            </div>


            <a
                href="messages.php"
                class="cw-icon"
                title="Open Messages page"
                aria-label="Open Messages page"
            >
                ↗
            </a>


            <button
                type="button"
                class="cw-icon"
                id="cwClose"
                title="Close"
                aria-label="Close messages"
            >
                ×
            </button>

        </header>


        <!-- =================================================
             CONVERSATION LIST
             ================================================= -->

        <div
            class="cw-list"
            id="cwList"
        >

            <div class="cw-loading">
                Loading conversations...
            </div>

        </div>


        <!-- =================================================
             ACTIVE CHAT
             ================================================= -->

        <div
            class="cw-chat cw-thread"
            id="cwChat"
            hidden
        >

            <div
                class="cw-body"
                id="cwBody"
                aria-live="polite"
            >

                <div class="cw-loading">
                    Loading messages...
                </div>

            </div>


            <div
                class="cw-error"
                id="cwError"
                hidden
            ></div>


            <form
                class="cw-form"
                id="cwForm"
                autocomplete="off"
            >

                <?php if (function_exists('csrf_field')): ?>

                    <?= csrf_field() ?>

                <?php endif; ?>


                <input
                    type="hidden"
                    name="conversation_id"
                    id="cwConversationId"
                    value=""
                >


                <textarea
                    name="message"
                    id="cwInput"
                    rows="1"
                    maxlength="2000"
                    placeholder="Type your message..."
                    aria-label="Type your message"
                ></textarea>


                <button
                    type="submit"
                    class="cw-send"
                    id="cwSend"
                >
                    Send
                </button>

            </form>

        </div>

    </section>


    <!-- =====================================================
         FLOATING BUTTON
         ===================================================== -->

    <button
        type="button"
        class="cw-toggle cw-fab"
        id="cwToggle"
        aria-label="Open messages"
        aria-controls="cwPanel"
        aria-expanded="false"
    >

        <span
            class="cw-toggle-icon cw-fab-icon"
            aria-hidden="true"
        >
            💬
        </span>


        <span
            class="cw-badge"
            id="cwBadge"
            hidden
        >
            0
        </span>

    </button>

</div>


<!-- =========================================================
     REACTION PICKER
     ========================================================= -->

<div
    class="cw-picker"
    id="cwPicker"
    hidden
>

    <button
        type="button"
        data-reaction="like"
        title="Like"
        aria-label="Like"
    >
        👍
    </button>

    <button
        type="button"
        data-reaction="love"
        title="Love"
        aria-label="Love"
    >
        ❤️
    </button>

    <button
        type="button"
        data-reaction="happy"
        title="Happy"
        aria-label="Happy"
    >
        😊
    </button>

    <button
        type="button"
        data-reaction="wow"
        title="Wow"
        aria-label="Wow"
    >
        😮
    </button>

    <button
        type="button"
        data-reaction="sad"
        title="Sad"
        aria-label="Sad"
    >
        😢
    </button>

    <button
        type="button"
        data-reaction="pray"
        title="Pray"
        aria-label="Pray"
    >
        🙏
    </button>

</div>


<script
    src="../assets/js/chat-widget.js?v=<?= admin_chat_widget_h($jsVersion) ?>"
    defer
></script>