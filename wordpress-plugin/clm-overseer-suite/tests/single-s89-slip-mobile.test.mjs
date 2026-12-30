// @vitest-environment jsdom
// Tests for single-slip S-89 studentSlips handling in participant-web-core-v1.mjs and admin-web-app.mjs.
import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { accessibleLabel, createPdfShareController, offlineScheduleCopy } from '../assets/participant-web-core-v1.mjs';
import { assertButtonsLabelInName } from './support/label-in-name-guard.mjs';

const adminWebAppPath = resolve(
	process.cwd(),
	'wordpress-plugin/clm-overseer-suite/assets/admin-web-app.mjs',
);

describe('offlineScheduleCopy strips studentSlips', () => {
	it('removes studentSlips alongside supportCopy from offline snapshots', () => {
		const raw = {
			from: '2030-07-01',
			to: '2030-07-31',
			weeks: [
				{
					id: 'week-1',
					weekDate: 'JULY 4',
					supportCopy: { security: 'Secret security text' },
					studentSlips: [
						{
							weekId: 'week-1',
							partId: 'conv',
							classroom: 'main',
							classroomLabel: 'Main hall',
							partNumber: 4,
							title: 'Starting a Conversation',
							studentName: 'Sis Amy Student',
							assistantName: 'Sis Beth Helper',
							month: 7,
							year: 2030,
							message: 'OUR CHRISTIAN LIFE AND MINISTRY MEETING ASSIGNMENT (S-89)\nName: Sis Amy Student',
						},
					],
				},
			],
		};

		const copy = offlineScheduleCopy(raw);
		expect(copy.weeks).toHaveLength(1);
		expect(copy.weeks[0]).not.toHaveProperty('studentSlips');
		expect(copy.weeks[0]).not.toHaveProperty('supportCopy');
		expect(raw.weeks[0].studentSlips).toHaveLength(1);
	});
});

describe('admin-web-app studentSlips contract', () => {
	it('accepts main, aux_1, and aux_2 classrooms and wires schedule/slip-pdf sharing', () => {
		const source = readFileSync(adminWebAppPath, 'utf8');
		expect(source).toContain('["main", "aux_1", "aux_2"].includes(item.classroom)');
		expect(source).toContain('studentSlips: parseStudentSlips(week.studentSlips)');
		expect(source).toContain('schedule/slip-pdf');
		expect(source).toContain('Copy all slips');
		expect(source).toContain('Share PDF');
		expect(source).toContain('adminAccessibleLabel("Copy slip", slipContext)');
		expect(source).toContain('adminAccessibleLabel("Share PDF", slipContext)');
		expect(source).toContain('accessibleContext: slipContext');
		expect(source).toContain('adminAccessibleLabel("Copy all slips", `S-89 for week of ${dateLabel}`)');
	});

	it('keeps S-89 slip buttons WCAG 2.2 SC 2.5.3 compliant across default and needs-tap states', async () => {
		const heading = 'Part 4: Starting a Conversation';
		const dateLabel = '4 Jul 2030';
		const slipContext = `S-89 for ${heading}, week of ${dateLabel}`;

		const card = document.createElement('div');
		const copyBtn = document.createElement('button');
		copyBtn.type = 'button';
		copyBtn.textContent = 'Copy slip';
		copyBtn.setAttribute('aria-label', accessibleLabel('Copy slip', slipContext));

		const shareBtn = document.createElement('button');
		shareBtn.type = 'button';
		shareBtn.textContent = 'Share PDF';
		shareBtn.setAttribute('aria-label', accessibleLabel('Share PDF', slipContext));

		const copyAllBtn = document.createElement('button');
		copyAllBtn.type = 'button';
		copyAllBtn.textContent = 'Copy all slips';
		copyAllBtn.setAttribute('aria-label', accessibleLabel('Copy all slips', `S-89 for week of ${dateLabel}`));

		const status = document.createElement('p');
		card.append(copyBtn, shareBtn, copyAllBtn, status);

		assertButtonsLabelInName(card, 'S-89 slip buttons (default)');
		expect(copyBtn.getAttribute('aria-label')).toBe(`Copy slip: ${slipContext}`);
		expect(shareBtn.getAttribute('aria-label')).toBe(`Share PDF: ${slipContext}`);
		expect(copyAllBtn.getAttribute('aria-label')).toBe(`Copy all slips: S-89 for week of ${dateLabel}`);

		let nextOutcome = 'needs-tap';
		const controller = createPdfShareController({
			button: shareBtn,
			status,
			defaultLabel: 'Share PDF',
			accessibleContext: slipContext,
			deliver: async () => nextOutcome,
		});

		const bytes = new TextEncoder().encode('%PDF-1.7\ncontent\n%%EOF\n');
		expect(await controller.share({
			fetchPdf: async () => ({ bytes, filename: 'S-89_2030_07_04_part_4.pdf' }),
		})).toBe('needs-tap');
		expect(shareBtn.textContent).toBe('Tap to share S-89_2030_07_04_part_4.pdf');
		expect(shareBtn.getAttribute('aria-label')).toBe(`Tap to share S-89_2030_07_04_part_4.pdf: ${slipContext}`);
		assertButtonsLabelInName(card, 'S-89 slip buttons (needs-tap)');

		nextOutcome = 'shared';
		expect(await controller.share()).toBe('shared');
		expect(shareBtn.textContent).toBe('Share PDF');
		expect(shareBtn.getAttribute('aria-label')).toBe(`Share PDF: ${slipContext}`);
		assertButtonsLabelInName(card, 'S-89 slip buttons (settled)');
	});
});
