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
| WEBSITE INQUIRIES (Contact Us form on the landing page)
| Same table that index.php writes to. Created here too, so this page
| works even before the first message has been sent.
|--------------------------------------------------------------------------
*/

function inquiry_ensure_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS contact_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* Finds (or creates) the general conversation for a parishioner. */
function inquiry_general_conversation(PDO $pdo, int $parishionerId): int
{
    $find = $pdo->prepare("
        SELECT id
        FROM conversations
        WHERE parishioner_id = ?
          AND appointment_id IS NULL
        LIMIT 1
    ");
    $find->execute([$parishionerId]);

    $id = (int)($find->fetchColumn() ?: 0);

    if (!$id) {
        $pdo->prepare("
            INSERT INTO conversations (parishioner_id, appointment_id, subject)
            VALUES (?, NULL, ?)
        ")->execute([$parishionerId, 'General inquiry']);

        $id = (int)$pdo->lastInsertId();
    }

    return $id;
}

try {
    inquiry_ensure_table($pdo);
} catch (Throwable $e) {
    error_log('Inquiry table setup failed: ' . $e->getMessage());
}


/*
|--------------------------------------------------------------------------
| SELECTED CONVERSATION / INQUIRY
|--------------------------------------------------------------------------
*/

$selectedId = filter_input(INPUT_GET, 'conversation', FILTER_VALIDATE_INT);
$selectedId = $selectedId ?: 0;

$inquiryId = filter_input(INPUT_GET, 'inquiry', FILTER_VALIDATE_INT);
$inquiryId = $inquiryId ?: 0;

if ($inquiryId > 0) {
    $selectedId = 0; // an inquiry is open, not a chat
}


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


    /* ---------- INQUIRY: CHANGE STATUS ---------- */

    if ($action === 'inquiry_status') {

        $id = (int)($_POST['inquiry_id'] ?? 0);
        $to = (string)($_POST['to'] ?? '');

        if ($id > 0 && in_array($to, ['read', 'handled'], true)) {
            try {
                $pdo->prepare("UPDATE contact_messages SET status = ? WHERE id = ?")
                    ->execute([$to, $id]);

                flash('success', $to === 'handled' ? 'Inquiry marked as handled.' : 'Inquiry reopened.');
            } catch (Throwable $e) {
                error_log('Inquiry status failed: ' . $e->getMessage());
                flash('error', 'Unable to update the inquiry.');
            }
        }

        redirect('messages.php?inquiry=' . $id);
    }


    /* ---------- INQUIRY: DELETE ---------- */

    if ($action === 'inquiry_delete') {

        $id = (int)($_POST['inquiry_id'] ?? 0);

        if ($id > 0) {
            try {
                $pdo->prepare("DELETE FROM contact_messages WHERE id = ?")->execute([$id]);
                flash('success', 'Inquiry deleted.');
            } catch (Throwable $e) {
                error_log('Inquiry delete failed: ' . $e->getMessage());
                flash('error', 'Unable to delete the inquiry.');
            }
        }

        redirect('messages.php');
    }


    /* ---------- INQUIRY: REPLY IN CHAT (sender has an account) ---------- */

    if ($action === 'inquiry_chat') {

        $id = (int)($_POST['inquiry_id'] ?? 0);

        try {

            $stmt = $pdo->prepare("SELECT id, email FROM contact_messages WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $inq = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$inq) {
                flash('error', 'Inquiry not found.');
                redirect('messages.php');
            }

            $match = $pdo->prepare("
                SELECT id
                FROM users
                WHERE role = 'parishioner'
                  AND LOWER(email) = LOWER(?)
                LIMIT 1
            ");
            $match->execute([$inq['email']]);
            $parishionerId = (int)($match->fetchColumn() ?: 0);

            if (!$parishionerId) {
                flash('error', 'No parishioner account uses this email. Please reply by email instead.');
                redirect('messages.php?inquiry=' . $id);
            }

            $conversationId = inquiry_general_conversation($pdo, $parishionerId);

            $pdo->prepare("UPDATE contact_messages SET status = 'handled' WHERE id = ?")
                ->execute([$id]);

            flash('success', 'Inquiry marked as handled. You can reply to the parishioner below.');
            redirect('messages.php?conversation=' . $conversationId);

        } catch (Throwable $e) {

            error_log('Inquiry chat failed: ' . $e->getMessage());

            flash('error', 'Unable to open the conversation. Please try again.');
            redirect('messages.php?inquiry=' . $id);
        }
    }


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
            $newId = inquiry_general_conversation($pdo, $parishionerId);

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
| INQUIRIES: LIST, SELECTED ONE, AND "NEW" COUNT
|--------------------------------------------------------------------------
*/

$inquiries        = [];
$inquiry          = null;
$inquiryAccountId = 0;

try {

    // Unopened ones first, then newest.
    $inquiries = $pdo->query("
        SELECT id, name, email, message, status, created_at
        FROM contact_messages
        ORDER BY (status = 'new') DESC, created_at DESC, id DESC
        LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);

    if ($inquiryId > 0) {

        foreach ($inquiries as $k => $row) {

            if ((int)$row['id'] !== $inquiryId) {
                continue;
            }

            // Opening an unread inquiry marks it as read.
            if ($row['status'] === 'new') {
                $pdo->prepare("UPDATE contact_messages SET status = 'read' WHERE id = ? AND status = 'new'")
                    ->execute([$inquiryId]);

                $inquiries[$k]['status'] = 'read';
            }

            $inquiry = $inquiries[$k];
            break;
        }

        if ($inquiry) {
            $match = $pdo->prepare("
                SELECT id
                FROM users
                WHERE role = 'parishioner'
                  AND LOWER(email) = LOWER(?)
                LIMIT 1
            ");
            $match->execute([$inquiry['email']]);
            $inquiryAccountId = (int)($match->fetchColumn() ?: 0);
        } else {
            $inquiryId = 0;
        }
    }

} catch (Throwable $e) {
    error_log('Inquiry list failed: ' . $e->getMessage());
}

$newInquiries = 0;

foreach ($inquiries as $row) {
    if ($row['status'] === 'new') {
        $newInquiries++;
    }
}

$activeTab = $inquiryId > 0 ? 'inquiries' : 'chats';


/*
|--------------------------------------------------------------------------
| AUTO SELECT FIRST CONVERSATION
|--------------------------------------------------------------------------
*/

if (!$selectedId && $inquiryId === 0) {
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

$inquiryStatusLabels = ['new' => 'New', 'read' => 'Read', 'handled' => 'Handled'];

?>
<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<title><?= ($totalUnread + $newInquiries) > 0 ? '(' . ($totalUnread + $newInquiries) . ') ' : '' ?>Messages</title>

<link rel="stylesheet" href="../assets/css/style.css">


<style>

/* =========================================================
   PAGE HEADER
========================================================= */

.admin-messages-page .topbar .dashboard-heading { position: relative; flex: 1 1 auto; min-width: 0; }
.admin-messages-page .dashboard-heading h1 { margin-bottom: 10px; }

.admin-messages-page .dashboard-bible-verse {
    position: absolute; top: 100%; left: 0;
    display: flex; align-items: center; flex-wrap: wrap; gap: 5px 7px;
    width: max-content; max-width: min(650px, 100%);
    margin: 0; padding: 0; line-height: 1.5; z-index: 1;
}

.admin-messages-page .verse-ornament { color: #C49A4A; font-size: 14px; flex-shrink: 0; }
.admin-messages-page .verse-quote { color: #756B61; font-family: Georgia, "Times New Roman", serif; font-size: 14px; font-style: italic; }
.admin-messages-page .verse-reference { color: #8C6B36; font-size: 14px; font-weight: 600; white-space: nowrap; }


/* =========================================================
   CARD + LAYOUT
========================================================= */

.messages-card { margin-top: 34px; padding: 0 !important; overflow: hidden; border-radius: 20px; box-shadow: 0 12px 36px rgba(59, 42, 31, .08); }

.messages-layout {
    display: grid;
    grid-template-columns: minmax(290px, 350px) minmax(0, 1fr);
    height: clamp(560px, calc(100vh - 250px), 800px);
}


/* =========================================================
   AVATARS
========================================================= */

.avatar {
    flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center;
    width: 42px; height: 42px; color: #FFFFFF; border-radius: 50%;
    font-size: 14px; font-weight: 700; letter-spacing: .02em; user-select: none;
}

.av-0 { background: linear-gradient(135deg, #C9A646, #A47E22); }
.av-1 { background: linear-gradient(135deg, #B9825A, #8C5530); }
.av-2 { background: linear-gradient(135deg, #8A9A5F, #66763F); }
.av-3 { background: linear-gradient(135deg, #9A7690, #75516D); }
.av-4 { background: linear-gradient(135deg, #6E96A8, #4B7387); }


/* =========================================================
   LEFT: LIST
========================================================= */

.messages-list { display: flex; flex-direction: column; min-height: 0; background: #FFFEFA; border-right: 1px solid #E7CF82; }

.messages-list-header { flex: 0 0 auto; padding: 20px 18px 14px; border-bottom: 1px solid #F0DFA5; }
.messages-list-header h2 { margin: 0; color: #3B2A1F; font-size: 22px; }
.messages-list-header p { margin: 4px 0 0; color: #755719; font-size: 12px; }

/* Chats / Inquiries tabs */
.list-tabs { display: flex; gap: 6px; margin-top: 14px; padding: 4px; background: #FAF3D7; border: 1px solid #F0DFA5; border-radius: 999px; }

.list-tab {
    flex: 1 1 0; display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 8px 10px; color: #755719; background: transparent; border: 0; border-radius: 999px;
    cursor: pointer; font-family: inherit; font-size: 12.5px; font-weight: 700;
    transition: background .15s ease, color .15s ease;
}
.list-tab:hover { background: #F6E8C8; }
.list-tab.active { color: #FFFEFA; background: linear-gradient(135deg, #C9A646, #A47E22); }
.list-tab:focus-visible { outline: 2px solid #3B2A1F; outline-offset: 2px; }

.tab-count {
    display: inline-flex; align-items: center; justify-content: center;
    min-width: 18px; height: 18px; padding: 0 5px;
    color: #FFFEFA; background: #B58B2A; border-radius: 999px; font-size: 10.5px; font-weight: 700;
}
.list-tab.active .tab-count { color: #755719; background: #FFFEFA; }
.tab-count[hidden] { display: none; }

.conversation-search {
    display: block; width: 100%; margin-top: 12px; padding: 10px 14px;
    color: #3B2A1F; background: #FFFFFF; border: 1px solid #E7CF82; border-radius: 999px;
    outline: none; box-sizing: border-box; font-family: inherit; font-size: 13px;
}
.conversation-search:focus { border-color: #C9A646; box-shadow: 0 0 0 3px rgba(201, 166, 70, .16); }

.conversation-list,
.inquiry-list {
    flex: 1 1 0; min-height: 0; overflow-y: auto;
    scrollbar-width: thin; scrollbar-color: #E0CA85 transparent;
}
.inquiry-list[hidden], .conversation-list[hidden] { display: none; }

.conversation-item,
.inquiry-item {
    position: relative; display: flex; align-items: flex-start; gap: 12px;
    padding: 14px 16px; color: #3B2A1F; text-decoration: none;
    border-bottom: 1px solid #F5E9BD; transition: background .15s ease;
}
.conversation-item:hover, .inquiry-item:hover { background: #FBF5DD; }
.conversation-item.active, .inquiry-item.active { background: #F6E8C8; }
.conversation-item.active::before,
.inquiry-item.active::before {
    content: ""; position: absolute; top: 10px; bottom: 10px; left: 0; width: 4px;
    background: #C9A646; border-radius: 0 4px 4px 0;
}
.conversation-item:focus-visible, .inquiry-item:focus-visible { outline: 2px solid #C9A646; outline-offset: -2px; }
.inquiry-item[hidden] { display: none; }

.conversation-main { flex: 1 1 auto; min-width: 0; }
.conversation-top, .conversation-bottom { display: flex; align-items: center; justify-content: space-between; gap: 10px; }

.conversation-name { overflow: hidden; font-size: 14px; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
.conversation-time { flex: 0 0 auto; color: #8A796A; font-size: 11px; }

.conversation-reference { display: block; margin-top: 2px; overflow: hidden; color: #95701F; font-size: 11px; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }

.conversation-bottom { margin-top: 4px; }

.conversation-preview { flex: 1 1 auto; min-width: 0; overflow: hidden; color: #756B61; font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }

.conversation-item.has-unread .conversation-preview,
.inquiry-item.is-new .conversation-preview { color: #3B2A1F; font-weight: 600; }

.unread-count {
    flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center;
    min-width: 20px; height: 20px; padding: 0 6px;
    color: #FFFEFA; background: #B58B2A; border-radius: 999px; font-size: 11px; font-weight: 700;
}

.inq-status { flex: 0 0 auto; padding: 2px 8px; border-radius: 999px; font-size: 10.5px; font-weight: 700; }
.inq-status.new     { color: #FFFEFA; background: #B58B2A; }
.inq-status.read    { color: #755719; background: #FAF3D7; border: 1px solid #E7CF82; }
.inq-status.handled { color: #3F6245; background: #E7F2E8; border: 1px solid #C7DEC9; }

.no-conversations { padding: 35px 20px; color: #756B61; font-size: 13px; text-align: center; }


/* =========================================================
   NEW MESSAGE (pinned to the bottom of the left column)
========================================================= */

.messages-list-foot { flex: 0 0 auto; padding: 14px 16px; background: #FFFEFA; border-top: 1px solid #E7CF82; }
.messages-list-foot [hidden] { display: none !important; }
.messages-list-foot .btn { display: block; width: 100%; text-align: center; }

.new-message-form { margin: 0 0 10px; }
.new-message-form label { display: block; margin-bottom: 6px; color: #755719; font-size: 12px; font-weight: 700; }

.new-message-form select {
    display: block; width: 100%; margin-bottom: 10px; padding: 11px 12px;
    color: #3B2A1F; background: #FFFFFF; border: 1px solid #DFC56F; border-radius: 11px;
    outline: none; box-sizing: border-box; font-family: inherit; font-size: 13px;
}
.new-message-form select:focus { border-color: #C9A646; box-shadow: 0 0 0 3px rgba(201, 166, 70, .16); }
.new-message-form .btn + .btn { margin-top: 8px; }


/* =========================================================
   CHAT PANEL
========================================================= */

.chat-panel { display: flex; flex-direction: column; min-width: 0; min-height: 0; background: #FFFEFA; }

.chat-header {
    flex: 0 0 auto; display: flex; align-items: center; justify-content: space-between; gap: 16px;
    padding: 14px 22px; border-bottom: 1px solid #E7CF82;
}

.chat-user { display: flex; align-items: center; gap: 13px; min-width: 0; }
.chat-user .avatar { width: 46px; height: 46px; font-size: 15px; }
.chat-user h2 { margin: 0; overflow: hidden; color: #3B2A1F; font-size: 19px; text-overflow: ellipsis; white-space: nowrap; }
.chat-user p { margin: 3px 0 0; overflow: hidden; color: #755719; font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }

.chat-reference {
    flex: 0 0 auto; display: inline-flex; align-items: center; padding: 7px 12px;
    color: #755719; background: #FAF3D7; border: 1px solid #DFC56F; border-radius: 999px;
    font-size: 11px; font-weight: 700; white-space: nowrap;
}


/* =========================================================
   INQUIRY DETAIL
========================================================= */

.inquiry-body { flex: 1 1 0; min-height: 0; padding: 24px 22px; overflow-y: auto; background: #FFF9ED; }

.inquiry-card {
    max-width: 720px; padding: 20px 22px; background: #FFFFFF;
    border: 1px solid #E7CF82; border-radius: 16px; box-shadow: 0 2px 10px rgba(59, 42, 31, .05);
}
.inquiry-card .inq-label { margin: 0 0 8px; color: #95701F; font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
.inquiry-text { margin: 0; color: #3B2A1F; font-size: 15px; line-height: 1.7; overflow-wrap: anywhere; }
.inquiry-meta { margin: 14px 0 0; padding-top: 12px; color: #8A796A; border-top: 1px dashed #EBD9A0; font-size: 12px; }

.inquiry-note {
    max-width: 720px; margin: 16px 0 0; padding: 11px 14px; color: #594217;
    background: #FAF3D7; border: 1px solid #F0DFA5; border-radius: 12px; font-size: 13px; line-height: 1.5;
}

.inquiry-actions { display: flex; flex-wrap: wrap; gap: 10px; max-width: 720px; margin-top: 18px; }
.inquiry-actions form { margin: 0; }
.inquiry-actions .btn { text-decoration: none; }
.inquiry-actions .btn.danger-link { color: #9B3B30; }


/* =========================================================
   APPOINTMENT SUMMARY
========================================================= */

.appointment-summary {
    flex: 0 0 auto; display: flex; align-items: center; flex-wrap: wrap; gap: 6px 18px;
    padding: 9px 22px; color: #594217; background: #FAF3D7; border-bottom: 1px solid #F0DFA5; font-size: 12px;
}
.appointment-summary strong { color: #3E3015; }


/* =========================================================
   CHAT BODY
========================================================= */

.chat-body-wrap { position: relative; flex: 1 1 0; display: flex; flex-direction: column; min-height: 0; background: #FFF9ED; transition: opacity .15s ease; }
.chat-panel.is-loading .chat-body-wrap { opacity: .45; }

.chat-body {
    flex: 1 1 0; display: flex; flex-direction: column; gap: 6px; min-height: 0;
    padding: 20px 22px 14px; overflow-y: auto; scrollbar-width: thin; scrollbar-color: #E0CA85 transparent;
}

.day-sep { display: flex; align-items: center; gap: 12px; margin: 10px 0 6px; color: #8A796A; font-size: 11px; font-weight: 600; }
.day-sep::before, .day-sep::after { content: ""; flex: 1; height: 1px; background: #EBD9A0; }

.message-row { display: flex; width: 100%; margin-bottom: 4px; }
.message-row.mine   { justify-content: flex-end; }
.message-row.theirs { justify-content: flex-start; }
.message-row.is-new { animation: messageIn .22s ease-out; }

.message-stack { display: flex; flex-direction: column; max-width: min(74%, 640px); min-width: 0; }
.message-row.mine   .message-stack { align-items: flex-end; }
.message-row.theirs .message-stack { align-items: flex-start; }

.message-line { display: flex; align-items: center; gap: 6px; max-width: 100%; }
.message-row.mine .message-line { flex-direction: row-reverse; }

.message-bubble {
    min-width: 0; padding: 10px 14px 8px; color: #3B2A1F; background: #FFFFFF;
    border: 1px solid #E7CF82; border-radius: 4px 18px 18px 18px;
    box-shadow: 0 2px 8px rgba(59, 42, 31, .05); overflow-wrap: anywhere;
}
.message-row.mine .message-bubble { background: linear-gradient(135deg, #F7E6B0, #F0D488); border-color: #E2C56C; border-radius: 18px 4px 18px 18px; }

.message-text { font-size: 14px; line-height: 1.55; }
.message-meta { display: block; margin-top: 4px; color: #8A796A; font-size: 11px; }
.message-row.mine .message-meta { color: #7A6224; text-align: right; }

.empty-chat { margin: auto; padding: 30px; color: #756B61; font-size: 14px; line-height: 1.6; text-align: center; }


/* =========================================================
   REACTIONS
========================================================= */

.react-btn {
    flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center;
    width: 28px; height: 28px; padding: 0; color: #95701F; background: #FFFFFF;
    border: 1px solid #E7CF82; border-radius: 50%; cursor: pointer;
    opacity: 0; transform: scale(.88); transition: opacity .12s ease, transform .12s ease, background .12s ease;
}
.message-row:hover .react-btn, .react-btn:focus-visible, .react-btn.open { opacity: 1; transform: none; }
.react-btn:hover, .react-btn.open { background: #FAF3D7; }
.react-btn:focus-visible { outline: 2px solid #C9A646; outline-offset: 2px; }

@media (hover: none) { .react-btn { opacity: .8; transform: none; } }

.message-reactions { display: none; flex-wrap: wrap; gap: 4px; margin-top: -6px; padding: 0 10px; position: relative; z-index: 1; }
.message-reactions.has { display: flex; }
.message-row.mine .message-reactions { justify-content: flex-end; }

.reaction-chip {
    display: inline-flex; align-items: center; gap: 4px; height: 24px; padding: 0 8px 0 6px;
    color: #755719; background: #FFFFFF; border: 1px solid #E7CF82; border-radius: 999px;
    box-shadow: 0 1px 4px rgba(59, 42, 31, .12); cursor: pointer; font-family: inherit; font-size: 13px; line-height: 1;
    animation: chipPop .22s ease-out;
}
.reaction-chip:hover { background: #FAF3D7; }
.reaction-chip.mine { background: #FAF0C8; border-color: #C9A646; }
.reaction-chip:focus-visible { outline: 2px solid #C9A646; outline-offset: 2px; }
.re-count { font-size: 11px; font-weight: 700; }

.reaction-picker {
    position: fixed; z-index: 9999; display: flex; gap: 2px; padding: 6px; background: #FFFFFF;
    border: 1px solid #E7CF82; border-radius: 999px; box-shadow: 0 10px 30px rgba(59, 42, 31, .22);
    animation: chipPop .14s ease-out;
}
.reaction-picker[hidden] { display: none; }

.reaction-picker button {
    display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; padding: 0;
    background: transparent; border: 0; border-radius: 50%; cursor: pointer; font-size: 23px; line-height: 1;
    transition: transform .12s ease, background .12s ease;
}
.reaction-picker button:hover, .reaction-picker button:focus-visible { background: #FAF3D7; transform: scale(1.22); outline: none; }
.reaction-picker button.active { background: #F6E8C8; box-shadow: inset 0 0 0 2px #C9A646; }


/* =========================================================
   "NEW MESSAGES" JUMP BUTTON
========================================================= */

.jump-latest {
    position: absolute; bottom: 14px; left: 50%; transform: translateX(-50%); padding: 8px 16px;
    color: #FFFEFA; background: #B58B2A; border: 0; border-radius: 999px;
    box-shadow: 0 6px 18px rgba(59, 42, 31, .25); cursor: pointer; font-family: inherit; font-size: 12px; font-weight: 700;
}
.jump-latest[hidden] { display: none; }


/* =========================================================
   COMPOSER
========================================================= */

.chat-form { flex: 0 0 auto; padding: 12px 18px 10px; background: #FFFEFA; border-top: 1px solid #E7CF82; }

.composer {
    display: flex; align-items: flex-end; gap: 8px; padding: 5px 5px 5px 16px; background: #FFFFFF;
    border: 1px solid #DFC56F; border-radius: 26px; transition: border-color .15s ease, box-shadow .15s ease;
}
.composer:focus-within { border-color: #C9A646; box-shadow: 0 0 0 3px rgba(201, 166, 70, .16); }

.composer textarea {
    display: block; flex: 1; min-height: 24px; max-height: 125px; margin: 9px 0; padding: 0;
    color: #3B2A1F; background: transparent; border: 0; outline: none; resize: none;
    font-family: inherit; font-size: 14px; line-height: 1.5;
}

.send-btn {
    flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center;
    width: 42px; height: 42px; padding: 0; color: #FFFEFA; background: linear-gradient(135deg, #C9A646, #A47E22);
    border: 0; border-radius: 50%; cursor: pointer; transition: transform .12s ease, opacity .12s ease;
}
.send-btn:hover:not(:disabled) { transform: scale(1.06); }
.send-btn:disabled { cursor: default; opacity: .55; }
.send-btn:focus-visible { outline: 2px solid #3B2A1F; outline-offset: 2px; }

.composer-hint { margin: 6px 0 0 16px; color: #8A796A; font-size: 11px; }

@media (hover: none) { .composer-hint { display: none; } }


/* =========================================================
   EMPTY PANEL + TOAST
========================================================= */

.empty-panel { display: flex; flex-direction: column; align-items: center; justify-content: center; flex: 1; padding: 30px; color: #756B61; text-align: center; }

.empty-panel-icon {
    display: flex; align-items: center; justify-content: center; width: 58px; height: 58px; margin-bottom: 15px;
    color: #95701F; background: #FAF3D7; border: 1px solid #DFC56F; border-radius: 50%; font-size: 24px;
}

.empty-panel h3 { margin: 0 0 6px; color: #3B2A1F; }
.empty-panel p { margin: 0; max-width: 380px; line-height: 1.6; }

.chat-toast {
    position: fixed; bottom: 24px; left: 50%; z-index: 10000; max-width: calc(100vw - 32px); padding: 11px 18px;
    color: #FFF9ED; background: #3B2A1F; border-radius: 12px; box-shadow: 0 10px 28px rgba(59, 42, 31, .3);
    font-size: 13px; transform: translateX(-50%); animation: toastIn .2s ease-out;
}


/* =========================================================
   MOTION
========================================================= */

@keyframes messageIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
@keyframes chipPop   { from { opacity: 0; transform: scale(.6); } to { opacity: 1; transform: scale(1); } }
@keyframes toastIn   { from { opacity: 0; transform: translate(-50%, 8px); } to { opacity: 1; transform: translate(-50%, 0); } }

@media (prefers-reduced-motion: reduce) {
    .message-row.is-new, .reaction-chip, .reaction-picker, .chat-toast { animation: none; }
    .react-btn, .reaction-picker button, .send-btn { transition: none; }
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 900px) {
    .messages-layout { grid-template-columns: 270px minmax(0, 1fr); }
}

@media (max-width: 720px) {

    .admin-messages-page .dashboard-bible-verse { position: static; width: auto; max-width: 100%; margin-top: 3px; }

    .messages-card { margin-top: 18px; }

    .messages-layout { display: block; height: auto; }

    .messages-list { max-height: 460px; border-right: 0; border-bottom: 1px solid #E7CF82; }

    .chat-panel { min-height: 520px; }
    .chat-header { padding: 12px 14px; }

    .chat-body-wrap { flex: none; }
    .chat-body { flex: none; height: 380px; padding: 16px 13px 12px; }

    .inquiry-body { padding: 18px 14px; }

    .message-stack { max-width: 88%; }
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

                <?php if ($newInquiries > 0): ?>
                    <a class="badge pending" href="messages.php?inquiry=<?= (int)$inquiries[0]['id'] ?>" style="text-decoration:none;">
                        <?= $newInquiries ?> new <?= $newInquiries === 1 ? 'inquiry' : 'inquiries' ?>
                    </a>
                <?php endif; ?>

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


                <!-- ================= LEFT: CONVERSATIONS / INQUIRIES ================= -->

                <aside class="messages-list">

                    <div class="messages-list-header">

                        <h2>
                            Messages
                        </h2>

                        <p>
                            Parishioner chats and website inquiries
                        </p>

                        <div class="list-tabs" role="tablist" aria-label="Message type">

                            <button
                                class="list-tab<?= $activeTab === 'chats' ? ' active' : '' ?>"
                                type="button"
                                role="tab"
                                data-tab="chats"
                                aria-selected="<?= $activeTab === 'chats' ? 'true' : 'false' ?>"
                            >
                                Chats
                                <span class="tab-count" id="tabChatsCount"<?= $totalUnread > 0 ? '' : ' hidden' ?>><?= $totalUnread ?></span>
                            </button>

                            <button
                                class="list-tab<?= $activeTab === 'inquiries' ? ' active' : '' ?>"
                                type="button"
                                role="tab"
                                data-tab="inquiries"
                                aria-selected="<?= $activeTab === 'inquiries' ? 'true' : 'false' ?>"
                            >
                                Inquiries
                                <span class="tab-count"<?= $newInquiries > 0 ? '' : ' hidden' ?>><?= $newInquiries ?></span>
                            </button>

                        </div>

                        <input
                            class="conversation-search"
                            id="conversationSearch"
                            type="search"
                            placeholder="Search conversations"
                            aria-label="Search"
                            autocomplete="off"
                        >

                    </div>


                    <!-- CHATS -->

                    <div class="conversation-list" id="conversationList"<?= $activeTab === 'chats' ? '' : ' hidden' ?>>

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


                    <!-- INQUIRIES (from the landing page Contact Us form) -->

                    <div class="inquiry-list" id="inquiryList"<?= $activeTab === 'inquiries' ? '' : ' hidden' ?>>

                        <?php if (!$inquiries): ?>

                            <div class="no-conversations">

                                <strong>
                                    No inquiries yet.
                                </strong>

                                <br><br>

                                Messages sent through the Contact Us form
                                on the landing page will appear here.

                            </div>

                        <?php endif; ?>


                        <?php foreach ($inquiries as $row): ?>

                            <?php
                                $rowActive = $inquiryId === (int)$row['id'];
                                $rowStatus = $inquiryStatusLabels[$row['status']] ?? ucfirst((string)$row['status']);
                                $rowPreview = trim((string)preg_replace('/\s+/', ' ', (string)$row['message']));
                                if (mb_strlen($rowPreview) > 70) {
                                    $rowPreview = mb_substr($rowPreview, 0, 70) . '…';
                                }
                            ?>

                            <a
                                class="inquiry-item<?= $rowActive ? ' active' : '' ?><?= $row['status'] === 'new' ? ' is-new' : '' ?>"
                                href="messages.php?inquiry=<?= (int)$row['id'] ?>"
                            >

                                <span class="avatar av-<?= (int)$row['id'] % 5 ?>">
                                    <?= msg_e(chat_initials((string)$row['name'])) ?>
                                </span>

                                <span class="conversation-main">

                                    <span class="conversation-top">
                                        <span class="conversation-name"><?= msg_e($row['name']) ?></span>
                                        <span class="conversation-time"><?= msg_e(date('M j', strtotime((string)$row['created_at']))) ?></span>
                                    </span>

                                    <span class="conversation-reference"><?= msg_e($row['email']) ?></span>

                                    <span class="conversation-bottom">
                                        <span class="conversation-preview"><?= msg_e($rowPreview) ?></span>
                                        <span class="inq-status <?= msg_e((string)$row['status']) ?>"><?= msg_e($rowStatus) ?></span>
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


                <!-- ================= RIGHT: CHAT / INQUIRY ================= -->

                <section class="chat-panel">


                    <?php if ($inquiry): ?>


                        <!-- INQUIRY HEADER -->

                        <div class="chat-header">

                            <div class="chat-user">

                                <span class="avatar av-<?= (int)$inquiry['id'] % 5 ?>">
                                    <?= msg_e(chat_initials((string)$inquiry['name'])) ?>
                                </span>

                                <div style="min-width:0;">

                                    <h2>
                                        <?= msg_e($inquiry['name']) ?>
                                    </h2>

                                    <p>
                                        <?= msg_e($inquiry['email']) ?>
                                    </p>

                                </div>

                            </div>

                            <span class="inq-status <?= msg_e((string)$inquiry['status']) ?>">
                                <?= msg_e($inquiryStatusLabels[$inquiry['status']] ?? ucfirst((string)$inquiry['status'])) ?>
                            </span>

                        </div>


                        <div class="inquiry-body">

                            <div class="inquiry-card">

                                <p class="inq-label">Website inquiry</p>

                                <p class="inquiry-text"><?= nl2br(msg_e($inquiry['message'])) ?></p>

                                <p class="inquiry-meta">
                                    Sent <?= msg_e(date('F j, Y \a\t g:i A', strtotime((string)$inquiry['created_at']))) ?>
                                    through the Contact Us form
                                </p>

                            </div>


                            <?php if ($inquiryAccountId): ?>

                                <p class="inquiry-note">
                                    This email belongs to a registered parishioner. You can reply
                                    directly in the chat, and they will be notified.
                                </p>

                            <?php else: ?>

                                <p class="inquiry-note">
                                    No parishioner account uses this email address, so replies go by email.
                                </p>

                            <?php endif; ?>


                            <div class="inquiry-actions">

                                <?php if ($inquiryAccountId): ?>

                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="inquiry_chat">
                                        <input type="hidden" name="inquiry_id" value="<?= (int)$inquiry['id'] ?>">
                                        <button class="btn" type="submit">Reply in chat</button>
                                    </form>

                                <?php endif; ?>

                                <?php
                                    // Open Gmail's compose window addressed to the email
                                    // supplied by the person who submitted this inquiry.
                                    $replyEmail = trim((string)($inquiry['email'] ?? ''));
                                    $replySubject = 'Re: Your message to the parish office';
                                    $gmailComposeUrl = 'https://mail.google.com/mail/?view=cm&fs=1'
                                        . '&to=' . rawurlencode($replyEmail)
                                        . '&su=' . rawurlencode($replySubject);
                                ?>
                                <a
                                    class="btn<?= $inquiryAccountId ? ' light' : '' ?>"
                                    href="<?= msg_e($gmailComposeUrl) ?>"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    title="Open Gmail to reply to <?= msg_e($replyEmail) ?>"
                                >
                                    Reply by email
                                </a>

                                <form method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="inquiry_status">
                                    <input type="hidden" name="inquiry_id" value="<?= (int)$inquiry['id'] ?>">
                                    <input type="hidden" name="to" value="<?= $inquiry['status'] === 'handled' ? 'read' : 'handled' ?>">
                                    <button class="btn light" type="submit">
                                        <?= $inquiry['status'] === 'handled' ? 'Reopen' : 'Mark as handled' ?>
                                    </button>
                                </form>

                                <form method="post" onsubmit="return confirm('Delete this inquiry? This cannot be undone.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="inquiry_delete">
                                    <input type="hidden" name="inquiry_id" value="<?= (int)$inquiry['id'] ?>">
                                    <button class="btn light danger-link" type="submit">Delete</button>
                                </form>

                            </div>

                        </div>


                    <?php elseif ($conversation): ?>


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
                                conversation list, open a website inquiry,
                                or start a new message.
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


/*
|--------------------------------------------------------------------------
| CHATS / INQUIRIES TABS + INQUIRY SEARCH
|--------------------------------------------------------------------------
*/

(function () {

    const tabs   = document.querySelectorAll('.list-tab');
    const chats  = document.getElementById('conversationList');
    const inbox  = document.getElementById('inquiryList');
    const search = document.getElementById('conversationSearch');

    if (!tabs.length || !chats || !inbox) return;

    function show(which) {

        tabs.forEach(function (tab) {
            const on = tab.dataset.tab === which;
            tab.classList.toggle('active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
        });

        chats.hidden = which !== 'chats';
        inbox.hidden = which !== 'inquiries';

        if (search) {
            search.placeholder = which === 'chats' ? 'Search conversations' : 'Search inquiries';
        }
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () { show(tab.dataset.tab); });
    });

    if (search) {
        search.addEventListener('input', function () {

            if (inbox.hidden) return;

            const q = search.value.trim().toLowerCase();

            inbox.querySelectorAll('.inquiry-item').forEach(function (item) {
                item.hidden = q !== '' && item.textContent.toLowerCase().indexOf(q) === -1;
            });
        });
    }

    show(<?= json_encode($activeTab) ?>);

})();

</script>


</body>

</html>