#!/usr/bin/env bash
SOURCE=$(cd "$(dirname "$0")/.." && pwd)
. "$SOURCE/tests/fakes.sh"
echo watch.sh

setup; healthy
run deploy/watch.sh
ok "says nothing when all is well, or when the app alerts itself" same "$(messages)" 0
rm "$FAKE/health"
run deploy/watch.sh; ok "one failure isn't a problem yet" same "$(messages)" 0
run deploy/watch.sh; ok "two in a row are (AC-71)" same "$(messages)" 1
run deploy/watch.sh; run deploy/watch.sh; ok "it is said once" same "$(messages)" 1
ok "to the chat of the settings" sent 'chat_id=77'
ok "the token is in no argument" not called very-secret-token
ok "the token reaches curl" sent 'bot12345:very-secret-token/sendMessage'
export NOW=$(($(date +%s) + 6 * 3600 + 60)); echo "$NOW" >deploy/.last-backup
run deploy/watch.sh; ok "again after 6 hours" same "$(messages)" 2
healthy
run deploy/watch.sh; ok "and when it is over" same "$(messages)" 3
run deploy/watch.sh; ok "once" same "$(messages)" 3
unset NOW

setup
export NOW=1900000000; echo $NOW >deploy/.last-backup
minutes() { NOW=$((NOW + $1 * 60)); }
for i in 1 2 3 4; do rm -f "$FAKE/health"; run deploy/watch.sh; minutes 5; run deploy/watch.sh; minutes 5; healthy; run deploy/watch.sh; minutes 5; done
ok "a problem that comes and goes: said once, and once that it is over" same "$(messages)" 2
rm "$FAKE/health"; for i in 1 2 3 4 5 6 7 8 9; do run deploy/watch.sh; minutes 5; done
ok "when it came back to stay, it is said after half an hour" same "$(messages)" 3
healthy; run deploy/watch.sh; ok "and that it is over" same "$(messages)" 4
minutes 40; run deploy/watch.sh; rm "$FAKE/health"; run deploy/watch.sh; run deploy/watch.sh
ok "later it is a new problem" same "$(messages)" 5
unset NOW

setup; mkdir deploy/.watch; : >deploy/.watch/app; echo rubbish >deploy/.watch/backup
run deploy/watch.sh; run deploy/watch.sh
ok "an empty or broken note doesn't silence it" same "$(messages)" 1
setup; rm deploy/.last-backup; mkdir -p deploy/.watch; chmod 500 deploy/.watch
NOW=$((1900000000 / 3600 * 3600)) run deploy/watch.sh
ok "a full disk is said" sent "القرص"
NOW=$((1900000000 / 3600 * 3600 + 1800)) run deploy/watch.sh
ok "but not every five minutes" same "$(grep -c القرص "$FAKE/sent")" 1
chmod 700 deploy/.watch

setup; echo '{"status":"down","checks":{"database":"down","redis":"ok","scheduler":"unknown"}}' >"$FAKE/health"
run deploy/watch.sh; run deploy/watch.sh
ok "names what fails" sent database

setup; touch deploy/.lock
run deploy/watch.sh; run deploy/watch.sh; ok "quiet while a release runs" same "$(messages)" 0
touch -t 202001010000 deploy/.lock
run deploy/watch.sh; run deploy/watch.sh; ok "an old lock doesn't count" same "$(messages)" 1

setup; healthy; echo $(($(date +%s) - 27 * 3600)) >deploy/.last-backup
run deploy/watch.sh; run deploy/watch.sh; ok "an old backup is said once" same "$(messages)" 1
date +%s >deploy/.last-backup
run deploy/watch.sh; ok "and when there is a new one" same "$(messages)" 2
setup; healthy; rm deploy/.last-backup
run deploy/watch.sh; ok "no backup at all" same "$(messages)" 1

setup; grep -v ALERT_CHAT_ID deploy/prod.env >deploy/x; mv deploy/x deploy/prod.env; chmod 600 deploy/prod.env
run deploy/watch.sh
ok "without a chat it fails aloud" test $CODE != 0
finish
