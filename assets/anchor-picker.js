/* SibLinks: anchor picker (vanilla JS, shared by the admin screen and the on-page layer).
 *
 * Shows a sentence with the anchor highlighted. In edit mode every word is a button:
 * the first click picks the first word, the second click the last word; the range becomes the anchor.
 * The anchor is always an exact substring of the sentence (edge punctuation trimmed).
 */
(function () {
	'use strict';
	var EDGE = /^[\s"'״׳“”‘’(\[{«,.;:!?…–—-]+|[\s"'״׳“”‘’)\]}»,.;:!?…–—-]+$/g;

	function words(sentence) {
		var out = [], re = /\S+/g, m;
		while ((m = re.exec(sentence))) out.push({ text: m[0], start: m.index, end: m.index + m[0].length });
		return out;
	}

	/** Substring of the sentence from word a to word b, with punctuation at both edges removed. */
	function rangeText(sentence, ws, a, b) {
		var lo = Math.min(a, b), hi = Math.max(a, b);
		var raw = sentence.slice(ws[lo].start, ws[hi].end);
		var trimmed = raw.replace(EDGE, '');
		if (!trimmed) return raw;
		var off = raw.indexOf(trimmed);
		return sentence.slice(ws[lo].start + off, ws[lo].start + off + trimmed.length);
	}

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text !== undefined) e.textContent = text;
		return e;
	}

	/**
	 * @param {Element} box   where the sentence is shown
	 * @param {Object}  opt   {sentence, hint, i18n:{pickHelp, save, cancel, pickFirst}, onSave(anchor)->Promise<boolean>, onChange(anchor)}
	 */
	function Picker(box, opt) {
		this.box = box;
		this.opt = opt;
		this.hint = opt.hint || '';
		this.editing = false;
		this.render();
	}

	Picker.prototype.render = function () {
		var s = this.opt.sentence, h = this.hint, box = this.box;
		box.textContent = '';
		box.classList.remove('siblinks-ap-editing');
		var i = h ? s.indexOf(h) : -1;
		if (i === -1) { box.textContent = s; return; }
		box.appendChild(document.createTextNode(s.slice(0, i)));
		box.appendChild(el('mark', '', h));
		box.appendChild(document.createTextNode(s.slice(i + h.length)));
	};

	Picker.prototype.edit = function () {
		if (this.editing) return;
		this.editing = true;
		var self = this, s = this.opt.sentence, T = this.opt.i18n, ws = words(s);
		var first = null, a = -1, b = -1;
		var cur = this.hint ? s.indexOf(this.hint) : -1;
		if (cur !== -1) {
			ws.forEach(function (w, k) {
				if (w.end > cur && w.start < cur + self.hint.length) { if (a === -1) a = k; b = k; }
			});
		}
		var box = this.box;
		box.textContent = '';
		box.classList.add('siblinks-ap-editing');
		var line = el('div', 'siblinks-ap-words');
		var btns = ws.map(function (w, k) {
			var bt = el('button', 'siblinks-ap-w', w.text);
			bt.type = 'button';
			bt.addEventListener('click', function () {
				if (first === null) { first = k; a = k; b = k; help.textContent = T.pickLast; }
				else { a = Math.min(first, k); b = Math.max(first, k); first = null; help.textContent = T.pickHelp; }
				paint();
			});
			line.appendChild(bt);
			line.appendChild(document.createTextNode(' '));
			return bt;
		});
		var help = el('p', 'siblinks-ap-help', T.pickHelp);
		var preview = el('p', 'siblinks-ap-preview');
		var save = el('button', 'button button-primary button-small siblinks-ap-save', T.save);
		var cancel = el('button', 'button-link siblinks-ap-cancel', T.cancel);
		save.type = cancel.type = 'button';
		var bar = el('div', 'siblinks-ap-bar');
		bar.appendChild(save); bar.appendChild(cancel);
		box.appendChild(help); box.appendChild(line); box.appendChild(preview); box.appendChild(bar);

		function paint() {
			btns.forEach(function (bt, k) {
				var on = a !== -1 && k >= a && k <= b;
				bt.classList.toggle('is-on', on);
				bt.setAttribute('aria-pressed', on ? 'true' : 'false');
			});
			var txt = a === -1 ? '' : rangeText(s, ws, a, b);
			preview.textContent = txt ? T.anchorIs + ' ' + txt : '';
			save.disabled = !txt;
		}
		paint();
		(btns[a !== -1 ? a : 0] || save).focus();

		cancel.addEventListener('click', function () { self.editing = false; self.render(); });
		save.addEventListener('click', function () {
			var txt = rangeText(s, ws, a, b);
			save.disabled = true;
			Promise.resolve(self.opt.onSave(txt)).then(function (ok) {
				if (!ok) { save.disabled = false; return; }
				self.hint = txt;
				self.editing = false;
				self.render();
				if (self.opt.onChange) self.opt.onChange(txt);
			});
		});
	};

	window.SibLinksAnchorPicker = { create: function (box, opt) { return new Picker(box, opt); }, words: words, rangeText: rangeText };
})();
