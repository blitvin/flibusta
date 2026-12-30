<?php
/**
 * Fetches one book of an INPX library from its torrent into the book cache.
 *
 *     php /tools/library_fetch.php <book id> <format>
 *
 * Started in the background by InpxLibrary::fetchBook(), which waits for the result.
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

$bookId = (int)($argv[1] ?? 0);
$library = library_for_book($dbh, $bookId);
if (!$library instanceof InpxLibrary || !preg_match('/^[a-z0-9]{1,10}$/', $argv[2] ?? '')) {
	fwrite(STDERR, "usage: php /tools/library_fetch.php <id of a book of an INPX library> <format>\n");
	exit(2);
}
$library->fetchNow($bookId, $argv[2], static function (string $msg): void {
	echo date('Y-m-d H:i:s ') . $msg . PHP_EOL;
});
