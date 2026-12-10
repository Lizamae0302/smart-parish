<?php



require '../config/db.php';

require '../config/auth.php';



require_role('admin', 'login.php');



$u = current_user();





/*

|--------------------------------------------------------------------------

| ANNOUNCEMENT IMAGE UPLOAD

|--------------------------------------------------------------------------

*/



function upload_announcement_image(array $file): string

{

    if (

        !isset($file['error']) ||

        $file['error'] === UPLOAD_ERR_NO_FILE

    ) {

        return '';

    }



    if ($file['error'] !== UPLOAD_ERR_OK) {

        throw new Exception('There was a problem uploading the image.');

    }



    /*

    |--------------------------------------------------------------------------

    | MAXIMUM FILE SIZE: 5 MB

    |--------------------------------------------------------------------------

    */



    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {

        throw new Exception('The announcement image must not exceed 5 MB.');

    }





    /*

    |--------------------------------------------------------------------------

    | VALIDATE IMAGE TYPE

    |--------------------------------------------------------------------------

    */



    $finfo = new finfo(FILEINFO_MIME_TYPE);



    $mime = $finfo->file(

        $file['tmp_name']

    );



    $allowed = [



        'image/jpeg' => 'jpg',



        'image/png' => 'png',



        'image/webp' => 'webp'



    ];



    if (!isset($allowed[$mime])) {



        throw new Exception(

            'Only JPG, JPEG, PNG, and WEBP images are allowed.'

        );



    }





    /*

    |--------------------------------------------------------------------------

    | CREATE UPLOAD DIRECTORY

    |--------------------------------------------------------------------------

    */



    $uploadDirectory =

        dirname(__DIR__) .

        '/uploads/announcements/';





    if (!is_dir($uploadDirectory)) {



        if (

            !mkdir(

                $uploadDirectory,

                0775,

                true

            ) &&

            !is_dir($uploadDirectory)

        ) {



            throw new Exception(

                'Unable to create the announcement upload folder.'

            );



        }



    }





    /*

    |--------------------------------------------------------------------------

    | CREATE UNIQUE FILE NAME

    |--------------------------------------------------------------------------

    */



    $filename =

        'announcement-' .

        date('Ymd-His') .

        '-' .

        bin2hex(random_bytes(5)) .

        '.' .

        $allowed[$mime];





    $target =

        $uploadDirectory .

        $filename;





    /*

    |--------------------------------------------------------------------------

    | MOVE FILE

    |--------------------------------------------------------------------------

    */



    if (

        !move_uploaded_file(

            $file['tmp_name'],

            $target

        )

    ) {



        throw new Exception(

            'Unable to save the announcement image.'

        );



    }





    /*

    |--------------------------------------------------------------------------

    | PATH SAVED IN DATABASE

    |--------------------------------------------------------------------------

    */



    return

        'uploads/announcements/' .

        $filename;

}





/*

|--------------------------------------------------------------------------

| DELETE ANNOUNCEMENT IMAGE

|--------------------------------------------------------------------------

*/



function delete_announcement_image(?string $path): void

{

    if (!$path) {

        return;

    }



    $path = str_replace(

        '\\\\',

        '/',

        trim($path)

    );





    /*

    |--------------------------------------------------------------------------

    | SECURITY CHECK

    |--------------------------------------------------------------------------

    */



    if (

        strpos(

            $path,

            'uploads/announcements/'

        ) !== 0

    ) {



        return;



    }





    $fullPath =

        dirname(__DIR__) .

        '/' .

        $path;





    if (is_file($fullPath)) {



        @unlink($fullPath);



    }

}





/*

|--------------------------------------------------------------------------

| POST ACTIONS

|--------------------------------------------------------------------------

*/



if ($_SERVER['REQUEST_METHOD'] === 'POST') {



    verify_csrf();





    $action =

        $_POST['action'] ?? '';





    $id =

        (int)(

            $_POST['id'] ?? 0

        );





    /*

    |--------------------------------------------------------------------------

    | SAVE / UPDATE ANNOUNCEMENT

    |--------------------------------------------------------------------------

    */



    if ($action === 'save') {



        $title =

            trim(

                $_POST['title'] ?? ''

            );





        $content =

            trim(

                $_POST['content'] ?? ''

            );





        if (

            $title === '' ||

            $content === ''

        ) {



            flash(

                'error',

                'Title and content are required.'

            );



        } else {



            try {



                /*

                |--------------------------------------------------------------------------

                | EDIT EXISTING ANNOUNCEMENT

                |--------------------------------------------------------------------------

                */



                if ($id) {



                    /*

                    | Get current announcement

                    */



                    $oldStmt =

                        $pdo->prepare(

                            'SELECT * FROM announcements WHERE id=? LIMIT 1'

                        );





                    $oldStmt->execute([

                        $id

                    ]);





                    $oldAnnouncement =

                        $oldStmt->fetch();





                    if (!$oldAnnouncement) {



                        throw new Exception(

                            'Announcement not found.'

                        );



                    }





                    $imagePath =

                        $oldAnnouncement['image'] ?? '';





                    /*

                    |--------------------------------------------------------------------------

                    | REMOVE CURRENT IMAGE

                    |--------------------------------------------------------------------------

                    */



                    $removeImage =

                        isset(

                            $_POST['remove_image']

                        );





                    if (

                        $removeImage &&

                        $imagePath

                    ) {



                        delete_announcement_image(

                            $imagePath

                        );



                        $imagePath = '';



                    }





                    /*

                    |--------------------------------------------------------------------------

                    | UPLOAD NEW IMAGE

                    |--------------------------------------------------------------------------

                    */



                    if (

                        isset(

                            $_FILES['image']

                        ) &&

                        $_FILES['image']['error']

                            !== UPLOAD_ERR_NO_FILE

                    ) {



                        $newImage =

                            upload_announcement_image(

                                $_FILES['image']

                            );





                        /*

                        | Delete old image only after

                        | new image uploaded successfully.

                        */



                        if (

                            $imagePath &&

                            $imagePath !== $newImage

                        ) {



                            delete_announcement_image(

                                $imagePath

                            );



                        }





                        $imagePath =

                            $newImage;



                    }





                    /*

                    |--------------------------------------------------------------------------

                    | UPDATE DATABASE

                    |--------------------------------------------------------------------------

                    */



                    $stmt =

                        $pdo->prepare(

                            'UPDATE announcements

                             SET title=?,

                                 content=?,

                                 image=?

                             WHERE id=?'

                        );





                    $stmt->execute([



                        $title,



                        $content,



                        $imagePath !== ''

                            ? $imagePath

                            : null,



                        $id



                    ]);





                    log_activity(

                        $pdo,

                        $u['id'],

                        'Updated announcement',

                        $title

                    );





                    flash(

                        'success',

                        'Announcement updated.'

                    );



                }





                /*

                |--------------------------------------------------------------------------

                | NEW ANNOUNCEMENT

                |--------------------------------------------------------------------------

                */



                else {



                    $imagePath = '';





                    /*

                    | Image is optional

                    */



                    if (

                        isset(

                            $_FILES['image']

                        ) &&

                        $_FILES['image']['error']

                            !== UPLOAD_ERR_NO_FILE

                    ) {



                        $imagePath =

                            upload_announcement_image(

                                $_FILES['image']

                            );



                    }





                    /*

                    |--------------------------------------------------------------------------

                    | INSERT

                    |--------------------------------------------------------------------------

                    */



                    $stmt =

                        $pdo->prepare(

                            'INSERT INTO announcements

                            (

                                title,

                                content,

                                image,

                                published_by

                            )

                            VALUES

                            (

                                ?,

                                ?,

                                ?,

                                ?

                            )'

                        );





                    $stmt->execute([



                        $title,



                        $content,



                        $imagePath !== ''

                            ? $imagePath

                            : null,



                        $u['id']



                    ]);





                    log_activity(

                        $pdo,

                        $u['id'],

                        'Published announcement',

                        $title

                    );





                    flash(

                        'success',

                        'Announcement published.'

                    );



                }



            }



            catch (Throwable $e) {



                flash(

                    'error',

                    $e->getMessage()

                );



            }



        }



    }





    /*

    |--------------------------------------------------------------------------

    | DELETE ANNOUNCEMENT

    |--------------------------------------------------------------------------

    */



    
    /*
    |--------------------------------------------------------------------------
    | PIN / UNPIN ANNOUNCEMENT
    |--------------------------------------------------------------------------
    */
    if (($action === 'pin' || $action === 'unpin') && $id) {
        try {
            $isPinned = $action === 'pin' ? 1 : 0;

            $stmt = $pdo->prepare(
                'UPDATE announcements SET is_pinned=? WHERE id=?'
            );
            $stmt->execute([$isPinned, $id]);

            $titleStmt = $pdo->prepare(
                'SELECT title FROM announcements WHERE id=? LIMIT 1'
            );
            $titleStmt->execute([$id]);
            $announcementTitle = (string)($titleStmt->fetchColumn() ?: 'Announcement');

            log_activity(
                $pdo,
                $u['id'],
                $isPinned ? 'Pinned announcement' : 'Unpinned announcement',
                $announcementTitle
            );

            flash(
                'success',
                $isPinned
                    ? 'Announcement pinned to the top.'
                    : 'Announcement unpinned.'
            );
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
    }


if (

        $action === 'delete' &&

        $id

    ) {



        $s =

            $pdo->prepare(

                'SELECT title,image

                 FROM announcements

                 WHERE id=?'

            );





        $s->execute([

            $id

        ]);





        $announcement =

            $s->fetch();





        if ($announcement) {



            /*

            | Delete uploaded image

            */



            if (

                !empty(

                    $announcement['image']

                )

            ) {



                delete_announcement_image(

                    $announcement['image']

                );



            }





            /*

            | Delete database record

            */



            $pdo->prepare(

                'DELETE FROM announcements

                 WHERE id=?'

            )->execute([

                $id

            ]);





            log_activity(

                $pdo,

                $u['id'],

                'Deleted announcement',

                (string)$announcement['title']

            );





            flash(

                'success',

                'Announcement deleted.'

            );



        }



    }





    redirect(

        'announcements.php'

    );

}





/*

|--------------------------------------------------------------------------

| EDIT ANNOUNCEMENT

|--------------------------------------------------------------------------

*/



$edit = null;





if (

    isset(

        $_GET['edit']

    )

) {



    $s =

        $pdo->prepare(

            'SELECT *

             FROM announcements

             WHERE id=?'

        );





    $s->execute([

        (int)$_GET['edit']

    ]);





    $edit =

        $s->fetch();



}





/*

|--------------------------------------------------------------------------

| GET ANNOUNCEMENTS

|--------------------------------------------------------------------------

*/



$rows =

    $pdo->query(

        'SELECT

            a.*,

            u.full_name author



         FROM announcements a



         LEFT JOIN users u

            ON u.id=a.published_by



         ORDER BY

            a.is_pinned DESC,
            a.published_at DESC'

    )->fetchAll();



?>

<!doctype html>



<html lang="en">



<head>



<meta charset="utf-8">



<meta

    name="viewport"

    content="width=device-width,initial-scale=1"

>



<title>

    Announcements

</title>





<link

    rel="stylesheet"

    href="../assets/css/style.css?v=announcements-image-20261014"

>





<style>



/* ============================================================

   BIBLE VERSE

   ============================================================ */



.admin-dashboard-mobile

.topbar

.dashboard-heading {



    position: relative;



    flex: 1 1 auto;



    min-width: 0;



}





.admin-dashboard-mobile

.dashboard-heading h1 {



    margin-bottom: 10px;



}





.admin-dashboard-mobile

.dashboard-bible-verse {



    position: absolute;



    top: 100%;



    left: 0;



    display: flex;



    align-items: center;



    flex-wrap: wrap;



    gap: 5px 7px;



    width: max-content;



    max-width: min(

        650px,

        100%

    );



    margin: 0;



    padding: 0;



    background: transparent;



    border: 0;



    box-shadow: none;



    line-height: 1.5;



    z-index: 1;



}





.admin-dashboard-mobile

.verse-ornament {



    color: #c49a4a;



    font-size: 14px;



    flex-shrink: 0;



}





.admin-dashboard-mobile

.verse-quote {



    color: #756b61;



    font-family:

        Georgia,

        "Times New Roman",

        serif;



    font-size: 14px;



    font-style: italic;



    line-height: 1.5;



}





.admin-dashboard-mobile

.verse-reference {



    color: #8c6b36;



    font-size: 14px;



    font-weight: 600;



    white-space: nowrap;



}





.admin-dashboard-mobile

.topbar > div:last-child {



    flex-shrink: 0;



}





/* ============================================================

   ANNOUNCEMENT FORM

   ============================================================ */



.announcement-form-card {



    overflow: hidden;



}





.announcement-upload {



    display: block;



    padding: 18px;



    border:

        2px dashed

        #E7CF82;



    border-radius: 16px;



    background: #FFF9ED;



    cursor: pointer;



    transition:

        border-color .2s ease,

        *background* .2s ease,

        transform .2s ease;



}





.announcement-upload:hover {



    border-color: #D4AF37;



    background: #FFF7DF;



}





.announcement-upload-title {



    display: block;



    margin-bottom: 5px;



    color: #3B2A1F;



    font-weight: 700;



}





.announcement-upload-help {



    display: block;



    margin-bottom: 12px;



    color: #756b61;



    font-size: 13px;



    line-height: 1.5;



}





.announcement-upload input {



    display: block;



    width: 100%;



    max-width: 100%;



}





/* ============================================================

   IMAGE PREVIEW

   ============================================================ */



.announcement-preview {



    display: none;



    margin-top: 14px;



    padding: 10px;



    background: #FFFEFA;



    border:

        1px solid

        #E7CF82;



    border-radius: 14px;



}





.announcement-preview\.show {



    display: block;



}





.announcement-preview img {



    display: block;



    width: 100%;



    max-height: 300px;



    object-fit: contain;



    border-radius: 10px;



}





.current-image {



    margin-top: 14px;



}





.current-image-label {



    display: block;



    margin-bottom: 8px;



    color: #755719;



    font-size: 13px;



    font-weight: 700;



}





.current-image img {



    display: block;



    width: 100%;



    max-height: 280px;



    object-fit: cover;



    border-radius: 14px;



    border:

        1px solid

        #E7CF82;



}





.remove-image {



    display: flex;



    align-items: center;



    gap: 8px;



    margin-top: 10px;



    color: #A13C34;



    font-size: 13px;



    font-weight: 600;



}





/* ============================================================

   PUBLISHED ANNOUNCEMENT

   ============================================================ */



.announcement-item {



    padding: 18px 0;



    border-bottom:

        1px solid

        var(--line);



}





.announcement-item:last-child {



    border-bottom: 0;



}





.announcement-item h3 {



    margin:

        0

        0

        5px;



}





.announcement-meta {



    margin:

        0

        0

        12px;



}





.announcement-list-image {



    margin:

        12px

        0;



    overflow: hidden;



    border-radius: 15px;



    border:

        1px solid

        #E7CF82;



    background: #FFF9ED;



}





.announcement-list-image img {



    display: block;



    width: 100%;



    max-height: 280px;



    object-fit: cover;



}





.announcement-content {



    line-height: 1.65;



}





/* ============================================================

   MOBILE

   ============================================================ */



@media (

    max-width: 600px

) {



    .admin-dashboard-mobile

    .topbar

    .dashboard-heading {



        flex-basis: 100%;



    }





    .admin-dashboard-mobile

    .dashboard-bible-verse {



        position: static;



        width: auto;



        max-width: 100%;



        margin:

            3px

            0

            0;



    }





    .admin-dashboard-mobile

    .verse-quote {



        font-size: 14px;



    }





    .admin-dashboard-mobile

    .verse-reference {



        font-size: 14px;



    }





    .announcement-upload {



        padding: 15px;



    }





    .announcement-list-image img {



        max-height: 220px;



    }



}




/* ============================================================
   PINNED ANNOUNCEMENT
   ============================================================= */
.announcement-item.pinned-announcement {
    position: relative;
    margin: 10px 0 18px;
    padding: 18px;
    border: 1px solid #D4AF37;
    border-radius: 16px;
    background: #FFF9ED;
    box-shadow: 0 10px 28px rgba(117,87,25,.10);
}
.pinned-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 10px;
    padding: 6px 10px;
    border: 1px solid #E7CF82;
    border-radius: 999px;
    background: #F6E8C8;
    color: #755719;
    font-size: 12px;
    font-weight: 700;
}
.btn.pin {
    background: #FFF9ED;
    border-color: #D4AF37;
    color: #755719;
}
.btn.pin:hover { background: #F6E8C8; }
@media (max-width:600px) {
    .announcement-item.pinned-announcement { padding: 14px; }
}


/* Announcement delete confirmation modal */
.delete-modal-backdrop {
    position: fixed;
    inset: 0;
    z-index: 9999;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(24, 20, 16, .58);
    backdrop-filter: blur(3px);
}
.delete-modal-backdrop.is-open { display: flex; }
.delete-modal {
    width: min(100%, 430px);
    padding: 26px;
    border: 1px solid #E7CF82;
    border-radius: 18px;
    background: #FFFEFA;
    box-shadow: 0 22px 70px rgba(0,0,0,.24);
    animation: deleteModalIn .18s ease-out;
}
.delete-modal-icon {
    display: grid;
    place-items: center;
    width: 48px;
    height: 48px;
    margin-bottom: 15px;
    border-radius: 50%;
    background: #FCE8E6;
    color: #A13C34;
    font-size: 23px;
}
.delete-modal h2 { margin: 0 0 8px; color: #3B2A1F; }
.delete-modal p { margin: 0; color: #756b61; line-height: 1.55; overflow-wrap: anywhere; }
.delete-modal-title { color: #3B2A1F; font-weight: 700; }
.delete-modal-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-top: 24px; }
.delete-modal-actions button { min-width: 112px; }
@keyframes deleteModalIn { from { opacity: 0; transform: translateY(8px) scale(.98); } to { opacity: 1; transform: translateY(0) scale(1); } }
@media (max-width: 480px) {
    .delete-modal { padding: 21px; }
    .delete-modal-actions { flex-direction: column-reverse; }
    .delete-modal-actions button { width: 100%; }
}

</style>



</head>





<body



    data-live-role="admin"



    data-live-page="dashboard"



    class="admin-dashboard-mobile"



>





<div class="shell">





<?php



include

    'includes/sidebar.php';



?>





<main class="main">





<!-- ============================================================

     HEADER

     ============================================================ -->



<header class="topbar">





    <div class="dashboard-heading">





        <div class="eyebrow">



            Communications



        </div>





        <h1>



            Announcements



        </h1>





        <div class="dashboard-bible-verse">





            <span

                class="verse-ornament"

                aria-hidden="true"

            >



                ✦



            </span>





            <span class="verse-quote">



                “I can do all things through Christ which strengtheneth me.”



            </span>





            <span class="verse-reference">



                — Philippians 4:13



            </span>





        </div>





    </div>





    <div

        style="

            display:flex;

            gap:10px;

            align-items:center;

            flex-wrap:wrap

        "

    >





        <a

            class="btn light"

            href="admin-dashboard.php"

        >



            ← Back to dashboard



        </a>





    </div>





</header>





<!-- ============================================================

     FLASH MESSAGES

     ============================================================ -->



<?php



if (

    $m =

    flash('success')

):



?>



<div class="notice">



    <?= e($m) ?>



</div>



<?php



endif;



?>





<?php



if (

    $m =

    flash('error')

):



?>



<div class="notice error">



    <?= e($m) ?>



</div>



<?php



endif;



?>





<!-- ============================================================

     ANNOUNCEMENTS

     ============================================================ -->



<section class="grid two">





<!-- ============================================================

     PUBLISH / EDIT FORM

     ============================================================ -->



<div class="card announcement-form-card">





<h2>



    <?= $edit

        ? 'Edit'

        : 'Publish'

    ?>



    announcement



</h2>





<form



    method="post"



    enctype="multipart/form-data"



    class="grid"



    id="announcementForm"



>





<?= csrf_field() ?>





<input

    type="hidden"

    name="action"

    value="save"

>





<input

    type="hidden"

    name="id"

    value="<?= (int)($edit['id'] ?? 0) ?>"

>





<!-- TITLE -->



<label class="field">



    Title



    <input



        name="title"



        maxlength="180"



        required



        value="<?=

            e(

                $edit['title']

                ?? ''

            )

        ?>"



    >



</label>





<!-- CONTENT -->



<label class="field">



    Content



    <textarea



        name="content"



        rows="8"



        required



    ><?=

        e(

            $edit['content']

            ?? ''

        )

    ?></textarea>



</label>





<!-- PHOTO -->



<label

    class="announcement-upload"

    for="announcementImage"

>





    <span

        class="announcement-upload-title"

    >



        Announcement Photo



        <span class="muted">



            (Optional)



        </span>



    </span>





    <span

        class="announcement-upload-help"

    >



        Upload a photo for this announcement.

        JPG, JPEG, PNG, or WEBP.

        Maximum size: 5 MB.



    </span>





    <input



        type="file"



        id="announcementImage"



        name="image"



        accept="

            .jpg,

            .jpeg,

            .png,

            .webp,

            image/jpeg,

            image/png,

            image/webp

        "



    >





</label>





<!-- NEW IMAGE PREVIEW -->



<div

    class="announcement-preview"

    id="announcementPreview"

>





    <img



        id="announcementPreviewImage"



        src=""



        alt="Announcement image preview"



    >





</div>





<!-- CURRENT IMAGE WHEN EDITING -->



<?php



if (

    $edit &&

    !empty(

        $edit['image']

    )

):



?>





<div class="current-image">





    <span class="current-image-label">



        Current announcement photo



    </span>





    <img



        src="../<?= e($edit['image']) ?>"



        alt="Current announcement image"



    >





    <label class="remove-image">





        <input



            type="checkbox"



            name="remove_image"



            value="1"



        >





        Remove current photo





    </label>





</div>





<?php



endif;



?>





<!-- ACTIONS -->



<div class="actions">





    <button

        class="btn"

        type="submit"

    >



        <?= $edit

            ? 'Save changes'

            : 'Save announcement'

        ?>



    </button>





    <?php



    if ($edit):



    ?>





    <a

        class="btn light"

        href="announcements.php"

    >



        Cancel



    </a>





    <?php



    endif;



    ?>





</div>





</form>





</div>





<!-- ============================================================

     PUBLISHED ANNOUNCEMENTS

     ============================================================ -->



<div

    class="card"

    data-live-scope

>





<h2>



    Published announcements



</h2>





<div class="live-filter-bar">





<label

    class="

        field

        live-search-field

    "

>





    Search





    <input



        class="search"



        type="search"



        data-live-search



        placeholder="

            Start typing to filter announcements...

        "



    >





</label>





<button



    type="button"



    class="btn light"



    data-live-clear



>



    Clear



</button>





<span



    class="live-filter-meta"



    data-live-count



></span>





</div>





<div data-live-list>





<div



    class="live-empty"



    data-live-empty



    hidden



>



    No announcements match your search.



</div>





<?php



if (!$rows):



?>





<p class="muted">



    No announcements yet.



</p>





<?php



endif;



?>





<?php



foreach (

    $rows

    as

    $r

):



?>





<article



    class="announcement-item<?= !empty($r['is_pinned']) ? ' pinned-announcement' : '' ?>"



    data-live-item



    data-search="<?=

        e(

            strtolower(

                $r['title']

                . ' '

                . $r['content']

                . ' '

                . (

                    $r['author']

                    ?? 'Administrator'

                )

                . ' '

                . $r['published_at']

            )

        )

    ?>"



>





<?php if (!empty($r['is_pinned'])): ?>
<div class="pinned-badge">📌 Pinned announcement</div>
<?php endif; ?>


<h3>



    <?= e($r['title']) ?>



</h3>





<p

    class="

        muted

        announcement-meta

    "

>





    <?=

        date(

            'M j, Y g:i A',

            strtotime(

                $r['published_at']

            )

        )

    ?>





    ·





    <?=

        e(

            $r['author']

            ?? 'Administrator'

        )

    ?>





</p>





<!-- ANNOUNCEMENT IMAGE -->



<?php



if (

    !empty(

        $r['image']

    )

):



?>





<div class="announcement-list-image">





    <img



        src="../<?= e($r['image']) ?>"



        alt="<?= e($r['title']) ?>"



        loading="lazy"



    >





</div>





<?php



endif;



?>





<!-- CONTENT -->



<p class="announcement-content">





<?=

    nl2br(

        e(

            mb_strimwidth(

                $r['content'],

                0,

                220,

                '…'

            )

        )

    )

?>





</p>





<!-- ACTIONS -->



<div class="actions">





<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="<?= !empty($r['is_pinned']) ? 'unpin' : 'pin' ?>">
<input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
<button class="btn pin small" type="submit">
    <?= !empty($r['is_pinned']) ? 'Unpin' : '📌 Pin' ?>
</button>
</form>


<a



    class="btn light small"



    href="?edit=<?=

        (int)$r['id']

    ?>"



>



    Edit



</a>





<form method="post" class="announcement-delete-form" data-announcement-title="<?= e($r['title']) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <button type="button" class="btn danger small" data-open-delete-modal>
        Delete
    </button>
</form>





</div>





</article>





<?php



endforeach;



?>





</div>





</div>





</section>





</main>





</div>






<!-- Delete announcement confirmation modal -->
<div class="delete-modal-backdrop" id="deleteAnnouncementModal" aria-hidden="true">
    <section class="delete-modal" role="dialog" aria-modal="true" aria-labelledby="deleteAnnouncementHeading" aria-describedby="deleteAnnouncementDescription">
        <div class="delete-modal-icon" aria-hidden="true">!</div>
        <h2 id="deleteAnnouncementHeading">Delete announcement?</h2>
        <p id="deleteAnnouncementDescription">Are you sure you want to delete <span class="delete-modal-title" id="deleteAnnouncementTitle">this announcement</span>? This action cannot be undone.</p>
        <div class="delete-modal-actions">
            <button type="button" class="btn light" id="cancelAnnouncementDelete">Cancel</button>
            <button type="button" class="btn danger" id="confirmAnnouncementDelete">Confirm Delete</button>
        </div>
    </section>
</div>

<script>

/* Announcement delete confirmation modal */
(() => {
    const modal = document.getElementById('deleteAnnouncementModal');
    const titleNode = document.getElementById('deleteAnnouncementTitle');
    const cancelButton = document.getElementById('cancelAnnouncementDelete');
    const confirmButton = document.getElementById('confirmAnnouncementDelete');
    if (!modal || !titleNode || !cancelButton || !confirmButton) return;

    let pendingForm = null;
    let previousFocus = null;

    const closeModal = () => {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        pendingForm = null;
        if (previousFocus) previousFocus.focus();
    };

    document.querySelectorAll('[data-open-delete-modal]').forEach(button => {
        button.addEventListener('click', () => {
            pendingForm = button.closest('form');
            if (!pendingForm) return;
            previousFocus = button;
            titleNode.textContent = pendingForm.dataset.announcementTitle || 'this announcement';
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            cancelButton.focus();
        });
    });

    cancelButton.addEventListener('click', closeModal);
    confirmButton.addEventListener('click', () => {
        if (pendingForm) pendingForm.submit();
    });
    modal.addEventListener('click', event => {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });
})();




/*

|--------------------------------------------------------------------------

| ANNOUNCEMENT IMAGE PREVIEW

|--------------------------------------------------------------------------

*/



(() => {



    const input =

        document.getElementById(

            'announcementImage'

        );





    const preview =

        document.getElementById(

            'announcementPreview'

        );





    const previewImage =

        document.getElementById(

            'announcementPreviewImage'

        );





    if (

        !input ||

        !preview ||

        !previewImage

    ) {



        return;



    }





    input.addEventListener(

        'change',

        function () {



            const file =

                this.files &&

                this.files[0];





            /*

            |--------------------------------------------------------------------------

            | NO FILE

            |--------------------------------------------------------------------------

            */



            if (!file) {



                preview.classList.remove(

                    'show'

                );



                previewImage.removeAttribute(

                    'src'

                );



                return;



            }





            /*

            |--------------------------------------------------------------------------

            | MAX SIZE

            |--------------------------------------------------------------------------

            */



            if (

                file.size >

                5 * 1024 * 1024

            ) {



                alert(

                    'The image must not exceed 5 MB.'

                );





                this.value = '';





                preview.classList.remove(

                    'show'

                );





                return;



            }





            /*

            |--------------------------------------------------------------------------

            | FILE TYPE

            |--------------------------------------------------------------------------

            */



            const allowed = [



                'image/jpeg',



                'image/png',



                'image/webp'



            ];





            if (

                !allowed.includes(

                    file.type

                )

            ) {



                alert(

                    'Please upload JPG, JPEG, PNG, or WEBP only.'

                );





                this.value = '';





                preview.classList.remove(

                    'show'

                );





                return;



            }

            /*

            |--------------------------------------------------------------------------

            | PREVIEW

            |--------------------------------------------------------------------------

            */

            const reader =

                new FileReader();

            reader.onload = function (event) {
                    previewImage.src =  event.target.result;
                    preview.classList.add( 'show' );
                };
            reader.readAsDataURL( file );
        }
    );
})();

</script>
<script src="../assets/js/script.js"
></script>

</body>
</html>