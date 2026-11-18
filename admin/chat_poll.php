<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| chat_poll.php  (shared: admin + parishioner)
| Returns new messages + refreshed conversation list as JSON.
| Used by the dashboard Messages widget (assets/js/live-chat.js).
|
| FIX: the PHP session is now started before current_user() is called.
| Without it, current_user() can return nothing in this file, which made
| the widget show "Session expired. Please sign in again."
|--------------------------------------------------------------------------
*/

require '../config/db.php';
require '../config/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

/* ---------- SESSION ---------- */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ---------- AUTH (JSON 401 instead of a login redirect) ---------- */

$u = function_exists('current_user') ? current_user() : null;

if (!$u || empty($u['id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthenticated']);
    exit;
}

$userId = (int)$u['id'];
$role   = (string)($u['role'] ?? '');

if ($role !== 'admin' && $role !== 'parishioner') {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden', 'role' => $role]);
    exit;
}

$isAdmin = ($role === 'admin');

/* Release the session lock so polling never blocks other requests */
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$conversationId = (int)($_GET['conversation'] ?? 0);
$afterId        = (int)($_GET['after'] ?? 0);

try {

    $newMsgs = [];

    /* ---------- NEW MESSAGES FOR THE OPEN CONVERSATION ---------- */

    if ($conversationId > 0) {

        // Parishioners may only read their own conversations
        $allowed = true;

        if (!$isAdmin) {
            $own = $pdo->prepare("
                SELECT id
                FROM conversations
                WHERE id = ?
                  AND parishioner_id = ?
                LIMIT 1
            ");
            $own->execute([$conversationId, $userId]);
            $allowed = (bool)$own->fetchColumn();
        }

        if ($allowed) {

            $q = $pdo->prepare("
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

            $q->execute([$conversationId, $afterId]);

            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $newMsgs[] = [
                    'id'     => (int)$row['id'],
                    'mine'   => (int)$row['sender_id'] === $userId,
                    'text'   => (string)$row['message'],
                    'sender' => (string)($row['sender_name'] ?? ($isAdmin ? 'Parishioner' : 'Parish Office')),
                    'time'   => date('M j, Y g:i A', strtotime((string)$row['created_at'])),
                ];
            }

            // Chat is open, so incoming messages count as read
            $pdo->prepare("
                UPDATE conversation_messages
                SET read_at = NOW()
                WHERE conversation_id = ?
                  AND sender_id <> ?
                  AND read_at IS NULL
            ")->execute([$conversationId, $userId]);
        }
    }

    /* ---------- CONVERSATION LIST ---------- */

    $sql = "
        SELECT
            c.id,
            u.full_name AS parishioner_name,
            a.reference_no,
            s.name AS service_name,
            (
                SELECT cm.message
                FROM conversation_messages cm
                WHERE cm.conversation_id = c.id
                ORDER BY cm.created_at DESC, cm.id DESC
                LIMIT 1
            ) AS last_message,
            (
                SELECT COUNT(*)
                FROM conversation_messages cm
                WHERE cm.conversation_id = c.id
                  AND cm.sender_id <> ?
                  AND cm.read_at IS NULL
            ) AS unread_count
        FROM conversations c
        JOIN users u
            ON u.id = c.parishioner_id
        LEFT JOIN appointments a
            ON a.id = c.appointment_id
        LEFT JOIN services s
            ON s.id = a.service_id
    ";

    $params = [$userId];

    if (!$isAdmin) {
        $sql    .= " WHERE c.parishioner_id = ? ";
        $params[] = $userId;
    }

    $sql .= " ORDER BY c.updated_at DESC, c.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $totalUnread = 0;
    $list        = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {

        $unread       = (int)$c['unread_count'];
        $totalUnread += $unread;

        $list[] = [
            'id'      => (int)$c['id'],
            'name'    => (string)$c['parishioner_name'],
            'ref'     => (string)($c['reference_no'] ?? ''),
            'service' => (string)($c['service_name'] ?? ''),
            'preview' => (string)($c['last_message'] ?? 'No messages yet'),
            'unread'  => $unread,
        ];
    }

    echo json_encode([
        'messages'      => $newMsgs,
        'conversations' => $list,
        'total_unread'  => $totalUnread,
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {

    error_log('chat_poll failed: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode(['error' => 'poll failed']);
}