<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';
require_once __DIR__ . '/includes/chat_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_role('admin', 'login.php');

$u   = current_user();
$uid = (int)$u['id'];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');


function chat_json(array $data, int $status = 200): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}


$method = $_SERVER['REQUEST_METHOD'];

$action = $method === 'POST'
    ? trim((string)($_POST['action'] ?? ''))
    : trim((string)($_GET['action'] ?? 'poll'));


if ($method === 'POST') {
    verify_csrf();
}

// Release the session lock so the 3-4 second polling never blocks
// other pages the admin has open.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}


/*
|--------------------------------------------------------------------------
| POLL  (GET) – new messages, reactions, conversation list, unread count
|--------------------------------------------------------------------------
*/

if ($action === 'poll' && $method === 'GET') {

    $cid   = (int)($_GET['conversation'] ?? 0);
    $after = (int)($_GET['after'] ?? 0);

    $out = [
        'ok'             => true,
        'conversationId' => $cid,
        'messages'       => [],
        'reactions'      => new stdClass(),
    ];

    try {

        if ($cid > 0) {

            // The admin is looking at this conversation right now.
            $pdo->prepare("
                UPDATE conversation_messages
                SET read_at = NOW()
                WHERE conversation_id = ?
                  AND sender_id <> ?
                  AND read_at IS NULL
            ")->execute([$cid, $uid]);

            $stmt = $pdo->prepare("
                SELECT
                    cm.id,
                    cm.sender_id,
                    cm.message,
                    cm.created_at,
                    usr.full_name AS sender_name
                FROM conversation_messages cm
                LEFT JOIN users usr
                    ON usr.id = cm.sender_id
                WHERE cm.conversation_id = ?
                  AND cm.id > ?
                ORDER BY cm.created_at ASC, cm.id ASC
            ");

            $stmt->execute([$cid, $after]);

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out['messages'][] = chat_shape_message($row, $uid);
            }

            $out['reactions'] = (object)chat_reactions_map($pdo, $cid, $uid);
        }

        $out['conversations'] = chat_conversation_items($pdo, $uid);
        $out['totalUnread']   = chat_total_unread($pdo, $uid);

    } catch (Throwable $e) {

        error_log('Chat poll failed: ' . $e->getMessage());

        chat_json(['ok' => false, 'error' => 'Unable to refresh messages.'], 500);
    }

    chat_json($out);
}


/*
|--------------------------------------------------------------------------
| SEND  (POST)
|--------------------------------------------------------------------------
*/

if ($action === 'send' && $method === 'POST') {

    $cid  = (int)($_POST['conversation_id'] ?? 0);
    $text = trim((string)($_POST['message'] ?? ''));

    if ($cid <= 0) {
        chat_json(['ok' => false, 'error' => 'Invalid conversation.'], 422);
    }

    if ($text === '') {
        chat_json(['ok' => false, 'error' => 'Please enter a message.'], 422);
    }

    if (mb_strlen($text) > 2000) {
        chat_json(['ok' => false, 'error' => 'Message is too long (2000 characters max).'], 422);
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

    $check->execute([$cid]);

    $conv = $check->fetch(PDO::FETCH_ASSOC);

    if (!$conv) {
        chat_json(['ok' => false, 'error' => 'Conversation not found.'], 404);
    }

    try {

        $pdo->beginTransaction();

        $pdo->prepare("
            INSERT INTO conversation_messages
                (conversation_id, sender_id, message, created_at)
            VALUES
                (?, ?, ?, NOW())
        ")->execute([$cid, $uid, $text]);

        // Must be read before any other INSERT below.
        $newId = (int)$pdo->lastInsertId();

        $pdo->prepare("
            UPDATE conversations
            SET updated_at = NOW()
            WHERE id = ?
        ")->execute([$cid]);

        try {

            $note = 'You received a new message from the Parish Office.';

            if (!empty($conv['reference_no'])) {
                $note .= ' Appointment: ' . $conv['reference_no'] . '.';
            }

            $pdo->prepare("
                INSERT INTO notifications (user_id, title, message)
                VALUES (?, ?, ?)
            ")->execute([
                $conv['parishioner_id'],
                'New message from Parish Office',
                $note,
            ]);

        } catch (Throwable $notificationError) {
            error_log('Message notification failed: ' . $notificationError->getMessage());
        }

        $pdo->commit();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Smart Parish message send failed: ' . $e->getMessage());

        chat_json(['ok' => false, 'error' => 'Unable to send the message. Please try again.'], 500);
    }

    try {

        $details = 'Message sent to ' . $conv['parishioner_name'];

        if (!empty($conv['reference_no'])) {
            $details .= ' — ' . $conv['reference_no'];
        }

        log_activity($pdo, $uid, 'Message sent', $details);

    } catch (Throwable $logError) {
        error_log('Message activity log failed: ' . $logError->getMessage());
    }

    $stmt = $pdo->prepare("
        SELECT
            cm.id,
            cm.sender_id,
            cm.message,
            cm.created_at,
            usr.full_name AS sender_name
        FROM conversation_messages cm
        LEFT JOIN users usr
            ON usr.id = cm.sender_id
        WHERE cm.id = ?
        LIMIT 1
    ");

    $stmt->execute([$newId]);

    chat_json([
        'ok'      => true,
        'message' => chat_shape_message($stmt->fetch(PDO::FETCH_ASSOC), $uid),
    ]);
}


/*
|--------------------------------------------------------------------------
| REACT  (POST) – add / change / remove my reaction on a message
|--------------------------------------------------------------------------
|
| Same emoji as before  -> removes it (toggle)
| Different emoji       -> replaces it
| No reaction yet       -> adds it
|
*/

if ($action === 'react' && $method === 'POST') {

    $mid = (int)($_POST['message_id'] ?? 0);
    $key = trim((string)($_POST['reaction'] ?? ''));

    if ($mid <= 0 || !isset(CHAT_REACTIONS[$key])) {
        chat_json(['ok' => false, 'error' => 'Invalid reaction.'], 422);
    }

    $stmt = $pdo->prepare("
        SELECT id, conversation_id
        FROM conversation_messages
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$mid]);

    $msg = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$msg) {
        chat_json(['ok' => false, 'error' => 'Message not found.'], 404);
    }

    try {

        $cur = $pdo->prepare("
            SELECT reaction
            FROM message_reactions
            WHERE message_id = ?
              AND user_id = ?
            LIMIT 1
        ");

        $cur->execute([$mid, $uid]);

        $existing = $cur->fetchColumn();

        if ($existing === false) {

            $pdo->prepare("
                INSERT INTO message_reactions (message_id, user_id, reaction)
                VALUES (?, ?, ?)
            ")->execute([$mid, $uid, $key]);

        } elseif ($existing === $key) {

            $pdo->prepare("
                DELETE FROM message_reactions
                WHERE message_id = ?
                  AND user_id = ?
            ")->execute([$mid, $uid]);

        } else {

            $pdo->prepare("
                UPDATE message_reactions
                SET reaction = ?
                WHERE message_id = ?
                  AND user_id = ?
            ")->execute([$key, $mid, $uid]);
        }

    } catch (Throwable $e) {

        error_log('Reaction save failed: ' . $e->getMessage());

        chat_json([
            'ok'    => false,
            'error' => 'Could not save the reaction. Has reactions.sql been run?',
        ], 500);
    }

    chat_json([
        'ok'        => true,
        'reactions' => (object)chat_reactions_map($pdo, (int)$msg['conversation_id'], $uid),
    ]);
}


chat_json(['ok' => false, 'error' => 'Unknown action.'], 400);
