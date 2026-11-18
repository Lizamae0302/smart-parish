<?php

declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

header('Content-Type: application/json; charset=utf-8');

$me = current_user();

$myId = (int)($me['id'] ?? 0);

/*
|--------------------------------------------------------------------------
| JSON RESPONSE
|--------------------------------------------------------------------------
*/

function chat_json(
    array $data,
    int $status = 200
): never {

    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}


/*
|--------------------------------------------------------------------------
| REQUEST VALUE
|--------------------------------------------------------------------------
*/

function chat_request(
    string $key,
    mixed $default = null
): mixed {

    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }

    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }

    return $default;
}


/*
|--------------------------------------------------------------------------
| VERIFY CONVERSATION OWNERSHIP
|--------------------------------------------------------------------------
*/

function chat_conversation(
    PDO $pdo,
    int $conversationId,
    int $userId
): ?array {

    if (
        $conversationId <= 0 ||
        $userId <= 0
    ) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.parishioner_id,
            c.appointment_id,
            c.subject,
            c.created_at,
            c.updated_at,
            a.reference_no

        FROM conversations c

        LEFT JOIN appointments a
            ON a.id = c.appointment_id

        WHERE c.id = ?
          AND c.parishioner_id = ?

        LIMIT 1
    ");

    $stmt->execute([
        $conversationId,
        $userId
    ]);

    $row = $stmt->fetch(
        PDO::FETCH_ASSOC
    );

    return $row ?: null;
}


/*
|--------------------------------------------------------------------------
| CHECK MESSAGE_REACTIONS TABLE
|--------------------------------------------------------------------------
*/

function chat_has_reactions_table(
    PDO $pdo
): bool {

    static $available = null;

    if ($available !== null) {
        return $available;
    }

    try {

        $stmt = $pdo->query("
            SHOW TABLES
            LIKE 'message_reactions'
        ");

        $available =
            (bool)$stmt->fetchColumn();

    } catch (Throwable $e) {

        error_log(
            'Reaction table check failed: ' .
            $e->getMessage()
        );

        $available = false;
    }

    return $available;
}


/*
|--------------------------------------------------------------------------
| CHECK IS_BOT COLUMN
|--------------------------------------------------------------------------
*/

function chat_has_bot_column(
    PDO $pdo
): bool {

    static $available = null;

    if ($available !== null) {
        return $available;
    }

    try {

        $stmt = $pdo->query("
            SHOW COLUMNS
            FROM conversation_messages
            LIKE 'is_bot'
        ");

        $available =
            (bool)$stmt->fetch(
                PDO::FETCH_ASSOC
            );

    } catch (Throwable $e) {

        error_log(
            'is_bot column check failed: ' .
            $e->getMessage()
        );

        $available = false;
    }

    return $available;
}


/*
|--------------------------------------------------------------------------
| REACTION MAP
|--------------------------------------------------------------------------
*/

function chat_reaction_map(): array
{
    return [
        'like'  => '👍',
        'love'  => '❤️',
        'happy' => '😊',
        'wow'   => '😮',
        'sad'   => '😢',
        'pray'  => '🙏',
    ];
}


/*
|--------------------------------------------------------------------------
| GET REACTIONS FOR ONE MESSAGE
|--------------------------------------------------------------------------
*/

function chat_message_reactions(
    PDO $pdo,
    int $messageId,
    int $viewerId
): array {

    if (
        $messageId <= 0 ||
        !chat_has_reactions_table($pdo)
    ) {
        return [];
    }

    try {

        $stmt = $pdo->prepare("
            SELECT
                reaction,
                COUNT(*) AS reaction_count,
                MAX(
                    CASE
                        WHEN user_id = ?
                        THEN 1
                        ELSE 0
                    END
                ) AS mine

            FROM message_reactions

            WHERE message_id = ?

            GROUP BY reaction
        ");

        $stmt->execute([
            $viewerId,
            $messageId
        ]);

        $rows = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        $map =
            chat_reaction_map();

        $result = [];

        foreach ($rows as $row) {

            $reaction =
                trim(
                    (string)(
                        $row['reaction']
                        ?? ''
                    )
                );

            if (
                $reaction === '' ||
                !isset($map[$reaction])
            ) {
                continue;
            }

            $result[] = [
                'reaction' =>
                    $reaction,

                'emoji' =>
                    $map[$reaction],

                'count' =>
                    (int)(
                        $row['reaction_count']
                        ?? 0
                    ),

                'mine' =>
                    (int)(
                        $row['mine']
                        ?? 0
                    ) === 1,
            ];
        }

        /*
         * Keep reaction chips in the same
         * order as the picker.
         */

        $order =
            array_keys($map);

        usort(
            $result,
            static function (
                array $a,
                array $b
            ) use ($order): int {

                $aIndex =
                    array_search(
                        $a['reaction'],
                        $order,
                        true
                    );

                $bIndex =
                    array_search(
                        $b['reaction'],
                        $order,
                        true
                    );

                return
                    (int)$aIndex
                    <=>
                    (int)$bIndex;
            }
        );

        return $result;

    } catch (Throwable $e) {

        error_log(
            'Load message reactions failed: ' .
            $e->getMessage()
        );

        return [];
    }
}


/*
|--------------------------------------------------------------------------
| GET REACTIONS FOR MANY MESSAGES
|--------------------------------------------------------------------------
*/

function chat_reactions_for_messages(
    PDO $pdo,
    array $messageIds,
    int $viewerId
): array {

    $messageIds =
        array_values(
            array_unique(
                array_filter(
                    array_map(
                        'intval',
                        $messageIds
                    ),
                    static fn (
                        int $id
                    ): bool => $id > 0
                )
            )
        );

    if (
        !$messageIds ||
        !chat_has_reactions_table($pdo)
    ) {
        return [];
    }

    $result = [];

    foreach ($messageIds as $messageId) {

        $result[(string)$messageId] =
            chat_message_reactions(
                $pdo,
                $messageId,
                $viewerId
            );
    }

    return $result;
}


/*
|--------------------------------------------------------------------------
| FORMAT MESSAGE
|--------------------------------------------------------------------------
*/

function chat_format_message(
    PDO $pdo,
    array $row,
    int $viewerId
): array {

    $messageId =
        (int)(
            $row['id']
            ?? 0
        );

    $senderId =
        (int)(
            $row['sender_id']
            ?? 0
        );

    $mine =
        $senderId === $viewerId;

    $bot =
        (int)(
            $row['is_bot']
            ?? 0
        ) === 1;

    $senderName =
        trim(
            (string)(
                $row['sender_name']
                ?? ''
            )
        );

    $senderRole =
        trim(
            (string)(
                $row['sender_role']
                ?? ''
            )
        );

    if ($bot) {

        $senderName =
            'Parish Assistant';

    } elseif ($mine) {

        $senderName =
            'You';

    } elseif ($senderName === '') {

        $senderName =
            $senderRole === 'admin'
                ? 'Parish Office'
                : 'User';
    }

    $createdAt =
        (string)(
            $row['created_at']
            ?? ''
        );

    $timestamp =
        $createdAt !== ''
            ? strtotime($createdAt)
            : false;

    return [
        'id' =>
            $messageId,

        'conversation_id' =>
            (int)(
                $row['conversation_id']
                ?? 0
            ),

        'sender_id' =>
            $senderId,

        'sender' =>
            $senderName,

        'sender_role' =>
            $senderRole,

        'mine' =>
            $mine,

        'bot' =>
            $bot,

        'text' =>
            (string)(
                $row['message']
                ?? ''
            ),

        'time' =>
            $timestamp
                ? date(
                    'M j, g:i A',
                    $timestamp
                )
                : '',

        'created_at' =>
            $createdAt,

        'read_at' =>
            $row['read_at']
            ?? null,

        'reactions' =>
            chat_message_reactions(
                $pdo,
                $messageId,
                $viewerId
            ),
    ];
}


/*
|--------------------------------------------------------------------------
| LOAD ONE MESSAGE
|--------------------------------------------------------------------------
*/

function chat_load_message(
    PDO $pdo,
    int $messageId,
    int $viewerId
): ?array {

    $botSelect =
        chat_has_bot_column($pdo)
            ? 'COALESCE(cm.is_bot, 0) AS is_bot'
            : '0 AS is_bot';

    $stmt = $pdo->prepare("
        SELECT
            cm.id,
            cm.conversation_id,
            cm.sender_id,
            cm.message,
            cm.created_at,
            cm.read_at,
            {$botSelect},

            sender.full_name AS sender_name,
            sender.role AS sender_role

        FROM conversation_messages cm

        LEFT JOIN users sender
            ON sender.id = cm.sender_id

        WHERE cm.id = ?

        LIMIT 1
    ");

    $stmt->execute([
        $messageId
    ]);

    $row =
        $stmt->fetch(
            PDO::FETCH_ASSOC
        );

    if (!$row) {
        return null;
    }

    return chat_format_message(
        $pdo,
        $row,
        $viewerId
    );
}


/*
|--------------------------------------------------------------------------
| HUMAN ACTIVE
|--------------------------------------------------------------------------
|
| If a real administrator recently replied,
| the Parish Assistant should avoid interrupting.
|
*/

function chat_human_active(
    PDO $pdo,
    int $conversationId
): bool {

    if ($conversationId <= 0) {
        return false;
    }

    try {

        $botCondition =
            chat_has_bot_column($pdo)
                ? 'AND COALESCE(cm.is_bot, 0) = 0'
                : '';

        $stmt = $pdo->prepare("
            SELECT
                cm.created_at

            FROM conversation_messages cm

            INNER JOIN users sender
                ON sender.id = cm.sender_id

            WHERE cm.conversation_id = ?
              AND sender.role = 'admin'
              {$botCondition}

            ORDER BY cm.id DESC

            LIMIT 1
        ");

        $stmt->execute([
            $conversationId
        ]);

        $lastAdminReply =
            $stmt->fetchColumn();

        if (!$lastAdminReply) {
            return false;
        }

        $timestamp =
            strtotime(
                (string)$lastAdminReply
            );

        if (!$timestamp) {
            return false;
        }

        /*
         * Treat the staff conversation as active
         * for 30 minutes after the latest real
         * administrator reply.
         */

        return (
            time() - $timestamp
        ) < (30 * 60);

    } catch (Throwable $e) {

        error_log(
            'Human-active check failed: ' .
            $e->getMessage()
        );

        return false;
    }
}


/*
|--------------------------------------------------------------------------
| GET REQUEST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    $action =
        trim(
            (string)(
                $_GET['action']
                ?? 'list'
            )
        );

    /*
    |--------------------------------------------------------------------------
    | CONVERSATION LIST
    |--------------------------------------------------------------------------
    */

    if (
        $action === 'list' ||
        $action === 'conversations'
    ) {

        try {

            $stmt = $pdo->prepare("
                SELECT
                    c.id,
                    c.appointment_id,
                    c.subject,
                    c.created_at,
                    c.updated_at,
                    a.reference_no,

                    (
                        SELECT cm.message

                        FROM conversation_messages cm

                        WHERE cm.conversation_id = c.id

                        ORDER BY cm.id DESC

                        LIMIT 1
                    ) AS last_message,

                    (
                        SELECT cm.created_at

                        FROM conversation_messages cm

                        WHERE cm.conversation_id = c.id

                        ORDER BY cm.id DESC

                        LIMIT 1
                    ) AS last_message_at,

                    (
                        SELECT COUNT(*)

                        FROM conversation_messages cm

                        WHERE cm.conversation_id = c.id
                          AND cm.sender_id <> ?
                          AND cm.read_at IS NULL
                    ) AS unread_count

                FROM conversations c

                LEFT JOIN appointments a
                    ON a.id = c.appointment_id

                WHERE c.parishioner_id = ?

                ORDER BY
                    COALESCE(
                        c.updated_at,
                        c.created_at
                    ) DESC,
                    c.id DESC
            ");

            $stmt->execute([
                $myId,
                $myId
            ]);

            $rows =
                $stmt->fetchAll(
                    PDO::FETCH_ASSOC
                );

            $conversations = [];

            $totalUnread = 0;

            foreach ($rows as $row) {

                $conversationId =
                    (int)$row['id'];

                $unread =
                    (int)(
                        $row['unread_count']
                        ?? 0
                    );

                $totalUnread +=
                    $unread;

                $subject =
                    trim(
                        (string)(
                            $row['subject']
                            ?? ''
                        )
                    );

                if ($subject === '') {
                    $subject =
                        'Parish Office';
                }

                $lastMessage =
                    trim(
                        (string)(
                            $row['last_message']
                            ?? ''
                        )
                    );

                if ($lastMessage === '') {
                    $lastMessage =
                        'No messages yet';
                }

                $reference =
                    trim(
                        (string)(
                            $row['reference_no']
                            ?? ''
                        )
                    );

                $conversations[] = [
                    'id' =>
                        $conversationId,

                    'name' =>
                        $subject,

                    'subject' =>
                        $subject,

                    'reference' =>
                        $reference,

                    'reference_no' =>
                        $reference,

                    'preview' =>
                        $lastMessage,

                    'last_message' =>
                        $lastMessage,

                    'unread' =>
                        $unread,

                    'unread_count' =>
                        $unread,

                    'updated_at' =>
                        $row['updated_at']
                        ?? null,

                    'last_message_at' =>
                        $row['last_message_at']
                        ?? null,
                ];
            }

            chat_json([
                'ok' =>
                    true,

                'conversations' =>
                    $conversations,

                /*
                 * Keep "items" for compatibility
                 * with older shared widget code.
                 */

                'items' =>
                    $conversations,

                'unread' =>
                    $totalUnread,

                'unread_total' =>
                    $totalUnread,
            ]);

        } catch (Throwable $e) {

            error_log(
                'Conversation list failed: ' .
                $e->getMessage()
            );

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Unable to load conversations.',
                ],
                500
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | LOAD MESSAGES
    |--------------------------------------------------------------------------
    */

    if (
        $action === 'messages' ||
        $action === 'thread'
    ) {

        $conversationId =
            (int)(
                $_GET['conversation']
                ?? $_GET['conversation_id']
                ?? 0
            );

        $after =
            max(
                0,
                (int)(
                    $_GET['after']
                    ?? 0
                )
            );

        $conversation =
            chat_conversation(
                $pdo,
                $conversationId,
                $myId
            );

        if (!$conversation) {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Conversation not found.',
                ],
                404
            );
        }

        try {

            /*
             * Mark messages received from the
             * Parish Office / Assistant as read.
             */

            $stmt = $pdo->prepare("
                UPDATE conversation_messages

                SET read_at = NOW()

                WHERE conversation_id = ?
                  AND sender_id <> ?
                  AND read_at IS NULL
            ");

            $stmt->execute([
                $conversationId,
                $myId
            ]);

            $botSelect =
                chat_has_bot_column($pdo)
                    ? 'COALESCE(cm.is_bot, 0) AS is_bot'
                    : '0 AS is_bot';

            $sql = "
                SELECT
                    cm.id,
                    cm.conversation_id,
                    cm.sender_id,
                    cm.message,
                    cm.created_at,
                    cm.read_at,
                    {$botSelect},

                    sender.full_name AS sender_name,
                    sender.role AS sender_role

                FROM conversation_messages cm

                LEFT JOIN users sender
                    ON sender.id = cm.sender_id

                WHERE cm.conversation_id = ?
            ";

            $params = [
                $conversationId
            ];

            if ($after > 0) {

                $sql .= "
                    AND cm.id > ?
                ";

                $params[] =
                    $after;
            }

            $sql .= "
                ORDER BY cm.id ASC

                LIMIT 300
            ";

            $stmt =
                $pdo->prepare($sql);

            $stmt->execute(
                $params
            );

            $rows =
                $stmt->fetchAll(
                    PDO::FETCH_ASSOC
                );

            $messages = [];

            $messageIds = [];

            foreach ($rows as $row) {

                $message =
                    chat_format_message(
                        $pdo,
                        $row,
                        $myId
                    );

                $messages[] =
                    $message;

                $messageIds[] =
                    (int)$message['id'];
            }

            /*
             * Separate reaction map is returned
             * too, so both the full Messages page
             * and floating widget can use it.
             */

            $reactionMap =
                chat_reactions_for_messages(
                    $pdo,
                    $messageIds,
                    $myId
                );

            $lastId =
                $after;

            if ($messages) {

                $last =
                    end($messages);

                $lastId =
                    (int)(
                        $last['id']
                        ?? $after
                    );
            }

            chat_json([
                'ok' =>
                    true,

                'conversation' => [
                    'id' =>
                        (int)$conversation['id'],

                    'name' =>
                        trim(
                            (string)(
                                $conversation['subject']
                                ?? ''
                            )
                        )
                        ?: 'Parish Office',

                    'subject' =>
                        trim(
                            (string)(
                                $conversation['subject']
                                ?? ''
                            )
                        )
                        ?: 'Parish Office',

                    'reference' =>
                        (string)(
                            $conversation['reference_no']
                            ?? ''
                        ),

                    'reference_no' =>
                        (string)(
                            $conversation['reference_no']
                            ?? ''
                        ),
                ],

                'messages' =>
                    $messages,

                'reactions' =>
                    $reactionMap,

                'last_id' =>
                    $lastId,

                'human_active' =>
                    chat_human_active(
                        $pdo,
                        $conversationId
                    ),
            ]);

        } catch (Throwable $e) {

            error_log(
                'Load conversation messages failed: ' .
                $e->getMessage()
            );

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Unable to load messages.',
                ],
                500
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | UNREAD COUNT
    |--------------------------------------------------------------------------
    */

    if ($action === 'unread') {

        try {

            $stmt = $pdo->prepare("
                SELECT COUNT(*)

                FROM conversation_messages cm

                INNER JOIN conversations c
                    ON c.id = cm.conversation_id

                WHERE c.parishioner_id = ?
                  AND cm.sender_id <> ?
                  AND cm.read_at IS NULL
            ");

            $stmt->execute([
                $myId,
                $myId
            ]);

            $count =
                (int)$stmt->fetchColumn();

            chat_json([
                'ok' =>
                    true,

                'unread' =>
                    $count,

                'unread_total' =>
                    $count,
            ]);

        } catch (Throwable $e) {

            error_log(
                'Unread count failed: ' .
                $e->getMessage()
            );

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Unable to load unread messages.',
                ],
                500
            );
        }
    }


    chat_json(
        [
            'ok' => false,
            'error' =>
                'Unknown request.',
        ],
        400
    );
}


/*
|--------------------------------------------------------------------------
| POST REQUEST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
     * Use the project's existing CSRF helper.
     */

    try {

        verify_csrf();

    } catch (Throwable $e) {

        chat_json(
            [
                'ok' => false,
                'error' =>
                    'Your session has expired. Please refresh the page.',
            ],
            419
        );
    }

    $action =
        trim(
            (string)(
                $_POST['action']
                ?? 'send'
            )
        );


    /*
    |--------------------------------------------------------------------------
    | SEND MESSAGE
    |--------------------------------------------------------------------------
    */

    if ($action === 'send') {

        $conversationId =
            (int)(
                $_POST['conversation_id']
                ?? $_POST['conversation']
                ?? 0
            );

        $message =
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

        $conversation =
            chat_conversation(
                $pdo,
                $conversationId,
                $myId
            );

        if (!$conversation) {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Conversation not found.',
                ],
                404
            );
        }

        if ($message === '') {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Please type a message.',
                ],
                422
            );
        }

        try {

            $pdo->beginTransaction();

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
                $myId,
                $message
            ]);

            $messageId =
                (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("
                UPDATE conversations

                SET updated_at = NOW()

                WHERE id = ?
            ");

            $stmt->execute([
                $conversationId
            ]);

            /*
             * Notify administrator accounts.
             */

            $senderName =
                trim(
                    (string)(
                        $me['full_name']
                        ?? ''
                    )
                )
                ?: 'Parishioner';

            $notification =
                'New message from ' .
                $senderName;

            $reference =
                trim(
                    (string)(
                        $conversation['reference_no']
                        ?? ''
                    )
                );

            if ($reference !== '') {

                $notification .=
                    ' regarding ' .
                    $reference;
            }

            $notification .= '.';

            /*
             * Notifications should not stop
             * messaging if the table differs on
             * an older installation.
             */

            try {

                $stmt = $pdo->prepare("
                    INSERT INTO notifications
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

                    WHERE role = 'admin'
                ");

                $stmt->execute([
                    $notification
                ]);

            } catch (Throwable $notificationError) {

                error_log(
                    'Message notification failed: ' .
                    $notificationError
                        ->getMessage()
                );
            }

            $pdo->commit();

            $saved =
                chat_load_message(
                    $pdo,
                    $messageId,
                    $myId
                );

            chat_json([
                'ok' =>
                    true,

                'message' =>
                    $saved,

                'messages' =>
                    $saved
                        ? [$saved]
                        : [],

                'last_id' =>
                    $messageId,
            ]);

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Send chat message failed: ' .
                $e->getMessage()
            );

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Unable to send your message.',
                ],
                500
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | REACTION
    |--------------------------------------------------------------------------
    */

    if ($action === 'react') {

        if (
            !chat_has_reactions_table($pdo)
        ) {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Message reactions have not been installed yet.',
                ],
                500
            );
        }

        $messageId =
            (int)(
                $_POST['message_id']
                ?? 0
            );

        $reaction =
            trim(
                (string)(
                    $_POST['reaction']
                    ?? ''
                )
            );

        $allowed =
            chat_reaction_map();

        if (
            $messageId <= 0 ||
            !isset(
                $allowed[$reaction]
            )
        ) {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Invalid reaction.',
                ],
                422
            );
        }

        /*
         * Confirm the message belongs to one
         * of this parishioner's conversations.
         */

        $stmt = $pdo->prepare("
            SELECT
                cm.id

            FROM conversation_messages cm

            INNER JOIN conversations c
                ON c.id = cm.conversation_id

            WHERE cm.id = ?
              AND c.parishioner_id = ?

            LIMIT 1
        ");

        $stmt->execute([
            $messageId,
            $myId
        ]);

        if (!$stmt->fetchColumn()) {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Message not found.',
                ],
                404
            );
        }

        try {

            $pdo->beginTransaction();

            /*
             * Read the user's current reaction.
             */

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    reaction

                FROM message_reactions

                WHERE message_id = ?
                  AND user_id = ?

                LIMIT 1

                FOR UPDATE
            ");

            $stmt->execute([
                $messageId,
                $myId
            ]);

            $existing =
                $stmt->fetch(
                    PDO::FETCH_ASSOC
                );

            /*
             * Clicking the same reaction removes it.
             */

            if (
                $existing &&
                (string)$existing['reaction']
                    === $reaction
            ) {

                $stmt = $pdo->prepare("
                    DELETE FROM message_reactions

                    WHERE message_id = ?
                      AND user_id = ?
                ");

                $stmt->execute([
                    $messageId,
                    $myId
                ]);

                $selected = null;

            /*
             * Different reaction:
             * replace the previous one.
             */

            } elseif ($existing) {

                $stmt = $pdo->prepare("
                    UPDATE message_reactions

                    SET
                        reaction = ?,
                        created_at = NOW()

                    WHERE message_id = ?
                      AND user_id = ?
                ");

                $stmt->execute([
                    $reaction,
                    $messageId,
                    $myId
                ]);

                $selected =
                    $reaction;

            /*
             * First reaction.
             */

            } else {

                $stmt = $pdo->prepare("
                    INSERT INTO message_reactions
                    (
                        message_id,
                        user_id,
                        reaction,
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
                    $messageId,
                    $myId,
                    $reaction
                ]);

                $selected =
                    $reaction;
            }

            $pdo->commit();

            chat_json([
                'ok' =>
                    true,

                'message_id' =>
                    $messageId,

                'selected' =>
                    $selected,

                'reactions' =>
                    chat_message_reactions(
                        $pdo,
                        $messageId,
                        $myId
                    ),
            ]);

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Reaction update failed: ' .
                $e->getMessage()
            );

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Unable to update the reaction.',
                ],
                500
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | MARK CONVERSATION AS READ
    |--------------------------------------------------------------------------
    */

    if ($action === 'read') {

        $conversationId =
            (int)(
                $_POST['conversation_id']
                ?? $_POST['conversation']
                ?? 0
            );

        $conversation =
            chat_conversation(
                $pdo,
                $conversationId,
                $myId
            );

        if (!$conversation) {

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Conversation not found.',
                ],
                404
            );
        }

        try {

            $stmt = $pdo->prepare("
                UPDATE conversation_messages

                SET read_at = NOW()

                WHERE conversation_id = ?
                  AND sender_id <> ?
                  AND read_at IS NULL
            ");

            $stmt->execute([
                $conversationId,
                $myId
            ]);

            chat_json([
                'ok' =>
                    true,
            ]);

        } catch (Throwable $e) {

            error_log(
                'Mark chat read failed: ' .
                $e->getMessage()
            );

            chat_json(
                [
                    'ok' => false,
                    'error' =>
                        'Unable to update the conversation.',
                ],
                500
            );
        }
    }


    chat_json(
        [
            'ok' => false,
            'error' =>
                'Unknown request.',
        ],
        400
    );
}


/*
|--------------------------------------------------------------------------
| METHOD NOT ALLOWED
|--------------------------------------------------------------------------
*/

chat_json(
    [
        'ok' => false,
        'error' =>
            'Method not allowed.',
    ],
    405
);