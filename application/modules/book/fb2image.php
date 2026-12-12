<?php
/**
 * /book/image/<id>?id=<image id> — one illustration of an fb2 book.
 *
 * The reader view (content.php) streams the book text and points each <image> at
 * this URL instead of inlining the picture as base64, which is what kept the old
 * renderer from showing big illustrated books.
 *
 * The first request for a book streams the whole fb2 once with XMLReader and
 * writes every <binary> to BOOK_CACHE_PATH/fb2img/<book>/, under a per-book lock
 * so a page with fifty pictures does not unpack the book fifty times. The
 * directory is one eviction unit of the disk cache, like a comic's.
 *
 * The image id comes from an untrusted book and from the query string, so it is
 * never used as a path: a file is named sha1(id) plus an extension chosen from a
 * fixed list of image types.
 *
 * Included from modules/book/module.conf, which has already fetched $book and
 * whose caller has already checked the reader's access.
 */
global $book, $dbh;

const FB2_IMAGE_TYPES = [
	'image/jpeg' => 'jpg',
	'image/jpg'  => 'jpg',
	'image/png'  => 'png',
	'image/gif'  => 'gif',
	'image/webp' => 'webp',
];

session_write_close();   // pictures load in parallel; none of them needs the session

function fb2image_fail(int $code): never {
	while (ob_get_level() > 0) {
		ob_end_clean();
	}
	http_response_code($code);
	exit;
}

$_dblock = fopen(DBUPDATE_LOCK, 'r');
if ($_dblock === false || flock($_dblock, LOCK_SH | LOCK_NB) === false) {
	fb2image_fail(503);
}

$bid = isset($book->bookid) ? (int)$book->bookid : 0;
$imageId = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
if ($bid <= 0 || $imageId === '' || strtolower(trim((string)$book->filetype)) !== 'fb2') {
	fb2image_fail(404);
}

/**
 * The cached file of one illustration, or null. Probes the few allowed
 * extensions rather than keeping an index, so there is nothing else to go stale.
 */
function fb2image_find(string $dir, string $imageId): ?array {
	$base = $dir . sha1($imageId) . '.';
	foreach (array_unique(array_values(FB2_IMAGE_TYPES)) as $ext) {
		if (is_file($base . $ext)) {
			return [$base . $ext, $ext === 'jpg' ? 'image/jpeg' : 'image/' . $ext];
		}
	}
	return null;
}

/**
 * Writes every illustration of the book into $dir. The files are first collected
 * in a staging directory on the cache volume and published by one rename(), so a
 * concurrent request never sees a half-extracted book.
 */
function fb2image_extract($dbh, int $bid, string $dir): bool {
	$res = fb2_stream_uri($dbh, $bid);
	if ($res['uri'] === null) {
		return false;
	}
	$reader = fb2_open_reader($res['uri']);
	if ($reader === null) {
		error_log("fb2image: book $bid: cannot open {$res['uri']}");
		return false;
	}
	$tmpDir = CACHE_TMP_PATH . 'fb2img_' . $bid . '_' . uniqid();
	if (!@mkdir($tmpDir, 0755, true)) {
		error_log("fb2image: cannot create $tmpDir");
		$reader->close();
		return false;
	}

	$prevErrors = libxml_use_internal_errors(true);
	$count = 0;
	while ($reader->read()) {
		if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'binary') {
			continue;
		}
		$id = (string)$reader->getAttribute('id');
		$type = strtolower(trim((string)$reader->getAttribute('content-type')));
		$ext = FB2_IMAGE_TYPES[$type] ?? null;
		if ($id === '' || $ext === null) {
			continue;
		}
		$data = base64_decode($reader->readString());   // tolerates the line breaks in the text
		if ($data === false || $data === '') {
			continue;
		}
		if (@file_put_contents($tmpDir . '/' . sha1($id) . '.' . $ext, $data) !== false) {
			$count++;
		}
		$data = null;
	}
	libxml_clear_errors();
	libxml_use_internal_errors($prevErrors);
	$reader->close();

	// Published even when empty (or the file was cut short): the directory is
	// also the marker that this book was already looked at.
	$parent = dirname(rtrim($dir, '/'));
	if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
		error_log("fb2image: cannot create $parent");
		comic_rmtree($tmpDir);
		return false;
	}
	if (!@rename($tmpDir, rtrim($dir, '/'))) {
		error_log("fb2image: cannot install illustrations of book $bid at $dir");
		comic_rmtree($tmpDir);
		return false;
	}
	diskcache_added(diskcache_path_size($dir));
	return true;
}

$dir = fb2_image_dir($bid);
if (!is_dir($dir)) {
	$lockFh = fopen(LOCKS_PATH . 'fb2img_' . $bid . '.lock', 'c');
	if ($lockFh === false) {
		fb2image_fail(500);
	}
	flock($lockFh, LOCK_EX);
	try {
		// Another request may have extracted it while this one waited.
		if (!is_dir($dir) && !fb2image_extract($dbh, $bid, $dir)) {
			fb2image_fail(404);
		}
	} finally {
		flock($lockFh, LOCK_UN);
		fclose($lockFh);
	}
}

$found = fb2image_find($dir, $imageId);
if ($found === null) {
	fb2image_fail(404);
}
[$file, $mime] = $found;
diskcache_used($file);

while (ob_get_level() > 0) {
	ob_end_clean();
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($file);
exit;
