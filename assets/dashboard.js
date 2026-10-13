/* SibLinks: site dashboard (vanilla JS). */
(function () {
	'use strict';
	if (!window.SibLinksDash) return;
	var D = window.SibLinksDash, T = D.i18n;
	var $ = function (id) { return document.getElementById(id); };
	var _n = wp.i18n._n, sprintf = wp.i18n.sprintf;

	function post(action, data) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', D.nonce);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) v.forEach(function (x) { body.append(k + '[]', x); });
			else body.append(k, v);
		});
		return fetch(D.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
			return r.text().then(function (text) {
				var j = null;
				try { j = JSON.parse(text); } catch (e) { /* not JSON */ }
				var err;
				if (j && typeof j === 'object' && 'success' in j) {
					if (j.success) return j.data;
					// The server's own message (no permission, queue busy, …) says best what happened.
					err = new Error((j.data && j.data.message) || (r.status === 403 ? T.expired : T.failed));
				} else {
					err = new Error(r.status === 403 || text.trim() === '-1' ? T.expired : T.failed);
				}
				err.fatal = r.status === 403;
				throw err;
			});
		}, function () {
			var err = new Error(T.netError);
			err.network = true;
			throw err;
		});
	}

	var box = $('siblinks-bulk'), msg = $('siblinks-bulk-msg'), cancel = $('siblinks-bulk-cancel'), idxMsg = $('siblinks-index-msg');
	var start = $('siblinks-bulk-start'), count = $('siblinks-bulk-count'), all = $('siblinks-check-all');
	var picks = [].slice.call(document.querySelectorAll('.siblinks-pick'));
	var timer = null, failures = 0, wasIndexing = box && box.dataset.index === '1', wasActive = box && box.dataset.active === '1';

	function selected() { return picks.filter(function (c) { return c.checked; }).map(function (c) { return c.value; }); }
	function refreshCount() {
		var n = selected().length;
		if (start) start.disabled = !n || wasActive;
		/* translators: %d: number of selected pages. */
		if (count) count.textContent = !n ? '' : sprintf(_n('%d page selected', '%d pages selected', n, 'siblinks'), n);
		if (all) all.checked = n > 0 && n === picks.length;
	}
	picks.forEach(function (c) { c.addEventListener('change', refreshCount); });
	if (all) all.addEventListener('change', function () { picks.forEach(function (c) { c.checked = all.checked; }); refreshCount(); });

	function apply(d) {
		if (idxMsg) { idxMsg.hidden = !d.indexMsg; idxMsg.textContent = d.indexMsg; }
		if (msg) msg.textContent = d.bulk.message;
		if (cancel) cancel.hidden = !d.bulk.active;
		if (box) box.dataset.left = d.left === null || d.left === undefined ? '' : String(d.left);
		var finishedBulk = wasActive && !d.bulk.active, finishedIndex = wasIndexing && d.index.done;
		wasActive = d.bulk.active; wasIndexing = !d.index.done;
		failures = 0;
		refreshCount();
		// Lists change when a bulk run or the scan finishes: show the new state.
		if (finishedBulk || finishedIndex) { window.location.reload(); return; }
		schedule();
	}
	function schedule() {
		clearTimeout(timer);
		// After errors, wait longer between tries (up to a minute).
		if (wasActive || wasIndexing) timer = setTimeout(tick, Math.min(60000, 3000 * Math.pow(2, failures)));
	}
	function tick() {
		if (document.hidden) { schedule(); return; }
		post('siblinks_dash_tick').then(apply).catch(function (e) {
			if (msg) msg.textContent = e.message;
			if (e.fatal) return; // the page must be reloaded first
			failures = Math.min(failures + 1, 5);
			schedule();
		});
	}

	if (start) start.addEventListener('click', function () {
		var ids = selected();
		if (!ids.length) return;
		var left = box && box.dataset.left !== '' ? parseInt(box.dataset.left, 10) : null;
		if (0 === left) { window.alert(T.noneLeft); return; }
		if (left !== null && ids.length > left) {
			/* translators: 1: number of selected pages, 2: number of checks left. */
			window.alert(sprintf(_n('%1$d pages were selected, but only %2$d check is left. Choose fewer pages.', '%1$d pages were selected, but only %2$d checks are left. Choose fewer pages.', left, 'siblinks'), ids.length, left));
			return;
		}
		/* translators: %d: number of pages to check. */
		if (!window.confirm(sprintf(_n('Check %d page? It uses one check.', 'Check %d pages? Each page uses one check.', ids.length, 'siblinks'), ids.length))) return;
		start.disabled = true;
		post('siblinks_bulk_start', { ids: ids }).then(function (d) {
			picks.forEach(function (c) { if (c.checked) { c.checked = false; c.disabled = true; } });
			apply(d);
		}).catch(function (e) { if (msg) msg.textContent = e.message; refreshCount(); });
	});
	if (cancel) cancel.addEventListener('click', function () {
		post('siblinks_bulk_cancel').then(apply).catch(function (e) { if (msg) msg.textContent = e.message; });
	});

	document.addEventListener('click', function (ev) {
		var b = ev.target.closest('.siblinks-prioritize');
		if (!b) return;
		b.disabled = true;
		post('siblinks_prioritize', { id: b.dataset.id }).then(function () {
			var s = document.createElement('span');
			s.className = 'siblinks-muted';
			s.textContent = T.prioritized;
			b.replaceWith(s);
		}).catch(function (e) { b.disabled = false; window.alert(e.message); });
	});

	var firstRun = $('siblinks-first-run'), firstPage = $('siblinks-first-page'), hide = $('siblinks-welcome-hide');
	if (firstRun && firstPage) firstRun.addEventListener('click', function () { window.location.href = firstPage.value; });
	if (hide) hide.addEventListener('click', function () {
		var w = $('siblinks-welcome');
		if (w) w.hidden = true;
		post('siblinks_welcome_hide').catch(function () {});
	});

	// "Delete the data" (Search Console): ask first.
	document.addEventListener('submit', function (ev) {
		if (ev.target.classList && ev.target.classList.contains('siblinks-gsc-clear') && !window.confirm(T.gscClear)) ev.preventDefault();
	});

	refreshCount();
	schedule();
})();
