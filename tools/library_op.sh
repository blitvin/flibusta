#!/bin/sh
# Runs a library operation started from the admin pages:
#   library_op.sh dedup <library id>
#   library_op.sh analyse <library id>
#   library_op.sh import <library id> <INPX file of the plan>
#   library_op.sh drop <library id>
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

# Without our locks: an import starts the download of archives, which outlives us and
# would keep them.
php /tools/library_op.php "$@" 199>&- 200>&-
echo "Операция завершена"

exec 200>&-
exec 199>&-
