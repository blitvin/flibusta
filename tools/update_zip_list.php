<?php
error_reporting(E_ALL);
include('/application/dbinit.php');
include_once('/application/zipindex.php');

require_once('/application/paths.php');
// Archives are looked for in three places: the Flibusta collection (read-only),
// the locally added one-book zips, and the daily archives. Only daily archives
// are ever deleted here - once the main collection covers their range.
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

function findMinimalCoverage(array $files ) : ?array {
    if (!$files) {
        return [];
    }
    usort($files, [BooksFile::class, 'compare']);
    $result = [];
    $currentEnd = $files[0]->startId;
    $i = 0;
    $n = count($files);

    $targetB = 0;
    for($j=0; $j <$n ; $j++) {
        if ($targetB < $files[$j]->endId)
            $targetB = $files[$j]->endId;
    }

    while($currentEnd < $targetB) {
        $bestFile = null;
        $maxReach = $currentEnd;
        while ($i < $n && $files[$i]->startId <= $currentEnd) {
            if ($files[$i]->endId > $maxReach){
                $maxReach = $files[$i]->endId;
                $bestFile = $files[$i];
            }
            $i++;
        }

        if ($bestFile == null) {
            // A hole in the collection: no archive starts at or before the current
            // position. Jump to the next archive there is. Reading $files[$i] before
            // the bounds check used to raise an Error here once the list ran out,
            // which aborted the whole rescan.
            if ($i >= $n) {
                fwrite(STDERR, "Got a gap current_end = " . $currentEnd . ", no archives left" . PHP_EOL);
                break;
            }
            fwrite(STDERR, "Got a gap current_end = " .$currentEnd." next elem start at ".$files[$i]->startId.PHP_EOL);
            $bestFile = $files[$i];
            $maxReach = $files[$i]->endId;
        }
        $result[] = $bestFile;
        $currentEnd =$maxReach +1;

        if ($currentEnd > $targetB){
            break;
        }
    }
    return $result;
}

/**
 * Adds every archive in $dir that declares an id range. Paths are stored in full,
 * since the same file name may in principle appear in more than one directory.
 */
function scanArchiveDir(string $dir, bool $local, array &$fb2, array &$usr): void {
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
scanArchiveDir(LIBRARY_PATH, false, $bookfilesfb2, $bookfilesusr);
scanArchiveDir(LOCAL_LIBRARY_PATH, true, $bookfilesfb2, $bookfilesusr);
scanArchiveDir(DAILY_LIBRARY_PATH, true, $bookfilesfb2, $bookfilesusr);

$filteredFb2 = findMinimalCoverage($bookfilesfb2);
$filteredUsr = findMinimalCoverage($bookfilesusr);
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