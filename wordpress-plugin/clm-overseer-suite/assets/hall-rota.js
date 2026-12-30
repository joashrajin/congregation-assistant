/*
 * View-only hall rota page (templates/hall-rota.php).
 *
 * The view-only link is https://<site>/clm/hall-rota/#k=<key>. Browsers never
 * send the part after "#" to the server, so the key stays out of access logs
 * and Referer headers. This script reads it and posts it, in a request body,
 * to this site's own REST API, which answers the rota: congregation names and
 * dates only. The key stays in the address bar so the page can be bookmarked
 * and reloaded; the Coordinator renews the link to stop old copies working.
 */
(function (root) {
	'use strict';

	const KEY = /^[A-Za-z0-9_-]{43}$/;
	const DATE = /^(\d{4})-(\d{2})-(\d{2})$/;
	const MAX_FRAGMENT = 128;
	const MAX_WEEKS = 60;
	const MAX_NAME = 160;

	/** Read "#k=<key>" exactly once, or null when the link was changed. */
	function parseFragment(hash) {
		if (typeof hash !== 'string' || hash.charAt(0) !== '#' || hash.length > MAX_FRAGMENT) return null;
		const params = new URLSearchParams(hash.slice(1));
		const keys = [];
		params.forEach(function (value, key) { keys.push(key); });
		if (keys.length !== 1 || keys[0] !== 'k') return null;
		const key = params.get('k') || '';
		return KEY.test(key) ? key : null;
	}

	function utcDate(value) {
		const match = DATE.exec(String(value || ''));
		if (!match) return null;
		const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
		return date.toISOString().slice(0, 10) === value ? date : null;
	}

	function name(value) {
		if (value === null) return null;
		if (typeof value !== 'string' || value.trim() === '' || value.length > MAX_NAME) throw new Error('invalid rota');
		return value;
	}

	/** Check the server's answer: names and Mondays only. */
	function parseRota(raw) {
		if (!raw || typeof raw !== 'object' || Array.isArray(raw)) throw new Error('invalid rota');
		if (!Array.isArray(raw.weeks) || raw.weeks.length > MAX_WEEKS || !Array.isArray(raw.congregations) || raw.congregations.length > 5) {
			throw new Error('invalid rota');
		}
		const thisWeek = utcDate(raw.thisWeek) ? raw.thisWeek : '';
		return {
			congregations: raw.congregations.map(name),
			thisWeek: thisWeek,
			weeks: raw.weeks.map(function (week) {
				const monday = week && utcDate(week.weekStart);
				if (!monday || monday.getUTCDay() !== 1) throw new Error('invalid rota');
				return { weekStart: week.weekStart, cleaning: name(week.cleaning), gardening: name(week.gardening) };
			})
		};
	}

	function format(date, options, locale) {
		const settings = { timeZone: 'UTC' };
		for (const key in options) settings[key] = options[key];
		try {
			return date.toLocaleDateString(locale || undefined, settings);
		} catch {
			return date.toISOString().slice(0, 10);
		}
	}

	/** "Mon 16 Nov – Sun 22 Nov 2026". */
	function weekLabel(weekStart, locale) {
		const monday = utcDate(weekStart);
		if (!monday) return String(weekStart);
		const sunday = new Date(monday.getTime() + 6 * 86400000);
		return format(monday, { weekday: 'short', day: 'numeric', month: 'short' }, locale) + ' – ' +
			format(sunday, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }, locale);
	}

	/** "November 2026": the month a week's Monday is in. */
	function monthLabel(weekStart, locale) {
		const monday = utcDate(weekStart);
		return monday ? format(monday, { month: 'long', year: 'numeric' }, locale) : '';
	}

	root.ClmHallRota = Object.freeze({
		parseFragment: parseFragment,
		parseRota: parseRota,
		weekLabel: weekLabel,
		monthLabel: monthLabel
	});

	if (typeof document === 'undefined' || typeof location === 'undefined') return;

	function show(id) {
		const element = document.getElementById(id);
		if (element) element.hidden = false;
	}

	function hide(id) {
		const element = document.getElementById(id);
		if (element) element.hidden = true;
	}

	/** The pressed button is gone after a second try, so the focus goes to what came in its place. */
	function focusOn(id) {
		const element = document.getElementById(id);
		if (!element || typeof element.focus !== 'function') return;
		element.setAttribute('tabindex', '-1');
		element.focus();
	}

	function announce(id, message) {
		const other = document.getElementById(id === 'clm-rota-alert' ? 'clm-rota-status' : 'clm-rota-alert');
		if (other) other.textContent = '';
		const region = document.getElementById(id);
		if (region) region.textContent = message;
	}

	function cell(row, text, className) {
		const td = document.createElement('td');
		td.textContent = text;
		if (className) td.className = className;
		row.appendChild(td);
		return td;
	}

	function headerCell(row, text, scope, className) {
		const th = document.createElement('th');
		th.scope = scope;
		th.textContent = text;
		if (className) th.className = className;
		row.appendChild(th);
		return th;
	}

	function render(rota, notPlanned, thisWeekLabel, statusReady) {
		const heading = document.getElementById('clm-rota-congregations');
		if (heading) heading.textContent = rota.congregations.join(' · ');
		const table = document.getElementById('clm-rota-weeks');
		let body = null;
		let month = null;
		rota.weeks.forEach(function (week) {
			const label = monthLabel(week.weekStart);
			if (label !== month || body === null) {
				month = label;
				// One row group per month, so the month heads only its own weeks.
				body = document.createElement('tbody');
				table.appendChild(body);
				const band = document.createElement('tr');
				band.className = 'month';
				headerCell(band, label, 'rowgroup').colSpan = 3;
				body.appendChild(band);
			}
			const row = document.createElement('tr');
			const isThisWeek = week.weekStart === rota.thisWeek;
			if (isThisWeek) row.className = 'this-week';
			const weekHeading = headerCell(row, weekLabel(week.weekStart), 'row', 'week');
			if (isThisWeek) {
				const note = document.createElement('span');
				note.className = 'this-week-label';
				note.textContent = ' (' + thisWeekLabel + ')';
				weekHeading.appendChild(note);
			}
			cell(row, week.cleaning === null ? notPlanned : week.cleaning, week.cleaning === null ? 'blank' : '');
			cell(row, week.gardening === null ? notPlanned : week.gardening, week.gardening === null ? 'blank' : '');
			body.appendChild(row);
		});
		hide('clm-rota-loading');
		show('clm-rota-ready');
		announce('clm-rota-status', statusReady);
	}

	const config = document.getElementById('clm-rota-config');
	const endpoint = config ? config.getAttribute('data-endpoint') || '' : '';
	const notPlanned = (config && config.getAttribute('data-not-planned')) || 'Not planned yet';
	const thisWeekLabel = (config && config.getAttribute('data-this-week')) || 'this week';
	const statusLoading = (config && config.getAttribute('data-status-loading')) || 'Loading the rota…';
	const statusReady = (config && config.getAttribute('data-status-ready')) || 'Rota loaded.';
	const statusInvalid = (config && config.getAttribute('data-status-invalid')) || 'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.';
	const statusUnavailable = (config && config.getAttribute('data-status-unavailable')) || 'The rota could not be loaded right now. Check your connection and try again later.';
	const key = parseFragment(location.hash);
	const print = document.getElementById('clm-rota-print');
	if (print) print.addEventListener('click', function () { root.print(); });
	const retry = document.getElementById('clm-rota-retry');
	if (!key) {
		hide('clm-rota-loading');
		show('clm-rota-invalid');
		announce('clm-rota-alert', statusInvalid);
		return;
	}
	if (!endpoint || typeof fetch !== 'function') {
		hide('clm-rota-retry');
		hide('clm-rota-loading');
		show('clm-rota-unavailable');
		announce('clm-rota-alert', statusUnavailable);
		return;
	}
	let inFlight = false;
	function loadRota(isRetry) {
		if (inFlight) return;
		inFlight = true;
		if (retry) retry.disabled = true;
		fetch(endpoint, {
			method: 'POST',
			credentials: 'omit',
			cache: 'no-store',
			referrerPolicy: 'no-referrer',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify({ key: key })
		}).then(function (response) {
			if (response.status === 404) {
				inFlight = false;
				hide('clm-rota-loading');
				show('clm-rota-invalid');
				announce('clm-rota-alert', statusInvalid);
				if (isRetry) focusOn('clm-rota-invalid');
				return null;
			}
			if (!response.ok) throw new Error('unavailable');
			return response.json();
		}).then(function (raw) {
			if (raw !== null) {
				inFlight = false;
				render(parseRota(raw), notPlanned, thisWeekLabel, statusReady);
				if (isRetry) focusOn('clm-rota-ready');
			}
		}).catch(function () {
			inFlight = false;
			if (retry) retry.disabled = false;
			hide('clm-rota-loading');
			show('clm-rota-unavailable');
			announce('clm-rota-alert', statusUnavailable);
			if (isRetry && retry && typeof retry.focus === 'function') retry.focus();
		});
	}
	if (retry) {
		retry.addEventListener('click', function () {
			if (inFlight) return;
			retry.disabled = true;
			hide('clm-rota-unavailable');
			show('clm-rota-loading');
			announce('clm-rota-status', statusLoading);
			loadRota(true);
		});
	}
	loadRota(false);
})(typeof globalThis !== 'undefined' ? globalThis : this);
