<?php
header('Content-Type: application/atom+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="utf-8"?>';
echo <<< _XML
 <feed xmlns="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/terms/" xmlns:os="http://a9.com/-/spec/opensearch/1.1/" xmlns:opds="http://opds-spec.org/2010/catalog"> <id>tag:flibusta-at-home,2024:search</id>
 <title>Поиск: авторы и книги</title>
 <updated>$opds_updated</updated>
 <icon>$webroot/favicon.ico</icon>
 <link href="$webroot/opds-opensearch.xml.php" rel="search" type="application/opensearchdescription+xml" />
 <link href="$webroot/opds/search?q={searchTerms}" rel="search" type="application/atom+xml" />
 <link href="$webroot/opds" rel="start" type="application/atom+xml;profile=opds-catalog" />
_XML;

if ($q === '') {
	echo "</feed>";
	return;
}

// Matching authors first (navigation entries), then books whose title matches.
require_once(__DIR__ . '/search_author_entries.php');
opds_author_entries($dbh, $q, $webroot, $opds_updated, 10);

// Book titles. First full-text search over libbook_ts (Russian word forms,
// ranked by relevance, the same vectors the web search uses). When that finds
// nothing (stop words such as «а», partial words, foreign-language substrings)
// fall back to a substring match on the trigram index, newest books first.
// The inner query only picks the 100 book ids; annotations and authors are
// fetched for those rows alone, so the cost does not grow with the match count.
$has_genre = "EXISTS (SELECT 1 FROM libgenre g WHERE g.bookid = lb.bookid)";
$inner_fts = "SELECT lb.bookid, lb.title,
		ts_rank(bt.vector, websearch_to_tsquery('russian', :q)) AS rk
	FROM libbook_ts bt JOIN libbook lb ON lb.bookid = bt.bookid
	WHERE bt.vector @@ websearch_to_tsquery('russian', :q2)
	  AND lb.deleted = '0' AND $has_genre
	ORDER BY rk DESC, lb.bookid DESC LIMIT 100";
$inner_trgm = "SELECT lb.bookid, lb.title, 0 AS rk
	FROM libbook lb
	WHERE lb.title ILIKE :pattern AND lb.deleted = '0' AND $has_genre
	ORDER BY lb.bookid DESC LIMIT 100";
$outer = fn(string $inner) => "SELECT b.bookid, b.title,
		(SELECT body FROM libbannotations WHERE bookid = b.bookid LIMIT 1) AS body,
		(SELECT string_agg(concat_ws(' ', an.lastname, an.firstname, an.middlename), ', '
		                   ORDER BY an.lastname, an.firstname)
		   FROM libavtor la JOIN libavtorname an ON an.avtorid = la.avtorid
		  WHERE la.bookid = b.bookid) AS authors
	FROM ($inner) b
	ORDER BY b.rk DESC, b.bookid DESC";

$books = $dbh->prepare($outer($inner_fts));
$books->bindValue(":q", $q);
$books->bindValue(":q2", $q);
$books->execute();
$rows = $books->fetchAll(PDO::FETCH_OBJ);
if (!$rows) {
	$books = $dbh->prepare($outer($inner_trgm));
	$books->bindValue(":pattern", '%' . addcslashes($q, '%_\\') . '%');
	$books->execute();
	$rows = $books->fetchAll(PDO::FETCH_OBJ);
}
$books = null;

$x = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');

foreach ($rows as $b) {
	echo " <entry> <updated>$opds_updated</updated>";
	echo " <id>tag:book:" . intval($b->bookid) . "</id>";
	echo " <title>" . $x($b->title) . "</title>";
	if (($b->authors ?? '') !== '') {
		echo "<author> <name>" . $x($b->authors) . "</name></author>";
	}
	echo " <content type='text/html'>" . $x($b->body ?? '') . "</content>";

	$bidx = intval($b->bookid);
	echo "<link rel='http://opds-spec.org/image/thumbnail' href='$webroot/extract_cover.php?id=$bidx' type='image/jpeg'/>";
	echo "<link rel='http://opds-spec.org/image' href='$webroot/extract_cover.php?id=$bidx' type='image/jpeg'/>";
	echo " <link href='$webroot/fb2.php?id=$bidx' rel='http://opds-spec.org/acquisition/open-access' type='application/fb2+zip' />";

	echo "</entry>\n";
}
?>
</feed>