<?php

// Paths and the /cache eviction helpers; functions.php is also included alone by
// CLI tools, so it loads them itself rather than relying on init.php.
require_once __DIR__ . '/diskcache.php';

/**
 * HTML-escape a value for safe interpolation into markup.
 * Use for every DB-derived / imported string echoed into HTML.
 */
function h($s) {
	return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * URL of a file under public/ stamped with its mtime. nginx serves static files
 * without Cache-Control, so browsers cache them heuristically for days and keep
 * the old stylesheet after an upgrade; a new stamp is a new URL.
 */
function asset_url($webroot, $path) {
	$mtime = @filemtime(ROOT_PATH . 'public/' . $path);
	return $webroot . '/' . $path . ($mtime ? '?v=' . $mtime : '');
}

/**
 * Plain text to paragraphs.
 *
 * The input is the contents of a book file, i.e. untrusted, so each line is
 * escaped: markup inside a .txt must read as text rather than render.
 */
function nl2p($string) {
	$paragraphs = '';
	foreach (explode("\n", (string)$string) as $line) {
		if (trim($line)) {
			$paragraphs .= '<p>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</p>';
		}
	}
	return $paragraphs;
}

/**
 * Format a libbook.time value as Y-m-d.
 * Dump rows carry second precision ('2011-05-11 20:19:21+00'), but a row
 * inserted with the column default (CURRENT_TIMESTAMP) carries microseconds,
 * which the strict format does not match. Never let an unparseable value
 * escalate to a fatal error on a whole listing page.
 */
function book_date($ts) {
	$ts = trim((string)($ts ?? ''));
	if ($ts === '') {
		return '';
	}
	$dt = DateTime::createFromFormat('Y-m-d H:i:se', $ts);
	if ($dt === false) {
		$dt = DateTime::createFromFormat('Y-m-d H:i:s.ue', $ts);
	}
	if ($dt === false) {
		try {
			$dt = new DateTime($ts);
		} catch (Throwable $e) {
			return '';
		}
	}
	return $dt->format('Y-m-d');
}

// CSRF token helpers
function generate_csrf_token() {
	if (!isset($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['csrf_token'];
}

function get_csrf_token() {
	if (!isset($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['csrf_token'];
}

function validate_csrf_token($token) {
	if (!isset($_SESSION['csrf_token'])) {
		return false;
	}
	return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Flibusta's Drupal BBCode "[collapse collapsed title=X]...[/collapse]" (tables of
 * contents, notes, imprint data - ~32k of them in the annotations) as a native
 * <details> block, collapsed unless the tag lacks the "collapsed" flag.
 *
 * Blocks can nest, so the innermost one (a body with no further "[collapse") is
 * converted first, until nothing matches. Tags left unpaired by a broken
 * annotation are dropped rather than shown. The title is decoded and re-escaped,
 * so it is safe however the sanitizer left its entities.
 */
function bbc_collapse_to_html($content) {
  $re = '/\[collapse((?:\s+collapsed)?)(?:\s+title=([^\]]*))?\s*\]\s*((?:(?!\[collapse).)*?)\s*\[\/collapse\]/su';
  for ($i = 0; $i < 20; $i++) {
    $next = preg_replace_callback($re, function ($m) {
      $title = trim($m[2] ?? '');
      if ($title === '') {
        $title = 'Подробнее';
      }
      $open = trim($m[1]) === '' ? ' open' : '';
      return "<details class='bbc-collapse'$open><summary>"
        . htmlspecialchars(html_entity_decode($title, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8')
        . "</summary>" . $m[3] . "</details>";
    }, $content);
    if ($next === null || $next === $content) {
      break;
    }
    $content = $next;
  }
  return preg_replace('/\[\/?collapse[^\]]*\]/u', '', $content);
}

/**
 * Annotation text for a short, plain preview: collapse blocks (contents lists,
 * imprint data) are dropped whole, the remaining BBCode tags are removed but
 * their text kept. Only known tag names, so a literal "[the ...]" survives.
 */
function bbc_strip($content) {
  $content = preg_replace('/\[collapse[^\]]*\].*?\[\/collapse\]/su', ' ', $content);
  return preg_replace('/\[\/?(?:b|i|u|s|ul|li|url|img|color|size|quote|hr|float|sup|sub|collapse)(?:=[^\]]*|\s[^\]]*)?\]/iu', '', $content);
}

function bbc2html($content) {
  $search = array (
    '/(\[b\])(.*?)(\[\/b\])/',
    '/(\[i\])(.*?)(\[\/i\])/',
    '/(\[u\])(.*?)(\[\/u\])/',
    '/(\[ul\])(.*?)(\[\/ul\])/',
    '/(\[li\])(.*?)(\[\/li\])/'
  );

  $replace = array (
    '<strong>$2</strong>',
    '<em>$2</em>',
    '<u>$2</u>',
    '<ul>$2</ul>',
    '<li>$2</li>'
  );

  $out = preg_replace($search, $replace, $content);
  $out = bbc_collapse_to_html($out);

  // [url] tags build the whole anchor in a callback so the URL is validated and
  // escaped BEFORE it becomes an attribute. Interpolating the captured URL
  // straight into href="$2" let a crafted tag close the attribute and add its
  // own, e.g. [url=" onmouseover="alert(1)]x[/url]; the sanitising post-pass
  // that used to follow could not catch it because its [^"]* stopped at the
  // injected quote, leaving the smuggled handler untouched.
  $anchor = function ($href, $text) {
    $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
    $scheme = strtolower(parse_url($href, PHP_URL_SCHEME) ?? '');
    $ok = ($scheme === 'http' || $scheme === 'https' || $scheme === 'mailto' || $scheme === '');
    return '<a href="' . ($ok ? h($href) : '#') . '" target="_blank">' . $text . '</a>';
  };

  // [url=URL]text[/url] — the link text keeps the allow-listed markup that
  // sanitize_annotations.php already vetted, so it is not escaped again.
  $out = preg_replace_callback('/\[url=(.*?)\](.*?)\[\/url\]/', function ($m) use ($anchor) {
    return $anchor($m[1], $m[2]);
  }, $out);

  // [url]URL[/url] — the URL is also the link text, so it must be escaped.
  $out = preg_replace_callback('/\[url\](.*?)\[\/url\]/', function ($m) use ($anchor) {
    return $anchor($m[1], h($m[1]));
  }, $out);

  return $out;
}


function show_gpager($page_count, $block_size = 100) {
	$page = isset($_GET['page']) ? intval($_GET['page']) : 0;
	if ($page_count <= 1) return;

	$b1 = $page - $block_size;
	$b2 = $block_size + $page;
	if ($b1 < 1)           $b1 = 1;
	if ($b2 > $page_count) $b2 = $page_count;

	$display_page = $page + 1;

	echo "<nav class='d-flex align-items-center flex-wrap gap-1 my-1'>";
	echo "<ul class='pagination pagination-sm mb-0'>";

	// First page
	$dis = ($page == 0) ? ' disabled' : '';
	echo "<li class='page-item$dis'><a class='page-link' href='?page=0' title='Первая страница' aria-label='Первая страница'>"
	   . "<i class='fas fa-angle-double-left'></i></a></li>";

	// Previous block
	if ($b1 > 1) {
		echo "<li class='page-item'><a class='page-link' href='?page=", $b1 - 2,
		     "' title='Предыдущие' aria-label='Предыдущие'><i class='fas fa-angle-left'></i></a></li>";
	}

	// Numbered pages. On phones only the current page and its neighbours are
	// shown; the full block would not fit and .pagination does not wrap.
	for ($p = $b1; $p <= $b2; $p++) {
		$active = ($p == $display_page) ? ' active' : '';
		$far = (abs($p - $display_page) > 1) ? ' d-none d-sm-block' : '';
		echo "<li class='page-item$active$far'><a class='page-link' href='?page=", $p - 1, "'>$p</a></li>";
	}

	// Next block
	if ($b2 < $page_count) {
		echo "<li class='page-item'><a class='page-link' href='?page=$b2'"
		   . " title='Следующие' aria-label='Следующие'><i class='fas fa-angle-right'></i></a></li>";
	}

	// Last page
	$dis = ($page == $page_count - 1) ? ' disabled' : '';
	echo "<li class='page-item$dis'><a class='page-link' href='?page=", $page_count - 1,
	     "' title='Последняя страница' aria-label='Последняя страница'><i class='fas fa-angle-double-right'></i></a></li>";

	echo "</ul>";

	// Jump-to-page: onsubmit converts 1-based display value to 0-based page param
	echo "<form class='d-inline-flex align-items-center ms-2' method='get'"
	   . " onsubmit=\"this.elements['page'].value=Math.max(0,Math.min($page_count-1,"
	   . "parseInt(this.elements['pdisp'].value||1)-1));return true;\">"
	   . "<input type='hidden' name='page' value='$page'>"
	   . "<small class='text-muted me-1'>Стр.</small>"
	   . "<input type='number' name='pdisp' class='form-control form-control-sm' style='width:4.5rem'"
	   . " min='1' max='$page_count' value='$display_page'>"
	   . "<small class='text-muted mx-1'>/ $page_count</small>"
	   . "<button type='submit' class='btn btn-sm btn-outline-secondary'>→</button>"
	   . "</form>";

	echo "</nav>";
}



function pg_array_parse($literal){
    if ($literal == '') return;
    preg_match_all('/(?<=^\{|,)(([^,"{]*)|\s*"((?:[^"\\\\]|\\\\(?:.|[0-9]+|x[0-9a-f]+))*)"\s*)(,|(?<!^\{)(?=\}$))/i', $literal, $matches, PREG_SET_ORDER);
    $values = [];
    foreach ($matches as $match) {
        $values[] = $match[3] != '' ? stripcslashes($match[3]) : (strtolower($match[2]) == 'null' ? null : $match[2]);
    }
    return $values;
}

function to_pg_array($set) {
    settype($set, 'array'); // can be called with a scalar or array
    $result = array();
    foreach ($set as $t) {
        if (is_array($t)) {
            $result[] = to_pg_array($t);
        } else {
			if ($t === null) {
				$result[] = 'NULL';
				continue;
			}

			$t = (string)$t;
			if (!is_numeric($t)) {
				// PostgreSQL array string literal escaping: backslash and quote only.
				$t = strtr($t, array('\\' => '\\\\', '"' => '\\"'));
				$t = '"' . $t . '"';
			}
			$result[] = $t;
        }
    }
    return '{' . implode(",", $result) . '}'; // format
}


function book_small_pg($book, $webroot='',$full = false) {
	global $dbh;
	if (!isset($book->bookid)) {
		return;
	}
	$current_user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
	echo "<div class='col-sm-2 col-6 mb-3'>";
	$bid = intval($book->bookid);
	$title = h($book->title);
	// A miss recorded earlier means the tile starts in its coverless layout and
	// does not flash the empty cover box; onload/onerror below correct the guess
	// either way, so a stale marker costs nothing.
	$no_cover = file_exists(COVERS_PATH . "$bid.none")
		&& !file_exists(COVERS_PATH . "$bid-small.jpg") ? ' no-cover' : '';
	echo "<div class='book-tile$no_cover rounded text-center d-flex flex-column'>";
	echo "<a class='w-100' href='$webroot/book/view/$bid' title='$title'>";
	// nofallback: a book without a cover gets a 404 instead of the stock
	// placeholder, so the tile can switch to its title-on-cover layout.
	echo "<div class='book-tile-cover rounded-top'>"
	   . "<img src='$webroot/extract_cover.php?sid=$bid&amp;nofallback=1' alt=''"
	   . " onload=\"this.closest('.book-tile').classList.remove('no-cover')\""
	   . " onerror=\"this.closest('.book-tile').classList.add('no-cover')\" />"
	   . "<div class='book-tile-cover-title'>$title</div></div>";

	$dt = book_date($book->time);
	if (trim($book->filetype) == 'fb2') {
		$fhref = "$webroot/fb2.php?id=$book->bookid";
	} else {
		$fhref = "$webroot/usr.php?id=$book->bookid";
	}

	if ($book->year != 0) {
		$year = $book->year;
		$year_title = '';
	} else {
		// "без года", the bibliographic mark; the date the book was added
		// goes to the tooltip instead of crowding the narrow button.
		$year = 'б. г.';
		$year_title = " title='" . h('Год издания неизвестен' . ($dt !== '' ? ", добавлена $dt" : '')) . "'";
	}

	$show_fav_button = false;
	$fav = 'btn-outline-secondary';
	$fav_action = 'fav_book';
	if ($current_user_id > 0) {
		$show_fav_button = true;
		// One lookup for the whole list, not one query per card.
		if (isset(user_favs($dbh, $current_user_id)['books'][intval($book->bookid)])) {
			$fav = 'btn-primary';
			$fav_action = 'unfav_book';
		}
	}
	$fav_pressed = ($fav_action === 'unfav_book') ? 'true' : 'false';
	$fav_label = ($fav_action === 'unfav_book') ? 'Убрать из избранного' : 'В избранное';

	echo "<div class='book-tile-title'>$title</div>";
	// Coverless tiles show the title on the cover box, so the strip below it
	// carries the authors instead. Rendered for every tile because the cover
	// may only turn out missing in the browser; CSS shows it for .no-cover.
	$author_names = [];
	foreach (book_header_lists($dbh, $bid)['authors'] as $a) {
		$name = trim("$a->firstname $a->lastname");
		$author_names[] = $name !== '' ? $name : trim((string)$a->nickname);
	}
	echo "<div class='book-tile-authors'>" . h(implode(', ', array_filter($author_names))) . "</div></a>";

	// Row 1: year + download (split dropdown for fb2, plain button for others)
	echo "<div class='btn-group w-100 mt-auto' role='group'>";
	// A label, not a control: keeps the button look inside the group, but
	// .book-year (style.css) drops the hover effect; the tooltip still works.
	echo "<span class='btn btn-outline-secondary btn-sm book-year'$year_title>$year</span>";
	if (trim($book->filetype) === 'fb2') {
		echo "<a href='$fhref' class='btn btn-outline-success btn-sm'>fb2</a>";
		echo "<div class='btn-group btn-group-sm' role='group'>";
		echo "<button type='button' class='btn btn-outline-success btn-sm dropdown-toggle dropdown-toggle-split'"
		   . " data-bs-toggle='dropdown' aria-expanded='false'>"
		   . "<span class='visually-hidden'>Форматы</span></button>";
		echo "<ul class='dropdown-menu dropdown-menu-end'>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=zip' title='.fb2.zip'>.fb2.zip</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=epub2'>epub2</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=epub3'>epub3</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=kepub'>kepub</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=kfx'>kfx</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=azw8'>azw8</a></li>";
		echo "<li><hr class='dropdown-divider'></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=pdf'>pdf</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=txt'>txt</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=md'>md</a></li>";
		echo "</ul>";
		echo "</div>";
	} else {
		echo "<a href='$fhref' title='Скачать' class='btn btn-outline-secondary btn-sm'>" . h(trim($book->filetype)) . "</a>";
	}
	echo "</div>";

	// Row 2: О книге + Читать + (optional) Избранное
	echo "<div class='btn-group w-100 mt-1' role='group'>";
	echo "<a href='$webroot/book/view/$bid/withannotation' class='btn btn-outline-info btn-sm'>О книге</a>";
	echo "<a href='$webroot/book/view/$bid/contentonly' class='btn btn-outline-primary btn-sm'>Читать</a>";
	if ($show_fav_button) {
		$fav_id = $book->bookid;
		echo "<form method='POST' action='' style='display:inline;'>
			<input type='hidden' name='action' value='$fav_action' />
			<input type='hidden' name='id' value='$fav_id' />
			<input type='hidden' name='csrf_token' value='" . htmlspecialchars(get_csrf_token()) . "' />
			<button type='submit' title='$fav_label' aria-label='$fav_label' aria-pressed='$fav_pressed' class='btn $fav btn-sm'><i class='fas fa-heart' aria-hidden='true'></i></button>
		</form>";
	}
	echo "</div>";
	echo "</div></div>\n";
}

function book_info_pg($book, $webroot = '', $full = false) {
	global $dbh;
	if (!isset($book->bookid)) {
		return;
	}
	$current_user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
	echo "<div class='hic card mb-3' itemscope='' itemtype='http://schema.org/Book'>";
//	echo "<div class='card-header'>";
	echo "<h4 class='rounded-top card-title-bar'><a class='book-link' href='$webroot/book/view/" . intval($book->bookid) . "' title='" . h($book->title) . "'><i class='fas'></i> " . h($book->title) . "</a></h4>";
//	echo "</div>";
	echo "<div class='card-body'>";
	// Grid areas (style.css .book-card-grid): on phones a thumbnail beside the
	// text with the buttons full-width below both; from sm up the buttons sit
	// under the cover as before.
	echo "<div class='book-card-grid'>";
	echo "<div class='book-card-cover'>";
	echo "<img class='w-100 card-image rounded cover' loading='lazy' alt='" . h('Обложка: ' . $book->title) . "' src='$webroot/extract_cover.php?sid=" . intval($book->bookid) . "' />";
	echo "</div><div class='book-card-actions'>";

	$dt = book_date($book->time);
	if (trim($book->filetype) == 'fb2') {
		$fhref = "$webroot/fb2.php?id=$book->bookid";
	} else {
		$fhref = "$webroot/usr.php?id=$book->bookid";
	}

	if ($book->year != 0) {
		$year = $book->year;
		$year_title = '';
	} else {
		// "без года", the bibliographic mark; the date the book was added
		// goes to the tooltip instead of crowding the narrow button.
		$year = 'б. г.';
		$year_title = " title='" . h('Год издания неизвестен' . ($dt !== '' ? ", добавлена $dt" : '')) . "'";
	}

	$fav = 'btn-outline-secondary';
	$fav_action = 'fav_book';
	if ($current_user_id > 0) {
		if (isset(user_favs($dbh, $current_user_id)['books'][intval($book->bookid)])) {
			$fav = 'btn-primary';
			$fav_action = 'unfav_book';
		}
	}
	$fav_pressed = ($fav_action === 'unfav_book') ? 'true' : 'false';
	$fav_label = ($fav_action === 'unfav_book') ? 'Убрать из избранного' : 'В избранное';

	// Row 1: year + download (split dropdown for fb2, plain button for others)
	echo "<div class='btn-group w-100 mt-1' role='group'>";
	echo "<span class='btn btn-outline-secondary btn-sm book-year'$year_title>$year</span>";
	if (trim($book->filetype) === 'fb2') {
		$bid = intval($book->bookid);
		echo "<a href='$fhref' class='btn btn-outline-success btn-sm'>fb2</a>";
		echo "<div class='btn-group btn-group-sm' role='group'>";
		echo "<button type='button' class='btn btn-outline-success btn-sm dropdown-toggle dropdown-toggle-split'"
		   . " data-bs-toggle='dropdown' aria-expanded='false'>"
		   . "<span class='visually-hidden'>Форматы</span></button>";
		echo "<ul class='dropdown-menu dropdown-menu-end'>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=zip' title='.fb2.zip'>.fb2.zip</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=epub2'>epub2</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=epub3'>epub3</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=kepub'>kepub</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=kfx'>kfx</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=azw8'>azw8</a></li>";
		echo "<li><hr class='dropdown-divider'></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=pdf'>pdf</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=txt'>txt</a></li>";
		echo "<li><a class='dropdown-item' href='$webroot/fb2.php?id=$bid&final_format=md'>md</a></li>";
		echo "</ul>";
		echo "</div>";
	} else {
		echo "<a href='$fhref' title='Скачать' class='btn btn-outline-secondary btn-sm'>" . h(trim($book->filetype)) . "</a>";
	}
	echo "</div>";

	// Row 2: О книге + Читать + (optional) Избранное
	echo "<div class='btn-group w-100 mt-1' role='group'>";
	echo "<a href='$webroot/book/view/$book->bookid/withannotation' class='btn btn-outline-info btn-sm'>О книге</a>";
	echo "<a href='$webroot/book/view/$book->bookid/contentonly' class='btn btn-outline-primary btn-sm'>Читать</a>";
	if ($current_user_id > 0) {
		echo "<form method='POST' action='' style='display:inline;'>
			<input type='hidden' name='action' value='$fav_action' />
			<input type='hidden' name='id' value='$book->bookid' />
			<input type='hidden' name='csrf_token' value='" . htmlspecialchars(get_csrf_token()) . "' />
			<button type='submit' title='$fav_label' aria-label='$fav_label' aria-pressed='$fav_pressed' class='btn $fav btn-sm'><i class='fas fa-heart' aria-hidden='true'></i></button>
		</form>";
	}
	echo "</div>";

	echo "</div><div class='book-card-info'>";
	// Authors, genres and series are library content, so they come from the cache
	// in one go instead of three queries per book.
	$header_lists = book_header_lists($dbh, intval($book->bookid));
	echo "<div class='authors-list'>";
	foreach ($header_lists['authors'] as $a) {
		echo "<div class='badge rounded-pill author'>";
		if ($a->file != '') {
			echo "<img class='rounded-circle contact' src='$webroot/extract_author.php?id=$a->avtorid' />";	
		}
		echo "<a href='$webroot/author/view/" . intval($a->avtorid) . "'>" . h("$a->lastname $a->firstname $a->middlename $a->nickname") . "</a>";
		echo "</div>";
	}
	echo "</div>";


	echo "<div style='margin-bottom: 3px;'>";
	foreach ($header_lists['genres'] as $g) {
		echo "<a class='badge bg-success p-1 text-white' href='$webroot/?gid=" . intval($g->genreid) . "'>" . h($g->genredesc) . "</a> ";
	}
	echo "</div>";

	echo "<div style='margin-bottom: 3px;'>";
	foreach ($header_lists['series'] as $s) {
		echo "<a class='badge bg-danger p-1 text-white' href='$webroot/?sid=" . intval($s->seqid) . "'>" . h($s->seqname) . " ";
		if ($s->seqnumb > 0) {
			echo " $s->seqnumb";
		}
		echo "</a> ";
	}
	echo "</div>";

	echo "<div style='margin-bottom: 3px;'>";
	if ($book->keywords != '') {
		$kw = explode(",", $book->keywords);
		foreach ($kw as $k) {
			$k = trim($k);
			if ($k === '') {
				continue;
			}
			echo "<a class='badge bg-secondary p-1 text-white' href='$webroot/?kw=" . urlencode($k) . "' title='Книги с ключевым словом'>" . h($k) . "</a> ";
		}
	}
	echo "</div>";

	echo "<div style='font-size: 0.8em;'>";
	if (isset($book->body)) {
		if ($full) {
			echo "<div class='annotation'>" . bbc2html(trim($book->body)) . "</div>";
		} else {
			echo "<p>" . cut_str(trim(strip_tags(bbc_strip($book->body)))) . "</p>";
		}
	}
	echo "</div>";

	echo "</div>";
	echo "</div>";
	echo "</div></div>\n";
}

//date_default_timezone_set('Europe/Minsk');
//date_default_timezone_set('Etc/GMT-3');
$mytimezone = getenv('TZ')?getenv('TZ'):'UTC';
date_default_timezone_set($mytimezone);
setlocale(LC_ALL, 'rus_RUS');

$m_time = explode(" ",microtime());
$m_time = $m_time[0] + $m_time[1];
$starttime = $m_time;
$sql_time = 0;


$cdt = date('Y-m-d H:i:s');
$today_from =  date('Y-m-d') . ' 00:00:00';
$today_to   = date('Y-m-d') . ' 23:59:59';


function russian_date() {
 $translation = array(
 "am" => "дп",
 "pm" => "пп",
 "AM" => "ДП",
 "PM" => "ПП",
 "Monday" => "Понедельник",
 "Mon" => "Пн",
 "Tuesday" => "Вторник",
 "Tue" => "Вт",
 "Wednesday" => "Среда",
 "Wed" => "Ср",
 "Thursday" => "Четверг",
 "Thu" => "Чт",
 "Friday" => "Пятница",
 "Fri" => "Пт",
 "Saturday" => "Суббота",
 "Sat" => "Сб",
 "Sunday" => "Воскресенье",
 "Sun" => "Вс",
 "January" => "Января",
 "Jan" => "Янв",
 "February" => "Февраля",
 "Feb" => "Фев",
 "March" => "Марта",
 "Mar" => "Мар",
 "April" => "Апреля",
 "Apr" => "Апр",
 "May" => "Мая",
 "May" => "Мая",
 "June" => "Июня",
 "Jun" => "Июн",
 "July" => "Июля",
 "Jul" => "Июл",
 "August" => "Августа",
 "Aug" => "Авг",
 "September" => "Сентября",
 "Sep" => "Сен",
 "October" => "Октября",
 "Oct" => "Окт",
 "November" => "Ноября",
 "Nov" => "Ноя",
 "December" => "Декабря",
 "Dec" => "Дек",
 "st" => "ое",
 "nd" => "ое",
 "rd" => "е",
 "th" => "ое",
 );
 if (func_num_args() > 1) {
	$timestamp = func_get_arg(1);
	return strtr(date(func_get_arg(0), $timestamp), $translation);
 } else {
	return strtr(date(func_get_arg(0)), $translation);
 };
}
/***************************************************************************/
function transliterate($string){
  $cyr=array(
     "Щ", "Ш", "Ч","Ц", "Ю", "Я", "Ж","А","Б","В",
     "Г","Д","Е","Ё","З","И","Й","К","Л","М","Н",
     "О","П","Р","С","Т","У","Ф","Х","Ь","Ы","Ъ",
     "Э","Є", "Ї","І",
     "щ", "ш", "ч","ц", "ю", "я", "ж","а","б","в",
     "г","д","е","ё","з","и","й","к","л","м","н",
     "о","п","р","с","т","у","ф","х","ь","ы","ъ",
     "э","є", "ї","і", " "
  );
  $lat=array(
     "Shch","Sh","Ch","C","Yu","Ya","J","A","B","V",
     "G","D","e","e","Z","I","y","K","L","M","N",
     "O","P","R","S","T","U","F","H","", 
     "Y","" ,"E","E","Yi","I",
     "shch","sh","ch","c","Yu","Ya","j","a","b","v",
     "g","d","e","e","z","i","y","k","l","m","n",
     "o","p","r","s","t","u","f","h",
     "", "y","" ,"e","e","yi","i", "%20"
  );
  for($i=0; $i<count($cyr); $i++)  {
     $c_cyr = $cyr[$i];
     $c_lat = $lat[$i];
     $string = str_replace($c_cyr, $c_lat, $string);
  }
  $string = 
  	preg_replace(
  		"/([qwrtpsdfghklzxcvbnmQWRTPSDFGHKLZXCVBNM]+)[jJ]e/", 
  		"\${1}e", $string);
/*  $string = 
  	preg_replace(
  		"/([qwrtpsdfghklzxcvbnmQWRTPSDFGHKLZXCVBNM]+)[jJ]/", 
  		"\${1}'", $string);*/
  $string = preg_replace("/([eyuioaEYUIOA]+)[Kk]h/", "\${1}h", $string);
  $string = preg_replace("/^kh/", "h", $string);
  $string = preg_replace("/^Kh/", "H", $string);
  return $string;
}


function stars($rating, $webroot) {
    $fullStar = '<img alt="1" class="star" src="'.$webroot.'/i/s1.png" />';
    $emptyStar = '<img alt="0" class="star" src="'.$webroot.'/i/s0.png" />';
    $rating = $rating <= 5?$rating:5;
    $fullStarCount = (int)$rating;
    $emptyStarCount = 5 - $fullStarCount;
    $html = str_repeat($fullStar,$fullStarCount);
    $html .= str_repeat($emptyStar,$emptyStarCount);
    echo $html;
}

/***************************************************************************/
function cut_str($string, $maxlen=700) {
    $len = (mb_strlen($string) > $maxlen)
        ? mb_strripos(mb_substr($string, 0, $maxlen), ' ')
        : $maxlen
    ;
    $cutStr = mb_substr($string, 0, $len);
    return (mb_strlen($string) > $maxlen)
        ? $cutStr . '...'
        : $cutStr
    ;
}

/***************************************************************************/
function cut_str2($string, $maxlen=700) {
    $len = (mb_strlen($string) > $maxlen)
        ? mb_strripos(mb_substr($string, 0, $maxlen), ' ')
        : $maxlen
    ;
    $cutStr = mb_substr($string, 0, $len);
    return $cutStr . $len;
}

/***************************************************************************/
function clean_str($input) {
  if (!$input)
	return $input;

  $input = strip_tags($input);

  $input = str_replace ("\n"," ", $input);
  $input = str_replace ("\r","", $input);

  $input = preg_replace("/[^(\w)|(\x7F-\xFF)|^(_,\-,\.,\;,\@)|(\s)]/", " ", $input);

  return $input;
}

/***************************************************************************/
function decode_gurl($webroot,$mobile = false)  {
  global $last_modified, $url, $robot;
  global $sex_post;

 
  $urlx = parse_url(urldecode($_SERVER['REQUEST_URI']));

  //remove leading webroot e.g. http://192.168.1.101/flibusta/authors/index.php should produce module= authors
  // note this assumes path is not utf-8
  $path = $urlx['path'];
  if (!empty($webroot) && str_starts_with($path,$webroot) ) {
		$path = substr($path, strlen($webroot));
  }
  list($x, $module, $action, $var1, $var2, $var3) = array_pad(explode('/', $path), 6, null);

	// Normalize common front-controller paths to root route.
	if (is_string($module) && ($module === 'index.php' || $module === 'index')) {
		$module = '';
	}

  $url = new stdClass();

	$url->mod = sanitize_route_token($module);
	$url->action = sanitize_route_token($action);
  $url->var1 = intval($var1);
  $url->var2 = intval($var2);
  $url->var2_str = sanitize_route_token($var2);
  $url->var3 = intval($var3); 
  $url->title = '';
  $url->description = '';
  $url->mod_path = '';
  $url->mod_menu = '';
  $url->image = '';
  $url->noindex = 0;
  $url->index = 1;
  $url->follow = 1;
  $url->module_menu = '';
  $url->js = array();
  $url->editor = 0;
  $url->access = 0;
  $url->canonical = '';

  $menu = true;

  if ($url->mod == '') {
    $url->mod ='primary';
  }

	if (!in_array($url->mod, allowed_route_modules(), true)) {
		$url->mod = '404';
	}

  if (file_exists(ROOT_PATH . 'modules/' . $url->mod . '/module.conf')) {
    $last_modified = gmdate('D, d M Y H:i:s', filemtime(ROOT_PATH . 'modules/' . $url->mod . '/index.php')) . ' GMT';
    $url->module = ROOT_PATH . 'modules/' . $url->mod . '/index.php';
    $url->mod_path = ROOT_PATH . 'modules/' . $url->mod . '/';
  } else {
    $menu = false;
    include(ROOT_PATH . 'modules/404/module.conf');
    $url->module = ROOT_PATH . 'modules/404/index.php';
    $url->mod = '404';  
  }

  if ($url->access > 0) {
   // if (!is_admin()) {
      include(ROOT_PATH . 'modules/403/module.conf');
      $url->module = ROOT_PATH . 'modules/403/index.php';
      $url->mod = '403';
      $menu = false;
   // }
  }

  if ( (file_exists(ROOT_PATH . 'modules/' . $url->mod . '/module_menu.php')) && ($menu) ) {
    $url->module_menu = ROOT_PATH . 'modules/' . $url->mod . '/module_menu.php';
  }

  return $url;
}

function sanitize_route_token($token) {
	if (!is_string($token) || $token === '') {
		return '';
	}
	$token = strtolower($token);
	return preg_match('/^[a-z0-9_]+$/', $token) ? $token : '';
}

function allowed_route_modules() {
	return array(
		'primary',
		'book',
		'author',
		'authors',
		'series',
		'genres',
		'fav',
		'favlist',
		'help',
		'opds',
		'users',
		'service',
		'settings',
		'addbook',
		'404',
	);
}

function safe_str($str) {
        return ($str)?preg_replace("/[^A-Za-z0-9 _-]/", '', $str):$str;
}


function mobile() {
        $devices = array(
                "android" => "android.*mobile",
                "androidtablet" => "android(?!.*mobile)",
                "iphone" => "(iphone|ipod)",
                "ipad" => "(ipad)",
                "generic" => "(kindle|mobile|mmp|midp|pocket|psp|symbian|smartphone|treo|up.browser|up.link|vodafone|wap|opera mini)"
        );
        $isMobile = false;
        if (isset($_SERVER['HTTP_USER_AGENT'])) {
                $userAgent = $_SERVER['HTTP_USER_AGENT'];
        } else {
                $userAgent = "";
        }
        if (isset($_SERVER['HTTP_ACCEPT'])) {
               $accept = $_SERVER['HTTP_ACCEPT'];
        } else {
                $accept = '';
        }
        if (isset($_SERVER['HTTP_X_WAP_PROFILE']) || isset($_SERVER['HTTP_PROFILE'])) {
                $isMobile = true;
        } elseif (strpos($accept, 'text/vnd.wap.wml') > 0 || strpos($accept, 'application/vnd.wap.xhtml+xml') > 0) {
                $isMobile = true;
        } else {
                foreach ($devices as $device => $regexp) {
                        if (preg_match("/" . $devices[strtolower($device)] . "/i", $userAgent)) {
                                $isMobile = true;
                        }
                }
        }
        return $isMobile;
}

function formatSizeUnits($bytes)
    {
        if ($bytes >= 1073741824)
        {
            $bytes = number_format($bytes / 1073741824, 2) . ' GB';
        }
        elseif ($bytes >= 1048576)
        {
            $bytes = number_format($bytes / 1048576, 2) . ' MB';
        }
        elseif ($bytes >= 1024)
        {
            $bytes = number_format($bytes / 1024, 2) . ' KB';
        }
        elseif ($bytes > 1)
        {
            $bytes = $bytes . ' bytes';
        }
        elseif ($bytes == 1)
        {
            $bytes = $bytes . ' byte';
        }
        else
        {
            $bytes = '0 bytes';
        }

        return $bytes;
    }

function opds_filetype_mime(string $filetype): string {
	static $map = [
		'fb2'  => 'application/fb2',
		'epub' => 'application/epub+zip',
		'pdf'  => 'application/pdf',
		'djvu' => 'image/vnd.djvu',
		'doc'  => 'application/msword',
		'txt'  => 'text/plain',
		'rtf'  => 'application/rtf',
		'mobi' => 'application/x-mobipocket-ebook',
		'chm'  => 'application/vnd.ms-htmlhelp',
	];
	return $map[strtolower(trim($filetype))] ?? 'application/octet-stream';
}

function opds_book($b,$webroot = '') {
	global $dbh;
	$x = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');

	try {
		$updated = (new DateTime($b->time))->format(DateTime::RFC3339);
	} catch (Exception $e) {
		$updated = $b->time;
	}

	echo "\n<entry><updated>" . $x($updated) . "</updated>";
	echo "<id>tag:book:" . intval($b->bookid) . "</id>";
	echo "<title>" . $x($b->title) . "</title>";

	$ann = $dbh->prepare("SELECT body annotation FROM libbannotations WHERE bookid=:id LIMIT 1");
	$ann->bindParam(":id", $b->bookid);
	$ann->execute();
	$an = ($tmp = $ann->fetch()) ? $tmp->annotation : '';

	$genres = $dbh->prepare("SELECT genrecode, GenreId, GenreDesc FROM libgenre
		JOIN libgenrelist USING(GenreId)
		WHERE bookid=:id");
	$genres->bindParam(":id", $b->bookid);
	$genres->execute();
	while ($g = $genres->fetch()) {
		echo "<category term=\"" . $x($webroot . '/subject/' . urlencode($g->genrecode)) . "\" label=\"" . $x($g->genredesc) . "\"/>";
	}

	$sq = '';
	$seq = $dbh->prepare("SELECT SeqId, SeqName, SeqNumb FROM libseq
		JOIN libseqname USING(SeqId)
		WHERE BookId=:id");
	$seq->bindParam(":id", $b->bookid);
	$seq->execute();
	while ($s = $seq->fetch()) {
		$ssq = $s->seqname;
		if ($s->seqnumb > 0) {
			$ssq .= " ($s->seqnumb) ";
		}
		$sq .= $ssq;
		echo "<link href=\"" . $x("$webroot/opds/list?seq_id=" . intval($s->seqid)) . "\" rel=\"related\" type=\"application/atom+xml\" title=\"" . $x("Все книги серии «{$ssq}»") . "\" />";
	}
	if ($sq != '') {
		$sq = "Сборник: $sq";
	}

	
	$au = $dbh->prepare("SELECT AvtorId, LastName, FirstName, nickname, middlename, File FROM libavtor a
		LEFT JOIN libavtorname USING(AvtorId)
		LEFT JOIN libapics USING(AvtorId)
		WHERE a.bookid=:id");
	$au->bindParam(":id", $b->bookid);
	$au->execute();
	while ($a = $au->fetch()) {
		echo "<author>";
		echo "<name>" . $x("$a->lastname $a->firstname $a->middlename") . "</name>";
		echo "<uri>/opds/author?author_id=" . intval($a->avtorid) . "</uri>";
		echo "</author>";
	}
	
	$au->execute();
	while ($a = $au->fetch()) {
		echo "\n<link href=\"" . $x("$webroot/opds/list?author_id=" . intval($a->avtorid)) . "\" rel=\"related\" type=\"application/atom+xml\" title=\"" . $x("Все книги автора $a->lastname $a->firstname $a->middlename") . "\" />";
	}
	echo "<dc:language>" . $x(trim($b->lang)) . "</dc:language>";
	if ($b->year > 0) {
		echo "<dc:issued>" . intval($b->year) . "</dc:issued>";
	}
	echo "<dc:format>" . $x(trim($b->filetype)) . "</dc:format>";
	echo "<dcterms:extent>" . $b->filesize . "</dcterms:extent>";

	$cleanAn = strip_tags(preg_replace('/\[[^\]]*\]/', '', $an));
	echo "\n<summary type=\"text\">" . $x($cleanAn);
	echo "\n" . $x($sq);
	echo "\n" . $x((string)($b->keywords ?? ''));
	if ($b->year > 0) {
		echo "\nГод издания: " . intval($b->year);
	}
	echo "\nФормат: " . $x(trim($b->filetype));
	echo "\nЯзык: " . $x(trim($b->lang));
	echo "\nРазмер: " . $x(formatSizeUnits($b->filesize));
	echo "\n</summary>";

	echo "\n<link rel=\"http://opds-spec.org/image/thumbnail\" href=\"" . $x("$webroot/extract_cover.php?id=" . intval($b->bookid)) . "\" type=\"image/jpeg\"/>";
	echo "\n<link rel=\"http://opds-spec.org/image\" href=\"" . $x("$webroot/extract_cover.php?id=" . intval($b->bookid)) . "\" type=\"image/jpeg\"/>";
	$ur = (trim($b->filetype) == 'fb2') ? 'fb2' : 'usr';
	$mime = opds_filetype_mime(trim($b->filetype));
	echo "\n<link href=\"" . $x("$webroot/$ur.php?id=" . intval($b->bookid)) . "\" rel=\"http://opds-spec.org/acquisition/open-access\" type=\"$mime\" />";
	echo "\n<link href=\"" . $x("$webroot/book/view/" . intval($b->bookid)) . "\" rel=\"alternate\" type=\"text/html\" title=\"Книга на сайте\" />";

	echo "</entry>\n";
}

function isValidIpOrSubnet(string $value): bool {
	if ($value === '') return true;
	if (strpos($value, '/') !== false) {
		[$ip, $prefix] = explode('/', $value, 2);
		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
			&& ctype_digit($prefix)
			&& (int)$prefix >= 0
			&& (int)$prefix <= 32;
	}
	return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
}

function ipInNetwork($ip, $range) {
	if (strpos($range, '/') === false) {
		return $ip === $range;
	}

	list($subnet, $bits) = explode('/', $range);
	$ipLong     = ip2long($ip);
	$subnetLong = ip2long($subnet);
	if ($ipLong === false || $subnetLong === false) {
		return false;
	}
	$bits = (int)$bits;
	if ($bits < 0 || $bits > 32) {
		return false;
	}
	$mask = ($bits === 0) ? 0 : (-1 << (32 - $bits));
	return (($ipLong & $mask) === ($subnetLong & $mask));
}

define('LOGIN_OK',0);
define('LOGIN_BAD_PASSWORD',1);
define('LOGIN_AGENT_MISMATCH',2);
define('LOGIN_LOCKED_FAILCOUNT',3);
define('LOGIN_IP_LOCKED',4);
define('LOGIN_ADMIN_ACCESS_ATTEMPT',5);
define('LOGIN_OPDS_BAD_PASSWORD',6);

function record_login_attempt($pdo, $username,  $outcome) {
	$stmt = $pdo->prepare("INSERT INTO login_attempts (ip_address, username, user_agent,outcome) values (?,?,?,?)");
	$stmt->execute([$_SERVER['REMOTE_ADDR'],substr($_POST['username']?? 'unknown',0, 50), 
		substr($_SERVER['HTTP_USER_AGENT'] ?? 'unavailable',0, 512), $outcome]);
	if ($outcome > 0) {
		file_put_contents(LOGIN_ATTEMPTS_LOG, '[' .date('Y-m-d H:i:s') . "]: user=$username from=".$_SERVER['REMOTE_ADDR'] . " failure code=$outcome\n", FILE_APPEND | LOCK_EX);
		error_log("Flibusta Auth Failure: user=$username from = ".$_SERVER['REMOTE_ADDR']);
	}
}

/**
 * Credentials carried by an HTTP Basic header, or [null, null].
 * The split has a limit of 2 so that a password containing ':' survives.
 */
function basic_auth_credentials() {
	$user = $_SERVER['PHP_AUTH_USER'] ?? null;
	$pass = $_SERVER['PHP_AUTH_PW'] ?? null;

	if (empty($user) && ! empty($_SERVER['HTTP_AUTHORIZATION'])) {
		$auth = explode(':', base64_decode(substr($_SERVER['HTTP_AUTHORIZATION'], 6)), 2);
		$user = $auth[0] ?? null;
		$pass = $auth[1] ?? '';
	}
	return [$user, $pass];
}

/**
 * True when this username or this client IP has too many recent failures.
 * Records the lockout itself, exactly as the form login used to do inline.
 *
 * Shared by the form login and by every HTTP Basic entry point: without this,
 * Basic auth (OPDS feeds and the direct file endpoints) would be an unthrottled
 * password-guessing channel against the same hashes the form login protects.
 */
function login_attempts_blocked($pdo, $username) {
	$stmt = $pdo->prepare("SELECT COUNT(*) cnt FROM login_attempts WHERE username = ? AND attempt_time > NOW() - INTERVAL '15 minutes' AND outcome > 0");
	$stmt->execute([$username]);
	$failed_count = $stmt->fetch();
	if ($failed_count && ($failed_count->cnt > 10)) {
		record_login_attempt($pdo, $username, LOGIN_LOCKED_FAILCOUNT);
		return true;
	}
	$stmt = $pdo->prepare("SELECT COUNT(*) cnt FROM login_attempts WHERE ip_address = ? AND attempt_time > NOW() - INTERVAL '15 minutes' AND outcome > 0");
	$stmt->execute([$_SERVER['REMOTE_ADDR']]);
	$failed_count = $stmt->fetch();
	if ($failed_count && ($failed_count->cnt > 5)) {
		record_login_attempt($pdo, $username, LOGIN_IP_LOCKED);
		return true;
	}
	return false;
}

/** How long a successfully verified Basic credential stays usable without a re-check. */
define('AUTH_CACHE_TTL', 300);

/**
 * Cache key for a credential pair.
 *
 * Keyed by an HMAC under a secret that exists only in Redis, so the keyspace never
 * reveals a username, let alone a password, and entries cannot be precomputed by
 * anyone who can read the cache.
 */
function auth_cache_key(string $user, string $pass): string {
	return 'auth:' . hash_hmac('sha256', $user . "\0" . $pass, cache_secret());
}

/** Remembers a verified credential, and notes it under the user so it can be revoked. */
function auth_cache_store(string $key, int $userId, string $username, bool $isAdmin): void {
	$r = cache_handle();
	if ($r === null) {
		return;
	}
	cache_set($key, ['user_id' => $userId, 'username' => $username, 'is_admin' => $isAdmin], AUTH_CACHE_TTL);
	try {
		$indexKey = 'auth:user:' . $userId;
		$r->sAdd($indexKey, $key);
		// Deliberately longer than the entries it tracks, refreshed on every add, so
		// the index can never expire while a live entry still points at this user.
		$r->expire($indexKey, AUTH_CACHE_TTL * 2);
	} catch (Throwable $e) {
		cache_failed($e);
	}
}

/**
 * Revokes every cached credential of a user. Must be called whenever the password,
 * the role or the account itself changes - see user_security_changed().
 */
function auth_cache_invalidate_user(int $userId): void {
	$r = cache_handle();
	if ($r === null) {
		return;
	}
	try {
		$indexKey = 'auth:user:' . $userId;
		$keys = $r->sMembers($indexKey);
		if ($keys) {
			$r->del($keys);
		}
		$r->del($indexKey);
	} catch (Throwable $e) {
		cache_failed($e);
	}
}

/**
 * Verify HTTP Basic credentials, honouring the lockout counters.
 *
 * OPDS readers send Basic auth on every single request and never keep a session,
 * so this used to run two lockout COUNTs, a users lookup and a bcrypt verify for
 * each feed page and each book an e-reader fetched. A verified pair is therefore
 * remembered for AUTH_CACHE_TTL seconds.
 *
 * Only successes are cached, never failures, so the lockout counters still see
 * every wrong password. The accepted trade-off is the other direction: a lockout
 * that starts *after* a successful verification does not interrupt that client
 * until its cached entry expires.
 */
function basic_auth_ok($pdo, $user, $pass) {
	if (empty($user) || empty($pass)) {
		return false;
	}
	$cacheKey = auth_cache_key((string)$user, (string)$pass);
	if (cache_get($cacheKey) !== null) {
		return true;
	}
	if (login_attempts_blocked($pdo, $user)) {
		sleep(2);
		return false;
	}
	$stmt = $pdo->prepare("SELECT id, username, is_admin, password_hash FROM users WHERE username = ?");
	$stmt->execute([$user]);
	$userData = $stmt->fetch();
	if ($userData && password_verify($pass, $userData->password_hash)) {
		auth_cache_store($cacheKey, (int)$userData->id, (string)$userData->username, (bool)$userData->is_admin);
		return true;
	}
	return false;
}

/**
 * Everything that must be dropped when a user's password, role or account changes.
 *
 * Authorisation is decided from $_SESSION['is_admin'], written once at log-in, and
 * from cached Basic credentials - so a demoted admin would otherwise keep /service,
 * /users and /addbook for the life of a session, which is up to a year for a
 * trusted-network client. Their cached preferences go too, since the account they
 * describe may no longer exist.
 *
 * $keepSessionId spares one session: a user changing their own password stays
 * logged in here while being logged out everywhere else.
 */
function user_security_changed(int $userId, ?string $keepSessionId = null): void {
	if ($userId <= 0) {
		return;
	}
	session_store()->deleteUserSessions($userId, $keepSessionId);
	auth_cache_invalidate_user($userId);
	cache_del("user:$userId:last_book");
	user_prefs_invalidate($userId);
	user_favs_invalidate($userId);
}

function checkLogin($pdo, $minAdmin = false, $webroot= '') {
	$userIp = $_SERVER['REMOTE_ADDR'];
	if ((TRUSTED_NET != '')  && ipInNetwork($userIp,TRUSTED_NET) && !$minAdmin)
		return ;  // client  on trusted network, access grunted

	if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] != $_SERVER['HTTP_USER_AGENT']) {
		record_login_attempt($pdo,$_SESSION['username'] ?? 'Not known', LOGIN_AGENT_MISMATCH);
		$_SESSION = array();
		session_destroy();
		http_response_code(403);
		die("Session has been terminated for security reasons.");
	}

	if ($minAdmin && empty($_SESSION['is_admin'])) {
		record_login_attempt($pdo,$_SESSION['username'] ?? 'Not known', LOGIN_ADMIN_ACCESS_ATTEMPT);
		http_response_code(401);
		die("Access denied.");
	}
	if (isset($_SESSION['user_id'])) {
		session_touch($pdo, $webroot);
		return; // user is logged in , access grunted
	}
	if (checkRememberMe($pdo,$webroot)) {
		session_touch($pdo, $webroot);
		return;
	}
	http_response_code(303); //redirect to login
	header("Location: ". $webroot."/login.php");
	// Stop here: without the exit the caller carried on and rendered the whole
	// protected page into the redirect's body, so any client that does not
	// follow redirects (curl, a feed reader, a scraper) read it in full.
	exit;
}

/**
 * Idle-timeout bookkeeping for a logged-in, off-trusted-network session.
 *
 * PHP sends the session cookie only when a session is created, so without this the
 * browser dropped it a fixed time after log-in, even mid-reading. Here the cookie is
 * re-sent with a fresh expiry, making the limit "this long without a page view":
 * SESSION_TTL for readers, ADMIN_SESSION_TTL for admins. Both the session write and
 * the header happen at most every SESSION_TOUCH_INTERVAL seconds.
 *
 * An admin idle for longer than ADMIN_SESSION_TTL is logged out here. That device's
 * remember-me token goes too, or checkRememberMe() would log them straight back in.
 */
const SESSION_TOUCH_INTERVAL = 300;

function session_touch($pdo, $webroot) {
	// Trusted-network clients keep their long-lived cookie and no idle limit;
	// checkLogin() lets admins on admin pages through to here as well.
	if (TRUSTED_NET != '' && ipInNetwork($_SERVER['REMOTE_ADDR'] ?? '', TRUSTED_NET)) {
		return;
	}
	$now = time();
	$is_admin = !empty($_SESSION['is_admin']);
	$last_seen = isset($_SESSION['last_seen']) ? (int)$_SESSION['last_seen'] : 0;

	if ($is_admin && $last_seen > 0 && $now - $last_seen > ADMIN_SESSION_TTL) {
		if (!empty($_COOKIE['flibusta_remember_me'])) {
			$selector = explode(':', (string)$_COOKIE['flibusta_remember_me'])[0];
			$pdo->prepare("DELETE FROM user_tokens WHERE selector = ?")->execute([$selector]);
			clearRememberMeToken($webroot);
		}
		$_SESSION = array();
		session_destroy();
		http_response_code(303);
		header("Location: " . $webroot . "/login.php?expired=1");
		exit;
	}

	// Sessions from before this existed have no last_seen and count as fresh.
	if ($now - $last_seen < SESSION_TOUCH_INTERVAL) {
		return;
	}
	// An empty value would make setcookie() delete the cookie instead.
	if (session_id() === '') {
		return;
	}
	$_SESSION['last_seen'] = $now;
	$params = session_get_cookie_params();
	setcookie(session_name(), session_id(), [
		'expires'  => $now + ($is_admin ? ADMIN_SESSION_TTL : SESSION_TTL),
		'path'     => $params['path'],
		'domain'   => $params['domain'],
		'secure'   => $params['secure'],
		'httponly' => $params['httponly'],
		'samesite' => $params['samesite'],
	]);
}

function checkOPDSLogin($pdo) {
	$userIp = $_SERVER['REMOTE_ADDR'];
	if ((TRUSTED_NET != '')  && ipInNetwork($userIp,TRUSTED_NET))
		return ;  // client on trusted network, access grunted

	[$user, $pass] = basic_auth_credentials();
	if (basic_auth_ok($pdo, $user, $pass)) {
		return;
	}

	if (empty($user)) {
		error_log("OPDS Auth failure: empty user from $userIp");
	} else {
		record_login_attempt($pdo,$user, LOGIN_OPDS_BAD_PASSWORD);
	}

	header('WWW-Authenticate: Basic realm="My OPDS Library"');
	header('HTTP/1.0 401 Unauthorized');
	echo "<xml version='1.0' encoding='UTF-8' ?>
	      <error>
		    <message>Authenitcation required</message>
		  </error>";
	exit;
}

/**
 * Access check for the direct file endpoints — fb2.php, usr.php,
 * extract_cover.php, extract_author.php. They are reached both by the browser
 * (session cookie) and by OPDS readers following acquisition / thumbnail links
 * (HTTP Basic), so accept either, plus the trusted network and a remember-me
 * cookie. Dies with 401 when none applies.
 *
 * The caller must have started the session before calling this.
 */
function checkFileAccess($pdo, $webroot = '') {
	if ((TRUSTED_NET != '') && ipInNetwork($_SERVER['REMOTE_ADDR'] ?? '', TRUSTED_NET)) {
		return;
	}
	if (isset($_SESSION['user_id']) && intval($_SESSION['user_id']) > 0) {
		return;
	}
	if (checkRememberMe($pdo, $webroot)) {
		return;
	}

	[$user, $pass] = basic_auth_credentials();
	if (basic_auth_ok($pdo, $user, $pass)) {
		return;
	}
	if (! empty($user)) {
		record_login_attempt($pdo, $user, LOGIN_OPDS_BAD_PASSWORD);
	}

	header('WWW-Authenticate: Basic realm="My OPDS Library"');
	http_response_code(401);
	die('Authentication required.');
}

function isAdminPath($url) {
	return ($url !== null &&  ($url->mod === 'service' || $url->mod === 'users' || $url->mod === 'addbook'));
}

function login($pdo, $username, $password, $webroot,$set_remember_me) {

	if (rand(0,100) < 2) {
		cleanupUserMgmtTables($pdo);
	}
	if (login_attempts_blocked($pdo, $username)) {
		sleep(2);
		return false;
	}

	$stmt = $pdo->prepare("SELECT id,password_hash, is_admin from users WHERE username = ?");
	$stmt-> execute([$username]);

	$user = $stmt->fetch();

	if ($user && password_verify($password, $user->password_hash)) {
		record_login_attempt($pdo, $username, LOGIN_OK);
		session_regenerate_id(true); // L1: prevent session fixation on login
		$_SESSION['user_id'] = $user->id;
		$_SESSION['username'] = $username;
		$_SESSION['is_admin'] = (bool) $user->is_admin;
		$_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
		$_SESSION['login_ip'] = $_SERVER['REMOTE_ADDR'];
		// TODO fill in favorites
		if ($set_remember_me) {
			createRememberMeToken($pdo, $user->id, $webroot);
		} else {
			clearRememberMeToken($webroot);
		}
		return true;
	}
	record_login_attempt($pdo, $username, LOGIN_BAD_PASSWORD);
	return false;
}

function get_login_redirect($pdo, $user_id, $webroot) {
	$base   = $webroot ?: '/';
	$prefix = rtrim($webroot, '/');
	try {
		$stmt = $pdo->prepare("SELECT login_redirect, last_book FROM user_settings WHERE user_id = ?");
		$stmt->execute([$user_id]);
		$row = $stmt->fetch(PDO::FETCH_OBJ);
	} catch (Exception $e) {
		return $base;
	}
	$pref = $row ? $row->login_redirect : null;
	if ($pref === 'genres') {
		return $prefix . '/genres/';
	}
	if ($pref === 'favorites') {
		$stmt = $pdo->prepare("SELECT 1 FROM fav WHERE user_id = ? LIMIT 1");
		$stmt->execute([$user_id]);
		if ($stmt->fetch()) {
			return $prefix . '/fav/';
		}
	}
	if ($pref === 'last_book' && $row && !empty($row->last_book) && intval($row->last_book) > 0) {
		return $prefix . '/book/view/' . intval($row->last_book);
	}
	return $base;
}

/**
 * A user's personal hidden-genre list, as an array of ints.
 *
 * Now part of user_prefs(), which is read through the cache and dropped by every
 * writer; still never kept in $_SESSION, where a per-device copy would go stale
 * after a save somewhere else.
 */
function get_excluded_genres($pdo, $user_id) {
	return user_prefs($pdo, intval($user_id))->excluded_genres;
}

function cleanupUserMgmtTables($pdo) {
	$pdo->query("DELETE FROM login_attempts  WHERE attempt_time < NOW() - INTERVAL '30 days'");
	// Session housekeeping belongs to whichever backend holds them. On Redis this
	// only tidies index entries - expiry there is the TTL's job, and unlike this
	// sweep it does not cut trusted-network sessions off after two days.
	session_store()->deleteIdle(2 * 86400);
	$pdo->query("DELETE FROM user_tokens WHERE expires_at < NOW()");
	$pdo->query("VACUUM ANALYZE login_attempts");
	$pdo->query("VACUUM ANALYZE user_tokens");
}

function createRememberMeToken($pdo, $userId, $webroot) {
	$selector = bin2hex(random_bytes(6));
	$validator = bin2hex(random_bytes(32));
	$expires = date('Y-m-d H:i:s', strtotime('+30 days'));

	$tokenHash = hash('sha256',$validator);
	$stmt = $pdo->prepare("INSERT INTO user_tokens(selector, token_hash, user_id, expires_at) values(?,?,?,?)");
	$stmt->execute([$selector, $tokenHash, $userId, $expires]);

	$cookieValue = $selector.':'.$validator;
	setcookie('flibusta_remember_me',
				$cookieValue,
				['expires' => time() + (86400 *30),
				'path' => $webroot != "" ? $webroot : "/",
                // Same rule as the session cookie: Secure unless the operator
                // explicitly opted into plain HTTP, otherwise remember-me is
                // silently dead on an HTTP deployment.
                'secure' => ADMIN_ACCESS_BY_HTTPS,
                'httponly' => true,
                'samesite' => 'Lax'
				]
	);
}

function checkRememberMe($pdo, $webroot) {
	if (empty($_SESSION['user_id']) && ! empty($_COOKIE['flibusta_remember_me'])) {
		$parts = explode(':', $_COOKIE['flibusta_remember_me']);
		if (count($parts) !== 2) {
			clearRememberMeToken($webroot);
			return false;
		}

		list($selector, $validator) = $parts;

		$stmt = $pdo->prepare("SELECT t.id, t.token_hash, t.user_id, u.username, u.is_admin FROM user_tokens t
		JOIN users u ON t.user_id = u.id
		WHERE t.selector = ? AND t.expires_at > NOW()");
		$stmt->execute([$selector]);
		$tokenData = $stmt->fetch();
		// NB: ATTR_DEFAULT_FETCH_MODE is FETCH_OBJ, so this row is an object —
		// the old array access raised "Cannot use object of type stdClass as
		// array" and made every remember-me login fail with a 500.
		if ($tokenData && hash_equals($tokenData->token_hash, hash('sha256',$validator))) {
			session_regenerate_id(true); // L1: prevent session fixation on remember-me login
			$_SESSION['user_id'] = $tokenData->user_id;
			$_SESSION['username'] = htmlspecialchars($tokenData->username);
			$_SESSION['is_admin'] = (bool) $tokenData->is_admin;
			$_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
			$pdo->prepare("DELETE FROM user_tokens WHERE id = ?")->execute([$tokenData->id]);
			createRememberMeToken($pdo,$tokenData->user_id,$webroot);
			return true;
		}
		clearRememberMeToken($webroot);
	}
	return false;
}

function clearRememberMeToken($webroot) {
	setcookie('flibusta_remember_me','', time() - 7200, $webroot != "" ? $webroot : "/");
}

function fetchMissingBook(int $id, string $ext): ?string {
	if (!FLIBUSTA_MISSING_BOOK_DOWNLOAD || FLIBUSTA_URL === '') {
		return null;
	}
	$localPath = BOOK_CACHE_PATH . $id . '.' . $ext;
	if (file_exists($localPath)) {
		diskcache_used($localPath);
		return $localPath;
	}

	$lockPath = LOCKS_PATH . 'book_' . $id . '_' . $ext . '.lock';
	$lockFh = fopen($lockPath, 'c');
	if ($lockFh === false) {
		return null;
	}
	flock($lockFh, LOCK_EX);

	try {
		if (file_exists($localPath)) {
			return $localPath;
		}

		$url = FLIBUSTA_URL . '/b/' . $id . '/' . $ext;
		$tmpPath = CACHE_TMP_PATH . 'book_' . $id . '_' . uniqid();

		$ch = curl_init($url);
		$fh = fopen($tmpPath, 'wb');
		curl_setopt_array($ch, [
			CURLOPT_FILE           => $fh,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_FAILONERROR    => true,
		]);
		$ok        = curl_exec($ch);
		$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$finalUrl  = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
		$contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
		fclose($fh);
		if (!$ok || $httpCode !== 200 || !file_exists($tmpPath) || filesize($tmpPath) < 100) {
			@unlink($tmpPath);
			error_log("fetchMissingBook: failed to download book $id.$ext from $url (HTTP $httpCode)");
			return null;
		}

		// The mirror answers "not available" with an ordinary HTML page and HTTP
		// 200, which passed every check above and was then cached in
		// BOOK_CACHE_PATH under the book's own name - so the reader was served
		// a web page as the book, for good. Reject markup unless the book really
		// is html; the fb2 sniff below is separate because fb2 is XML.
		if (!in_array($ext, ['html', 'htm'], true)) {
			$head = (string)@file_get_contents($tmpPath, false, null, 0, 512);
			$looksLikeHtml = stripos($contentType, 'text/html') === 0
				|| preg_match('/^\s*(<!doctype\s+html|<html[\s>])/i', $head) === 1;
			if ($looksLikeHtml) {
				@unlink($tmpPath);
				error_log("fetchMissingBook: $url returned an HTML page rather than book $id.$ext"
					. " (content-type: $contentType) - not caching it");
				return null;
			}
		}

		// For fb2: the server may redirect to a .fb2.zip — extract the fb2 entry directly.
		if ($ext === 'fb2' && str_ends_with(strtolower(parse_url($finalUrl, PHP_URL_PATH) ?? ''), '.zip')) {
			$zip = new ZipArchive();
			if ($zip->open($tmpPath) !== true) {
				@unlink($tmpPath);
				error_log("fetchMissingBook: downloaded file for book $id is not a valid zip");
				return null;
			}
			$foundName = null;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = $zip->getNameIndex($i);
				if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'fb2') {
					$foundName = $name;
					break;
				}
			}
			if ($foundName === null) {
				$zip->close();
				@unlink($tmpPath);
				error_log("fetchMissingBook: no fb2 entry found in downloaded zip for book $id");
				return null;
			}
			// Through a second staging file, so the cached fb2 appears in one rename.
			$tmpFb2 = $tmpPath . '.fb2';
			$srcStream = $zip->getStream($foundName);
			$dstFh = fopen($tmpFb2, 'wb');
			stream_copy_to_stream($srcStream, $dstFh);
			fclose($srcStream);
			fclose($dstFh);
			$zip->close();
			@unlink($tmpPath);
			if (!rename($tmpFb2, $localPath)) {
				@unlink($tmpFb2);
				return null;
			}
			diskcache_added((int)filesize($localPath));
			return $localPath;
		}

		if (!rename($tmpPath, $localPath)) {
			@unlink($tmpPath);
			return null;
		}
		diskcache_added((int)filesize($localPath));
		return $localPath;
	} finally {
		flock($lockFh, LOCK_UN);
		fclose($lockFh);
	}
}

/**
 * Locate a book's file and make it readable.
 *
 * Resolves the outer archive from book_zip, pre-extracts a one-book inner zip
 * into BOOK_CACHE_PATH and falls back to downloading from the mirror, so
 * that afterwards the caller can read either BOOK_CACHE_PATH<id>.<ext> or
 * the returned open ZipArchive. This is the lookup that modules/book/index.php
 * used to carry twice (once per branch) and that the /book/content route needs
 * as well.
 *
 * Returns null when the book cannot be located at all, otherwise
 * ['status' => 'ok'|'archive_error', 'zip' => ZipArchive|null, 'dbFilename' => ?string].
 */
function book_open_source($dbh, int $id, string $ext): ?array {
	$usr = ($ext === 'fb2') ? 0 : 1;
	$zipName = book_zip_filename($dbh, $id, $usr);

	$meta = book_meta($dbh, $id);
	$dbFilename = ($meta && $meta->filename !== null && $meta->filename !== '') ? $meta->filename : null;

	if ($zipName === '') {
		// Not covered by any local archive — try the configured mirror. The
		// renderers then read the downloaded file from BOOK_CACHE_PATH, so an
		// unopened ZipArchive is handed back, exactly as this branch did before.
		if (fetchMissingBook($id, $ext) === null) {
			return null;
		}
		return ['status' => 'ok', 'zip' => null, 'dbFilename' => $dbFilename];
	}

	// Pre-extract any inner zip so the file is ready in BOOK_CACHE_PATH before
	// it is needed. libfilename may hold the real name (e.g. Olga_Gromyiko.fb2.zip).
	$innerZipName = ($dbFilename && strtolower(pathinfo($dbFilename, PATHINFO_EXTENSION)) === 'zip')
		? $dbFilename
		: $id . '.' . $ext . '.zip';
	resolve_inner_zip_book($zipName, $id, $innerZipName, $ext);

	$zip = new ZipArchive();
	if ($zip->open($zipName) !== true) {
		error_log("book_open_source: cannot open archive {$zipName} for book $id");
		return ['status' => 'archive_error', 'zip' => null, 'dbFilename' => $dbFilename];
	}
	return ['status' => 'ok', 'zip' => $zip, 'dbFilename' => $dbFilename];
}

/**
 * Where an fb2 book can be STREAMED from, for XMLReader: its extracted copy in
 * BOOK_CACHE_PATH (mirror download, inner zip), or its entry in the library
 * archive as a zip:// URI that inflates on the fly. Neither loads the file into
 * memory, which is what lets the reader view and the illustration endpoint
 * handle an fb2 of any size.
 *
 * @return array{uri:?string, error:?string} error is a ready-to-show HTML notice
 */
function fb2_stream_uri($dbh, int $bid): array {
	$src = book_open_source($dbh, $bid, 'fb2');
	if ($src === null) {
		return ['uri' => null, 'error' => '<b>Не удалось открыть книгу № ' . $bid
			. ', вероятно zip файл с книгой отсутствует</b>'];
	}
	if ($src['status'] !== 'ok') {
		return ['uri' => null, 'error' => '<b>Не удалось открыть архив с книгой</b>'];
	}
	$zip = $src['zip'];

	$local = BOOK_CACHE_PATH . $bid . '.fb2';
	if (is_file($local)) {
		if ($zip !== null) {
			$zip->close();
		}
		diskcache_used($local);
		return ['uri' => $local, 'error' => null];
	}

	$unreadable = ['uri' => null, 'error' => '<b>Не удается прочесть файл в ZIP архиве</b>'];
	if ($zip === null) {
		return $unreadable;
	}
	$dbFilename = $src['dbFilename'];
	$entry = ($dbFilename && strtolower(pathinfo($dbFilename, PATHINFO_EXTENSION)) === 'fb2')
		? $dbFilename
		: $bid . '.fb2';
	$found = $zip->locateName($entry) !== false;
	$archive = realpath($zip->filename);
	$zip->close();
	if (!$found || $archive === false) {
		return $unreadable;
	}
	return ['uri' => 'zip://' . $archive . '#' . $entry, 'error' => null];
}

/**
 * Opens an fb2 stream for XMLReader. PARSEHUGE because an illustration is one
 * base64 text node that easily exceeds libxml's default 10 MB node limit; NONET so
 * a DOCTYPE in an untrusted book cannot make the server fetch anything.
 */
function fb2_open_reader(string $uri): ?XMLReader {
	$reader = new XMLReader();
	if (!@$reader->open($uri, null, LIBXML_PARSEHUGE | LIBXML_NONET | LIBXML_COMPACT)) {
		return null;
	}
	return $reader;
}

/** The book-local target of an fb2 <image>/<a> href (xlink namespace, any prefix), without '#'. */
function fb2_local_href(DOMElement|XMLReader $n): string {
	$href = $n instanceof DOMElement
		? $n->getAttributeNS('http://www.w3.org/1999/xlink', 'href')
		: (string)$n->getAttributeNs('href', 'http://www.w3.org/1999/xlink');
	return str_starts_with($href, '#') ? substr($href, 1) : '';
}

/** Cache directory of one fb2 book's extracted illustrations (an eviction unit). */
function fb2_image_dir(int $bid): string {
	return BOOK_CACHE_PATH . 'fb2img/' . $bid . '/';
}

/* ===================================================================== caches
 *
 * Library content (the lib* tables and book_zip) only changes when a dump is
 * imported, the archives are rescanned or a book is added locally, yet the same
 * handful of rows is re-read on every page view, every download and every cover.
 * The helpers below put that behind the optional Redis cache, keyed by a library
 * generation that those three operations bump - so nothing has to hunt down
 * individual entries, and an installation without Redis keeps working unchanged
 * (each helper still memoises per request).
 *
 * User-owned data is a different matter and is NOT cached here, with two narrow
 * exceptions carrying their own invalidation: user_prefs() and user_favs().
 */

/** How long cached library content lives; the generation makes it stale sooner. */
define('BOOK_CACHE_TTL', 7 * 86400);

/**
 * Everything about a book that the pages, the download endpoints and the readers
 * need: the libbook row plus its annotation, its stored file name and its first
 * author.
 *
 * Replaces both `SELECT b.*` (whose md5 bytea column comes back as a stream that
 * cannot be cached) and the seven-way LEFT JOIN that fb2.php used to run just to
 * build a download file name - that join multiplied the row out across every genre,
 * series and author of the book and then kept the first row.
 *
 * Returns null for an unknown id; the miss itself is remembered briefly so that a
 * scan of made-up ids cannot turn into a query each.
 */
function book_meta($dbh, int $id): ?object {
	static $memo = [];
	if ($id <= 0) {
		return null;
	}
	if (array_key_exists($id, $memo)) {
		return $memo[$id];
	}

	$key = book_cache_key((string)$id);
	$row = cache_get($key);
	if ($row === null) {
		$stmt = $dbh->prepare("SELECT b.bookid, b.filesize, b.\"time\", b.title, b.title1, b.lang,
				b.filetype, b.year, b.deleted, b.fileauthor, b.keywords,
				encode(b.md5, 'hex') md5hex,
				(SELECT Body FROM libbannotations WHERE BookId = b.bookid LIMIT 1) body,
				(SELECT filename FROM libfilename WHERE BookId = b.bookid LIMIT 1) filename,
				(SELECT CONCAT(an.LastName, ' ', an.FirstName)
					FROM libavtor a JOIN libavtorname an USING(AvtorId)
					WHERE a.BookId = b.bookid ORDER BY a.pos LIMIT 1) author_name
			FROM libbook b WHERE b.bookid = :id LIMIT 1");
		$stmt->bindValue(":id", $id, PDO::PARAM_INT);
		$stmt->execute();
		$row = $stmt->fetch(PDO::FETCH_OBJ);
		if ($row) {
			cache_set($key, $row, BOOK_CACHE_TTL);
		} else {
			// Remember the miss too, but only briefly: a walk over made-up ids should
			// not cost a query each, while a book that appears later must show up
			// without waiting a week.
			$row = false;
			cache_set($key, false, 600);
		}
	}
	$memo[$id] = ($row === false) ? null : $row;
	return $memo[$id];
}

/**
 * The archive holding a book, or '' when none does.
 *
 * Answered from the generated index file (see zipindex.php), which every
 * deployment has, with the book_zip table as the fallback until the first rescan
 * after an upgrade.
 */
function book_zip_filename($dbh, int $id, int $usr): string {
	include_once(__DIR__ . '/zipindex.php');
	$fromIndex = zip_index_lookup($id, $usr);
	if ($fromIndex !== null) {
		return book_zip_resolve_path($fromIndex);
	}

	static $warned = false;
	if (!$warned) {
		error_log('Flibusta: no zip index yet, resolving archives from book_zip - run "Сканирование ZIP" to build it.');
		$warned = true;
	}
	$stmt = $dbh->prepare("SELECT filename FROM book_zip WHERE ? BETWEEN start_id AND end_id AND usr = ?");
	$stmt->execute([$id, $usr]);
	$row = $stmt->fetch();
	return $row ? book_zip_resolve_path((string)$row->filename) : '';
}

/**
 * Turns a stored archive name into a path that can be opened.
 *
 * Current scans store the full path (/libraries/flibusta/..., /libraries/local/...), but rows
 * written by the retired tools/app_update_zip_list.php hold a bare file name, and an
 * installation that has not rescanned since the upgrade still serves those - through
 * the generated index, which build_zip_index.php copies straight out of the table.
 * A bare name reaches realpath() and ZipArchive::open() as a relative path and fails
 * everywhere at once, so resolve it here, in the one place every caller goes through.
 */
function book_zip_resolve_path(string $name): string {
	if ($name === '' || strpos($name, '/') !== false) {
		return $name;
	}
	static $warned = false;
	if (!$warned) {
		error_log("Flibusta: archive index holds bare file names ('$name') - resolving them against "
			. LIBRARY_PATH . ', ' . LOCAL_LIBRARY_PATH . ' and ' . DAILY_LIBRARY_PATH
			. '; run "Сканирование ZIP" to rebuild it.');
		$warned = true;
	}
	foreach ([LIBRARY_PATH, LOCAL_LIBRARY_PATH, DAILY_LIBRARY_PATH] as $dir) {
		if (is_file($dir . $name)) {
			return $dir . $name;
		}
	}
	return LIBRARY_PATH . $name;
}

/**
 * The entry inside an fb2 archive that holds this book, or null when none does.
 *
 * Flibusta's fb2 archives name every entry "<id>.fb2"; the original file name that
 * libfilename carries belongs to usr archives (there the entries really are
 * Author_Title.rar and friends). Trusting libfilename for fb2 therefore names a
 * non-existent entry, so ask the archive which of the candidates it actually has.
 *
 * Returns null when neither candidate is present - including the case where the
 * libfilename value names an inner zip, which the caller unpacks instead.
 */
function fb2_archive_entry(string $zipPath, int $id, ?string $dbFilename): ?string {
	$zip = new ZipArchive();
	if ($zip->open($zipPath) !== true) {
		error_log("Flibusta: cannot open archive $zipPath for book $id");
		return null;
	}
	try {
		foreach ([$id . '.fb2', $dbFilename] as $candidate) {
			if ($candidate !== null && $candidate !== '' && $zip->locateName($candidate) !== false) {
				return $candidate;
			}
		}
		return null;
	} finally {
		$zip->close();
	}
}

/**
 * Authors, genres and series of a book - the badges on the info card.
 *
 * @return array{authors: list<object>, genres: list<object>, series: list<object>}
 */
function book_header_lists($dbh, int $id): array {
	static $memo = [];
	if (isset($memo[$id])) {
		return $memo[$id];
	}
	$lists = cache_remember(book_cache_key('hdr:' . $id), BOOK_CACHE_TTL, static function () use ($dbh, $id) {
		$authors = $dbh->prepare("SELECT AvtorId, LastName, FirstName, nickname, middlename, File FROM libavtor a
			LEFT JOIN libavtorname USING(AvtorId)
			LEFT JOIN libapics USING(AvtorId)
			WHERE a.BookId = :id");
		$authors->bindValue(":id", $id, PDO::PARAM_INT);
		$authors->execute();

		$genres = $dbh->prepare("SELECT GenreId, GenreDesc FROM libgenre
			JOIN libgenrelist USING(GenreId)
			WHERE BookId = :id");
		$genres->bindValue(":id", $id, PDO::PARAM_INT);
		$genres->execute();

		$series = $dbh->prepare("SELECT SeqId, SeqName, SeqNumb FROM libseq
			JOIN libseqname USING(SeqId)
			WHERE BookId = :id");
		$series->bindValue(":id", $id, PDO::PARAM_INT);
		$series->execute();

		return [
			'authors' => $authors->fetchAll(PDO::FETCH_OBJ),
			'genres'  => $genres->fetchAll(PDO::FETCH_OBJ),
			'series'  => $series->fetchAll(PDO::FETCH_OBJ),
		];
	});
	$memo[$id] = is_array($lists) ? $lists : ['authors' => [], 'genres' => [], 'series' => []];
	return $memo[$id];
}

/** Flibusta's own comments on a book. */
function book_reviews($dbh, int $id): array {
	return cache_remember(book_cache_key('rev:' . $id), BOOK_CACHE_TTL, static function () use ($dbh, $id) {
		$stmt = $dbh->prepare("SELECT name, text FROM libreviews WHERE bookid = :id ORDER BY time");
		$stmt->bindValue(":id", $id, PDO::PARAM_INT);
		$stmt->execute();
		return $stmt->fetchAll(PDO::FETCH_OBJ);
	}) ?: [];
}

/**
 * A user's preferences, including their hidden-genre list.
 *
 * These are read on hot pages - book_view_mode on every book page,
 * author_default_tab on every author page, the hidden genres on every listing -
 * and change only from the settings page.
 *
 * This does NOT contradict the rule that settings are never cached in $_SESSION:
 * that rule exists because a session is per device and long-lived, so a copy there
 * goes stale the moment the user saves on another device. There is one shared copy
 * here, and every writer deletes it, so all devices see a change on their next
 * request. last_book is deliberately absent - it is written on every book view and
 * read only at log-in, so the DB stays its only home.
 */
function user_prefs($dbh, int $userId): object {
	if ($userId <= 0) {
		return (object)['login_redirect' => null, 'author_default_tab' => null,
			'book_view_mode' => null, 'theme' => null, 'excluded_genres' => []];
	}
	// Request-scope memo kept in a global, not a function static, so that
	// user_prefs_invalidate() can clear it too - a save and the re-render that
	// follows happen in the same request.
	if (isset($GLOBALS['__flibusta_prefs'][$userId])) {
		return $GLOBALS['__flibusta_prefs'][$userId];
	}

	$prefs = cache_remember("user:$userId:prefs", 86400, static function () use ($dbh, $userId) {
		try {
			$stmt = $dbh->prepare("SELECT login_redirect, author_default_tab, book_view_mode, theme
				FROM user_settings WHERE user_id = ?");
			$stmt->execute([$userId]);
			$row = $stmt->fetch(PDO::FETCH_OBJ);

			$genres = [];
			$gstmt = $dbh->prepare("SELECT genreid FROM user_excluded_genres WHERE user_id = ? ORDER BY genreid");
			$gstmt->execute([$userId]);
			while ($g = $gstmt->fetch()) {
				// The single point of origin that makes it safe for callers to inline
				// these ids into an SQL IN (...) list.
				$genres[] = (int)$g->genreid;
			}

			return (object)[
				'login_redirect'     => $row->login_redirect ?? null,
				'author_default_tab' => $row->author_default_tab ?? null,
				'book_view_mode'     => $row->book_view_mode ?? null,
				'theme'              => $row->theme ?? null,
				'excluded_genres'    => $genres,
			];
		} catch (Exception $e) {
			// Fail open: a broken preference must never break browsing.
			error_log('Flibusta: user preferences read failed: ' . $e->getMessage());
			return null;
		}
	});

	if (!is_object($prefs)) {
		$prefs = (object)['login_redirect' => null, 'author_default_tab' => null,
			'book_view_mode' => null, 'theme' => null, 'excluded_genres' => []];
	}
	$GLOBALS['__flibusta_prefs'][$userId] = $prefs;
	return $prefs;
}

/** Drops the cached preferences after a save. */
function user_prefs_invalidate(int $userId): void {
	unset($GLOBALS['__flibusta_prefs'][$userId]);
	cache_del("user:$userId:prefs");
}

const THEMES = ['auto', 'light', 'dark'];

/**
 * Colour theme for this request: the user's choice from Настройки, 'auto' for
 * anonymous visitors. `?? 'auto'` also covers prefs cached before the theme
 * column existed.
 */
function current_theme($dbh): string {
	$theme = 'auto';
	if (!empty($_SESSION['user_id'])) {
		$theme = user_prefs($dbh, (int)$_SESSION['user_id'])->theme ?? 'auto';
	}
	return in_array($theme, THEMES, true) ? $theme : 'auto';
}

/**
 * Inline <head> script that sets data-bs-theme on <html> before first paint.
 * 'auto' follows the OS setting and tracks changes to it; the settings page calls
 * flibustaSetTheme() after a save, because the head of that page was already sent.
 */
function theme_head_script(string $theme): string {
	$theme = in_array($theme, THEMES, true) ? $theme : 'auto';
	return <<< __HTML
<script>
(function () {
	var pref = '$theme', mq = window.matchMedia('(prefers-color-scheme: dark)');
	function apply() {
		document.documentElement.setAttribute('data-bs-theme',
			pref === 'auto' ? (mq.matches ? 'dark' : 'light') : pref);
	}
	window.flibustaSetTheme = function (p) { pref = p; apply(); };
	apply();
	mq.addEventListener('change', function () { if (pref === 'auto') apply(); });
})();
</script>

__HTML;
}

/**
 * A user's favorites as lookup maps: ['books' => [id => true], 'authors' => ...,
 * 'series' => ...].
 *
 * Listing pages render ten book cards, and each card used to ask the DB whether
 * that one book was a favorite. One query for the whole list replaces all of them,
 * and with Redis even that one goes away.
 */
function user_favs($dbh, int $userId): array {
	$empty = ['books' => [], 'authors' => [], 'series' => []];
	if ($userId <= 0) {
		return $empty;
	}
	// A global, not a function static, so user_favs_invalidate() can clear it
	// within the request that toggled a favorite.
	if (isset($GLOBALS['__flibusta_favs'][$userId])) {
		return $GLOBALS['__flibusta_favs'][$userId];
	}

	$favs = cache_remember("user:$userId:fav", 86400, static function () use ($dbh, $userId) {
		try {
			$stmt = $dbh->prepare("SELECT bookid, avtorid, seqid FROM fav WHERE user_id = ?");
			$stmt->execute([$userId]);
			$out = ['books' => [], 'authors' => [], 'series' => []];
			while ($row = $stmt->fetch()) {
				if (!empty($row->bookid)) {
					$out['books'][(int)$row->bookid] = true;
				}
				if (!empty($row->avtorid)) {
					$out['authors'][(int)$row->avtorid] = true;
				}
				if (!empty($row->seqid)) {
					$out['series'][(int)$row->seqid] = true;
				}
			}
			return $out;
		} catch (Exception $e) {
			error_log('Flibusta: favorites read failed: ' . $e->getMessage());
			return null;
		}
	});

	$GLOBALS['__flibusta_favs'][$userId] = is_array($favs) ? $favs : $empty;
	return $GLOBALS['__flibusta_favs'][$userId];
}

/** Drops the cached favorites after any change to a user's fav rows. */
function user_favs_invalidate(int $userId): void {
	unset($GLOBALS['__flibusta_favs'][$userId]);
	cache_del("user:$userId:fav");
}

function resolve_inner_zip_book(string $outerZipPath, int $bookId, string $innerZipName, string $ext): ?string {
	$localPath = BOOK_CACHE_PATH . $bookId . '.' . $ext;
	if (file_exists($localPath)) {
		diskcache_used($localPath);
		return $localPath;
	}

	// Quick check: does the outer zip contain the inner zip entry at all?
	$outerZip = new ZipArchive();
	if ($outerZip->open($outerZipPath) !== true) {
		return null;
	}
	if ($outerZip->locateName($innerZipName) === false) {
		$outerZip->close();
		return null;
	}
	$outerZip->close();

	// Acquire per-book exclusive lock (file created on demand, no pre-creation needed)
	$lockPath = LOCKS_PATH . 'book_' . $bookId . '_' . $ext . '.lock';
	$lockFh = fopen($lockPath, 'c');
	if ($lockFh === false) {
		return null;
	}
	flock($lockFh, LOCK_EX);

	try {
		// Double-check after acquiring lock in case another request just finished
		if (file_exists($localPath)) {
			return $localPath;
		}

		$tmpDir = CACHE_TMP_PATH . 'book_' . $bookId . '_' . uniqid();
		mkdir($tmpDir, 0755);

		try {
			// Extract the inner zip bytes from the outer zip into a temp file
			$outerZip = new ZipArchive();
			if ($outerZip->open($outerZipPath) !== true) {
				return null;
			}
			$tmpInnerZip = $tmpDir . '/inner.zip';
			$innerStream = $outerZip->getStream($innerZipName);
			$tmpFh = fopen($tmpInnerZip, 'wb');
			stream_copy_to_stream($innerStream, $tmpFh);
			fclose($innerStream);
			fclose($tmpFh);
			$outerZip->close();

			// Find the first file with the expected extension inside the inner zip
			$innerZip = new ZipArchive();
			if ($innerZip->open($tmpInnerZip) !== true) {
				return null;
			}
			$foundName = null;
			for ($i = 0; $i < $innerZip->numFiles; $i++) {
				$name = $innerZip->getNameIndex($i);
				if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === $ext) {
					$foundName = $name;
					break;
				}
			}
			if ($foundName === null) {
				$innerZip->close();
				return null;
			}

			// Write book file to temp path, then atomically rename into the local cache
			$tmpBookPath = $tmpDir . '/' . $bookId . '.' . $ext;
			$srcStream = $innerZip->getStream($foundName);
			$dstFh = fopen($tmpBookPath, 'wb');
			stream_copy_to_stream($srcStream, $dstFh);
			fclose($srcStream);
			fclose($dstFh);
			$innerZip->close();

			if (!rename($tmpBookPath, $localPath)) {
				return null;
			}
			diskcache_added((int)filesize($localPath));
			return $localPath;

		} finally {
			foreach (glob($tmpDir . '/*') ?: [] as $f) {
				@unlink($f);
			}
			@rmdir($tmpDir);
		}
	} finally {
		flock($lockFh, LOCK_UN);
		fclose($lockFh);
	}
}

/**
 * A PDF as a plain file that usr.php can serve with byte ranges.
 *
 * pdf.js needs the cross-reference table at the end of the file before it can draw
 * anything, so a PDF streamed out of the zip had to arrive in full before the saved
 * page appeared - minutes, for a large scan. With a seekable file it fetches the
 * header, the xref and the objects of that one page.
 *
 * A file already extracted to BOOK_CACHE_PATH (inner zip, mirror download) is
 * used as is. Otherwise the entry is copied once into PDF_CACHE_PATH, which like
 * the rest of /cache is size-bounded by tools/cache_sweep.php (diskcache.php). Returns
 * null when the entry cannot be extracted; the caller then streams it as before.
 */
function pdf_plain_file(int $id, string $zipName, string $entry): ?string {
	$localPath = BOOK_CACHE_PATH . $id . '.pdf';
	if (is_file($localPath)) {
		diskcache_used($localPath);
		return $localPath;
	}

	$path = PDF_CACHE_PATH . $id . '.pdf';
	if (is_file($path)) {
		diskcache_used($path);
		return $path;
	}
	if (!is_dir(PDF_CACHE_PATH) && !@mkdir(PDF_CACHE_PATH, 0755, true)) {
		error_log("pdf_plain_file: cannot create " . PDF_CACHE_PATH);
		return null;
	}

	// pdf.js opens with several parallel range requests: one extracts, the rest wait.
	$lockFh = fopen(LOCKS_PATH . 'pdf_' . $id . '.lock', 'c');
	if ($lockFh === false) {
		return null;
	}
	flock($lockFh, LOCK_EX);

	try {
		clearstatcache(true, $path);
		if (is_file($path)) {
			return $path;
		}

		$zip = new ZipArchive();
		if ($zip->open($zipName) !== true) {
			return null;
		}
		$stat = $zip->statName($entry);
		$src = $zip->getStream($entry);
		if ($stat === false || $src === false) {
			$zip->close();
			return null;
		}
		$tmpPath = CACHE_TMP_PATH . 'pdf_' . $id . '_' . uniqid() . '.pdf';
		$dst = fopen($tmpPath, 'wb');
		$copied = ($dst !== false) ? stream_copy_to_stream($src, $dst) : false;
		fclose($src);
		if ($dst !== false) {
			fclose($dst);
		}
		$zip->close();

		// A short copy (damaged archive, full disk) must not become the cached book.
		if ($copied !== $stat['size'] || !rename($tmpPath, $path)) {
			error_log("pdf_plain_file: cannot extract $entry of book $id from $zipName");
			@unlink($tmpPath);
			return null;
		}
		diskcache_added((int)$copied);
		return $path;
	} finally {
		flock($lockFh, LOCK_UN);
		fclose($lockFh);
	}
}

// Image types a comic page may be. Everything else in the archive (ComicInfo.xml,
// Thumbs.db, nested directories) is ignored. Defined here rather than in init.php
// so the CLI tools that include only functions.php still see it.
if (!defined('COMIC_IMAGE_EXT')) {
	define('COMIC_IMAGE_EXT', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif']);
}

/** Where a comic's pages are unpacked. One directory per book, like an extracted book file. */
function comic_dir(int $bookId): string {
	return BOOK_CACHE_PATH . 'comic/' . $bookId . '/';
}

/**
 * Page files inside a comic directory, in reading order.
 *
 * scandir(), not glob(): bsdtar writes the names the RAR archive carries, and a
 * page called "001 [scan].jpg" is a glob pattern, not a file name.
 */
function comic_dir_pages(string $dir): array {
	$pages = [];
	foreach (scandir($dir) ?: [] as $name) {
		if ($name === '.' || $name === '..') {
			continue;
		}
		if (is_file($dir . $name) && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), COMIC_IMAGE_EXT, true)) {
			$pages[] = $name;
		}
	}
	// Page order in a comic is file-name order, and those names are numbered
	// (page1, page2, ... page10), so a natural sort and not a plain one.
	natcasesort($pages);
	return array_values($pages);
}

/**
 * The pages of a cbr/cbz comic, unpacked once into /cache/books/comic/<id>/.
 *
 * A comic is a plain archive of images, so "rendering" it is unpacking it and
 * serving the images in file-name order. Two archive flavours occur, and the
 * extension does not decide which: of the 285 comics in a full Flibusta
 * collection 155 are ZIP and 130 are RAR, and at least one file named .cbr is a
 * ZIP. So the magic bytes decide.
 *
 * RAR goes through bsdtar (libarchive, BSD-2), never unrar - see the note in
 * phpdocker/php-fpm/Dockerfile. libarchive cannot read *solid* RAR archives
 * (about 10 of those 285); those fail here and the page offers a download.
 *
 * @return list<string>|null Page file names, or null when the comic cannot be unpacked.
 */
function comic_pages($dbh, int $bookId, string $ext): ?array {
	$dir = comic_dir($bookId);

	// Already unpacked by an earlier request.
	if (is_dir($dir)) {
		$pages = comic_dir_pages($dir);
		if ($pages) {
			diskcache_used($dir . $pages[0]);
			return $pages;
		}
	}

	$src = book_open_source($dbh, $bookId, $ext);
	if ($src === null || $src['status'] !== 'ok') {
		return null;
	}
	$archive = $src['zip'];   // the outer library archive, or null when the book came from the mirror

	$lockFh = fopen(LOCKS_PATH . 'comic_' . $bookId . '.lock', 'c');
	if ($lockFh === false) {
		if ($archive !== null) {
			$archive->close();
		}
		return null;
	}
	flock($lockFh, LOCK_EX);

	try {
		// Another request may have finished while we waited for the lock.
		if (is_dir($dir)) {
			$pages = comic_dir_pages($dir);
			if ($pages) {
				return $pages;
			}
		}

		$tmpDir = CACHE_TMP_PATH . 'comic_' . $bookId . '_' . uniqid();
		if (!@mkdir($tmpDir, 0755, true)) {
			error_log("comic_pages: cannot create $tmpDir");
			return null;
		}

		try {
			// The comic file itself: already extracted next to the other books, or
			// still inside the library archive.
			$comicFile = BOOK_CACHE_PATH . $bookId . '.' . $ext;
			if (!is_file($comicFile)) {
				if ($archive === null) {
					error_log("comic_pages: book $bookId has neither a local file nor an archive");
					return null;
				}
				$entry = $archive->locateName($bookId . '.' . $ext) !== false
					? $bookId . '.' . $ext
					: ($src['dbFilename'] !== null && $archive->locateName($src['dbFilename']) !== false
						? $src['dbFilename']
						: null);
				if ($entry === null) {
					error_log("comic_pages: book $bookId is not in its archive");
					return null;
				}
				$comicFile = $tmpDir . '/comic.' . $ext;
				$in  = $archive->getStream($entry);
				$out = fopen($comicFile, 'wb');
				stream_copy_to_stream($in, $out);
				fclose($in);
				fclose($out);
			}

			$magic = (string)@file_get_contents($comicFile, false, null, 0, 8);
			$pageDir = $tmpDir . '/pages';
			if (!@mkdir($pageDir, 0755)) {
				error_log("comic_pages: cannot create $pageDir");
				return null;
			}

			if (str_starts_with($magic, "PK\x03\x04")) {
				$ok = comic_unpack_zip($comicFile, $pageDir, $bookId);
			} elseif (str_starts_with($magic, "Rar!\x1a\x07")) {
				$ok = comic_unpack_rar($comicFile, $pageDir, $bookId);
			} else {
				error_log("comic_pages: book $bookId is neither ZIP nor RAR (magic " . bin2hex(substr($magic, 0, 4)) . ')');
				$ok = false;
			}
			if (!$ok) {
				return null;
			}

			$pages = comic_dir_pages($pageDir . '/');
			if (!$pages) {
				error_log("comic_pages: book $bookId unpacked to no images at all");
				return null;
			}

			// Publish the finished directory under its final name in one step, so a
			// concurrent reader never sees a half-unpacked comic.
			if (!@mkdir(dirname(rtrim($dir, '/')), 0755, true) && !is_dir(dirname(rtrim($dir, '/')))) {
				error_log('comic_pages: cannot create ' . dirname(rtrim($dir, '/')));
				return null;
			}
			if (!@rename($pageDir, rtrim($dir, '/'))) {
				error_log("comic_pages: cannot install pages for book $bookId at $dir");
				return null;
			}
			diskcache_added(diskcache_path_size($dir));
			return $pages;

		} finally {
			comic_rmtree($tmpDir);
		}
	} finally {
		if ($archive !== null) {
			$archive->close();
		}
		flock($lockFh, LOCK_UN);
		fclose($lockFh);
	}
}

/**
 * Unpacks the image entries of a ZIP comic.
 *
 * Entry names come from an archive nobody vetted, so they are never used as a
 * path: each image is written under its own basename, and anything that is not an
 * image (ComicInfo.xml, Thumbs.db, directories) is skipped.
 */
function comic_unpack_zip(string $file, string $destDir, int $bookId): bool {
	$zip = new ZipArchive();
	if ($zip->open($file) !== true) {
		error_log("comic_pages: book $bookId: cannot open the ZIP comic");
		return false;
	}
	$written = 0;
	try {
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			if ($name === '' || str_ends_with($name, '/')) {
				continue;
			}
			if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), COMIC_IMAGE_EXT, true)) {
				continue;
			}
			$target = $destDir . '/' . comic_safe_name($name, $i);
			$in = $zip->getStream($name);
			if ($in === false) {
				continue;
			}
			$out = fopen($target, 'wb');
			if ($out === false) {
				fclose($in);
				continue;
			}
			stream_copy_to_stream($in, $out);
			fclose($in);
			fclose($out);
			$written++;
		}
	} finally {
		$zip->close();
	}
	return $written > 0;
}

/**
 * Unpacks the image entries of a RAR comic with bsdtar.
 *
 * bsdtar is asked to flatten the paths (-s) so nothing from the archive steers
 * where files land, and a non-zero exit discards the result: for a solid archive
 * libarchive writes the first page and then fails, and half a comic is worse than
 * an honest download link.
 */
function comic_unpack_rar(string $file, string $destDir, int $bookId): bool {
	$cmd = 'bsdtar -x -f ' . escapeshellarg($file)
		. ' -C ' . escapeshellarg($destDir)
		. " -s '|.*/||' --no-same-owner --no-same-permissions 2>&1";
	exec($cmd, $output, $code);
	if ($code !== 0) {
		$msg = trim(implode('; ', array_slice($output, 0, 3)));
		error_log("comic_pages: book $bookId: bsdtar failed (exit $code)"
			. ($msg !== '' ? ": $msg" : '')
			. ' - a solid RAR archive cannot be unpacked by libarchive');
		return false;
	}
	// Drop whatever is not an image; bsdtar extracted everything the archive held.
	foreach (scandir($destDir) ?: [] as $name) {
		if ($name === '.' || $name === '..') {
			continue;
		}
		$f = $destDir . '/' . $name;
		if (is_dir($f)) {
			comic_rmtree($f);
		} elseif (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), COMIC_IMAGE_EXT, true)) {
			@unlink($f);
		}
	}
	return (bool)comic_dir_pages($destDir . '/');
}

/** A basename that is safe to write, keeping the original for sort order. */
function comic_safe_name(string $entry, int $index): string {
	$base = basename(str_replace('\\', '/', $entry));
	$base = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) ?? '';
	$base = ltrim($base, '.');
	if ($base === '' || strlen($base) > 100) {
		$base = sprintf('%05d.%s', $index, strtolower(pathinfo($entry, PATHINFO_EXTENSION)));
	}
	return $base;
}

/** rm -rf for the temp directories above. */
function comic_rmtree(string $dir): void {
	foreach (scandir($dir) ?: [] as $name) {
		if ($name === '.' || $name === '..') {
			continue;
		}
		$f = $dir . '/' . $name;
		if (is_dir($f)) {
			comic_rmtree($f);
		} else {
			@unlink($f);
		}
	}
	@rmdir($dir);
}