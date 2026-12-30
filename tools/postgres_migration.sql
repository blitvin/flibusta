CREATE TABLE IF NOT EXISTS users (
    id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_admin BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS php_sessions (
    id            VARCHAR(128) NOT NULL PRIMARY KEY,
    data          BYTEA NOT NULL,
    user_id INT REFERENCES users(id) ON DELETE CASCADE,
    username VARCHAR(50),
    ip_address INET,
    user_agent TEXT,
    last_accessed TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_sessions_last_accessed 
ON php_sessions (last_accessed);



CREATE TABLE IF NOT EXISTS login_attempts (
    ip_address INET NOT NULL,
    username   VARCHAR(50),
    user_agent TEXT,
    outcome INT NOT NULL,
    attempt_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_attempts_id ON login_attempts(ip_address, attempt_time);
CREATE INDEX IF NOT EXISTS idx_recent_attempts ON public.login_attempts(username,attempt_time);


CREATE TABLE IF NOT EXISTS user_tokens (
    id SERIAL PRIMARY KEY,
    selector CHAR(12) UNIQUE NOT NULL,
    token_hash CHAR(64) NOT NULL,
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    expires_at TIMESTAMP NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_token_selector ON user_tokens(selector);

-- ============================================================================
-- Migration: Refactor favorites system for legacy/new split
-- ============================================================================

-- Step 1: Rename user_uuid column to list_uuid in fav table (legacy list link)
ALTER TABLE IF EXISTS public.fav RENAME COLUMN user_uuid TO list_uuid;

-- Step 2: Add account-bound favorites owner column (new favorites)
ALTER TABLE IF EXISTS public.fav ADD COLUMN IF NOT EXISTS user_id INT;

-- Step 3: Update the unique index on fav table to use new column name
DROP INDEX IF EXISTS public.i_fav_uniq;
CREATE UNIQUE INDEX i_fav_uniq ON public.fav USING btree (list_uuid, bookid, avtorid, seqid);

-- Step 4: Rename user_uuid column to list_uuid in fav_users table
ALTER TABLE IF EXISTS public.fav_users RENAME COLUMN user_uuid TO list_uuid;

-- Step 5: Rename fav_users table to fav_lists
ALTER TABLE IF EXISTS public.fav_users RENAME TO fav_lists;

-- Step 6: Rename the primary key constraint
ALTER TABLE IF EXISTS public.fav_lists RENAME CONSTRAINT fav_users_pkey TO fav_lists_pkey;

-- Step 7: Ensure FK from new favorites to users
ALTER TABLE IF EXISTS public.fav DROP CONSTRAINT IF EXISTS fav_user_id_fkey;
ALTER TABLE IF EXISTS public.fav
    ADD CONSTRAINT fav_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

-- Step 8: Convert reading progress from anonymous user_uuid to account user_id.
-- Legacy progress rows cannot be mapped automatically, so they are dropped.
ALTER TABLE IF EXISTS public.progress DROP CONSTRAINT IF EXISTS progress_pkey;
TRUNCATE TABLE public.progress;
ALTER TABLE IF EXISTS public.progress ADD COLUMN IF NOT EXISTS user_id INT;
ALTER TABLE IF EXISTS public.progress DROP COLUMN IF EXISTS user_uuid;
ALTER TABLE IF EXISTS public.progress ALTER COLUMN user_id SET NOT NULL;
ALTER TABLE IF EXISTS public.progress
    ADD CONSTRAINT progress_pkey PRIMARY KEY (user_id, bookid);
ALTER TABLE IF EXISTS public.progress DROP CONSTRAINT IF EXISTS progress_user_id_fkey;
ALTER TABLE IF EXISTS public.progress
    ADD CONSTRAINT progress_user_id_fkey FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;

-- Add user_settings table for per-user preferences
CREATE TABLE IF NOT EXISTS user_settings (
    user_id INT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    login_redirect VARCHAR(20) NOT NULL DEFAULT 'default'
);

-- Add epub_progress table for EPUB CFI-based reading position
CREATE TABLE IF NOT EXISTS epub_progress (
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    bookid BIGINT NOT NULL,
    cfi TEXT NOT NULL,
    PRIMARY KEY (user_id, bookid)
);

-- Add djvu_progress table for DJVU page-based reading position
CREATE TABLE IF NOT EXISTS djvu_progress (
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    bookid BIGINT NOT NULL,
    page INT NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id, bookid)
);

-- Add last_book column to user_settings for "return to last opened book" redirect option
ALTER TABLE IF EXISTS public.user_settings ADD COLUMN IF NOT EXISTS last_book INT;

-- Allow anonymous (not-logged-in) sessions: user_id must be nullable
ALTER TABLE IF EXISTS public.php_sessions ALTER COLUMN user_id DROP NOT NULL;

-- Drop legacy seqname table (was empty; replaced by libseqname_ts for FTS)
DROP TABLE IF EXISTS public.seqname CASCADE;

-- Add author_default_tab preference to user_settings
ALTER TABLE IF EXISTS public.user_settings ADD COLUMN IF NOT EXISTS author_default_tab VARCHAR(10) NOT NULL DEFAULT 'alpha';

-- Add book_view_mode preference to user_settings
ALTER TABLE IF EXISTS public.user_settings ADD COLUMN IF NOT EXISTS book_view_mode VARCHAR(15) NOT NULL DEFAULT 'contentonly';

-- ============================================================================
-- Migration: locally added books (addbook module)
-- local_* tables are the durable source of truth for books added by the admin;
-- the lib* tables are TRUNCATEd+reloaded on every dump import, after which
-- tools/library_op.php replays local_* rows back into them.
-- Ids come from sequences starting at 10000000 so they can never collide with
-- Flibusta dump ids (~900k as of 2026).
-- ============================================================================

CREATE SEQUENCE IF NOT EXISTS public.local_book_id_seq START WITH 10000000;
CREATE SEQUENCE IF NOT EXISTS public.local_author_id_seq START WITH 10000000;

CREATE TABLE IF NOT EXISTS public.local_books (
    bookid   BIGINT PRIMARY KEY,
    title    VARCHAR(254) NOT NULL,
    lang     CHAR(3) NOT NULL DEFAULT 'ru',
    year     SMALLINT NOT NULL DEFAULT 0,
    filetype CHAR(4) NOT NULL,
    filesize BIGINT NOT NULL DEFAULT 0,
    md5      BYTEA NOT NULL,
    added_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS public.local_authors (
    avtorid    BIGINT PRIMARY KEY,
    lastname   VARCHAR(99) NOT NULL DEFAULT '',
    firstname  VARCHAR(99) NOT NULL DEFAULT '',
    middlename VARCHAR(99) NOT NULL DEFAULT '',
    nickname   VARCHAR(33) NOT NULL DEFAULT '',
    added_at   TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- avtorid may reference either a dump author (libavtorname) or a local one
CREATE TABLE IF NOT EXISTS public.local_book_authors (
    bookid  BIGINT NOT NULL REFERENCES public.local_books(bookid) ON DELETE CASCADE,
    avtorid BIGINT NOT NULL,
    pos     SMALLINT NOT NULL DEFAULT 0,
    PRIMARY KEY (bookid, avtorid)
);

CREATE TABLE IF NOT EXISTS public.local_book_genres (
    bookid  BIGINT NOT NULL REFERENCES public.local_books(bookid) ON DELETE CASCADE,
    genreid BIGINT NOT NULL,
    PRIMARY KEY (bookid, genreid)
);

-- Trigram indexes for misspell-tolerant author/title search in the addbook
-- module. Survive the TRUNCATE+reload import cycle (indexes are kept on TRUNCATE).
CREATE INDEX IF NOT EXISTS idx_libavtorname_trgm ON public.libavtorname
    USING gin ((lastname || ' ' || firstname || ' ' || middlename || ' ' || nickname) gin_trgm_ops);
CREATE INDEX IF NOT EXISTS idx_libbook_title_trgm ON public.libbook
    USING gin (title gin_trgm_ops);

-- Keyword filter on the book list (book card keyword badges, ?kw=) does
-- ILIKE '%word%' on libbook.keywords. Kept across imports like the above.
CREATE INDEX IF NOT EXISTS idx_libbook_keywords_trgm ON public.libbook
    USING gin (keywords gin_trgm_ops);

-- ============================================================================
-- Migration: per-user hidden genres (settings module -> "Скрытые жанры")
-- Books in these genres are filtered out of the main book list.
-- Deliberately no FK to libgenrelist: that table is TRUNCATEd and reloaded on
-- every dump import, and its primary key is the pair (genreid, genrecode), so
-- genreid alone is not referenceable. Stale ids are harmless - they simply
-- match no book, and the genre may come back in a later dump.
-- ============================================================================

CREATE TABLE IF NOT EXISTS public.user_excluded_genres (
    user_id INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    genreid BIGINT NOT NULL,
    PRIMARY KEY (user_id, genreid)
);

-- Colour theme preference (settings module): auto follows the OS setting.
ALTER TABLE IF EXISTS public.user_settings ADD COLUMN IF NOT EXISTS theme VARCHAR(5) NOT NULL DEFAULT 'auto';

-- ============================================================================
-- Migration: volume layout 2 (/libraries, /workspace, /cache).
-- book_zip stores full archive paths. The archives moved:
--   /flibusta/...                       -> /libraries/flibusta/...
--   /cache/local/f.fb2.<id>-<id>.zip,
--   /cache/local/f.usr-<id>-<id>.zip    -> /libraries/local/...   (addbook, id >= 10000000)
--   any other /cache/local/*.zip        -> /libraries/local/daily/...  (daily archives)
-- tools/migrate_layout.sh moves the files the same way; the entrypoint then
-- regenerates /workspace/zip_index.php from this table. Idempotent: the WHERE
-- clauses match old paths only.
-- ============================================================================

-- The longer prefixes still fit in 64 characters, but leave room. Guarded so a
-- restart does not take an ACCESS EXCLUSIVE lock for nothing.
DO $$
BEGIN
    IF (SELECT character_maximum_length FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'book_zip' AND column_name = 'filename') < 255 THEN
        ALTER TABLE public.book_zip ALTER COLUMN filename TYPE varchar(255);
    END IF;
END $$;

UPDATE public.book_zip SET filename = '/libraries/flibusta/' || substr(filename, length('/flibusta/') + 1)
    WHERE filename LIKE '/flibusta/%';
UPDATE public.book_zip SET filename = '/libraries/local/' || substr(filename, length('/cache/local/') + 1)
    WHERE filename ~ '^/cache/local/f\.(fb2\.|usr-)[0-9]{8,}-[0-9]+\.zip$';
UPDATE public.book_zip SET filename = '/libraries/local/daily/' || substr(filename, length('/cache/local/') + 1)
    WHERE filename LIKE '/cache/local/%';

-- ============================================================================
-- Migration: library registry
-- ============================================================================

-- The registry of libraries. A book id alone identifies its library, so the id
-- ranges must never overlap - the exclusion constraint enforces it. Ids stay
-- within INT because user_settings.last_book is one. Code: application/library/.
CREATE TABLE IF NOT EXISTS public.libraries (
    id         SERIAL PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    type       VARCHAR(30) NOT NULL,
    dir        VARCHAR(60) NOT NULL UNIQUE,
    start_id   BIGINT NOT NULL,
    end_id     BIGINT NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE,
    CONSTRAINT libraries_range_check CHECK (start_id >= 0 AND start_id <= end_id AND end_id <= 2147483647),
    CONSTRAINT libraries_no_overlap EXCLUDE USING gist (int8range(start_id, end_id, '[]') WITH &&)
);

-- Books of additional libraries that Flibusta also has but that were not removed automatically;
-- refilled by every duplicate computation. kind: 'md5' or 'title+author'.
CREATE TABLE IF NOT EXISTS public.library_duplicates (
    bookid      BIGINT PRIMARY KEY REFERENCES public.local_books(bookid) ON DELETE CASCADE,
    dump_bookid BIGINT NOT NULL,
    kind        VARCHAR(20) NOT NULL,
    found_at    TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- The two built-in libraries: always present, exactly one of each.
INSERT INTO public.libraries (name, type, dir, start_id, end_id) VALUES
    ('Флибуста', 'flibusta', 'flibusta', 0, 9999999)
    ON CONFLICT DO NOTHING;
INSERT INTO public.libraries (name, type, dir, start_id, end_id, updated_at)
    SELECT 'Локальная библиотека', 'local', 'local', 10000000, 14999999,
           (SELECT MAX(added_at) FROM public.local_books)
    ON CONFLICT DO NOTHING;

-- Local book ids must stay inside the range of the local library.
ALTER SEQUENCE public.local_book_id_seq MAXVALUE 14999999;

-- ============================================================================
-- Migration: INPX libraries (application/library/InpxLibrary.php)
-- The inpx_* tables are the durable records of the imported books; like local_*
-- they are copied into the lib* tables again after every dump import.
-- ============================================================================

ALTER TABLE public.libraries ADD COLUMN IF NOT EXISTS on_the_fly BOOLEAN NOT NULL DEFAULT FALSE;
-- Choices of the last import: where the archives and the INPX came from.
ALTER TABLE public.libraries ADD COLUMN IF NOT EXISTS settings JSONB NOT NULL DEFAULT '{}';

-- Duplicates of any additional library, not of the local one only.
ALTER TABLE public.library_duplicates DROP CONSTRAINT IF EXISTS library_duplicates_bookid_fkey;

CREATE TABLE IF NOT EXISTS public.library_archives (
    id         SERIAL PRIMARY KEY,
    library_id INT NOT NULL REFERENCES public.libraries(id) ON DELETE CASCADE,
    name       TEXT NOT NULL,                    -- path relative to the library directory
    size       BIGINT NOT NULL DEFAULT 0,
    infohash   VARCHAR(64),                      -- torrent it can be fetched from, NULL = none
    file_index INT,                              -- its number in that torrent
    file_hash  TEXT,                             -- hash of the whole file, if the torrent has one
    piece_hash TEXT,                             -- fingerprint of the pieces lying inside the file
    stored     BOOLEAN NOT NULL DEFAULT FALSE,   -- the file is in the library directory
    owned      BOOLEAN NOT NULL DEFAULT FALSE,   -- downloaded by us, so we may delete it
    current    BOOLEAN NOT NULL DEFAULT TRUE,    -- part of the latest source
    UNIQUE (library_id, name)
);

CREATE TABLE IF NOT EXISTS public.inpx_books (
    bookid     BIGINT PRIMARY KEY,
    library_id INT NOT NULL REFERENCES public.libraries(id) ON DELETE CASCADE,
    source_key TEXT NOT NULL,                    -- LIBID, or archive/file.ext without one
    title      VARCHAR(254) NOT NULL,
    title1     VARCHAR(254) NOT NULL DEFAULT '',
    lang       CHAR(3) NOT NULL DEFAULT '',
    filetype   VARCHAR(10) NOT NULL,
    filesize   BIGINT NOT NULL DEFAULT 0,
    keywords   VARCHAR(255) NOT NULL DEFAULT '',
    added_at   TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    rec_hash   CHAR(32) NOT NULL,                -- of the INPX record: tells whether it changed
    hidden     BOOLEAN NOT NULL DEFAULT FALSE,
    UNIQUE (library_id, source_key)
);

-- Where the file of a book is. Several rows when a newer torrent has repacked it.
CREATE TABLE IF NOT EXISTS public.inpx_book_files (
    bookid     BIGINT NOT NULL REFERENCES public.inpx_books(bookid) ON DELETE CASCADE,
    archive_id INT NOT NULL REFERENCES public.library_archives(id) ON DELETE CASCADE,
    entry      TEXT NOT NULL,
    PRIMARY KEY (bookid, archive_id)
);
CREATE INDEX IF NOT EXISTS idx_inpx_book_files_archive ON public.inpx_book_files(archive_id);

CREATE TABLE IF NOT EXISTS public.inpx_book_authors (
    bookid  BIGINT NOT NULL REFERENCES public.inpx_books(bookid) ON DELETE CASCADE,
    avtorid BIGINT NOT NULL,
    pos     SMALLINT NOT NULL DEFAULT 0,
    PRIMARY KEY (bookid, avtorid)
);
CREATE INDEX IF NOT EXISTS idx_inpx_book_authors_avtorid ON public.inpx_book_authors(avtorid);

CREATE TABLE IF NOT EXISTS public.inpx_book_genres (
    bookid  BIGINT NOT NULL REFERENCES public.inpx_books(bookid) ON DELETE CASCADE,
    genreid BIGINT NOT NULL,
    PRIMARY KEY (bookid, genreid)
);
CREATE INDEX IF NOT EXISTS idx_inpx_book_genres_genreid ON public.inpx_book_genres(genreid);

CREATE TABLE IF NOT EXISTS public.inpx_book_series (
    bookid  BIGINT NOT NULL REFERENCES public.inpx_books(bookid) ON DELETE CASCADE,
    seqid   BIGINT NOT NULL,
    seqnumb BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (bookid, seqid)
);
CREATE INDEX IF NOT EXISTS idx_inpx_book_series_seqid ON public.inpx_book_series(seqid);

-- Series and genres unknown to Flibusta, like local_authors: one id space for all
-- additional libraries.
CREATE SEQUENCE IF NOT EXISTS public.local_series_id_seq START WITH 10000000;
CREATE SEQUENCE IF NOT EXISTS public.local_genre_id_seq START WITH 10000000;
CREATE TABLE IF NOT EXISTS public.local_series (
    seqid   BIGINT PRIMARY KEY,
    seqname VARCHAR(254) NOT NULL
);
CREATE TABLE IF NOT EXISTS public.local_genres (
    genreid   BIGINT PRIMARY KEY,
    genrecode VARCHAR(45) NOT NULL,
    genredesc VARCHAR(99) NOT NULL,
    genremeta VARCHAR(45) NOT NULL
);
