#!/usr/bin/env bash
# Brings the database and the receipts back from a file of backup.sh. Only into an empty system: it never deletes or
# replaces anything. New volumes first, then this, then release.sh.
#   deploy/restore.sh deploy/backups/udhiyah-20270301-013000.tar.enc
set -euo pipefail
. "$(dirname "$0")/common.sh"

export RELEASE=${RELEASE:-restore}
FILE=${1:-}
[ -f "$FILE" ] || die "Which file? For example: deploy/restore.sh deploy/backups/udhiyah-20270301-013000.tar.enc"
PASSPHRASE=$(setting BACKUP_PASSPHRASE)
[ -n "$PASSPHRASE" ] || die "BACKUP_PASSPHRASE is needed in $ENV_FILE: the one this file was made with."

umask 077
WORK=$(mktemp -d "${TMPDIR:-/tmp}/udhiyah-restore.XXXXXX")
trap 'rm -rf "${WORK:?}"' EXIT

openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass fd:3 3<<<"$PASSPHRASE" <"$FILE" 2>/dev/null | tar -C "$WORK" -xf - 2>/dev/null ||
    die "The file can't be opened: another passphrase, or it is damaged. Nothing was changed."
[ -s "$WORK/database.dump" ] && [ -f "$WORK/files.tar" ] || die "The file is incomplete. Nothing was changed."

dc up -d --wait postgres
TABLES=$(dc exec -T postgres psql -U postgres -d udhiyah -Atc "SELECT count(*) FROM pg_tables WHERE schemaname = 'public'")
[ "$TABLES" = 0 ] || die "Refused: this database has tables already. Restore only into new, empty volumes."
[ -z "$(with_files :ro ls -A /files | grep -vx .gitignore || true)" ] || die "Refused: there are receipts already. Restore only into new, empty volumes."

dc exec -T postgres pg_restore -U postgres -d udhiyah --single-transaction --exit-on-error <"$WORK/database.dump" || die "The database could not be restored. It is still empty."
with_files "" tar -C /files -xf - <"$WORK/files.tar" || die "The database is back, but the receipts are not."

echo "Restored from $FILE. Now run deploy/release.sh."
