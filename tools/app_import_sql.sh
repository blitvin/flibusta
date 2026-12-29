#!/bin/sh
. /tools/paths.sh

DBLOCKFILE="$DBUPDATE_LOCK"

echo "app_import_sql.sh : start running" >&2

exec 199> "$ADMINOPLOCKFILE"
if ! flock -n 199; then
  echo "app_import_sql.sh : failed to obtain admin op lock" >&2
  exit 1;
fi

exec 200> "$DBLOCKFILE"
if ! flock -w 30 200; then
  echo "app_import_sql.sh : failed to obtain db op lock" >&2
  exit 1
fi

source /tools/dbinit.sh

mkdir -p /sql/psql
mkdir -p "$AUTHORS_PATH"
mkdir -p "$COVERS_PATH"
mkdir -p "$TMP_PATH"

echo "Распаковка sql.gz"
gzip -f -d /sql/*.gz

echo "Starting DB import" > "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.a.annotations_pics.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.b.annotations_pics.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.a.annotations.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.b.annotations.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libavtorname.sql "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libavtor.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libbook.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libfilename.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libgenrelist.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libgenre.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libjoinedbooks.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.librate.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.librecs.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libseqname.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libseq.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.libtranslator.sql  "${LOG_PATH}dbupdate.log"
/tools/app_topg lib.reviews.sql  "${LOG_PATH}dbupdate.log"

echo "Очистка HTML в аннотациях (allow-list sanitizer)"
php /application/sanitize_annotations.php >> "${LOG_PATH}dbupdate.log" 2>&1

# До подчистки: иначе из справочника пропадут жанры, которые есть только у книг
# дополнительных библиотек.
echo "Восстановление книг дополнительных библиотек"
php /tools/library_op.php replay

echo "Подчистка БД. Стираем серии и жанры у которых нет ни одной книги"
$SQL_CMD -f /tools/cleanup_db.sql

echo "Обновление полнотекстовых индексов"
$SQL_CMD -f /tools/update_vectors.sql >> "${LOG_PATH}dbupdate.log"

echo "Создание индекса zip-файлов"
php /tools/update_zip_list.php  >> "${LOG_PATH}dbupdate.log"
date > "${TIMESTAMPS_PATH}app_reindex"

# После индекса архивов: копия удаляется, только если книга Флибусты есть в архивах
echo "Поиск дубликатов в дополнительных библиотеках"
php /tools/library_op.php dedup

# Всё содержимое библиотеки перезагружено — сбрасываем кэш описаний книг
php /tools/cache_bump.php >> "${LOG_PATH}dbupdate.log" 2>&1
echo "Процесс обновления БД завершен"
echo "app_import_sql.sh : finished" >&2 
exec 200>&-
exec 199>&~
