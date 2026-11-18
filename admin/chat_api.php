<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Smart Parish Management System
| File: admin/chat_api.php
|--------------------------------------------------------------------------
|
| Handles the Admin / Super Admin chat system.
|
| Supported actions:
|   GET  ?action=list
|   GET  ?action=messages&conversation=ID
|   GET  ?action=poll&conversation=ID&after=ID
|   POST action=send
|   POST action=react
|
|--------------------------------------------------------------------------
*/

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/config/auth.php';
require_once __DIR__ . '/includes/chat_helpers.php';


/*
|--------------------------------------------------------------------------
| RESPONSE HEADERS
|--------------------------------------------------------------------------
*/

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');


/*
|--------------------------------------------------------------------------
| JSON HELPER
|--------------------------------------------------------------------------
*/

function chat_json(array $data, int $status = 200): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}


/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
|
| helpers.php already starts the PHP session.
|
| auth.php requires helpers.php, therefore DO NOT call session_start()
| again in this API.
|
|--------------------------------------------------------------------------
*/

$u = current_user();


if (!$u || empty($u['id'])) {

    chat_json([
        'ok'      => false,
        'error'   => 'unauthenticated',
        'message' => 'Session expired. Please sign in again.'
    ], 401);
}


/*
|--------------------------------------------------------------------------
| ROLE AUTHORIZATION
|--------------------------------------------------------------------------
|
| Both administrators and super administrators may use the chat.
|
|--------------------------------------------------------------------------
*/

$role = (string)($u['role'] ?? '');


if (!in_array($role, ['admin', 'super_admin'], true)) {

    chat_json([
        'ok'      => false,
        'error'   => 'forbidden',
        'message' => 'You do not have permission to access administrator messages.'
    ], 403);
}


$uid = (int)$u['id'];


/*
|--------------------------------------------------------------------------
| REQUEST
|--------------------------------------------------------------------------
*/

$method = strtoupper(
    (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
);


$action = $method === 'POST'
    ? trim((string)($_POST['action'] ?? ''))
    : trim((string)($_GET['action'] ?? 'poll'));


/*
|--------------------------------------------------------------------------
| CSRF
|--------------------------------------------------------------------------
|
| All requests that modify chat data must contain the normal Smart Parish
| CSRF token.
|
|--------------------------------------------------------------------------
*/

if ($method === 'POST') {

    if (
        !isset($_POST['csrf']) ||
        !hash_equals(
            $_SESSION['csrf'] ?? '',
            (string)$_POST['csrf']
        )
    ) {

        chat_json([
            'ok'      => false,
            'error'   => 'csrf',
            'message' => 'Invalid request token. Please refresh the page and try again.'
        ], 419);
    }
}


/*
|--------------------------------------------------------------------------
| HELPER: LOAD CONVERSATION
|--------------------------------------------------------------------------
*/

function admin_chat_load_thread(
    PDO $pdo,
    int $conversationId,
    int $afterId,
    int $currentUserId,
    bool $widget = false
): ?array {

    /*
    |--------------------------------------------------------------------------
    | Conversation information
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.parishioner_id,
            c.appointment_id,
            u.full_name AS parishioner_name,
            a.reference_no,
            s.name AS service_name

        FROM conversations c

        INNER JOIN users u
            ON u.id = c.parishioner_id

        LEFT JOIN appointments a
            ON a.id = c.appointment_id

        LEFT JOIN services s
            ON s.id = a.service_id

        WHERE c.id = ?

        LIMIT 1
    ");

    $stmt->execute([$conversationId]);

    $conversation = $stmt->fetch(PDO::FETCH_ASSOC);


    if (!$conversation) {
        return null;
    }


    /*
    |--------------------------------------------------------------------------
    | MARK PARISHIONER MESSAGES AS READ
    |--------------------------------------------------------------------------
    */

    try {

        $mark = $pdo->prepare("
            UPDATE conversation_messages cm

            INNER JOIN users sender
                ON sender.id = cm.sender_id

            SET cm.read_at = NOW()

            WHERE cm.conversation_id = ?
              AND cm.read_at IS NULL
              AND sender.role = 'parishioner'
        ");

        $mark->execute([$conversationId]);

    } catch (Throwable $e) {

        /*
         * Do not destroy the chat just because read_at could not be updated.
         */

        error_log(
            'Chat mark-as-read error: ' .
            $e->getMessage()
        );
    }


    /*
    |--------------------------------------------------------------------------
    | LOAD MESSAGES
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            cm.id,
            cm.conversation_id,
            cm.sender_id,
            cm.message,
            cm.created_at,
            cm.read_at,
            sender.full_name AS sender_name,
            sender.role AS sender_role

        FROM conversation_messages cm

        LEFT JOIN users sender
            ON sender.id = cm.sender_id

        WHERE cm.conversation_id = ?
          AND cm.id > ?

        ORDER BY
            cm.created_at ASC,
            cm.id ASC
    ");

    $stmt->execute([
        $conversationId,
        $afterId
    ]);


    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $messages = [];


    foreach ($rows as $row) {

        /*
        |--------------------------------------------------------------------------
        | Use your existing helper when available
        |--------------------------------------------------------------------------
        */

        if (function_exists('chat_shape_message')) {

            $message = chat_shape_message(
                $row,
                $currentUserId
            );

        } else {

            $message = [
                'id'        => (int)$row['id'],
                'sender_id' => (int)$row['sender_id'],
                'sender'    => (string)($row['sender_name'] ?? ''),
                'message'   => (string)$row['message'],
                'mine'      => (int)$row['sender_id'] === $currentUserId,
                'created_at'=> (string)$row['created_at']
            ];
        }


        /*
        |--------------------------------------------------------------------------
        | Friendly timestamp for floating widget
        |--------------------------------------------------------------------------
        */

        if ($widget) {

            $message['time'] = date(
                'M j, g:i A',
                strtotime((string)$row['created_at'])
            );
        }


        $messages[] = $message;
    }


    /*
    |--------------------------------------------------------------------------
    | Reactions
    |--------------------------------------------------------------------------
    */

    $reactions = [];

    if (function_exists('chat_reactions_map')) {

        try {

            $reactions = chat_reactions_map(
                $pdo,
                $conversationId,
                $currentUserId
            );

        } catch (Throwable $e) {

            error_log(
                'Chat reactions error: ' .
                $e->getMessage()
            );

            $reactions = [];
        }
    }


    return [

        'conversation' => [

            'id' => (int)$conversation['id'],

            'name' => (string)(
                $conversation['parishioner_name']
                ?? 'Parishioner'
            ),

            'ref' => (string)(
                $conversation['reference_no']
                ?? ''
            ),

            'service' => (string)(
                $conversation['service_name']
                ?? ''
            )

        ],

        'messages' => $messages,

        'reactions' => (object)$reactions
    ];
}


/*
|--------------------------------------------------------------------------
| HELPER: FALLBACK CONVERSATION LIST
|--------------------------------------------------------------------------
|
| chat_helpers.php should normally provide chat_conversation_items().
|
| This fallback prevents the floating widget from becoming completely blank
| if that helper fails.
|
|--------------------------------------------------------------------------
*/

function admin_chat_fallback_list(
    PDO $pdo
): array {

    $stmt = $pdo->query("
        SELECT
            c.id,
            c.parishioner_id,
            c.appointment_id,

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
                SELECT cm.created_at
                FROM conversation_messages cm
                WHERE cm.conversation_id = c.id
                ORDER BY cm.created_at DESC, cm.id DESC
                LIMIT 1
            ) AS last_message_at,

            (
                SELECT COUNT(*)

                FROM conversation_messages unread_message

                INNER JOIN users unread_sender
                    ON unread_sender.id = unread_message.sender_id

                WHERE unread_message.conversation_id = c.id
                  AND unread_message.read_at IS NULL
                  AND unread_sender.role = 'parishioner'
            ) AS unread_count

        FROM conversations c

        INNER JOIN users u
            ON u.id = c.parishioner_id

        LEFT JOIN appointments a
            ON a.id = c.appointment_id

        LEFT JOIN services s
            ON s.id = a.service_id

        ORDER BY
            COALESCE(
                last_message_at,
                c.updated_at
            ) DESC,
            c.id DESC
    ");


    $result = [];


    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $name = trim(
            (string)($row['parishioner_name'] ?? '')
        );


        if ($name === '') {
            $name = 'Parishioner';
        }


        /*
        |--------------------------------------------------------------------------
        | Initials
        |--------------------------------------------------------------------------
        */

        $initials = '';

        foreach (
            preg_split('/\s+/', $name) ?: []
            as $part
        ) {

            if ($part === '') {
                continue;
            }

            $initials .= mb_strtoupper(
                mb_substr($part, 0, 1)
            );

            if (mb_strlen($initials) >= 2) {
                break;
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Last message preview
        |--------------------------------------------------------------------------
        */

        $preview = trim(
            (string)($row['last_message'] ?? '')
        );


        if ($preview === '') {
            $preview = 'No messages yet.';
        }


        if (mb_strlen($preview) > 70) {

            $preview =
                mb_substr($preview, 0, 67) .
                '...';
        }


        /*
        |--------------------------------------------------------------------------
        | Time
        |--------------------------------------------------------------------------
        */

        $time = '';

        if (!empty($row['last_message_at'])) {

            $time = date(
                'M j, g:i A',
                strtotime(
                    (string)$row['last_message_at']
                )
            );
        }


        $result[] = [

            'id' => (int)$row['id'],

            'name' => $name,

            'initials' => $initials,

            'reference' => (string)(
                $row['reference_no']
                ?? ''
            ),

            'service' => (string)(
                $row['service_name']
                ?? ''
            ),

            'preview' => $preview,

            'unread' => (int)(
                $row['unread_count']
                ?? 0
            ),

            'time' => $time

        ];
    }


    return $result;
}


/*
|--------------------------------------------------------------------------
| HELPER: GET CONVERSATION ITEMS SAFELY
|--------------------------------------------------------------------------
*/

function admin_chat_conversation_items(
    PDO $pdo,
    int $uid
): array {

    if (function_exists('chat_conversation_items')) {

        try {

            return chat_conversation_items(
                $pdo,
                $uid
            );

        } catch (Throwable $e) {

            error_log(
                'chat_conversation_items failed. Using fallback. Error: ' .
                $e->getMessage()
            );
        }
    }


    return admin_chat_fallback_list($pdo);
}


/*
|--------------------------------------------------------------------------
| HELPER: TOTAL UNREAD
|--------------------------------------------------------------------------
*/

function admin_chat_total_unread(
    PDO $pdo,
    int $uid
): int {

    if (function_exists('chat_total_unread')) {

        try {

            return (int)chat_total_unread(
                $pdo,
                $uid
            );

        } catch (Throwable $e) {

            error_log(
                'chat_total_unread failed: ' .
                $e->getMessage()
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Fallback
    |--------------------------------------------------------------------------
    */

    try {

        $stmt = $pdo->query("
            SELECT COUNT(*)

            FROM conversation_messages cm

            INNER JOIN users sender
                ON sender.id = cm.sender_id

            WHERE cm.read_at IS NULL
              AND sender.role = 'parishioner'
        ");


        return (int)$stmt->fetchColumn();

    } catch (Throwable $e) {

        error_log(
            'Fallback unread count failed: ' .
            $e->getMessage()
        );

        return 0;
    }
}


/*
|--------------------------------------------------------------------------
| MAIN API
|--------------------------------------------------------------------------
*/

try {


/*
|--------------------------------------------------------------------------
| LIST CONVERSATIONS
|--------------------------------------------------------------------------
*/

if ($method === 'GET' && $action === 'list') {

    $items = admin_chat_conversation_items(
        $pdo,
        $uid
    );


    $conversations = [];


    foreach ($items as $item) {

        /*
         * Support both your existing helper names and fallback names.
         */

        $conversations[] = [

            'id' => (int)(
                $item['id']
                ?? 0
            ),

            'name' => (string)(
                $item['name']
                ?? $item['parishioner_name']
                ?? 'Parishioner'
            ),

            'initials' => (string)(
                $item['initials']
                ?? ''
            ),

            'ref' => (string)(
                $item['reference']
                ?? $item['ref']
                ?? $item['reference_no']
                ?? ''
            ),

            'service' => (string)(
                $item['service']
                ?? $item['service_name']
                ?? ''
            ),

            'preview' => (string)(
                $item['preview']
                ?? $item['last_message']
                ?? ''
            ),

            'unread' => (int)(
                $item['unread']
                ?? $item['unread_count']
                ?? 0
            ),

            'time' => (string)(
                $item['time']
                ?? ''
            )

        ];
    }


    chat_json([

        'ok' => true,

        'role' => $role,

        'conversations' => $conversations,

        'total_unread' => admin_chat_total_unread(
            $pdo,
            $uid
        )

    ]);
}


/*
|--------------------------------------------------------------------------
| LOAD CONVERSATION MESSAGES
|--------------------------------------------------------------------------
*/

if (
    $method === 'GET' &&
    $action === 'messages'
) {

    $conversationId = (int)(
        $_GET['conversation'] ?? 0
    );


    $after = max(
        0,
        (int)($_GET['after'] ?? 0)
    );


    if ($conversationId <= 0) {

        chat_json([
            'ok'      => false,
            'error'   => 'invalid_conversation',
            'message' => 'Invalid conversation.'
        ], 422);
    }


    $thread = admin_chat_load_thread(
        $pdo,
        $conversationId,
        $after,
        $uid,
        true
    );


    if (!$thread) {

        chat_json([
            'ok'      => false,
            'error'   => 'not_found',
            'message' => 'Conversation not found.'
        ], 404);
    }


    $thread['ok'] = true;


    $thread['total_unread'] =
        admin_chat_total_unread(
            $pdo,
            $uid
        );


    chat_json($thread);
}


/*
|--------------------------------------------------------------------------
| POLL
|--------------------------------------------------------------------------
|
| Used by the full messages page and can also be used for live refresh.
|
|--------------------------------------------------------------------------
*/

if (
    $method === 'GET' &&
    $action === 'poll'
) {

    $conversationId = (int)(
        $_GET['conversation'] ?? 0
    );


    $after = max(
        0,
        (int)($_GET['after'] ?? 0)
    );


    $response = [

        'ok' => true,

        'conversationId' =>
            $conversationId,

        'messages' => [],

        'reactions' =>
            new stdClass(),

        'conversations' =>
            admin_chat_conversation_items(
                $pdo,
                $uid
            ),

        'totalUnread' =>
            admin_chat_total_unread(
                $pdo,
                $uid
            )

    ];


    if ($conversationId > 0) {

        $thread = admin_chat_load_thread(
            $pdo,
            $conversationId,
            $after,
            $uid,
            false
        );


        if ($thread) {

            $response['messages'] =
                $thread['messages'];


            $response['reactions'] =
                $thread['reactions'];
        }
    }


    chat_json($response);
}


/*
|--------------------------------------------------------------------------
| SEND MESSAGE
|--------------------------------------------------------------------------
*/

if (
    $method === 'POST' &&
    $action === 'send'
) {

    $conversationId = (int)(
        $_POST['conversation_id']
        ?? 0
    );


    $text = trim(
        (string)(
            $_POST['message']
            ?? ''
        )
    );


    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    if ($conversationId <= 0) {

        chat_json([
            'ok'      => false,
            'error'   => 'invalid_conversation',
            'message' => 'Invalid conversation.'
        ], 422);
    }


    if ($text === '') {

        chat_json([
            'ok'      => false,
            'error'   => 'empty_message',
            'message' => 'Please enter a message.'
        ], 422);
    }


    if (mb_strlen($text) > 2000) {

        chat_json([
            'ok'      => false,
            'error'   => 'message_too_long',
            'message' => 'Message must not exceed 2000 characters.'
        ], 422);
    }


    /*
    |--------------------------------------------------------------------------
    | Verify conversation
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.parishioner_id,
            u.full_name AS parishioner_name,
            a.reference_no

        FROM conversations c

        INNER JOIN users u
            ON u.id = c.parishioner_id

        LEFT JOIN appointments a
            ON a.id = c.appointment_id

        WHERE c.id = ?

        LIMIT 1
    ");


    $stmt->execute([
        $conversationId
    ]);


    $conversation =
        $stmt->fetch(PDO::FETCH_ASSOC);


    if (!$conversation) {

        chat_json([
            'ok'      => false,
            'error'   => 'not_found',
            'message' => 'Conversation not found.'
        ], 404);
    }


    /*
    |--------------------------------------------------------------------------
    | Insert message
    |--------------------------------------------------------------------------
    */

    $pdo->beginTransaction();


    try {

        $stmt = $pdo->prepare("
            INSERT INTO conversation_messages
            (
                conversation_id,
                sender_id,
                message,
                created_at
            )

            VALUES
            (
                ?,
                ?,
                ?,
                NOW()
            )
        ");


        $stmt->execute([
            $conversationId,
            $uid,
            $text
        ]);


        /*
         * IMPORTANT:
         * Get message ID immediately.
         */

        $newMessageId =
            (int)$pdo->lastInsertId();


        /*
        |--------------------------------------------------------------------------
        | Update conversation timestamp
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            UPDATE conversations

            SET updated_at = NOW()

            WHERE id = ?
        ");


        $stmt->execute([
            $conversationId
        ]);


        /*
        |--------------------------------------------------------------------------
        | Notification
        |--------------------------------------------------------------------------
        */

        try {

            $notificationMessage =
                'You received a new message from the Parish Office.';


            if (
                !empty(
                    $conversation['reference_no']
                )
            ) {

                $notificationMessage .=
                    ' Reference: ' .
                    $conversation['reference_no'] .
                    '.';
            }


            $stmt = $pdo->prepare("
                INSERT INTO notifications
                (
                    user_id,
                    title,
                    message
                )

                VALUES
                (
                    ?,
                    ?,
                    ?
                )
            ");


            $stmt->execute([

                (int)$conversation[
                    'parishioner_id'
                ],

                'New message from Parish Office',

                $notificationMessage

            ]);

        } catch (Throwable $notificationError) {

            /*
             * A notification problem must NOT stop the message.
             */

            error_log(
                'Chat notification failed: ' .
                $notificationError->getMessage()
            );
        }


        $pdo->commit();


    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }


        throw $e;
    }


    /*
    |--------------------------------------------------------------------------
    | Activity log
    |--------------------------------------------------------------------------
    */

    try {

        $details =
            'Message sent to ' .
            (
                $conversation['parishioner_name']
                ?? 'Parishioner'
            );


        if (
            !empty(
                $conversation['reference_no']
            )
        ) {

            $details .=
                ' — ' .
                $conversation['reference_no'];
        }


        log_activity(
            $pdo,
            $uid,
            'Message sent',
            $details
        );

    } catch (Throwable $e) {

        error_log(
            'Chat activity logging failed: ' .
            $e->getMessage()
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Reload newly inserted message
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            cm.id,
            cm.conversation_id,
            cm.sender_id,
            cm.message,
            cm.created_at,
            cm.read_at,
            sender.full_name AS sender_name,
            sender.role AS sender_role

        FROM conversation_messages cm

        LEFT JOIN users sender
            ON sender.id = cm.sender_id

        WHERE cm.id = ?

        LIMIT 1
    ");


    $stmt->execute([
        $newMessageId
    ]);


    $row =
        $stmt->fetch(PDO::FETCH_ASSOC);


    if (!$row) {

        chat_json([
            'ok'      => true,
            'message' => [
                'id'      => $newMessageId,
                'message' => $text,
                'mine'    => true,
                'time'    => date('M j, g:i A')
            ]
        ]);
    }


    if (function_exists('chat_shape_message')) {

        $message =
            chat_shape_message(
                $row,
                $uid
            );

    } else {

        $message = [

            'id' =>
                (int)$row['id'],

            'sender_id' =>
                (int)$row['sender_id'],

            'sender' =>
                (string)(
                    $row['sender_name']
                    ?? ''
                ),

            'message' =>
                (string)$row['message'],

            'mine' =>
                (int)$row['sender_id']
                === $uid,

            'created_at' =>
                (string)$row['created_at']

        ];
    }


    $message['time'] = date(
        'M j, g:i A',
        strtotime(
            (string)$row['created_at']
        )
    );


    chat_json([
        'ok'      => true,
        'message' => $message
    ]);
}


/*
|--------------------------------------------------------------------------
| REACTION
|--------------------------------------------------------------------------
*/

if (
    $method === 'POST' &&
    $action === 'react'
) {

    $messageId = (int)(
        $_POST['message_id']
        ?? 0
    );


    $reaction = trim(
        (string)(
            $_POST['reaction']
            ?? ''
        )
    );


    /*
    |--------------------------------------------------------------------------
    | Validate allowed reaction
    |--------------------------------------------------------------------------
    */

    if (
        $messageId <= 0 ||
        !defined('CHAT_REACTIONS') ||
        !isset(CHAT_REACTIONS[$reaction])
    ) {

        chat_json([
            'ok'      => false,
            'error'   => 'invalid_reaction',
            'message' => 'Invalid reaction.'
        ], 422);
    }


    /*
    |--------------------------------------------------------------------------
    | Verify message
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            id,
            conversation_id

        FROM conversation_messages

        WHERE id = ?

        LIMIT 1
    ");


    $stmt->execute([
        $messageId
    ]);


    $chatMessage =
        $stmt->fetch(PDO::FETCH_ASSOC);


    if (!$chatMessage) {

        chat_json([
            'ok'      => false,
            'error'   => 'message_not_found',
            'message' => 'Message not found.'
        ], 404);
    }


    /*
    |--------------------------------------------------------------------------
    | Existing reaction
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT reaction

        FROM message_reactions

        WHERE message_id = ?
          AND user_id = ?

        LIMIT 1
    ");


    $stmt->execute([
        $messageId,
        $uid
    ]);


    $existing =
        $stmt->fetchColumn();


    /*
    |--------------------------------------------------------------------------
    | No existing reaction
    |--------------------------------------------------------------------------
    */

    if ($existing === false) {

        $stmt = $pdo->prepare("
            INSERT INTO message_reactions
            (
                message_id,
                user_id,
                reaction
            )

            VALUES
            (
                ?,
                ?,
                ?
            )
        ");


        $stmt->execute([
            $messageId,
            $uid,
            $reaction
        ]);

    }


    /*
    |--------------------------------------------------------------------------
    | Same reaction = remove it
    |--------------------------------------------------------------------------
    */

    elseif ((string)$existing === $reaction) {

        $stmt = $pdo->prepare("
            DELETE FROM message_reactions

            WHERE message_id = ?
              AND user_id = ?
        ");


        $stmt->execute([
            $messageId,
            $uid
        ]);

    }


    /*
    |--------------------------------------------------------------------------
    | Different reaction = change it
    |--------------------------------------------------------------------------
    */

    else {

        $stmt = $pdo->prepare("
            UPDATE message_reactions

            SET reaction = ?

            WHERE message_id = ?
              AND user_id = ?
        ");


        $stmt->execute([
            $reaction,
            $messageId,
            $uid
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Return updated reaction map
    |--------------------------------------------------------------------------
    */

    $reactionMap = [];


    if (function_exists('chat_reactions_map')) {

        $reactionMap =
            chat_reactions_map(
                $pdo,
                (int)$chatMessage[
                    'conversation_id'
                ],
                $uid
            );
    }


    chat_json([

        'ok' => true,

        'reactions' =>
            (object)$reactionMap

    ]);
}


/*
|--------------------------------------------------------------------------
| UNKNOWN ACTION
|--------------------------------------------------------------------------
*/

chat_json([
    'ok'      => false,
    'error'   => 'unknown_action',
    'message' => 'Unknown chat action.'
], 400);


}
/*
|--------------------------------------------------------------------------
| GLOBAL ERROR HANDLER
|--------------------------------------------------------------------------
*/
catch (Throwable $e) {


    error_log(
        'Smart Parish chat API error: ' .
        $e->getMessage()
    );


    /*
    |--------------------------------------------------------------------------
    | Show technical errors only on localhost.
    |--------------------------------------------------------------------------
    */

    $remote =
        (string)(
            $_SERVER['REMOTE_ADDR']
            ?? ''
        );


    $localhost = in_array(
        $remote,
        [
            '127.0.0.1',
            '::1'
        ],
        true
    );


    chat_json([

        'ok' => false,

        'error' => 'server_error',

        'message' =>
            'The messaging service encountered an error.',

        'detail' =>
            $localhost
                ? $e->getMessage()
                : ''

    ], 500);
}