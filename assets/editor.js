/* SibLinks: block editor sidebar. Plain JS on wp.* packages (no build step). */
(function (wp) {
	'use strict';
	if (!wp || !wp.plugins || !wp.element || typeof SIBLINKS_ED === 'undefined') {
		return;
	}
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var Fragment = wp.element.Fragment;
	var C = wp.components;
	var data = wp.data;
	var RT = wp.richText;
	var T = SIBLINKS_ED.i18n;
	var _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	// WP 6.6+ moved these to wp.editor; older versions have them in wp.editPost.
	var slots = (wp.editor && wp.editor.PluginSidebar) ? wp.editor : wp.editPost;
	var SIDEBAR = 'siblinks-links-sidebar';
	var PLUGIN = 'siblinks-links';
	var TM = window.SibLinksTextMatch;
	// Blocks whose "content" is not rich text: rewriting them through RichText would change their markup.
	var NO_AUTO = ['core/freeform', 'core/html', 'core/code', 'core/shortcode'];
	// The SibLinks mark, in the current text color. Same path as SibLinks_Admin::MARK_PATH.
	var ICON = el('svg', { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 64 64', width: 24, height: 24, 'aria-hidden': true, focusable: 'false' },
		el('path', { fill: 'currentColor', fillRule: 'evenodd', d: 'M54.4 12.7L54 11.5L53.6 10.8L52.9 9.7L52 8.8L50.9 8.2L50.1 7.8L49.3 7.6L48 7.5L46.7 7.6L45.9 7.8L45.1 8.2L44 8.8L43.4 9.4L42.9 10L24 10L22.8 10.1L21.8 10.2L20.8 10.4L19.8 10.7L18.9 11.1L18 11.5L17.1 12L16.2 12.6L14.9 13.7L14.2 14.4L13.4 15.5L12.5 17L11.9 18.2L11.4 19.8L11.2 20.8L11 22.1L11 23.2L11.1 24.9L11.3 25.9L11.6 26.9L12.1 28.1L12.8 29.7L13.6 30.8L14.7 32.1L15.4 32.8L16.5 33.6L18 34.5L19.2 35.1L20.1 35.4L21.8 35.8L23.1 36L24.8 36L24.6 35.6L25.1 36.6L25.8 37.4L26.6 38.2L27.4 38.9L28.8 39.6L29.9 40L30.9 40.2L32 40.2L33.6 40.1L34.7 39.8L35.6 39.4L37 38.5L37.8 37.8L38.5 37L39.2 36L40.4 36L41.5 36.2L42.3 36.5L42.9 37L43.5 37.5L44 38.1L44.6 39.1L44.9 39.8L45 40.6L45 41.4L44.9 42.2L44.6 42.9L44 43.9L43.5 44.5L42.9 45L41.9 45.6L41.2 45.9L40.4 46L21.1 46L20.3 45.1L19.6 44.6L18.9 44.2L17.7 43.7L16.8 43.6L15.6 43.5L14.7 43.6L13.5 44L12.8 44.4L12 44.8L11.4 45.4L10.8 46L10.4 46.8L10 47.5L9.6 48.7L9.5 50L9.6 50.8L9.7 51.7L10 52.5L10.4 53.2L10.8 54L11.4 54.6L12.4 55.4L13.5 56L14.7 56.4L16 56.5L17.3 56.4L18.1 56.2L18.9 55.8L20 55.2L20.6 54.6L21.1 54L40 54L41.2 53.9L42.2 53.8L43.2 53.6L44.2 53.3L45.1 52.9L46.7 52.2L47.5 51.6L48.3 51L49.1 50.3L49.8 49.6L50.6 48.5L51.2 47.7L51.9 46.1L52.3 45.2L52.7 43.9L52.9 42.9L53 41.2L53 40.1L52.8 38.8L52.4 37.1L52.1 36.2L51.5 35L50.6 33.5L49.8 32.4L49.1 31.7L48.3 31L46.9 30L45.8 29.3L44.2 28.7L43.2 28.4L42.2 28.2L40.9 28L39.2 28L39.4 28.4L38.9 27.4L38.2 26.6L37.4 25.8L36.6 25.1L35.2 24.4L34.1 24L33.1 23.8L32 23.8L30.4 23.9L29.3 24.2L28.4 24.6L27 25.5L26.2 26.2L25.5 27L24.8 28L23.6 28L22.5 27.8L21.7 27.5L21.1 27L20.2 26.2L19.7 25.6L19.4 24.9L19.1 24.2L19 23L19.1 22.2L19.2 21.5L19.5 20.7L20 20.1L20.5 19.5L21.4 18.7L22.1 18.4L22.8 18.1L23.6 18L42.9 18L43.7 18.9L44.4 19.4L45.1 19.8L45.9 20.2L46.7 20.4L48 20.5L48.8 20.4L49.7 20.3L50.9 19.8L52 19.2L52.9 18.3L53.6 17.3L54.2 16.1L54.4 14.8L54.5 14ZM36.7 32.9L36.4 33.8L35.9 34.6L35.4 35.4L34.6 35.9L33.8 36.4L32.9 36.7L32 36.8L31.1 36.7L30.2 36.4L29.4 35.9L28.6 35.4L28.1 34.6L27.6 33.8L27.3 32.9L27.2 32L27.3 31.1L27.6 30.2L28.1 29.4L28.6 28.6L29.4 28.1L30.2 27.6L31.1 27.3L32 27.2L32.9 27.3L33.8 27.6L34.6 28.1L35.4 28.6L35.9 29.4L36.4 30.2L36.7 31.1L36.8 32Z' }));

	// ------------------------------------------------------------------ helpers

	/** "12 seconds", in the user's language. */
	function seconds(n) {
		/* translators: %d: number of seconds since the check started. */
		return sprintf(_n('%d second', '%d seconds', n, 'siblinks'), n);
	}


	function ajax(action, params) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: SIBLINKS_ED.nonce }, params || {}));
		return fetch(SIBLINKS_ED.ajaxUrl, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
		}).then(function (r) {
			return r.text().then(function (text) {
				var json = null;
				try { json = JSON.parse(text); } catch (e) { /* not JSON */ }
				if (json && typeof json === 'object' && 'success' in json) return json;
				return { success: false, data: { message: (r.status === 403 || text.trim() === '-1') ? T.expired : T.badResponse } };
			});
		}, function () {
			return { success: false, network: true, data: { message: T.netError } };
		});
	}

	function notify(kind, msg) {
		data.dispatch('core/notices').createNotice(kind, msg, { type: 'snackbar', isDismissible: true });
	}

	function postId() { return data.select('core/editor').getCurrentPostId(); }

	function copy(text) {
		if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
		return new Promise(function (resolve, reject) {
			var ta = document.createElement('textarea');
			ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
			document.body.appendChild(ta); ta.select();
			var ok = false;
			try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
			ta.remove();
			if (ok) { resolve(); } else { reject(); }
		});
	}

	function rawContent(block) {
		var c = block && block.attributes ? block.attributes.content : null;
		if (c === null || c === undefined) return null;
		if (typeof c === 'string') return c;
		if (typeof c.toHTMLString === 'function') return c.toHTMLString();
		return String(c);
	}

	function allBlocks() {
		var out = [];
		(function walk(list) {
			list.forEach(function (b) {
				out.push(b);
				if (b.innerBlocks && b.innerBlocks.length) walk(b.innerBlocks);
			});
		})(data.select('core/block-editor').getBlocks());
		return out;
	}

	function canvasDoc() {
		var frame = document.querySelector('iframe[name="editor-canvas"]');
		return frame && frame.contentDocument ? frame.contentDocument : document;
	}

	function blockEl(clientId) {
		return canvasDoc().querySelector('[data-block="' + clientId + '"]');
	}

	/** True when the block's "content" attribute is rich text, so a link can be added to it safely. */
	function richTextBlock(block) {
		if (NO_AUTO.indexOf(block.name) !== -1) return false;
		var type = wp.blocks && wp.blocks.getBlockType ? wp.blocks.getBlockType(block.name) : null;
		var attr = type && type.attributes ? type.attributes.content : null;
		if (!attr) return !type; // unknown registry: rely on the exclusion list
		return attr.source === 'rich-text' || attr.source === 'html';
	}

	/** The block that contains the sentence. html is null when the link cannot be added automatically. */
	function findBlock(sentence) {
		var blocks = allBlocks();
		for (var i = 0; i < blocks.length; i++) {
			var html = rawContent(blocks[i]);
			if (!html) continue;
			var auto = richTextBlock(blocks[i]);
			var text = auto ? RT.create({ html: html }).text : new DOMParser().parseFromString(html, 'text/html').body.textContent;
			if (TM.contains(text, sentence)) {
				return { block: blocks[i], html: auto ? html : null };
			}
		}
		// Other block types (tables, columns...): look at what the editor renders.
		var best = null;
		canvasDoc().querySelectorAll('[data-block]').forEach(function (n) {
			if (TM.contains(n.textContent, sentence) && (!best || n.textContent.length < best.textContent.length)) {
				best = n;
			}
		});
		if (best) {
			return { block: data.select('core/block-editor').getBlock(best.getAttribute('data-block')), html: null };
		}
		return null;
	}

	/** Select the anchor words of the sentence inside an element of the editor canvas so Ctrl+K links it. */
	function selectText(elm, sentence, hint) {
		if (!elm || !hint) return false;
		var index = TM.textIndex(elm);
		var loc = TM.locate(index.text, sentence, hint);
		var range = loc.hint ? TM.range(index, loc.hint[0], loc.hint[1]) : null;
		if (!range) return false;
		var start = range.startContainer.parentElement;
		var editable = start && start.closest('[contenteditable="true"]');
		if (editable) editable.focus();
		var sel = elm.ownerDocument.getSelection();
		sel.removeAllRanges();
		sel.addRange(range);
		return true;
	}

	/** Position of the hint inside the block's text: inside the suggested sentence only. */
	function hintRange(text, sentence, hint) {
		return TM.locate(text, sentence, hint).hint;
	}

	function hasLinkIn(value, start, end) {
		for (var i = start; i < end; i++) {
			var f = value.formats[i];
			if (f && f.some(function (x) { return x && x.type === 'core/link'; })) return true;
		}
		return false;
	}

	// ------------------------------------------------------------------ saves

	// Links added with "add link" live only in the editor until the post is saved. Their suggestions are
	// hidden here meanwhile; after a successful save the list is reloaded and the server marks them done
	// (it looks for the link in the saved page). If the user undoes the link, the suggestion comes back.
	var pendingIds = {};
	var saveListeners = [];
	(function watchSaves() {
		var saving = false;
		data.subscribe(function () {
			var ed = data.select('core/editor');
			if (!ed || !ed.isSavingPost) return;
			var now = ed.isSavingPost() && !(ed.isAutosavingPost && ed.isAutosavingPost());
			if (now) { saving = true; return; }
			if (!saving || ed.isSavingPost()) return;
			saving = false;
			if (ed.didPostSaveRequestSucceed && ed.didPostSaveRequestSucceed()) {
				pendingIds = {};
				saveListeners.slice().forEach(function (fn) { fn(); });
			}
		});
	})();

	// ------------------------------------------------------------------ actions

	function showItem(item) {
		var found = findBlock(item.sentence);
		copy(item.targetUrl).catch(function () {});
		if (!found || !found.block) {
			notify('warning', T.notFound);
			return;
		}
		var id = found.block.clientId;
		data.dispatch('core/block-editor').selectBlock(id);
		setTimeout(function () {
			var e = blockEl(id);
			if (!e) return;
			e.scrollIntoView({ block: 'center', behavior: 'smooth' });
			var ok = item.hint && selectText(e, item.sentence, item.hint);
			notify('info', ok ? T.shown : T.shownNoHint);
		}, 120);
	}

	/** Adds the link inside the editor (not in the database): visible, undoable, saved with the post. */
	function applyItem(item) {
		if (!item.hint) { notify('warning', T.noHint); return false; }
		var found = findBlock(item.sentence);
		if (!found || !found.block) { notify('warning', T.notFound); return false; }
		if (!found.html) { notify('warning', T.cantApply); return false; }

		var value = RT.create({ html: found.html });
		var range = hintRange(value.text, item.sentence, item.hint);
		if (!range) { notify('warning', T.cantApply); return false; }
		if (hasLinkIn(value, range[0], range[1])) { notify('warning', T.alreadyLink); return false; }

		var linked = RT.applyFormat(value, { type: 'core/link', attributes: { url: item.targetUrl } }, range[0], range[1]);
		var html = RT.toHTMLString({ value: linked });
		var original = found.block.attributes.content;
		// WP 6.5+ stores rich text as RichTextData; keep the same type.
		var next = (original && typeof original !== 'string' && original.constructor && original.constructor.fromHTMLString)
			? original.constructor.fromHTMLString(html) : html;
		data.dispatch('core/block-editor').updateBlockAttributes(found.block.clientId, { content: next });
		data.dispatch('core/block-editor').selectBlock(found.block.clientId);
		setTimeout(function () {
			var e = blockEl(found.block.clientId);
			if (e) e.scrollIntoView({ block: 'center', behavior: 'smooth' });
		}, 120);
		notify('success', T.applied);
		return true;
	}

	// ------------------------------------------------------------------ components

	/** Sentence with the anchor highlighted; "change anchor" turns words into buttons (shared picker). */
	function Sentence(props) {
		var ref = useRef(null), picker = useRef(null);
		var item = props.item;
		useEffect(function () {
			if (!ref.current || !window.SibLinksAnchorPicker) return;
			picker.current = window.SibLinksAnchorPicker.create(ref.current, {
				sentence: item.sentence, hint: item.hint, i18n: T,
				onSave: function (anchor) {
					return ajax('siblinks_anchor', { id: item.id, anchor: anchor }).then(function (res) {
						if (!res.success) { notify('error', res.data.message); return false; }
						props.onAnchor(item, anchor);
						return true;
					});
				}
			});
			props.registerPicker(picker.current);
		}, [item.id, item.hint]);
		return el('div', { className: 'siblinks-ed-sentence', ref: ref });
	}

	function Item(props) {
		var item = props.item;
		var copiedState = useState(false);
		var pickerRef = useRef(null);
		return el('li', { className: 'siblinks-ed-item' + (item.stale ? ' is-stale' : '') },
			el(Sentence, { item: item, onAnchor: props.onAnchor, registerPicker: function (p) { pickerRef.current = p; } }),
			item.stale ? el('p', { className: 'siblinks-ed-note' }, T.stale) : null,
			el('div', { className: 'siblinks-ed-target' },
				el('span', { className: 'siblinks-ed-label' }, T.linkTo + ': '),
				el('a', { href: item.targetUrl, target: '_blank', rel: 'noopener noreferrer' }, item.targetTitle),
				item.reason ? null : el('span', { className: 'siblinks-ed-strength is-' + item.level }, item.levelLabel)
			),
			item.reason ? el('p', { className: 'siblinks-ed-reason is-' + item.level }, item.reason) : null,
			el('div', { className: 'siblinks-ed-actions' },
				el(C.Button, {
					variant: 'primary', isSmall: true, disabled: !item.hint || props.busy,
					title: item.hint ? '' : T.noHint,
					onClick: function () { if (applyItem(item)) props.onApplied(item); }
				}, T.addLink),
				el(C.Button, { variant: 'secondary', isSmall: true, onClick: function () { showItem(item); } }, T.show),
				el(C.Button, { variant: 'tertiary', isSmall: true, onClick: function () { if (pickerRef.current) pickerRef.current.edit(); } }, T.editAnchor)
			),
			el('div', { className: 'siblinks-ed-secondary' },
				el(C.Button, {
					variant: 'link', isSmall: true,
					onClick: function () {
						copy(item.targetUrl).then(function () {
							copiedState[1](true);
							setTimeout(function () { copiedState[1](false); }, 1500);
						}, function () { window.prompt(T.copy, item.targetUrl); });
					}
				}, copiedState[0] ? T.copied : T.copy),
				el(C.Button, { variant: 'link', isSmall: true, onClick: function () { props.onStatus(item, 'done'); } }, T.done),
				el(C.Button, { variant: 'link', isSmall: true, isDestructive: true, onClick: function () { props.onStatus(item, 'dismissed'); } }, T.dismiss),
				props.canBlock ? el(C.Button, {
					variant: 'link', isSmall: true, isDestructive: true,
					onClick: function () {
						if (window.confirm(T.blockAsk.replace('%s', item.targetTitle))) props.onBlock(item);
					}
				}, T.block) : null
			)
		);
	}

	function useSuggestions() {
		var s = useState(null), state = s[0], setState = s[1];
		var r = useState(''), run = r[0], setRun = r[1];
		var e = useState(''), error = e[0], setError = e[1];
		var t = useState(0), elapsed = t[0], setElapsed = t[1];
		var p = useState(0), setPendingRev = p[1];
		var timer = useRef(null), tick = useRef(null), started = useRef(0), alive = useRef(true), polling = useRef(false);

		function load() {
			var id = postId();
			if (!id) return Promise.resolve();
			return ajax('siblinks_list', { post_id: id }).then(function (res) {
				if (!alive.current) return res;
				if (res.success) {
					setState(res.data); setError('');
					// A check started elsewhere (or before the panel was closed) is still running: follow it.
					var job = res.data.job;
					if (job && (job.status === 'queued' || job.status === 'processing') && !polling.current) {
						started.current = 0;
						setRun(job.status);
						poll(0);
					}
				} else { setError(res.data.message); }
				return res;
			});
		}

		function stopRun(msg) {
			clearTimeout(timer.current); clearInterval(tick.current);
			polling.current = false;
			if (!alive.current) return;
			setRun(''); if (msg) setError(msg);
		}

		function poll(failures) {
			polling.current = true;
			clearTimeout(timer.current);
			timer.current = setTimeout(function () {
				ajax('siblinks_poll', { post_id: postId() }).then(function (res) {
					if (!alive.current) { polling.current = false; return; }
					if (!res.success) {
						if (res.network && failures < 8) return poll(failures + 1);
						return stopRun(res.data.message);
					}
					var st = res.data.status;
					if (st === 'done') { stopRun(''); load(); return; }
					if (st === 'failed') { stopRun(res.data.error); load(); return; }
					setRun(st);
					poll(res.data.warning ? failures + 1 : 0);
				});
			}, 3000);
		}

		function start() {
			setError(''); setRun('starting'); setElapsed(0);
			started.current = Date.now();
			clearInterval(tick.current);
			tick.current = setInterval(function () { setElapsed(Math.round((Date.now() - started.current) / 1000)); }, 1000);
			polling.current = true;
			ajax('siblinks_start', { post_id: postId() }).then(function (res) {
				if (!alive.current) { polling.current = false; return; }
				if (!res.success) return stopRun(res.data.message);
				if (res.data.status === 'done') { stopRun(''); load(); return; }
				setRun(res.data.status);
				poll(0);
			});
		}

		function setStatus(item, status) {
			ajax('siblinks_status', { id: item.id, status: status }).then(function (res) {
				if (!res.success) { notify('error', res.data.message); return; }
				if (alive.current) load();
			});
		}

		/** "Add link" worked: hide the suggestion until the post is saved (see watchSaves). */
		function applied(item) {
			pendingIds[item.id] = true;
			setPendingRev(function (n) { return n + 1; });
		}

		useEffect(function () {
			alive.current = true;
			var onSaved = function () { load(); };
			saveListeners.push(onSaved);
			load();
			return function () {
				alive.current = false;
				polling.current = false;
				clearTimeout(timer.current); clearInterval(tick.current);
				saveListeners = saveListeners.filter(function (fn) { return fn !== onSaved; });
			};
		}, []);

		function setAnchor(item, anchor) {
			setState(function (st) {
				if (!st) return st;
				return Object.assign({}, st, { items: st.items.map(function (x) { return x.id === item.id ? Object.assign({}, x, { hint: anchor }) : x; }) });
			});
			notify('success', T.anchorSaved);
		}

		function block(item) {
			ajax('siblinks_block_target', { target: item.targetId }).then(function (res) {
				if (!res.success) { notify('error', res.data.message); return; }
				if (alive.current) load();
			});
		}

		return { state: state, run: run, error: error, elapsed: elapsed, timed: !!started.current, start: start, setStatus: setStatus, applied: applied, load: load, setAnchor: setAnchor, block: block };
	}

	function Panel() {
		var sug = useSuggestions();
		var status = data.useSelect ? data.useSelect(function (select) {
			var ed = select('core/editor');
			return { dirty: ed.isEditedPostDirty(), isNew: ed.isEditedPostNew ? ed.isEditedPostNew() : false, saved: ed.getEditedPostAttribute('status') };
		}, []) : { dirty: false, isNew: false };

		if (status.isNew || status.saved === 'auto-draft') {
			return el(C.PanelBody, null, el('p', null, T.saveFirst));
		}
		var st = sug.state;
		var items = st ? st.items : [];
		var open = items.filter(function (i) { return i.status === 'new' && !pendingIds[i.id]; });
		var waiting = items.filter(function (i) { return i.status === 'new' && pendingIds[i.id]; }).length;
		var handled = items.length - open.length - waiting;
		var job = st && st.job;

		var statusLine = null;
		if (sug.run) {
			// The seconds counter stays outside the live region, so screen readers do not read it every second.
			statusLine = el('p', { className: 'siblinks-ed-progress' },
				el(C.Spinner, null),
				el('span', { role: 'status' }, (T[sug.run] || T.processing) + ' '),
				sug.timed ? el('span', { className: 'siblinks-ed-elapsed', 'aria-hidden': 'true' }, seconds(sug.elapsed)) : null);
		} else if (job && job.status === 'failed') {
			statusLine = el(C.Notice, { status: 'error', isDismissible: false }, T.failed + ' ' + job.error);
		} else if (job && job.status === 'done') {
			statusLine = el('p', { className: 'siblinks-ed-muted' }, T.lastCheck.replace('%s', job.when));
		}

		return el(Fragment, null,
			el(C.PanelBody, { className: 'siblinks-ed-head' },
				String(SIBLINKS_ED.canRun) === '1' ? el(C.Button, { variant: 'primary', onClick: sug.start, isBusy: !!sug.run, disabled: !!sug.run }, job ? T.recheck : T.check) : null,
				st && st.credits && String(SIBLINKS_ED.canRun) === '1' ? el('p', { className: 'siblinks-ed-muted siblinks-ed-credits' }, st.credits) : null,
				status.dirty ? el('p', { className: 'siblinks-ed-muted' }, T.savedOnly) : null,
				statusLine,
				sug.error ? el(C.Notice, { status: 'error', isDismissible: false }, sug.error) : null,
				!st ? el(C.Spinner, null) : null,
				st && !job && !open.length ? el('p', null, T.notChecked) : null,
				st && job && job.status === 'done' && !open.length
					? el('p', null, waiting ? T.noneOpen : (items.length ? T.allHandled : (st.emptyText || T.noneOpen))) : null
			),
			open.length ? el(C.PanelBody, { title: T.openCount + ' (' + open.length + ')', initialOpen: true },
				el('ul', { className: 'siblinks-ed-list' }, open.map(function (item) {
					return el(Item, { key: item.id, item: item, busy: !!sug.run, onStatus: sug.setStatus, onApplied: sug.applied,
						onAnchor: sug.setAnchor, onBlock: sug.block, canBlock: !!st.canBlock });
				}))
			) : null,
			st ? el(C.PanelBody, { initialOpen: true },
				handled ? el('p', { className: 'siblinks-ed-muted' }, T.handled + ': ' + handled) : null,
				el('a', { href: st.pageUrl, target: '_blank', rel: 'noopener noreferrer' }, T.allSugg),
				st.inboundUrl ? el('p', null, el('a', { href: st.inboundUrl, target: '_blank', rel: 'noopener noreferrer' }, T.inAction || T.inbound)) : null
			) : null
		);
	}

	function openSidebar() {
		var name = PLUGIN + '/' + SIDEBAR;
		var ep = data.dispatch('core/edit-post');
		if (ep && ep.closePublishSidebar) ep.closePublishSidebar();
		var iface = data.dispatch('core/interface');
		if (iface && iface.enableComplementaryArea) {
			iface.enableComplementaryArea('core', name);
			iface.enableComplementaryArea('core/edit-post', name);
		} else if (ep && ep.openGeneralSidebar) {
			ep.openGeneralSidebar(name);
		}
	}

	function PrePublish() {
		var s = useState(null), count = s[0], setCount = s[1];
		useEffect(function () {
			var id = postId();
			if (!id) return;
			ajax('siblinks_list', { post_id: id }).then(function (res) {
				if (res.success) setCount(res.data.items.filter(function (i) { return i.status === 'new' && !pendingIds[i.id]; }).length);
			});
		}, []);
		if (!count) return null;
		return el(slots.PluginPrePublishPanel, { title: T.title + ' (' + count + ')', initialOpen: true, className: 'siblinks-ed-prepublish' },
			el('p', null, T.prePublish),
			el(C.Button, { variant: 'secondary', onClick: openSidebar }, T.openPanel)
		);
	}

	/** Right after publishing: offer to look for existing pages that should link to the new one. */
	function PostPublish() {
		var s = useState(''), url = s[0], setUrl = s[1];
		// The panel is mounted with the editor: ask once the post is actually published.
		var published = data.useSelect ? data.useSelect(function (select) {
			return select('core/editor').isCurrentPostPublished();
		}, []) : false;
		useEffect(function () {
			var id = postId();
			if (!id || !published || url) return;
			ajax('siblinks_list', { post_id: id }).then(function (res) {
				if (res.success && res.data.inboundUrl) setUrl(res.data.inboundUrl);
			});
		}, [published]);
		if (!url) return null;
		return el(slots.PluginPostPublishPanel, { title: T.inbound, initialOpen: true, className: 'siblinks-ed-postpublish' },
			el('p', null, T.published),
			el(C.Button, { variant: 'secondary', href: url, target: '_blank' }, T.inAction || T.inbound)
		);
	}

	wp.plugins.registerPlugin(PLUGIN, {
		icon: ICON,
		render: function () {
			return el(Fragment, null,
				slots.PluginSidebarMoreMenuItem ? el(slots.PluginSidebarMoreMenuItem, { target: SIDEBAR, icon: ICON }, T.title) : null,
				el(slots.PluginSidebar, { name: SIDEBAR, title: T.title, icon: ICON }, el(Panel)),
				slots.PluginPrePublishPanel ? el(PrePublish) : null,
				slots.PluginPostPublishPanel ? el(PostPublish) : null
			);
		}
	});
})(window.wp);
