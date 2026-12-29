<?php
global $service_name;
global $service_csrf_token;

function get2serviceName() {
	if (! isset($_GET['opname']))
		return 'не орпеделена';
	return serviceName2Label($_GET['opname']);
}
function serviceName2Label($opname) {
	switch($opname) {
		case 'empty':
			return "Очистить кэш";
		case 'getcovers':
			return "Скачать обложки";
		case 'import':
			return  "Обновить базу";
		case 'reindex':
			return "Сканирование ZIP";
		case 'download':
			return "Скачать базу";
		case 'getdaily':
			return "Скачать последние обновления";
		case 'unlockdb':
			return "Выйти из режима техобслуживания";
		case 'addmagnet':
			return "Добавить книги по magnet-ссылке";
		case 'addtorrent':
			return "Добавить книги из torrent-файла";
		case 'libdedup':
			return "Пересчитать дубликаты";
		default:
			return htmlspecialchars($opname, ENT_QUOTES, 'UTF-8');
	}
}

function get_ds($path){
	$io = popen ( '/usr/bin/du -sk ' . escapeshellarg($path), 'r' );
	$size = fgets ( $io, 4096);
	$size = substr ( $size, 0, strpos ( $size, "\t" ) );
	pclose ( $io );
	return round($size / 1024, 1);
}

function fmt_bytes($bytes) {
	$bytes = (float)$bytes;
	$units = ['B', 'KB', 'MB', 'GB', 'TB'];
	$i = 0;
	while ($bytes >= 1024 && $i < count($units) - 1) {
		$bytes /= 1024;
		$i++;
	}
	return round($bytes, 1) . ' ' . $units[$i];
}

function redisStatusCard() {
	$st = redis_status();
	if ($st === null) {
		return;
	}
	echo "<div class='row'><div class='col-sm-12 mt-3'><div class='card'>";
	echo "<h4 class='rounded-top p-1 card-title-bar'>Redis</h4><div class='card-body'>";
	if (!$st['ok']) {
		echo "<div class='alert alert-danger mb-0'>Redis недоступен: " . h($st['error']) . "</div>";
		echo "</div></div></div></div>";
		return;
	}

	$used = (int)$st['used_memory'];
	$max = (int)$st['maxmemory'];
	$policy = (string)$st['maxmemory_policy'];
	$evicted = (int)$st['evicted_keys'];
	$hits = (int)$st['keyspace_hits'];
	$misses = (int)$st['keyspace_misses'];

	$warnings = [];
	if ($max === 0) {
		$warnings[] = 'Не задан maxmemory: Redis может занять всю память. Запускайте с <code>--maxmemory &lt;n&gt;</code>.';
	}
	if ($policy !== 'volatile-lru') {
		$warnings[] = 'Политика вытеснения <code>' . h($policy) . '</code> вместо <code>volatile-lru</code>: служебные ключи (lib:gen, cache:secret) могут быть вытеснены, или запись будет отклоняться при нехватке памяти.';
	}
	if ($evicted > 0) {
		$warnings[] = 'Redis вытеснял ключи из-за нехватки памяти (' . $evicted . '). Возможно, стоит увеличить maxmemory.';
	}
	foreach ($warnings as $w) {
		echo "<div class='alert alert-warning py-2'>$w</div>";
	}

	$memory = h(fmt_bytes($used)) . ($max > 0 ? ' из ' . h(fmt_bytes($max)) : ' (без ограничения)');
	if ($max > 0) {
		$pct = min(100, round($used * 100 / $max, 1));
		$bar = $pct < 75 ? 'bg-success' : ($pct < 90 ? 'bg-warning' : 'bg-danger');
		$memory .= " ($pct%)<div class='progress mt-1' style='height: .6rem;'>"
			. "<div class='progress-bar $bar' role='progressbar' style='width: $pct%;' aria-valuenow='$pct' aria-valuemin='0' aria-valuemax='100'></div></div>";
	}

	$up = (int)$st['uptime_in_seconds'];
	$uptime = intdiv($up, 86400) . ' дн. ' . intdiv($up % 86400, 3600) . ' ч.';
	$hitRate = ($hits + $misses) > 0 ? round($hits * 100 / ($hits + $misses), 1) . '%' : 'нет данных';

	$rows = [
		['Версия', h($st['redis_version'])],
		['Аптайм', h($uptime)],
		['Память', $memory],
		['Пик памяти', h(fmt_bytes($st['used_memory_peak']))],
		['Фрагментация', h($st['mem_fragmentation_ratio'])],
		['Политика вытеснения', h($policy)],
		['Ключей (с TTL)', h($st['keys']) . ' (' . h($st['expires']) . ')'],
		['Активных сессий', h($st['sessions'])],
		['Поколение библиотеки', h($st['lib_gen'] ?? 'нет')],
		['Клиентов', h($st['connected_clients'])],
		['Попадания в кэш', h($hitRate) . ' <small class="text-muted">(' . $hits . ' / ' . ($hits + $misses) . ' с момента запуска Redis)</small>'],
		['Вытеснено ключей', h($evicted)],
		['Истекло ключей', h($st['expired_keys'])],
	];
	echo "<table class='table'><tbody>";
	foreach ($rows as [$label, $value]) {
		echo "<tr><td>$label:</td><td>$value</td></tr>";
	}
	echo "</tbody></table>";
	echo "</div></div></div></div>";
}

function serviceActionButton($action, $label, $class, $token) {
	$safeAction = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
	$safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
	$safeToken = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
	echo "<form method='POST' style='display:inline;'>";
	echo "<input type='hidden' name='csrf_token' value='$safeToken'>";
	echo "<button class='btn $class m-1' type='submit' name='$safeAction'>$safeLabel</button>";
	echo "</form>";
}

if ($service_name !== false) { 
	// обработка нажатия на кнопку команды
	echo "<h4 class='rounded-top p-1 card-title-bar'>Команда ".serviceName2Label($service_name)." начинает выполнение</h4>";
	echo "<p>Через секунду страница начнет показ выполнения команды или, если команда быстро выполнится, вернется к дэшборду";
}
elseif ($command_running) {
	// частичный output выполнения
	echo "<h4 class='rounded-top p-1 card-title-bar'>Выполнение команды &quot;".get2serviceName()."&quot;</h4>";
	$op = file_get_contents(ADMINOPSTATUSFILE);
	echo "<div class='d-flex align-items-center m-3'>";
	echo nl2br(htmlspecialchars($op, ENT_QUOTES, 'UTF-8'));
	echo "<div class='spinner-border ms-auto' role='status' aria-hidden='true'></div></div>";
}  else {
	// нет текущей команды
	// tools/migrate_layout.sh leaves this file when the container runs without the
	// new volumes; until they are added the data lives inside /cache.
	if (is_file(COMPAT_MODE_FILE)) {
		echo "<div class='alert alert-warning m-2'><b>Библиотека работает в режиме совместимости со старой раскладкой томов.</b> "
			. "Добавьте в docker-compose следующие тома и перезапустите контейнер — данные будут перенесены автоматически:<br>"
			. nl2br(h((string)file_get_contents(COMPAT_MODE_FILE))) . "</div>";
	}
	echo <<< __HTML
<div class='row'>
<div class="col-sm-6">
<div class='card'>
<h4 class="rounded-top p-1 card-title-bar">Статистика</h4>
<div class='card-body'>
__HTML;
	$cache_size = 0;
	foreach (diskcache_dirs() as $_d) {
		$cache_size += get_ds($_d);
	}
	$cache_limit = CACHE_MAX_SIZE > 0
		? ' из ' . h(diskcache_human(CACHE_MAX_SIZE)) . ' (не используемое ' . CACHE_MIN_AGE_DAYS . ' дн. удаляется)'
		: ' (без ограничения размера)';
	$books_size = round(get_ds(LIBRARY_PATH) / 1024, 1);
	// "Актуальность базы" is the freshness of the Flibusta dump, so locally
	// added books (bookid >= LOCAL_ID_BASE, time = upload moment) must be
	// excluded — they are always the newest rows and would otherwise always
	// win the MAX. The book counts below deliberately DO include them: local
	// books are genuinely part of the library.
	$qtotal = $dbh->query("SELECT (SELECT MAX(time) FROM libbook WHERE bookid < " . LOCAL_ID_BASE . ") mmod,
	(SELECT COUNT(*) FROM libbook) bcnt, (SELECT COUNT(*) FROM libbook WHERE deleted='0') bdcnt");
	$qtotal->execute();
	$total = $qtotal->fetch();

	
	echo "<table class='table'><tbody>";
	$mmod = ($total->mmod === null || $total->mmod === '') ? 'нет данных' : $total->mmod;
	echo "<tr><td>Актуальность базы:</td><td>" . h($mmod) . "</td></tr>";
	echo "<tr><td>Всего произведений:</td><td>$total->bcnt</td></tr>";
	echo "<tr><td>Размер архива:</td><td>$books_size Gb</td></tr>";
	echo "<tr><td>Размер кэша:</td><td>$cache_size Mb$cache_limit</td></tr>";
	echo "<tr><td>Обложки скачены:</td><td>".nl2br(htmlspecialchars(file_get_contents(TIMESTAPS_PATH.'getcovers'), ENT_QUOTES, 'UTF-8'))."</td></tr>";
	echo "<tr><td>Проверка добавлений:</td><td>".nl2br(htmlspecialchars(file_get_contents(TIMESTAPS_PATH.'update_daily'), ENT_QUOTES, 'UTF-8'))."</td></tr>";
	echo "<tr><td>БД Флибусты скачена :</td><td>".nl2br(htmlspecialchars(file_get_contents(TIMESTAPS_PATH.'getsql'), ENT_QUOTES, 'UTF-8'))."</td></tr>";
	echo "<tr><td>Последний скан ZIP:</td><td>".nl2br(htmlspecialchars(file_get_contents(TIMESTAPS_PATH.'app_reindex'), ENT_QUOTES, 'UTF-8'))."</td></tr>";
	echo "</tbody></table>";
	echo <<< __HTML
</div>
</div>
</div>

<div class="col-sm-6">
<div class='card'>
<h4 class="rounded-top p-1 card-title-bar">Операции</h4>
<div class='card-body'>
<table class='table'><tbody>

<tr><td>
__HTML;
serviceActionButton('import', 'Обновить базу данных', 'btn-primary', $service_csrf_token);
echo '</td><td>';
serviceActionButton('empty', 'Очистить кэш', 'btn-warning', $service_csrf_token);
echo '</td></tr>';
echo '<tr><td>';
 serviceActionButton('download', 'Скачать базу данных', 'btn-warning', $service_csrf_token); 
echo '</td><td>';
serviceActionButton('reindex', 'Сканирование ZIP', 'btn-primary', $service_csrf_token);
echo '</td></tr>';
echo '<tr><td>';
serviceActionButton('getcovers', 'Скачать обложки', 'btn-warning', $service_csrf_token); 
echo '</td><td>';
serviceActionButton('getdaily', 'Скачать последние обновления', 'btn-warning', $service_csrf_token);
echo '</td></tr>';
$safeToken = htmlspecialchars($service_csrf_token, ENT_QUOTES, 'UTF-8');
echo <<< __HTML
</tbody></table>
</div>
</div>
</div>
</div>
__HTML;
redisStatusCard();
echo <<< __HTML

<div class='row'>
<div class="col-sm-12 mt-3">
<div class='card'>
<h4 class="rounded-top p-1 card-title-bar">Добавить книги из торрента</h4>
<div class='card-body'>
<form method='POST' class='mb-3'>
<input type='hidden' name='csrf_token' value='$safeToken'>
<label class='form-label mb-1'>Magnet-ссылка</label>
<div class='d-flex align-items-start flex-wrap gap-2'>
<input type='text' name='magnet' placeholder='magnet:?xt=urn:btih:...' required class='form-control m-1' style='min-width: 22rem; flex: 1 1 30rem;'>
<button class='btn btn-warning m-1' type='submit' name='addmagnet'>Добавить по magnet</button>
</div>
</form>
<form method='POST' enctype='multipart/form-data'>
<input type='hidden' name='csrf_token' value='$safeToken'>
<label class='form-label mb-1'>Torrent-файл</label>
<div class='d-flex align-items-start flex-wrap gap-2'>
<input type='file' name='torrentfile' accept='.torrent,application/x-bittorrent' required class='form-control m-1' style='max-width: 30rem;'>
<button class='btn btn-warning m-1' type='submit' name='addtorrent'>Добавить из файла</button>
</div>
</form>
<p class='mt-2 mb-0'>Из торрента будут скачаны только файлы, подходящие по имени (например <code>f.fb2-NNN-NNN.zip</code>) и ещё отсутствующие в библиотеке. После добавления запустите &quot;Сканирование ZIP&quot;.</p>
</div>
</div>
</div>
</div>

<div class='row'>
<div class="col-sm-12 mt-3">
<div class='card'>
<div class='card-body'>
<p>
Краткая справка по операциям
<ul>
<li><b>Обновить базу данных</b> заполнить таблицы БД заново из дампов, скаченных при выполнении команды "Скачать базу данных"</li>
<li><b>Очистить кэш</b> стереть кэш авторов и облжек</li>
<li><b>Скачать базу данных</b> Скачать текущий дамп  базы данных Флибусты</li>
<li><b>Сканирование ZIP</b> Определить заново местоположение книг в ZIP файлаx</li>
<li><b>Скачать обложки</b> Скачать архивы обложек с Флибусты</li>
<li><b>Скачать последние обновления</b> Скачать последние добавленные книги с Флибусты в локальный кэш. Чтобы новые книги стали доступны, запустите "Сканирование ZIP"</li>
<li><b>Добавить книги из торрента</b> Скачать из торрента (magnet-ссылка или torrent-файл) книжные ZIP-архивы, подходящие по имени и отсутствующие в библиотеке. Чтобы новые книги стали доступны, запустите "Сканирование ZIP"</li>
</ul>
<p>
Иногда проходит несколько секунд до обновления страницы после нажатия кнопки операции. Это нормально, подождите немного.
<p>
Синие кнопки запускают операции изменяющие базу данных. Пока они не завершатся, библиотека в состоянии техобслуживания, 
получение новых книг, поиск и т.п. приостанавливаются. Желтые кнопки запускают операции, не влияющие на нормальную работу библиотеки.
<p>

LOG последней выполненной команды 
__HTML;
if (isset($_GET['opname'])){
	echo '('.serviceName2Label($_GET['opname']).')';
}
echo '<p>';
$op = file_get_contents(ADMINOPSTATUSFILE);;
	echo "<div class='d-flex align-items-center m-3'>";
	echo nl2br(htmlspecialchars($op, ENT_QUOTES, 'UTF-8'));
	echo "</div></div></div></div></div>";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $service_name !== false) {
	switch ($service_name) {
		case 'empty':
			// Everything under the evictable cache directories, plus the logs.
			foreach (diskcache_dirs() as $_d) {
				shell_exec('find ' . escapeshellarg($_d) . ' -mindepth 1 -delete');
			}
			shell_exec('rm -f ' . escapeshellarg(LOG_PATH) . '*');
			diskcache_set_total(0);
			file_put_contents(ADMINOPSTATUSFILE, 'Очистка cache выполнена');
			break;
		case 'getcovers':
			shell_exec('stdbuf -o0 /tools/getcovers.sh  > '. ADMINOPSTATUSFILE.' &');
			break;
		case 'import':
			shell_exec('stdbuf -o0 /tools/app_import_sql.sh  > '. ADMINOPSTATUSFILE.' &');
			break;
		case 'reindex':
			shell_exec('stdbuf -o0 /tools/app_reindex.sh > '. ADMINOPSTATUSFILE.' &');
			break;
		case 'download':
			shell_exec('stdbuf -o0 /tools/getsql.sh  > '. ADMINOPSTATUSFILE.' &');
			break;
		case 'getdaily':
			shell_exec('stdbuf -o0 /tools/update_daily.sh  > '. ADMINOPSTATUSFILE.' &');
			break;
		case 'addmagnet':
			$magnet = trim((string)($_POST['magnet'] ?? ''));
			if ($magnet === '' || stripos($magnet, 'magnet:?') !== 0) {
				file_put_contents(ADMINOPSTATUSFILE, 'Некорректная magnet-ссылка');
				break;
			}
			$tmpDir = TMP_PATH.'torrent_'.bin2hex(random_bytes(8));
			if (!mkdir($tmpDir, 0770) && !is_dir($tmpDir)) {
				file_put_contents(ADMINOPSTATUSFILE, 'Не удалось создать временный каталог');
				break;
			}
			shell_exec('stdbuf -o0 /tools/add_torrent_books.sh '.escapeshellarg($tmpDir).' '.escapeshellarg($magnet).' > '.ADMINOPSTATUSFILE.' &');
			break;
		case 'addtorrent':
			if (!isset($_FILES['torrentfile']) || !is_array($_FILES['torrentfile'])) {
				file_put_contents(ADMINOPSTATUSFILE, 'Torrent-файл не был передан');
				break;
			}
			$upErr = $_FILES['torrentfile']['error'];
			if ($upErr !== UPLOAD_ERR_OK) {
				$msg = ($upErr === UPLOAD_ERR_INI_SIZE || $upErr === UPLOAD_ERR_FORM_SIZE)
					? 'Torrent-файл слишком велик'
					: 'Ошибка загрузки torrent-файла (код '.((int)$upErr).')';
				file_put_contents(ADMINOPSTATUSFILE, $msg);
				break;
			}
			if (!is_uploaded_file($_FILES['torrentfile']['tmp_name'])) {
				file_put_contents(ADMINOPSTATUSFILE, 'Некорректная загрузка torrent-файла');
				break;
			}
			$tmpDir = TMP_PATH.'torrent_'.bin2hex(random_bytes(8));
			if (!mkdir($tmpDir, 0770) && !is_dir($tmpDir)) {
				file_put_contents(ADMINOPSTATUSFILE, 'Не удалось создать временный каталог');
				break;
			}
			$torrentPath = $tmpDir.'/source.torrent';
			if (!move_uploaded_file($_FILES['torrentfile']['tmp_name'], $torrentPath)) {
				file_put_contents(ADMINOPSTATUSFILE, 'Не удалось сохранить torrent-файл');
				@rmdir($tmpDir);
				break;
			}
			shell_exec('stdbuf -o0 /tools/add_torrent_books.sh '.escapeshellarg($tmpDir).' '.escapeshellarg($torrentPath).' > '.ADMINOPSTATUSFILE.' &');
			break;
	}
}


