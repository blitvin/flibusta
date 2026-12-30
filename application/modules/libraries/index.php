<?php
// libraries module - rendering. Actions are handled in module.conf.
global $url;
global $webroot;

const LIBRARY_BOOKS_PAGE = 50;
const LIBRARY_DUPLICATES_SHOWN = 100;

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
			b.title AS dump_title, trim(b.filetype) AS dump_ext, COUNT(*) OVER () AS total
		FROM library_duplicates d JOIN libbook l USING(bookid) LEFT JOIN libbook b ON b.bookid = d.dump_bookid
		WHERE d.bookid BETWEEN ? AND ? ORDER BY l.title, d.bookid LIMIT " . LIBRARY_DUPLICATES_SHOWN);
	$st->execute([$l->startId, $l->endId]);
	$kinds = ['md5' => 'тот же файл, но у Флибусты он сейчас недоступен', 'title+author' => 'название и автор',
		'size+title' => 'размер, название и автор; файлы не сравнивались', 'differs' => 'размер, название и автор, но файлы разные'];
	$total = 0;
	$rows = '';
	foreach ($st->fetchAll(PDO::FETCH_OBJ) as $r) {
		$total = (int)$r->total;
		$rows .= "<tr><td><a href='$webroot/book/view/{$r->bookid}'>" . h($r->title) . "</a> (" . h($r->ext) . ")</td>"
			. "<td><a href='$webroot/book/view/{$r->dump_bookid}'>" . h($r->dump_title ?? 'id ' . $r->dump_bookid) . "</a> (" . h((string)$r->dump_ext) . ")</td>"
			. "<td>" . h($kinds[$r->kind] ?? $r->kind) . "</td>"
			. "<td>" . ($l->supports(Library::OP_DELETE) ? library_delete_form($l, (int)$r->bookid, $r->title) : '') . "</td></tr>";
	}
	if ($rows !== '') {
		library_card('Возможные дубликаты (' . library_number($total) . ')', ($total > LIBRARY_DUPLICATES_SHOWN
			? '<p>Показаны первые ' . LIBRARY_DUPLICATES_SHOWN . '.</p>' : '') . "<div class='table-responsive'><table class='table mb-0'><thead><tr><th>Книга библиотеки</th>"
			. "<th>Книга Флибусты</th><th>Совпадает</th><th></th></tr></thead><tbody>$rows</tbody></table></div>");
	}
}

function library_books_card(PDO $dbh, Library $l): void {
	global $webroot;
	$q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
	$page = max(0, (int)($_GET['page'] ?? 0));
	$where = "b.bookid BETWEEN ? AND ? AND b.deleted = '0'";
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
			. "<td>" . library_date($b->time) . "</td><td>" . ($l->supports(Library::OP_DELETE) ? library_delete_form($l, (int)$b->bookid, $b->title) : '') . "</td></tr>";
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

/** Hidden fields every POST form of a library needs. */
function library_form_fields(?Library $l): string {
	return "<input type='hidden' name='csrf_token' value='" . h(get_csrf_token()) . "'>"
		. ($l === null ? '' : "<input type='hidden' name='library' value='{$l->id}'>");
}

/** Where the archives and the INPX come from. $s: the choices to start with. */
function library_sources_fields(array $s, bool $onTheFly, bool $again, bool $editions): string {
	$archives = $s['archives']['source'] ?? 'dir';
	$inpx = $s['inpx']['source'] ?? 'dir';
	$radio = static fn(string $name, string $value, string $label, bool $on) =>
		"<div class='form-check'><input class='form-check-input' type='radio' name='$name' id='{$name}_$value' value='$value'" . ($on ? ' checked' : '')
		. "><label class='form-check-label' for='{$name}_$value'>$label</label></div>";
	$torrent = static fn(string $prefix, bool $have) => "<div class='ms-4 mb-2 library-when' data-field='$prefix' data-value='torrent'>"
		. ($have ? "<div class='form-text'>Если ничего не указать, будет использован прежний торрент.</div>" : '')
		. "<input type='text' name='{$prefix}_magnet' class='form-control mb-1' placeholder='magnet:?xt=urn:btih:...' aria-label='Magnet-ссылка'>"
		. "<input type='file' name='{$prefix}_torrent' class='form-control' accept='.torrent,application/x-bittorrent' aria-label='Torrent-файл'></div>";
	return "<fieldset class='mb-3'><legend class='fs-6 fw-bold'>Архивы с книгами</legend>"
		. $radio('archives', 'dir', 'лежат в каталоге библиотеки', $archives === 'dir')
		. $radio('archives', 'torrent', 'из торрента', $archives === 'torrent')
		. $torrent('archives', !empty($s['archives']['torrent'])) . "</fieldset>"
		. "<fieldset class='mb-3'><legend class='fs-6 fw-bold'>Файл INPX</legend>"
		. $radio('inpx', 'dir', 'лежит в каталоге библиотеки', $inpx === 'dir')
		. $radio('inpx', 'upload', 'загрузить с этого компьютера', $inpx === 'upload')
		. "<div class='ms-4 mb-2 library-when' data-field='inpx' data-value='upload'><input type='file' name='inpx_file' class='form-control' accept='.inpx' aria-label='Файл INPX'></div>"
		. "<div class='library-when' data-field='archives' data-value='torrent'>" . $radio('inpx', 'same', 'в том же торренте, что и архивы', $inpx === 'same') . "</div>"
		. $radio('inpx', 'torrent', 'в отдельном торренте', $inpx === 'torrent')
		. $torrent('inpx', $inpx === 'torrent' && !empty($s['inpx']['torrent'])) . "</fieldset>"
		. "<fieldset class='mb-3 library-when' data-field='archives' data-value='torrent'><legend class='fs-6 fw-bold'>Хранение</legend>"
		. $radio('mode', 'store', 'скачать архивы целиком (книги можно читать, не дожидаясь конца загрузки)', !$onTheFly)
		. $radio('mode', 'fly', 'не скачивать архивы, получать каждую книгу из торрента, когда её открывают', $onTheFly)
		. ($again ? "<div class='form-check mt-2'><input class='form-check-input' type='checkbox' name='verify' id='verify'>"
			. "<label class='form-check-label' for='verify'>Проверить контрольные суммы уже скачанных архивов (долго: читаются все файлы)</label></div>" : '')
		. "</fieldset>"
		. "<fieldset class='mb-3'><legend class='fs-6 fw-bold'>Дубликаты</legend>"
		. "<div class='form-check'><input class='form-check-input' type='checkbox' name='editions' id='editions' aria-describedby='editions_help'" . ($editions ? ' checked' : '') . ">"
		. "<label class='form-check-label' for='editions'>Считать дубликатами книги с тем же названием и автором, но другого размера или формата</label></div>"
		. "<div class='form-text' id='editions_help'>Если такая книга есть в архивах другой библиотеки, она не импортируется"
		. ($again ? ', а импортированная раньше скрывается, кроме книг, которые есть в избранном или которые кто-то читает. Снимите отметку и повторите импорт, чтобы вернуть скрытые' : '')
		. ". Без отметки пропускаются только книги, у которых совпадают ещё и формат с размером. Разные тома и переводы на другие языки дубликатами не считаются.</div></fieldset>";
}

function library_create_card(PDO $dbh): void {
	global $webroot;
	$old = static fn(string $n, string $default = ''): string => h(is_string($_POST[$n] ?? null) ? $_POST[$n] : $default);
	$options = '';
	foreach (InpxLibrary::freeDirectories($dbh) as $d) {
		$options .= '<option' . (($_POST['dir'] ?? null) === $d ? ' selected' : '') . '>' . h($d) . '</option>';
	}
	$range = (int)(getenv('FLIBUSTA_LIBRARY_RANGE') ?: InpxLibrary::DEFAULT_RANGE);
	library_card('Новая библиотека INPX', "<details" . (isset($_POST['name']) ? ' open' : '') . "><summary>Добавить библиотеку: zip-архивы с описанием в файле INPX</summary>"
		. "<form method='POST' action='$webroot/libraries/create' enctype='multipart/form-data' class='mt-3 library-sources' style='max-width:45rem'>"
		. library_form_fields(null)
		. "<div class='mb-3'><label class='form-label' for='name'>Название</label><input class='form-control' id='name' name='name' maxlength='100' required value='" . $old('name') . "'></div>"
		. "<div class='mb-3'><label class='form-label' for='newdir'>Каталог в " . h(LIBRARIES_PATH) . "</label>"
		. ($options === '' ? '' : "<select class='form-select mb-1' name='dir' aria-label='Существующий каталог'><option value=''>— новый каталог —</option>$options</select>")
		. "<input class='form-control' id='newdir' name='newdir' maxlength='60' placeholder='имя нового каталога' value='" . $old('newdir') . "'></div>"
		. "<div class='mb-3'><label class='form-label' for='range'>Сколько номеров книг отвести</label>"
		. "<input class='form-control' type='number' id='range' name='range' min='1000' max='100000000' required value='" . $old('range', (string)$range) . "'>"
		. "<div class='form-text'>Изменить потом нельзя. Возьмите с запасом на пополнения.</div></div>"
		. library_sources_fields([], false, false, isset($_POST['editions']))
		. "<button class='btn btn-primary' type='submit'>Создать и посмотреть, что будет импортировано</button></form></details>");
}

function library_import_card(InpxLibrary $l): void {
	global $webroot;
	$settings = $l->settings();
	$sources = $settings['sources'] ?? [];
	// A form sent with a mistake is shown again as it was; otherwise the last import decides.
	$editions = isset($_POST['archives']) ? isset($_POST['editions']) : !empty($settings['editions']);
	library_card($sources ? 'Повторный импорт' : 'Импорт', "<details" . ($sources && !isset($_POST['archives']) ? '' : ' open') . "><summary>"
		. ($sources ? 'Обновить библиотеку из новой версии INPX или торрента, сменить способ хранения или отношение к дубликатам' : 'Указать источники') . "</summary>"
		. ($sources ? "<p class='mt-2 mb-0'>Уже импортированные книги сохраняют номера, избранное и позиции чтения. Архивы с тем же именем и размером не скачиваются заново.</p>" : '')
		. "<form method='POST' action='$webroot/libraries/analyse' enctype='multipart/form-data' class='mt-3 library-sources' style='max-width:45rem'>"
		. library_form_fields($l) . library_sources_fields($sources, $l->onTheFly, (bool)$sources, $editions)
		. "<button class='btn btn-primary' type='submit'>Анализ</button></form></details>");
}

function library_plan_card(InpxLibrary $l): bool {
	global $webroot;
	if (!is_file($l->workDir() . 'plan.json')) {
		return false;
	}
	try {
		$plan = $l->readJson('plan.json');
	} catch (RuntimeException) {
		return false;
	}
	$labels = ['stored' => 'уже есть на диске', 'known' => 'известны по прошлому импорту, не скачаны', 'new' => 'новые',
		'changed' => 'изменились', 'foreign' => 'отличаются от торрента, но положены не библиотекой и останутся как есть'];
	$html = '<p>Архивов в источнике: <b>' . library_number(count($plan['list'])) . '</b></p><ul>';
	foreach ($labels as $k => $label) {
		if (!empty($plan['counts'][$k])) {
			$html .= '<li>' . $label . ': ' . library_number($plan['counts'][$k]) . '</li>';
		}
	}
	$html .= '</ul>';
	if ($plan['archives']['source'] === 'torrent') {
		$free = (int)@disk_free_space($l->path());
		$html .= $plan['on_the_fly'] ? '<p>Архивы не скачиваются: книги будут загружаться из торрента по одной.</p>'
			: '<p>Скачать предстоит не больше <b>' . h(diskcache_human((int)$plan['download_bytes'])) . '</b>, свободно '
				. h(diskcache_human($free)) . '. Архивы, все книги которых уже есть в других библиотеках, не скачиваются.</p>'
				. ($free < $plan['download_bytes'] ? "<div class='alert alert-warning'>Места может не хватить.</div>" : '');
	}
	$html .= '<p>Книги с тем же названием и автором, но другого размера или формата: <b>'
		. (!empty($plan['editions']) ? 'считаются дубликатами' : 'импортируются') . '</b>.</p>';
	$options = '';
	foreach ($plan['inpx_files'] as $f) {
		$options .= "<option value='" . h($f) . "'>" . h($f === 'upload.inpx' ? 'загруженный файл' : $f) . "</option>";
	}
	$html .= "<form method='POST' action='$webroot/libraries/import' class='d-inline'>" . library_form_fields($l)
		. "<label class='form-label' for='inpx_name'>INPX</label><select class='form-select mb-3' style='max-width:45rem' id='inpx_name' name='inpx_name'>$options</select>"
		. "<button class='btn btn-primary' type='submit'>Импортировать</button></form> "
		. "<form method='POST' action='$webroot/libraries/cancel' class='d-inline'>" . library_form_fields($l)
		. "<button class='btn btn-outline-secondary' type='submit'>Отменить</button></form>";
	library_card('План импорта', $html);
	return true;
}

function library_archives_card(InpxLibrary $l): void {
	global $webroot;
	$a = $l->archiveStats();
	if ($a['archives'] === 0) {
		return;
	}
	$running = $l->downloadRunning();
	$s = $l->downloadStatus();
	$html = '<p>На диске архивов: <b>' . library_number($a['stored']) . '</b> из ' . library_number($a['archives']) . '. '
		. ($l->onTheFly ? 'Книги из остальных скачиваются из торрента, когда их открывают.' : '') . '</p>';
	if ($running && $s !== null && isset($s['bytes'])) {
		$pct = $s['bytes'] > 0 ? (int)floor($s['bytes_done'] * 100 / $s['bytes']) : 0;
		$html .= "<div class='progress mb-2' role='progressbar' aria-label='Загрузка архивов' aria-valuenow='$pct' aria-valuemin='0' aria-valuemax='100'><div class='progress-bar' style='width:$pct%'>$pct%</div></div>"
			. '<p>' . ($s['state'] === 'checking' ? 'Проверка уже скачанного' : h(diskcache_human((int)$s['bytes_done'])) . ' из ' . h(diskcache_human((int)$s['bytes']))
				. ', ' . h(diskcache_human((int)$s['rate'])) . '/с, участников: ' . (int)$s['peers']) . '</p>';
	} elseif ($running) {
		$html .= '<p>Загрузка начинается...</p>';
	} elseif (($s['state'] ?? '') === 'error') {
		$html .= "<div class='alert alert-warning'>Загрузка прервана: " . h((string)$s['error']) . '</div>';
	}
	if ($a['missing'] > 0 || $running) {
		$html .= "<form method='POST' action='$webroot/libraries/download'>" . library_form_fields($l) . ($running
			? "<button class='btn btn-warning' type='submit' name='do' value='stop'>Остановить загрузку</button>"
			: (!$l->onTheFly ? "<button class='btn btn-primary' type='submit' name='do' value='start'>Продолжить загрузку ("
				. library_number($a['missing']) . ', ' . h(diskcache_human($a['missing_bytes'])) . ')</button>' : '')) . '</form>';
	}
	library_card('Архивы', $html);
}

function library_drop_card(Library $l): void {
	global $webroot;
	library_card('Удаление библиотеки', "<details><summary>Удалить библиотеку со всеми книгами</summary>"
		. "<p class='mt-2'>Будут удалены записи о книгах, избранное и позиции чтения этих книг у всех читателей, скачанные библиотекой архивы. "
		. "Файлы, которые Вы положили в каталог сами, останутся. Отменить удаление нельзя.</p>"
		. "<form method='POST' action='$webroot/libraries/drop'>" . library_form_fields($l)
		. "<label class='form-label' for='confirm'>Введите название библиотеки: <b>" . h($l->name) . "</b></label>"
		. "<input class='form-control mb-2' style='max-width:30rem' id='confirm' name='confirm' autocomplete='off' required>"
		. "<button class='btn btn-danger' type='submit'>Удалить</button></form></details>");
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

if ($libraries_error !== null) {
	echo "<div class='alert alert-danger'>" . h($libraries_error) . "</div>";
}
if (isset($_GET['op'])) {
	library_card($libraries_op_running ? 'Операция выполняется...' : 'Операция завершена',
		"<div style='overflow-wrap:anywhere'>" . nl2br(h((string)@file_get_contents(ADMINOPSTATUSFILE))) . "</div>");
}

$library = $url->action === 'view' ? library_get($dbh, $url->var1) : null;
if ($library === null) {
	libraries_list($dbh);
	library_create_card($dbh);
} else {
	echo "<p><a href='$webroot/libraries/'>← Все библиотеки</a></p>";
	library_stats_card($library);
	if ($library instanceof InpxLibrary && !$libraries_op_running) {
		$library_planned = library_plan_card($library);
		library_archives_card($library);
		if (!$library_planned) {
			library_import_card($library);
		}
	}
	library_operations_card($library);
	if ($library->supports(Library::OP_DEDUP)) {
		library_duplicates_card($dbh, $library);
	}
	if ($library->supports(Library::OP_DELETE) || $library->supports(Library::OP_IMPORT)) {
		library_books_card($dbh, $library);
	}
	if ($library->supports(Library::OP_DROP) && !$libraries_op_running) {
		library_drop_card($library);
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
echo <<< __HTML
<script>
// Fields that matter for one choice only are shown with that choice.
document.querySelectorAll('form.library-sources').forEach(function (f) {
	function update() {
		var chosen = function (name) { return (f.querySelector('input[name=' + name + ']:checked') || {}).value; };
		if (chosen('archives') !== 'torrent' && chosen('inpx') === 'same') f.querySelector('#inpx_dir').checked = true;
		f.querySelectorAll('.library-when').forEach(function (e) { e.hidden = chosen(e.dataset.field) !== e.dataset.value; });
	}
	f.addEventListener('change', update);
	update();
});
</script>
__HTML;
