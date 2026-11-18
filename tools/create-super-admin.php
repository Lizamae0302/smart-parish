<?php
declare(strict_types=1);

/**
 * One-time setup: adds the "super_admin" role and creates the super administrator account.
 *
 * Run from the command line (XAMPP example):
 *   C:\xampp\php\php.exe C:\xampp\htdocs\YOUR_PROJECT\tools\create-super-admin.php
 *
 * It refuses to run from a web browser so nobody can create a super admin remotely.
 * Delete or move this file after use.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this script from the command line only.');
}

require __DIR__ . '/../config/db.php';   // provides $pdo

function ask(string $label): string {
    echo $label . ': ';
    return trim((string)fgets(STDIN));
}

/* 1) Make sure users.role can store "super_admin". */
$col  = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch(PDO::FETCH_ASSOC);
$type = (string)($col['Type'] ?? '');

if (stripos($type, 'enum(') === 0 && stripos($type, "'super_admin'") === false) {
    preg_match_all("/'([^']+)'/", $type, $m);
    $values  = array_merge($m[1], ['super_admin']);
    $list    = implode(',', array_map([$pdo, 'quote'], $values));
    $null    = ($col['Null'] ?? 'NO') === 'NO' ? 'NOT NULL' : 'NULL';
    $default = $col['Default'] !== null ? ' DEFAULT ' . $pdo->quote((string)$col['Default']) : '';
    $pdo->exec("ALTER TABLE users MODIFY role ENUM($list) $null$default");
    echo "Added 'super_admin' to the users.role column.\n";
} elseif (preg_match('/^varchar\((\d+)\)/i', $type, $m) && (int)$m[1] < 11) {
    $pdo->exec('ALTER TABLE users MODIFY role VARCHAR(30) NOT NULL');
    echo "Enlarged the users.role column.\n";
}

/* 2) Collect details. */
echo "\nCreate the SUPER ADMINISTRATOR account\n--------------------------------------\n";
$first   = ask('First name');
$middle  = ask('Middle name (optional, press Enter to skip)');
$last    = ask('Last name');
$email   = strtolower(ask('Email address'));
$contact = preg_replace('/\s+/', '', ask('Contact number (09XXXXXXXXX)'));
$pass    = ask('Password (min 8 chars, 1 uppercase, 1 special character)');

$errors = [];
if (strlen($first) < 2 || strlen($last) < 2)                 $errors[] = 'Enter a valid first and last name.';
if (!filter_var($email, FILTER_VALIDATE_EMAIL))              $errors[] = 'Enter a valid email address.';
if (!preg_match('/^09\d{9}$/', $contact))                    $errors[] = 'Contact number must be 11 digits starting with 09.';
if (strlen($pass) < 8 || !preg_match('/[A-Z]/', $pass) || !preg_match('/[^A-Za-z0-9]/', $pass))
                                                             $errors[] = 'Password needs 8+ characters, an uppercase letter and a special character.';

$check = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
$check->execute([$email]);
if ($check->fetch()) $errors[] = 'That email is already registered. To promote an existing account instead, run: UPDATE users SET role=\'super_admin\' WHERE email=\'' . $email . '\';';

if ($errors) {
    echo "\nNot created:\n - " . implode("\n - ", $errors) . "\n";
    exit(1);
}

/* 3) Create the account. */
$full = trim($first . ' ' . ($middle !== '' ? $middle . ' ' : '') . $last);

$pdo->prepare(
    "INSERT INTO users
        (first_name, middle_name, last_name, full_name, email, contact_number,
         address, birthday, gender, password, role, status)
     VALUES (?, ?, ?, ?, ?, ?, 'Parish Administration', '1900-01-01', 'Other', ?, 'super_admin', 'active')"
)->execute([
    $first,
    $middle !== '' ? $middle : null,
    $last,
    $full,
    $email,
    $contact,
    password_hash($pass, PASSWORD_DEFAULT),
]);

echo "\nSuper administrator created: $full <$email>\n";
echo "You can now sign in. Delete tools/create-super-admin.php when finished.\n";