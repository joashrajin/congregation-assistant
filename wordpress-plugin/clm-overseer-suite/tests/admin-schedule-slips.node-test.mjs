// WordPress console Meeting Schedule (assets/admin-app.js): the S-89 slips under a week.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const person = (firstName, lastName, hasMobileApp) => ({ id: `p-${firstName}`, firstName, lastName, gender: 'F', hasMobileApp });
const part = (id, partNumber, student) => ({
	id,
	partNumber,
	section: 'ministry',
	partType: 'conversation',
	title: `Conversation ${partNumber}`,
	duration: 3,
	requiresAssistant: false,
	delegated: false,
	assignments: student ? [{ id: `a-${id}`, role: 'student', classroom: 'main', participantId: student.id, participant: student }] : []
});

// It starts on the last Monday of November and meets in December.
const week = {
	id: 'week-1', weekDate: 'NOVEMBER 30-DECEMBER 6', weekStart: '2026-11-30', meetingDate: '2026-12-03',
	month: 12, year: 2026, bibleReading: 'ISAIAH 1', cancelled: false, classroomCount: 1
};

async function openWeek(t, parts, { share, canShare, authorize = () => json({ message: 'No.' }, 500), adminPost = null } = {}) {
	const copied = [];
	const page = startConsole(t, {
		module: 'schedule',
		caps: { clm_manage_meeting_program: true },
		siteDate: '2026-11-10',
		answer: (request) => {
			if (request.path === '/wp-admin/admin-post.php' && adminPost) return adminPost(request);
			if (request.path === 'exports/authorize') return authorize(request);
			if (request.path === 'weeks') return json({ weeks: [{ ...week, parts }] });
			if (request.path === 'weeks/week-1') return json({ ...week, parts });
			if (request.path === 'schedule/months') return json({ months: ['2026-11'] });
			if (request.path === 'groups') return json({ groups: [] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-11-10', scheduleArchivedMonths: [] });
			return json({ revisions: [], assignmentCount: 0, stateToken: null });
		}
	});
	const clipboard = { refuse: false, writeText: async (text) => { if (clipboard.refuse) throw new Error('blocked'); copied.push(text); } };
	Object.defineProperty(page.window.navigator, 'clipboard', { configurable: true, value: clipboard });
	if (share) Object.defineProperty(page.window.navigator, 'share', { configurable: true, value: share });
	if (canShare) Object.defineProperty(page.window.navigator, 'canShare', { configurable: true, value: canShare });
	await waitFor(() => page.hasButton('Assign people'), 'the month');
	page.button('Assign people').click();
	await waitFor(() => page.mount.querySelector('.clm-schedule-slips') !== null, 'the slips');
	const slips = page.mount.querySelector('.clm-schedule-slips');
	return { page, slips, copied, clipboard, status: () => slips.querySelector('[role="status"]').textContent };
}

test('Copy all copies the slips of assigned students, and shows the text when the clipboard is blocked', async (t) => {
	const { page, slips, copied, clipboard, status } = await openWeek(t, [
		part('one', 4, person('Amy', 'Student', true)),
		part('two', 5, person('Beth', 'Helper', false)),
		part('three', 6, null)
	]);
	const all = page.button('Copy all shown slips', slips);
	all.click();
	await waitFor(() => status() !== '', 'the result');
	assert.match(status(), /^Copied 2 slips\./);
	assert.equal(copied.length, 1);
	assert.ok(copied[0].includes('Name: Sis Amy Student') && copied[0].includes('Name: Sis Beth Helper'));
	assert.equal(copied[0].includes('________'), false, 'a part nobody has is left out');

	const box = slips.querySelector('#clm-schedule-slips-non-app');
	box.checked = true;
	box.dispatchEvent(new page.window.Event('change'));
	all.click();
	await waitFor(() => copied.length === 2, 'the second copy');
	assert.equal(copied[1].includes('Amy'), false);

	clipboard.refuse = true;
	const text = slips.querySelector('[aria-label="All shown S-89 slips"]');
	await waitFor(() => text.hidden, 'the text put away after the copy');
	all.click();
	await waitFor(() => status().includes('Automatic clipboard access was blocked'), 'what to do');
	assert.equal(text.hidden, false);
	assert.equal(page.document.activeElement, text);
	assert.ok(text.value.includes('Sis Beth Helper'));
});

test('a week without students says so instead of that everyone has the app', async (t) => {
	const { page, slips } = await openWeek(t, [part('one', 4, null)]);
	assert.equal(page.button('Copy all shown slips', slips).disabled, true);
	const box = slips.querySelector('#clm-schedule-slips-non-app');
	box.checked = true;
	box.dispatchEvent(new page.window.Event('change'));
	assert.equal(slips.querySelector('.clm-empty').textContent, 'No students are assigned in this week yet.');
});

test('a PDF is asked for in the month of the week\'s Monday', async (t) => {
	const { page, slips } = await openWeek(t, [part('one', 4, person('Amy', 'Student', true))]);
	page.button('Download PDF for Part 4: Conversation 4, Sis Amy Student', slips).click();
	await waitFor(() => page.requests.some(({ path }) => path === 'exports/authorize'), 'the request');
	const { body } = page.requests.find(({ path }) => path === 'exports/authorize');
	assert.deepEqual([body.month, body.year, body.weekId, body.partId, body.classroom], [11, 2026, 'week-1', 'one', 'main']);
});

test('submitAuthorizedExport accepts valid same-origin /admin-post.php authorization and rejects invalid endpoints or fields', async (t) => {
	let authorizedReply = {
		actionUrl: 'https://example.test/wp-admin/admin-post.php',
		fields: {
			action: 'clm_export',
			export_type: 'schedule-single-slip-pdf',
			month: 11,
			year: 2026,
			week_id: 'week-1',
			part_id: 'one',
			classroom: 'main',
			_wpnonce: 'nonce-123'
		}
	};
	const { page, slips } = await openWeek(t, [part('one', 4, person('Amy', 'Student', true))], {
		authorize: () => json(authorizedReply)
	});
	const slipStatus = () => [...slips.querySelectorAll('[role="status"]')].at(-1).textContent;
	const submitted = [];
	page.window.HTMLFormElement.prototype.submit = function submit() {
		const inputs = Object.fromEntries([...this.querySelectorAll('input[type="hidden"]')].map((el) => [el.name, el.value]));
		submitted.push({ action: this.action, method: this.method, hidden: this.hidden, inputs });
	};
	const downloadBtn = page.button('Download PDF for Part 4: Conversation 4, Sis Amy Student', slips);

	downloadBtn.click();
	await waitFor(() => submitted.length === 1 && !downloadBtn.disabled, 'valid form submit');
	assert.equal(submitted[0].action, 'https://example.test/wp-admin/admin-post.php');
	assert.equal(submitted[0].method, 'post');
	assert.equal(submitted[0].hidden, true);
	assert.deepEqual(submitted[0].inputs, {
		action: 'clm_export',
		export_type: 'schedule-single-slip-pdf',
		month: '11',
		year: '2026',
		week_id: 'week-1',
		part_id: 'one',
		classroom: 'main',
		_wpnonce: 'nonce-123'
	});

	for (const badUrl of [
		'https://evil.example/wp-admin/admin-post.php',
		'https://example.test/wp-admin/other.php',
		'https://example.test/wp-admin/admin-post.php?extra=1',
		'https://example.test/wp-admin/admin-post.php#frag'
	]) {
		authorizedReply = {
			actionUrl: badUrl,
			fields: { action: 'clm_export', _wpnonce: 'nonce-123' }
		};
		downloadBtn.click();
		await waitFor(() => !downloadBtn.disabled && slipStatus() === 'The export endpoint was not accepted.', `rejected endpoint ${badUrl}`);
		assert.equal(submitted.length, 1);
	}

	for (const badFields of [
		null,
		{ action: 'not_clm_export', _wpnonce: 'nonce-123' },
		{ action: 'clm_export', unexpected_field: '1', _wpnonce: 'nonce-123' }
	]) {
		authorizedReply = {
			actionUrl: 'https://example.test/wp-admin/admin-post.php',
			fields: badFields
		};
		downloadBtn.click();
		await waitFor(() => !downloadBtn.disabled && slipStatus() === 'The export authorization was not accepted.', 'rejected authorization fields');
		assert.equal(submitted.length, 1);
	}
});

test('fetchAuthorizedExportBlob validates endpoints and fields identically to submitAuthorizedExport', async (t) => {
	let authorizedReply = {
		actionUrl: 'https://example.test/wp-admin/admin-post.php',
		fields: {
			action: 'clm_export',
			export_type: 'schedule-single-slip-pdf',
			month: 11,
			year: 2026,
			week_id: 'week-1',
			part_id: 'one',
			classroom: 'main',
			_wpnonce: 'nonce-456'
		}
	};
	const shared = [];
	const adminPosts = [];
	const { page, slips } = await openWeek(t, [part('one', 4, person('Amy', 'Student', true))], {
		authorize: () => json(authorizedReply),
		adminPost: (request) => {
			adminPosts.push(request);
			return new Response(new Uint8Array([0x25, 0x50, 0x44, 0x46]), {
				status: 200,
				headers: {
					'Content-Type': 'application/pdf',
					'Content-Disposition': 'attachment; filename="S-89_part4.pdf"'
				}
			});
		},
		canShare: () => true,
		share: async (payload) => { shared.push(payload); }
	});
	const slipStatus = () => [...slips.querySelectorAll('[role="status"]')].at(-1).textContent;
	const shareBtn = page.button('Share slip for Part 4: Conversation 4, Sis Amy Student', slips);

	shareBtn.click();
	await waitFor(() => shared.length === 1 && !shareBtn.disabled, 'shared slip PDF');
	assert.equal(adminPosts.length, 1);
	assert.equal(adminPosts[0].method, 'POST');
	assert.equal(adminPosts[0].formData.action, 'clm_export');
	assert.equal(adminPosts[0].formData._wpnonce, 'nonce-456');
	assert.equal(shared[0].files[0].name, 'S-89_part4.pdf');

	authorizedReply = {
		actionUrl: 'https://evil.example/wp-admin/admin-post.php',
		fields: { action: 'clm_export', _wpnonce: 'nonce-456' }
	};
	shareBtn.click();
	await waitFor(() => !shareBtn.disabled && slipStatus() === 'The export endpoint was not accepted.', 'rejected share endpoint');
	assert.equal(adminPosts.length, 1);

	authorizedReply = {
		actionUrl: 'https://example.test/wp-admin/admin-post.php',
		fields: { action: 'clm_export', disallowed_param: 'x', _wpnonce: 'nonce-456' }
	};
	shareBtn.click();
	await waitFor(() => !shareBtn.disabled && slipStatus() === 'The export authorization was not accepted.', 'rejected share fields');
	assert.equal(adminPosts.length, 1);
});

