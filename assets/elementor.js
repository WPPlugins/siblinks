/* SibLinks: panel inside the Elementor editor.
 * Lists the page's suggestions; "Add link" puts the link into the Text Editor widget that holds the sentence,
 * through Elementor's own command API (so it can be undone with Ctrl+Z and is saved with the page).
 * Other widgets: the link is copied and the widget is selected, to add it by hand. */
(function () {
	'use strict';
	if (typeof SIBLINKS_EL === 'undefined') return;
	var T = SIBLINKS_EL.i18n;
	// The panel follows the direction of the user's language (sent by the plugin).
	var DIR = String(SIBLINKS_EL.rtl) === '1' ? 'rtl' : 'ltr';
	var POST_ID = parseInt(SIBLINKS_EL.postId, 10) || 0;
	var root, list, statusEl, runBtn, toggle, items = [], timer = null;
	// Suggestions whose link was added in this session but not saved yet: hidden here, and marked as done
	// by the server's check of the saved page (siblinks_list) after Elementor finishes saving.
	var pending = {}, saveHook = false, emptyText = T.notChecked;

	function ajax(action, params) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: SIBLINKS_EL.nonce }, params || {}));
		return fetch(SIBLINKS_EL.ajaxUrl, {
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

	// ------------------------------------------------------------------ link inside widget HTML

	/** Shared with the classic editor (textmatch.js): HTML in, HTML out (or an error code). */
	function linkInHtml(html, sentence, hint, url) {
		var TM = window.SibLinksTextMatch;
		if (!TM || !TM.linkInHtml) return { error: 'cantApply' };
		return TM.linkInHtml(html, sentence, hint, url);
	}

	// ------------------------------------------------------------------ Elementor document

	/** Every element container of the current document, depth first. */
	function containers() {
		var out = [];
		var top = window.elementor && elementor.getPreviewContainer ? elementor.getPreviewContainer() : null;
		(function walk(c) {
			if (!c) return;
			out.push(c);
			(c.children || []).forEach(walk);
		})(top);
		return out;
	}

	/** {container, key, html} of the widget whose text holds the sentence (Text Editor first). */
	function findWidget(sentence) {
		var TM = window.SibLinksTextMatch, best = null;
		if (!TM) return null;
		containers().forEach(function (c) {
			if (best && best.editable) return;
			var s = c.settings && c.settings.attributes;
			if (!s || !c.model || c.model.get('elType') !== 'widget') return;
			Object.keys(s).forEach(function (key) {
				var v = s[key];
				if (typeof v !== 'string' || v.indexOf('<') === -1 && v.length < 20) return;
				var text = new DOMParser().parseFromString(v, 'text/html').body.textContent;
				if (!TM.contains(text, sentence)) return;
				var editable = c.model.get('widgetType') === 'text-editor' && key === 'editor';
				if (!best || (editable && !best.editable)) best = { container: c, key: key, html: v, editable: editable };
			});
		});
		return best;
	}

	function reveal(container) {
		try { $e.run('document/elements/select', { container: container }); } catch (e) { /* older versions */ }
		try {
			if (container.view && container.view.$el && elementor.helpers && elementor.helpers.scrollToView) elementor.helpers.scrollToView(container.view.$el);
		} catch (e) { /* ignore */ }
	}

	function addLink(item) {
		var w = findWidget(item.sentence);
		if (!w) { say(T.notFound, true); return false; }
		if (!w.editable) {
			reveal(w.container);
			copy(item.targetUrl).catch(function () {});
			say(T.manual, false);
			return false;
		}
		var res = linkInHtml(w.html, item.sentence, item.hint, item.targetUrl);
		if (res.error) {
			reveal(w.container);
			copy(item.targetUrl).catch(function () {});
			say(T[res.error] || T.cantApply, res.error === 'notFound');
			return false;
		}
		var settings = {};
		settings[w.key] = res.html;
		try {
			$e.run('document/elements/settings', { container: w.container, settings: settings, options: { external: true } });
		} catch (e) {
			say(T.cantApply, true);
			return false;
		}
		reveal(w.container);
		say(T.applied, false);
		return true;
	}

	// ------------------------------------------------------------------ panel

	function say(msg, isError) {
		statusEl.textContent = msg || '';
		statusEl.classList.toggle('is-error', !!isError);
	}

	function setCount() {
		var n = items.filter(function (i) { return i.status === 'new' && !pending[i.id]; }).length;
		toggle.querySelector('.siblinks-el-count').textContent = n ? String(n) : '';
	}

	function setStatus(item, status) {
		ajax('siblinks_status', { id: item.id, status: status }).then(function (res) {
			if (!res.success) { say(res.data && res.data.message, true); return; }
			item.status = status;
			render();
		});
	}

	function row(item) {
		var sentence = h('div', { class: 'siblinks-el-sentence' });
		var picker = window.SibLinksAnchorPicker ? SibLinksAnchorPicker.create(sentence, {
			sentence: item.sentence, hint: item.hint, i18n: T,
			onSave: function (anchor) {
				return ajax('siblinks_anchor', { id: item.id, anchor: anchor }).then(function (res) {
					if (!res.success) { say(res.data && res.data.message, true); return false; }
					item.hint = anchor; say(T.anchorSaved, false); return true;
				});
			}
		}) : null;
		if (!picker) sentence.textContent = item.sentence;
		return h('li', { class: 'siblinks-el-item' }, [
			sentence,
			h('div', { class: 'siblinks-el-target' }, [T.linkTo + ' ', h('a', { href: item.targetUrl, target: '_blank', rel: 'noopener', text: item.targetTitle })]),
			item.reason ? h('div', { class: 'siblinks-el-reason', text: item.reason }) : null,
			h('div', { class: 'siblinks-el-actions' }, [
				h('button', { type: 'button', class: 'siblinks-el-btn is-primary', text: T.addLink, onclick: function () { if (addLink(item)) linkAdded(item); } }),
				h('button', { type: 'button', class: 'siblinks-el-btn', text: T.copy, onclick: function () { copy(item.targetUrl).then(function () { say(T.copied, false); }, function () { window.prompt(T.copy, item.targetUrl); }); } }),
				picker ? h('button', { type: 'button', class: 'siblinks-el-link', text: T.editAnchor, onclick: function () { picker.edit(); } }) : null,
				h('button', { type: 'button', class: 'siblinks-el-link', text: T.done, onclick: function () { setStatus(item, 'done'); } }),
				h('button', { type: 'button', class: 'siblinks-el-link is-muted', text: T.dismiss, onclick: function () { setStatus(item, 'dismissed'); } })
			])
		]);
	}

	function render() {
		list.textContent = '';
		var open = items.filter(function (i) { return i.status === 'new' && !pending[i.id]; });
		if (!open.length) {
			// Links waiting for the save / all handled / why there is nothing (from the server).
			var anyNew = items.some(function (i) { return i.status === 'new'; });
			var msg = anyNew ? T.noneOpen : (items.length ? T.allHandled : emptyText);
			if (msg) list.appendChild(h('li', { class: 'siblinks-el-empty', text: msg }));
		}
		open.forEach(function (it) { list.appendChild(row(it)); });
		setCount();
	}

	function load() {
		return ajax('siblinks_list', { post_id: POST_ID }).then(function (res) {
			if (!res.success) { say(res.data && res.data.message, true); return null; }
			items = res.data.items || [];
			if (typeof res.data.emptyText === 'string') emptyText = res.data.emptyText;
			render();
			if (res.data.credits) root.querySelector('.siblinks-el-credits').textContent = res.data.credits;
			var inb = root.querySelector('.siblinks-el-inbound');
			if (inb && res.data.inboundUrl) { inb.querySelector('a').href = res.data.inboundUrl; inb.hidden = false; }
			return res.data;
		});
	}

	function stopRun(msg) {
		clearTimeout(timer);
		timer = null;
		if (runBtn) runBtn.disabled = false;
		say(msg || '', !!msg);
	}

	function poll(failures) {
		clearTimeout(timer);
		timer = setTimeout(function () {
			ajax('siblinks_poll', { post_id: POST_ID }).then(function (res) {
				if (!res.success) {
					// Connection problems are retried a few times; any other error ends the wait.
					if (res.network && failures < 8) { poll(failures + 1); return; }
					stopRun((res.data && res.data.message) || T.badResponse);
					return;
				}
				var st = res.data.status;
				if (st === 'done') { stopRun(''); load(); return; }
				if (st === 'failed') { stopRun(res.data.error || T.failed); load(); return; }
				poll(res.data.warning ? failures + 1 : 0);
			});
		}, 2500);
	}

	/** The link is in the page but not saved yet: hide the suggestion until the save. */
	function linkAdded(item) {
		if (!saveHook) { setStatus(item, 'done'); return; } // no save event available: previous behaviour
		pending[item.id] = true;
		render();
	}

	/** Elementor runs UI "after" hooks of document/save/save only when the save request succeeded. */
	function watchSaves() {
		try {
			var hookUI = window.$e && $e.modules && $e.modules.hookUI;
			if (!hookUI || !hookUI.After || !$e.hooks || !$e.hooks.registerUIAfter) return false;
			var Hook = class extends hookUI.After {
				getCommand() { return 'document/save/save'; }
				getId() { return 'siblinks-links-after-save'; }
				getConditions(args) { return !args || args.status !== 'autosave'; }
				apply() { onSaved(); }
			};
			new Hook().register();
			return true;
		} catch (e) {
			return false;
		}
	}

	function onSaved() {
		if (!Object.keys(pending).length) return;
		pending = {};
		load();
	}

	function run() {
		runBtn.disabled = true;
		say(T.processing, false);
		ajax('siblinks_start', { post_id: POST_ID }).then(function (res) {
			if (!res.success) { stopRun((res.data && res.data.message) || T.badResponse); return; }
			if (res.data.status === 'done') { stopRun(''); load(); } else { poll(0); }
		});
	}

	function build() {
		toggle = h('button', { type: 'button', class: 'siblinks-el-toggle', 'aria-expanded': 'false', 'aria-controls': 'siblinks-el-panel' }, [T.title, h('span', { class: 'siblinks-el-count' })]);
		statusEl = h('p', { class: 'siblinks-el-status', role: 'status', 'aria-live': 'polite' });
		list = h('ul', { class: 'siblinks-el-list' });
		runBtn = SIBLINKS_EL.canRun === '1' ? h('button', { type: 'button', class: 'siblinks-el-btn', text: T.check, onclick: run }) : null;
		root = h('div', { class: 'siblinks-el', dir: DIR }, [
			h('div', { class: 'siblinks-el-panel', id: 'siblinks-el-panel', role: 'region', 'aria-label': T.title, hidden: '' }, [
				h('div', { class: 'siblinks-el-head' }, [
					h('strong', { text: T.title }),
					h('button', { type: 'button', class: 'siblinks-el-link', 'aria-label': T.close, text: '×', onclick: function () { open(false); } })
				]),
				h('p', { class: 'siblinks-el-help', text: T.saveNote }),
				h('div', { class: 'siblinks-el-bar' }, [runBtn, h('span', { class: 'siblinks-el-credits' })]),
				statusEl,
				list,
				h('p', { class: 'siblinks-el-help siblinks-el-inbound', hidden: '' }, [h('a', { href: '#', target: '_blank', rel: 'noopener', text: T.inAction || T.inbound })])
			]),
			toggle
		]);
		toggle.addEventListener('click', function () { open(root.querySelector('.siblinks-el-panel').hidden); });
		root.addEventListener('keydown', function (e) {
			if ((e.key === 'Escape' || e.key === 'Esc') && !root.querySelector('.siblinks-el-panel').hidden) {
				e.stopPropagation();
				open(false);
				toggle.focus();
			}
		});
		document.body.appendChild(root);
		saveHook = watchSaves();
		load();
	}

	function open(yes) {
		var panel = root.querySelector('.siblinks-el-panel');
		panel.hidden = !yes;
		toggle.setAttribute('aria-expanded', yes ? 'true' : 'false');
		if (yes) { var first = panel.querySelector('button'); if (first) first.focus(); }
	}

	window.SibLinksElementor = { linkInHtml: linkInHtml, findWidget: findWidget, addLink: addLink };

	function boot() {
		if (root) return;
		build();
	}
	if (window.elementor && elementor.on) {
		elementor.on('preview:loaded', boot);
	}
	// Fallback when the event already fired or is not available.
	window.addEventListener('load', function () { setTimeout(boot, 1500); });
})();
