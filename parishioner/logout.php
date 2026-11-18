//parishioner/logout.php
<?php
require_once __DIR__ . '/../config/auth.php';
logout_user();
redirect('../index.php');
