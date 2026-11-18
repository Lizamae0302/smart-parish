<?php

require '../config/db.php';
require '../config/auth.php';
require '../config/chatbot.php';

require_role('parishioner', 'login.php');

$me = current_user();

function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$aid = (int)($_GET['appointment'] ?? 0);
$cid = (int)($_GET['conversation'] ?? 0);

/*
|--------------------------------------------------------------------------
| OPEN / CREATE CONVERSATION FROM AN APPOINTMENT
|--------------------------------------------------------------------------
*/

if ($aid) {
    try {
        $s = $pdo->prepare(
            'SELECT id, reference_no
             FROM appointments
             WHERE id = ? AND user_id = ?'
        );

        $s->execute([
            $aid,
            $me['id']
        ]);

        $a = $s->fetch(PDO::FETCH_ASSOC);

        if ($a) {
            $s = $pdo->prepare(
                'SELECT id
                 FROM conversations
                 WHERE parishioner_id = ?
                   AND appointment_id = ?'
            );

            $s->execute([
                $me['id'],
                $aid
            ]);

            $cid = (int)($s->fetchColumn() ?: 0);

            if (!$cid) {
                $pdo->prepare(
                    'INSERT INTO conversations
                    (
                        parishioner_id,
                        appointment_id,
                        subject
                    )
                    VALUES (?, ?, ?)'
                )->execute([
                    $me['id'],
                    $aid,
                    'Appointment ' . $a['reference_no']
                ]);

                $cid = (int)$pdo->lastInsertId();
            }
        }
    } catch (Throwable $ex) {
        error_log(
            'Open conversation failed: ' .
            $ex->getMessage()
        );

        flash(
            'error',
            'Unable to open the conversation. Please try again.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| SEND MESSAGE - NORMAL POST FALLBACK
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    /*
    |--------------------------------------------------------------------------
    | START GENERAL CONVERSATION
    |--------------------------------------------------------------------------
    */

    if (($_POST['action'] ?? '') === 'new') {
        try {
            $s = $pdo->prepare(
                'SELECT id
                 FROM conversations
                 WHERE parishioner_id = ?
                   AND appointment_id IS NULL
                 LIMIT 1'
            );

            $s->execute([
                $me['id']
            ]);

            $newId = (int)(
                $s->fetchColumn() ?: 0
            );

            if (!$newId) {
                $pdo->prepare(
                    'INSERT INTO conversations
                    (
                        parishioner_id,
                        appointment_id,
                        subject
                    )
                    VALUES (?, NULL, ?)'
                )->execute([
                    $me['id'],
                    'General inquiry'
                ]);

                $newId =
                    (int)$pdo->lastInsertId();
            }

            header(
                'Location: messages.php?conversation=' .
                $newId
            );

            exit;

        } catch (Throwable $ex) {
            error_log(
                'Create conversation failed: ' .
                $ex->getMessage()
            );

            flash(
                'error',
                'Unable to start a conversation. Please try again.'
            );

            header('Location: messages.php');
            exit;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SEND MESSAGE
    |--------------------------------------------------------------------------
    */

    $cid =
        (int)(
            $_POST['conversation_id']
            ?? 0
        );

    $text =
        mb_substr(
            trim(
                (string)(
                    $_POST['message']
                    ?? ''
                )
            ),
            0,
            2000
        );

    $s = $pdo->prepare(
        'SELECT
            c.id,
            a.reference_no

         FROM conversations c

         LEFT JOIN appointments a
            ON a.id = c.appointment_id

         WHERE c.id = ?
           AND c.parishioner_id = ?

         LIMIT 1'
    );

    $s->execute([
        $cid,
        $me['id']
    ]);

    $conversation =
        $s->fetch(PDO::FETCH_ASSOC);

    if (
        $conversation &&
        $text !== ''
    ) {
        try {
            $pdo->beginTransaction();

            $pdo->prepare(
                'INSERT INTO conversation_messages
                (
                    conversation_id,
                    sender_id,
                    message
                )
                VALUES (?, ?, ?)'
            )->execute([
                $cid,
                $me['id'],
                $text
            ]);

            $pdo->prepare(
                'UPDATE conversations
                 SET updated_at = NOW()
                 WHERE id = ?'
            )->execute([
                $cid
            ]);

            $senderName =
                trim(
                    (string)(
                        $me['full_name']
                        ?? 'Parishioner'
                    )
                )
                ?: 'Parishioner';

            $notice =
                'New message from ' .
                $senderName;

            if (
                !empty(
                    $conversation['reference_no']
                )
            ) {
                $notice .=
                    ' regarding ' .
                    $conversation['reference_no'];
            }

            $notice .= '.';

            $pdo->prepare(
                "INSERT INTO notifications
                (
                    user_id,
                    title,
                    message
                )

                SELECT
                    id,
                    'New parishioner message',
                    ?

                FROM users

                WHERE role = 'admin'"
            )->execute([
                $notice
            ]);

            $pdo->commit();

        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Parishioner message send failed: ' .
                $ex->getMessage()
            );

            flash(
                'error',
                'Unable to send your message. Please try again.'
            );
        }
    }

    header(
        'Location: messages.php?conversation=' .
        $cid
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| LOAD CONVERSATION LIST
|--------------------------------------------------------------------------
*/

$s = $pdo->prepare(
    "SELECT
        c.*,
        a.reference_no,

        (
            SELECT m.message
            FROM conversation_messages m
            WHERE m.conversation_id = c.id
            ORDER BY m.id DESC
            LIMIT 1
        ) AS last_message,

        (
            SELECT COUNT(*)
            FROM conversation_messages m
            WHERE m.conversation_id = c.id
              AND m.sender_id <> ?
              AND m.read_at IS NULL
        ) AS unread_count

     FROM conversations c

     LEFT JOIN appointments a
        ON a.id = c.appointment_id

     WHERE c.parishioner_id = ?

     ORDER BY
        c.updated_at DESC,
        c.id DESC"
);

$s->execute([
    $me['id'],
    $me['id']
]);

$list =
    $s->fetchAll(
        PDO::FETCH_ASSOC
    );

if (
    !$cid &&
    $list
) {
    $cid =
        (int)$list[0]['id'];
}

/*
|--------------------------------------------------------------------------
| LOAD ACTIVE CONVERSATION
|--------------------------------------------------------------------------
*/

$conv = null;
$msgs = [];

if ($cid) {
    $s = $pdo->prepare(
        'SELECT
            c.*,
            a.reference_no

         FROM conversations c

         LEFT JOIN appointments a
            ON a.id = c.appointment_id

         WHERE c.id = ?
           AND c.parishioner_id = ?'
    );

    $s->execute([
        $cid,
        $me['id']
    ]);

    $conv =
        $s->fetch(
            PDO::FETCH_ASSOC
        );

    if ($conv) {
        /*
        | Mark received messages as read.
        */

        $pdo->prepare(
            'UPDATE conversation_messages
             SET read_at = NOW()

             WHERE conversation_id = ?
               AND sender_id <> ?
               AND read_at IS NULL'
        )->execute([
            $cid,
            $me['id']
        ]);

        /*
        | Load messages.
        */

        $s = $pdo->prepare(
            'SELECT m.*
             FROM conversation_messages m

             WHERE m.conversation_id = ?

             ORDER BY
                m.created_at,
                m.id'
        );

        $s->execute([
            $cid
        ]);

        $msgs =
            $s->fetchAll(
                PDO::FETCH_ASSOC
            );

        /*
        |--------------------------------------------------------------------------
        | FIRST OPEN - ASSISTANT GREETING
        |--------------------------------------------------------------------------
        */

        if (!$msgs) {
            try {
                bot_post(
                    $pdo,
                    (int)$cid,
                    bot_greeting()
                );

                $s = $pdo->prepare(
                    'SELECT m.*
                     FROM conversation_messages m

                     WHERE m.conversation_id = ?

                     ORDER BY
                        m.created_at,
                        m.id'
                );

                $s->execute([
                    $cid
                ]);

                $msgs =
                    $s->fetchAll(
                        PDO::FETCH_ASSOC
                    );

            } catch (Throwable $ex) {
                error_log(
                    'Bot greeting failed: ' .
                    $ex->getMessage()
                );
            }
        }
    }
}

$lastId =
    $msgs
        ? (int)$msgs[
            count($msgs) - 1
        ]['id']
        : 0;

$pageTitle = 'Messages';
$eyebrow = 'Parish Office';

$faqs =
    function_exists('bot_faqs')
        ? bot_faqs()
        : [];

?>
<!doctype html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Messages</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css"
>

<style>

/* =========================================================
   PAGE
   ========================================================= */

.msg-page {
    width: 100%;
}

.msg-wrap {
    display: grid;
    grid-template-columns:
        minmax(280px, 340px)
        minmax(0, 1fr);

    min-height: 650px;

    margin-top: 28px;

    padding: 0 !important;

    overflow: hidden;

    background: #FFFEFA;

    border:
        1px solid #E7CF82;

    border-radius: 20px;

    box-shadow:
        0 18px 50px
        rgba(59, 42, 31, .10);
}

/* =========================================================
   LEFT PANEL
   ========================================================= */

.msg-list {
    display: flex;

    flex-direction: column;

    min-width: 0;
    min-height: 0;

    background: #FFFEFA;

    border-right:
        1px solid #E7CF82;
}

.msg-list-head {
    padding: 22px 20px 18px;

    background:
        linear-gradient(
            145deg,
            #FFF9ED,
            #F6E8C8
        );

    border-bottom:
        1px solid #E7CF82;
}

.msg-list-head h2 {
    margin: 0 0 5px;

    color: #3B2A1F;

    font-size: 20px;
    font-weight: 800;
}

.msg-list-head p {
    margin: 0;

    color: #755719;

    font-size: 12px;
    line-height: 1.5;
}

.msg-new-form {
    margin-top: 14px;
}

.msg-new-btn {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    gap: 7px;

    width: 100%;

    min-height: 42px;

    padding: 9px 14px;

    color: #FFFEFA;

    background: #B58B2A;

    border: 0;
    border-radius: 11px;

    cursor: pointer;

    font-family: inherit;
    font-size: 12px;
    font-weight: 700;

    transition:
        background .18s ease,
        transform .18s ease;
}

.msg-new-btn:hover {
    background: #95701F;

    transform:
        translateY(-1px);
}

/* =========================================================
   CONVERSATION ITEMS
   ========================================================= */

.msg-list-scroll {
    flex: 1;

    min-height: 0;

    overflow-y: auto;
}

.msg-item {
    position: relative;

    display: block;

    padding: 16px 18px;

    color: #3B2A1F;

    text-decoration: none;

    border-bottom:
        1px solid #F0DFA5;

    transition:
        background .15s ease;
}

.msg-item:hover {
    background: #FAF3D7;
}

.msg-item.active {
    background: #F6E8C8;
}

.msg-item.active::before {
    content: "";

    position: absolute;

    top: 0;
    bottom: 0;
    left: 0;

    width: 4px;

    background: #B58B2A;
}

.msg-item-top {
    display: flex;

    align-items: center;
    justify-content: space-between;

    gap: 10px;

    margin-bottom: 5px;
}

.msg-item-title {
    min-width: 0;

    overflow: hidden;

    color: #3B2A1F;

    font-size: 13px;
    font-weight: 800;

    text-overflow: ellipsis;
    white-space: nowrap;
}

.msg-item-badge {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    min-width: 22px;
    height: 22px;

    padding: 0 7px;

    color: #FFF;

    background: #B58B2A;

    border-radius: 999px;

    font-size: 10px;
    font-weight: 800;
}

.msg-item-ref {
    display: block;

    margin-bottom: 4px;

    color: #95701F;

    font-size: 10px;
    font-weight: 700;
}

.msg-item-preview {
    display: block;

    overflow: hidden;

    color: #756B61;

    font-size: 11px;
    line-height: 1.45;

    text-overflow: ellipsis;
    white-space: nowrap;
}

.msg-empty-list {
    padding: 45px 22px;

    color: #756B61;

    text-align: center;

    font-size: 12px;
    line-height: 1.6;
}

/* =========================================================
   RIGHT CHAT PANEL
   ========================================================= */

.msg-chat {
    display: flex;

    flex-direction: column;

    min-width: 0;
    min-height: 0;

    background: #FFF9ED;
}

.msg-chat-head {
    display: flex;

    align-items: center;
    justify-content: space-between;

    gap: 15px;

    min-height: 76px;

    padding: 15px 20px;

    background: #FFFEFA;

    border-bottom:
        1px solid #E7CF82;
}

.msg-chat-head-main {
    display: flex;

    align-items: center;

    gap: 12px;

    min-width: 0;
}

.msg-office-icon {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 42px;
    height: 42px;

    flex: 0 0 42px;

    color: #755719;

    background: #F6E8C8;

    border:
        1px solid #DFC56F;

    border-radius: 50%;

    font-size: 18px;
}

.msg-chat-title {
    min-width: 0;
}

.msg-chat-title strong {
    display: block;

    overflow: hidden;

    color: #3B2A1F;

    font-size: 15px;
    font-weight: 800;

    text-overflow: ellipsis;
    white-space: nowrap;
}

.msg-chat-title small {
    display: block;

    margin-top: 3px;

    overflow: hidden;

    color: #755719;

    font-size: 10px;

    text-overflow: ellipsis;
    white-space: nowrap;
}

.msg-status {
    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 7px 10px;

    color: #755719;

    background: #FAF3D7;

    border:
        1px solid #F0DFA5;

    border-radius: 999px;

    font-size: 10px;
    font-weight: 700;
}

.msg-status::before {
    content: "";

    width: 7px;
    height: 7px;

    background: #6C9B57;

    border-radius: 50%;
}

/* =========================================================
   CHAT BODY
   ========================================================= */

.msg-body {
    display: flex;

    flex: 1;

    flex-direction: column;

    gap: 14px;

    min-height: 430px;

    padding: 22px;

    overflow-y: auto;

    background:
        linear-gradient(
            180deg,
            #FFF9ED,
            #FFFEFA
        );
}

/* =========================================================
   MESSAGE ROW
   ========================================================= */

.msg-row {
    display: flex;

    flex-direction: column;

    align-items: flex-start;
}

.msg-row.mine {
    align-items: flex-end;
}

.msg-row.bot {
    align-items: flex-start;
}

/* =========================================================
   MESSAGE BUBBLE
   ========================================================= */

.msg-bubble {
    position: relative;

    max-width: min(76%, 620px);

    padding: 11px 14px;

    color: #3B2A1F;

    background: #FFF;

    border:
        1px solid #E7CF82;

    border-radius:
        5px 16px 16px 16px;

    box-shadow:
        0 3px 10px
        rgba(59, 42, 31, .05);

    overflow-wrap: anywhere;
}

.msg-row.mine .msg-bubble {
    background: #F6E8C8;

    border-color: #DFC56F;

    border-radius:
        16px 5px 16px 16px;
}

.msg-row.bot .msg-bubble {
    background: #FAF3D7;

    border-color: #DFC56F;
}

.msg-bot-label {
    display: flex;

    align-items: center;

    gap: 6px;

    margin-bottom: 7px;

    color: #755719;

    font-size: 10px;
    font-weight: 800;
}

.msg-bot-icon {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 22px;
    height: 22px;

    color: #755719;

    background: #F6E8C8;

    border:
        1px solid #DFC56F;

    border-radius: 50%;

    font-size: 11px;
}

.msg-text {
    color: #3B2A1F;

    font-size: 13px;
    line-height: 1.6;

    white-space: pre-wrap;
}

/* =========================================================
   MESSAGE META
   ========================================================= */

.msg-meta {
    display: flex;

    align-items: center;

    gap: 5px;

    flex-wrap: wrap;

    margin-top: 6px;

    color: #8A796A;

    font-size: 9px;
}

.msg-row.mine .msg-meta {
    justify-content: flex-end;
}

/* =========================================================
   REACTION BUTTON
   ========================================================= */

.msg-react-btn {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 25px;
    height: 25px;

    padding: 0;

    color: #755719;

    background: transparent;

    border: 0;
    border-radius: 50%;

    cursor: pointer;

    font-size: 14px;

    transition:
        background .15s ease,
        transform .15s ease;
}

.msg-react-btn:hover,
.msg-react-btn.open {
    background: #F0DFA5;

    transform:
        scale(1.05);
}

/* =========================================================
   REACTION CHIPS
   ========================================================= */

.msg-reactions {
    display: none;

    align-items: center;

    gap: 5px;

    flex-wrap: wrap;

    margin-top: 6px;
}

.msg-reactions.has {
    display: flex;
}

.msg-row.mine .msg-reactions {
    justify-content: flex-end;
}

.msg-reaction-chip {
    display: inline-flex;

    align-items: center;

    gap: 4px;

    min-height: 26px;

    padding: 2px 8px;

    color: #3B2A1F;

    background: #FFFEFA;

    border:
        1px solid #E7CF82;

    border-radius: 999px;

    cursor: pointer;

    font-family: inherit;
    font-size: 12px;

    transition:
        background .15s ease,
        border-color .15s ease;
}

.msg-reaction-chip:hover,
.msg-reaction-chip.mine {
    background: #F6E8C8;

    border-color: #C9A646;
}

.msg-reaction-chip b {
    font-size: 9px;
}

/* =========================================================
   REACTION PICKER
   ========================================================= */

.msg-picker {
    position: fixed;

    z-index: 100000;

    display: flex;

    align-items: center;

    gap: 3px;

    padding: 6px;

    background: #FFFEFA;

    border:
        1px solid #E7CF82;

    border-radius: 999px;

    box-shadow:
        0 12px 30px
        rgba(59, 42, 31, .22);
}

.msg-picker[hidden] {
    display: none !important;
}

.msg-picker button {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 34px;
    height: 34px;

    padding: 0;

    background: transparent;

    border: 0;
    border-radius: 50%;

    cursor: pointer;

    font-size: 18px;

    transition:
        background .15s ease,
        transform .15s ease;
}

.msg-picker button:hover {
    background: #F6E8C8;

    transform:
        scale(1.12);
}

/* =========================================================
   ASSISTANT AREA
   ========================================================= */

.msg-assistant {
    padding: 13px 18px;

    background: #FFFEFA;

    border-top:
        1px solid #E7CF82;
}

.msg-assistant-head {
    display: flex;

    align-items: center;
    justify-content: space-between;

    gap: 10px;
}

.msg-assistant-title {
    display: flex;

    align-items: center;

    gap: 8px;

    color: #3B2A1F;

    font-size: 11px;
    font-weight: 800;
}

.msg-assistant-title span:first-child {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 28px;
    height: 28px;

    color: #755719;

    background: #FAF3D7;

    border:
        1px solid #DFC56F;

    border-radius: 50%;
}

.msg-assistant-toggle {
    padding: 7px 11px;

    color: #755719;

    background: #FAF3D7;

    border:
        1px solid #DFC56F;

    border-radius: 999px;

    cursor: pointer;

    font-family: inherit;
    font-size: 10px;
    font-weight: 700;
}

.msg-assistant-toggle:hover {
    background: #F6E8C8;
}

.msg-quick {
    display: flex;

    flex-wrap: wrap;

    gap: 7px;

    margin-top: 10px;
}

.msg-quick[hidden] {
    display: none !important;
}

.msg-quick-btn {
    padding: 7px 10px;

    color: #755719;

    background: #FAF3D7;

    border:
        1px solid #DFC56F;

    border-radius: 999px;

    cursor: pointer;

    font-family: inherit;
    font-size: 10px;
    font-weight: 600;

    line-height: 1.3;
}

.msg-quick-btn:hover:not(:disabled) {
    background: #F6E8C8;

    border-color: #C9A646;
}

.msg-quick-btn:disabled {
    opacity: .55;

    cursor: wait;
}

.msg-human-btn {
    color: #FFFEFA;

    background: #B58B2A;

    border-color: #B58B2A;
}

.msg-human-btn:hover:not(:disabled) {
    color: #FFFEFA;

    background: #95701F;
}

.msg-assistant-status {
    display: flex;

    align-items: center;

    gap: 7px;

    margin-top: 9px;

    padding: 8px 10px;

    color: #755719;

    background: #FFF9ED;

    border:
        1px solid #F0DFA5;

    border-radius: 9px;

    font-size: 10px;
}

.msg-assistant-status[hidden] {
    display: none !important;
}

.msg-assistant-status::before {
    content: "";

    width: 7px;
    height: 7px;

    flex: 0 0 7px;

    background: #C9A646;

    border-radius: 50%;

    animation:
        msgThinking .8s
        infinite alternate;
}

@keyframes msgThinking {
    from {
        opacity: .3;

        transform:
            scale(.75);
    }

    to {
        opacity: 1;

        transform:
            scale(1);
    }
}

/* =========================================================
   ERROR
   ========================================================= */

.msg-error {
    margin: 0;

    padding: 8px 18px;

    color: #8E2A1F;

    background: #FBE9E6;

    border-top:
        1px solid #F1C5BE;

    font-size: 11px;
}

.msg-error[hidden] {
    display: none !important;
}

/* =========================================================
   MESSAGE FORM
   ========================================================= */

.msg-form {
    display: flex;

    align-items: flex-end;

    gap: 10px;

    padding: 14px 18px 17px;

    background: #FFFEFA;

    border-top:
        1px solid #E7CF82;
}

.msg-input-wrap {
    position: relative;

    display: flex;

    flex: 1;

    min-width: 0;
}

.msg-form textarea {
    width: 100%;

    min-height: 46px;
    max-height: 120px;

    padding: 12px 13px;

    color: #3B2A1F;

    background: #FFF;

    border:
        1px solid #DFC56F;

    border-radius: 13px;

    outline: none;

    resize: none;

    box-sizing: border-box;

    font-family: inherit;
    font-size: 12px;
    line-height: 1.5;

    transition:
        border-color .15s ease,
        box-shadow .15s ease;
}

.msg-form textarea:focus {
    border-color: #C9A646;

    box-shadow:
        0 0 0 3px
        rgba(201, 166, 70, .14);
}

.msg-send {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    min-width: 88px;
    height: 46px;

    padding: 0 18px;

    color: #FFFEFA;

    background: #B58B2A;

    border: 0;
    border-radius: 12px;

    cursor: pointer;

    font-family: inherit;
    font-size: 12px;
    font-weight: 700;

    transition:
        background .15s ease,
        transform .15s ease;
}

.msg-send:hover:not(:disabled) {
    background: #95701F;

    transform:
        translateY(-1px);
}

.msg-send:disabled {
    opacity: .6;

    cursor: wait;
}

/* =========================================================
   NO ACTIVE CHAT
   ========================================================= */

.msg-no-chat {
    display: flex;

    flex: 1;

    align-items: center;
    justify-content: center;

    min-height: 620px;

    padding: 30px;

    text-align: center;
}

.msg-no-chat-inner {
    max-width: 380px;
}

.msg-no-chat-icon {
    display: inline-flex;

    align-items: center;
    justify-content: center;

    width: 62px;
    height: 62px;

    margin-bottom: 15px;

    color: #755719;

    background: #F6E8C8;

    border:
        1px solid #DFC56F;

    border-radius: 50%;

    font-size: 25px;
}

.msg-no-chat h3 {
    margin:
        0 0 7px;

    color: #3B2A1F;

    font-size: 17px;
}

.msg-no-chat p {
    margin: 0;

    color: #756B61;

    font-size: 12px;
    line-height: 1.6;
}

/* =========================================================
   MOBILE
   ========================================================= */

@media (max-width: 900px) {

    .msg-wrap {
        grid-template-columns:
            minmax(230px, 280px)
            minmax(0, 1fr);
    }

    .msg-bubble {
        max-width: 84%;
    }
}

@media (max-width: 700px) {

    .msg-wrap {
        display: block;

        min-height: 0;

        margin-top: 18px;

        border-radius: 15px;
    }

    .msg-list {
        border-right: 0;
    }

    .msg-list.mobile-hidden {
        display: none;
    }

    .msg-chat {
        min-height:
            calc(100vh - 150px);
    }

    .msg-chat.mobile-hidden {
        display: none;
    }

    .msg-body {
        min-height: 360px;

        padding: 15px;
    }

    .msg-bubble {
        max-width: 90%;
    }

    .msg-chat-head {
        min-height: 66px;

        padding: 12px 14px;
    }

    .msg-status {
        display: none;
    }

    .msg-assistant {
        padding: 11px 13px;
    }

    .msg-form {
        padding: 11px 12px 13px;
    }

    .msg-send {
        min-width: 70px;

        padding: 0 13px;
    }
}



/* =========================================================
   PARISHIONER MESSAGES - ADMIN-STYLE TWO-COLUMN LAYOUT
   ========================================================= */
.messages-page-body{margin:0;min-width:0;background:#FFF9ED;}
.messages-shell{display:grid!important;grid-template-columns:264px minmax(0,1fr)!important;width:100%!important;min-height:100vh;align-items:stretch;}
.messages-main{display:block!important;width:100%!important;min-width:0!important;max-width:none!important;margin:0!important;overflow-x:hidden;}
.messages-main>.content.msg-page{width:100%!important;max-width:1100px!important;margin:0 auto!important;padding:28px 28px 40px!important;box-sizing:border-box;}
.messages-main .msg-wrap{display:grid!important;grid-template-columns:350px minmax(0,1fr)!important;width:100%!important;max-width:none!important;height:calc(100vh - 210px);min-height:570px;margin:0!important;padding:0!important;overflow:hidden;background:#FFFEFA;border:1px solid #E7CF82;border-radius:20px;box-shadow:0 16px 45px rgba(59,42,31,.10);}
.messages-main .msg-list{display:flex;flex-direction:column;width:100%;min-width:0;min-height:0;background:#FFFEFA;border-right:1px solid #E7CF82;}
.messages-main .msg-list-head{padding:22px 18px 18px;background:#FFFEFA;border-bottom:1px solid #E7CF82;}
.messages-main .msg-list-head h2{margin:0 0 4px;color:#3B2A1F;font-size:24px;font-weight:800;}
.messages-main .msg-list-head p{margin:0 0 15px;color:#95701F;font-size:12px;}
.messages-main .msg-list-scroll{flex:1;min-height:0;overflow-y:auto;overflow-x:hidden;scrollbar-width:thin;scrollbar-color:#DFC56F transparent;}
.messages-main .msg-list-scroll::-webkit-scrollbar{width:6px}.messages-main .msg-list-scroll::-webkit-scrollbar-thumb{background:#DFC56F;border-radius:20px}
.messages-main .msg-new-form{margin:15px 0 0}.messages-main .msg-new-btn{display:flex;align-items:center;justify-content:center;width:100%;min-height:44px;padding:10px 16px;color:#FFFEFA;background:linear-gradient(135deg,#B58B2A,#C99535);border:0;border-radius:999px;box-shadow:0 5px 14px rgba(181,139,42,.18);font-family:inherit;font-size:13px;font-weight:700;cursor:pointer;transition:.18s ease}.messages-main .msg-new-btn:hover{background:#95701F;transform:translateY(-1px)}
.messages-main .msg-item{position:relative;display:block;padding:17px 18px;color:#3B2A1F;background:#FFFEFA;border-bottom:1px solid #F0DFA5;text-decoration:none;transition:background .15s ease}.messages-main .msg-item:hover{background:#FFF9ED}.messages-main .msg-item.active{background:#F6E8C8}.messages-main .msg-item.active::before{content:"";position:absolute;top:9px;bottom:9px;left:0;width:4px;background:#C99535;border-radius:0 6px 6px 0}.messages-main .msg-item-top{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:5px}.messages-main .msg-item-title{overflow:hidden;color:#3B2A1F;font-size:13px;font-weight:800;text-overflow:ellipsis;white-space:nowrap}.messages-main .msg-item-ref{display:block;margin-bottom:5px;color:#B58B2A;font-size:10px;font-weight:700}.messages-main .msg-item-preview{display:block;overflow:hidden;color:#756B61;font-size:11px;text-overflow:ellipsis;white-space:nowrap}
.messages-main .msg-chat{display:flex!important;flex-direction:column!important;width:100%;min-width:0;min-height:0;overflow:hidden;background:#FFF9ED}.messages-main .msg-chat-head{display:flex;align-items:center;justify-content:space-between;flex:0 0 auto;min-height:74px;padding:13px 20px;background:#FFFEFA;border-bottom:1px solid #E7CF82}.messages-main .msg-chat-head-main{display:flex;align-items:center;gap:12px;min-width:0}.messages-main .msg-office-icon{display:flex;align-items:center;justify-content:center;width:46px;height:46px;flex:0 0 46px;color:#FFFEFA;background:#B58B2A;border:none;border-radius:50%;font-size:19px}.messages-main .msg-chat-title strong{display:block;overflow:hidden;color:#3B2A1F;font-size:17px;font-weight:800;text-overflow:ellipsis;white-space:nowrap}.messages-main .msg-chat-title small{display:block;margin-top:2px;color:#95701F;font-size:10px}
.messages-main .msg-body{display:flex;flex:1 1 auto;flex-direction:column;gap:12px;min-height:0!important;padding:20px 22px;overflow-y:auto;overflow-x:hidden;background:#FFF9ED;scrollbar-width:thin;scrollbar-color:#DFC56F transparent}.messages-main .msg-body::-webkit-scrollbar{width:6px}.messages-main .msg-body::-webkit-scrollbar-thumb{background:#DFC56F;border-radius:20px}.messages-main .msg-row{display:flex;flex-direction:column;align-items:flex-start;width:100%}.messages-main .msg-row.mine{align-items:flex-end}.messages-main .msg-bubble{max-width:min(72%,620px);padding:11px 14px;color:#3B2A1F;background:#FFFEFA;border:1px solid #E7CF82;border-radius:5px 16px 16px 16px;box-shadow:0 3px 9px rgba(59,42,31,.04);overflow-wrap:anywhere}.messages-main .msg-row.mine .msg-bubble{background:#F6E8C8;border-color:#DFC56F;border-radius:16px 5px 16px 16px}.messages-main .msg-row.bot .msg-bubble{background:#FFFEFA;border-color:#DFC56F}.messages-main .msg-bot-label{display:flex;align-items:center;gap:6px;margin-bottom:7px;color:#95701F;font-size:10px;font-weight:800}.messages-main .msg-bot-icon{display:inline-flex;align-items:center;justify-content:center;width:23px;height:23px;background:#FAF3D7;border:1px solid #DFC56F;border-radius:50%}.messages-main .msg-text{color:#3B2A1F;font-size:13px;line-height:1.55;white-space:pre-wrap}.messages-main .msg-meta{display:flex;align-items:center;gap:5px;margin-top:5px;color:#8A796A;font-size:9px}.messages-main .msg-row.mine .msg-meta{justify-content:flex-end}.messages-main .msg-react-btn{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;padding:0;color:#95701F;background:transparent;border:0;border-radius:50%;cursor:pointer}.messages-main .msg-react-btn:hover{background:#F0DFA5}
.messages-main .msg-assistant{flex:0 0 auto;padding:10px 17px;background:#FFFEFA;border-top:1px solid #E7CF82}.messages-main .msg-assistant-head{display:flex;align-items:center;justify-content:space-between;gap:10px}.messages-main .msg-assistant-title{display:flex;align-items:center;gap:8px;color:#3B2A1F;font-size:11px;font-weight:800}.messages-main .msg-assistant-toggle{padding:7px 13px;color:#755719;background:#FFF9ED;border:1px solid #DFC56F;border-radius:999px;cursor:pointer;font-family:inherit;font-size:10px;font-weight:700}.messages-main .msg-assistant-toggle:hover{background:#F6E8C8}.messages-main .msg-quick{display:flex;flex-wrap:wrap;gap:7px;margin-top:10px}.messages-main .msg-quick[hidden]{display:none!important}.messages-main .msg-quick-btn{padding:7px 11px;color:#755719;background:#FAF3D7;border:1px solid #DFC56F;border-radius:999px;font-family:inherit;font-size:10px;font-weight:600;cursor:pointer}.messages-main .msg-human-btn{color:#FFFEFA;background:#B58B2A;border-color:#B58B2A}
.messages-main .msg-form{display:flex;align-items:center;gap:10px;flex:0 0 auto;padding:12px 17px 15px;background:#FFFEFA;border-top:1px solid #E7CF82}.messages-main .msg-input-wrap{display:flex;flex:1;min-width:0}.messages-main .msg-form textarea{width:100%;min-height:48px;max-height:110px;padding:13px 17px;color:#3B2A1F;background:#FFF;border:1px solid #DFC56F;border-radius:999px;outline:none;resize:none;box-sizing:border-box;font-family:inherit;font-size:12px;line-height:20px}.messages-main .msg-form textarea:focus{border-color:#B58B2A;box-shadow:0 0 0 3px rgba(181,139,42,.12)}.messages-main .msg-send{display:inline-flex;align-items:center;justify-content:center;min-width:82px;height:48px;padding:0 18px;color:#FFFEFA;background:#B58B2A;border:0;border-radius:999px;font-family:inherit;font-size:12px;font-weight:700;cursor:pointer}.messages-main .msg-send:hover:not(:disabled){background:#95701F}.messages-main .msg-no-chat{display:flex;flex:1;align-items:center;justify-content:center;min-height:500px;padding:30px;text-align:center}
@media(max-width:1100px){.messages-main>.content.msg-page{padding:22px 18px 35px!important}.messages-main .msg-wrap{grid-template-columns:300px minmax(0,1fr)!important}.messages-main .msg-bubble{max-width:82%}}
@media(max-width:760px){.messages-shell{display:block!important;width:100%!important;min-height:100vh!important}.messages-shell>.sidebar{display:flex!important;position:fixed!important;top:0!important;bottom:0!important;left:0!important;width:min(82vw,290px)!important;height:100dvh!important;max-height:100dvh!important;z-index:1200!important;transform:translateX(-105%)!important;transition:transform .25s ease!important}.messages-page-body.nav-open .messages-shell>.sidebar{transform:translateX(0)!important}.messages-page-body.nav-open{overflow:hidden!important}.messages-page-body.nav-open::after{content:"";position:fixed;inset:0;z-index:1100;background:rgba(59,42,31,.48);backdrop-filter:blur(2px)}.messages-main{width:100%!important}.messages-main>.content.msg-page{width:100%!important;padding:12px 12px 28px!important}.messages-main .msg-wrap{display:block!important;width:100%!important;height:auto;min-height:0;border-radius:15px}.messages-main .msg-list{width:100%;border-right:0}.messages-main .msg-list.mobile-hidden{display:none!important}.messages-main .msg-chat{width:100%;min-height:calc(100vh - 135px)}.messages-main .msg-chat.mobile-hidden{display:none!important}.messages-main .msg-chat-head{min-height:66px;padding:10px 13px}.messages-main .msg-office-icon{width:40px;height:40px;flex-basis:40px}.messages-main .msg-chat-title strong{font-size:14px}.messages-main .msg-status{display:none}.messages-main .msg-body{min-height:390px!important;padding:14px 12px}.messages-main .msg-bubble{max-width:91%;padding:10px 12px}.messages-main .msg-text{font-size:12px}.messages-main .msg-assistant{padding:10px 12px}.messages-main .msg-form{gap:7px;padding:10px 11px 12px}.messages-main .msg-form textarea{min-height:44px;padding:11px 14px}.messages-main .msg-send{min-width:65px;height:44px;padding:0 13px}}
@media(max-width:430px){.messages-main>.content.msg-page{padding:8px 8px 22px!important}.messages-main .msg-wrap{border-radius:12px}.messages-main .msg-list-head{padding:18px 14px 15px}.messages-main .msg-list-head h2{font-size:21px}.messages-main .msg-item{padding:15px 14px}.messages-main .msg-chat-head{padding:9px 10px}.messages-main .msg-body{padding:12px 9px}.messages-main .msg-bubble{max-width:94%}.messages-main .msg-assistant-head{align-items:flex-start}.messages-main .msg-assistant-toggle{padding:6px 9px}}

/* =========================================================
   FINAL MOBILE CHAT
   READABLE TEXT + SHORT CONVERSATION
   ========================================================= */

@media (max-width: 760px) {

    /* Whole conversation window */
    .messages-main .msg-wrap {
        height: 72dvh !important;
        max-height: 72dvh !important;
        min-height: 500px !important;

        overflow: hidden !important;

        border-radius: 14px !important;
    }

    /* Chat layout */
    .messages-main .msg-chat {
        display: flex !important;
        flex-direction: column !important;

        height: 100% !important;
        min-height: 0 !important;

        overflow: hidden !important;
    }

    /* =========================
       HEADER
       ========================= */

    .messages-main .msg-chat-head {
        flex: 0 0 auto !important;

        min-height: 56px !important;
        padding: 8px 11px !important;
    }

    .messages-main .msg-chat-head-main {
        gap: 9px !important;
    }

    .messages-main .msg-office-icon {
        width: 38px !important;
        height: 38px !important;
        flex: 0 0 38px !important;

        font-size: 16px !important;
    }

    .messages-main .msg-chat-title strong {
        font-size: 16px !important;
    }

    .messages-main .msg-chat-title small {
        margin-top: 1px !important;

        font-size: 11px !important;
        line-height: 1.3 !important;
    }

    /* =========================
       MESSAGE AREA
       ONLY THIS PART SCROLLS
       ========================= */

    .messages-main .msg-body {
        flex: 1 1 0 !important;

        height: 0 !important;
        min-height: 0 !important;

        overflow-y: auto !important;
        overflow-x: hidden !important;

        padding: 12px 10px !important;

        gap: 9px !important;

        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }

    /* =========================
       MESSAGE BUBBLES
       ========================= */

    .messages-main .msg-bubble {
        max-width: 86% !important;

        padding: 9px 12px !important;
    }

    .messages-main .msg-row.mine .msg-bubble {
        border-radius:
            15px 5px 15px 15px !important;
    }

    .messages-main .msg-row:not(.mine) .msg-bubble {
        border-radius:
            5px 15px 15px 15px !important;
    }

    /* READABLE FOR OLDER USERS */
    .messages-main .msg-text {
        font-size: 16px !important;

        line-height: 1.5 !important;

        letter-spacing: .1px !important;
    }

    /* Parish Assistant label */
    .messages-main .msg-bot-label {
        gap: 5px !important;

        margin-bottom: 6px !important;

        font-size: 12px !important;
        font-weight: 800 !important;
    }

    .messages-main .msg-bot-icon {
        width: 24px !important;
        height: 24px !important;

        font-size: 11px !important;
    }

    /* Time / date */
    .messages-main .msg-meta {
        gap: 4px !important;

        margin-top: 5px !important;

        font-size: 11px !important;
    }

    .messages-main .msg-react-btn {
        width: 25px !important;
        height: 25px !important;

        font-size: 14px !important;
    }

    /* =========================
       ASSISTANT BAR
       ========================= */

    .messages-main .msg-assistant {
        flex: 0 0 auto !important;

        padding: 7px 10px !important;

        background: #FFFEFA !important;
    }

    .messages-main .msg-assistant-head {
        gap: 7px !important;
    }

    .messages-main .msg-assistant-title {
        gap: 6px !important;

        font-size: 13px !important;
    }

    .messages-main .msg-assistant-title span:first-child {
        width: 26px !important;
        height: 26px !important;
    }

    .messages-main .msg-assistant-toggle {
        padding: 6px 10px !important;

        font-size: 12px !important;
    }

    /* FAQ / assistant questions */
    .messages-main .msg-quick {
        max-height: 100px !important;

        overflow-y: auto !important;

        gap: 6px !important;

        margin-top: 7px !important;
    }

    .messages-main .msg-quick-btn {
        padding: 7px 10px !important;

        font-size: 12px !important;
        line-height: 1.3 !important;
    }

    /* =========================
       MESSAGE INPUT
       ========================= */

    .messages-main .msg-form {
        flex: 0 0 auto !important;

        align-items: center !important;

        gap: 7px !important;

        padding:
            8px 9px
            calc(9px + env(safe-area-inset-bottom))
            !important;

        background: #FFFEFA !important;
    }

    .messages-main .msg-form textarea {
        min-height: 44px !important;
        max-height: 82px !important;

        padding: 10px 14px !important;

        font-size: 16px !important;
        line-height: 22px !important;

        border-radius: 999px !important;
    }
/* Office hours are informational, not a live online indicator. */
.msg-chat-head .msg-status {
    white-space: normal;
    line-height: 1.4;
    text-align: center;
}
.msg-chat-head .msg-status::before {
    display: none;
}
@media (max-width: 700px) {
    .messages-main .msg-chat-head .msg-status {
        display: inline-flex !important;
        font-size: 10px;
        padding: 5px 7px;
        max-width: 145px;
    }
}

</style>

</head>

<body class="messages-page-body">

<div class="shell messages-shell">

<?php
require 'includes/sidebar.php';
?>

<main class="main messages-main">

<?php
require 'includes/header.php';
?>

<div class="content msg-page">

    <div class="card msg-wrap">

        <!-- =================================================
             CONVERSATION LIST
             ================================================= -->

        <aside
            class="msg-list
            <?= $conv ? 'mobile-hidden' : '' ?>"
            id="msgListPanel"
        >

            <div class="msg-list-head">

                <h2>Messages</h2>

                <p>
                    Talk with the Parish Office or ask
                    the Parish Assistant for quick help.
                </p>

                <form
                    method="post"
                    class="msg-new-form"
                >

                    <?= csrf_field() ?>

                    <input
                        type="hidden"
                        name="action"
                        value="new"
                    >

                    <button
                        type="submit"
                        class="msg-new-btn"
                    >
                        <span>＋</span>
                        <span>New Conversation</span>
                    </button>

                </form>

            </div>

            <div
                class="msg-list-scroll"
                id="msgConversationList"
            >

                <?php if (!$list): ?>

                    <div class="msg-empty-list">

                        <strong>
                            No conversations yet.
                        </strong>

                        <br><br>

                        Start a general conversation
                        or open Messages from one of
                        your appointments.

                    </div>

                <?php else: ?>

                    <?php foreach ($list as $item): ?>

                        <?php

                        $itemId =
                            (int)$item['id'];

                        $subject =
                            trim(
                                (string)(
                                    $item['subject']
                                    ?? ''
                                )
                            )
                            ?: 'Parish Office';

                        $preview =
                            trim(
                                (string)(
                                    $item['last_message']
                                    ?? ''
                                )
                            )
                            ?: 'No messages yet';

                        $unread =
                            (int)(
                                $item['unread_count']
                                ?? 0
                            );

                        ?>

                        <a
                            href="messages.php?conversation=<?= $itemId ?>"
                            class="msg-item
                            <?= $itemId === $cid ? 'active' : '' ?>"
                            data-conversation="<?= $itemId ?>"
                        >

                            <div class="msg-item-top">

                                <span class="msg-item-title">
                                    <?= h($subject) ?>
                                </span>

                                <?php if ($unread > 0): ?>

                                    <span class="msg-item-badge">
                                        <?= $unread > 99 ? '99+' : $unread ?>
                                    </span>

                                <?php endif; ?>

                            </div>

                            <?php if (!empty($item['reference_no'])): ?>

                                <span class="msg-item-ref">
                                    <?= h($item['reference_no']) ?>
                                </span>

                            <?php endif; ?>

                            <span class="msg-item-preview">
                                <?= h($preview) ?>
                            </span>

                        </a>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

        </aside>

        <!-- =================================================
             ACTIVE CHAT
             ================================================= -->

        <?php if ($conv): ?>

            <section
                class="msg-chat"
                id="msgChatPanel"
            >

                <header class="msg-chat-head">

                    <div class="msg-chat-head-main">

                        <div class="msg-office-icon">
                            💬
                        </div>

                        <div class="msg-chat-title">

                            <strong>
                                <?= h(
                                    $conv['subject']
                                    ?: 'Parish Office'
                                ) ?>
                            </strong>

                            <small>

                                <?php if (
                                    !empty(
                                        $conv['reference_no']
                                    )
                                ): ?>

                                    <?= h(
                                        $conv['reference_no']
                                    ) ?>

                                <?php else: ?>

                                    Parish Office
                                    &amp;
                                    Parish Assistant

                                <?php endif; ?>

                            </small>

                        </div>

                    </div>

                    <div class="msg-status" role="note" aria-label="Parish office hours">
                        Office Hours: 8:00 AM–5:00 PM
                    </div>

                </header>

                <!-- =========================================
                     MESSAGE BODY
                     ========================================= -->

                <div
                    class="msg-body"
                    id="msgBody"
                >

                    <?php foreach ($msgs as $message): ?>

                        <?php

                        $messageId =
                            (int)$message['id'];

                        $mine =
                            (int)$message['sender_id']
                            ===
                            (int)$me['id'];

                        $bot =
                            (int)(
                                $message['is_bot']
                                ?? 0
                            ) === 1;

                        ?>

                        <div
                            class="msg-row
                            <?= $mine ? 'mine' : '' ?>
                            <?= $bot ? 'bot' : '' ?>"
                            data-message-id="<?= $messageId ?>"
                        >

                            <div class="msg-bubble">

                                <?php if ($bot): ?>

                                    <div class="msg-bot-label">

                                        <span class="msg-bot-icon">
                                            ✨
                                        </span>

                                        <span>
                                            Parish Assistant
                                        </span>

                                    </div>

                                <?php endif; ?>

                                <div class="msg-text"><?= h(
                                    $message['message']
                                ) ?></div>

                                <div class="msg-meta">

                                    <span>
                                        <?= date(
                                            'M j, g:i A',
                                            strtotime(
                                                (string)
                                                $message['created_at']
                                            )
                                        ) ?>
                                    </span>

                                    <button
                                        type="button"
                                        class="msg-react-btn"
                                        data-message-id="<?= $messageId ?>"
                                        aria-label="React to message"
                                        title="React"
                                    >
                                        ☺
                                    </button>

                                </div>

                            </div>

                            <div
                                class="msg-reactions"
                                data-reactions-for="<?= $messageId ?>"
                            ></div>

                        </div>

                    <?php endforeach; ?>

                </div>

                <!-- =========================================
                     PARISH ASSISTANT
                     ========================================= -->

                <div class="msg-assistant">

                    <div class="msg-assistant-head">

                        <div class="msg-assistant-title">

                            <span>✨</span>

                            <span>
                                Parish Assistant
                            </span>

                        </div>

                        <button
                            type="button"
                            class="msg-assistant-toggle"
                            id="msgAssistantToggle"
                        >
                            Ask Assistant
                        </button>

                    </div>

                    <div
                        class="msg-quick"
                        id="msgAssistantOptions"
                        hidden
                    >

                        <?php foreach ($faqs as $key => $faq): ?>

                            <button
                                type="button"
                                class="msg-quick-btn"
                                data-bot-question="<?= h(
                                    (string)(
                                        $faq['label']
                                        ?? ''
                                    )
                                ) ?>"
                            >
                                <?= h(
                                    (string)(
                                        $faq['label']
                                        ?? ''
                                    )
                                ) ?>
                            </button>

                        <?php endforeach; ?>

                        <button
                            type="button"
                            class="
                                msg-quick-btn
                                msg-human-btn
                            "
                            id="msgHumanButton"
                        >
                            💬 Chat with Parish Office
                        </button>

                    </div>

                    <div
                        class="msg-assistant-status"
                        id="msgAssistantStatus"
                        hidden
                    >
                        Parish Assistant is thinking...
                    </div>

                </div>

                <div
                    class="msg-error"
                    id="msgError"
                    hidden
                ></div>

                <!-- =========================================
                     SEND FORM
                     ========================================= -->

                <form
                    method="post"
                    class="msg-form"
                    id="msgForm"
                >

                    <?= csrf_field() ?>

                    <input
                        type="hidden"
                        name="conversation_id"
                        id="msgConversationId"
                        value="<?= (int)$cid ?>"
                    >

                    <div class="msg-input-wrap">

                        <textarea
                            name="message"
                            id="msgInput"
                            rows="1"
                            maxlength="2000"
                            placeholder="Type your message..."
                            required
                        ></textarea>

                    </div>

                    <button
                        type="submit"
                        class="msg-send"
                        id="msgSend"
                    >
                        Send
                    </button>

                </form>

            </section>

        <?php else: ?>

            <section
                class="msg-chat"
                id="msgChatPanel"
            >

                <div class="msg-no-chat">

                    <div class="msg-no-chat-inner">

                        <div class="msg-no-chat-icon">
                            💬
                        </div>

                        <h3>
                            Start a conversation
                        </h3>

                        <p>
                            Choose a conversation from
                            the left or start a new one
                            to contact the Parish Office.
                        </p>

                    </div>

                </div>

            </section>

        <?php endif; ?>

    </div>

</div>

</main>

</div>

<?php if ($conv): ?>

<!-- =========================================================
     REACTION PICKER
     ========================================================= -->

<div
    class="msg-picker"
    id="msgPicker"
    hidden
>

    <button
        type="button"
        data-reaction="like"
        title="Like"
    >
        👍
    </button>

    <button
        type="button"
        data-reaction="love"
        title="Love"
    >
        ❤️
    </button>

    <button
        type="button"
        data-reaction="happy"
        title="Happy"
    >
        😊
    </button>

    <button
        type="button"
        data-reaction="wow"
        title="Wow"
    >
        😮
    </button>

    <button
        type="button"
        data-reaction="sad"
        title="Sad"
    >
        😢
    </button>

    <button
        type="button"
        data-reaction="pray"
        title="Pray"
    >
        🙏
    </button>

</div>

<script>

(function () {

    'use strict';

    /* =====================================================
       CONFIGURATION
       ===================================================== */

    const API =
        'chat_api.php';

    const BOT_API =
        'chat_bot.php';

    const POLL_MS =
        3000;

    const CONVERSATION_ID =
        <?= (int)$cid ?>;

    let cursor =
        <?= (int)$lastId ?>;

    let pickerMessageId =
        0;

    let pickerButton =
        null;

    let botBusy =
        false;

    let humanMode =
        false;

    const REACTIONS = {
        like: '👍',
        love: '❤️',
        happy: '😊',
        wow: '😮',
        sad: '😢',
        pray: '🙏'
    };

    /* =====================================================
       ELEMENTS
       ===================================================== */

    const body =
        document.getElementById(
            'msgBody'
        );

    const form =
        document.getElementById(
            'msgForm'
        );

    const input =
        document.getElementById(
            'msgInput'
        );

    const send =
        document.getElementById(
            'msgSend'
        );

    const errorBox =
        document.getElementById(
            'msgError'
        );

    const picker =
        document.getElementById(
            'msgPicker'
        );

    const assistantToggle =
        document.getElementById(
            'msgAssistantToggle'
        );

    const assistantOptions =
        document.getElementById(
            'msgAssistantOptions'
        );

    const assistantStatus =
        document.getElementById(
            'msgAssistantStatus'
        );

    const humanButton =
        document.getElementById(
            'msgHumanButton'
        );

    if (
        !body ||
        !form ||
        !input ||
        !send
    ) {
        return;
    }

    /* =====================================================
       CSRF
       ===================================================== */

    function csrfToken() {

        const field =
            form.querySelector(
                'input[name="_csrf"], ' +
                'input[name="csrf_token"], ' +
                'input[name="csrf"]'
            );

        return field
            ? field.value
            : '';
    }

    function addCsrf(params) {

        const field =
            form.querySelector(
                'input[name="_csrf"], ' +
                'input[name="csrf_token"], ' +
                'input[name="csrf"]'
            );

        if (
            field &&
            field.name
        ) {
            params.set(
                field.name,
                field.value
            );
        }

        return params;
    }

    /* =====================================================
       ESCAPE
       ===================================================== */

    function esc(value) {

        return String(
            value === null ||
            value === undefined
                ? ''
                : value
        )
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    /* =====================================================
       ERROR
       ===================================================== */

    function showError(message) {

        if (!errorBox) {
            return;
        }

        errorBox.textContent =
            message || '';

        errorBox.hidden =
            !message;
    }

    /* =====================================================
       SCROLL
       ===================================================== */

    function scrollBottom() {

        body.scrollTop =
            body.scrollHeight;
    }

    function nearBottom() {

        return (
            body.scrollHeight -
            body.scrollTop -
            body.clientHeight
        ) < 100;
    }

    /* =====================================================
       AUTO RESIZE
       ===================================================== */

    function resizeInput() {

        input.style.height =
            'auto';

        input.style.height =
            Math.min(
                input.scrollHeight,
                120
            ) + 'px';
    }

    input.addEventListener(
        'input',
        resizeInput
    );

    /* =====================================================
       REACTION RENDER
       ===================================================== */

    function renderReactions(
        messageId,
        reactions
    ) {

        const container =
            body.querySelector(
                '[data-reactions-for="' +
                messageId +
                '"]'
            );

        if (!container) {
            return;
        }

        container.innerHTML =
            '';

        const items =
            Array.isArray(reactions)
                ? reactions
                : [];

        items.forEach(function (item) {

            const emoji =
                item.emoji ||
                REACTIONS[
                    item.reaction
                ] ||
                '';

            const count =
                parseInt(
                    item.count,
                    10
                ) || 0;

            if (
                !emoji ||
                count <= 0
            ) {
                return;
            }

            const chip =
                document.createElement(
                    'button'
                );

            chip.type =
                'button';

            chip.className =
                'msg-reaction-chip' +
                (
                    item.mine
                        ? ' mine'
                        : ''
                );

            chip.innerHTML =
                '<span>' +
                esc(emoji) +
                '</span>' +
                '<b>' +
                count +
                '</b>';

            chip.addEventListener(
                'click',
                function () {

                    let reactionKey =
                        '';

                    Object.keys(
                        REACTIONS
                    ).some(
                        function (key) {

                            if (
                                REACTIONS[key]
                                === emoji
                            ) {
                                reactionKey =
                                    key;

                                return true;
                            }

                            return false;
                        }
                    );

                    if (
                        reactionKey
                    ) {
                        react(
                            messageId,
                            reactionKey
                        );
                    }
                }
            );

            container.appendChild(
                chip
            );
        });

        container.classList.toggle(
            'has',
            container.children.length > 0
        );
    }

    /* =====================================================
       MESSAGE ROW
       ===================================================== */

    function appendMessage(message) {

        if (
            !message ||
            !message.id
        ) {
            return;
        }

        const existing =
            body.querySelector(
                '[data-message-id="' +
                message.id +
                '"]'
            );

        if (existing) {

            if (
                Array.isArray(
                    message.reactions
                )
            ) {
                renderReactions(
                    message.id,
                    message.reactions
                );
            }

            return;
        }

        const mine =
            !!message.mine;

        const bot =
            !!message.bot;

        const row =
            document.createElement(
                'div'
            );

        row.className =
            'msg-row' +
            (
                mine
                    ? ' mine'
                    : ''
            ) +
            (
                bot
                    ? ' bot'
                    : ''
            );

        row.dataset.messageId =
            message.id;

        const bubble =
            document.createElement(
                'div'
            );

        bubble.className =
            'msg-bubble';

        if (bot) {

            const label =
                document.createElement(
                    'div'
                );

            label.className =
                'msg-bot-label';

            label.innerHTML =
                '<span class="msg-bot-icon">' +
                '✨' +
                '</span>' +
                '<span>Parish Assistant</span>';

            bubble.appendChild(
                label
            );
        }

        const text =
            document.createElement(
                'div'
            );

        text.className =
            'msg-text';

        text.textContent =
            message.text || '';

        bubble.appendChild(
            text
        );

        const meta =
            document.createElement(
                'div'
            );

        meta.className =
            'msg-meta';

        const time =
            document.createElement(
                'span'
            );

        time.textContent =
            message.time || '';

        meta.appendChild(
            time
        );

        const reactButton =
            document.createElement(
                'button'
            );

        reactButton.type =
            'button';

        reactButton.className =
            'msg-react-btn';

        reactButton.dataset.messageId =
            message.id;

        reactButton.title =
            'React';

        reactButton.setAttribute(
            'aria-label',
            'React to message'
        );

        reactButton.textContent =
            '☺';

        meta.appendChild(
            reactButton
        );

        bubble.appendChild(
            meta
        );

        row.appendChild(
            bubble
        );

        const reactions =
            document.createElement(
                'div'
            );

        reactions.className =
            'msg-reactions';

        reactions.dataset.reactionsFor =
            message.id;

        row.appendChild(
            reactions
        );

        body.appendChild(
            row
        );

        renderReactions(
            message.id,
            message.reactions || []
        );

        cursor =
            Math.max(
                cursor,
                parseInt(
                    message.id,
                    10
                ) || 0
            );
    }

    /* =====================================================
       PICKER
       ===================================================== */

    function closePicker() {

        if (!picker) {
            return;
        }

        picker.hidden =
            true;

        pickerMessageId =
            0;

        if (pickerButton) {
            pickerButton.classList.remove(
                'open'
            );
        }

        pickerButton =
            null;
    }

    function openPicker(
        button,
        messageId
    ) {

        if (!picker) {
            return;
        }

        if (
            pickerMessageId === messageId &&
            !picker.hidden
        ) {
            closePicker();

            return;
        }

        closePicker();

        pickerMessageId =
            messageId;

        pickerButton =
            button;

        button.classList.add(
            'open'
        );

        picker.hidden =
            false;

        const rect =
            button.getBoundingClientRect();

        const pickerWidth =
            picker.offsetWidth || 240;

        const pickerHeight =
            picker.offsetHeight || 46;

        let left =
            rect.left +
            rect.width / 2 -
            pickerWidth / 2;

        let top =
            rect.top -
            pickerHeight -
            8;

        left =
            Math.max(
                8,
                Math.min(
                    left,
                    window.innerWidth -
                    pickerWidth -
                    8
                )
            );

        if (top < 8) {
            top =
                rect.bottom + 8;
        }

        picker.style.left =
            left + 'px';

        picker.style.top =
            top + 'px';
    }

    /* =====================================================
       REACT
       ===================================================== */

    async function react(
        messageId,
        reaction
    ) {

        try {

            const params =
                addCsrf(
                    new URLSearchParams()
                );

            params.set(
                'action',
                'react'
            );

            params.set(
                'message_id',
                messageId
            );

            params.set(
                'reaction',
                reaction
            );

            const response =
                await fetch(
                    API,
                    {
                        method: 'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'Content-Type':
                                'application/x-www-form-urlencoded; charset=UTF-8',

                            'Accept':
                                'application/json'
                        },

                        body:
                            params.toString()
                    }
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.ok
            ) {
                throw new Error(
                    data.error ||
                    'Unable to react.'
                );
            }

            if (
                Array.isArray(
                    data.reactions
                )
            ) {
                renderReactions(
                    messageId,
                    data.reactions
                );
            }

            closePicker();

        } catch (error) {

            console.error(
                'Reaction failed:',
                error
            );

            showError(
                error.message ||
                'Unable to add reaction.'
            );
        }
    }

    body.addEventListener(
        'click',
        function (event) {

            const button =
                event.target.closest(
                    '.msg-react-btn'
                );

            if (!button) {
                return;
            }

            event.stopPropagation();

            openPicker(
                button,
                parseInt(
                    button.dataset.messageId,
                    10
                ) || 0
            );
        }
    );

    if (picker) {

        picker.addEventListener(
            'click',
            function (event) {

                const button =
                    event.target.closest(
                        '[data-reaction]'
                    );

                if (
                    !button ||
                    !pickerMessageId
                ) {
                    return;
                }

                react(
                    pickerMessageId,
                    button.dataset.reaction
                );
            }
        );
    }

    document.addEventListener(
        'click',
        function (event) {

            if (
                picker &&
                !picker.hidden &&
                !picker.contains(
                    event.target
                ) &&
                !event.target.closest(
                    '.msg-react-btn'
                )
            ) {
                closePicker();
            }
        }
    );

    window.addEventListener(
        'resize',
        closePicker
    );

    /* =====================================================
       LOAD MESSAGES
       ===================================================== */

    async function loadMessages(
        after
    ) {

        const response =
            await fetch(
                API +
                '?' +
                new URLSearchParams({
                    action:
                        'messages',

                    conversation:
                        CONVERSATION_ID,

                    after:
                        after || 0
                }),
                {
                    credentials:
                        'same-origin',

                    headers: {
                        'Accept':
                            'application/json'
                    }
                }
            );

        const data =
            await response.json();

        if (
            !response.ok ||
            !data.ok
        ) {
            throw new Error(
                data.error ||
                'Unable to load messages.'
            );
        }

        const shouldScroll =
            nearBottom();

        const messages =
            Array.isArray(
                data.messages
            )
                ? data.messages
                : [];

        messages.forEach(
            appendMessage
        );

        /*
         * Some API versions return all
         * reactions separately.
         */

        if (
            data.reactions &&
            typeof data.reactions ===
                'object'
        ) {
            Object.keys(
                data.reactions
            ).forEach(
                function (messageId) {

                    renderReactions(
                        messageId,
                        data.reactions[
                            messageId
                        ]
                    );
                }
            );
        }

        if (
            shouldScroll &&
            messages.length
        ) {
            scrollBottom();
        }

        return data;
    }

    /* =====================================================
       ASSISTANT STATUS
       ===================================================== */

    function assistantBusy(
        busy,
        text
    ) {

        botBusy =
            !!busy;

        if (assistantStatus) {

            assistantStatus.textContent =
                text ||
                'Parish Assistant is thinking...';

            assistantStatus.hidden =
                !busy;
        }

        document
            .querySelectorAll(
                '.msg-quick-btn'
            )
            .forEach(
                function (button) {

                    button.disabled =
                        !!busy;
                }
            );
    }

    /* =====================================================
       BOT REQUEST
       ===================================================== */

    async function botRequest(
        action,
        extra
    ) {

        const params =
            addCsrf(
                new URLSearchParams()
            );

        params.set(
            'action',
            action
        );

        params.set(
            'conversation_id',
            CONVERSATION_ID
        );

        Object.keys(
            extra || {}
        ).forEach(
            function (key) {

                params.set(
                    key,
                    extra[key]
                );
            }
        );

        const response =
            await fetch(
                BOT_API,
                {
                    method: 'POST',

                    credentials:
                        'same-origin',

                    headers: {
                        'Content-Type':
                            'application/x-www-form-urlencoded; charset=UTF-8',

                        'Accept':
                            'application/json'
                    },

                    body:
                        params.toString()
                }
            );

        const data =
            await response.json();

        if (
            !response.ok ||
            !data.ok
        ) {
            throw new Error(
                data.error ||
                'The Parish Assistant is unavailable.'
            );
        }

        if (
            Array.isArray(
                data.messages
            )
        ) {
            data.messages.forEach(
                appendMessage
            );
        }

        if (data.message) {
            appendMessage(
                data.message
            );
        }

        return data;
    }

    /* =====================================================
       QUICK QUESTION
       ===================================================== */

    document
        .querySelectorAll(
            '[data-bot-question]'
        )
        .forEach(
            function (button) {

                button.addEventListener(
                    'click',
                    async function () {

                        if (botBusy) {
                            return;
                        }

                        const question =
                            (
                                button.dataset
                                    .botQuestion
                                || ''
                            ).trim();

                        if (!question) {
                            return;
                        }

                        showError('');

                        assistantBusy(
                            true,
                            'Parish Assistant is thinking...'
                        );

                        try {

                            await botRequest(
                                'ask_text',
                                {
                                    message:
                                        question
                                }
                            );

                            scrollBottom();

                        } catch (error) {

                            console.error(
                                'Assistant failed:',
                                error
                            );

                            showError(
                                error.message ||
                                'The Parish Assistant could not answer right now.'
                            );

                        } finally {

                            assistantBusy(
                                false
                            );
                        }
                    }
                );
            }
        );

    /* =====================================================
       HUMAN HANDOFF
       ===================================================== */

    if (humanButton) {

        humanButton.addEventListener(
            'click',
            async function () {

                if (botBusy) {
                    return;
                }

                showError('');

                assistantBusy(
                    true,
                    'Connecting you with the Parish Office...'
                );

                try {

                    await botRequest(
                        'human',
                        {}
                    );

                    humanMode =
                        true;

                    if (
                        assistantOptions
                    ) {
                        assistantOptions.hidden =
                            true;
                    }

                    if (
                        assistantToggle
                    ) {
                        assistantToggle.textContent =
                            'Parish Office';
                    }

                    scrollBottom();

                } catch (error) {

                    console.error(
                        'Human handoff failed:',
                        error
                    );

                    showError(
                        error.message ||
                        'Unable to contact the Parish Office.'
                    );

                } finally {

                    assistantBusy(
                        false
                    );
                }
            }
        );
    }

    /* =====================================================
       ASSISTANT TOGGLE
       ===================================================== */

    if (
        assistantToggle &&
        assistantOptions
    ) {

        assistantToggle.addEventListener(
            'click',
            function () {

                assistantOptions.hidden =
                    !assistantOptions.hidden;

                assistantToggle.textContent =
                    assistantOptions.hidden
                        ? 'Ask Assistant'
                        : 'Hide Options';
            }
        );
    }

    /* =====================================================
       SEND NORMAL MESSAGE
       ===================================================== */

    form.addEventListener(
        'submit',
        async function (event) {

            event.preventDefault();

            if (
                send.disabled ||
                botBusy
            ) {
                return;
            }

            const text =
                input.value.trim();

            if (!text) {
                return;
            }

            showError('');

            send.disabled =
                true;

            send.textContent =
                'Sending...';

            try {

                const params =
                    addCsrf(
                        new URLSearchParams()
                    );

                params.set(
                    'action',
                    'send'
                );

                params.set(
                    'conversation_id',
                    CONVERSATION_ID
                );

                params.set(
                    'message',
                    text
                );

                const response =
                    await fetch(
                        API,
                        {
                            method: 'POST',

                            credentials:
                                'same-origin',

                            headers: {
                                'Content-Type':
                                    'application/x-www-form-urlencoded; charset=UTF-8',

                                'Accept':
                                    'application/json'
                            },

                            body:
                                params.toString()
                        }
                    );

                const data =
                    await response.json();

                if (
                    !response.ok ||
                    !data.ok
                ) {
                    throw new Error(
                        data.error ||
                        'Unable to send your message.'
                    );
                }

                if (data.message) {
                    appendMessage(
                        data.message
                    );
                }

                if (
                    Array.isArray(
                        data.messages
                    )
                ) {
                    data.messages.forEach(
                        appendMessage
                    );
                }

                input.value =
                    '';

                resizeInput();

                scrollBottom();

                /*
                |--------------------------------------------------------------------------
                | AUTOMATIC PARISH ASSISTANT
                |--------------------------------------------------------------------------
                |
                | The message is already stored by chat_api.php.
                | Ask chat_bot.php to respond to the latest
                | parishioner message.
                |
                | If humanMode is active, do not let the AI
                | interrupt the Parish Office conversation.
                |
                */

                if (!humanMode) {

                    assistantBusy(
                        true,
                        'Parish Assistant is thinking...'
                    );

                    try {

                        const botData =
                            await botRequest(
                                'auto',
                                {}
                            );

                        if (
                            botData.human_active
                        ) {
                            humanMode =
                                true;
                        }

                        scrollBottom();

                    } catch (botError) {

                        console.error(
                            'Automatic assistant failed:',
                            botError
                        );

                        /*
                         * Do not treat this as a failed
                         * user message. The parishioner's
                         * message was already sent.
                         */

                    } finally {

                        assistantBusy(
                            false
                        );
                    }
                }

            } catch (error) {

                console.error(
                    'Send failed:',
                    error
                );

                showError(
                    error.message ||
                    'Unable to send your message.'
                );

            } finally {

                send.disabled =
                    false;

                send.textContent =
                    'Send';

                input.focus();
            }
        }
    );

    /* =====================================================
       ENTER TO SEND
       ===================================================== */

    input.addEventListener(
        'keydown',
        function (event) {

            if (
                event.key === 'Enter' &&
                !event.shiftKey
            ) {
                event.preventDefault();

                if (
                    typeof form.requestSubmit
                    === 'function'
                ) {
                    form.requestSubmit();

                } else {
                    send.click();
                }
            }
        }
    );

    /* =====================================================
       INITIAL FULL REFRESH
       ===================================================== */

    async function initialRefresh() {

        try {

            const data =
                await loadMessages(0);

            if (
                data &&
                data.human_active
            ) {
                humanMode =
                    true;
            }

        } catch (error) {

            console.error(
                'Initial message refresh failed:',
                error
            );
        }

        scrollBottom();
    }

    /* =====================================================
       POLLING
       ===================================================== */

    async function poll() {

        try {

            const data =
                await loadMessages(
                    cursor
                );

            if (
                data &&
                data.human_active
            ) {
                humanMode =
                    true;
            }

            showError('');

        } catch (error) {

            console.error(
                'Message polling failed:',
                error
            );
        }
    }

    initialRefresh();

    window.setInterval(
        poll,
        POLL_MS
    );

})();

</script>

<?php endif; ?>


<!-- Mobile sidebar drawer control for Messages page -->
<script>
document.addEventListener('DOMContentLoaded', function () {
    const body = document.body;
    const sidebar = document.querySelector('.messages-shell > .sidebar, .sidebar');
    const toggles = document.querySelectorAll('[data-nav-toggle]');

    if (!sidebar || !toggles.length) return;

    function setDrawer(open) {
        body.classList.toggle('nav-open', open);
        toggles.forEach(function (button) {
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    toggles.forEach(function (button) {
        button.setAttribute('aria-expanded', 'false');
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            setDrawer(!body.classList.contains('nav-open'));
        });
    });

    sidebar.querySelectorAll('.nav a').forEach(function (link) {
        link.addEventListener('click', function () {
            setDrawer(false);
        });
    });

    document.addEventListener('click', function (event) {
        if (!body.classList.contains('nav-open')) return;
        if (sidebar.contains(event.target)) return;
        if (event.target.closest('[data-nav-toggle]')) return;
        setDrawer(false);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') setDrawer(false);
    });

    window.addEventListener('resize', function () {
        if (window.innerWidth > 760) setDrawer(false);
    });
});
</script>

</body>
</html>