<?php
$current_user_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0;
$savedPos = 0;
$savePositionUrlPrefix = '';
if ($current_user_id > 0) {
    $savePositionUrl = $webroot . '/save_position.php';
    $saveBookId      = (int)$url->var1;
    $saveCsrf        = get_csrf_token();
    $stmt = $dbh->prepare("SELECT pos FROM progress WHERE user_id=:uid AND bookid=:id LIMIT 1");
    $stmt->bindParam(":uid", $current_user_id);
    $stmt->bindParam(":id", $url->var1);
    $stmt->execute();
    if ($p = $stmt->fetch()) {
        $savedPos = intval($p->pos ?? 0);
    }
}
echo "<script src='$webroot/js/pdf.js'></script>\n"; ?>

<div id="pdf-toolbar" style="position:sticky;top:0;z-index:10;background:var(--bs-body-bg);padding:6px 0;text-align:center;border-bottom:1px solid var(--bs-border-color);">
    <button id="prev" onclick="changePage(-1)">&#8249; Назад</button>
    &nbsp;
    <span>Страница <span id="pageNum">—</span> из <span id="pageCount">—</span></span>
    &nbsp;
    <button id="next" onclick="changePage(1)">Вперёд &#8250;</button>
    &nbsp;&nbsp;|&nbsp;&nbsp;
    <input id="gotoInput" type="number" min="1" style="width:4em;text-align:center;" placeholder="№">
    <button onclick="gotoPage()">Перейти</button>
</div>
<canvas id="pdf-canvas" style="display:block;margin:0 auto;max-width:100%;"></canvas>

<script>
var pdfjsLib = window['pdfjs-dist/build/pdf'];
<?php echo "pdfjsLib.GlobalWorkerOptions.workerSrc = '$webroot/js/pdf.worker.js';\n"; ?>

var currentPage = <?= max(1, $savedPos) ?>;
var numPages = 0;
var thePDF = null;
var renderTask = null;
var canvas = document.getElementById('pdf-canvas');
var ctx = canvas.getContext('2d');

<?php if ($current_user_id > 0): ?>
// Page turns used to POST one request each, undebounced: holding the arrow key
// through a document fired one per keypress.
var positionSaver = makePositionSaver(
    <?= json_encode($savePositionUrl, JSON_UNESCAPED_SLASHES) ?>,
    <?= (int)$saveBookId ?>,
    <?= json_encode($saveCsrf) ?>,
    'pos',
    1000
);
function savePage(pageNum) {
    positionSaver.schedule(pageNum);
}
<?php else: ?>
function savePage(pageNum) {}
<?php endif; ?>

// The indicator stays up until the first page is drawn: until then the reader
// sees an empty canvas and would take the position for lost.
var restoreText = <?= json_encode($savedPos > 1
    ? 'Восстанавливаю позицию: страница ' . (int)$savedPos . '…'
    : 'Загрузка книги…', JSON_UNESCAPED_UNICODE) ?>;
var firstRender = true;
document.getElementById('prev').disabled = true;
document.getElementById('next').disabled = true;
restoreIndicator.show(restoreText);

// usr.php answers byte ranges, so pdf.js reads the header, the xref and the
// objects of the page it draws, not the whole book. Auto-fetch is off so that it
// does not go on to download the rest anyway; renderPage() warms the next page.
var loadingTask = pdfjsLib.getDocument({
    url: url,
    rangeChunkSize: 1048576,
    disableAutoFetch: true,
    disableStream: true
});
loadingTask.onProgress = function(p) {
    // Megabytes rather than a percentage: with ranges only a small part of the file
    // is ever fetched, so a percentage would sit near zero and then vanish.
    if (p.loaded > 0) {
        restoreIndicator.update(restoreText + ' (' + (p.loaded / 1048576).toFixed(1) + ' МБ)');
    }
};
loadingTask.promise.then(function(pdf) {
    thePDF = pdf;
    numPages = pdf.numPages;
    document.getElementById('pageCount').textContent = numPages;
    if (currentPage > numPages) currentPage = numPages;
    renderPage(currentPage);
}).catch(function() {
    restoreIndicator.error('Не удалось открыть книгу');
});

// The page is drawn at the exact number of device pixels it takes on the screen:
// a canvas of any other size is rescaled by the browser, which blurs the text.
// Above MAX_CANVAS_PIXELS some browsers (iOS) leave the canvas blank.
var MAX_CANVAS_PIXELS = 16777216;
var drawnWidth = 0;

function targetWidth() {
    return Math.round((canvas.getBoundingClientRect().width || 800) * (window.devicePixelRatio || 1));
}

function renderPage(pageNum, keepScroll) {
    document.getElementById('pageNum').textContent = pageNum;
    document.getElementById('prev').disabled = (pageNum <= 1);
    document.getElementById('next').disabled = (pageNum >= numPages);

    thePDF.getPage(pageNum).then(function(page) {
        if (pageNum !== currentPage) return; // turned further while this one loaded
        if (renderTask) {
            renderTask.cancel();
            renderTask = null;
        }
        drawnWidth = targetWidth();
        var base = page.getViewport({scale: 1});
        var scale = Math.min(drawnWidth / base.width,
            Math.sqrt(MAX_CANVAS_PIXELS / (base.width * base.height)));
        var viewport = page.getViewport({scale: scale});
        canvas.width = Math.round(viewport.width);
        canvas.height = Math.round(viewport.height);
        renderTask = page.render({canvasContext: ctx, viewport: viewport});
        renderTask.promise.then(function() {
            if (firstRender) {
                firstRender = false;
                restoreIndicator.hide();
            }
            if (pageNum < numPages) {
                thePDF.getPage(pageNum + 1);
            }
        }).catch(function() {});
        if (!keepScroll) window.scrollTo(0, 0);
    }).catch(function() {
        if (firstRender) {
            restoreIndicator.error('Не удалось показать страницу ' + pageNum);
        }
    });
}

// Window resize and browser zoom change the size in device pixels: draw again.
var resizeTimer = null;
window.addEventListener('resize', function() {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function() {
        if (thePDF && drawnWidth && targetWidth() !== drawnWidth) renderPage(currentPage, true);
    }, 200);
});

function gotoPage() {
    var input = document.getElementById('gotoInput');
    var pageNum = parseInt(input.value, 10);
    input.value = '';
    if (isNaN(pageNum) || pageNum < 1 || pageNum > numPages) return;
    currentPage = pageNum;
    renderPage(currentPage);
    savePage(currentPage);
}

document.getElementById('gotoInput').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') gotoPage();
});

function changePage(delta) {
    var next = currentPage + delta;
    if (next < 1 || next > numPages) return;
    currentPage = next;
    renderPage(currentPage);
    savePage(currentPage);
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'ArrowRight' || e.key === 'ArrowDown' || e.key === 'PageDown') {
        changePage(1);
    } else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp' || e.key === 'PageUp') {
        changePage(-1);
    }
});
</script>
