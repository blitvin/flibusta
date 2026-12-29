<?php
// libraries module - rendering. Actions are handled in module.conf.
global $url;
global $webroot;

const LIBRARY_BOOKS_PAGE = 50;

function library_date(?string $ts): string {
	return $ts === null ? 'нет данных' : h(date('Y-m-d H:i', (int)strtotime($ts)));
}

function library_number(int $n): string {
	return number_format($n, 0, '', ' ');
}

/** Delete button of one book; the confirmation text comes from a data attribute. */
function library_delete_form(Library $library, int $bookid, string $title): string {
	global $webroot;
	return "<form method='POST' action='$webroot/libraries/deletebook' class='d-inline library-delete' data-title='" . h($title) . "'>"
		. "<input type='hidden' name='csrf_token' value='" . h(get_csrf_token()) . "'>"
		. "<input type='hidden' name='library' value='{$library->id}'>"
		. "<input type='hidden' name='bookid' value='$bookid'>"
		. "<button class='btn btn-outline-danger btn-sm' type='submit'>Удалить</button></form>";
}

function library_card(string $title, string $body): void {
	echo "<div class='card mb-3'><h4 class='rounded-top p-1 card-title-bar'>$title</h4><div class='card-body'>$body</div></div>";
}

function libraries_list(PDO $dbh): void {
	global $webroot;
	$rows = '';
	foreach (library_all($dbh) as $l) {
		$rows .= "<tr><td><a href='$webroot/libraries/view/{$l->id}'>" . h($l->name) . "</a></td>"
			. "<td>" . h($l::typeLabel()) . "</td>"
			. "<td><code>" . h($l->path()) . "</code></td>"
			. "<td>{$l->startId} – {$l->endId}</td>"
			. "<td>" . library_number($l->bookCount()) . "</td>"
			. "<td>" . library_date($l->lastUpdate()) . "</td></tr>";
	}
	library_card('Библиотеки', "<div class='table-responsive'><table class='table mb-0'><thead><tr><th>Название</th><th>Тип</th>"
		. "<th>Каталог</th><th>Номера книг</th><th>Книг</th><th>Обновлена</th></tr></thead><tbody>$rows</tbody></table></div>");
}

function library_stats_card(Library $l): void {
	$s = $l->stats();
	$formats = [];
	foreach ($s['formats'] as $ft => $cnt) {
		$formats[] = h($ft) . ': ' . library_number($cnt);
	}
	// Ids are handed out upwards and never reused, so the highest one tells how
	// much of the range is gone.
	$used = $s['maxId'] === null ? 0 : $s['maxId'] - $l->startId + 1;
	$size = $l->endId - $l->startId + 1;
	$rows = [
		'Тип' => h($l::typeLabel()),
		'Каталог' => '<code>' . h($l->path()) . '</code>',
		'Книг' => library_number($s['books']),
		'Форматы' => $formats ? implode(', ', $formats) : 'нет книг',
		'Размер архивов' => h(diskcache_human($s['bytes'])),
		'Номера книг' => "{$l->startId} – {$l->endId}, использовано " . round($used * 100 / $size, 1) . '%',
		'Последнее обновление' => library_date($l->lastUpdate()),
		'Скачивание отсутствующих книг' => $l->supports(Library::OP_FETCH) ? 'включено'
			: ($l->type === 'flibusta' ? 'выключено' : 'не поддерживается'),
	];
	$html = '';
	foreach ($rows as $label => $value) {
		$html .= "<tr><td>$label:</td><td>$value</td></tr>";
	}
	library_card(h($l->name), "<table class='table mb-0'><tbody>$html</tbody></table>");
}

function library_operations_card(Library $l): void {
	global $webroot;
	$html = '';
	if ($l->type === 'flibusta') {
		$html .= "<a class='btn btn-primary m-1' href='$webroot/service/'>Сервис</a>"
			. "<p class='mb-0 mt-2'>Обновление базы, сканирование архивов и ежедневные обновления запускаются на странице «Сервис».</p>";
	}
	if ($l->supports(Library::OP_ADD)) {
		$html .= "<a class='btn btn-primary m-1' href='$webroot/addbook/'>Добавить книгу</a>";
	}
	if ($l->supports(Library::OP_DEDUP)) {
		$html .= "<form method='POST' action='$webroot/libraries/dedup' class='d-inline'>"
			. "<input type='hidden' name='csrf_token' value='" . h(get_csrf_token()) . "'>"
			. "<input type='hidden' name='library' value='{$l->id}'>"
			. "<button class='btn btn-warning m-1' type='submit'>Пересчитать дубликаты</button></form>"
			. "<p class='mb-0 mt-2'>Книга, файл которой полностью совпадает с книгой Флибусты, удаляется, если копия Флибусты есть в архивах; "
			. "избранное и позиции чтения переносятся на неё. Книги с тем же названием и автором только показываются ниже. "
			. "Пересчёт выполняется и сам: при обновлении базы и сканировании ZIP.</p>";
	}
	if ($html !== '') {
		library_card('Операции', $html);
	}
}

function library_duplicates_card(PDO $dbh, Library $l): void {
	global $webroot;
	$st = $dbh->prepare("SELECT d.bookid, d.dump_bookid, d.kind, l.title, trim(l.filetype) AS ext,
			b.title AS dump_title, trim(b.filetype) AS dump_ext
		FROM library_duplicates d JOIN local_books l USING(bookid) LEFT JOIN libbook b ON b.bookid = d.dump_bookid
		WHERE d.bookid BETWEEN ? AND ? ORDER BY l.title, d.bookid");
	$st->execute([$l->startId, $l->endId]);
	$rows = '';
	foreach ($st->fetchAll(PDO::FETCH_OBJ) as $r) {
		$rows .= "<tr><td><a href='$webroot/book/view/{$r->bookid}'>" . h($r->title) . "</a> (" . h($r->ext) . ")</td>"
			. "<td><a href='$webroot/book/view/{$r->dump_bookid}'>" . h($r->dump_title ?? 'id ' . $r->dump_bookid) . "</a> (" . h((string)$r->dump_ext) . ")</td>"
			. "<td>" . ($r->kind === 'md5' ? 'тот же файл, но у Флибусты он сейчас недоступен' : 'название и автор') . "</td>"
			. "<td>" . library_delete_form($l, (int)$r->bookid, $r->title) . "</td></tr>";
	}
	if ($rows !== '') {
		library_card('Возможные дубликаты', "<div class='table-responsive'><table class='table mb-0'><thead><tr><th>Книга библиотеки</th>"
			. "<th>Книга Флибусты</th><th>Совпадает</th><th></th></tr></thead><tbody>$rows</tbody></table></div>");
	}
}

function library_books_card(PDO $dbh, Library $l): void {
	global $webroot;
	$q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
	$page = max(0, (int)($_GET['page'] ?? 0));
	$where = "b.bookid BETWEEN ? AND ?";
	$args = [$l->startId, $l->endId];
	if ($q !== '') {
		$where .= " AND b.title ILIKE ?";
		$args[] = '%' . addcslashes($q, '\\%_') . '%';
	}
	$st = $dbh->prepare("SELECT COUNT(*) FROM libbook b WHERE $where");
	$st->execute($args);
	$total = (int)$st->fetchColumn();
	$pages = max(1, (int)ceil($total / LIBRARY_BOOKS_PAGE));
	$page = min($page, $pages - 1);

	$st = $dbh->prepare("SELECT b.bookid, b.title, trim(b.filetype) AS ext, b.filesize, b.\"time\",
			(SELECT string_agg(trim(concat_ws(' ', an.lastname, an.firstname, nullif(an.nickname, ''))), ', ' ORDER BY a.pos)
			 FROM libavtor a JOIN libavtorname an USING(avtorid) WHERE a.bookid = b.bookid) AS authors
		FROM libbook b WHERE $where ORDER BY b.bookid DESC LIMIT " . LIBRARY_BOOKS_PAGE . " OFFSET " . $page * LIBRARY_BOOKS_PAGE);
	$st->execute($args);
	$rows = '';
	foreach ($st->fetchAll(PDO::FETCH_OBJ) as $b) {
		$rows .= "<tr><td>{$b->bookid}</td><td><a href='$webroot/book/view/{$b->bookid}'>" . h($b->title) . "</a></td>"
			. "<td>" . h((string)$b->authors) . "</td><td>" . h($b->ext) . "</td><td>" . h(diskcache_human((int)$b->filesize)) . "</td>"
			. "<td>" . library_date($b->time) . "</td><td>" . library_delete_form($l, (int)$b->bookid, $b->title) . "</td></tr>";
	}

	$html = "<form method='GET' class='d-flex gap-2 mb-3'><input type='search' name='q' class='form-control' style='max-width:30rem' "
		. "placeholder='Название книги' value='" . h($q) . "'><button class='btn btn-outline-secondary' type='submit'>Найти</button></form>";
	if ($rows === '') {
		$html .= $q === '' ? 'В библиотеке пока нет книг.' : 'Ничего не найдено.';
	} else {
		$html .= "<div class='table-responsive'><table class='table'><thead><tr><th>Номер</th><th>Название</th><th>Авторы</th>"
			. "<th>Формат</th><th>Размер</th><th>Добавлена</th><th></th></tr></thead><tbody>$rows</tbody></table></div>";
	}
	if ($pages > 1) {
		$link = static fn(int $p, string $label, bool $on) => "<li class='page-item" . ($on ? '' : ' disabled') . "'><a class='page-link' href='?"
			. h(http_build_query(['q' => $q, 'page' => $p])) . "'>$label</a></li>";
		$html .= "<ul class='pagination pagination-sm mb-0'>" . $link($page - 1, '←', $page > 0)
			. "<li class='page-item disabled'><span class='page-link'>" . ($page + 1) . " / $pages</span></li>"
			. $link($page + 1, '→', $page < $pages - 1) . "</ul>";
	}
	library_card('Книги (' . library_number($total) . ')', $html);
}

$messages = [
	'deleted'  => ['success', 'Книга %d удалена.'],
	'filekept' => ['warning', 'Книга %d удалена из каталога, но её архив не удалось стереть с диска. Подробности в логе сервера.'],
	'refused'  => ['danger', 'Библиотека не может выполнить эту операцию: книги %d в ней нет или операция не поддерживается.'],
	'failed'   => ['danger', 'Не удалось удалить книгу %d, подробности в логе сервера.'],
	'busy'     => ['warning', 'Сейчас выполняется другая операция, попробуйте позже.'],
];
$msg = $messages[is_string($_GET['msg'] ?? null) ? $_GET['msg'] : ''] ?? null;
if ($msg !== null) {
	echo "<div class='alert alert-{$msg[0]}'>" . sprintf($msg[1], (int)($_GET['book'] ?? 0)) . "</div>";
}

$library = $url->action === 'view' ? library_get($dbh, $url->var1) : null;
if ($library === null) {
	libraries_list($dbh);
} else {
	echo "<p><a href='$webroot/libraries/'>← Все библиотеки</a></p>";
	library_stats_card($library);
	library_operations_card($library);
	if ($library->supports(Library::OP_DEDUP)) {
		library_duplicates_card($dbh, $library);
	}
	if ($library->supports(Library::OP_DELETE)) {
		library_books_card($dbh, $library);
	}
	echo <<< __HTML
<script>
document.querySelectorAll('form.library-delete').forEach(function (f) {
	f.addEventListener('submit', function (e) {
		if (!confirm('Удалить книгу «' + f.dataset.title + '» вместе с файлом? Отменить это нельзя.')) e.preventDefault();
	});
});
</script>
__HTML;
}
