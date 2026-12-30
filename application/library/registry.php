<?php
/**
 * Which libraries exist and which one a book belongs to.
 *
 * Libraries are rows of the `libraries` table; `type` selects the class with the
 * type's code. Flibusta and the local library are built in: one of each, created
 * by the DB migration, never created or deleted by the administrator.
 */

require_once __DIR__ . '/../paths.php';
require_once __DIR__ . '/Library.php';
require_once __DIR__ . '/FlibustaLibrary.php';
require_once __DIR__ . '/LocalLibrary.php';
require_once __DIR__ . '/InpxLibrary.php';

// Flibusta owns the ids below this. Every other library has its book range above
// it, and authors that do not exist in Flibusta get ids from here up as well (one
// id space shared by all libraries: an author is not owned by a library).
// Must match the `libraries` rows and the local_*_id_seq sequences created by
// tools/postgres_init.sql and tools/postgres_migration.sql.
if (!defined('LOCAL_ID_BASE')) { define('LOCAL_ID_BASE', 10000000); }

/** @return array<string, class-string<Library>> */
function library_types(): array
{
	return [
		'flibusta' => FlibustaLibrary::class,
		'local'    => LocalLibrary::class,
		'inpx'     => InpxLibrary::class,
	];
}

function library_from_row(PDO $dbh, object $row): ?Library
{
	$class = library_types()[$row->type] ?? null;
	if ($class === null) {
		error_log("Flibusta: library {$row->id} has unknown type '{$row->type}', ignoring it");
		return null;
	}
	return new $class($dbh, $row);
}

/** @return list<Library> in the order of their id ranges */
function library_all(PDO $dbh): array
{
	$rows = $dbh->query("SELECT * FROM libraries ORDER BY start_id")->fetchAll(PDO::FETCH_OBJ);
	return array_values(array_filter(array_map(
		static fn($row) => library_from_row($dbh, $row), $rows)));
}

function library_get(PDO $dbh, int $id): ?Library
{
	$st = $dbh->prepare("SELECT * FROM libraries WHERE id = ?");
	$st->execute([$id]);
	$row = $st->fetch(PDO::FETCH_OBJ);
	return $row ? library_from_row($dbh, $row) : null;
}

/** The built-in local library. */
function library_local(PDO $dbh): LocalLibrary
{
	$row = $dbh->query("SELECT * FROM libraries WHERE type = 'local'")->fetch(PDO::FETCH_OBJ);
	if (!$row) {
		throw new RuntimeException('the local library is missing from the libraries table');
	}
	return new LocalLibrary($dbh, $row);
}

/**
 * The library a book id belongs to, or null when the id is in no range.
 * Flibusta ids are answered without a query: they are on paths that must work
 * without touching the DB.
 */
function library_for_book(PDO $dbh, int $bookId): ?Library
{
	if ($bookId < LOCAL_ID_BASE) {
		return $bookId > 0 ? FlibustaLibrary::builtin($dbh) : null;
	}
	$st = $dbh->prepare("SELECT * FROM libraries WHERE ? BETWEEN start_id AND end_id");
	$st->execute([$bookId]);
	$row = $st->fetch(PDO::FETCH_OBJ);
	return $row ? library_from_row($dbh, $row) : null;
}
