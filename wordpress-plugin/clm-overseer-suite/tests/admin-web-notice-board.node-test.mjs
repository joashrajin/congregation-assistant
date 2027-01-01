// The notice board of the administrator web app (assets/admin-web-app.mjs, renderMessagesTab).
import assert from 'node:assert/strict';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { noticeFingerprint, parseCongregationMessages } from '../assets/participant-web-core-v1.mjs';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-board-device';
const pdf = '%PDF-1.7 letter';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function notice(overrides = {}) {
	return {
		id: 'n-1', title: 'Accounts', body: 'First line\nSecond line', category: 'accounts', isPinned: false, isStanding: false,
		audienceType: 'elders', audienceGroupId: null, audienceLabel: 'Elders', authorName: 'Sam Overseer',
		createdAt: '2030-01-10 08:00:00', updatedAt: null, expiresAt: '2030-01-24 08:00:00', mine: true, revision: 'r-1',
		attachments: [{ id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2030-01-10 08:00:00' }],
		...overrides
	};
}

function board(messages, extra = {}) {
	return {
		messages, canSend: true, version: 'a'.repeat(64), groups: [{ id: 3, label: 'Group 3' }], attachmentsEnabled: true,
		attachmentsSetupMessage: '', attachmentMaxBytes: 8 * 1024 * 1024, attachmentMaxTotalBytes: 11 * 1024 * 1024, maxAttachments: 3,
		acceptedAttachmentTypes: ['application/pdf'], ...extra
	};
}

/** The core of a page opened before the notice board: it has no category names or newer focus/label helpers to give the shell. */
async function coreBeforeTheBoard() {
	const today = await readFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	let older = today.replace(/^export (const NOTICE_CATEGORY_LABELS\b)/m, '$1');
	assert.notEqual(older, today, 'the core no longer exports NOTICE_CATEGORY_LABELS');
	const withoutBusy = older.replace(/^export (async function runWithBusyButtonFocus\b)/m, '$1');
	assert.notEqual(withoutBusy, older, 'the core no longer exports runWithBusyButtonFocus');
	older = withoutBusy;
	const withoutLabel = older.replace(/^export (function accessibleLabel\b)/m, '$1');
	assert.notEqual(withoutLabel, older, 'the core no longer exports accessibleLabel');
	const withoutPreviews = withoutLabel.replace(/^export (function (?:createNoticePreviews|noticeFileLabels|noticeFileView)\b)/gm, '$1');
	assert.equal(withoutPreviews.length, withoutLabel.length - 3 * 'export '.length, 'the core no longer exports what shows the files');
	return withoutPreviews;
}

/** [olderCore]: true for coreBeforeTheBoard, or the source of another. [host]: more of what the page hands over. */
async function openBoard(t, first, answer = () => null, navigatorExtras = {}, olderCore = false, overviewMarks = undefined, host = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-board-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		olderCore
			? writeFile(join(directory, 'core'), olderCore === true ? await coreBeforeTheBoard() : olderCore, 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8')
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading"><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p></div>
				<button id="clm-admin-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button">Disconnect</button></section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const { window } = dom;
	window.scrollTo = () => {};
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const requests = [];
	const said = [];
	const globals = {
		document: window.document, window, HTMLElement: window.HTMLElement, HTMLButtonElement: window.HTMLButtonElement,
		CustomEvent: window.CustomEvent, FileReader: window.FileReader, navigator: navigatorExtras,
		fetch: async (url, options) => {
			const { pathname, search } = new URL(String(url));
			const route = pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId, mode: 'admin', scopes: ['schedule:read'], participant: null,
					wpRole: 'clm_coordinator', wpRoleLabel: null, isAdministrator: false
				});
			}
			if (!route.startsWith('messages')) return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
			const request = { method: options.method, route: route + search, body: options.body ? JSON.parse(options.body) : null };
			requests.push(request);
			return request.method === 'GET' && route === 'messages' ? json(typeof first === 'function' ? first() : first) : answer(request);
		}
	};
	const previous = Object.keys(globals).map((key) => [key, Object.getOwnPropertyDescriptor(globalThis, key)]);
	for (const [key, value] of Object.entries(globals)) Object.defineProperty(globalThis, key, { configurable: true, writable: true, value });
	t.after(() => {
		for (const [key, descriptor] of previous) {
			if (descriptor) Object.defineProperty(globalThis, key, descriptor);
			else delete globalThis[key];
		}
		window.close();
	});
	const { helpers = {}, ...connection } = host;
	const session = {
		deviceId, mode: 'admin', scopes: ['schedule:read'], accessToken: 'a'.repeat(43), refreshToken: 'r'.repeat(43),
		accessExpiresAt: '2030-01-20 08:00:00', refreshExpiresAt: '2030-02-20 08:00:00'
	};
	const shell = await admin.mountAdminShell({
		root: window.document.querySelector('.clm-participant-shell'), deviceId, session, privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`, appVersion: '0.1.306', helpers: { showMessage: (text) => said.push(text), overviewMarks, ...helpers },
		getSession: () => session, setSession: () => {}, refreshConnection: async () => session, disconnect: async () => {}, ...connection
	});
	const content = window.document.querySelector('#clm-admin-content');
	const buttons = (root) => [...root.querySelectorAll('button')];
	const button = (name, root = content) => {
		const found = buttons(root).find((item) => (item.getAttribute('aria-label') || item.textContent) === name);
		assert.ok(found, `${name} among ${buttons(root).map((item) => item.getAttribute('aria-label') || item.textContent).join(' | ')}`);
		return found;
	};
	const more = () => window.document.querySelector('[data-clm-admin-view="slot:more"]');
	await waitFor(() => more() && !more().disabled, 'the sections');
	more().click();
	content.querySelector('[data-clm-more-target="messages"]').click();
	await waitFor(() => content.querySelector('article') || content.querySelector('.clm-empty-state'), 'the notice board');
	return {
		window, content, button, requests, said, buttons, unmount: shell.unmount, refresh: () => window.document.querySelector('#clm-admin-refresh').click(),
		dialog: () => window.document.querySelector('.clm-admin-dialog'), proposals: () => content.querySelector('.clm-notice-proposals')
	};
}

test('a notice shows with its lines, who it is for and its file, which opens in the share sheet', async (t) => {
	const shared = [];
	let refused = false;
	const page = await openBoard(t, board([notice()], { canSend: false }), (request) => (
		request.route === 'messages/n-1/attachments/f-1' ? new Response(pdf, { headers: { 'Content-Type': 'application/pdf' } }) : null
	), {
		canShare: () => true,
		share: async ({ files }) => {
			if (!refused) {
				refused = true;
				throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
			}
			shared.push([files[0].name, await files[0].text()]);
		}
	});
	assert.equal(page.requests[0].route, 'messages?board=1', 'without it WordPress sends the shortened list for older apps');
	assert.equal(page.content.querySelector('.clm-message-body').textContent, 'First line\nSecond line');
	assert.match(page.content.textContent, /Accounts · For: Elders/);
	assert.equal(page.content.querySelector('.clm-notice-form'), null, 'only those who can post have the form');
	assert.deepEqual([...page.content.querySelectorAll('article button')].map((item) => item.textContent), ['Open']);

	page.button('Open PDF document').click();
	await waitFor(() => page.said.includes('The file is ready. Tap to open.'), 'the second tap to be asked for');
	const tapBtn = page.button('Tap to open PDF document');
	assert.equal(tapBtn.textContent, 'Tap to open');
	assert.equal(tapBtn.className, 'clm-button clm-button--primary');
	tapBtn.click();
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual(shared, [['Letter.pdf', pdf]]);
	assert.equal(page.requests.filter((request) => request.route.includes('/attachments/')).length, 1);
	await waitFor(() => page.button('Open PDF document').textContent === 'Open', 'the button to reset after the second tap');
	assert.equal(page.button('Open PDF document').className, 'clm-button');
});

test('a new notice is posted with its file; a refused one leaves everything typed', async (t) => {
	let refuse = true;
	const page = await openBoard(t, board([]), (request) => {
		if (request.method !== 'POST') return null;
		if (refuse) return json({ code: 'clm_attachments_unavailable', message: 'The file could not be stored.' }, 503);
		return json(board([notice({ title: request.body.title })]));
	});
	const title = page.content.querySelector('.clm-notice-form input');
	const body = page.content.querySelector('textarea');
	const [category, audience, group, until] = page.content.querySelectorAll('.clm-notice-form select');
	assert.equal(until.value, '30');
	page.button('Post notice').click();
	assert.ok(page.said.includes('Write a title first.'));
	title.value = 'Letter';
	body.value = 'One\nTwo';
	category.value = 'letters';
	audience.value = 'group';
	audience.dispatchEvent(new page.window.Event('change'));
	assert.equal(group.closest('label').hidden, false);
	until.value = 'standing';
	page.content.querySelector('.clm-notice-form input[type="checkbox"]').checked = true;
	const picker = page.content.querySelector('input[type="file"]');
	Object.defineProperty(picker, 'files', { configurable: true, value: [new page.window.File([pdf], 'Letter.pdf', { type: 'application/pdf' })] });
	picker.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => page.content.textContent.includes('Letter.pdf (15 B)'), 'the file');

	assert.equal(page.button('Post notice').className, 'clm-button clm-button--primary');
	page.button('Post notice').click();
	assert.equal(page.button('Post', page.dialog()).className, 'clm-button clm-button--primary');
	assert.match(page.dialog().textContent, /For: Group 3\./);
	assert.equal(page.dialog().querySelector('.clm-message-body').textContent, 'Letter\nOne\nTwo');
	page.button('Post', page.dialog()).click();
	await waitFor(() => page.dialog()?.textContent.includes('The file could not be stored.'), 'the refusal in the dialog');
	page.button('Close', page.dialog()).click();
	assert.equal(body.value, 'One\nTwo');

	refuse = false;
	page.button('Post notice').click();
	page.button('Post', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice posted.'), 'the notice');
	assert.deepEqual(page.requests.at(-1), {
		method: 'POST', route: 'messages?board=1',
		body: {
			title: 'Letter', body: 'One\nTwo', category: 'letters', audienceType: 'group', audienceGroupId: 3, isPinned: true, isStanding: true,
			attachments: [{ fileName: 'Letter.pdf', mimeType: 'application/pdf', contentBase64: Buffer.from(pdf).toString('base64') }]
		}
	});
	assert.equal(page.content.querySelector('textarea').value, '', 'an empty form for the next one');
	assert.equal(page.content.querySelectorAll('article').length, 1);
});

test('correcting a notice leaves its end date alone, and what is typed for a new one stays', async (t) => {
	const page = await openBoard(t, board([notice()]), (request) => json(board([notice({ title: request.body?.title ?? 'Accounts', isPinned: request.body?.pinned === true })])));
	page.content.querySelector('textarea').value = 'Half a text';
	page.button('Edit Accounts').click();
	const form = page.dialog().querySelector('.clm-notice-form');
	assert.match(form.querySelectorAll('select')[3].selectedOptions[0].textContent, /^Until .*, as now$/);
	form.querySelector('input').value = 'Accounts report';
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'the change');
	assert.deepEqual(page.requests.at(-1), {
		method: 'PATCH', route: 'messages/n-1',
		body: { title: 'Accounts report', body: 'First line\nSecond line', category: 'accounts', audienceType: 'elders', audienceGroupId: null, revision: 'r-1' }
	});
	assert.equal(page.content.querySelector('textarea').value, 'Half a text');

	page.button('Pin Accounts report').click();
	await waitFor(() => page.said.includes('Notice pinned.'), 'the pin');
	page.button('Remove PDF document').click();
	page.button('Remove', page.dialog()).click();
	await waitFor(() => page.said.includes('File removed.'), 'the file to go');
	assert.deepEqual(page.requests.slice(-2).map((request) => `${request.method} ${request.route}`), ['POST messages/n-1/pin', 'DELETE messages/n-1/attachments/f-1']);
	assert.equal(page.content.querySelector('textarea').value, 'Half a text');
});

test('the files that are shown stay where they are while the board is drawn again, and can take the focus', async (t) => {
	const file = (id, fileName, mimeType) => ({ id, fileName, mimeType, byteSize: 3, createdAt: '2030-01-10 08:00:00' });
	const picture = file('f-1', 'One.jpg', 'image/jpeg');
	const letter = file('f-2', 'Letter.pdf', 'application/pdf');
	const answer = (files, over = {}) => board([
		notice({ attachments: files }),
		notice({ id: 'n-2', title: 'Cleaning', revision: 'r-2', attachments: [file('f-3', 'Two.jpg', 'image/jpeg')], ...over }),
	]);
	let send;
	const ready = new Promise((resolve) => { send = resolve; });
	const page = await openBoard(t, answer([picture, letter]), async ({ method, route }) => {
		if (method === 'POST') return json(answer([picture, letter], { isPinned: true }));
		if (method === 'DELETE') return json(answer([letter]));
		assert.match(route, /attachments/);
		await ready;
		return new Response('jpg', { headers: { 'Content-Type': 'image/jpeg' } });
	});
	const images = [];
	const make = page.window.document.createElement.bind(page.window.document);
	page.window.document.createElement = (tag) => {
		const node = make(tag);
		if (tag === 'img') images.push(node);
		return node;
	};
	send();
	await waitFor(() => images.length === 2, 'the pictures');
	images.forEach((image) => image.onload());
	const shown = () => [...page.content.querySelectorAll('.clm-notice-preview img')];
	await waitFor(() => shown().length === 2, 'both pictures on the page');

	page.button('Pin Cleaning').focus();
	page.button('Pin Cleaning').click();
	await waitFor(() => page.said.includes('Notice pinned.'), 'the pin');
	assert.deepEqual(shown(), images, 'the same ones, not read or drawn again');
	assert.equal(page.window.document.activeElement, page.button('Unpin Cleaning'));

	page.button('Remove Picture').focus();
	page.button('Remove Picture').click();
	page.button('Remove', page.dialog()).click();
	await waitFor(() => page.said.includes('File removed.'), 'the file to go');
	assert.deepEqual(shown(), [images[1]]);
	assert.equal(page.window.document.activeElement, page.button('Remove PDF document'), 'the next file, whose buttons were off while it saved');
	assert.equal(page.requests.filter(({ method, route }) => method === 'GET' && route.includes('/attachments/')).length, 2);
});

const { documentOnly } = JSON.parse(await readFile(new URL('../../../contracts/fixtures/mobile-notice-board-v1.json', import.meta.url), 'utf8'));
const [announcements] = documentOnly.postRequest.attachments;

function chooseFile(page, name = announcements.fileName) {
	const picker = page.content.querySelector('.clm-notice-form input[type="file"]');
	const file = new page.window.File([Buffer.from(announcements.contentBase64, 'base64')], name, { type: announcements.mimeType });
	Object.defineProperty(picker, 'files', { configurable: true, value: [file] });
	picker.dispatchEvent(new page.window.Event('change'));
	return waitFor(() => page.buttons(page.content).some((item) => item.getAttribute('aria-label') === `Remove ${name}` && !item.disabled), 'the file');
}

/** What the labels of a form say, in their order; the boxes with a tick are left out. */
const labels = (root) => [...root.querySelectorAll('.clm-notice-form .clm-app-field > span')].map((item) => item.textContent);

test('a title and a document are enough: the document comes before the text, which is then optional', async (t) => {
	const refusal = 'The file could not be stored.';
	let refuse = true;
	const page = await openBoard(t, board([], { textOptional: true }), (request) => {
		if (request.method !== 'POST') return null;
		return refuse ? json({ code: 'clm_attachments_unavailable', message: refusal }, 503) : json(board([documentOnly.message], { textOptional: true }));
	});
	const form = page.content.querySelector('.clm-notice-form');
	const [title, picker] = form.querySelectorAll('input');
	assert.deepEqual(labels(page.content).slice(0, 4), ['Title (up to 120 characters)', 'Document or picture', 'Text (up to 4,000 characters)', 'Category']);
	assert.equal(picker.type, 'file');
	assert.equal(page.window.document.getElementById(picker.getAttribute('aria-describedby')).textContent, 'A PDF or a picture. With a file, the text is optional. Up to 3 files, 11.0 MB together.');

	title.value = documentOnly.postRequest.title;
	page.button('Post notice').click();
	assert.equal(page.said.at(-1), 'Write the text, or add a document or picture.');
	assert.equal(page.dialog(), null);
	const places = [...form.children];
	await chooseFile(page);
	assert.equal(labels(page.content)[2], 'Text (optional)');
	assert.deepEqual([...form.children], places, 'nothing moves');
	page.button('Remove Announcements.pdf').click();
	assert.equal(labels(page.content)[2], 'Text (up to 4,000 characters)');
	page.button('Post notice').click();
	assert.equal(page.dialog(), null, 'without the document it needs a text again');

	await chooseFile(page);
	form.querySelector('select').value = documentOnly.postRequest.category;
	page.button('Post notice').click();
	assert.equal(page.dialog().querySelector('.clm-message-body').textContent, 'Announcements for January\nAnnouncements.pdf');
	page.button('Post', page.dialog()).click();
	await waitFor(() => page.dialog()?.textContent.includes(refusal), 'the refusal in the dialog');
	page.button('Close', page.dialog()).click();
	assert.equal(page.content.querySelector('.clm-notice-form'), form, 'what was typed and chosen is still there');
	assert.deepEqual([title.value, labels(page.content)[2]], [documentOnly.postRequest.title, 'Text (optional)']);

	refuse = false;
	page.button('Post notice').click();
	page.button('Post', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice posted.'), 'the notice');
	assert.deepEqual(page.requests.at(-1).body, { ...documentOnly.postRequest, expiryDays: 30 });
	assert.equal(page.buttons(page.content.querySelector('.clm-notice-form')).length, 0, 'an empty form for the next one');
	assert.equal(labels(page.content)[2], 'Text (up to 4,000 characters)');
});

test('a document that was chosen before anything was typed stays when the board is read again', async (t) => {
	const page = await openBoard(t, board([], { textOptional: true }));
	await chooseFile(page);
	page.refresh();
	await waitFor(() => page.requests.length === 2 && page.content.querySelector('.clm-empty-state'), 'the board');
	assert.ok(page.button('Remove Announcements.pdf'));
	assert.equal(labels(page.content)[2], 'Text (optional)');
});

test('without textOptional, or where no file can be added, a notice needs its text', async (t) => {
	// A plugin before 0.1.330.
	const older = await openBoard(t, board([notice()]));
	older.content.querySelector('.clm-notice-form input').value = 'Letter';
	await chooseFile(older);
	assert.equal(labels(older.content)[2], 'Text (up to 4,000 characters)');
	assert.doesNotMatch(older.content.textContent, /optional/);
	older.button('Post notice').click();
	assert.equal(older.said.at(-1), 'Write the text first.');
	older.button('Edit Accounts').click();
	assert.doesNotMatch(older.dialog().textContent, /optional|Document/);
	older.dialog().querySelector('textarea').value = '';
	older.button('Save', older.dialog()).click();
	assert.ok(older.dialog().textContent.includes('Write the text first.'));
	assert.equal(older.requests.length, 1, 'nothing was sent');

	const setup = 'Files can’t be added yet.';
	const page = await openBoard(t, board([], { textOptional: true, attachmentsEnabled: false, attachmentsSetupMessage: setup }));
	assert.deepEqual(labels(page.content).slice(0, 2), ['Title (up to 120 characters)', 'Text (up to 4,000 characters)']);
	assert.equal(page.content.querySelector('.clm-notice-form').nextElementSibling.textContent, setup);
	page.content.querySelector('.clm-notice-form input').value = 'Letter';
	page.button('Post notice').click();
	assert.equal(page.said.at(-1), 'Write the text first.');
});

test('a notice without a text shows its document under the title, and none of the words older apps get', async (t) => {
	const page = await openBoard(t, board([documentOnly.message, notice({ id: 'n-2' })], { textOptional: true }), () => json(board([documentOnly.message], { textOptional: true })));
	const [card, other] = page.content.querySelectorAll('article');
	assert.doesNotMatch(page.content.textContent, new RegExp(documentOnly.message.body));
	assert.equal(card.querySelector('.clm-message-body'), null, 'no empty paragraph');
	assert.equal(card.querySelector('h4').nextElementSibling.querySelector('button').getAttribute('aria-label'), 'Open PDF document');
	assert.equal(other.querySelector('h4').nextElementSibling.querySelector('button').getAttribute('aria-label'), 'Open PDF document');
	assert.equal(other.querySelector('.clm-notice-attachments').nextElementSibling.textContent, 'First line\nSecond line');

	page.button('Edit Announcements for January').click();
	const form = page.dialog().querySelector('.clm-notice-form');
	assert.equal(form.querySelector('textarea').value, '');
	assert.equal(form.children[1].querySelector('.clm-board-att-heading').textContent, 'Document or picture');
	assert.match(form.children[1].textContent, /Announcements\.pdf.*Open.*Remove.*Files are added and removed at once, without Save\./);
	assert.equal(form.children[2].textContent, 'Text (optional)');
	form.querySelector('input').value = 'Announcements for February';
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'the change');
	const { title, body, revision } = page.requests.at(-1).body;
	assert.deepEqual([title, body, revision], ['Announcements for February', '', documentOnly.message.revision]);
});

test('the text of a notice can be taken away while it has a document, and not without one', async (t) => {
	const notices = board([notice(), notice({ id: 'n-2', title: 'A letter', attachments: [] })], { textOptional: true });
	const page = await openBoard(t, notices, () => json(notices));
	page.button('Edit A letter').click();
	assert.match(page.dialog().textContent, /A PDF or a picture\. With a file, the text is optional\. Files are added and removed at once, without Save\./);
	page.dialog().querySelector('textarea').value = ' ';
	page.button('Save', page.dialog()).click();
	assert.ok(page.dialog().textContent.includes('Write the text, or add a document or picture.'));
	assert.equal(page.requests.length, 1);
	page.dialog().querySelector('textarea').value = notice().body;
	page.button('Close', page.dialog()).click();

	page.button('Edit Accounts').click();
	page.dialog().querySelector('textarea').value = '';
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'the change');
	assert.equal(page.requests.at(-1).body.body, '');
});

test('a text cannot be taken away when somebody took the file off meanwhile, and the list shows that it is gone', async (t) => {
	const { status, code } = documentOnly.noTextAndNoFile;
	const boards = [board([notice()], { textOptional: true }), board([notice({ attachments: [] })], { textOptional: true })];
	const page = await openBoard(t, () => boards.shift(), () => json({ code, message: 'Write the notice first.' }, status));
	page.button('Edit Accounts').click();
	page.dialog().querySelector('textarea').value = '';
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog()?.textContent.includes('Write the notice first.'), 'the refusal in the dialog');
	assert.equal(page.content.querySelector('.clm-notice-attachment-row'), null);
	assert.equal(page.content.querySelector('article .clm-message-body').textContent, notice().body);

	// So does the form, which now asks for the text itself.
	await waitFor(() => !page.dialog().textContent.includes('Text (optional)'), 'the form to follow');
	assert.doesNotMatch(page.dialog().textContent, /Document: /);
	const sent = page.requests.length;
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog().textContent.includes('Write the text, or add a document or picture.'), 'the words of the form');
	assert.equal(page.requests.length, sent);
});

test('the last file of a notice without a text stays, also when this page still shows another one', async (t) => {
	const { status, code } = documentOnly.lastFile;
	const [last] = documentOnly.message.attachments;
	const boards = [[{ ...last, id: 'file-2', fileName: 'Old.pdf' }, last], [last]].map((attachments) => board([{ ...documentOnly.message, attachments }], { textOptional: true }));
	const page = await openBoard(t, () => boards.shift(), () => json({ code, message: 'This notice has no text, so it needs a file.' }, status));
	page.button('Remove PDF document 2').click();
	assert.match(page.dialog().textContent, /Announcements\.pdf is deleted from the notice\./, 'who removes one is told its name');
	page.button('Remove', page.dialog()).click();
	await waitFor(() => page.dialog()?.textContent.includes('so it needs a file.'), 'the refusal in the dialog');
	assert.deepEqual([...page.content.querySelectorAll('.clm-notice-attachment-name')].map((name) => name.textContent.split(' (')[0]), ['PDF document'], 'somebody else removed the other one');
});

test('the last file of a notice without a text stays, and WordPress says why', async (t) => {
	const { status, code } = documentOnly.lastFile;
	const refusal = 'This notice has no text, so it needs a file. Add the new file first, or write a text.';
	const page = await openBoard(t, board([documentOnly.message], { textOptional: true }), () => json({ code, message: refusal }, status));
	page.button('Remove PDF document').click();
	page.button('Remove', page.dialog()).click();
	await waitFor(() => page.dialog()?.textContent.includes(refusal), 'the refusal in the dialog');
	assert.deepEqual(page.requests.map(({ method, route }) => `${method} ${route}`), ['GET messages?board=1', 'DELETE messages/notice-3/attachments/file-3', 'GET messages?board=1'], 'the board is read again: this page may show a file that is gone');
	page.button('Close', page.dialog()).click();
	const card = page.content.querySelector('article');
	assert.equal(card.querySelector('.clm-message-body'), null);
	assert.ok(page.button('Open PDF document', card));
	assert.ok(card.querySelector('input[type="file"]'), 'the new file can be added first');
});

for (const [code, status] of [['clm_stale_row', 409], ['clm_revision_required', 400]]) test(`a notice someone else changed is not saved over, and the list behind the form shows it as it is now (${code})`, async (t) => {
	const old = notice({ audienceType: 'all', audienceLabel: 'All publishers' });
	const now = notice({ revision: 'r-2' });
	const refusal = 'Someone changed this notice after you opened it, so nothing was saved.';
	const boards = [board([old]), board([now])];
	const page = await openBoard(t, () => boards.shift(), (request) => (
		request.body.revision === 'r-2' ? json(board([now])) : json({ code, message: refusal }, status)
	));
	page.button('Edit Accounts').click();
	page.dialog().querySelector('.clm-notice-form input').value = 'Accounts report';
	page.dialog().querySelector('.clm-notice-form input[type="checkbox"]').checked = true;
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog()?.textContent.includes(refusal), 'the refusal in the dialog');
	assert.deepEqual([page.requests.at(-2).body.revision, page.requests.at(-2).body.isPinned], ['r-1', true]);
	assert.match(page.content.querySelector('article').textContent, /For: Elders/);
	assert.equal(page.dialog().querySelector('.clm-notice-form input').value, 'Accounts report', 'what was typed can still be read');

	page.button('Close', page.dialog()).click();
	page.button('Edit Accounts').click();
	assert.equal(page.dialog().querySelectorAll('.clm-notice-form select')[1].value, 'elders');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'the change');
	assert.deepEqual([page.requests.at(-1).body.revision, 'isPinned' in page.requests.at(-1).body], ['r-2', false]);

	const picker = page.content.querySelector('article input[type="file"]');
	Object.defineProperty(picker, 'files', { configurable: true, value: [new page.window.File([pdf], 'More.pdf', { type: 'application/pdf' })] });
	picker.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => page.said.includes('File added.'), 'the file');
	assert.deepEqual(Object.keys(page.requests.at(-1).body), ['contentBase64', 'fileName', 'mimeType', 'revision']);
});

test('a pin that was sent once is sent again after a lost answer', async (t) => {
	const page = await openBoard(t, board([notice()]), (request) => (request.body.isPinned ? json({ code: 'clm_internal_error', message: 'No answer.' }, 500) : json(board([notice()]))));
	page.button('Edit Accounts').click();
	const box = page.dialog().querySelector('.clm-notice-form input[type="checkbox"]');
	box.checked = true;
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.requests.at(-1).body?.isPinned === true && !page.button('Save', page.dialog()).disabled, 'the first try');
	box.checked = false;
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'the second try');
	assert.equal(page.requests.at(-1).body.isPinned, false);
});

test('a plugin from before the notice versions is sent none', async (t) => {
	const page = await openBoard(t, board([notice({ revision: undefined })]), () => json(board([notice()])));
	page.button('Edit Accounts').click();
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'the change');
	assert.equal('revision' in page.requests.at(-1).body, false);
});

test('who posts a notice reads where it shows and for how long, and what turning it off does', async (t) => {
	const page = await openBoard(t, board([notice()]));
	assert.ok(page.content.textContent.includes('A new notice stands at the top of the Overview until it is opened. The pinned one stays there, open; only one can be pinned. All notices are under More, Notice board, until the day you choose or until you turn them off.'));
	assert.ok(page.content.querySelector('.clm-notice-form').textContent.includes('The pinned notice stands open at the top of the Overview, until you unpin it or it ends. Only one can be pinned: pinning this one unpins the other.'));
	page.button('Turn off: Accounts').click();
	assert.ok(page.dialog().textContent.includes('It stops showing for everyone and can’t be turned back on.'));
	assert.equal(page.button('Turn off', page.dialog()).className, 'clm-app-button--danger', 'red, as it cannot be taken back');
});

test('"Mark as read" on the board says the notice is not new any more; the person\'s own never is', async (t) => {
	let marks = null;
	const page = await openBoard(
		t,
		board([notice(), notice({ id: 'n-2', title: 'A letter', body: 'Please read it.', mine: false, attachments: [] })]),
		() => null, {}, false,
		{ load: async () => null, save: async (next) => { marks = next; }, forget: async () => {} }
	);
	const [own, letter] = [...page.content.querySelectorAll('.clm-app-card')].filter((card) => card.querySelector('h4'));
	assert.equal(own.querySelector('.clm-board-read, .clm-board-read-btn'), null);
	const button = page.button('Mark as read: A letter');
	button.focus();
	button.click();
	// What is remembered is what the Overview compares with, which reads the notice with the core's parser.
	const [asRead] = parseCongregationMessages({ messages: [notice({ id: 'n-2', title: 'A letter', body: 'Please read it.', attachments: [] })] });
	assert.deepEqual(marks.openedNotices, [['n-2', noticeFingerprint(asRead)]], 'and only that one');
	assert.equal(letter.querySelector('.clm-board-read').textContent, 'Read');
	assert.equal(letter.querySelector('.clm-board-read-btn'), null);
	assert.equal(letter.ownerDocument.activeElement, letter.querySelector('h4'));
});

test('a page still open from before the update offers every category', async (t) => {
	const values = async (olderCore) => {
		const page = await openBoard(t, board([]), () => null, {}, olderCore);
		return [...page.content.querySelector('.clm-notice-form select').options].map((item) => [item.value, item.textContent]);
	};
	const today = await values(false);
	assert.equal(today.length, 5);
	assert.deepEqual(await values(true), today, 'with only "General", saving a correction would move the notice there');
});

test('removing staged attachments in newNoticeForm retains keyboard focus on the next Remove button, previous Remove button, or file picker', async (t) => {
	const page = await openBoard(t, board([]));
	const picker = page.content.querySelector('input[type="file"]');
	Object.defineProperty(picker, 'files', {
		configurable: true,
		value: [
			new page.window.File([pdf], 'First.pdf', { type: 'application/pdf' }),
			new page.window.File([pdf], 'Second.pdf', { type: 'application/pdf' }),
			new page.window.File([pdf], 'Third.pdf', { type: 'application/pdf' }),
		]
	});
	picker.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => page.content.textContent.includes('Third.pdf'), 'three staged files');

	// Remove middle item (index 1) -> focus moves to next item's Remove button (Third.pdf).
	const removeSecond = page.button('Remove Second.pdf');
	removeSecond.focus();
	removeSecond.click();
	assert.equal(page.window.document.activeElement, page.button('Remove Third.pdf'));

	// Remove last item (index 1 of 2) -> focus moves to previous item's Remove button (First.pdf).
	const removeThird = page.button('Remove Third.pdf');
	removeThird.focus();
	removeThird.click();
	assert.equal(page.window.document.activeElement, page.button('Remove First.pdf'));

	// Remove remaining item -> focus moves to the file picker input.
	const removeFirst = page.button('Remove First.pdf');
	removeFirst.focus();
	removeFirst.click();
	assert.equal(page.window.document.activeElement, picker);
});

test('pinning a notice names the one it takes the pin from', async (t) => {
	let pinned = 'n-2';
	const both = () => board([notice({ isPinned: pinned === 'n-1' }), notice({ id: 'n-2', title: 'Convention badges', isPinned: pinned === 'n-2', attachments: [] })]);
	const page = await openBoard(t, both, (request) => {
		pinned = request.body.pinned ? request.route.split('/')[1] : null;
		return json(both());
	});
	assert.match(page.content.textContent, /The pinned notice stands open at the top of the Overview, until you unpin it or it ends\. Only one can be pinned: pinning this one unpins the other\./);
	page.button('Pin Accounts').click();
	await waitFor(() => page.said.includes('Notice pinned in place of \u201CConvention badges\u201D.'), 'the pin');
	assert.ok(page.button('Pin Convention badges'));
	page.button('Unpin Accounts').click();
	await waitFor(() => page.said.includes('Notice unpinned.'), 'the pin to go');
	page.button('Pin Accounts').click();
	await waitFor(() => page.said.at(-1) === 'Notice pinned.', 'the pin again');
});

test('notice board mutations retain keyboard focus without dropping to document.body and Turn off exposes contextual aria-labels', async (t) => {
	let notices = [
		notice({
			id: 'n-1',
			title: 'Accounts',
			isPinned: false,
			attachments: [
				{ id: 'f-1', fileName: 'First.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2030-01-10 08:00:00' },
				{ id: 'f-2', fileName: 'Second.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2030-01-10 08:00:00' },
			]
		}),
		notice({
			id: 'n-2',
			title: '',
			body: 'Untitled notice body',
			isPinned: false,
			attachments: []
		}),
	];
	const page = await openBoard(t, () => board(notices), (request) => {
		if (request.route === 'messages/n-1/pin') {
			notices = notices.map((item) => (item.id === 'n-1' ? { ...item, isPinned: request.body.pinned } : item));
			return json(board(notices));
		}
		if (request.method === 'PATCH' && request.route === 'messages/n-1') {
			notices = notices.map((item) => (item.id === 'n-1' ? { ...item, title: request.body.title } : item));
			return json(board(notices));
		}
		if (request.method === 'DELETE' && request.route === 'messages/n-1/attachments/f-1') {
			notices = notices.map((item) => (item.id === 'n-1' ? { ...item, attachments: item.attachments.filter((file) => file.id !== 'f-1') } : item));
			return json(board(notices));
		}
		if (request.method === 'POST' && request.route === 'messages/n-1/attachments') {
			notices = notices.map((item) => (item.id === 'n-1'
				? { ...item, attachments: [...item.attachments, { id: 'f-3', fileName: request.body.fileName, mimeType: request.body.mimeType, byteSize: pdf.length, createdAt: '2030-01-10 08:00:00' }] }
				: item));
			return json(board(notices));
		}
		if (request.route.startsWith('messages/n-1/turn-off')) {
			notices = notices.filter((item) => item.id !== 'n-1');
			return json(board(notices));
		}
		if (request.route.startsWith('messages/n-2/turn-off')) {
			notices = notices.filter((item) => item.id !== 'n-2');
			return json(board(notices));
		}
		return null;
	});

	// Contextual aria-labels on Turn off buttons (titled and untitled fallback).
	assert.equal(page.button('Turn off: Accounts').textContent, 'Turn off');
	assert.equal(page.button('Turn off: this notice').textContent, 'Turn off');

	// Pin -> focus stays on updated Unpin button.
	const pin = page.button('Pin Accounts');
	pin.focus();
	pin.click();
	await waitFor(() => page.said.includes('Notice pinned.'), 'pin');
	assert.equal(page.window.document.activeElement, page.button('Unpin Accounts'));

	// Unpin -> focus stays on updated Pin button.
	const unpin = page.button('Unpin Accounts');
	unpin.focus();
	unpin.click();
	await waitFor(() => page.said.includes('Notice unpinned.'), 'unpin');
	assert.equal(page.window.document.activeElement, page.button('Pin Accounts'));

	// Edit -> focus returns to updated Edit button on the same notice.
	const edit = page.button('Edit Accounts');
	edit.focus();
	edit.click();
	page.dialog().querySelector('.clm-notice-form input').value = 'Accounts updated';
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'correct');
	assert.equal(page.window.document.activeElement, page.button('Edit Accounts updated'));

	// Remove file f-1 -> focus moves to the next attachment's Remove button (Second.pdf, now the only one).
	const removeFile = page.button('Remove PDF document 1');
	removeFile.focus();
	removeFile.click();
	page.button('Remove', page.dialog()).click();
	await waitFor(() => page.said.includes('File removed.'), 'remove file');
	assert.equal(page.window.document.activeElement, page.button('Remove PDF document'));

	// Add a file -> focus stays on Add a file input on the same notice.
	const addPicker = page.content.querySelector('article[data-clm-notice-id="n-1"] input[type="file"]');
	addPicker.focus();
	Object.defineProperty(addPicker, 'files', { configurable: true, value: [new page.window.File([pdf], 'Third.pdf', { type: 'application/pdf' })] });
	addPicker.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => page.said.includes('File added.'), 'add file');
	assert.equal(
		page.window.document.activeElement,
		page.content.querySelector('article[data-clm-notice-id="n-1"] input[type="file"]')
	);

	// Turn off first notice -> focus moves to the next notice's primary action (Pin this notice).
	const turnOffFirst = page.button('Turn off: Accounts updated');
	turnOffFirst.focus();
	turnOffFirst.click();
	page.button('Turn off', page.dialog()).click();
	await waitFor(() => page.said.includes('Notice turned off.') && page.content.querySelectorAll('article').length === 1, 'turn off first');
	assert.equal(page.window.document.activeElement, page.button('Pin this notice'));

	// Turn off last remaining notice -> focus moves to the "Showing now" heading.
	const turnOffLast = page.button('Turn off: this notice');
	turnOffLast.focus();
	turnOffLast.click();
	page.button('Turn off', page.dialog()).click();
	await waitFor(() => page.content.querySelector('.clm-empty-state') !== null, 'turn off last');
	const showingNow = [...page.content.querySelectorAll('h3')].find((heading) => heading.textContent === 'Showing now');
	assert.equal(page.window.document.activeElement, showingNow);
});

for (const olderCore of [false, true]) {
	test(`opening a notice attachment restores focus to Open on needs-tap and error (olderCore=${olderCore})`, async (t) => {
		let failNext = false;
		let refused = false;
		const page = await openBoard(t, board([notice()]), (request) => {
			if (request.route !== 'messages/n-1/attachments/f-1') return null;
			if (failNext) return json({ code: 'unavailable', message: 'Download failed.' }, 500);
			return new Response(pdf, { headers: { 'Content-Type': 'application/pdf' } });
		}, {
			canShare: () => true,
			share: async () => {
				if (!refused) {
					refused = true;
					throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
				}
			}
		}, olderCore);

		// Verify Turn off aria-label works in both current and olderCore modes.
		assert.equal(page.button('Turn off: Accounts').textContent, 'Turn off');

		// A page opened before the update still says the names.
		const open = page.button(olderCore ? 'Open Letter.pdf' : 'Open PDF document');
		open.focus();
		assert.equal(page.window.document.activeElement, open);
		open.click();
		// Simulate browser dropping focus to body when the button is disabled during fetch.
		open.blur();
		await waitFor(() => page.said.includes('The file is ready. Tap to open.') && !open.disabled, 'needs-tap');
		assert.equal(page.window.document.activeElement, open, 'focus returns to Open after needs-tap');

		// Error flow also restores focus when not moved elsewhere.
		failNext = true;
		const second = await openBoard(t, board([notice({ id: 'n-2', attachments: [{ id: 'f-2', fileName: 'Fail.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2030-01-10 08:00:00' }] })]), () => (
			json({ code: 'unavailable', message: 'Download failed.' }, 500)
		), {}, olderCore);
		const failOpen = second.button(olderCore ? 'Open Fail.pdf' : 'Open PDF document');
		failOpen.focus();
		failOpen.click();
		failOpen.blur();
		await waitFor(() => second.said.includes('Download failed.') && !failOpen.disabled, 'download error');
		assert.equal(second.window.document.activeElement, failOpen, 'focus returns to Open after error');

		// Moving focus elsewhere while busy is respected.
		const pin = second.button('Pin Accounts');
		failOpen.focus();
		failOpen.click();
		pin.focus();
		await waitFor(() => !failOpen.disabled, 'second download error');
		assert.equal(second.window.document.activeElement, pin, 'focus moved elsewhere is not stolen');
	});
}

test('a saved change does not take the focus back from the field somebody went on to', async (t) => {
	let answer;
	const page = await openBoard(t, board([notice()]), (request) => (request.route === 'messages/n-1/pin'
		? new Promise((resolve) => { answer = () => resolve(json(board([notice({ isPinned: true })]))); })
		: null));
	const words = page.content.querySelector('.clm-notice-form textarea');
	words.value = 'Bring a friend.';
	words.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	const pin = page.button('Pin Accounts');
	pin.focus();
	pin.click();
	await waitFor(() => answer !== undefined, 'the change to be sent');
	words.focus();
	answer();
	await waitFor(() => page.said.includes('Notice pinned.'), 'pin');
	assert.equal(page.content.querySelector('.clm-notice-form textarea'), words, 'what is being written stays');
	assert.equal(page.window.document.activeElement, words);
});

/* Notices that elders write and the Coordinator or Secretary approves. What ./core does with them is in web-notice-proposals.test.mjs. */

const contract = JSON.parse(await readFile(new URL('../../../contracts/fixtures/mobile-notice-proposals-v1.json', import.meta.url), 'utf8'));
const letter = () => notice({
	id: 'notice-1', title: 'Letter from the branch', body: 'Please read the letter.\nIt is about the convention.', category: 'letters', mine: false, attachments: [], revision: undefined
});
const refusal = (status, code, message) => json({ code: `clm_${code}`, message }, status);

/** WordPress for one account: 'approver' has the list and rights of the contract's approver, 'elder' those of its elder. */
function proposalServer(role, { waiting = contract[role].waiting } = {}) {
	const { canPropose, canApprove } = contract[role];
	const answered = new Map();
	const server = {
		notices: [letter()],
		list: { ...contract[role], waiting },
		// What the next change is answered with, once: 'lost' when it is made and no answer arrives, or a refusal.
		next: null,
		board: () => (canApprove
			? board(server.notices.map((item) => ({ ...item, revision: 'r-1' })), { canApprove })
			: { messages: server.notices, canSend: false, version: 'a'.repeat(64), canPropose }),
		answer: ({ method, route, body }) => {
			const [, proposals, id, action] = route.split('/');
			if (proposals !== 'proposals') return json(server.board());
			if (method === 'GET') return json(server.list);
			const { next } = server;
			server.next = null;
			if (next instanceof Response) return next;
			if (id === undefined) {
				const { title, body: text, category, audienceType, audienceGroupId, isStanding, expiryDays, noticeId = null, attachments = [] } = body;
				const files = attachments.map(({ id: kept, fileName, mimeType, contentBase64 }, index) => (
					kept ? contract.withFile.waiting.attachments[0] : { id: `sent-${index}`, fileName, mimeType, byteSize: Buffer.from(contentBase64, 'base64').length }
				));
				const sent = {
					...contract.elder.waiting[0], id: body.id, kind: noticeId ? 'change' : 'new', noticeId, title, category, audienceType, audienceGroupId, isStanding, expiryDays,
					...(text ? { body: text } : { body: 'See the attached file.', noText: true }), attachments: files,
					current: noticeId ? letter() : null
				};
				server.list = { ...server.list, waiting: [...server.list.waiting.filter((item) => item.id !== body.id), sent] };
			} else {
				const item = server.list.waiting.find((entry) => entry.id === id);
				// The same answer again is quiet; another one is refused.
				if (!item && answered.get(id) !== action) return refusal(409, 'proposal_not_open', 'That notice was already answered or taken back.');
				answered.set(id, action);
				server.list = { ...server.list, waiting: server.list.waiting.filter((entry) => entry.id !== id) };
				if (item?.kind === 'new' && action === 'approve') server.notices = [...server.notices, { ...letter(), id: 'n-new', title: item.title, body: item.body }];
			}
			if (next === 'lost') throw new TypeError('Failed to fetch');
			return json(server.list);
		}
	};
	return server;
}

const openServer = (t, server, olderCore = false, host = {}, navigatorExtras = {}) => openBoard(t, () => server.board(), server.answer, navigatorExtras, olderCore, undefined, host);
const asked = (page) => page.requests.map(({ method, route }) => `${method} ${route}`);
const texts = (nodes) => [...nodes].map((node) => node.textContent);
const field = (page, label) => [...page.dialog().querySelectorAll('label')].find((node) => node.textContent.startsWith(label)).querySelector('input, select, textarea');

test('what elders wrote waits above the notices for who approves it: one question, and then it is on the board', async (t) => {
	const server = proposalServer('approver');
	server.list.waiting = [server.list.waiting[0], server.list.waiting[1], { ...server.list.waiting[1], id: '11111111-2222-4333-8444-555555555555', title: 'An older change', outdated: true, current: null }];
	const page = await openServer(t, server);
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	assert.deepEqual(texts(page.content.querySelectorAll('h2, h3')), ['Notice board', 'Waiting for approval', 'New notice', 'Showing now']);
	assert.deepEqual(texts(page.proposals().querySelectorAll('article button')), ['Approve', 'Not approved', 'Approve', 'Not approved', 'Not approved'], 'one that is out of date can only be declined');
	assert.match(page.proposals().textContent, /From Eli Elder.*Now.*After the change.*Text \(changed\).*Answered in the last 30 days/s);
	assert.equal(page.buttons(page.proposals()).some((button) => button.textContent === 'Write a notice'), false, 'who approves posts at once, as before');
	assert.deepEqual(texts(page.content.querySelectorAll('.clm-app-card .clm-notice-actions button')), ['Pin', 'Edit', 'Turn off']);

	page.content.querySelector('.clm-notice-form textarea').value = 'Half a text';
	const before = page.requests.length;
	page.button('Approve: Hall cleaning').click();
	assert.match(page.dialog().textContent, /Approve this notice\?.*from Eli Elder.*For: Group 3/s);
	assert.equal(page.requests.length, before, 'nothing is sent before the answer to the question');
	page.button('Approve', page.dialog()).click();
	assert.equal(page.dialog(), null);
	await waitFor(() => page.said.includes('Approved: Hall cleaning.'), 'the approval');
	assert.deepEqual(asked(page).slice(before), [`POST messages/proposals/${contract.sendNew.id}/approve`, 'GET messages?board=1']);
	assert.deepEqual(texts(page.content.querySelectorAll('.clm-app-card h4')), ['Letter from the branch', 'Hall cleaning']);
	assert.equal(page.proposals().querySelectorAll('article').length, 2);
	assert.equal(page.content.querySelector('.clm-notice-form textarea').value, 'Half a text', 'what is written for a new notice stays');

	page.button('Not approved: Letter from the branch').click();
	assert.match(page.dialog().textContent, /Answer “Not approved”\?/);
	const reason = field(page, 'Reason');
	reason.value = 'I put it on the board myself.';
	reason.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	page.button('Close', page.dialog()).click();
	page.button('Not approved: Letter from the branch').click();
	assert.equal(field(page, 'Reason').value, 'I put it on the board myself.', 'it is kept until it is sent');
	server.next = refusal(400, 'invalid_input', 'The reason can’t be read.');
	page.button('Not approved', page.dialog()).click();
	await waitFor(() => page.dialog()?.querySelector('[role="alert"]').textContent.includes('can’t be read'), 'the refusal in the dialog');
	assert.equal(page.button('Close', page.dialog()).disabled, false);
	page.button('Not approved', page.dialog()).click();
	await waitFor(() => page.said.includes('Not approved: Letter from the branch.'), 'the other answer');
	assert.equal(page.dialog(), null);
	const { method, route, body } = page.requests.at(-1);
	assert.deepEqual([`${method} ${route}`, body], [`POST messages/proposals/${contract.sendChange.id}/decline`, { note: 'I put it on the board myself.' }]);
});

test('after Approve without an answer the same tap again is quiet, and the notice is on the board once', async (t) => {
	const server = proposalServer('approver');
	const page = await openServer(t, server);
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	server.next = 'lost';
	const approve = () => {
		page.button('Approve: Hall cleaning').click();
		page.button('Approve', page.dialog()).click();
	};
	const before = page.said.length;
	approve();
	await waitFor(() => page.said.length > before && !page.button('Approve: Hall cleaning').disabled, 'the lost answer');
	assert.match(page.said.at(-1), /connect/i);
	assert.equal(page.said.some((text) => text.startsWith('Approved')), false);
	assert.equal(page.content.querySelectorAll('.clm-app-card h4').length, 1);

	approve();
	await waitFor(() => page.said.includes('Approved: Hall cleaning.'), 'the second answer');
	assert.equal(asked(page).filter((request) => request.endsWith('/approve')).length, 2);
	assert.deepEqual(texts(page.content.querySelectorAll('.clm-app-card h4')), ['Letter from the branch', 'Hall cleaning']);
	assert.deepEqual(texts(page.proposals().querySelectorAll('article h4')), ['Letter from the branch']);
});

test('an approval whose board cannot be read again leaves the page as it is', async (t) => {
	const server = proposalServer('approver');
	const page = await openServer(t, server);
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	const { board: read } = server;
	server.board = () => { throw new TypeError('Failed to fetch'); };
	page.button('Approve: Hall cleaning').click();
	page.button('Approve', page.dialog()).click();
	await waitFor(() => page.said.includes('Approved: Hall cleaning.'), 'the approval');
	assert.deepEqual(texts(page.content.querySelectorAll('.clm-app-card h4')), ['Letter from the branch']);
	assert.equal(page.proposals().querySelectorAll('article').length, 1, 'the next one can be answered');
	server.board = read;
	page.refresh();
	await waitFor(() => page.content.querySelectorAll('.clm-app-card h4').length === 2, 'the board');
});

test('a correction can make a change that waits out of date, so what waits is read after it', async (t) => {
	const server = proposalServer('approver');
	const page = await openServer(t, server);
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	server.list = { ...server.list, waiting: [{ ...server.list.waiting[1], outdated: true }] };
	page.button('Edit Letter from the branch').click();
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.proposals().textContent.includes('so it can’t be approved any more.'), 'the list read again');
	assert.deepEqual(texts(page.proposals().querySelectorAll('article button')), ['Not approved']);
});

test('an administrator who is an elder writes for approval, and has none of the buttons that change the board', async (t) => {
	const server = proposalServer('elder', { waiting: [] });
	server.notices = [{ ...letter(), attachments: notice().attachments }];
	const page = await openServer(t, server);
	await waitFor(() => asked(page).includes('GET messages/proposals'), 'the list');
	assert.deepEqual(texts(page.content.querySelectorAll('button')), ['Write a notice', 'Revise and resend', 'Revise and resend', 'Open', 'Mark as read', 'Change']);
	assert.equal(page.content.querySelector('.clm-notice-form, input'), null);

	const write = page.button('Write a notice');
	write.focus();
	write.click();
	await waitFor(() => page.dialog(), 'the form');
	assert.match(page.dialog().textContent, /The coordinator or secretary reads it first\. Until then only you and they can see it\./);
	assert.equal(page.dialog().querySelector('input[type="checkbox"]'), null, 'no pin');
	page.button('Send for approval', page.dialog()).click();
	assert.match(page.dialog().querySelector('[role="alert"]').textContent, /Write a title first/);
	field(page, 'Title').value = 'Hall cleaning';
	field(page, 'Text').value = contract.sendNew.body;
	server.next = refusal(409, 'too_many_proposals', '10 of your notices wait for approval already.');
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => page.dialog()?.querySelector('[role="alert"]').textContent.includes('10 of your notices wait'), 'the refusal in the dialog');
	assert.equal(field(page, 'Text').value, contract.sendNew.body);
	assert.equal(page.button('Close', page.dialog()).disabled, false);
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => page.said.includes('Sent for approval.'), 'the notice sent');
	assert.equal(page.dialog(), null);
	const sent = page.requests.filter(({ method, route }) => method === 'POST' && route === 'messages/proposals').map(({ body }) => body);
	assert.equal(sent.length, 2);
	assert.equal(sent[0].id, sent[1].id);
	assert.deepEqual(Object.keys(sent[1]).sort(), Object.keys(contract.sendNew).sort());
	assert.deepEqual(texts(page.proposals().querySelectorAll('article h4')), ['Hall cleaning']);
	assert.equal(page.content.querySelectorAll('.clm-app-card h4').length, 1, 'it is not on the board');

	page.button('Take back: Hall cleaning').click();
	await waitFor(() => page.dialog(), 'the form with its text');
	assert.equal(field(page, 'Text').value, contract.sendNew.body);
	assert.equal(page.proposals().querySelector('article'), null);
	page.button('Close', page.dialog()).click();
	assert.equal(page.window.document.activeElement, page.button('Write a notice'));
});

test('an administrator who is an elder sends a notice with its document, and opens and keeps it when it is taken back', async (t) => {
	const { send } = contract.withFile;
	const bytes = Buffer.from(send.attachments[0].contentBase64, 'base64');
	const shared = [];
	const server = proposalServer('elder', { waiting: [] });
	const { answer } = server;
	server.answer = (request) => (/\/attachments\//.test(request.route) ? new Response(bytes, { headers: { 'Content-Type': 'application/pdf' } }) : answer(request));
	const page = await openServer(t, server, false, {}, { canShare: () => true, share: async ({ files }) => { shared.push([files[0].name, Buffer.from(await files[0].arrayBuffer())]); } });
	await waitFor(() => asked(page).includes('GET messages/proposals'), 'the list');
	page.button('Write a notice').click();
	await waitFor(() => page.dialog(), 'the form');
	field(page, 'Title').value = send.title;
	const picker = field(page, 'Document or picture');
	const choose = (name) => {
		Object.defineProperty(picker, 'files', { configurable: true, value: [new page.window.File([bytes], name, { type: 'application/pdf' })] });
		picker.focus();
		picker.dispatchEvent(new page.window.Event('change'));
		// A browser takes the focus off a field that is disabled; jsdom leaves it there.
		assert.equal(picker.disabled, true);
		const passing = page.window.document.createElement('button');
		page.window.document.body.append(passing);
		passing.focus();
		passing.remove();
		assert.equal(page.window.document.activeElement, page.window.document.body);
		return waitFor(() => page.dialog().textContent.includes(`${name} (14 B)`) && !page.button('Send for approval', page.dialog()).disabled, 'the file');
	};
	await choose('Invitation.pdf');
	assert.equal(page.window.document.activeElement, picker, 'the field has the focus again');
	await choose('Wrong.pdf');
	const wrong = page.button('Remove Wrong.pdf', page.dialog());
	wrong.focus();
	wrong.click();
	assert.equal(page.window.document.activeElement, page.button('Remove Invitation.pdf', page.dialog()));
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => page.said.includes('Sent for approval.'), 'the notice sent');
	const { id, ...sent } = page.requests.at(-1).body;
	assert.deepEqual({ ...sent, id: send.id }, { ...send, expiryDays: 30 });

	const open = page.button('Open PDF document', page.proposals());
	open.focus();
	open.click();
	open.blur();
	await waitFor(() => shared.length === 1 && !open.disabled, 'the share sheet');
	assert.equal(page.requests.at(-1).route, `messages/proposals/${id}/attachments/sent-0`);
	assert.deepEqual(shared[0], ['Invitation.pdf', bytes]);
	assert.equal(page.window.document.activeElement, open);

	page.button(`Take back: ${send.title}`).click();
	await waitFor(() => page.dialog(), 'the form with what was sent');
	const kept = page.button('Open Invitation.pdf', page.dialog());
	kept.focus();
	kept.click();
	kept.blur();
	await waitFor(() => shared.length === 2 && !kept.disabled, 'the file from the form');
	assert.equal(page.window.document.activeElement, kept, 'the focus stays in the form');
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => page.proposals().querySelector('article'), 'the notice sent again');
	assert.deepEqual(page.requests.at(-1).body.attachments, [{ id: 'sent-0' }]);
	assert.match(page.proposals().querySelector('article').textContent, /PDF document.*Only the file, no text/);
});

test('who approves opens the document that waits, and says which one was shown', async (t) => {
	const waiting = { ...contract.withFile.waiting, mine: false };
	const bytes = Buffer.from(contract.withFile.send.attachments[0].contentBase64, 'base64');
	const shared = [];
	const server = proposalServer('approver', { waiting: [waiting] });
	const { answer } = server;
	server.answer = (request) => (/\/attachments\//.test(request.route) ? new Response(bytes, { headers: { 'Content-Type': 'application/pdf' } }) : answer(request));
	let refused = false;
	const page = await openServer(t, server, false, {}, {
		canShare: () => true,
		share: async ({ files }) => {
			if (!refused) {
				refused = true;
				throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
			}
			shared.push(files[0].name);
		}
	});
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	page.button('Open PDF document').click();
	await waitFor(() => page.said.includes('The file is ready. Tap to open.'), 'the second tap to be asked for');
	page.button('Tap to open PDF document').click();
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual(asked(page).filter((request) => request.includes('/attachments/')), [`GET messages/proposals/${waiting.id}/attachments/${waiting.attachments[0].id}`]);

	page.button(`Approve: ${waiting.title}`).click();
	assert.match(page.dialog().textContent, /For: All publishers\. Attached: PDF document\./);
	page.button('Approve', page.dialog()).click();
	await waitFor(() => page.said.includes(`Approved: ${waiting.title}.`), 'the approval');
	assert.deepEqual(page.requests.find(({ route }) => route.endsWith('/approve')).body, contract.withFile.approve);
});

test('a change to a notice is sent on the version that was read, and the board stays as it is', async (t) => {
	const server = proposalServer('elder', { waiting: [] });
	const page = await openServer(t, server);
	await waitFor(() => asked(page).includes('GET messages/proposals'), 'the list');
	const before = page.requests.length;
	page.button('Change: Letter from the branch').click();
	await waitFor(() => page.dialog(), 'the form');
	// What it says is read after its version, so the two never belong to different texts.
	assert.deepEqual(asked(page).slice(before), ['GET messages/proposals', 'GET messages?board=1']);
	assert.match(page.dialog().textContent, /The notice stays as it is until your change is approved\./);
	field(page, 'Text').value = contract.sendChange.body;
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => page.said.includes('Sent for approval.'), 'the change sent');
	const { id, ...sent } = page.requests.at(-1).body;
	const expected = { ...contract.sendChange };
	delete expected.id;
	assert.match(id, /^[0-9a-f-]{36}$/);
	assert.deepEqual(sent, expected);
	assert.equal(page.content.querySelector('.clm-app-card .clm-message-body').textContent, letter().body);
	assert.deepEqual(texts(page.proposals().querySelectorAll('article button')), ['Take back']);
});

test('without the rights, the route or the newer core the board is as before, and nothing more is asked', async (t) => {
	// A plugin before 0.1.322 says nothing of either right.
	const older = await openBoard(t, board([notice()]), () => null);
	const buttons = texts(older.content.querySelectorAll('button'));
	assert.deepEqual(asked(older), ['GET messages?board=1']);
	assert.equal(older.proposals().hidden, true);

	// The rights without the route, as while the plugin is being replaced.
	const between = await openBoard(t, board([notice()], { canApprove: true }), () => refusal(404, 'rest_no_route', 'No route was found.'));
	await waitFor(() => asked(between).includes('GET messages/proposals'), 'the list');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.deepEqual(texts(between.content.querySelectorAll('button')), buttons);
	assert.equal(between.proposals().hidden, true);

	// A page opened before the update keeps its older ./core.
	const page = await openBoard(t, { ...board([notice()]), canApprove: true, canPropose: true }, () => null, {}, await coreWithoutSharedUiBuilders());
	assert.equal(page.proposals(), null);
	assert.deepEqual(texts(page.content.querySelectorAll('button')), buttons);
	assert.deepEqual(asked(page), ['GET messages?board=1']);
});

test('what waits is never saved on the device, and is gone from the page with the connection', async (t) => {
	const saved = [];
	const offline = {
		isEnabled: () => true, saveSnapshot: async (...entry) => { saved.push(entry); return true; }, loadSnapshot: async () => null, listMaps: async () => [],
		pruneForScopes: async () => {}, clearAll: async () => {}, formatSavedCopyTime: () => '10:00', shouldFallbackToOffline: () => true
	};
	const server = proposalServer('approver');
	let ended = null;
	let alive = true;
	const page = await openBoard(t, () => server.board(), (request) => (alive ? server.answer(request) : refusal(401, 'unauthorized', 'Pair this device again.')), {}, false, undefined, {
		helpers: { offline },
		refreshConnection: async () => { throw Object.assign(new Error('This device was disconnected.'), { connectionEnded: true, status: 401 }); },
		connectionEnded: (error) => { ended = error; }
	});
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	const node = page.proposals();
	assert.ok(saved.length > 0, 'something is saved');
	const { localStorage, sessionStorage } = page.window;
	assert.doesNotMatch(JSON.stringify([saved, { ...localStorage }, { ...sessionStorage }]), /Hall cleaning|Letter from the branch|Eli Elder/);

	alive = false;
	page.button('Approve: Hall cleaning').click();
	page.button('Approve', page.dialog()).click();
	await waitFor(() => ended !== null, 'the end of the connection');
	assert.equal(page.content.textContent, '');
	assert.equal(node.textContent, '');
	assert.equal(page.said.some((text) => text.startsWith('Approved')), false);
});

test('disconnecting closes the form, and what was asked for before it brings nothing back', async (t) => {
	const server = proposalServer('elder');
	let release;
	let held = null;
	const page = await openBoard(t, () => server.board(), async (request) => {
		await held;
		return server.answer(request);
	});
	await waitFor(() => page.proposals().querySelector('article'), 'the own notice');
	page.button('Write a notice').click();
	await waitFor(() => page.dialog(), 'the form');
	field(page, 'Text').value = 'Not sent';
	const node = page.proposals();
	held = new Promise((resolve) => { release = resolve; });
	field(page, 'Title').value = 'Not sent either';
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => asked(page).includes('POST messages/proposals'), 'the notice on its way');
	page.unmount();
	assert.equal(node.textContent, '');
	release();
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(node.textContent, '');
	assert.equal(page.dialog(), null);
	assert.equal(page.said.includes('Sent for approval.'), false);
});

test('an answer the device may not give any more takes what waits off the page', async (t) => {
	const server = proposalServer('approver');
	const page = await openServer(t, server);
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	server.next = json({ code: 'clm_mobile_scope_forbidden', message: 'This device is not allowed to perform that action.' }, 403);
	page.button('Approve: Hall cleaning').click();
	page.button('Approve', page.dialog()).click();
	await waitFor(() => page.said.some((text) => text.startsWith('Your responsibilities changed')), 'what is said');
	assert.equal(page.proposals().hidden, true);
	page.refresh();
	await waitFor(() => page.proposals()?.querySelector('article'), 'what waits, as WordPress still gives it');
	assert.equal(page.button('Approve: Hall cleaning').textContent, 'Approve');
});

test('correcting a notice confirms before discarding unsaved edits on Close and Escape, and exits immediately when clean or reverted', async (t) => {
	let releaseSave = null;
	const page = await openBoard(t, board([notice()]), async (request) => {
		if (request.method === 'PATCH' && releaseSave) {
			await releaseSave;
			releaseSave = null;
		}
		return json(board([notice({ title: request.body?.title ?? 'Accounts', body: request.body?.body ?? 'First line\nSecond line' })]));
	});
	const confirmDialog = () => page.window.document.querySelector('.clm-discard-confirm-dialog');
	const pressEscape = () => page.window.document.dispatchEvent(new page.window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));

	// Clean exit on Close and Escape opens no confirmation dialog.
	const trigger = page.button('Edit Accounts');
	trigger.focus();
	trigger.click();
	assert.ok(page.dialog(), 'editor opens');
	page.button('Close', page.dialog()).click();
	assert.equal(confirmDialog(), null);
	assert.equal(page.dialog(), null);

	trigger.focus();
	trigger.click();
	pressEscape();
	assert.equal(confirmDialog(), null);
	assert.equal(page.dialog(), null);
	assert.equal(page.window.document.activeElement, trigger, 'focus returns to trigger on clean Escape');

	// Editing and reverting fields back to original values closes immediately.
	trigger.focus();
	trigger.click();
	const form = page.dialog().querySelector('.clm-notice-form');
	const titleInput = form.querySelector('input[type="text"]');
	const [, audienceSelect, groupSelect] = form.querySelectorAll('select');
	titleInput.value = 'Changed temporarily';
	titleInput.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	titleInput.value = 'Accounts';
	titleInput.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	audienceSelect.value = 'group';
	audienceSelect.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	audienceSelect.value = 'elders';
	audienceSelect.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	assert.equal(groupSelect.closest('label').hidden, true);
	pressEscape();
	assert.equal(confirmDialog(), null, 'reverted fields do not prompt');
	assert.equal(page.dialog(), null);

	// Modifying body up to 4,000 characters and pressing Escape opens discard confirmation.
	trigger.focus();
	trigger.click();
	const editorForm = page.dialog().querySelector('.clm-notice-form');
	const editorBody = editorForm.querySelector('textarea');
	const longText = 'A'.repeat(4000);
	editorBody.value = longText;
	editorBody.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	editorBody.focus();
	pressEscape();
	assert.ok(confirmDialog(), 'discard confirmation opens over editor');
	assert.match(confirmDialog().textContent, /Discard your changes\?/);
	assert.equal(page.window.document.activeElement, page.button('Keep editing', confirmDialog()));

	// Choosing Keep editing closes confirmation, preserves 4,000-char text, and restores editor focus.
	page.button('Keep editing', confirmDialog()).click();
	assert.equal(confirmDialog(), null);
	assert.ok(page.dialog(), 'editor remains open');
	assert.equal(editorBody.value, longText);
	assert.equal(page.window.document.activeElement, editorBody);

	// Modifying category/expiry/pin also triggers confirmation on Close, and Discard changes returns focus to trigger.
	const [editCategory, , , editUntil] = editorForm.querySelectorAll('select');
	const editPin = editorForm.querySelector('input[type="checkbox"]');
	editCategory.value = 'letters';
	editUntil.value = 'standing';
	editPin.checked = true;
	page.button('Close', page.dialog()).click();
	assert.ok(confirmDialog(), 'Close button triggers discard confirmation when dirty');
	page.button('Discard changes', confirmDialog()).click();
	assert.equal(confirmDialog(), null);
	assert.equal(page.dialog(), null);
	assert.equal(page.window.document.activeElement, trigger, 'confirmed discard returns focus to triggering control');

	// While save is in flight, Close and Escape are disabled and cannot open confirmation; saving closes cleanly.
	let finishSave;
	releaseSave = new Promise((resolve) => { finishSave = resolve; });
	trigger.click();
	const savingBody = page.dialog().querySelector('textarea');
	savingBody.value = 'Saved text';
	savingBody.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.button('Close', page.dialog()).disabled === true, 'Close disabled while saving');
	pressEscape();
	page.button('Close', page.dialog()).click();
	assert.equal(confirmDialog(), null, 'no confirmation while save is in flight');
	assert.ok(page.dialog(), 'editor stays open while save is in flight');
	finishSave();
	await waitFor(() => page.said.includes('Notice saved.'), 'save finishes');
	assert.equal(page.dialog(), null);
	assert.equal(confirmDialog(), null);
});

test('a page with an older core asks too before it closes a notice that is being corrected', async (t) => {
	const today = await readFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	const older = today.replaceAll('options.onBeforeDismiss', 'options.notKnownYet');
	assert.notEqual(older, today);
	const page = await openBoard(t, board([notice()]), () => null, {}, older);
	const escape = () => page.window.document.dispatchEvent(new page.window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
	page.button('Edit Accounts').click();
	const text = page.dialog().querySelector('textarea');
	text.value = 'Half a correction';
	text.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	escape();
	const questions = () => page.window.document.querySelectorAll('.clm-discard-confirm-dialog');
	assert.equal(questions().length, 1);
	page.button('Keep editing', questions()[0]).click();
	assert.equal(page.dialog().querySelector('textarea').value, 'Half a correction');
	text.value = notice().body;
	text.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	escape();
	assert.equal(page.dialog(), null);
});

test('a notice ends on the date and at the time it does where the reader is', async (t) => {
	const zone = process.env.TZ;
	process.env.TZ = 'Africa/Johannesburg';
	t.after(() => {
		if (zone === undefined) delete process.env.TZ;
		else process.env.TZ = zone;
	});
	const page = await openBoard(t, board([notice({ createdAt: '2030-01-10 22:30:00', expiresAt: '2030-01-24 22:30:00' })]));
	const card = page.content.querySelector('article').textContent;
	assert.match(card, /11/);
	assert.match(card, /until (?=[^·]*25)(?=[^·]*Jan)(?=[^·]*30)/);
	page.button('Edit Accounts').click();
	assert.match(page.dialog().querySelectorAll('select')[3].selectedOptions[0].textContent, /^Until (?=.*25)(?=.*Jan).*, as now$/);
});

test('an elder reads why a notice was not approved, and sends it again corrected', async (t) => {
	const server = proposalServer('elder', { waiting: [] });
	const page = await openServer(t, server);
	await waitFor(() => page.proposals().querySelector('details'), 'what was answered');
	const [lifts] = contract.elder.answered;
	assert.match(page.proposals().textContent, new RegExp(`Reason: ${lifts.decisionNote}`));
	page.button('Revise and resend: Convention lifts').click();
	assert.match(page.dialog().textContent, /Not approved\. Reason: Please say which days/);
	assert.equal(field(page, 'Text').value, lifts.body);
	field(page, 'Text').value = 'Who needs a lift on Friday?';
	page.button('Close', page.dialog()).click();
	page.button('Revise and resend: Convention lifts').click();
	assert.equal(field(page, 'Text').value, 'Who needs a lift on Friday?', 'what was corrected is still there');
	page.button('Send for approval', page.dialog()).click();
	await waitFor(() => page.said.includes('Sent for approval.'), 'the notice sent');
	assert.notEqual(page.requests.at(-1).body.id, lifts.id);
	assert.deepEqual(texts(page.proposals().querySelectorAll('article h4')), ['Convention lifts']);
});

test('proposal attachment errors and iOS retry prompts stay inside the open modal dialog with focus', async (t) => {
	const waiting = { ...contract.withFile.waiting, mine: true };
	const bytes = Buffer.from(contract.withFile.send.attachments[0].contentBase64, 'base64');
	const shared = [];
	let failFetch = true;
	let refuseFirstShare = true;
	const server = proposalServer('elder', { waiting: [waiting] });
	const { answer } = server;
	server.answer = (request) => {
		if (/\/attachments\//.test(request.route)) {
			if (failFetch) return json({ code: 'clm_file_missing', message: 'The file could not be loaded.' }, 500);
			return new Response(bytes, { headers: { 'Content-Type': 'application/pdf' } });
		}
		return answer(request);
	};
	const page = await openServer(t, server, false, {}, {
		canShare: () => true,
		share: async ({ files }) => {
			if (refuseFirstShare) {
				refuseFirstShare = false;
				throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
			}
			shared.push(files[0].name);
		}
	});
	await waitFor(() => page.proposals().querySelector('article'), 'what waits');
	page.button(`Take back: ${waiting.title}`).click();
	await waitFor(() => page.dialog(), 'the proposal modal');
	const modalNotice = () => page.dialog().querySelector('.clm-app-notice');
	const openBtn = () => page.button(`Open ${waiting.attachments[0].fileName}`, page.dialog());

	// 1. Failing attachment fetch displays error inside the open modal and keeps focus inside it.
	openBtn().focus();
	openBtn().click();
	await waitFor(() => !modalNotice().hidden && /The file could not be loaded\./.test(modalNotice().textContent), 'modal error');
	assert.equal(modalNotice().getAttribute('role'), 'alert');
	assert.ok(modalNotice().classList.contains('clm-app-notice--error'));
	const toastNode = () => page.window.document.querySelector('.clm-admin-toast');
	assert.ok(!toastNode() || toastNode().hidden, 'error toast is not shown behind the modal');
	assert.ok(page.dialog().contains(page.window.document.activeElement), 'keyboard focus stays inside the modal after error');

	// 2. iOS needs-tap prompt renders inside the open modal and keeps focus on the Tap to open button.
	failFetch = false;
	openBtn().focus();
	openBtn().click();
	await waitFor(() => !modalNotice().hidden && modalNotice().textContent === 'The file is ready. Tap to open.', 'modal needs-tap prompt');
	assert.equal(modalNotice().getAttribute('role'), 'status');
	assert.ok(modalNotice().classList.contains('clm-app-notice--success'));
	assert.ok(!toastNode() || toastNode().hidden, 'iOS retry toast is not shown behind the modal');
	const tapBtn = page.button(`Tap to open ${waiting.attachments[0].fileName}`, page.dialog());
	assert.ok(page.dialog().contains(page.window.document.activeElement), 'keyboard focus stays inside the modal on needs-tap');
	assert.equal(page.window.document.activeElement, tapBtn);

	// 3. Tapping "Tap to open" completes sharing.
	tapBtn.click();
	await waitFor(() => shared.length === 1, 'the share sheet');
});

test('Edit notice modal adds and removes files inline without losing unsaved edits or dropping focus', async (t) => {
	const fileOne = { id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2030-01-10 08:00:00' };
	const fileTwo = { id: 'f-2', fileName: 'Map.png', mimeType: 'image/png', byteSize: 4096, createdAt: '2030-01-10 08:05:00' };
	let current = notice({ attachments: [fileOne], revision: 'r-1' });
	const page = await openBoard(t, () => board([current], { textOptional: true }), (request) => {
		if (request.method === 'DELETE' && request.route === 'messages/n-1/attachments/f-1') {
			// Meanwhile somebody else limited it to the elders: the answer has that too.
			current = { ...current, attachments: [], audienceType: 'elders', audienceLabel: 'Elders', revision: 'r-2' };
			return json(board([current], { textOptional: true }));
		}
		if (request.method === 'POST' && request.route === 'messages/n-1/attachments') {
			current = { ...current, attachments: [fileTwo], revision: 'r-3' };
			return json(board([current], { textOptional: true }));
		}
		if (request.method === 'PATCH' && request.route === 'messages/n-1') {
			current = { ...current, ...request.body, revision: 'r-4' };
			return json(board([current], { textOptional: true }));
		}
		return null;
	});

	page.button('Edit Accounts').click();
	const dialog = page.dialog();
	const titleInput = dialog.querySelector('input[type="text"]');
	const bodyInput = dialog.querySelector('textarea');
	titleInput.value = 'Hall Cleaning Roster (draft)';
	titleInput.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	bodyInput.value = '';
	bodyInput.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	assert.ok(dialog.textContent.includes('Text (optional)'));
	assert.ok(page.button('Open Letter.pdf', dialog));

	// Remove the existing file inline via the nested confirmation dialog without closing Edit notice.
	page.button('Remove Letter.pdf', dialog).click();
	const confirmDialog = page.window.document.querySelector('.clm-discard-confirm-dialog');
	assert.ok(confirmDialog);
	assert.match(confirmDialog.textContent, /Remove this file\?/);
	page.button('Remove', confirmDialog).click();
	await waitFor(() => !page.dialog().textContent.includes('Text (optional)'), 'text-optional label updates after inline removal');
	assert.equal(page.dialog(), dialog, 'Edit notice modal remains open');
	assert.equal(titleInput.value, 'Hall Cleaning Roster (draft)', 'unsaved title edit is preserved');
	assert.equal(bodyInput.value, '', 'unsaved body edit is preserved');
	assert.ok(dialog.contains(page.window.document.activeElement), 'focus stays inside Edit notice modal');

	// Add a file inline: text-optional validation turns back on and unsaved edits remain intact.
	const picker = dialog.querySelector('input[type="file"]');
	const chosen = new page.window.File(['%PDF-1.7 map'], 'Map.png', { type: 'image/png' });
	Object.defineProperty(picker, 'files', { configurable: true, value: [chosen] });
	picker.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => page.dialog().textContent.includes('Text (optional)') && page.dialog().textContent.includes('Map.png'), 'inline file added');
	assert.equal(page.dialog(), dialog, 'Edit notice modal remains open after add');
	assert.equal(titleInput.value, 'Hall Cleaning Roster (draft)');
	assert.equal(bodyInput.value, '');
	assert.ok(dialog.contains(page.window.document.activeElement), 'focus stays inside Edit notice modal after add');

	// A file and the form go on the version that was opened, so WordPress can refuse them: the form
	// still says that the notice is for everyone. The empty body is valid because of the new file.
	assert.equal(page.requests.find((req) => req.method === 'POST' && req.route === 'messages/n-1/attachments').body.revision, 'r-1');
	page.button('Save', dialog).click();
	await waitFor(() => page.said.includes('Notice saved.'), 'notice saved');
	const patchReq = page.requests.find((req) => req.method === 'PATCH');
	assert.equal(patchReq.body.title, 'Hall Cleaning Roster (draft)');
	assert.equal(patchReq.body.body, '');
	assert.equal(patchReq.body.revision, 'r-1');
});
