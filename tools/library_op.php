<?php
/**
 * Library operations for the shell scripts.
 *
 *     php /tools/library_op.php replay|dedup [library id]
 *
 *   replay  put the books of additional libraries back into the lib* tables after
 *           a dump import has truncated them; FTS vectors and the archive index are
 *           rebuilt by the later steps of app_import_sql.sh
 *   dedup   re-compute duplicates against Flibusta; needs a current archive index
 *
 * Without an id, runs for every library that has the operation. The caller holds
 * the locks. Prints progress to stdout, which is the admin status page, and a copy
 * to log/library_op.log.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	die("CLI only\n");
}
error_reporting(E_ALL);

$appRoot = rtrim(getenv('FLIBUSTA_APP_ROOT') ?: '/application', '/') . '/';
if (!defined('ROOT_PATH')) {
	define('ROOT_PATH', $appRoot);
}
require_once $appRoot . 'functions.php';
require_once $appRoot . 'cache.php';
require_once $appRoot . 'dbinit.php';

$op = $argv[1] ?? '';
$libraryId = isset($argv[2]) ? (int)$argv[2] : null;
if (!in_array($op, ['replay', 'dedup'], true)) {
	fwrite(STDERR, "usage: php /tools/library_op.php replay|dedup [library id]\n");
	exit(2);
}

$log = static function (string $msg): void {
	echo $msg . PHP_EOL;
	@file_put_contents(LOG_PATH . 'library_op.log', date('Y-m-d H:i:s ') . $msg . PHP_EOL, FILE_APPEND);
};

if (getenv('FLIBUSTA_LOCAL_DUPLICATE_POLICY')) {
	$log('FLIBUSTA_LOCAL_DUPLICATE_POLICY больше не используется: удаляются только полностью совпадающие файлы, остальные совпадения показаны на странице библиотеки');
}

$failed = false;
try {
	if ($libraryId === null) {
		$libraries = library_all($dbh);
	} else {
		$library = library_get($dbh, $libraryId);
		if ($library === null) {
			$log("Библиотека $libraryId не найдена");
			exit(1);
		}
		$libraries = [$library];
	}
	foreach ($libraries as $library) {
		try {
			if ($op === 'replay') {
				$library->replayAfterImport($log);
			} elseif ($library->supports(Library::OP_DEDUP)) {
				$r = $library->recomputeDuplicates($log);
				$log("{$library->name}: удалено дубликатов {$r['removed']}, требуют внимания {$r['listed']}, ошибок {$r['failed']}");
				$failed = $failed || $r['failed'] > 0;
			} elseif ($libraryId !== null) {
				$log("{$library->name}: операция не поддерживается");
				$failed = true;
			}
		} catch (Throwable $e) {
			$log("ОШИБКА, библиотека «{$library->name}»: " . $e->getMessage());
			$failed = true;
		}
	}
} catch (Throwable $e) {
	$log('ОШИБКА: ' . $e->getMessage());
	$failed = true;
}
exit($failed ? 1 : 0);
