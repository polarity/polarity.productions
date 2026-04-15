<?php
require __DIR__ . '/lib/src/auth.php';
logout();
header('Location: ./');
exit;
