<?php
/**
 * /book/content/<id> — a book's own markup as a standalone document.
 *
 * Book files come from Flibusta dumps, the daily feed, torrents and on-the-fly
 * downloads, so their markup is untrusted. Rendered inline in the library page
 * it was a stored-XSS vector: a <script> in an fb2 body, an <img onerror=> in a
 * .txt or .html ran with the reader's session, and admins read books too.
 *
 * So the markup is served from its own URL and framed with a sandbox by
 * modules/book/index.php, the same isolation epub.js already gives epub. The
 * CSP below repeats that sandbox, so the document stays inert when opened
 * directly and not only when framed; the two grants match the iframe's sandbox
 * attribute — same-origin so the parent can size the frame to its content,
 * popups so a link inside a book still opens in a new tab. Neither grants
 * allow-scripts, which is what makes it safe to emit the markup verbatim.
 *
 * Included from modules/book/module.conf, which has already fetched $book.
 */
global $url, $book, $dbh, $webroot;

// module.conf runs before renderer.php, where the maintenance check normally
// lives, and this file exits before reaching it — so take the shared lock here,
// the way addbook/module.conf does for its own early-exit routes.
$_dblock = fopen(DBUPDATE_LOCK, 'r');
if ($_dblock === false || flock($_dblock, LOCK_SH | LOCK_NB) === false) {
	http_response_code(503);
	header('Content-Type: text/html; charset=utf-8');
	header('Refresh: 30');
	echo '<!doctype html><meta charset="utf-8"><p>Библиотека проходит техническое обслуживание.';
	exit;
}

/**
 * Streams an fb2 book to the output, block by block, instead of loading it.
 *
 * The old renderer read the whole file into a string, parsed it with SimpleXML,
 * re-serialized every section and then, for every illustration, ran str_replace
 * over the whole section to inline it as base64. That needed several times the
 * file size in memory (hence the old MAX_FB2_SIZE_2_DISPLAY limit) and the replace
 * loop was quadratic - and wrong: it replaced the image id anywhere in the prose,
 * labelled every picture image/jpeg and missed xlink:-prefixed hrefs.
 *
 * Here XMLReader walks the <body> elements; <section>s are emitted as open/close
 * tags as they pass, and every other block (p, poem, title, image, ...) is
 * expanded into a small DOM fragment, written out by fb2_emit_node() and dropped.
 * Memory is bounded by the largest single block, not by the book. Illustrations
 * become URLs served by modules/book/fb2image.php, so the page stays small.
 *
 * Footnotes. The first body is the text; further bodies (name="notes",
 * "comments") come after it. A note link that jumped there would not work in
 * this frame: the frame is as tall as the book and never scrolls itself, so the
 * browser's Back button cannot bring the reader back, and nothing can run inside
 * the sandbox to help. So fb2_collect_notes() reads the notes first, and every
 * note link carries its note's text, hidden, shown by CSS under the line while
 * the link has focus - no navigation, no script. The notes bodies are also
 * written at the end, in a collapsed <details>: collapsed, because the saved
 * reading position is a percentage of the page height (position.php), and
 * visible notes would shift every position already saved for the book.
 *
 * Reading stops at the first <binary>: the pictures are fb2image.php's business.
 */
function book_content_fb2_stream(int $bid, string $uri, string $webroot): void {
	$ctx = [
		'img'   => $webroot . '/book/image/' . $bid . '?id=',
		'notes' => fb2_collect_notes($uri),
	];
	$reader = fb2_open_reader($uri);
	if ($reader === null) {
		echo '<b>Не удается прочесть файл в ZIP архиве</b>';
		return;
	}
	$prevErrors = libxml_use_internal_errors(true);
	libxml_clear_errors();   // the end-of-book check below reads the last error

	$bodies = 0;         // <body> elements met so far
	$bodyDepth = -1;     // depth of the open <body>, -1 outside one
	$finished = false;   // the end of the bodies was reached cleanly
	$started = false;    // anything emitted at all
	$advance = true;
	while (true) {
		if ($advance && !$reader->read()) {
			// End of the document: fine once the text body was seen and closed.
			$finished = $bodies > 0 && $bodyDepth < 0 && libxml_get_last_error() === false;
			break;
		}
		$advance = true;
		$type = $reader->nodeType;

		if ($bodyDepth < 0) {
			if ($type !== XMLReader::ELEMENT) {
				continue;
			}
			if ($reader->localName === 'binary') {
				$finished = $bodies > 0;
				break;
			}
			if ($reader->localName === 'body') {
				$bodies++;
				if ($bodies > 1) {
					$label = match ((string)$reader->getAttribute('name')) {
						'notes'    => 'Примечания',
						'comments' => 'Комментарии',
						default    => 'Дополнительно',
					};
					echo '<details class="fb2-notes"><summary>', $label, '</summary>';
				}
				if ($reader->isEmptyElement) {
					if ($bodies > 1) {
						echo '</details>';
					}
					continue;
				}
				$bodyDepth = $reader->depth;
			}
			continue;
		}

		if ($type === XMLReader::END_ELEMENT) {
			if ($reader->depth === $bodyDepth) {   // </body>
				if ($bodies > 1) {
					echo '</details>';
				}
				$bodyDepth = -1;
				continue;
			}
			if ($reader->localName === 'section') {
				echo '</section>';
			}
			continue;
		}
		if ($type === XMLReader::ELEMENT && $reader->localName === 'section') {
			$id = $reader->getAttribute('id');
			echo '<section', ($id !== null && $id !== '')
				? ' id="' . htmlspecialchars($id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '', '>';
			if ($reader->isEmptyElement) {
				echo '</section>';
			}
			$started = true;
			continue;
		}
		if ($type === XMLReader::ELEMENT) {
			// A notes body's own title ("Примечания") would only repeat the summary.
			$skip = $bodies > 1 && $reader->depth === $bodyDepth + 1 && $reader->localName === 'title';
			$node = @$reader->expand();   // a broken block is reported below
			if ($node === false) {
				break;
			}
			if (!$skip) {
				fb2_emit_node($node, $ctx);
				$started = true;
			}
			// next() skips the subtree just emitted and lands on whatever follows,
			// which the loop must look at before reading on.
			if (!$reader->next()) {
				$finished = $bodyDepth < 0 && libxml_get_last_error() === false;
				break;
			}
			$advance = false;
			continue;
		}
		if ($type === XMLReader::TEXT || $type === XMLReader::CDATA) {
			echo htmlspecialchars($reader->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}
	}

	if (!$finished) {
		if ($bodyDepth >= 0 && $bodies > 1) {
			echo '</details>';   // cut off inside a notes body: keep the page usable
		}
		$err = libxml_get_last_error();
		error_log("book_content_fb2: book $bid: fb2 parse stopped"
			. ($err ? ' at line ' . $err->line . ': ' . trim($err->message) : ' (no <body>)'));
		echo $started
			? '<p><b>Ошибка разбора FB2 — показана только часть книги</b></p>'
			: '<b>FB2 Parse Error</b>';
	}
	libxml_clear_errors();
	libxml_use_internal_errors($prevErrors);
	$reader->close();
}

/** Upper bound on the rendered notes kept in memory for the inline popups. */
const FB2_NOTES_MAX_BYTES = 4 * 1024 * 1024;

/**
 * First pass: the notes, as id => popup markup.
 *
 * The text body is skipped with next(), which parses it but builds nothing, so
 * the pass costs parse time only and its memory is the notes themselves, capped
 * at FB2_NOTES_MAX_BYTES - past that, the remaining note links simply jump to the
 * notes at the end instead of carrying a popup.
 *
 * @return array<string,string>
 */
function fb2_collect_notes(string $uri): array {
	$reader = fb2_open_reader($uri);
	if ($reader === null) {
		return [];
	}
	$prevErrors = libxml_use_internal_errors(true);
	$notes = [];
	$bytes = 0;
	$bodies = 0;
	$inNotes = false;
	$advance = true;
	while (true) {
		if ($advance && !$reader->read()) {
			break;
		}
		$advance = true;
		if ($reader->nodeType !== XMLReader::ELEMENT) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'body') {
				$inNotes = false;
			}
			continue;
		}
		$name = $reader->localName;
		if ($name === 'binary') {
			break;
		}
		if ($name === 'body') {
			$bodies++;
			if ($bodies === 1) {
				if (!$reader->next()) {   // the text: skip it whole
					break;
				}
				$advance = false;
			} else {
				$inNotes = !$reader->isEmptyElement;
			}
			continue;
		}
		$id = $inNotes && $name === 'section' ? (string)$reader->getAttribute('id') : '';
		if ($id === '') {
			continue;   // descend: notes may be grouped in sections without ids
		}
		$node = @$reader->expand();
		if ($node === false) {
			break;
		}
		$html = '';
		foreach ($node->childNodes as $child) {
			// The note's own title is just its number.
			if (!($child instanceof DOMElement && $child->localName === 'title')) {
				$html .= fb2_note_markup($child);
			}
		}
		$html = trim($html);
		if ($html !== '' && !isset($notes[$id])) {
			$bytes += strlen($id) + strlen($html);
			if ($bytes > FB2_NOTES_MAX_BYTES) {
				break;
			}
			$notes[$id] = $html;
		}
		if (!$reader->next()) {
			break;
		}
		$advance = false;
	}
	libxml_clear_errors();
	libxml_use_internal_errors($prevErrors);
	$reader->close();
	return $notes;
}

/**
 * A note's content as phrasing markup, to sit inside the paragraph that links to
 * it: a <p> or a <div> there would make the HTML parser close the paragraph
 * around the link. So blocks become spans displayed as blocks by style.css,
 * inline formatting passes, links stay text only when they lead inside the book,
 * and pictures are left out of the popup.
 */
function fb2_note_markup(DOMNode $n): string {
	if ($n instanceof DOMText) {
		return htmlspecialchars($n->data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
	if (!($n instanceof DOMElement)) {
		return '';
	}
	$inner = '';
	foreach ($n->childNodes as $child) {
		$inner .= fb2_note_markup($child);
	}
	switch ($n->localName) {
		case 'strong': case 'emphasis': case 'strikethrough': case 'sub': case 'sup': case 'code':
			return '<' . $n->localName . '>' . $inner . '</' . $n->localName . '>';
		case 'a':
			$href = trim($n->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
			return preg_match('~^https?://\S+$~i', $href) === 1
				? '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
					. '" rel="noopener noreferrer">' . $inner . '</a>'
				: $inner;
		case 'image':
		case 'empty-line':
			return '';
		case 'p':
		case 'v':
		case 'subtitle':
		case 'title':
		case 'text-author':
			return trim($n->textContent) === '***' ? '' : '<span class="np">' . $inner . '</span>';
		default:   // poem, stanza, cite, epigraph, section, table rows ...
			return '<span class="nb">' . $inner . '</span>';
	}
}

const FB2_HTML_ELEMENTS = [
	'p' => 1, 'subtitle' => 1, 'epigraph' => 1, 'poem' => 1, 'stanza' => 1, 'v' => 1,
	'cite' => 1, 'text-author' => 1, 'empty-line' => 1, 'annotation' => 1, 'date' => 1,
	'strong' => 1, 'emphasis' => 1, 'style' => 0, 'strikethrough' => 1, 'sub' => 1,
	'sup' => 1, 'code' => 1, 'table' => 1, 'tr' => 1, 'td' => 1, 'th' => 1,
];
const FB2_HTML_ATTRIBUTES = ['id' => 1, 'colspan' => 1, 'rowspan' => 1, 'align' => 1, 'valign' => 1];

/**
 * Writes one fb2 block as markup for the sandboxed frame.
 *
 * Only the fb2 vocabulary passes (style.css styles it): any other element is
 * dropped but its text kept, so a <script> or <iframe> in a book never becomes
 * markup - the sandbox would neuter it anyway, this keeps it out in the first
 * place. Text and the few layout attributes allowed are escaped. Rewrites:
 *  - title -> subtitle: an HTML parser treats <title> in the body as raw text,
 *    so the paragraphs inside a chapter title would show up as literal tags;
 *  - image -> <img> pointing at the illustration endpoint;
 *  - a <p>***</p> scene break -> the divider;
 *  - a -> see fb2_emit_link().
 * Every element gets an explicit end tag: fb2 elements are unknown to HTML, so a
 * self-closed <empty-line/> would otherwise swallow everything after it.
 *
 * @param array{img:string, notes:array<string,string>} $ctx
 */
function fb2_emit_node(DOMNode $n, array $ctx): void {
	if ($n instanceof DOMText) {   // CDATA sections are DOMText too
		echo htmlspecialchars($n->data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		return;
	}
	if (!($n instanceof DOMElement)) {
		return;   // comments, processing instructions
	}
	$name = $n->localName;

	if ($name === 'image') {
		$target = fb2_local_href($n);
		if ($target !== '') {
			// Natural size, shrunk to the frame width only when wider (the img
			// rule in the page style) - stretching a small picture blurs it. An
			// image standing between paragraphs is centred; one inside a
			// paragraph or verse line stays inline. The streaming reader
			// expands each block of a section on its own, so a block-level image
			// arrives without an element parent.
			$parent = $n->parentNode;
			$block = !($parent instanceof DOMElement)
				|| in_array($parent->localName, ['section', 'body'], true);
			echo '<img', $block ? ' class="fb2-img-block"' : '', ' alt="" src="',
				htmlspecialchars($ctx['img'] . rawurlencode($target), ENT_QUOTES, 'UTF-8'), '">';
		}
		return;
	}
	if ($name === 'a') {
		fb2_emit_link($n, $ctx);
		return;
	}
	if ($name === 'p' && $n->firstElementChild === null && trim($n->textContent) === '***') {
		echo '<div class="divider div-transparent div-dot"></div>';
		return;
	}
	if ($name === 'title') {
		$name = 'subtitle';
	}

	// 'style' is the fb2 inline element, but in HTML it would be a stylesheet.
	$tag = !empty(FB2_HTML_ELEMENTS[$name]);
	if ($tag) {
		echo '<', $name;
		foreach ($n->attributes as $a) {
			if ($a->namespaceURI !== null || !isset(FB2_HTML_ATTRIBUTES[$a->name])) {
				continue;
			}
			echo ' ', $a->name, '="', htmlspecialchars($a->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '"';
		}
		echo '>';
	}
	foreach ($n->childNodes as $child) {
		fb2_emit_node($child, $ctx);
	}
	if ($tag) {
		echo '</', $name, '>';
	}
}

/**
 * An fb2 link.
 *  - To a collected note: a focusable marker with the note inside it, hidden;
 *    style.css shows it under the line while the marker has focus, and a click
 *    anywhere else hides it again. No href, so nothing navigates.
 *  - To another place in the book: a same-frame href (target="_self" overrides
 *    the frame's <base target="_blank">, which is there for links out).
 *  - http(s): kept, opens in a new tab.
 *  - Anything else (javascript:, data:, relative paths): text without href.
 *
 * @param array{img:string, notes:array<string,string>} $ctx
 */
function fb2_emit_link(DOMElement $n, array $ctx): void {
	$href = trim($n->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
	$target = str_starts_with($href, '#') ? substr($href, 1) : '';

	if ($target !== '' && isset($ctx['notes'][$target])) {
		echo '<span class="note" tabindex="0" role="button">';
		foreach ($n->childNodes as $child) {
			fb2_emit_node($child, $ctx);
		}
		echo '<span class="note-pop" role="note">', $ctx['notes'][$target], '</span></span>';
		return;
	}

	$attrs = '';
	if ($target !== '') {
		$attrs = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" target="_self"'
			. ($n->getAttribute('type') === 'note' ? ' class="note"' : '');
	} elseif (preg_match('~^https?://\S+$~i', $href) === 1) {
		$attrs = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" rel="noopener noreferrer"';
	}
	echo '<a', $attrs, '>';
	foreach ($n->childNodes as $child) {
		fb2_emit_node($child, $ctx);
	}
	echo '</a>';
}

function book_content_txt(int $bid, ?ZipArchive $zip, ?string $dbFilename): string {
	$localTxt = BOOK_CACHE_PATH . $bid . '.txt';
	if (file_exists($localTxt)) {
		diskcache_used($localTxt);
		$content = file_get_contents($localTxt);
	} elseif ($zip !== null) {
		$content = book_content_entry($zip, "$bid.txt", $dbFilename);
	} else {
		$content = false;
	}
	if ($content === false) {
		return '<b>Не удается прочесть файл в ZIP архиве</b>';
	}
	if (!mb_detect_encoding($content, 'UTF-8', true)) {
		$content = iconv('windows-1251//IGNORE', 'UTF-8//IGNORE', $content);
	}
	// nl2p() escapes each line, so the "section>>" fix-up the fb2 path needs
	// cannot apply here any more.
	return '<section>' . str_replace('<p>***</p>',
		'<div class="divider div-transparent div-dot"></div>', nl2p($content)) . '</section>';
}

/**
 * Legacy .doc (Word 97-2003) as text.
 *
 * .docx is a zip of XML that docx-preview.min.js renders in the browser; .doc is a
 * binary OLE2 container nothing here can read, so 4500-odd books used to have no
 * reading view at all. antiword converts it server-side (GPL v2, like this
 * project), and the result goes through the same nl2p() path as a .txt - which is
 * also why 'doc' is a framed format: what reaches the browser is markup this code
 * generated, not markup out of the book file.
 *
 * Text only: images, tables and formatting do not survive. antiword has been
 * unmaintained since 2005 and does fail on some files, hence the fallback notice -
 * the download button on the page above still gives the reader the original.
 */
function book_content_doc(int $bid, ?ZipArchive $zip, ?string $dbFilename): string {
	$localDoc = BOOK_CACHE_PATH . $bid . '.doc';
	$tmpDoc   = null;
	if (file_exists($localDoc)) {
		diskcache_used($localDoc);
	} else {
		if ($zip === null) {
			return '<b>Не удается прочесть файл в ZIP архиве</b>';
		}
		$data = book_content_entry($zip, "$bid.doc", $dbFilename);
		if ($data === false) {
			return '<b>Не удается прочесть файл в ZIP архиве</b>';
		}
		$tmpDoc = TMP_PATH . 'doc_' . $bid . '_' . uniqid() . '.doc';
		if (@file_put_contents($tmpDoc, $data) === false) {
			error_log("book_content_doc: cannot write $tmpDoc");
			return '<b>Не удается прочесть файл книги</b>';
		}
		$localDoc = $tmpDoc;
	}

	// -m UTF-8.txt is what makes antiword emit UTF-8; without it Cyrillic comes
	// out as question marks.
	exec('antiword -m UTF-8.txt ' . escapeshellarg($localDoc) . ' 2>&1', $lines, $code);
	if ($tmpDoc !== null) {
		@unlink($tmpDoc);
	}
	$text = implode("\n", $lines);
	if ($code !== 0 || trim($text) === '') {
		error_log("book_content_doc: antiword failed for book $bid (exit $code): "
			. trim(implode('; ', array_slice($lines, 0, 2))));
		return '<b>Не удалось преобразовать .doc для показа в браузере.</b><br>'
			. 'Файл можно скачать и открыть в текстовом редакторе — воспользуйтесь кнопкой «Скачать» на странице книги.';
	}

	return '<section>' . str_replace('<p>***</p>',
		'<div class="divider div-transparent div-dot"></div>', nl2p($text)) . '</section>';
}

/** An archive names the entry after the book id or after the original file. */
function book_content_entry(ZipArchive $zip, string $name, ?string $dbFilename): string|false {
	$data = $zip->getFromName($name);
	return $data === false && $dbFilename !== null ? $zip->getFromName($dbFilename) : $data;
}

function book_content_html(int $bid, ?ZipArchive $zip, string $ext, ?string $dbFilename): string {
	$localHtml = BOOK_CACHE_PATH . $bid . '.' . $ext;
	if (file_exists($localHtml)) {
		diskcache_used($localHtml);
		$content = file_get_contents($localHtml);
	} elseif ($zip !== null) {
		$content = book_content_entry($zip, "$bid.$ext", $dbFilename);
	} else {
		$content = false;
	}
	if ($content === false) {
		return '<b>Не удается прочесть файл в ZIP архиве</b>';
	}
	// The browser-side renderer decoded every file as windows-1251; detect
	// instead, so a UTF-8 .html is no longer mangled.
	if (!mb_detect_encoding($content, 'UTF-8', true)) {
		$content = iconv('windows-1251//IGNORE', 'UTF-8//IGNORE', $content);
	}
	return $content;
}

$bid = intval($url->var1);
$ext = isset($book->filetype) ? strtolower(trim($book->filetype)) : '';

header('Content-Type: text/html; charset=utf-8');
header('Content-Security-Policy: sandbox allow-same-origin allow-popups allow-popups-to-escape-sandbox');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

// Settle everything that decides the body before the head is printed: an fb2 is
// streamed straight to the client, so its body cannot be a string built first.
$body = null;       // ready markup, or null when the fb2 is streamed from $fb2Uri
$fb2Uri = null;
if (!isset($book->bookid)) {
	http_response_code(404);
	$body = '<b>Книга не найдена</b>';
} elseif ($ext === 'fb2') {
	$res = fb2_stream_uri($dbh, $bid);
	$fb2Uri = $res['uri'];
	$body = $res['error'];
} else {
	$src = book_open_source($dbh, $bid, $ext);
	if ($src === null) {
		$body = book_fetch_notice($bid)['html'] ?? '<b>Не удалось открыть книгу № ' . $bid . ', вероятно zip файл с книгой отсутствует</b>';
	} elseif ($src['status'] !== 'ok') {
		$body = '<b>Не удалось открыть архив с книгой</b>';
	} else {
		switch ($ext) {
			case 'txt':
				$body = book_content_txt($bid, $src['zip'], $src['dbFilename']);
				break;
			case 'html':
			case 'htm':
				$body = book_content_html($bid, $src['zip'], $ext, $src['dbFilename']);
				break;
			case 'doc':
				$body = book_content_doc($bid, $src['zip'], $src['dbFilename']);
				break;
			default:
				$body = '<b>Формат ' . htmlspecialchars($ext, ENT_QUOTES, 'UTF-8') . ' здесь не отображается</b>';
		}
		if ($src['zip'] !== null) {
			$src['zip']->close();
		}
	}
}

// The front controller buffers its output (public/index.php); a streamed book
// must not pile up in that buffer, and the session needs no lock while it runs.
session_write_close();
while (ob_get_level() > 0) {
	ob_end_flush();
}
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<base target="_blank">
<link href="<?= htmlspecialchars($webroot, ENT_QUOTES, 'UTF-8') ?>/css/style.css" rel="stylesheet">
<style>
body { margin: 0; padding: 0 0.3rem; background: #fff; }
img { max-width: 100%; height: auto; }
img.fb2-img-block { display: block; margin: 0.5em auto; }
</style>
</head>
<body class="reader">
<?php
if ($body !== null) {
	echo $body;
} else {
	book_content_fb2_stream($bid, $fb2Uri, $webroot);
}
?>
</body>
</html>
<?php
exit;
