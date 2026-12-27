#!/usr/bin/env bash
# One encrypted file with the whole database and all receipts, here and at a place outside this server.
# Run by cron every night, and by release.sh before it changes tables. Read back with restore.sh.
set -euo pipefail
. "$(dirname "$0")/common.sh"

KEEP_HERE=7
KEEP_OUTSIDE=30d
RCLONE=rclone/rclone:1
export RELEASE=${RELEASE:-backup} # Compose wants one, and none is started

DIR=$(setting BACKUP_DIR "$PWD/deploy/backups")
REMOTE=$(setting BACKUP_REMOTE)
PASSPHRASE=$(setting BACKUP_PASSPHRASE)
[ -n "$PASSPHRASE" ] || die "BACKUP_PASSPHRASE is needed in $ENV_FILE."

RCLONE_DIR=$(setting RCLONE_CONFIG_DIR)
[ -z "$REMOTE" ] || [ -f "$RCLONE_DIR/rclone.conf" ] || die "BACKUP_REMOTE is set, but RCLONE_CONFIG_DIR in $ENV_FILE names no folder with an rclone.conf."

only_one backup
umask 077
mkdir -p "$DIR"
rm -rf "${DIR:?}"/.work.* # not encrypted, left by a run that was cut off
WORK=$(mktemp -d "$DIR/.work.XXXXXX")
trap 'rm -rf "${WORK:?}"; rm -f deploy/.backup.pid' EXIT
NAME=udhiyah-$(date +%Y%m%d-%H%M%S).tar.enc

# The database first: every receipt it names is then in the files.
dc exec -T postgres pg_dump -U postgres -Fc udhiyah >"$WORK/database.dump" || die "The backup failed: the database can't be read."
dc exec -T postgres pg_restore --list <"$WORK/database.dump" >/dev/null || die "The backup failed: the dump can't be read back."
read_files() { with_files :ro tar -C /files --exclude=./livewire-tmp -cf - . >"$WORK/files.tar"; }
# tar also fails when a receipt is saved at that moment.
read_files || { sleep "${RETRY_AFTER:-5}"; read_files; } || die "The backup failed: the receipts can't be read."

crypt() { openssl enc "$@" -aes-256-cbc -pbkdf2 -iter 600000 -pass fd:3 3<<<"$PASSPHRASE"; }
tar -C "$WORK" -cf - database.dump files.tar | crypt -salt >"$WORK/$NAME" || die "The backup failed: it can't be encrypted."
crypt -d <"$WORK/$NAME" | tar -tf - >/dev/null || die "The backup failed: the file can't be read back."
mv "$WORK/$NAME" "$DIR/$NAME" # half a file never has this name

if [ -n "$REMOTE" ]; then
    outside() { docker run --rm --user "$(id -u):$(id -g)" -v "$DIR:/backups:ro" -v "$RCLONE_DIR:/config/rclone" $RCLONE "$@"; }
    outside copy "/backups/$NAME" "$REMOTE" || die "The backup is on this server, but the copy outside failed."
    outside delete "$REMOTE" --min-age $KEEP_OUTSIDE --include 'udhiyah-*.tar.enc' || echo "Old copies outside could not be removed." >&2
else
    echo "ATTENTION: this backup is only on this server. Set BACKUP_REMOTE."
fi

date +%s >"$BACKUP_NOTE"

# Names sort by time. Only files with exactly such a name.
find "$DIR" -maxdepth 1 -type f -name 'udhiyah-????????-??????.tar.enc' | sort -r | awk 'NR > '$KEEP_HERE | while read -r old; do rm -f "$old"; done

echo "Backup: $DIR/$NAME"
