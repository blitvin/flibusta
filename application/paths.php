<?php
/**
 * Every filesystem location the library uses, in one place.
 *
 * Three trees, kept apart on purpose:
 *
 *   /libraries  permanent books, one volume. flibusta/ is the Flibusta archive
 *               collection (a read-only mount nested in it); local/ holds books added by the addbook module,
 *               local/daily/ the Flibusta daily archives, local/attached/ the
 *               lib.a/lib.b.attached.zip sources of author photos and covers.
 *   /workspace  operational state: status of the admin command, logs, locks,
 *               timestamps, etags, the generated archive index. Never evicted.
 *   /cache      only items that can be rebuilt from the two above or from the
 *               mirror: extracted/converted books, PDFs, covers, author photos.
 *               tools/cache_sweep.php evicts from it (see diskcache.php).
 *
 * Shell scripts read the same values from tools/paths.sh - keep both in sync.
 * Self-contained (no ROOT_PATH, no DB) so that CLI tools can include it alone;
 * every define is guarded so a tool may override a path before including it.
 */

if (!defined('LIBRARIES_PATH')) { define('LIBRARIES_PATH', '/libraries/'); }
if (!defined('LIBRARY_PATH')) { define('LIBRARY_PATH', '/libraries/flibusta/'); }
if (!defined('LOCAL_LIBRARY_PATH')) { define('LOCAL_LIBRARY_PATH', '/libraries/local/'); }
if (!defined('DAILY_LIBRARY_PATH')) { define('DAILY_LIBRARY_PATH', '/libraries/local/daily/'); }
if (!defined('ATTACHED_PATH')) { define('ATTACHED_PATH', '/libraries/local/attached/'); }

if (!defined('WORKSPACE_PATH')) { define('WORKSPACE_PATH', '/workspace/'); }
if (!defined('TMP_PATH')) { define('TMP_PATH', '/workspace/tmp/'); }
if (!defined('LOCKS_PATH')) { define('LOCKS_PATH', '/workspace/locks/'); }
if (!defined('LOG_PATH')) { define('LOG_PATH', '/workspace/log/'); }
if (!defined('LOGIN_ATTEMPTS_LOG')) { define('LOGIN_ATTEMPTS_LOG', '/workspace/login_attempts/flibusta_login_attempts.log'); }
if (!defined('TIMESTAPS_PATH')) { define('TIMESTAPS_PATH', '/workspace/timestamps/'); }
if (!defined('CLEARLIST_PATH')) { define('CLEARLIST_PATH', '/workspace/clearlists/'); }
if (!defined('ETAG_PATH')) { define('ETAG_PATH', '/workspace/etag/'); }
if (!defined('ADMINOPLOCKFILE')) { define('ADMINOPLOCKFILE', '/workspace/locks/adminop.lock'); }
if (!defined('DBUPDATE_LOCK')) { define('DBUPDATE_LOCK', '/workspace/locks/dbupdate.lock'); }
if (!defined('ADMINOPSTATUSFILE')) { define('ADMINOPSTATUSFILE', '/workspace/status'); }
if (!defined('ZIP_INDEX_FILE')) { define('ZIP_INDEX_FILE', '/workspace/zip_index.php'); }
// Written by tools/migrate_layout.sh when an old-style deployment runs
// without the new volumes; the service dashboard shows it as a warning.
if (!defined('COMPAT_MODE_FILE')) { define('COMPAT_MODE_FILE', '/workspace/compat_mode'); }

if (!defined('CACHE_PATH')) { define('CACHE_PATH', '/cache/'); }
if (!defined('BOOK_CACHE_PATH')) { define('BOOK_CACHE_PATH', '/cache/books/'); }
if (!defined('PDF_CACHE_PATH')) { define('PDF_CACHE_PATH', '/cache/pdf/'); }
if (!defined('COVERS_PATH')) { define('COVERS_PATH', '/cache/covers/'); }
if (!defined('AUTHORS_PATH')) { define('AUTHORS_PATH', '/cache/authors/'); }
// Staging area for files on their way into the cache. It sits on the same volume
// as the cache so the final rename() is atomic - readers check for a cached book
// without taking its lock and must never see a half-written one. Not swept;
// emptied by the entrypoint at start-up.
if (!defined('CACHE_TMP_PATH')) { define('CACHE_TMP_PATH', '/cache/.tmp/'); }

if (!defined('SQL_PATH')) { define('SQL_PATH', '/sql/'); }

/**
 * Parses a size such as "500M", "20G", "1.5T" or a plain byte count.
 * Returns 0 for an empty or unparsable value (= no limit).
 */
function flibusta_parse_size(string $s): int
{
	$s = strtoupper(trim($s));
	if ($s === '' || !preg_match('/^(\d+(?:\.\d+)?)\s*([KMGT]?)I?B?$/', $s, $m)) {
		return 0;
	}
	$mult = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3, 'T' => 1024 ** 4][$m[2]];
	return (int)round((float)$m[1] * $mult);
}

// Cache eviction (see diskcache.php). Size 0 = no limit, nothing is evicted.
if (!defined('CACHE_MAX_SIZE')) {
	define('CACHE_MAX_SIZE', flibusta_parse_size((string)getenv('FLIBUSTA_CACHE_MAX_SIZE')));
}
if (!defined('CACHE_MIN_AGE_DAYS')) {
	// FLIBUSTA_PDF_CACHE_DAYS is the deprecated name from when only PDFs expired.
	$__days = getenv('FLIBUSTA_CACHE_MIN_AGE_DAYS') ?: (getenv('FLIBUSTA_PDF_CACHE_DAYS') ?: 30);
	// At least two days: last use is recorded at most once a day (diskcache_used()),
	// so a shorter window could evict an item a reader is using right now.
	define('CACHE_MIN_AGE_DAYS', max(2, (int)$__days));
	unset($__days);
}
if (!defined('CACHE_SWEEP_INTERVAL')) {
	define('CACHE_SWEEP_INTERVAL', max(60, (int)(getenv('FLIBUSTA_CACHE_SWEEP_INTERVAL') ?: 600)));
}
