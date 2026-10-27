/**
 * "Restoring position" overlay for the page-based readers (pdf.php, djvu.php).
 *
 * Both have to load the document before they can jump to the saved page, and for
 * a large book that took long enough that a reader would conclude the position
 * was lost and start paging by hand. The overlay stays up until the renderer
 * says the saved page is actually on screen.
 */
var restoreIndicator = (function () {
	var box = null;
	var label = null;
	var spinner = null;

	function ensure() {
		if (box) {
			return;
		}
		box = document.createElement('div');
		box.setAttribute('role', 'status');
		box.setAttribute('aria-live', 'polite');
		box.style.cssText = 'position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);'
			+ 'z-index:1050;max-width:calc(100vw - 32px);padding:16px 24px;'
			+ 'background:var(--bs-body-bg);color:var(--bs-body-color);'
			+ 'border:1px solid var(--bs-border-color);border-radius:8px;'
			+ 'box-shadow:0 4px 16px rgba(0,0,0,.2);display:flex;align-items:center;gap:12px;';
		spinner = document.createElement('div');
		spinner.className = 'spinner-border spinner-border-sm';
		spinner.setAttribute('aria-hidden', 'true');
		label = document.createElement('span');
		box.appendChild(spinner);
		box.appendChild(label);
		document.body.appendChild(box);
	}

	return {
		show: function (text) {
			ensure();
			spinner.style.display = '';
			label.textContent = text;
			box.style.display = 'flex';
		},
		update: function (text) {
			if (box && box.style.display !== 'none') {
				label.textContent = text;
			}
		},
		hide: function () {
			if (box) {
				box.style.display = 'none';
			}
		},
		// Stays up, without the spinner: a failure must not look like slow loading.
		error: function (text) {
			ensure();
			spinner.style.display = 'none';
			label.textContent = text;
			box.style.display = 'flex';
		}
	};
})();
