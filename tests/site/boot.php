<?php

// Boots Craft from the test site, the current folder.
if (!is_file(getcwd() . '/.wheelform-test-site')) {
    fwrite(STDERR, "Run this from a site created with tests/setup-site.sh.\n");
    exit(1);
}

// Real environment variables win over the .env file of the site, and could point to another database.
foreach (array_keys(getenv()) as $name) {
    if (preg_match('/^(CRAFT|DB|MAIL)_/', $name)) {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
}

require getcwd() . '/bootstrap.php';

return require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
