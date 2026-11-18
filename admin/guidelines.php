<?php

declare(strict_types=1);



require '../config/db.php';

require '../config/auth.php';

require_once '../config/guidelines.php';



require_role('admin', 'login.php');

date_default_timezone_set('Asia/Manila');



if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}



guideline_setup($pdo);

$categories = guideline_categories();

/* =========================================================
   ALSO LOAD CUSTOM TOPICS ALREADY USED IN THE DATABASE
   This keeps the topic selector unlimited while preserving
   all of the parish's built-in guideline topics.
========================================================= */
try {
    $customTopicRows = $pdo->query(
        "SELECT DISTINCT category FROM guidelines WHERE category IS NOT NULL AND TRIM(category) <> '' ORDER BY category"
    )->fetchAll(PDO::FETCH_COLUMN);

    foreach ($customTopicRows as $customTopic) {
        $customTopic = trim((string)$customTopic);
        if ($customTopic !== '' && !isset($categories[$customTopic])) {
            $categories[$customTopic] = $customTopic;
        }
    }
} catch (Throwable $e) {
    // Keep the built-in topics available even if no custom topics exist yet.
}




// Bible verse shown in the header

$pageVerse = [

    'text' => 'And whatsoever ye do, do it heartily, as to the Lord, and not unto men.',

    'ref'  => 'Colossians 3:23'

];



/* =========================================================

   LENGTH LIMITS (counted in characters)

========================================================= */

const GUIDELINE_TITLE_MIN = 0;

const GUIDELINE_TITLE_MAX = 500;

const GUIDELINE_BODY_MIN  = 0;

const GUIDELINE_BODY_MAX  = 5000;



$cat = (string)($_GET['cat'] ?? '');

if (!isset($categories[$cat])) {

    $cat = '';

}



/* =========================================================

   POST ACTIONS (post/redirect/get so refresh never re-submits)

========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();



    $action  = (string)($_POST['action'] ?? '');

    $backCat = (string)($_POST['back_cat'] ?? '');

    $backUrl = 'guidelines.php' . (isset($categories[$backCat]) ? '?cat=' . urlencode($backCat) : '');



    try {

        if ($action === 'create' || $action === 'update') {

            $gid      = (int)($_POST['id'] ?? 0);

            $title    = trim((string)($_POST['title'] ?? ''));

            $category = trim((string)($_POST['category'] ?? ''));
            $customTopic = trim((string)($_POST['custom_topic'] ?? ''));
            $body = trim((string)($_POST['body'] ?? ''));

            /* Unlimited topic support */
            if ($category === '__custom__') {
                if ($customTopic === '') {
                    throw new Exception('Please enter a custom topic name.');
                }
                if (mb_strlen($customTopic) > 120) {
                    throw new Exception('Custom topic must be 120 characters or fewer.');
                }
                $category = $customTopic;
                $categories[$category] = $category;
            }

            $status   = (string)($_POST['status'] ?? 'draft');

            $order    = max(0, min(9999, (int)($_POST['sort_order'] ?? 0)));



            $titleLen = mb_strlen($title);

            if ($titleLen < GUIDELINE_TITLE_MIN || $titleLen > GUIDELINE_TITLE_MAX) {

                throw new Exception(

                    'Title must be between ' . GUIDELINE_TITLE_MIN . ' and ' . GUIDELINE_TITLE_MAX .

                    ' characters (currently ' . $titleLen . ').'

                );

            }

            if ($category === '') {
                throw new Exception('Please choose or enter a topic.');
            }

            if (!isset($categories[$category])) {
                $categories[$category] = $category;
            }



            $bodyLen = mb_strlen($body);

            if ($bodyLen < GUIDELINE_BODY_MIN || $bodyLen > GUIDELINE_BODY_MAX) {

                throw new Exception(

                    'Guideline details must be between ' . number_format(GUIDELINE_BODY_MIN) .

                    ' and ' . number_format(GUIDELINE_BODY_MAX) . ' characters (currently ' .

                    number_format($bodyLen) . ').'

                );

            }



            if (!in_array($status, ['draft', 'published'], true)) {

                throw new Exception('Invalid status.');

            }



            if ($action === 'create') {

                $pdo->prepare(

                    "INSERT INTO guidelines (title, category, body, status, sort_order, published_at)

                     VALUES (?, ?, ?, ?, ?, IF(? = 'published', NOW(), NULL))"

                )->execute([$title, $category, $body, $status, $order, $status]);

                $msg = $status === 'published' ? 'Guideline created and published.' : 'Guideline saved as a draft.';

            } else {

                $check = $pdo->prepare('SELECT id FROM guidelines WHERE id = ?');

                $check->execute([$gid]);

                if (!$check->fetchColumn()) {

                    throw new Exception('Guideline not found.');

                }

                $pdo->prepare(

                    "UPDATE guidelines

                     SET title = ?, category = ?, body = ?, sort_order = ?,

                         published_at = IF(? = 'published', COALESCE(published_at, NOW()), NULL),

                         status = ?

                     WHERE id = ?"

                )->execute([$title, $category, $body, $order, $status, $status, $gid]);

                $msg = 'Guideline updated.';

            }

            $_SESSION['flash'] = ['ok', $msg];



        } elseif ($action === 'toggle') {

            $gid = (int)($_POST['id'] ?? 0);

            if ($gid <= 0) {

                throw new Exception('Invalid guideline.');

            }

            // published_at is set BEFORE status on purpose: MySQL evaluates SET left to right.

            $pdo->prepare(

                "UPDATE guidelines

                 SET published_at = IF(status = 'published', NULL, NOW()),

                     status = IF(status = 'published', 'draft', 'published')

                 WHERE id = ?"

            )->execute([$gid]);

            $_SESSION['flash'] = ['ok', 'Guideline visibility updated.'];



        } elseif ($action === 'delete') {

            $gid = (int)($_POST['id'] ?? 0);

            if ($gid <= 0) {

                throw new Exception('Invalid guideline.');

            }

            $pdo->prepare('DELETE FROM guidelines WHERE id = ?')->execute([$gid]);

            $_SESSION['flash'] = ['ok', 'Guideline deleted.'];

        }

    } catch (Throwable $e) {

        $_SESSION['flash'] = ['error', $e->getMessage()];

    }



    header('Location: ' . $backUrl);

    exit;

}



$flash = $_SESSION['flash'] ?? null;

unset($_SESSION['flash']);



/* =========================================================

   LOAD DATA

========================================================= */

$counts = ['published' => 0, 'draft' => 0];

foreach ($pdo->query('SELECT status, COUNT(*) c FROM guidelines GROUP BY status')->fetchAll() as $r) {

    $counts[$r['status']] = (int)$r['c'];

}



if ($cat !== '') {

    $stmt = $pdo->prepare('SELECT * FROM guidelines WHERE category = ? ORDER BY sort_order, title');

    $stmt->execute([$cat]);

} else {

    $stmt = $pdo->query('SELECT * FROM guidelines ORDER BY category, sort_order, title');

}

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Guidelines &amp; Rules</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>

.guidelines-page{--g-brown:#5B4636;--g-dark:#3F3025;--g-gold:#C49A4A;--g-text:#2F2924;--g-muted:#756B61;--g-red:#A6534B}

.guidelines-page [hidden]{display:none!important}

.topbar-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}



/* Bible verse in header */

.hero-verse{display:flex;align-items:baseline;flex-wrap:wrap;gap:4px 8px;max-width:640px;margin-top:14px;line-height:1.5}

.verse-ornament{flex:none;color:#E4D3A2;font-size:14px}

.verse-quote{font-family:Georgia,"Times New Roman",serif;font-style:italic;font-size:15px;color:rgba(255,255,255,.86)}

.verse-reference{color:#E4D3A2;font-size:14px;font-weight:600;white-space:nowrap}



.g-card{margin-top:24px;border:1px solid #E5D09E;border-radius:22px;background:#FFFEFA;box-shadow:0 12px 32px rgba(91,70,54,.08)}

.g-card h2{color:var(--g-dark)}

.g-stats{display:flex;gap:10px;flex-wrap:wrap;margin:0 0 4px}

.g-stat{padding:8px 14px;border:1px solid #E5D09E;border-radius:999px;background:#FFF9EA;color:#7A581D;font-weight:700;font-size:.85rem}



.g-toolbar{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:18px}

.g-chips{display:flex;gap:8px;flex-wrap:wrap}

.g-chip{padding:7px 13px;border:1px solid #E2CA94;border-radius:999px;background:#fff;color:var(--g-brown);font-size:.82rem;font-weight:700;text-decoration:none}

.g-chip:hover{background:#FFF9EA}

.g-chip.active{background:var(--g-brown);border-color:var(--g-brown);color:#fff}



.g-card .table-wrap{width:100%;overflow-x:auto}

.g-card .table{width:100%;min-width:860px;border-collapse:collapse}

.g-card .table th{padding:16px 14px;background:#F6EBCB;color:#956B20;font-weight:800;text-align:left}

.g-card .table th:first-child{border-radius:15px 0 0 0}

.g-card .table th:last-child{border-radius:0 15px 0 0}

.g-card .table td{padding:16px 14px;vertical-align:top;border-bottom:1px solid #EAD5A5;color:var(--g-text)}

.g-title{font-weight:800;color:var(--g-dark)}

.g-excerpt{display:block;margin-top:4px;color:var(--g-muted);font-size:.85rem}



.g-status{display:inline-flex;padding:5px 11px;border-radius:999px;font-size:.78rem;font-weight:800}

.g-status.published{background:#EDF6EF;color:#3E7251}

.g-status.draft{background:#F4EFE4;color:#8A7648}



.g-actions{display:flex;align-items:center;flex-wrap:wrap;gap:7px}

.g-actions form{display:inline-flex;margin:0}

.g-actions .btn{min-height:38px;padding:8px 13px;border-radius:10px;font-size:.8rem;font-weight:750;white-space:nowrap}

.g-edit{border:1px solid #D8BD80!important;background:#FFF9EA!important;color:#7A581D!important}

.g-del{border:1px solid #E0B7B2!important;background:#FFF8F7!important;color:var(--g-red)!important}



/* ---------- Modal ---------- */

.g-modal{position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(255,253,248,.72);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);overflow-y:auto}

.g-modal[hidden]{display:none!important}

.g-panel{width:min(100%,680px);max-height:calc(100dvh - 40px);overflow-y:auto;padding:26px;border:1px solid #E2CA94;border-radius:20px;background:#FFFEFA;box-shadow:0 25px 80px rgba(63,48,37,.2)}

.g-panel.small{width:min(100%,460px)}

.g-head{display:flex;align-items:flex-start;justify-content:space-between;gap:15px;margin-bottom:8px}

.g-head h2{margin:0;color:var(--g-dark);font-size:1.3rem}

.g-x{display:inline-flex;align-items:center;justify-content:center;width:38px;height:38px;flex:0 0 38px;border:1px solid #E5DED3;border-radius:10px;background:#fff;color:var(--g-brown);cursor:pointer;font-size:18px}

.g-desc{margin:0 0 18px;color:var(--g-muted);line-height:1.6}



.g-form{display:grid;gap:20px}

.g-step{display:block;min-width:0;margin:0;padding:0;border:0}

.g-label{display:flex;align-items:center;gap:10px;margin:0 0 4px;color:var(--g-dark);font-size:.95rem;font-weight:800}

.g-num{display:inline-flex;align-items:center;justify-content:center;flex:0 0 26px;width:26px;height:26px;border-radius:50%;background:var(--g-brown);color:#fff;font-size:.8rem;font-weight:800}

.g-help{display:block;margin:0 0 9px 36px;color:var(--g-muted);font-size:.84rem;font-weight:500;line-height:1.5}

.g-field-body{margin-left:36px}



.g-form input[type="text"],.g-form input[type="number"],.g-form select,.g-form textarea{display:block;width:100%;min-width:0;padding:10px 12px;border:1px solid #DDD4C8;border-radius:10px;background:#fff;color:var(--g-text);font:inherit}

.g-form input[type="text"],.g-form input[type="number"],.g-form select{min-height:45px}

.g-custom-topic{margin-top:10px;padding:12px;border:1px solid #E5D9C2;border-radius:12px;background:#FCFAF5}
.g-custom-topic[hidden]{display:none!important}
.g-custom-topic label{display:block;margin:0 0 7px;color:var(--g-dark);font-size:.86rem;font-weight:800}
.g-custom-topic small{display:block;margin-top:6px;color:var(--g-muted);font-size:.78rem;line-height:1.45}

.g-form textarea{resize:vertical;line-height:1.55}



.g-format-toolbar{display:flex;align-items:center;gap:7px;margin-bottom:7px}

.g-format-btn{display:inline-flex;align-items:center;justify-content:center;width:36px;height:34px;padding:0;border:1px solid #DDD4C8;border-radius:8px;background:#fff;color:var(--g-dark);font-family:Georgia,"Times New Roman",serif;font-size:16px;cursor:pointer}

.g-format-btn:hover{border-color:var(--g-gold);background:#FFF9EA}

.g-format-btn strong{font-weight:800}

.g-format-btn em{font-style:italic}



.g-form input:focus,.g-form select:focus,.g-form textarea:focus{border-color:var(--g-gold);outline:3px solid rgba(196,154,74,.13)}

.g-count{display:block;margin-top:5px;color:var(--g-muted);font-size:.78rem;text-align:right}



.g-example-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:10px}

.g-example-btn{min-height:36px;padding:7px 12px;border:1px dashed #C9A253;border-radius:10px;background:#FFF9EA;color:#7A581D;font-size:.82rem;font-weight:700;cursor:pointer}

.g-example-btn:hover{background:#F6EBCB}

.g-example-note{color:var(--g-muted);font-size:.8rem}



.g-tip{margin:9px 0 0;padding:10px 12px;border-radius:10px;background:#FAF5E6;border:1px solid #EAD5A5;color:#6B5320;font-size:.82rem;line-height:1.55}

.g-tip code{padding:1px 5px;border-radius:5px;background:#fff;border:1px solid #EAD5A5;font-size:.8rem}



.g-choice{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-left:36px}

.g-opt{display:flex;align-items:flex-start;gap:10px;margin:0;padding:12px 13px;border:1.5px solid #DDD4C8;border-radius:12px;background:#fff;cursor:pointer}

.g-opt:hover{border-color:#C9A253}

.g-opt input{flex:0 0 auto;width:auto;min-height:0;margin:4px 0 0}

.g-opt strong{display:block;color:var(--g-dark);font-size:.9rem}

.g-opt small{display:block;margin-top:2px;color:var(--g-muted);font-size:.78rem;font-weight:500;line-height:1.45}

.g-opt:has(input:checked){border-color:var(--g-gold);background:#FFF9EA;box-shadow:0 0 0 3px rgba(196,154,74,.13)}



.g-more{margin-left:36px;border:1px solid #E5D9C2;border-radius:12px;background:#FCFAF5}

.g-more summary{padding:11px 14px;color:var(--g-brown);font-size:.86rem;font-weight:700;cursor:pointer}

.g-more-body{padding:0 14px 14px}

.g-more-body input{max-width:140px}



.g-preview{margin-left:36px;padding:14px 16px;border:1px solid #E5D09E;border-radius:12px;background:#FFFEFA}

.g-preview-label{display:block;margin-bottom:8px;color:#956B20;font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase}

.g-preview h4{margin:0 0 6px;color:var(--g-dark);font-size:1rem}

.g-preview p,.g-preview li{margin:0 0 6px;color:var(--g-text);font-size:.88rem;line-height:1.55}

.g-preview ul{margin:0 0 6px;padding-left:20px}

.g-preview .g-empty{color:var(--g-muted);font-style:italic}



.g-btns{display:flex;justify-content:flex-end;gap:10px;margin-top:4px}

.g-btns .btn{min-height:44px;min-width:115px}

.g-save{border:1px solid var(--g-brown)!important;background:var(--g-brown)!important;color:#fff!important}

.g-confirm{border:1px solid var(--g-red)!important;background:var(--g-red)!important;color:#fff!important}

.g-delbox{margin:16px 0;padding:14px 16px;border:1px solid #E8D8C6;border-radius:12px;background:#FAF7F1}

.g-delbox strong{display:block;color:var(--g-dark)}

body.g-modal-open{overflow:hidden}



@media(max-width:760px){

  .topbar-actions{width:100%}

  .topbar-actions .btn{flex:1 1 100%;width:100%;justify-content:center;text-align:center}

  .hero-verse{max-width:100%;margin-top:18px;gap:3px 6px}

  .verse-ornament{font-size:12px}

  .verse-quote,.verse-reference{font-size:13px}

  .g-card{padding:17px 13px;border-radius:17px}

  .g-panel{padding:20px 16px}

  .g-help,.g-field-body,.g-choice,.g-more,.g-preview{margin-left:0}

  .g-choice{grid-template-columns:minmax(0,1fr)}

  .g-btns{display:grid;grid-template-columns:1fr 1fr}

  .g-btns .btn{width:100%;min-width:0}

}

</style>

</head>

<body class="admin-dashboard-mobile guidelines-page" data-live-role="admin">

<div class="shell">

<?php include 'includes/sidebar.php'; ?>

<main class="main">



<header class="topbar">

  <div>

    <div class="eyebrow">Parish Management</div>

    <h1>Guidelines &amp; Rules</h1>



    <?php if (!empty($pageVerse['text'])): ?>

      <div class="hero-verse">

        <span class="verse-ornament" aria-hidden="true">✦</span>

        <span class="verse-quote">“<?= e($pageVerse['text']) ?>”</span>

        <?php if (!empty($pageVerse['ref'])): ?>

          <span class="verse-reference">— <?= e($pageVerse['ref']) ?></span>

        <?php endif; ?>

      </div>

    <?php endif; ?>

  </div>

  <div class="topbar-actions">

    <a class="btn light" href="admin-dashboard.php">← Back to dashboard</a>

  </div>

</header>



<?php if ($flash): ?>

  <div class="notice <?= $flash[0] === 'error' ? 'error' : '' ?>" role="<?= $flash[0] === 'error' ? 'alert' : 'status' ?>">

    <?= e($flash[1]) ?>

  </div>

<?php endif; ?>



<section class="card g-card">

  <div class="g-toolbar">

    <div class="g-stats">

      <span class="g-stat"><?= $counts['published'] ?> published</span>

      <span class="g-stat"><?= $counts['draft'] ?> draft</span>

    </div>

    <button type="button" class="btn" data-g-new>+ Add guideline</button>

  </div>



  <div class="g-chips" style="margin-bottom:18px">

    <a class="g-chip <?= $cat === '' ? 'active' : '' ?>" href="guidelines.php">All</a>

    <?php foreach ($categories as $key => $label): ?>

      <a class="g-chip <?= $cat === $key ? 'active' : '' ?>" href="guidelines.php?cat=<?= e($key) ?>"><?= e($label) ?></a>

    <?php endforeach; ?>

  </div>



  <div class="table-wrap">

    <table class="table">

      <thead>

        <tr>

          <th>Guideline</th>

          <th>Topic</th>

          <th>Order</th>

          <th>Status</th>

          <th>Updated</th>

          <th>Action</th>

        </tr>

      </thead>

      <tbody>

      <?php if (!$rows): ?>

        <tr><td colspan="6" class="muted">No guidelines yet. Click “Add guideline” to write the first one.</td></tr>

      <?php endif; ?>



      <?php foreach ($rows as $r):

          $record = [

              'id'       => (int)$r['id'],

              'title'    => $r['title'],

              'category' => $r['category'],

              'body'     => $r['body'],

              'status'   => $r['status'],

              'order'    => (int)$r['sort_order'],

          ];

          $recordJson = htmlspecialchars(

              json_encode($record, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP),

              ENT_QUOTES,

              'UTF-8'

          );

          $excerptSource = (string)($r['body'] ?? '');

          $excerptSource = preg_replace('/\s+/', ' ', $excerptSource) ?? '';

          $excerpt = mb_strimwidth($excerptSource, 0, 110, '…');

      ?>

        <tr>

          <td>

            <span class="g-title"><?= e($r['title']) ?></span>

            <span class="g-excerpt"><?= e($excerpt) ?></span>

          </td>

          <td><?= e($categories[$r['category']] ?? $r['category']) ?></td>

          <td><?= (int)$r['sort_order'] ?></td>

          <td><span class="g-status <?= e($r['status']) ?>"><?= e(ucfirst($r['status'])) ?></span></td>

          <td><?= e(date('M j, Y', strtotime($r['updated_at']))) ?></td>

          <td>

            <div class="g-actions">

              <button type="button" class="btn light g-edit" data-g-edit data-record="<?= $recordJson ?>">Edit</button>



              <form method="post">

                <?= csrf_field() ?>

                <input type="hidden" name="action" value="toggle">

                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">

                <input type="hidden" name="back_cat" value="<?= e($cat) ?>">

                <button class="btn light" type="submit"><?= $r['status'] === 'published' ? 'Unpublish' : 'Publish' ?></button>

              </form>



              <button type="button" class="btn light g-del" data-g-delete

                      data-id="<?= (int)$r['id'] ?>" data-title="<?= e($r['title']) ?>">Delete</button>

            </div>

          </td>

        </tr>

      <?php endforeach; ?>

      </tbody>

    </table>

  </div>

</section>



</main>

</div>



<!-- CREATE / EDIT MODAL -->

<div class="g-modal" id="gModal" role="dialog" aria-modal="true" aria-labelledby="gHeading" hidden>

  <div class="g-panel">

    <div class="g-head">

      <h2 id="gHeading">Add a guideline</h2>

      <button type="button" class="g-x" data-g-close aria-label="Close">×</button>

    </div>

    <p class="g-desc">

      A guideline is one rule or requirement that parishioners will read, such as

      “Submit your wedding documents 30 days before the date.” Just answer the 4 questions below.

    </p>



    <form method="post" class="g-form" id="gForm">

      <?= csrf_field() ?>

      <input type="hidden" name="action" id="gAction" value="create">

      <input type="hidden" name="id" id="gId" value="0">

      <input type="hidden" name="back_cat" value="<?= e($cat) ?>">



      <!-- STEP 1 -->

      <div class="g-step">

        <label class="g-label" for="gCategory"><span class="g-num">1</span> What is this guideline about?</label>

        <span class="g-help">Pick the topic. Parishioners will find it under this heading.</span>

        <div class="g-field-body">

          <select name="category" id="gCategory" required>

            <?php foreach ($categories as $key => $label): ?>

              <option value="<?= e($key) ?>"><?= e($label) ?></option>

            <?php endforeach; ?>

            <option value="__custom__">＋ Other / Custom Topic</option>

          </select>

          <div class="g-custom-topic" id="gCustomTopicWrap" hidden>
            <label for="gCustomTopic">Custom topic name</label>
            <input type="text" name="custom_topic" id="gCustomTopic" maxlength="120" placeholder="e.g. Youth Ministry, Choir, Parish Events...">
            <small>Type any topic you need. After saving, it will become available as a normal topic.</small>
          </div>

          <div class="g-example-row">

            <button type="button" class="g-example-btn" id="gExampleBtn">✨ Fill in an example</button>

            <span class="g-example-note">Not sure what to write? Insert a sample you can edit.</span>

          </div>

        </div>

      </div>



      <!-- STEP 2 -->

      <div class="g-step">

        <label class="g-label" for="gTitle"><span class="g-num">2</span> Write a short headline</label>



        <div class="g-field-body">

          <input type="text" name="title" id="gTitle" minlength="<?= GUIDELINE_TITLE_MIN ?>" maxlength="<?= GUIDELINE_TITLE_MAX ?>" required placeholder="e.g. Submit all documents 30 days before the date">

          <span class="g-count" id="gTitleCount">0 / <?= GUIDELINE_TITLE_MAX ?> · <?= GUIDELINE_TITLE_MIN ?> more needed</span>

        </div>

      </div>



      <!-- STEP 3 -->

      <div class="g-step">

        <label class="g-label" for="gBody"><span class="g-num">3</span> Explain the details</label>



        <div class="g-field-body">

          <div class="g-format-toolbar" aria-label="Text formatting">

            <button type="button" class="g-format-btn" id="gBoldBtn" title="Bold selected text" aria-label="Bold selected text"><strong>B</strong></button>

            <button type="button" class="g-format-btn" id="gItalicBtn" title="Italic selected text" aria-label="Italic selected text"><em>I</em></button>

          </div>

          <textarea name="body" id="gBody" rows="10" minlength="<?= GUIDELINE_BODY_MIN ?>" maxlength="<?= GUIDELINE_BODY_MAX ?>" required placeholder="Write the details here..."></textarea>

          <span class="g-count" id="gBodyCount">0 / <?= number_format(GUIDELINE_BODY_MAX) ?> · <?= number_format(GUIDELINE_BODY_MIN) ?> more needed</span>

          <div class="g-tip">

            <strong>Tip:</strong> Select text and click <strong>B</strong> for bold or <em>I</em> for italic.

            To make a list, start each line with a dash and a space, like

            <code>- Baptismal certificate</code>. To start a new paragraph, leave one blank line.

          </div>

        </div>

      </div>



      <!-- STEP 4 -->

      <fieldset class="g-step">

        <legend class="g-label"><span class="g-num">4</span> Who can see it?</legend>

        <span class="g-help">You can change this later using the Publish / Unpublish button.</span>

        <div class="g-choice">

          <label class="g-opt">

            <input type="radio" name="status" value="draft" id="gStatusDraft" checked>

            <span><strong>Save as draft</strong><small>Only admins can see it. Good if you are not finished yet.</small></span>

          </label>

          <label class="g-opt">

            <input type="radio" name="status" value="published" id="gStatusPublished">

            <span><strong>Publish now</strong><small>Parishioners can read it right away on their Guidelines page.</small></span>

          </label>

        </div>

      </fieldset>



      <!-- OPTIONAL -->

      <details class="g-more">

        <summary>More options (optional)</summary>

        <div class="g-more-body">

          <label class="g-label" for="gOrder" style="margin-top:6px">Position in the list</label>

          <span class="g-help" style="margin-left:0">

            Lower numbers appear first (1 is at the top). Leave it at 0 if you don’t care.

          </span>

          <input type="number" name="sort_order" id="gOrder" min="0" max="9999" value="0">

        </div>

      </details>



      <!-- PREVIEW -->

      <div>

        <div class="g-preview" aria-live="polite">

          <span class="g-preview-label">How parishioners will see it</span>

          <div id="gPreview"><span class="g-empty">Start typing and a preview will appear here.</span></div>

        </div>

      </div>



      <div class="g-btns">

        <button type="button" class="btn light" data-g-close>Cancel</button>

        <button type="submit" class="btn g-save" id="gSaveBtn">Save guideline</button>

      </div>

    </form>

  </div>

</div>



<!-- DELETE MODAL -->

<div class="g-modal" id="gDeleteModal" role="dialog" aria-modal="true" aria-labelledby="gDelHeading" hidden>

  <div class="g-panel small">

    <div class="g-head">

      <h2 id="gDelHeading">Delete guideline?</h2>

      <button type="button" class="g-x" data-g-close aria-label="Close">×</button>

    </div>

    <p class="g-desc">This removes it permanently. If you only want to hide it, use Unpublish instead.</p>

    <div class="g-delbox"><strong id="gDelTitle">Guideline</strong></div>



    <form method="post">

      <?= csrf_field() ?>

      <input type="hidden" name="action" value="delete">

      <input type="hidden" name="id" id="gDelId">

      <input type="hidden" name="back_cat" value="<?= e($cat) ?>">

      <div class="g-btns">

        <button type="button" class="btn light" data-g-close>Cancel</button>

        <button type="submit" class="btn g-confirm">Delete</button>

      </div>

    </form>

  </div>

</div>



<script src="../assets/js/script.js"></script>

<script>

(() => {

  'use strict';

  const modal    = document.getElementById('gModal');

  const delModal = document.getElementById('gDeleteModal');

  const f        = id => document.getElementById(id);

  const defaultCat    = <?= json_encode($cat !== '' ? $cat : array_key_first($categories)) ?>;

  const categoryLabels = <?= json_encode($categories, JSON_UNESCAPED_UNICODE) ?>;

  const TITLE_MIN = <?= GUIDELINE_TITLE_MIN ?>, TITLE_MAX = <?= GUIDELINE_TITLE_MAX ?>;

  const BODY_MIN  = <?= GUIDELINE_BODY_MIN ?>,  BODY_MAX  = <?= GUIDELINE_BODY_MAX ?>;

  let lastFocus = null;



  /* ------------------------------------------------------------

     Examples & hints per topic (matched by topic name)

  ------------------------------------------------------------ */

  const PROFILES = [

    {

      match: ['wedding', 'marriage', 'matrimony'],

      titleHint: 'e.g. Submit all wedding documents at least 30 days before the date',

      example: {

        title: 'Required documents for a church wedding',

        body:

`Please prepare and submit the following to the parish office at least 30 days before the wedding date:



\- Baptismal certificate (marked "for marriage purposes")

\- Confirmation certificate (marked "for marriage purposes")

\- PSA birth certificate of both partners

\- CENOMAR (Certificate of No Marriage) from the PSA

\- Marriage license from the Local Civil Registrar

\- Certificate of attendance at the Pre-Cana seminar



Couples must also attend a canonical interview with the priest. Incomplete documents may delay the wedding schedule.`

      }

    },

    {

      match: ['baptism', 'baptis', 'binyag'],

      titleHint: 'e.g. Requirements for infant baptism',

      example: {

        title: 'Requirements for infant baptism',

        body:

`To schedule a baptism, please bring the following to the parish office:



\- PSA birth certificate of the child

\- Valid IDs of the parents

\- Names of at least one godfather and one godmother (practicing Catholics, at least 16 years old)



Parents and godparents are required to attend the baptismal seminar before the ceremony.`

      }

    },

    {

      match: ['funeral', 'burial', 'death', 'requiem'],

      titleHint: 'e.g. How to request a funeral Mass',

      example: {

        title: 'Requesting a funeral Mass or blessing',

        body:

`Please inform the parish office as early as possible so a schedule can be set.



\- Bring the death certificate or a hospital certificate

\- Choose the date and time of the Mass or blessing with the priest

\- Coordinate music, readings, and flowers with the parish staff



Offerings are voluntary and may be discussed with the parish office.`

      }

    },

    {

      match: ['mass', 'misa', 'liturgy', 'sunday'],

      titleHint: 'e.g. Proper attire when attending Mass',

      example: {

        title: 'Proper attire when attending Mass',

        body:

`Out of respect for the Eucharist, we ask everyone to dress modestly when coming to church.



\- Avoid sleeveless tops, very short shorts, and skirts

\- Please keep phones on silent during Mass

\- Arrive a few minutes early so you can settle in before the celebration begins`

      }

    },

    {

      match: ['confession', 'reconcil', 'penance'],

      titleHint: 'e.g. Confession schedule and reminders',

      example: {

        title: 'Confession schedule and reminders',

        body:

`Confessions are heard on the days and times posted by the parish office.



\- Come with an examination of conscience

\- Please be patient and keep the line orderly

\- For special cases, you may ask the parish office to schedule a private appointment`

      }

    },

    {

      match: ['confirmation', 'communion'],

      titleHint: 'e.g. Requirements for First Communion',

      example: {

        title: 'Requirements for First Communion',

        body:

`Please register your child at the parish office and bring the following:



\- Photocopy of the child’s baptismal certificate

\- Registration fee, if any

\- Attendance at all catechism classes



Parents are encouraged to attend the orientation before the ceremony.`

      }

    }

  ];



  const GENERIC = {

    titleHint: 'e.g. A short sentence that sums up the rule',

    example: {

      title: 'Please arrive early for any parish activity',

      body:

`To keep our schedules on time, we ask everyone to follow these reminders:



\- Arrive at least 15 minutes before the start

\- Bring any documents the parish office asked for

\- Check the parish bulletin for schedule changes`

    }

  };



  function profileFor(catKey) {

    const label = String(categoryLabels[catKey] || catKey || '').toLowerCase();

    const key   = String(catKey || '').toLowerCase();

    for (const p of PROFILES) {

      if (p.match.some(m => label.includes(m) || key.includes(m))) return p;

    }

    return GENERIC;

  }

  function syncCustomTopic() {
    const isCustom = f('gCategory').value === '__custom__';
    const wrap = f('gCustomTopicWrap');
    const input = f('gCustomTopic');

    wrap.hidden = !isCustom;
    input.required = isCustom;

    if (!isCustom) input.setCustomValidity('');
  }



  /* ------------------------------------------------------------

     Helpers: counters, hint, preview

  ------------------------------------------------------------ */

  function updateCounts() {

    // Title: minimum 50, maximum 150 characters

    const tLen = f('gTitle').value.trim().length;

    const tCounter = f('gTitleCount');



    if (tLen < TITLE_MIN) {

      const need = TITLE_MIN - tLen;

      tCounter.textContent = tLen + ' / ' + TITLE_MAX + ' · ' + need + ' more needed';

      tCounter.style.color = '#A6534B';

      f('gTitle').setCustomValidity('Please write at least ' + TITLE_MIN + ' characters (' + need + ' more needed).');

    } else {

      tCounter.textContent = tLen + ' / ' + TITLE_MAX;

      tCounter.style.color = '';

      f('gTitle').setCustomValidity('');

    }



    // Body: minimum 1,000, maximum 5,000 characters

    const bLen = f('gBody').value.trim().length;

    const bCounter = f('gBodyCount');



    if (bLen < BODY_MIN) {

      const need = BODY_MIN - bLen;

      bCounter.textContent = bLen.toLocaleString() + ' / ' + BODY_MAX.toLocaleString() +

                             ' · ' + need.toLocaleString() + ' more needed';

      bCounter.style.color = '#A6534B';

      f('gBody').setCustomValidity('Please write at least ' + BODY_MIN.toLocaleString() + ' characters (' + need.toLocaleString() + ' more needed).');

    } else {

      bCounter.textContent = bLen.toLocaleString() + ' / ' + BODY_MAX.toLocaleString();

      bCounter.style.color = '';

      f('gBody').setCustomValidity('');

    }

  }



  function updateHint() {
    syncCustomTopic();
    f('gTitle').placeholder = profileFor(f('gCategory').value).titleHint;
  }



  function appendFormattedText(parent, value) {

    const source = String(value || '');

    const pattern = /(\*\*[^*\n]+\*\*|\*[^*\n]+\*)/g;

    let lastIndex = 0;

    let match;



    while ((match = pattern.exec(source)) !== null) {

      if (match.index > lastIndex) {

        parent.appendChild(document.createTextNode(source.slice(lastIndex, match.index)));

      }



      const token = match[0];



      if (token.startsWith('**') && token.endsWith('**')) {

        const strong = document.createElement('strong');

        strong.textContent = token.slice(2, -2);

        parent.appendChild(strong);

      } else {

        const em = document.createElement('em');

        em.textContent = token.slice(1, -1);

        parent.appendChild(em);

      }



      lastIndex = pattern.lastIndex;

    }



    if (lastIndex < source.length) {

      parent.appendChild(document.createTextNode(source.slice(lastIndex)));

    }

  }



  function renderPreview() {

    const box   = f('gPreview');

    const title = f('gTitle').value.trim();

    const body  = f('gBody').value.trim();

    box.textContent = '';



    if (!title && !body) {

      const empty = document.createElement('span');

      empty.className = 'g-empty';

      empty.textContent = 'Start typing and a preview will appear here.';

      box.appendChild(empty);

      return;

    }



    if (title) {

      const h = document.createElement('h4');

      h.textContent = title;

      box.appendChild(h);

    }



    let list = null;

    let para = null;



    body.split(/\r?\n/).forEach(line => {

      const t = line.trim();



      if (t === '') {

        list = null;

        para = null;

        return;

      }



      if (/^[-•]\s+/.test(t)) {

        if (!list) {

          list = document.createElement('ul');

          box.appendChild(list);

        }



        para = null;

        const li = document.createElement('li');

        appendFormattedText(li, t.replace(/^[-•]\s+/, ''));

        list.appendChild(li);

        return;

      }



      list = null;



      if (!para) {

        para = document.createElement('p');

        box.appendChild(para);

      } else {

        para.appendChild(document.createElement('br'));

      }



      appendFormattedText(para, t);

    });

  }



  function refreshAll() {

    updateCounts();

    updateHint();

    renderPreview();

  }



  function setStatus(value) {

    f('gStatusDraft').checked     = value !== 'published';

    f('gStatusPublished').checked = value === 'published';

  }



  /* ------------------------------------------------------------

     Modal open / close

  ------------------------------------------------------------ */

  function open(m, trigger) {

    lastFocus = trigger || document.activeElement;

    m.hidden = false;

    document.body.classList.add('g-modal-open');

    requestAnimationFrame(() => {

      const first = m.querySelector('select, input[type="text"], button');

      if (first) first.focus();

    });

  }



  function close(m) {

    m.hidden = true;

    if (modal.hidden && delModal.hidden) document.body.classList.remove('g-modal-open');

    if (lastFocus && lastFocus.focus) lastFocus.focus();

  }



  /* ------------------------------------------------------------

     Events

  ------------------------------------------------------------ */

  document.querySelectorAll('[data-g-new]').forEach(b => b.addEventListener('click', () => {

    f('gHeading').textContent = 'Add a guideline';

    f('gSaveBtn').textContent = 'Save guideline';

    f('gAction').value = 'create';

    f('gId').value = '0';

    f('gTitle').value = '';

    f('gCategory').value = defaultCat;
    f('gCustomTopic').value = '';

    setStatus('draft');

    f('gOrder').value = '0';

    f('gBody').value = '';

    refreshAll();

    open(modal, b);

  }));



  document.querySelectorAll('[data-g-edit]').forEach(b => b.addEventListener('click', () => {

    let r;

    try { r = JSON.parse(b.dataset.record); } catch (e) { return; }

    f('gHeading').textContent = 'Edit guideline';

    f('gSaveBtn').textContent = 'Save changes';

    f('gAction').value = 'update';

    f('gId').value = r.id;

    f('gTitle').value = r.title || '';

    f('gCategory').value = r.category;
    f('gCustomTopic').value = '';

    setStatus(r.status);

    f('gOrder').value = r.order;

    f('gBody').value = r.body || '';

    refreshAll();

    open(modal, b);

  }));



  document.querySelectorAll('[data-g-delete]').forEach(b => b.addEventListener('click', () => {

    f('gDelId').value = b.dataset.id;

    f('gDelTitle').textContent = b.dataset.title;

    open(delModal, b);

  }));



  f('gExampleBtn').addEventListener('click', () => {

    const hasText = f('gTitle').value.trim() !== '' || f('gBody').value.trim() !== '';

    if (hasText && !confirm('Replace what you have typed with an example?')) return;

    const ex = profileFor(f('gCategory').value).example;

    f('gTitle').value = ex.title;

    f('gBody').value  = ex.body;

    refreshAll();

  });



  function wrapBodySelection(marker) {

    const textarea = f('gBody');

    const start = textarea.selectionStart;

    const end = textarea.selectionEnd;

    const value = textarea.value;

    const selected = value.slice(start, end);



    if (!selected) {

      textarea.focus();

      return;

    }



    textarea.value =

      value.slice(0, start) +

      marker + selected + marker +

      value.slice(end);



    textarea.focus();

    textarea.setSelectionRange(

      start + marker.length,

      end + marker.length

    );



    updateCounts();

    renderPreview();

  }



  f('gBoldBtn').addEventListener('click', () => wrapBodySelection('**'));

  f('gItalicBtn').addEventListener('click', () => wrapBodySelection('*'));



  f('gCategory').addEventListener('change', () => {
    updateHint();
    if (f('gCategory').value === '__custom__') {
      setTimeout(() => f('gCustomTopic').focus(), 0);
    }
  });
  f('gCustomTopic').addEventListener('input', () => {
    if (f('gCategory').value === '__custom__') {
      f('gCustomTopic').setCustomValidity(f('gCustomTopic').value.trim() ? '' : 'Please enter a custom topic name.');
    }
  });

  f('gTitle').addEventListener('input', () => { updateCounts(); renderPreview(); });

  f('gBody').addEventListener('input',  () => { updateCounts(); renderPreview(); });



  document.querySelectorAll('[data-g-close]').forEach(b => b.addEventListener('click', () => close(b.closest('.g-modal'))));

  [modal, delModal].forEach(m => m.addEventListener('click', e => { if (e.target === m) close(m); }));

  document.addEventListener('keydown', e => {

    if (e.key !== 'Escape') return;

    if (!delModal.hidden) close(delModal); else if (!modal.hidden) close(modal);

  });

})();

</script>

</body>

</html>
