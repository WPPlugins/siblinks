/* SibLinks: link health screen (vanilla JS). Copy an address, start a full rescan. */
(function () {
	'use strict';
	if (!window.SibLinksHealth) return;
	var H = window.SibLinksHealth, T = H.i18n;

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
			document.body.removeChild(ta);
			if (ok) { resolve(); } else { reject(); }
		});
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.siblinks-copy');
		if (!btn) return;
		var label = btn.textContent;
		copyText(btn.getAttribute('data-copy') || '').then(function () {
			btn.textContent = T.copied;
			var live = document.getElementById('siblinks-health-live');
			if (live) { live.textContent = ''; live.textContent = T.copied; } // announced by screen readers
			setTimeout(function () { btn.textContent = label; }, 1500);
		}, function () {
			window.alert(T.copyFailed);
		});
	});

	// "Fix" one link, or "Fix all on this page" (0.19.0). The site works out the right addresses
	// again; the browser only says which links. Then the screen is loaded again with the result.
	document.addEventListener('click', function (e) {
		var one = e.target.closest('.siblinks-fix');
		var all = e.target.closest('.siblinks-fix-all');
		var btn = one || all;
		if (!btn) return;
		var group = btn.closest('.siblinks-group');
		if (!group) return;
		var ask = one ? T.fixOne : T.fixAll;
		if (group.getAttribute('data-revisions') !== '1') ask += '\n\n' + T.noRevs;
		if (!window.confirm(ask)) return;
		var label = btn.textContent;
		group.querySelectorAll('.siblinks-fix, .siblinks-fix-all').forEach(function (b) { b.disabled = true; });
		btn.textContent = T.fixing;
		var body = new FormData();
		body.append('action', 'siblinks_health_fix');
		body.append('nonce', H.nonce);
		body.append('post_id', group.getAttribute('data-post'));
		if (one) body.append('keys[]', one.getAttribute('data-key'));
		var live = document.getElementById('siblinks-health-live');
		function failed(text) {
			group.querySelectorAll('.siblinks-fix, .siblinks-fix-all').forEach(function (b) { b.disabled = false; });
			btn.textContent = label;
			if (live) { live.textContent = ''; live.textContent = text; }
			window.alert(text);
		}
		fetch(H.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) {
				return r.text().then(function (text) {
					var j = null;
					try { j = JSON.parse(text); } catch (err) { /* not JSON */ }
					if (!j || typeof j !== 'object' || !('success' in j)) {
						failed(r.status === 403 || text.trim() === '-1' ? T.expired : T.failed);
						return;
					}
					if (!j.success) { failed((j.data && j.data.message) || T.failed); return; }
					var u = new URL(window.location.href);
					u.searchParams.set('siblinks_fixed', String(j.data.fixed || 0));
					u.searchParams.set('siblinks_missed', String(j.data.missed || 0));
					window.location.href = u.toString();
				});
			}, function () { failed(T.failed); });
	});

	var rescan = document.getElementById('siblinks-health-rescan');
	var msg = document.getElementById('siblinks-health-msg');
	if (rescan) {
		rescan.addEventListener('click', function () {
			if (!window.confirm(T.confirm)) return;
			rescan.disabled = true;
			msg.hidden = false;
			msg.textContent = T.working;
			var body = new FormData();
			body.append('action', 'siblinks_health_rescan');
			body.append('nonce', H.nonce);
			fetch(H.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					msg.textContent = (j && j.data && j.data.message) || T.failed;
					if (!j || !j.success) rescan.disabled = false;
				}, function () {
					msg.textContent = T.failed;
					rescan.disabled = false;
				});
		});
	}
})();
