#!/usr/bin/env bash
# Deploys one release of Zanix ERP on the server (run as the site's Linux user).
#
#   deploy/deploy.sh <site-root> <git-ref>
#   e.g. deploy/deploy.sh /home/staging.zanixtechnologies.com v1.4.0
#
# Optional environment:
#   ZANIX_UPDATE_ALL=1     move every tenant to this release now (staging);
#                          otherwise tenants stay on their release until they
#                          update from the popup, or the deadline (spec §4.8)
#   ZANIX_NOTES_B64=...    release notes (Markdown, base64) from the GitHub release
#   ZANIX_RELEASE_URL=...  the GitHub release page
#   ZANIX_BUILD=/tmp/...tgz  the React screens' build (public/build, made by CI:
#                          the server has no Node); required
#
# Layout under <site-root>:
#   releases/<time>-<sha>/   one checkout per release (last 5 kept)
#   shared/.env, shared/storage/   kept across releases
#   current -> releases/...  the web root is current/public
#
# Releases run side by side (spec §4.8): older folders stay while tenants use
# them, and bootstrap/release-router.php sends those tenants there. Central
# migrations are additive, so older releases keep working with them.
set -euo pipefail

ROOT=${1:?site root}
REF=${2:?git ref}
BUILD=${ZANIX_BUILD:-}
[ -n "$BUILD" ] && [ -r "$BUILD" ] || { echo "Missing the React build (ZANIX_BUILD=$BUILD): the release workflow makes it and copies it to the server." >&2; exit 1; }
REPO=${ZANIX_REPO:-git@github.com:zanixtech/zanix-erp.git}
PHP=${ZANIX_PHP:-/usr/local/lsws/lsphp84/bin/php}
COMPOSER=${ZANIX_COMPOSER:-/usr/bin/composer}

cd "$ROOT"
mkdir -p releases shared/storage/{app/public,app/mpdf,framework/{cache,sessions,views},logs}
[ -f shared/.env ] || { echo "Missing $ROOT/shared/.env; create it first." >&2; exit 1; }

STAMP=$(date +%Y%m%d%H%M%S)
TMP="releases/.incoming-$STAMP"
git clone --quiet --depth 1 --branch "$REF" "$REPO" "$TMP"
SHA=$(git -C "$TMP" rev-parse --short HEAD)
NAME="$STAMP-$SHA"
RELEASE="releases/$NAME"
mv "$TMP" "$RELEASE"
tar -xzf "$BUILD" -C "$RELEASE/public"   # public/build: the React screens
[ -f "$RELEASE/public/build/manifest.json" ] || { echo "The React build has no manifest.json." >&2; exit 1; }

# A tag (v1.4.0) is the version; anything else is the VERSION file plus the commit.
if [[ "$REF" =~ ^v[0-9] ]]; then VERSION="${REF#v}"; else VERSION="$(cat "$RELEASE/VERSION")+$SHA"; fi
echo "$VERSION" > "$RELEASE/VERSION"
echo "Release $RELEASE ($REF, version $VERSION)"

grep -q '^ZANIX_RELEASES_ROOT=' shared/.env || printf '\nZANIX_RELEASES_ROOT=%s\n' "$ROOT" >> shared/.env
export ASSET_URL="/r/$NAME"   # cached into this release's config: its pages ask for its own assets

cd "$RELEASE"
rm -rf storage .env
ln -s "$ROOT/shared/storage" storage
ln -s "$ROOT/shared/.env" .env

"$PHP" "$COMPOSER" install --no-dev --no-interaction --prefer-dist --optimize-autoloader --quiet
"$PHP" artisan migrate --force
"$PHP" artisan zanix:translations:scan

# /r/<release>/ links to every kept release's public folder (assets of tenants still on older ones).
mkdir -p public/r
for dir in "$ROOT"/releases/*/; do
  d=$(basename "$dir"); ln -sfn "../../../$d/public" "public/r/$d"
done
"$PHP" artisan optimize

NOTES=""
if [ -n "${ZANIX_NOTES_B64:-}" ]; then NOTES=$(mktemp); echo "$ZANIX_NOTES_B64" | base64 -d > "$NOTES"; fi
"$PHP" artisan zanix:release:register ${NOTES:+--notes-file="$NOTES"} ${ZANIX_RELEASE_URL:+--url="$ZANIX_RELEASE_URL"}
[ -n "$NOTES" ] && rm -f "$NOTES"
# Tenants on no kept release (or all, with ZANIX_UPDATE_ALL) are migrated now; the router's map keeps the others where they are.
"$PHP" artisan zanix:release:prepare --current="$NAME" ${ZANIX_UPDATE_ALL:+--all}

cd "$ROOT"
ln -sfn "$RELEASE" current.new && mv -T current.new current
"$PHP" current/artisan queue:restart

# Keep the last 5 releases, and every release a tenant still runs.
IN_USE=$("$PHP" current/artisan zanix:release:in-use)
for dir in $(ls -1d releases/*/ | sort | head -n -5); do
  d=$(basename "$dir")
  grep -qxF "$d" <<< "$IN_USE" || rm -rf "releases/$d"
done
# PHP keeps compiled code in memory, every release's its own. Left running through many releases, it answered
# at half the speed (2027-01-01). So this site's web PHP (only this user's) is stopped once no page is being
# answered (then only its parent process is left); the web server starts a fresh one on the next page.
refresh_php() {
  local pids wait
  for wait in $(seq 1 150); do
    pids=$(pgrep -u "$(id -u)" -x lsphp || true)
    [ -n "$pids" ] || { echo "Web PHP was not running; the next page starts a fresh one."; return 0; }
    if [ "$(wc -l <<< "$pids")" -eq 1 ]; then
      kill -TERM "$pids" 2>/dev/null || true
      echo "Web PHP refreshed."
      return 0
    fi
    sleep 0.2
  done
  echo "Web PHP was busy for 30 seconds and was left running; the next release refreshes it."
}
refresh_php || true   # never fails a release that is already in place
echo "Deployed $SHA"
