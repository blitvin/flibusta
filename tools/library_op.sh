#!/bin/sh
# Runs a library operation started from the admin pages:
#   library_op.sh dedup <library id>
. /tools/paths.sh

exec 199> "$ADMINOPLOCKFILE"
if ! flock -n 199; then
  echo "library_op.sh : failed to obtain admin op lock" >&2
  exit 1
fi

# Shared: readers may go on, but not while a dump import rebuilds the tables.
exec 200> "$DBUPDATE_LOCK"
if ! flock -s -w 30 200; then
  echo "База данных обновляется, попробуйте позже"
  exit 1
fi

php /tools/library_op.php "$1" "$2"
echo "Операция завершена"

exec 200>&-
exec 199>&-
