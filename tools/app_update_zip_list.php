<?php
error_reporting(E_ALL);
include('/application/dbinit.php');
require_once '/application/paths.php';

if ($handle = opendir(LIBRARY_PATH)) {
	$stmt = $dbh->prepare("TRUNCATE book_zip;");
	$stmt->execute();

	$dbh->beginTransaction();

	while (false !== ($entry = readdir($handle))) {   
		if (strpos($entry, "-") !== false && strpos($entry, ".zip") !== false && substr($entry, -9) !== ".zip.part") {
        		$dt = str_replace(".zip", "", $entry);
		        $dt = str_replace("f.n.", "f.n-", $dt);
        		$dt = str_replace("f.fb2.", "f.n-", $dt);
			echo "[$dt]";
		        $fn = explode("-", $dt);
			$u = 1;
			if (strpos($entry, "fb2") !== false) {
				$u = 0;
			}
			if (strpos($entry, "d.fb2-009") !== false) {
			} else {
				$stmt = $dbh->prepare("INSERT INTO book_zip (filename, start_id, end_id, usr) VALUES (:fn, :start, :end, :usr)");
				$stmt->bindParam(":fn", $entry);
				$stmt->bindParam(":start", $fn[1]);
				$stmt->bindParam(":end", $fn[2]);
				$stmt->bindParam(":usr", $u);
				$stmt->execute();
			}
		}
		echo "\n";
	}
	$dbh->commit();
	$stmt = $dbh->prepare("update libbook b set deleted='1' where not exists (select 1 from book_zip z where b.bookid between start_id and end_id);");
	$stmt->execute();
	echo "Найдено ".$stmt->rowCount() . " книг не в файлах, они помечены как удаленные\n";
	closedir($handle);
	file_put_contents(TIMESTAPS_PATH . 'app_reindex',date('Y-m-d H:i:s'));
}
