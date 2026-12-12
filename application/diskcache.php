<?php
/**
 * Size-bounded eviction for /cache.
 *
 * /cache holds only things that can be rebuilt: books extracted from the library
 * archives or downloaded from the mirror, fbc conversions, comic pages, PDFs
 * copied out for range requests, covers and author photos. When their total size
 * exceeds FLIBUSTA_CACHE_MAX_SIZE, tools/cache_sweep.php deletes the items used
 * longest ago - but never one used within FLIBUSTA_CACHE_MIN_AGE_DAYS - until the
 * total drops to CACHE_SWEEP_LOW_WATER of the limit.
 *
 * Last use is the file's atime, set explicitly by diskcache_used() at most once a
 * day. Not mtime: usr.php derives ETag/Last-Modified from mtime and the cover
 * markers compare against it, so touching mtime would invalidate both. An
 * explicit utimensat() works on noatime/relatime mounts too; the sweep takes
 * max(atime, mtime), so an item never touched still counts from its creation.
 *
 * When to sweep: the cache only grows on inserts, so every insert reports its
 * size through diskcache_added(), which starts a background sweep when
 *   - a limit is configured, and
 *   - with Redis: the running total (diskcache:size) exceeds the limit or is
 *     unknown (key expired or never set - the sweep then re-counts it);
 *     without Redis: always, and
 *   - the previous sweep started more than CACHE_SWEEP_INTERVAL seconds ago.
 * The interval is what keeps a cache that is over the limit, but holds nothing
 * old enough to evict, from re-scanning on every single insert.
 *
 * Needs paths.php; uses cache.php (Redis) when it is loaded, works without it.
 */

require_once __DIR__ . '/paths.php';

/** The sweep stops deleting once the total is at or below this share of the limit. */
const CACHE_SWEEP_LOW_WATER = 0.9;
/** Redis key of the running total; carries a TTL so a stale value heals itself. */
const DISKCACHE_SIZE_KEY = 'diskcache:size';
const DISKCACHE_SIZE_TTL = 86400;

/** The directories the sweep owns. Nothing outside them is ever deleted. */
function diskcache_dirs(): array
{
	return [BOOK_CACHE_PATH, PDF_CACHE_PATH, COVERS_PATH, AUTHORS_PATH];
}

/**
 * Records that a cached file was just used. Cheap: one stat, a utime at most once
 * a day. For a directory unit (a comic) pass one of its files - the sweep judges a
 * directory by the files in it.
 */
function diskcache_used(string $path): void
{
	$atime = @fileatime($path);
	if ($atime === false || $atime >= time() - 86400) {
		return;
	}
	$mtime = @filemtime($path);
	if ($mtime !== false) {
		@touch($path, $mtime, time());
	}
}

/** The Redis handle for size accounting, or null when Redis is off or failed. */
function diskcache_redis(): ?Redis
{
	return function_exists('cache_handle') ? cache_handle() : null;
}

/**
 * Accounts for $bytes just added to the cache and starts a background sweep when
 * the gates in the header comment say so. Call after the item is in place.
 */
function diskcache_added(int $bytes): void
{
	if (CACHE_MAX_SIZE <= 0) {
		return;
	}
	$needSweep = true;
	$r = diskcache_redis();
	if ($r !== null) {
		try {
			$known = $r->get(DISKCACHE_SIZE_KEY);
			if ($known !== false && $known !== null) {
				$total = $r->incrBy(DISKCACHE_SIZE_KEY, max(0, $bytes));
				$needSweep = $total > CACHE_MAX_SIZE;
			}
		} catch (Throwable $e) {
			if (function_exists('cache_failed')) {
				cache_failed($e);
			}
		}
	}
	if ($needSweep) {
		diskcache_request_sweep();
	}
}

/** Size of a file, or of a directory tree. */
function diskcache_path_size(string $path): int
{
	return diskcache_tree_stats($path)[0];
}

/**
 * [total size, last use] of a directory tree. Last use is the newest
 * max(atime, mtime) among its files, not the directory's own atime: listing
 * the directory - which this very scan does - may bump that under relatime,
 * whereas stat() never touches a file's atime.
 *
 * @return array{0:int, 1:int}
 */
function diskcache_tree_stats(string $path): array
{
	if (is_link($path) || !is_dir($path)) {
		$st = @lstat($path);
		return $st === false ? [0, 0] : [(int)$st['size'], max((int)$st['atime'], (int)$st['mtime'])];
	}
	$size = 0;
	$used = 0;
	try {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
		foreach ($it as $f) {
			if ($f->isFile()) {
				$size += $f->getSize();
				$used = max($used, $f->getATime(), $f->getMTime());
			}
		}
	} catch (Throwable $e) {
		// vanished while we looked: whatever was counted is good enough
	}
	return [$size, $used];
}

/** Starts tools/cache_sweep.php in the background unless one started recently. */
function diskcache_request_sweep(): void
{
	$stamp = TIMESTAPS_PATH . 'cache_sweep';
	clearstatcache(true, $stamp);
	$last = @filemtime($stamp);
	if ($last !== false && $last > time() - CACHE_SWEEP_INTERVAL) {
		return;
	}
	// Claim the slot before launching, so concurrent inserts launch one sweep.
	if (!@touch($stamp)) {
		return;
	}
	$cmd = 'nohup php /tools/cache_sweep.php >> ' . escapeshellarg(LOG_PATH . 'cache_sweep.log') . ' 2>&1 &';
	@exec($cmd);
}

/** Sets the running total after a full count, or forgets it (null). */
function diskcache_set_total(?int $bytes): void
{
	$r = diskcache_redis();
	if ($r === null) {
		return;
	}
	try {
		if ($bytes === null) {
			$r->del(DISKCACHE_SIZE_KEY);
		} else {
			$r->setex(DISKCACHE_SIZE_KEY, DISKCACHE_SIZE_TTL, (string)$bytes);
		}
	} catch (Throwable $e) {
		if (function_exists('cache_failed')) {
			cache_failed($e);
		}
	}
}

/** The running total from Redis, or null when unknown. */
function diskcache_known_total(): ?int
{
	$r = diskcache_redis();
	if ($r === null) {
		return null;
	}
	try {
		$v = $r->get(DISKCACHE_SIZE_KEY);
	} catch (Throwable $e) {
		return null;
	}
	return ($v === false || $v === null) ? null : (int)$v;
}

/**
 * Every evictable unit: each entry of the cache directories, except that
 * books/comic/ and books/fb2img/ are containers whose per-book directories are the units.
 *
 * @return list<array{path:string, size:int, used:int}>
 */
function diskcache_scan(): array
{
	$units = [];
	$add = static function (string $path) use (&$units): void {
		[$size, $used] = diskcache_tree_stats($path);
		if ($used === 0 && !file_exists($path)) {
			return;   // vanished between the listing and the stat
		}
		$units[] = ['path' => $path, 'size' => $size, 'used' => $used];
	};
	foreach (diskcache_dirs() as $dir) {
		foreach (@scandir($dir) ?: [] as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$path = $dir . $name;
			if ($dir === BOOK_CACHE_PATH && ($name === 'comic' || $name === 'fb2img') && is_dir($path)) {
				foreach (@scandir($path) ?: [] as $sub) {
					if ($sub !== '.' && $sub !== '..') {
						$add($path . '/' . $sub);
					}
				}
				continue;
			}
			$add($path);
		}
	}
	return $units;
}

/** Deletes a file or a directory tree. */
function diskcache_remove(string $path): bool
{
	if (is_link($path) || !is_dir($path)) {
		return @unlink($path);
	}
	try {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $f) {
			$f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}
	} catch (Throwable $e) {
		// fall through: rmdir below reports whether it worked
	}
	return @rmdir($path);
}

/**
 * Counts the cache and, when it is over the limit, evicts the least recently used
 * items that are older than the minimum age. Returns null when another sweep holds
 * the lock, otherwise a summary.
 *
 * @return array{total:int, freed:int, removed:int, remaining:int, limit:int}|null
 */
function diskcache_sweep(): ?array
{
	$lockFh = @fopen(LOCKS_PATH . 'cache_sweep.lock', 'c');
	if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
		return null;
	}
	try {
		$units = diskcache_scan();
		$total = 0;
		foreach ($units as $u) {
			$total += $u['size'];
		}
		$before = $total;
		$freed = 0;
		$removed = 0;

		if (CACHE_MAX_SIZE > 0 && $total > CACHE_MAX_SIZE) {
			usort($units, static fn(array $a, array $b): int => $a['used'] <=> $b['used']);
			$target = (int)(CACHE_MAX_SIZE * CACHE_SWEEP_LOW_WATER);
			$minUse = time() - CACHE_MIN_AGE_DAYS * 86400;
			foreach ($units as $u) {
				if ($total <= $target || $u['used'] >= $minUse) {
					break;   // sorted by last use: everything after is newer still
				}
				if (diskcache_remove($u['path'])) {
					$total -= $u['size'];
					$freed += $u['size'];
					$removed++;
				}
			}
		}
		diskcache_set_total($total);
		return ['total' => $before, 'freed' => $freed, 'removed' => $removed,
			'remaining' => $total, 'limit' => CACHE_MAX_SIZE];
	} finally {
		flock($lockFh, LOCK_UN);
		fclose($lockFh);
	}
}

/** Bytes formatted for people. */
function diskcache_human(int $bytes): string
{
	$units = ['B', 'KB', 'MB', 'GB', 'TB'];
	$i = 0;
	$v = (float)$bytes;
	while ($v >= 1024 && $i < count($units) - 1) {
		$v /= 1024;
		$i++;
	}
	return ($i === 0 ? (string)$bytes : number_format($v, 1, '.', '')) . ' ' . $units[$i];
}
