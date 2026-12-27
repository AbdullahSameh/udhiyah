#!/usr/bin/env bash
# Puts the version of this checkout into operation. The system stops for about a minute. Best run inside tmux.
#   deploy/release.sh           after `git pull`
#   deploy/release.sh --back    the version before, only when no tables changed since
set -euo pipefail
. "$(dirname "$0")/common.sh"

NOTE=deploy/.release
KEEP_IMAGES=3

noted() { [ -f "$NOTE" ] && sed -n "s/^$1=//p" "$NOTE" || true; }
note() { printf 'current=%s\nprevious=%s\ntables_changed=%s\n' "$1" "$2" "$3" >"$NOTE"; }
step() { echo "- $*"; }

OLD=$(noted current)
PREVIOUS=$(noted previous)
WEB_PORT=$(setting WEB_PORT 8200)

only_one release
unlock() { rm -f "$LOCK" deploy/.release.pid; }
trap unlock EXIT

start() { RELEASE=$1 dc up -d --wait --wait-timeout 180 "${@:2}"; }

if [ "${1:-}" = "--back" ]; then
    [ -n "$PREVIOUS" ] || die "There is no version to go back to."
    [ "$(noted tables_changed)" = no ] || die "The tables changed with $OLD, so $PREVIOUS can't work with them. Fix it with a new release."
    touch "$LOCK"
    step "back to $PREVIOUS"
    start "$PREVIOUS" --remove-orphans
    note "$PREVIOUS" "" no
    echo "Running: $PREVIOUS"
    exit 0
fi
[ -z "${1:-}" ] || die "Use no argument, or --back."

[ -z "$(git status --porcelain --untracked-files=no)" ] || die "Files of this checkout were changed. A release must be exactly what is in Git."
RELEASE=$(git rev-parse --short HEAD)
export RELEASE

# The old version goes on, and the script ends.
go_back() {
    if [ -n "$OLD" ]; then
        step "starting $OLD again"
        start "$OLD" || echo "ATTENTION: $OLD doesn't start either." >&2
    fi
    die "The release failed: $*"
}

applied() { dc exec -T postgres psql -U postgres -d udhiyah -Atc "SELECT count(*) FROM migrations" 2>/dev/null || true; }

# Each migration undoes itself when it fails, but not the ones before it.
migration_failed() {
    if [ "$(applied)" != "$APPLIED" ]; then
        [ -z "$OLD" ] || note "$OLD" "$PREVIOUS" yes
        echo "ATTENTION: some of the changes to the tables were made and others not, so $OLD may not work with them." >&2
        echo "Release a fix soon. Everything as it was before is in the newest file of the backups:" >&2
        ls -t "$(setting BACKUP_DIR deploy/backups)"/udhiyah-*.tar.enc 2>/dev/null | head -1 >&2 || true
    fi
    go_back "$*"
}

# The terminal was closed, or somebody pressed Ctrl-C.
STAGE=before
interrupted() {
    trap '' INT TERM HUP
    exec >>deploy/.release.log 2>&1 # nobody may be there to read it
    date
    case $STAGE in
        before) die "Interrupted. Nothing was changed." ;;
        stopped) go_back "interrupted" ;;
        migrating)
            docker stop "$MIGRATE" || true
            migration_failed "interrupted while changing the tables" ;;
        starting)
            [ $CHANGES_TABLES = yes ] || go_back "interrupted while starting"
            note "$RELEASE" "$KEEP" yes
            start "$RELEASE" --remove-orphans || die "ATTENTION: $RELEASE doesn't start."
            die "Interrupted, but $RELEASE runs." ;;
        running) exit 1 ;;
    esac
}
trap interrupted INT TERM HUP

step "building $RELEASE, the old version goes on"
dc build app web || die "The release failed: it can't be built. Nothing was changed."
dc up -d --wait postgres redis

CHANGES_TABLES=no
MIGRATE=${PROJECT:-udhiyah-prod}-migrate
KEEP=$PREVIOUS
[ "$OLD" = "$RELEASE" ] || KEEP=$OLD
dc run --rm migrate php artisan migrate:status --pending=1 >/dev/null 2>&1 || CHANGES_TABLES=yes

touch "$LOCK" # watch.sh stays quiet
step "stopping"
STAGE=stopped
# Otherwise it goes on with what it does every ten seconds until the minute is over.
dc exec -T scheduler php artisan schedule:interrupt >/dev/null 2>&1 || true
dc stop scheduler || go_back "the scheduler doesn't stop"
dc stop horizon || go_back "horizon doesn't stop"
dc stop app || go_back "the app doesn't stop"

if [ $CHANGES_TABLES = yes ]; then
    if [ -n "$OLD" ]; then
        step "backup"
        deploy/backup.sh || go_back "no backup, so the tables were not touched"
    fi
    step "changing the tables"
    APPLIED=$(applied)
    STAGE=migrating
    dc run --rm --name "$MIGRATE" migrate php artisan migrate --force || migration_failed "the migration"
fi

STAGE=starting
step "starting"
if ! start "$RELEASE" --remove-orphans; then
    [ $CHANGES_TABLES = yes ] || go_back "$RELEASE doesn't start"
    note "$RELEASE" "$KEEP" yes
    die "ATTENTION: $RELEASE doesn't start, and the tables changed already. Look at the log: docker compose logs"
fi
note "$RELEASE" "$KEEP" "$([ "$OLD" = "$RELEASE" ] && [ $CHANGES_TABLES = no ] && noted tables_changed || echo $CHANGES_TABLES)"

STAGE=running

CODE=0
step "checking the settings"
dc exec -T app php artisan app:preflight || { echo "ATTENTION: $RELEASE runs, but a setting above is WRONG."; CODE=1; }
curl -s -m 10 "http://127.0.0.1:$WEB_PORT/health/core" || true
echo

# Only our own images, and never one that --back may need.
for image in udhiyah-app udhiyah-web; do
    docker image ls "$image" --format '{{.Tag}}' | awk 'NR > '$KEEP_IMAGES | while read -r tag; do
        case "$tag" in "$RELEASE" | "$KEEP") ;; *) docker image rm "$image:$tag" >/dev/null 2>&1 || true ;; esac
    done
done

echo "Running: $RELEASE"
exit $CODE
