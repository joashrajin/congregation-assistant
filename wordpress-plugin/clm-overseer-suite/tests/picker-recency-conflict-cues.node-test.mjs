import assert from "node:assert/strict";
import { after, before, describe, it } from "node:test";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { pathToFileURL } from "node:url";

let tempDir = "";
let parseAdminCandidates;
let candidateHistoryLines;
let candidateHistoryHelp;

before(async () => {
	tempDir = mkdtempSync(join(tmpdir(), "clm-picker-recency-"));
	const coreUrl = pathToFileURL(
		resolve("wordpress-plugin/clm-overseer-suite/assets/participant-web-core-v1.mjs"),
	).href;
	const appSrc = readFileSync(
		resolve("wordpress-plugin/clm-overseer-suite/assets/admin-web-app.mjs"),
		"utf8",
	).replaceAll('from "./core"', `from ${JSON.stringify(coreUrl)}`);
	const tmpApp = join(tempDir, "admin-web-app.mjs");
	writeFileSync(tmpApp, appSrc, "utf8");
	const mod = await import(pathToFileURL(tmpApp).href);
	parseAdminCandidates = mod.parseAdminCandidates;
	candidateHistoryLines = mod.candidateHistoryLines;
	candidateHistoryHelp = mod.candidateHistoryHelp;
});

after(() => {
	if (tempDir) rmSync(tempDir, { recursive: true, force: true });
});

describe("Weekend and support picker recency labels and backward compatibility", () => {
	it("parses additive weekend/support recency fields and renders labels matching Android", () => {
		const candidates = parseAdminCandidates({
			candidates: [
				{
					id: "p-never",
					displayName: "Dan Delta",
					workedPreviousWeek: false,
					onSupportRoster: false,
					lastAssignedDate: null,
					lastAssignedForRole: null,
					recentCount: 0,
				},
				{
					id: "p-older",
					displayName: "Ben Beta",
					workedPreviousWeek: false,
					onSupportRoster: true,
					lastAssignedDate: "2026-01-12",
					lastAssignedForRole: "2026-01-04",
					recentCount: 2,
				},
				{
					id: "p-same-role",
					displayName: "Carl Charlie",
					workedPreviousWeek: false,
					conductsWatchtower: true,
					lastAssignedDate: "2026-02-01",
					lastAssignedForRole: "2026-02-01",
					recentCount: 1,
				},
			],
		});

		assert.deepEqual(candidateHistoryLines(candidates[0]), [
			"Not assigned in the last 6 months (0 recent)",
		]);
		assert.deepEqual(candidateHistoryLines(candidates[1]), [
			"Last assigned: 12 Jan 2026 (2 recent)",
			"Last in this role: 4 Jan 2026",
		]);
		assert.equal(candidates[1].onSupportRoster, true);
		assert.deepEqual(candidateHistoryLines(candidates[2]), [
			"Last assigned: 1 Feb 2026 (1 recent)",
		]);
		assert.equal(candidates[2].blockedReason, "Conducts the Watchtower study that day");
		assert.equal(
			candidateHistoryHelp(candidates),
			"The dates and recent counts go back six months.",
		);
	});

	it("remains backward-compatible when recency fields are absent or malformed", () => {
		const legacy = parseAdminCandidates({
			candidates: [
				{ id: "p-1", displayName: "Legacy Brother", workedPreviousWeek: false },
			],
		});
		assert.equal(legacy[0].history, null);
		assert.deepEqual(candidateHistoryLines(legacy[0]), []);
		assert.equal(candidateHistoryHelp(legacy), "");

		const malformed = parseAdminCandidates({
			candidates: [
				{
					id: "p-2",
					displayName: "Malformed Brother",
					lastAssignedDate: "not-a-date",
					lastAssignedForRole: 123,
					recentCount: -5,
				},
			],
		});
		assert.deepEqual(candidateHistoryLines(malformed[0]), [
			"Not assigned in the last 6 months (0 recent)",
		]);
	});

	it("keeps WordPress support roster warnings inline and non-blocking and preserves Watchtower conductor blocking", () => {
		const adminSource = readFileSync(
			resolve("wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
			"utf8",
		);
		assert.ok(adminSource.includes("support/candidates?month="));
		assert.ok(adminSource.includes("Warning: away on this meeting date"));
		assert.ok(adminSource.includes("clm-support-warning"));
		assert.ok(adminSource.includes("candidate?.conductsWatchtower === true && id !== current ? { disabled: true } : {}"));
		assert.ok(adminSource.includes("Last assigned: ${lastDate} (${count} recent)"));
		assert.ok(adminSource.includes("Not assigned in the last 6 months (0 recent)"));

		const opsSource = readFileSync(
			resolve("wordpress-plugin/clm-overseer-suite/assets/admin-web-ops.mjs"),
			"utf8",
		);
		assert.ok(opsSource.includes("Last assigned: ' + lastDate + ' (' + count + ' recent)"));
		assert.ok(opsSource.includes("Not assigned in the last 6 months (0 recent)"));
		assert.ok(opsSource.includes("option.disabled = candidate.conductsWatchtower === true;"));
	});
});
