#!/usr/bin/env bash
SOURCE=$(cd "$(dirname "$0")/.." && pwd)
. "$SOURCE/tests/fakes.sh"
echo "backup.sh, restore.sh"

files() { ls deploy/backups 2>/dev/null | grep -c '^udhiyah-.*\.tar\.enc$'; }
remote() { touch "$WORK/rclone.conf"; printf 'BACKUP_REMOTE=store:udhiyah\nRCLONE_CONFIG_DIR=%s\n' "$WORK" >>deploy/prod.env; }

setup; rm deploy/.last-backup
run deploy/backup.sh
ok "succeeds" same $CODE 0
ok "writes one file" same "$(files)" 1
ok "nothing else is left" same "$(ls -A deploy/backups | wc -l | tr -d ' ')" 1
ok "it is encrypted" not grep -qa dump deploy/backups/udhiyah-*
ok "only its owner can read it" same "$(ls -l deploy/backups | grep enc | cut -c1-10)" "-rw-------"
ok "checks the dump" called "pg_restore --list"
ok "notes the time" test -s deploy/.last-backup
ok "says that there is no copy outside" printed "only on this server"
ok "the passphrase is in no argument" not called very-secret-passphrase

FILE=$(ls deploy/backups/udhiyah-*)
run deploy/restore.sh "$FILE"
ok "a restore succeeds on an empty system" same $CODE 0
ok "the database comes back" same "$(cat "$FAKE/restored-database")" dump
ok "the files come back" same "$(cat "$FAKE/restored-files")" files
rm "$FAKE/restored-database"
echo 12 >"$FAKE/tables"
run deploy/restore.sh "$FILE"
ok "a restore over tables is refused (AC-76)" test $CODE = 1 -a ! -e "$FAKE/restored-database"
rm "$FAKE/tables"; echo receipts >"$FAKE/files"
run deploy/restore.sh "$FILE"
ok "a restore over receipts is refused" test $CODE = 1 -a ! -e "$FAKE/restored-database"
rm "$FAKE/files"; sed 's/very-secret-passphrase/another/' deploy/prod.env >deploy/x; mv deploy/x deploy/prod.env; chmod 600 deploy/prod.env
run deploy/restore.sh "$FILE"
ok "a wrong passphrase changes nothing" test $CODE = 1 -a ! -e "$FAKE/restored-database"

for words in pg_dump "pg_restore --list" "-cf -"; do
    setup; rm deploy/.last-backup; mkdir deploy/backups; touch deploy/backups/udhiyah-20260101-000000.tar.enc; : >"$FAKE/fail-$words"
    run deploy/backup.sh
    ok "when '$words' fails: code 1, no note" test $CODE = 1 -a ! -e deploy/.last-backup
    ok "when '$words' fails: the old file stays, and nothing half done" same "$(ls -A deploy/backups)" udhiyah-20260101-000000.tar.enc
done

setup; mkdir deploy/backups
for i in 1 2 3 4 5 6 7 8; do touch "deploy/backups/udhiyah-2026010$i-000000.tar.enc"; done; touch deploy/backups/mine.txt
run deploy/backup.sh
ok "keeps the newest 7" test "$(files)" = 7 -a ! -e deploy/backups/udhiyah-20260102-000000.tar.enc -a -e deploy/backups/udhiyah-20260103-000000.tar.enc
ok "leaves other files alone" test -e deploy/backups/mine.txt

setup; remote
run deploy/backup.sh
ok "copies to the place outside" called "copy /backups/udhiyah-"
ok "removes only its own old files there" called "delete store:udhiyah --min-age 30d --include udhiyah-*.tar.enc"
ok "copies before it removes" before "copy /backups" "delete store:udhiyah"

setup; remote; rm deploy/.last-backup; : >"$FAKE/fail-copy "
run deploy/backup.sh
ok "a failed copy: code 1, no note, the local file stays" test $CODE = 1 -a "$(files)" = 1 -a ! -e deploy/.last-backup
ok "a failed copy removes nothing outside" not called "delete store"

setup; printf 'BACKUP_REMOTE=store:udhiyah\n' >>deploy/prod.env
run deploy/backup.sh
ok "a place outside without its settings is refused at once" test $CODE = 1 -a -n "$(grep RCLONE_CONFIG_DIR "$WORK/out")" -a ! -s "$CALLS"

setup; mkdir -p deploy/backups/.work.cutoff; echo plain >deploy/backups/.work.cutoff/database.dump
run deploy/backup.sh
ok "what a cut off backup left is removed" not test -e deploy/backups/.work.cutoff
setup; running backup; mkdir -p deploy/backups/.work.other
run deploy/backup.sh
ok "a second backup is refused and leaves the first alone" test $CODE = 1 -a -d deploy/backups/.work.other -a ! -s "$CALLS"
kill $OTHER
setup; echo 1 >"$FAKE/fail--cf -"
run deploy/backup.sh
ok "a receipt saved meanwhile: read again" same $CODE 0

setup; grep -v PASSPHRASE deploy/prod.env >deploy/x; mv deploy/x deploy/prod.env; chmod 600 deploy/prod.env
run deploy/backup.sh
ok "without a passphrase nothing is written" test $CODE = 1 -a "$(files)" = 0
finish
