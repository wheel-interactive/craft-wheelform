#!/usr/bin/env bash
# Creates a throwaway Craft 5 site with this plugin installed, used by the test suite.
#
#   tests/setup-site.sh /tmp/wheelform-site
#
# Everything in the target folder and the target database is replaced.
# Settings (environment variables): DB_DRIVER, DB_SERVER, DB_PORT, DB_DATABASE, DB_USER,
# DB_PASSWORD, MAIL_HOST, MAIL_PORT, SITE_URL.
set -euo pipefail

SITE=${1:?Usage: tests/setup-site.sh <folder>}
PLUGIN=$(cd "$(dirname "$0")/.." && pwd)
URL=${SITE_URL:-http://127.0.0.1:8899}

if [ -e "$SITE" ] && [ ! -e "$SITE/.wheelform-test-site" ]; then
    echo "$SITE exists and was not created by this script." >&2
    exit 1
fi
rm -rf "$SITE"

composer create-project "craftcms/craft:^5.0" "$SITE" --no-install --no-scripts --no-interaction --quiet
cd "$SITE"
touch .wheelform-test-site
mv composer.json.default composer.json

cat > .env <<ENV
CRAFT_APP_ID=wheelform-tests-${DB_DATABASE:-wheelform_test}
CRAFT_ENVIRONMENT=dev
CRAFT_SECURITY_KEY=wheelform-tests-only
CRAFT_DB_DRIVER=${DB_DRIVER:-mysql}
CRAFT_DB_SERVER=${DB_SERVER:-127.0.0.1}
CRAFT_DB_PORT=${DB_PORT:-3306}
CRAFT_DB_DATABASE=${DB_DATABASE:-wheelform_test}
CRAFT_DB_USER=${DB_USER:-root}
CRAFT_DB_PASSWORD=${DB_PASSWORD:-}
CRAFT_DEV_MODE=true
CRAFT_ALLOW_ADMIN_CHANGES=true
CRAFT_RUN_QUEUE_AUTOMATICALLY=false
MAIL_HOST=${MAIL_HOST:-127.0.0.1}
MAIL_PORT=${MAIL_PORT:-1025}
PRIMARY_SITE_URL=$URL
ENV

# Real environment variables win over .env, which could point the next steps to another database.
while read -r name; do unset "$name"; done < <(compgen -e | grep -E '^(CRAFT|DB|MAIL)_' || true)

composer config repositories.wheelform "{\"type\": \"path\", \"url\": \"$PLUGIN\", \"options\": {\"symlink\": true}}"
composer config minimum-stability dev
composer config prefer-stable true
composer config allow-plugins true
composer require "craftcms/cms:^5.0" "wheel-interactive/craft-wheelform:*" "vlucas/phpdotenv:*" --no-interaction --no-progress --no-scripts --quiet -W
composer require --dev "phpunit/phpunit:^11.5" "guzzlehttp/guzzle:*" --no-interaction --no-progress --no-scripts --quiet

mkdir -p web/uploads templates
cp "$PLUGIN"/tests/site/views/*.twig templates/

php craft db/drop-all-tables --interactive=0
php craft install/craft --interactive=0 --email=admin@example.com --username=admin --password=wheelform-test-1 \
    --site-name=Wheelform --site-url="$URL" --language=en
php craft project-config/set system.edition pro --force
php craft plugin/install wheelform --interactive=0
php "$PLUGIN/tests/site/seed.php"
php craft project-config/write

echo "Site ready. Start it with: cd $SITE && PHP_CLI_SERVER_WORKERS=4 php -S ${URL#*//} -t web $PLUGIN/tests/site/router.php"
