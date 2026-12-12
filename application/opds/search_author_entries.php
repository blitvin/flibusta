<?php
/**
 * Echo OPDS navigation entries for authors matching $q (full-text search over
 * author names). Order: exact last-name match on any query word first, then
 * FTS rank, then number of books (so "пушкин" puts А. С. Пушкин ahead of
 * hyphenated namesakes). Only authors with at least one live book are listed.
 *
 * $limit = null lists every match. With a limit, at most $limit authors are
 * listed and, if there are more, a final entry links to the full author search.
 *
 * Returns the number of author entries written (the "more" entry not counted).
 */
function opds_author_entries(PDO $dbh, string $q, string $webroot, string $updated, ?int $limit = null): int
{
	$sql = "SELECT an.avtorid, an.lastname, an.firstname, an.middlename, an.nickname,
		(SELECT COUNT(*) FROM libbook lb JOIN libavtor la ON lb.bookid=la.bookid
		 WHERE lb.deleted='0' AND la.avtorid=an.avtorid) cnt,
		ts_rank(at.vector, websearch_to_tsquery('russian', :q)) AS rank
		FROM libavtorname an
		JOIN libavtorname_ts at ON at.avtorid = an.avtorid
		WHERE at.vector @@ websearch_to_tsquery('russian', :q2)
		AND EXISTS (SELECT 1 FROM libavtor la JOIN libbook lb ON lb.bookid=la.bookid
		            WHERE la.avtorid=an.avtorid AND lb.deleted='0')
		ORDER BY (LOWER(an.lastname) = ANY(regexp_split_to_array(LOWER(TRIM(:q3)), '\s+'))) DESC,
		         rank DESC, cnt DESC, an.lastname, an.firstname";
	if ($limit !== null) {
		// one extra row tells whether a "more" link is needed
		$sql .= " LIMIT " . (intval($limit) + 1);
	}
	$authors = $dbh->prepare($sql);
	$authors->bindValue(":q",  $q);
	$authors->bindValue(":q2", $q);
	$authors->bindValue(":q3", $q);
	$authors->execute();

	$x = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');
	$shown = 0;
	$more = false;
	while ($a = $authors->fetch(PDO::FETCH_OBJ)) {
		if ($limit !== null && $shown >= $limit) {
			$more = true;
			break;
		}
		$aid = intval($a->avtorid);
		$name = $x(trim("$a->lastname $a->firstname $a->middlename $a->nickname"));
		echo "\n<entry>";
		echo "<updated>$updated</updated>";
		echo "<id>tag:author:$aid</id>";
		echo "<title>$name</title>";
		echo "<content type=\"text\">Автор, " . intval($a->cnt) . " книг</content>";
		echo "<link href=\"$webroot/opds/author?author_id=$aid\" type=\"application/atom+xml;profile=opds-catalog\" />";
		echo "</entry>";
		$shown++;
	}
	$authors = null;

	if ($more) {
		$qenc = $x(rawurlencode($q));
		echo "\n<entry>";
		echo "<updated>$updated</updated>";
		echo "<id>tag:flibusta-at-home,2024:search:authors:more</id>";
		echo "<title>Все найденные авторы…</title>";
		echo "<content type=\"text\">Показаны первые $shown авторов</content>";
		echo "<link href=\"$webroot/opds/search?by=author&amp;q=$qenc\" type=\"application/atom+xml;profile=opds-catalog\" />";
		echo "</entry>";
	}
	return $shown;
}
