#!/bin/sh
# Browser regression, end to end: build the front end, start the PHP server on a throw-away database, run chromium against it.
# Pre-release step (composer browser-test). Needs docker, a network with PostgreSQL and a PHP 8.5 image with pdo_pgsql.
# Environment: CMS_BROWSER_NET (docker network), CMS_BROWSER_PHP_IMAGE, CMS_BROWSER_DB_HOST, CMS_BROWSER_DB_USER, CMS_BROWSER_DB_PASS, CMS_BROWSER_DB, CMS_BROWSER_PHP_ARGS (extra `docker run` arguments of the PHP container, for example a mount
# of the neighbour bundles when vendor/ links to them).
set -eu
cd "$(dirname "$0")/../.."
NET=${CMS_BROWSER_NET:-saabcity2_default}
IMG=${CMS_BROWSER_PHP_IMAGE:-saabcity2-php:latest}
HOST=${CMS_BROWSER_DB_HOST:-db} USR=${CMS_BROWSER_DB_USER:-saabcity} PASS=${CMS_BROWSER_DB_PASS:-saabcity} DB=${CMS_BROWSER_DB:-cms_browser_regression}
NAME=cms-browser
php_run() { docker run --rm -v "$PWD":/b -w /b --network "$NET" -e H="$HOST" -e U="$USR" -e P="$PASS" -e D="$DB" "$IMG" php -r "$1"; }
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; php_run '$p=new PDO("pgsql:host=".getenv("H").";dbname=postgres",getenv("U"),getenv("P")); $p->exec("DROP DATABASE IF EXISTS ".getenv("D"));' || true; }
trap cleanup EXIT
docker run --rm -v "$PWD":/b -w /b/tests/Browser node:24-alpine sh -c 'npm ci --no-audit --no-fund && npx vite build'
cleanup
php_run '$p=new PDO("pgsql:host=".getenv("H").";dbname=postgres",getenv("U"),getenv("P")); $p->exec("CREATE DATABASE ".getenv("D"));'
docker run -d --name "$NAME" -v "$PWD":/b -w /b --network "$NET" \
  ${CMS_BROWSER_PHP_ARGS:-} -e "CMS_BUNDLE_TEST_DB_URL=postgresql://$USR:$PASS@$HOST:5432/$DB?serverVersion=18&charset=utf8" "$IMG" php -S 0.0.0.0:8099 tests/Browser/server.php >/dev/null
docker run --rm -v "$PWD":/b -w /b/tests/Browser --network "$NET" -e CMS_BROWSER_URL=http://$NAME:8099 -e CHROMIUM=/usr/bin/chromium-browser node:24-alpine \
  sh -c 'apk add --no-cache chromium >/dev/null && node regression.mjs'
