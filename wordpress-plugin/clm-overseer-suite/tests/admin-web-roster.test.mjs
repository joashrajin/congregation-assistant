// @vitest-environment jsdom
// iPhone/iPad web app (admin mode): publishers can be added, with brother or sister chosen
// when adding, and their names and group edited. Brother or sister is then changed only in
// WordPress, so an edit never sends it.
import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderOpsSection } from '../assets/admin-web-ops.mjs';

function directory() {
	return {
		groups: [{ id: 3, label: 'Group 3' }, { id: 4, label: 'Group 4' }],
		participants: [
			{ id: 'p1', groupId: 3, firstName: 'Zelda', lastName: 'Vernon', displayName: 'Zelda Vernon', gender: 'F' },
		],
	};
}

async function mount(section, scopes = ['participants:read', 'participants:write'], write = null) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const requests = [];
	const ctx = {
		scopes,
		profile: {},
		request: vi.fn(async (method, path, options) => {
			requests.push({ method, path, options });
			if (method === 'GET') return directory();
			if (write) return write();
			return { participant: { id: 'p1', groupId: 4, displayName: 'Zelda Vernon' } };
		}),
		helpers: {},
	};
	await renderOpsSection(section, container, ctx);
	return { container, requests };
}

const buttonLabels = (root) => [...root.querySelectorAll('button')].map((b) => b.textContent.trim());
const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const writes = (requests) => requests.filter((request) => request.method !== 'GET');

afterEach(() => {
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe.each(['directory', 'roster'])('the %s section', (section) => {
	it('offers Edit and Add publisher', async () => {
		const { container } = await mount(section);
		expect(buttonLabels(container)).toContain('Edit');
		expect(buttonLabels(container)).toContain('Add publisher');
	});

	it('offers neither without participants:write', async () => {
		const { container } = await mount(section, ['participants:read']);
		expect(buttonLabels(container)).not.toContain('Edit');
		expect(buttonLabels(container)).not.toContain('Add publisher');
	});

	it('edits names and group only, and says where brother or sister is changed', async () => {
		const { container, requests } = await mount(section);
		buttonNamed(container, 'Edit').click();
		const dialog = document.querySelector('.clm-ops-dialog');
		expect(dialog.textContent).toContain('Names and group only.');
		expect(dialog.textContent).toContain('Whether they are a brother or sister is changed in WordPress');
		expect(dialog.querySelectorAll('input[type="radio"]')).toHaveLength(0);

		dialog.querySelector('select').value = '4';
		const save = buttonNamed(dialog, 'Save changes');
		save.click();
		save.click();
		await flush();

		expect(writes(requests)).toHaveLength(1);
		expect(writes(requests)[0].method).toBe('PATCH');
		expect(writes(requests)[0].path).toBe('/participants/p1');
		expect(writes(requests)[0].options.body).toEqual({ firstName: 'Zelda', lastName: 'Vernon', groupId: 4 });
	});

	it.each(['Add publisher', 'Edit'])('names the Group choice with a label, not a loose heading (%s)', async (opener) => {
		const { container } = await mount(section);
		buttonNamed(container, opener).click();
		const dialog = document.querySelector('.clm-ops-dialog');
		const group = dialog.querySelector('select');
		expect(group.labels).toHaveLength(1);
		expect(group.labels[0].querySelector('span').textContent).toBe('Group');
		expect(group.labels[0].className).toBe('clm-ops-field');
		expect([...dialog.querySelectorAll('h4')].map((heading) => heading.textContent)).not.toContain('Group');
		expect(dialog.querySelectorAll('label label')).toHaveLength(0);
	});

	it('adds a publisher only once brother or sister is chosen, with nothing preselected', async () => {
		const { container, requests } = await mount(section);
		buttonNamed(container, 'Add publisher').click();
		const dialog = document.querySelector('.clm-ops-dialog');
		expect(dialog.textContent).toContain('Once added, brother or sister is changed only in WordPress.');
		const radios = [...dialog.querySelectorAll('input[type="radio"]')];
		expect(radios.map((radio) => radio.value)).toEqual(['M', 'F']);
		expect(radios.some((radio) => radio.checked)).toBe(false);
		const genderFieldset = radios[0].closest('fieldset');
		expect(genderFieldset).not.toBeNull();
		expect(genderFieldset.className).toBe('clm-app-fieldset');
		expect(genderFieldset.firstElementChild.tagName).toBe('LEGEND');
		expect(genderFieldset.firstElementChild.className).toBe('clm-ops-dialog-sub');
		expect(genderFieldset.firstElementChild.textContent).toBe('Brother or sister');
		expect(radios[1].closest('fieldset')).toBe(genderFieldset);
		expect(genderFieldset.style.minWidth).toMatch(/^0(px)?$/);
		expect([...dialog.querySelectorAll('h4')].map((heading) => heading.textContent)).not.toContain('Brother or sister');

		const [first, last] = [...dialog.querySelectorAll('input:not([type="radio"])')];
		first.value = 'Thandi';
		last.value = 'Mokoena';
		dialog.querySelector('select').value = '4';
		const save = buttonNamed(dialog, 'Add publisher');
		save.click();
		save.click();
		await flush();
		expect(dialog.textContent).toContain('Choose brother or sister.');
		expect(writes(requests)).toHaveLength(0);

		radios[1].checked = true;
		save.click();
		save.click();
		await flush();
		expect(writes(requests)).toHaveLength(1);
		expect(writes(requests)[0].method).toBe('POST');
		expect(writes(requests)[0].path).toBe('/participants');
		expect(writes(requests)[0].options.body).toEqual({ firstName: 'Thandi', lastName: 'Mokoena', groupId: 4, gender: 'F' });
	});
});

describe('the publisher dialog', () => {
	const overlay = () => document.querySelector('.clm-ops-dialog-overlay');
	const pressEscape = () => document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

	it('stays open on Escape or a tap outside while it saves, and shows why the save failed', async () => {
		let failSave = () => {};
		const { container, requests } = await mount('directory', undefined, () => new Promise((resolve, reject) => {
			failSave = () => reject(new Error('That group is no longer active.'));
		}));
		buttonNamed(container, 'Edit').click();
		const dialog = document.querySelector('.clm-ops-dialog');
		// The first tap arms the button and the second saves.
		const save = buttonNamed(dialog, 'Save changes');
		save.click();
		save.click();
		expect(writes(requests)).toHaveLength(1);
		expect(buttonNamed(dialog, 'Cancel').disabled).toBe(true);
		// The shell's Inbox leaves a dialog marked so in place.
		expect(overlay().hasAttribute('data-clm-saving')).toBe(true);

		pressEscape();
		overlay().click();
		expect(overlay()).not.toBeNull();

		failSave();
		await flush();
		expect(document.body.contains(dialog)).toBe(true);
		expect(dialog.textContent).toContain('That group is no longer active.');
		expect(buttonNamed(dialog, 'Cancel').disabled).toBe(false);
		expect(overlay().hasAttribute('data-clm-saving')).toBe(false);

		// Once the save has answered, Escape closes it again.
		pressEscape();
		expect(overlay()).toBeNull();
	});

	it('closes on a tap outside only until something is typed or chosen', async () => {
		const { container } = await mount('directory');
		// The page behind is kept from scrolling while the dialog is open.
		const pageLocked = () => document.documentElement.classList.contains('clm-dialog-open');
		buttonNamed(container, 'Add publisher').click();
		expect(pageLocked()).toBe(true);
		// A tap inside the dialog is not a tap outside it.
		document.querySelector('.clm-ops-dialog').click();
		expect(overlay()).not.toBeNull();
		overlay().click();
		expect(overlay()).toBeNull();
		expect(pageLocked()).toBe(false);

		buttonNamed(container, 'Add publisher').click();
		const first = document.querySelector('.clm-ops-dialog input:not([type="radio"])');
		first.value = 'Thandi';
		first.dispatchEvent(new Event('input', { bubbles: true }));
		overlay().click();
		expect(overlay()).not.toBeNull();
		expect(first.value).toBe('Thandi');

		buttonNamed(document.querySelector('.clm-ops-dialog'), 'Cancel').click();
		expect(overlay()).toBeNull();

		buttonNamed(container, 'Add publisher').click();
		const radio = document.querySelector('.clm-ops-dialog input[type="radio"]');
		radio.click();
		overlay().click();
		expect(overlay()).not.toBeNull();
		expect(pageLocked()).toBe(true);
		pressEscape();
		expect(overlay()).toBeNull();
		expect(pageLocked()).toBe(false);
	});
});

it('the roster says what this app may change', async () => {
	const { container } = await mount('roster');
	expect(container.textContent).toContain('Add publishers, and change their names and group.');
	expect(container.textContent).toContain('chosen when adding and changed only in WordPress');
});
