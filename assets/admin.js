(function () {
	'use strict';
	if (typeof SibLinks === 'undefined') {
		return;
	}
	var T = SibLinks.i18n;
	var _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	// wp_localize_script() sends every value as a string: compare explicitly.
	var AUTORUN = String(SibLinks.autorun) === '1';
	var POST_ID = parseInt(SibLinks.postId, 10) || 0;

	/** POST to admin-ajax. Always resolves to {success, data:{message?...}}. */
	function post(action, data) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: SibLinks.nonce }, data || {}));
		return fetch(SibLinks.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) {
			return r.text().then(function (text) {
				var json = null;
				try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
				if (json && typeof json === 'object' && 'success' in json) {
					return json;
				}
				// check_ajax_referer() failures answer "-1" with 403
				var msg = (r.status === 403 || text.trim() === '-1') ? T.expired : T.badResponse;
				return { success: false, data: { message: msg }, fatal: true, httpStatus: r.status, expired: msg === T.expired };
			});
		}).catch(function () {
			// No answer, or an answer that could not be read: the caller always gets an object.
			return { success: false, data: { message: T.netError }, network: true };
		});
	}

	function setText(el, text, cls) {
		el.textContent = text;
		el.className = el.className.replace(/\bsiblinks-(ok|error|warn)\b/g, '').trim();
		if (cls) el.classList.add(cls);
	}

	// ---------------------------------------------------------------- settings: test connection
	var testBtn = document.getElementById('siblinks-test');
	if (testBtn) {
		var out = document.getElementById('siblinks-test-result');
		testBtn.addEventListener('click', function () {
			setText(out, T.testing);
			testBtn.disabled = true;
			post('siblinks_test', {
				api_base: document.getElementById('siblinks-api-base').value,
				site_id: document.getElementById('siblinks-site-id').value,
				secret: document.getElementById('siblinks-secret').value
			}).then(function (res) {
				setText(out, (res.data && res.data.message) || '', res.success ? 'siblinks-ok' : 'siblinks-error');
				testBtn.disabled = false;
				var state = document.getElementById('siblinks-conn-state');
				if (state && res.success && res.data && res.data.state) {
					state.textContent = res.data.state;
					state.className = 'siblinks-pill is-good';
				}
			});
		});
	}

	// ---------------------------------------------------------------- page screen: tabs (links from / links to this page)
	(function () {
		var list = document.querySelector('.siblinks-page-tabs');
		if (!list) return;
		var tabs = [].slice.call(list.querySelectorAll('[role="tab"]'));
		if (tabs.length < 2) return; // one part only: no tabs needed
		list.hidden = false;
		var page = list.closest('.siblinks-page');
		if (page) page.classList.add('siblinks-has-tabs');
		function select(id, focus) {
			tabs.forEach(function (t) {
				var on = t.getAttribute('aria-controls') === id;
				t.classList.toggle('nav-tab-active', on);
				t.setAttribute('aria-selected', on ? 'true' : 'false');
				t.tabIndex = on ? 0 : -1;
				var panel = document.getElementById(t.getAttribute('aria-controls'));
				if (panel) panel.hidden = !on;
				if (on && focus) t.focus();
			});
		}
		tabs.forEach(function (t, i) {
			t.addEventListener('click', function (e) {
				e.preventDefault();
				var id = t.getAttribute('aria-controls');
				select(id);
				// A reload (or a link back here) opens the same tab.
				var hash = id === 'siblinks-tab-in' ? '#siblinks-inbound' : '#siblinks-tab-out';
				if (window.location.hash !== hash) {
					try { window.history.replaceState(null, '', hash); } catch (err) { /* ignore */ }
				}
			});
			t.addEventListener('keydown', function (e) {
				// Arrow keys move between tabs (in a right-to-left screen, left is "next"); Home/End
				// go to the first/last; Space opens the tab (they are links, which Space does not follow).
				var rtl = document.documentElement.dir === 'rtl';
				var target = null;
				if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
					var step = (e.key === 'ArrowLeft') === rtl ? 1 : -1;
					target = tabs[(i + step + tabs.length) % tabs.length];
				} else if (e.key === 'Home') {
					target = tabs[0];
				} else if (e.key === 'End') {
					target = tabs[tabs.length - 1];
				} else if (e.key === ' ' || e.key === 'Spacebar') {
					target = t;
				}
				if (!target) return;
				e.preventDefault();
				target.click();
				target.focus();
			});
		});
		var h = window.location.hash;
		var first = h === '#siblinks-inbound' || h === '#siblinks-tab-in' ? 'siblinks-tab-in'
			: (h === '#siblinks-tab-out' ? 'siblinks-tab-out' : (list.getAttribute('data-default') === 'in' ? 'siblinks-tab-in' : 'siblinks-tab-out'));
		select(first);
	})();

	// ---------------------------------------------------------------- suggestions page: pages that could link here
	(function () {
		var btn = document.getElementById('siblinks-in-run');
		var out = document.getElementById('siblinks-in-progress');
		if (!out) return;
		var postId = btn ? btn.getAttribute('data-post') : String(POST_ID);
		var timer = null, fails = 0, rounds = 0, sendingNow = false;
		function show(text, cls) {
			out.textContent = '';
			var s = document.createElement('span');
			if (cls) s.className = cls;
			s.textContent = text;
			out.appendChild(s);
		}
		function finish() {
			// The results are part of the page: load it again at this section.
			window.location.hash = 'siblinks-inbound';
			window.location.reload();
		}
		function onJob(res) {
			if (!res.success) {
				// A dropped connection, or a proxy that gave up on the long request that sends the
				// pages (the site keeps sending them in the background): ask again.
				var retry = res.network || (res.fatal && !res.expired && sendingNow);
				if (retry && fails < 8) { fails++; show(T.retrying, 'siblinks-warn'); timer = setTimeout(poll, 5000); return; }
				show((res.data && res.data.message) || T.failed, 'siblinks-error');
				hideOldResult();
				if (btn) btn.disabled = false;
				return;
			}
			fails = 0;
			var d = res.data || {};
			if (d.status === 'done') { show(T.inDone); finish(); return; }
			if (d.status === 'failed' || d.status === 'none') { show(d.error || T.failed, 'siblinks-error'); if (btn) btn.disabled = false; return; }
			var sending = d.status === 'awaiting' || d.status === 'sending';
			sendingNow = sending;
			show((sending ? T.inSending : T.inSearching) + (d.warning ? ' ' + T.retrying : ''), d.warning ? 'siblinks-warn' : '');
			rounds++;
			// Soon after the start (the first poll sends the pages), then less often.
			timer = setTimeout(poll, rounds < 2 ? 800 : (rounds < 20 ? 3000 : 8000));
		}
		function poll() { post('siblinks_inbound_poll', { post_id: postId }).then(onJob); }
		// The previous search's "nothing found" line must not sit under a new error.
		function hideOldResult() {
			var sec = document.getElementById('siblinks-inbound');
			var el = sec && sec.parentNode ? sec.parentNode.querySelector('.siblinks-inbound-empty') : null;
			if (el) el.hidden = true;
		}
		// Back from a finished search (the page reloads at this section): move focus there.
		if (window.location.hash === '#siblinks-inbound') {
			var head = document.getElementById('siblinks-inbound');
			if (head) head.focus();
		}
		if (btn) {
			btn.addEventListener('click', function () {
				if (!window.confirm(T.inConfirm)) return;
				btn.disabled = true;
				clearTimeout(timer);
				show(T.inStarting);
				post('siblinks_inbound_start', { post_id: postId }).then(onJob);
			});
		}
		if (document.getElementById('siblinks-in-resume')) { sendingNow = true; poll(); }
	})();

	// ---------------------------------------------------------------- suggestions page: run + poll
	var runBtn = document.getElementById('siblinks-run');
	var progress = document.getElementById('siblinks-progress');
	var pollTimer = null, tickTimer = null;
	var pollCount = 0, failures = 0;
	var startedAt = 0, clockSkew = 0, lastMsg = '';

	// The seconds counter sits next to the live region, not inside it, so screen readers do not read it every second.
	var elapsedEl = null;
	if (progress) {
		elapsedEl = document.createElement('span');
		elapsedEl.className = 'siblinks-elapsed';
		elapsedEl.setAttribute('aria-hidden', 'true');
		elapsedEl.hidden = true;
		progress.parentNode.insertBefore(elapsedEl, progress.nextSibling);
	}

	function say(text, cls) {
		if (!progress) return;
		lastMsg = text;
		progress.textContent = '';
		var span = document.createElement('span');
		if (cls) span.className = cls;
		span.textContent = text;
		progress.appendChild(span);
		elapsedEl.hidden = !(startedAt && !cls);
		updateElapsed();
	}

	function updateElapsed() {
		if (!elapsedEl || elapsedEl.hidden || !startedAt) return;
		var secs = Math.max(0, Math.round(Date.now() / 1000 - clockSkew - startedAt));
		elapsedEl.textContent = seconds(secs);
	}

	/** "12 seconds", in the user's language. */
	function seconds(n) {
		/* translators: %d: number of seconds since the check started. */
		return sprintf(_n('%d second', '%d seconds', n, 'siblinks'), n);
	}

	function busy(on) {
		if (!runBtn) return;
		runBtn.disabled = on;
		runBtn.setAttribute('aria-busy', on ? 'true' : 'false');
		clearInterval(tickTimer);
		if (on) tickTimer = setInterval(updateElapsed, 1000);
	}

	function stop(message, cls) {
		clearTimeout(pollTimer);
		busy(false);
		startedAt = 0;
		say(message, cls);
	}

	function syncClock(d) {
		if (d && d.started) {
			startedAt = d.started;
			clockSkew = Date.now() / 1000 - d.now;
		}
	}

	function handle(res) {
		if (!res.success) {
			if (res.network && failures < 8) {
				failures++;
				say(T.retrying, 'siblinks-warn');
				return schedulePoll();
			}
			return stop(res.network ? T.gaveUp : ((res.data && res.data.message) || T.badResponse), 'siblinks-error');
		}
		var d = res.data;
		syncClock(d);
		if (d.status === 'done') {
			clearTimeout(pollTimer);
			say(T.done);
			window.location.href = SibLinks.pageUrl;
			return;
		}
		if (d.status === 'failed') {
			return stop(d.error || T.badResponse, 'siblinks-error');
		}
		if (d.warning) {
			failures++;
			if (failures > 8) return stop(T.gaveUp, 'siblinks-error');
			say(T.retrying, 'siblinks-warn');
		} else {
			failures = 0;
			if (lastMsg !== (T[d.status] || T.processing)) say(T[d.status] || T.processing);
		}
		schedulePoll();
	}

	function schedulePoll() {
		pollCount++;
		var delay = pollCount < 10 ? 3000 : Math.min(15000, 3000 + (pollCount - 10) * 2000);
		clearTimeout(pollTimer);
		pollTimer = setTimeout(function () {
			post('siblinks_poll', { post_id: POST_ID }).then(handle);
		}, delay);
	}

	function start() {
		busy(true);
		pollCount = 0;
		failures = 0;
		startedAt = Math.round(Date.now() / 1000);
		clockSkew = 0;
		say(T.starting);
		post('siblinks_start', { post_id: POST_ID }).then(handle);
	}

	if (runBtn && POST_ID) {
		runBtn.addEventListener('click', start);
		var resume = document.getElementById('siblinks-resume');
		if (AUTORUN) {
			if (window.history && window.history.replaceState) {
				window.history.replaceState(null, '', SibLinks.pageUrl);
			}
			start();
		} else if (resume) {
			syncClock({ started: +resume.getAttribute('data-started'), now: +resume.getAttribute('data-now') });
			busy(true);
			say(T.processing);
			schedulePoll();
		}
	}

	// ---------------------------------------------------------------- row actions
	function copyText(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.setAttribute('readonly', '');
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			var ok = false;
			try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
			ta.remove();
			ok ? resolve() : reject();
		});
	}

	function setStatus(row, status) {
		if (row.classList.contains('siblinks-pending')) return Promise.resolve(false); // a request for this row is already on its way
		row.classList.add('siblinks-pending');
		return post('siblinks_status', { id: row.getAttribute('data-id'), status: status }).then(function (res) {
			row.classList.remove('siblinks-pending');
			if (!res.success) {
				window.alert((res.data && res.data.message) || T.failed);
			}
			return res.success;
		});
	}

	// ---------------------------------------------------------------- anchor picker + block target
	var pickers = {};
	function pickerFor(row) {
		var id = row.getAttribute('data-id');
		var box = row.querySelector('.siblinks-sentence');
		if (!box || !window.SibLinksAnchorPicker) return null;
		if (!pickers[id]) {
			pickers[id] = window.SibLinksAnchorPicker.create(box, {
				sentence: box.getAttribute('data-sentence'),
				hint: box.getAttribute('data-hint'),
				i18n: T,
				onSave: function (anchor) {
					return post('siblinks_anchor', { id: id, anchor: anchor }).then(function (res) {
						if (!res.success) window.alert((res.data && res.data.message) || T.failed);
						return res.success;
					});
				}
			});
		}
		return pickers[id];
	}

	document.addEventListener('click', function (e) {
		var edit = e.target.closest('.siblinks-edit-anchor');
		if (edit) {
			var p = pickerFor(edit.closest('tr'));
			if (p) p.edit();
			return;
		}
		var block = e.target.closest('.siblinks-block');
		if (block) {
			var brow = block.closest('tr');
			if (!window.confirm(T.blockAsk.replace('%s', block.getAttribute('data-title')))) return;
			post('siblinks_block_target', { target: brow.getAttribute('data-target') }).then(function (res) {
				if (!res.success) { window.alert((res.data && res.data.message) || T.failed); return; }
				var tgt = brow.getAttribute('data-target');
				document.querySelectorAll('#siblinks-open tr[data-target="' + tgt + '"]').forEach(function (r) {
					r.classList.add('siblinks-leaving');
					setTimeout(function () { r.remove(); }, 250);
				});
			});
			return;
		}
	});

	// ---------------------------------------------------------------- "Add link": the link goes into the page, no editor
	var applying = false; // one change at a time: two links added to a page at once would lose one

	/** The number on the "Links from this page" tab. */
	function bumpCount(by) {
		var el = document.querySelector('#siblinks-tabbtn-out .siblinks-count');
		if (!el) return;
		var n = (parseInt(el.textContent.replace(/[^0-9]/g, ''), 10) || 0) + by;
		el.textContent = String(Math.max(0, n));
	}

	/** A line under the sentence of a row (a refusal, or why an undo failed). */
	function rowNote(row, text) {
		var cell = row.querySelector('.siblinks-col-sentence') || row.firstElementChild;
		var note = row.querySelector('.siblinks-apply-note');
		if (!note) {
			note = document.createElement('div');
			note.className = 'siblinks-note siblinks-apply-note';
			note.setAttribute('role', 'alert');
			cell.appendChild(note);
		}
		note.textContent = text;
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.siblinks-apply');
		if (!btn) return;
		var row = btn.closest('tr');
		if (applying || row.classList.contains('siblinks-pending')) return;
		applying = true;
		var label = btn.textContent;
		btn.textContent = T.adding;
		row.classList.add('siblinks-pending');
		post('siblinks_apply', { id: row.getAttribute('data-id') }).then(function (res) {
			applying = false;
			row.classList.remove('siblinks-pending');
			btn.textContent = label;
			var d = res.data || {};
			if (!res.success) {
				rowNote(row, d.message || T.failed);
				// A page that is open in an editor, or a save that failed, may work on the next try.
				// Anything else will not: the editor is the way.
				if (['locked', 'busy', 'save'].indexOf(d.code) === -1 && !res.network && !res.fatal) btn.remove();
				else btn.focus();
				return;
			}
			bumpCount(-1);
			var original = row.innerHTML;
			var cols = row.children.length;
			row.innerHTML = '';
			var td = document.createElement('td');
			td.colSpan = cols;
			td.className = 'siblinks-undo-cell siblinks-applied-cell';
			var msg = document.createElement('span');
			msg.setAttribute('role', 'status');
			msg.className = 'siblinks-ok';
			msg.textContent = d.message || '';
			td.appendChild(msg);
			row.appendChild(td);
			if (!d.undo) return;
			var undo = document.createElement('button');
			undo.type = 'button';
			undo.className = 'button-link';
			undo.textContent = T.undo;
			td.appendChild(document.createTextNode(' '));
			td.appendChild(undo);
			undo.focus();
			undo.addEventListener('click', function () {
				if (applying) return;
				applying = true;
				undo.disabled = true;
				undo.textContent = T.removing;
				post('siblinks_apply_undo', { id: row.getAttribute('data-id') }).then(function (back) {
					applying = false;
					if (!back.success) {
						// The link stays in the page: say why, and leave the row as "added".
						msg.className = 'siblinks-error';
						msg.textContent = (back.data && back.data.message) || T.failed;
						var code = back.data && back.data.code;
						if (code === 'locked' || code === 'busy' || back.network) {
							undo.disabled = false;
							undo.textContent = T.undo;
						} else {
							undo.remove();
						}
						return;
					}
					bumpCount(1);
					row.innerHTML = original;
					delete pickers[row.getAttribute('data-id')]; // the old picker belonged to the replaced markup
					var first = row.querySelector('.siblinks-apply') || row.querySelector('.siblinks-copy');
					if (first) first.focus();
				});
			});
		});
	});

	document.addEventListener('click', function (e) {
		var copy = e.target.closest('.siblinks-copy');
		if (copy) {
			var url = copy.getAttribute('data-url');
			var label = copy.textContent;
			copyText(url).then(function () {
				copy.textContent = T.copied;
				setTimeout(function () { copy.textContent = label; }, 1500);
			}, function () {
				window.prompt(T.copyFailed, url);
			});
			return;
		}

		var set = e.target.closest('.siblinks-set');
		if (!set) return;
		var row = set.closest('tr');
		var status = set.getAttribute('data-status');

		if (status === 'new') { // "return to list" in the history table
			setStatus(row, 'new').then(function (ok) { if (ok) window.location.reload(); });
			return;
		}

		setStatus(row, status).then(function (ok) {
			if (!ok) return;
			var original = row.innerHTML;
			var cols = row.children.length;
			row.innerHTML = '';
			var td = document.createElement('td');
			td.colSpan = cols;
			td.className = 'siblinks-undo-cell';
			var msg = document.createElement('span');
			msg.setAttribute('role', 'status');
			msg.textContent = status === 'done' ? T.markedDone : T.markedNo;
			var undo = document.createElement('button');
			undo.type = 'button';
			undo.className = 'button-link';
			undo.textContent = T.undo;
			td.appendChild(msg);
			td.appendChild(document.createTextNode(' '));
			td.appendChild(undo);
			row.appendChild(td);
			undo.focus();

			var removeTimer = setTimeout(function () {
				row.classList.add('siblinks-leaving');
				setTimeout(function () { row.remove(); }, 250);
			}, 6000);

			undo.addEventListener('click', function () {
				if (row.classList.contains('siblinks-leaving')) return; // too late: the row is already going away
				clearTimeout(removeTimer);
				setStatus(row, 'new').then(function (back) {
					if (!back) return;
					row.innerHTML = original;
					delete pickers[row.getAttribute('data-id')]; // the old picker belonged to the replaced markup
					var first = row.querySelector('.siblinks-copy');
					if (first) first.focus();
				});
			});
		});
	});
})();
