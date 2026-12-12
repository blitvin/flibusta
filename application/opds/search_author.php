<?php
header('Content-Type: application/atom+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="utf-8"?>';
echo <<< _XML
 <feed xmlns="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/terms/" xmlns:os="http://a9.com/-/spec/opensearch/1.1/" xmlns:opds="http://opds-spec.org/2010/catalog"> <id>tag:flibusta-at-home,2024:search:authors</id>
 <title>Поиск по авторам</title>
 <updated>$opds_updated</updated>
 <icon>$webroot/favicon.ico</icon>
 <link href="$webroot/opds-opensearch.xml.php" rel="search" type="application/opensearchdescription+xml" />
 <link href="$webroot/opds/search?by=author&amp;q={searchTerms}" rel="search" type="application/atom+xml" />
 <link href="$webroot/opds" rel="start" type="application/atom+xml;profile=opds-catalog" />

_XML;

if ($q === '') {
	echo "</feed>";
	return;
}
require_once(__DIR__ . '/search_author_entries.php');
opds_author_entries($dbh, $q, $webroot, $opds_updated);
?>
</feed>
