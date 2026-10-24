#!/usr/bin/env bash
# Deploys one release of Zanix ERP on the server (run as the site's Linux user).
#
#   deploy/deploy.sh <site-root> <git-ref>
#   e.g. deploy/deploy.sh /home/staging.zanixtechnologies.com main
#
# Layout under <site-root>:
#   releases/<time>-<sha>/   one checkout per release (last 5 kept)
#   shared/.env, shared/storage/   kept across releases
#   current -> releases/...  the web root is current/public
#
# Migrations are additive (spec §4.8), so they run before the switch and the
# old release keeps working until "current" moves.
set -euo pipefail

ROOT=${1:?site root}
REF=${2:?git ref}
REPO=${ZANIX_REPO:-git@github.com:petrichor-494/zanix-erp.git}
PHP=${ZANIX_PHP:-/usr/local/lsws/lsphp84/bin/php}
COMPOSER=${ZANIX_COMPOSER:-/usr/bin/composer}

cd "$ROOT"
mkdir -p releases shared/storage/{app/public,app/mpdf,framework/{cache,sessions,views},logs}
[ -f shared/.env ] || { echo "Missing $ROOT/shared/.env; create it first." >&2; exit 1; }

STAMP=$(date +%Y%m%d%H%M%S)
TMP="releases/.incoming-$STAMP"
git clone --quiet --depth 1 --branch "$REF" "$REPO" "$TMP"
SHA=$(git -C "$TMP" rev-parse --short HEAD)
RELEASE="releases/$STAMP-$SHA"
mv "$TMP" "$RELEASE"
echo "Release $RELEASE ($REF)"

cd "$RELEASE"
rm -rf storage .env
ln -s "$ROOT/shared/storage" storage
ln -s "$ROOT/shared/.env" .env

"$PHP" "$COMPOSER" install --no-dev --no-interaction --prefer-dist --optimize-autoloader --quiet
"$PHP" artisan migrate --force
"$PHP" artisan tenants:migrate --force
"$PHP" artisan zanix:metadata:sync
"$PHP" artisan zanix:accounting:setup --quiet
"$PHP" artisan zanix:translations:scan
"$PHP" artisan filament:assets
"$PHP" artisan optimize

cd "$ROOT"
ln -sfn "$RELEASE" current.new && mv -T current.new current
"$PHP" current/artisan queue:restart

# Keep the last 5 releases.
ls -1d releases/*/ | sort | head -n -5 | xargs -r rm -rf
echo "Deployed $SHA"
