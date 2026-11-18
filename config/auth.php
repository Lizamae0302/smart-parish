<?php
declare(strict_types=1);

// config/auth.php

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/permissions.php';   // roles + page permissions (super_admin / admin)

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function login_user(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id'            => (int)$u['id'],
        'full_name'     => $u['full_name'],
        'email'         => $u['email'],
        'role'          => $u['role'],
        'status'        => $u['status'] ?? 'active',
        'profile_image' => $u['profile_image'] ?? null,
    ];
}

function require_role(string $role, string $login): void
{
    $user = $_SESSION['user'] ?? null;

    if (!$user) {
        redirect($login);
    }

    $actual = (string)($user['role'] ?? '');

    // A super admin may open every page that asks for the "admin" role.
    $allowed = $actual === $role || ($role === 'admin' && $actual === 'super_admin');

    if (!$allowed) {
        redirect($login);
    }

    // Regular admins are blocked from super-admin-only pages (see config/permissions.php).
    if ($role === 'admin') {
        enforce_admin_page_access($user);
    }
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}