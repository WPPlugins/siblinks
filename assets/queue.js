/* SibLinks: the "To approve" screen (vanilla JS). One suggestion at a time; every action goes
 * through the same requests as the page's suggestions screen. All texts come from PHP. */
(function () {
	'use strict';
	if (typeof SibLinksQueue === 'undefined') return;
	var Q = SibLinksQueue, T = Q.i18n;
	var card = document.getElementById('siblinks-q-card');
	if (!card) return;
	var wrap = card.closest('.siblinks-queue');
	var toastBox = document.getElementById('siblinks-q-toast');
	var nextBox = document.getElementById('siblinks-q-next');
	var leftBox = document.getElementById('siblinks-q-left');
	var bar = document.getElementById('siblinks-q-progress');

	var state = {
		filter: 'all',
		items: [],      // cards waiting in the browser, the current one first
		skipped: {},    // id -> card, skipped on this screen (until it is loaded again)
		left: 0,        // suggestions of this filter that still wait on the site
		done: 0,        // handled on this screen
		added: 0,       // links added on this screen
		loading: false,
		busy: false,    // a request that changes something is on its way
		last: null,     // the last action, for "Undo": {type, item}
		picker: null,
		error: '',      // why the list could not be loaded
		counts: {}      // how many wait, per filter
	};

	/** POST to admin-ajax. Always resolves to {success, data:{message?...}}. */
	function post(action, data) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: Q.nonce }, data || {}));
		return fetch(Q.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) {
			return r.text().then(function (text) {
				var json = null;
				try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
				if (json && typeof json === 'object' && 'success' in json) {
					json.httpStatus = r.status;
					return json;
				}
				var expired = r.status === 403 || text.trim() === '-1';
				return { success: false, data: { message: expired ? T.expired : T.badResponse }, fatal: true };
			});
		}).catch(function () {
			return { success: false, data: { message: T.netError }, network: true };
		});
	}

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text !== undefined && text !== null) e.textContent = text;
		return e;
	}
	function button(cls, text, onClick) {
		var b = el('button', cls, text);
		b.type = 'button';
		b.addEventListener('click', onClick);
		return b;
	}
	function link(cls, text, href, newTab) {
		var a = el('a', cls, text);
		a.href = href;
		if (newTab) {
			a.target = '_blank';
			a.rel = 'noopener';
			a.appendChild(el('span', 'screen-reader-text', ' ' + T.newTab));
		}
		return a;
	}
	function num(template, n) { return template.replace('%d', String(n)); }
	/** Skipped suggestions that belong to the filter on the screen. */
	function skippedCount() {
		return Object.keys(state.skipped).filter(function (id) {
			return (state.skipped[id].filters || ['all']).indexOf(state.filter) !== -1;
		}).length;
	}

	// ---------------------------------------------------------------- loading

	function held() {
		return state.items.map(function (it) { return it.id; }).concat(Object.keys(state.skipped));
	}

	function load() {
		if (state.loading) return;
		state.loading = true;
		state.error = '';
		var filter = state.filter;
		if (!state.items.length) render(); // "Loading…"; a card on the screen stays as it is
		post('siblinks_queue_list', { filter: filter, skip: held().join(',') }).then(function (res) {
			state.loading = false;
			if (filter !== state.filter) { load(); return; } // the filter changed meanwhile
			var shown = current();
			if (!res.success) {
				state.error = (res.data && res.data.message) || T.failed;
				if (!shown) render();
				return;
			}
			var d = res.data, have = {};
			state.items.forEach(function (it) { have[it.id] = true; });
			(d.items || []).forEach(function (it) {
				if (!have[it.id] && !state.skipped[it.id]) state.items.push(it);
			});
			state.left = parseInt(d.left, 10) || 0;
			setCounts(d.counts || {});
			// The card the user is looking at (maybe choosing words in it) is not drawn again.
			if (shown && current() === shown) renderSide(); else render();
		});
	}

	/** Ask for more cards when few are left in the browser and more wait on the site. */
	function topUp() {
		if (state.items.length < 5 && state.left - skippedCount() > state.items.length) load();
	}

	function setCounts(counts) {
		state.counts = counts;
		wrap.querySelectorAll('[data-count]').forEach(function (n) {
			var v = counts[n.getAttribute('data-count')];
			n.textContent = v === undefined ? '' : String(v);
		});
		// The number on the admin menu follows what was handled on this screen.
		var bubble = document.querySelector('#adminmenu a[href$="page=siblinks-queue"] .awaiting-mod');
		if (bubble && counts.all !== undefined) {
			var number = bubble.querySelector('.siblinks-q-bubble');
			if (number) number.textContent = String(counts.all);
			bubble.hidden = !counts.all;
		}
	}

	/** A suggestion was handled (by = -1) or came back (by = 1): the numbers follow. */
	function count(it, by) {
		state.left = Math.max(0, state.left + by);
		state.done = Math.max(0, state.done - by);
		var c = Object.assign({}, state.counts);
		(it.filters || []).forEach(function (f) {
			if (c[f] !== undefined) c[f] = Math.max(0, (parseInt(c[f], 10) || 0) + by);
		});
		setCounts(c);
	}

	// ---------------------------------------------------------------- the message above the card

	function toast(text, cls, undoable, viewUrl) {
		toastBox.textContent = '';
		toastBox.hidden = !text;
		if (!text) return;
		toastBox.className = 'siblinks-q-toast' + (cls ? ' ' + cls : '');
		toastBox.appendChild(el('span', 'siblinks-q-toast-text', text));
		var acts = el('span', 'siblinks-q-toast-acts');
		if (viewUrl) acts.appendChild(link('', T.view, viewUrl, true));
		if (undoable) acts.appendChild(button('button siblinks-q-undo', T.undo, undo));
		if (acts.childNodes.length) toastBox.appendChild(acts);
	}

	// ---------------------------------------------------------------- drawing

	function render() {
		var it = state.items[0];
		state.picker = null;
		card.textContent = '';
		card.classList.toggle('is-empty', !it);
		if (!it) {
			renderEmpty();
		} else {
			renderCard(it);
		}
		renderSide();
	}

	function renderEmpty() {
		if (state.loading) {
			card.appendChild(el('p', 'siblinks-q-loading', T.loading));
			return;
		}
		if (state.error) {
			var err = el('p', 'siblinks-error', state.error);
			err.setAttribute('role', 'alert');
			card.appendChild(err);
			card.appendChild(button('button', T.retry, load));
			return;
		}
		card.appendChild(el('h2', 'siblinks-q-empty-title', skippedCount() > 0 ? T.allSeen : (state.filter === 'all' ? T.empty : T.emptyFilter)));
		var lines = [];
		if (state.added > 0) lines.push(num(T.addedNow, state.added));
		if (skippedCount() > 0) lines.push(num(T.skipped, skippedCount()));
		if (lines.length) card.appendChild(el('p', 'siblinks-q-empty-text', lines.join(' ')));
		var acts = el('div', 'siblinks-q-actions');
		if (skippedCount() > 0) {
			acts.appendChild(button('button button-primary', T.showSkipped, function () {
				state.skipped = {};
				load();
			}));
		}
		if (state.filter !== 'all') {
			acts.appendChild(button('button', T.showAll, function () { setFilter('all'); }));
		}
		acts.appendChild(link('button' + (skippedCount() > 0 ? '' : ' button-primary'), T.more, Q.dashUrl, false));
		card.appendChild(acts);
	}

	function renderCard(it) {
		var top = el('div', 'siblinks-q-top');
		var on = el('span', 'siblinks-q-on', T.onPage + ' ');
		var pageLink = link('', it.postTitle, it.postUrl, false);
		pageLink.setAttribute('dir', 'auto');
		on.appendChild(pageLink);
		top.appendChild(on);
		top.appendChild(el('span', 'siblinks-strength siblinks-strength-' + it.level, it.levelLabel));
		card.appendChild(top);

		var text = el('div', 'siblinks-q-text');
		text.setAttribute('dir', 'auto');
		if (it.before) text.appendChild(el('span', 'siblinks-q-around', it.before + ' '));
		var sentence = el('span', 'siblinks-q-sentence');
		text.appendChild(sentence);
		if (it.after) text.appendChild(el('span', 'siblinks-q-around', ' ' + it.after));
		card.appendChild(text);
		if (window.SibLinksAnchorPicker) {
			state.picker = window.SibLinksAnchorPicker.create(sentence, {
				sentence: it.sentence,
				hint: it.hint,
				i18n: T,
				onSave: function (anchor) { return saveWords(it, anchor); }
			});
		} else {
			sentence.textContent = it.sentence;
		}

		var target = el('div', 'siblinks-q-target');
		target.appendChild(el('div', 'siblinks-q-label', T.leadsTo));
		var title = link('siblinks-q-target-title', it.targetTitle, it.targetUrl, true);
		title.setAttribute('dir', 'auto');
		target.appendChild(title);
		target.appendChild(el('div', 'siblinks-q-path ltr', it.targetPath));
		if (it.targetLead) {
			var lead = el('div', 'siblinks-q-lead', it.targetLead);
			lead.setAttribute('dir', 'auto');
			target.appendChild(lead);
		}
		card.appendChild(target);

		var chips = el('ul', 'siblinks-q-chips');
		if (it.reason) {
			var reason = el('li', 'siblinks-q-chip', it.reason);
			reason.setAttribute('dir', 'auto');
			chips.appendChild(reason);
		}
		(it.why || []).forEach(function (w) { chips.appendChild(el('li', 'siblinks-q-chip is-why', w)); });
		if (chips.childNodes.length) card.appendChild(chips);

		var note = el('p', 'siblinks-q-note', it.error || (it.canApply ? '' : it.noApply));
		note.id = 'siblinks-q-note';
		if (it.error) note.setAttribute('role', 'alert');
		note.hidden = !note.textContent;
		card.appendChild(note);

		var acts = el('div', 'siblinks-q-actions');
		if (it.canApply) {
			acts.appendChild(button('button button-primary siblinks-q-main', T.add, apply));
		} else {
			acts.appendChild(link('button button-primary siblinks-q-main', T.editor, it.editUrl, true));
		}
		acts.appendChild(button('button siblinks-q-skip', T.skip, skip));
		var more = el('span', 'siblinks-q-more');
		more.appendChild(button('button-link', T.words, function () { if (state.picker) state.picker.edit(); }));
		if (it.canApply) {
			more.appendChild(link('', T.editor, it.editUrl, true));
		} else {
			more.appendChild(button('button-link', T.copy, function (e) { copy(it.targetUrl, e.currentTarget); }));
		}
		acts.appendChild(more);
		acts.appendChild(button('button-link siblinks-q-dismiss', T.dismiss, dismiss));
		card.appendChild(acts);
		if (it.canApply) card.appendChild(el('p', 'siblinks-q-safe', it.revisions ? T.safe : T.safeNoRev));
	}

	function renderSide() {
		nextBox.textContent = '';
		var next = state.items.slice(1, 5);
		document.getElementById('siblinks-q-next-box').hidden = !state.items.length;
		if (!next.length && state.items.length) {
			nextBox.appendChild(el('li', 'siblinks-q-next-none', T.noNext));
		}
		next.forEach(function (it) {
			var li = el('li');
			var page = el('span', 'siblinks-q-next-page', it.postTitle);
			page.setAttribute('dir', 'auto');
			li.appendChild(page);
			var to = el('span', 'siblinks-q-next-to', T.to + ' ' + it.targetTitle);
			to.setAttribute('dir', 'auto');
			li.appendChild(to);
			nextBox.appendChild(li);
		});
		leftBox.textContent = state.left > 0 ? num(T.left, state.left) : '';
		var total = state.done + state.left;
		bar.style.inlineSize = (total ? Math.round(100 * state.done / total) : 0) + '%';
	}

	// ---------------------------------------------------------------- actions

	function current() { return state.items[0] || null; }
	function editing() { return !!(state.picker && state.picker.editing); }

	function setBusy(on, label) {
		state.busy = on;
		card.classList.toggle('is-busy', on);
		card.setAttribute('aria-busy', on ? 'true' : 'false');
		var main = card.querySelector('button.siblinks-q-main');
		if (main && on && label) main.textContent = label;
	}

	/** The current card is handled: show the next one. */
	function advance() {
		state.items.shift();
		render();
		card.focus();
		topUp();
	}

	function apply() {
		var it = current();
		if (!it || !it.canApply || state.busy || editing()) return;
		setBusy(true, T.adding);
		post('siblinks_apply', { id: it.id }).then(function (res) {
			setBusy(false);
			var d = res.data || {};
			if (current() !== it) return;
			if (!res.success) {
				// A page that is open in an editor, or a save that failed, may work on the next try.
				// Anything else will not: the editor is the way.
				if (['locked', 'busy', 'save'].indexOf(d.code) !== -1 || res.network || res.fatal || res.httpStatus === 403) {
					it.error = d.message || T.failed;
				} else {
					it.canApply = false;
					it.noApply = d.message || T.failed;
					it.error = '';
				}
				render();
				card.focus();
				return;
			}
			it.error = '';
			count(it, -1);
			if (d.undo) state.added++;
			state.last = d.undo ? { type: 'apply', item: it } : null;
			toast(d.message || '', 'is-ok', !!d.undo, it.viewUrl);
			advance();
		});
	}

	function skip() {
		var it = current();
		if (!it || state.busy || editing()) return;
		state.skipped[it.id] = it;
		advance();
	}

	function dismiss() {
		var it = current();
		if (!it || state.busy || editing()) return;
		setBusy(true);
		post('siblinks_status', { id: it.id, status: 'dismissed' }).then(function (res) {
			setBusy(false);
			if (current() !== it) return;
			if (!res.success) {
				it.error = (res.data && res.data.message) || T.failed;
				render();
				card.focus();
				return;
			}
			count(it, -1);
			state.last = { type: 'dismiss', item: it };
			toast(T.dismissed, '', true, '');
			advance();
		});
	}

	function undo() {
		var last = state.last;
		if (!last || state.busy || editing()) return;
		setBusy(true);
		var btn = toastBox.querySelector('.siblinks-q-undo');
		if (btn) { btn.disabled = true; if (last.type === 'apply') btn.textContent = T.removing; }
		var req = last.type === 'apply'
			? post('siblinks_apply_undo', { id: last.item.id })
			: post('siblinks_status', { id: last.item.id, status: 'new' });
		req.then(function (res) {
			setBusy(false);
			var d = res.data || {};
			if (!res.success) {
				// The link stays in the page: say why. A page open in an editor can be tried again.
				var again = d.code === 'locked' || d.code === 'busy' || res.network;
				toast(d.message || T.failed, 'is-error', again, last.type === 'apply' ? last.item.viewUrl : '');
				if (!again) state.last = null;
				var retry = toastBox.querySelector('.siblinks-q-undo');
				if (retry) retry.focus(); else card.focus();
				return;
			}
			state.last = null;
			count(last.item, 1);
			if (last.type === 'apply') state.added = Math.max(0, state.added - 1);
			delete state.skipped[last.item.id];
			state.items = state.items.filter(function (x) { return x.id !== last.item.id; });
			state.items.unshift(last.item);
			toast(d.message || '', '', false, '');
			render();
			card.focus();
		});
	}

	/** Save other words for the link, then read the card again: "Add link" may now be possible, or not. */
	function saveWords(it, anchor) {
		return post('siblinks_anchor', { id: it.id, anchor: anchor }).then(function (res) {
			if (!res.success) {
				window.alert((res.data && res.data.message) || T.failed);
				return false;
			}
			return post('siblinks_queue_list', { only: it.id }).then(function (again) {
				var fresh = again.success && again.data.items && again.data.items[0];
				if (fresh) {
					var i = state.items.indexOf(it);
					if (i !== -1) state.items[i] = fresh;
				} else {
					it.hint = anchor;
				}
				// The picker draws the sentence itself once this resolves; then the whole card is drawn again.
				setTimeout(function () { render(); card.focus(); }, 0);
				return true;
			});
		});
	}

	function copy(text, btn) {
		var label = btn.textContent;
		var done = function () { btn.textContent = T.copied; setTimeout(function () { btn.textContent = label; }, 1500); };
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(done, function () { window.prompt(T.copyFailed, text); });
			return;
		}
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.setAttribute('readonly', '');
		ta.className = 'siblinks-q-offscreen';
		document.body.appendChild(ta);
		ta.select();
		var ok = false;
		try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
		ta.remove();
		if (ok) done(); else window.prompt(T.copyFailed, text);
	}

	// ---------------------------------------------------------------- filters

	function setFilter(f) {
		if (state.busy) return;
		state.filter = f;
		state.items = [];
		// "Undo" belongs to the list that was on the screen.
		state.last = null;
		state.done = 0;
		toast('');
		wrap.querySelectorAll('.siblinks-q-filter').forEach(function (b) {
			var on = b.getAttribute('data-filter') === f;
			b.classList.toggle('is-on', on);
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		state.left = 0;
		if (state.loading) render(); // the old card goes at once, also while an earlier list is still on its way
		load();
	}
	wrap.querySelectorAll('.siblinks-q-filter').forEach(function (b) {
		b.addEventListener('click', function () { setFilter(b.getAttribute('data-filter')); });
	});

	// ---------------------------------------------------------------- keyboard

	// The shortcuts work only while the card itself is selected (not a button or a link inside
	// it, which keep their own keys), so they never get in the way of typing or of a screen reader.
	card.addEventListener('keydown', function (e) {
		if (e.target !== card || e.altKey || editing()) return;
		// A key that is held down acts once: every press is one decision.
		if (e.repeat) { e.preventDefault(); return; }
		if ((e.ctrlKey || e.metaKey) && !e.shiftKey && (e.key === 'z' || e.key === 'Z' || e.code === 'KeyZ')) {
			if (state.last) { e.preventDefault(); undo(); }
			return;
		}
		if (e.ctrlKey || e.metaKey || e.shiftKey) return;
		if (e.key === 'Enter') {
			e.preventDefault();
			apply();
		} else if (e.key === ' ' || e.key === 'Spacebar') {
			e.preventDefault();
			skip();
		} else if (e.key === 'Delete' || e.key === 'Backspace') { // the key marked "delete" on a Mac sends Backspace
			e.preventDefault();
			dismiss();
		}
	});

	load();
	card.focus({ preventScroll: true });
})();
