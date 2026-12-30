<?php
/**
 * Reads an INPX file: the catalogue of a collection of zip archives, as produced
 * for MyHomeLib and its relatives.
 *
 * An INPX is a zip with *.inp text files. Each line is one record, its fields
 * separated by 0x04 in the order given by structure.info. What files in the wild
 * do beyond that, and this class evens out:
 *   - structure.info may be missing (DEFAULT_STRUCTURE applies);
 *   - without a FOLDER field the archive is named like the .inp file;
 *   - a book in several series is several records that differ in the series only -
 *     merging them is up to the importer;
 *   - EXT may be that of a container ("zip"), with the real format at the end of
 *     the title: "Название(pdf)";
 *   - the original title follows in brackets: "Название[Original title]";
 *   - series names end in [a] (author's), [p] (publisher's) or [m].
 *
 * Self-contained, so it can be used without the application.
 */
class InpxReader
{
	const DEFAULT_STRUCTURE = 'AUTHOR;GENRE;TITLE;SERIES;SERNO;FILE;SIZE;LIBID;DEL;EXT;DATE;LANG;LIBRATE;KEYWORDS';
	const CONTAINERS = ['zip', 'rar', '7z'];

	private ZipArchive $zip;
	/** @var array<string,int> field name => position in a record */
	private array $fields = [];

	public function __construct(private readonly string $path)
	{
		$this->zip = new ZipArchive();
		if ($this->zip->open($path) !== true) {
			throw new RuntimeException('Файл INPX не открывается: это не zip-архив');
		}
		$line = '';
		foreach (preg_split('/\R/', $this->text('structure.info')) as $l) {
			if (trim($l) !== '') {
				$line = strtoupper($l);
				break;
			}
		}
		foreach ([$line, self::DEFAULT_STRUCTURE] as $structure) {
			$this->fields = [];
			foreach (explode(';', $structure) as $i => $name) {
				$this->fields += [trim($name) => $i];
			}
			if (isset($this->fields['FILE'], $this->fields['TITLE'])) {
				break;
			}
		}
		if (!$this->parts()) {
			throw new RuntimeException('В файле INPX нет ни одного списка книг (.inp)');
		}
	}

	private function text(string $name): string
	{
		$i = $this->zip->locateName($name, ZipArchive::FL_NOCASE);
		$s = $i === false ? '' : (string)$this->zip->getFromIndex($i, 65536);
		return mb_scrub(preg_replace('/^\xEF\xBB\xBF/', '', $s), 'UTF-8');
	}

	/** Name of the collection as its author wrote it, or ''. */
	public function collectionName(): string
	{
		return trim(strtok($this->text('collection.info'), "\r\n") ?: '');
	}

	public function version(): string
	{
		return trim(strtok($this->text('version.info'), "\r\n") ?: '');
	}

	/** @return list<int> indexes of the .inp entries */
	private function parts(): array
	{
		$parts = [];
		for ($i = 0; $i < $this->zip->numFiles; $i++) {
			if (str_ends_with(strtolower((string)$this->zip->getNameIndex($i)), '.inp')) {
				$parts[] = $i;
			}
		}
		return $parts;
	}

	/**
	 * All records, normalised. `archive` is null when the record does not point into
	 * a zip archive or names it in a way that would lead out of the library.
	 *
	 * @return Generator<array{libid:string, archive:?string, entry:string, ext:string, filetype:string,
	 *         title:string, title1:string, lang:string, size:int, keywords:string, date:?string, del:bool,
	 *         authors:list<array{0:string,1:string,2:string}>, genres:list<string>, series:string, serno:int}>
	 */
	public function records(): Generator
	{
		foreach ($this->parts() as $i) {
			$part = pathinfo(str_replace('\\', '/', (string)$this->zip->getNameIndex($i)), PATHINFO_FILENAME);
			$stream = $this->zip->getStreamIndex($i);
			if ($stream === false) {
				throw new RuntimeException("Файл INPX повреждён: не читается $part.inp");
			}
			$first = true;
			while (($line = fgets($stream)) !== false) {
				if ($first) {
					$line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
					$first = false;
				}
				$line = rtrim($line, "\r\n");
				if (str_contains($line, "\x04")) {
					$rec = $this->record(explode("\x04", mb_scrub($line, 'UTF-8')), "$part.zip");
					if ($rec !== null) {
						yield $rec;
					}
				}
			}
			fclose($stream);
		}
	}

	private function record(array $f, string $defaultArchive): ?array
	{
		$get = fn(string $name): string => self::clean($f[$this->fields[$name] ?? -1] ?? '');
		$file = $get('FILE');
		if ($file === '') {
			return null;
		}
		$ext = $get('EXT');
		$format = strtolower($ext);
		$title = $get('TITLE');
		$filetype = $format;
		if (in_array($format, self::CONTAINERS, true) && preg_match('/^(.*\S)\s*\(([A-Za-z0-9]{2,5})\)$/u', $title, $m)) {
			[, $title, $inner] = $m;
			$format = strtolower($inner);
			// Only a zip can be unpacked for the reader; the rest is offered as it is.
			$filetype = $filetype === 'zip' ? $format : $filetype;
		}
		// Names with a stray dot leave half a title here, and the catalogue holds four
		// characters. The file itself is still found, by its full name.
		if ($filetype === 'shtml') {
			$filetype = 'html';
		} elseif (!preg_match('/^[a-z0-9]{1,4}$/', $filetype)) {
			$filetype = 'bin';
		}
		$title1 = '';
		// Several notes in brackets, "Title[litres][Original]", stay one value without the
		// outermost brackets - the way Flibusta stores them.
		if (preg_match('/^([^\[]*\S)\s*\[(.+)\]$/u', $title, $m)) {
			[, $title, $title1] = $m;
		}

		$authors = [];
		foreach (explode(':', $get('AUTHOR')) as $a) {
			$names = array_map(static fn($n) => mb_substr(trim($n), 0, 99), explode(',', $a));
			$names = [$names[0], $names[1] ?? '', $names[2] ?? ''];
			if (implode('', $names) !== '' && !in_array($names, $authors, true)) {
				$authors[] = $names;
			}
		}
		$genres = array_values(array_unique(array_filter(array_map('trim', explode(':', $get('GENRE'))),
			static fn($g) => $g !== '')));

		$date = $get('DATE');
		$date = preg_match('/^(\d{4})-(\d\d)-(\d\d)/', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
			? "$m[1]-$m[2]-$m[3]" : null;

		return [
			'libid'    => $get('LIBID'),
			'archive'  => self::archiveName($get('FOLDER'), $defaultArchive),
			'entry'    => $file . ($ext === '' ? '' : ".$ext"),
			'ext'      => $format,
			'filetype' => $filetype,
			'title'    => mb_substr($title !== '' ? $title : $file, 0, 254),
			'title1'   => mb_substr($title1, 0, 254),
			'lang'     => substr(preg_split('/[^a-z]/', strtolower($get('LANG')))[0], 0, 3),
			'size'     => max(0, (int)$get('SIZE')),
			'keywords' => mb_substr($get('KEYWORDS'), 0, 255),
			'date'     => $date,
			'del'      => (int)$get('DEL') > 0,
			'authors'  => $authors,
			'genres'   => $genres,
			'series'   => mb_substr(trim(preg_replace('/\[[a-z]\]$/', '', $get('SERIES'))), 0, 254),
			'serno'    => max(0, (int)$get('SERNO')),
		];
	}

	/** Control characters would break both the display and the bulk load. */
	private static function clean(string $s): string
	{
		return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
	}

	private static function archiveName(string $folder, string $default): ?string
	{
		$name = str_replace('\\', '/', $folder);
		if ($name === '') {
			$name = $default;
		} elseif (str_ends_with(strtolower($name), '.inp')) {
			$name = substr($name, 0, -4) . '.zip';
		}
		return self::safeArchiveName($name) ? $name : null;
	}

	/** A relative path of a zip file that stays inside the library directory. */
	public static function safeArchiveName(string $name): bool
	{
		if (strlen($name) > 1000 || !str_ends_with(strtolower($name), '.zip') || preg_match('/[\x00-\x1F\\\\]/', $name)) {
			return false;
		}
		foreach (explode('/', $name) as $segment) {
			// Also refuses absolute paths (empty first segment) and hidden directories,
			// one of which holds unfinished downloads.
			if ($segment === '' || $segment[0] === '.') {
				return false;
			}
		}
		return true;
	}
}
