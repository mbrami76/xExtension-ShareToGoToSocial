/* Share to GoToSocial, browser side.
 * Flow: a button is added under every article -> click opens a dialog -> the server composes a draft
 * (action "preview", nothing is sent to GoToSocial) -> the user edits it -> only the "Post" button
 * calls action "share". Plain JavaScript, no libraries, all text built with textContent (never innerHTML),
 * so article content can not inject markup into the dialog. */
(function () {
	'use strict';
	const BASE = './?c=shareToGoToSocial&a=';
	/* English defaults; the extension injects the translated texts in window.context.extensions.share_to_gotosocial.i18n. */
	const DEFAULTS = {
		button: "GoToSocial",
		button_title: "Share to GoToSocial",
		dlg_title: "Share to GoToSocial",
		post_text: "Post text",
		rebuild: "Rebuild from template",
		cw: "Content warning",
		cw_placeholder: "Content warning (optional)",
		post: "Post",
		cancel: "Cancel",
		visibility: "Visibility",
		language: "Language",
		preparing: "Preparing preview…",
		preview_failed: "Preview failed.",
		posting: "Posting…",
		post_failed: "Post failed.",
		posted: "Posted to GoToSocial.",
		confirm_rebuild: "Rebuilding the text discards your manual edits. Continue?",
		net_error: "Network error.",
		unexpected: "Unexpected answer (HTTP %s).",
		tg_title: "Title",
		tg_link: "Link",
		tg_excerpt: "Excerpt",
		tg_feed: "Feed name",
		tg_hashtags: "Hashtags",
		tg_author: "Author",
		tg_date: "Date",
		tg_tags: "Article tags"
	};
	function t(key, arg) {
		const ext = window.context && window.context.extensions && window.context.extensions.share_to_gotosocial;
		const tr = ext && ext.i18n && typeof ext.i18n[key] === 'string' ? ext.i18n[key] : DEFAULTS[key];
		return arg === undefined ? tr : tr.replace('%s', arg);
	}

	/* FreshRSS loads articles lazily, so this runs at start and again whenever the list changes. */
	function addButtons(root) {
		root.querySelectorAll('.flux ul.horizontal-list.bottom').forEach(function (ul) {
			if (ul.querySelector('.gts-share')) return; // already has its button
			const flux = ul.closest('.flux');
			if (!flux || !/^flux_\d+$/.test(flux.id)) return; // article ids look like flux_123456
			const li = document.createElement('li');
			li.className = 'item gts-share';
			const b = document.createElement('a');
			b.href = '#';
			b.className = 'item-element gts-share-btn';
			b.title = t('button_title');
			b.textContent = '\u2197 ' + t('button');
			b.dataset.entry = flux.id.slice(5);
			li.appendChild(b);
			ul.appendChild(li);
		});
	}

	/* Small toast using FreshRSS's own notification bar, when present. */
	function notify(ok, msg) {
		if (typeof window.openNotification === 'function') window.openNotification(msg, ok ? 'good' : 'bad');
	}

	/* POST to our controller with FreshRSS's CSRF token; always resolves to an object {ok, message, ...}, never throws. */
	function post(action, params) {
		const body = new URLSearchParams(params);
		body.set('_csrf', window.context.csrf);
		return fetch(BASE + action, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.json().catch(function () { return { ok: false, message: t('unexpected', String(r.status)) }; }); })
			.catch(function () { return { ok: false, message: t('net_error') }; });
	}

	/* Tiny element builder: attrs.text goes in as textContent, other attrs as attributes. */
	function el(tag, attrs, children) {
		const e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') e.textContent = attrs[k]; else e.setAttribute(k, attrs[k]);
		});
		(children || []).forEach(function (c) { e.appendChild(c); });
		return e;
	}

	/* Take the dialog colours from the theme in use (any FreshRSS theme, light or dark, incl. User CSS). */
	function rgba(c) {
		const m = /rgba?\(([^)]+)\)/.exec(c || '');
		if (!m) return null;
		const p = m[1].split(/[ ,\/]+/).filter(Boolean).map(parseFloat);
		return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
	}
	/* Background colour actually seen behind a node: walks up until a mostly opaque one is found. */
	function solidBg(node) {
		for (let n = node; n; n = n.parentElement) {
			const c = rgba(getComputedStyle(n).backgroundColor);
			if (c && c.a > 0.5) return c;
		}
		return { r: 255, g: 255, b: 255, a: 1 };
	}
	/* Relative luminance (WCAG), used to decide light or dark and to check contrast. */
	function lum(c) {
		const f = function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
		return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b);
	}
	function css(c) { return 'rgb(' + Math.round(c.r) + ',' + Math.round(c.g) + ',' + Math.round(c.b) + ')'; }
	/* Copies colours from the article card and the theme's buttons/inputs into CSS variables of the dialog.
	 * If text and background contrast is below 4.5:1 it falls back to black or white. */
	function applyTheme(dlg, anchor) {
		const ref = anchor.closest('.flux') || document.getElementById('stream') || document.body;
		const bg = solidBg(ref);
		let fg = rgba(getComputedStyle(ref).color) || { r: 0, g: 0, b: 0, a: 1 };
		const ratio = function (a, b) { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
		if (ratio(bg, fg) < 4.5) fg = lum(bg) > 0.4 ? { r: 0, g: 0, b: 0 } : { r: 255, g: 255, b: 255 };
		const btn = document.querySelector('.btn');
		let border = btn ? rgba(getComputedStyle(btn).borderTopColor) : null;
		if (!border || border.a < 0.5 || ratio(bg, border) < 1.3) border = { r: (fg.r + bg.r) / 2, g: (fg.g + bg.g) / 2, b: (fg.b + bg.b) / 2 };
		const inp = document.querySelector('input[type=text], input[type=search], input[type=password]');
		let ibg = inp ? solidBg(inp) : bg;
		if (ratio(ibg, fg) < 4.5) ibg = bg;
		dlg.style.setProperty('--gts-bg', css(bg));
		dlg.style.setProperty('--gts-fg', css(fg));
		dlg.style.setProperty('--gts-border', css(border));
		dlg.style.setProperty('--gts-input-bg', css(ibg));
		dlg.style.colorScheme = lum(bg) < 0.4 ? 'dark' : 'light';
	}

	let open = null; // the dialog currently shown (only one at a time)

	/* Removes the dialog and gives the focus back to the button that opened it. */
	function closeDialog() {
		if (!open) return;
		open.overlay.remove();
		document.removeEventListener('keydown', open.onKey, true);
		if (open.opener) open.opener.focus();
		open = null;
	}

	/* Builds the dialog for one article and asks the server for the draft. */
	function openDialog(entryId, opener) {
		if (open) return;
		const inc = {};   // which parts (title, link...) are switched on; sent back to the server on rebuild
		const state = { limit: 0, edited: false };

		const status = el('p', { class: 'gts-status', role: 'status', 'aria-live': 'polite' });
		const ta = el('textarea', { id: 'gts-text', rows: '8', spellcheck: 'true' });
		const counter = el('span', { class: 'gts-counter', 'aria-live': 'polite' });
		const cw = el('input', { type: 'text', id: 'gts-cw', maxlength: '200', placeholder: t('cw_placeholder') });
		const vis = el('select', { id: 'gts-vis' });
		const lang = el('input', { type: 'text', id: 'gts-lang', maxlength: '12', placeholder: 'en' });
		const toggles = el('div', { class: 'gts-toggles' });
		const btnPost = el('button', { type: 'button', class: 'btn btn-important', text: t('post') });
		const btnCancel = el('button', { type: 'button', class: 'btn', text: t('cancel') });
		const btnReset = el('button', { type: 'button', class: 'btn', text: t('rebuild') });
		btnPost.disabled = true;

		const dlg = el('div', { class: 'gts-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'gts-h' }, [
			el('h2', { id: 'gts-h', text: t('dlg_title') }),
			el('div', { class: 'gts-body' }, [
				el('label', { for: 'gts-text', text: t('post_text') }), ta,
				el('div', { class: 'gts-row' }, [btnReset]),
				toggles,
				el('label', { for: 'gts-cw', text: t('cw') }), cw,
				el('div', { class: 'gts-row2' }, [
					el('div', {}, [el('label', { for: 'gts-vis', text: t('visibility') }), vis]),
					el('div', {}, [el('label', { for: 'gts-lang', text: t('language') }), lang]),
				]),
				status,
			]),
			el('div', { class: 'gts-actions' }, [counter, btnCancel, btnPost]),
		]);
		const overlay = el('div', { class: 'gts-overlay' }, [dlg]);
		document.body.appendChild(overlay);
		applyTheme(dlg, opener);

		/* Refreshes the counter and enables Post only when the text is non-empty and within the instance limit. */
		function update() {
			const n = Array.from(ta.value.trim()).length;
			counter.textContent = n + ' / ' + (state.limit || '…');
			const over = state.limit && n > state.limit;
			counter.classList.toggle('gts-over', !!over);
			btnPost.disabled = !state.limit || n === 0 || !!over;
		}

		/* Asks the server to compose the draft text (again, when a part is switched on/off). */
		function load() {
			status.textContent = t('preparing');
			btnPost.disabled = true;
			const p = { id: entryId };
			Object.keys(inc).forEach(function (k) { p['inc[' + k + ']'] = inc[k] ? '1' : '0'; });
			post('preview', p).then(function (j) {
				if (!open) return;
				if (!j.ok) { status.textContent = j.message || t('preview_failed'); return; }
				status.textContent = '';
				state.limit = j.limit;
				ta.value = j.text;
				state.edited = false;
				if (!vis.options.length) { // first load only: later rebuilds keep what the user already chose
					j.visibilities.forEach(function (v) { vis.appendChild(el('option', { value: v, text: v })); });
					vis.value = j.visibility;
					lang.value = j.language || '';
				}
				toggles.textContent = '';
				Object.keys(j.toggles).forEach(function (k) {
					inc[k] = j.toggles[k];
					const cb = el('input', { type: 'checkbox', id: 'gts-inc-' + k });
					cb.checked = !!inc[k];
					// Switching a part rebuilds the whole text, which would overwrite manual edits: ask first.
					cb.addEventListener('change', function () {
						if (state.edited && !window.confirm(t('confirm_rebuild'))) { cb.checked = !cb.checked; return; }
						inc[k] = cb.checked; load();
					});
					toggles.appendChild(el('label', { class: 'gts-tg', for: 'gts-inc-' + k }, [cb, document.createTextNode(' ' + (t('tg_' + k) || k))]));
				});
				update();
				ta.focus();
			});
		}

		ta.addEventListener('input', function () { state.edited = true; update(); });
		btnReset.addEventListener('click', function () {
			if (state.edited && !window.confirm(t('confirm_rebuild'))) return;
			load();
		});
		btnCancel.addEventListener('click', closeDialog);
		overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) closeDialog(); });
		btnPost.addEventListener('click', function () {
			btnPost.disabled = true;
			status.textContent = t('posting');
			post('share', { id: entryId, text: ta.value, visibility: vis.value, language: lang.value.trim(), spoiler: cw.value }).then(function (j) {
				if (j.ok) {
					notify(true, t('posted'));
					opener.classList.add('gts-done');
					closeDialog();
				} else {
					status.textContent = j.message || t('post_failed');
					update();
				}
			});
		});

		/* Keyboard: Esc cancels, Ctrl/Cmd+Enter posts, Tab stays inside the dialog (focus trap). */
		function onKey(e) {
			if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeDialog(); return; }
			if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !btnPost.disabled) { e.preventDefault(); btnPost.click(); return; }
			if (e.key === 'Tab') { // focus trap
				const f = Array.from(dlg.querySelectorAll('button, input, select, textarea')).filter(function (x) { return !x.disabled; });
				if (!f.length) return;
				const first = f[0], last = f[f.length - 1];
				if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
				else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
			}
		}
		document.addEventListener('keydown', onKey, true);
		open = { overlay: overlay, onKey: onKey, opener: opener };
		load();
	}

	/* One delegated click handler for all buttons, including those added later. */
	document.addEventListener('click', function (ev) {
		const b = ev.target.closest && ev.target.closest('.gts-share-btn');
		if (!b) return;
		ev.preventDefault();
		openDialog(b.dataset.entry, b);
	});

	/* Add buttons now and keep watching the article list for new ones (infinite scroll, refresh). */
	function start() {
		addButtons(document);
		const stream = document.getElementById('stream') || document.body;
		new MutationObserver(function () { addButtons(stream); }).observe(stream, { childList: true, subtree: true });
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
