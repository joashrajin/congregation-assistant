import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { describe, expect, it } from "vitest";
import {
	SCHEDULE_DRAFT_ARCHIVED_TEXT,
	SCHEDULE_PUBLISH_UNCERTAIN_TEXT,
	classifySchedulePublishFailure,
	schedulePublishWentThrough,
} from "../assets/participant-web-core-v1.mjs";

const adminAppSource = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const adminWebAppSource = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-web-app.mjs"),
	"utf8",
);

/** Extracts and evaluates the classic-script mirrored helpers from admin-app.js. */
function loadWpAdminPublishHelpers() {
	const start = adminAppSource.indexOf("const SCHEDULE_DRAFT_ARCHIVED_TEXT =");
	const end = adminAppSource.indexOf("function openPublishDialog(");
	if (start < 0 || end < 0 || end <= start) {
		throw new Error("Could not locate mirrored publish helpers in admin-app.js");
	}
	const snippet = adminAppSource.slice(start, end);
	const factory = new Function(
		`${snippet}\nreturn { SCHEDULE_DRAFT_ARCHIVED_TEXT, SCHEDULE_PUBLISH_UNCERTAIN_TEXT, classifySchedulePublishFailure, schedulePublishWentThrough };`,
	);
	return factory();
}

describe("Shared publish verification and archive guard across both web clients", () => {
	const wpAdmin = loadWpAdminPublishHelpers();

	const failureCases = [
		["published_already (unprefixed 409)", { status: 409, code: "nothing_to_publish" }, "published_already"],
		["published_already (clm_ prefixed 409)", { status: 409, code: "clm_nothing_to_publish" }, "published_already"],
		["draft_changed (unprefixed 409)", { status: 409, code: "draft_changed" }, "draft_changed"],
		["draft_changed (clm_ prefixed 409)", { status: 409, code: "clm_draft_changed" }, "draft_changed"],
		["month_archived (unprefixed 409)", { status: 409, code: "month_archived" }, "month_archived"],
		["month_archived (clm_ prefixed 409)", { status: 409, code: "clm_month_archived" }, "month_archived"],
		["refused (403 forbidden)", { status: 403, code: "clm_forbidden" }, "refused"],
		["refused (400 bad request)", { status: 400, code: "invalid_param" }, "refused"],
		["refused (422 unprocessable)", { status: 422, code: "validation_failed" }, "refused"],
		["uncertain (500 internal error)", { status: 500, code: "internal_server_error" }, "uncertain"],
		["uncertain (504 gateway timeout)", { status: 504 }, "uncertain"],
		["uncertain (network TypeError)", new TypeError("Failed to fetch"), "uncertain"],
		["uncertain (AbortError timeout)", Object.assign(new Error("The operation was aborted"), { name: "AbortError" }), "uncertain"],
		["uncertain (null error)", null, "uncertain"],
	];

	it("classifies all five failure classes identically in participant-web-core-v1.mjs and admin-app.js", () => {
		for (const [label, error, expected] of failureCases) {
			expect(classifySchedulePublishFailure(error), `core: ${label}`).toBe(expected);
			expect(wpAdmin.classifySchedulePublishFailure(error), `wp-admin: ${label}`).toBe(expected);
		}
	});

	it("confirms publish completion identically when detail.published is true and detail.waiting === 0", () => {
		const detailCases = [
			[{ published: true, waiting: 0 }, true],
			[{ published: true, waiting: 1 }, false],
			[{ published: false, waiting: 0 }, false],
			[{ published: false, waiting: 2 }, false],
			[{ published: true }, false],
			[null, false],
			[undefined, false],
		];
		for (const [detail, expected] of detailCases) {
			expect(schedulePublishWentThrough(detail)).toBe(expected);
			expect(wpAdmin.schedulePublishWentThrough(detail)).toBe(expected);
		}
	});

	it("uses unified Android-matching plain-language copy across core, Admin Web, and WP Admin", () => {
		const expectedArchived = "This month is archived. Restore it in WordPress before you publish it.";
		const expectedUncertain = "WordPress did not answer, so it is not certain that this was published. Check your connection and try again.";

		expect(SCHEDULE_DRAFT_ARCHIVED_TEXT).toBe(expectedArchived);
		expect(SCHEDULE_PUBLISH_UNCERTAIN_TEXT).toBe(expectedUncertain);
		expect(wpAdmin.SCHEDULE_DRAFT_ARCHIVED_TEXT).toBe(expectedArchived);
		expect(wpAdmin.SCHEDULE_PUBLISH_UNCERTAIN_TEXT).toBe(expectedUncertain);
		expect(adminWebAppSource).toContain(expectedArchived);
		expect(adminWebAppSource).toContain(expectedUncertain);
	});

	it("enforces archived transitions, Check status verification, and active-view refresh in both web clients", () => {
		// Admin Web: openPublishSheet checks detail.archived on transitions, switches to Check status, and refreshes via onClose
		const openPublishSheetIdx = adminWebAppSource.indexOf("async function openPublishSheet(");
		const talkDraftsIdx = adminWebAppSource.indexOf("function talkDrafts()");
		const openPublishSheetBody = adminWebAppSource.slice(openPublishSheetIdx, talkDraftsIdx);
		expect(openPublishSheetBody).toContain('failure === "month_archived"');
		expect(openPublishSheetBody).toContain('failure === "uncertain"');
		expect(openPublishSheetBody).toContain("if (detail.archived)");
		expect(openPublishSheetBody).toContain('"Check status"');
		expect(openPublishSheetBody).toContain("Promise.resolve(refresh?.()).then(");

		// WP Admin: openPublishDialog guards detail.archived on initial open & reloads, calls setSubmitDisabled(true), and redraws on close
		const openPublishDialogIdx = adminAppSource.indexOf("function openPublishDialog(");
		const renderDashboardIdx = adminAppSource.indexOf("async function renderDashboard()");
		const openPublishDialogBody = adminAppSource.slice(openPublishDialogIdx, renderDashboardIdx);
		expect(openPublishDialogBody).toContain("submitDisabled: archived");
		expect(openPublishDialogBody).toContain("setSubmitDisabled(true)");
		expect(openPublishDialogBody).toContain("failure === 'month_archived'");
		expect(openPublishDialogBody).toContain("failure === 'uncertain'");
		expect(openPublishDialogBody).toContain("if (latest.archived)");
		expect(openPublishDialogBody).toContain("'Check status'");
		expect(openPublishDialogBody).toContain("onClose:");
		expect(openPublishDialogBody).toContain("redraw().catch");
	});
});
