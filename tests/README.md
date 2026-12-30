# Tests

The tests run against a real Craft 5 site over HTTP. They need PHP 8.2 or later, Composer, MySQL or PostgreSQL, and [Mailpit](https://mailpit.axllent.org/) on its default ports.

```shell
# 1. Create a throwaway site. The database is wiped!
DB_DRIVER=mysql DB_DATABASE=wheelform_test DB_USER=root DB_PASSWORD=root tests/setup-site.sh /tmp/wheelform-site

# 2. Start it
cd /tmp/wheelform-site && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8899 -t web /path/to/wheelform/tests/site/router.php

# 3. PHP tests, always from the site folder
cd /tmp/wheelform-site && vendor/bin/phpunit -c /path/to/wheelform/phpunit.xml

# 4. Browser tests, with @playwright/test installed
npx playwright test -c tests/browser/playwright.config.js
```

The plugin is symlinked into the site, so changes are picked up right away. Run `php craft migrate/all` in the site after adding a migration.
