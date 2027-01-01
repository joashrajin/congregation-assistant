// WordPress console Notice Board (assets/admin-app.js, renderAnnouncements).
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractError, contractFixture, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

// WordPress keeps UTC; the page says the time where the reader is, here two hours later.
process.env.TZ = 'Africa/Johannesburg';

function notice(overrides = {}) {
	return {
		id: 'n-1', title: 'Accounts', body: 'The report was read.', category: 'accounts', isPinned: false, isStanding: false,
		audienceType: 'all', audienceGroupId: null, audienceLabel: 'All publishers', authorName: 'Sam', createdAt: '2026-12-01 09:00:00',
		updatedAt: null, revision: 'r-1', expiresAt: '2026-12-15 09:00:00', attachments: [], ...overrides
	};
}

function board(notices, extra = {}) {
	return {
		notices, groups: [{ id: 3, label: 'Group 3' }], categories: ['general', 'letters', 'accounts'],
		audienceTypes: ['all', 'elders', 'group'],
		limits: { titleMaxLength: 120, bodyMaxLength: 4000, minExpiryDays: 7, maxExpiryDays: 365, maxActive: 50 },
		attachmentsEnabled: true, attachmentsSetupMessage: '', maxAttachments: 3,
		attachmentMaxBytes: 8 * 1024 * 1024, attachmentMaxTotalBytes: 11 * 1024 * 1024, ...extra
	};
}

async function open(t, first, answer = () => null) {
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => (request.method === 'GET' && request.path === 'announcements' ? json(first) : answer(request))
	});
	await waitFor(() => page.hasButton('Post notice') || page.hasButton('Send for approval'), 'the notice board');
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	/** Chooses files in the form, as a person would. */
	const choose = (input, ...files) => {
		Object.defineProperty(input, 'files', { configurable: true, value: files });
		input.dispatchEvent(new page.window.Event('change'));
	};
	return { ...page, control, choose };
}

test('what is typed stays while the list below changes', async (t) => {
	const page = await open(t, board([notice(), notice({ id: 'n-2', title: 'A letter', category: 'letters' })]), (request) => {
		if (request.path === 'announcements/n-1/pin') return json(board([notice({ isPinned: true })]));
		return null;
	});
	page.set(page.control('title'), 'Half a title');
	page.set(page.control('body'), 'Half a text');
	page.button('Letters').click();
	assert.deepEqual([...page.mount.querySelectorAll('article h3')].map((item) => item.textContent), ['A letter']);
	page.button('All').click();
	page.button('Pin: Accounts').click();
	await waitFor(() => page.hasButton('Unpin: Accounts'), 'the pinned notice');
	assert.equal(page.control('title').value, 'Half a title');
	assert.equal(page.control('body').value, 'Half a text');

	// Correcting another notice puts the new one aside; Cancel brings it back.
	page.button('Edit: Accounts').click();
	assert.equal(page.control('title').value, 'Accounts');
	page.button('Cancel edit').click();
	assert.equal(page.control('title').value, 'Half a title');
});

test('correcting a notice keeps its end date unless a new one is chosen', async (t) => {
	const page = await open(t, board([notice({ audienceType: 'group', audienceGroupId: 9, audienceLabel: 'Group 9' })]), (request) => (
		request.method === 'PATCH' ? json(board([notice({ body: request.body.body })])) : null
	));
	page.button('Edit: Accounts').click();
	assert.equal(page.control('audienceGroupId').selectedOptions[0].textContent, 'Group 9', 'a closed group stays the audience');
	page.set(page.control('body'), 'The report was read out.');
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 1 && page.hasButton('Post notice'), 'the change');
	assert.deepEqual(page.writes()[0].body, {
		title: 'Accounts', body: 'The report was read out.', category: 'accounts', isStanding: false,
		audienceType: 'group', audienceGroupId: 9, revision: 'r-1'
	});

	page.button('Edit: Accounts').click();
	page.control('newExpiry').click();
	page.set(page.control('expiryDays'), '60');
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 2, 'the new end date');
	assert.equal(page.writes()[1].body.expiryDays, 60);
});

test('files go with the notice, within what one request can carry', async (t) => {
	const page = await open(t, board([]), (request) => (request.method === 'POST' ? json(board([notice()])) : null));
	const { File } = page.window;
	const file = (name, size) => new File([new Uint8Array(size)], name, { type: 'application/pdf' });
	const picker = page.mount.querySelector('input[type="file"]');
	page.set(page.control('title'), 'Letter');
	page.set(page.control('body'), 'Please read');
	page.choose(picker, new File(['%PDF'], 'letter.pdf', { type: 'application/pdf' }), file('big.pdf', 6 * 1024 * 1024));
	page.choose(picker, file('too-much.pdf', 6 * 1024 * 1024));
	// Post waits for the files still being read.
	page.button('Post notice').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	assert.deepEqual(page.writes()[0].body.attachments.map((item) => item.fileName), ['letter.pdf', 'big.pdf']);
	assert.equal(page.writes()[0].body.attachments[0].contentBase64, Buffer.from('%PDF').toString('base64'));
	assert.equal(page.writes()[0].body.expiryDays, 30);
	await waitFor(() => page.control('title').value === '', 'an empty form');
});

test('Turn off and removing a file ask first', async (t) => {
	const file = { id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: 2048 };
	const page = await open(t, board([notice({ attachments: [file] })]), (request) => (
		request.method === 'DELETE' ? json(board([notice()])) : json(board([]))
	));
	page.answerConfirm(false);
	page.button('Turn off: Accounts').click();
	page.button('Remove: Letter.pdf').click();
	await waitFor(() => page.confirms.length === 2, 'both questions');
	assert.equal(page.writes().length, 0);
	page.answerConfirm(true);
	page.button('Remove: Letter.pdf').click();
	await waitFor(() => !page.hasButton('Remove: Letter.pdf'), 'the file to go');
	page.button('Turn off: Accounts').click();
	await waitFor(() => page.mount.textContent.includes('No notices are showing.'), 'the notice to go');
	assert.deepEqual(page.writes().map((request) => `${request.method} ${request.path}`), ['DELETE announcements/n-1/attachments/f-1', 'POST announcements/n-1/turn-off']);
});

test('a pin set while the notice is being corrected is not undone by saving', async (t) => {
	let pinned = false;
	const page = await open(t, board([notice()]), (request) => {
		if (request.path === 'announcements/n-1/pin') pinned = request.body.pinned;
		return json(board([notice({ isPinned: pinned })]));
	});
	page.button('Edit: Accounts').click();
	page.set(page.control('body'), 'The report was read out.');
	page.button('Pin: Accounts').click();
	await waitFor(() => page.hasButton('Unpin: Accounts'), 'the pinned notice');
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 2 && page.hasButton('Post notice'), 'the change');
	assert.equal('isPinned' in page.writes()[1].body, false, 'nobody touched the box');
	assert.equal(page.writes()[1].body.body, 'The report was read out.');

	page.button('Edit: Accounts').click();
	assert.equal(page.control('isPinned').checked, true);
	page.control('isPinned').click();
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 3, 'the second change');
	assert.equal(page.writes()[2].body.isPinned, false);
});

test('the page waits while a notice is sent, so nothing typed or opened meanwhile is lost', async (t) => {
	const elder = { canPost: false, proposals: { waiting: [], answered: [] } };
	for (const [press, opened, extra, busy, done] of [
		['Save changes', 'Edit: Accounts', {}, 'Saving…', 'Notice updated.'],
		['Post notice', null, {}, 'Saving…', 'Notice posted on the notice board.'],
		['Send for approval', null, elder, 'Sending…', 'Sent for approval.']
	]) {
		const answers = [];
		const page = await open(t, board([notice()], extra), () => new Promise((resolve) => { answers.push(resolve); }));
		if (opened) page.button(opened).click();
		page.set(page.control('title'), 'Accounts');
		page.set(page.control('body'), 'First.');
		const form = page.control('title').closest('form');
		const another = page.button(extra.canPost === false ? 'Change: Accounts' : 'Edit: Accounts');
		// jsdom does not keep a click out of an inert part, so the parts themselves are asked.
		const locked = (control) => {
			for (let node = control; node; node = node.parentElement) if (node.inert === true) return true;
			return false;
		};
		assert.equal(locked(form), false, press);
		page.button(press).click();
		await waitFor(() => answers.length === 1, `${press}: the save`);
		assert.ok(page.hasButton(busy), press);
		assert.deepEqual([locked(form), locked(another)], [true, true], press);

		// After a refusal the same form can be used again, with its words.
		answers[0](restError('clm_invalid', 'That was refused.', 400));
		await waitFor(() => page.hasButton(press), `${press}: the form again`);
		assert.ok(page.document.body.textContent.includes('That was refused.'), press);
		assert.deepEqual([locked(form), locked(another)], [false, false], press);
		assert.equal(page.control('title').closest('form'), form, press);
		assert.equal(page.control('body').value, 'First.', press);

		page.button(press).click();
		await waitFor(() => answers.length === 2, `${press}: the second try`);
		assert.equal(locked(form), true, press);
		answers[1](json(board([notice()], extra)));
		await waitFor(() => page.document.body.textContent.includes(done) && !locked(page.control('title')), `${press}: ${done}`);
		assert.equal(page.control('body').value, '', press);
	}
});

test('a notice someone else changed is not saved over, and opens as it is now', async (t) => {
	const file = { id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: 2048 };
	const now = notice({ audienceType: 'elders', audienceLabel: 'Elders', revision: 'r-2', attachments: [file] });
	const refusal = 'Someone changed this notice after you opened it, so nothing was saved.';
	let changed = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(board([changed ? now : notice()]));
			if (request.body.revision === 'r-2') return json(board([now]));
			changed = true;
			return restError('clm_stale_row', refusal, 409);
		}
	});
	await waitFor(() => page.hasButton('Edit: Accounts'), 'the notice board');
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	page.button('Edit: Accounts').click();
	page.set(control('body'), 'The report was read out.');
	page.button('Save changes').click();
	await waitFor(() => page.document.body.textContent.includes(refusal), 'the refusal');
	assert.ok(page.mount.querySelector('article').textContent.includes('Elders'), 'the list shows who sees it now');
	assert.equal(control('body').value, 'The report was read out.', 'what was typed stays');

	// Opened again it is on the notice as it is now, which stands above the words.
	page.button('Edit: Accounts').click();
	assert.match(page.mount.querySelector('form').textContent, /Compare the two before you save it\..*The notice now.*Elders/s);
	assert.equal(control('body').value, 'The report was read out.');
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	assert.deepEqual([page.writes()[1].body.revision, page.writes()[1].body.body], ['r-2', 'The report was read out.']);
});

test('a form with nothing typed in it, or after a refused file, opens the notice as it is now', async (t) => {
	const other = notice({ id: 'n-2', title: 'Letter' });
	const now = notice({ audienceType: 'elders', audienceLabel: 'Elders', body: 'New words', revision: 'r-2' });
	const later = notice({ audienceType: 'elders', audienceLabel: 'Elders', body: 'Newer words', revision: 'r-3' });
	let refused = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(board(refused ? [later, other] : [notice(), other]));
			if (request.path.endsWith('/attachments')) {
				refused = true;
				return restError('clm_stale_row', 'Someone changed this notice.', 409);
			}
			return json(board([now, other]));
		}
	});
	await waitFor(() => page.hasButton('Edit: Accounts'), 'the notice board');
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	page.button('Edit: Accounts').click();
	page.button('Edit: Letter').click();
	page.set(control('body'), 'Corrected');
	page.button('Save changes').click();
	await waitFor(() => page.mount.textContent.includes('New words'), 'the list with the other change');
	page.button('Edit: Accounts').click();
	assert.deepEqual([control('body').value, control('audienceType').value], ['New words', 'elders']);

	page.set(control('body'), 'Half a correction');
	page.button('Edit: Letter').click();
	page.button('Edit: Accounts').click();
	assert.equal(control('body').value, 'Half a correction', 'what is typed stays');
	const picker = page.mount.querySelector('article input[type="file"]');
	Object.defineProperty(picker, 'files', { configurable: true, value: [new page.window.File(['%PDF'], 'letter.pdf', { type: 'application/pdf' })] });
	picker.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	await waitFor(() => page.document.body.textContent.includes('Someone changed this notice.'), 'the refusal');
	page.button('Edit: Accounts').click();
	assert.equal(control('body').value, 'Half a correction');
	assert.match(page.mount.querySelector('form .clm-notice-version').textContent, /Newer words/);
});

test('what is typed for a notice that goes meanwhile stays, as a new notice', async (t) => {
	let gone = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(board(gone ? [] : [notice(), notice({ id: 'n-2', title: 'Letter' })]));
			if (request.path === 'announcements') return json(board([]), 201);
			gone = true;
			return restError('clm_not_found', 'That notice is no longer showing.', 404);
		}
	});
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	const form = () => page.mount.querySelector('form').textContent;
	await waitFor(() => page.hasButton('Edit: Accounts'), 'the notice board');
	page.button('Edit: Letter').click();
	page.button('Edit: Accounts').click();
	page.set(control('title'), 'Accounts for May');
	page.button('Save changes').click();
	await waitFor(() => page.document.body.textContent.includes('That notice is no longer showing.'), 'the refusal');
	assert.match(form(), /Post a notice.*The notice you were editing is no longer on the board, so this is a new notice now\./s);
	assert.equal(control('title').value, 'Accounts for May');
	page.answerConfirm(false);
	page.button('Delete this text').click();
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the question');
	assert.equal(page.confirms[0], 'The notice is no longer on the board, so its text is only in this form.');
	page.button('Post notice').click();
	await waitFor(() => page.writes().length === 2, 'the new notice');
	assert.deepEqual([page.writes()[1].path, page.writes()[1].body.title], ['announcements', 'Accounts for May']);
	await waitFor(() => control('title').value === '', 'an empty form');
	assert.doesNotMatch(form(), /no longer on the board/);
});

test('a pin that was sent once is sent again after a lost answer', async (t) => {
	let answers = false;
	const page = await open(t, board([notice()]), () => {
		if (answers) return json(board([notice()]));
		throw new TypeError('Failed to fetch');
	});
	page.button('Edit: Accounts').click();
	page.control('isPinned').click();
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 1 && !page.button('Save changes').disabled, 'the lost answer');
	page.control('isPinned').click();
	answers = true;
	page.button('Save changes').click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	assert.deepEqual(page.writes().map((request) => request.body.isPinned), [true, false]);
});

test('a file names the notice it was added to', async (t) => {
	const page = await open(t, board([notice()]), (request) => (request.method === 'POST' ? json(board([notice()]), 201) : null));
	const picker = page.mount.querySelector('article input[type="file"]');
	page.choose(picker, new page.window.File(['%PDF'], 'letter.pdf', { type: 'application/pdf' }));
	await waitFor(() => page.writes().length === 1, 'the file');
	assert.deepEqual(page.writes()[0].body, {
		fileName: 'letter.pdf', mimeType: 'application/pdf', contentBase64: Buffer.from('%PDF').toString('base64'), revision: 'r-1'
	});
});

test('days out of range do not stop a notice that has no end date', async (t) => {
	const page = await open(t, board([]), (request) => (request.method === 'POST' ? json(board([notice({ isStanding: true })])) : null));
	page.set(page.control('title'), 'Standing');
	page.set(page.control('body'), 'Always here');
	page.set(page.control('expiryDays'), '3');
	page.button('Post notice').click();
	assert.equal(page.writes().length, 0, 'the browser asks for days in range while they count');
	page.control('isStanding').click();
	page.button('Post notice').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	assert.equal(page.writes()[0].body.isStanding, true);
	assert.equal('expiryDays' in page.writes()[0].body, false);
});

test('leaving asks first while something typed is not posted', async (t) => {
	const page = await open(t, board([notice()]), (request) => (request.method === 'POST' ? json(board([notice()])) : null));
	const asks = () => {
		const event = new page.window.Event('beforeunload', { cancelable: true });
		page.window.dispatchEvent(event);
		return event.defaultPrevented;
	};
	assert.equal(asks(), false, 'nothing typed yet');
	page.set(page.control('title'), 'Letter');
	page.set(page.control('body'), 'Please read');
	assert.equal(asks(), true);
	page.button('Post notice').click();
	await waitFor(() => page.control('title').value === '', 'an empty form');
	assert.equal(asks(), false, 'it was posted');

	page.button('Edit: Accounts').click();
	page.set(page.control('body'), 'The report was read out.');
	assert.equal(asks(), true);
	page.button('Cancel edit').click();
	await waitFor(() => !asks(), 'the correction was given up');
	assert.equal(page.confirms.at(-1), 'Your edits to this notice have not been saved.');
});

test('an attachment download uses fetch without disabling the unsaved-draft guard, and handles 403 errors inline', async (t) => {
	const file = { id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: 2048 };
	let downloadStatus = 403;
	const page = await open(t, board([notice({ attachments: [{ ...file, download: {
		method: 'POST', action: '/wp-admin/admin-post.php',
		fields: { action: 'clm_announcement_attachment_download', announcement_id: 'n-1', media_id: 'f-1', _wpnonce: 'abc' }
	} }] })]), (request) => {
		if (request.path === '/wp-admin/admin-post.php') {
			if (downloadStatus === 0) throw new TypeError('Failed to fetch');
			if (downloadStatus === 403) {
				return new Response('<!doctype html><html><body>Attachment unavailable</body></html>', {
					status: 403,
					headers: { 'Content-Type': 'text/html; charset=utf-8' }
				});
			}
			return new Response('%PDF-1.7 letter', {
				status: 200,
				headers: {
					'Content-Type': 'application/pdf',
					'Content-Disposition': 'attachment; filename="Letter.pdf"; filename*=UTF-8\'\'Letter.pdf'
				}
			});
		}
		return request.method === 'POST' ? json(board([notice()])) : null;
	});
	const asks = () => {
		const event = new page.window.Event('beforeunload', { cancelable: true });
		page.window.dispatchEvent(event);
		return event.defaultPrevented;
	};
	const createdUrls = [];
	const revokedUrls = [];
	const clickedDownloads = [];
	page.window.URL.createObjectURL = (blob) => {
		const url = `blob:https://example.test/att-${createdUrls.length + 1}`;
		createdUrls.push({ url, blob });
		return url;
	};
	page.window.URL.revokeObjectURL = (url) => {
		revokedUrls.push(url);
	};
	page.window.HTMLAnchorElement.prototype.click = function click() {
		clickedDownloads.push({ href: this.getAttribute('href'), download: this.getAttribute('download') });
	};
	let formSubmitted = false;
	page.window.HTMLFormElement.prototype.submit = function submit() { formSubmitted = true; };

	page.set(page.control('title'), 'Letter');
	page.set(page.control('body'), 'Please read');
	assert.equal(asks(), true);

	// HTTP 403 wp_die() HTML shows an inline error, keeps the draft, and never triggers a download or navigation.
	page.button('Download: Letter.pdf').click();
	await waitFor(() => page.document.body.textContent.includes('This notice attachment could not be downloaded.'), 'the inline download error');
	assert.equal(formSubmitted, false, 'no top-level form submission');
	assert.equal(clickedDownloads.length, 0);
	assert.equal(page.document.body.textContent.includes('The download has started.'), false);
	assert.equal(page.control('title').value, 'Letter', 'typed draft title stays');
	assert.equal(page.control('body').value, 'Please read', 'typed draft body stays');
	assert.equal(asks(), true, 'beforeunload guard stays active');

	// Without a connection the page says so itself, not in the browser's words.
	downloadStatus = 0;
	page.button('Download: Letter.pdf').click();
	await waitFor(() => page.document.body.textContent.includes('This device is offline or could not reach WordPress.'), 'the offline download error');
	assert.equal(page.document.body.textContent.includes('Failed to fetch'), false);
	assert.equal(clickedDownloads.length, 0);

	// A valid 200 attachment response fetches via FormData, triggers an object URL download, revokes it, and keeps the draft guard active.
	downloadStatus = 200;
	page.button('Download: Letter.pdf').click();
	await waitFor(() => clickedDownloads.length === 1 && page.document.body.textContent.includes('The download has started.'), 'the blob download');
	const downloadReq = page.requests.filter((request) => request.path === '/wp-admin/admin-post.php').at(-1);
	assert.equal(downloadReq.method, 'POST');
	assert.equal(downloadReq.credentials, 'same-origin');
	assert.deepEqual(downloadReq.formData, {
		action: 'clm_announcement_attachment_download',
		announcement_id: 'n-1',
		media_id: 'f-1',
		_wpnonce: 'abc'
	});
	assert.deepEqual(clickedDownloads, [{ href: 'blob:https://example.test/att-1', download: 'Letter.pdf' }]);
	assert.equal(formSubmitted, false);
	assert.equal(asks(), true, 'beforeunload guard stays active during and after fetch download');
	await waitFor(() => revokedUrls.includes('blob:https://example.test/att-1'), 'object URL revocation');

	const oldBody = page.control('body');
	page.button('Post notice').click();
	await waitFor(() => page.control('title').value === '', 'an empty form');
	oldBody.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	assert.equal(asks(), false);
});

test('removing staged attachments moves focus to the next Remove button, previous Remove button, then file input', async (t) => {
	const page = await open(t, board([]));
	const { File } = page.window;
	const picker = page.mount.querySelector('input[type="file"]');
	page.choose(
		picker,
		new File(['%PDF-1'], 'first.pdf', { type: 'application/pdf' }),
		new File(['%PDF-2'], 'second.pdf', { type: 'application/pdf' }),
		new File(['%PDF-3'], 'third.pdf', { type: 'application/pdf' })
	);
	await waitFor(() => page.hasButton('Remove: third.pdf'), 'all three staged files');

	// Remove middle file -> focus moves to the next remaining Remove button (third.pdf).
	const removeSecond = page.button('Remove: second.pdf');
	removeSecond.focus();
	removeSecond.click();
	assert.equal(page.document.activeElement, page.button('Remove: third.pdf'));

	// Remove last file -> focus moves to the previous Remove button (first.pdf).
	const removeThird = page.button('Remove: third.pdf');
	removeThird.click();
	assert.equal(page.document.activeElement, page.button('Remove: first.pdf'));

	// Remove final file -> focus moves to the file input, never document.body.
	const removeFirst = page.button('Remove: first.pdf');
	removeFirst.click();
	assert.equal(page.document.activeElement, picker);
});

test('activating Cancel edit restores focus to the originating Edit button or composer title input', async (t) => {
	const page = await open(t, board([
		notice({ id: 'n-1', title: 'Accounts', category: 'accounts' }),
		notice({ id: 'n-2', title: 'A letter', category: 'letters' })
	]));

	// When the originating notice card is visible, Cancel edit returns focus to its Edit button.
	page.button('Edit: Accounts').click();
	const cancelEdit = page.button('Cancel edit');
	cancelEdit.focus();
	cancelEdit.click();
	assert.equal(page.document.activeElement, page.button('Edit: Accounts'));

	// When the originating notice card is filtered out, Cancel edit moves focus to the composer title input.
	page.button('Edit: Accounts').click();
	page.button('Letters').click();
	assert.equal(page.hasButton('Edit: Accounts'), false);
	const cancelEditHiddenCard = page.button('Cancel edit');
	cancelEditHiddenCard.focus();
	cancelEditHiddenCard.click();
	assert.equal(page.document.activeElement, page.control('title'));
	assert.notEqual(page.document.activeElement, page.document.body);
});

// Notices that wait for approval: contracts/fixtures/mobile-notice-proposals-v1.json, which
// GET /announcements answers under `proposals`.
const contract = contractFixture('mobile-notice-proposals-v1.json');
const SEND = 'announcements/proposals';
const [ELDERS_NEW, ELDERS_CHANGE] = contract.approver.waiting;
/** The notice that ELDERS_CHANGE is for, as the board has it. */
const letter = (overrides = {}) => notice({
	...ELDERS_CHANGE.current, id: 'notice-1', revision: contract.elder.notices[0].revision, ...overrides
});
/** The page of the Service Overseer, who sends notices for approval. */
const elderBoard = (notices, waiting = [], extra = {}) => board(notices, {
	canPost: false, categories: ['general', 'letters', 'schedules'], proposals: { ...contract.elder, waiting, answered: [] }, ...extra
});
const approverBoard = (notices, proposals = contract.approver) => board(notices, { canPost: true, proposals });
const mine = (item) => ({ ...item, mine: true });
const waiting = (page) => page.mount.querySelector('.clm-notice-proposals');
const said = (page, type) => page.mount.querySelector(`[data-clm-notice-type="${type}"] p`)?.textContent;
const refusal = (key, message) => contractError({ [contract.errors[key].code]: contract.errors[key].status }, contract.errors[key].code, message);

test('the Service Overseer sends a notice for approval, without a pin or Turn off', async (t) => {
	const file = { id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: 2048, download: {} };
	const page = await open(t, elderBoard([letter({ attachments: [file] })]), (request) => (
		json(elderBoard([letter()], [{ ...ELDERS_NEW, ...request.body, authorName: 'Test Overseer', mine: true }]), 201)
	));
	assert.equal(page.mount.querySelector('form h2').textContent, 'Write a notice');
	assert.match(page.mount.querySelector('form').textContent, /The coordinator or secretary reads it first\. Until then only you and they can see it\./);
	assert.equal(page.mount.querySelector('form').textContent.includes('stays as it is'), false);
	assert.equal(page.control('isPinned'), null);
	assert.equal(page.mount.textContent.includes('Service Overseer'), false, 'the page does not say who posts at once');
	assert.deepEqual([...page.mount.querySelectorAll('article button')].map((item) => item.textContent), ['Download', 'Change'], 'the document first');
	assert.equal(waiting(page).hidden, true, 'nothing waits yet');

	page.set(page.control('title'), 'Hall cleaning');
	page.set(page.control('body'), 'We clean the hall on Saturday at 9:00.');
	page.set(page.control('category'), 'letters');
	page.set(page.control('audienceType'), 'group');
	page.set(page.control('expiryDays'), '14');
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1 && !waiting(page).hidden, 'the notice to wait');
	const { id, ...sent } = page.writes()[0].body;
	assert.equal(`${page.writes()[0].method} ${page.writes()[0].path}`, `POST ${SEND}`);
	assert.match(id, /^[A-Za-z0-9_-]{16,64}$/);
	assert.deepEqual(sent, {
		title: 'Hall cleaning', body: 'We clean the hall on Saturday at 9:00.', category: 'letters', isStanding: false,
		audienceType: 'group', audienceGroupId: 3, expiryDays: 14
	});
	assert.equal(said(page, 'success'), 'Sent for approval.');
	assert.equal(page.control('title').value, '', 'an empty form');
	assert.match(waiting(page).textContent, /Waiting for approval.*Hall cleaning.*14 days from the day it is approved/s);
	assert.deepEqual([...waiting(page).querySelectorAll('button')].map((item) => item.textContent), ['Take back']);
});

test('a change is sent with the end date kept, and again under the same ID after a lost answer', async (t) => {
	let answers = false;
	const page = await open(t, elderBoard([letter()]), () => {
		if (answers) return json(elderBoard([letter()], [mine(ELDERS_CHANGE)]), 201);
		throw new TypeError('Failed to fetch');
	});
	page.button('Change: Letter from the branch').click();
	assert.match(page.mount.querySelector('form').textContent, /Until then only you and they can see it\. The notice stays as it is until your change is approved\./);
	assert.equal(page.control('keepExpiry').checked, true);
	assert.equal(page.control('expiryDays').disabled, true);
	page.set(page.control('body'), 'Please read the letter by Sunday.');
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1 && !page.button('Send for approval').disabled, 'the lost answer');
	assert.equal(page.control('body').value, 'Please read the letter by Sunday.');
	answers = true;
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2 && !waiting(page).hidden, 'the second try');
	assert.deepEqual(page.writes()[1].body, page.writes()[0].body);
	assert.deepEqual({ ...page.writes()[0].body, id: contract.sendChange.id }, contract.sendChange);
	assert.deepEqual([...Object.keys(page.writes()[0].body), 'revises', 'attachments'].sort(), [...contract.routes.send.bodyKeys].sort());
	assert.equal(page.hasButton('Change: Letter from the branch'), false, 'one change to a notice waits at a time');
	assert.match(page.mount.textContent, /Your change waits for approval\./);
});

test('a change can give the notice other days, or no end', async (t) => {
	const page = await open(t, elderBoard([letter()]), () => json(elderBoard([letter()]), 201));
	const send = async (count) => {
		page.button('Send for approval').click();
		await waitFor(() => page.writes().length === count && page.mount.querySelector('form h2').textContent === 'Write a notice', 'the change');
		return [page.writes()[count - 1].body.isStanding, page.writes()[count - 1].body.expiryDays];
	};
	page.button('Change: Letter from the branch').click();
	page.control('keepExpiry').click();
	page.set(page.control('expiryDays'), '60');
	assert.deepEqual(await send(1), [false, 60]);
	page.button('Change: Letter from the branch').click();
	page.control('isStanding').click();
	assert.deepEqual(await send(2), [true, null]);
});

test('a refused notice keeps its text, and gets a new ID only once the first one no longer waits', async (t) => {
	const exists = 'This notice was already sent for approval, with other words.';
	let arrived = null;
	let lost = true;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.path.endsWith('/withdraw')) {
				arrived = null;
				return json(elderBoard([]));
			}
			if (request.method === 'GET') return json(elderBoard([], arrived ? [arrived] : []));
			if (lost) {
				lost = false;
				arrived = { ...mine(ELDERS_NEW), id: request.body.id, title: request.body.title };
				throw new TypeError('Failed to fetch');
			}
			if (arrived) return refusal('sameIdOtherWords', exists);
			return json(elderBoard([]), 201);
		}
	});
	await waitFor(() => page.hasButton('Send for approval'), 'the notice board');
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	const send = async (count) => {
		page.button('Send for approval').click();
		await waitFor(() => page.writes().filter((request) => request.path === SEND).length === count && page.hasButton('Send for approval'), `try ${count}`);
	};
	page.set(control('title'), 'First words');
	page.set(control('body'), 'Text');
	await send(1);
	page.set(control('title'), 'Other words');
	await send(2);
	await waitFor(() => page.mount.textContent.includes(exists), 'the refusal');
	assert.equal(control('title').value, 'Other words');
	assert.ok(page.hasButton('Take back: First words'), 'the page shows the one that did arrive');
	await send(3);
	const ids = () => page.writes().filter((request) => request.path === SEND).map((request) => request.body.id);
	assert.equal(new Set(ids()).size, 1, 'it still waits, so a second one is not made of it');

	// Taking it back opens its words apart; the newer ones are there again after them.
	page.button('Take back: First words').click();
	await waitFor(() => control('title').value === 'First words', 'the words taken back');
	page.button('Delete this text').click();
	await waitFor(() => control('title').value === 'Other words', 'the newer words');
	await send(4);
	assert.notEqual(ids()[3], ids()[0]);
});

test('what is taken back is in the form again, and nothing typed is lost', async (t) => {
	const page = await open(t, elderBoard([letter()], [mine(ELDERS_NEW)], { groups: [] }), (request) => (
		json(elderBoard([letter()]), request.path === SEND ? 201 : 200)
	));
	const asks = () => {
		const event = new page.window.Event('beforeunload', { cancelable: true });
		page.window.dispatchEvent(event);
		return event.defaultPrevented;
	};
	page.set(page.control('title'), 'Half a title');
	page.button('Take back: Hall cleaning').click();
	await waitFor(() => page.control('title').value === 'Hall cleaning', 'the words taken back');
	assert.deepEqual(page.writes().map((request) => `${request.method} ${request.path}`), [`POST ${SEND}/${ELDERS_NEW.id}/withdraw`]);
	assert.equal(waiting(page).hidden, true);
	assert.equal(page.document.activeElement, page.control('title'));
	assert.equal(said(page, 'success'), 'Taken back. The text is in the form.');
	assert.equal(page.control('expiryDays').value, '14');
	assert.equal(page.control('audienceGroupId').selectedOptions[0].textContent, 'Group 3');

	// Changing a notice puts it aside; Cancel brings it back.
	page.button('Change: Letter from the branch').click();
	page.button('Cancel change').click();
	assert.equal(page.control('title').value, 'Hall cleaning');
	page.answerConfirm(false);
	page.button('Delete this text').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.equal(page.control('title').value, 'Hall cleaning');
	page.button('Send for approval').click();
	await waitFor(() => page.control('title').value === 'Half a title', 'the form that was put aside');
	const { id, ...sent } = page.writes()[1].body;
	assert.notEqual(id, ELDERS_NEW.id, 'it is sent as another one');
	assert.deepEqual({ ...sent, id: contract.sendNew.id }, contract.sendNew);
	assert.equal(asks(), true, 'the first form holds something typed');
	page.set(page.control('title'), 'Another');
	page.set(page.control('body'), 'Text');
	page.button('Send for approval').click();
	await waitFor(() => page.control('title').value === '', 'an empty form');
	assert.equal(asks(), false);
});

test('the words are in the form also when only the answer to "Take back" was lost', async (t) => {
	let reads = 0;
	let arrived = true;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method !== 'GET') return restError('clm_server_error', 'The host did not answer.', 502);
			reads += 1;
			return json(elderBoard([letter()], reads > 1 && arrived ? [] : [mine(ELDERS_NEW)]));
		}
	});
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	await waitFor(() => page.hasButton('Take back: Hall cleaning'), 'the notice');
	arrived = false;
	page.button('Take back: Hall cleaning').click();
	await waitFor(() => said(page, 'error') === 'The host did not answer.', 'the refusal');
	await waitFor(() => reads === 2, 'the list again');
	assert.equal(page.hasButton('Take back: Hall cleaning'), true, 'it still waits');
	assert.equal(control('title').value, '');

	arrived = true;
	page.button('Take back: Hall cleaning').click();
	await waitFor(() => control('title').value === 'Hall cleaning', 'the words taken back');
	assert.equal(control('body').value, ELDERS_NEW.body);
	assert.equal(said(page, 'success'), 'Taken back. The text is in the form.');
	assert.equal(waiting(page).hidden, true);
});

test('a change taken back opens on the notice as it is now, or as a new notice when that is gone', async (t) => {
	const outdated = { ...mine(ELDERS_CHANGE), outdated: true };
	const now = letter({ body: 'Someone else’s words', revision: 'r-now' });
	const page = await open(t, elderBoard([now], [outdated]), (request) => json(elderBoard([now]), request.path === SEND ? 201 : 200));
	assert.match(waiting(page).textContent, /The notice was changed or taken down after this was written, so it can’t be approved any more\./);
	page.button('Take back: Letter from the branch').click();
	await waitFor(() => page.hasButton('Delete this text'), 'the words taken back');
	assert.match(said(page, 'success'), /The notice was changed after you wrote it/);
	assert.equal(page.mount.querySelector('form h2').textContent, 'Change a notice');
	assert.equal(page.control('body').value, ELDERS_CHANGE.body);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the change');
	assert.deepEqual([page.writes()[1].body.noticeId, page.writes()[1].body.revision], ['notice-1', 'r-now']);

	const gone = await open(t, elderBoard([], [{ ...outdated, current: null }]), (request) => json(elderBoard([]), request.path === SEND ? 201 : 200));
	gone.button('Take back: Letter from the branch').click();
	await waitFor(() => gone.hasButton('Delete this text'), 'the words taken back');
	assert.match(said(gone, 'success'), /no longer on the board/);
	const leaving = new gone.window.Event('beforeunload', { cancelable: true });
	gone.window.dispatchEvent(leaving);
	assert.equal(leaving.defaultPrevented, true, 'these words are only in the form');
	assert.equal(gone.mount.querySelector('form h2').textContent, 'Write a notice');
	gone.button('Send for approval').click();
	await waitFor(() => gone.writes().length === 2, 'the notice');
	assert.equal('noticeId' in gone.writes()[1].body, false);
	assert.equal(gone.writes()[1].body.expiryDays, 30, 'a new notice needs days of its own');
});

test('a change taken back is made on the notice as the page shows it after a refusal', async (t) => {
	const words = 'Someone changed this notice after you opened it, so nothing was saved.';
	let changed = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(elderBoard([letter(changed ? { revision: 'r-2' } : {})], changed ? [] : [mine(ELDERS_CHANGE)]));
			if (request.path !== SEND) return json(elderBoard([letter()]));
			if (request.body.revision === 'r-2') return json(elderBoard([letter({ revision: 'r-2' })]), 201);
			changed = true;
			return refusal('noticeChanged', words);
		}
	});
	await waitFor(() => page.hasButton('Take back: Letter from the branch'), 'the change');
	page.button('Take back: Letter from the branch').click();
	await waitFor(() => page.hasButton('Delete this text'), 'the words taken back');
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'error') === words, 'the refusal');
	assert.equal(page.mount.querySelector('[name="body"]').value, ELDERS_CHANGE.body);
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'success') === 'Sent for approval.', 'the second try');
	const [first, second] = page.writes().filter((request) => request.path === SEND).map((request) => request.body);
	assert.deepEqual([first.revision, second.revision], [letter().revision, 'r-2']);
	assert.notEqual(first.id, second.id);
});

test('who approves sees what waits, with the changed fields of a change marked', async (t) => {
	const page = await open(t, approverBoard([letter()]), (request) => (request.path.endsWith('/pin')
		? json(approverBoard([letter({ isPinned: true })]))
		: json(approverBoard([letter({ isPinned: true })], { ...contract.approver, waiting: [ELDERS_CHANGE] }))));
	const [first, change] = waiting(page).querySelectorAll('article');
	assert.ok(waiting(page).compareDocumentPosition(page.mount.querySelector('form')) & page.window.Node.DOCUMENT_POSITION_FOLLOWING);
	assert.match(first.textContent, /New notice.*Schedules.*Group 3.*Hall cleaning.*By Eli Elder.*14 days from the day it is approved.*We clean the hall on Saturday at 9:00\.\nBring gloves\./s);
	assert.deepEqual([...change.querySelectorAll('h4')].map((item) => item.textContent), ['Now', 'After the change']);
	const [now, after] = [...change.querySelectorAll('dl')].map((list) => [...list.children].map((row) => [row.className, row.querySelector('dt').textContent, row.querySelector('dd').textContent]));
	assert.deepEqual(now, [
		['', 'Title', 'Letter from the branch'], ['', 'Category', 'Letters'], ['', 'Audience', 'Elders'],
		['', 'How long', 'Until 24 Jan 2030, 11:00'], ['', 'Text', 'Please read the letter.\nIt is about the convention.']
	]);
	assert.deepEqual(after, [...now.slice(0, 4), ['is-changed', 'Text Changed', 'Please read the letter by Sunday.']]);
	assert.deepEqual([...waiting(page).querySelectorAll('button')].map((item) => item.textContent), ['Approve', 'Not approved', 'Approve', 'Not approved']);

	// Folded, and a filter below does not fold it in again.
	const answered = waiting(page).querySelector('details');
	assert.equal(answered.open, false);
	assert.equal(answered.querySelector('summary').textContent, 'Answered in the last 30 days (3)');
	const [lifts, , coffee] = answered.querySelectorAll('li');
	assert.match(lifts.textContent, /^Convention liftsNot approvedBy Eli Elder · Answered 06 Jan 2030, 19:30 by Sam SecretaryReason: Please say which days it is for, and who to call about the lifts\.What was sentWho needs a lift to the convention\?$/);
	assert.equal(coffee.textContent, 'Coffee after the meetingApprovedBy Eli Elder · Answered 03 Jan 2030, 12:00 by Sam Secretary', 'an approved one is on the board, so its text is not here');
	assert.equal(answered.querySelector('button'), null, 'who approves has nothing to send again');
	answered.open = true;
	page.button('Letters').click();
	assert.equal(waiting(page).querySelector('details'), answered);
	page.button('Pin: Letter from the branch').click();
	await waitFor(() => page.writes().length === 1 && page.hasButton('Unpin: Letter from the branch'), 'the pin');
	assert.equal(waiting(page).querySelector('details'), answered, 'nor does a pin');
	page.button('Not approved: Hall cleaning, Eli Elder').click();
	page.button('Not approved', page.dialog()).click();
	await waitFor(() => !page.hasButton('Not approved: Hall cleaning, Eli Elder'), 'the answer');
	assert.equal(waiting(page).querySelector('details').open, true, 'it stays unfolded beside a new answer');
	assert.equal(page.hasButton('Post notice'), true, 'posting is as before');

	const quiet = await open(t, approverBoard([letter()], { ...contract.approver, waiting: [], answered: [] }));
	assert.equal(waiting(quiet).hidden, true);
});

test('every kind of change is marked, and only that', async (t) => {
	const changed = (overrides) => ({ ...ELDERS_CHANGE, body: ELDERS_CHANGE.current.body, ...overrides });
	const cases = [
		[{ title: 'Other' }, 'Title'], [{ category: 'general' }, 'Category'],
		[{ audienceType: 'group', audienceGroupId: 4, audienceLabel: 'Group 3' }, 'Audience'],
		[{ expiryDays: 14 }, 'How long'], [{ isStanding: true }, 'How long']
	];
	const page = await open(t, approverBoard([letter()], { ...contract.approver, waiting: cases.map(([overrides], index) => changed({ ...overrides, id: `change-${index}` })) }));
	assert.deepEqual([...waiting(page).querySelectorAll('article')].map((card) => [...card.querySelectorAll('.is-changed dt')].map((item) => item.textContent)), cases.map(([, field]) => [`${field} Changed`]));
});

test('both answers ask first, and are sent to the notice they were given to', async (t) => {
	const page = await open(t, approverBoard([letter()]), (request) => json(approverBoard([letter({ body: 'Approved words', revision: 'r-2' })], {
		...contract.approver, waiting: request.path.endsWith('/approve') ? [ELDERS_NEW] : []
	})));
	// The form of that notice is open, with nothing typed in it.
	page.button('Edit: Letter from the branch').click();
	page.answerConfirm(false);
	page.button('Approve: Hall cleaning, Eli Elder').click();
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the question');
	page.button('Not approved: Letter from the branch, Eli Elder').click();
	assert.match(page.dialog().textContent, /^Answer “Not approved”\?“Letter from the branch” stays as it is\.Eli Elder sees your answer\. This cannot be undone here\.Reason \(optional, up to 300 characters\).*Eli Elder reads it with your answer, and can correct the text and send it again\./);
	page.button('Cancel', page.dialog()).click();
	assert.equal(page.dialog(), null);
	assert.deepEqual(page.confirms, ['“Hall cleaning” goes on the notice board at once. Audience: Group 3. They get an alert in the app.\nEli Elder sees your answer. This cannot be undone here.']);
	assert.equal(page.writes().length, 0);

	page.answerConfirm(true);
	page.button('Approve: Letter from the branch, Eli Elder').click();
	await waitFor(() => said(page, 'success') === 'Approved. The notice is changed.', 'the approval');
	assert.match(page.confirms[1], /^“Letter from the branch” then says what is under “After the change”\./);
	assert.equal(page.control('body').value, 'Approved words', 'the open form shows the notice as it is now');
	page.button('Not approved: Hall cleaning, Eli Elder').click();
	page.button('Not approved', page.dialog()).click();
	await waitFor(() => said(page, 'success') === 'Answered: not approved.', 'the other answer');
	assert.deepEqual(page.writes().at(-1).body, {}, 'a reason is not needed');
	assert.deepEqual(page.writes().map((request) => `${request.method} ${request.path}`), [
		`POST ${SEND}/${ELDERS_CHANGE.id}/approve`, `POST ${SEND}/${ELDERS_NEW.id}/decline`
	]);
	assert.match(waiting(page).textContent, /No notice is waiting\..*Answered in the last 30 days/s);
});

test('a change that is outdated can only be declined, and a refused answer reads the page again', async (t) => {
	const words = 'The notice was changed after this was written, so this change can’t be put on it any more.';
	let changed = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(approverBoard([letter()], { ...contract.approver, waiting: [{ ...ELDERS_CHANGE, outdated: changed }] }));
			changed = true;
			return refusal('cannotBeMade', words);
		}
	});
	await waitFor(() => page.hasButton('Approve: Letter from the branch, Eli Elder'), 'the change');
	page.button('Approve: Letter from the branch, Eli Elder').click();
	await waitFor(() => said(page, 'error') === words, 'the refusal');
	assert.equal(page.hasButton('Approve: Letter from the branch, Eli Elder'), false);
	assert.equal(page.hasButton('Not approved: Letter from the branch, Eli Elder'), true);
	assert.match(waiting(page).textContent, /it can’t be approved any more\./);
});

/** The Overview, where who approves reads how many notices wait. */
function overview(t, answer, config = { canApproveNotices: true }) {
	return startConsole(t, {
		module: 'dashboard', config,
		answer: (request) => (request.path === 'me' ? json({ groups: [], stats: {} }) : answer(request))
	});
}
const approvals = (page) => page.mount.querySelector('.clm-notices-to-approve');

test('the Overview says how many notices wait for the Coordinator and Secretary', async (t) => {
	const page = overview(t, () => json(approverBoard([])));
	await waitFor(() => approvals(page)?.hidden === false, 'the panel');
	assert.match(approvals(page).textContent, /^Notices to approve2 waiting/);
	assert.equal(approvals(page).querySelector('a').getAttribute('href'), '?page=clm-overseer&tab=announcements');

	const quiet = overview(t, () => json(approverBoard([], { ...contract.approver, waiting: [] })));
	await waitFor(() => quiet.mount.querySelector('.clm-stat'), 'the Overview');
	await waitFor(() => approvals(quiet).childElementCount > 0, 'the answer');
	assert.equal(approvals(quiet).hidden, true);

	const other = overview(t, () => null, {});
	await waitFor(() => other.mount.querySelector('.clm-stat'), 'the Overview');
	assert.equal(approvals(other), null);
	assert.deepEqual(other.requests.map((request) => request.path), ['me'], 'nobody else asks for it');
});

test('a number that cannot be read is not shown as none', async (t) => {
	let works = false;
	const page = overview(t, () => (works ? json(approverBoard([])) : restError('clm_server_error', 'No', 500)));
	await waitFor(() => approvals(page)?.hidden === false, 'the panel');
	assert.match(approvals(page).textContent, /could not be loaded/);
	works = true;
	page.button('Try again').click();
	await waitFor(() => approvals(page).textContent.includes('2 waiting'), 'the number');

	works = false;
	const none = overview(t, () => (works ? json(approverBoard([], { ...contract.approver, waiting: [] })) : restError('clm_server_error', 'No', 500)));
	await waitFor(() => approvals(none)?.hidden === false, 'the panel');
	works = true;
	none.button('Try again').focus();
	none.button('Try again').click();
	await waitFor(() => approvals(none).textContent.includes('No notice is waiting for approval.'), 'the answer');
	await waitFor(() => none.document.activeElement === approvals(none).querySelector('h2'), 'the focus on the panel');
});

test('Cancel edit and Cancel change confirm only when fields differ from the loaded notice', async (t) => {
	// Poster flow: Cancel edit
	const page = await open(t, board([notice()]), (request) => (
		request.method === 'PATCH' ? json(board([notice({ body: request.body.body })])) : null
	));
	const editButton = page.button('Edit: Accounts');
	editButton.click();
	// Untouched form closes immediately without confirmation.
	page.button('Cancel edit').click();
	assert.equal(page.confirms.length, 0);
	assert.equal(page.hasButton('Post notice'), true);

	// Editing and reverting back to the original value closes immediately without confirmation.
	page.button('Edit: Accounts').click();
	page.set(page.control('title'), 'Accounts revised');
	page.set(page.control('title'), 'Accounts');
	page.button('Cancel edit').click();
	assert.equal(page.confirms.length, 0);
	assert.equal(page.hasButton('Post notice'), true);

	// Modifying body and clicking Cancel edit opens confirmation; Keep editing preserves edits.
	page.button('Edit: Accounts').click();
	page.set(page.control('body'), 'Unsaved paragraph.');
	page.answerConfirm(null);
	page.button('Cancel edit').click();
	await waitFor(() => page.document.querySelector('.clm-dialog.clm-dialog-confirm'), 'discard confirmation');
	const dialog = page.document.querySelector('.clm-dialog.clm-dialog-confirm');
	assert.match(dialog.textContent, /Discard your changes\?/);
	assert.equal(page.confirms[0], 'Your edits to this notice have not been saved.');
	page.button('Keep editing', dialog).click();
	await waitFor(() => !page.document.querySelector('.clm-dialog.clm-dialog-confirm'), 'dialog dismissed');
	assert.equal(page.control('body').value, 'Unsaved paragraph.');
	assert.equal(page.hasButton('Save changes'), true);

	// Confirming Discard changes exits editing and restores focus to Edit button.
	page.answerConfirm(true);
	const cancelBtn = page.button('Cancel edit');
	cancelBtn.focus();
	cancelBtn.click();
	await waitFor(() => page.hasButton('Post notice'), 'exited edit form');
	assert.equal(page.confirms.length, 2);
	assert.equal(page.document.activeElement, page.button('Edit: Accounts'));

	// Elder proposal flow: Cancel change
	const elderPage = await open(t, board([notice()], { canPost: false, proposals: { waiting: [], answered: [] } }));
	elderPage.button('Change: Accounts').click();
	elderPage.button('Cancel change').click();
	assert.equal(elderPage.confirms.length, 0);

	elderPage.button('Change: Accounts').click();
	elderPage.set(elderPage.control('category'), 'letters');
	elderPage.answerConfirm(false);
	elderPage.button('Cancel change').click();
	await waitFor(() => elderPage.confirms.length === 1, 'elder discard confirmation');
	assert.equal(elderPage.control('category').value, 'letters');

	elderPage.answerConfirm(true);
	elderPage.button('Cancel change').click();
	await waitFor(() => !elderPage.hasButton('Cancel change'), 'exited change form');
});

test('Pin in the list below is not a change of the form', async (t) => {
	let pinned = false;
	const page = await open(t, board([notice()]), (request) => {
		pinned = request.body.pinned;
		return json(board([notice({ isPinned: pinned })]));
	});
	page.button('Edit: Accounts').click();
	page.button('Pin: Accounts').click();
	await waitFor(() => page.hasButton('Unpin: Accounts'), 'the pinned notice');
	page.set(page.control('category'), 'accounts');
	page.button('Cancel edit').click();
	assert.equal(page.hasButton('Post notice'), true);
	assert.equal(page.confirms.length, 0);
});

test('pinning a notice names the one it takes the pin from, and the open forms show both pins as they are now', async (t) => {
	let pinned = 'n-2';
	const both = () => board([notice({ isPinned: pinned === 'n-1' }), notice({ id: 'n-2', title: 'A letter', isPinned: pinned === 'n-2' })]);
	const page = await open(t, both(), (request) => {
		pinned = request.body.pinned ? request.path.split('/')[1] : null;
		return json(both());
	});
	assert.match(page.mount.textContent, /Only one notice can be pinned: pinning this one unpins the other\./);
	page.button('Edit: A letter').click();
	assert.equal(page.control('isPinned').checked, true);
	page.set(page.control('body'), 'Half a correction');
	page.button('Edit: Accounts').click();
	page.set(page.control('body'), 'Half of another');
	page.button('Pin: Accounts').click();
	await waitFor(() => page.hasButton('Unpin: Accounts'), 'the pin');
	assert.equal(said(page, 'success'), 'Notice pinned in place of “A letter”.');
	assert.equal(page.hasButton('Pin: A letter'), true);
	assert.deepEqual([page.control('isPinned').checked, page.control('body').value], [true, 'Half of another']);
	page.button('Edit: A letter').click();
	assert.deepEqual([page.control('isPinned').checked, page.control('body').value], [false, 'Half a correction']);
	page.button('Unpin: Accounts').click();
	await waitFor(() => page.hasButton('Pin: Accounts'), 'the pin to go');
	assert.equal(said(page, 'success'), 'Notice unpinned.');
	page.button('Pin: Accounts').click();
	await waitFor(() => page.hasButton('Unpin: Accounts'), 'the pin again');
	assert.equal(said(page, 'success'), 'Notice pinned to top.');
});

test('every time on the board is the reader’s own', async (t) => {
	const page = await open(t, board([notice(), notice({ id: 'n-2', title: 'Late', createdAt: '2026-12-01 23:30:00' })]));
	const [first, late] = [...page.mount.querySelectorAll('article')].map((item) => item.textContent);
	assert.match(first, /Posted 01 Dec 2026, 11:00 · Expires 15 Dec 2026, 11:00/);
	assert.match(late, /Posted 02 Dec 2026, 01:30/);
	page.button('Edit: Accounts').click();
	assert.match(page.control('newExpiry').closest('label').textContent, /Change the end date \(now 15 Dec 2026, 11:00\)/);
	assert.doesNotMatch(page.mount.textContent, /UTC/);
});

test('a reason goes with Not approved, and one that is too long is not sent', async (t) => {
	let answered = false;
	const page = await open(t, approverBoard([letter()]), () => {
		answered = true;
		return json(approverBoard([letter()], { ...contract.approver, waiting: [ELDERS_CHANGE] }));
	});
	page.button('Not approved: Hall cleaning, Eli Elder').click();
	const dialog = page.dialog();
	const reason = dialog.querySelector('textarea[name="note"]');
	assert.equal(page.document.activeElement, reason);
	page.set(reason, 'é'.repeat(301));
	page.button('Not approved', dialog).click();
	await waitFor(() => /up to 300 characters\./.test(dialog.querySelector('[role="alert"]')?.textContent || ''), 'the limit');
	assert.equal(answered, false);
	page.set(reason, '  Please add the time.  ');
	page.button('Not approved', dialog).click();
	await waitFor(() => said(page, 'success') === 'Answered: not approved.', 'the answer');
	assert.equal(page.dialog(), null);
	assert.deepEqual([page.writes()[0].path, page.writes()[0].body], [`${SEND}/${ELDERS_NEW.id}/decline`, { note: 'Please add the time.' }]);
});

test('a reason WordPress refuses stays in the question, and an answer somebody else gave closes it', async (t) => {
	let refuse = () => restError('clm_invalid_input', 'The reason can be up to 300 characters.', 400);
	let answered = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => (request.method === 'GET'
			? json(approverBoard([letter()], { ...contract.approver, waiting: answered ? [ELDERS_CHANGE] : contract.approver.waiting }))
			: refuse())
	});
	await waitFor(() => page.hasButton('Not approved: Hall cleaning, Eli Elder'), 'the notice that waits');
	page.button('Not approved: Hall cleaning, Eli Elder').click();
	page.set(page.dialog().querySelector('textarea'), 'Why');
	page.button('Not approved', page.dialog()).click();
	await waitFor(() => page.dialog()?.querySelector('[role="alert"]'), 'the refusal');
	assert.equal(page.dialog().querySelector('textarea').value, 'Why');
	// Without an answer nobody knows whether it was given: the question stays while the notice waits.
	for (const failure of [() => restError('clm_internal_error', 'WordPress did not answer.', 500), () => { throw new TypeError('Failed to fetch'); }]) {
		const read = page.requests.length;
		refuse = failure;
		page.button('Not approved', page.dialog()).click();
		await waitFor(() => page.requests.length === read + 2 && !page.button('Not approved', page.dialog()).disabled, 'the page to be read again');
		assert.equal(page.dialog().querySelector('textarea').value, 'Why');
		assert.ok(page.dialog().querySelector('[role="alert"]').textContent);
	}
	refuse = () => {
		answered = true;
		return refusal('answeredAlready', 'That notice was already answered or taken back.');
	};
	page.button('Not approved', page.dialog()).click();
	await waitFor(() => said(page, 'error') === 'That notice was already answered or taken back.', 'what is said');
	await waitFor(() => !page.dialog(), 'the question to close');
	assert.equal(page.requests.filter((request) => request.method === 'GET').length, 4, 'the page is read again');
	assert.equal(page.hasButton('Not approved: Hall cleaning, Eli Elder'), false);
});

const [LIFTS, LATE_CHANGE] = contract.elder.answered;
const answeredBoard = (notices, answered) => elderBoard(notices, [], { proposals: { ...contract.elder, waiting: [], answered } });
const asksBeforeLeaving = (page) => {
	const leaving = new page.window.Event('beforeunload', { cancelable: true });
	page.window.dispatchEvent(leaving);
	return leaving.defaultPrevented;
};

test('what was not approved opens in the form with the reason, and goes out as another notice', async (t) => {
	const page = await open(t, answeredBoard([letter()], [LIFTS]), () => json(elderBoard([letter()], [mine(ELDERS_NEW)]), 201));
	page.set(page.control('title'), 'Half a title');
	page.button('Revise and resend: Convention lifts').click();
	assert.match(page.mount.querySelector('form').textContent, /Write a notice.*Not approved\. Reason: Please say which days it is for, and who to call about the lifts\./s);
	assert.deepEqual(['title', 'body', 'category', 'audienceType', 'expiryDays'].map((name) => page.control(name).value), [LIFTS.title, LIFTS.body, 'general', 'all', '30']);
	page.set(page.control('body'), 'Who needs a lift on Friday? Call Eli.');

	// Pressed again: what was corrected is still there.
	page.button('Change: Letter from the branch').click();
	page.button('Revise and resend: Convention lifts').click();
	assert.equal(page.control('body').value, 'Who needs a lift on Friday? Call Eli.');
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'success') === 'Sent for approval.', 'the notice');
	const [{ body }] = page.writes();
	assert.notEqual(body.id, LIFTS.id);
	assert.equal(body.revises, LIFTS.id);
	assert.deepEqual([body.title, body.body, body.expiryDays, 'noticeId' in body], [LIFTS.title, 'Who needs a lift on Friday? Call Eli.', 30, false]);
	assert.equal(page.control('title').value, 'Half a title', 'the notice that was being written is still there');
});

test('leaving the text of what was not approved asks only for what was changed in it', async (t) => {
	const page = await open(t, answeredBoard([letter()], [LIFTS]));
	page.button('Revise and resend: Convention lifts').click();
	assert.equal(asksBeforeLeaving(page), false, 'WordPress still has these words');
	page.button('Cancel').click();
	assert.equal(page.confirms.length, 0);
	assert.equal(page.control('title').value, '');
	assert.equal(page.document.activeElement, page.button('Revise and resend: Convention lifts'));

	page.button('Revise and resend: Convention lifts').click();
	page.set(page.control('title'), 'Lifts on Friday');
	assert.equal(asksBeforeLeaving(page), true);
	page.answerConfirm(false);
	page.button('Cancel').click();
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the question');
	assert.equal(page.confirms[0], 'What you sent before stays under “Answered”.');
	assert.equal(page.control('title').value, 'Lifts on Friday');
	page.answerConfirm(true);
	page.button('Cancel').click();
	await waitFor(() => page.control('title').value === '', 'an empty form');
	page.button('Revise and resend: Convention lifts').click();
	assert.equal(page.control('title').value, LIFTS.title);
});

test('a change that came too late opens beside what the notice says now, and is sent on that', async (t) => {
	const now = letter({ revision: 'r-now' });
	const page = await open(t, answeredBoard([now], [LATE_CHANGE]), () => json(elderBoard([now]), 201));
	page.button('Revise and resend: Letter from the branch').click();
	const form = page.mount.querySelector('form');
	assert.match(form.textContent, /Change a notice.*Reason: The notice was changed after this was written.*The notice was changed after you wrote this\. Compare the two before you send it\./s);
	assert.match(form.querySelector('.clm-notice-version').textContent, /The notice now.*Please read the letter\.\nIt is about the convention\./s);
	assert.equal(page.control('body').value, LATE_CHANGE.body);
	assert.equal(page.control('keepExpiry').checked, true);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1, 'the change');
	assert.deepEqual([page.writes()[0].body.noticeId, page.writes()[0].body.revision, page.writes()[0].body.expiryDays], ['notice-1', 'r-now', null]);

	const plain = await open(t, answeredBoard([now], [{ ...LATE_CHANGE, outdated: false, decisionNote: null }]));
	plain.button('Revise and resend: Letter from the branch').click();
	assert.equal(plain.mount.querySelector('form .clm-notice-version'), null);
	assert.match(plain.mount.querySelector('form').textContent, /Not approved\. Correct it, then send it again\./);
});

test('the words of a change stay for a new notice when its notice goes meanwhile', async (t) => {
	let gone = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(answeredBoard(gone ? [] : [letter()], [{ ...LATE_CHANGE, ...(gone ? { current: null } : {}) }]));
			if (request.body.noticeId) {
				gone = true;
				return refusal('noticeGone', 'That notice is no longer showing.');
			}
			return json(elderBoard([]), 201);
		}
	});
	const revise = 'Revise and resend: Letter from the branch';
	const control = (name) => page.mount.querySelector(`[name="${name}"]`);
	await waitFor(() => page.hasButton(revise), 'the answer');
	page.button(revise).click();
	page.set(control('body'), 'My later words');
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'error') === 'That notice is no longer showing.', 'the refusal');
	assert.equal(control('body').value, 'My later words');
	assert.match(page.mount.querySelector('form').textContent, /Write a notice.*The notice you changed is no longer on the board, so this is a new notice now\./s);
	assert.equal(control('body').value, 'My later words');
	assert.equal(asksBeforeLeaving(page), true);
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'success') === 'Sent for approval.', 'the notice');
	assert.deepEqual(['noticeId' in page.writes().at(-1).body, page.writes().at(-1).body.expiryDays], [false, 30]);
});

test('a revision never goes out on a version of the notice its author was not shown', async (t) => {
	let now = letter();
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.path.endsWith('/withdraw')) return refusal('answeredAlready', 'That notice was already answered.');
			return json(elderBoard([now], [], { proposals: { ...contract.elder, waiting: [mine(ELDERS_NEW)], answered: [LATE_CHANGE, LIFTS] } }), request.method === 'GET' ? 200 : 201);
		}
	});
	const revise = 'Revise and resend: Letter from the branch';
	const body = () => page.mount.querySelector('[name="body"]');
	await waitFor(() => page.hasButton(revise), 'the answers');
	page.button(revise).click();
	page.set(body(), 'My words');
	// Sending the other one brings the notice as somebody changed it meanwhile.
	now = letter({ revision: 'r-new', body: 'Said since' });
	page.button('Revise and resend: Convention lifts').click();
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1, 'the other one');
	page.button(revise).click();
	assert.match(page.mount.querySelector('form .clm-notice-version').textContent, /Said since/);
	assert.equal(body().value, 'My words');

	// And while its form is open: a refused "Take back" of another notice reads the page again.
	now = letter({ revision: 'r-newer', body: 'Said later' });
	page.button('Take back: Hall cleaning').click();
	await waitFor(() => said(page, 'error') === 'That notice was already answered.', 'the page read again');
	assert.equal(body().value, 'My words');
	page.button('Send for approval').click();
	assert.match(said(page, 'error'), /Read the form again before you send it\.$/);
	assert.match(page.mount.querySelector('form .clm-notice-version').textContent, /Said later/);
	assert.equal(page.writes().filter((request) => request.path === SEND).length, 1);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().filter((request) => request.path === SEND).length === 2, 'the change');
	assert.deepEqual([page.writes().at(-1).body.revision, page.writes().at(-1).body.body], ['r-newer', 'My words']);
});

test('a revision that is refused as too old is shown beside the notice at once', async (t) => {
	let now = letter();
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(answeredBoard([now], [LATE_CHANGE]));
			if (request.body.revision === 'r-new') return json(elderBoard([now]), 201);
			now = letter({ revision: 'r-new', body: 'Said since' });
			return refusal('noticeChanged', 'Someone changed this notice.');
		}
	});
	await waitFor(() => page.hasButton('Revise and resend: Letter from the branch'), 'the answer');
	page.button('Revise and resend: Letter from the branch').click();
	page.set(page.mount.querySelector('[name="body"]'), 'My words');
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'error') === 'Someone changed this notice.', 'the refusal');
	assert.match(page.mount.querySelector('form .clm-notice-version').textContent, /Said since/);
	assert.equal(page.mount.querySelector('[name="body"]').value, 'My words');
	assert.equal(asksBeforeLeaving(page), true);
	// Typed back to what it was: these words are still in no other place.
	page.set(page.mount.querySelector('[name="body"]'), 'Other words');
	page.set(page.mount.querySelector('[name="body"]'), 'My words');
	assert.equal(asksBeforeLeaving(page), true);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	assert.equal(page.writes()[1].body.revision, 'r-new');
});

test('what was sent again is not offered twice, until that is taken back', async (t) => {
	const resent = { ...LIFTS, resent: true };
	const again = mine({ ...ELDERS_NEW, id: 'again', revises: LIFTS.id });
	const proposals = (waiting, answered) => elderBoard([letter()], [], { proposals: { ...contract.elder, waiting, answered } });
	const page = await open(t, proposals([again], [resent]), (request) => (
		json(request.path === SEND ? proposals([again], [resent]) : proposals([], [LIFTS]), request.path === SEND ? 201 : 200)
	));
	const answers = () => waiting(page).querySelector('.clm-notice-answers');
	assert.equal(page.hasButton('Revise and resend: Convention lifts'), false);
	assert.match(answers().textContent, /Sent again/);
	assert.equal(answers().open, false, 'nothing is left to do there');
	page.button('Take back: Hall cleaning').click();
	await waitFor(() => page.hasButton('Revise and resend: Convention lifts'), 'the button');
	// The words taken back are the latest: the button opens them.
	page.set(page.control('body'), 'Later words');
	page.button('Revise and resend: Convention lifts').click();
	assert.equal(page.control('body').value, 'Later words');
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the notice');
	assert.equal(page.writes()[1].body.revises, LIFTS.id);
});

test('an older WordPress is not sent the key it does not know', async (t) => {
	const { resent, ...older } = LIFTS;
	assert.equal(resent, false);
	const page = await open(t, answeredBoard([letter()], [older]), () => json(elderBoard([letter()]), 201));
	assert.equal(waiting(page).querySelector('.clm-notice-answers').open, false);
	page.button('Revise and resend: Convention lifts').click();
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	assert.equal('revises' in page.writes()[0].body, false);
});

test('an answer that is not approved is not folded away, until its author folds it', async (t) => {
	const page = await open(t, answeredBoard([letter()], [LIFTS]), () => json(answeredBoard([letter()], [LIFTS]), 201));
	const answers = () => waiting(page).querySelector('.clm-notice-answers');
	const send = async (writes) => {
		page.set(page.control('title'), 'Title');
		page.set(page.control('body'), 'Words');
		page.button('Send for approval').click();
		await waitFor(() => page.writes().length === writes && page.control('title').value === '', 'the list drawn again');
	};
	assert.equal(answers().open, true);
	await send(1);
	assert.equal(answers().open, true);
	answers().open = false;
	answers().dispatchEvent(new page.window.Event('toggle'));
	await send(2);
	assert.equal(answers().open, false);

	const approver = await open(t, approverBoard([letter()], { ...contract.approver, answered: [{ ...LIFTS, mine: false }] }));
	assert.equal(waiting(approver).querySelector('.clm-notice-answers').open, false);
});

test('a second change is not offered while the first waits', async (t) => {
	const page = await open(t, elderBoard([letter()], [], { proposals: { ...contract.elder, waiting: [mine(ELDERS_CHANGE)], answered: [LATE_CHANGE] } }));
	assert.equal(page.hasButton('Revise and resend: Letter from the branch'), false);
	assert.match(waiting(page).querySelector('.clm-notice-answers').textContent, /Your change waits for approval\./);
});

// A notice that is only a title and a document. The routes of WordPress give such a notice an empty
// body, where the apps read words that nobody wrote (documentOnly in both fixtures).
const boardContract = contractFixture('mobile-notice-board-v1.json');
const emptied = ({ noText, body, ...item }) => ({ ...item, body: noText ? '' : body });
const DOCUMENT_NOTICE = { ...emptied(boardContract.documentOnly.message), expiresAt: '2030-02-10 10:00:00' };
const DOCUMENT_CHANGE = {
	...emptied(contract.documentOnly.waiting), current: emptied(contract.documentOnly.waiting.current)
};
const [PDF] = DOCUMENT_NOTICE.attachments;
const ONLY = 'Only the file, no text';
const pdf = (page, name = PDF.fileName) => new page.window.File(['%PDF'], name, { type: 'application/pdf' });
/** The words at the text field. */
const textLabel = (page) => page.control('body').closest('label').querySelector('span').textContent;
/** Whether each comes after the one before it on the page. */
const inOrder = (page, ...parts) => parts.slice(1).every((part, index) => (
	Boolean(parts[index].compareDocumentPosition(part) & page.window.Node.DOCUMENT_POSITION_FOLLOWING)
));

test('a title and a document are enough for a notice', async (t) => {
	const page = await open(t, board([]), (request) => (request.method === 'POST' ? json(board([DOCUMENT_NOTICE]), 201) : null));
	const picker = page.mount.querySelector('form input[type="file"]');
	assert.equal(picker.closest('label').textContent, 'Document or picture');
	assert.equal(
		page.document.getElementById(picker.getAttribute('aria-describedby')).textContent,
		'A PDF or a picture. With a file, the text is optional. Up to 3 files, 8.0 MB each and 11.0 MB together.'
	);
	assert.ok(inOrder(page, page.control('title'), picker, page.control('body'), page.control('category')), 'the document before the text');

	page.set(page.control('title'), 'Announcements for January');
	page.set(page.control('category'), 'letters');
	page.set(page.control('expiryDays'), '31');
	assert.equal(textLabel(page), 'Notice text (plain text)');
	page.button('Post notice').click();
	await waitFor(() => said(page, 'error') === 'Write the text, or add a document or picture.', 'the refusal');
	assert.equal(page.writes().length, 0);

	page.choose(picker, pdf(page), pdf(page, 'Second.pdf'));
	await waitFor(() => page.hasButton('Remove: Second.pdf'), 'the files');
	assert.equal(textLabel(page), 'Text (optional)');
	page.button('Remove: Second.pdf').click();
	assert.equal(textLabel(page), 'Text (optional)');
	page.button(`Remove: ${PDF.fileName}`).click();
	assert.equal(textLabel(page), 'Notice text (plain text)');

	// Post waits for a file that is still being read, and counts it.
	page.choose(picker, pdf(page));
	page.button('Post notice').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	const { attachments: [sent], ...fields } = page.writes()[0].body;
	const { attachments, ...expected } = boardContract.documentOnly.postRequest;
	assert.deepEqual(fields, expected);
	assert.deepEqual([sent.fileName, sent.mimeType], [attachments[0].fileName, attachments[0].mimeType]);
	await waitFor(() => page.control('title').value === '', 'an empty form');
	assert.equal(textLabel(page), 'Notice text (plain text)');
});

test('a notice is not posted when its only document could not be added', async (t) => {
	const page = await open(t, board([], { attachmentMaxBytes: 2 }));
	page.set(page.control('title'), 'Letter');
	page.choose(page.mount.querySelector('form input[type="file"]'), pdf(page));
	page.button('Post notice').click();
	await waitFor(() => said(page, 'error') === 'Write the text, or add a document or picture.' && page.hasButton('Post notice'), 'the refusal');
	assert.match(page.mount.textContent, /Announcements\.pdf is larger than 2 B\./);
	assert.equal(page.control('title').value, 'Letter');
	assert.equal(page.writes().length, 0);
});

test('a photo goes with a notice, and a kind that no app can show is refused at once', async (t) => {
	const page = await open(t, board([]), (request) => (request.method === 'POST' ? json(board([DOCUMENT_NOTICE]), 201) : null));
	const picker = page.mount.querySelector('form input[type="file"]');
	page.choose(picker, new page.window.File(['heic'], 'IMG_2042.heic', { type: 'image/heic' }), new page.window.File(['?'], 'Unknown'), new page.window.File(['photo'], 'IMG_2041.jpeg', { type: 'image/jpeg' }));
	await waitFor(() => page.mount.textContent.includes('IMG_2041.jpeg (5 B)'), 'the photo in the form');
	assert.match(page.mount.textContent, /IMG_2042\.heic can’t be added\. A file can be a PDF, JPEG, PNG or WebP\./);
	assert.match(page.mount.textContent, /Unknown can’t be added\./);
	page.set(page.control('title'), 'The new car park');
	page.button('Post notice').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	assert.deepEqual(page.writes()[0].body.attachments, [{ fileName: 'IMG_2041.jpeg', mimeType: 'image/jpeg', contentBase64: Buffer.from('photo').toString('base64') }]);
});

test('leaving asks first when only a document was chosen', async (t) => {
	const page = await open(t, board([]));
	const asks = () => {
		const event = new page.window.Event('beforeunload', { cancelable: true });
		page.window.dispatchEvent(event);
		return event.defaultPrevented;
	};
	page.choose(page.mount.querySelector('form input[type="file"]'), pdf(page));
	await waitFor(asks, 'the question');
	page.button(`Remove: ${PDF.fileName}`).click();
	assert.equal(asks(), false);
});

test('a site that cannot take files asks for the text, and says what it needs below the rest', async (t) => {
	const setup = 'Files can’t be added until the site uses HTTPS. Notices without files work normally.';
	const page = await open(t, board([], { attachmentsEnabled: false, attachmentsSetupMessage: setup }));
	const picker = page.mount.querySelector('form input[type="file"]');
	assert.equal(picker.disabled, true);
	assert.ok(inOrder(page, page.control('body'), page.control('category'), picker));
	assert.equal(page.document.getElementById(picker.getAttribute('aria-describedby')).textContent, setup);
	assert.doesNotMatch(page.mount.querySelector('form').textContent, /optional/);
	assert.equal(page.control('body').required, true);
	page.set(page.control('title'), 'Letter');
	page.set(page.control('body'), ' ');
	page.button('Post notice').click();
	await waitFor(() => said(page, 'error') === 'Write the notice text first.', 'the refusal');
});

test('the document comes before the text in the list, and a notice without a text has no empty line', async (t) => {
	const page = await open(t, board([DOCUMENT_NOTICE, notice({ attachments: [{ ...PDF, id: 'f-1', fileName: 'Accounts.pdf' }] })]));
	const [only, both] = page.mount.querySelectorAll('article');
	const words = (card) => [...card.querySelectorAll('*')].find((item) => item.textContent === 'The report was read.');
	assert.equal(only.querySelector('.clm-notice-file').previousElementSibling.textContent.includes('Expires'), true, 'right under the details');
	assert.match(only.textContent, /Announcements for January.*Announcements\.pdf \(14 B\)/);
	assert.equal([...only.querySelectorAll('div, p')].some((item) => item.textContent === ''), false);
	assert.doesNotMatch(only.textContent, /no text|undefined/i);
	assert.ok(inOrder(page, both.querySelector('h3'), both.querySelector('.clm-notice-file'), words(both)));
});

test('a notice with a document can lose its text, and keeps its last file while it has none', async (t) => {
	const refused = 'This notice has no text, so it needs a file. Add the new file first, or write a text.';
	const { status, code } = boardContract.documentOnly.lastFile;
	const file = { ...PDF, id: 'f-1' };
	let now = notice({ attachments: [file] });
	const page = await open(t, board([now]), (request) => {
		if (request.method === 'DELETE') {
			if (now.body === '') return restError(code, refused, status);
			now = { ...now, attachments: [] };
		} else {
			now = { ...now, ...(request.body.fileName ? { attachments: [file] } : { body: request.body.body, revision: 'r-2' }) };
		}
		return json(board([now]));
	});
	// The files on the notice count as the list below shows them while the form is open.
	page.button('Edit: Accounts').click();
	assert.match(page.mount.querySelector('form').textContent, /Files are added and removed at once, without Save changes\./);
	assert.equal(textLabel(page), 'Text (optional)');
	page.set(page.control('body'), '');
	page.button(`Remove: ${file.fileName}`).click();
	await waitFor(() => textLabel(page) === 'Notice text (plain text)', 'the file to go');
	page.button('Save changes').click();
	await waitFor(() => said(page, 'error') === 'Write the text, or add a document or picture.', 'the refusal');
	assert.equal(page.writes().length, 1);
	page.choose(page.mount.querySelector('article input[type="file"]'), pdf(page));
	await waitFor(() => textLabel(page) === 'Text (optional)', 'the file again');
	page.button('Save changes').click();
	await waitFor(() => page.hasButton('Post notice'), 'the change');
	assert.equal(page.writes().at(-1).body.body, '');

	page.button(`Remove: ${file.fileName}`).click();
	await waitFor(() => said(page, 'error') === refused, 'the words of WordPress');
	assert.match(page.mount.querySelector('article').textContent, /Accounts.*Announcements\.pdf/, 'nothing goes from the page');
	assert.equal(page.requests.filter((request) => request.method === 'GET').length, 2, 'the page may show a file that is gone, so the board is read again');
});

test('a notice whose file somebody else removed meanwhile is shown without it when WordPress asks for a text', async (t) => {
	const { status, code } = boardContract.documentOnly.noTextAndNoFile;
	let gone = false;
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(board([notice({ attachments: gone ? [] : [PDF] })]));
			gone = true;
			return restError(code, 'Write the notice first.', status);
		}
	});
	await waitFor(() => page.hasButton('Edit: Accounts'), 'the notice board');
	page.control = (name) => page.mount.querySelector(`[name="${name}"]`);
	page.button('Edit: Accounts').click();
	page.set(page.control('body'), '');
	page.button('Save changes').click();
	await waitFor(() => said(page, 'error') === 'Write the notice first.', 'the refusal');
	assert.equal(page.mount.querySelector('.clm-notice-file'), null);
	assert.equal(textLabel(page), 'Notice text (plain text)');
});

test('a change is sent without a text only when the notice has a document, and brings no file itself', async (t) => {
	const file = { ...PDF, id: 'f-1' };
	const page = await open(t, elderBoard([{ ...DOCUMENT_NOTICE, revision: contract.documentOnly.send.revision }, letter(), letter({ id: 'notice-2', title: 'Lifts', attachments: [file] })]), () => (
		json(elderBoard([DOCUMENT_NOTICE], [mine(DOCUMENT_CHANGE)]), 201)
	));
	page.button('Change: Letter from the branch').click();
	assert.equal(textLabel(page), 'Notice text (plain text)');
	assert.equal(page.control('body').required, true, 'it has no file');
	assert.equal(page.mount.querySelector('input[type="file"]'), null);
	page.set(page.control('body'), ' ');
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'error') === 'Write the notice text first.', 'the refusal');

	page.button('Change: Lifts').click();
	assert.equal(textLabel(page), 'Text (optional)');
	assert.equal(page.mount.querySelector('form .clm-notice-file, input[type="file"]'), null);
	page.button('Change: Announcements for January').click();
	assert.deepEqual([textLabel(page), page.control('body').value], ['Text (optional)', '']);
	page.set(page.control('title'), contract.documentOnly.send.title);
	page.button('Send for approval').click();
	await waitFor(() => !waiting(page).hidden, 'the change to wait');
	assert.deepEqual({ ...page.writes()[0].body, id: contract.documentOnly.send.id }, contract.documentOnly.send);
});

test('who approves opens the document, and sees when a text is taken away', async (t) => {
	const download = { method: 'POST', action: '/wp-admin/admin-post.php', fields: {} };
	const withText = { ...DOCUMENT_CHANGE.current, body: 'Please read it.' };
	const page = await open(t, approverBoard(
		[{ ...DOCUMENT_NOTICE, attachments: [{ ...PDF, download }] }],
		{ ...contract.approver, waiting: [DOCUMENT_CHANGE, { ...DOCUMENT_CHANGE, id: `${DOCUMENT_CHANGE.id}-2`, current: withText }] }
	));
	const [same, taken] = [...waiting(page).querySelectorAll('article')];
	const texts = (card) => [...card.querySelectorAll('dl > div:last-child')].map((row) => [row.className, row.textContent]);
	assert.deepEqual(texts(same), [['', `Text${ONLY}`], ['', `Text${ONLY}`]]);
	assert.deepEqual(texts(taken), [['', 'TextPlease read it.'], ['is-changed', `Text Changed${ONLY}`]]);
	assert.deepEqual([...same.querySelectorAll('button')].map((item) => item.textContent), ['Download', 'Approve', 'Not approved']);
	assert.ok(inOrder(page, same.querySelector('h3'), same.querySelector('.clm-notice-file'), same.querySelector('dl')));
	page.answerConfirm(false);
	page.button('Approve: Announcements for February, Eli Elder', same).click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.match(page.confirms[0], /^“Announcements for January” then says what is under “After the change”\./);
});

test('a change to only a document that was not approved, or is taken back, can be sent again', async (t) => {
	const declined = {
		...mine(DOCUMENT_CHANGE), id: `${DOCUMENT_CHANGE.id}-2`, status: 'declined', resolvedAt: '2030-01-11 10:00:00',
		resolvedByName: 'Sam Secretary', decisionNote: 'Please say which month it is.', resent: false
	};
	const proposals = (list, answered) => ({ proposals: { ...contract.elder, waiting: list, answered } });
	const page = await open(t, elderBoard([DOCUMENT_NOTICE], [], proposals([mine(DOCUMENT_CHANGE)], [])), () => (
		json(elderBoard([DOCUMENT_NOTICE], [], proposals([], [declined])))
	));
	page.button('Take back: Announcements for February').click();
	await waitFor(() => page.hasButton('Delete this text'), 'the change in the form');
	assert.equal(said(page, 'success'), 'Taken back. The title is in the form.');
	assert.deepEqual([page.control('title').value, page.control('body').value, textLabel(page)], ['Announcements for February', '', 'Text (optional)']);

	assert.equal(page.mount.querySelector('.clm-notice-answers details .clm-notice-words').textContent, ONLY);
	page.button('Revise and resend: Announcements for February').click();
	assert.deepEqual([page.control('body').value, textLabel(page)], ['', 'Text (optional)']);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the change');
	assert.deepEqual([page.writes()[1].body.body, page.writes()[1].body.revises], ['', declined.id]);

	// Without its notice it is a new one, which needs a text or a document of its own.
	const gone = await open(t, elderBoard([], [], proposals([], [{ ...declined, outdated: true, current: null }])));
	gone.button('Revise and resend: Announcements for February').click();
	assert.equal(textLabel(gone), 'Notice text (plain text)');
	gone.button('Send for approval').click();
	await waitFor(() => said(gone, 'error') === 'Write the text, or add a document or picture.', 'the refusal');
	assert.equal(gone.writes().length, 0);
});

// A new notice for approval with its files: `withFile` in the contract.
const { send: SEND_WITH_FILE, sendAgain: SEND_AGAIN } = contract.withFile;
/** A file of one that was sent for approval, as WordPress lets the page download it. */
const sentFile = (item, file) => ({ ...file, download: {
	method: 'POST', action: '/wp-admin/admin-post.php',
	fields: { action: 'clm_notice_proposal_attachment_download', announcement_id: item.id, media_id: file.id, _wpnonce: 'abc' }
} });
const withFiles = (item, files = item.attachments) => ({ ...item, attachments: files.map((file) => sentFile(item, file)) });
const INVITATION = withFiles(emptied(contract.withFile.waiting));
const [INVITATION_PDF] = INVITATION.attachments;
const MAP = { id: 'file-8', fileName: 'Map.png', mimeType: 'image/png', byteSize: 2048 };
const NOT_APPROVED = {
	...INVITATION, status: 'declined', resolvedAt: '2030-01-11 10:00:00', resolvedByName: 'Sam Secretary', decisionNote: null, resent: false
};
const formFiles = (page) => [...page.mount.querySelectorAll('form .clm-notice-file > span')].map((item) => item.textContent);
const formPicker = (page) => page.mount.querySelector('form input[type="file"]');

test('the Service Overseer sends a title and a document for approval, and opens it while it waits', async (t) => {
	const page = await open(t, elderBoard([letter()]), (request) => (request.path === SEND
		? json(elderBoard([letter()], [INVITATION]), 201)
		: new Response('%PDF-1.7', { headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="Invitation.pdf"' } })));
	const saved = [];
	page.window.URL.createObjectURL = () => 'blob:https://example.test/invitation';
	page.window.URL.revokeObjectURL = () => {};
	page.window.HTMLAnchorElement.prototype.click = function click() { saved.push(this.download); };
	assert.ok(inOrder(page, page.control('title'), formPicker(page), page.control('body'), page.control('category')), 'the document before the text');
	assert.equal(
		page.document.getElementById(formPicker(page).getAttribute('aria-describedby')).textContent,
		'A PDF or a picture. With a file, the text is optional. Up to 3 files, 8.0 MB each and 11.0 MB together.'
	);
	page.set(page.control('title'), SEND_WITH_FILE.title);
	page.set(page.control('expiryDays'), '31');
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'error') === 'Write the text, or add a document or picture.', 'the refusal');

	const [file] = SEND_WITH_FILE.attachments;
	page.choose(formPicker(page), new page.window.File([Buffer.from(file.contentBase64, 'base64')], file.fileName, { type: file.mimeType }));
	// Send waits for a file that is still being read.
	page.button('Send for approval').click();
	await waitFor(() => !waiting(page).hidden, 'the notice to wait');
	assert.deepEqual({ ...page.writes()[0].body, id: SEND_WITH_FILE.id }, SEND_WITH_FILE);
	assert.deepEqual(formFiles(page), [], 'an empty form');
	const card = waiting(page).querySelector('article');
	assert.match(card.textContent, /Memorial invitation.*Invitation\.pdf \(14 B\).*Only the file, no text/s);
	page.button('Download: Invitation.pdf', card).click();
	await waitFor(() => saved.length === 1, 'the file');
	assert.deepEqual(page.writes()[1].formData, INVITATION_PDF.download.fields);
});

test('a notice with a file is sent again under the same ID after a lost answer', async (t) => {
	let answers = false;
	const page = await open(t, elderBoard([]), () => {
		if (answers) return json(elderBoard([], [INVITATION]), 201);
		throw new TypeError('Failed to fetch');
	});
	page.set(page.control('title'), SEND_WITH_FILE.title);
	page.choose(formPicker(page), pdf(page));
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1 && page.hasButton('Send for approval'), 'the lost answer');
	assert.deepEqual(formFiles(page), [`${PDF.fileName} (4 B)`]);
	answers = true;
	page.button('Send for approval').click();
	await waitFor(() => !waiting(page).hidden, 'the second try');
	assert.equal(page.writes()[0].body.attachments.length, 1);
	assert.deepEqual(page.writes()[1].body, page.writes()[0].body);
});

test('what is taken back brings its files, which are named and not uploaded again', async (t) => {
	const sent = withFiles(INVITATION, [...contract.withFile.waiting.attachments, MAP]);
	const page = await open(t, elderBoard([], [sent], { attachmentMaxTotalBytes: 2100 }), (request) => json(elderBoard([]), request.path === SEND ? 201 : 200));
	page.button('Take back: Memorial invitation').click();
	await waitFor(() => page.hasButton('Delete this text'), 'the notice in the form');
	assert.equal(said(page, 'success'), 'Taken back. The title and the files are in the form.');
	assert.deepEqual([page.control('body').value, textLabel(page)], ['', 'Text (optional)']);
	assert.deepEqual(formFiles(page), ['Invitation.pdf (14 B)', 'Map.png (2 KB)']);
	assert.equal(page.hasButton('Download: Map.png', page.mount.querySelector('form')), true);
	page.answerConfirm(false);
	page.button('Delete this text').click();
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the question');
	assert.equal(page.confirms[0], 'You took this notice back, so its text and files are only in this form.');

	// They count for what a notice can have.
	page.choose(formPicker(page), new page.window.File([new Uint8Array(100)], 'More.pdf', { type: 'application/pdf' }));
	await waitFor(() => said(page, 'error') === 'The files of one notice can be up to 2 KB together.', 'the limit');
	page.button('Remove: Map.png').focus();
	page.button('Remove: Map.png').click();
	assert.equal(page.document.activeElement, page.button('Remove: Invitation.pdf'));
	page.set(page.control('body'), SEND_AGAIN.body);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the notice');
	assert.deepEqual({ ...page.writes()[1].body, id: SEND_AGAIN.id }, SEND_AGAIN);
	assert.notEqual(page.writes()[1].body.id, INVITATION.id);
});

test('what was not approved brings its file, and a new one can go with it', async (t) => {
	const page = await open(t, answeredBoard([letter()], [NOT_APPROVED]), () => json(elderBoard([letter()]), 201));
	const sent = waiting(page).querySelector('.clm-notice-answers details');
	assert.match(sent.textContent, /^What was sentInvitation\.pdf \(14 B\)DownloadOnly the file, no text$/);
	page.button('Revise and resend: Memorial invitation').click();
	assert.deepEqual([page.control('body').value, ...formFiles(page)], ['', 'Invitation.pdf (14 B)']);
	assert.equal(asksBeforeLeaving(page), false, 'WordPress still has it');
	page.button('Remove: Invitation.pdf').focus();
	page.button('Remove: Invitation.pdf').click();
	assert.equal(page.document.activeElement, formPicker(page));
	assert.equal(asksBeforeLeaving(page), true);
	page.button('Cancel').click();
	await waitFor(() => page.confirms.length === 1 && page.control('title').value === '', 'an empty form');

	page.button('Revise and resend: Memorial invitation').click();
	page.choose(formPicker(page), pdf(page));
	await waitFor(() => page.hasButton(`Remove: ${PDF.fileName}`), 'the new file');
	assert.equal(asksBeforeLeaving(page), true);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	const { attachments, revises, body } = page.writes()[0].body;
	assert.deepEqual([attachments, revises, body], [
		[{ id: 'file-7' }, { fileName: PDF.fileName, mimeType: 'application/pdf', contentBase64: Buffer.from('%PDF').toString('base64') }], INVITATION.id, ''
	]);
});

test('a file that WordPress no longer has leaves the form, and the rest stays', async (t) => {
	const gone = 'A file of this notice is no longer there. Remove it, and add it again.';
	const page = await open(t, answeredBoard([], [NOT_APPROVED]), (request) => (request.body.attachments.some(({ id }) => id)
		? refusal('fileGone', gone)
		: json(elderBoard([]), 201)));
	page.button('Revise and resend: Memorial invitation').click();
	page.set(page.control('title'), 'Invitation for April');
	page.choose(formPicker(page), pdf(page));
	page.button('Send for approval').click();
	await waitFor(() => said(page, 'error') === gone && page.hasButton('Send for approval'), 'the refusal');
	assert.deepEqual([page.control('title').value, ...formFiles(page)], ['Invitation for April', `${PDF.fileName} (4 B)`]);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	const [first, second] = page.writes().map((request) => request.body);
	assert.deepEqual([first.attachments.length, second.attachments.map((file) => file.fileName)], [2, [PDF.fileName]]);
	assert.notEqual(first.id, second.id);
});

test('who approves sees the files, and says which ones were shown', async (t) => {
	const notShown = 'This notice has a file that was not shown to you.';
	let files = [INVITATION_PDF];
	const page = startConsole(t, {
		module: 'announcements',
		answer: (request) => {
			if (request.method === 'GET') return json(approverBoard([], { ...contract.approver, waiting: [{ ...withFiles(INVITATION, files), mine: false }, ELDERS_NEW] }));
			if (request.body.attachmentIds?.length === 1) {
				files = [INVITATION_PDF, MAP];
				return refusal('fileNotShown', notShown);
			}
			return json(approverBoard([], { ...contract.approver, waiting: request.body.attachmentIds ? [ELDERS_NEW] : [] }));
		}
	});
	const approve = 'Approve: Memorial invitation, Eli Elder';
	await waitFor(() => page.hasButton(approve), 'the notice');
	const card = () => waiting(page).querySelector('article');
	assert.deepEqual([...card().querySelectorAll('button')].map((item) => item.textContent), ['Download', 'Approve', 'Not approved']);
	assert.ok(inOrder(page, card().querySelector('h3'), card().querySelector('.clm-notice-file'), card().querySelector('.clm-notice-words')));
	page.button(approve).click();
	await waitFor(() => said(page, 'error') === notShown, 'the refusal');
	assert.match(card().textContent, /Invitation\.pdf.*Map\.png/, 'the page is read again');
	page.button(approve).click();
	await waitFor(() => page.writes().length === 2 && !page.hasButton(approve), 'the approval');
	page.button('Approve: Hall cleaning, Eli Elder').click();
	await waitFor(() => page.writes().length === 3, 'one without a file');
	assert.deepEqual(page.writes().map((request) => request.body), [contract.withFile.approve, { attachmentIds: ['file-7', 'file-8'] }, {}]);
});

test('a site that cannot take files tells the Service Overseer so, and still sends a text', async (t) => {
	const setup = 'Files can’t be added until the site uses HTTPS. Notices without files work normally.';
	const page = await open(t, elderBoard([], [], { attachmentsEnabled: false, attachmentsSetupMessage: setup }), () => json(elderBoard([]), 201));
	assert.equal(formPicker(page).disabled, true);
	assert.equal(page.document.getElementById(formPicker(page).getAttribute('aria-describedby')).textContent, setup);
	assert.equal(page.control('body').required, true);
	page.set(page.control('title'), 'Lifts');
	page.set(page.control('body'), 'Who needs a lift?');
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 1, 'the notice');
	assert.equal('attachments' in page.writes()[0].body, false);
});

test('one that waits in an older WordPress, which says nothing of files, has none', async (t) => {
	const { attachments, ...older } = ELDERS_NEW;
	assert.deepEqual(attachments, []);
	const approver = await open(t, approverBoard([], { ...contract.approver, waiting: [older] }), () => json(approverBoard([])));
	assert.equal(waiting(approver).querySelector('.clm-notice-file'), null);
	approver.button('Approve: Hall cleaning, Eli Elder').click();
	await waitFor(() => approver.writes().length === 1, 'the approval');
	assert.deepEqual(approver.writes()[0].body, {});

	const page = await open(t, elderBoard([], [mine(older)]), (request) => json(elderBoard([]), request.path === SEND ? 201 : 200));
	page.button('Take back: Hall cleaning').click();
	await waitFor(() => page.hasButton('Delete this text'), 'the words taken back');
	assert.deepEqual(formFiles(page), []);
	page.button('Send for approval').click();
	await waitFor(() => page.writes().length === 2, 'the notice');
	assert.equal('attachments' in page.writes()[1].body, false);
});

test('Add file on a notice card disables with busy label during upload and restores on failure and success', async (t) => {
	let finishUpload;
	let failNext = true;
	const uploaded = { id: 'f-2', fileName: 'Report.pdf', mimeType: 'application/pdf', byteSize: 4 };
	const page = await open(t, board([notice()]), (request) => {
		if (request.method === 'POST' && request.path === 'announcements/n-1/attachments') {
			return new Promise((resolve) => {
				finishUpload = () => {
					if (failNext) {
						failNext = false;
						resolve(restError('clm_upload_failed', 'Upload failed.', 500));
					} else {
						resolve(json(board([notice({ attachments: [uploaded] })])));
					}
				};
			});
		}
		return null;
	});
	const card = () => page.mount.querySelector('article.clm-card');
	const cardInput = () => card().querySelector('input[type="file"]');
	const addBtn = () => [...card().querySelectorAll('button')].find((btn) => btn.textContent === 'Add file' || btn.textContent === 'Adding file…');

	assert.equal(addBtn().disabled, false);
	assert.equal(addBtn().textContent, 'Add file');
	assert.equal(addBtn().getAttribute('aria-label'), 'Add file: Accounts');
	assert.equal(addBtn().getAttribute('aria-busy'), null);

	// 1. Failing upload enters busy state, blocks duplicate clicks, then restores idle state.
	page.choose(cardInput(), new page.window.File(['%PDF'], 'Report.pdf', { type: 'application/pdf' }));
	await waitFor(() => addBtn().disabled === true && typeof finishUpload === 'function', 'busy Add file button');
	assert.equal(addBtn().textContent, 'Adding file…');
	assert.equal(addBtn().getAttribute('aria-label'), 'Adding file…: Accounts');
	assert.equal(addBtn().getAttribute('aria-busy'), 'true');
	assert.equal(cardInput().disabled, true);
	addBtn().click();
	assert.equal(page.writes().length, 1, 'clicking disabled Add file does not start another upload');

	const releaseFail = finishUpload;
	finishUpload = null;
	releaseFail();
	await waitFor(() => addBtn().disabled === false, 'idle Add file button after failure');
	assert.equal(addBtn().textContent, 'Add file');
	assert.equal(addBtn().getAttribute('aria-label'), 'Add file: Accounts');
	assert.equal(addBtn().getAttribute('aria-busy'), null);
	assert.equal(cardInput().disabled, false);

	// 2. Successful upload enters busy state and redraws cleanly with the added file.
	page.choose(cardInput(), new page.window.File(['%PDF'], 'Report.pdf', { type: 'application/pdf' }));
	await waitFor(() => addBtn().disabled === true && typeof finishUpload === 'function', 'second busy upload');
	assert.equal(addBtn().textContent, 'Adding file…');
	assert.equal(addBtn().getAttribute('aria-busy'), 'true');
	finishUpload();
	await waitFor(() => page.hasButton('Remove: Report.pdf'), 'uploaded attachment rendered');
	assert.equal(addBtn().disabled, false);
	assert.equal(addBtn().textContent, 'Add file');
	assert.equal(addBtn().getAttribute('aria-busy'), null);
});

test('Edit notice adds and removes files inline without losing unsaved text or dropping focus', async (t) => {
	const firstFile = { id: 'f-1', fileName: 'Roster.pdf', mimeType: 'application/pdf', byteSize: 2048, download: { url: 'https://example.test/download/f-1' } };
	const secondFile = { id: 'f-2', fileName: 'Map.png', mimeType: 'image/png', byteSize: 4096, download: { url: 'https://example.test/download/f-2' } };
	let current = notice({ attachments: [firstFile], revision: 'r-1' });
	const page = await open(t, board([current]), (request) => {
		if (request.method === 'DELETE' && request.path === 'announcements/n-1/attachments/f-1') {
			// Meanwhile somebody else limited it to the elders: the answer has that too.
			current = { ...current, attachments: [], audienceType: 'elders', audienceLabel: 'Elders', revision: 'r-2' };
			return json(board([current]));
		}
		if (request.method === 'POST' && request.path === 'announcements/n-1/attachments') {
			current = { ...current, attachments: [secondFile], revision: 'r-3' };
			return json(board([current]));
		}
		if (request.method === 'PATCH' && request.path === 'announcements/n-1') {
			current = { ...current, ...request.body, revision: 'r-4' };
			return json(board([current]));
		}
		return null;
	});

	page.button('Edit: Accounts').click();
	const form = page.mount.querySelector('form');
	page.set(page.control('title'), 'Accounts (draft)');
	page.set(page.control('body'), '');
	assert.equal(textLabel(page), 'Text (optional)');
	assert.ok(form.querySelector('button[aria-label="Download: Roster.pdf"]'));

	// Remove inline inside Edit notice form.
	const removeBtn = form.querySelector('button[aria-label="Remove: Roster.pdf"]');
	removeBtn.focus();
	removeBtn.click();
	await waitFor(() => textLabel(page) === 'Notice text (plain text)', 'text label updates after inline removal');
	assert.equal(page.control('title').value, 'Accounts (draft)', 'unsaved title preserved');
	assert.equal(page.control('body').value, '', 'unsaved body preserved');
	assert.ok(form.contains(page.document.activeElement), 'focus remains inside Edit notice form after removal');

	// Add inline inside Edit notice form.
	const editInput = form.querySelector('.clm-edit-notice-files input[type="file"]');
	page.choose(editInput, new page.window.File(['PNG'], 'Map.png', { type: 'image/png' }));
	await waitFor(() => textLabel(page) === 'Text (optional)' && form.textContent.includes('Map.png'), 'inline file added');
	assert.equal(page.control('title').value, 'Accounts (draft)');
	assert.equal(page.control('body').value, '');
	assert.ok(form.contains(page.document.activeElement), 'focus remains inside Edit notice form after add');

	// A file and the form go on the version that was opened, so WordPress can refuse them: the form
	// still says that the notice is for everyone. The empty body stays, with the attached file.
	assert.equal(page.writes().find((req) => req.method === 'POST').body.revision, 'r-1');
	page.button('Save changes').click();
	await waitFor(() => page.hasButton('Post notice'), 'notice saved');
	const patchReq = page.writes().find((req) => req.method === 'PATCH');
	assert.equal(patchReq.body.title, 'Accounts (draft)');
	assert.equal(patchReq.body.body, '');
	assert.equal(patchReq.body.revision, 'r-1');
});

test('Notice Board Download restores focus on success and keeps error banner focus on failure', async (t) => {
	const file = {
		id: 'f-1',
		fileName: 'Letter.pdf',
		mimeType: 'application/pdf',
		byteSize: 2048,
		download: {
			method: 'POST',
			action: '/wp-admin/admin-post.php',
			fields: { action: 'clm_announcement_attachment_download', announcement_id: 'n-1', media_id: 'f-1', _wpnonce: 'abc' }
		}
	};
	let downloadStatus = 200;
	const page = await open(t, board([notice({ attachments: [file] })]), (request) => {
		if (request.path === '/wp-admin/admin-post.php') {
			if (downloadStatus === 200) {
				return new Response('%PDF-1.4', {
					status: 200,
					headers: {
						'Content-Type': 'application/pdf',
						'Content-Disposition': 'attachment; filename="Letter.pdf"'
					}
				});
			}
			return new Response('<!doctype html><html><body>Forbidden</body></html>', {
				status: 403,
				headers: { 'Content-Type': 'text/html; charset=utf-8' }
			});
		}
		return null;
	});
	page.window.URL.createObjectURL = () => 'blob:https://example.test/att-focus';
	page.window.URL.revokeObjectURL = () => {};
	page.window.HTMLAnchorElement.prototype.click = function click() {};

	// 1. Success: disabling drops focus to document.body, and Download regains focus after re-enabling.
	const downloadBtn = page.button('Download: Letter.pdf');
	downloadBtn.focus();
	downloadBtn.click();
	downloadBtn.blur();
	await waitFor(() => page.document.body.textContent.includes('The download has started.') && !downloadBtn.disabled, 'download finished');
	assert.equal(page.document.activeElement, downloadBtn);

	// 2. Error: error alert banner takes and keeps focus after Download re-enables.
	downloadStatus = 403;
	downloadBtn.focus();
	downloadBtn.click();
	downloadBtn.blur();
	await waitFor(() => page.document.body.textContent.includes('This notice attachment could not be downloaded.') && !downloadBtn.disabled, 'download error');
	const errorBanner = page.mount.querySelector('[data-clm-notice-type="error"]');
	assert.ok(errorBanner);
	assert.equal(errorBanner.getAttribute('role'), 'alert');
	assert.equal(page.document.activeElement, errorBanner);
});

test('Notice Board Add file preserves focus across upload error and success including maxAttachments removal', async (t) => {
	const existing = [
		{ id: 'f-1', fileName: 'One.pdf', mimeType: 'application/pdf', byteSize: 4 },
		{ id: 'f-2', fileName: 'Two.pdf', mimeType: 'application/pdf', byteSize: 4 }
	];
	const added = { id: 'f-3', fileName: 'Three.pdf', mimeType: 'application/pdf', byteSize: 4 };
	let failNext = true;
	const page = await open(t, board([notice({ attachments: existing })], { maxAttachments: 3 }), (request) => {
		if (request.method === 'POST' && request.path === 'announcements/n-1/attachments') {
			if (failNext) {
				failNext = false;
				return restError('clm_upload_failed', 'Upload failed.', 500);
			}
			return json(board([notice({ attachments: [...existing, added] })], { maxAttachments: 3 }));
		}
		return null;
	});
	const card = () => page.mount.querySelector('article.clm-card');
	const cardInput = () => card().querySelector('input[type="file"]');
	const addBtn = () => [...card().querySelectorAll('button')].find((btn) => btn.textContent === 'Add file' || btn.textContent === 'Adding file…');

	// 1. Error after native file picker drops focus to document.body: error alert banner holds focus.
	addBtn().focus();
	addBtn().blur();
	assert.equal(page.document.activeElement, page.document.body);
	page.choose(cardInput(), new page.window.File(['%PDF'], 'Three.pdf', { type: 'application/pdf' }));
	await waitFor(() => page.mount.querySelector('[data-clm-notice-type="error"]') && !addBtn().disabled, 'upload error');
	const errorBanner = page.mount.querySelector('[data-clm-notice-type="error"]');
	assert.equal(page.document.activeElement, errorBanner);

	// 2. Success reaching maxAttachments removes Add file; status banner holds focus instead of dropping to body.
	addBtn().focus();
	addBtn().blur();
	assert.equal(page.document.activeElement, page.document.body);
	page.choose(cardInput(), new page.window.File(['%PDF'], 'Three.pdf', { type: 'application/pdf' }));
	await waitFor(() => page.hasButton('Remove: Three.pdf'), 'third attachment rendered');
	assert.equal(addBtn(), undefined, 'Add file button is removed at maxAttachments');
	const successBanner = page.mount.querySelector('[data-clm-notice-type="success"]');
	assert.ok(successBanner);
	assert.equal(page.document.activeElement, successBanner);
});

