<?php
require_once __DIR__ . '/../cache.php';
require_once __DIR__ . '/../zipindex.php';
require_once __DIR__ . '/../diskcache.php';

/** Thrown when an operation is called on a library whose type does not have it. */
class LibraryUnsupportedException extends RuntimeException {}

/**
 * One library: a row of the `libraries` table plus the code of its type.
 *
 * A library owns a directory under /libraries and a range of book ids, so a book
 * id alone tells which library the book belongs to (library_for_book()).
 *
 * What differs between types - how books are added, deleted, fetched, compared
 * with Flibusta - is implemented by a subclass. Everything here is the behaviour
 * of a type that does NOT support the operation; supports() says which ones it
 * does, and the admin pages offer only those.
 */
abstract class Library
{
	const OP_ADD    = 'add';      // add a single book by hand
	const OP_DELETE = 'delete';   // delete a single book
	const OP_DEDUP  = 'dedup';    // re-compute duplicates against Flibusta
	const OP_FETCH  = 'fetch';    // download a missing book on the fly
	const OP_IMPORT = 'import';   // (re-)import from an external catalogue
	const OP_DROP   = 'drop';     // delete the whole library

	public readonly int $id;
	public readonly string $name;
	public readonly string $type;
	public readonly string $dir;
	public readonly int $startId;
	public readonly int $endId;
	public readonly ?string $updatedAt;
	public readonly bool $onTheFly;       // books are fetched one by one, archives are not downloaded
	protected PDO $dbh;

	public function __construct(PDO $dbh, object $row)
	{
		$this->dbh       = $dbh;
		$this->id        = (int)$row->id;
		$this->name      = (string)$row->name;
		$this->type      = (string)$row->type;
		$this->dir       = (string)$row->dir;
		$this->startId   = (int)$row->start_id;
		$this->endId     = (int)$row->end_id;
		$this->updatedAt = $row->updated_at ?? null;
		$this->onTheFly  = (bool)($row->on_the_fly ?? false);
	}

	/** Human-readable name of the type. */
	abstract public static function typeLabel(): string;

	/** Whether an administrator may create libraries of this type. */
	public static function creatable(): bool
	{
		return false;
	}

	public function supports(string $op): bool
	{
		return false;
	}

	/** Directory of the library, with a trailing slash. */
	public function path(): string
	{
		return LIBRARIES_PATH . $this->dir . '/';
	}

	public function containsId(int $bookId): bool
	{
		return $bookId >= $this->startId && $bookId <= $this->endId;
	}

	/**
	 * Which of the given books have their file here. For checking many books: each
	 * archive is opened once.
	 * @param array<int,string> $books id => format
	 * @return list<int>
	 */
	public function availableBooks(array $books): array
	{
		return [];
	}

	/** Directories update_zip_list.php looks for this library's archives in. */
	public function archiveDirs(): array
	{
		return [$this->path()];
	}

	/**
	 * Whether archives may repeat each other's books, so that only a minimal set
	 * covering all ids is indexed. Otherwise every archive is.
	 */
	public function archivesOverlap(): bool
	{
		return false;
	}

	/**
	 * Downloads a book that is in no local archive.
	 * Returns the path of the file in BOOK_CACHE_PATH, or null.
	 */
	public function fetchBook(int $bookId, string $ext): ?string
	{
		return null;
	}

	/**
	 * Deletes one book. With $remapTo, favorites and reading positions move to
	 * that book instead of being deleted. Returns false when the book is gone from
	 * the catalogue but its file could not be removed.
	 */
	public function deleteBook(int $bookId, ?int $remapTo = null): bool
	{
		throw new LibraryUnsupportedException("Библиотека «{$this->name}» не поддерживает удаление книг");
	}

	/**
	 * Compares the library with Flibusta and drops the books Flibusta has too.
	 * @param callable(string):void $log
	 * @return array{removed:int, listed:int, failed:int}
	 */
	public function recomputeDuplicates(callable $log): array
	{
		throw new LibraryUnsupportedException("Библиотека «{$this->name}» не поддерживает пересчёт дубликатов");
	}

	/**
	 * Puts the library's records back into the lib* tables after a dump import,
	 * which truncates them. Nothing to do for a library that lives in the dump.
	 * @param callable(string):void $log
	 */
	public function replayAfterImport(callable $log): void
	{
	}

	public function bookCount(): int
	{
		$st = $this->dbh->prepare("SELECT COUNT(*) FROM libbook WHERE bookid BETWEEN ? AND ? AND deleted = '0'");
		$st->execute([$this->startId, $this->endId]);
		return (int)$st->fetchColumn();
	}

	/** Date of the last change of the contents, as stored in the DB, or null. */
	public function lastUpdate(): ?string
	{
		return $this->updatedAt;
	}

	/** @return array{books:int, formats:array<string,int>, bytes:int, maxId:?int} */
	public function stats(): array
	{
		$st = $this->dbh->prepare("SELECT lower(trim(filetype)) AS ft, COUNT(*) AS cnt, MAX(bookid) AS maxid
			FROM libbook WHERE bookid BETWEEN ? AND ? AND deleted = '0' GROUP BY 1 ORDER BY 2 DESC, 1");
		$st->execute([$this->startId, $this->endId]);
		$formats = [];
		$maxId = null;
		foreach ($st->fetchAll(PDO::FETCH_OBJ) as $r) {
			$formats[(string)$r->ft] = (int)$r->cnt;
			$maxId = max($maxId ?? 0, (int)$r->maxid);
		}
		return ['books' => array_sum($formats), 'formats' => $formats,
			'bytes' => $this->archiveBytes(), 'maxId' => $maxId];
	}

	/** Total size of the archives; subdirectories are not descended into. */
	protected function archiveBytes(): int
	{
		$bytes = 0;
		foreach (glob($this->path() . '*.zip') ?: [] as $f) {
			$bytes += (int)@filesize($f);
		}
		return $bytes;
	}

	/** Records that the contents have just changed. */
	protected function touch(): void
	{
		$this->dbh->prepare("UPDATE libraries SET updated_at = date_trunc('second', CURRENT_TIMESTAMP) WHERE id = ?")
			->execute([$this->id]);
	}

	/**
	 * Moves favorites, reading positions and "last book" to another book, or
	 * deletes them when there is none. Returns the ids of the users affected.
	 * @return list<int>
	 */
	protected function releaseUserData(int $from, ?int $to): array
	{
		$dbh = $this->dbh;
		if ($to !== null) {
			// Rows that would collide with the user's own row for $to stay behind and
			// are deleted below.
			foreach (['progress', 'epub_progress', 'djvu_progress'] as $t) {
				$dbh->prepare("UPDATE $t SET bookid = ? WHERE bookid = ?
					AND NOT EXISTS (SELECT 1 FROM $t t2 WHERE t2.user_id = $t.user_id AND t2.bookid = ?)")
					->execute([$to, $from, $to]);
			}
		}
		foreach (['progress', 'epub_progress', 'djvu_progress'] as $t) {
			$dbh->prepare("DELETE FROM $t WHERE bookid = ?")->execute([$from]);
		}

		$st = $dbh->prepare("SELECT user_id FROM fav WHERE bookid = ?");
		$st->execute([$from]);
		$users = $st->fetchAll(PDO::FETCH_COLUMN);
		if ($to !== null) {
			$dbh->prepare("UPDATE fav SET bookid = ? WHERE bookid = ?
				AND NOT EXISTS (SELECT 1 FROM fav f2 WHERE f2.bookid = ?
					AND f2.list_uuid IS NOT DISTINCT FROM fav.list_uuid
					AND f2.user_id IS NOT DISTINCT FROM fav.user_id)")->execute([$to, $from, $to]);
		}
		$dbh->prepare("DELETE FROM fav WHERE bookid = ?")->execute([$from]);

		$st = $dbh->prepare("UPDATE user_settings SET last_book = ? WHERE last_book = ? RETURNING user_id");
		$st->execute([$to, $from]);
		return array_merge($users, $st->fetchAll(PDO::FETCH_COLUMN));
	}

	/**
	 * Drops what is cached about a deleted book: its files and the lists of the
	 * users it was taken from.
	 * @param list<int|string|null> $users
	 */
	protected function forgetBook(int $bookId, array $users): void
	{
		foreach (array_unique(array_filter($users)) as $uid) {
			cache_del("user:$uid:fav", "user:$uid:last_book");
		}
		foreach ([BOOK_CACHE_PATH . "$bookId.*", BOOK_CACHE_PATH . "comic/$bookId", BOOK_CACHE_PATH . "fb2img/$bookId",
				PDF_CACHE_PATH . "$bookId.pdf", COVERS_PATH . "$bookId.*", COVERS_PATH . "$bookId-small.jpg"] as $pattern) {
			foreach (glob($pattern) ?: [] as $path) {
				diskcache_remove($path);
			}
		}
	}

	/**
	 * Rows are added to libgenre without an id, but a dump import loads explicit ids
	 * and leaves the sequence behind - its next values would collide with them.
	 */
	protected function syncGenreSequence(): void
	{
		$this->dbh->exec("SELECT setval(pg_get_serial_sequence('libgenre', 'id'), GREATEST(m, 1))
			FROM (SELECT MAX(id) AS m FROM libgenre) x");
	}

	/**
	 * The runtime resolves archives from the generated index and book descriptions
	 * from the cache; without this neither would notice the change.
	 */
	protected function catalogueChanged(): void
	{
		zip_index_write_from_db($this->dbh);
		lib_generation_bump();
	}
}
