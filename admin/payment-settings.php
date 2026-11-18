<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');

$u = current_user();

$pdo->exec("INSERT IGNORE INTO payment_settings(id) VALUES(1)");

/* =========================================================
   SAVE PAYMENT SETTINGS
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $name = trim($_POST['gcash_account_name'] ?? '');

    $number = preg_replace(
        '/\D+/',
        '',
        trim($_POST['gcash_number'] ?? '')
    );

    $cur = $pdo->query(
        "SELECT * FROM payment_settings WHERE id=1"
    )->fetch();

    $path = $cur['gcash_qr_path'] ?? null;

    try {

        /* GCash must contain exactly 11 digits and begin with 09 */
        if (!preg_match('/^09\d{9}$/', $number)) {
            throw new Exception(
                'GCash number must be exactly 11 digits and start with 09.'
            );
        }

        /* Upload a new QR */
        if (
            isset($_FILES['gcash_qr']) &&
            ($_FILES['gcash_qr']['error'] ?? UPLOAD_ERR_NO_FILE)
                !== UPLOAD_ERR_NO_FILE
        ) {

            $fn = secure_image_upload(
                $_FILES['gcash_qr'],
                __DIR__ . '/../uploads/payment_qr',
                'gcash'
            );

            $path = 'uploads/payment_qr/' . $fn;
        }

        /* Remove existing QR */
        if (isset($_POST['remove_qr'])) {
            $path = null;
        }

        $stmt = $pdo->prepare(
            "UPDATE payment_settings
             SET
                gcash_account_name = ?,
                gcash_number = ?,
                gcash_qr_path = ?
             WHERE id = 1"
        );

        $stmt->execute([
            $name,
            $number,
            $path
        ]);

        log_activity(
            $pdo,
            $u['id'],
            'Payment settings updated',
            'GCash settings changed'
        );

        flash(
            'success',
            'Payment settings saved.'
        );

        redirect('payment-settings.php');

    } catch (Throwable $e) {

        flash(
            'error',
            $e->getMessage()
        );

        redirect('payment-settings.php');
    }
}


/* =========================================================
   LOAD PAYMENT SETTINGS
   ========================================================= */
$s = $pdo->query(
    "SELECT * FROM payment_settings WHERE id=1"
)->fetch();

?>

<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width,initial-scale=1"
>

<title>Payment Settings</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css"
>

<style>

/* =========================================================
   HEADER
   ========================================================= */

.admin-dashboard-mobile .topbar .dashboard-heading {

    position: relative;

    flex: 1 1 auto;

    min-width: 0;
}


.admin-dashboard-mobile .dashboard-heading h1 {

    margin-bottom: 10px;
}


.admin-dashboard-mobile .dashboard-bible-verse {

    position: absolute;

    top: 100%;

    left: 0;

    display: flex;

    align-items: center;

    flex-wrap: wrap;

    gap: 5px 7px;

    width: max-content;

    max-width: min(650px, 100%);

    margin: 0;

    padding: 0;

    background: transparent;

    border: 0;

    box-shadow: none;

    line-height: 1.5;

    z-index: 1;
}


.admin-dashboard-mobile .verse-ornament {

    color: #c49a4a;

    font-size: 14px;

    flex-shrink: 0;
}


.admin-dashboard-mobile .verse-quote {

    color: #756b61;

    font-family:
        Georgia,
        "Times New Roman",
        serif;

    font-size: 14px;

    font-style: italic;

    line-height: 1.5;
}


.admin-dashboard-mobile .verse-reference {

    color: #8c6b36;

    font-size: 14px;

    font-weight: 600;

    white-space: nowrap;
}


.admin-dashboard-mobile .topbar > div:last-child {

    flex-shrink: 0;
}



/* =========================================================
   PAYMENT SETTINGS GRID
   ========================================================= */

.payment-settings-grid {

    align-items: stretch;
}


.payment-settings-form,
.payment-preview-card {

    min-width: 0;
}



/* =========================================================
   PAYMENT SETTINGS FORM
   ========================================================= */

.payment-settings-form {

    align-content: start;
}



/* =========================================================
   REMOVE CURRENT QR
   ========================================================= */

.remove-qr-field {

    width: 100%;

    margin: 3px 0 5px !important;
}


.remove-qr-option {

    display: inline-flex !important;

    flex-direction: row !important;

    align-items: center !important;

    justify-content: flex-start !important;

    gap: 10px !important;

    width: auto !important;

    max-width: 100%;

    margin: 0 !important;

    padding: 0 !important;

    cursor: pointer;
}


.remove-qr-option input[type="checkbox"] {

    appearance: auto !important;

    -webkit-appearance: checkbox !important;

    width: 17px !important;

    height: 17px !important;

    min-width: 17px !important;

    max-width: 17px !important;

    flex:
        0
        0
        17px !important;

    margin: 0 !important;

    padding: 0 !important;

    position: static !important;

    transform: none !important;

    accent-color: #B58B2A;

    cursor: pointer;
}


.remove-qr-option span {

    display: inline !important;

    width: auto !important;

    margin: 0 !important;

    padding: 0 !important;

    color: #3B2A1F;

    font-size: 14px;

    font-weight: 600;

    line-height: 1.3;
}



/* =========================================================
   SAVE BUTTON
   ========================================================= */

.payment-save-field {

    display: flex !important;

    align-items: center !important;

    justify-content: flex-start !important;

    width: 100%;

    margin-top: 10px !important;
}


.payment-save-btn {

    display: inline-flex !important;

    align-items: center !important;

    justify-content: center !important;

    width: auto !important;

    min-width: 190px !important;

    max-width: 100% !important;

    min-height: 0 !important;

    height: auto !important;

    margin: 0 !important;

    padding:
        12px
        20px !important;

    border-radius:
        10px !important;

    font-size:
        14px !important;

    font-weight:
        700 !important;

    line-height:
        1.2 !important;

    white-space: nowrap;

    cursor: pointer;
}



/* =========================================================
   PARISHIONER PREVIEW CARD
   ========================================================= */

.payment-preview-card {

    display: flex;

    flex-direction: column;

    align-items: center;

    justify-content: flex-start;

    box-sizing: border-box;

    padding:
        32px
        28px;

    text-align: center;
}


.payment-preview-card h2 {

    width: 100%;

    margin:
        0
        0
        24px;

    color: #3B2A1F;

    font-family:
        Georgia,
        "Times New Roman",
        serif;

    font-size:
        clamp(
            24px,
            3vw,
            30px
        );

    line-height: 1.2;

    text-align: center;
}



/* =========================================================
   CENTER PREVIEW CONTENT
   ========================================================= */

.payment-preview-content {

    width: 100%;

    display: flex;

    flex: 1;

    flex-direction: column;

    align-items: center;

    justify-content: flex-start;

    text-align: center;
}



/* =========================================================
   LARGE QR BOX
   ========================================================= */

.payment-qr-box {

    width:
        min(
            100%,
            360px
        );

    aspect-ratio:
        1 / 1;

    display: flex;

    align-items: center;

    justify-content: center;

    box-sizing: border-box;

    padding: 18px;

    overflow: hidden;

    background:
        #FFFEFA;

    border:
        1px solid
        #E7CF82;

    border-radius:
        20px;

    box-shadow:
        0
        10px
        30px
        rgba(
            59,
            42,
            31,
            .07
        );
}



/* =========================================================
   QR IMAGE
   ========================================================= */

.payment-qr-box .payment-qr {

    display: block;

    width:
        100% !important;

    height:
        100% !important;

    max-width:
        324px !important;

    max-height:
        324px !important;

    margin:
        0 !important;

    padding:
        0 !important;

    object-fit:
        contain;

    border: 0;

    border-radius:
        8px;
}



/* =========================================================
   ACCOUNT INFORMATION
   ========================================================= */

.payment-account-info {

    width: 100%;

    margin-top:
        24px;

    display: flex;

    flex-direction: column;

    align-items: center;

    justify-content: center;

    gap: 6px;

    text-align: center;
}


.payment-account-info strong {

    color: #3B2A1F;

    font-family:
        Georgia,
        "Times New Roman",
        serif;

    font-size:
        19px;

    line-height:
        1.35;

    overflow-wrap:
        anywhere;
}


.payment-account-info span {

    color: #5A4030;

    font-size:
        17px;

    line-height:
        1.4;

    letter-spacing:
        .02em;
}



/* =========================================================
   PREVIEW NOTE
   ========================================================= */

.payment-preview-note {

    width:
        min(
            100%,
            400px
        );

    margin:
        24px
        auto
        0 !important;

    color:
        #756b61;

    text-align:
        center !important;

    line-height:
        1.7;
}



/* =========================================================
   EMPTY QR PLACEHOLDER
   ========================================================= */

.payment-preview-card .payment-placeholder {

    width:
        min(
            100%,
            360px
        );

    aspect-ratio:
        1 / 1;

    display: flex;

    align-items: center;

    justify-content: center;

    box-sizing:
        border-box;

    padding:
        25px;

    border:
        1px dashed
        #D4AF37;

    border-radius:
        20px;

    background:
        #FFF9ED;

    color:
        #5A4030;

    text-align:
        center;
}



/* =========================================================
   TABLET
   ========================================================= */

@media (
    max-width: 760px
) {

    .payment-settings-grid {

        grid-template-columns:
            1fr !important;
    }


    .payment-preview-card {

        padding:
            28px
            20px;
    }


    .payment-qr-box,
    .payment-preview-card
    .payment-placeholder {

        width:
            min(
                100%,
                340px
            );
    }


    .payment-qr-box
    .payment-qr {

        max-width:
            304px !important;

        max-height:
            304px !important;
    }
}



/* =========================================================
   MOBILE
   ========================================================= */

@media (
    max-width: 600px
) {

    .admin-dashboard-mobile
    .topbar
    .dashboard-heading {

        flex-basis:
            100%;
    }


    .admin-dashboard-mobile
    .dashboard-bible-verse {

        position:
            static;

        width:
            auto;

        max-width:
            100%;

        margin:
            3px
            0
            0;
    }


    .admin-dashboard-mobile
    .verse-quote,
    .admin-dashboard-mobile
    .verse-reference {

        font-size:
            14px;
    }


    /* Compact button on phone */

    .payment-save-btn {

        min-width:
            170px !important;

        padding:
            11px
            18px !important;

        font-size:
            13px !important;
    }


    .remove-qr-option {

        gap:
            9px !important;
    }


    .remove-qr-option
    input[type="checkbox"] {

        width:
            17px !important;

        height:
            17px !important;

        min-width:
            17px !important;

        flex:
            0
            0
            17px !important;
    }


    .payment-preview-card {

        padding:
            24px
            16px;
    }


    .payment-preview-card h2 {

        margin-bottom:
            20px;

        font-size:
            24px;
    }


    .payment-qr-box,
    .payment-preview-card
    .payment-placeholder {

        width:
            min(
                100%,
                310px
            );

        padding:
            15px;

        border-radius:
            18px;
    }


    .payment-qr-box
    .payment-qr {

        max-width:
            280px !important;

        max-height:
            280px !important;
    }


    .payment-account-info {

        margin-top:
            20px;
    }


    .payment-account-info strong {

        font-size:
            18px;
    }


    .payment-account-info span {

        font-size:
            16px;
    }


    .payment-preview-note {

        margin-top:
            20px !important;

        font-size:
            14px;
    }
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
    include 'includes/sidebar.php';
    ?>


    <main class="main">


        <!-- =================================================
             HEADER
             ================================================= -->

        <header class="topbar">


            <div class="dashboard-heading">


                <div class="eyebrow">

                    Configuration

                </div>


                <h1>

                    Payment Settings

                </h1>


                <div
                    class="dashboard-bible-verse"
                >

                    <span
                        class="verse-ornament"
                        aria-hidden="true"
                    >

                        ✦

                    </span>


                    <span
                        class="verse-quote"
                    >

                        “Blessed are the peacemakers:
                        for they shall be called the
                        children of God.”

                    </span>


                    <span
                        class="verse-reference"
                    >

                        — Matthew 5:9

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



        <!-- =================================================
             SUCCESS MESSAGE
             ================================================= -->

        <?php
        if ($m = flash('success')):
        ?>

            <div class="notice">

                <?= e($m) ?>

            </div>

        <?php
        endif;
        ?>



        <!-- =================================================
             ERROR MESSAGE
             ================================================= -->

        <?php
        if ($m = flash('error')):
        ?>

            <div class="notice error">

                <?= e($m) ?>

            </div>

        <?php
        endif;
        ?>



        <!-- =================================================
             PAYMENT SETTINGS
             ================================================= -->

        <section
            class="
                grid
                two
                payment-settings-grid
            "
        >


            <!-- =============================================
                 PAYMENT SETTINGS FORM
                 ============================================= -->

            <form
                class="
                    card
                    form-grid
                    payment-settings-form
                "
                method="post"
                enctype="multipart/form-data"
            >


                <?= csrf_field() ?>



                <!-- GCASH ACCOUNT NAME -->

                <label
                    class="field full"
                >

                    <span>

                        GCash account name

                    </span>


                    <input
                        name="gcash_account_name"
                        maxlength="160"
                        value="<?=
                            e(
                                $s[
                                    'gcash_account_name'
                                ]
                                ?? ''
                            )
                        ?>"
                        placeholder="Parish account name"
                    >

                </label>



                <!-- GCASH NUMBER -->

                <label
                    class="field full"
                >

                    <span>

                        GCash number

                    </span>


                    <input
                        name="gcash_number"
                        type="text"
                        inputmode="numeric"
                        pattern="09[0-9]{9}"
                        minlength="11"
                        maxlength="11"
                        value="<?=
                            e(
                                $s[
                                    'gcash_number'
                                ]
                                ?? ''
                            )
                        ?>"
                        placeholder="09XXXXXXXXX"
                        oninput="
                            this.value =
                            this.value
                            .replace(
                                /[^0-9]/g,
                                ''
                            )
                            .slice(
                                0,
                                11
                            )
                        "
                        title="
                            Enter exactly 11 digits
                            starting with 09
                        "
                    >

                </label>



                <!-- GCASH QR -->

                <label
                    class="field full"
                >

                    <span>

                        GCash QR image

                    </span>


                    <input
                        type="file"
                        name="gcash_qr"
                        accept="
                            image/png,
                            image/jpeg,
                            image/webp
                        "
                    >


                    <small
                        class="muted"
                    >

                        JPG, PNG or WEBP,
                        maximum 5 MB.

                    </small>

                </label>



                <!-- =========================================
                     REMOVE CURRENT QR
                     ========================================= -->

                <?php
                if (
                    !empty(
                        $s[
                            'gcash_qr_path'
                        ]
                    )
                ):
                ?>

                    <div
                        class="
                            field
                            full
                            remove-qr-field
                        "
                    >

                        <label
                            class="
                                remove-qr-option
                            "
                        >

                            <input
                                type="checkbox"
                                name="remove_qr"
                                value="1"
                            >

                            <span>

                                Remove current QR

                            </span>

                        </label>

                    </div>

                <?php
                endif;
                ?>



                <!-- =========================================
                     SAVE BUTTON
                     ========================================= -->

                <div
                    class="
                        field
                        full
                        payment-save-field
                    "
                >

                    <button
                        type="submit"
                        class="
                            btn
                            payment-save-btn
                        "
                    >

                        Save payment settings

                    </button>

                </div>


            </form>



            <!-- =============================================
                 PARISHIONER PREVIEW
                 ============================================= -->

            <div
                class="
                    card
                    payment-preview-card
                "
            >


                <h2>

                    Parishioner preview

                </h2>



                <div
                    class="
                        payment-preview-content
                    "
                >


                    <!-- =====================================
                         QR CODE
                         ===================================== -->

                    <?php
                    if (
                        !empty(
                            $s[
                                'gcash_qr_path'
                            ]
                        )
                    ):
                    ?>


                        <div
                            class="
                                payment-qr-box
                            "
                        >

                            <img
                                class="
                                    payment-qr
                                "
                                src="../<?=
                                    e(
                                        $s[
                                            'gcash_qr_path'
                                        ]
                                    )
                                ?>"
                                alt="GCash QR code"
                            >

                        </div>


                    <?php
                    else:
                    ?>


                        <div
                            class="
                                payment-placeholder
                            "
                        >

                            No GCash QR uploaded

                        </div>


                    <?php
                    endif;
                    ?>



                    <!-- =====================================
                         ACCOUNT INFORMATION
                         ===================================== -->

                    <div
                        class="
                            payment-account-info
                        "
                    >


                        <strong>

                            <?=
                                e(
                                    $s[
                                        'gcash_account_name'
                                    ]
                                    ?:
                                    'Account name not set'
                                )
                            ?>

                        </strong>


                        <span>

                            <?=
                                e(
                                    $s[
                                        'gcash_number'
                                    ]
                                    ?:
                                    'GCash number not set'
                                )
                            ?>

                        </span>


                    </div>



                    <!-- =====================================
                         INFORMATION MESSAGE
                         ===================================== -->

                    <p
                        class="
                            muted
                            payment-preview-note
                        "
                    >

                        Online payment becomes
                        available only when name,
                        number and QR are all
                        configured.

                    </p>


                </div>


            </div>


        </section>


    </main>


</div>


<script
    src="../assets/js/script.js"
></script>


</body>

</html>