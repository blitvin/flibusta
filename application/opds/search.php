<?php
// Accept both the direct search link (?q=..&by=author) and the OpenSearch
// descriptor's template (?searchTerm=..&searchType=books|authors).
$q = trim((string)($_GET['q'] ?? $_GET['searchTerm'] ?? ''));
$by = (string)($_GET['by'] ?? $_GET['searchType'] ?? 'books');
switch ($by) {
	case 'author':
	case 'authors':
		include('search_author.php');
		break;

	default:
		include('search_book.php');
}
?>
