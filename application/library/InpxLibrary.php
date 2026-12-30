<?php
require_once __DIR__ . '/InpxReader.php';
require_once __DIR__ . '/InpxImport.php';
require_once __DIR__ . '/Torrent.php';

/**
 * A collection of zip archives described by an INPX file.
 *
 * The archives are in the library directory or can be fetched from a torrent. The
 * durable records are the inpx_* tables, with a copy in the lib* tables (compare
 * LocalLibrary). Which archive and entry hold a book is recorded per book
 * (inpx_book_files), not derived from its id: ids are ours, assigned in the order
 * of import, and an archive may gain books later. book_meta() reads it.
 */
class InpxLibrary extends Library
{
	/** Default length of the id range of a new library. */
	const DEFAULT_RANGE = 5000000;

	public static function typeLabel(): string
	{
		return 'INPX';
	}

	public static function creatable(): bool
	{
		return true;
	}

	public function supports(string $op): bool
	{
		return in_array($op, [self::OP_IMPORT, self::OP_DEDUP, self::OP_FETCH, self::OP_DROP], true);
	}

	/** The archive index is not used here, see above. */
	public function archiveDirs(): array
	{
		return [];
	}

	/* ------------------------------------------------------------- creation */

	/** Subdirectories of /libraries that no library uses yet. */
	public static function freeDirectories(PDO $dbh): array
	{
		$used = $dbh->query("SELECT dir FROM libraries")->fetchAll(PDO::FETCH_COLUMN);
		$dirs = array_map('basename', glob(LIBRARIES_PATH . '*', GLOB_ONLYDIR) ?: []);
		return array_values(array_diff($dirs, $used));
	}

	/**
	 * Creates an empty library. Throws InvalidArgumentException with a message for
	 * the administrator when the parameters do not work.
	 */
	public static function create(PDO $dbh, string $name, string $dir, int $range): self
	{
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 100) {
			throw new InvalidArgumentException('Название должно содержать от 1 до 100 символов');
		}
		if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,59}$/u', $dir)) {
			throw new InvalidArgumentException('Имя каталога может состоять из букв, цифр, пробелов и знаков . _ - и не длиннее 60 символов');
		}
		if ($range < 1000 || $range > 100000000) {
			throw new InvalidArgumentException('Длина диапазона номеров - от 1 000 до 100 000 000');
		}
		if (!is_dir(LIBRARIES_PATH . $dir)) {
			if (is_file(COMPAT_MODE_FILE)) {
				throw new InvalidArgumentException('Том /libraries не подключён, новый каталог пропал бы вместе с контейнером. Подключите том, как описано в README');
			}
			if (!@mkdir(LIBRARIES_PATH . $dir, 0775)) {
				throw new InvalidArgumentException("Не удалось создать каталог " . LIBRARIES_PATH . "$dir: проверьте права на запись в том /libraries");
			}
			$created = true;
		}
		try {
			$dbh->beginTransaction();
			$dbh->exec("LOCK TABLE libraries IN SHARE ROW EXCLUSIVE MODE");
			$start = (int)$dbh->query("SELECT MAX(end_id) + 1 FROM libraries")->fetchColumn();
			if ($start + $range - 1 > 2147483647) {
				throw new InvalidArgumentException('Свободных номеров книг осталось ' . (2147483647 - $start + 1) . ', уменьшите диапазон');
			}
			$st = $dbh->prepare("SELECT COUNT(*) FROM libraries WHERE dir = ?");
			$st->execute([$dir]);
			if ((int)$st->fetchColumn() > 0) {
				throw new InvalidArgumentException("Каталог $dir уже занят другой библиотекой");
			}
			$st = $dbh->prepare("INSERT INTO libraries (name, type, dir, start_id, end_id) VALUES (?, 'inpx', ?, ?, ?) RETURNING *");
			$st->execute([$name, $dir, $start, $start + $range - 1]);
			$row = $st->fetch(PDO::FETCH_OBJ);
			$dbh->commit();
		} catch (Throwable $e) {
			if ($dbh->inTransaction()) {
				$dbh->rollBack();
			}
			if (isset($created)) {
				@rmdir(LIBRARIES_PATH . $dir);
			}
			throw $e;
		}
		return new self($dbh, $row);
	}

	/* ------------------------------------------------------------- settings */

	/** Choices of the last import and other state kept with the library. */
	public function settings(): array
	{
		$st = $this->dbh->prepare("SELECT settings FROM libraries WHERE id = ?");
		$st->execute([$this->id]);
		return json_decode((string)$st->fetchColumn(), true) ?: [];
	}

	public function saveSettings(array $values): void
	{
		$this->dbh->prepare("UPDATE libraries SET settings = settings || ?::jsonb WHERE id = ?")
			->execute([json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), $this->id]);
	}

	/** Ids are never given out twice, so an old link cannot lead to another book. */
	public function nextBookId(): int
	{
		$max = (int)$this->dbh->query("SELECT MAX(bookid) FROM inpx_books WHERE library_id = {$this->id}")->fetchColumn();
		return max($this->startId, $max + 1, (int)($this->settings()['next_id'] ?? 0));
	}

	public function rememberNextBookId(): void
	{
		$this->saveSettings(['next_id' => $this->nextBookId()]);
	}

	/** Working files of the library: torrents, the uploaded INPX, the import plan. */
	public function workDir(): string
	{
		$dir = WORKSPACE_PATH . "libraries/{$this->id}/";
		if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new RuntimeException("Не удалось создать каталог $dir");
		}
		return $dir;
	}

	/* --------------------------------------------------------------- import */

	/** @return array{archives:list<array{name:string,size:int}>, inpx:list<string>} files in the library directory */
	public function scanDirectory(): array
	{
		$found = ['archives' => [], 'inpx' => []];
		$root = $this->path();
		$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
			static fn(SplFileInfo $f) => $f->getFilename()[0] !== '.'), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
		foreach ($files as $f) {
			$name = substr($f->getPathname(), strlen($root));
			if (!$f->isFile()) {
				continue;
			}
			if (InpxReader::safeArchiveName($name)) {
				$found['archives'][] = ['name' => $name, 'size' => (int)$f->getSize()];
			} elseif (str_ends_with(strtolower($name), '.inpx')) {
				$found['inpx'][] = $name;
			}
		}
		usort($found['archives'], static fn($a, $b) => strcmp($a['name'], $b['name']));
		sort($found['inpx']);
		return $found;
	}

	/**
	 * Step one of an import: looks at the sources named by job.json and writes
	 * plan.json for the administrator to confirm. Nothing is changed or downloaded
	 * except the metadata of a magnet link.
	 *
	 * job:  {archives: {source: dir|torrent, torrent?, magnet?},
	 *        inpx: {source: dir|upload|same|torrent, torrent?, magnet?},
	 *        on_the_fly: bool, verify: bool, editions: bool}; torrent is a file name in
	 *        workDir(), editions - see editionSql()
	 * plan: the job plus {list: archives, inpx_files: names to choose from,
	 *        counts, download_bytes}
	 */
	public function analyse(callable $log): void
	{
		$dir = $this->workDir();
		@unlink($dir . 'plan.json');
		$job = $this->readJson('job.json');
		$log('Анализ источников библиотеки «' . $this->name . '»');
		$local = $this->scanDirectory();
		$torrents = [];
		$torrent = function (array &$source, string $what) use (&$torrents, $log): array {
			if (!empty($source['magnet'])) {
				$log("Получение описания торрента по magnet-ссылке ($what), это может занять несколько минут...");
				$source['torrent'] = trim(Torrent::run(['magnet', $source['magnet'], $this->workDir()], $log)) . '.torrent';
				unset($source['magnet']);
			}
			return $torrents[$source['torrent']] ??= Torrent::info($this->workDir() . basename((string)$source['torrent']));
		};

		$plan = $job;
		if ($job['archives']['source'] === 'torrent') {
			$info = $torrent($plan['archives'], 'архивы');
			$offered = [];
			foreach ($info['files'] as $f) {
				if (InpxReader::safeArchiveName($f['path'])) {
					$offered[] = ['name' => $f['path'], 'size' => $f['size'], 'infohash' => $info['infohash'], 'file_index' => $f['index'],
						'file_hash' => $f['file_hash'], 'piece_hash' => $f['piece_hash']];
				}
			}
			$log("Торрент «{$info['name']}»: zip-архивов " . count($offered));
		} else {
			$offered = $local['archives'];
			$log('В каталоге ' . $this->path() . ' zip-архивов: ' . count($offered));
		}
		if (!$offered) {
			throw new RuntimeException('В источнике нет ни одного zip-архива');
		}
		$plan['list'] = $this->compareArchives($offered, $local['archives']);

		switch ($job['inpx']['source']) {
			case 'upload':
				$plan['inpx_files'] = ['upload.inpx'];
				break;
			case 'dir':
				$plan['inpx_files'] = $local['inpx'];
				break;
			case 'same':
				$plan['inpx']['torrent'] = $plan['archives']['torrent'] ?? '';
				// no break
			default:
				$plan['inpx_files'] = [];
				foreach ($torrent($plan['inpx'], 'INPX')['files'] as $f) {
					if (str_ends_with(strtolower($f['path']), '.inpx')) {
						$plan['inpx_files'][] = $f['path'];
					}
				}
		}
		if (!$plan['inpx_files']) {
			throw new RuntimeException('В указанном источнике нет файла INPX');
		}
		$log('Файлы INPX: ' . implode(', ', $plan['inpx_files']));

		$plan['counts'] = array_count_values(array_column($plan['list'], 'status'));
		$plan['download_bytes'] = array_sum(array_map(static fn($a) => $a['stored'] ? 0 : $a['size'], $plan['list']));
		$this->writeJson('plan.json', $plan);
		$log('Анализ завершён. Проверьте план и подтвердите импорт.');
	}

	/** Checks an uploaded torrent and names it after its infohash. Returns the file name. */
	public function adoptTorrent(string $file): string
	{
		$path = $this->workDir() . $file;
		try {
			$name = Torrent::info($path)['infohash'] . '.torrent';
		} catch (RuntimeException $e) {
			@unlink($path);
			throw new InvalidArgumentException($e->getMessage());
		}
		rename($path, $this->workDir() . $name);
		return $name;
	}

	/**
	 * Decides for every archive the source offers whether we already have it. Same
	 * name and size is the same file, unless both torrents carry hashes that can be
	 * compared and those differ.
	 *
	 * status: stored (here), known (unchanged, not downloaded), new, changed (another
	 * file under that name is here and will be replaced)
	 */
	public function compareArchives(array $offered, array $local): array
	{
		$sizes = array_column($local, 'size', 'name');
		$before = [];
		foreach ($this->dbh->query("SELECT * FROM library_archives WHERE library_id = {$this->id}")->fetchAll(PDO::FETCH_OBJ) as $a) {
			$before[$a->name] = $a;
		}
		foreach ($offered as &$a) {
			$old = $before[$a['name']] ?? null;
			$differs = $old !== null && ((int)$old->size !== $a['size'] || self::hashesDiffer($old, $a));
			$here = $sizes[$a['name']] ?? null;
			if (!isset($a['infohash'])) {
				$a['stored'] = true;
				$a['status'] = $old === null ? 'new' : ($differs ? 'changed' : 'stored');
			} elseif ($here === null) {
				$a['stored'] = false;
				$a['status'] = $old === null ? 'new' : ($differs ? 'changed' : 'known');
			} else {
				$a['stored'] = $here === $a['size'] && !($old !== null && self::hashesDiffer($old, $a));
				$a['status'] = $a['stored'] ? 'stored' : 'changed';
				// Not ours to replace: a file of the mounted directory stays what it is.
				if (!$a['stored'] && ($old === null || !$old->owned)) {
					$a = ['stored' => true, 'status' => 'foreign', 'size' => $here] + $a;
				}
			}
		}
		return $offered;
	}

	private static function hashesDiffer(object $old, array $new): bool
	{
		if (!empty($old->file_hash) && !empty($new['file_hash'])) {
			return $old->file_hash !== $new['file_hash'];
		}
		// "<piece length>|<offset of the file in its first piece>|<hash>": comparable only
		// when both torrents cut the file into the same pieces.
		$a = explode('|', (string)$old->piece_hash);
		$b = explode('|', (string)($new['piece_hash'] ?? ''));
		return count($a) === 3 && count($b) === 3 && $a[0] === $b[0] && $a[1] === $b[1] && $a[2] !== $b[2];
	}

	/** Step two: carries out the confirmed plan. $inpx is one of plan.inpx_files. */
	public function runPlan(string $inpx, callable $log): void
	{
		$plan = $this->readJson('plan.json');
		if (!in_array($inpx, $plan['inpx_files'], true)) {
			throw new RuntimeException('Такого файла INPX нет в плане импорта');
		}
		$dir = $this->workDir();
		switch ($plan['inpx']['source']) {
			case 'upload':
				$path = $dir . 'upload.inpx';
				break;
			case 'dir':
				$path = $this->path() . $inpx;
				break;
			default:
				$path = $dir . 'torrent.inpx';
				$log("Загрузка $inpx из торрента...");
				Torrent::run(['file', $dir . basename($plan['inpx']['torrent']), $inpx, $path], $log);
		}
		if (!empty($plan['verify'])) {
			$this->verifyStored($plan, $log);
		}
		$this->stopDownload();
		$this->dbh->prepare("UPDATE libraries SET on_the_fly = ? WHERE id = ?")->execute([$plan['on_the_fly'] ? 't' : 'f', $this->id]);

		$sources = ['archives' => $plan['archives'], 'inpx' => $plan['inpx'] + ['file' => $inpx]];
		$signature = hash_file('sha256', $path) . md5(json_encode(array_map(
			static fn($a) => [$a['name'], $a['size'], $a['infohash'] ?? '', $a['stored']], $plan['list'])));
		// With other editions as duplicates the result depends on the other libraries too,
		// so the same sources are worth another run.
		$editions = !empty($plan['editions']);
		if ($editions) {
			$signature .= '|editions';
		}
		if (!$editions && ($this->settings()['signature'] ?? '') === $signature) {
			$log('Ничего нового: этот INPX и эти архивы уже импортированы.');
		} else {
			$this->import($path, $plan['list'], $log, $editions);
		}
		$this->saveSettings(['sources' => $sources, 'signature' => $signature, 'editions' => $editions]);
		@unlink($dir . 'plan.json');
		@unlink($dir . 'job.json');
		foreach (['upload.inpx', 'torrent.inpx'] as $f) {
			@unlink($dir . $f);
		}
		// Torrents of earlier imports are not used any more.
		$keep = [$sources['archives']['torrent'] ?? '', $sources['inpx']['torrent'] ?? ''];
		foreach (glob($dir . '*.torrent') ?: [] as $t) {
			if (!in_array(basename($t), $keep, true)) {
				@unlink($t);
			}
		}
		if (!$plan['on_the_fly']) {
			$this->startDownload();
		}
	}

	public function readJson(string $name): array
	{
		$data = json_decode((string)@file_get_contents($this->workDir() . $name), true);
		if (!is_array($data)) {
			throw new RuntimeException("Нет данных для операции ($name), начните импорт заново");
		}
		return $data;
	}

	public function writeJson(string $name, array $data): void
	{
		$path = $this->workDir() . $name;
		if (file_put_contents("$path.tmp", json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false || !rename("$path.tmp", $path)) {
			throw new RuntimeException("Не удалось записать $path");
		}
	}

	/**
	 * Imports the INPX. $archives is what the source offers: the scanned directory or
	 * the contents of a torrent, with `stored` telling whether the file is here.
	 * @param bool $editions another edition in another library makes a book a duplicate
	 * @return array<string,int> counters, see InpxImport
	 */
	public function import(string $inpxPath, array $archives, callable $log, bool $editions = false): array
	{
		$n = (new InpxImport($this->dbh, $this, $log, $editions))->run($inpxPath, $archives);
		$this->touch();
		lib_generation_bump();
		$log("Готово. Добавлено книг: {$n['added']}, изменено: {$n['updated']}, без изменений: {$n['unchanged']}, "
			. "уже есть в других библиотеках: {$n['known']}" . ($editions ? " (из них другие издания: {$n['editions']})" : '') . ", скрыто: {$n['hidden']}"
			. ($n['still_hidden'] > 0 ? " (и {$n['still_hidden']} скрыто раньше)" : '') . ", нет файла в архиве: {$n['nofile']}, "
			. "записей без архива: {$n['noarchive']}");
		return $n;
	}

	/**
	 * Books of the catalogue that are the same as the given ones, as far as an INPX
	 * lets one tell: same format, exact size, title and at least one author.
	 *
	 * @param string $books SQL of a relation (ref, ext, size, title, title1, authors as JSON)
	 * @param string $where condition on libbook b
	 */
	public static function sameBookSql(string $books, string $where): string
	{
		$norm = static fn(string $s) => "regexp_replace(lower($s), '[^[:alnum:]]+', '', 'g')";
		// The authors are joined in bulk: looking them up book by book means hundreds of
		// thousands of random reads when a whole collection is compared.
		return "WITH s AS MATERIALIZED (SELECT q.ref, q.ext, q.size, q.authors, " . $norm('q.title') . " AS t,
				" . $norm("left(q.title || q.title1, 254)") . " AS t2 FROM $books q WHERE q.size > 0),
			c AS MATERIALIZED (SELECT s.ref, b.bookid, lower(btrim(b.filetype)) AS ext, s.authors
				FROM s JOIN libbook b ON b.filesize = s.size AND lower(btrim(b.filetype)) = left(s.ext, 4) AND b.deleted = '0'
				WHERE $where AND " . $norm('b.title') . " IN (s.t, s.t2))
			SELECT ref, bookid, ext FROM c WHERE authors = '[]'
			UNION SELECT c.ref, c.bookid, c.ext FROM c JOIN libavtor a USING (bookid) JOIN libavtorname n USING (avtorid)
				WHERE EXISTS (SELECT 1 FROM jsonb_array_elements(c.authors::jsonb) x(a)
					WHERE lower(n.lastname) = lower(x.a->>0) OR strpos(lower(n.lastname), lower(x.a->>0)) > 0)";
	}

	/**
	 * Books of the catalogue that are the same work in another file: same title and
	 * author, any size and format. Without the size to confirm it, the rest is compared
	 * more strictly than in sameBookSql(): numbers in the subtitle ("Том 2"), language
	 * and the author's first name must agree, and the author must be known.
	 *
	 * @param string $books SQL of a relation (ref, title, title1, lang, authors as JSON)
	 * @param string $where condition on libbook b
	 */
	public static function editionSql(string $books, string $where): string
	{
		$title = static fn(string $s) => "regexp_replace(replace(lower($s), 'ё', 'е'), '[^[:alnum:]]+', '', 'g')";
		$name = static fn(string $s) => "btrim(replace(lower($s), 'ё', 'е'), ' .')";
		// "Том 1", "Часть II", "Книга первая"; all other subtitles ("litres", "СИ") say
		// nothing about the work.
		$volume = static fn(string $s) => "CASE WHEN $s = '' THEN '' ELSE array_to_string(ARRAY(SELECT m[1] FROM regexp_matches(lower($s),
				'([0-9]+|\\m[ivxlc]+\\M|\\m(?:перв|втор|трет|четв[её]р|пят|шест|седьм|восьм|девят|десят))', 'g') m), ',') END";
		return "WITH s AS MATERIALIZED (SELECT q.ref, q.authors, lower(btrim(q.lang)) AS lang, " . $title('q.title') . " AS t, "
				. $volume('q.title1') . " AS v FROM $books q),
			b AS MATERIALIZED (SELECT b.bookid, lower(btrim(b.filetype)) AS ext, lower(btrim(b.lang)) AS lang, " . $title('b.title') . " AS t, "
				. $volume('b.title1') . " AS v FROM libbook b WHERE b.deleted = '0' AND $where),
			c AS MATERIALIZED (SELECT s.ref, s.authors, b.bookid, b.ext FROM s JOIN b USING (t, v)
				WHERE s.t <> '' AND (s.lang = b.lang OR s.lang = '' OR b.lang = '')),
			w AS MATERIALIZED (SELECT r.ref, " . $name('x.a->>0') . " AS last, " . $name('x.a->>1') . " AS first
				FROM (SELECT DISTINCT ref, authors FROM c) r CROSS JOIN LATERAL jsonb_array_elements(r.authors::jsonb) x(a))
			SELECT DISTINCT c.ref, c.bookid, c.ext FROM c JOIN libavtor a USING (bookid) JOIN libavtorname n USING (avtorid)
				JOIN w ON w.ref = c.ref AND w.last = " . $name('n.lastname') . "
			WHERE w.last <> '' AND w.last NOT LIKE 'неизвест%' AND (w.first = '') = (" . $name('n.firstname') . " = '')
				AND (starts_with(w.first, " . $name('n.firstname') . ") OR starts_with(" . $name('n.firstname') . ", w.first))";
	}

	/* ------------------------------------------------------------ catalogue */

	/**
	 * Copies records into the lib* tables. Existing rows are left alone.
	 * @param string $where condition on inpx_books b
	 */
	public function copyToCatalogue(string $where): void
	{
		// md5 is unique in libbook and an INPX has none; this text is no hex md5, so it
		// never equals a real one. The file name is not copied to libfilename: names are
		// unique there, across all libraries.
		$this->dbh->exec("INSERT INTO libbook (bookid, filesize, title, title1, lang, filetype, year, fileauthor, keywords, md5, \"time\", deleted)
			SELECT b.bookid, b.filesize, b.title, b.title1, b.lang, left(b.filetype, 4), 0, '', b.keywords,
				convert_to('inpx:' || b.bookid, 'UTF8'), b.added_at, CASE WHEN b.hidden THEN '1' ELSE '0' END
			FROM inpx_books b WHERE $where ON CONFLICT DO NOTHING");
		$this->syncGenreSequence();
		foreach ([
			"libavtorname (avtorid, lastname, firstname, middlename, nickname, email, homepage)
				SELECT a.avtorid, a.lastname, a.firstname, a.middlename, a.nickname, '', '' FROM local_authors a
				WHERE a.avtorid IN (SELECT l.avtorid FROM inpx_book_authors l JOIN inpx_books b USING (bookid) WHERE $where)",
			"libavtor (bookid, avtorid, pos) SELECT l.bookid, l.avtorid, l.pos FROM inpx_book_authors l JOIN inpx_books b USING (bookid) WHERE $where",
			"libgenrelist (genreid, genrecode, genredesc, genremeta) SELECT g.genreid, g.genrecode, g.genredesc, g.genremeta FROM local_genres g
				WHERE g.genreid IN (SELECT l.genreid FROM inpx_book_genres l JOIN inpx_books b USING (bookid) WHERE $where)",
			"libgenre (bookid, genreid) SELECT l.bookid, l.genreid FROM inpx_book_genres l JOIN inpx_books b USING (bookid) WHERE $where",
			// libseqname has no unique index
			"libseqname (seqid, seqname) SELECT s.seqid, s.seqname FROM local_series s
				WHERE s.seqid IN (SELECT l.seqid FROM inpx_book_series l JOIN inpx_books b USING (bookid) WHERE $where)
				AND NOT EXISTS (SELECT 1 FROM libseqname q WHERE q.seqid = s.seqid)",
			"libseq (bookid, seqid, seqnumb) SELECT l.bookid, l.seqid, l.seqnumb FROM inpx_book_series l JOIN inpx_books b USING (bookid) WHERE $where",
		] as $insert) {
			$this->dbh->exec("INSERT INTO $insert ON CONFLICT DO NOTHING");
		}
	}

	public function replayAfterImport(callable $log): void
	{
		$dbh = $this->dbh;
		$dbh->beginTransaction();
		try {
			$this->copyToCatalogue("b.library_id = {$this->id}");
			// An author who has vanished from the new dump would be shown without a name.
			$stubs = (int)$dbh->exec("INSERT INTO libavtorname (avtorid, lastname, firstname, middlename, nickname, email, homepage)
				SELECT DISTINCT l.avtorid, '(автор удалён из дампа)', '', '', '', '', '' FROM inpx_book_authors l
				JOIN inpx_books b USING (bookid) WHERE b.library_id = {$this->id}
				AND NOT EXISTS (SELECT 1 FROM libavtorname n WHERE n.avtorid = l.avtorid)");
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}
		if ($stubs > 0) {
			$log("ВНИМАНИЕ: {$this->name}: из дампа исчезли авторы, указанные у книг библиотеки: $stubs");
		}
		$r = $dbh->query("SELECT COUNT(*) AS total, COUNT(b.bookid) AS restored FROM inpx_books i LEFT JOIN libbook b USING (bookid)
			WHERE i.library_id = {$this->id}")->fetch(PDO::FETCH_OBJ);
		$log("{$this->name}: восстановлено книг {$r->restored} из {$r->total}");
	}

	public function availableBooks(array $books): array
	{
		$found = [];
		foreach (array_chunk(array_keys($books), 5000) as $chunk) {
			array_push($found, ...array_map('intval', $this->dbh->query("SELECT DISTINCT f.bookid FROM inpx_book_files f
				JOIN library_archives a ON a.id = f.archive_id WHERE a.stored AND f.bookid IN (" . implode(',', $chunk) . ")")
				->fetchAll(PDO::FETCH_COLUMN)));
		}
		return $found;
	}

	protected function archiveBytes(): int
	{
		return (int)$this->dbh->query("SELECT COALESCE(SUM(size), 0) FROM library_archives WHERE library_id = {$this->id} AND stored")
			->fetchColumn();
	}

	/* ----------------------------------------------- downloading the archives
	 *
	 * Can take days, so it runs apart from the other admin operations: a process per
	 * library (tools/library_download.php) with its own lock and status file. The
	 * setting `download` tells whether it should be running; the entrypoint starts it
	 * again after a restart of the container.
	 */

	/** Torrent archives to download: those with a book that is not here in another archive. */
	public function missingArchives(): array
	{
		return $this->dbh->query("SELECT a.id, a.name, a.size, a.infohash, a.file_index FROM library_archives a
			WHERE a.library_id = {$this->id} AND a.current AND NOT a.stored AND a.infohash IS NOT NULL
				AND EXISTS (SELECT 1 FROM inpx_book_files f JOIN inpx_books b USING (bookid) WHERE f.archive_id = a.id AND NOT b.hidden
					AND NOT EXISTS (SELECT 1 FROM inpx_book_files f2 JOIN library_archives a2 ON a2.id = f2.archive_id
						WHERE f2.bookid = f.bookid AND a2.stored))
			ORDER BY a.name")->fetchAll(PDO::FETCH_OBJ);
	}

	/** @return array{archives:int, stored:int, missing:int, missing_bytes:int} */
	public function archiveStats(): array
	{
		$r = $this->dbh->query("SELECT COUNT(*) FILTER (WHERE current OR stored) AS archives, COUNT(*) FILTER (WHERE stored) AS stored
			FROM library_archives WHERE library_id = {$this->id}")->fetch(PDO::FETCH_OBJ);
		$missing = $this->missingArchives();
		return ['archives' => (int)$r->archives, 'stored' => (int)$r->stored, 'missing' => count($missing),
			'missing_bytes' => (int)array_sum(array_column($missing, 'size'))];
	}

	private function downloadLockFile(): string
	{
		return LOCKS_PATH . "library_{$this->id}_download.lock";
	}

	public function downloadRunning(): bool
	{
		$fh = @fopen($this->downloadLockFile(), 'c');
		if ($fh === false) {
			return false;
		}
		$free = flock($fh, LOCK_EX | LOCK_NB);
		fclose($fh);
		return !$free;
	}

	/** Progress as written by torrent.py, plus `error` after a failure; null when there is none. */
	public function downloadStatus(): ?array
	{
		$s = json_decode((string)@file_get_contents($this->workDir() . 'download.json'), true);
		return is_array($s) ? $s : null;
	}

	public function startDownload(): void
	{
		$this->saveSettings(['download' => true]);
		$log = LOG_PATH . "library_{$this->id}_download.log";
		exec('nohup php /tools/library_download.php ' . $this->id . ' >> ' . escapeshellarg($log) . ' 2>&1 &');
	}

	/** Stops the download and waits until it has. What has been downloaded is kept. */
	public function stopDownload(): void
	{
		$this->saveSettings(['download' => false]);
		$told = 0;
		for ($i = 0; $i < 60 && $this->downloadRunning(); $i++) {
			$pid = (int)@file_get_contents($this->workDir() . 'download.pid');
			// A stale number may belong to anything by now. Only once: a second signal
			// would kill it while it is finishing.
			if ($pid > 1 && $pid !== $told && str_contains((string)@file_get_contents("/proc/$pid/cmdline"), 'torrent.py')) {
				posix_kill($pid, 15);
				$told = $pid;
			}
			usleep(500000);
		}
		if ($this->downloadRunning()) {
			throw new RuntimeException('Не удалось остановить загрузку архивов, попробуйте позже');
		}
	}

	/** The body of tools/library_download.php. */
	public function download(callable $log): void
	{
		$lock = fopen($this->downloadLockFile(), 'c');
		if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
			$log('Загрузка уже идёт');
			return;
		}
		$dir = $this->workDir();
		@unlink($dir . 'download.json');
		$missing = $this->missingArchives();
		if ($missing) {
			$bytes = array_sum(array_column($missing, 'size'));
			$log('Загрузка архивов: ' . count($missing) . ', ' . diskcache_human($bytes));
			$free = (int)@disk_free_space($this->path());
			if ($free < $bytes) {
				$this->writeJson('download.json', ['state' => 'error', 'error' => 'Не хватает места: нужно '
					. diskcache_human($bytes) . ', свободно ' . diskcache_human($free)]);
				$this->saveSettings(['download' => false]);
				return;
			}
			$ids = array_column($missing, 'id', 'name');
			$this->writeJson('download_list.json', array_map(static fn($a) => ['index' => $a->file_index, 'name' => $a->name], $missing));
			$errors = $dir . 'download.err';
			$proc = proc_open(['python3', '/tools/torrent.py', 'get', $dir . $missing[0]->infohash . '.torrent', $dir . 'download_list.json',
				rtrim($this->path(), '/'), $dir . 'download.json'],
				[['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $errors, 'w']], $pipes);
			file_put_contents($dir . 'download.pid', (string)proc_get_status($proc)['pid']);
			while (($line = fgets($pipes[1])) !== false) {
				$name = substr(rtrim($line, "\n"), 5);
				if (isset($ids[$name])) {
					$this->dbh->exec("UPDATE library_archives SET stored = TRUE, owned = TRUE WHERE id = " . (int)$ids[$name]);
					lib_generation_bump();   // book_meta() remembers where the file is
					$log("Загружен $name");
				}
			}
			$code = proc_close($proc);
			@unlink($dir . 'download.pid');
			$message = trim((string)@file_get_contents($errors));
			@unlink($errors);
			if ($code !== 0) {
				$log('ОШИБКА: ' . $message);
				$lines = explode("\n", $message);
				$this->writeJson('download.json', ['state' => 'error', 'error' => end($lines) ?: 'torrent.py завершился с ошибкой'] + ($this->downloadStatus() ?? []));
				return;      // `download` stays set: tried again after a restart
			}
		}
		if (!$this->missingArchives()) {
			$this->removeSuperseded($log);
			$this->saveSettings(['download' => false]);
			$log('Все архивы на месте');
		}
	}

	/**
	 * Deletes archives we downloaded that the current torrent no longer has, once all
	 * their books are here in other archives.
	 */
	private function removeSuperseded(callable $log): void
	{
		$old = $this->dbh->query("SELECT a.id, a.name FROM library_archives a
			WHERE a.library_id = {$this->id} AND a.owned AND a.stored AND NOT a.current
				AND NOT EXISTS (SELECT 1 FROM inpx_book_files f WHERE f.archive_id = a.id
					AND NOT EXISTS (SELECT 1 FROM inpx_book_files f2 JOIN library_archives a2 ON a2.id = f2.archive_id
						WHERE f2.bookid = f.bookid AND a2.stored AND a2.current))")->fetchAll(PDO::FETCH_OBJ);
		foreach ($old as $a) {
			$this->dbh->exec("DELETE FROM library_archives WHERE id = " . (int)$a->id);   // its inpx_book_files go too
			lib_generation_bump();
			@unlink($this->path() . $a->name);
			$log("Удалён {$a->name}: все его книги есть в новых архивах");
		}
	}

	/** Optional check of the archives on disk against the hashes of the torrent. */
	private function verifyStored(array &$plan, callable $log): void
	{
		if ($plan['archives']['source'] !== 'torrent') {
			return;
		}
		$files = [];
		foreach ($plan['list'] as $a) {
			if ($a['status'] === 'stored') {
				$files[] = ['index' => $a['file_index'], 'name' => $a['name']];
			}
		}
		if (!$files) {
			return;
		}
		$this->writeJson('verify.json', $files);
		$bad = array_filter(explode("\n", Torrent::run(['verify', $this->workDir() . basename($plan['archives']['torrent']),
			$this->workDir() . 'verify.json', $this->path()], $log)));
		@unlink($this->workDir() . 'verify.json');
		$owned = $this->dbh->query("SELECT name FROM library_archives WHERE library_id = {$this->id} AND owned")->fetchAll(PDO::FETCH_COLUMN);
		foreach ($plan['list'] as &$a) {
			if (in_array($a['name'], $bad, true)) {
				$ours = in_array($a['name'], $owned, true);
				$a['stored'] = !$ours;
				$log("Не совпадает с торрентом: {$a['name']}" . ($ours ? ' - будет загружен заново' : ' - файл не наш, оставлен как есть'));
			}
		}
	}

	/* ---------------------------------------------------------- on the fly */

	/** Books being fetched at the same time, over all libraries. */
	const MAX_FETCHES = 4;
	/** A request waits this long; there are few php-fpm workers. */
	const FETCH_WAIT = 5;
	/** After a failure the next attempt is made no sooner than this (seconds). */
	const FETCH_RETRY = 60;

	/**
	 * Fetches one book from the torrent in the background. Returns its path when it
	 * is ready within a few seconds; otherwise null, and book_fetch_notice() tells the
	 * caller whether to ask again.
	 */
	public function fetchBook(int $bookId, string $ext): ?string
	{
		$path = BOOK_CACHE_PATH . "$bookId.$ext";
		if (is_file($path)) {
			diskcache_used($path);
			return $path;
		}
		if ($this->fetchSource($bookId) === null) {
			return null;
		}
		$state = self::fetchState($bookId);
		if ($state === null || ($state['error'] !== null && time() - $state['time'] >= self::FETCH_RETRY)) {
			// Replaces the old error; the process puts its own number here once it runs.
			self::writeFetchState($bookId, null, 0);
			exec('nohup php /tools/library_fetch.php ' . $bookId . ' ' . escapeshellarg($ext) . ' >> '
				. escapeshellarg(LOG_PATH . 'library_fetch.log') . ' 2>&1 &');
		} elseif ($state['error'] !== null) {
			return null;
		}
		for ($until = microtime(true) + self::FETCH_WAIT; microtime(true) < $until; usleep(200000)) {
			clearstatcache(true, $path);
			if (is_file($path)) {
				return $path;
			}
			if ((self::fetchState($bookId)['error'] ?? null) !== null) {
				break;
			}
		}
		return null;
	}

	/** Where in which torrent the book is, or null. */
	private function fetchSource(int $bookId): ?object
	{
		$st = $this->dbh->prepare("SELECT a.id, a.infohash, a.file_index, a.size, f.entry FROM inpx_book_files f
			JOIN library_archives a ON a.id = f.archive_id
			WHERE f.bookid = ? AND a.current AND NOT a.stored AND a.infohash IS NOT NULL ORDER BY a.id DESC LIMIT 1");
		$st->execute([$bookId]);
		return $st->fetch(PDO::FETCH_OBJ) ?: null;
	}

	private static function fetchFile(int $bookId): string
	{
		return TMP_PATH . "fetch_$bookId.json";
	}

	/** @return ?array{error:?string, time:int} null when nothing is going on */
	public static function fetchState(int $bookId): ?array
	{
		$s = json_decode((string)@file_get_contents(self::fetchFile($bookId)), true);
		if (!is_array($s)) {
			return null;
		}
		// The process may have failed to start, or died with the container.
		if ($s['error'] === null && ($s['pid'] === 0 ? time() - $s['time'] > 30 : !file_exists("/proc/{$s['pid']}"))) {
			return null;
		}
		return $s;
	}

	private static function writeFetchState(int $bookId, ?string $error, int $pid): void
	{
		$file = self::fetchFile($bookId);
		$tmp = $file . '.' . getmypid();
		file_put_contents($tmp, json_encode(['error' => $error, 'time' => time(), 'pid' => $pid], JSON_UNESCAPED_UNICODE));
		rename($tmp, $file);
	}

	/** The body of tools/library_fetch.php. */
	public function fetchNow(int $bookId, string $ext, callable $log): void
	{
		$own = fopen(LOCKS_PATH . "fetch_$bookId.lock", 'c');
		if ($own === false || !flock($own, LOCK_EX | LOCK_NB)) {
			return;    // another request was faster
		}
		$dest = BOOK_CACHE_PATH . "$bookId.$ext";
		$src = $this->fetchSource($bookId);
		if (is_file($dest) || $src === null) {
			@unlink(self::fetchFile($bookId));
			return;
		}
		self::writeFetchState($bookId, null, getmypid());
		try {
			$slot = $this->fetchSlot();
			// The zip directory depends on the file, not on the archive's name.
			$dir = $this->workDir() . 'zipdirs/';
			if (!is_dir($dir)) {
				@mkdir($dir, 0770);
			}
			$message = '';
			Torrent::run(['book', $this->workDir() . $src->infohash . '.torrent', (string)$src->file_index, $src->entry, $ext, $dest,
				$dir . $src->infohash . '_' . $src->file_index], static function (string $m) use (&$message) { $message = $m; });
			diskcache_added((int)filesize($dest));
			// A cover looked for before the book was here.
			@unlink(COVERS_PATH . "$bookId.none");
			@unlink(self::fetchFile($bookId));
			$log("Книга $bookId: $message");
		} catch (Throwable $e) {
			self::writeFetchState($bookId, $e->getMessage(), getmypid());
			$log("Книга $bookId, ОШИБКА: " . $e->getMessage());
		}
	}

	/** Waits for one of the MAX_FETCHES slots; the returned handle holds it. */
	private function fetchSlot(): mixed
	{
		for ($i = 0; $i < 600; $i++) {
			for ($n = 0; $n < self::MAX_FETCHES; $n++) {
				$fh = fopen(LOCKS_PATH . "fetch_slot_$n.lock", 'c');
				if ($fh !== false && flock($fh, LOCK_EX | LOCK_NB)) {
					return $fh;
				}
			}
			sleep(1);
		}
		throw new RuntimeException('Слишком много книг скачивается одновременно, попробуйте позже');
	}

	/* ----------------------------------------------------------- duplicates */

	/**
	 * A book Flibusta has as well is removed only when the two files are identical,
	 * which takes our file being here to compute its md5. The rest is listed.
	 */
	public function recomputeDuplicates(callable $log): array
	{
		$dbh = $this->dbh;
		$flibusta = FlibustaLibrary::builtin($dbh);
		$dbh->exec("SET enable_nestloop = off; CREATE TEMP TABLE inpx_dup AS " . self::sameBookSql(
			"(SELECT i.bookid AS ref, i.filetype AS ext, i.filesize AS size, i.title, i.title1, COALESCE(w.authors, '[]') AS authors
			  FROM inpx_books i LEFT JOIN (SELECT a.bookid, jsonb_agg(jsonb_build_array(n.lastname))::text AS authors
				FROM inpx_book_authors a JOIN libavtorname n USING (avtorid)
				WHERE a.bookid BETWEEN {$this->startId} AND {$this->endId} GROUP BY 1) w USING (bookid)
			  WHERE i.library_id = {$this->id} AND NOT i.hidden)",
			"b.bookid < " . LOCAL_ID_BASE) . "; RESET enable_nestloop");
		$rows = $dbh->query("SELECT DISTINCT ON (d.ref) d.ref, d.bookid AS dumpid, d.ext, convert_from(b.md5, 'UTF8') AS md5, k.kind, k.dump_bookid
			FROM inpx_dup d JOIN libbook b USING (bookid) LEFT JOIN library_duplicates k ON k.bookid = d.ref
			ORDER BY d.ref, d.bookid DESC")->fetchAll(PDO::FETCH_OBJ);
		$dbh->exec("DROP TABLE pg_temp.inpx_dup");
		$available = array_flip($flibusta->availableBooks(array_column($rows, 'ext', 'dumpid')));

		$removed = $failed = 0;
		$listed = [];
		foreach ($rows as $r) {
			$id = (int)$r->ref;
			$dumpId = (int)$r->dumpid;
			// A comparison that has been made once is not repeated.
			$kind = $r->kind === 'differs' && (int)$r->dump_bookid === $dumpId ? 'differs' : null;
			if ($kind === null) {
				$md5 = isset($available[$dumpId]) ? $this->bookMd5($id) : null;
				$kind = $md5 === null ? 'size+title' : ($md5 === strtolower($r->md5) ? 'same' : 'differs');
			}
			if ($kind !== 'same') {
				$listed[] = [$id, $dumpId, $kind];
				continue;
			}
			try {
				$this->removeBook($id, $dumpId);
				$removed++;
			} catch (Throwable $e) {
				$log("ОШИБКА: книгу $id не удалось удалить: " . $e->getMessage());
				$failed++;
			}
		}
		$dbh->beginTransaction();
		try {
			$dbh->exec("DELETE FROM library_duplicates WHERE bookid BETWEEN {$this->startId} AND {$this->endId}");
			$st = $dbh->prepare("INSERT INTO library_duplicates (bookid, dump_bookid, kind) VALUES (?, ?, ?)");
			foreach ($listed as $row) {
				$st->execute($row);
			}
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}
		if ($removed > 0) {
			lib_generation_bump();
		}
		return ['removed' => $removed, 'listed' => count($listed), 'failed' => $failed];
	}

	/** md5 of the book's file, null when it is not here. */
	private function bookMd5(int $bookId): ?string
	{
		$st = $this->dbh->prepare("SELECT a.name, f.entry, b.filetype FROM inpx_book_files f JOIN library_archives a ON a.id = f.archive_id
			JOIN inpx_books b USING (bookid) WHERE f.bookid = ? AND a.stored LIMIT 1");
		$st->execute([$bookId]);
		$f = $st->fetch(PDO::FETCH_OBJ);
		if (!$f) {
			return null;
		}
		require_once __DIR__ . '/../functions.php';
		$zip = new ZipArchive();
		if ($zip->open($this->path() . $f->name, ZipArchive::RDONLY) !== true) {
			return null;
		}
		try {
			if (str_ends_with(strtolower($f->entry), '.zip') && $f->filetype !== 'zip') {
				$path = resolve_inner_zip_book($this->path() . $f->name, $bookId, $f->entry, $f->filetype);
				return $path === null ? null : md5_file($path);
			}
			$src = $zip->getStream($f->entry);
			if ($src === false) {
				return null;
			}
			$h = hash_init('md5');
			hash_update_stream($h, $src);
			fclose($src);
			return hash_final($h);
		} finally {
			$zip->close();
		}
	}

	private function removeBook(int $bookId, int $remapTo): void
	{
		$dbh = $this->dbh;
		$dbh->beginTransaction();
		try {
			$users = $this->releaseUserData($bookId, $remapTo);
			foreach (['libavtor', 'libgenre', 'libseq', 'libbook_ts', 'libbook', 'library_duplicates', 'inpx_books'] as $t) {
				$dbh->prepare("DELETE FROM $t WHERE bookid = ?")->execute([$bookId]);
			}
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}
		$this->forgetBook($bookId, $users);
	}

	/* ------------------------------------------------------------- deletion */

	/**
	 * Deletes the library with everything that belongs to it: records, readers'
	 * favorites and positions, cached files, downloaded archives. Files we did not
	 * download stay where they are.
	 */
	public function drop(callable $log): void
	{
		$dbh = $this->dbh;
		$this->stopDownload();
		$range = "BETWEEN {$this->startId} AND {$this->endId}";
		$owned = $dbh->query("SELECT name FROM library_archives WHERE library_id = {$this->id} AND owned")->fetchAll(PDO::FETCH_COLUMN);

		$log("Удаление библиотеки «{$this->name}»...");
		$users = [];
		$dbh->beginTransaction();
		try {
			foreach (['progress', 'epub_progress', 'djvu_progress'] as $t) {
				$dbh->exec("DELETE FROM $t WHERE bookid $range");
			}
			$release = static function (string $sql) use ($dbh, &$users): void {
				array_push($users, ...$dbh->query($sql)->fetchAll(PDO::FETCH_COLUMN));
			};
			$release("DELETE FROM fav WHERE bookid $range RETURNING user_id");
			$release("UPDATE user_settings SET last_book = NULL WHERE last_book $range RETURNING user_id");

			// Names that only this library uses.
			$dbh->exec("CREATE TEMP TABLE inpx_names ON COMMIT DROP AS
				SELECT 'a' AS kind, a.avtorid AS id FROM inpx_book_authors a WHERE a.bookid $range AND a.avtorid >= " . LOCAL_ID_BASE . "
				UNION SELECT 's', s.seqid FROM inpx_book_series s WHERE s.bookid $range AND s.seqid >= " . LOCAL_ID_BASE . "
				UNION SELECT 'g', g.genreid FROM inpx_book_genres g WHERE g.bookid $range AND g.genreid >= " . LOCAL_ID_BASE);
			foreach (['libavtor', 'libgenre', 'libseq', 'libbook_ts', 'libbook', 'library_duplicates', 'inpx_books'] as $t) {
				$dbh->exec("DELETE FROM $t WHERE bookid $range");
			}
			$dbh->exec("DELETE FROM inpx_names n WHERE (kind = 'a' AND (EXISTS (SELECT 1 FROM inpx_book_authors x WHERE x.avtorid = n.id)
					OR EXISTS (SELECT 1 FROM local_book_authors x WHERE x.avtorid = n.id)))
				OR (kind = 's' AND EXISTS (SELECT 1 FROM inpx_book_series x WHERE x.seqid = n.id))
				OR (kind = 'g' AND (EXISTS (SELECT 1 FROM inpx_book_genres x WHERE x.genreid = n.id)
					OR EXISTS (SELECT 1 FROM local_book_genres x WHERE x.genreid = n.id)))");
			$release("DELETE FROM fav WHERE avtorid IN (SELECT id FROM inpx_names WHERE kind = 'a')
				OR seqid IN (SELECT id FROM inpx_names WHERE kind = 's') RETURNING user_id");
			foreach (['a' => ['avtorid', ['libavtorname_ts', 'libavtorname', 'local_authors']],
					's' => ['seqid', ['libseqname_ts', 'libseqname', 'local_series']],
					'g' => ['genreid', ['user_excluded_genres', 'libgenrelist', 'local_genres']]] as $kind => [$column, $tables]) {
				foreach ($tables as $t) {
					$dbh->exec("DELETE FROM $t WHERE $column IN (SELECT id FROM inpx_names WHERE kind = '$kind')");
				}
			}
			$dbh->exec("DELETE FROM libraries WHERE id = {$this->id}");
			$dbh->commit();
		} catch (Throwable $e) {
			$dbh->rollBack();
			throw $e;
		}
		foreach (array_unique(array_filter($users)) as $uid) {
			cache_del("user:$uid:fav", "user:$uid:last_book");
		}
		lib_generation_bump();

		$kept = 0;
		foreach ($owned as $name) {
			$path = $this->path() . $name;
			if (is_file($path) && !@unlink($path)) {
				$kept++;
			}
			for ($d = dirname($name); $d !== '.' && @rmdir($this->path() . $d); $d = dirname($d));
		}
		if ($kept > 0) {
			$log("ВНИМАНИЕ: не удалось удалить архивов: $kept, каталог " . $this->path());
		}
		if (is_dir($this->path() . '.incoming')) {
			self::removeTree($this->path() . '.incoming');
		}
		if (!@rmdir($this->path())) {
			$log('Каталог ' . $this->path() . ' оставлен: в нём есть файлы, которые библиотека не скачивала');
		}
		self::removeTree(rtrim($this->workDir(), '/'));

		// Cached items are named after the book id.
		foreach (array_merge(diskcache_dirs(), [BOOK_CACHE_PATH . 'comic/', BOOK_CACHE_PATH . 'fb2img/']) as $dir) {
			if ($dir === AUTHORS_PATH || !is_dir($dir)) {
				continue;
			}
			foreach (new DirectoryIterator($dir) as $f) {
				if (!$f->isDot() && $this->containsId((int)$f->getFilename())) {
					diskcache_remove($f->getPathname());
				}
			}
		}
		$log('Библиотека удалена.');
	}

	private static function removeTree(string $dir): void
	{
		foreach (new FilesystemIterator($dir) as $f) {
			$f->isDir() && !$f->isLink() ? self::removeTree($f->getPathname()) : @unlink($f->getPathname());
		}
		@rmdir($dir);
	}
}
