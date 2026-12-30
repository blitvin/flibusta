<?php
// H2: validate id exactly like fb2.php / extract_author.php do.
if (isset($_GET['id']) && ctype_digit($_GET['id'])) {
	$id = (int)$_GET['id'];
} else {
	http_response_code(400);
	die();
}
error_reporting(E_ALL);
include('../init.php');
session_start();
// Book files are behind the same log-in as the catalog pages: this endpoint is
// reached directly (and from OPDS acquisition links), not only through index.php.
checkFileAccess($dbh, $webroot);
// Nothing below writes the session, and the PDF reader opens a book with several
// parallel range requests - none of them should wait on, or rewrite, the session.
session_write_close();

// Cached, and a single row - see book_meta() in functions.php.
$book = book_meta($dbh, $id);
if (!$book) {
	// Without the row there is no way to know the file's extension, so there is
	// nothing to look for in the archives. (This used to be a fatal error on
	// trim(null) instead of an answer.)
	http_response_code(404);
	echo "Book file not found in archive";
	exit;
}

$ext = strtolower(trim((string)$book->filetype));
$dbFilename = ($book->filename !== null && $book->filename !== '') ? $book->filename : null;

// If libfilename says the stored file is already a zip wrapper, skip the direct lookup.
// Otherwise use the libfilename name directly, falling back to {id}.{ext} if absent.
if ($dbFilename !== null && $ext !== 'zip' && strtolower(pathinfo($dbFilename, PATHINFO_EXTENSION)) === 'zip') {
	$fname        = null;            // no direct entry to look for
	$innerZipName = $dbFilename;     // e.g. 709533.pdf.zip
} elseif ($dbFilename !== null) {
	$fname        = $dbFilename;
	$innerZipName = $dbFilename . '.zip';
} else {
	$fname        = $id . '.' . $ext;
	$innerZipName = $id . '.' . $ext . '.zip';
}

$downloadName = $book->author_name . " - " . $book->title . " " . $id . "." . $dbFilename . "." . $ext;

function send_book_headers(string $name): void {
	header('Content-Description: File Transfer');
	header('Content-Type: application/octet-stream');
	header('Content-Disposition: attachment; filename=' . basename(rawurlencode($name)));
	header('Content-Transfer-Encoding: binary');
	header('Expires: 0');
	header('Cache-Control: must-revalidate');
	header('Pragma: public');
}

/**
 * Sends a plain file, honouring a single-range Range header.
 *
 * The in-browser PDF reader depends on this: with Accept-Ranges and a length,
 * pdf.js fetches only the parts of the file it needs to draw the page being
 * restored, instead of the whole book first. Downloads become resumable as well.
 * Multi-range requests and a stale If-Range get the whole file (RFC 9110 allows
 * ignoring Range); the ETag is what If-Range is compared against.
 */
function send_file_ranged(string $path, string $name): never {
	$size = filesize($path);
	$etag = '"' . dechex($size) . '-' . dechex(filemtime($path)) . '"';
	$start = 0;
	$end = $size - 1;
	$partial = false;

	$range = trim($_SERVER['HTTP_RANGE'] ?? '');
	$ifRange = trim($_SERVER['HTTP_IF_RANGE'] ?? '');
	if ($range !== '' && ($ifRange === '' || $ifRange === $etag)
		&& preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m) && ($m[1] !== '' || $m[2] !== '')) {
		if ($m[1] === '') {
			// bytes=-N: the last N bytes
			$start = max(0, $size - (int)$m[2]);
		} else {
			$start = (int)$m[1];
			if ($m[2] !== '') {
				$end = min((int)$m[2], $size - 1);
			}
		}
		if ($start >= $size || ($m[2] === '0' && $m[1] === '')) {
			http_response_code(416);
			header('Content-Range: bytes */' . $size);
			exit;
		}
		// bytes=9-5 is not a valid range at all: ignored, the whole file goes out.
		$partial = ($start <= $end);
		if (!$partial) {
			$start = 0;
			$end = $size - 1;
		}
	}

	send_book_headers($name);
	header('Accept-Ranges: bytes');
	header('ETag: ' . $etag);
	if ($partial) {
		http_response_code(206);
		header("Content-Range: bytes $start-$end/$size");
	}
	$length = $end - $start + 1;
	header('Content-Length: ' . $length);
	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' || $length <= 0) {
		exit;
	}

	while (ob_get_level() > 0) {
		ob_end_clean();
	}
	$src = fopen($path, 'rb');
	$dest = fopen('php://output', 'w');
	if ($src !== false) {
		fseek($src, $start);
		stream_copy_to_stream($src, $dest, $length);
		fclose($src);
	}
	fclose($dest);
	exit;
}

/**
 * The book's file cannot be produced.
 *
 * This endpoint is followed directly by a browser (the download button on the book
 * page), so it used to answer a click with a 6-byte "NO ZIP" page and HTTP 200 -
 * indistinguishable from a successful download as far as the browser is concerned.
 */
function book_not_available(int $id): never {
	book_fetch_exit($id);
	http_response_code(404);
	header('Content-Type: text/html; charset=UTF-8');
	echo "<!doctype html><meta charset='utf-8'><title>Книга недоступна</title>";
	echo "<p>Файл книги № " . intval($id) . " недоступен: его нет в локальных архивах"
		. ($id < LOCAL_ID_BASE ? ", и скачать его с зеркала Флибусты не удалось" : "") . ".</p>";
	exit;
}

// 1. Check local cache (already extracted from a previous inner-zip request)
$localPath = BOOK_CACHE_PATH . intval($id) . '.' . $ext;
if (file_exists($localPath)) {
	diskcache_used($localPath);
	send_file_ranged($localPath, $downloadName);
}

// 2. Look up the outer zip in the generated archive index (book_zip as fallback)
$zip_name = book_zip_filename($dbh, $id, 1);
if ($zip_name === '') {
	$localPath = fetchMissingBook(intval($id), $ext);
	if ($localPath !== null) {
		send_file_ranged($localPath, $downloadName);
	}
	book_not_available($id);
}
$zip = new ZipArchive();

if ($zip->open($zip_name) !== true) {
	error_log("usr.php: cannot open archive $zip_name for book $id");
	book_not_available($id);
}

// 3. File directly in outer zip — serve as normal.
// Skip if fname is null or is itself a zip (libfilename already pointed at an inner zip) -
// unless the zip is the book, as with one whose real format is unknown.
if ($fname !== null && ($ext === 'zip' || strtolower(pathinfo($fname, PATHINFO_EXTENSION)) !== 'zip') && $zip->locateName($fname) !== false) {
	// A PDF is extracted once so the reader can fetch it in ranges (see
	// pdf_plain_file()); if that fails it is streamed from the zip like the rest.
	if ($ext === 'pdf') {
		$plainPath = pdf_plain_file(intval($id), $zip_name, $fname);
		if ($plainPath !== null) {
			$zip->close();
			send_file_ranged($plainPath, $downloadName);
		}
	}
	send_book_headers($downloadName);
	$dest = fopen('php://output', 'w');
	$src = $zip->getStream($fname);
	stream_copy_to_stream($src, $dest);
	fclose($src);
	fclose($dest);
	$zip->close();
	exit;
}

$zip->close();

// 4. File missing from outer zip — try inner-zip extraction
$localPath = resolve_inner_zip_book($zip_name, intval($id), $innerZipName, $ext);
if ($localPath !== null) {
	send_file_ranged($localPath, $downloadName);
}

// 5. Not in local zips — try downloading from Flibusta
$localPath = fetchMissingBook(intval($id), $ext);
if ($localPath !== null) {
	send_file_ranged($localPath, $downloadName);
}

book_fetch_exit($id);
http_response_code(404);
echo "Book file not found in archive";
