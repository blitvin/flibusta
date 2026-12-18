#!/bin/sh
# Brings the volumes to layout 2 and prepares the directory tree. Run by
# flibusta_entrypoint.sh on every start, before the DB migration; idempotent and
# safe to re-run after an interruption.
#
# Layout 2 (see application/paths.php):
#   /libraries           one volume holding the libraries:
#     flibusta/          Flibusta archives (ro mount) - was /flibusta
#     local/             addbook one-book zips        - were in /cache/local
#       daily/           daily and torrent archives   - were in /cache/local
#       attached/        lib.a/lib.b.attached.zip     - were in /cache
#   /workspace           status, logs, locks, ...     - were in /cache
#   /cache               books/ pdf/ covers/ authors/ - only evictable items
#
# Version 2.0 mounted /libraries/local on its own instead of /libraries; such a
# setup keeps working as it is.
#
# A container started with the old mounts only (/flibusta and /cache) keeps
# working in COMPATIBILITY MODE: /libraries/flibusta is a symlink to /flibusta,
# and /workspace and /libraries/local are symlinks to hidden directories inside
# /cache (the cache sweep never looks there). Once the real volumes are mounted,
# the next start moves the data out of /cache into them.
#
# The matching book_zip path rewrite is in postgres_migration.sql.

. /tools/paths.sh

CHANGED=0
WARNINGS=""
LOGBUF=/tmp/migrate_layout.$$
: > "$LOGBUF"

log() {
  echo "migrate_layout: $*"
  echo "[`date '+%Y-%m-%d %H:%M:%S'`] $*" >> "$LOGBUF"
}

warn() {
  log "WARNING: $*"
  WARNINGS="${WARNINGS}$*
"
}

# True when $1 is a directory on a mounted volume rather than the container's
# own filesystem. Also true for a subdirectory of a mounted volume, so mounting
# /libraries as one volume works as well as mounting its subdirectories.
on_volume() {
  [ -d "$1" ] && [ ! -L "$1" ] && [ "`stat -c %d "$1"`" != "`stat -c %d /`" ]
}

# True when a file can be renamed from directory $1 into directory $2. Probed
# with a hard link rather than by comparing devices: two bind mounts of the
# same host filesystem share a device number, yet rename() between them fails
# with EXDEV and mv silently falls back to copying - straight to the final name.
can_rename() {
  probe=".migrate_probe.$$"
  touch "$1/$probe" 2>/dev/null || return 1
  if ln "$1/$probe" "$2/$probe" 2>/dev/null; then
    rm -f "$1/$probe" "$2/$probe"
    return 0
  fi
  rm -f "$1/$probe"
  return 1
}

# Moves the file $1 to the path $2, which must not exist. When a rename works it
# is one atomic step; otherwise the file is copied under a temporary name first,
# so an interrupted copy never appears under the final name.
move_file() {
  if can_rename "`dirname "$1"`" "`dirname "$2"`"; then
    mv "$1" "$2"
  else
    tmp="`dirname "$2"`/.`basename "$2"`.migrating"
    cp -p "$1" "$tmp" && mv "$tmp" "$2" && rm -f "$1"
  fi
}

# Moves the contents of directory $1 into directory $2 (created if needed),
# merging into existing subdirectories. A name that exists on both sides is
# left in the source and reported; the source is removed when it ends up empty.
move_tree() {
  local src="$1" dst="$2" e n
  [ -d "$src" ] || return 0
  mkdir -p "$dst"
  for e in "$src"/* "$src"/.[!.]* "$src"/..?*; do
    [ -e "$e" ] || [ -L "$e" ] || continue
    n=${e##*/}
    case "$n" in *.migrating) rm -f "$e"; continue ;; esac
    if [ ! -e "$dst/$n" ] && [ ! -L "$dst/$n" ]; then
      if [ -d "$e" ] && ! can_rename "$src" "$dst"; then
        move_tree "$e" "$dst/$n"
      elif move_file "$e" "$dst/$n"; then
        CHANGED=1
      else
        warn "cannot move $e to $dst/$n"
      fi
    elif [ -d "$e" ] && [ -d "$dst/$n" ]; then
      move_tree "$e" "$dst/$n"
    else
      warn "$dst/$n already exists, $e left in place - check and remove it by hand"
    fi
  done
  rmdir "$src" 2>/dev/null && CHANGED=1
  return 0
}

# --- A. Resolve the mounts --------------------------------------------------

mkdir -p /libraries
# Symlinks left by an earlier start of this same container are re-decided.
for l in /libraries/flibusta /libraries/local /workspace; do
  [ -L "$l" ] && rm -f "$l"
done

# /libraries is a volume, and the archives are a separate read-only mount
# nested in it. local/ is an ordinary directory of the volume that does not
# exist on the first start; create it, or the check below would take it for an
# unmounted one and fall back to compatibility mode.
if on_volume /libraries; then
  mkdir -p /libraries/local
fi

COMPAT=""
# An empty /libraries/flibusta on the volume (left by an earlier start without
# archives) does not hide archives that are still mounted at /flibusta.
if on_volume /libraries/flibusta && \
   { [ -n "`ls -A /libraries/flibusta 2>/dev/null`" ] || \
     [ -z "`ls -A /flibusta 2>/dev/null`" ]; }; then
  :
elif [ -d /flibusta ] && [ -n "`ls -A /flibusta 2>/dev/null`" ]; then
  [ -d /libraries/flibusta ] && rmdir /libraries/flibusta 2>/dev/null
  if [ -e /libraries/flibusta ]; then
    warn "/libraries/flibusta is empty but cannot be replaced by a link to /flibusta - mount the archives at /libraries/flibusta"
  else
    ln -s /flibusta /libraries/flibusta
  fi
  COMPAT="${COMPAT}<каталог с архивами Флибусты>:/libraries/flibusta:ro   (сейчас смонтирован как /flibusta)
"
else
  mkdir -p /libraries/flibusta
  warn "no Flibusta archives: neither /libraries/flibusta nor /flibusta is mounted. Books can only come from the mirror (FLIBUSTA_ENABLE_MISSING_BOOK_DOWNLOAD)."
fi

if ! on_volume /cache; then
  warn "/cache is not a mounted volume - the cache is lost when the container is recreated"
fi

if on_volume /workspace; then
  :
else
  [ -d /workspace ] && rmdir /workspace 2>/dev/null
  if [ -e /workspace ]; then
    warn "/workspace exists in the container but is not a volume; using it as is"
  else
    mkdir -p /cache/.workspace
    ln -s /cache/.workspace /workspace
  fi
  COMPAT="${COMPAT}<рабочий каталог>:/workspace
"
fi

# Also true for a 2.0 setup that mounts /libraries/local on its own.
if on_volume /libraries/local; then
  :
else
  [ -d /libraries/local ] && rmdir /libraries/local 2>/dev/null
  if [ -e /libraries/local ]; then
    warn "/libraries/local exists in the container but is not a volume; using it as is"
  else
    mkdir -p /cache/.libraries_local
    ln -s /cache/.libraries_local /libraries/local
  fi
  COMPAT="${COMPAT}<каталог библиотек>:/libraries
"
fi

# --- B. Old layout: everything used to live in /cache -----------------------

# /cache/local held addbook zips, daily/torrent archives and extracted books.
if [ -d /cache/local ]; then
  log "moving /cache/local into /libraries/local, /libraries/local/daily and /cache/books"
  mkdir -p "$LOCAL_LIBRARY_PATH" "$DAILY_LIBRARY_PATH" "$BOOK_CACHE_PATH"
  for e in /cache/local/* /cache/local/.[!.]*; do
    [ -e "$e" ] || continue
    n=${e##*/}
    if [ -f "$e" ] && echo "$n" | grep -Eq '^f\.(fb2\.|usr-)[0-9]{8,}-[0-9]+\.zip$'; then
      dst="${LOCAL_LIBRARY_PATH}$n"          # addbook: ids from 10000000
    elif [ -f "$e" ] && echo "$n" | grep -Eq -- '-.*\.zip$'; then
      dst="${DAILY_LIBRARY_PATH}$n"          # Flibusta range archive
    else
      dst="${BOOK_CACHE_PATH}$n"             # extracted/converted book, comic/
    fi
    if [ -d "$e" ]; then
      move_tree "$e" "$dst"
    elif [ -e "$dst" ]; then
      warn "$dst already exists, $e left in place - check and remove it by hand"
    elif move_file "$e" "$dst"; then
      CHANGED=1
    else
      warn "cannot move $e to $dst"
    fi
  done
  rmdir /cache/local 2>/dev/null
fi

for f in lib.a.attached.zip lib.b.attached.zip; do
  if [ -f "/cache/$f" ]; then
    mkdir -p "$ATTACHED_PATH"
    if [ -e "${ATTACHED_PATH}$f" ]; then
      warn "${ATTACHED_PATH}$f already exists, /cache/$f left in place"
    else
      log "moving /cache/$f to $ATTACHED_PATH"
      move_file "/cache/$f" "${ATTACHED_PATH}$f" && CHANGED=1
    fi
  fi
done

for d in log login_attempts timestamps clearlists etag; do
  if [ -d "/cache/$d" ]; then
    log "moving /cache/$d to ${WORKSPACE_PATH}$d"
    move_tree "/cache/$d" "${WORKSPACE_PATH}$d"
  fi
done
if [ -f /cache/status ]; then
  [ -e "$ADMINOPSTATUSFILE" ] || move_file /cache/status "$ADMINOPSTATUSFILE"
  rm -f /cache/status
  CHANGED=1
fi
# Recreated below or regenerated by the entrypoint (zip index, from book_zip).
for d in tmp locks processing; do
  if [ -d "/cache/$d" ]; then
    rm -rf "/cache/$d"
    CHANGED=1
  fi
done
if ls /cache/zip_index.php* > /dev/null 2>&1; then
  rm -f /cache/zip_index.php*
  CHANGED=1
fi

# --- C. Compatibility dirs -> real volumes ----------------------------------

if [ -d /cache/.workspace ] && [ ! -L /workspace ]; then
  log "moving /cache/.workspace into the /workspace volume"
  move_tree /cache/.workspace /workspace
fi
if [ -d /cache/.libraries_local ] && [ ! -L /libraries/local ]; then
  log "moving /cache/.libraries_local into /libraries/local"
  move_tree /cache/.libraries_local /libraries/local
fi

# --- D. Directory tree ------------------------------------------------------

mkdir -p "$LOCAL_LIBRARY_PATH" "$DAILY_LIBRARY_PATH" "$ATTACHED_PATH" \
         "$TMP_PATH" "$LOCKS_PATH" "$LOG_PATH" "$LOGIN_ATTEMPTS_PATH" \
         "$TIMESTAMPS_PATH" "$CLEARLIST_PATH" "$ETAG_PATH" \
         "$BOOK_CACHE_PATH" "$PDF_CACHE_PATH" "$COVERS_PATH" "$AUTHORS_PATH" \
         "${BOOK_CACHE_PATH}fb2img" "$CACHE_TMP_PATH" "$SQL_PATH"
# Leftovers of requests interrupted by the restart.
find "$TMP_PATH" "$CACHE_TMP_PATH" -mindepth 1 -delete 2>/dev/null

touch "$DBUPDATE_LOCK" "$ADMINOPLOCKFILE" "$ADMINOPSTATUSFILE" \
      "${TIMESTAMPS_PATH}getcovers" "${TIMESTAMPS_PATH}getsql" \
      "${TIMESTAMPS_PATH}app_reindex" "${TIMESTAMPS_PATH}update_daily" \
      "${LOGIN_ATTEMPTS_PATH}flibusta_login_attempts.log"

if [ -n "$COMPAT" ]; then
  printf '%s' "$COMPAT" > "${WORKSPACE_PATH}compat_mode"
  echo "########################################################################"
  echo "WARNING: running in COMPATIBILITY MODE with the old volume layout."
  echo "Data that belongs to the new volumes is kept inside /cache for now."
  echo "Add these mounts to docker-compose and recreate the container; the data"
  echo "is moved into them automatically on the next start:"
  printf '%s' "$COMPAT" | sed 's/^/    /'
  echo "########################################################################"
else
  rm -f "${WORKSPACE_PATH}compat_mode"
fi

if [ "$CHANGED" = 1 ]; then
  # The book cache may hold entries pointing at the old paths.
  touch "${WORKSPACE_PATH}.needs_cache_bump"
fi
echo 2 > "${WORKSPACE_PATH}.layout_version"

if [ "$CHANGED" = 1 ] || [ -n "$WARNINGS" ]; then
  cat "$LOGBUF" >> "${LOG_PATH}migrate_layout.log"
fi
rm -f "$LOGBUF"
exit 0
