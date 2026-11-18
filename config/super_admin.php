<?php
declare(strict_types=1);

// config/super_admin.php

/*
 | Super Administrator access for admin/admins.php
 |
 | IMPORTANT: Keep only a password HASH here, never the readable password.
 | Default temporary password: ParishSuper!2026
 | Change it immediately with:
 |   php tools/change-super-password.php
 |
 | The helper will safely replace the hash in this file.
 */
return [
    'password_hash' => '$2y$10$9q.Lmc/iJAZlGsYH/mxPMuS/4GfLt7dpUo4UtWcF4Kdb1EZkPDbFy',
];