<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Shared helpers for admin/messages.php and admin/chat_api.php
|--------------------------------------------------------------------------
*/

const CHAT_REACTIONS = [
    'like'  => '👍',
    'love'  => '❤️',
    'happy' => '😊',
    'sad'   => '😢',
    'wow'   => '😮',
    'pray'  => '🙏',
];

const CHAT_REACTION_LABELS = [
    'like'  => 'Like',
    'love'  => 'Love',
    'happy' => 'Happy',
    'sad'   => 'Sad',
    'wow'   => 'Wow',
    'pray'  => 'Pray',
];

const CHAT_ICON_SMILE = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.2c.9 1.2 2.1 1.8 3.5 1.8s2.6-.6 3.5-1.8"/><path d="M9 9.5h.01M15 9.5h.01"/></svg>';


function msg_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}


function chat_initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    if (!$parts) {
        return '?';
    }

    $first = mb_substr($parts[0], 0, 1);
    $last  = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

    return mb_strtoupper($first . $last);
}


/** "3:42 PM" today, "Oct 24" this year, "Oct 24, 2025" otherwise. */
function chat_short_time(?string $ts): string
{
    $t = strtotime((string)$ts);

    if (!$t) {
        return '';
    }

    if (date('Y-m-d', $t) === date('Y-m-d')) {
        return date('g:i A', $t);
    }

    if (date('Y', $t) === date('Y')) {
        return date('M j', $t);
    }

    return date('M j, Y', $t);
}


function chat_day_label(string $ts): string
{
    $t   = strtotime($ts);
    $day = date('Y-m-d', $t);

    if ($day === date('Y-m-d')) {
        return 'Today';
    }

    if ($day === date('Y-m-d', strtotime('-1 day'))) {
        return 'Yesterday';
    }

    return date('F j, Y', $t);
}


/** Turn a DB message row into the shape used by both PHP and JS. */
function chat_shape_message(array $row, int $uid): array
{
    $created = (string)$row['created_at'];
    $t       = strtotime($created);

    return [
        'id'       => (int)$row['id'],
        'mine'     => (int)$row['sender_id'] === $uid,
        'text'     => (string)$row['message'],
        'sender'   => (string)($row['sender_name'] ?? 'Parishioner'),
        'time'     => date('g:i A', $t),
        'day'      => date('Y-m-d', $t),
        'dayLabel' => chat_day_label($created),
    ];
}


/** Conversation list, already shaped for display. */
function chat_conversation_items(PDO $pdo, int $uid): array
{
    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.updated_at,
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
                SELECT cm.sender_id
                FROM conversation_messages cm
                WHERE cm.conversation_id = c.id
                ORDER BY cm.created_at DESC, cm.id DESC
                LIMIT 1
            ) AS last_sender_id,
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
        ORDER BY c.updated_at DESC, c.id DESC
    ");

    $stmt->execute([$uid]);

    $items = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {

        $preview = 'No messages yet';

        if ($r['last_message'] !== null && $r['last_message'] !== '') {
            $preview = preg_replace('/\s+/u', ' ', (string)$r['last_message']);

            if ((int)$r['last_sender_id'] === $uid) {
                $preview = 'You: ' . $preview;
            }
        }

        $items[] = [
            'id'        => (int)$r['id'],
            'name'      => (string)$r['parishioner_name'],
            'initials'  => chat_initials((string)$r['parishioner_name']),
            'reference' => $r['reference_no'] ?: null,
            'service'   => $r['service_name'] ?: null,
            'preview'   => mb_substr($preview, 0, 140),
            'unread'    => (int)$r['unread_count'],
            'time'      => chat_short_time($r['updated_at']),
        ];
    }

    return $items;
}


function chat_total_unread(PDO $pdo, int $uid): int
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM conversation_messages cm
        JOIN conversations c
            ON c.id = cm.conversation_id
        WHERE cm.sender_id <> ?
          AND cm.read_at IS NULL
    ");

    $stmt->execute([$uid]);

    return (int)$stmt->fetchColumn();
}


/**
 * All reactions for one conversation, grouped:
 *   [ messageId => [ {key, count, mine, names[]}, ... ], ... ]
 *
 * Returns [] if the message_reactions table does not exist yet,
 * so the chat keeps working before the SQL migration is run.
 */
function chat_reactions_map(PDO $pdo, int $conversationId, int $uid): array
{
    try {
        $stmt = $pdo->prepare("
            SELECT r.message_id, r.reaction, r.user_id, u.full_name
            FROM message_reactions r
            JOIN conversation_messages cm
                ON cm.id = r.message_id
            LEFT JOIN users u
                ON u.id = r.user_id
            WHERE cm.conversation_id = ?
            ORDER BY r.id ASC
        ");

        $stmt->execute([$conversationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {
        error_log('Reaction load failed: ' . $e->getMessage());
        return [];
    }

    $map = [];

    foreach ($rows as $r) {

        $key = (string)$r['reaction'];

        if (!isset(CHAT_REACTIONS[$key])) {
            continue;
        }

        $mid  = (string)$r['message_id'];
        $mine = (int)$r['user_id'] === $uid;

        if (!isset($map[$mid][$key])) {
            $map[$mid][$key] = [
                'key'   => $key,
                'count' => 0,
                'mine'  => false,
                'names' => [],
            ];
        }

        $map[$mid][$key]['count']++;
        $map[$mid][$key]['mine'] = $map[$mid][$key]['mine'] || $mine;
        $map[$mid][$key]['names'][] = $mine ? 'You' : (string)($r['full_name'] ?? 'Someone');
    }

    foreach ($map as $mid => $list) {
        $map[$mid] = array_values($list);
    }

    return $map;
}
