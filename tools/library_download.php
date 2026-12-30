<?php
/**
 * Downloads the archives of an INPX library from its torrent.
 *
 *     php /tools/library_download.php <library id>
 *     php /tools/library_download.php resume     start those that a restart interrupted
 *
 * Started in the background by InpxLibrary::startDownload() and by the entrypoint.
 * Holds only the library's own lock: it may run for days next to everything else.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	die("CLI only\n");
}
if (!defined('ROOT_PATH')) {
	define('ROOT_PATH', rtrim(getenv('FLIBUSTA_APP_ROOT') ?: '/application', '/') . '/');
}
require_once ROOT_PATH . 'functions.php';
require_once ROOT_PATH . 'dbinit.php';

$log = static function (string $msg): void {
	echo date('Y-m-d H:i:s ') . $msg . PHP_EOL;
};
if (($argv[1] ?? '') === 'resume') {
	foreach (library_all($dbh) as $library) {
		if ($library instanceof InpxLibrary && ($library->settings()['download'] ?? false)) {
			$log("Продолжение загрузки библиотеки «{$library->name}»");
			$library->startDownload();
		}
	}
	exit(0);
}
$library = library_get($dbh, (int)($argv[1] ?? 0));
if (!$library instanceof InpxLibrary) {
	fwrite(STDERR, "usage: php /tools/library_download.php <id of an INPX library> | resume\n");
	exit(2);
}
try {
	$library->download($log);
} catch (Throwable $e) {
	$log('ОШИБКА: ' . $e->getMessage());
	exit(1);
}
