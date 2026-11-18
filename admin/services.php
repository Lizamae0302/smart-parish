<?php

require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');

$u = current_user();


/* =========================================================
   CUSTOM SECTIONS / FIELDS STORAGE
   =========================================================
   These tables are created automatically the first time this
   page runs. They do not change the existing services table.
*/
$pdo->exec("CREATE TABLE IF NOT EXISTS service_sections (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_service_sections_service (service_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS service_field_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    section_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    subtitle VARCHAR(255) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_service_categories_section (section_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS service_custom_fields (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    section_id INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NULL,
    label VARCHAR(150) NOT NULL,
    help_text VARCHAR(255) NULL,
    field_type VARCHAR(30) NOT NULL DEFAULT 'text',
    is_required TINYINT(1) NOT NULL DEFAULT 0,
    options_text TEXT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_service_fields_section (section_id),
    INDEX idx_service_fields_category (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

/* Upgrade an existing installation without deleting old custom fields. */
try {
    $categoryColumn = $pdo->query("SHOW COLUMNS FROM service_custom_fields LIKE 'category_id'")->fetch(PDO::FETCH_ASSOC);
    if (!$categoryColumn) {
        $pdo->exec("ALTER TABLE service_custom_fields ADD category_id INT UNSIGNED NULL AFTER section_id");
        $pdo->exec("ALTER TABLE service_custom_fields ADD INDEX idx_service_fields_category (category_id)");
    }
} catch (Throwable $e) {
    // The page can still show the database error normally if the host blocks schema changes.
}



try {
    $helpColumn = $pdo->query("SHOW COLUMNS FROM service_custom_fields LIKE 'help_text'")->fetch(PDO::FETCH_ASSOC);
    if (!$helpColumn) {
        $pdo->exec("ALTER TABLE service_custom_fields ADD help_text VARCHAR(255) NULL AFTER label");
    }
} catch (Throwable $e) {}

/* =========================================================
   CUSTOM FIELD HELPERS
========================================================= */
function save_service_builder(PDO $pdo, int $serviceId, array $sections): void
{
    $oldSectionIds = $pdo->prepare('SELECT id FROM service_sections WHERE service_id = ?');
    $oldSectionIds->execute([$serviceId]);
    $ids = array_map('intval', $oldSectionIds->fetchAll(PDO::FETCH_COLUMN));

    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM service_custom_fields WHERE section_id IN ($marks)")->execute($ids);
        $pdo->prepare("DELETE FROM service_field_categories WHERE section_id IN ($marks)")->execute($ids);
    }

    $pdo->prepare('DELETE FROM service_sections WHERE service_id = ?')->execute([$serviceId]);

    $sectionStmt = $pdo->prepare(
        'INSERT INTO service_sections (service_id, title, sort_order) VALUES (?, ?, ?)'
    );
    $categoryStmt = $pdo->prepare(
        'INSERT INTO service_field_categories (section_id, title, subtitle, sort_order)
         VALUES (?, ?, ?, ?)'
    );
    $fieldStmt = $pdo->prepare(
        'INSERT INTO service_custom_fields
         (section_id, category_id, label, help_text, field_type, is_required, options_text, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $allowed = ['text','number','phone','email','date','time','textarea','place','select','radio','checkbox','file'];

    foreach ($sections as $sectionOrder => $section) {
        $title = trim((string)($section['title'] ?? ''));
        $categories = is_array($section['categories'] ?? null) ? $section['categories'] : [];

        if ($title === '' && !$categories) continue;
        if ($title === '') $title = 'Section ' . ($sectionOrder + 1);

        $sectionStmt->execute([$serviceId, mb_substr($title, 0, 150), $sectionOrder]);
        $sectionId = (int)$pdo->lastInsertId();

        foreach ($categories as $categoryOrder => $category) {
            $categoryTitle = trim((string)($category['title'] ?? ''));
            $subtitle = trim((string)($category['subtitle'] ?? ''));
            $fields = is_array($category['fields'] ?? null) ? $category['fields'] : [];

            if ($categoryTitle === '' && !$fields) continue;
            if ($categoryTitle === '') $categoryTitle = 'Information';

            $categoryStmt->execute([
                $sectionId,
                mb_substr($categoryTitle, 0, 150),
                $subtitle !== '' ? mb_substr($subtitle, 0, 255) : null,
                $categoryOrder
            ]);
            $categoryId = (int)$pdo->lastInsertId();

            foreach ($fields as $fieldOrder => $field) {
                $label = trim((string)($field['label'] ?? ''));
                if ($label === '') continue;

                $helpText = trim((string)($field['help_text'] ?? ''));
                $type = (string)($field['type'] ?? 'text');
                if (!in_array($type, $allowed, true)) $type = 'text';

                $required = !empty($field['required']) ? 1 : 0;
                $options = trim((string)($field['options'] ?? ''));
                if (!in_array($type, ['select','radio'], true)) $options = '';

                $fieldStmt->execute([
                    $sectionId,
                    $categoryId,
                    mb_substr($label, 0, 150),
                    $helpText !== '' ? mb_substr($helpText, 0, 255) : null,
                    $type,
                    $required,
                    $options !== '' ? $options : null,
                    $fieldOrder
                ]);
            }
        }
    }
}

function load_service_builder(PDO $pdo, int $serviceId): array
{
    $sectionStmt = $pdo->prepare(
        'SELECT id, title FROM service_sections
         WHERE service_id = ?
         ORDER BY sort_order, id'
    );
    $sectionStmt->execute([$serviceId]);

    $out = [];

    foreach ($sectionStmt->fetchAll(PDO::FETCH_ASSOC) as $sectionRow) {
        $sid = (int)$sectionRow['id'];
        $section = [
            'title' => $sectionRow['title'],
            'categories' => []
        ];

        $categoryStmt = $pdo->prepare(
            'SELECT id, title, subtitle
             FROM service_field_categories
             WHERE section_id = ?
             ORDER BY sort_order, id'
        );
        $categoryStmt->execute([$sid]);
        $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($categories as $categoryRow) {
            $cid = (int)$categoryRow['id'];
            $fieldStmt = $pdo->prepare(
                'SELECT label, help_text, field_type, is_required, options_text
                 FROM service_custom_fields
                 WHERE section_id = ? AND category_id = ?
                 ORDER BY sort_order, id'
            );
            $fieldStmt->execute([$sid, $cid]);

            $fields = [];
            foreach ($fieldStmt->fetchAll(PDO::FETCH_ASSOC) as $fieldRow) {
                $fields[] = [
                    'label' => $fieldRow['label'],
                    'help_text' => $fieldRow['help_text'] ?? '',
                    'type' => $fieldRow['field_type'],
                    'required' => (bool)$fieldRow['is_required'],
                    'options' => $fieldRow['options_text'] ?? ''
                ];
            }

            $section['categories'][] = [
                'title' => $categoryRow['title'],
                'subtitle' => $categoryRow['subtitle'] ?? '',
                'fields' => $fields
            ];
        }

        /* Keep old Section -> Field data visible after this upgrade. */
        $legacyStmt = $pdo->prepare(
            'SELECT label, field_type, is_required, options_text
             FROM service_custom_fields
             WHERE section_id = ? AND category_id IS NULL
             ORDER BY sort_order, id'
        );
        $legacyStmt->execute([$sid]);
        $legacyFields = [];
        foreach ($legacyStmt->fetchAll(PDO::FETCH_ASSOC) as $fieldRow) {
            $legacyFields[] = [
                'label' => $fieldRow['label'],
                'type' => $fieldRow['field_type'],
                'required' => (bool)$fieldRow['is_required'],
                'options' => $fieldRow['options_text'] ?? ''
            ];
        }
        if ($legacyFields) {
            array_unshift($section['categories'], [
                'title' => 'Information',
                'subtitle' => '',
                'fields' => $legacyFields
            ]);
        }

        $out[] = $section;
    }

    return $out;
}

/* =========================================================
   FORM ACTIONS
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);


    /* =====================================================
       ADD / EDIT SERVICE
    ===================================================== */

    if ($action === 'save') {

        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $sections = is_array($_POST['sections'] ?? null) ? $_POST['sections'] : [];

        $duration = max(
            1,
            (int)($_POST['duration_minutes'] ?? 60)
        );

        $fee = max(
            0,
            (float)($_POST['fee'] ?? 0)
        );


        if ($name === '') {

            flash(
                'error',
                'Service name is required.'
            );

        } elseif ($id > 0) {

            /* ---------------------------------------------
               EDIT EXISTING SERVICE
            --------------------------------------------- */

            $check = $pdo->prepare(
                'SELECT id
                 FROM services
                 WHERE id = ?'
            );

            $check->execute([$id]);


            if (!$check->fetchColumn()) {

                flash(
                    'error',
                    'Service not found.'
                );

            } else {

                $stmt = $pdo->prepare(
                    'UPDATE services
                     SET name = ?,
                         description = ?,
                         duration_minutes = ?,
                         fee = ?
                     WHERE id = ?'
                );

                $stmt->execute([
                    $name,
                    $description,
                    $duration,
                    $fee,
                    $id
                ]);

                save_service_builder($pdo, $id, $sections);


                log_activity(
                    $pdo,
                    $u['id'],
                    'Updated service',
                    $name
                );


                flash(
                    'success',
                    'Service updated successfully.'
                );
            }

        } else {

            /* ---------------------------------------------
               ADD NEW SERVICE
            --------------------------------------------- */

            $stmt = $pdo->prepare(
                'INSERT INTO services
                (
                    name,
                    description,
                    duration_minutes,
                    fee
                )
                VALUES (?, ?, ?, ?)'
            );

            $stmt->execute([
                $name,
                $description,
                $duration,
                $fee
            ]);

            $id = (int)$pdo->lastInsertId();
            save_service_builder($pdo, $id, $sections);


            log_activity(
                $pdo,
                $u['id'],
                'Added service',
                $name
            );


            flash(
                'success',
                'Service added successfully.'
            );
        }
    }


    /* =====================================================
       ACTIVATE / DEACTIVATE
    ===================================================== */

    elseif ($action === 'toggle' && $id > 0) {

        $stmt = $pdo->prepare(
            "UPDATE services
             SET status =
                IF(status = 'active', 'inactive', 'active')
             WHERE id = ?"
        );

        $stmt->execute([$id]);


        log_activity(
            $pdo,
            $u['id'],
            'Toggled service status',
            'Service #' . $id
        );


        flash(
            'success',
            'Service status updated.'
        );
    }


    /*
     * DELETE FUNCTION REMOVED.
     *
     * Services can now only be:
     * - Added
     * - Edited
     * - Activated
     * - Deactivated
     */


    redirect('services.php');
}


/* =========================================================
   LOAD SERVICES
========================================================= */

$rows = $pdo->query(
    'SELECT
        s.*,
        (
            SELECT COUNT(*)
            FROM appointments a
            WHERE a.service_id = s.id
        ) AS appointment_count
     FROM services s
     ORDER BY
        s.status DESC,
        s.name'
)->fetchAll(PDO::FETCH_ASSOC);

$serviceBuilders = [];
foreach ($rows as $serviceRow) {
    $serviceBuilders[(int)$serviceRow['id']] = load_service_builder($pdo, (int)$serviceRow['id']);
}

?>
<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Services</title>

<link
    rel="stylesheet"
    href="../assets/css/style.css?v=services-edit-modal-20261014"
>


<style>

/* =========================================================
   SERVICES PAGE
========================================================= */

.services-page {
    --service-dark: #3F3025;
    --service-brown: #5B4636;
    --service-gold: #C49A4A;
    --service-gold-light: #E4C77E;
    --service-cream: #F7F4EE;
    --service-white: #FFFEFA;
    --service-muted: #756B61;
    --service-border: #E5DED3;
    --service-soft-gold: #F8F0E2;
    --service-red: #A6534B;
    --service-green: #477A5B;
}


/* =========================================================
   HEADER / BIBLE VERSE
========================================================= */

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
    max-width: min(650px, 100%);

    margin: 0;
    padding: 0;

    background: transparent;
    border: 0;

    line-height: 1.5;

    z-index: 1;
}


.admin-dashboard-mobile
.verse-ornament {
    color: #C49A4A;
    font-size: 14px;
    flex-shrink: 0;
}


.admin-dashboard-mobile
.verse-quote {
    color: #756B61;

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
    color: #8C6B36;
    font-size: 14px;
    font-weight: 600;
    white-space: nowrap;
}


.admin-dashboard-mobile
.topbar > div:last-child {
    flex-shrink: 0;
}


/* =========================================================
   SERVICE CARD
========================================================= */

.services-page
.service-manager-card {
    margin-top: 28px;
    padding: 26px;

    border: 1px solid var(--service-border);
    border-radius: 20px;

    background: var(--service-white);

    box-shadow:
        0 10px 35px
        rgba(63, 48, 37, .07);
}


.services-page
.service-manager-head {
    display: flex;

    align-items: flex-start;
    justify-content: space-between;

    flex-wrap: wrap;

    gap: 18px;

    margin-bottom: 22px;
}


.services-page
.service-manager-head h2 {
    margin: 5px 0 7px;

    color: var(--service-dark);

    font-size: 1.35rem;
}


.services-page
.service-manager-head p {
    margin: 0;
    line-height: 1.6;
}


.services-page
.service-count {
    display: inline-flex;
    align-items: center;

    min-height: 36px;

    padding: 6px 13px;

    border: 1px solid #E8D7B6;
    border-radius: 999px;

    background: var(--service-soft-gold);

    color: #76572B;

    font-size: .8rem;
    font-weight: 750;
}


/* =========================================================
   TOP ACTIONS
========================================================= */

.service-page-actions {
    display: flex;
    justify-content: flex-end;

    margin-bottom: 16px;
}


.service-page-actions .btn {
    min-height: 43px;
}


/* =========================================================
   FILTER
========================================================= */

.services-page
.service-filter {
    display: grid;

    grid-template-columns:
        minmax(220px, 2fr)
        minmax(150px, 1fr)
        auto;

    align-items: end;

    gap: 12px;

    padding: 16px;

    border: 1px solid var(--service-border);
    border-radius: 15px;

    background: #FAF8F3;
}


.services-page
.service-filter .field {
    margin: 0;

    color: var(--service-brown);

    font-size: .84rem;
    font-weight: 700;
}


.services-page
.service-filter input,
.services-page
.service-filter select {
    display: block;

    width: 100%;
    min-height: 43px;

    margin-top: 7px;

    padding: 9px 11px;

    border: 1px solid #DDD4C8;
    border-radius: 9px;

    background: #fff;

    font: inherit;
}


.services-page
.service-filter input:focus,
.services-page
.service-filter select:focus {
    border-color: var(--service-gold);

    outline:
        3px solid
        rgba(196, 154, 74, .13);
}


.services-page
.live-filter-meta {
    margin: 12px 0;

    color: var(--service-muted);

    font-size: .86rem;
    font-weight: 650;
}


/* =========================================================
   SERVICE LIST
========================================================= */

.services-page
.service-manage-list {
    display: grid;
    gap: 12px;
}


.services-page
.service-manage-item {
    display: grid;

    grid-template-columns:
        minmax(0, 1fr)
        auto;

    align-items: center;

    gap: 20px;

    padding: 18px;

    border: 1px solid var(--service-border);
    border-radius: 14px;

    background: #fff;

    transition:
        border-color .2s ease,
        box-shadow .2s ease,
        transform .2s ease;
}


.services-page
.service-manage-item:hover {
    border-color: #D9C49C;

    box-shadow:
        0 8px 25px
        rgba(63, 48, 37, .06);

    transform: translateY(-1px);
}


.services-page
.service-manage-main {
    min-width: 0;
}


.services-page
.service-manage-title {
    display: flex;

    align-items: center;
    flex-wrap: wrap;

    gap: 9px;
}


.services-page
.service-manage-title h3 {
    margin: 0;

    color: var(--service-dark);

    font-size: 1rem;
}


.services-page
.service-manage-main p {
    margin: 7px 0;

    color: var(--service-muted);

    line-height: 1.55;

    overflow-wrap: anywhere;
}


.services-page
.service-meta {
    display: flex;

    align-items: center;
    flex-wrap: wrap;

    gap: 7px;

    color: var(--service-muted);

    font-size: .82rem;
}


/* =========================================================
   BADGES
========================================================= */

.services-page
.badge {
    display: inline-flex;

    padding: 4px 9px;

    border-radius: 999px;

    font-size: .7rem;
    font-weight: 800;

    text-transform: capitalize;
}


.services-page
.badge.active {
    background: #EDF6EF;
    color: var(--service-green);
}


.services-page
.badge.inactive {
    background: #F6EEEE;
    color: var(--service-red);
}


/* =========================================================
   ACTION BUTTONS
========================================================= */

.services-page
.service-manage-actions {
    display: flex;

    align-items: center;
    justify-content: flex-end;

    flex-wrap: wrap;

    gap: 7px;
}


.services-page
.service-manage-actions form {
    display: inline-flex;
    margin: 0;
}


.services-page
.service-manage-actions .btn {
    min-height: 37px;

    padding: 7px 12px;

    border-radius: 9px;

    white-space: nowrap;
}


.services-page
.service-edit-btn {
    border-color: #DCC59D;

    background: var(--service-soft-gold);

    color: #725329;
}


.services-page
.service-edit-btn:hover {
    border-color: var(--service-gold);
    background: #F3E4C8;
}


/* =========================================================
   MODAL BACKDROP
========================================================= */

#serviceModal.service-modal {
    position: fixed !important;

    inset: 0 !important;

    z-index: 99999 !important;

    display: none !important;

    align-items: center !important;
    justify-content: center !important;

    width: 100% !important;
    min-height: 100dvh !important;

    padding: 20px !important;

    background:
        rgba(
            255,
            253,
            248,
            .72
        ) !important;

    -webkit-backdrop-filter: blur(10px);
    backdrop-filter: blur(10px);

    overflow-y: auto;
}


#serviceModal.service-modal.open {
    display: flex !important;
}


/* =========================================================
   MODAL BOX
========================================================= */

#serviceModal
.service-modal-dialog {
    position: relative !important;

    width:
        min(
            680px,
            calc(100vw - 40px)
        ) !important;

    max-height:
        calc(100dvh - 40px) !important;

    overflow-y: auto !important;

    margin: auto !important;

    padding: 27px !important;

    border:
        1px solid
        #E2CA94 !important;

    border-radius: 20px !important;

    background: #FFFEFA !important;

    box-shadow:
        0 25px 80px
        rgba(63, 48, 37, .20) !important;
}


/* =========================================================
   MODAL HEADER
========================================================= */

#serviceModal
.service-modal-head {
    display: flex !important;

    align-items: flex-start !important;
    justify-content: space-between !important;

    gap: 18px !important;

    margin-bottom: 20px !important;
}


#serviceModal
.service-modal-head h2 {
    margin: 4px 0 6px;
    color: var(--service-dark);
}


#serviceModal
.service-modal-head p {
    margin: 0;
    line-height: 1.55;
}


#serviceModal
.service-modal-close {
    display: grid !important;
    place-items: center !important;

    width: 40px !important;
    height: 40px !important;

    flex: 0 0 40px;

    padding: 0 !important;

    border:
        1px solid
        var(--service-border) !important;

    border-radius: 50% !important;

    background: #F7F1E7 !important;

    color: var(--service-brown);

    cursor: pointer;

    font-size: 24px !important;

    line-height: 1;
}


#serviceModal
.service-modal-close:hover {
    border-color:
        var(--service-gold) !important;

    background:
        var(--service-soft-gold) !important;
}


/* =========================================================
   MODAL FORM
========================================================= */

#serviceModal
.form-grid {
    display: grid !important;

    grid-template-columns:
        repeat(
            2,
            minmax(0, 1fr)
        ) !important;

    gap: 15px !important;
}


#serviceModal
.field {
    display: block;

    min-width: 0;

    margin: 0;

    color: var(--service-brown);

    font-size: .87rem;
    font-weight: 700;
}


#serviceModal
.field.full,
#serviceModal
.full {
    grid-column:
        1 / -1 !important;
}


#serviceModal input,
#serviceModal textarea {
    display: block;

    width: 100%;
    min-width: 0;

    margin-top: 7px;

    padding: 10px 12px;

    border: 1px solid #DDD4C8;
    border-radius: 10px;

    background: #fff;

    color: var(--service-dark);

    font: inherit;
}


#serviceModal input {
    min-height: 45px;
}


#serviceModal textarea {
    min-height: 110px;
    resize: vertical;
}


#serviceModal input:focus,
#serviceModal textarea:focus {
    border-color: var(--service-gold);

    outline:
        3px solid
        rgba(196, 154, 74, .13);
}


/* =========================================================
   MODAL ACTIONS
========================================================= */

#serviceModal
.modal-actions {
    display: flex !important;

    justify-content: flex-end !important;

    gap: 10px !important;

    margin-top: 5px !important;
}


#serviceModal
.modal-actions .btn {
    min-width: 120px;
    min-height: 44px;
}


#serviceModal
#serviceSubmit {
    border-color: var(--service-brown);

    background: var(--service-brown);

    color: #fff;
}


#serviceModal
#serviceSubmit:hover {
    background: var(--service-dark);
}


/* =========================================================
   DISABLE BACKGROUND SCROLL
========================================================= */

body.modal-open {
    overflow: hidden;
}



/* =========================================================
   CUSTOM SECTION / CATEGORY / FIELD BUILDER
========================================================= */
.service-builder-wrap { margin-top:4px; }
.service-builder-heading { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:15px; border:1px solid var(--service-border); border-radius:13px; background:#FAF8F3; }
.service-builder-heading strong { display:block; color:var(--service-dark); margin-bottom:4px; }
#sectionsBuilder { display:grid; gap:16px; margin-top:14px; }
.builder-section { border:1px solid #DCC59D; border-radius:15px; background:#fff; overflow:hidden; }
.builder-section-head { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:10px; align-items:end; padding:14px; background:#FBF6EC; border-bottom:1px solid #E9DFD1; }
.builder-section-titleline { display:flex; align-items:center; gap:8px; margin-bottom:7px; color:var(--service-dark); font-weight:800; }
.builder-section-number { display:inline-grid; place-items:center; width:31px; height:31px; flex:0 0 31px; border-radius:50%; background:var(--service-gold); color:#fff; font-size:.82rem; }
.builder-categories { display:grid; gap:13px; padding:14px; }
.builder-category { border:1px solid #E4C77E; border-radius:14px; background:#FFFDF8; overflow:hidden; }
.builder-category-head { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr) auto; gap:10px; align-items:end; padding:13px; background:#FFF9ED; border-bottom:1px solid #EADBBE; }
.builder-category-label { display:flex; align-items:center; gap:7px; margin-bottom:7px; color:#7A592B; font-size:.78rem; font-weight:800; text-transform:uppercase; letter-spacing:.04em; }
.builder-category-badge { display:grid; place-items:center; width:25px; height:25px; border-radius:50%; background:#EED9A8; color:#6D4C1D; }
.builder-fields { display:grid; gap:10px; padding:13px; }
.builder-field { display:grid; grid-template-columns:minmax(160px,1.5fr) minmax(135px,.8fr) auto auto; gap:9px; align-items:end; padding:11px; border:1px solid var(--service-border); border-radius:11px; background:#fff; }
.builder-help-text { grid-column:1/-1; }
.builder-help-text input { font-style:italic; font-size:.84rem; color:var(--service-muted); }
.builder-help-text .muted { font-size:.74rem; font-style:italic; font-weight:500; }
.builder-field label { margin:0; font-size:.8rem; }
.builder-field select { display:block; width:100%; min-height:45px; margin-top:7px; padding:10px 12px; border:1px solid #DDD4C8; border-radius:10px; background:#fff; color:var(--service-dark); font:inherit; }
.builder-required { display:flex !important; align-items:center; gap:7px; min-height:45px; margin:0 !important; padding:0 5px 3px; white-space:nowrap; }
.builder-required input { width:auto !important; min-height:0 !important; margin:0 !important; }
.builder-options { grid-column:1/-1; }
.builder-field-actions,.builder-section-actions,.builder-category-actions { display:flex; gap:7px; align-items:center; }
.builder-add-field { margin:0 13px 13px; }
.builder-add-category { margin:0 14px 14px; }
.builder-empty { margin-top:12px; padding:16px; border:1px dashed #D9C49C; border-radius:12px; color:var(--service-muted); text-align:center; background:#FFFCF6; }
.builder-empty[hidden] { display:none; }
.builder-remove { color:#8B3F3A !important; }

@media(max-width:760px){
  .service-builder-heading,.builder-section-head,.builder-category-head { grid-template-columns:1fr; display:grid; }
  .service-builder-heading .btn,.builder-section-actions .btn,.builder-category-actions .btn { width:100%; }
  .builder-field { grid-template-columns:1fr; }
  .builder-options { grid-column:auto; }
  .builder-required { padding:0; }
}

/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 760px) {

    .admin-dashboard-mobile
    .topbar {
        align-items: flex-start;
        flex-wrap: wrap;
    }


    .admin-dashboard-mobile
    .topbar
    .dashboard-heading {
        flex-basis: 100%;
        width: 100%;
    }


    .admin-dashboard-mobile
    .dashboard-bible-verse {
        position: static;

        width: auto;
        max-width: 100%;

        margin-top: 3px;
    }


    .admin-dashboard-mobile
    .topbar > div:last-child {
        width: 100%;
    }


    .admin-dashboard-mobile
    .topbar > div:last-child
    .btn {
        width: 100%;
        justify-content: center;
    }


    .services-page
    .service-manager-card {
        padding: 17px 13px;
        border-radius: 16px;
    }


    .services-page
    .service-filter {
        grid-template-columns:
            minmax(0, 1fr);
    }


    .services-page
    .service-filter .btn {
        width: 100%;
    }


    .services-page
    .service-manage-item {
        grid-template-columns:
            minmax(0, 1fr);

        gap: 14px;

        padding: 15px 13px;
    }


    /*
     * Only two action buttons now:
     * Edit + Activate/Deactivate
     */
    .services-page
    .service-manage-actions {
        display: grid;

        grid-template-columns:
            repeat(
                2,
                minmax(0, 1fr)
            );

        width: 100%;
    }


    .services-page
    .service-manage-actions form {
        width: 100%;
    }


    .services-page
    .service-manage-actions .btn {
        display: flex;

        align-items: center;
        justify-content: center;

        width: 100%;
        min-width: 0;

        padding: 7px 4px;

        white-space: normal;

        text-align: center;
    }


    #serviceModal.service-modal {
        padding: 14px !important;
    }


    #serviceModal
    .service-modal-dialog {
        width: 100% !important;

        max-height:
            calc(
                100dvh - 28px
            ) !important;

        padding:
            21px 17px !important;

        border-radius:
            17px !important;
    }


    #serviceModal
    .form-grid {
        grid-template-columns:
            minmax(0, 1fr) !important;
    }


    #serviceModal
    .field.full,
    #serviceModal
    .full {
        grid-column:
            auto !important;
    }


    #serviceModal
    .modal-actions {
        display: grid !important;

        grid-template-columns:
            repeat(
                2,
                minmax(0, 1fr)
            ) !important;
    }


    #serviceModal
    .modal-actions .btn {
        width: 100%;
        min-width: 0;
    }
}


@media (max-width: 430px) {

    .services-page
    .service-manage-actions {
        grid-template-columns:
            minmax(0, 1fr);
    }


    #serviceModal.service-modal {
        padding: 10px !important;
    }


    #serviceModal
    .service-modal-dialog {
        max-height:
            calc(
                100dvh - 20px
            ) !important;

        padding:
            18px 14px !important;
    }


    #serviceModal
    .modal-actions {
        grid-template-columns:
            minmax(0, 1fr) !important;
    }
}

</style>

</head>


<body
    data-live-role="admin"
    data-live-page="dashboard"
    class="admin-dashboard-mobile services-page"
>


<div class="shell">


    <?php include 'includes/sidebar.php'; ?>


    <main class="main">


        <!-- =================================================
             HEADER
        ================================================== -->

        <header class="topbar">


            <div class="dashboard-heading">


                <div class="eyebrow">
                    Configuration
                </div>


                <h1>
                    Parish Services
                </h1>


                <div class="dashboard-bible-verse">


                    <span
                        class="verse-ornament"
                        aria-hidden="true"
                    >
                        ✦
                    </span>


                    <span class="verse-quote">
                        “Trust in the LORD with all thine heart;
                        and lean not unto thine own understanding.”
                    </span>


                    <span class="verse-reference">
                        — Proverbs 3:5
                    </span>


                </div>


            </div>


            <div
                style="
                    display:flex;
                    gap:10px;
                    align-items:center;
                    flex-wrap:wrap;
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
             FLASH MESSAGES
        ================================================== -->

        <?php if ($message = flash('success')): ?>


            <div
                class="notice"
                role="status"
            >
                <?= e($message) ?>
            </div>


        <?php endif; ?>


        <?php if ($message = flash('error')): ?>


            <div
                class="notice error"
                role="alert"
            >
                <?= e($message) ?>
            </div>


        <?php endif; ?>


        <!-- =================================================
             ADD SERVICE BUTTON
        ================================================== -->

        <div class="service-page-actions">


            <button
                type="button"
                class="btn"
                id="openServiceModal"
            >
                + Add Service
            </button>


        </div>


        <!-- =================================================
             SERVICE LIST
        ================================================== -->

        <section
            class="card
                   service-manager-card
                   services-full-card"
        >


            <div class="service-manager-head">


                <div>


                    <div class="eyebrow">
                        Manage
                    </div>


                    <h2>
                        Current services
                    </h2>


                    <p class="muted">
                        Search, edit, activate, or deactivate
                        parish services.
                    </p>


                </div>


                <span class="service-count">

                    <?= count($rows) ?>

                    <?= count($rows) === 1
                        ? 'service'
                        : 'services' ?>

                </span>


            </div>


            <!-- =============================================
                 FILTER
            ============================================== -->

            <div
                class="live-filter-bar service-filter"
            >


                <label
                    class="field live-search-field"
                >

                    Search


                    <input
                        class="search"
                        type="search"
                        placeholder="Search services..."
                        data-live-search
                    >


                </label>


                <label class="field">

                    Status


                    <select
                        data-live-filter="status"
                    >


                        <option value="">
                            All statuses
                        </option>


                        <option value="active">
                            Active
                        </option>


                        <option value="inactive">
                            Inactive
                        </option>


                    </select>


                </label>


                <button
                    type="button"
                    class="btn light"
                    data-live-clear
                >
                    Clear
                </button>


            </div>


            <div class="live-filter-meta">


                <span data-live-count>
                    <?= count($rows) ?>
                </span>


                service<?= count($rows) === 1
                    ? ''
                    : 's' ?> shown


            </div>


            <!-- =============================================
                 SERVICES
            ============================================== -->

            <div
                class="service-manage-list"
                data-live-list
            >


                <?php foreach ($rows as $r): ?>


                    <?php

                    $fee =
                        (float)$r['fee'];


                    $search =
                        strtolower(
                            $r['name'] . ' ' .
                            $r['description'] . ' ' .
                            $r['status']
                        );

                    ?>


                    <article
                        class="service-manage-item"
                        data-live-item
                        data-search="<?= e($search) ?>"
                        data-status="<?= e($r['status']) ?>"
                    >


                        <div class="service-manage-main">


                            <div class="service-manage-title">


                                <h3>
                                    <?= e($r['name']) ?>
                                </h3>


                                <span
                                    class="badge <?= e($r['status']) ?>"
                                >
                                    <?= e($r['status']) ?>
                                </span>


                            </div>


                            <p>

                                <?= e(
                                    $r['description']
                                    ?: 'No description added yet.'
                                ) ?>

                            </p>


                            <div class="service-meta">


                                <span>
                                    ◷
                                    <?= (int)$r['duration_minutes'] ?>
                                    min
                                </span>


                                <span>•</span>


                                <span>

                                    <?= $fee > 0
                                        ? '₱' .
                                          number_format(
                                              $fee,
                                              2
                                          )
                                        : 'Free' ?>

                                </span>


                                <span>•</span>


                                <span>

                                    <?= number_format(
                                        (int)$r['appointment_count']
                                    ) ?>

                                    booking<?= (int)$r['appointment_count'] === 1
                                        ? ''
                                        : 's' ?>

                                </span>


                            </div>


                        </div>


                        <!-- =================================
                             ACTIONS
                        ================================== -->

                        <div class="service-manage-actions">


                            <!-- =============================
                                 EDIT
                            ============================== -->

                            <button
                                type="button"
                                class="
                                    btn
                                    light
                                    small
                                    service-edit-btn
                                "
                                data-id="<?= (int)$r['id'] ?>"
                                data-name="<?= e($r['name']) ?>"
                                data-duration="<?= (int)$r['duration_minutes'] ?>"
                                data-fee="<?= e($r['fee']) ?>"
                                data-description="<?= e($r['description']) ?>"
                                data-builder="<?= e(json_encode($serviceBuilders[(int)$r['id']] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
                            >
                                Edit
                            </button>


                            <!-- =============================
                                 ACTIVATE / DEACTIVATE
                            ============================== -->

                            <form method="post">


                                <?= csrf_field() ?>


                                <input
                                    type="hidden"
                                    name="action"
                                    value="toggle"
                                >


                                <input
                                    type="hidden"
                                    name="id"
                                    value="<?= (int)$r['id'] ?>"
                                >


                                <button
                                    type="submit"
                                    class="btn light small"
                                >

                                    <?= $r['status'] === 'active'
                                        ? 'Deactivate'
                                        : 'Activate' ?>

                                </button>


                            </form>


                            <!--
                                DELETE BUTTON REMOVED
                            -->


                        </div>


                    </article>


                <?php endforeach; ?>


                <div
                    class="live-empty"
                    data-live-empty
                    hidden
                >
                    No services match your search or filter.
                </div>


            </div>


        </section>


    </main>


</div>


<!-- =========================================================
     ADD / EDIT SERVICE MODAL
========================================================= -->

<div
    class="service-modal"
    id="serviceModal"
    aria-hidden="true"
>


    <div
        class="service-modal-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="serviceModalTitle"
    >


        <!-- =============================================
             MODAL HEADER
        ============================================== -->

        <div class="service-modal-head">


            <div>


                <div
                    class="eyebrow"
                    id="serviceModalEyebrow"
                >
                    New service
                </div>


                <h2 id="serviceModalTitle">
                    Add service
                </h2>


                <p
                    class="muted"
                    id="serviceModalHelp"
                >
                    Create a service parishioners can book.
                </p>


            </div>


            <button
                type="button"
                class="service-modal-close"
                id="closeServiceModal"
                aria-label="Close"
            >
                ×
            </button>


        </div>


        <!-- =============================================
             ADD / EDIT FORM
        ============================================== -->

        <form
            method="post"
            class="form-grid"
            id="serviceForm"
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
                id="serviceId"
                value="0"
            >


            <!-- SERVICE NAME -->

            <label class="field full">


                Service name


                <input
                    type="text"
                    name="name"
                    id="serviceName"
                    required
                    maxlength="150"
                    placeholder="e.g. Baptism"
                >


            </label>


            <!-- DURATION -->

            <label class="field">


                Duration


                <span class="muted">
                    (minutes)
                </span>


                <input
                    type="number"
                    name="duration_minutes"
                    id="serviceDuration"
                    value="60"
                    min="1"
                    required
                >


            </label>


            <!-- FEE -->

            <label class="field">


                Fee


                <span class="muted">
                    (PHP)
                </span>


                <input
                    type="number"
                    name="fee"
                    id="serviceFee"
                    value="0"
                    min="0"
                    step="0.01"
                    required
                >


            </label>


            <!-- DESCRIPTION -->

            <label class="field full">


                Description


                <textarea
                    name="description"
                    id="serviceDescription"
                    rows="4"
                    placeholder="Briefly describe this parish service."
                ></textarea>


            </label>



            <!-- CUSTOM SECTIONS / FIELDS -->
            <div class="full service-builder-wrap">
                <div class="service-builder-heading">
                    <div>
                        <strong>Booking form sections, cards & custom fields</strong>
                        <div class="muted">Sections become wizard steps. Inside each section, add cards/categories to separate information, then add the fields.</div>
                    </div>
                    <button type="button" class="btn light small" id="addSectionButton">+ Add Section</button>
                </div>
                <div id="sectionsBuilder"></div>
                <div class="builder-empty" id="builderEmpty">No custom sections yet. Click <b>+ Add Section</b> to create one.</div>
            </div>

            <!-- BUTTONS -->

            <div class="modal-actions full">


                <button
                    type="button"
                    class="btn light"
                    id="cancelServiceModal"
                >
                    Cancel
                </button>


                <button
                    type="submit"
                    class="btn"
                    id="serviceSubmit"
                >
                    Add service
                </button>


            </div>


        </form>


    </div>


</div>


<!-- =========================================================
     MODAL JAVASCRIPT
========================================================= -->

<script>

document.addEventListener(
    'DOMContentLoaded',
    function () {

        'use strict';


        /* =================================================
           ELEMENTS
        ================================================= */

        const modal =
            document.getElementById(
                'serviceModal'
            );


        const form =
            document.getElementById(
                'serviceForm'
            );


        const serviceId =
            document.getElementById(
                'serviceId'
            );


        const serviceName =
            document.getElementById(
                'serviceName'
            );


        const serviceDuration =
            document.getElementById(
                'serviceDuration'
            );


        const serviceFee =
            document.getElementById(
                'serviceFee'
            );


        const serviceDescription =
            document.getElementById(
                'serviceDescription'
            );


        const modalTitle =
            document.getElementById(
                'serviceModalTitle'
            );


        const modalEyebrow =
            document.getElementById(
                'serviceModalEyebrow'
            );


        const modalHelp =
            document.getElementById(
                'serviceModalHelp'
            );


        const submitButton =
            document.getElementById(
                'serviceSubmit'
            );


        const addButton =
            document.getElementById(
                'openServiceModal'
            );


        const closeButton =
            document.getElementById(
                'closeServiceModal'
            );


        const cancelButton =
            document.getElementById(
                'cancelServiceModal'
            );



        const sectionsBuilder = document.getElementById('sectionsBuilder');
        const addSectionButton = document.getElementById('addSectionButton');
        const builderEmpty = document.getElementById('builderEmpty');
        let sectionCounter = 0;

        const fieldTypes = [
            ['text','Text'], ['number','Number'], ['phone','Phone Number'],
            ['email','Email'], ['date','Date'], ['time','Time'],
            ['textarea','Textarea'], ['place','Place / Address'],
            ['select','Dropdown / Select'], ['radio','Radio Buttons'],
            ['checkbox','Checkbox'], ['file','File / Image Upload']
        ];

        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>'"]/g, function (c) {
                return {'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c];
            });
        }

        function updateBuilderEmpty() {
            builderEmpty.hidden = sectionsBuilder.children.length > 0;
            [...sectionsBuilder.querySelectorAll('.builder-section-number')].forEach(function (el, i) {
                el.textContent = String(i + 1);
            });
        }

        function fieldTypeOptions(selected) {
            return fieldTypes.map(function (item) {
                return '<option value="' + item[0] + '"' + (item[0] === selected ? ' selected' : '') + '>' + item[1] + '</option>';
            }).join('');
        }

        function addField(sectionEl, categoryEl, data = {}) {
            const sectionIndex = sectionEl.dataset.index;
            const categoryIndex = categoryEl.dataset.index;
            const fieldsEl = categoryEl.querySelector('.builder-fields');
            const fieldIndex = Number(categoryEl.dataset.fieldCounter || 0);
            categoryEl.dataset.fieldCounter = String(fieldIndex + 1);
            const type = data.type || 'text';

            const field = document.createElement('div');
            field.className = 'builder-field';
            field.innerHTML = `
                <label class="field">Field name
                    <input type="text" name="sections[${sectionIndex}][categories][${categoryIndex}][fields][${fieldIndex}][label]" maxlength="150" value="${escapeHtml(data.label || '')}" placeholder="e.g. First name" required>
                </label>
                <label class="field">Field type
                    <select name="sections[${sectionIndex}][categories][${categoryIndex}][fields][${fieldIndex}][type]" class="builder-type">${fieldTypeOptions(type)}</select>
                </label>
                <label class="builder-required">
                    <input type="checkbox" name="sections[${sectionIndex}][categories][${categoryIndex}][fields][${fieldIndex}][required]" value="1" ${data.required ? 'checked' : ''}> Required
                </label>
                <button type="button" class="btn light small builder-remove remove-field">Remove</button>
                <label class="field builder-help-text">Small details <span class="muted">(optional — shown in italic below the field name)</span>
                    <input type="text" name="sections[${sectionIndex}][categories][${categoryIndex}][fields][${fieldIndex}][help_text]" maxlength="255" value="${escapeHtml(data.help_text || '')}" placeholder="e.g. Name of the church or chapel where the baptism took place">
                </label>
                <label class="field builder-options" ${['select','radio'].includes(type) ? '' : 'hidden'}>Choices
                    <input type="text" name="sections[${sectionIndex}][categories][${categoryIndex}][fields][${fieldIndex}][options]" value="${escapeHtml(data.options || '')}" placeholder="Separate choices with commas, e.g. Male, Female">
                </label>`;
            fieldsEl.appendChild(field);

            field.querySelector('.builder-type').addEventListener('change', function () {
                field.querySelector('.builder-options').hidden = !['select','radio'].includes(this.value);
            });
            field.querySelector('.remove-field').addEventListener('click', function () {
                field.remove();
            });
        }

        function addCategory(sectionEl, data = {}) {
            const sectionIndex = sectionEl.dataset.index;
            const categoryIndex = Number(sectionEl.dataset.categoryCounter || 0);
            sectionEl.dataset.categoryCounter = String(categoryIndex + 1);

            const category = document.createElement('div');
            category.className = 'builder-category';
            category.dataset.index = String(categoryIndex);
            category.dataset.fieldCounter = '0';
            category.innerHTML = `
                <div class="builder-category-head">
                    <label class="field">
                        <span class="builder-category-label"><span class="builder-category-badge">C</span> Card / Category</span>
                        <input type="text" name="sections[${sectionIndex}][categories][${categoryIndex}][title]" maxlength="150" value="${escapeHtml(data.title || '')}" placeholder="e.g. Child's Legal Information" required>
                    </label>
                    <label class="field">Small description <span class="muted">(optional)</span>
                        <input type="text" name="sections[${sectionIndex}][categories][${categoryIndex}][subtitle]" maxlength="255" value="${escapeHtml(data.subtitle || '')}" placeholder="e.g. Name and date of birth">
                    </label>
                    <div class="builder-category-actions">
                        <button type="button" class="btn light small builder-remove remove-category">Delete Card</button>
                    </div>
                </div>
                <div class="builder-fields"></div>
                <button type="button" class="btn light small builder-add-field">+ Add Field</button>`;

            sectionEl.querySelector('.builder-categories').appendChild(category);

            category.querySelector('.builder-add-field').addEventListener('click', function () {
                addField(sectionEl, category);
            });
            category.querySelector('.remove-category').addEventListener('click', function () {
                category.remove();
            });

            (data.fields || []).forEach(function (fieldData) {
                addField(sectionEl, category, fieldData);
            });
        }

        function addSection(data = {}) {
            const index = sectionCounter++;
            const section = document.createElement('div');
            section.className = 'builder-section';
            section.dataset.index = String(index);
            section.dataset.categoryCounter = '0';

            section.innerHTML = `
                <div class="builder-section-head">
                    <label class="field">
                        <span class="builder-section-titleline">
                            <span class="builder-section-number">${index + 1}</span>
                            Section / Wizard step
                        </span>
                        <input type="text" name="sections[${index}][title]" maxlength="150" value="${escapeHtml(data.title || '')}" placeholder="e.g. Child & Parents" required>
                    </label>
                    <div class="builder-section-actions">
                        <button type="button" class="btn light small builder-remove remove-section">Delete Section</button>
                    </div>
                </div>

                <div class="builder-categories"></div>

                <button type="button" class="btn light small builder-add-category">
                    + Add Card / Category
                </button>`;

            sectionsBuilder.appendChild(section);

            section.querySelector('.builder-add-category').addEventListener('click', function () {
                addCategory(section);
            });
            section.querySelector('.remove-section').addEventListener('click', function () {
                section.remove();
                updateBuilderEmpty();
            });

            let categories = Array.isArray(data.categories) ? data.categories : [];

            /* Compatibility with builder JSON from the old Section -> Field version. */
            if (!categories.length && Array.isArray(data.fields) && data.fields.length) {
                categories = [{
                    title: 'Information',
                    subtitle: '',
                    fields: data.fields
                }];
            }

            categories.forEach(function (categoryData) {
                addCategory(section, categoryData);
            });

            updateBuilderEmpty();
            return section;
        }

        function resetBuilder(data = []) {
            sectionsBuilder.innerHTML = '';
            sectionCounter = 0;

            (Array.isArray(data) ? data : []).forEach(function (sectionData) {
                addSection(sectionData);
            });

            updateBuilderEmpty();
        }

        addSectionButton.addEventListener('click', function () {
            addSection();
        });

        let lastFocusedElement = null;


        /* =================================================
           OPEN MODAL
        ================================================= */

        function openModal(editButton = null) {


            lastFocusedElement =
                document.activeElement;


            /* =============================================
               EDIT EXISTING SERVICE
            ============================================== */

            if (editButton) {


                serviceId.value =
                    editButton.dataset.id || '0';


                serviceName.value =
                    editButton.dataset.name || '';


                serviceDuration.value =
                    editButton.dataset.duration || '60';


                serviceFee.value =
                    editButton.dataset.fee || '0';


                serviceDescription.value =
                    editButton.dataset.description || '';

                try {
                    resetBuilder(JSON.parse(editButton.dataset.builder || '[]'));
                } catch (error) {
                    resetBuilder([]);
                }


                modalEyebrow.textContent =
                    'Editing service';


                modalTitle.textContent =
                    'Edit service';


                modalHelp.textContent =
                    'Update the service information below.';


                submitButton.textContent =
                    'Save changes';

            }


            /* =============================================
               ADD NEW SERVICE
            ============================================== */

            else {


                form.reset();


                serviceId.value =
                    '0';


                serviceDuration.value =
                    '60';


                serviceFee.value =
                    '0';


                serviceDescription.value =
                    '';

                resetBuilder([]);


                modalEyebrow.textContent =
                    'New service';


                modalTitle.textContent =
                    'Add service';


                modalHelp.textContent =
                    'Create a service parishioners can book.';


                submitButton.textContent =
                    'Add service';

            }


            submitButton.disabled =
                false;


            modal.classList.add(
                'open'
            );


            modal.setAttribute(
                'aria-hidden',
                'false'
            );


            document.body.classList.add(
                'modal-open'
            );


            setTimeout(
                function () {

                    serviceName.focus();

                },
                80
            );

        }


        /* =================================================
           CLOSE MODAL
        ================================================= */

        function closeModal() {


            modal.classList.remove(
                'open'
            );


            modal.setAttribute(
                'aria-hidden',
                'true'
            );


            document.body.classList.remove(
                'modal-open'
            );


            if (
                lastFocusedElement &&
                typeof lastFocusedElement.focus === 'function'
            ) {

                lastFocusedElement.focus();

            }

        }


        /* =================================================
           ADD SERVICE BUTTON
        ================================================= */

        if (addButton) {


            addButton.addEventListener(
                'click',
                function () {

                    openModal();

                }
            );

        }


        /* =================================================
           EDIT SERVICE BUTTONS
        ================================================= */

        document
            .querySelectorAll(
                '.service-edit-btn'
            )
            .forEach(
                function (button) {


                    button.addEventListener(
                        'click',
                        function () {


                            openModal(
                                button
                            );


                        }
                    );


                }
            );


        /* =================================================
           CLOSE BUTTON
        ================================================= */

        if (closeButton) {


            closeButton.addEventListener(
                'click',
                closeModal
            );

        }


        /* =================================================
           CANCEL BUTTON
        ================================================= */

        if (cancelButton) {


            cancelButton.addEventListener(
                'click',
                closeModal
            );

        }


        /* =================================================
           CLICK BLURRED BACKGROUND
        ================================================= */

        modal.addEventListener(
            'click',
            function (event) {


                if (event.target === modal) {

                    closeModal();

                }


            }
        );


        /* =================================================
           ESCAPE KEY
        ================================================= */

        document.addEventListener(
            'keydown',
            function (event) {


                if (
                    event.key === 'Escape' &&
                    modal.classList.contains('open')
                ) {

                    closeModal();

                }


            }
        );


        /* =================================================
           SUBMIT
        ================================================= */

        form.addEventListener(
            'submit',
            function () {


                submitButton.disabled =
                    true;


                if (serviceId.value !== '0') {


                    submitButton.textContent =
                        'Saving changes...';


                } else {


                    submitButton.textContent =
                        'Adding service...';


                }


            }
        );


    }
);

</script>


<!-- =========================================================
     EXISTING GLOBAL JAVASCRIPT
========================================================= -->

<script src="../assets/js/script.js"></script>


</body>

</html>