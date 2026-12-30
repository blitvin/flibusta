<?php
/**
 * The Flibusta collection: catalogue from the DB dumps, books from Flibusta's own
 * archives plus the daily ones. Its operations (dump import, archive rescan, daily
 * updates) stay on the service page.
 */
class FlibustaLibrary extends Library
{
	/** The library without reading its row - see library_for_book(). */
	public static function builtin(PDO $dbh): self
	{
		return new self($dbh, (object)['id' => 0, 'name' => 'Флибуста', 'type' => 'flibusta',
			'dir' => 'flibusta', 'start_id' => 0, 'end_id' => LOCAL_ID_BASE - 1]);
	}

	public static function typeLabel(): string
	{
		return 'Флибуста';
	}

	public function supports(string $op): bool
	{
		return $op === self::OP_FETCH
			&& defined('FLIBUSTA_MISSING_BOOK_DOWNLOAD') && FLIBUSTA_MISSING_BOOK_DOWNLOAD
			&& FLIBUSTA_URL !== '';
	}

	/**
	 * Besides the main collection and the daily archives, Flibusta archives may lie
	 * directly in the local directory, where older versions accepted them.
	 */
	public function archiveDirs(): array
	{
		return [LIBRARY_PATH, LOCAL_LIBRARY_PATH, DAILY_LIBRARY_PATH];
	}

	public function archivesOverlap(): bool
	{
		return true;
	}

	/** How fresh the imported dump is. */
	public function lastUpdate(): ?string
	{
		$st = $this->dbh->prepare('SELECT MAX("time") FROM libbook WHERE bookid BETWEEN ? AND ?');
		$st->execute([$this->startId, $this->endId]);
		return $st->fetchColumn() ?: null;
	}

	protected function archiveBytes(): int
	{
		$bytes = 0;
		foreach ([LIBRARY_PATH, DAILY_LIBRARY_PATH] as $dir) {
			foreach (glob($dir . '*.zip') ?: [] as $f) {
				$bytes += (int)@filesize($f);
			}
		}
		return $bytes;
	}

	/**
	 * The archive index only knows id ranges, so the archives are opened and searched
	 * for the names fb2.php and usr.php would try, including a one-book inner zip.
	 */
	public function availableBooks(array $books): array
	{
		require_once __DIR__ . '/../functions.php';
		$byArchive = [];
		foreach ($books as $id => $ext) {
			$zipPath = book_zip_filename($this->dbh, $id, $ext === 'fb2' ? 0 : 1);
			if ($zipPath !== '') {
				$byArchive[$zipPath][] = $id;
			}
		}
		$found = [];
		foreach ($byArchive as $zipPath => $ids) {
			$zip = new ZipArchive();
			if ($zip->open($zipPath) !== true) {
				continue;
			}
			$names = [];
			foreach (array_chunk($ids, 1000) as $chunk) {
				$names += $this->dbh->query("SELECT bookid, filename FROM libfilename WHERE bookid IN ("
					. implode(',', $chunk) . ")")->fetchAll(PDO::FETCH_KEY_PAIR);
			}
			foreach ($ids as $id) {
				foreach (["$id.{$books[$id]}", (string)($names[$id] ?? '')] as $name) {
					if ($name !== '' && ($zip->locateName($name) !== false || $zip->locateName("$name.zip") !== false)) {
						$found[] = $id;
						break;
					}
				}
			}
			$zip->close();
		}
		return $found;
	}

	public function hasBookFile(int $id, string $ext): bool
	{
		return $this->availableBooks([$id => $ext]) !== [];
	}

	/** Downloads the book from the configured Flibusta mirror. */
	public function fetchBook(int $id, string $ext): ?string
	{
		if (!$this->supports(self::OP_FETCH)) {
			return null;
		}
		$localPath = BOOK_CACHE_PATH . $id . '.' . $ext;
		if (file_exists($localPath)) {
			diskcache_used($localPath);
			return $localPath;
		}

		$lockPath = LOCKS_PATH . 'book_' . $id . '_' . $ext . '.lock';
		$lockFh = fopen($lockPath, 'c');
		if ($lockFh === false) {
			return null;
		}
		flock($lockFh, LOCK_EX);

		try {
			if (file_exists($localPath)) {
				return $localPath;
			}

			$url = FLIBUSTA_URL . '/b/' . $id . '/' . $ext;
			$tmpPath = CACHE_TMP_PATH . 'book_' . $id . '_' . uniqid();

			$ch = curl_init($url);
			$fh = fopen($tmpPath, 'wb');
			curl_setopt_array($ch, [
				CURLOPT_FILE           => $fh,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_FAILONERROR    => true,
			]);
			$ok        = curl_exec($ch);
			$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$finalUrl  = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
			$contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
			fclose($fh);
			if (!$ok || $httpCode !== 200 || !file_exists($tmpPath) || filesize($tmpPath) < 100) {
				@unlink($tmpPath);
				error_log("fetchBook: failed to download book $id.$ext from $url (HTTP $httpCode)");
				return null;
			}

			// The mirror answers "not available" with an ordinary HTML page and HTTP
			// 200, which passed every check above and was then cached in
			// BOOK_CACHE_PATH under the book's own name - so the reader was served
			// a web page as the book, for good. Reject markup unless the book really
			// is html; the fb2 sniff below is separate because fb2 is XML.
			if (!in_array($ext, ['html', 'htm'], true)) {
				$head = (string)@file_get_contents($tmpPath, false, null, 0, 512);
				$looksLikeHtml = stripos($contentType, 'text/html') === 0
					|| preg_match('/^\s*(<!doctype\s+html|<html[\s>])/i', $head) === 1;
				if ($looksLikeHtml) {
					@unlink($tmpPath);
					error_log("fetchBook: $url returned an HTML page rather than book $id.$ext"
						. " (content-type: $contentType) - not caching it");
					return null;
				}
			}

			// For fb2: the server may redirect to a .fb2.zip — extract the fb2 entry directly.
			if ($ext === 'fb2' && str_ends_with(strtolower(parse_url($finalUrl, PHP_URL_PATH) ?? ''), '.zip')) {
				$zip = new ZipArchive();
				if ($zip->open($tmpPath) !== true) {
					@unlink($tmpPath);
					error_log("fetchBook: downloaded file for book $id is not a valid zip");
					return null;
				}
				$foundName = null;
				for ($i = 0; $i < $zip->numFiles; $i++) {
					$name = $zip->getNameIndex($i);
					if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'fb2') {
						$foundName = $name;
						break;
					}
				}
				if ($foundName === null) {
					$zip->close();
					@unlink($tmpPath);
					error_log("fetchBook: no fb2 entry found in downloaded zip for book $id");
					return null;
				}
				// Through a second staging file, so the cached fb2 appears in one rename.
				$tmpFb2 = $tmpPath . '.fb2';
				$srcStream = $zip->getStream($foundName);
				$dstFh = fopen($tmpFb2, 'wb');
				stream_copy_to_stream($srcStream, $dstFh);
				fclose($srcStream);
				fclose($dstFh);
				$zip->close();
				@unlink($tmpPath);
				if (!rename($tmpFb2, $localPath)) {
					@unlink($tmpFb2);
					return null;
				}
				diskcache_added((int)filesize($localPath));
				return $localPath;
			}

			if (!rename($tmpPath, $localPath)) {
				@unlink($tmpPath);
				return null;
			}
			diskcache_added((int)filesize($localPath));
			return $localPath;
		} finally {
			flock($lockFh, LOCK_UN);
			fclose($lockFh);
		}
	}
}
