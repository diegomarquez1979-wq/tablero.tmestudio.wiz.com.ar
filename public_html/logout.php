<?php
declare(strict_types=1);
require __DIR__ . '/_boot.php';
require TM_APP . '/src/bootstrap.php';
TM\Auth::logout();
header('Location: login.php');
