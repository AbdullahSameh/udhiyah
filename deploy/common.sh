# Read by the scripts beside it. They work from the root of the checkout.
cd "$(dirname "${BASH_SOURCE[0]}")/.."

ENV_FILE=${ENV_FILE:-deploy/prod.env}
LOCK=deploy/.lock
BACKUP_NOTE=${BACKUP_NOTE:-deploy/.last-backup}

die() { echo "$*" >&2; exit 1; }

[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing. Copy it from deploy/prod.env.example."
[ "$(ls -lL "$ENV_FILE" | cut -c5-10)" = "------" ] || die "Others can read $ENV_FILE. Run: chmod 600 $ENV_FILE"

# One value of the settings file, which is never run as a script. The second argument is used when it is empty.
setting() {
    local value
    value=$(sed -n "s/^$1=//p" "$ENV_FILE" | tail -1)
    printf '%s' "${value:-${2:-}}"
}

# RELEASE and PROJECT come from whoever calls it.
dc() { docker compose -f deploy/docker-compose.prod.yml --env-file "$ENV_FILE" "$@"; }

FILES_VOLUME=${VOLUMES:-$(setting VOLUMES udhiyah)}_files

# Runs a command beside the receipts. Only an image that is on the server anyway.
with_files() { docker run --rm -i --network none -v "$FILES_VOLUME:/files$1" postgres:17 "${@:2}"; }

# One run of a script at a time. A note left by a run that was cut off doesn't count.
only_one() {
    local file=deploy/.$1.pid pid
    if ! (set -C; echo $$ >"$file") 2>/dev/null; then
        pid=$(cat "$file" 2>/dev/null || true)
        if [ -n "$pid" ] && ps -p "$pid" -o args= 2>/dev/null | grep -q "$1\.sh"; then die "$1.sh is running already."; fi
        echo $$ >"$file"
    fi
}
