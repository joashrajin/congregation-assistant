/*
 * Connect-link landing page (templates/connect-link.php).
 *
 * Reads "#c=<code>&r=<REST path>" (plus "&m=a" for administrators) in memory,
 * strips the fragment from the address bar, and routes by platform: Android
 * intent link with copy fallback, local QR + copy on desktop, or web-app
 * guidance on iPhone/iPad. Zero network requests.
 */
(function (root) {
	'use strict';

	const CODE = /^[A-Za-z0-9_-]{43}$/;
	const SCHEME = 'congregation-assistant';
	const PACKAGE = /^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/;
	const MAX_FRAGMENT = 512;

	/** The REST path of an https server address, or null when it is not one. */
	function restPathOf(server) {
		try {
			const url = new URL(String(server || ''));
			if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash) return null;
			return url.pathname.replace(/\/+$/, '') || null;
		} catch {
			return null;
		}
	}

	/**
	 * Read "#c=<code>&r=<path>" exactly once each, and an administrator's
	 * "&m=a" once at most. The path must be this site's own mobile REST path,
	 * so a changed link fails here; so does any other key or m value.
	 */
	function parseFragment(hash, expectedRestPath) {
		if (typeof hash !== 'string' || hash.charAt(0) !== '#' || hash.length > MAX_FRAGMENT) return null;
		const params = new URLSearchParams(hash.slice(1));
		const keys = [];
		params.forEach(function (value, key) { keys.push(key); });
		const shape = keys.slice().sort().join(',');
		if (shape !== 'c,r' && shape !== 'c,m,r') return null;
		const admin = shape === 'c,m,r';
		if (admin && params.get('m') !== 'a') return null;
		const code = params.get('c') || '';
		const restPath = params.get('r') || '';
		if (!CODE.test(code) || !expectedRestPath || restPath !== expectedRestPath) return null;
		return { code: code, restPath: restPath, admin: admin };
	}

	/**
	 * An Android intent link that only the named package can open. An
	 * administrator's link asks the app for mode=admin.
	 */
	function intentUrl(server, code, packageName, storeUrl, admin) {
		if (!restPathOf(server) || !CODE.test(String(code || '')) || !PACKAGE.test(String(packageName || ''))) {
			throw new Error('invalid connect link');
		}
		return 'intent://connect?server=' + encodeURIComponent(server) +
			'&code=' + encodeURIComponent(code) +
			(admin === true ? '&mode=admin' : '') +
			'#Intent;scheme=' + SCHEME +
			';package=' + packageName +
			';S.browser_fallback_url=' + encodeURIComponent(String(storeUrl || '')) +
			';end';
	}

	/**
	 * Whether this browser runs on Android. Chrome on a tablet asks for the
	 * desktop site by default and then reports a Linux desktop, so a Linux
	 * browser with a touch screen counts too (Chromebooks excepted).
	 */
	function isAndroid(userAgent, platform, maxTouchPoints) {
		const agent = String(userAgent || '');
		if (/\bAndroid\b/i.test(agent) || String(platform || '') === 'Android') return true;
		return /\bLinux\b/.test(agent) && !/\bCrOS\b/.test(agent) && Number(maxTouchPoints) > 0;
	}

	/** Whether this browser runs on iPhone, iPad (including desktop-mode iPadOS), or iPod. */
	function isIos(userAgent, platform, maxTouchPoints) {
		const agent = String(userAgent || ''), plat = String(platform || '');
		if (/\b(?:iPhone|iPad|iPod)\b/i.test(agent) || plat === 'iOS') return true;
		return (/\bMacintosh\b/i.test(agent) || plat === 'macOS' || plat === 'MacIntel') && Number(maxTouchPoints) > 1;
	}

	/** Classify the visitor's browser as 'android', 'ios', or 'desktop'. */
	function detectPlatform(userAgent, platform, maxTouchPoints) {
		return isAndroid(userAgent, platform, maxTouchPoints) ? 'android' : isIos(userAgent, platform, maxTouchPoints) ? 'ios' : 'desktop';
	}

	/**
	 * The link to copy for pasting in the app: this page with its code, but
	 * without any query a messaging app added, which the link does not need.
	 */
	function linkToCopy(href) {
		try {
			const url = new URL(String(href || ''));
			url.search = '';
			return url.href;
		} catch { return ''; }
	}

	// ISO/IEC 18004 QR encoder (Byte mode, ECC M V1-15 with V15-L fallback).
	const QR_SPEC = [
		[1,0,26,10,1],[2,0,44,16,1],[3,0,70,26,1],[4,0,100,18,2],[5,0,134,24,2],[6,0,172,16,4],[7,0,196,18,4],[8,0,242,22,4],
		[9,0,292,22,5],[10,0,346,26,5],[11,0,404,30,5],[12,0,466,22,8],[13,0,532,22,9],[14,0,581,24,9],[15,0,655,24,10],[15,1,655,22,6]
	];

	function gfMul(x, y) {
		let z = 0;
		for (let i = 7; i >= 0; i--) { z = (z << 1) ^ ((z >> 7) * 0x11D); if ((y >> i) & 1) z ^= x; }
		return z;
	}

	function rsCompute(data, deg) {
		const coef = new Array(deg).fill(0), rem = new Array(deg).fill(0); let root = 1;
		coef[deg - 1] = 1;
		for (let i = 0; i < deg; i++) {
			for (let j = 0; j < deg; j++) { coef[j] = gfMul(coef[j], root); if (j + 1 < deg) coef[j] ^= coef[j + 1]; }
			root = gfMul(root, 2);
		}
		for (let k = 0; k < data.length; k++) {
			const f = data[k] ^ rem.shift(); rem.push(0);
			for (let m = 0; m < deg; m++) rem[m] ^= gfMul(coef[m], f);
		}
		return rem;
	}

	function encodeQr(text) {
		const str = String(text || ''), bytes = typeof TextEncoder !== 'undefined' ? Array.from(new TextEncoder().encode(str)) : str.split('').map(function (ch) { return ch.charCodeAt(0) & 255; });
		let spec = null;
		for (let s = 0; s < QR_SPEC.length; s++) {
			const c = QR_SPEC[s];
			if (Math.ceil(((c[0] < 10 ? 12 : 20) + bytes.length * 8) / 8) <= c[2] - c[3] * c[4]) { spec = c; break; }
		}
		if (!spec) return null;

		const ver = spec[0], ecc = spec[1], tot = spec[2], ecLen = spec[3], nBlk = spec[4];
		const dataCw = tot - ecLen * nBlk, sz = ver * 4 + 17, bits = [];
		function push(v, n) { for (let b = n - 1; b >= 0; b--) bits.push((v >> b) & 1); }
		push(4, 4); push(bytes.length, ver < 10 ? 8 : 16);
		for (let bi = 0; bi < bytes.length; bi++) push(bytes[bi], 8);
		push(0, Math.min(4, dataCw * 8 - bits.length));
		while (bits.length % 8) bits.push(0);
		for (let pi = 0; bits.length < dataCw * 8; pi++) push(pi & 1 ? 0x11 : 0xEC, 8);
		const data = [];
		for (let di = 0; di < bits.length; di += 8) {
			let bv = 0; for (let bj = 0; bj < 8; bj++) bv = (bv << 1) | bits[di + bj];
			data.push(bv);
		}

		const sBlk = nBlk - (tot % nBlk), sLen = Math.floor(tot / nBlk) - ecLen, blks = [], ecs = []; let off = 0;
		for (let blk = 0; blk < nBlk; blk++) {
			const len = sLen + (blk >= sBlk ? 1 : 0), ch = data.slice(off, off + len);
			off += len; blks.push(ch); ecs.push(rsCompute(ch, ecLen));
		}
		const cw = [], maxL = sLen + (sBlk < nBlk ? 1 : 0);
		for (let ci = 0; ci < maxL; ci++) for (let b1 = 0; b1 < nBlk; b1++) if (ci < blks[b1].length) cw.push(blks[b1][ci]);
		for (let ei = 0; ei < ecLen; ei++) for (let b2 = 0; b2 < nBlk; b2++) cw.push(ecs[b2][ei]);

		const mods = [], fn = [];
		for (let r = 0; r < sz; r++) { mods.push(new Array(sz).fill(0)); fn.push(new Array(sz).fill(false)); }
		function setF(x, y, d) { mods[y][x] = d ? 1 : 0; fn[y][x] = true; }
		function finder(cx, cy) {
			for (let dy = -4; dy <= 4; dy++) for (let dx = -4; dx <= 4; dx++) {
				const x = cx + dx, y = cy + dy;
				if (x >= 0 && x < sz && y >= 0 && y < sz) setF(x, y, Math.max(Math.abs(dx), Math.abs(dy)) !== 2 && Math.max(Math.abs(dx), Math.abs(dy)) !== 4);
			}
		}
		finder(3, 3); finder(sz - 4, 3); finder(3, sz - 4);
		for (let t = 8; t < sz - 8; t++) { setF(6, t, t % 2 === 0); setF(t, 6, t % 2 === 0); }
		if (ver >= 2) {
			const nAl = Math.floor(ver / 7) + 2, step = Math.ceil((sz - 13) / (nAl * 2 - 2)) * 2, pos = [6];
			for (let p = sz - 7; pos.length < nAl; p -= step) pos.splice(1, 0, p);
			for (let ai = 0; ai < pos.length; ai++) for (let aj = 0; aj < pos.length; aj++) {
				if ((ai === 0 && aj === 0) || (ai === 0 && aj === pos.length - 1) || (ai === pos.length - 1 && aj === 0)) continue;
				for (let ady = -2; ady <= 2; ady++) for (let adx = -2; adx <= 2; adx++) setF(pos[ai] + adx, pos[aj] + ady, Math.max(Math.abs(adx), Math.abs(ady)) !== 1);
			}
		}
		for (let fi = 0; fi <= 5; fi++) { setF(8, fi, false); setF(fi, 8, false); }
		setF(8, 7, false); setF(8, 8, false); setF(7, 8, false);
		for (let fj = 0; fj < 8; fj++) setF(sz - 1 - fj, 8, false);
		for (let fk = 0; fk < 7; fk++) setF(8, sz - 1 - fk, false);
		setF(8, sz - 8, true);
		if (ver >= 7) {
			let vR = ver; for (let vb = 0; vb < 12; vb++) vR = (vR << 1) ^ ((vR >> 11) * 0x1F25);
			const vB = (ver << 12) | vR;
			for (let vi = 0; vi < 18; vi++) { const bit = ((vB >> vi) & 1) !== 0, a = sz - 11 + (vi % 3), b = Math.floor(vi / 3); setF(a, b, bit); setF(b, a, bit); }
		}

		let idx = 0; const totalBits = cw.length * 8;
		for (let right = sz - 1; right >= 1; right -= 2) {
			if (right === 6) right = 5;
			for (let vert = 0; vert < sz; vert++) for (let col = 0; col < 2; col++) {
				const x = right - col, y = ((right + 1) & 2) === 0 ? sz - 1 - vert : vert;
				if (!fn[y][x] && idx < totalBits) { mods[y][x] = (cw[idx >> 3] >> (7 - (idx & 7))) & 1; idx++; }
			}
		}

		const masks = [
			function (x, y) { return (x + y) % 2 === 0; }, function (x, y) { return y % 2 === 0; },
			function (x) { return x % 3 === 0; }, function (x, y) { return (x + y) % 3 === 0; },
			function (x, y) { return (Math.floor(y / 2) + Math.floor(x / 3)) % 2 === 0; },
			function (x, y) { return ((x * y) % 2) + ((x * y) % 3) === 0; },
			function (x, y) { return (((x * y) % 2) + ((x * y) % 3)) % 2 === 0; },
			function (x, y) { return (((x + y) % 2) + ((x * y) % 3)) % 2 === 0; }
		];
		function applyMask(m) {
			for (let y = 0; y < sz; y++) for (let x = 0; x < sz; x++) if (!fn[y][x] && masks[m](x, y)) mods[y][x] ^= 1;
		}
		function drawFmt(m) {
			const fd = (ecc << 3) | m; let fr = fd;
			for (let i = 0; i < 10; i++) fr = (fr << 1) ^ ((fr >> 9) * 0x537);
			const fb = ((fd << 10) | fr) ^ 0x5412;
			for (let j = 0; j <= 5; j++) mods[j][8] = (fb >> j) & 1;
			mods[7][8] = (fb >> 6) & 1; mods[8][8] = (fb >> 7) & 1; mods[8][7] = (fb >> 8) & 1;
			for (let k = 9; k < 15; k++) mods[8][14 - k] = (fb >> k) & 1;
			for (let p2 = 0; p2 < 8; p2++) mods[8][sz - 1 - p2] = (fb >> p2) & 1;
			for (let n = 8; n < 15; n++) mods[sz - 15 + n][8] = (fb >> n) & 1;
		}
		function penalty() {
			let sc = 0, dark = 0;
			for (let y = 0; y < sz; y++) {
				let rr = 1, rc = 1;
				for (let x = 0; x < sz; x++) {
					dark += mods[y][x];
					if (x > 0) {
						rr = mods[y][x] === mods[y][x - 1] ? rr + 1 : 1; if (rr === 5) sc += 3; else if (rr > 5) sc++;
						rc = mods[x][y] === mods[x - 1][y] ? rc + 1 : 1; if (rc === 5) sc += 3; else if (rc > 5) sc++;
					}
					if (x + 1 < sz && y + 1 < sz) {
						const v = mods[y][x];
						if (v === mods[y][x + 1] && v === mods[y + 1][x] && v === mods[y + 1][x + 1]) sc += 3;
					}
				}
			}
			return sc + Math.floor(Math.abs(dark * 20 - sz * sz * 10) / (sz * sz)) * 10;
		}
		let bestM = 0, bestS = Infinity;
		for (let mk = 0; mk < 8; mk++) { applyMask(mk); drawFmt(mk); const sc = penalty(); if (sc < bestS) { bestS = sc; bestM = mk; } applyMask(mk); }
		applyMask(bestM); drawFmt(bestM);
		return { size: sz, modules: mods };
	}

	root.ClmConnectLink = Object.freeze({
		restPathOf: restPathOf,
		parseFragment: parseFragment,
		intentUrl: intentUrl,
		isAndroid: isAndroid,
		isIos: isIos,
		detectPlatform: detectPlatform,
		linkToCopy: linkToCopy,
		encodeQr: encodeQr
	});

	if (typeof document === 'undefined' || typeof location === 'undefined') return;

	function byId(id) { return document.getElementById(id); }
	function show(id) { const e = byId(id); if (e) e.hidden = false; }

	function renderQrSvg(container, text, label) {
		if (!container || typeof document.createElementNS !== 'function') return false;
		const qr = encodeQr(text);
		if (!qr) return false;
		const q = 4, dim = qr.size + q * 2, ns = 'http://www.w3.org/2000/svg';
		function node(tag, attrs) {
			const n = document.createElementNS(ns, tag);
			for (const k in attrs) n.setAttribute(k, attrs[k]);
			return n;
		}
		const d = [];
		for (let y = 0; y < qr.size; y++) {
			for (let x = 0; x < qr.size; x++) if (qr.modules[y][x]) d.push('M' + (x + q) + ',' + (y + q) + 'h1v1h-1z');
		}
		const svg = node('svg', { viewBox: '0 0 ' + dim + ' ' + dim, width: '192', height: '192', role: 'img', 'aria-label': label, 'shape-rendering': 'crispEdges' });
		svg.appendChild(node('rect', { width: String(dim), height: String(dim), fill: '#ffffff' }));
		svg.appendChild(node('path', { d: d.join(''), fill: '#0b1c30' }));
		if (typeof container.replaceChildren === 'function') container.replaceChildren(svg);
		else container.appendChild(svg);
		return true;
	}

	function selectInput(input, value) {
		if (!input) return;
		input.value = value;
		if (typeof input.focus === 'function') input.focus();
		if (typeof input.select === 'function') input.select();
		if (typeof input.setSelectionRange === 'function') try { input.setSelectionRange(0, value.length); } catch { /* ignore */ }
	}

	function wireCopy(btn, input, box, status, value, okMsg, fbMsg) {
		if (input && !box) {
			input.value = value;
			if (typeof input.addEventListener === 'function') input.addEventListener('click', function () { selectInput(input, value); });
		}
		function fallback() {
			if (box) box.hidden = false;
			selectInput(input, value);
			if (status) status.textContent = fbMsg;
		}
		if (!btn) return;
		btn.addEventListener('click', function () {
			if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') { fallback(); return; }
			try { Promise.resolve(navigator.clipboard.writeText(value)).then(function () { if (status) status.textContent = okMsg; }, fallback); } catch { fallback(); }
		});
	}

	const config = byId('clm-connect-config');
	const server = config ? config.getAttribute('data-server') || '' : '';
	const restPath = restPathOf(server);
	const link = linkToCopy(location.href);
	const parsed = restPath ? parseFragment(location.hash, restPath) : null;
	// Keep the code out of the address bar, the history and any later copy.
	if (location.hash) {
		try { history.replaceState(null, '', location.pathname + location.search); } catch { /* ignore */ }
	}
	if (!restPath) { show('clm-connect-unavailable'); return; }
	if (!parsed) { show('clm-connect-invalid'); return; }

	const text = function (name, fb) { return (config && config.getAttribute(name)) || fb; };
	const agentData = navigator.userAgentData;
	const platform = detectPlatform(navigator.userAgent, agentData && agentData.platform, navigator.maxTouchPoints);
	const fwdCopied = text('data-copied-forward', 'Link copied. Send it to your phone or iPad.');
	const fwdFallback = text('data-copy-fallback-forward', 'Select and copy the link above to send it to your phone or iPad.');

	function setupDesktopCard() {
		if (parsed.admin) show('clm-connect-desktop-admin');
		if (renderQrSvg(byId('clm-connect-qr'), link, text('data-qr-label', 'Pairing QR code for Congregation Assistant'))) show('clm-connect-qr-frame');
		wireCopy(byId('clm-connect-desktop-copy'), byId('clm-connect-desktop-input'), null, byId('clm-connect-desktop-status'), link, fwdCopied, fwdFallback);
		show('clm-connect-desktop');
	}

	if (platform === 'ios') {
		if (parsed.admin) show('clm-connect-ios-admin');
		wireCopy(byId('clm-connect-ios-copy'), byId('clm-connect-ios-input'), null, byId('clm-connect-ios-status'), link, text('data-copied-ios', 'Link copied. Open the Home Screen app and paste it.'), text('data-copy-fallback-ios', 'Select and copy the link above, then paste it in the Home Screen app.'));
		show('clm-connect-ios');
		return;
	}
	if (platform === 'desktop') { setupDesktopCard(); return; }

	const open = byId('clm-connect-open');
	try {
		open.href = intentUrl(server, parsed.code, config.getAttribute('data-package'), config.getAttribute('data-store'), parsed.admin);
	} catch { show('clm-connect-invalid'); return; }
	if (parsed.admin) show('clm-connect-admin');
	if (!/\bAndroid\b/i.test(String(navigator.userAgent || '')) && !(agentData && agentData.platform === 'Android')) setupDesktopCard();
	wireCopy(
		byId('clm-connect-copy'),
		byId('clm-connect-link-input'),
		byId('clm-connect-copy-fallback'),
		byId('clm-connect-copied'),
		link,
		text('data-copied', 'Link copied. Paste it in the app under Advanced.'),
		text('data-copy-fallback', 'Select and copy the link below, then paste it in the app under Advanced.')
	);
	show('clm-connect-ready');
})(typeof globalThis !== 'undefined' ? globalThis : this);
