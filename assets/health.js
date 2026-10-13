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
