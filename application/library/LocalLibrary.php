<?php
require_once __DIR__ . '/../cache.php';
require_once __DIR__ . '/../zipindex.php';
require_once __DIR__ . '/../diskcache.php';

/**
 * Books added by the administrator (addbook module).
 *
 * The durable records are the local_* tables. The lib* tables hold a copy, which
 * makes the books visible everywhere without special-casing, but every dump import
 * truncates those - replayAfterImport() puts the copy back. Each book is a one-book
 * zip in the library directory, named so that the usual id-range lookup finds it.
 */
class LocalLibrary extends Library
{
	public static function typeLabel(): string
	{
		return 'Локальная';
	}

	public function supports(string $op): bool
	{
		return in_array($op, [self::OP_ADD, self::OP_DELETE, self::OP_DEDUP], true);
	}

	private function zipPath(int $bookId, string $ext): string
	{
		return $this->path() . ($ext === 'fb2' ? 'f.fb2.' : 'f.usr-') . "$bookId-$bookId.zip";
	}

	/**
	 * Adds one validated book.
	 *
	 * @param array{title:string, lang:string, year:int, ext:string, genres:list<int>,
	 *              authors:list<array{id?:int, new?:array{0:string,1:string,2:string,3:string}}>} $book
	 *        a new author is [last, first, middle, nick]
	 * @param string $payload the book file
	 * @return int the new book id
	 */
	public function addBook(array $book, string $payload): int
	{
		$dbh = $this->dbh;
		$ext = $book['ext'];
		$zipPath = null;
		$dbh->beginTransaction();
		try {
			$bookId = (int)$dbh->query("SELECT nextval('local_book_id_seq')")->fetchColumn();
			if (!$this->containsId($bookId)) {
				throw new RuntimeException("book id $bookId is outside the range of the library");
			}

			// NB: libbook."time" must be truncated to whole seconds - dump rows
			// have second precision and the display code parses that exact shape.
			// The column default (CURRENT_TIMESTAMP) would carry microseconds.
			$dbh->prepare("INSERT INTO local_books (bookid, title, lang, year, filetype, filesize, md5, added_at)
				VALUES (:id, :t, :l, :y, :ft, :fs, decode(:md5, 'hex'), date_trunc('second', CURRENT_TIMESTAMP))")
				->execute([':id' => $bookId, ':t' => $book['title'], ':l' => $book['lang'], ':y' => $book['year'],
					':ft' => $ext, ':fs' => filesize($payload), ':md5' => md5_file($payload)]);

			$pos = 0;
			foreach ($book['authors'] as $a) {
				if (isset($a['new'])) {
					$authorId = (int)$dbh->query("SELECT nextval('local_author_id_seq')")->fetchColumn();
					$dbh->prepare("INSERT INTO local_authors (avtorid, lastname, firstname, middlename, nickname)
						VALUES (?, ?, ?, ?, ?)")->execute([$authorId, ...$a['new']]);
				} else {
					$authorId = $a['id'];
				}
				$dbh->prepare("INSERT INTO local_book_authors (bookid, avtorid, pos) VALUES (?, ?, ?)")
					->execute([$bookId, $authorId, $pos++]);
			}
			foreach ($book['genres'] as $g) {
				$dbh->prepare("INSERT INTO local_book_genres (bookid, genreid) VALUES (?, ?)")->execute([$bookId, $g]);
			}

			$this->copyToCatalogue($bookId);
			$dbh->prepare("INSERT INTO libbook_ts (bookid, vector)
				SELECT bookid, to_tsvector('russian', title) FROM libbook WHERE bookid = ? ON CONFLICT DO NOTHING")
				->execute([$bookId]);
			$dbh->prepare("INSERT INTO libavtorname_ts (avtorid, vector)
				SELECT avtorid, to_tsvector('russian', concat(lastname, ' ', middlename, ' ', firstname, ' ', nickname))
				FROM libavtorname WHERE avtorid IN (SELECT avtorid FROM local_book_authors WHERE bookid = ?)
				ON CONFLICT DO NOTHING")->execute([$bookId]);

			// The zip is written before the commit: a failure rolls the book back.
			$zipPath = $this->zipPath($bookId, $ext);
			$this->package($zipPath, "$bookId.$ext", $payload);
			$dbh->prepare("INSERT INTO book_zip (filename, start_id, end_id, usr) VALUES (?, ?, ?, ?)")
				->execute([$zipPath, $bookId, $bookId, $ext === 'fb2' ? 0 : 1]);
			$this->touch();
			$dbh->commit();
		} catch (Throwable $e) {
			if ($dbh->inTransaction()) {
				$dbh->rollBack();
			}
			if ($zipPath !== null) {
				@unlink($zipPath);
			}
			throw $e;
		}
		$this->catalogueChanged();
		return $bookId;
	}

	/** The inner name <id>.<ext> is what fb2.php/usr.php look for when libfilename has no row. */
	private function package(string $zipPath, string $entry, string $payload): void
	{
		$zip = new ZipArchive();
		if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new RuntimeException("cannot create $zipPath");
		}
		if (!$zip->addFile($payload, $entry) || !$zip->close()) {
			throw new RuntimeException("cannot write $zipPath");
		}
	}

	/**
	 * Copies local_* records into the lib* tables: one book, or all of them.
	 * Existing rows are left alone, so it is safe to repeat.
	 */
	private function copyToCatalogue(?int $bookId = null): void
	{
		$dbh = $this->dbh;
		$where = $bookId === null ? 'TRUE' : 'l.bookid = ' . $bookId;

		// added_at rather than now: replayed books must not jump to the top of
		// "recently added" on every import.
		$dbh->exec("INSERT INTO libbook (bookid, filesize, title, title1, lang, filetype, year, fileauthor, keywords, md5, \"time\")
			SELECT l.bookid, l.filesize, l.title, '', l.lang, l.filetype, l.year, '', '', l.md5, date_trunc('second', l.added_at)
			FROM local_books l WHERE $where ON CONFLICT DO NOTHING");
		$dbh->exec("INSERT INTO libavtorname (avtorid, lastname, firstname, middlename, nickname, email, homepage)
			SELECT a.avtorid, a.lastname, a.firstname, a.middlename, a.nickname, '', ''
			FROM local_authors a WHERE a.avtorid IN (SELECT l.avtorid FROM local_book_authors l WHERE $where)
			ON CONFLICT DO NOTHING");
		$dbh->exec("INSERT INTO libavtor (bookid, avtorid, pos)
			SELECT l.bookid, l.avtorid, l.pos FROM local_book_authors l WHERE $where ON CONFLICT DO NOTHING");
		$dbh->exec("INSERT INTO libgenre (bookid, genreid)
			SELECT l.bookid, l.genreid FROM local_book_genres l WHERE $where ON CONFLICT DO NOTHING");
	}

	public function replayAfterImport(callable $log): void
	{
		$dbh = $this->dbh;
		$dbh->beginTransaction();
		try {
			$this->copyToCatalogue();
			// A Flibusta author may have vanished from the new dump; the book page
			// would then show a nameless author, so leave a stub.
			$stubs = $dbh->query("INSERT INTO libavtorname (avtorid, lastname, firstname, middlename, nickname, email, homepage)
				SELECT DISTINCT l.avtorid, '(автор удалён из дампа)', '', '', '', '', '' FROM local_book_authors l
				WHERE NOT EXISTS (SELECT 1 FROM libavtorname an WHERE an.avtorid = l.avtorid)
				RETURNING avtorid")->fetchAll(PDO::FETCH_COLUMN);
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}
		foreach ($stubs as $id) {
			$log("ВНИМАНИЕ: автор id $id исчез из дампа, но указан у локальной книги - создана пустая запись");
		}

		$total = (int)$dbh->query("SELECT COUNT(*) FROM local_books")->fetchColumn();
		$lost = $dbh->query("SELECT l.bookid, l.title FROM local_books l
			WHERE NOT EXISTS (SELECT 1 FROM libbook b WHERE b.bookid = l.bookid)")->fetchAll(PDO::FETCH_OBJ);
		foreach ($lost as $b) {
			$log("ОШИБКА: книга «{$b->title}» (id {$b->bookid}) не восстановлена в каталоге");
		}
		$books = $dbh->query("SELECT bookid, title, trim(filetype) AS ext FROM local_books ORDER BY bookid")
			->fetchAll(PDO::FETCH_OBJ);
		foreach ($books as $b) {
			$zip = $this->zipPath((int)$b->bookid, $b->ext);
			if (!is_file($zip)) {
				$log("ВНИМАНИЕ: нет архива $zip - книга «{$b->title}» будет в каталоге, но файл недоступен");
			}
		}

		// Reported only: merging authors is the administrator's call.
		$same = $dbh->query("SELECT la.avtorid, la.lastname, la.firstname, an.avtorid AS dumpid
			FROM local_authors la JOIN libavtorname an ON an.avtorid < " . LOCAL_ID_BASE . "
				AND lower(an.lastname) = lower(la.lastname) AND lower(an.firstname) = lower(la.firstname)")
			->fetchAll(PDO::FETCH_OBJ);
		foreach ($same as $a) {
			$log("К сведению: локальный автор «{$a->lastname} {$a->firstname}» (id {$a->avtorid}) совпадает по имени с автором Флибусты id {$a->dumpid}");
		}
		$log('Локальных книг восстановлено: ' . ($total - count($lost)) . " из $total");
	}

	public function deleteBook(int $bookId, ?int $remapTo = null): bool
	{
		$fileRemoved = $this->removeBook($bookId, $remapTo);
		$this->catalogueChanged();
		return $fileRemoved;
	}

	/** deleteBook() without refreshing the archive index, for deleting several in a row. */
	private function removeBook(int $bookId, ?int $remapTo): bool
	{
		$dbh = $this->dbh;
		$users = [];
		$dbh->beginTransaction();
		try {
			// Only what this library recorded itself may be deleted.
			$st = $dbh->prepare("SELECT trim(filetype) FROM local_books WHERE bookid = ? FOR UPDATE");
			$st->execute([$bookId]);
			$ext = $st->fetchColumn();
			if ($ext === false || !$this->containsId($bookId)) {
				throw new InvalidArgumentException("Книги с id $bookId нет в библиотеке «{$this->name}»");
			}
			$st = $dbh->prepare("SELECT avtorid FROM local_book_authors WHERE bookid = ? AND avtorid >= ?");
			$st->execute([$bookId, LOCAL_ID_BASE]);
			$authors = $st->fetchAll(PDO::FETCH_COLUMN);

			$users = $this->releaseUserData($bookId, $remapTo);
			foreach (['libavtor', 'libgenre', 'libseq', 'libbannotations', 'libfilename', 'libbook_ts',
					'libbook', 'local_books'] as $table) {   // local_* links cascade
				$dbh->prepare("DELETE FROM $table WHERE bookid = ?")->execute([$bookId]);
			}
			$dbh->prepare("DELETE FROM book_zip WHERE start_id = ? AND end_id = ?")->execute([$bookId, $bookId]);

			// Authors that existed only for this book.
			foreach ($authors as $aid) {
				$st = $dbh->prepare("DELETE FROM local_authors WHERE avtorid = ?
					AND NOT EXISTS (SELECT 1 FROM local_book_authors l WHERE l.avtorid = local_authors.avtorid)");
				$st->execute([$aid]);
				if ($st->rowCount() === 0) {
					continue;
				}
				$st = $dbh->prepare("DELETE FROM fav WHERE avtorid = ? RETURNING user_id");
				$st->execute([$aid]);
				array_push($users, ...$st->fetchAll(PDO::FETCH_COLUMN));
				$dbh->prepare("DELETE FROM libavtorname_ts WHERE avtorid = ?")->execute([$aid]);
				$dbh->prepare("DELETE FROM libavtorname WHERE avtorid = ?")->execute([$aid]);
			}
			$this->touch();
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}

		foreach (array_unique(array_filter($users)) as $uid) {
			cache_del("user:$uid:fav", "user:$uid:last_book");
		}
		foreach ([BOOK_CACHE_PATH . "$bookId.*", BOOK_CACHE_PATH . "comic/$bookId", BOOK_CACHE_PATH . "fb2img/$bookId",
				PDF_CACHE_PATH . "$bookId.pdf", COVERS_PATH . "$bookId.*", COVERS_PATH . "$bookId-small.jpg"] as $pattern) {
			foreach (glob($pattern) ?: [] as $path) {
				diskcache_remove($path);
			}
		}
		$zip = $this->zipPath($bookId, $ext);
		if (is_file($zip) && !@unlink($zip)) {
			error_log("Flibusta: book $bookId is deleted but its archive $zip could not be removed");
			return false;
		}
		return true;
	}

	/**
	 * Moves favorites, reading positions and "last book" to another book, or
	 * deletes them when there is none. Returns the ids of the users affected.
	 * @return list<int>
	 */
	private function releaseUserData(int $from, ?int $to): array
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
	 * Same file (md5): the local copy is removed in favour of Flibusta's - provided
	 * that one can really be read here, otherwise removing ours would lose the book.
	 * Same title and author may be another edition or format, so it is only listed
	 * in library_duplicates, as are md5 matches that had to be kept.
	 */
	public function recomputeDuplicates(callable $log): array
	{
		$dbh = $this->dbh;
		$flibusta = FlibustaLibrary::builtin($dbh);
		$removed = $failed = 0;
		$listed = [];

		// The dump stores the md5 as hex text, local_books as raw bytes.
		$same = $dbh->query("SELECT l.bookid, l.title, trim(l.filetype) AS ext, b.bookid AS dumpid, b.deleted,
				trim(b.filetype) AS dumpext
			FROM local_books l JOIN libbook b ON b.md5 = convert_to(encode(l.md5, 'hex'), 'UTF8')
			WHERE b.bookid < " . LOCAL_ID_BASE . " ORDER BY l.bookid")->fetchAll(PDO::FETCH_OBJ);
		foreach ($same as $m) {
			$id = (int)$m->bookid;
			$dumpId = (int)$m->dumpid;
			$what = "«{$m->title}» (id $id) - тот же файл, что книга Флибусты id $dumpId";
			if ((string)$m->deleted !== '0' || !$flibusta->hasBookFile($dumpId, strtolower($m->dumpext))) {
				$log("$what, но у Флибусты книга удалена или её файла нет в архивах - локальная копия оставлена");
				$listed[$id] = [$dumpId, 'md5'];
				continue;
			}
			try {
				$this->removeBook($id, $dumpId);
				$log("$what - локальная копия удалена, избранное и позиции чтения перенесены");
				$removed++;
			} catch (Throwable $e) {
				$log("ОШИБКА: $what, удалить не удалось: " . $e->getMessage());
				$failed++;
			}
		}
		if ($removed > 0) {
			$this->catalogueChanged();
		}

		$similar = $dbh->query("SELECT DISTINCT ON (l.bookid) l.bookid, l.title, b.bookid AS dumpid
			FROM local_books l
			JOIN libbook b ON lower(b.title) = lower(l.title) AND b.bookid < " . LOCAL_ID_BASE . " AND b.deleted = '0'
			JOIN libavtor ba ON ba.bookid = b.bookid
			JOIN libavtorname bn ON bn.avtorid = ba.avtorid
			JOIN local_book_authors la ON la.bookid = l.bookid
			JOIN libavtorname ln ON ln.avtorid = la.avtorid
			WHERE bn.avtorid = ln.avtorid
			   OR lower(trim(bn.lastname || ' ' || bn.firstname)) = lower(trim(ln.lastname || ' ' || ln.firstname))
			ORDER BY l.bookid, (trim(b.filetype) = trim(l.filetype)) DESC, b.bookid DESC")->fetchAll(PDO::FETCH_OBJ);
		foreach ($similar as $m) {
			if (!isset($listed[(int)$m->bookid])) {
				$log("«{$m->title}» (id {$m->bookid}) - то же название и автор, что у книги Флибусты id {$m->dumpid}, оставлены обе");
				$listed[(int)$m->bookid] = [(int)$m->dumpid, 'title+author'];
			}
		}

		$dbh->beginTransaction();
		try {
			$dbh->prepare("DELETE FROM library_duplicates WHERE bookid BETWEEN ? AND ?")
				->execute([$this->startId, $this->endId]);
			// SELECT ... FROM local_books: the book may have been deleted meanwhile.
			$st = $dbh->prepare("INSERT INTO library_duplicates (bookid, dump_bookid, kind)
				SELECT bookid, ?, ? FROM local_books WHERE bookid = ?");
			foreach ($listed as $id => [$dumpId, $kind]) {
				$st->execute([$dumpId, $kind, $id]);
			}
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}
		return ['removed' => $removed, 'listed' => count($listed), 'failed' => $failed];
	}

	/**
	 * The runtime resolves archives from the generated index and book descriptions
	 * from the cache; without this neither would notice the change.
	 */
	private function catalogueChanged(): void
	{
		zip_index_write_from_db($this->dbh);
		lib_generation_bump();
	}
}
