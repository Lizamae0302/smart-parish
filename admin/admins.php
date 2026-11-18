<?php
declare(strict_types=1);

require '../config/db.php';
require '../config/auth.php';

require_role('admin', 'login.php');   // regular admins are already blocked from this page by config/permissions.php
require_super_admin();                // second lock: only the super_admin role may continue

$u      = current_user();
$errors = [];

/* ---------- Validation helpers ---------- */
function strong_password(string $p): bool
{
    return strlen($p) >= 8 && preg_match('/[A-Z]/', $p) && preg_match('/[^A-Za-z0-9]/', $p);
}

function allowed_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL)
        && preg_match('/^[A-Z0-9._%+-]+@(gmail\.com|yahoo\.com|outlook\.com)$/i', $email);
}

function full_name(string $first, string $middle, string $last): string
{
    return trim($first . ' ' . ($middle !== '' ? $middle . ' ' : '') . $last);
}

/* =========================================================
   ADMINISTRATOR ACCOUNT ACTIONS
   (these only ever touch accounts whose role is 'admin';
    super admin accounts cannot be edited or deactivated here)
   ========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = $_POST['action'] ?? 'create';

    /* CREATE ADMINISTRATOR */
    if ($action === 'create') {
        $first   = normalize_person_name($_POST['first_name'] ?? '');
        $middle  = normalize_person_name($_POST['middle_name'] ?? '');
        $last    = normalize_person_name($_POST['last_name'] ?? '');
        $email   = strtolower(trim($_POST['email'] ?? ''));
        $contact = preg_replace('/\s+/', '', trim($_POST['contact_number'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        if (strlen($first) < 2) $errors[] = 'Enter a valid first name.';
        if (strlen($last) < 2)  $errors[] = 'Enter a valid last name.';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        } elseif (!allowed_email($email)) {
            $errors[] = 'Email must use @gmail.com, @yahoo.com, or @outlook.com.';
        }

        if (!preg_match('/^09\d{9}$/', $contact)) $errors[] = 'Contact number must be exactly 11 digits and start with 09.';
        if (!strong_password($password))          $errors[] = 'Password must be at least 8 characters with an uppercase letter and a special character.';
        if ($password !== $confirm)               $errors[] = 'Passwords do not match.';

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $check->execute([$email]);
        if ($check->fetch()) $errors[] = 'That email address is already registered.';

        if (!$errors) {
            $full = full_name($first, $middle, $last);

            try {
                $pdo->prepare(
                    "INSERT INTO users
                        (first_name, middle_name, last_name, full_name, email, contact_number,
                         address, birthday, gender, password, role, status)
                     VALUES (?, ?, ?, ?, ?, ?, 'Parish Administration', '1900-01-01', 'Other', ?, 'admin', 'active')"
                )->execute([
                    $first,
                    $middle !== '' ? $middle : null,
                    $last,
                    $full,
                    $email,
                    $contact,
                    password_hash($password, PASSWORD_DEFAULT),
                ]);

                log_activity($pdo, $u['id'], 'Created administrator account', $full . ' (' . $email . ')');
                flash('success', 'Administrator account created successfully.');
                redirect('admins.php');
            } catch (PDOException $e) {
                $errors[] = $e->getCode() === '23000'
                    ? 'That email address is already registered.'
                    : 'Unable to create the administrator account.';
            }
        }
    }

    /* CHANGE PASSWORD ONLY */
    elseif ($action === 'change_password') {
        $id       = (int)($_POST['id'] ?? 0);
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        if ($id < 1) $errors[] = 'Invalid administrator account.';
        if (!strong_password($password)) $errors[] = 'New password must contain at least 8 characters, one uppercase letter and one special character.';
        if ($password !== $confirm)      $errors[] = 'New passwords do not match.';

        if (!$errors) {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
            $stmt->execute([$id]);
            if (!$stmt->fetch()) $errors[] = 'Administrator account not found.';
        }

        if (!$errors) {
            try {
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ? AND role = 'admin'")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);

                log_activity($pdo, $u['id'], 'Changed administrator password', 'Administrator account #' . $id);
                flash('success', 'Administrator password changed successfully. Sign in with the new password next time.');
                redirect('admins.php');
            } catch (Throwable $e) {
                $errors[] = 'Unable to save the new administrator password. Please try again.';
            }
        }
    }

    /* UPDATE ADMINISTRATOR */
    elseif ($action === 'update') {
        $id      = (int)($_POST['id'] ?? 0);
        $first   = normalize_person_name($_POST['first_name'] ?? '');
        $middle  = normalize_person_name($_POST['middle_name'] ?? '');
        $last    = normalize_person_name($_POST['last_name'] ?? '');
        $email   = strtolower(trim($_POST['email'] ?? ''));
        $contact = preg_replace('/\s+/', '', trim($_POST['contact_number'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        if ($id < 1) $errors[] = 'Invalid administrator account.';
        if (strlen($first) < 2 || strlen($last) < 2) $errors[] = 'Enter valid first and last names.';
        if (!allowed_email($email))                  $errors[] = 'Use a valid Gmail, Yahoo or Outlook address.';
        if (!preg_match('/^09\d{9}$/', $contact))    $errors[] = 'Contact number must contain 11 digits starting with 09.';
        if ($password !== '' && !strong_password($password)) $errors[] = 'New password requires 8 characters, an uppercase letter and a special character.';
        if ($password !== $confirm)                  $errors[] = 'New passwords do not match.';

        $check = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
        $check->execute([$id]);
        if (!$check->fetch()) $errors[] = 'Administrator account not found.';

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
        $check->execute([$email, $id]);
        if ($check->fetch()) $errors[] = 'Email address is already registered.';

        if (!$errors) {
            $full = full_name($first, $middle, $last);

            $sql    = 'UPDATE users SET first_name = ?, middle_name = ?, last_name = ?, full_name = ?, email = ?, contact_number = ?';
            $params = [$first, $middle !== '' ? $middle : null, $last, $full, $email, $contact];

            if ($password !== '') {
                $sql     .= ', password = ?';
                $params[] = password_hash($password, PASSWORD_DEFAULT);
            }

            $sql     .= " WHERE id = ? AND role = 'admin'";
            $params[] = $id;

            try {
                $pdo->prepare($sql)->execute($params);

                log_activity(
                    $pdo,
                    $u['id'],
                    'Updated administrator account',
                    $full . ' (' . $email . ')' . ($password !== '' ? ' [password changed]' : '')
                );

                flash('success', 'Administrator information updated successfully.');
                redirect('admins.php');
            } catch (PDOException $e) {
                $errors[] = 'Unable to update administrator information.';
            }
        }
    }

    /* ACTIVATE OR DEACTIVATE ADMINISTRATOR */
    elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);

        if ($id === (int)$u['id']) {
            $errors[] = 'You cannot deactivate your own signed-in account.';
        } elseif ($id > 0) {
            $pdo->prepare("UPDATE users SET status = IF(status = 'active', 'inactive', 'active') WHERE id = ? AND role = 'admin'")
                ->execute([$id]);

            log_activity($pdo, $u['id'], 'Changed administrator status', 'Admin user #' . $id);
            flash('success', 'Administrator status updated.');
            redirect('admins.php');
        }
    }
}

/* =========================================================
   PAGE DATA
   ========================================================= */

$success = flash('success');
$flashError = flash('error');
if ($flashError) $errors[] = $flashError;

$admins = $pdo->query(
    "SELECT id, first_name, middle_name, last_name, full_name, email, contact_number, status, created_at
     FROM users
     WHERE role = 'admin'
     ORDER BY created_at DESC"
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrators</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=20261013-admin-bible-header">

    <style>
        /* Layout */
        @media (min-width: 901px) {
            .admin-account-grid { display: grid !important; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) !important; gap: 20px !important; align-items: start !important; }
            .admin-create-card, .admin-list-card { min-width: 0 !important; }
            .admin-name-grid { display: grid !important; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) !important; gap: 14px !important; }
        }

        .admin-create-card .field, .admin-edit-modal .field { display: flex; flex-direction: column; gap: 7px; margin: 0; min-width: 0; line-height: 1.35; }
        .admin-create-card .field input, .admin-edit-modal .field input { box-sizing: border-box; display: block; flex: none; width: 100%; height: 46px; min-height: 46px; margin: 0; border-radius: 11px; }
        .admin-create-card .admin-name-grid, .admin-edit-modal .admin-name-grid { gap: 15px; margin-bottom: 15px; }
        .admin-create-card .admin-name-grid { align-items: end; }
        .admin-create-card .field { justify-content: flex-end; }
        .admin-create-card .field-help { display: block; margin-top: 3px; }

        /* Account action controls */
        .admin-account-controls { display: flex !important; flex-direction: column !important; align-items: flex-end !important; gap: 9px !important; min-width: 190px !important; }
        .admin-account-buttons { display: flex; flex-direction: row; flex-wrap: nowrap; align-items: center; justify-content: flex-end; gap: 8px; width: 100%; }
        .admin-account-buttons > .btn, .admin-account-buttons .admin-account-action > .btn { width: auto !important; min-width: 0 !important; min-height: 36px; padding: 8px 12px; white-space: nowrap; }
        .admin-account-buttons .admin-account-action { width: auto !important; margin: 0 !important; }
        .admin-account-badges { width: 100%; justify-content: flex-end; }

        /* Edit modal */
        .admin-edit-modal[hidden] { display: none !important; }
        .admin-edit-modal { position: fixed; inset: 0; z-index: 9999; display: grid; place-items: center; padding: 16px; background: rgba(19, 28, 43, 0.65); }
        .admin-edit-dialog { width: min(100%, 570px); max-height: 90dvh; overflow: auto; padding: 26px; background: #fffaf5; border-radius: 20px; box-shadow: 0 24px 65px #0003; }
        .admin-edit-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; }
        .admin-edit-head h2 { margin: 0; }
        .admin-edit-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 10px; margin-top: 20px; }

        /* Header */
        body.admin-dashboard-mobile .topbar { display: flex !important; align-items: flex-start !important; justify-content: space-between !important; flex-wrap: wrap !important; gap: 16px 24px !important; }
        body.admin-dashboard-mobile .topbar .dashboard-heading { position: static !important; display: flex !important; flex: 1 1 300px !important; flex-direction: column !important; align-items: flex-start !important; min-width: 0 !important; }
        body.admin-dashboard-mobile .dashboard-heading .eyebrow { margin-bottom: 4px; }
        body.admin-dashboard-mobile .dashboard-heading h1 { position: static !important; margin: 0 0 8px !important; color: #FFFEFA; }

        /* Bible verse (light colours so it reads on the dark banner) */
        body.admin-dashboard-mobile .dashboard-bible-verse { position: static !important; display: flex !important; align-items: center !important; justify-content: flex-start !important; flex-wrap: wrap !important; gap: 4px 7px !important; width: auto !important; max-width: 100% !important; margin: 0 0 24px !important; padding: 0 !important; background: transparent !important; border: 0 !important; box-shadow: none !important; line-height: 1.5 !important; }
        body.admin-dashboard-mobile .verse-ornament { display: inline-block !important; flex-shrink: 0 !important; color: #c49a4a !important; font-size: 14px !important; }
        body.admin-dashboard-mobile .verse-quote { display: inline !important; color: #E9DFCB !important; font-family: Georgia, "Times New Roman", serif !important; font-size: 14px !important; font-style: italic !important; line-height: 1.5 !important; }
        body.admin-dashboard-mobile .verse-reference { display: inline !important; color: #E7CF82 !important; font-size: 13px !important; font-weight: 600 !important; white-space: nowrap !important; }
        body.admin-dashboard-mobile .topbar > div:last-child { position: static !important; flex-shrink: 0 !important; }

        @media (max-width: 900px) { .admin-account-grid { display: grid !important; grid-template-columns: minmax(0, 1fr) !important; } }
        @media (max-width: 760px) {
            .admin-account-controls { align-items: flex-start !important; width: 100% !important; min-width: 0 !important; }
            .admin-account-badges, .admin-account-buttons { justify-content: flex-start; }
            .admin-account-buttons { flex-wrap: wrap; }
            .admin-account-buttons .admin-account-action, .admin-account-buttons .admin-account-action > .btn { width: auto !important; }
        }
        @media (max-width: 600px) {
            .admin-edit-dialog { padding: 19px; }
            .admin-edit-actions .btn { flex: 1; }
            .admin-edit-modal .admin-name-grid { grid-template-columns: minmax(0, 1fr) !important; }
            body.admin-dashboard-mobile .topbar .dashboard-heading { flex: 1 1 100% !important; width: 100% !important; }
            body.admin-dashboard-mobile .topbar > div:last-child { width: 100% !important; }
        }
    </style>
</head>

<body data-live-role="admin" data-live-page="admins" class="admin-dashboard-mobile">
<div class="shell">

    <?php include 'includes/sidebar.php'; ?>

    <main class="main">

        <!-- HEADER -->
        <header class="topbar">
            <div class="dashboard-heading">
                <div class="eyebrow">Super Administrator</div>
                <h1>Administrators</h1>

                <div class="dashboard-bible-verse">
                    <span class="verse-ornament" aria-hidden="true">✦</span>
                    <span class="verse-quote">“The joy of the LORD is your strength.”</span>
                    <span class="verse-reference">— Nehemiah 8:10</span>
                </div>
            </div>

            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                <a class="btn light" href="dashboard.php">← Back to dashboard</a>
            </div>
        </header>

        <?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
        <?php if ($errors): ?><div class="alert error"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

        <div class="admin-account-grid">

            <!-- CREATE ADMINISTRATOR -->
            <section class="card admin-create-card">
                <div class="admin-card-heading">
                    <div>
                        <div class="eyebrow">New account</div>
                        <h2>Add administrator</h2>
                    </div>
                    <p class="muted">
                        Administrators can manage schedules, appointments, bookings, resources and messages.
                        They cannot open super-admin-only pages.
                    </p>
                </div>

                <form method="post" autocomplete="off" id="adminCreateForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="create">

                    <div class="admin-name-grid">
                        <label class="field">First name
                            <input name="first_name" required minlength="2" maxlength="80" autocomplete="given-name" value="<?= e($_POST['first_name'] ?? '') ?>" placeholder="First name">
                        </label>
                        <label class="field">Middle name (optional)
                            <input name="middle_name" maxlength="80" autocomplete="additional-name" value="<?= e($_POST['middle_name'] ?? '') ?>" placeholder="Middle name">
                        </label>
                    </div>

                    <div class="admin-name-grid">
                        <label class="field">Last name
                            <input name="last_name" required minlength="2" maxlength="80" autocomplete="family-name" value="<?= e($_POST['last_name'] ?? '') ?>" placeholder="Last name">
                        </label>
                        <label class="field">Contact number
                            <input type="tel" name="contact_number" required inputmode="numeric" minlength="11" maxlength="11" pattern="09[0-9]{9}" title="Enter exactly 11 digits starting with 09" placeholder="09XXXXXXXXX" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,11)" value="<?= e($_POST['contact_number'] ?? '') ?>">
                        </label>
                    </div>

                    <label class="field">Email address
                        <input type="email" name="email" required autocomplete="email" pattern="[A-Za-z0-9._%+\-]+@(gmail\.com|yahoo\.com|outlook\.com)" title="Use a Gmail, Yahoo, or Outlook email address" placeholder="name@gmail.com" value="<?= e($_POST['email'] ?? '') ?>">
                        <small class="field-help">Gmail, Yahoo, or Outlook accounts only.</small>
                    </label>

                    <div class="admin-name-grid">
                        <label class="field">Password
                            <input type="password" name="password" required minlength="8" pattern="(?=.*[A-Z])(?=.*[^A-Za-z0-9]).{8,}" title="At least 8 characters with 1 uppercase letter and 1 special character" autocomplete="new-password" placeholder="Create password">
                        </label>
                        <label class="field">Confirm password
                            <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password" placeholder="Repeat password">
                        </label>
                    </div>

                    <div class="password-rules">
                        <span>8+ characters</span>
                        <span>1 uppercase letter</span>
                        <span>1 special character</span>
                    </div>

                    <div class="admin-create-actions">
                        <button class="btn" type="submit">Create administrator</button>
                    </div>
                </form>
            </section>

            <!-- ADMINISTRATOR LIST -->
            <section class="card admin-list-card" data-live-scope>

                <div class="section-head admin-list-heading">
                    <div>
                        <div class="eyebrow">Access list</div>
                        <h2>Administrator accounts</h2>
                    </div>
                    <span class="admin-total"><?= count($admins) ?> <?= count($admins) === 1 ? 'account' : 'accounts' ?></span>
                </div>

                <div class="live-filter-bar admin-filter-bar">
                    <label class="field live-search-field">
                        <span>Search</span>
                        <input type="search" data-live-search placeholder="Name, email or phone...">
                    </label>

                    <label class="field">
                        <span>Status</span>
                        <select data-live-filter="status">
                            <option value="">All statuses</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </label>

                    <button type="button" class="btn light" data-live-clear>Clear</button>
                    <span class="live-filter-meta" data-live-count></span>
                </div>

                <div data-live-list class="admin-account-list">
                    <div data-live-empty class="live-empty" hidden>No administrator accounts match your search.</div>

                    <?php foreach ($admins as $a): ?>
                        <article
                            class="admin-account-row"
                            data-live-item
                            data-status="<?= e(strtolower($a['status'])) ?>"
                            data-search="<?= e(strtolower($a['full_name'] . ' ' . $a['email'] . ' ' . $a['contact_number'])) ?>"
                        >
                            <div class="admin-account-main">
                                <div class="admin-account-title"><strong><?= e($a['full_name']) ?></strong></div>
                                <div class="admin-account-contact">
                                    <span><?= e($a['email']) ?></span>
                                    <span><?= e($a['contact_number'] ?: 'No contact number') ?></span>
                                </div>
                                <small class="muted">Added <?= e(date('M j, Y', strtotime($a['created_at']))) ?></small>
                            </div>

                            <div class="admin-account-controls">
                                <div class="admin-account-badges">
                                    <span class="badge"><?= e(ucfirst($a['status'])) ?></span>
                                </div>

                                <div class="admin-account-buttons">
                                    <button
                                        type="button"
                                        class="btn light small"
                                        data-admin-edit
                                        data-id="<?= (int)$a['id'] ?>"
                                        data-first="<?= e($a['first_name'] ?? '') ?>"
                                        data-middle="<?= e($a['middle_name'] ?? '') ?>"
                                        data-last="<?= e($a['last_name'] ?? '') ?>"
                                        data-email="<?= e($a['email']) ?>"
                                        data-contact="<?= e($a['contact_number'] ?? '') ?>"
                                    >Edit</button>

                                    <form method="post" class="admin-account-action">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                        <button class="btn light small" type="submit">
                                            <?= $a['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>

        <!-- EDIT ADMINISTRATOR MODAL -->
        <div class="admin-edit-modal" id="adminEditModal" hidden role="dialog" aria-modal="true" aria-labelledby="adminEditTitle">
            <section class="admin-edit-dialog">

                <div class="admin-edit-head">
                    <h2 id="adminEditTitle">Edit administrator</h2>
                    <button type="button" class="btn light small" data-close-admin-edit aria-label="Close">✕</button>
                </div>

                <p class="muted">Update account information. Leave password fields blank to keep the current password.</p>

                <form method="post" id="adminEditForm" autocomplete="off">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" value="">

                    <div class="admin-name-grid">
                        <label class="field">First name<input name="first_name" required minlength="2" maxlength="80"></label>
                        <label class="field">Middle name (optional)<input name="middle_name" maxlength="80"></label>
                    </div>

                    <div class="admin-name-grid">
                        <label class="field">Last name<input name="last_name" required minlength="2" maxlength="80"></label>
                        <label class="field">Contact number<input name="contact_number" type="tel" required pattern="09[0-9]{9}" minlength="11" maxlength="11" inputmode="numeric"></label>
                    </div>

                    <label class="field">Email address<input name="email" type="email" required></label>

                    <hr>
                    <h3>Change password (optional)</h3>

                    <div class="admin-name-grid">
                        <label class="field">New password<input name="password" type="password" autocomplete="new-password" placeholder="Leave blank to keep password"></label>
                        <label class="field">Confirm new password<input name="confirm_password" type="password" autocomplete="new-password" placeholder="Repeat new password"></label>
                    </div>

                    <div class="admin-edit-actions">
                        <button class="btn light" type="button" data-close-admin-edit>Cancel</button>
                        <button class="btn light" type="submit" name="action" value="change_password" formnovalidate id="adminPasswordSubmit">Update password</button>
                        <button class="btn" type="submit">Save changes</button>
                    </div>
                </form>
            </section>
        </div>

    </main>
</div>

<script src="../assets/js/script.js"></script>

<script>
const editModal = document.getElementById('adminEditModal');
const editForm  = document.getElementById('adminEditForm');

function closeAdminEdit() {
    editModal.hidden = true;
    document.body.style.overflow = '';
}

document.querySelectorAll('[data-admin-edit]').forEach(button => {
    button.addEventListener('click', () => {
        const fields = { id: 'id', first: 'first_name', middle: 'middle_name', last: 'last_name', email: 'email', contact: 'contact_number' };

        Object.entries(fields).forEach(([dataKey, fieldName]) => {
            editForm.elements[fieldName].value = button.dataset[dataKey] || '';
        });

        editForm.elements.password.value = '';
        editForm.elements.confirm_password.value = '';

        editModal.hidden = false;
        document.body.style.overflow = 'hidden';
        editForm.elements.first_name.focus();
    });
});

document.querySelectorAll('[data-close-admin-edit]').forEach(b => b.addEventListener('click', closeAdminEdit));
editModal.addEventListener('click', e => { if (e.target === editModal) closeAdminEdit(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && !editModal.hidden) closeAdminEdit(); });

editForm.addEventListener('submit', event => {
    const submitter = event.submitter;
    const password  = editForm.elements.password.value;
    const confirm   = editForm.elements.confirm_password.value;

    if (submitter && submitter.value === 'change_password') {
        if (password.length < 8 || !/[A-Z]/.test(password) || !/[^A-Za-z0-9]/.test(password) || password !== confirm) {
            event.preventDefault();
            alert('Enter a new password of at least 8 characters with an uppercase letter and special character, and confirm it correctly.');
        }
        return;
    }

    if (password !== confirm) {
        event.preventDefault();
        editForm.elements.confirm_password.setCustomValidity('Passwords do not match.');
        editForm.elements.confirm_password.reportValidity();
    } else {
        editForm.elements.confirm_password.setCustomValidity('');
    }
});

editForm.elements.confirm_password.addEventListener('input', () => {
    editForm.elements.confirm_password.setCustomValidity('');
});

/* Create administrator: password confirmation */
const adminForm = document.getElementById('adminCreateForm');

if (adminForm) {
    adminForm.addEventListener('submit', function (event) {
        const password = this.elements.password;
        const confirm  = this.elements.confirm_password;

        if (password.value !== confirm.value) {
            event.preventDefault();
            confirm.setCustomValidity('Passwords do not match.');
            confirm.reportValidity();
        } else {
            confirm.setCustomValidity('');
        }
    });

    adminForm.elements.confirm_password.addEventListener('input', function () {
        this.setCustomValidity(this.value === adminForm.elements.password.value ? '' : 'Passwords do not match.');
    });
}
</script>

<script src="../assets/js/password-eye.js?v=20261013-admin-header"></script>
</body>
</html>