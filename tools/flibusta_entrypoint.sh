#!/bin/sh
. /tools/dbinit.sh
. /tools/paths.sh

if [ -z "$DB_HOST_PINGS" ]; then
   DB_HOST_PINGS=3
fi

for i in `seq 1 $DB_HOST_PINGS`
do
 ping -q -c 1 $FLIBUSTA_DBHOST
 EXITCODE=$?
 if [ $EXITCODE -eq 0 ]; then
  break
 fi
 if [ $i -lt $DB_HOST_PINGS ]; then
  sleep 1
 fi
done

if [ $EXITCODE -ne 0 ]; then
   echo $FLIBUSTA_DBHOST is unreachable, can not access DB, exiting
   exit 1
fi


if [ `$SQL_CMD -c "select 1 from pg_roles where rolname='flibusta'"  | wc -l` -eq 0 ]; then
    echo attempt to connect to postgres db has failed. Trying to initialize the DB

    FLIBUSTA_DBPASSWORD=$PGPASSWORD

    if [ -z "$POSTGRES_ADMIN_USER" ]; then
        POSTGRES_ADMIN_USER=postgres
    fi
    
    if [ ! -z "$POSTGRES_ADMIN_DBPASSWORD_FILE" ] && [ -e $POSTGRES_ADMIN_DBPASSWORD_FILE ]; then
        TPOSTGRES_ADMIN_PASSWD=`cat $POSTGRES_ADMIN_DBPASSWORD_FILE`
    fi
    if [ ! -z "$TPOSTGRES_ADMIN_PASSWD" ]; then
        PGPASSWORD=$TPOSTGRES_ADMIN_PASSWD
    fi
    
    if [ ! -z "$POSTGRES_ADMIN_PASSWD" ]; then
        PGPASSWORD=$POSTGRES_ADMIN_PASSWD
    fi
    
    if [ -z "$PGPASSWORD" ]; then
        echo Attempt to initialize postgres DB has failed. Cant obtain PG admin password
        exit 1
    fi

    psql -h $FLIBUSTA_DBHOST -d postgres -U $POSTGRES_ADMIN_USER -v FLIBUSTA_DBUSER="$FLIBUSTA_DBUSER"  -v FLIBUSTA_DBPASSWORD="$FLIBUSTA_DBPASSWORD" -v FLIBUSTA_DBNAME="$FLIBUSTA_DBNAME" -f /tools/postgres_init.sql
    #restore flibusta password
    export PGPASSWORD=$FLIBUSTA_DBPASSWORD

    if [ `$SQL_CMD -c "select 1 from pg_roles where rolname='$FLIBUSTA_DBUSER'"  | wc -l` -eq 0 ]; then
        echo "Can't connect to the DB after initialization attempt, exiting"
        exit 1
    fi
fi

# Volumes: move an old /cache-only installation to /libraries + /workspace +
# /cache (or fall back to compatibility mode), and create the directory tree.
# Must run before the DB migration, which rewrites book_zip to the new paths.
/tools/migrate_layout.sh
mkdir -p /sql/psql

rsync -av --delete --checksum /public_files/ /public_mountpoint/
echo Checking whether migration is required
$SQL_CMD -f /tools/postgres_migration.sql > "${LOG_PATH}postgres_migration.log" 2>&1
echo Migration proceeded

# Ensure admin user exists if env vars are set
if [ ! -z "$FLIBUSTA_APP_ADMIN" ]; then
    echo Admin user is set to $FLIBUSTA_APP_ADMIN, ensuring it exists
    ADMIN_PASSWORD="$FLIBUSTA_APP_ADMIN_PASSWORD"
    if [ ! -z "$FLIBUSTA_APP_ADMIN_PASSWORD_FILE" ] && [ -e "$FLIBUSTA_APP_ADMIN_PASSWORD_FILE" ]; then
        ADMIN_PASSWORD=`cat "$FLIBUSTA_APP_ADMIN_PASSWORD_FILE"`
        echo Admin password read from file $FLIBUSTA_APP_ADMIN_PASSWORD_FILE
    fi
    if [ ! -z "$ADMIN_PASSWORD" ]; then
        echo "Ensuring admin user $FLIBUSTA_APP_ADMIN exists"
        export ADMIN_PASSWORD
        ADMIN_PASSWORD_HASH=`php -r 'echo password_hash(getenv("ADMIN_PASSWORD"), PASSWORD_DEFAULT);'`
        unset ADMIN_PASSWORD
        ADMIN_USER_ESCAPED=`printf '%s' "$FLIBUSTA_APP_ADMIN" | sed "s/'/''/g"`
        ADMIN_PASSWORD_HASH_ESCAPED=`printf '%s' "$ADMIN_PASSWORD_HASH" | sed "s/'/''/g"`
        $SQL_CMD -c "INSERT INTO users (username, password_hash, is_admin) VALUES ('$ADMIN_USER_ESCAPED', '$ADMIN_PASSWORD_HASH_ESCAPED', true) ON CONFLICT (username) DO NOTHING;"
    fi
fi



# Индекс zip-архивов: строится при сканировании ZIP, здесь — только для первого
# запуска после обновления, чтобы не читать book_zip на каждом запросе.
# After a layout migration the old index is gone and is rebuilt from the
# rewritten book_zip table.
php /tools/build_zip_index.php
if [ -f "${WORKSPACE_PATH}.needs_cache_bump" ]; then
    php /tools/cache_bump.php && rm -f "${WORKSPACE_PATH}.needs_cache_bump"
fi

chown -R www-data:www-data /sql/*
# "/." so that the compatibility-mode symlinks are followed.
chown -R www-data:www-data /cache/. /workspace/. /libraries/local/.

# INPX libraries create their directories next to local/. Only /libraries itself: what
# is mounted or copied below it belongs to its owner.
if ! su -s /bin/sh www-data -c 'test -w /libraries'; then
    chown www-data:www-data /libraries || echo "WARNING: /libraries is not writable, new libraries can use existing directories only"
fi
# Archive downloads that the restart interrupted.
su -s /bin/sh www-data -c 'php /tools/library_download.php resume >> /workspace/log/library_download.log 2>&1'

# Count the cache and evict if it is over FLIBUSTA_CACHE_MAX_SIZE, in the
# background: with a large cache the scan takes a while.
if [ -n "$FLIBUSTA_CACHE_MAX_SIZE" ] && [ "$FLIBUSTA_CACHE_MAX_SIZE" != "0" ]; then
    su -s /bin/sh www-data -c 'nohup php /tools/cache_sweep.php >> /workspace/log/cache_sweep.log 2>&1 &'
fi

if [ -z "$FLIBUSTA_URL" ]; then
echo WARNING: FLIBUSTA_URL is not set, please set it up in docker-compose.yml or .env file. Currently setting to default value https://flibusta.is
export FLIBUSTA_URL=https://flibusta.is
fi

if [ -z "$FLIBUSTA_ENABLE_MISSING_BOOK_DOWNLOAD" ]; then
echo WARNING: FLIBUSTA_ENABLE_MISSING_BOOK_DOWNLOAD is not set, please set it up in docker-compose.yml or .env file. Currently setting to default value true
export FLIBUSTA_ENABLE_MISSING_BOOK_DOWNLOAD=true
fi


exec php-fpm