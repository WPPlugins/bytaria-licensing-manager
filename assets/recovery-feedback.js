/* Keep the administrator on the page during a bounded full-backup download. */
(function () {
	'use strict';

	var form = document.querySelector('.blmf-fusion .blmf-form--full_backup');
	var feedback = document.getElementById('blmf-backup-feedback');
	if (!form || !feedback || !window.fetch || !window.FormData || !window.URL || !window.URL.createObjectURL) {
		return;
	}

	function show(state) {
		feedback.querySelectorAll('[data-blmf-feedback]').forEach(function (item) {
			item.hidden = item.getAttribute('data-blmf-feedback') !== state;
		});
	}

	function setBusy(busy) {
		form.setAttribute('aria-busy', busy ? 'true' : 'false');
		form.querySelectorAll('button[type="submit"]').forEach(function (button) {
			button.disabled = busy;
		});
	}

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		if (form.getAttribute('aria-busy') === 'true') {
			return;
		}
		var body = new FormData(form);
		setBusy(true);
		show('working');

		// The hidden input named action shadows form.action; use the attribute instead.
		window.fetch(form.getAttribute('action'), {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			body: body
		}).then(function (response) {
			if (response.redirected) {
				var destination = new URL(response.url, window.location.href);
				if (destination.origin === window.location.origin && destination.pathname === window.location.pathname && destination.searchParams.get('page') === 'blmf') {
					// Preserve the server's existing translated administrative error notice.
					window.location.assign(destination.href);
					return null;
				}
				throw new Error('Unexpected redirect.');
			}
			var disposition = response.headers.get('Content-Disposition') || '';
			var match = /^attachment;\s*filename="(BLM-(\d{4}-\d{2}-\d{2})-(\d{2})(\d{2})(\d{2})Z\.blmf)"$/i.exec(disposition);
			if (response.status !== 200 || !match || (response.headers.get('Content-Type') || '').toLowerCase().split(';')[0].trim() !== 'application/octet-stream') {
				throw new Error('Unexpected backup response.');
			}
			return response.blob().then(function (blob) {
				if (!blob.size || blob.size > 33554432) {
					throw new Error('Invalid backup size.');
				}
				var url = URL.createObjectURL(blob);
				var link = document.createElement('a');
				try {
					link.href = url;
					link.download = match[1];
					link.hidden = true;
					document.body.appendChild(link);
					link.click();
				} finally {
					link.remove();
					window.setTimeout(function () {
						URL.revokeObjectURL(url);
					}, 10000);
				}
				var last = document.getElementById('blmf-backup-last-value');
				if (last) {
					last.textContent = match[2] + ' ' + match[3] + ':' + match[4] + ':' + match[5] + ' UTC';
				}
				var reminder = document.getElementById('blmf-backup-reminder');
				if (reminder) {
					reminder.hidden = true;
				}
				show('success');
				return null;
			});
		}).catch(function () {
			show('error');
		}).then(function () {
			setBusy(false);
		});
	});
})();
