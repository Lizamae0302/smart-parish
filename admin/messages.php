<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';
require_once __DIR__ . '/includes/chat_helpers.php';

require_role('admin', 'login.php');

$u   = current_user();
$uid = (int)$u['id'];


/*
|--------------------------------------------------------------------------
| SELECTED CONVERSATION
|--------------------------------------------------------------------------
*/

$selectedId = filter_input(INPUT_GET, 'conversation', FILTER_VALIDATE_INT);
$selectedId = $selectedId ?: 0;


/*
|--------------------------------------------------------------------------
| POST ACTIONS
| (Normal form fallbacks. With JavaScript on, sending goes through
|  chat_api.php without reloading the page.)
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = trim((string)($_POST['action'] ?? ''));


    /* ---------- START A NEW (GENERAL) CONVERSATION ---------- */

    if ($action === 'new') {

        $parishionerId = (int)($_POST['parishioner_id'] ?? 0);

        if ($parishionerId <= 0) {
            flash('error', 'Please choose a parishioner.');
            redirect('messages.php');
        }

        try {

            $chk = $pdo->prepare("
                SELECT id
                FROM users
                WHERE id = ?
                  AND role = 'parishioner'
                LIMIT 1
            ");
            $chk->execute([$parishionerId]);

            if (!$chk->fetchColumn()) {
                flash('error', 'Parishioner not found.');
                redirect('messages.php');
            }

            // Reuse the existing general conversation, if any.
            $find = $pdo->prepare("
                SELECT id
                FROM conversations
                WHERE parishioner_id = ?
                  AND appointment_id IS NULL
                LIMIT 1
            ");
            $find->execute([$parishionerId]);

            $newId = (int)($find->fetchColumn() ?: 0);

            if (!$newId) {
                $pdo->prepare("
                    INSERT INTO conversations
                        (parishioner_id, appointment_id, subject)
                    VALUES
                        (?, NULL, ?)
                ")->execute([$parishionerId, 'General inquiry']);

                $newId = (int)$pdo->lastInsertId();
            }

            redirect('messages.php?conversation=' . $newId);

        } catch (Throwable $e) {

            error_log('Admin create conversation failed: ' . $e->getMessage());

            flash('error', 'Unable to start a conversation. Please try again.');
            redirect('messages.php');
        }
    }


    /* ---------- SEND MESSAGE (no-JavaScript fallback) ---------- */

    if ($action === 'send') {

        $conversationId = (int)($_POST['conversation_id'] ?? 0);
        $message        = trim((string)($_POST['message'] ?? ''));

        if ($conversationId <= 0) {
            flash('error', 'Invalid conversation.');
            redirect('messages.php');
        }

        if ($message === '') {
            flash('error', 'Please enter a message.');
            redirect('messages.php?conversation=' . $conversationId);
        }

        if (mb_strlen($message) > 2000) {
            flash('error', 'Message is too long.');
            redirect('messages.php?conversation=' . $conversationId);
        }

        $check = $pdo->prepare("
            SELECT
                c.id,
                c.parishioner_id,
                u.full_name AS parishioner_name,
                a.reference_no
            FROM conversations c
            JOIN users u
                ON u.id = c.parishioner_id
            LEFT JOIN appointments a
                ON a.id = c.appointment_id
            WHERE c.id = ?
            LIMIT 1
        ");

        $check->execute([$conversationId]);

        $conversationCheck = $check->fetch(PDO::FETCH_ASSOC);

        if (!$conversationCheck) {
            flash('error', 'Conversation not found.');
            redirect('messages.php');
        }

        try {

            $pdo->beginTransaction();

            $pdo->prepare("
                INSERT INTO conversation_messages
                    (conversation_id, sender_id, message, created_at)
                VALUES
                    (?, ?, ?, NOW())
            ")->execute([$conversationId, $uid, $message]);

            $pdo->prepare("
                UPDATE conversations
                SET updated_at = NOW()
                WHERE id = ?
            ")->execute([$conversationId]);

            try {

                $notificationMessage = 'You received a new message from the Parish Office.';

                if (!empty($conversationCheck['reference_no'])) {
                    $notificationMessage .= ' Appointment: ' . $conversationCheck['reference_no'] . '.';
                }

                $pdo->prepare("
                    INSERT INTO notifications (user_id, title, message)
                    VALUES (?, ?, ?)
                ")->execute([
                    $conversationCheck['parishioner_id'],
                    'New message from Parish Office',
                    $notificationMessage
                ]);

            } catch (Throwable $notificationError) {
                error_log('Message notification failed: ' . $notificationError->getMessage());
            }

            $pdo->commit();

            try {

                $logDetails = 'Message sent to ' . $conversationCheck['parishioner_name'];

                if (!empty($conversationCheck['reference_no'])) {
                    $logDetails .= ' — ' . $conversationCheck['reference_no'];
                }

                log_activity($pdo, $uid, 'Message sent', $logDetails);

            } catch (Throwable $logError) {
                error_log('Message activity log failed: ' . $logError->getMessage());
            }

            redirect('messages.php?conversation=' . $conversationId);

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Smart Parish message send failed: ' . $e->getMessage());

            flash('error', 'Unable to send the message. Please try again.');

            redirect('messages.php?conversation=' . $conversationId);
        }
    }
}


/*
|--------------------------------------------------------------------------
| PARISHIONERS (for the "New message" picker)
|--------------------------------------------------------------------------
*/

$parishioners = [];

try {
    $parishioners = $pdo->query("
        SELECT id, full_name, email
        FROM users
        WHERE role = 'parishioner'
        ORDER BY full_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Parishioner list failed: ' . $e->getMessage());
}


/*
|--------------------------------------------------------------------------
| AUTO SELECT FIRST CONVERSATION
|--------------------------------------------------------------------------
*/

if (!$selectedId) {
    $first = $pdo->query("
        SELECT id
        FROM conversations
        ORDER BY updated_at DESC, id DESC
        LIMIT 1
    ")->fetchColumn();

    $selectedId = (int)($first ?: 0);
}


/*
|--------------------------------------------------------------------------
| LOAD ACTIVE CONVERSATION  (done BEFORE the list, so the list already
| shows the conversation as read)
|--------------------------------------------------------------------------
*/

$conversation = null;
$messages     = [];
$reactionMap  = [];

if ($selectedId > 0) {

    $stmt = $pdo->prepare("
        SELECT
            c.*,
            u.full_name AS parishioner_name,
            u.email AS parishioner_email,
            a.reference_no,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.status AS appointment_status,
            s.name AS service_name
        FROM conversations c
        JOIN users u
            ON u.id = c.parishioner_id
        LEFT JOIN appointments a
            ON a.id = c.appointment_id
        LEFT JOIN services s
            ON s.id = a.service_id
        WHERE c.id = ?
        LIMIT 1
    ");

    $stmt->execute([$selectedId]);

    $conversation = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($conversation) {

        $pdo->prepare("
            UPDATE conversation_messages
            SET read_at = NOW()
            WHERE conversation_id = ?
              AND sender_id <> ?
              AND read_at IS NULL
        ")->execute([$selectedId, $uid]);

        $stmt = $pdo->prepare("
            SELECT
                cm.*,
                usr.full_name AS sender_name
            FROM conversation_messages cm
            LEFT JOIN users usr
                ON usr.id = cm.sender_id
            WHERE cm.conversation_id = ?
            ORDER BY cm.created_at ASC, cm.id ASC
        ");

        $stmt->execute([$selectedId]);

        $messages    = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $reactionMap = chat_reactions_map($pdo, $selectedId, $uid);

    } else {
        $selectedId = 0;
    }
}


/*
|--------------------------------------------------------------------------
| CONVERSATION LIST + TOTAL UNREAD
|--------------------------------------------------------------------------
*/

$conversationItems = chat_conversation_items($pdo, $uid);
$totalUnread       = chat_total_unread($pdo, $uid);


/*
|--------------------------------------------------------------------------
| DATA HANDED TO JAVASCRIPT
|--------------------------------------------------------------------------
*/

$chatConfig = [
    'api'            => 'chat_api.php',
    'base'           => 'messages.php?conversation=',
    'conversationId' => $selectedId,
    'interval'       => 4000,
    'reactions'      => CHAT_REACTIONS,
    'reactionLabels' => CHAT_REACTION_LABELS,
    'conversations'  => $conversationItems,
    'icons'          => ['smile' => CHAT_ICON_SMILE],
];

?>
<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<title><?= $totalUnread > 0 ? '(' . $totalUnread . ') ' : '' ?>Messages</title>

<link rel="stylesheet" href="../assets/css/style.css">


<style>

/* =========================================================
   PAGE HEADER
========================================================= */

.admin-messages-page .topbar .dashboard-heading {
    position: relative;
    flex: 1 1 auto;
    min-width: 0;
}

.admin-messages-page .dashboard-heading h1 {
    margin-bottom: 10px;
}

.admin-messages-page .dashboard-bible-verse {
    position: absolute;
    top: 100%;
    left: 0;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 5px 7px;
    width: max-content;
    max-width: min(650px, 100%);
    margin: 0;
    padding: 0;
    line-height: 1.5;
    z-index: 1;
}

.admin-messages-page .verse-ornament {
    color: #C49A4A;
    font-size: 14px;
    flex-shrink: 0;
}

.admin-messages-page .verse-quote {
    color: #756B61;
    font-family: Georgia, "Times New Roman", serif;
    font-size: 14px;
    font-style: italic;
}

.admin-messages-page .verse-reference {
    color: #8C6B36;
    font-size: 14px;
    font-weight: 600;
    white-space: nowrap;
}


/* =========================================================
   CARD + LAYOUT
========================================================= */

.messages-card {
    margin-top: 34px;
    padding: 0 !important;
    overflow: hidden;
    border-radius: 20px;
    box-shadow: 0 12px 36px rgba(59, 42, 31, .08);
}

.messages-layout {
    display: grid;
    grid-template-columns: minmax(290px, 350px) minmax(0, 1fr);
    height: clamp(560px, calc(100vh - 250px), 800px);
}


/* =========================================================
   AVATARS
========================================================= */

.avatar {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    color: #FFFFFF;
    border-radius: 50%;
    font-size: 14px;
    font-weight: 700;
    letter-spacing: .02em;
    user-select: none;
}

.av-0 { background: linear-gradient(135deg, #C9A646, #A47E22); }
.av-1 { background: linear-gradient(135deg, #B9825A, #8C5530); }
.av-2 { background: linear-gradient(135deg, #8A9A5F, #66763F); }
.av-3 { background: linear-gradient(135deg, #9A7690, #75516D); }
.av-4 { background: linear-gradient(135deg, #6E96A8, #4B7387); }


/* =========================================================
   LEFT: CONVERSATION LIST
========================================================= */

.messages-list {
    display: flex;
    flex-direction: column;
    min-height: 0;
    background: #FFFEFA;
    border-right: 1px solid #E7CF82;
}

.messages-list-header {
    flex: 0 0 auto;
    padding: 20px 18px 14px;
    border-bottom: 1px solid #F0DFA5;
}

.messages-list-header h2 {
    margin: 0;
    color: #3B2A1F;
    font-size: 22px;
}

.messages-list-header p {
    margin: 4px 0 0;
    color: #755719;
    font-size: 12px;
}

.conversation-search {
    display: block;
    width: 100%;
    margin-top: 14px;
    padding: 10px 14px;
    color: #3B2A1F;
    background: #FFFFFF;
    border: 1px solid #E7CF82;
    border-radius: 999px;
    outline: none;
    box-sizing: border-box;
    font-family: inherit;
    font-size: 13px;
}

.conversation-search:focus {
    border-color: #C9A646;
    box-shadow: 0 0 0 3px rgba(201, 166, 70, .16);
}

.conversation-list {
    flex: 1 1 0;
    min-height: 0;
    overflow-y: auto;
    scrollbar-width: thin;
    scrollbar-color: #E0CA85 transparent;
}

.conversation-item {
    position: relative;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 14px 16px;
    color: #3B2A1F;
    text-decoration: none;
    border-bottom: 1px solid #F5E9BD;
    transition: background .15s ease;
}

.conversation-item:hover {
    background: #FBF5DD;
}

.conversation-item.active {
    background: #F6E8C8;
}

.conversation-item.active::before {
    content: "";
    position: absolute;
    top: 10px;
    bottom: 10px;
    left: 0;
    width: 4px;
    background: #C9A646;
    border-radius: 0 4px 4px 0;
}

.conversation-item:focus-visible {
    outline: 2px solid #C9A646;
    outline-offset: -2px;
}

.conversation-main {
    flex: 1 1 auto;
    min-width: 0;
}

.conversation-top,
.conversation-bottom {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.conversation-name {
    overflow: hidden;
    font-size: 14px;
    font-weight: 700;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.conversation-time {
    flex: 0 0 auto;
    color: #8A796A;
    font-size: 11px;
}

.conversation-reference {
    display: block;
    margin-top: 2px;
    overflow: hidden;
    color: #95701F;
    font-size: 11px;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.conversation-bottom {
    margin-top: 4px;
}

.conversation-preview {
    flex: 1 1 auto;
    min-width: 0;
    overflow: hidden;
    color: #756B61;
    font-size: 12px;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.conversation-item.has-unread .conversation-preview {
    color: #3B2A1F;
    font-weight: 600;
}

.unread-count {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 20px;
    height: 20px;
    padding: 0 6px;
    color: #FFFEFA;
    background: #B58B2A;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
}

.no-conversations {
    padding: 35px 20px;
    color: #756B61;
    font-size: 13px;
    text-align: center;
}


/* =========================================================
   NEW MESSAGE (pinned to the bottom of the left column)
========================================================= */

.messages-list-foot {
    flex: 0 0 auto;
    padding: 14px 16px;
    background: #FFFEFA;
    border-top: 1px solid #E7CF82;
}

.messages-list-foot [hidden] {
    display: none !important;
}

.messages-list-foot .btn {
    display: block;
    width: 100%;
    text-align: center;
}

.new-message-form {
    margin: 0 0 10px;
}

.new-message-form label {
    display: block;
    margin-bottom: 6px;
    color: #755719;
    font-size: 12px;
    font-weight: 700;
}

.new-message-form select {
    display: block;
    width: 100%;
    margin-bottom: 10px;
    padding: 11px 12px;
    color: #3B2A1F;
    background: #FFFFFF;
    border: 1px solid #DFC56F;
    border-radius: 11px;
    outline: none;
    box-sizing: border-box;
    font-family: inherit;
    font-size: 13px;
}

.new-message-form select:focus {
    border-color: #C9A646;
    box-shadow: 0 0 0 3px rgba(201, 166, 70, .16);
}

.new-message-form .btn + .btn {
    margin-top: 8px;
}


/* =========================================================
   CHAT PANEL
========================================================= */

.chat-panel {
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    background: #FFFEFA;
}

.chat-header {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 14px 22px;
    border-bottom: 1px solid #E7CF82;
}

.chat-user {
    display: flex;
    align-items: center;
    gap: 13px;
    min-width: 0;
}

.chat-user .avatar {
    width: 46px;
    height: 46px;
    font-size: 15px;
}

.chat-user h2 {
    margin: 0;
    overflow: hidden;
    color: #3B2A1F;
    font-size: 19px;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.chat-user p {
    margin: 3px 0 0;
    overflow: hidden;
    color: #755719;
    font-size: 12px;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.chat-reference {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    padding: 7px 12px;
    color: #755719;
    background: #FAF3D7;
    border: 1px solid #DFC56F;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}


/* =========================================================
   APPOINTMENT SUMMARY
========================================================= */

.appointment-summary {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 18px;
    padding: 9px 22px;
    color: #594217;
    background: #FAF3D7;
    border-bottom: 1px solid #F0DFA5;
    font-size: 12px;
}

.appointment-summary strong {
    color: #3E3015;
}


/* =========================================================
   CHAT BODY
========================================================= */

.chat-body-wrap {
    position: relative;
    flex: 1 1 0;
    display: flex;
    flex-direction: column;
    min-height: 0;
    background: #FFF9ED;
    transition: opacity .15s ease;
}

.chat-panel.is-loading .chat-body-wrap {
    opacity: .45;
}

.chat-body {
    flex: 1 1 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-height: 0;
    padding: 20px 22px 14px;
    overflow-y: auto;
    scrollbar-width: thin;
    scrollbar-color: #E0CA85 transparent;
}

.day-sep {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 10px 0 6px;
    color: #8A796A;
    font-size: 11px;
    font-weight: 600;
}

.day-sep::before,
.day-sep::after {
    content: "";
    flex: 1;
    height: 1px;
    background: #EBD9A0;
}

.message-row {
    display: flex;
    width: 100%;
    margin-bottom: 4px;
}

.message-row.mine   { justify-content: flex-end; }
.message-row.theirs { justify-content: flex-start; }

.message-row.is-new {
    animation: messageIn .22s ease-out;
}

.message-stack {
    display: flex;
    flex-direction: column;
    max-width: min(74%, 640px);
    min-width: 0;
}

.message-row.mine   .message-stack { align-items: flex-end; }
.message-row.theirs .message-stack { align-items: flex-start; }

.message-line {
    display: flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
}

.message-row.mine .message-line {
    flex-direction: row-reverse;
}

.message-bubble {
    min-width: 0;
    padding: 10px 14px 8px;
    color: #3B2A1F;
    background: #FFFFFF;
    border: 1px solid #E7CF82;
    border-radius: 4px 18px 18px 18px;
    box-shadow: 0 2px 8px rgba(59, 42, 31, .05);
    overflow-wrap: anywhere;
}

.message-row.mine .message-bubble {
    background: linear-gradient(135deg, #F7E6B0, #F0D488);
    border-color: #E2C56C;
    border-radius: 18px 4px 18px 18px;
}

.message-text {
    font-size: 14px;
    line-height: 1.55;
}

.message-meta {
    display: block;
    margin-top: 4px;
    color: #8A796A;
    font-size: 11px;
}

.message-row.mine .message-meta {
    color: #7A6224;
    text-align: right;
}

.empty-chat {
    margin: auto;
    padding: 30px;
    color: #756B61;
    font-size: 14px;
    line-height: 1.6;
    text-align: center;
}


/* =========================================================
   REACTIONS
========================================================= */

.react-btn {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    padding: 0;
    color: #95701F;
    background: #FFFFFF;
    border: 1px solid #E7CF82;
    border-radius: 50%;
    cursor: pointer;
    opacity: 0;
    transform: scale(.88);
    transition: opacity .12s ease, transform .12s ease, background .12s ease;
}

.message-row:hover .react-btn,
.react-btn:focus-visible,
.react-btn.open {
    opacity: 1;
    transform: none;
}

.react-btn:hover,
.react-btn.open {
    background: #FAF3D7;
}

.react-btn:focus-visible {
    outline: 2px solid #C9A646;
    outline-offset: 2px;
}

@media (hover: none) {
    .react-btn {
        opacity: .8;
        transform: none;
    }
}

.message-reactions {
    display: none;
    flex-wrap: wrap;
    gap: 4px;
    margin-top: -6px;
    padding: 0 10px;
    position: relative;
    z-index: 1;
}

.message-reactions.has {
    display: flex;
}

.message-row.mine .message-reactions {
    justify-content: flex-end;
}

.reaction-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    height: 24px;
    padding: 0 8px 0 6px;
    color: #755719;
    background: #FFFFFF;
    border: 1px solid #E7CF82;
    border-radius: 999px;
    box-shadow: 0 1px 4px rgba(59, 42, 31, .12);
    cursor: pointer;
    font-family: inherit;
    font-size: 13px;
    line-height: 1;
    animation: chipPop .22s ease-out;
}

.reaction-chip:hover {
    background: #FAF3D7;
}

.reaction-chip.mine {
    background: #FAF0C8;
    border-color: #C9A646;
}

.reaction-chip:focus-visible {
    outline: 2px solid #C9A646;
    outline-offset: 2px;
}

.re-count {
    font-size: 11px;
    font-weight: 700;
}

.reaction-picker {
    position: fixed;
    z-index: 9999;
    display: flex;
    gap: 2px;
    padding: 6px;
    background: #FFFFFF;
    border: 1px solid #E7CF82;
    border-radius: 999px;
    box-shadow: 0 10px 30px rgba(59, 42, 31, .22);
    animation: chipPop .14s ease-out;
}

.reaction-picker[hidden] {
    display: none;
}

.reaction-picker button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    padding: 0;
    background: transparent;
    border: 0;
    border-radius: 50%;
    cursor: pointer;
    font-size: 23px;
    line-height: 1;
    transition: transform .12s ease, background .12s ease;
}

.reaction-picker button:hover,
.reaction-picker button:focus-visible {
    background: #FAF3D7;
    transform: scale(1.22);
    outline: none;
}

.reaction-picker button.active {
    background: #F6E8C8;
    box-shadow: inset 0 0 0 2px #C9A646;
}


/* =========================================================
   "NEW MESSAGES" JUMP BUTTON
========================================================= */

.jump-latest {
    position: absolute;
    bottom: 14px;
    left: 50%;
    transform: translateX(-50%);
    padding: 8px 16px;
    color: #FFFEFA;
    background: #B58B2A;
    border: 0;
    border-radius: 999px;
    box-shadow: 0 6px 18px rgba(59, 42, 31, .25);
    cursor: pointer;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
}

.jump-latest[hidden] {
    display: none;
}


/* =========================================================
   COMPOSER
========================================================= */

.chat-form {
    flex: 0 0 auto;
    padding: 12px 18px 10px;
    background: #FFFEFA;
    border-top: 1px solid #E7CF82;
}

.composer {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    padding: 5px 5px 5px 16px;
    background: #FFFFFF;
    border: 1px solid #DFC56F;
    border-radius: 26px;
    transition: border-color .15s ease, box-shadow .15s ease;
}

.composer:focus-within {
    border-color: #C9A646;
    box-shadow: 0 0 0 3px rgba(201, 166, 70, .16);
}

.composer textarea {
    display: block;
    flex: 1;
    min-height: 24px;
    max-height: 125px;
    margin: 9px 0;
    padding: 0;
    color: #3B2A1F;
    background: transparent;
    border: 0;
    outline: none;
    resize: none;
    font-family: inherit;
    font-size: 14px;
    line-height: 1.5;
}

.send-btn {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    padding: 0;
    color: #FFFEFA;
    background: linear-gradient(135deg, #C9A646, #A47E22);
    border: 0;
    border-radius: 50%;
    cursor: pointer;
    transition: transform .12s ease, opacity .12s ease;
}

.send-btn:hover:not(:disabled) {
    transform: scale(1.06);
}

.send-btn:disabled {
    cursor: default;
    opacity: .55;
}

.send-btn:focus-visible {
    outline: 2px solid #3B2A1F;
    outline-offset: 2px;
}

.composer-hint {
    margin: 6px 0 0 16px;
    color: #8A796A;
    font-size: 11px;
}

@media (hover: none) {
    .composer-hint {
        display: none;
    }
}


/* =========================================================
   EMPTY PANEL + TOAST
========================================================= */

.empty-panel {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    flex: 1;
    padding: 30px;
    color: #756B61;
    text-align: center;
}

.empty-panel-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 58px;
    height: 58px;
    margin-bottom: 15px;
    color: #95701F;
    background: #FAF3D7;
    border: 1px solid #DFC56F;
    border-radius: 50%;
    font-size: 24px;
}

.empty-panel h3 {
    margin: 0 0 6px;
    color: #3B2A1F;
}

.empty-panel p {
    margin: 0;
    max-width: 380px;
    line-height: 1.6;
}

.chat-toast {
    position: fixed;
    bottom: 24px;
    left: 50%;
    z-index: 10000;
    max-width: calc(100vw - 32px);
    padding: 11px 18px;
    color: #FFF9ED;
    background: #3B2A1F;
    border-radius: 12px;
    box-shadow: 0 10px 28px rgba(59, 42, 31, .3);
    font-size: 13px;
    transform: translateX(-50%);
    animation: messageIn .2s ease-out;
}


/* =========================================================
   MOTION
========================================================= */

@keyframes messageIn {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: none; }
}

@keyframes chipPop {
    from { opacity: 0; transform: scale(.6); }
    to   { opacity: 1; transform: scale(1); }
}

.chat-toast {
    animation-name: toastIn;
}

@keyframes toastIn {
    from { opacity: 0; transform: translate(-50%, 8px); }
    to   { opacity: 1; transform: translate(-50%, 0); }
}

@media (prefers-reduced-motion: reduce) {
    .message-row.is-new,
    .reaction-chip,
    .reaction-picker,
    .chat-toast {
        animation: none;
    }

    .react-btn,
    .reaction-picker button,
    .send-btn {
        transition: none;
    }
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 900px) {

    .messages-layout {
        grid-template-columns: 270px minmax(0, 1fr);
    }

}

@media (max-width: 720px) {

    .admin-messages-page .dashboard-bible-verse {
        position: static;
        width: auto;
        max-width: 100%;
        margin-top: 3px;
    }

    .messages-card {
        margin-top: 18px;
    }

    .messages-layout {
        display: block;
        height: auto;
    }

    .messages-list {
        max-height: 400px;
        border-right: 0;
        border-bottom: 1px solid #E7CF82;
    }

    .chat-panel {
        min-height: 520px;
    }

    .chat-header {
        padding: 12px 14px;
    }

    .chat-body-wrap {
        flex: none;
    }

    .chat-body {
        flex: none;
        height: 380px;
        padding: 16px 13px 12px;
    }

    .message-stack {
        max-width: 88%;
    }
}

</style>

</head>


<body class="admin-dashboard-mobile admin-messages-page">

<div class="shell">


    <!-- SIDEBAR -->

    <?php include 'includes/sidebar.php'; ?>


    <main class="main">


        <!-- HEADER -->

        <header class="topbar">

            <div class="dashboard-heading">

                <div class="eyebrow">
                    Communication
                </div>

                <h1>
                    Messages
                </h1>

                <div class="dashboard-bible-verse">

                    <span class="verse-ornament" aria-hidden="true">✦</span>

                    <span class="verse-quote">
                        “Let all things be done decently and in order.”
                    </span>

                    <span class="verse-reference">
                        — 1 Corinthians 14:40
                    </span>

                </div>

            </div>


            <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">

                <span
                    class="badge pending"
                    id="totalUnread"
                    <?= $totalUnread > 0 ? '' : 'style="display:none"' ?>
                >
                    <span id="totalUnreadNum"><?= $totalUnread ?></span>
                    unread
                </span>

                <a class="btn light" href="admin-dashboard.php">
                    ← Back to dashboard
                </a>

            </div>

        </header>


        <!-- FLASH MESSAGE -->

        <?php if ($m = flash('success')): ?>
            <div class="alert success">
                <?= msg_e($m) ?>
            </div>
        <?php endif; ?>

        <?php if ($m = flash('error')): ?>
            <div class="alert danger">
                <?= msg_e($m) ?>
            </div>
        <?php endif; ?>


        <!-- MESSAGES -->

        <section class="card messages-card">

            <div class="messages-layout">


                <!-- ================= LEFT: CONVERSATIONS ================= -->

                <aside class="messages-list">

                    <div class="messages-list-header">

                        <h2>
                            Conversations
                        </h2>

                        <p>
                            Admin ↔ Parishioner
                        </p>

                        <input
                            class="conversation-search"
                            id="conversationSearch"
                            type="search"
                            placeholder="Search conversations"
                            aria-label="Search conversations"
                            autocomplete="off"
                        >

                    </div>


                    <div class="conversation-list" id="conversationList">

                        <?php if (!$conversationItems): ?>

                            <div class="no-conversations">

                                <strong>
                                    No conversations yet.
                                </strong>

                                <br><br>

                                Use “New message” below, or open
                                messaging from an appointment.

                            </div>

                        <?php endif; ?>


                        <?php foreach ($conversationItems as $item): ?>

                            <?php
                                $isActive  = $selectedId === $item['id'];
                                $itemUnread = $isActive ? 0 : $item['unread'];
                            ?>

                            <a
                                class="conversation-item<?= $isActive ? ' active' : '' ?><?= $itemUnread > 0 ? ' has-unread' : '' ?>"
                                href="messages.php?conversation=<?= $item['id'] ?>"
                                data-id="<?= $item['id'] ?>"
                            >

                                <span class="avatar av-<?= $item['id'] % 5 ?>">
                                    <?= msg_e($item['initials']) ?>
                                </span>

                                <span class="conversation-main">

                                    <span class="conversation-top">
                                        <span class="conversation-name"><?= msg_e($item['name']) ?></span>
                                        <span class="conversation-time"><?= msg_e($item['time']) ?></span>
                                    </span>

                                    <?php if ($item['reference']): ?>
                                        <span class="conversation-reference">
                                            <?= msg_e($item['reference']) ?><?= $item['service'] ? ' · ' . msg_e($item['service']) : '' ?>
                                        </span>
                                    <?php endif; ?>

                                    <span class="conversation-bottom">
                                        <span class="conversation-preview"><?= msg_e($item['preview']) ?></span>

                                        <?php if ($itemUnread > 0): ?>
                                            <span class="unread-count"><?= $itemUnread ?></span>
                                        <?php endif; ?>
                                    </span>

                                </span>

                            </a>

                        <?php endforeach; ?>

                    </div>


                    <!-- NEW MESSAGE: very bottom of the left column -->

                    <div class="messages-list-foot">

                        <form
                            class="new-message-form"
                            id="newMessageForm"
                            method="post"
                            hidden
                        >

                            <?= csrf_field() ?>

                            <input type="hidden" name="action" value="new">

                            <label for="newParishioner">Send a message to</label>

                            <select id="newParishioner" name="parishioner_id" required>

                                <option value="">Choose a parishioner…</option>

                                <?php foreach ($parishioners as $p): ?>
                                    <option value="<?= (int)$p['id'] ?>">
                                        <?= msg_e($p['full_name']) ?>
                                        <?= !empty($p['email']) ? ' — ' . msg_e($p['email']) : '' ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <button class="btn" type="submit">
                                Start conversation
                            </button>

                            <button class="btn light" type="button" id="newMessageCancel">
                                Cancel
                            </button>

                        </form>

                        <button class="btn" type="button" id="newMessageToggle">
                            + New message
                        </button>

                    </div>

                </aside>


                <!-- ================= RIGHT: CHAT ================= -->

                <section class="chat-panel">


                    <?php if ($conversation): ?>


                        <!-- CHAT HEADER -->

                        <div class="chat-header">

                            <div class="chat-user">

                                <span class="avatar av-<?= (int)$conversation['id'] % 5 ?>">
                                    <?= msg_e(chat_initials((string)$conversation['parishioner_name'])) ?>
                                </span>

                                <div style="min-width:0;">

                                    <h2>
                                        <?= msg_e($conversation['parishioner_name']) ?>
                                    </h2>

                                    <p>

                                        <?= msg_e($conversation['parishioner_email'] ?? '') ?>

                                        <?php if (!empty($conversation['service_name'])): ?>
                                            · <?= msg_e($conversation['service_name']) ?>
                                        <?php endif; ?>

                                    </p>

                                </div>

                            </div>


                            <?php if (!empty($conversation['reference_no'])): ?>

                                <span class="chat-reference">
                                    <?= msg_e($conversation['reference_no']) ?>
                                </span>

                            <?php endif; ?>

                        </div>


                        <!-- APPOINTMENT SUMMARY -->

                        <?php if (!empty($conversation['appointment_date'])): ?>

                            <div class="appointment-summary">

                                <span>

                                    <strong>Schedule:</strong>

                                    <?= date('F j, Y', strtotime($conversation['appointment_date'])) ?>

                                    <?php if (!empty($conversation['start_time'])): ?>

                                        , <?= date('g:i A', strtotime($conversation['start_time'])) ?>

                                        <?php if (!empty($conversation['end_time'])): ?>
                                            – <?= date('g:i A', strtotime($conversation['end_time'])) ?>
                                        <?php endif; ?>

                                    <?php endif; ?>

                                </span>


                                <?php if (!empty($conversation['appointment_status'])): ?>

                                    <span>

                                        <strong>Status:</strong>

                                        <?= msg_e(
                                            ucwords(
                                                str_replace(
                                                    '_',
                                                    ' ',
                                                    $conversation['appointment_status']
                                                )
                                            )
                                        ) ?>

                                    </span>

                                <?php endif; ?>

                            </div>

                        <?php endif; ?>


                        <!-- MESSAGES -->

                        <div class="chat-body-wrap">

                            <div
                                class="chat-body"
                                id="chatBody"
                                data-reactions="<?= msg_e(json_encode((object)$reactionMap, JSON_UNESCAPED_UNICODE)) ?>"
                            >

                                <?php if (!$messages): ?>

                                    <div class="empty-chat">

                                        No messages yet.
                                        <br>
                                        Write the first message below.

                                    </div>

                                <?php endif; ?>


                                <?php $prevDay = ''; ?>

                                <?php foreach ($messages as $row): ?>

                                    <?php $m = chat_shape_message($row, $uid); ?>

                                    <?php if ($m['day'] !== $prevDay): ?>
                                        <div class="day-sep"><span><?= msg_e($m['dayLabel']) ?></span></div>
                                        <?php $prevDay = $m['day']; ?>
                                    <?php endif; ?>

                                    <div
                                        class="message-row <?= $m['mine'] ? 'mine' : 'theirs' ?>"
                                        data-id="<?= $m['id'] ?>"
                                        data-day="<?= msg_e($m['day']) ?>"
                                    >

                                        <div class="message-stack">

                                            <div class="message-line">

                                                <div class="message-bubble">

                                                    <div class="message-text">
                                                        <?= nl2br(msg_e($m['text'])) ?>
                                                    </div>

                                                    <span class="message-meta">
                                                        <?= $m['mine'] ? 'You' : msg_e($m['sender']) ?>
                                                        · <?= msg_e($m['time']) ?>
                                                    </span>

                                                </div>

                                                <button
                                                    class="react-btn"
                                                    type="button"
                                                    aria-label="React to this message"
                                                    title="React"
                                                ><?= CHAT_ICON_SMILE ?></button>

                                            </div>

                                            <div class="message-reactions"></div>

                                        </div>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                            <button class="jump-latest" id="jumpLatest" type="button" hidden>
                                ↓ New messages
                            </button>

                        </div>


                        <!-- SEND -->

                        <form class="chat-form" method="post">

                            <?= csrf_field() ?>

                            <input type="hidden" name="action" value="send">

                            <input
                                type="hidden"
                                name="conversation_id"
                                value="<?= (int)$conversation['id'] ?>"
                            >

                            <div class="composer">

                                <textarea
                                    name="message"
                                    rows="1"
                                    maxlength="2000"
                                    required
                                    placeholder="Write a message to <?= msg_e($conversation['parishioner_name']) ?>…"
                                    aria-label="Message"
                                ></textarea>

                                <button class="send-btn" type="submit" aria-label="Send message" title="Send">
                                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M22 2 11 13"/>
                                        <path d="M22 2 15 22l-4-9-9-4 20-7Z"/>
                                    </svg>
                                </button>

                            </div>

                            <p class="composer-hint">
                                Enter to send · Shift+Enter for a new line
                            </p>

                        </form>


                    <?php else: ?>


                        <div class="empty-panel">

                            <div class="empty-panel-icon">
                                ✉
                            </div>

                            <h3>
                                Select a conversation
                            </h3>

                            <p>
                                Choose a parishioner from the
                                conversation list, or start a new
                                message.
                            </p>

                        </div>


                    <?php endif; ?>


                </section>

            </div>

        </section>

    </main>

</div>


<script>
window.ADMIN_CHAT = <?= json_encode($chatConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<script src="../assets/js/admin-chat.js"></script>

<script>

/*
|--------------------------------------------------------------------------
| NEW MESSAGE PICKER
|--------------------------------------------------------------------------
*/

(function () {

    const toggle = document.getElementById('newMessageToggle');
    const cancel = document.getElementById('newMessageCancel');
    const form   = document.getElementById('newMessageForm');

    if (!toggle || !form) return;

    function openPicker() {
        form.hidden = false;
        toggle.hidden = true;
        document.getElementById('newParishioner').focus();
    }

    function closePicker() {
        form.hidden = true;
        toggle.hidden = false;
        form.reset();
    }

    toggle.addEventListener('click', openPicker);

    if (cancel) cancel.addEventListener('click', closePicker);

})();

</script>


</body>

</html>
