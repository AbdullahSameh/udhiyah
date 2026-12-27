#!/usr/bin/env bash
# Run by cron every 5 minutes, outside the containers: says it when the app is down and can't say so itself.
# Late messages, stopped workers and the like are told by the app (app:monitor), so nobody hears it twice.
set -euo pipefail
. "$(dirname "$0")/common.sh"

STATE=deploy/.watch
NOW=${NOW:-$(date +%s)}
CHAT=$(setting ALERT_CHAT_ID)
TOKEN=$(setting TELEGRAM_BOT_TOKEN)
[ -n "$CHAT" ] && [ -n "$TOKEN" ] || die "ALERT_CHAT_ID and TELEGRAM_BOT_TOKEN are needed in $ENV_FILE."

# A release is running. One that was cut off doesn't count.
[ -z "$(find "$LOCK" -mmin -15 2>/dev/null)" ] || exit 0

CANT_WRITE=no
mkdir -p "$STATE" || CANT_WRITE=yes

# Through standard input: arguments can be seen in the list of processes.
send() {
    printf 'url = "https://api.telegram.org/bot%s/sendMessage"\ndata = "chat_id=%s"\ndata-urlencode = "text=%s"\n' "$TOKEN" "$CHAT" "$1" |
        curl -sf -m 15 -o /dev/null -K -
}

number() { [[ ${1:-} =~ ^[0-9]+$ ]] && echo "$1" || echo 0; }

SAME_WITHIN=1800 # a problem that comes back sooner is the same one

# name, yes or no, how many times in a row it must be wrong, hours until it is said again, text, text when it is over
problem() {
    local file=$STATE/$1 times='' told='' ended='' back='' # how often wrong; when it was said, was over, came back
    if [ -f "$file" ]; then read -r times told ended back <"$file" || true; fi
    times=$(number "$times") told=$(number "$told") ended=$(number "$ended") back=$(number "$back")
    if [ "$ended" -gt 0 ] && [ $((NOW - ended)) -gt $SAME_WITHIN ]; then told=0 ended=0; fi

    if [ "$2" = no ]; then
        times=0
        if [ "$told" -gt 0 ] && [ "$ended" = 0 ]; then
            # Nobody was told that it came back, so nobody has to hear that it is over again.
            if [ "$back" -gt 0 ] || send "✅ $6"; then ended=$NOW back=0; fi
        fi
    else
        times=$((times + 1))
        if [ $times -ge "$3" ]; then
            if [ "$ended" -gt 0 ]; then back=$NOW ended=0; fi
            if [ "$told" = 0 ] || { [ "$back" -gt 0 ] && [ $((NOW - back)) -ge $SAME_WITHIN ]; } || [ $((NOW - told)) -ge $(($4 * 3600)) ]; then
                # Not sent: it is tried again the next time.
                if send "⚠️ $5"; then told=$NOW back=0; fi
            fi
        fi
    fi

    # Through a second file: a full disk must not leave an empty one.
    if ! { echo "$times $told $ended $back" >"$file.new" && mv "$file.new" "$file"; } 2>/dev/null; then CANT_WRITE=yes; fi
}

health=$(curl -s -m 10 "http://127.0.0.1:$(setting WEB_PORT 8200)/health/core" || true)
failing=
for check in database redis scheduler; do
    grep -q "\"$check\":\"ok\"" <<<"$health" || failing="$failing $check"
done
grep -q '"checks"' <<<"$health" || failing=" app"
problem app "$([ -n "$failing" ] && echo yes || echo no)" 2 6 \
    "نظام الأضاحي لا يعمل كما يجب:$failing. رسائل تيليجرام تنتظر 24 ساعة ولا تضيع. افحص السيرفر." \
    "نظام الأضاحي يعمل من جديد."

last=$(cat "$BACKUP_NOTE" 2>/dev/null || echo 0)
problem backup "$([ $((NOW - last)) -gt $((26 * 3600)) ] && echo yes || echo no)" 1 24 \
    "لا توجد نسخة احتياطية حديثة لنظام الأضاحي (أقدم من 26 ساعة). شغّل deploy/backup.sh على السيرفر لترى السبب." \
    "النسخة الاحتياطية تمت."

# Nothing can be noted then, so the clock keeps it to once an hour.
if [ "$CANT_WRITE" = yes ] && [ $((NOW % 3600)) -lt 300 ]; then
    send "⚠️ مراقبة نظام الأضاحي لا تستطيع الكتابة على السيرفر. غالبًا القرص ممتلئ." || true
fi
