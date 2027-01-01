// Run with: node --test wordpress-plugin/clm-overseer-suite/tests/maintenance-pdf-import.node-test.mjs
// Every card here is made up.

import assert from 'node:assert/strict';
import test from 'node:test';

import {
	cleanTitleFromFilename,
	normalizeCardCode,
	parseTaskCardPdfFile,
	parseTaskCardTextItems,
} from '../assets/maintenance-pdf-import.mjs';

test('a title comes from the name of the file when the PDF has none', () => {
	assert.equal(cleanTitleFromFilename('3-Garden-Tap-Check.pdf'), 'Garden tap check');
	assert.equal(cleanTitleFromFilename('1_example_gate.pdf'), 'Example gate');
	assert.equal(cleanTitleFromFilename('C:\\cards\\2-Example-Frame.PDF'), 'Example frame');
	assert.equal(cleanTitleFromFilename('.pdf'), 'Task card');
});

test('a code is letters and then a number, also with spaces between its letters', () => {
	assert.equal(normalizeCardCode('EX-01'), 'EX-01');
	assert.equal(normalizeCardCode('E X - G A - 1'), 'EX-GA-1');
	assert.equal(normalizeCardCode('EX - GA - 1 (second version)'), 'EX-GA-1');
	assert.equal(normalizeCardCode('Form EX - 01'), 'EX-01');
	assert.equal(normalizeCardCode('ex-01'), 'EX-01');
	assert.equal(normalizeCardCode('EX\u201301'), 'EX-01', 'a typographic dash');
	for (const none of ['No card code here', 'Page - 2', 'Rev-3', 'January-2030', 'GARDENTAP-1']) {
		assert.equal(normalizeCardCode(none), '', none);
	}
});

test('reads the title, high risk, reminders, headings, long lines and notes', () => {
	const parsed = parseTaskCardTextItems([
		{ page: 1, x: 40, y: 780, height: 22, str: 'EXAMPLE GATE CHECK' },
		{ page: 1, x: 40, y: 735, height: 11, str: 'HIGH RISK' },
		{ page: 1, x: 40, y: 690, height: 10, str: 'TASK DESCRIPTION' },
		{ page: 1, x: 40, y: 672, height: 9, str: 'REMINDER:' },
		{ page: 1, x: 40, y: 656, height: 9, str: '• Tell the others' },
		{ page: 1, x: 48, y: 645, height: 9, str: 'before you move the example gate.' },
		{ page: 1, x: 40, y: 615, height: 10, str: 'TASK' },
		{ page: 1, x: 36, y: 594, height: 9, str: 'FRONT GATE:' },
		{ page: 1, x: 52, y: 576, height: 9, str: 'Open and close the gate and listen for' },
		{ page: 1, x: 52, y: 565, height: 9, str: 'a squeak like PART-77.' },
		{ page: 1, x: 52, y: 545, height: 9, str: 'Count the made-up bolts.' },
		{ page: 1, x: 40, y: 525, height: 9, str: 'NOTE: The gate is' },
		{ page: 1, x: 40, y: 514, height: 9, str: 'an example.' },
		{ page: 1, x: 36, y: 486, height: 9, str: 'BACK GATE:' },
		{ page: 1, x: 52, y: 468, height: 9, str: 'Wave at the back gate.' },
		{ page: 1, x: 40, y: 18, height: 8, str: 'E X - G A - 1' },
	], '1-Gate.pdf');
	assert.equal(parsed.title, 'Example gate check');
	assert.equal(parsed.code, 'EX-GA-1');
	assert.equal(parsed.isHighRisk, true);
	assert.deepEqual(parsed.reminders, ['Tell the others before you move the example gate.']);
	assert.deepEqual(parsed.checklist, [
		{
			heading: 'FRONT GATE',
			items: [
				{ id: 's1-i1', text: 'Open and close the gate and listen for a squeak like PART-77.' },
				{ id: 's1-i2', text: 'Count the made-up bolts.' },
			],
			notes: ['NOTE: The gate is an example.'],
		},
		{ heading: 'BACK GATE', items: [{ id: 's2-i1', text: 'Wave at the back gate.' }], notes: [] },
	]);
});

test('a code just above the foot of the page is not a task as well', () => {
	for (const y of [18, 36, 52]) {
		const parsed = parseTaskCardTextItems([
			{ page: 1, x: 40, y: 780, height: 22, str: 'EXAMPLE GATE CHECK' },
			{ page: 1, x: 40, y: 615, height: 10, str: 'TASK' },
			{ page: 1, x: 36, y: 594, height: 9, str: 'FRONT GATE:' },
			{ page: 1, x: 52, y: 576, height: 9, str: 'Count the made-up bolts.' },
			{ page: 1, x: 40, y, height: 8, str: 'EX-01' },
		], '1-Gate.pdf');
		assert.equal(parsed.code, 'EX-01', `at ${y}`);
		assert.deepEqual(parsed.checklist.flatMap((section) => section.items.map((item) => item.text)), ['Count the made-up bolts.'], `at ${y}`);
	}
});

test('a number in the text is not a code, and what follows the notes heading is left out', () => {
	const parsed = parseTaskCardTextItems([
		{ page: 1, x: 40, y: 690, height: 10, str: 'TASK DESCRIPTION' },
		{ page: 1, x: 40, y: 655, height: 9, str: 'There is a high risk of getting wet.' },
		{ page: 1, x: 40, y: 615, height: 10, str: 'TASK' },
		{ page: 1, x: 36, y: 595, height: 9, str: 'WATER & GARDEN:' },
		{ page: 1, x: 52, y: 576, height: 9, str: 'Look for the washer TAP-9 in the example drawer.' },
		{ page: 1, x: 52, y: 556, height: 9, str: 'Write leaks under NOTES / OTHER below.' },
		{ page: 1, x: 40, y: 520, height: 9, str: 'NOTES / OTHER' },
		{ page: 1, x: 40, y: 480, height: 9, str: 'This line is no task.' },
	], '2-Garden-Tap-Check.pdf');
	assert.equal(parsed.title, 'Garden tap check');
	assert.equal(parsed.code, '');
	assert.equal(parsed.isHighRisk, false);
	assert.deepEqual(parsed.reminders, ['There is a high risk of getting wet.']);
	assert.deepEqual(parsed.checklist, [{
		heading: 'WATER & GARDEN',
		items: [
			{ id: 's1-i1', text: 'Look for the washer TAP-9 in the example drawer.' },
			{ id: 's1-i2', text: 'Write leaks under NOTES / OTHER below.' },
		],
		notes: [],
	}]);
	const spaced = parseTaskCardTextItems([
		{ page: 1, x: 40, y: 615, height: 10, str: 'TASK' },
		{ page: 1, x: 52, y: 576, height: 9, str: 'Turn the example tap.' },
		{ page: 1, x: 40, y: 510, height: 9, str: 'N O T E S' },
		{ page: 1, x: 40, y: 470, height: 9, str: 'No task either.' },
	], '');
	assert.equal(spaced.title, 'Task card');
	assert.deepEqual(spaced.checklist[0].items.map((item) => item.text), ['Turn the example tap.']);
});

test('the boxes of a PDF form say where each item starts', () => {
	const parsed = parseTaskCardTextItems([
		{ page: 1, x: 40, y: 780, height: 20, str: 'EXAMPLE FRAME/SHELF DUSTING' },
		{ page: 1, x: 40, y: 615, height: 10, str: 'TASK' },
		{ page: 1, x: 44, y: 582, height: 8, str: 'N/A' },
		{ page: 1, x: 36, y: 564, height: 9, str: 'Frames' },
		{ page: 1, x: 40, y: 544, height: 9, str: 'N/A Dust every frame within' },
		{ page: 1, x: 140, y: 544, width: 4, height: 9, str: '1' },
		{ page: 1, x: 144.4, y: 544, width: 12, height: 9, str: '0m' },
		{ page: 1, x: 40, y: 530, height: 9, str: 'Straighten the made-up shelf' },
		{ page: 1, x: 40, y: 514, height: 9, str: 'CAUTION: Do not climb' },
		{ page: 1, x: 40, y: 502, height: 9, str: 'on the shelf.' },
		{ page: 1, x: 40, y: 18, height: 8, str: 'EX-03' },
	], '', [{ page: 1, y: 544 }, { page: 1, y: 530 }]);
	assert.equal(parsed.title, 'Example frame/shelf dusting');
	assert.equal(parsed.code, 'EX-03');
	assert.deepEqual(parsed.checklist, [{
		heading: 'Frames',
		items: [
			{ id: 's1-i1', text: 'Dust every frame within 10m' },
			{ id: 's1-i2', text: 'Straighten the made-up shelf' },
		],
		notes: ['CAUTION: Do not climb on the shelf.'],
	}]);
});

test('a file that is no task card is refused before it is read, with the reason, and PDF.js lets it go', async () => {
	const pdfJs = (source) => ({ pdfJsUrl: `data:text/javascript,${encodeURIComponent(source)}`, pdfWorkerUrl: 'x' });
	const file = (size) => ({ name: 'made-up.pdf', size, arrayBuffer: async () => new ArrayBuffer(8) });
	const named = (message) => ({ name: 'TaskCardPdfError', message });
	await assert.rejects(
		parseTaskCardPdfFile({ ...file(26 * 1024 * 1024), arrayBuffer: () => assert.fail('the file was read') }, pdfJs('')),
		named('it is larger than 25 MB')
	);
	globalThis.__clmDestroyed = 0;
	const task = (promise) => pdfJs(`export const getDocument = () => ({ promise: ${promise}, destroy: async () => { globalThis.__clmDestroyed += 1; } });`);
	await assert.rejects(
		parseTaskCardPdfFile(file(8), task('Promise.resolve({ numPages: 21, getPage: () => { throw new Error("A page was read."); } })')),
		named('it has more than 20 pages')
	);
	await assert.rejects(
		parseTaskCardPdfFile(file(8), task('Promise.reject(new Error("Invalid PDF structure."))')),
		named('it is damaged, needs a password or is not a PDF')
	);
	assert.equal(globalThis.__clmDestroyed, 2);
	delete globalThis.__clmDestroyed;
});
