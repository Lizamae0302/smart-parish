<?php

declare(strict_types=1);



require '../config/db.php';

require '../config/auth.php';

require_once '../config/guidelines.php';



require_role('parishioner', 'login.php');



date_default_timezone_set('Asia/Manila');



$u = current_user();



guideline_setup($pdo);



/*

\|--------------------------------------------------------------------------

\| DEFAULT CATEGORIES

\|--------------------------------------------------------------------------

*/



$defaultCategories = guideline_categories();



/*

\|--------------------------------------------------------------------------

\| GET ALL PUBLISHED CATEGORIES

\|--------------------------------------------------------------------------

|

\| Custom categories created by Admin are included here automatically.

|

*/



$publishedCategoryRows = $pdo->query(

    "SELECT DISTINCT category

     FROM guidelines

     WHERE status = 'published'

       AND category IS NOT NULL

       AND TRIM(category) <> ''

     ORDER BY category ASC"

)->fetchAll(PDO::FETCH_COLUMN);





/*

\|--------------------------------------------------------------------------

\| BUILD COMPLETE CATEGORY LIST

\|--------------------------------------------------------------------------

*/



$categories = $defaultCategories;



foreach ($publishedCategoryRows as $categoryKey) {



    $categoryKey = trim((string)$categoryKey);



    if ($categoryKey === '') {

        continue;

    }



    if (!isset($categories[$categoryKey])) {



        $categoryLabel = str_replace(

            ['-', '_'],

            ' ',

            $categoryKey

        );



        $categoryLabel = mb_convert_case(

            $categoryLabel,

            MB_CASE_TITLE,

            'UTF-8'

        );



        $categories[$categoryKey] = $categoryLabel;

    }

}





/*

\|--------------------------------------------------------------------------

\| CURRENT CATEGORY FILTER

\|--------------------------------------------------------------------------

*/



$cat = trim((string)($_GET['cat'] ?? ''));



if ($cat !== '' && !isset($categories[$cat])) {

    $cat = '';

}





/*

\|--------------------------------------------------------------------------

\| LOAD PUBLISHED GUIDELINES

\|--------------------------------------------------------------------------

*/



if ($cat !== '') {



    $stmt = $pdo->prepare(

        "SELECT *

         FROM guidelines

         WHERE status = 'published'

           AND category = ?

         ORDER BY sort_order ASC, title ASC"

    );



    $stmt->execute([$cat]);



} else {



    $stmt = $pdo->query(

        "SELECT *

         FROM guidelines

         WHERE status = 'published'

         ORDER BY sort_order ASC, title ASC"

    );

}





/*

\|--------------------------------------------------------------------------

\| GROUP GUIDELINES BY CATEGORY

\|--------------------------------------------------------------------------

*/



$grouped = [];



foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {



    $category = trim(

        (string)($row['category'] ?? '')

    );



    if ($category === '') {

        continue;

    }



    $grouped[$category][] = $row;

}





/*

\|--------------------------------------------------------------------------

\| AVAILABLE CATEGORIES

\|--------------------------------------------------------------------------

|

\| Only categories containing published guidelines appear in the filter.

|

*/



$available = [];



foreach ($publishedCategoryRows as $categoryKey) {



    $categoryKey = trim((string)$categoryKey);



    if ($categoryKey !== '') {

        $available[$categoryKey] = true;

    }

}





/*

\|--------------------------------------------------------------------------

\| PAGE HEADER

\|--------------------------------------------------------------------------

*/



$pageTitle = 'Guidelines & rules.';

$eyebrow   = 'Guidelines';



$pageVerse = [

    'text' => 'Let all things be done decently and in order.',

    'ref'  => '1 Corinthians 14:40'

];



?>

<!doctype html>



<html lang="en">



<head>



<meta charset="utf-8">



<meta

    name="viewport"

    content="width=device-width, initial-scale=1"

>



<title>Guidelines &amp; Rules</title>



<link

    rel="stylesheet"

    href="../assets/css/style.css?v=20261018-guidelines-organized"

>



<style>
:root{--g-ivory:#FFF9ED;--g-white:#FFFEFA;--g-cream:#F6E8C8;--g-gold:#D4AF37;--g-soft:#E7CF82;--g-brown:#5A4030;--g-dark:#3B2A1F;--g-muted:#756B61;--g-border:rgba(212,175,55,.30);--g-shadow:0 14px 36px rgba(59,42,31,.07)}
.guidelines-page{background:var(--g-ivory);color:var(--g-dark)}
.guidelines-content{width:min(1180px,100%);margin:0 auto;padding:4px 0 48px}
.guideline-topic-box{position:sticky;top:12px;z-index:20;margin-bottom:26px;padding:16px 18px;border:1px solid var(--g-border);border-radius:18px;background:rgba(255,254,250,.96);box-shadow:0 8px 26px rgba(59,42,31,.06);backdrop-filter:blur(10px)}
.guideline-topic-label{display:flex;align-items:center;gap:8px;margin-bottom:11px;color:var(--g-dark);font-size:.75rem;font-weight:850;letter-spacing:.08em;text-transform:uppercase}.guideline-topic-label:before{content:"☰";color:var(--g-gold)}
.g-chips{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.g-chip{display:inline-flex;align-items:center;justify-content:center;min-height:38px;padding:8px 15px;border:1px solid rgba(212,175,55,.42);border-radius:999px;background:#fff;color:var(--g-brown);font-size:.82rem;font-weight:750;line-height:1;text-decoration:none;white-space:nowrap;transition:.18s ease}.g-chip:hover{background:var(--g-cream);border-color:var(--g-gold);transform:translateY(-1px)}.g-chip.active{border-color:var(--g-dark);background:var(--g-dark);color:#fff;box-shadow:0 5px 14px rgba(59,42,31,.12)}
.guidelines-sections{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;align-items:start}.g-section{overflow:hidden;margin:0;border:1px solid var(--g-border);border-radius:20px;background:var(--g-white);box-shadow:0 9px 28px rgba(59,42,31,.055)}
.g-section-header{display:flex;align-items:center;justify-content:space-between;gap:18px;padding:20px 22px 17px;border-bottom:1px solid rgba(212,175,55,.20);background:linear-gradient(180deg,#FFFEFA 0%,#FFF9ED 100%)}.g-section-heading{min-width:0}.g-section-eyebrow{display:block;margin-bottom:5px;color:#9A7730;font-size:.67rem;font-weight:850;letter-spacing:.11em;text-transform:uppercase}.g-section h2{margin:0;color:var(--g-dark);font-family:Georgia,"Times New Roman",serif;font-size:clamp(1.22rem,2vw,1.55rem);line-height:1.2;overflow-wrap:anywhere}.g-section-count{flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;min-width:34px;height:30px;padding:0 10px;border-radius:999px;background:var(--g-cream);color:var(--g-brown);font-size:.75rem;font-weight:850}
.g-list{padding:8px 18px 16px}.g-item{margin:0;border-bottom:1px solid rgba(212,175,55,.20)}.g-item:last-child{border-bottom:0}.g-item summary{display:flex;align-items:center;justify-content:space-between;gap:16px;min-height:60px;padding:14px 7px;cursor:pointer;list-style:none;color:var(--g-dark);font-size:.93rem;font-weight:750;line-height:1.45;user-select:none}.g-item summary::-webkit-details-marker{display:none}.g-item summary::marker{content:""}.g-item summary:after{content:"+";flex:0 0 31px;display:inline-flex;align-items:center;justify-content:center;width:31px;height:31px;border:1px solid rgba(212,175,55,.42);border-radius:50%;background:var(--g-ivory);color:#8C6B36;font:500 1.08rem/1 Arial,sans-serif}.g-item[open] summary{color:var(--g-brown)}.g-item[open] summary:after{content:"−";border-color:var(--g-brown);background:var(--g-brown);color:#fff}.g-item[open]{background:linear-gradient(180deg,rgba(255,249,237,.35),transparent)}
.g-body{margin:0 0 12px;padding:2px 48px 18px 7px;color:#4D433B;font-size:.9rem;line-height:1.75;overflow-wrap:anywhere}.g-body p{margin:0 0 11px}.g-body p:last-child{margin-bottom:0}.g-body ul,.g-body ol{margin:5px 0 12px;padding-left:21px}.g-body li{margin-bottom:6px}.g-body strong,.g-body b{color:var(--g-dark)}
.g-empty{grid-column:1/-1;margin-top:8px;padding:54px 24px;text-align:center;border:1px dashed rgba(212,175,55,.60);border-radius:20px;background:var(--g-white);color:var(--g-muted)}.g-empty-icon{display:flex;align-items:center;justify-content:center;width:52px;height:52px;margin:0 auto 14px;border-radius:50%;background:var(--g-ivory);color:var(--g-gold);font-size:1.15rem}.g-empty strong{display:block;margin-bottom:5px;color:var(--g-dark);font-family:Georgia,"Times New Roman",serif;font-size:1.12rem}
@media(max-width:980px){.guidelines-sections{grid-template-columns:1fr}.guideline-topic-box{position:relative;top:auto}}
@media(max-width:760px){.guidelines-content{padding-bottom:26px}.guideline-topic-box{margin-bottom:18px;padding:14px;border-radius:15px}.g-chips{flex-wrap:nowrap;overflow-x:auto;overflow-y:hidden;padding-bottom:5px;scrollbar-width:thin;-webkit-overflow-scrolling:touch}.g-chip{flex:0 0 auto;min-height:35px;padding:7px 12px;font-size:.77rem}.g-section{border-radius:17px}.g-section-header{padding:17px 16px 14px}.g-list{padding:5px 14px 12px}.g-item summary{min-height:56px;padding:13px 3px;font-size:.89rem}.g-body{padding:2px 37px 16px 3px;font-size:.87rem;line-height:1.7}}
@media(max-width:430px){.g-section-header{gap:10px}.g-section-count{min-width:30px;height:27px;padding:0 8px;font-size:.69rem}.g-item summary{gap:12px}}
</style>



</head>





<body class="guidelines-page">



<div class="shell">





    <?php include 'includes/sidebar.php'; ?>





    <main class="main">





        <?php include 'includes/header.php'; ?>





        <div class="guidelines-content">





            <!-- =================================================

                 INTRODUCTION

                 ================================================= -->











            <!-- =================================================

                 BROWSE BY TOPIC

                 ================================================= -->



            <?php if ($available): ?>



                <nav

                    class="guideline-topic-box"

                    aria-label="Guideline topics"

                >



                    <div class="guideline-topic-label">

                        Browse by topic

                    </div>





                    <div class="g-chips">





                        <a

                            class="g-chip <?= $cat === '' ? 'active' : '' ?>"

                            href="guidelines.php"

                        >

                            All

                        </a>





                        <?php foreach ($categories as $key => $label): ?>





                            <?php



                            if (!isset($available[$key])) {

                                continue;

                            }



                            ?>





                            <a

                                class="g-chip <?= $cat === $key ? 'active' : '' ?>"

                                href="guidelines.php?cat=<?= urlencode($key) ?>"

                            >

                                <?= e($label) ?>

                            </a>





                        <?php endforeach; ?>





                    </div>



                </nav>



            <?php endif; ?>

            <div class="guidelines-sections">







            <!-- =================================================

                 EMPTY STATE

                 ================================================= -->



            <?php if (!$grouped): ?>



                <div class="g-empty">



                    <div

                        class="g-empty-icon"

                        aria-hidden="true"

                    >

                        ✦

                    </div>



                    \<strong>

                        No guidelines available

                    </strong>



                    <span>

                        No guidelines have been published

                        for this topic yet. Please check

                        back soon.

                    </span>



                </div>



            <?php endif; ?>







            <!-- =================================================

                 GUIDELINE SECTIONS

                 ================================================= -->



            <?php foreach ($categories as $key => $label): ?>





                <?php



                if (empty($grouped[$key])) {

                    continue;

                }



                $guidelineCount = count($grouped[$key]);



                ?>





                <section

                    class="g-section"

                    id="<?= e($key) ?>"

                >





                    <!-- CATEGORY HEADER -->



                    <header class="g-section-header">





                        <div class="g-section-heading">



                            <span class="g-section-eyebrow">

                                Parish information

                            </span>



                            <h2>

                                <?= e($label) ?>

                            </h2>



                        </div>





                        <span

                            class="g-section-count"

                            title="<?= $guidelineCount ?> guideline<?= $guidelineCount === 1 ? '' : 's' ?>"

                        >

                            <?= $guidelineCount ?>

                        </span>





                    </header>







                    <!-- GUIDELINES -->



                    <div class="g-list">





                        <?php foreach ($grouped[$key] as $g): ?>





                            <details

                                class="g-item"

                                <?= $cat !== '' ? 'open' : '' ?>

                            >





                                <summary>



                                    <?= e(

                                        (string)($g['title'] ?? '')

                                    ) ?>



                                </summary>





                                <div class="g-body">



                                    <?= guideline_render(

                                        (string)($g['body'] ?? '')

                                    ) ?>



                                </div>





                            </details>





                        <?php endforeach; ?>





                    </div>





                </section>





            <?php endforeach; ?>
            </div>





        </div>





    </main>





</div>





<script src="../assets/js/script.js"></script>





</body>



</html>
