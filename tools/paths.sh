# Filesystem layout, sourced by the tools/*.sh scripts (". /tools/paths.sh").
# Mirrors application/paths.php - keep both in sync. See that file for what
# belongs in /libraries, /workspace and /cache.

LIBRARIES_PATH=/libraries/
LIBRARY_PATH=/libraries/flibusta/
LOCAL_LIBRARY_PATH=/libraries/local/
DAILY_LIBRARY_PATH=/libraries/local/daily/
ATTACHED_PATH=/libraries/local/attached/

WORKSPACE_PATH=/workspace/
TMP_PATH=/workspace/tmp/
LOCKS_PATH=/workspace/locks/
LOG_PATH=/workspace/log/
LOGIN_ATTEMPTS_PATH=/workspace/login_attempts/
TIMESTAMPS_PATH=/workspace/timestamps/
CLEARLIST_PATH=/workspace/clearlists/
ETAG_PATH=/workspace/etag/
ADMINOPLOCKFILE=/workspace/locks/adminop.lock
DBUPDATE_LOCK=/workspace/locks/dbupdate.lock
ADMINOPSTATUSFILE=/workspace/status

CACHE_PATH=/cache/
BOOK_CACHE_PATH=/cache/books/
PDF_CACHE_PATH=/cache/pdf/
COVERS_PATH=/cache/covers/
AUTHORS_PATH=/cache/authors/
CACHE_TMP_PATH=/cache/.tmp/

SQL_PATH=/sql/
