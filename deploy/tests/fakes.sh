# For the tests of the scripts: a copy of deploy/ in a temporary folder, with a docker, git and curl that only
# note their calls. A test decides with files in $FAKE what they answer.
set -uo pipefail
export RETRY_AFTER=0

BASE=$(mktemp -d)
trap 'rm -rf "${BASE:?}"' EXIT
FAILED=0

# A new, empty place for each case.
setup() {
    WORK=$(mktemp -d "$BASE/case.XXXXXX")
    FAKE=$WORK/fake
    CALLS=$WORK/calls
    export FAKE CALLS
    mkdir -p "$WORK/repo" "$FAKE" "$WORK/bin"
    : >"$CALLS"
    mkdir "$WORK/repo/deploy"
    cp -R "$SOURCE"/*.sh "$SOURCE"/*.yml "$SOURCE/prod" "$WORK/repo/deploy/"
    cat >"$WORK/repo/deploy/prod.env" <<'ENV'
WEB_PORT=8200
TELEGRAM_BOT_TOKEN=12345:very-secret-token
ALERT_CHAT_ID=77
BACKUP_PASSPHRASE=very-secret-passphrase
ENV
    chmod 600 "$WORK/repo/deploy/prod.env"
    date +%s >"$WORK/repo/deploy/.last-backup"
    echo new >"$FAKE/head"

    cat >"$WORK/bin/git" <<'SH'
#!/bin/bash
case "$*" in
    *status*) cat "$FAKE/dirty" 2>/dev/null ;;
    *rev-parse*) cat "$FAKE/head" ;;
esac
exit 0
SH
    cat >"$WORK/bin/docker" <<'SH'
#!/bin/bash
echo "RELEASE=${RELEASE:-} docker $*" >>"$CALLS"
# A file named fail-<words> makes the calls that contain the words fail; with a number in it, only that many times.
for f in "$FAKE"/fail-*; do
    [ -e "$f" ] || continue
    if [[ "$*" == *"${f##*/fail-}"* ]]; then
        n=$(cat "$f"); [ -z "$n" ] && exit 1
        [ "$n" -gt 0 ] && { echo $((n - 1)) >"$f"; exit 1; }
    fi
done
# hup-<words>: the terminal is closed during that call.
for f in "$FAKE"/hup-*; do
    [ -e "$f" ] || continue
    if [[ "$*" == *"${f##*/hup-}"* ]]; then rm "$f"; kill -HUP $PPID; exit 1; fi
done
case "$*" in
    *"migrate --force"*) [ ! -e "$FAKE/half" ] || { echo 11 >"$FAKE/migrations"; exit 1; } ;;
    *"FROM migrations"*) cat "$FAKE/migrations" 2>/dev/null || echo 10 ;;
    *migrate:status*) [ ! -e "$FAKE/pending" ] || exit 1 ;;
    *pg_dump*) printf dump ;;
    *"pg_restore --list"*) cat >/dev/null ;;
    *"tar -C /files"*"-cf -"*) printf files ;;
    *"tar -C /files"*) cat >"$FAKE/restored-files" ;;
    *"ls -A /files"*) cat "$FAKE/files" 2>/dev/null ;;
    *"FROM pg_tables"*) cat "$FAKE/tables" 2>/dev/null || echo 0 ;;
    *pg_restore*) cat >"$FAKE/restored-database" ;;
    *"image ls"*) cat "$FAKE/images" 2>/dev/null ;;
esac
exit 0
SH
    cat >"$WORK/bin/curl" <<'SH'
#!/bin/bash
echo "curl $*" >>"$CALLS"
if [[ "$*" == *127.0.0.1* ]]; then
    [ -e "$FAKE/health" ] || exit 7
    cat "$FAKE/health"
else
    cat >>"$FAKE/sent"
    printf 1 >>"$FAKE/messages"
fi
SH
    chmod +x "$WORK/bin/"*
    cd "$WORK/repo" || exit 1
}

run() { PATH="$WORK/bin:$PATH" "$@" >"$WORK/out" 2>&1; CODE=$?; }
healthy() { echo '{"status":"degraded","checks":{"database":"ok","redis":"ok","scheduler":"ok","telegram":"stale","workers":"ok"}}' >"$FAKE/health"; }
messages() { if [ -e "$FAKE/messages" ]; then wc -c <"$FAKE/messages" | tr -d ' '; else echo 0; fi; }

ok() { # what, then a command that has to succeed
    local what=$1; shift
    if "$@" >/dev/null 2>&1; then echo "  ok  $what"; else echo "  FAILED  $what"; sed 's/^/        /' "$WORK/out" "$CALLS" | tail -30; FAILED=1; fi
}
# A process that looks like a running script.
running() { bash -c 'sleep 30; :' "deploy/$1.sh" & OTHER=$!; echo $OTHER >"deploy/.$1.pid"; }
same() { [ "$1" = "$2" ]; }
not() { ! "$@"; }
called() { grep -qF -- "$1" "$CALLS"; }
printed() { grep -qF -- "$1" "$WORK/out"; }
sent() { grep -qF -- "$1" "$FAKE/sent"; }
# The first call that contains $1 comes before the first one that contains $2.
before() { local a b; a=$(grep -nF -- "$1" "$CALLS" | head -1 | cut -d: -f1); b=$(grep -nF -- "$2" "$CALLS" | head -1 | cut -d: -f1); [ -n "$a" ] && [ -n "$b" ] && [ "$a" -lt "$b" ]; }
finish() { [ $FAILED = 0 ] || exit 1; }
