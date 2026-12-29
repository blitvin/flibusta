<?php
error_reporting(E_ALL);
include('/application/dbinit.php');
include_once('/application/zipindex.php');

require_once('/application/library/registry.php');
// Each library says where its archives are and whether they overlap (see
// application/library/). Only Flibusta's daily archives are ever deleted here -
// once the main collection covers their range.
class BooksFile {
    public function __construct (
        public int $startId,
        public int $endId,
        public string $path,
        public bool $local 
    ) {}

    public static function compare(BooksFile $a, BooksFile $b){
        if ($a->startId === $b->startId) {
            if ($a->endId === $b->endId)
                return $a->local <=> $b->local;
            else
                return $b->endId <=> $a->endId;
        }
        return $a->startId <=> $b->startId;
    }

}

/**
 * The id range an archive name declares, or null when the name does not declare one.
 *
 * Flibusta's naming is not perfectly regular: alongside f.fb2-24-30559.zip and
 * f.fb2.123-456.zip the collection contains names like f.usr-870216--875652.zip,
 * with a doubled hyphen. Splitting that on "-" yields an empty segment, and passing
 * it to BooksFile's int parameters raised a TypeError that killed the whole scan -
 * so one odd file name left the archive index un-rebuildable, and with it every
 * cover that has to be read out of an archive.
 *
 * Ignore empty segments, take the last two numbers, and let the caller skip what
 * still does not parse instead of dying on it.
 */
function parseArchiveRange(string $entry): ?array {
    $dt = str_replace('.zip', '', $entry);
    $dt = str_replace('f.n.', 'f.n-', $dt);
    $dt = str_replace('f.fb2.', 'f.n-', $dt);
    $parts = array_values(array_filter(explode('-', $dt), static function ($p) {
        return $p !== '';
    }));
    $numbers = array_values(array_filter($parts, 'ctype_digit'));
    if (count($numbers) < 2) {
        return null;
    }
    $start = (int)$numbers[count($numbers) - 2];
    $end   = (int)$numbers[count($numbers) - 1];
    if ($end < $start) {
        return null;
    }
    return [$start, $end];
}

/**
 * The smallest set of archives covering every id that any of them covers.
 * $next is the lowest id not covered yet; ranges are inclusive at both ends, so an
 * archive of a single book (start == end) counts like any other.
 */
function findMinimalCoverage(array $files ) : array {
    if (!$files) {
        return [];
    }
    usort($files, [BooksFile::class, 'compare']);
    $result = [];
    $next = $files[0]->startId;
    $target = max(array_map(static fn($f) => $f->endId, $files));
    $best = null;
    $i = 0;
    $n = count($files);

    while ($next <= $target) {
        while ($i < $n && $files[$i]->startId <= $next) {
            if ($best === null || $files[$i]->endId > $best->endId) {
                $best = $files[$i];
            }
            $i++;
        }
        if ($best === null || $best->endId < $next) {
            // A hole in the collection: go on from the next archive there is.
            if ($i >= $n) {
                break;
            }
            fwrite(STDERR, "Got a gap at " . $next . ", next archive starts at " . $files[$i]->startId . PHP_EOL);
            $next = $files[$i]->startId;
            continue;
        }
        $result[] = $best;
        $next = $best->endId + 1;
    }
    return $result;
}

/**
 * Adds every archive in $dir that declares an id range. Paths are stored in full,
 * since the same file name may in principle appear in more than one directory.
 * Archives outside the library's id range are left to the library they belong to.
 */
function scanArchiveDir(Library $library, string $dir, array &$fb2, array &$usr): void {
    $local = $dir !== LIBRARY_PATH;
    $handle = @opendir($dir);
    if ($handle === false) {
        fwrite(STDERR, "Cannot open $dir, skipping it" . PHP_EOL);
        return;
    }
    while (false !== ($entry = readdir($handle))) {
        if (strpos($entry, "-") === false || substr($entry, -4) !== ".zip") {
            continue;
        }
        if (!$local && strpos($entry, "d.fb2-009") !== false) {
            continue;
        }
        $range = parseArchiveRange($entry);
        if ($range === null) {
            fwrite(STDERR, "Skipping $dir$entry: cannot read an id range from the name" . PHP_EOL);
            continue;
        }
        [$startId, $endId] = $range;
        if (!$library->containsId($startId) || !$library->containsId($endId)) {
            $GLOBALS['outOfRange'][$dir . $entry] = true;
            continue;
        }
        $GLOBALS['inRange'][$dir . $entry] = true;
        if (strpos($entry, "fb2") !== false) {
            $fb2[] = new BooksFile($startId, $endId, $dir . $entry, $local);
        } else {
            $usr[] = new BooksFile($startId, $endId, $dir . $entry, $local);
        }
    }
    closedir($handle);
}

$bookfilesfb2 = [];
$bookfilesusr = [];
$filteredFb2 = [];
$filteredUsr = [];
$inRange = [];
$outOfRange = [];
foreach (library_all($dbh) as $library) {
    $fb2 = [];
    $usr = [];
    foreach ($library->archiveDirs() as $dir) {
        scanArchiveDir($library, $dir, $fb2, $usr);
    }
    array_push($bookfilesfb2, ...$fb2);
    array_push($bookfilesusr, ...$usr);
    array_push($filteredFb2, ...($library->archivesOverlap() ? findMinimalCoverage($fb2) : $fb2));
    array_push($filteredUsr, ...($library->archivesOverlap() ? findMinimalCoverage($usr) : $usr));
}
foreach (array_diff_key($outOfRange, $inRange) as $path => $_) {
    fwrite(STDERR, "Skipping $path: its ids belong to no library that uses this directory" . PHP_EOL);
}
fwrite(STDERR, "Total fb2 files :" . count($bookfilesfb2). " filtered:".count($filteredFb2).PHP_EOL);
fwrite(STDERR,"Total usr files:" .count ($bookfilesusr)." filtered".count($filteredUsr).PHP_EOL);

// Daily archives the minimal coverage no longer needs are superseded by the main
// collection: delete them, and list their names in a clearlist. Their etags stay,
// so update_daily.sh does not download them again while the mirror still offers
// them; it drops the etags once the clearlist is 90 days old.
$used = [];
foreach (array_merge($filteredFb2, $filteredUsr) as $bookFile) {
    $used[$bookFile->path] = true;
}
$filehandle = null;
foreach (array_merge($bookfilesfb2, $bookfilesusr) as $bookFile) {
    if (isset($used[$bookFile->path]) || strpos($bookFile->path, DAILY_LIBRARY_PATH) !== 0) {
        continue;
    }
    if ($filehandle === null) {
        fwrite(STDERR, "superseded daily archives to remove" . PHP_EOL);
        $filehandle = fopen(CLEARLIST_PATH . 'update_daily_clearlist' . date('YmdHis') . '.txt', "w");
    }
    fwrite(STDERR, $bookFile->path . PHP_EOL);
    if ($filehandle !== false) {
        fwrite($filehandle, basename($bookFile->path) . PHP_EOL);
    }
    unlink($bookFile->path);
}
if ($filehandle) fclose($filehandle);
//update DB

$stmt = $dbh->prepare("TRUNCATE book_zip;");
$stmt->execute();

$dbh->beginTransaction();

$indexFb2 = [];
$indexUsr = [];

foreach($filteredFb2 as $bookFile ) {
    $stmt = $dbh->prepare("INSERT INTO book_zip (filename, start_id, end_id, usr) VALUES (:fn, :start, :end, :usr)");
    $filepath = $bookFile->path;
    $stmt->bindParam(":fn",$filepath);
    $stmt->bindParam(":start", $bookFile->startId);
	$stmt->bindParam(":end", $bookFile->endId);
	$stmt->bindValue(":usr", 0);
	$stmt->execute();
	$indexFb2[] = [(int)$bookFile->startId, (int)$bookFile->endId, $filepath];
}


foreach($filteredUsr as $bookFile ) {
    $stmt = $dbh->prepare("INSERT INTO book_zip (filename, start_id, end_id, usr) VALUES (:fn, :start, :end, :usr)");
    $filepath = $bookFile->path;
    $stmt->bindParam(":fn",$filepath);
    $stmt->bindParam(":start", $bookFile->startId);
	$stmt->bindParam(":end", $bookFile->endId);
	$stmt->bindValue(":usr", 1);
	$stmt->execute();
	$indexUsr[] = [(int)$bookFile->startId, (int)$bookFile->endId, $filepath];
}

$dbh->commit();

// The runtime reads the mapping from this file rather than from book_zip; the
// table stays as the fallback for an installation that has not rescanned yet.
if (zip_index_write($indexFb2, $indexUsr)) {
    fwrite(STDERR, 'zip index written: ' . (count($indexFb2) + count($indexUsr)) . ' archives' . PHP_EOL);
}