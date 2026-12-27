#!/usr/bin/env bash
SOURCE=$(cd "$(dirname "$0")/.." && pwd)
. "$SOURCE/tests/fakes.sh"
echo release.sh

released() { printf 'current=old\nprevious=older\ntables_changed=%s\n' "${1:-no}" >deploy/.release; }

setup; released; touch "$FAKE/pending"
run deploy/release.sh
ok "succeeds" same $CODE 0
ok "builds before it stops anything" before "build app web" "stop"
ok "stops the scheduler, then the workers" before "stop scheduler" "stop horizon"
ok "tells the scheduler to finish before it stops it" before "schedule:interrupt" "stop scheduler"
ok "stops the workers before the app" before "stop horizon" "stop app"
ok "makes a backup after stopping" before "stop app" "pg_dump"
ok "makes the backup before the migrations" before "pg_dump" "migrate --force"
ok "starts after the migrations" before "migrate --force" "--remove-orphans"
ok "checks the settings" called "app:preflight"
ok "notes the release" grep -q '^current=new$' deploy/.release
ok "notes the one before" grep -q '^previous=old$' deploy/.release
ok "notes that tables changed" grep -q '^tables_changed=yes$' deploy/.release
ok "leaves no lock" not test -e deploy/.lock

setup; released
run deploy/release.sh
ok "without new migrations none is run" not called "migrate --force"
ok "without new migrations the tables didn't change" grep -q '^tables_changed=no$' deploy/.release

setup; released; : >"$FAKE/fail-build"
run deploy/release.sh
ok "a failed build ends with 1" same $CODE 1
ok "a failed build stops nothing" not called " stop "
ok "a failed build notes nothing" grep -q '^current=old$' deploy/.release

setup; released; touch "$FAKE/pending"; : >"$FAKE/fail-migrate --force"
run deploy/release.sh
ok "a failed migration ends with 1" same $CODE 1
ok "a failed migration starts the old release" grep -q '^RELEASE=old .* up -d' "$CALLS"
ok "a failed migration never starts the new one" not grep -q '^RELEASE=new .*--remove-orphans' "$CALLS"
ok "a failed migration notes nothing" grep -q '^current=old$' deploy/.release
ok "a failed migration leaves no lock" not test -e deploy/.lock

setup; released; touch "$FAKE/pending"; : >"$FAKE/fail-pg_dump"
run deploy/release.sh
ok "a failed backup starts the old release" grep -q '^RELEASE=old .* up -d' "$CALLS"
ok "a failed backup means no migration" not called "migrate --force"
ok "a failed backup ends with 1" same $CODE 1

setup; released; echo 1 >"$FAKE/fail---remove-orphans"
run deploy/release.sh
ok "a release that doesn't start: the old one comes back" grep -q '^RELEASE=old .* up -d' "$CALLS"
ok "a release that doesn't start ends with 1" same $CODE 1

setup; released; touch "$FAKE/pending"; echo 1 >"$FAKE/fail---remove-orphans"
run deploy/release.sh
ok "after changed tables the old release isn't started" not grep -q '^RELEASE=old .* up -d' "$CALLS"
ok "after changed tables the new release is noted" grep -q '^current=new$' deploy/.release

setup; released; : >"$FAKE/fail-app:preflight"
run deploy/release.sh
ok "a wrong setting is said (AC-74)" printed "ATTENTION"
ok "a wrong setting ends with 1, and the release runs" test $CODE = 1 -a -n "$(grep current=new deploy/.release)"

setup; released; echo " M backend/x.php" >"$FAKE/dirty"
run deploy/release.sh
ok "changed files are refused" test $CODE = 1 -a ! -s "$CALLS"
setup; chmod 644 deploy/prod.env
run deploy/release.sh
ok "settings that others can read are refused" test $CODE = 1 -a ! -s "$CALLS"
setup; rm deploy/prod.env
run deploy/release.sh
ok "missing settings are refused" test $CODE = 1 -a ! -s "$CALLS"

setup; touch "$FAKE/pending"
run deploy/release.sh
ok "the first release works" test $CODE = 0
ok "the first release has nothing to back up" not called pg_dump

setup; released; touch "$FAKE/pending" "$FAKE/half"
run deploy/release.sh
ok "half of the migrations: ends with 1 and says so" test $CODE = 1 -a -n "$(grep 'ATTENTION' "$WORK/out")"
ok "half of the migrations: names the backup" printed "deploy/backups/udhiyah-"
ok "half of the migrations: notes that tables changed" grep -q '^tables_changed=yes$' deploy/.release
ok "half of the migrations: the old version is still the current one" grep -q '^current=old$' deploy/.release
run deploy/release.sh --back
ok "half of the migrations: going back is refused" same $CODE 1

for words in "stop horizon" "stop app"; do
    setup; released; touch "$FAKE/pending" "$FAKE/hup-$words"
    run deploy/release.sh
    ok "closed terminal at '$words': the old version starts" grep -q '^RELEASE=old .* up -d' "$CALLS"
    ok "closed terminal at '$words': no migration, no lock" test -z "$(grep 'migrate --force' "$CALLS")" -a ! -e deploy/.lock
done
setup; released; touch "$FAKE/pending" "$FAKE/hup-build"
run deploy/release.sh
ok "closed terminal while building: nothing stops" not called " stop "
setup; released; touch "$FAKE/pending" "$FAKE/hup-migrate --force"
run deploy/release.sh
ok "closed terminal while migrating: waits for its end, then the old version starts" before "docker stop" "up -d --wait --wait-timeout"
setup; released; touch "$FAKE/pending" "$FAKE/hup---remove-orphans"
run deploy/release.sh
ok "closed terminal while starting: the new version is started, because the tables changed" same "$(grep -c '^RELEASE=new .*--remove-orphans' "$CALLS")" 2
ok "closed terminal while starting: noted" grep -q '^current=new$' deploy/.release

setup; released; running release; touch deploy/.lock
run deploy/release.sh
ok "a second release is refused" test $CODE = 1 -a ! -s "$CALLS"
ok "a second release leaves the lock of the first" test -e deploy/.lock -a -e deploy/.release.pid
kill $OTHER
run deploy/release.sh
ok "a release that was cut off blocks nothing" same $CODE 0

setup; released; printf 'new\nold\nolder\nthree\ntwo\n' >"$FAKE/images"
run deploy/release.sh
ok "removes images older than the last three" called "image rm udhiyah-app:three"
ok "keeps the current one and the one before" not grep -qE 'image rm udhiyah-(app|web):(new|old|older)$' "$CALLS"

setup; released
run deploy/release.sh --back
ok "going back starts the one before" grep -q '^RELEASE=older .* up -d' "$CALLS"
ok "going back is noted" grep -q '^current=older$' deploy/.release
setup; released yes
run deploy/release.sh --back
ok "going back over changed tables is refused" test $CODE = 1 -a ! -s "$CALLS"
setup
run deploy/release.sh --back
ok "going back from nothing is refused" test $CODE = 1 -a ! -s "$CALLS"
finish
