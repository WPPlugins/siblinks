/* SibLinks: text matching shared by the editor panels and the on-page layer (vanilla JS).
 * Also the shared code that puts a link on the suggested words (Elementor widgets, the classic editor).
 *
 * Suggestions come from the rendered page (after wptexturize), while editors hold the raw text, so
 * "צה"ל" may arrive as "צה”ל", "--" as "—", "..." as "…", and spaces may differ (&nbsp;, spaces the
 * server added between inline tags). Matching therefore runs on a normalized copy of the text that
 * keeps a map back to offsets in the original text:
 *   - all whitespace (including &nbsp; and line breaks) and invisible marks are dropped;
 *   - typographic quotes, primes and Hebrew geresh/gershayim become ' or ";
 *   - any run of dashes becomes a single "-"; "…" becomes "...".
 */
(function () {
	'use strict';

	var SKIP = /[\s\u00a0\u00ad\u200b-\u200f\u2028\u2029\u202a-\u202e\u2066-\u2069\ufeff\ufffc]/;
	var DQ = /["\u201c\u201d\u201e\u201f\u2033\u05f4\u00ab\u00bb]/;
	var SQ = /['\u2018\u2019\u201a\u201b\u2032\u05f3`\u00b4]/;
	var DASH = /[-\u2010-\u2015\u2212\u05be]/;

	/** @return {{s:string, map:number[]}} normalized text and, per normalized char, its index in `text`. */
	function normalize(text) {
		text = String(text || '');
		var s = '', map = [];
		for (var i = 0; i < text.length; i++) {
			var c = text.charAt(i);
			if (SKIP.test(c)) continue;
			if (DQ.test(c)) c = '"';
			else if (SQ.test(c)) c = "'";
			else if (DASH.test(c)) {
				if (s.charAt(s.length - 1) === '-') continue; // "--" and "—" are the same dash
				c = '-';
			} else if (c === '\u2026') {
				s += '...'; map.push(i, i, i);
				continue;
			} else if (c === '\u00d7') {
				c = 'x'; // wptexturize: 3x4 -> 3×4
			}
			s += c;
			map.push(i);
		}
		return { s: s, map: map };
	}

	var SKIP_G = new RegExp(SKIP.source, 'g'), DQ_G = new RegExp(DQ.source, 'g'), SQ_G = new RegExp(SQ.source, 'g');
	var DASH_RUN = new RegExp(DASH.source + '+', 'g');

	/** Same as normalize(text).s, without the offset map (fast: used on every block of a long page). */
	function key(text) {
		return String(text || '').replace(SKIP_G, '').replace(DQ_G, '"').replace(SQ_G, "'")
			.replace(DASH_RUN, '-').replace(/\u2026/g, '...').replace(/\u00d7/g, 'x');
	}

	/** Every [start, end) in `text` (original offsets) where `needle` occurs, ignoring the differences above. */
	function findAll(text, needle, n) {
		n = n || normalize(text);
		var k = key(needle), out = [], from = 0, p;
		if (!k) return out;
		while ((p = n.s.indexOf(k, from)) !== -1) {
			out.push([n.map[p], n.map[p + k.length - 1] + 1]);
			from = p + 1;
		}
		return out;
	}

	function contains(text, needle) {
		var k = key(needle);
		return !!k && key(text).indexOf(k) !== -1;
	}

	/**
	 * Find the sentence in `text`, then the anchor only inside that sentence.
	 * @return {{sentence:number[]|null, hint:number[]|null}} original offsets, [start, end)
	 */
	function locate(text, sentence, hint) {
		var n = normalize(text);
		var spans = findAll(text, sentence, n);
		if (!spans.length) return { sentence: null, hint: null };
		if (!hint) return { sentence: spans[0], hint: null };
		for (var i = 0; i < spans.length; i++) {
			var inner = findAll(text.slice(spans[i][0], spans[i][1]), hint);
			if (inner.length) {
				return { sentence: spans[i], hint: [spans[i][0] + inner[0][0], spans[i][0] + inner[0][1]] };
			}
		}
		return { sentence: spans[0], hint: null };
	}

	/**
	 * Text of a DOM subtree with the text node behind each offset.
	 * @return {{text:string, nodes:Array<{node:Text, start:number}>}}
	 */
	function textIndex(root) {
		var doc = root.ownerDocument || root;
		var walker = doc.createTreeWalker(root, 4 /* NodeFilter.SHOW_TEXT */, {
			acceptNode: function (t) {
				var p = t.parentNode;
				return p && p.closest && p.closest('script,style,noscript,template,textarea') ? 2 /* REJECT */ : 1 /* ACCEPT */;
			}
		});
		var nodes = [], text = '', node;
		while ((node = walker.nextNode())) {
			nodes.push({ node: node, start: text.length });
			text += node.nodeValue;
		}
		return { text: text, nodes: nodes };
	}

	/** Text node + offset for an offset in textIndex().text (isEnd: prefer the end of the previous node). */
	function point(index, offset, isEnd) {
		var nodes = index.nodes;
		for (var k = 0; k < nodes.length; k++) {
			var n = nodes[k], len = n.node.nodeValue.length;
			if (offset < n.start + len || (isEnd && offset === n.start + len)) return { node: n.node, offset: offset - n.start };
		}
		return null;
	}

	/** A DOM Range over [start, end) of textIndex().text, or null. */
	function range(index, start, end) {
		var a = point(index, start, false), b = point(index, end, true);
		if (!a || !b) return null;
		var r = (a.node.ownerDocument).createRange();
		r.setStart(a.node, a.offset);
		r.setEnd(b.node, b.offset);
		return r;
	}

	/** The pieces of each text node covered by [start, end), as {node, from, to}. */
	function segments(index, start, end) {
		var out = [];
		index.nodes.forEach(function (n) {
			var len = n.node.nodeValue.length, a = Math.max(start, n.start), b = Math.min(end, n.start + len);
			if (b > a) out.push({ node: n.node, from: a - n.start, to: b - n.start });
		});
		return out;
	}

	// ------------------------------------------------------------------ putting a link on a range

	var BLOCK = 'p,li,td,th,dd,dt,div,blockquote,figcaption,h1,h2,h3,h4,h5,h6,section,article,pre,table,ul,ol';
	// Editor-only nodes: TinyMCE placeholders, shortcode previews (wpview) and non-editable parts.
	var LOCKED = '[contenteditable="false"],[data-mce-bogus],[data-wpview-text],[data-wpview-type]';

	/** Tag name -> count, to check that a change removed no element. */
	function tagCounts(root) {
		var out = {};
		root.querySelectorAll('*').forEach(function (e) { out[e.tagName] = (out[e.tagName] || 0) + 1; });
		return out;
	}

	/** True when `after` lost an element that `before` had. */
	function lostTags(before, after) {
		return Object.keys(before).some(function (t) { return (after[t] || 0) < before[t]; });
	}

	/** Why a link cannot be put on this range ('alreadyLink' / 'cantApply'), or '' when it can. */
	function rangeProblem(r) {
		var sc = r.startContainer.parentNode, ec = r.endContainer.parentNode;
		if (!sc || !ec || !sc.closest || !ec.closest) return 'cantApply';
		if (sc.closest('a') || ec.closest('a')) return 'alreadyLink';
		var probe = r.cloneContents();
		if (probe.querySelector('a')) return 'alreadyLink';
		// Never let the link span two paragraphs, list items or a line break.
		if (sc.closest(BLOCK) !== ec.closest(BLOCK) || probe.querySelector(BLOCK + ',br')) return 'cantApply';
		if (sc.closest(LOCKED) || ec.closest(LOCKED) || probe.querySelector(LOCKED)) return 'cantApply';
		return '';
	}

	/**
	 * Put the range's contents inside a new link. Check rangeProblem() first.
	 * @param {Range} r
	 * @param {string} url
	 * @param {function():Element} [makeLink] creates the <a> (an editor may want its own); default: plain <a href>.
	 * @return {Element} the link
	 */
	function wrapRange(r, url, makeLink) {
		var doc = r.startContainer.ownerDocument;
		var a = makeLink ? makeLink() : doc.createElement('a');
		if (!a.getAttribute('href')) a.setAttribute('href', url);
		a.appendChild(r.extractContents());
		r.insertNode(a);
		// extractContents can leave empty copies of the formatting tags around the link.
		[a.previousSibling, a.nextSibling].forEach(function (sib) {
			if (sib && sib.nodeType === 1 && !sib.textContent && !sib.querySelector('img,br,hr,iframe,video,audio,svg,input')) sib.remove();
		});
		return a;
	}

	function commentCount(root) {
		var walker = root.ownerDocument.createTreeWalker(root, 128 /* NodeFilter.SHOW_COMMENT */), n = 0;
		while (walker.nextNode()) n++;
		return n;
	}

	function shortcodes(html) { return String(html).match(/\[[^\[\]]*\]/g) || []; }

	/**
	 * Put <a href=url> around the anchor words, inside the paragraph that holds the sentence.
	 * Pure: HTML in, HTML out (or an error code). Used for HTML stored as a string (Elementor widgets).
	 * @return {{html:string}|{error:string}}
	 */
	function linkInHtml(html, sentence, hint, url) {
		if (!hint) return { error: 'noHint' };
		var doc = new DOMParser().parseFromString(String(html), 'text/html');
		var box = doc.body;
		// Anything the parser moved out of <body> (a leading <style>, <meta>…) would be lost on save.
		if (doc.head.childNodes.length) return { error: 'cantApply' };
		// The same for a comment before or after the content (e.g. "<!-- wp:paragraph -->"):
		// the parser puts it outside <body>.
		if (doc.childNodes.length !== 1 || doc.documentElement.childNodes.length !== 2) return { error: 'cantApply' };
		if (commentCount(box) !== (String(html).match(/<!--/g) || []).length) return { error: 'cantApply' };
		var beforeText = box.textContent, beforeTags = tagCounts(box);

		var index = textIndex(box);
		var loc = locate(index.text, sentence, hint);
		if (!loc.sentence) return { error: 'notFound' };
		if (!loc.hint) return { error: 'cantApply' };
		var r = range(index, loc.hint[0], loc.hint[1]);
		if (!r) return { error: 'cantApply' };
		var problem = rangeProblem(r);
		if (problem) return { error: problem };
		wrapRange(r, url);

		// Safety: the visible text must be unchanged and no element may have disappeared.
		if (box.textContent !== beforeText || lostTags(beforeTags, tagCounts(box))) return { error: 'cantApply' };
		var out = box.innerHTML;
		// Shortcodes must come through byte for byte (the parser re-encodes "&", ">" and quotes).
		if (String(html).indexOf('[') !== -1 && shortcodes(out).join('\n') !== shortcodes(html).join('\n')) return { error: 'cantApply' };
		return { html: out };
	}

	// ------------------------------------------------------------------ raw HTML source (classic editor, "Text" tab)

	function escAttr(s) {
		return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
	}

	/** Count of `re` matches in `s`. */
	function count(s, re) { return (s.match(re) || []).length; }

	/** True when the end of `before` is inside a tag (quoted attribute values may contain ">"). */
	function insideTag(before) {
		var inTag = false, quote = '';
		for (var i = 0; i < before.length; i++) {
			var c = before.charAt(i);
			if (quote) { if (c === quote) quote = ''; }
			else if (inTag) {
				if (c === '"' || c === "'") quote = c;
				else if (c === '>') inTag = false;
			} else if (c === '<' && /[a-z!\/?]/i.test(before.charAt(i + 1))) {
				inTag = true;
			}
		}
		return inTag;
	}

	/**
	 * Where a sentence (and its anchor) sits in raw HTML source, as typed by the user.
	 * Works only where the words appear as plain text in the source (no tag or entity in between);
	 * otherwise sentence/hint are null and the caller falls back to the visual editor or a manual link.
	 * @return {{sentence:number[]|null, hint:number[]|null, problem:string}}
	 */
	function locateInSource(src, sentence, hint) {
		src = String(src || '');
		var loc = locate(src, sentence, hint);
		if (!loc.sentence) return { sentence: null, hint: null, problem: 'notFound' };
		var span = loc.hint || loc.sentence, s = span[0], e = span[1];
		var inside = src.slice(s, e), before = src.slice(0, s);
		var problem = '';
		if (/[<>\[\]]/.test(inside)) problem = 'cantApply'; // a tag or a shortcode inside the words
		else if (/[\r\n]/.test(inside)) problem = 'cantApply'; // a line break: two paragraphs, or a <br> after wpautop
		else if (insideTag(before)) problem = 'cantApply'; // inside a tag (an attribute value)
		else if (before.lastIndexOf('[') > before.lastIndexOf(']')) problem = 'cantApply'; // inside a shortcode
		else if (before.lastIndexOf('<!--') > before.lastIndexOf('-->')) problem = 'cantApply'; // inside a comment
		else if (count(before, /<(script|style|textarea)[\s>]/gi) > count(before, /<\/(script|style|textarea)>/gi)) problem = 'cantApply';
		else if (count(before, /<a[\s>]/gi) > count(before, /<\/a>/gi)) problem = 'alreadyLink';
		return { sentence: loc.sentence, hint: loc.hint, problem: problem };
	}

	/**
	 * The edit that links the anchor in raw HTML source: replace [start, end) with `text`.
	 * @return {{start:number, end:number, text:string}|{error:string}}
	 */
	function linkInSource(src, sentence, hint, url) {
		if (!hint) return { error: 'noHint' };
		var loc = locateInSource(src, sentence, hint);
		if (!loc.sentence) return { error: 'notFound' };
		if (!loc.hint) return { error: 'cantApply' };
		if (loc.problem) return { error: loc.problem };
		var words = String(src).slice(loc.hint[0], loc.hint[1]);
		return { start: loc.hint[0], end: loc.hint[1], text: '<a href="' + escAttr(url) + '">' + words + '</a>' };
	}

	window.SibLinksTextMatch = {
		normalize: normalize, key: key, findAll: findAll, contains: contains, locate: locate,
		textIndex: textIndex, range: range, segments: segments,
		tagCounts: tagCounts, lostTags: lostTags, rangeProblem: rangeProblem, wrapRange: wrapRange,
		linkInHtml: linkInHtml, locateInSource: locateInSource, linkInSource: linkInSource, escAttr: escAttr
	};
})();
