<?php
/**
 * One (re-)import of an INPX file into an InpxLibrary.
 *
 * Works on sets: the records are bulk-loaded into temporary tables and compared
 * with the previous import there, because a full Flibusta INPX has 800 000 of them.
 * Nothing permanent is written before everything has been checked; then it is one
 * transaction. Running the same import again changes nothing.
 */
class InpxImport
{
	/** @var array{total:int, deleted:int, noarchive:int, nofile:int, known:int, editions:int, added:int, updated:int, unchanged:int, hidden:int, still_hidden:int} */
	private array $n = ['total' => 0, 'deleted' => 0, 'noarchive' => 0, 'nofile' => 0, 'known' => 0, 'editions' => 0,
		'added' => 0, 'updated' => 0, 'unchanged' => 0, 'hidden' => 0, 'still_hidden' => 0];

	/** @param callable(string):void $log */
	public function __construct(
		private readonly LazyPDO $dbh,
		private readonly InpxLibrary $library,
		private $log,
		private readonly bool $editions = false   // see InpxLibrary::editionSql()
	) {
	}

	/**
	 * @param list<array<string,mixed>> $archives what the source offers, see InpxLibrary::compareArchives()
	 * @return array<string,int> counters
	 */
	public function run(string $inpxPath, array $archives): array
	{
		$dbh = $this->dbh;
		// Tables that have just been filled mislead the planner into comparing everything
		// with everything; without nested loops it reads each table once.
		$dbh->exec("SET work_mem = '64MB'; SET enable_nestloop = off");
		$this->createTables();
		try {
			$this->loadArchives($archives);
			($this->log)('Чтение INPX...');
			$this->loadRecords(new InpxReader($inpxPath));
			$this->mergeRecords();
			$this->checkEntries($archives);
			$this->compare();
			$this->skipKnownElsewhere();
			$this->countChanges();
			$this->assignIds();
			($this->log)('Запись в каталог...');
			$dbh->beginTransaction();
			try {
				$this->write();
				$dbh->commit();
			} catch (Throwable $e) {
				$dbh->rollBack();
				throw $e;
			}
		} finally {
			$this->dropTables();
			$dbh->exec("RESET work_mem; RESET enable_nestloop");
		}
		return $this->n;
	}

	private const TABLES = ['inpx_st_archive', 'inpx_st_rec', 'inpx_st_book', 'inpx_st_series', 'inpx_st_file',
		'inpx_st_entry', 'inpx_st_author', 'inpx_st_seq', 'inpx_st_genre'];

	private function createTables(): void
	{
		$this->dropTables();
		$this->dbh->exec("CREATE TEMP TABLE inpx_st_archive (n int PRIMARY KEY, name text, size bigint, infohash text,
				file_index int, file_hash text, piece_hash text, stored boolean, id int);
			CREATE TEMP TABLE inpx_st_rec (n int, libid text, file_key text, archive int, entry text, ext text, filetype text,
				title text, title1 text, lang text, size bigint, keywords text, added date, authors text, genres text,
				series text, serno bigint)");
	}

	private function dropTables(): void
	{
		foreach (self::TABLES as $t) {
			$this->dbh->exec("DROP TABLE IF EXISTS pg_temp.$t");
		}
	}

	private function loadArchives(array $archives): void
	{
		$rows = [];
		foreach ($archives as $n => $a) {
			$rows[] = [$n, $a['name'], $a['size'], $a['infohash'] ?? null, $a['file_index'] ?? null,
				$a['file_hash'] ?? null, $a['piece_hash'] ?? null, $a['stored'], null];
		}
		$this->dbh->copyRows('inpx_st_archive', $rows);
	}

	/** Archives are looked up by the path the INPX gives, then by the file name alone. */
	private function archiveLookup(): Closure
	{
		$byPath = $byName = [];
		foreach ($this->dbh->query("SELECT n, name FROM inpx_st_archive ORDER BY n")->fetchAll(PDO::FETCH_OBJ) as $a) {
			$byPath[$a->name] = $n = (int)$a->n;
			$base = mb_strtolower(basename($a->name));
			$byName[$base] = isset($byName[$base]) ? null : $n;   // null: ambiguous
		}
		return static fn(string $name): ?int => $byPath[$name] ?? $byName[mb_strtolower(basename($name))] ?? null;
	}

	private function loadRecords(InpxReader $reader): void
	{
		$archiveOf = $this->archiveLookup();
		$missing = [];
		$rows = [];
		$n = 0;
		foreach ($reader->records() as $r) {
			$this->n['total']++;
			if ($r['del']) {
				$this->n['deleted']++;
				continue;
			}
			$archive = $r['archive'] === null ? null : $archiveOf($r['archive']);
			if ($archive === null) {
				$this->n['noarchive']++;
				$missing[$r['archive'] ?? '(не zip-архив)'] = true;
				continue;
			}
			$rows[] = [$n++, $r['libid'], $r['libid'] === '' ? $r['archive'] . '/' . $r['entry'] : $r['entry'], $archive, $r['entry'],
				$r['ext'], $r['filetype'], $r['title'], $r['title1'], $r['lang'], $r['size'], $r['keywords'], $r['date'],
				json_encode($r['authors'], JSON_UNESCAPED_UNICODE), json_encode($r['genres'], JSON_UNESCAPED_UNICODE),
				$r['series'], $r['serno']];
			if (count($rows) >= 5000) {
				$this->dbh->copyRows('inpx_st_rec', $rows);
				$rows = [];
			}
		}
		$this->dbh->copyRows('inpx_st_rec', $rows);
		($this->log)("Записей в INPX: {$this->n['total']}, из них помечены удалёнными: {$this->n['deleted']}");
		if ($missing) {
			$names = array_keys($missing);
			($this->log)('Нет архивов, на которые ссылается INPX: ' . count($names) . ' (записей: ' . $this->n['noarchive'] . '), например '
				. implode(', ', array_slice($names, 0, 5)));
		}
	}

	/** Several records of a book become one with several series and, rarely, several files. */
	private function mergeRecords(): void
	{
		$this->dbh->exec("ANALYZE inpx_st_rec;
			ALTER TABLE inpx_st_rec ADD key text;
			-- Two different files under one LIBID are two books; the first keeps the plain key.
			UPDATE inpx_st_rec r SET key = CASE WHEN r.libid = '' THEN r.file_key WHEN k.rn = 1 THEN r.libid
					ELSE r.libid || '|' || r.file_key END
				FROM (SELECT libid, file_key, row_number() OVER (PARTITION BY libid ORDER BY MIN(n)) AS rn
					FROM inpx_st_rec GROUP BY libid, file_key) k
				WHERE k.libid = r.libid AND k.file_key = r.file_key;
			CREATE TEMP TABLE inpx_st_series AS SELECT DISTINCT ON (key, lower(series)) key, series, serno, NULL::bigint AS seqid
				FROM inpx_st_rec WHERE series <> '' ORDER BY key, lower(series), n;
			CREATE TEMP TABLE inpx_st_file AS SELECT DISTINCT ON (key, archive) key, archive, entry, FALSE AS found
				FROM inpx_st_rec ORDER BY key, archive, n;
			CREATE TEMP TABLE inpx_st_book AS SELECT DISTINCT ON (r.key) r.key, r.n, r.ext, r.filetype, r.title, r.title1, r.lang, r.size,
					r.keywords, r.added, r.authors, r.genres, NULL::bigint AS bookid, FALSE AS is_new, FALSE AS changed,
					FALSE AS hidden, FALSE AS duplicate,
					md5(concat_ws(chr(4), r.filetype, r.title, r.title1, r.lang, r.size, r.keywords, r.added, r.authors, r.genres, s.list)) AS rec_hash
				FROM inpx_st_rec r LEFT JOIN (SELECT key, string_agg(series || chr(5) || serno, chr(4) ORDER BY lower(series)) AS list
					FROM inpx_st_series GROUP BY key) s ON s.key = r.key
				ORDER BY r.key, r.n;
			DROP TABLE inpx_st_rec;
			CREATE UNIQUE INDEX ON inpx_st_book(key);
			CREATE INDEX ON inpx_st_file(archive);
			ANALYZE inpx_st_book; ANALYZE inpx_st_file; ANALYZE inpx_st_series");
	}

	/**
	 * For the archives that are on disk the entries are looked up; names there may
	 * differ in case, encoding or by an extra ".zip". An archive that is still to be
	 * downloaded is trusted to contain what the INPX says.
	 */
	private function checkEntries(array $archives): void
	{
		$dbh = $this->dbh;
		$dbh->exec("CREATE TEMP TABLE inpx_st_entry (archive int, name text, match text)");
		$used = $dbh->query("SELECT DISTINCT f.archive FROM inpx_st_file f JOIN inpx_st_archive a ON a.n = f.archive WHERE a.stored")
			->fetchAll(PDO::FETCH_COLUMN);
		if ($used) {
			($this->log)('Проверка содержимого архивов: ' . count($used));
		}
		foreach ($used as $n) {
			$path = $this->library->path() . $archives[$n]['name'];
			$zip = new ZipArchive();
			if ($zip->open($path, ZipArchive::RDONLY) !== true) {
				($this->log)("ВНИМАНИЕ: архив {$archives[$n]['name']} не открывается, его книги пропущены");
				continue;
			}
			$rows = [];
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string)$zip->getNameIndex($i);
				if ($name === '' || str_ends_with($name, '/')) {
					continue;
				}
				$variants = [mb_strtolower($name) => true];
				$raw = (string)$zip->getNameIndex($i, ZipArchive::FL_ENC_RAW);
				if (!mb_check_encoding($raw, 'UTF-8')) {
					$variants[mb_strtolower((string)iconv('CP866', 'UTF-8//IGNORE', $raw))] = true;
				}
				foreach (array_keys($variants) as $v) {
					$rows[] = [$n, $name, preg_replace('/[\x00-\x1F]/', ' ', (string)$v)];
				}
			}
			$zip->close();
			$dbh->copyRows('inpx_st_entry', $rows);
		}
		$dbh->exec("ANALYZE inpx_st_entry;
			UPDATE inpx_st_file f SET found = TRUE FROM inpx_st_archive a WHERE a.n = f.archive AND NOT a.stored;
			UPDATE inpx_st_file f SET found = TRUE, entry = e.name FROM inpx_st_entry e
				WHERE NOT f.found AND e.archive = f.archive AND e.match = lower(f.entry);
			UPDATE inpx_st_file f SET found = TRUE, entry = e.name FROM inpx_st_entry e
				WHERE NOT f.found AND e.archive = f.archive AND e.match = lower(f.entry) || '.zip';
			DELETE FROM inpx_st_file WHERE NOT found;
			DROP TABLE inpx_st_entry");
		$this->n['nofile'] = (int)$dbh->exec("DELETE FROM inpx_st_book b WHERE NOT EXISTS (SELECT 1 FROM inpx_st_file f WHERE f.key = b.key)");
	}

	private function compare(): void
	{
		$this->dbh->exec("UPDATE inpx_st_book s SET bookid = b.bookid, changed = (b.rec_hash <> s.rec_hash OR b.hidden), hidden = b.hidden
				FROM inpx_books b WHERE b.library_id = {$this->library->id} AND b.source_key = s.key;
			UPDATE inpx_st_book SET is_new = TRUE WHERE bookid IS NULL");
	}

	private function countChanges(): void
	{
		$c = $this->dbh->query("SELECT COUNT(*) FILTER (WHERE changed) AS updated,
			COUNT(*) FILTER (WHERE NOT changed AND NOT is_new AND NOT duplicate) AS unchanged,
			COUNT(*) FILTER (WHERE duplicate AND hidden) AS still_hidden FROM inpx_st_book")->fetch(PDO::FETCH_OBJ);
		$this->n['updated'] = (int)$c->updated;
		$this->n['unchanged'] = (int)$c->unchanged;
		$this->n['still_hidden'] = (int)$c->still_hidden;
	}

	/**
	 * A new book that another library can already serve is not imported. With $editions
	 * that includes other editions, and books imported earlier are hidden for the same
	 * reason - except those a reader has in favorites or has begun to read. They are
	 * hidden, not deleted, so an import without $editions brings them back.
	 */
	private function skipKnownElsewhere(): void
	{
		$dbh = $this->dbh;
		$elsewhere = "b.bookid NOT BETWEEN {$this->library->startId} AND {$this->library->endId}";
		$dbh->exec("CREATE TEMP TABLE inpx_st_known AS SELECT ref, bookid, ext, FALSE AS edition FROM (" . InpxLibrary::sameBookSql(
			"(SELECT key AS ref, ext, size, title, title1, authors FROM inpx_st_book" . ($this->editions ? '' : ' WHERE is_new') . ")", $elsewhere) . ") x");
		if ($this->editions) {
			($this->log)('Поиск других изданий в остальных библиотеках...');
			$dbh->exec("INSERT INTO inpx_st_known SELECT ref, bookid, ext, TRUE FROM (" . InpxLibrary::editionSql(
				"(SELECT key AS ref, title, title1, lang, authors FROM inpx_st_book)", $elsewhere) . ") x");
		}
		try {
			foreach (library_all($dbh) as $other) {
				$books = $dbh->query("SELECT DISTINCT bookid, ext FROM inpx_st_known WHERE bookid BETWEEN {$other->startId} AND {$other->endId}")
					->fetchAll(PDO::FETCH_KEY_PAIR);
				if (!$books) {
					continue;
				}
				($this->log)("Проверка книг, которые есть в библиотеке «{$other->name}»: " . count($books));
				$dbh->exec("CREATE TEMP TABLE inpx_st_here (bookid bigint)");
				$dbh->copyRows('inpx_st_here', array_map(static fn($id) => [$id], $other->availableBooks($books)));
				$dbh->exec("DELETE FROM inpx_st_known k WHERE bookid BETWEEN {$other->startId} AND {$other->endId}
						AND NOT EXISTS (SELECT 1 FROM inpx_st_here h WHERE h.bookid = k.bookid);
					DROP TABLE pg_temp.inpx_st_here");
			}
			$c = $dbh->query("WITH k AS (SELECT ref, bool_and(edition) AS edition FROM inpx_st_known GROUP BY ref),
					d AS (DELETE FROM inpx_st_book s USING k WHERE k.ref = s.key AND s.is_new RETURNING k.edition)
				SELECT COUNT(*) AS known, COUNT(*) FILTER (WHERE edition) AS editions FROM d")->fetch(PDO::FETCH_OBJ);
			$this->n['known'] = (int)$c->known;
			$this->n['editions'] = (int)$c->editions;
			if ($this->editions) {
				$used = implode(' UNION ', array_map(static fn(string $t) => "SELECT bookid FROM $t WHERE bookid IS NOT NULL",
					['fav', 'progress', 'epub_progress', 'djvu_progress'])) . " UNION SELECT last_book FROM user_settings WHERE last_book IS NOT NULL";
				$dbh->exec("UPDATE inpx_st_book s SET duplicate = TRUE, changed = FALSE
					WHERE NOT s.is_new AND s.key IN (SELECT ref FROM inpx_st_known) AND (s.hidden OR s.bookid NOT IN ($used))");
			}
		} finally {
			$dbh->exec("DROP TABLE pg_temp.inpx_st_known; DROP TABLE IF EXISTS pg_temp.inpx_st_here");
		}
	}

	private function assignIds(): void
	{
		$dbh = $this->dbh;
		$next = $this->library->nextBookId();
		$this->n['added'] = (int)$dbh->query("SELECT COUNT(*) FROM inpx_st_book WHERE is_new")->fetchColumn();
		$free = $this->library->endId - $next + 1;
		if ($this->n['added'] > $free) {
			throw new RuntimeException("Новых книг {$this->n['added']}, а свободных номеров в библиотеке $free - импорт не выполнен");
		}
		$dbh->exec("UPDATE inpx_st_book s SET bookid = x.id FROM (SELECT key, $next - 1 + row_number() OVER (ORDER BY n) AS id
			FROM inpx_st_book WHERE is_new) x WHERE x.key = s.key;
			ANALYZE inpx_st_book");
	}

	private function write(): void
	{
		$dbh = $this->dbh;
		$lib = $this->library->id;

		// Archives. One we have but the source no longer offers stays, as not current.
		$dbh->exec("UPDATE library_archives SET current = FALSE WHERE library_id = $lib;
			INSERT INTO library_archives (library_id, name, size, infohash, file_index, file_hash, piece_hash, stored, current)
				SELECT $lib, name, size, infohash, file_index, file_hash, piece_hash, stored, TRUE FROM inpx_st_archive
				ON CONFLICT (library_id, name) DO UPDATE SET size = EXCLUDED.size, infohash = EXCLUDED.infohash,
					file_index = EXCLUDED.file_index, file_hash = EXCLUDED.file_hash, piece_hash = EXCLUDED.piece_hash,
					stored = EXCLUDED.stored, current = TRUE;
			UPDATE inpx_st_archive s SET id = a.id FROM library_archives a WHERE a.library_id = $lib AND a.name = s.name");
		foreach ($dbh->query("SELECT id, name FROM library_archives WHERE library_id = $lib AND stored AND NOT current")
				->fetchAll(PDO::FETCH_OBJ) as $a) {
			if (!is_file($this->library->path() . $a->name)) {
				$dbh->exec("UPDATE library_archives SET stored = FALSE WHERE id = " . (int)$a->id);
			}
		}

		$this->resolveNames();
		$dbh->exec("INSERT INTO inpx_books (bookid, library_id, source_key, title, title1, lang, filetype, filesize, keywords, added_at, rec_hash)
				SELECT bookid, $lib, key, title, title1, lang, filetype, size, keywords, COALESCE(added, CURRENT_DATE), rec_hash
				FROM inpx_st_book WHERE is_new;
			UPDATE inpx_books b SET title = s.title, title1 = s.title1, lang = s.lang, filetype = s.filetype, filesize = s.size,
					keywords = s.keywords, added_at = COALESCE(s.added, b.added_at), rec_hash = s.rec_hash, hidden = FALSE
				FROM inpx_st_book s WHERE s.changed AND s.bookid = b.bookid");
		foreach (['authors', 'genres', 'series'] as $t) {
			$dbh->exec("DELETE FROM inpx_book_$t WHERE bookid IN (SELECT bookid FROM inpx_st_book WHERE changed)");
		}
		$dbh->exec("INSERT INTO inpx_book_authors (bookid, avtorid, pos)
				SELECT b.bookid, a.avtorid, MIN(x.pos) - 1 FROM inpx_st_book b
				CROSS JOIN LATERAL jsonb_array_elements(b.authors::jsonb) WITH ORDINALITY x(a, pos)
				JOIN inpx_st_author a ON a.a = x.a WHERE b.is_new OR b.changed GROUP BY 1, 2;
			INSERT INTO inpx_book_genres (bookid, genreid)
				SELECT DISTINCT b.bookid, g.genreid FROM inpx_st_book b CROSS JOIN LATERAL jsonb_array_elements_text(b.genres::jsonb) x(g)
				JOIN inpx_st_genre g ON g.g = lower(x.g) WHERE b.is_new OR b.changed;
			INSERT INTO inpx_book_series (bookid, seqid, seqnumb)
				SELECT b.bookid, q.seqid, MAX(s.serno) FROM inpx_st_book b JOIN inpx_st_series s ON s.key = b.key
				JOIN inpx_st_seq q ON q.name = lower(s.series) WHERE b.is_new OR b.changed GROUP BY 1, 2;
			-- Locations are refreshed for unchanged books too: they may have been repacked.
			INSERT INTO inpx_book_files (bookid, archive_id, entry)
				SELECT b.bookid, a.id, f.entry FROM inpx_st_book b JOIN inpx_st_file f ON f.key = b.key JOIN inpx_st_archive a ON a.n = f.archive
				ON CONFLICT (bookid, archive_id) DO UPDATE SET entry = EXCLUDED.entry WHERE inpx_book_files.entry <> EXCLUDED.entry");

		// Books the INPX no longer lists stay as long as their file can be had; duplicates go.
		$dbh->exec("CREATE TEMP TABLE inpx_st_gone ON COMMIT DROP AS SELECT b.bookid FROM inpx_books b
			WHERE b.library_id = $lib AND NOT b.hidden
				AND NOT EXISTS (SELECT 1 FROM inpx_st_book s WHERE s.bookid = b.bookid)
				AND NOT EXISTS (SELECT 1 FROM inpx_book_files f JOIN library_archives a ON a.id = f.archive_id
					WHERE f.bookid = b.bookid AND (a.stored OR (a.current AND a.infohash IS NOT NULL)))
			UNION SELECT bookid FROM inpx_st_book WHERE duplicate AND NOT hidden");
		$this->n['hidden'] = (int)$dbh->exec("UPDATE inpx_books SET hidden = TRUE WHERE bookid IN (SELECT bookid FROM inpx_st_gone)");

		// The catalogue: changed books are written anew.
		$touched = "SELECT bookid FROM inpx_st_book WHERE is_new OR changed UNION SELECT bookid FROM inpx_st_gone";
		foreach (['libavtor', 'libgenre', 'libseq', 'libbook_ts', 'libbook'] as $t) {
			$dbh->exec("DELETE FROM $t WHERE bookid IN (SELECT bookid FROM inpx_st_book WHERE changed UNION SELECT bookid FROM inpx_st_gone)");
		}
		$this->library->copyToCatalogue("b.bookid IN ($touched)");
		$dbh->exec("INSERT INTO libbook_ts (bookid, vector) SELECT bookid, to_tsvector('russian', title) FROM libbook
				WHERE bookid IN ($touched) ON CONFLICT DO NOTHING;
			INSERT INTO libavtorname_ts (avtorid, vector)
				SELECT avtorid, to_tsvector('russian', concat(lastname, ' ', middlename, ' ', firstname, ' ', nickname))
				FROM libavtorname WHERE avtorid IN (SELECT avtorid FROM inpx_st_author) ON CONFLICT DO NOTHING;
			INSERT INTO libseqname_ts (seqid, vector) SELECT seqid, to_tsvector('russian', seqname) FROM libseqname
				WHERE seqid IN (SELECT seqid FROM inpx_st_seq) ON CONFLICT DO NOTHING");
		$this->library->rememberNextBookId();
	}

	/**
	 * Finds the authors, series and genres of the new and changed books in the
	 * catalogue by name and creates those it does not have. Where several authors
	 * share a name, the one with most books is meant.
	 */
	private function resolveNames(): void
	{
		$dbh = $this->dbh;
		// Books without an author get the entry Flibusta uses for that.
		$dbh->exec("UPDATE inpx_st_book SET authors = '[[\"Неизвестен\", \"Автор\", \"\"]]' WHERE authors = '[]' AND (is_new OR changed)");

		// Also compared as \"first middle last\": \"Автор Неизвестен -- Мифы\" is a single last name in Flibusta.
		$norm = "lower(btrim(regexp_replace(%s, '\\s+', ' ', 'g')))";
		$full = sprintf($norm, "concat_ws(' ', n.lastname, n.firstname, n.middlename)");
		$dbh->exec("CREATE TEMP TABLE inpx_st_author AS SELECT a, " . sprintf($norm, "concat_ws(' ', a->>0, a->>1, a->>2)") . " AS name,
					" . sprintf($norm, "concat_ws(' ', a->>1, a->>2, a->>0)") . " AS turned, NULL::bigint AS avtorid
				FROM (SELECT DISTINCT x.a FROM inpx_st_book b CROSS JOIN LATERAL jsonb_array_elements(b.authors::jsonb) x(a)
					WHERE b.is_new OR b.changed) d;
			ANALYZE inpx_st_author;
			CREATE TEMP TABLE inpx_st_names ON COMMIT DROP AS SELECT DISTINCT ON (name) name, avtorid FROM (
					SELECT n.avtorid, $full AS name, (SELECT COUNT(*) FROM libavtor l WHERE l.avtorid = n.avtorid) AS books FROM libavtorname n
					WHERE $full IN (SELECT name FROM inpx_st_author UNION SELECT turned FROM inpx_st_author)) x
				ORDER BY name, books DESC, avtorid;
			UPDATE inpx_st_author a SET avtorid = n.avtorid FROM inpx_st_names n WHERE n.name = a.name;
			UPDATE inpx_st_author a SET avtorid = n.avtorid FROM inpx_st_names n WHERE a.avtorid IS NULL AND n.name = a.turned AND a.a->>2 LIKE '%-';
			-- Spellings that differ in case or spaces only are one author.
			CREATE TEMP TABLE inpx_st_created ON COMMIT DROP AS SELECT name, nextval('local_author_id_seq') AS id, a
				FROM (SELECT DISTINCT ON (name) name, a FROM inpx_st_author WHERE avtorid IS NULL ORDER BY name, a::text COLLATE \"C\") x;
			INSERT INTO local_authors (avtorid, lastname, firstname, middlename) SELECT id, a->>0, a->>1, a->>2 FROM inpx_st_created;
			UPDATE inpx_st_author a SET avtorid = c.id FROM inpx_st_created c WHERE a.avtorid IS NULL AND c.name = a.name;
			DROP TABLE inpx_st_created;

			CREATE TEMP TABLE inpx_st_seq AS SELECT lower(series) AS name, MIN(series) AS seqname, NULL::bigint AS seqid
				FROM inpx_st_series s JOIN inpx_st_book b ON b.key = s.key WHERE b.is_new OR b.changed GROUP BY 1;
			ANALYZE inpx_st_seq;
			UPDATE inpx_st_seq s SET seqid = x.seqid FROM (SELECT DISTINCT ON (lower(q.seqname)) lower(q.seqname) AS name, q.seqid
					FROM libseqname q WHERE lower(q.seqname) IN (SELECT name FROM inpx_st_seq)
					ORDER BY 1, (SELECT COUNT(*) FROM libseq l WHERE l.seqid = q.seqid) DESC, q.seqid) x WHERE x.name = s.name;
			CREATE TEMP TABLE inpx_st_created ON COMMIT DROP AS
				SELECT name, seqname, nextval('local_series_id_seq') AS id FROM inpx_st_seq WHERE seqid IS NULL;
			INSERT INTO local_series (seqid, seqname) SELECT id, seqname FROM inpx_st_created;
			UPDATE inpx_st_seq s SET seqid = c.id FROM inpx_st_created c WHERE c.name = s.name;
			DROP TABLE inpx_st_created;

			CREATE TEMP TABLE inpx_st_genre AS SELECT lower(x.g) AS g, MIN(x.g) AS code, NULL::bigint AS genreid
				FROM inpx_st_book b CROSS JOIN LATERAL jsonb_array_elements_text(b.genres::jsonb) x(g) WHERE b.is_new OR b.changed GROUP BY 1;
			UPDATE inpx_st_genre s SET genreid = l.genreid FROM libgenrelist l WHERE lower(l.genrecode) = s.g;
			UPDATE inpx_st_genre s SET genreid = l.genreid FROM libgenrelist l WHERE s.genreid IS NULL AND lower(l.genredesc) = s.g;
			CREATE TEMP TABLE inpx_st_created ON COMMIT DROP AS
				SELECT g, code, nextval('local_genre_id_seq') AS id FROM inpx_st_genre WHERE genreid IS NULL;
			INSERT INTO local_genres (genreid, genrecode, genredesc, genremeta)
				SELECT id, left(code, 45), left(code, 99), 'Прочее' FROM inpx_st_created;
			UPDATE inpx_st_genre s SET genreid = c.id FROM inpx_st_created c WHERE c.g = s.g;
			DROP TABLE inpx_st_created");
	}
}
