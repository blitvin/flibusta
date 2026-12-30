# flibusta-at-home — Project Context

A self-hosted online library that mirrors the Flibusta online library. It imports
Flibusta database dumps into Postgres and serves books from Flibusta's zip archives
held on a local volume, so the library works without access to the Flibusta site.

The UI is in Russian; many commit messages are in Russian as well.

## Main features

- Viewing and downloading books
- Full-text search (FTS) over authors, book titles, and book series
- Author / book / series info pages (short descriptions, Flibusta comments)
- Synchronization with an up-to-date Flibusta DB by downloading and importing DB dumps
- Books stored on a local volume; if a book is missing, on-the-fly download from a
  Flibusta mirror is possible when the feature is enabled in the configuration
- Supported book formats: fb2, pdf, djvu, docx, epub, mobi, html, txt, rtf.
  fb2 books can additionally be downloaded/converted on the fly to fb2, fb2.zip,
  epub, kfx, azw8, txt, pdf (via the bundled `fbc` binary)
- Password-protected accounts; optionally accessible without log-in from a trusted
  ("home") network defined in the configuration
- OPDS support (for e-reader apps)
- Favorites (books/authors/series) and per-user reading position & settings

## Core stack

- php-fpm (PHP 8.5) in Docker — this is the flibusta-at-home application container
- Postgres backend database
- A web server (nginx) acting as the front controller in front of php-fpm
- External JS libraries for in-browser book rendering
- `fbc` (fb2cng) binary for fb2 → epub/kfx/azw8/… conversion

## Build & run

Build the application image:
```
docker buildx build -f phpdocker/php-fpm/Dockerfile .
```

There are two deployment configurations under `docs_and_configs/`:

- **`external_services_config/` — preferred.** flibusta-at-home ships *only* the
  php-fpm application container (`flibusta-fpm`). Postgres and the web server are
  expected to already exist as separate Docker services, joined over shared external
  Docker networks. Secrets (DB and app-admin passwords) are provided via Docker
  secrets / `*_FILE` env vars. Static public assets are shared to the external web
  server through a named volume (`/public_mountpoint`). The archive volume
  `/libraries/flibusta` is mounted read-only. Reverse-proxy snippets (`flibusta.subdomain.conf`,
  `flibusta.subfolder.conf`), plus `fail2ban` and `logrotate` configs, are included.

- **`all_in_one_config/` — self-contained, second choice.** Bundles the `postgres`,
  `webserver` (`nginx:alpine`) and `redis` containers together with php-fpm, builds the
  app image from the repo, and is run with `--project-directory .` from the repo root.
  Its nginx serves plain **HTTP**, which is acceptable in two cases only: TLS is
  terminated upstream (Cloudflare Tunnel, another proxy — then
  `FLIBUSTA_ALLOW_ADMIN_ACCESS_BY_HTTP` must stay unset, because the browser is still
  on https:// and returns `Secure` cookies), or an isolated network / development box
  that cannot obtain a certificate (then the flag is required). `external_services_config`
  remains preferred for anything published to the internet. Static assets come from the
  same `flibusta_public_files` volume, mounted read-only in the web server. The
  `postgres` and `webserver` containers exist *only* in this configuration; see
  `docs_and_configs/all_in_one_config/README.md`.

Dockerfiles and the bundled nginx / php config live in `phpdocker/`
(`phpdocker/php-fpm/`, `phpdocker/pg/`, `phpdocker/nginx/`).

There is no automated test suite yet (unit tests are planned) — verify changes by
running the app. CI: `.github/workflows/dockerhub-release.yml` publishes images to
Docker Hub on a `vX.Y.Z` git tag, as `vX.Y.Z`, `X.Y`, `X` and `latest`. Installations
are told to follow the major tag (`:2`): bump the major only for a release that
needs user action (2.x = the `/libraries` + `/workspace` volume layout).

## Layout

- `application/` — code of the library running at runtime
- `application/public/` — web-exposed entry points and static assets
- `application/modules/<name>/` — feature modules (see Architecture)
- `application/opds/` — OPDS output rendering
- `tools/` — backend/ops scripts (DB import, book download, docker entrypoint, admin ops)
- `docs_and_configs/` — installation docs and deployment configuration templates
- `phpdocker/` — Dockerfiles and web/php configuration

## Entry points

All page requests are rewritten by the web server to `application/public/index.php`
(front controller). Direct entry points:

- `application/public/index.php` — routing and page rendering
- `application/public/login.php` — log-in handling
- `application/public/fb2.php` — fb2 download and on-the-fly conversion (via `fbc`)
- `application/public/usr.php` — download of non-fb2 books

## Architecture

- **Front-controller routing** (`decode_gurl()` in `application/functions.php`):
  a URL path is parsed as `/<module>/<action>/<var1>/<var2>/<var3>`. The first
  segment is the module; it must be listed in `allowed_route_modules()`. An optional
  `FLIBUSTA_WEBROOT` prefix is stripped first. Path segments are cleaned with
  `sanitize_route_token()`.
- **Modules** live in `application/modules/<name>/`:
  - `module.conf` — setup, access checks, redirects/headers, request handling
  - `index.php` — rendering
  - `module_menu.php` — optional module menu
  Current modules: `primary, book, author, authors, series, genres, fav, favlist,
  help, opds, users, service, settings, addbook, libraries, 404`.
- **Admin / service operations** (`service` module) follow a shared pattern:
  a CSRF-protected POST is validated in `service/module.conf`, then `service/index.php`
  launches a `tools/*.sh` script in the background
  (`stdbuf -o0 /tools/<x>.sh > ADMINOPSTATUSFILE &`). Long ops serialize on an
  `flock` over `ADMINOPLOCKFILE`; the UI polls `ADMINOPSTATUSFILE` for progress.
- **Sessions** have two backends, chosen in `init.php`. Without
  `FLIBUSTA_REDIS_HOST` they live in Postgres
  (`application/PostgresSessionHandler.php`); with it they live in Redis
  (`application/RedisSessionHandler.php`), which is what lets hot paths run
  without touching the DB at all. Clients on the trusted network get long-lived
  sessions either way. Code that needs to reach *other* users' sessions (the
  admin session list, "log out everywhere") must go through the `SessionStore`
  interface in `application/SessionStore.php`, never through SQL against
  `php_sessions`.

- **The PDO handle is lazy** (`application/LazyPDO.php`): no connection is opened
  until the first statement runs. Do not assume `$dbh` implies a live connection,
  and do not add a PDO method call path that the subclass does not override.

- **User settings** (`user_settings` table + the `user_excluded_genres` child
  table) are still never cached in `$_SESSION` — a session copy is per device and
  long-lived, so it goes stale after a save somewhere else. They are read through
  `user_prefs()`, which keeps **one shared copy** in Redis that every writer
  deletes, so all devices see a change on their next request. Follow that pattern
  when adding a setting: read it in `user_prefs()`, and call
  `user_prefs_invalidate()` wherever it is written. `last_book` is the exception —
  written on every book view, read only at log-in, so it stays DB-only with a
  write-dedup marker in the cache.
- **Libraries** (`application/library/`). A library is a row of the `libraries` table
  (name, type, directory under `/libraries`, book id range) plus the class of its
  type. Ranges never overlap (DB exclusion constraint), so a book id alone
  identifies the library: `library_for_book()`. `Library` is the base class whose
  optional operations default to "not supported"; `supports()` decides what the
  `libraries` admin pages offer. New types are registered in `library_types()`.
  Two built-in singletons, seeded by the migration, never created or deleted:
  `flibusta` (0–9999999) and `local` (10000000–14999999). Authors unknown to
  Flibusta (and series and genres) get ids from `LOCAL_ID_BASE` (10000000) up in
  one id space shared by all additional libraries.
- **Local library** (`LocalLibrary`, books added through `addbook`): stored durably
  in the `local_*` tables and copied into the `lib*` tables, so books are live
  immediately. The book file is packaged as a one-book zip
  (`/libraries/local/f.fb2.<id>-<id>.zip` or `f.usr-<id>-<id>.zip`, inner entry
  `<id>.<ext>`) so the normal archive lookup handles it. After each dump import
  (which TRUNCATEs the `lib*` tables) `tools/library_op.php replay` copies the
  rows back - before `cleanup_db.sql`, or genres only local books use would be lost.
- **INPX libraries** (`InpxLibrary`, the only creatable type): zip archives described
  by an INPX file, from a directory under `/libraries` or a torrent. Two steps, both
  through `tools/library_op.sh`: `analyse` turns `job.json` (written by the form) into
  `plan.json` in `/workspace/libraries/<id>/`, `import` carries it out
  (`InpxImport`, set-based on temp tables, `InpxReader` parses). Durable rows are in
  `inpx_*` and `library_archives` and are copied into `lib*`, also by `replay`.
  - These archives are **not** in the archive index and never touched by the rescan:
    ids do not follow archives. `book_meta()` carries archive and entry, and
    `book_zip_filename()` falls back to it for ids from `LOCAL_ID_BASE`.
  - `libbook.md5` holds the text `inpx:<bookid>`, since it is unique and INPX has none.
  - What counts as "another library already has it" (only if that file is really here):
    `sameBookSql()` (format, exact size, title, author) and, when the administrator
    ticks it, also `editionSql()` (any size and format; subtitle numbers, language and
    first name must agree). The choice is `libraries.settings.editions`. New duplicates
    are not imported, earlier ones are hidden (`inpx_books.hidden`), never deleted, and
    not if a reader uses them; an import without the option restores them.
  - `library_archives.owned` = we downloaded it. Only such files may ever be deleted.
  - `tools/torrent.py` (libtorrent) does everything BitTorrent. Archives are fetched by
    `tools/library_download.php`, which has its own lock per library, may run for days
    and is resumed by the entrypoint. A single book is fetched by
    `tools/library_fetch.php` into `/cache/books`; the request waits 5 s, then
    `book_fetch_notice()` / `book_fetch_exit()` tell the reader to come back
    (503 + `Retry-After` on the download endpoints).
- **Duplicates.** `tools/library_op.php dedup` runs after every import and archive
  rescan (it needs a current archive index) and from the library page. A local book
  with the same md5 as a Flibusta book is deleted, its favorites and reading
  positions moved to the Flibusta id - but only if Flibusta's file really is in an
  archive. Same title + author is only listed (`library_duplicates`).
  Bookless authors are kept in the DB as candidate authors for `addbook`; regular
  search/browse/OPDS filter them out at query level.

## Runtime layout (Docker volumes) & key constants

All paths are defined in `application/paths.php` (PHP, included by `init.php`,
`functions.php` and the CLI tools) and mirrored in `tools/paths.sh` (sourced by
the shell scripts) — keep the two in sync, never hardcode a path. Three trees:

- `/libraries` — permanent books, mounted as one volume. `flibusta/`
  (`LIBRARY_PATH`, the Flibusta archives, a read-only mount nested in it);
  `local/` (`LOCAL_LIBRARY_PATH`, a directory of the volume, addbook one-book
  zips); `local/daily/` (`DAILY_LIBRARY_PATH`, daily and torrent range archives — the only
  ones `update_zip_list.php` deletes once superseded); `local/attached/`
  (`ATTACHED_PATH`, `lib.a/lib.b.attached.zip`, author photo and cover sources)
- `/workspace` — operational state, never evicted: `status` (`ADMINOPSTATUSFILE`),
  `zip_index.php`, `libraries/<id>/` (torrents, plan and download state of an INPX
  library), `tmp/`, `locks/` (`ADMINOPLOCKFILE`, `DBUPDATE_LOCK`, per-book
  locks), `log/`, `login_attempts/` (fail2ban), `timestamps/`, `clearlists/`,
  `etag/`, `compat_mode`, `.layout_version`
- `/cache` — **only rebuildable items**, evicted by size: `books/`
  (`BOOK_CACHE_PATH`: books extracted from inner zips or downloaded from the
  mirror, fbc conversions, `comic/<id>/`), `pdf/`, `covers/`, `authors/`.
  `.tmp/` (`CACHE_TMP_PATH`) stages files on the cache volume so the final
  `rename()` is atomic — readers check for a cached book without its lock, so
  never stage a cache file in `/workspace/tmp` (a cross-volume rename is a copy)
- `/sql` — DB dumps (`SQL_PATH`)

Anything that writes a file into `/cache` must call `diskcache_added($bytes)`
afterwards, and anything that serves or reuses one must call
`diskcache_used($path)` (`application/diskcache.php`). Last use is the file's
atime, set explicitly at most once a day — not mtime, which ETags and the cover
miss markers depend on. `tools/cache_sweep.php` evicts least-recently-used items
older than `FLIBUSTA_CACHE_MIN_AGE_DAYS` while `/cache` exceeds
`FLIBUSTA_CACHE_MAX_SIZE`; it is launched in the background by
`diskcache_added()` (gated by the Redis `diskcache:size` counter and
`FLIBUSTA_CACHE_SWEEP_INTERVAL`) and once at container start.

**Layout migration.** `tools/migrate_layout.sh` runs from the entrypoint before
`postgres_migration.sql` (which rewrites `book_zip` paths). It moves an old
installation (everything in `/cache`, archives at `/flibusta`) into the new tree;
without the new mounts it runs in compatibility mode (symlinks
`/libraries/flibusta → /flibusta`, `/workspace → /cache/.workspace`,
`/libraries/local → /cache/.libraries_local`) and moves the data out once the
volumes appear. The Dockerfile has no `VOLUME` lines on purpose: an unmounted
`VOLUME` would become an anonymous volume and defeat that detection.

## Caching (Redis, optional)

Enabled by `FLIBUSTA_REDIS_HOST`. When unset, sessions stay in Postgres and every
`cache_*()` call in `application/cache.php` is a no-op, so **every code path must
still work with no cache**. When set and Redis is unreachable, requests fail with
503 rather than silently splitting session state across two stores.

Keys (under `FLIBUSTA_REDIS_PREFIX`, default `flibusta:`):

| Key | Holds | Dropped by |
|---|---|---|
| `sess:<id>`, `sess:all`, `sess:user:<uid>` | sessions + indexes | TTL, `SessionStore` |
| `auth:<hmac>`, `auth:user:<uid>` | verified HTTP Basic credentials | TTL (5 min), `user_security_changed()` |
| `book:<gen>:<id>` / `:hdr:` / `:rev:` | book metadata, badges, comments | `lib:gen` bump |
| `user:<uid>:prefs`, `user:<uid>:fav` | settings + hidden genres, favorite ids | their `*_invalidate()` helpers |
| `user:<uid>:last_book` | write-dedup marker (not a read cache) | `user_security_changed()` |
| `lib:gen`, `cache:secret` | generation counter, HMAC key — **no TTL on purpose** | never (evicting them would be wrong) |

Run the instance with `--maxmemory <n> --maxmemory-policy volatile-lru`: everything
but the last row carries a TTL and may be evicted, and sessions are touched on
every request so cold book entries go first.

Three rules to keep caches honest:

- Anything that writes the `lib*` tables or `book_zip` must bump the library
  generation (`php /tools/cache_bump.php` from a script, `lib_generation_bump()`
  in-process) **and** regenerate the archive index (below).
- Anything that changes a user's password, role or existence must call
  `user_security_changed()`.
- Anything that writes `user_settings` (except `last_book`),
  `user_excluded_genres` or a user's `fav` rows must call
  `user_prefs_invalidate()` / `user_favs_invalidate()`.

**Archive index.** The book-id to zip mapping is served from `/workspace/zip_index.php`,
a generated PHP file (`application/zipindex.php`) that OPcache keeps in shared
memory, so the lookup needs neither the DB nor Redis. It is written by
`tools/update_zip_list.php` and by the addbook module; `book_zip` remains as the
fallback until the first archive rescan after an upgrade. OPcache timestamp
validation must stay enabled or workers will serve a stale layout.

`FLIBUSTA_DEBUG_DB=true` logs one `dbstats <uri> connected=<0|1> statements=<n>`
line per request — the way to check that a hot path really is DB-free.

## Database

- Postgres. Schema: `tools/postgres_init.sql`; migrations: `tools/postgres_migration.sql`.
- Dumps are downloaded and imported via `tools/app_import_sql.sh`
  (helpers: `tools/app_topg`, `tools/app_db_converter.py`).
- FTS vectors: `tools/update_vectors.sql`.

## Security conventions (do not regress — enforced by a prior security audit)

- CSRF token on every state-changing POST (`get_csrf_token()` /
  `validate_csrf_token()`); the `service` module keeps its own token.
- **Escape all DB-origin / user-origin data before output** with
  `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` (and/or `strip_tags`). Book/author
  fields from the Flibusta DB are untrusted and must not be echoed as-is.
- Use `sanitize_route_token()` for path segments and `escapeshellarg()` for any
  value passed to a shell command.

## Configuration (environment variables)

- `FLIBUSTA_URL` — Flibusta mirror base URL (default `https://flibusta.is`)
- `FLIBUSTA_WEBROOT` — sub-path the app is served under (empty = root)
- `FLIBUSTA_TRUSTED_NET` — trusted network CIDR (no log-in required; admin actions
  still require auth).
- `FLIBUSTA_ALLOW_ADMIN_ACCESS_BY_HTTP` — allow admin access over plain HTTP
- `FLIBUSTA_ENABLE_MISSING_BOOK_DOWNLOAD` — enable on-the-fly download of missing books
- `FLIBUSTA_DBHOST` / `FLIBUSTA_DBNAME` / `FLIBUSTA_DBUSER` / `FLIBUSTA_DBTYPE` and
  `FLIBUSTA_DBPASSWORD` (or `FLIBUSTA_DBPASSWORD_FILE`) — database connection
- `POSTGRES_ADMIN_DBPASSWORD_FILE` — Postgres admin password (DB provisioning)
- `FLIBUSTA_APP_ADMIN` / `FLIBUSTA_APP_ADMIN_PASSWORD_FILE` (or `ADMIN_PASSWORD`) —
  application admin account
- `FLIBUSTA_REDIS_HOST` / `FLIBUSTA_REDIS_PORT` / `FLIBUSTA_REDIS_DB` /
  `FLIBUSTA_REDIS_PREFIX` / `FLIBUSTA_REDIS_PASSWORD` (or
  `FLIBUSTA_REDIS_PASSWORD_FILE`) — optional cache and session store; unset
  disables both
- `FLIBUSTA_SESSION_TRUSTED_TTL` — idle lifetime of a trusted-network session in
  Redis (default 30 days)
- `FLIBUSTA_SESSION_TTL` / `FLIBUSTA_ADMIN_SESSION_TTL` — idle session timeout off
  the trusted network for readers (default 1 day) and admins (default 4 h), in
  seconds. The cookie is renewed on page views by `session_touch()`; an idle admin
  is logged out and that device's remember-me token revoked
- `FLIBUSTA_CACHE_MAX_SIZE` — size limit of `/cache` (`20G`, K/M/G/T suffixes);
  unset/0 = unlimited, nothing evicted
- `FLIBUSTA_CACHE_MIN_AGE_DAYS` — a cache item used within this many days is never
  evicted (default 30, min 2; `FLIBUSTA_PDF_CACHE_DAYS` is the deprecated fallback)
- `FLIBUSTA_CACHE_SWEEP_INTERVAL` — minimum seconds between sweeps (default 600)
- `FLIBUSTA_LIBRARY_RANGE` — book id range the form for a new INPX library suggests
  (default 5000000)
- `FLIBUSTA_DEBUG_DB` — `true` logs per-request DB connection/statement counts
- `FLIBUSTA_APP_ROOT`, `TZ` — bootstrap / timezone
