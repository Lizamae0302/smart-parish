<?php
declare(strict_types=1);
require '../config/db.php';
require '../config/auth.php';
require_role('parishioner','login.php');

$rows=$pdo->query("SELECT a.*,u.full_name publisher FROM announcements a LEFT JOIN users u ON u.id=a.published_by ORDER BY a.is_pinned DESC, a.published_at DESC")->fetchAll();
$pageTitle='Announcements';
$eyebrow='Parish News';

function announcement_preview(string $value, int $limit=190): string {
    $value=trim(preg_replace('/\s+/u',' ',$value)??$value);
    return function_exists('mb_strimwidth')
        ? mb_strimwidth($value,0,$limit,'…','UTF-8')
        : (strlen($value)>$limit ? substr($value,0,$limit-3).'...' : $value);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Announcements | Smart Parish</title>
<link rel="stylesheet" href="../assets/css/style.css?v=20261014-pinned">
<style>
/* Pinned announcement card */
.parish-news-card.is-pinned {
    border: 1px solid #D4AF37;
    box-shadow: 0 14px 34px rgba(117,87,25,.13);
}

.parish-news-meta-left {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}

.parish-news-pin {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 7px 11px;
    border: 1px solid #D4AF37;
    border-radius: 999px;
    background: #FFF4CC;
    color: #755719;
    font-size: 12px;
    font-weight: 700;
    line-height: 1;
    white-space: nowrap;
}

@media (max-width: 600px) {
    .parish-news-pin {
        padding: 6px 9px;
        font-size: 11px;
    }

    .parish-news-meta-left {
        gap: 6px;
    }
}
</style>
</head>
<body>
<div class="shell">
<?php include 'includes/sidebar.php'?>
<main class="main">
<?php include 'includes/header.php'?>

<section class="parish-news" data-live-scope>
  <div class="live-filter-bar">
    <label class="field live-search-field">Search announcements
      <input class="search" type="search" data-live-search placeholder="Search title, message, publisher or date...">
    </label>
    <button type="button" class="btn light" data-live-clear>Clear</button>
    <span class="live-filter-meta" data-live-count></span>
  </div>

  <div class="parish-news-grid" data-live-list>
    <div class="card live-empty" data-live-empty hidden>No announcements match your search.</div>

    <?php if(!$rows):?>
    <div class="card"><p class="muted">No announcements have been published yet.</p></div>
    <?php endif;?>

    <?php foreach($rows as $a):?>
    <article class="card parish-news-card<?= !empty($a['is_pinned']) ? ' is-pinned' : '' ?>" data-live-item data-search="<?=e(strtolower($a['title'].' '.$a['content'].' '.($a['publisher']??'').' '.$a['published_at'].(!empty($a['is_pinned'])?' pinned':'')))?>">
      <div class="parish-news-meta">
        <div class="parish-news-meta-left">
          <?php if(!empty($a['is_pinned'])):?>
            <span class="parish-news-pin">📌 Pinned</span>
          <?php endif;?>
          <span class="parish-news-tag">Parish announcement</span>
        </div>
        <time datetime="<?=e(date('Y-m-d',strtotime($a['published_at'])))?>"><?=e(date('F j, Y',strtotime($a['published_at'])))?></time>
      </div>
      <h2><?=e($a['title'])?></h2>
      <p class="parish-news-preview"><?=e(announcement_preview((string)$a['content']))?></p>
      <div class="parish-news-footer">
        <span class="parish-news-publisher">Published by <?=e($a['publisher']?:'Parish Administrator')?></span>
        <a class="btn parish-news-view" href="announcement-details.php?id=<?=(int)$a['id']?>">View details <span aria-hidden="true">→</span></a>
      </div>
    </article>
    <?php endforeach;?>
  </div>
</section>

</main>
</div>
<script src="../assets/js/script.js"></script>
</body>
</html>