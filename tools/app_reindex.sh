#!/bin/sh
. /tools/paths.sh
DBLOCKFILE="$DBUPDATE_LOCK"

echo "app_reindex_sql.sh : start running" >&2

exec 199> "$ADMINOPLOCKFILE"
if ! flock -n 199; then
  echo "app_reindex_sql.sh : failed to obtain admin op lock" >&2
  exit 1;
fi

exec 200> "$DBLOCKFILE"
if ! flock -w 30 200; then
  echo "app_reindex_sql.sh : failed to obtain db op lock" >&2
  exit 1
fi




echo "Создание индекса zip-файлов"
php /tools/update_zip_list.php  > "${LOG_PATH}update_zip_list.log"
echo "Поиск дубликатов в дополнительных библиотеках"
php /tools/library_op.php dedup
# Расположение книг по архивам изменилось — сбрасываем кэш описаний книг
php /tools/cache_bump.php >> "${LOG_PATH}update_zip_list.log" 2>&1
echo "Сканирование zip-файлов завершено"
date > "${TIMESTAMPS_PATH}app_reindex"

echo "app_reindex_sql.sh : finished" >&2
exec 200>&-

exec 199>&-
