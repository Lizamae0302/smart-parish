<?php
// parishioner/notifications.php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

$u   = current_user();
$uid = (int)$u['id'];

/*
|--------------------------------------------------------------------------
| Mark notifications as read (POST)
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (isset($_POST['mark_all'])) {
        $pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0')
            ->execute([$uid]);
    } else {
        $id = (int)($_POST['notification_id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?')
                ->execute([$id, $uid]);
        }
    }

    redirect('notifications.php');
}

/*
|--------------------------------------------------------------------------
| Load notifications (only this parishioner's own)
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare(
    'SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC, id DESC LIMIT 100'
);
$stmt->execute([$uid]);
$notifications = $stmt->fetchAll();

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
$countStmt->execute([$uid]);
$unread = (int)$countStmt->fetchColumn();

// Resolve appointment references only against this parishioner's own appointments.
$lookup = $pdo->prepare('SELECT id FROM appointments WHERE user_id=? AND reference_no=? LIMIT 1');

foreach ($notifications as &$n) {
    $n['appointment_id'] = null;

    if (preg_match('/SP-\d{8}-[A-Z0-9]+/i', (string)$n['message'], $matches)) {
        $lookup->execute([$uid, $matches[0]]);
        $n['appointment_id'] = $lookup->fetchColumn() ?: null;
    }
}
unset($n);

$pageTitle = 'Notifications.';
$eyebrow   = 'PARISHIONER UPDATES';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Notifications | Smart Parish</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>

<body data-live-role="parishioner" data-live-page="notifications">
<div class="shell">
    <?php include 'includes/sidebar.php'; ?>

    <main class="main">
        <?php include 'includes/header.php'; ?>

        <section class="card notifications-panel">
            <div class="notifications-heading">
                <div>
                    <h2>Booking notifications</h2>
                    <p class="muted"><?= $unread ?> unread notification<?= $unread === 1 ? '' : 's' ?></p>
                </div>

                <?php if ($unread): ?>
                    <form method="post">
                        <?= csrf_field() ?>
                        <button type="submit" name="mark_all" value="1" class="btn light small">Mark all as read</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if (!$notifications): ?>
                <p class="muted">No notifications yet. Updates about your bookings will appear here.</p>
            <?php else: ?>
                <div class="notifications-list">
                    <?php foreach ($notifications as $n): ?>
                        <article class="notification-item <?= $n['is_read'] ? '' : 'unread' ?>">
                            <div class="notification-item-top">
                                <div>
                                    <span class="notification-indicator" aria-hidden="true"></span>
                                    <strong><?= e($n['title']) ?></strong>
                                    <?php if (!$n['is_read']): ?>
                                        <span class="badge pending">New</span>
                                    <?php endif; ?>
                                </div>
                                <small class="muted"><?= date('M j, Y · g:i A', strtotime($n['created_at'])) ?></small>
                            </div>

                            <p><?= nl2br(e($n['message'])) ?></p>

                            <div class="notification-actions">
                                <?php if ($n['appointment_id']): ?>
                                    <a class="btn small" href="appointment-details.php?id=<?= (int)$n['appointment_id'] ?>">View appointment</a>
                                <?php endif; ?>

                                <?php if (!$n['is_read']): ?>
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="notification_id" value="<?= (int)$n['id'] ?>">
                                        <button class="btn light small" type="submit">Mark as read</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>

<script src="../assets/js/script.js"></script>
<script src="../assets/js/live-updates.js"></script>
</body>
</html>