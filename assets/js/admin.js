/* VinayPN Migration admin. No dependencies. */
(function () {
	'use strict';
	var C = window.VPNM || {};
	var T = C.i18n || {};
	var app = document.getElementById('vpnm-app');
	if (!app) { return; }

	/* ---------- helpers ---------- */
	function $(sel, root) { return (root || app).querySelector(sel); }
	function $$(sel, root) { return Array.prototype.slice.call((root || app).querySelectorAll(sel)); }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function fmt(s) { var a = Array.prototype.slice.call(arguments, 1); var i = 0; return String(s).replace(/%(\d\$)?s/g, function (m, n) { return a[n ? parseInt(n, 10) - 1 : i++]; }); }
	function bytes(n) { n = +n || 0; var u = ['B', 'KB', 'MB', 'GB', 'TB']; var i = 0; while (n >= 1024 && i < 4) { n /= 1024; i++; } return (i ? n.toFixed(1) : n) + ' ' + u[i]; }
	function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
	function toast(msg) { var t = $('#vpnm-toast'); t.textContent = msg; t.hidden = false; clearTimeout(toast.t); toast.t = setTimeout(function () { t.hidden = true; }, 2600); }

	function api(action, data, file) {
		var fd = new FormData();
		fd.append('action', 'vpnm_' + action);
		fd.append('nonce', C.nonce);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		if (file) { fd.append('chunk', file, 'chunk'); }
		return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
			return r.text().then(function (txt) {
				var j;
				try { j = JSON.parse(txt); } catch (e) {
					var err = new Error('HTTP ' + r.status); err.retry = true; err.raw = txt.slice(0, 300); throw err;
				}
				if (!j.success) { var e2 = new Error((j.data && j.data.message) || T.failed); e2.retry = r.status >= 500; throw e2; }
				return j.data;
			});
		}, function () { var e = new Error('network'); e.retry = true; throw e; });
	}

	/* Retry anything that failed because of the network or a server hiccup. */
	function persist(fn) {
		var tries = 0;
		function go() {
			return fn().catch(function (e) {
				if (!e.retry || tries >= 40) { throw e; }
				tries++;
				setKeep(T.retrying);
				return sleep(Math.min(30000, 1500 * tries)).then(go);
			});
		}
		return go();
	}

	/* ---------- navigation ---------- */
	function show(view) {
		$$('.vpnm-nav button').forEach(function (b) { b.classList.toggle('is-active', b.dataset.view === view); });
		$$('.vpnm-view').forEach(function (v) { v.classList.toggle('is-active', v.dataset.view === view); });
		if (view === 'backups' || view === 'bring') { loadBackups(); }
	}
	$$('.vpnm-nav button').forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.view); }); });
	$$('[data-go]').forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.go); }); });

	/* ---------- modal / progress ---------- */
	var modal = $('#vpnm-modal');
	function openModal(title) {
		modal.hidden = false;
		$('#vpnm-ring').className = 'vpnm-ring';
		setProgress(0);
		$('#vpnm-m-title').textContent = title || T.working;
		$('#vpnm-m-msg').textContent = '';
		$('#vpnm-m-eta').textContent = '';
		$('#vpnm-m-body').innerHTML = '';
		$('#vpnm-m-actions').innerHTML = '';
		$('#vpnm-m-logwrap').hidden = true;
		setKeep(T.keepOpen);
	}
	function closeModal() { modal.hidden = true; }
	function setKeep(t) { $('#vpnm-m-keep').textContent = t || ''; }
	function setProgress(p) {
		p = Math.max(0, Math.min(100, +p || 0));
		$('#vpnm-ring').style.setProperty('--p', p);
		$('#vpnm-pct').textContent = Math.floor(p) + '%';
	}
	function actions(list) {
		var box = $('#vpnm-m-actions'); box.innerHTML = '';
		list.forEach(function (a) {
			var el = document.createElement(a.href ? 'a' : 'button');
			el.className = 'vpnm-btn ' + (a.cls || 'vpnm-btn-ghost');
			el.textContent = a.label;
			if (a.href) { el.href = a.href; if (a.download) { el.setAttribute('download', ''); } }
			if (a.click) { el.addEventListener('click', a.click); }
			box.appendChild(el);
		});
	}
	function showLog(lines) {
		if (!lines || !lines.length) { return; }
		$('#vpnm-m-logwrap').hidden = false;
		$('#vpnm-m-log').textContent = lines.join('\n');
	}

	/* Run a job to the end, one short request at a time. */
	var current = null;
	/* Remember the running task, so a reload or a new tab picks it up again. */
	var jobKey = 'vpnm_job:' + (window.VPNM && VPNM.home ? VPNM.home : '');
	function remember(id, title) { try { localStorage.setItem(jobKey, JSON.stringify({ id: id, title: title })); } catch (e) {} }
	function forget() { try { localStorage.removeItem(jobKey); } catch (e) {} }
	function runJob(first, title, onDone) {
		openModal(title);
		var st = first, t0 = Date.now(), p0 = st.progress || 0, stop = false, over = false;
		current = st.id;
		remember(st.id, title);
		actions([{ label: wpCancel(), click: function () {
			if (!window.confirm(T.cancelAsk + '\n\n' + safety(st.type))) { return; }
			stop = true; forget();
			actions([]); setKeep('');
			$('#vpnm-m-title').textContent = T.stopping;
			$('#vpnm-m-eta').textContent = '';
			askStop(0).then(ended, function () { ended(null); });
		} }]);
		/* Ask until the server says the task is no longer running. */
		function askStop(n) {
			return api('cancel', { job: st.id }).then(function (s) {
				return s && s.status === 'running' && n < 5 ? sleep(1000).then(function () { return askStop(n + 1); }) : s;
			});
		}
		/* Report what really happened: a task that was already in its last moment may have finished. */
		function ended(s) {
			if (over) { return; }
			over = true;
			if (s && s.status === 'done') { st = s; toast(T.tooLate); return finish(); }
			if (s && s.status === 'cancelled') { closeModal(); return toast(T.stopped); }
			fail(s && s.status === 'error' ? s.error : T.stopUnknown, s ? s.log : [], st.type);
		}
		function render(s) {
			setProgress(s.progress);
			if (s.message) { $('#vpnm-m-msg').textContent = s.message; }
			var p = s.progress || 0, el = (Date.now() - t0) / 1000;
			if (p > p0 + 2 && el > 8) {
				var left = el / (p - p0) * (100 - p);
				$('#vpnm-m-eta').textContent = fmt(T.eta, left < 90 ? Math.ceil(left) + ' s' : Math.ceil(left / 60) + ' min');
			}
		}
		function loop() {
			if (stop) { if (st.status !== 'running') { ended(st); } return; }
			render(st);
			if (st.status !== 'running') { forget(); }
			if (st.status === 'done') { return finish(); }
			if (st.status === 'error') { return fail(st.error, st.log, st.type); }
			if (st.status === 'cancelled') { return closeModal(); }
			return persist(function () { return api('step', { job: st.id }); }).then(function (s) {
				setKeep(T.keepOpen);
				st = s;
				return s.busy ? sleep(2000).then(loop) : loop();
			}, function (e) { if (stop) { return; } forget(); fail(e.message, st.log, st.type); });
		}
		function finish() {
			$('#vpnm-ring').classList.add('is-done');
			setProgress(100);
			$('#vpnm-m-eta').textContent = '';
			setKeep('');
			showLog(st.log);
			onDone(st);
		}
		loop();
	}
	function wpCancel() { return 'Cancel'; }

	/* What a stopped or failed task may have changed, by kind of task. */
	function safety(type) { return type === 'import' ? T.safeImport : (type === 'push' ? T.safePush : T.safeNone); }

	function fail(msg, log, type) {
		$('#vpnm-ring').classList.add('is-error');
		$('#vpnm-m-title').textContent = T.failed;
		$('#vpnm-m-msg').textContent = msg || '';
		$('#vpnm-m-eta').textContent = '';
		setKeep('');
		showLog(log);
		$('#vpnm-m-body').innerHTML = '<p class="vpnm-note">' + esc(safety(type) + ' ' + T.tryAgain) + '</p>';
		actions([{ label: 'Close', cls: 'vpnm-btn-primary', click: closeModal }]);
	}

	function start(data, title, onDone) {
		openModal(title);
		persist(function () { return api('start', data); }).then(function (s) { runJob(s, title, onDone); }, function (e) { fail(e.message); });
	}

	/* ---------- MOVE ---------- */
	var moveMode = 'push';
	$$('input[name="vpnm-move"]').forEach(function (r) {
		r.addEventListener('change', function () {
			moveMode = r.value;
			$('[data-move="push"]').hidden = moveMode !== 'push';
			$('[data-action="move"]').textContent = moveMode === 'push' ? 'Start moving' : 'Create my file';
		});
	});
	function exportOpts() {
		var o = {};
		$$('[data-opt]').forEach(function (c) { o[c.dataset.opt] = c.checked ? 1 : 0; });
		o.exclude = $('#vpnm-exclude').value;
		return o;
	}
	var keyInfo = null;
	function checkKey() {
		var k = $('#vpnm-key-in').value.trim(), box = $('#vpnm-key-result');
		keyInfo = null;
		if (!k) { box.hidden = true; return Promise.resolve(null); }
		box.hidden = false; box.innerHTML = '<p class="vpnm-note">Checking the key…</p>';
		return api('check_key', { key: k }).then(function (h) {
			keyInfo = h;
			box.innerHTML = '<p class="vpnm-note vpnm-note-ok">✓ Connected to <b>' + esc(h.name || '') + '</b> — ' + esc(h.site) + ' (WordPress ' + esc(h.wordpress) + ', PHP ' + esc(h.php) + ', ' + (h.free ? esc(bytes(h.free)) + ' free' : 'disk space unknown') + ')</p>';
			return h;
		}, function (e) {
			box.innerHTML = '<p class="vpnm-note vpnm-note-bad">' + esc(e.message) + '</p>';
			return null;
		});
	}
	$('#vpnm-key-in').addEventListener('change', checkKey);
	$('#vpnm-key-in').addEventListener('paste', function () { setTimeout(checkKey, 50); });

	$('[data-action="move"]').addEventListener('click', function () {
		var o = exportOpts();
		if (moveMode === 'file') {
			o.type = 'export';
			return start(o, 'Creating your file', exportDone);
		}
		(keyInfo ? Promise.resolve(keyInfo) : checkKey()).then(function (h) {
			if (!h) { $('#vpnm-key-in').focus(); return; }
			if (!window.confirm('This will REPLACE the site at ' + h.site + ' with this site. Continue?')) { return; }
			o.type = 'push';
			o.key = $('#vpnm-key-in').value.trim();
			o.safety = $('#vpnm-push-safety').checked ? 1 : 0;
			start(o, 'Moving to ' + h.site, pushDone);
		});
	});

	function pushDone(s) {
		$('#vpnm-m-title').textContent = 'Your site has moved!';
		$('#vpnm-m-msg').textContent = 'It is now live at ' + s.result.site + '. Log in there with the same username and password you use here.';
		actions([
			{ label: 'Open the new site', cls: 'vpnm-btn-primary', href: s.result.site },
			{ label: 'Close', click: closeModal }
		]);
	}

	function exportDone(s) {
		$('#vpnm-m-title').textContent = 'Your file is ready';
		$('#vpnm-m-msg').textContent = s.result.file + ' · ' + bytes(s.result.size);
		$('#vpnm-m-body').innerHTML = '<p class="vpnm-note">Next: on the new site, install VinayPN Migration → Bring a site here → Upload a file.</p>';
		actions([
			{ label: 'Download', cls: 'vpnm-btn-primary', href: s.result.download, download: true },
			{ label: 'Close', click: function () { closeModal(); loadBackups(); } }
		]);
	}

	function backupDone(s) {
		exportDone(s);
		$('#vpnm-m-title').textContent = 'Backup saved';
		$('#vpnm-m-body').innerHTML = '<p class="vpnm-note">It is listed under Backups. Restore it there any time, or download a copy to keep it safe off this server.</p>';
	}

	/* ---------- BRING ---------- */
	$$('.vpnm-tabs button').forEach(function (b) {
		b.addEventListener('click', function () {
			$$('.vpnm-tabs button').forEach(function (x) { x.classList.toggle('is-active', x === b); });
			$$('.vpnm-panel[data-src]').forEach(function (p) { p.classList.toggle('is-active', p.dataset.src === b.dataset.src); });
		});
	});

	function getKey(regen) {
		return api('key', { regenerate: regen ? 1 : 0 }).then(function (k) {
			$('#vpnm-key').textContent = k.key;
			$('[data-action="copy-key"]').hidden = false;
			$('[data-action="show-key"]').hidden = true;
			$('#vpnm-key-exp').textContent = 'Valid until ' + new Date(k.expires * 1000).toLocaleString() + '. Leave this page open or closed — the transfer runs either way.';
		}, function (e) { toast(e.message); });
	}
	$('[data-action="show-key"]').addEventListener('click', function () { getKey(false); });
	$('[data-action="new-key"]').addEventListener('click', function () { getKey(true).then(function () { toast('New key created'); }); });
	$('[data-action="revoke-key"]').addEventListener('click', function () {
		api('revoke', {}).then(function () {
			$('#vpnm-key').textContent = 'Receiving is off.'; $('[data-action="copy-key"]').hidden = true; $('[data-action="show-key"]').hidden = false; $('#vpnm-key-exp').textContent = '';
		});
	});
	$('[data-action="copy-key"]').addEventListener('click', function () {
		var txt = $('#vpnm-key').textContent;
		(navigator.clipboard ? navigator.clipboard.writeText(txt) : Promise.reject()).then(function () { toast(T.copied); }, function () {
			var r = document.createRange(); r.selectNodeContents($('#vpnm-key')); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); document.execCommand('copy'); toast(T.copied);
		});
	});

	/* Upload in pieces; resumes after a dropped connection or a page reload. */
	var drop = $('#vpnm-drop'), fileIn = $('#vpnm-file');
	['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
	['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
	drop.addEventListener('drop', function (e) { if (e.dataTransfer.files[0]) { upload(e.dataTransfer.files[0]); } });
	fileIn.addEventListener('change', function () { if (fileIn.files[0]) { upload(fileIn.files[0]); } });

	function upload(file) {
		if (!/\.vpnm$/i.test(file.name)) { toast(T.noFile); return; }
		var bar = $('#vpnm-upbar'), fill = $('i', bar), lab = $('span', bar);
		bar.hidden = false;
		var t0 = Date.now();
		api('upload_start', { name: file.name, size: file.size }).then(function (u) {
			var off = u.offset;
			function next() {
				fill.style.width = (100 * off / file.size) + '%';
				var sec = (Date.now() - t0) / 1000, rate = off / Math.max(1, sec);
				lab.textContent = fmt(T.uploading, bytes(off), bytes(file.size)) + (sec > 5 && rate ? ' · ' + bytes(rate) + '/s' : '');
				if (off >= file.size) {
					return persist(function () { return api('upload_finish', { upload: u.upload }); }).then(function (r) {
						lab.textContent = 'Uploaded ✓';
						renderPreview(r.file, r.preview);
					});
				}
				var blob = file.slice(off, Math.min(file.size, off + C.chunk));
				return persist(function () { return api('upload_chunk', { upload: u.upload, offset: off }, blob); }).then(function (r) { off = r.offset; return next(); });
			}
			return next();
		}).catch(function (e) { lab.textContent = e.message; fill.style.width = '0'; });
	}

	$('[data-action="fetch"]').addEventListener('click', function () {
		var url = $('#vpnm-url').value.trim();
		if (!url) { $('#vpnm-url').focus(); return; }
		start({ type: 'fetch', url: url }, 'Downloading the backup', fetchDone);
	});

	function fetchDone(s) {
		closeModal();
		renderPreview(s.result.file, s.result.preview);
	}

	function previewFile(file) {
		api('preview', { file: file }).then(function (r) { show('bring'); renderPreview(r.file, r.preview); if (r.file !== file) { loadBackups(); } }, function (e) { toast(e.message); });
	}

	function renderPreview(file, p) {
		var box = $('#vpnm-preview');
		box.hidden = false;
		var pairs = (p.pairs || []).map(function (x) {
			return '<div class="vpnm-arrow"><code>' + esc(x[0]) + '</code><i>→</i><code>' + esc(x[1]) + '</code></div>';
		}).join('') || '<p class="vpnm-hint">Same address — no links need changing.</p>';
		var warns = (p.warnings || []).map(function (w) { return '<p class="vpnm-note vpnm-note-warn">' + esc(w) + '</p>'; }).join('');
		box.innerHTML =
			'<h3>Ready to bring in: ' + esc(p.name || p.from) + '</h3>' +
			'<div class="vpnm-kv">' +
			'<div><span>From</span><b>' + esc(p.from) + '</b></div>' +
			'<div><span>Created</span><b>' + esc(new Date(p.created).toLocaleString()) + '</b></div>' +
			'<div><span>Size</span><b>' + esc(bytes(p.size)) + '</b></div>' +
			'<div><span>Files</span><b>' + esc((+p.files).toLocaleString()) + '</b></div>' +
			'<div><span>Database tables</span><b>' + esc(p.tables) + '</b></div>' +
			'<div><span>WordPress / PHP</span><b>' + esc(p.wordpress + ' / ' + p.php) + '</b></div>' +
			'</div>' +
			'<p><b>Addresses that will be updated</b> (also http/https, www, and encoded forms):</p>' + pairs +
			'<details class="vpnm-more"><summary>Add your own find &amp; replace (optional)</summary><div class="vpnm-pairs" id="vpnm-pairs"></div><button class="vpnm-btn vpnm-btn-link" id="vpnm-add-pair">+ Add a row</button></details>' +
			warns +
			'<label class="vpnm-check"><input type="checkbox" id="vpnm-safety" checked> Save a backup of this site first, so I can go back (recommended)</label>' +
			'<label class="vpnm-check"><input type="checkbox" id="vpnm-delete-after" checked> Delete the uploaded file after a successful import (frees disk space)</label>' +
			'<label class="vpnm-check"><input type="checkbox" id="vpnm-agree"> I understand that <b>&nbsp;' + esc(p.to) + '&nbsp;</b> will be replaced by this backup.</label>' +
			'<div class="vpnm-actions"><button class="vpnm-btn vpnm-btn-danger vpnm-btn-lg" id="vpnm-go" disabled' + (p.blocked ? ' data-blocked="1"' : '') + '>Replace this site</button></div>';
		var go = $('#vpnm-go', box);
		$('#vpnm-agree', box).addEventListener('change', function (e) { go.disabled = !e.target.checked || !!go.dataset.blocked; });
		$('#vpnm-add-pair', box).addEventListener('click', function () {
			var row = document.createElement('div'); row.className = 'vpnm-row';
			row.innerHTML = '<input class="vpnm-input" placeholder="Find"><input class="vpnm-input" placeholder="Replace with">';
			$('#vpnm-pairs', box).appendChild(row);
		});
		go.addEventListener('click', function () {
			var extra = $$('#vpnm-pairs .vpnm-row', box).map(function (r) { var i = r.querySelectorAll('input'); return [i[0].value, i[1].value]; });
			start({
				type: 'import', file: file, extra: JSON.stringify(extra),
				safety: $('#vpnm-safety', box).checked ? 1 : 0,
				delete_after: $('#vpnm-delete-after', box).checked ? 1 : 0
			}, 'Bringing in ' + p.from, importDone);
		});
		box.scrollIntoView({ behavior: 'smooth', block: 'start' });
	}

	function importDone(s) {
		$('#vpnm-m-title').textContent = 'Done! The site has been brought in.';
		$('#vpnm-m-msg').textContent = 'Log in with the username and password from ' + s.result.from + '.';
		var notes = '<p class="vpnm-note vpnm-note-ok">Links, permalinks and caches were updated for this address. If something looks off, you can undo from the VinayPN Migration page.</p>';
		if (s.result.skipped) { notes += '<p class="vpnm-note vpnm-note-warn">' + esc(s.result.skipped) + ' files could not be written because of folder permissions. See Details.</p>'; }
		$('#vpnm-m-body').innerHTML = notes;
		actions([{ label: 'Log in', cls: 'vpnm-btn-primary', href: s.result.login }]);
	}

	/* ---------- BACKUPS ---------- */
	function loadBackups() {
		return api('backups', {}).then(renderBackups, function () {});
	}
	function renderBackups(d) {
		var list = $('#vpnm-backups'), srv = $('#vpnm-server-list');
		var html = d.backups.map(function (b) {
			var kind = b.kind || 'manual';
			var label = { manual: 'Manual', scheduled: 'Scheduled', safety: 'Before import', incoming: 'Received', push: 'Sent' }[kind] || kind;
			return '<div class="vpnm-item"><div class="vpnm-item-main"><b>' + esc(b.label || b.file) + '<span class="vpnm-badge ' + esc(kind) + '">' + esc(label) + '</span></b>' +
				'<span>' + esc(b.date_h) + ' · ' + esc(b.size_h) + (b.site ? ' · ' + esc(b.site) : '') + '</span></div>' +
				'<a class="vpnm-btn vpnm-btn-ghost" href="' + esc(b.download) + '">Download</a>' +
				'<button class="vpnm-btn vpnm-btn-ghost" data-restore="' + esc(b.file) + '">Restore</button>' +
				'<button class="vpnm-btn vpnm-btn-link" data-del="' + esc(b.file) + '">Delete</button></div>';
		}).join('');
		list.innerHTML = html || '<div class="vpnm-empty">No backups yet. Click “Back up now” to make the first one.</div>';
		srv.innerHTML = d.backups.map(function (b) {
			return '<div class="vpnm-item"><div class="vpnm-item-main"><b>' + esc(b.file) + '</b><span>' + esc(b.date_h) + ' · ' + esc(b.size_h) + '</span></div><button class="vpnm-btn vpnm-btn-primary" data-restore="' + esc(b.file) + '">Use this file</button></div>';
		}).join('') || '<div class="vpnm-empty">No .vpnm files in the folder yet.</div>';
		$$('[data-restore]').forEach(function (b) { b.onclick = function () { previewFile(b.dataset.restore); }; });
		$$('[data-del]').forEach(function (b) { b.onclick = function () { if (window.confirm(T.deleteAsk)) { api('delete', { file: b.dataset.del }).then(renderBackups); } }; });
		$('#vpnm-schedule').value = d.settings.schedule;
		$('#vpnm-keep').value = d.settings.keep;
		$('#vpnm-sched-media').checked = !!d.settings.no_media;
		$('#vpnm-next').textContent = d.next ? 'Next automatic backup: ' + d.next : '';
		$('#vpnm-undo-banner').hidden = !d.undo;
	}
	$('[data-action="backup-now"]').addEventListener('click', function () {
		start({ type: 'export', no_spam: 1, label: 'Manual backup' }, 'Backing up your site', backupDone);
	});
	$('[data-action="save-settings"]').addEventListener('click', function () {
		api('settings', { schedule: $('#vpnm-schedule').value, keep: $('#vpnm-keep').value, no_media: $('#vpnm-sched-media').checked ? 1 : 0 }).then(function (d) { renderBackups(d); toast('Saved'); });
	});
	$('[data-action="undo"]').addEventListener('click', function () {
		if (!window.confirm(T.undoAsk)) { return; }
		api('undo', {}).then(function (r) { window.location.href = r.login; }, function (e) { toast(e.message); });
	});
	$('[data-action="drop-undo"]').addEventListener('click', function () {
		api('drop_undo', {}).then(function (d) { renderBackups(d); toast('Done'); });
	});

	loadBackups();

	/* Pick up a task that was running when the page was reloaded or closed. */
	(function resume() {
		var saved = null;
		try { saved = JSON.parse(localStorage.getItem(jobKey) || 'null'); } catch (e) {}
		if (!saved || !saved.id) { return; }
		api('status', { job: saved.id }).then(function (s) {
			if (!s || s.status !== 'running') { forget(); return; }
			var done = { push: pushDone, 'import': importDone, fetch: fetchDone }[s.type] || exportDone;
			runJob(s, saved.title || T.working, done);
		}, forget);
	}());
}());
