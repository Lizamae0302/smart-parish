<?php

declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';
require '../config/chatbot.php';

require_role('parishioner', 'login.php');

header('Content-Type: application/json; charset=utf-8');

$me = current_user();

$myId = (int)($me['id'] ?? 0);


/*
|--------------------------------------------------------------------------
| JSON RESPONSE
|--------------------------------------------------------------------------
*/

function bot_json(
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
| CHECK IS_BOT COLUMN
|--------------------------------------------------------------------------
*/

function bot_api_has_bot_column(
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
            'Bot API is_bot column check failed: ' .
            $e->getMessage()
        );

        $available = false;
    }

    return $available;
}


/*
|--------------------------------------------------------------------------
| VERIFY CONVERSATION OWNERSHIP
|--------------------------------------------------------------------------
*/

function bot_api_conversation(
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
| FORMAT MESSAGE
|--------------------------------------------------------------------------
*/

function bot_api_format_message(
    array $row,
    int $viewerId
): array {

    $senderId =
        (int)(
            $row['sender_id']
            ?? 0
        );

    $bot =
        (int)(
            $row['is_bot']
            ?? 0
        ) === 1;

    $mine =
        !$bot &&
        $senderId === $viewerId;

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
            (int)(
                $row['id']
                ?? 0
            ),

        'conversation_id' =>
            (int)(
                $row['conversation_id']
                ?? 0
            ),

        'sender_id' =>
            $senderId,

        'mine' =>
            $mine,

        'bot' =>
            $bot,

        'sender' =>
            $bot
                ? 'Parish Assistant'
                : (
                    $mine
                        ? 'You'
                        : 'Parish Office'
                ),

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

        'reactions' =>
            [],
    ];
}


/*
|--------------------------------------------------------------------------
| LOAD ONE MESSAGE
|--------------------------------------------------------------------------
*/

function bot_api_load_message(
    PDO $pdo,
    int $messageId,
    int $viewerId
): ?array {

    $botSelect =
        bot_api_has_bot_column($pdo)
            ? 'COALESCE(cm.is_bot, 0) AS is_bot'
            : '0 AS is_bot';

    $stmt = $pdo->prepare("
        SELECT
            cm.id,
            cm.conversation_id,
            cm.sender_id,
            cm.message,
            cm.created_at,
            {$botSelect}

        FROM conversation_messages cm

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

    return bot_api_format_message(
        $row,
        $viewerId
    );
}


/*
|--------------------------------------------------------------------------
| LOAD RECENT MESSAGES
|--------------------------------------------------------------------------
*/

function bot_api_recent_messages(
    PDO $pdo,
    int $conversationId,
    int $viewerId,
    int $limit = 12
): array {

    $limit =
        max(
            1,
            min(
                30,
                $limit
            )
        );

    $botSelect =
        bot_api_has_bot_column($pdo)
            ? 'COALESCE(cm.is_bot, 0) AS is_bot'
            : '0 AS is_bot';

    $stmt = $pdo->prepare("
        SELECT *

        FROM (
            SELECT
                cm.id,
                cm.conversation_id,
                cm.sender_id,
                cm.message,
                cm.created_at,
                {$botSelect}

            FROM conversation_messages cm

            WHERE cm.conversation_id = ?

            ORDER BY cm.id DESC

            LIMIT {$limit}
        ) recent

        ORDER BY recent.id ASC
    ");

    $stmt->execute([
        $conversationId
    ]);

    $rows =
        $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

    $messages = [];

    foreach ($rows as $row) {

        $messages[] =
            bot_api_format_message(
                $row,
                $viewerId
            );
    }

    return $messages;
}


/*
|--------------------------------------------------------------------------
| POST ASSISTANT MESSAGE
|--------------------------------------------------------------------------
|
| The main helper normally comes from config/chatbot.php.
| This wrapper lets the API return the newly inserted message.
|
*/

function bot_api_post_message(
    PDO $pdo,
    int $conversationId,
    string $text,
    int $viewerId
): ?array {

    $text =
        trim($text);

    if ($text === '') {
        return null;
    }

    /*
     * Use the existing project helper.
     */

    if (function_exists('bot_post')) {

        $before =
            (int)$pdo
                ->query(
                    "SELECT COALESCE(MAX(id), 0)
                     FROM conversation_messages"
                )
                ->fetchColumn();

        bot_post(
            $pdo,
            $conversationId,
            $text
        );

        /*
         * Find the bot message that was just
         * inserted into this conversation.
         */

        $stmt = $pdo->prepare("
            SELECT id

            FROM conversation_messages

            WHERE conversation_id = ?
              AND id > ?

            ORDER BY id DESC

            LIMIT 1
        ");

        $stmt->execute([
            $conversationId,
            $before
        ]);

        $messageId =
            (int)(
                $stmt->fetchColumn()
                ?: 0
            );

        if ($messageId > 0) {

            return bot_api_load_message(
                $pdo,
                $messageId,
                $viewerId
            );
        }

        return null;
    }

    /*
     * Fallback only if bot_post() is not
     * available for some reason.
     */

    if (
        bot_api_has_bot_column($pdo)
    ) {

        $stmt = $pdo->prepare("
            INSERT INTO conversation_messages
            (
                conversation_id,
                sender_id,
                message,
                is_bot,
                created_at
            )

            VALUES
            (
                ?,
                0,
                ?,
                1,
                NOW()
            )
        ");

        $stmt->execute([
            $conversationId,
            $text
        ]);

    } else {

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
                0,
                ?,
                NOW()
            )
        ");

        $stmt->execute([
            $conversationId,
            $text
        ]);
    }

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

    return bot_api_load_message(
        $pdo,
        $messageId,
        $viewerId
    );
}


/*
|--------------------------------------------------------------------------
| GENERATE ASSISTANT ANSWER
|--------------------------------------------------------------------------
|
| Order:
|
| 1. Gemini AI
| 2. Local FAQ matching
| 3. Safe fallback response
|
*/

function bot_api_generate_answer(
    PDO $pdo,
    int $conversationId,
    string $question
): string {

    $question =
        trim($question);

    if ($question === '') {

        return
            'Please type your question so I can help you.';
    }

    /*
    |--------------------------------------------------------------------------
    | GEMINI
    |--------------------------------------------------------------------------
    */

    if (
        function_exists(
            'bot_gemini_answer'
        )
    ) {

        try {

            $answer =
                bot_gemini_answer(
                    $pdo,
                    $conversationId,
                    $question
                );

            if (
                is_string($answer) &&
                trim($answer) !== ''
            ) {
                return trim($answer);
            }

        } catch (Throwable $e) {

            error_log(
                'Gemini assistant failed: ' .
                $e->getMessage()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FAQ FALLBACK
    |--------------------------------------------------------------------------
    */

    if (
        function_exists(
            'bot_match'
        )
    ) {

        try {

            $answer =
                bot_match(
                    $question
                );

            if (
                is_string($answer) &&
                trim($answer) !== ''
            ) {
                return trim($answer);
            }

        } catch (Throwable $e) {

            error_log(
                'FAQ assistant failed: ' .
                $e->getMessage()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FINAL FALLBACK
    |--------------------------------------------------------------------------
    */

    return
        "I’m sorry, I don’t have enough information to answer that accurately right now. "
        . "You may choose “Chat with Parish Office” so parish staff can assist you.";
}


/*
|--------------------------------------------------------------------------
| GET LATEST PARISHIONER MESSAGE
|--------------------------------------------------------------------------
*/

function bot_api_latest_user_message(
    PDO $pdo,
    int $conversationId,
    int $userId
): ?array {

    $stmt = $pdo->prepare("
        SELECT
            id,
            conversation_id,
            sender_id,
            message,
            created_at

        FROM conversation_messages

        WHERE conversation_id = ?
          AND sender_id = ?

        ORDER BY id DESC

        LIMIT 1
    ");

    $stmt->execute([
        $conversationId,
        $userId
    ]);

    $row =
        $stmt->fetch(
            PDO::FETCH_ASSOC
        );

    return $row ?: null;
}


/*
|--------------------------------------------------------------------------
| CHECK IF LATEST USER MESSAGE ALREADY HAS BOT RESPONSE
|--------------------------------------------------------------------------
*/

function bot_api_has_response_after(
    PDO $pdo,
    int $conversationId,
    int $userMessageId,
    int $userId
): bool {

    if (
        $conversationId <= 0 ||
        $userMessageId <= 0
    ) {
        return false;
    }

    if (
        bot_api_has_bot_column($pdo)
    ) {

        $stmt = $pdo->prepare("
            SELECT id

            FROM conversation_messages

            WHERE conversation_id = ?
              AND id > ?
              AND (
                    COALESCE(is_bot, 0) = 1
                    OR sender_id <> ?
                  )

            ORDER BY id ASC

            LIMIT 1
        ");

        $stmt->execute([
            $conversationId,
            $userMessageId,
            $userId
        ]);

    } else {

        $stmt = $pdo->prepare("
            SELECT id

            FROM conversation_messages

            WHERE conversation_id = ?
              AND id > ?
              AND sender_id <> ?

            ORDER BY id ASC

            LIMIT 1
        ");

        $stmt->execute([
            $conversationId,
            $userMessageId,
            $userId
        ]);
    }

    return
        (bool)$stmt->fetchColumn();
}


/*
|--------------------------------------------------------------------------
| HUMAN HANDOFF MESSAGE
|--------------------------------------------------------------------------
*/

function bot_api_handoff_text(): string
{
    return
        "Your message has been forwarded to the Parish Office. "
        . "A parish staff member may continue the conversation here. "
        . "Please keep this chat open or check your Messages page for their reply.";
}


/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/

if (
    $_SERVER['REQUEST_METHOD']
    !== 'POST'
) {

    bot_json(
        [
            'ok' => false,
            'error' =>
                'Method not allowed.',
        ],
        405
    );
}


/*
|--------------------------------------------------------------------------
| VERIFY CSRF
|--------------------------------------------------------------------------
*/

try {

    verify_csrf();

} catch (Throwable $e) {

    bot_json(
        [
            'ok' => false,
            'error' =>
                'Your session has expired. Please refresh the page.',
        ],
        419
    );
}


/*
|--------------------------------------------------------------------------
| ACTION
|--------------------------------------------------------------------------
*/

$action =
    trim(
        (string)(
            $_POST['action']
            ?? ''
        )
    );

$conversationId =
    (int)(
        $_POST['conversation_id']
        ?? $_POST['conversation']
        ?? 0
    );


/*
|--------------------------------------------------------------------------
| VERIFY CONVERSATION
|--------------------------------------------------------------------------
*/

$conversation =
    bot_api_conversation(
        $pdo,
        $conversationId,
        $myId
    );

if (!$conversation) {

    bot_json(
        [
            'ok' => false,
            'error' =>
                'Conversation not found.',
        ],
        404
    );
}


/*
|--------------------------------------------------------------------------
| ASK_TEXT
|--------------------------------------------------------------------------
|
| Used by the new Parish Assistant quick buttons.
|
*/

if (
    $action === 'ask_text' ||
    $action === 'ask'
) {

    $question =
        trim(
            (string)(
                $_POST['message']
                ?? $_POST['text']
                ?? $_POST['question']
                ?? ''
            )
        );

    if ($question === '') {

        bot_json(
            [
                'ok' => false,
                'error' =>
                    'Please choose or type a question.',
            ],
            422
        );
    }

    /*
     * If parish staff is already actively
     * handling the conversation, do not let
     * the assistant interrupt.
     */

    if (
        function_exists(
            'bot_human_active'
        )
    ) {

        try {

            if (
                bot_human_active(
                    $pdo,
                    $conversationId
                )
            ) {

                bot_json([
                    'ok' =>
                        true,

                    'human_active' =>
                        true,

                    'message' =>
                        null,

                    'messages' =>
                        [],

                    'notice' =>
                        'The Parish Office is currently handling this conversation.',
                ]);
            }

        } catch (Throwable $e) {

            error_log(
                'Human active check failed: ' .
                $e->getMessage()
            );
        }
    }

    try {

        $answer =
            bot_api_generate_answer(
                $pdo,
                $conversationId,
                $question
            );

        $message =
            bot_api_post_message(
                $pdo,
                $conversationId,
                $answer,
                $myId
            );

        bot_json([
            'ok' =>
                true,

            'human_active' =>
                false,

            'answer' =>
                $answer,

            'message' =>
                $message,

            'messages' =>
                $message
                    ? [$message]
                    : [],
        ]);

    } catch (Throwable $e) {

        error_log(
            'Assistant ask_text failed: ' .
            $e->getMessage()
        );

        bot_json(
            [
                'ok' => false,
                'error' =>
                    'The Parish Assistant is temporarily unavailable. Please try again.',
            ],
            500
        );
    }
}


/*
|--------------------------------------------------------------------------
| AUTO
|--------------------------------------------------------------------------
|
| IMPORTANT:
|
| chat_api.php has ALREADY saved the parishioner's
| normal message before this action is called.
|
| Therefore this action MUST NOT save the user's
| message again.
|
*/

if ($action === 'auto') {

    /*
    |--------------------------------------------------------------------------
    | HUMAN STAFF ACTIVE
    |--------------------------------------------------------------------------
    */

    if (
        function_exists(
            'bot_human_active'
        )
    ) {

        try {

            if (
                bot_human_active(
                    $pdo,
                    $conversationId
                )
            ) {

                bot_json([
                    'ok' =>
                        true,

                    'human_active' =>
                        true,

                    'message' =>
                        null,

                    'messages' =>
                        [],
                ]);
            }

        } catch (Throwable $e) {

            error_log(
                'Auto human-active check failed: ' .
                $e->getMessage()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FIND LATEST PARISHIONER MESSAGE
    |--------------------------------------------------------------------------
    */

    $latest =
        bot_api_latest_user_message(
            $pdo,
            $conversationId,
            $myId
        );

    if (!$latest) {

        bot_json([
            'ok' =>
                true,

            'human_active' =>
                false,

            'message' =>
                null,

            'messages' =>
                [],
        ]);
    }

    $latestMessageId =
        (int)$latest['id'];

    $latestText =
        trim(
            (string)(
                $latest['message']
                ?? ''
            )
        );

    if ($latestText === '') {

        bot_json([
            'ok' =>
                true,

            'human_active' =>
                false,

            'message' =>
                null,

            'messages' =>
                [],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | PREVENT DUPLICATE BOT RESPONSES
    |--------------------------------------------------------------------------
    */

    if (
        bot_api_has_response_after(
            $pdo,
            $conversationId,
            $latestMessageId,
            $myId
        )
    ) {

        bot_json([
            'ok' =>
                true,

            'duplicate' =>
                true,

            'human_active' =>
                false,

            'message' =>
                null,

            'messages' =>
                [],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GENERATE RESPONSE
    |--------------------------------------------------------------------------
    */

    try {

        $answer =
            bot_api_generate_answer(
                $pdo,
                $conversationId,
                $latestText
            );

        $message =
            bot_api_post_message(
                $pdo,
                $conversationId,
                $answer,
                $myId
            );

        bot_json([
            'ok' =>
                true,

            'human_active' =>
                false,

            'answer' =>
                $answer,

            'message' =>
                $message,

            'messages' =>
                $message
                    ? [$message]
                    : [],
        ]);

    } catch (Throwable $e) {

        error_log(
            'Automatic assistant failed: ' .
            $e->getMessage()
        );

        bot_json(
            [
                'ok' => false,
                'error' =>
                    'The Parish Assistant could not respond right now.',
            ],
            500
        );
    }
}


/*
|--------------------------------------------------------------------------
| HUMAN HANDOFF
|--------------------------------------------------------------------------
*/

if ($action === 'human') {

    try {

        /*
         * Add an assistant acknowledgement so
         * the parishioner knows the request
         * was received.
         */

        $message =
            bot_api_post_message(
                $pdo,
                $conversationId,
                bot_api_handoff_text(),
                $myId
            );

        /*
         * Update conversation timestamp so
         * it moves to the top of the admin
         * conversation list.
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
         * Notify administrators.
         */

        try {

            $senderName =
                trim(
                    (string)(
                        $me['full_name']
                        ?? ''
                    )
                )
                ?: 'Parishioner';

            $reference =
                trim(
                    (string)(
                        $conversation[
                            'reference_no'
                        ]
                        ?? ''
                    )
                );

            $notice =
                $senderName .
                ' requested assistance from the Parish Office';

            if ($reference !== '') {

                $notice .=
                    ' regarding ' .
                    $reference;
            }

            $notice .= '.';

            $stmt = $pdo->prepare("
                INSERT INTO notifications
                (
                    user_id,
                    title,
                    message
                )

                SELECT
                    id,
                    'Parishioner requested assistance',
                    ?

                FROM users

                WHERE role = 'admin'
            ");

            $stmt->execute([
                $notice
            ]);

        } catch (Throwable $notificationError) {

            /*
             * Notification failure must not
             * break the chat handoff.
             */

            error_log(
                'Human handoff notification failed: ' .
                $notificationError
                    ->getMessage()
            );
        }

        bot_json([
            'ok' =>
                true,

            'human_active' =>
                true,

            'message' =>
                $message,

            'messages' =>
                $message
                    ? [$message]
                    : [],

            'notice' =>
                'The Parish Office has been notified.',
        ]);

    } catch (Throwable $e) {

        error_log(
            'Human handoff failed: ' .
            $e->getMessage()
        );

        bot_json(
            [
                'ok' => false,
                'error' =>
                    'Unable to contact the Parish Office right now.',
            ],
            500
        );
    }
}


/*
|--------------------------------------------------------------------------
| GREETING
|--------------------------------------------------------------------------
|
| Optional action used if we want to explicitly
| request the greeting from JavaScript.
|
*/

if ($action === 'greeting') {

    try {

        $text =
            function_exists(
                'bot_greeting'
            )
                ? bot_greeting()
                : 'Hello! How may I help you today?';

        $message =
            bot_api_post_message(
                $pdo,
                $conversationId,
                $text,
                $myId
            );

        bot_json([
            'ok' =>
                true,

            'message' =>
                $message,

            'messages' =>
                $message
                    ? [$message]
                    : [],
        ]);

    } catch (Throwable $e) {

        error_log(
            'Bot greeting failed: ' .
            $e->getMessage()
        );

        bot_json(
            [
                'ok' => false,
                'error' =>
                    'Unable to load the Parish Assistant.',
            ],
            500
        );
    }
}


/*
|--------------------------------------------------------------------------
| UNKNOWN ACTION
|--------------------------------------------------------------------------
*/

bot_json(
    [
        'ok' => false,
        'error' =>
            'Unknown assistant request.',
    ],
    400
);