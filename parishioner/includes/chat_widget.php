<?php

/*
|--------------------------------------------------------------------------
| SMART PARISH - PARISHIONER FLOATING CHAT WIDGET
|--------------------------------------------------------------------------
*/

$currentPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));

/*
|--------------------------------------------------------------------------
| Hide widget on full Messages page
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


/*
|--------------------------------------------------------------------------
| Parishioner only
|--------------------------------------------------------------------------
*/

$chatWidgetRole = strtolower(
    trim((string)($chatWidgetUser['role'] ?? ''))
);

if (
    $chatWidgetRole !== '' &&
    $chatWidgetRole !== 'parishioner'
) {
    return;
}


/*
|--------------------------------------------------------------------------
| User information
|--------------------------------------------------------------------------
*/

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
    $chatWidgetName = 'Parishioner';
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

    $last = (string)(
        $nameParts[count($nameParts) - 1] ?? ''
    );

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
    $chatWidgetInitials = 'P';
}


/*
|--------------------------------------------------------------------------
| Escape helper
|--------------------------------------------------------------------------
*/

if (!function_exists('chat_widget_h')) {

    function chat_widget_h(mixed $value): string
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

$chatWidgetCssFile =
    __DIR__ . '/../../assets/css/chat-widget.css';

$chatReactionCssFile =
    __DIR__ . '/../../assets/css/chat-widget-reactions.css';

$chatWidgetJsFile =
    __DIR__ . '/../../assets/js/chat-widget.js';


$chatWidgetCssVersion =
    is_file($chatWidgetCssFile)
        ? (string)filemtime($chatWidgetCssFile)
        : (string)time();


$chatReactionCssVersion =
    is_file($chatReactionCssFile)
        ? (string)filemtime($chatReactionCssFile)
        : $chatWidgetCssVersion;


$chatWidgetJsVersion =
    is_file($chatWidgetJsFile)
        ? (string)filemtime($chatWidgetJsFile)
        : (string)time();

?>

<link
    rel="stylesheet"
    href="../assets/css/chat-widget.css?v=<?= chat_widget_h($chatWidgetCssVersion) ?>"
>

<?php if (is_file($chatReactionCssFile)): ?>

<link
    rel="stylesheet"
    href="../assets/css/chat-widget-reactions.css?v=<?= chat_widget_h($chatReactionCssVersion) ?>"
>

<?php endif; ?>


<style>

/* ==========================================================
   PARISHIONER CHAT WIDGET SAFETY
   ========================================================== */

#cwFab {
    position: fixed !important;
    right: 22px !important;
    bottom: 22px !important;
    top: auto !important;
    left: auto !important;

    z-index: 10001 !important;

    margin: 0 !important;
}


#chatWidget {
    position: fixed !important;

    right: 22px !important;
    bottom: 92px !important;

    top: auto !important;
    left: auto !important;

    z-index: 10000 !important;

    width: 380px;
    max-width: calc(100vw - 44px);

    height: 540px;
    max-height: calc(100vh - 120px);

    margin: 0 !important;

    overflow: hidden;

    background: #FFFEFA;

    border: 1px solid #DFC56F;
    border-radius: 18px;

    box-shadow:
        0 20px 50px rgba(59, 42, 31, .28);

    box-sizing: border-box;
}


#chatWidget[hidden] {
    display: none !important;
}


/* ==========================================================
   ASSISTANT
   ========================================================== */

#chatWidget .cw-assistant {
    flex: 0 0 auto;

    padding: 10px 12px;

    background:
        linear-gradient(
            180deg,
            #FFFEFA,
            #FFF9ED
        );

    border-top: 1px solid #E7CF82;

    box-sizing: border-box;
}


#chatWidget .cw-assistant-head {
    display: flex;

    align-items: center;
    justify-content: space-between;

    gap: 10px;
}


#chatWidget .cw-assistant-name {
    display: flex;

    align-items: center;

    gap: 8px;

    min-width: 0;

    color: #3B2A1F;

    font-size: 11px;
    font-weight: 800;
}


#chatWidget .cw-ai-icon {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 27px;
    height: 27px;

    flex: 0 0 27px;

    color: #755719;

    background: #FAF3D7;

    border: 1px solid #DFC56F;

    border-radius: 50%;

    font-size: 12px;
}


#chatWidget #cwAssistantToggle {
    flex: 0 0 auto;

    padding: 6px 10px;

    color: #755719;

    background: #FAF3D7;

    border: 1px solid #DFC56F;

    border-radius: 999px;

    cursor: pointer;

    font-family: inherit;
    font-size: 9px;
    font-weight: 700;

    transition:
        background .15s ease,
        border-color .15s ease,
        transform .15s ease;
}


#chatWidget #cwAssistantToggle:hover {
    background: #F6E8C8;

    border-color: #C9A646;

    transform: translateY(-1px);
}


#chatWidget #cwAssistantOptions {
    display: flex;

    flex-wrap: wrap;

    gap: 6px;

    margin-top: 9px;
}


#chatWidget #cwAssistantOptions[hidden] {
    display: none !important;
}


#chatWidget .cw-ai-option {
    padding: 6px 9px;

    color: #755719;

    background: #FAF3D7;

    border: 1px solid #DFC56F;

    border-radius: 999px;

    cursor: pointer;

    font-family: inherit;
    font-size: 9px;
    font-weight: 600;

    line-height: 1.3;

    transition:
        background .15s ease,
        border-color .15s ease,
        transform .15s ease;
}


#chatWidget .cw-ai-option:hover:not(:disabled) {
    background: #F6E8C8;

    border-color: #C9A646;

    transform: translateY(-1px);
}


#chatWidget .cw-ai-option:disabled {
    opacity: .55;

    cursor: wait;

    transform: none;
}


#chatWidget .cw-human-option {
    color: #FFFEFA;

    background: #B58B2A;

    border-color: #B58B2A;
}


#chatWidget .cw-human-option:hover:not(:disabled) {
    color: #FFFEFA;

    background: #95701F;

    border-color: #95701F;
}


#chatWidget #cwAssistantStatus {
    display: flex;

    align-items: center;

    gap: 7px;

    margin-top: 8px;

    padding: 7px 9px;

    color: #755719;

    background: #FFF9ED;

    border: 1px solid #F0DFA5;

    border-radius: 9px;

    font-size: 9px;
    line-height: 1.4;
}


#chatWidget #cwAssistantStatus[hidden] {
    display: none !important;
}


#chatWidget #cwAssistantStatus::before {
    content: "";

    width: 7px;
    height: 7px;

    flex: 0 0 7px;

    background: #C9A646;

    border-radius: 50%;

    animation:
        cwThinking
        .8s
        infinite
        alternate;
}


@keyframes cwThinking {

    from {
        opacity: .3;
        transform: scale(.75);
    }

    to {
        opacity: 1;
        transform: scale(1);
    }
}


/* ==========================================================
   NEW MESSAGE FOOTER
   ========================================================== */

#chatWidget .cw-new-message-footer {
    flex: 0 0 auto;

    width: 100%;

    padding: 12px 14px 14px;

    background: #FFFEFA;

    border-top: 1px solid #E7CF82;

    box-sizing: border-box;
}


#chatWidget .cw-new-message-btn {
    display: flex;

    align-items: center;
    justify-content: center;

    gap: 7px;

    width: 100%;
    min-height: 44px;

    padding: 10px 16px;

    color: #FFFEFA;

    background:
        linear-gradient(
            135deg,
            #B58B2A,
            #C99535
        );

    border: 1px solid #B58B2A;

    border-radius: 12px;

    box-shadow:
        0 5px 14px
        rgba(181, 139, 42, .18);

    box-sizing: border-box;

    font-family: inherit;
    font-size: 12px;
    font-weight: 700;

    text-decoration: none;

    cursor: pointer;

    transition:
        background .18s ease,
        border-color .18s ease,
        transform .18s ease,
        box-shadow .18s ease;
}


#chatWidget .cw-new-message-btn:hover {
    color: #FFFEFA;

    background: #95701F;

    border-color: #95701F;

    transform: translateY(-1px);

    box-shadow:
        0 7px 18px
        rgba(59, 42, 31, .20);

    text-decoration: none;
}


#chatWidget .cw-new-message-btn:active {
    transform: translateY(0);
}


#chatWidget .cw-new-message-plus {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 20px;
    height: 20px;

    font-size: 18px;
    font-weight: 500;
    line-height: 1;
}


/*
|--------------------------------------------------------------------------
| Hide New Message button when an active thread is open
|--------------------------------------------------------------------------
*/

#chatWidget:has(#cwThread:not([hidden]))
.cw-new-message-footer {
    display: none;
}


/* ==========================================================
   MOBILE
   ========================================================== */

@media (max-width: 520px) {

    #cwFab {
        right: 14px !important;
        bottom: 14px !important;
    }


    #chatWidget {
        right: 14px !important;
        bottom: 80px !important;

        left: auto !important;
        top: auto !important;

        width: calc(100vw - 28px);
        max-width: calc(100vw - 28px) !important;

        height: min(
            540px,
            calc(100vh - 100px)
        );

        max-height: calc(100vh - 100px) !important;
    }


    #chatWidget .cw-assistant {
        padding: 9px 10px;
    }


    #chatWidget .cw-ai-option {
        padding: 6px 8px;

        font-size: 9px;
    }


    #chatWidget .cw-assistant-name {
        font-size: 10px;
    }


    #chatWidget .cw-new-message-footer {
        padding: 10px 12px 12px;
    }


    #chatWidget .cw-new-message-btn {
        min-height: 42px;

        padding: 9px 14px;

        font-size: 11px;
    }
}

</style>


<!-- =========================================================
     FLOATING CHAT BUTTON
     ========================================================= -->

<button
    type="button"
    class="cw-fab"
    id="cwFab"
    aria-label="Open messages"
    aria-controls="chatWidget"
    aria-expanded="false"
>

    <span
        class="cw-fab-icon"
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


<!-- =========================================================
     FLOATING CHAT WIDGET
     ========================================================= -->

<section
    class="cw-widget"
    id="chatWidget"
    data-api="chat_api.php"
    data-bot-api="chat_bot.php"
    data-user-id="<?= (int)$chatWidgetUserId ?>"
    data-user-name="<?= chat_widget_h($chatWidgetName) ?>"
    data-sub="Parish Office"
    aria-hidden="true"
    hidden
>


    <!-- =====================================================
         HEADER
         ===================================================== -->

    <header class="cw-head">

        <div class="cw-head-left">

            <div
                class="cw-avatar"
                aria-hidden="true"
            >
                <?= chat_widget_h($chatWidgetInitials) ?>
            </div>


            <div class="cw-head-text">

                <strong class="cw-title">
                    Messages
                </strong>

                <span
                    class="cw-sub"
                    id="cwSub"
                >
                    Parish Office
                </span>

            </div>

        </div>


        <div class="cw-head-actions">

            <a
                href="messages.php"
                class="cw-open-page"
                title="Open full Messages page"
                aria-label="Open full Messages page"
            >
                ↗
            </a>


            <button
                type="button"
                class="cw-close"
                id="cwClose"
                aria-label="Close messages"
                title="Close"
            >
                ×
            </button>

        </div>

    </header>


    <!-- =====================================================
         CONVERSATION LIST
         ===================================================== -->

    <div
        class="cw-list"
        id="cwList"
    >

        <div class="cw-loading">
            Loading conversations...
        </div>

    </div>


    <!-- =====================================================
         NEW MESSAGE BUTTON
         ===================================================== -->

    <div
        class="cw-new-message-footer"
        id="cwNewMessageFooter"
    >

        <a
            href="messages.php?new=1"
            class="cw-new-message-btn"
            id="cwNewMessageBtn"
            title="Start a new conversation"
            aria-label="Start a new conversation"
        >

            <span
                class="cw-new-message-plus"
                aria-hidden="true"
            >
                +
            </span>

            <span>
                New message
            </span>

        </a>

    </div>


    <!-- =====================================================
         ACTIVE THREAD
         ===================================================== -->

    <div
        class="cw-thread"
        id="cwThread"
        hidden
    >


        <!-- =================================================
             THREAD HEADER
             ================================================= -->

        <div class="cw-thread-head">

            <button
                type="button"
                class="cw-back"
                id="cwBack"
                aria-label="Back to conversations"
                title="Back"
            >
                ‹
            </button>


            <div class="cw-thread-info">

                <strong
                    class="cw-thread-title"
                    id="cwThreadTitle"
                >
                    Parish Office
                </strong>


                <span
                    class="cw-thread-ref"
                    id="cwThreadRef"
                ></span>

            </div>

        </div>


        <!-- =================================================
             MESSAGE BODY
             ================================================= -->

        <div
            class="cw-body"
            id="cwBody"
            aria-live="polite"
        >

            <div class="cw-loading">
                Loading messages...
            </div>

        </div>


        <!-- =================================================
             PARISH ASSISTANT
             ================================================= -->

        <div
            class="cw-assistant"
            id="cwAssistant"
        >

            <div class="cw-assistant-head">

                <div class="cw-assistant-name">

                    <span
                        class="cw-ai-icon"
                        aria-hidden="true"
                    >
                        ✨
                    </span>

                    <span>
                        Parish Assistant
                    </span>

                </div>


                <button
                    type="button"
                    id="cwAssistantToggle"
                >
                    Ask Assistant
                </button>

            </div>


            <div
                id="cwAssistantOptions"
                hidden
            >

                <button
                    type="button"
                    class="cw-ai-option"
                    data-bot-question="What is the Mass schedule?"
                >
                    Mass schedules
                </button>


                <button
                    type="button"
                    class="cw-ai-option"
                    data-bot-question="How can I book a parish service?"
                >
                    How to book
                </button>


                <button
                    type="button"
                    class="cw-ai-option"
                    data-bot-question="How can I request a parish certificate?"
                >
                    Certificates
                </button>


                <button
                    type="button"
                    class="cw-ai-option"
                    data-bot-question="What are the requirements for parish services?"
                >
                    Requirements
                </button>


                <button
                    type="button"
                    class="cw-ai-option"
                    data-bot-question="What are the Parish Office hours?"
                >
                    Office hours
                </button>


                <button
                    type="button"
                    class="cw-ai-option cw-human-option"
                    id="cwHumanButton"
                >
                    💬 Chat with Parish Office
                </button>

            </div>


            <div
                id="cwAssistantStatus"
                hidden
            >
                Parish Assistant is thinking...
            </div>

        </div>


        <!-- =================================================
             ERROR
             ================================================= -->

        <div
            class="cw-error"
            id="cwError"
            hidden
        ></div>


        <!-- =================================================
             MESSAGE FORM
             ================================================= -->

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


            <div class="cw-input-wrap">

                <textarea
                    name="message"
                    id="cwInput"
                    rows="1"
                    maxlength="2000"
                    placeholder="Type your message..."
                    aria-label="Type your message"
                ></textarea>

            </div>


            <button
                type="submit"
                class="cw-send"
                id="cwSend"
            >
                Send
            </button>

        </form>

    </div>


    <!-- =====================================================
         EMPTY STATE
         ===================================================== -->

    <div
        class="cw-empty"
        id="cwEmpty"
        hidden
    >

        <div
            class="cw-empty-icon"
            aria-hidden="true"
        >
            💬
        </div>


        <strong>
            No conversations yet
        </strong>


        <span>
            Start a new conversation with the Parish Office.
        </span>


        <a
            href="messages.php?new=1"
            class="cw-empty-link"
        >
            New message
        </a>

    </div>

</section>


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


<!-- =========================================================
     CHAT WIDGET JAVASCRIPT
     ========================================================= -->

<script
    src="../assets/js/chat-widget.js?v=<?= chat_widget_h($chatWidgetJsVersion) ?>"
    defer
></script>