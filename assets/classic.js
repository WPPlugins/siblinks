/* SibLinks: panel inside the classic editor (the "Internal links" box on the edit screen).
 *
 * Runs a check in place and lists the suggestions next to the content.
 * - "Show" finds the sentence in the editor, selects the words and copies the link.
 * - "Add link" puts the link on the words: in the Visual tab through TinyMCE (one undo step, Ctrl+Z),
 *   in the Text tab as a small edit of the HTML source (only where the words are plain text there).
 *   Anything else falls back to "select and copy", so the content is never changed beyond the link.
 * - A suggestion is marked as done only after the page is saved: the next load (siblinks_list) compares
 *   the saved page with the open suggestions and marks the linked ones as done.
 * Vanilla JS, no build step.
 */
(function () {
	'use strict';
	if (typeof SIBLINKS_CL === 'undefined') return;
	var T = SIBLINKS_CL.i18n;
	var _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	var POST_ID = parseInt(SIBLINKS_CL.postId, 10) || 0;
	var CAN_RUN = String(SIBLINKS_CL.canRun) === '1';
	var TM = window.SibLinksTextMatch;

	var box, list, statusEl, elapsedEl, runBtn, creditsEl, countEl;
	var items = [], added = {}, pollTimer = null, tickTimer = null, running = false, emptyText = T.notChecked;
	var pollCount = 0, failures = 0, startedAt = 0, clockSkew = 0;

	// ------------------------------------------------------------------ helpers

	function ajax(action, params) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: SIBLINKS_CL.nonce }, params || {}));
		return fetch(SIBLINKS_CL.ajaxUrl, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
		}).then(function (r) {
			return r.text().then(function (text) {
				var json = null;
				try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
				if (json && typeof json === 'object' && 'success' in json) return json;
				// check_ajax_referer() failures answer "-1" with 403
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

	/**
	 * Message under the buttons. kind: '' | 'error' | 'ok'. With `action` ({label, run}) a button follows the text.
	 */
	function say(msg, kind, action) {
		statusEl.textContent = '';
		statusEl.className = 'siblinks-cl-status' + (kind ? ' is-' + kind : '');
		if (!msg) return;
		statusEl.appendChild(document.createTextNode(msg));
		if (action) {
			statusEl.appendChild(document.createTextNode(' '));
			statusEl.appendChild(h('button', { type: 'button', class: 'button-link', text: action.label, onclick: action.run }));
		}
	}

	// ------------------------------------------------------------------ the editor

	/** The TinyMCE editor of the content, when the Visual tab is the one showing. */
	function visual() {
		var ed = window.tinymce && window.tinymce.get ? window.tinymce.get('content') : null;
		return ed && !ed.isHidden() && ed.getBody() ? ed : null;
	}

	function hasVisual() {
		return !!(window.tinymce && window.tinymce.get && window.tinymce.get('content'));
	}

	function textarea() { return document.getElementById('content'); }

	/**
	 * The regular editor is on screen. Page builders (e.g. WPBakery's backend editor) hide it and keep
	 * their own copy of the content, so a change made in the hidden editor could be lost or break the layout.
	 */
	function editorShown() {
		var wrap = document.getElementById('postdivrich');
		return !!wrap && wrap.offsetParent !== null;
	}

	/** Unsaved changes in the content (same test WordPress uses before leaving the page). */
	function unsaved() {
		try {
			if (window.wp && wp.autosave && wp.autosave.server && wp.autosave.server.postChanged) return !!wp.autosave.server.postChanged();
		} catch (e) { /* fall through */ }
		var ed = visual();
		return !!(ed && ed.isDirty());
	}

	/** Where the sentence (and the words) are in the Visual tab: {ed, body, index, loc} or null. */
	function findVisual(item) {
		var ed = visual();
		if (!ed || !TM) return null;
		var body = ed.getBody();
		var index = TM.textIndex(body);
		var loc = TM.locate(index.text, item.sentence, item.hint);
		return loc.sentence ? { ed: ed, body: body, index: index, loc: loc } : null;
	}

	function scrollTo(node) {
		var el = node && (node.nodeType === 1 ? node : node.parentNode);
		if (el && el.scrollIntoView) {
			try { el.scrollIntoView({ block: 'center' }); } catch (e) { el.scrollIntoView(); }
		}
	}

	/** Select [start, end) of the Visual tab's text and bring it into view. */
	function selectVisual(f, span) {
		var r = TM.range(f.index, span[0], span[1]);
		if (!r) return false;
		f.ed.focus();
		f.ed.selection.setRng(r);
		scrollTo(r.startContainer);
		return true;
	}

	/** Select [start, end) of the Text tab and bring it into view. */
	function selectText(ta, span) {
		ta.focus();
		ta.setSelectionRange(span[0], span[1]);
		// Scroll the textarea so the selection shows: measure the text before it in a hidden copy.
		var before = ta.value.slice(0, span[0]);
		var lines = before.split('\n').length;
		var lh = parseFloat(window.getComputedStyle(ta).lineHeight) || 20;
		ta.scrollTop = Math.max(0, (lines - 3) * lh);
		scrollTo(ta);
	}

	function copyLink(item) {
		copy(item.targetUrl).catch(function () { window.prompt(T.copy, item.targetUrl); });
	}

	/** "Show": select the words (or the sentence) in the editor and copy the link. */
	function show(item) {
		if (!editorShown()) { copyLink(item); say(T.noEditor, 'error'); return; }
		var f = findVisual(item);
		if (f) {
			if (selectVisual(f, f.loc.hint || f.loc.sentence)) {
				copyLink(item);
				say(f.loc.hint ? T.shown : T.shownNoHint, 'ok');
				return;
			}
		} else if (!visual()) {
			var ta = textarea();
			var loc = ta && TM ? TM.locateInSource(ta.value, item.sentence, item.hint) : null;
			if (loc && loc.sentence) {
				selectText(ta, loc.hint && !loc.problem ? loc.hint : loc.sentence);
				copyLink(item);
				say(T.shownText, 'ok');
				return;
			}
			say(hasVisual() ? T.textNotFound : T.notFound, 'error');
			return;
		}
		say(T.notFound, 'error');
	}

	/** Add the link in the Visual tab. @return {string} '' on success, else an error key. */
	function addVisual(item, f) {
		if (!f.loc.hint) return item.hint ? 'cantApply' : 'noHint';
		var r = TM.range(f.index, f.loc.hint[0], f.loc.hint[1]);
		if (!r) return 'cantApply';
		var problem = TM.rangeProblem(r);
		if (problem) return problem;

		var ed = f.ed, body = f.body;
		var beforeText = body.textContent, beforeTags = TM.tagCounts(body), link = null;
		try {
			ed.undoManager.transact(function () {
				link = TM.wrapRange(r, item.targetUrl, function () { return ed.dom.create('a', { href: item.targetUrl }); });
			});
		} catch (e) {
			link = null;
		}
		// Safety: only the link may change. Otherwise take the step back
		// (also when wrapping failed halfway and the words were already taken out).
		if (!link || body.textContent !== beforeText || TM.lostTags(beforeTags, TM.tagCounts(body))) {
			if (link || body.textContent !== beforeText || TM.lostTags(beforeTags, TM.tagCounts(body))) {
				try { ed.undoManager.undo(); } catch (e) { /* nothing to undo */ }
			}
			return 'cantApply';
		}
		ed.selection.select(link);
		ed.nodeChanged();
		ed.setDirty(true);
		scrollTo(link);
		return '';
	}

	/** Add the link in the Text tab (HTML source). @return {string} '' on success, else an error key. */
	function addText(item) {
		var ta = textarea();
		if (!ta || !TM) return 'cantApply';
		var edit = TM.linkInSource(ta.value, item.sentence, item.hint, item.targetUrl);
		if (edit.error) return edit.error;
		var orig = ta.value;
		var expected = orig.slice(0, edit.start) + edit.text + orig.slice(edit.end);
		ta.focus();
		ta.setSelectionRange(edit.start, edit.end);
		// insertText keeps the browser's own undo (Ctrl+Z) working in the textarea.
		try { document.execCommand('insertText', false, edit.text); } catch (e) { /* not supported */ }
		if (ta.value !== expected) {
			// Not supported, or the browser changed something else: write the exact result (no native undo then).
			ta.value = expected;
			ta.dispatchEvent(new Event('input', { bubbles: true }));
		}
		ta.setSelectionRange(edit.start, edit.start + edit.text.length);
		return '';
	}

	/** After a failed "Add link": select what we can and copy the link, so it can be added by hand. */
	function fallback(item, err) {
		copyLink(item);
		var f = findVisual(item);
		if (f) {
			selectVisual(f, f.loc.hint || f.loc.sentence);
		} else if (!visual()) {
			var ta = textarea();
			var loc = ta ? TM.locateInSource(ta.value, item.sentence, item.hint) : null;
			if (loc && loc.sentence) selectText(ta, loc.hint || loc.sentence);
		}
		if (err === 'notFound') return say(visual() || !hasVisual() ? T.notFound : T.textNotFound, 'error');
		if (err === 'noHint') return say(T.noHint, 'error');
		if (err === 'alreadyLink') return say(T.alreadyLink, 'error');
		say(visual() ? T.cantApply : (hasVisual() ? T.textCantApply : T.textOnlyCantApply), 'error');
	}

	function addLink(item) {
		if (!editorShown()) { copyLink(item); say(T.noEditor, 'error'); return; }
		if (!TM) { fallback(item, 'cantApply'); return; }
		var err;
		if (visual()) {
			var f = findVisual(item);
			err = f ? addVisual(item, f) : 'notFound';
		} else {
			err = addText(item);
		}
		if (err) { fallback(item, err); return; }
		added[item.id] = true;
		render();
		say(T.appliedClassic, 'ok');
	}

	/**
	 * A link added in this session can be undone (Ctrl+Z) or deleted before saving: then the suggestion
	 * goes back to the list. Checks that a link to the target is still in the content.
	 */
	var recheckTimer = null;
	function recheckAdded() {
		clearTimeout(recheckTimer);
		recheckTimer = setTimeout(function () {
			var ids = Object.keys(added);
			if (!ids.length) return;
			var ed = visual(), ta = textarea(), changed = false;
			ids.forEach(function (id) {
				var item = items.filter(function (i) { return String(i.id) === id; })[0];
				if (!item) return;
				var still;
				if (ed) {
					still = Array.prototype.some.call(ed.getBody().querySelectorAll('a[href]'), function (a) { return a.getAttribute('href') === item.targetUrl; });
				} else {
					var src = ta ? ta.value : '';
					still = src.indexOf('href="' + item.targetUrl + '"') !== -1
						|| src.indexOf('href="' + TM.escAttr(item.targetUrl) + '"') !== -1;
				}
				if (!still) { delete added[id]; changed = true; }
			});
			if (changed) render();
		}, 300);
	}

	function watchEditor(ed) {
		if (!ed || ed.id !== 'content' || ed._siblinksWatched) return;
		ed._siblinksWatched = true;
		ed.on('undo redo change keyup SetContent', recheckAdded);
	}

	// ------------------------------------------------------------------ suggestions list

	function setStatus(item, status) {
		return ajax('siblinks_status', { id: item.id, status: status }).then(function (res) {
			if (!res.success) { say((res.data && res.data.message) || T.updateFailed, 'error'); return false; }
			item.status = status;
			return true;
		});
	}

	/** "Done" / "Not relevant", with a way back. */
	function mark(item, status) {
		setStatus(item, status).then(function (ok) {
			if (!ok) return;
			render();
			say(status === 'done' ? T.markedDone : T.markedNo, '', {
				label: T.undo,
				run: function () {
					setStatus(item, 'new').then(function (back) {
						if (!back) return;
						render();
						say(T.restored, '');
					});
				}
			});
		});
	}

	function block(item) {
		if (!window.confirm(T.blockAsk.replace('%s', item.targetTitle))) return;
		ajax('siblinks_block_target', { target: item.targetId }).then(function (res) {
			if (!res.success) { say((res.data && res.data.message) || T.updateFailed, 'error'); return; }
			items.forEach(function (i) { if (i.targetId === item.targetId && i.status === 'new') i.status = 'dismissed'; });
			render();
			say(T.blocked, '');
		});
	}

	function card(item) {
		var sentence = h('div', { class: 'siblinks-cl-sentence', dir: 'auto' });
		var picker = window.SibLinksAnchorPicker ? window.SibLinksAnchorPicker.create(sentence, {
			sentence: item.sentence, hint: item.hint, i18n: T,
			onSave: function (anchor) {
				return ajax('siblinks_anchor', { id: item.id, anchor: anchor }).then(function (res) {
					if (!res.success) { say((res.data && res.data.message) || T.updateFailed, 'error'); return false; }
					item.hint = anchor;
					say(T.anchorSaved, 'ok');
					return true;
				});
			}
		}) : null;
		if (!picker) sentence.textContent = item.sentence;

		var target = h('div', { class: 'siblinks-cl-target' }, [
			h('span', { class: 'siblinks-cl-label', text: T.linkTo + ' ' }),
			h('a', { href: item.targetUrl, target: '_blank', rel: 'noopener', dir: 'auto', text: item.targetTitle })
		]);
		var why = h('div', { class: 'siblinks-cl-reason is-' + item.level, text: item.reason || item.levelLabel });

		if (added[item.id]) {
			return h('li', { class: 'siblinks-cl-item is-added' }, [sentence, target, h('p', { class: 'siblinks-cl-added', text: T.addedNote })]);
		}
		return h('li', { class: 'siblinks-cl-item' }, [
			sentence,
			item.stale ? h('p', { class: 'siblinks-cl-note', text: T.stale }) : null,
			target,
			why,
			h('div', { class: 'siblinks-cl-actions' }, [
				h('button', { type: 'button', class: 'button button-primary button-small', text: T.addLink, onclick: function () { addLink(item); } }),
				h('button', { type: 'button', class: 'button button-small', text: T.show, onclick: function () { show(item); } }),
				h('button', { type: 'button', class: 'button button-small', text: T.copy, onclick: function () {
					copy(item.targetUrl).then(function () { say(T.copied, 'ok'); }, function () { window.prompt(T.copy, item.targetUrl); });
				} })
			]),
			h('div', { class: 'siblinks-cl-secondary' }, [
				picker ? h('button', { type: 'button', class: 'button-link', text: T.editAnchor, onclick: function () { picker.edit(); } }) : null,
				h('button', { type: 'button', class: 'button-link', text: T.done, onclick: function () { mark(item, 'done'); } }),
				h('button', { type: 'button', class: 'button-link', text: T.dismiss, onclick: function () { mark(item, 'dismissed'); } }),
				SIBLINKS_CL.canBlock === '1' ? h('button', { type: 'button', class: 'button-link is-destructive', text: T.block, onclick: function () { block(item); } }) : null
			])
		]);
	}

	function render() {
		list.textContent = '';
		var open = items.filter(function (i) { return i.status === 'new'; });
		if (!open.length) {
			// The server says why the list is empty (not checked yet / no suggestions / all handled);
			// nothing while a check runs: the status line says that.
			var msg = running ? '' : (items.length ? T.allHandled : emptyText);
			if (msg) list.appendChild(h('li', { class: 'siblinks-cl-empty', text: msg }));
		}
		open.forEach(function (it) { list.appendChild(card(it)); });
		var n = open.filter(function (i) { return !added[i.id]; }).length;
		/* translators: %d: number of open suggestions. */
		countEl.textContent = n ? sprintf(_n('%d open suggestion', '%d open suggestions', n, 'siblinks'), n) : '';
	}

	function setCredits(text) {
		if (typeof text === 'string') creditsEl.textContent = text;
	}

	function load(afterRun) {
		return ajax('siblinks_list', { post_id: POST_ID }).then(function (res) {
			if (!res.success) { say((res.data && res.data.message) || T.badResponse, 'error'); return; }
			var d = res.data;
			items = d.items || [];
			if (typeof d.emptyText === 'string') emptyText = d.emptyText;
			added = {};
			render();
			setCredits(d.credits);
			if (runBtn) runBtn.textContent = d.job ? T.recheck : T.check;
			if (d.autoDone) {
				/* translators: %d: number of links found. */
				say(sprintf(_n('We found %d link you already added to the page. The suggestion was marked as done.', 'We found %d links you already added to the page. The suggestions were marked as done.', d.autoDone, 'siblinks'), d.autoDone), 'ok');
			} else if (d.job && d.job.status === 'failed') {
				say(T.failed + ' ' + (d.job.error || ''), 'error');
			} else if (afterRun || (d.job && d.job.status === 'done')) {
				say(d.job && d.job.when ? T.lastCheck.replace('%s', d.job.when) : '', '');
			}
			if (d.job && (d.job.status === 'queued' || d.job.status === 'processing') && !pollTimer) {
				// A check started elsewhere (or before a reload) is still running: follow it.
				busy(true);
				say(T.processing, '');
				schedulePoll();
			}
		});
	}

	// ------------------------------------------------------------------ running a check

	function updateElapsed() {
		if (!startedAt) { elapsedEl.hidden = true; return; }
		elapsedEl.hidden = false;
		var secs = Math.max(0, Math.round(Date.now() / 1000 - clockSkew - startedAt));
		elapsedEl.textContent = seconds(secs);
	}

	/** "12 seconds", in the user's language. */
	function seconds(n) {
		/* translators: %d: number of seconds since the check started. */
		return sprintf(_n('%d second', '%d seconds', n, 'siblinks'), n);
	}

	function busy(on) {
		if (running !== on) {
			running = on;
			if (list) render(); // hide (or bring back) the empty-list message
		}
		if (runBtn) {
			runBtn.disabled = on;
			runBtn.setAttribute('aria-busy', on ? 'true' : 'false');
		}
		clearInterval(tickTimer);
		if (on) {
			tickTimer = setInterval(updateElapsed, 1000);
		} else {
			startedAt = 0;
		}
		updateElapsed();
	}

	function stop(msg, kind) {
		clearTimeout(pollTimer);
		pollTimer = null;
		busy(false);
		say(msg || '', kind || '');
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
				say(T.retrying, 'warn');
				schedulePoll();
				return;
			}
			stop(res.network ? T.gaveUp : ((res.data && res.data.message) || T.badResponse), 'error');
			return;
		}
		var d = res.data;
		syncClock(d);
		setCredits(d.credits);
		if (d.status === 'done') {
			stop('', '');
			load(true);
			return;
		}
		if (d.status === 'failed') {
			stop(d.error || T.badResponse, 'error');
			load(false);
			return;
		}
		if (d.warning) {
			failures++;
			if (failures > 8) { stop(T.gaveUp, 'error'); return; }
			say(T.retrying, 'warn');
		} else {
			failures = 0;
			say(T[d.status] || T.processing, '');
		}
		schedulePoll();
	}

	function schedulePoll() {
		pollCount++;
		var delay = pollCount < 10 ? 3000 : Math.min(15000, 3000 + (pollCount - 10) * 2000);
		clearTimeout(pollTimer);
		pollTimer = setTimeout(function () {
			ajax('siblinks_poll', { post_id: POST_ID }).then(handle);
		}, delay);
	}

	function run(skipAsk) {
		if (!skipAsk && unsaved() && !window.confirm(T.unsavedRun)) return;
		pollCount = 0;
		failures = 0;
		startedAt = Math.round(Date.now() / 1000);
		clockSkew = 0;
		busy(true);
		say(T.starting, '');
		ajax('siblinks_start', { post_id: POST_ID }).then(handle);
	}

	// ------------------------------------------------------------------ boot

	function build() {
		box = document.getElementById('siblinks-cl');
		if (!box) return false;
		box.textContent = '';
		runBtn = CAN_RUN ? h('button', { type: 'button', class: 'button', text: T.check, onclick: function () { run(false); } }) : null;
		creditsEl = h('span', { class: 'siblinks-cl-credits' });
		statusEl = h('p', { class: 'siblinks-cl-status', role: 'status', 'aria-live': 'polite' });
		// The seconds counter sits next to the live region, not inside it, so screen readers do not read it every second.
		elapsedEl = h('span', { class: 'siblinks-cl-elapsed', 'aria-hidden': 'true' });
		elapsedEl.hidden = true;
		countEl = h('p', { class: 'siblinks-cl-count' });
		list = h('ul', { class: 'siblinks-cl-list' });
		[
			h('div', { class: 'siblinks-cl-bar' }, [runBtn, creditsEl]),
			h('div', { class: 'siblinks-cl-progress' }, [statusEl, elapsedEl]),
			countEl,
			list,
			h('p', { class: 'siblinks-cl-foot' }, [
				h('span', { text: T.savedOnlyShort + ' ' }),
				h('a', { href: SIBLINKS_CL.pageUrl, target: '_blank', rel: 'noopener', text: T.allSugg })
			]),
			SIBLINKS_CL.inboundUrl ? h('p', { class: 'siblinks-cl-foot' }, [
				h('a', { href: SIBLINKS_CL.inboundUrl, target: '_blank', rel: 'noopener', text: T.inAction || T.inbound })
			]) : null
		].forEach(function (n) { if (n) box.appendChild(n); });
		return true;
	}

	function boot() {
		// A check uses one of the customer's checks, so this screen never starts one by itself, even from
		// an old "suggest links" address (0.9.0) still in the browser's history: drop that parameter.
		try {
			var u = new URL(window.location.href);
			if (u.searchParams.has('siblinks_run')) {
				u.searchParams.delete('siblinks_run');
				window.history.replaceState(null, '', u.toString());
			}
		} catch (e) { /* old browser: harmless */ }
		if (!build()) return;
		// Follow edits, to bring back a suggestion whose new link was undone before saving.
		var ta = textarea();
		if (ta) ta.addEventListener('input', recheckAdded);
		if (window.tinymce && window.tinymce.get) watchEditor(window.tinymce.get('content'));
		if (window.jQuery) window.jQuery(document).on('tinymce-editor-init', function (e, ed) { watchEditor(ed); });
		// Switching between the Visual and Text tabs re-renders the content.
		document.addEventListener('click', function (e) {
			if (e.target && (e.target.id === 'content-tmce' || e.target.id === 'content-html')) recheckAdded();
		});
		load(false).then(function () {
			// Opened from "suggest links" in the posts list: bring the box into view and point at the
			// button. The check itself starts only when the user clicks it.
			if (window.location.hash === '#siblinks-box' && runBtn && !pollTimer) {
				var postbox = document.getElementById('siblinks-box');
				if (postbox && postbox.scrollIntoView) postbox.scrollIntoView({ block: 'start' });
				runBtn.classList.add('button-primary');
				runBtn.focus();
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}

	// For tests.
	window.SibLinksClassic = { addLink: addLink, show: show, items: function () { return items; } };
})();
