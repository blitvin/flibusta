<?php
/**
 * Counts /cache and evicts the least recently used items when it is over
 * FLIBUSTA_CACHE_MAX_SIZE. See application/diskcache.php for the rules.
 *
 * Normally started in the background by diskcache_added() after an insert, and
 * once by the entrypoint at container start. Safe to run by hand:
 *
 *     docker exec -u www-data flibusta-fpm php /tools/cache_sweep.php
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	die("CLI only\n");
}

$appRoot = getenv('FLIBUSTA_APP_ROOT') ?: '/application/';
if (substr($appRoot, -1) !== '/') {
	$appRoot .= '/';
}
require_once $appRoot . 'paths.php';
require_once $appRoot . 'cache.php';
require_once $appRoot . 'diskcache.php';

$started = microtime(true);
$res = diskcache_sweep();
$prefix = '[' . date('Y-m-d H:i:s') . '] cache_sweep: ';
if ($res === null) {
	echo $prefix . "another sweep is running, skipped\n";
	exit(0);
}
printf("%stotal %s, limit %s, min age %d days; removed %d items (%s), now %s, %.1fs\n",
	$prefix,
	diskcache_human($res['total']),
	$res['limit'] > 0 ? diskcache_human($res['limit']) : 'none',
	CACHE_MIN_AGE_DAYS,
	$res['removed'],
	diskcache_human($res['freed']),
	diskcache_human($res['remaining']),
	microtime(true) - $started);
if ($res['limit'] > 0 && $res['remaining'] > $res['limit']) {
	echo $prefix . "still over the limit: everything left was used within the last "
		. CACHE_MIN_AGE_DAYS . " days\n";
}
