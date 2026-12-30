<?php

// Router for PHP's built-in server: files are served as they are, everything else goes to Craft.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($_SERVER['DOCUMENT_ROOT'] . $path)) {
    return false;
}

// Craft limits login attempts by address, the tests log in often
if (str_ends_with($path, '/users/login')) {
    $_SERVER['REMOTE_ADDR'] = '127.' . random_int(1, 254) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
