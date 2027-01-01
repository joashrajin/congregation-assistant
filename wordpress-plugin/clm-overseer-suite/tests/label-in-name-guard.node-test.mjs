import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { copyFile, mkdtemp, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import test from "node:test";
import { pathToFileURL } from "node:url";
import { JSDOM } from "jsdom";
import { accessibleLabel } from "../assets/participant-web-core-v1.mjs";
import { assertButtonsLabelInName, assertLabelInName, findLabelInNameViolations, visibleLabelText } from "./support/label-in-name-guard.mjs";

const ASSETS_DIR = resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets");

test("accessibleLabel trims, collapses whitespace, and formats <visibleText>: <context>", () => {
	assert.equal(accessibleLabel("Move up", "Group 1"), "Move up: Group 1");
	assert.equal(accessibleLabel("  Send   early ", " report   for November 2026 "), "Send early: report for November 2026");
	assert.equal(accessibleLabel("Copy all sections", ""), "Copy all sections");
	assert.equal(accessibleLabel("Copy all sections", "   "), "Copy all sections");
	assert.equal(accessibleLabel("Copy all sections", null), "Copy all sections");
	assert.equal(accessibleLabel("", "Fallback label"), "Fallback label");
});

test("assertButtonsLabelInName detects WCAG 2.2 SC 2.5.3 (F96) violations and accepts compliant buttons", () => {
	const makeButton = (text, ariaLabel) => ({
		tagName: "BUTTON",
		textContent: text,
		children: [],
		getAttribute: (name) => (name === "aria-label" ? ariaLabel : null),
	});
	const compliantTree = {
		tagName: "DIV",
		children: [
			makeButton("Send early", "Send early: report for November 2026"),
			makeButton("Copy all sections", "Copy all sections: support team for the week of 21 Dec 2026"),
			makeButton("Close", null),
		],
	};
	assert.deepEqual(findLabelInNameViolations(compliantTree), []);
	assert.doesNotThrow(() => assertButtonsLabelInName(compliantTree, "compliant buttons"));

	const mismatchTree = {
		tagName: "DIV",
		children: [
			makeButton("Send early", "Send the report for November 2026 early"),
			makeButton("Copy all sections", "Copy every support section for the week of 21 Dec 2026"),
		],
	};
	assert.deepEqual(findLabelInNameViolations(mismatchTree), [
		{ visibleText: "Send early", ariaLabel: "Send the report for November 2026 early" },
		{ visibleText: "Copy all sections", ariaLabel: "Copy every support section for the week of 21 Dec 2026" },
	]);
	assert.throws(() => assertButtonsLabelInName(mismatchTree, "mismatch fixture"), /WCAG 2\.2 SC 2\.5\.3/);
});

test("assertLabelInName detects SC 2.5.3 (F96) violations on <label>-wrapped and for-associated form controls without JSDOM", () => {
	const makeEl = (tagName, attrs = {}, children = [], textContent = undefined) => ({
		tagName,
		children,
		...(textContent !== undefined ? { textContent } : {}),
		getAttribute: (name) => (Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null),
	});

	const compliantLabel = makeEl("LABEL", { class: "clm-field" }, [
		makeEl("SPAN", {}, [], "Select month"),
		makeEl("INPUT", { type: "month", "aria-label": "Select month: YYYY-MM" }),
		makeEl("SPAN", { hidden: "" }, [], "Format: YYYY-MM"),
	]);
	assert.equal(visibleLabelText(compliantLabel), "Select month");
	assert.deepEqual(findLabelInNameViolations(compliantLabel), []);
	assert.doesNotThrow(() => assertLabelInName(compliantLabel, "compliant form tree"));

	const mismatchFormTree = makeEl("DIV", {}, [
		makeEl("LABEL", { class: "clm-field" }, [
			makeEl("SPAN", {}, [], "Filter names"),
			makeEl("INPUT", { type: "search", "aria-label": "Filter participant names" }),
		]),
		makeEl("LABEL", { for: "preview-id" }, [], "Copy-ready message preview"),
		makeEl("TEXTAREA", { id: "preview-id", "aria-label": "Weekly assignment message preview" }),
		makeEl("LABEL", { class: "clm-field" }, [
			makeEl("SPAN", {}, [], "Group"),
			makeEl("SELECT", { "aria-label": "Choose congregation group" }, [
				makeEl("OPTION", {}, [], "Group 1"),
			]),
		]),
	]);
	assert.deepEqual(findLabelInNameViolations(mismatchFormTree), [
		{ visibleText: "Filter names", ariaLabel: "Filter participant names" },
		{ visibleText: "Copy-ready message preview", ariaLabel: "Weekly assignment message preview" },
		{ visibleText: "Group", ariaLabel: "Choose congregation group" },
	]);
	assert.throws(() => assertLabelInName(mismatchFormTree, "mismatch form tree"), /WCAG 2\.2 SC 2\.5\.3/);
});

test("admin-web-app.mjs preserves pre-update ./core compatibility by reading accessibleLabel via newerCoreFunction", () => {
	const adminWebSource = readFileSync(resolve(ASSETS_DIR, "admin-web-app.mjs"), "utf8");
	const staticImportMatch = adminWebSource.match(/import\s*\{[\s\S]*?\}\s*from\s*["']\.\/core["'];/);
	assert.ok(staticImportMatch, "expected static ./core import block in admin-web-app.mjs");
	assert.ok(
		!/\baccessibleLabel\b/.test(staticImportMatch[0]),
		"admin-web-app.mjs must not statically import accessibleLabel from ./core",
	);
	assert.match(adminWebSource, /newerCoreFunction\("accessibleLabel"\)/);
	assert.match(adminWebSource, /adminAccessibleLabel\("Send early", `report for \$\{monthLabel\}`\)/);
	assert.match(adminWebSource, /adminAccessibleLabel\(text, context\)/);
});

test("participant-web-app.mjs imports accessibleLabel from ./core and uses it for Send early", () => {
	const participantWebSource = readFileSync(resolve(ASSETS_DIR, "participant-web-app.mjs"), "utf8");
	assert.match(participantWebSource, /import\s*\{[\s\S]*?\baccessibleLabel\b[\s\S]*?\}\s*from\s*["']\.\/core["'];/);
	assert.match(participantWebSource, /accessibleLabel\("Send early", `report for \$\{label\}`\)/);
});

async function mountAdminScheduleWithSlips(t, { stripNewCoreHelpers = false } = {}) {
	const directory = await mkdtemp(join(tmpdir(), "clm-s89-label-in-name-"));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL("../assets/admin-web-app.mjs", import.meta.url), join(directory, "admin-web-app.mjs")),
		copyFile(new URL("../assets/participant-web-core-v1.mjs", import.meta.url), join(directory, "core-real.mjs")),
		writeFile(join(directory, "package.json"), '{"type":"module"}\n', "utf8"),
	]);
	if (stripNewCoreHelpers) {
		const realCoreSource = readFileSync(new URL("../assets/participant-web-core-v1.mjs", import.meta.url), "utf8");
		const stripped = realCoreSource
			.replace(/export function accessibleLabel\(/g, "function _omittedAccessibleLabel(")
			.replace(/export function createPdfShareController\(/g, "function _omittedCreatePdfShareController(");
		await writeFile(join(directory, "core"), stripped, "utf8");
	} else {
		await copyFile(new URL("../assets/participant-web-core-v1.mjs", import.meta.url), join(directory, "core"));
	}

	const admin = await import(pathToFileURL(join(directory, "admin-web-app.mjs")).href);
	const origin = "https://example.test";
	const deviceId = "admin-s89-label-device-1";
	const messages = [];
	const pdfBytes = new TextEncoder().encode("%PDF-1.7\ncontent\n%%EOF\n");
	let shareAttempts = 0;

	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h2 id="clm-admin-title"></h2>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });

	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });

	const navigatorStub = {
		canShare: () => true,
		share: async () => {
			shareAttempts += 1;
			if (shareAttempts === 1) {
				const err = new Error("User activation expired");
				err.name = "NotAllowedError";
				throw err;
			}
		},
	};

	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		Node: dom.window.Node,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		MutationObserver: dom.window.MutationObserver,
		navigator: navigatorStub,
		fetch: async (url) => {
			const parsedUrl = new URL(String(url));
			const route = parsedUrl.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, "");
			if (route === "me") {
				return new Response(JSON.stringify({
					deviceId,
					mode: "admin",
					displayName: "Sam Coordinator",
					wpRole: "clm_coordinator",
					wpRoleLabel: "Coordinator",
					isAdministrator: false,
					participant: null,
					scopes: ["schedule:read"],
					contractVersion: 2,
				}), { status: 200, headers: { "Content-Type": "application/json" } });
			}
			if (route === "schedule") {
				return new Response(JSON.stringify({
					contractVersion: 2,
					today: "2030-01-08",
					weeks: [
						{
							id: "week-1",
							weekDate: "JANUARY 8",
							meetingDate: "2030-01-10",
							weekendDate: "2030-01-13",
							bibleReading: "GENESIS 1-2",
							parts: [],
							supportAssignments: [],
							studentSlips: [
								{
									weekId: "week-1",
									partId: "conv",
									classroom: "main",
									classroomLabel: "Main hall",
									partNumber: 4,
									title: "Starting a Conversation",
									studentName: "Sis Amy Student",
									assistantName: "Sis Beth Helper",
									month: 1,
									year: 2030,
									message: "S-89 Part 4 message",
								},
								{
									weekId: "week-1",
									partId: "follow",
									classroom: "aux_1",
									classroomLabel: "Auxiliary Classroom 1",
									partNumber: 5,
									title: "Following Up",
									studentName: "Bro Carl Student",
									assistantName: "",
									month: 1,
									year: 2030,
									message: "S-89 Part 5 message",
								},
							],
						},
					],
				}), { status: 200, headers: { "Content-Type": "application/json" } });
			}
			if (route === "schedule/slip-pdf") {
				return new Response(pdfBytes, {
					status: 200,
					headers: {
						"Content-Type": "application/pdf",
						"Content-Disposition": 'attachment; filename="S-89_2030_01_10_part_4.pdf"',
					},
				});
			}
			return new Response(JSON.stringify({}), { status: 200, headers: { "Content-Type": "application/json" } });
		},
	};

	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	let shell = null;
	t.after(() => {
		shell?.unmount();
		for (const [name, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});

	const keys = await crypto.subtle.generateKey({ name: "ECDSA", namedCurve: "P-256" }, false, ["sign", "verify"]);
	let session = {
		deviceId,
		mode: "admin",
		scopes: ["schedule:read"],
		accessToken: "C".repeat(43),
		accessExpiresAt: "2030-01-10 09:00:00",
		refreshToken: "D".repeat(43),
		refreshExpiresAt: "2030-02-10 09:00:00",
	};

	shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: "0.1.327",
		helpers: {
			showMessage: (text, tone) => {
				messages.push({ text, tone });
			},
		},
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
		connectionEnded: () => {},
	});

	const waitFor = async (predicate, description) => {
		const started = Date.now();
		while (!predicate()) {
			if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
			await new Promise((resolveDelay) => setTimeout(resolveDelay, 5));
		}
	};

	await waitFor(
		() => [...dom.window.document.querySelectorAll("#clm-admin-nav button")].some((b) => b.textContent.includes("Schedule")),
		"Schedule nav tab",
	);
	const scheduleTab = [...dom.window.document.querySelectorAll("#clm-admin-nav button")]
		.find((b) => b.textContent.includes("Schedule"));
	scheduleTab.click();

	await waitFor(
		() => dom.window.document.querySelectorAll("#clm-admin-content .clm-student-slip-row button").length >= 4,
		"S-89 student slip buttons",
	);

	return { dom, waitFor };
}

for (const stripNewCoreHelpers of [false, true]) {
	const modeLabel = stripNewCoreHelpers ? "pre-update ./core fallback" : "shared ./core";
	test(`Admin Web Schedule S-89 slip buttons satisfy SC 2.5.3 in default and needs-tap states (${modeLabel})`, async (t) => {
		const { dom, waitFor } = await mountAdminScheduleWithSlips(t, { stripNewCoreHelpers });
		const content = dom.window.document.querySelector("#clm-admin-content");
		assert.ok(content);

		assertButtonsLabelInName(content, `admin web schedule S-89 slips default (${modeLabel})`);

		const slipButtons = [...content.querySelectorAll(".clm-student-slip-row button")];
		const copyBtn = slipButtons.find((b) => b.textContent === "Copy slip");
		const shareBtn = slipButtons.find((b) => b.textContent === "Share PDF");
		const copyAllBtn = [...content.querySelectorAll("button")].find((b) => b.textContent === "Copy all slips");
		assert.ok(copyBtn && shareBtn && copyAllBtn);

		assert.match(copyBtn.getAttribute("aria-label") || "", /^Copy slip: S-89 for Part 4: Starting a Conversation, week of /);
		assert.match(shareBtn.getAttribute("aria-label") || "", /^Share PDF: S-89 for Part 4: Starting a Conversation, week of /);
		assert.match(copyAllBtn.getAttribute("aria-label") || "", /^Copy all slips: S-89 for week of /);

		// First click hits NotAllowedError -> needs-tap retry state.
		shareBtn.focus();
		assert.equal(dom.window.document.activeElement, shareBtn);
		shareBtn.click();
		shareBtn.blur();
		await waitFor(
			() => shareBtn.textContent === "Tap to share S-89_2030_01_10_part_4.pdf" && !shareBtn.disabled,
			"needs-tap retry button label",
		);
		assert.equal(dom.window.document.activeElement, shareBtn, `focus should return to share button after needs-tap (${modeLabel})`);
		assert.match(
			shareBtn.getAttribute("aria-label") || "",
			/^Tap to share S-89_2030_01_10_part_4\.pdf: S-89 for Part 4: Starting a Conversation, week of /,
		);
		assertButtonsLabelInName(content, `admin web schedule S-89 slips needs-tap (${modeLabel})`);

		// Second click settles the pending PDF and restores default text, aria-label, and focus.
		shareBtn.click();
		shareBtn.blur();
		await waitFor(
			() => shareBtn.textContent === "Share PDF" && !shareBtn.disabled,
			"settled Share PDF button label",
		);
		assert.equal(dom.window.document.activeElement, shareBtn, `focus should return to share button after settle (${modeLabel})`);
		assert.match(shareBtn.getAttribute("aria-label") || "", /^Share PDF: S-89 for Part 4: Starting a Conversation, week of /);
		assertButtonsLabelInName(content, `admin web schedule S-89 slips settled (${modeLabel})`);
	});
}
