<?php
require '../config/db.php';
require '../config/auth.php';

require_role('parishioner', 'login.php');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$announcement = null;

if ($id && $id > 0) {
    $stmt = $pdo->prepare(
        'SELECT a.*, COALESCE(a.is_pinned, 0) AS pinned_status,
                u.full_name AS publisher
         FROM announcements a
         LEFT JOIN users u ON u.id = a.published_by
         WHERE a.id = ?
         LIMIT 1'
    );
    $stmt->execute([$id]);
    $announcement = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$announcement) {
    http_response_code(404);
}

$pageTitle = $announcement ? 'Announcement details.' : 'Announcement not found.';
$eyebrow = 'Parish News';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">

<title><?= e($announcement['title'] ?? 'Announcement not found') ?> | Smart Parish</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>
/* Announcement Details */
.parish-news-details {
    width: 100%;
}

/* Meta */
.parish-news-meta {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 10px;
    margin-bottom: 15px;
}

/* Announcement Image */
.announcement-detail-image {
    width: 100%;
    margin: 22px 0;
    padding: 10px;
    box-sizing: border-box;
    background: #FFF9ED;
    border: 1px solid #E7CF82;
    border-radius: 18px;
    overflow: hidden;
}

.announcement-detail-image img {
    display: block;
    width: 100%;
    height: auto;
    max-height: 620px;
    object-fit: contain;
    margin: 0 auto;
    border-radius: 12px;
}

/* Content */
.parish-news-content {
    line-height: 1.8;
    overflow-wrap: anywhere;
    word-break: normal;
}

/* Title */
.parish-news-article h2 {
    overflow-wrap: anywhere;
}

/* Author */
.parish-news-author {
    margin-top: 7px;
    color: #756b61;
    font-size: 14px;
}

/* Mobile */
@media (max-width: 600px) {
    .announcement-detail-image {
        margin: 16px 0;
        padding: 7px;
        border-radius: 14px;
    }

    .announcement-detail-image img {
        max-height: 420px;
        border-radius: 9px;
    }

    .parish-news-meta {
        align-items: flex-start;
    }

    .parish-news-content {
        font-size: 15px;
        line-height: 1.7;
    }
}
</style>
</head>

<body>
<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">

<?php include 'includes/header.php'; ?>

<section class="parish-news-details">

    <a href="announcements.php" class="btn light parish-news-back">
        ← Back to announcements
    </a>

    <?php if ($announcement): ?>

        <article class="card parish-news-article">

            <div class="parish-news-meta">
                <span class="parish-news-tag">Parish announcement</span>

                <time datetime="<?= e(date('Y-m-d', strtotime($announcement['published_at']))) ?>">
                    <?= e(date('F j, Y · g:i A', strtotime($announcement['published_at']))) ?>
                </time>
            </div>

            <h2><?= e($announcement['title']) ?></h2>

            <div class="parish-news-author">
                Published by <?= e($announcement['publisher'] ?: 'Parish Administrator') ?>
            </div>

            <?php if (!empty($announcement['image'])): ?>
                <div class="announcement-detail-image">
                    <img
                        src="../<?= e($announcement['image']) ?>"
                        alt="<?= e($announcement['title']) ?>"
                        loading="eager"
                    >
                </div>
            <?php endif; ?>

            <div class="parish-news-content">
                <?= nl2br(e($announcement['content'])) ?>
            </div>

        </article>

    <?php else: ?>

        <div class="card">
            <h2>Announcement unavailable</h2>

            <p class="muted">
                This announcement does not exist or may have been removed.
            </p>

            <div class="actions">
                <a href="announcements.php" class="btn">
                    Back to announcements
                </a>
            </div>
        </div>

    <?php endif; ?>

</section>
</main>
</div>

<script src="../assets/js/script.js"></script>
</body>
</html>