#!/usr/bin/env bash
# Builds the production images, starts the whole stack with throwaway secrets and data, and tests it.
# Everything it makes is called udhiyah-smoke and is removed at the end.
set -euo pipefail
cd "$(dirname "$0")/.."

NAME=udhiyah-smoke
PORT=8201
WORK=$(mktemp -d)
export RELEASE=smoke PROJECT=$NAME VOLUMES=$NAME WEB_PORT=$PORT

hex() { openssl rand -hex 32; }
cat >"$WORK/env" <<ENV
APP_URL=https://panel.example.com
APP_KEY=base64:$(openssl rand -base64 32)
DB_ADMIN_PASSWORD=$(hex)
DB_OWNER_PASSWORD=$(hex)
DB_APP_PASSWORD=$(hex)
TELEGRAM_WEBHOOK_PATH=$(hex)
TELEGRAM_WEBHOOK_SECRET=$(hex)
BACKUP_PASSPHRASE=$(hex)
BACKUP_DIR=$WORK/backups
ENV
chmod 600 "$WORK/env"
export ENV_FILE=$WORK/env BACKUP_NOTE=$WORK/last-backup

dc() { docker compose -f deploy/docker-compose.prod.yml --env-file "$WORK/env" "$@"; }
fail() { echo "FAILED: $*" >&2; exit 1; }
step() { echo "- $*"; }

make_volumes() { for v in postgres redis files; do docker volume create "${NAME}_$v" >/dev/null; done; }
remove_all() {
    dc --profile tools down --remove-orphans --timeout 5 >/dev/null 2>&1 || true
    for v in postgres redis files; do docker volume rm "${NAME}_$v" >/dev/null 2>&1 || true; done
}
finish() {
    code=$?
    [ $code -eq 0 ] || dc logs --tail 30 >&2 || true
    remove_all
    rm -rf "${WORK:?}"
    exit $code
}
trap finish EXIT

url="http://127.0.0.1:$PORT"
get() { curl -s -m 10 -H 'X-Forwarded-Proto: https' -H 'X-Forwarded-For: 203.0.113.7' "$@"; }
code_of() { get -o /dev/null -w '%{http_code}' "$@"; }
expect_code() { local got; got=$(code_of "$url$2"); [ "$got" = "$1" ] || fail "$2 answered $got instead of $1"; }
sql_app() { dc exec -T postgres sh -c 'PGPASSWORD=$DB_APP_PASSWORD psql -h 127.0.0.1 -U udhiyah_app -d udhiyah -v ON_ERROR_STOP=1 -Atc "$0"' "$1" 2>&1; }
refused() { local out; out=$(sql_app "$1") && fail "the app role may: $1"; grep -qE 'permission denied|must be owner' <<<"$out" || fail "$1: $out"; }
start() { dc up -d --wait --wait-timeout 120 >/dev/null 2>&1 || fail "a service did not start"; }

step "build"
dc build -q app web
remove_all
make_volumes

step "migrations as the owner, then all services"
dc --profile tools run --rm migrate >"$WORK/migrate.log" 2>&1 || { tail -20 "$WORK/migrate.log"; fail migrations; }
start
owner=$(sql_app "SELECT tableowner FROM pg_tables WHERE tablename = 'users'")
[ "$owner" = udhiyah_owner ] || fail "users belongs to $owner"

step "pages, headers and files"
expect_code 200 /up
get -D "$WORK/headers" -o "$WORK/login.html" "$url/admin/login"
for h in 'HTTP/1.1 200' 'X-Content-Type-Options: nosniff' 'X-Frame-Options: DENY' 'Referrer-Policy: same-origin' 'X-Robots-Tag: noindex, nofollow'; do
    grep -qi "^$h" "$WORK/headers" || fail "the login page lacks: $h"
done
grep -i '^set-cookie' "$WORK/headers" | grep -qi secure || fail "the cookie isn't secure"
for type in css js; do
    file=$(grep -oE "/$type/filament/[^\"'? ]+\.$type" "$WORK/login.html" | head -1)
    [ -n "$file" ] || fail "the login page names no $type file"
    expect_code 200 "$file"
done
for hidden in /.env /.git/config /index.php.bak /storage/logs/laravel.log /composer.json; do expect_code 404 "$hidden"; done
get -o /dev/null -D "$WORK/redirect" -H 'Host: panel.example.com' -H 'X-Forwarded-Host: evil.example' "$url/admin"
grep -qi '^location: https://panel.example.com/admin/login' "$WORK/redirect" || fail "wrong redirect: $(grep -i ^location "$WORK/redirect")"
expect_code 403 /horizon

step "database roles"
refused 'TRUNCATE users'
refused 'DROP TABLE users'
refused 'CREATE TABLE x (id int)'
sql_app "SELECT nextval('operation_numbers')" >/dev/null || fail "operation numbers"
dc exec -T app sh -c 'env' | grep -qE 'OWNER|ADMIN' && fail "the app knows another role's password"
[ -z "$(dc port postgres 5432 2>/dev/null | grep -v '^:0$' || true)" ] || fail "PostgreSQL is published"

step "health"
dc exec -T scheduler php artisan app:heartbeat >/dev/null
health=$(get "$url/health/core")
for part in database redis scheduler; do grep -q "\"$part\":\"ok\"" <<<"$health" || fail "$health"; done

step "preflight"
only_bot_and_user_missing() {
    local out
    out=$(dc exec -T app php artisan app:preflight 2>&1) && fail "preflight passed without a bot and a user"
    [ "$(grep -c WRONG <<<"$out" || true)" = 2 ] && grep -q 'WRONG  The bot has' <<<"$out" && grep -q 'WRONG  There is an active user' <<<"$out" || fail "$out"
}
only_bot_and_user_missing

step "the webhook address is in no log"
path=/telegram/webhook/$(sed -n 's/^TELEGRAM_WEBHOOK_PATH=//p' "$WORK/env")
[ "$(code_of -X POST "$url$path")" != 404 ] || fail "the webhook isn't reached"
dc stop app >/dev/null 2>&1
code_of -X POST "$url$path" >/dev/null || true
expect_code 502 /admin # is logged, so the log is there
start
dc logs web >"$WORK/web.log" 2>&1
grep -q 'GET /admin ' "$WORK/web.log" || fail "no log of web"
grep -q 'telegram/webhook' "$WORK/web.log" && fail "web logs the webhook address: $(grep -m1 telegram/webhook "$WORK/web.log" | cut -c1-90)"

step "workers finish by themselves when they are stopped"
dc exec -T scheduler php artisan schedule:interrupt >/dev/null
for service in horizon scheduler; do
    id=$(dc ps -q $service)
    dc stop --timeout 20 $service >/dev/null 2>&1
    [ "$(docker inspect -f '{{.State.ExitCode}}' "$id")" != 137 ] || fail "$service had to be killed"
done
start

step "files are shared and survive a restart"
dc exec -T horizon sh -c 'echo kept > storage/app/private/smoke.txt'
[ "$(dc exec -T app cat storage/app/private/smoke.txt)" = kept ] || fail "app can't read what horizon wrote"
dc down --timeout 20 >/dev/null 2>&1
start
[ "$(dc exec -T scheduler cat storage/app/private/smoke.txt)" = kept ] || fail "the file is gone"

step "everything is lost, and comes back from the backup (AC-76)"
sql_app "INSERT INTO system_heartbeats (name, beat_at) VALUES ('smoke', now())" >/dev/null || fail "insert"
deploy/backup.sh >"$WORK/backup.log" 2>&1 || { cat "$WORK/backup.log"; fail backup; }
backup=$(ls "$WORK"/backups/udhiyah-*)
remove_all
make_volumes
deploy/restore.sh "$backup" >"$WORK/restore.log" 2>&1 || { cat "$WORK/restore.log"; fail restore; }
start
[ "$(sql_app "SELECT count(*) FROM system_heartbeats WHERE name = 'smoke'")" = 1 ] || fail "the row is gone"
[ "$(dc exec -T app cat storage/app/private/smoke.txt)" = kept ] || fail "the file is gone after the restore"
dc exec -T horizon sh -c 'echo again > storage/app/private/smoke.txt' || fail "a restored file can't be written"
only_bot_and_user_missing
refused 'TRUNCATE users'
deploy/restore.sh "$backup" >"$WORK/restore.log" 2>&1 && fail "a restore over existing data was not refused"

echo "Production stack OK"
