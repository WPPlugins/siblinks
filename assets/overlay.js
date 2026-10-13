/* SibLinks: on-page layer (?siblinks_show=1). Works with any theme or page builder,
 * because it reads the page as visitors see it. Only loaded for logged-in editors. */
(function () {
	'use strict';
	if (typeof SIBLINKS_OV === 'undefined') return;
	var T = SIBLINKS_OV.i18n;
	var _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	// The panel follows the user's language; quoted sentences from the page get dir="auto".
	var DIR = String(SIBLINKS_OV.rtl) === '1' ? 'rtl' : 'ltr';
	var POST_ID = parseInt(SIBLINKS_OV.postId, 10) || 0;
	var AUTORUN = String(SIBLINKS_OV.autorun) === '1';
	var BLOCKS = 'p,li,td,th,blockquote,dd,dt,figcaption,div,section,article,span';
	var TM = window.SibLinksTextMatch;
	var root, list, statusEl, timeEl, runBtn, closeBtn, items = [], targets = {}, running = false;

	function ajax(action, params) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: SIBLINKS_OV.nonce }, params || {}));
		return fetch(SIBLINKS_OV.ajaxUrl, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
		}).then(function (r) {
			return r.text().then(function (text) {
				var json = null;
				try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
				if (json && typeof json === 'object' && 'success' in json) return json;
				return { success: false, data: { message: (r.status === 403 || text.trim() === '-1') ? T.expired : T.badResponse } };
			});
		}, function () { return { success: false, network: true, data: { message: T.netError } }; });
	}

	function h(tag, attrs, children) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') e.textContent = attrs[k];
			else if (k === 'onclick') e.addEventListener('click', attrs[k]);
			else e.setAttribute(k, attrs[k]);
		});
		(children || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
		return e;
	}

	function copy(text) {
		if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
		return new Promise(function (resolve, reject) {
			var ta = h('textarea', { readonly: '' });
			ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
			document.body.appendChild(ta); ta.select();
			var ok = false;
			try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
			ta.remove();
			if (ok) { resolve(); } else { reject(); }
		});
	}

	/** "12 seconds", in the user's language. */
	function seconds(n) {
		/* translators: %d: number of seconds since the check started. */
		return sprintf(_n('%d second', '%d seconds', n, 'siblinks'), n);
	}

	// ------------------------------------------------------------------ find sentences on the page

	var candidates = null;
	function pageBlocks() {
		if (candidates) return candidates;
		candidates = [];
		document.querySelectorAll(BLOCKS).forEach(function (n) {
			if (root.contains(n) || n.closest('#wpadminbar, script, style, nav, header, footer, aside')) return;
			candidates.push({ node: n, text: TM.key(n.textContent) });
		});
		return candidates;
	}

	/** Smallest element whose text contains the whole sentence. */
	function locate(sentence) {
		var target = TM.key(sentence), best = null;
		if (!target) return null;
		pageBlocks().forEach(function (c) {
			if (c.text.indexOf(target) !== -1 && (!best || c.text.length < best.text.length)) best = c;
		});
		return best ? best.node : null;
	}

	/** Highlight the anchor words of the sentence, also across formatting (<strong>, <em>…). */
	function markHint(node, sentence, hint) {
		if (!hint) return null;
		var index = TM.textIndex(node);
		var loc = TM.locate(index.text, sentence, hint);
		if (!loc.hint) return null;
		var first = null;
		// Wrap each text node piece separately (from the end, so earlier offsets stay valid).
		TM.segments(index, loc.hint[0], loc.hint[1]).reverse().forEach(function (seg) {
			var range = document.createRange();
			range.setStart(seg.node, seg.from); range.setEnd(seg.node, seg.to);
			var mark = h('mark', { 'class': 'siblinks-ov-mark' });
			try { range.surroundContents(mark); first = mark; } catch (e) { /* leave this piece unmarked */ }
		});
		return first;
	}

	function unmark(node) {
		node.querySelectorAll('.siblinks-ov-mark').forEach(function (m) {
			var p = m.parentNode;
			while (m.firstChild) p.insertBefore(m.firstChild, m);
			p.removeChild(m);
			p.normalize();
		});
	}

	/** Scroll so the sentence is visible, also above the panel when it is a bottom sheet (phones). */
	function reveal(t) {
		var panel = root.getBoundingClientRect();
		var sheet = !root.classList.contains('is-collapsed') && panel.top > window.innerHeight / 3;
		if (!sheet) { t.scrollIntoView({ block: 'center', behavior: 'smooth' }); return; }
		var r = t.getBoundingClientRect();
		var room = Math.max(60, panel.top - 16); // visible space above the sheet
		var top = 16 + Math.max(0, (room - 16 - r.height) / 2);
		window.scrollTo({ top: window.pageYOffset + r.top - top, behavior: 'smooth' });
	}

	function clearMarks() {
		document.querySelectorAll('.siblinks-ov-mark').forEach(function (m) {
			var p = m.parentNode;
			while (m.firstChild) p.insertBefore(m.firstChild, m);
			p.removeChild(m);
			p.normalize();
		});
		document.querySelectorAll('.siblinks-ov-target').forEach(function (n) {
			n.classList.remove('siblinks-ov-target', 'siblinks-ov-flash', 'siblinks-ov-rel');
			n.removeAttribute('data-siblinks-n');
		});
		candidates = null;
		targets = {};
	}

	function focusItem(item) {
		var t = targets[item.id];
		if (!t) return;
		reveal(t);
		t.classList.remove('siblinks-ov-flash');
		void t.offsetWidth; // restart the animation
		t.classList.add('siblinks-ov-flash');
		document.querySelectorAll('.siblinks-ov-item.is-active').forEach(function (x) { x.classList.remove('is-active'); });
		var row = list.querySelector('[data-id="' + parseInt(item.id, 10) + '"]');
		if (row) row.classList.add('is-active');
	}

	// ------------------------------------------------------------------ panel

	function setStatus(text, cls) {
		statusEl.textContent = text || '';
		statusEl.parentNode.className = 'siblinks-ov-status' + (cls ? ' ' + cls : '');
		if (timeEl) timeEl.textContent = '';
	}

	function renderItems(payload) {
		clearMarks();
		list.innerHTML = '';
		items = payload.items.filter(function (i) { return i.status === 'new'; });
		var job = payload.job;
		runBtn.textContent = job ? T.recheck : T.check;
		if (!running) {
			if (job && job.status === 'failed') setStatus(T.failed + ' ' + job.error, 'is-error');
			else if (job && job.status === 'done') setStatus(T.lastCheck.replace('%s', job.when));
			else if (!job) setStatus(T.notChecked);
		}
		var cr = root.querySelector('.siblinks-ov-credits');
		cr.textContent = payload.credits || '';
		root.querySelector('.siblinks-ov-count').textContent = items.length ? String(items.length) : '';
		if (payload.editUrl) root.querySelector('.siblinks-ov-edit').setAttribute('href', payload.editUrl);

		if (!items.length) {
			if (job && job.status === 'done') {
				var msg = payload.items.length ? T.allHandled : (payload.emptyText || T.noneOpen);
				list.appendChild(h('li', { 'class': 'siblinks-ov-empty', text: msg || T.noneOpen }));
			}
			return;
		}
		items.forEach(function (item, n) {
			var node = locate(item.sentence);
			if (node) {
				targets[item.id] = node;
				node.classList.add('siblinks-ov-target');
				// The number badge needs a positioned parent; never override a builder's own positioning.
				if (window.getComputedStyle(node).position === 'static') node.classList.add('siblinks-ov-rel');
				node.setAttribute('data-siblinks-n', String(n + 1));
				markHint(node, item.sentence, item.hint);
			}
			var copyBtn = h('button', { type: 'button', 'class': 'siblinks-ov-btn is-primary', text: T.copy, onclick: function (e) {
				e.stopPropagation();
				copy(item.targetUrl).then(function () {
					copyBtn.textContent = T.copied;
					setTimeout(function () { copyBtn.textContent = T.copy; }, 1500);
				}, function () { window.prompt(T.copy, item.targetUrl); });
			} });
			var sentBox = h('div', { 'class': 'siblinks-ov-sentence', dir: 'auto' });
			var picker = window.SibLinksAnchorPicker ? window.SibLinksAnchorPicker.create(sentBox, {
				sentence: item.sentence, hint: item.hint, i18n: T,
				onSave: function (anchor) {
					return ajax('siblinks_anchor', { id: item.id, anchor: anchor }).then(function (res) {
						if (!res.success) { setStatus(res.data.message, 'is-error'); return false; }
						item.hint = anchor;
						if (targets[item.id]) { unmark(targets[item.id]); markHint(targets[item.id], item.sentence, anchor); }
						return true;
					});
				}
			}) : null;
			if (!picker) sentenceNodes(item).forEach(function (c) { sentBox.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
			var extra = [h('button', { type: 'button', 'class': 'siblinks-ov-btn is-link', text: T.editAnchor, onclick: function (e) { e.stopPropagation(); if (picker) picker.edit(); } })];
			if (payload.canBlock) {
				extra.push(h('button', { type: 'button', 'class': 'siblinks-ov-btn is-link', text: T.block, onclick: function (e) {
					e.stopPropagation();
					if (!window.confirm(T.blockAsk.replace('%s', item.targetTitle))) return;
					ajax('siblinks_block_target', { target: item.targetId }).then(function (res) {
						if (!res.success) { setStatus(res.data.message, 'is-error'); return; }
						load();
					});
				} }));
			}
			var row = h('li', { 'class': 'siblinks-ov-item' + (node ? '' : ' is-missing'), 'data-id': String(item.id), tabindex: '0' }, [
				h('span', { 'class': 'siblinks-ov-n', text: String(n + 1) }),
				sentBox,
				node ? null : h('p', { 'class': 'siblinks-ov-note', text: T.notOnPage }),
				h('p', { 'class': 'siblinks-ov-target-line' }, [
					h('span', { 'class': 'siblinks-ov-label', text: T.linkTo + ': ' }),
					h('a', { href: item.targetUrl, target: '_blank', rel: 'noopener noreferrer', text: item.targetTitle }),
					item.reason ? null : h('span', { 'class': 'siblinks-ov-strength is-' + item.level, text: item.levelLabel })
				]),
				item.reason ? h('p', { 'class': 'siblinks-ov-reason is-' + item.level, text: item.reason }) : null,
				h('div', { 'class': 'siblinks-ov-actions' }, [
					copyBtn,
					h('button', { type: 'button', 'class': 'siblinks-ov-btn', text: T.done, onclick: function (e) { e.stopPropagation(); update(item, 'done'); } }),
					h('button', { type: 'button', 'class': 'siblinks-ov-btn is-link', text: T.dismiss, onclick: function (e) { e.stopPropagation(); update(item, 'dismissed'); } })
				]),
				h('div', { 'class': 'siblinks-ov-actions is-secondary' }, extra)
			]);
			row.addEventListener('click', function (e) { if (!e.target.closest('.siblinks-ap-editing')) focusItem(item); });
			row.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target === row) focusItem(item); });
			list.appendChild(row);
		});
	}

	function sentenceNodes(item) {
		var s = item.sentence, hint = item.hint, i = hint ? s.indexOf(hint) : -1;
		if (i === -1) return [s];
		return [s.slice(0, i), h('mark', { text: hint }), s.slice(i + hint.length)];
	}

	function update(item, status) {
		ajax('siblinks_status', { id: item.id, status: status }).then(function (res) {
			if (!res.success) { setStatus(res.data.message, 'is-error'); return; }
			load();
		});
	}

	function load() {
		return ajax('siblinks_list', { post_id: POST_ID }).then(function (res) {
			if (!res.success) { setStatus(res.data.message, 'is-error'); return; }
			renderItems(res.data);
		});
	}

	function run() {
		if (running) return;
		running = true;
		var started = Date.now(), failures = 0, timer, tick;
		runBtn.disabled = true;
		// Only the phase goes to the live region; the seconds counter is outside it (not read every second).
		function show(key) {
			var phase = T[key] || T.processing;
			if (statusEl.textContent !== phase) setStatus(phase);
			timeEl.textContent = seconds(Math.round((Date.now() - started) / 1000));
		}
		function stop(msg) {
			clearTimeout(timer); clearInterval(tick);
			running = false; runBtn.disabled = false;
			setStatus(msg || '', msg ? 'is-error' : '');
		}
		show('starting');
		var last = 'starting';
		tick = setInterval(function () { show(last); }, 1000);
		function poll() {
			timer = setTimeout(function () {
				ajax('siblinks_poll', { post_id: POST_ID }).then(function (res) {
					if (!res.success) { if (res.network && ++failures < 8) return poll(); return stop(res.data.message); }
					var st = res.data.status;
					if (st === 'done') { stop(''); load(); return; }
					if (st === 'failed') { stop(res.data.error || T.failed); return; }
					last = st; failures = res.data.warning ? failures + 1 : 0; poll();
				});
			}, 3000);
		}
		ajax('siblinks_start', { post_id: POST_ID }).then(function (res) {
			if (!res.success) return stop(res.data.message);
			if (res.data.status === 'done') { stop(''); load(); return; }
			last = res.data.status; poll();
		});
	}

	function build() {
		runBtn = h('button', { type: 'button', 'class': 'siblinks-ov-btn is-primary', text: T.check, onclick: run });
		if (String(SIBLINKS_OV.canRun) !== '1') runBtn.hidden = true;
		statusEl = h('span', { role: 'status', 'aria-live': 'polite' });
		timeEl = h('span', { 'class': 'siblinks-ov-elapsed', 'aria-hidden': 'true' });
		var statusLine = h('p', { 'class': 'siblinks-ov-status' }, [statusEl, ' ', timeEl]);
		list = h('ol', { 'class': 'siblinks-ov-list' });
		var hideLabel = T.collapse, showLabel = T.expand;
		closeBtn = h('button', { type: 'button', 'class': 'siblinks-ov-close', 'aria-expanded': 'true', 'aria-controls': 'siblinks-ov-body', 'aria-label': hideLabel, title: hideLabel, text: '×', onclick: function () {
			var collapsed = root.classList.toggle('is-collapsed');
			closeBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
			closeBtn.setAttribute('aria-label', collapsed ? showLabel : hideLabel);
			closeBtn.setAttribute('title', collapsed ? showLabel : hideLabel);
			closeBtn.textContent = collapsed ? '+' : '×';
		} });
		root = h('aside', { id: 'siblinks-ov', dir: DIR, 'aria-label': T.title }, [
			h('div', { 'class': 'siblinks-ov-head' }, [
				h('strong', { text: T.title }), h('span', { 'class': 'siblinks-ov-count' }), closeBtn
			]),
			h('div', { 'class': 'siblinks-ov-body', id: 'siblinks-ov-body' }, [
				h('div', { 'class': 'siblinks-ov-bar' }, [runBtn, h('a', { href: '#', 'class': 'siblinks-ov-edit', text: T.editPage })]),
				statusLine, h('p', { 'class': 'siblinks-ov-credits' }), list
			])
		]);
		// Sit on the side away from where the text starts, so the panel covers as little content as possible.
		var rtl = window.getComputedStyle(document.body).direction === 'rtl';
		root.classList.add(rtl ? 'at-left' : 'at-right');
		document.body.appendChild(root);
		document.documentElement.classList.add('siblinks-ov-open');
	}

	/** Drop the one-time "run" parameters, so reloading the page does not start (and pay for) another check. */
	function forgetRunLink() {
		try {
			var url = new URL(window.location.href);
			if (!url.searchParams.has('siblinks_run') && url.searchParams.get('siblinks_show') !== 'run') return;
			url.searchParams.delete('siblinks_run');
			url.searchParams.set('siblinks_show', '1');
			window.history.replaceState(window.history.state, '', url.toString());
		} catch (e) { /* keep the URL */ }
	}

	function init() {
		build();
		if (AUTORUN) forgetRunLink();
		load().then(function () { if (AUTORUN) run(); });
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
