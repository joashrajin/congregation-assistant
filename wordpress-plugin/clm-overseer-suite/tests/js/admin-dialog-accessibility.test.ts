import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

const response = (data: unknown): Response => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

// What Mobile::admin_scopes() returns for an account with territory access in every group.
const ADMIN_SCOPES = ["schedule:read", "territories:cards:read", "territories:request", "territories:complete", "territories:manage"];

function pairingGrant(mode: "admin" | "participant", clientType: "android" | "web" = "android", scopes: string[] = ADMIN_SCOPES) {
	// Web-app codes since plugin 0.1.221 are 12 Crockford base32 characters.
	const pairingCode = clientType === "web" ? "H0K1M2P3Q4R5" : "A".repeat(43);
	const server = "https://example.test/wp-json/clm-mobile/v1";
	return {
		mode,
		clientType,
		scopes: mode === "participant"
			? (clientType === "web" ? ["session:self", "assignments:self"] : ["schedule:read", "assignments:self"])
			: scopes,
		pairingCode,
		pairingPayload: JSON.stringify({ version: 2, server, pairingCode, mode, clientType }),
		pairingQrSvgDataUri: null,
		expiresAt: "2030-04-07 12:00:00",
		// Since plugin 0.1.230 a code made for a person ({mode: "auto"}) says its kind.
		kind: mode === "admin" ? "administrator" : "publisher",
		...(mode === "admin" ? { roleLabel: "Coordinator" } : {}),
	};
}

type PairingPeople = {
	people: Array<Record<string, unknown>>;
	accounts: Array<Record<string, unknown>>;
};

// GET mobile/pairing-people: one publisher, and the signed-in account as an
// administrator linked to no publisher (plugin 0.1.230).
function pairingPeople(publishers: Array<{ id: string; displayName: string; groupLabel: string }> = [
	{ id: "participant-1", displayName: "Alex Example", groupLabel: "North" },
]): PairingPeople {
	return {
		people: publishers.map((person) => ({ ...person, kind: "publisher", available: true })),
		accounts: [{ userId: 7, displayName: "Test Overseer", kind: "administrator", roleLabel: "Coordinator", available: true, scopes: ADMIN_SCOPES }],
	};
}

/** Open "Create one-time code" and wait for its dialog. */
async function openCodeDialog(mount: HTMLElement): Promise<HTMLElement> {
	await vi.waitFor(() => expect(buttonNamed("Create one-time code", mount)).toBeTruthy());
	buttonNamed("Create one-time code", mount).click();
	return waitForElement<HTMLElement>('.clm-dialog[aria-label="Create a one-time code"]');
}

/** Choose a person ("p:<participantId>" or "u:<userId>") and a device in the open dialog. */
function choose(dialog: HTMLElement, person: string | null, device: "android" | "web" | null = null): void {
	const personControl = dialog.querySelector<HTMLSelectElement>('select[name="person"]');
	const deviceControl = dialog.querySelector<HTMLSelectElement>('select[name="clientType"]');
	if (person !== null) {
		personControl!.value = person;
		personControl!.dispatchEvent(new Event("change"));
	}
	if (device !== null) {
		deviceControl!.value = device;
		deviceControl!.dispatchEvent(new Event("change"));
	}
}

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	await vi.waitFor(() => expect(root.querySelector(selector)).not.toBeNull());
	return root.querySelector(selector) as T;
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")]
		.find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

function startSupportView(options: { holdSupport?: boolean } = {}): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="support"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "support",
			locale: "en_ZA",
			caps: { clm_manage_support_roster: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { supportRoles: {} },
			congregationProfileReadable: true,
		},
	});

	const fetchMock = vi.fn(async (request: string | URL | Request) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		if (path === "ui-preferences") return response({ siteDate: "2026-08-03", supportArchivedMonths: [] });
		if (path === "support") {
			if (options.holdSupport) return new Promise<Response>(() => {});
			return response({ weeks: [] });
		}
		if (path === "participants/directory") return response({ participants: [] });
		if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "support/revisions") {
			return response({ assignmentCount: 0, autoFillCount: 0, stateToken: "state-token", revisions: [] });
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	});
	vi.stubGlobal("fetch", fetchMock);
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function startAccessView(): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="access"></div>';
	const groups = [{ id: 1, label: "North", active: true }];
	const availableRoles = [
		{
			slug: "clm_coordinator",
			label: "Coordinator",
			description: "Full plugin administration.",
			accessSummary: "Full plugin administration.",
			defaultCapabilities: ["clm_manage_access"],
			requiresAllGroups: true,
		},
		{
			slug: "clm_group_overseer",
			label: "Group Overseer",
			description: "Assigned-group access.",
			accessSummary: "Assigned-group access.",
			defaultCapabilities: ["clm_view_groups"],
			requiresAllGroups: false,
		},
	];
	const users = [{
		id: 7,
		displayName: "Test Overseer",
		email: "overseer@example.test",
		groups: [],
		roles: [],
		clmCapabilities: ["clm_manage_access"],
		hasAccessRecovery: false,
		participantLink: { linked: false },
	}];
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "access",
			locale: "en_ZA",
			caps: { clm_manage_access: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	const fetchMock = vi.fn(async (request: string | URL | Request) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		if (path === "access/users") return response({ users, groups, availableRoles });
		if (path === "access/groups") return response({ groups });
		if (path === "access/participants") return response({ canLink: false, participants: [] });
		throw new Error(`Unexpected request: ${rawUrl}`);
	});
	vi.stubGlobal("fetch", fetchMock);
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function startMobileView(options: {
	loadPeople?: (init?: RequestInit) => Promise<Response>;
	createPairing?: (init?: RequestInit) => Promise<Response>;
	people?: PairingPeople;
	pairingCodes?: () => Promise<Response>;
	revokeCode?: (path: string) => Promise<Response>;
	connectLinks?: () => Promise<Response>;
	createConnectLink?: (init?: RequestInit) => Promise<Response>;
} = {}): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="mobile"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "mobile",
			locale: "en_ZA",
			mobileTerritoryAccess: "all",
			participantWebAppUrl: "https://example.test/clm/app/",
			caps: {},
			canListPairingCodes: Boolean(options.pairingCodes),
			canManageConnectLinks: Boolean(options.connectLinks),
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "mobile/devices" && method === "GET") return response({ devices: [] });
		if (path === "mobile/pairing-people" && method === "GET") {
			return options.loadPeople?.(init) || response(options.people || pairingPeople());
		}
		if (path === "mobile/pairings" && method === "POST") {
			return options.createPairing?.(init) || new Promise<Response>(() => {});
		}
		if (path === "mobile/pairings" && method === "GET" && options.pairingCodes) return options.pairingCodes();
		if (path === "mobile/connect-links" && method === "GET" && options.connectLinks) return options.connectLinks();
		if (path === "mobile/connect-links" && method === "POST" && options.createConnectLink) return options.createConnectLink(init);
		if (path.startsWith("mobile/pairings/") && method === "DELETE" && options.revokeCode) return options.revokeCode(path);
		throw new Error(`Unexpected request: ${rawUrl}`);
	}));
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function startTalksView(options: {
	visiting?: boolean;
	status?: string;
	speakerName?: string;
	hasMedia?: boolean;
	hospitality?: boolean;
	speakerCongregation?: string;
	rowVersion?: number;
	hospitalityGroupIds?: number[];
	hospitalityGroups?: string[];
	hospitalityChoices?: Array<{ id: number; label: string }>;
	host?: { id: string; name: string };
	/** Who can host, by date; the talk is on 2030-04-07. */
	hostsOn?: Record<string, Array<{ id: string; name: string }>>;
} = {}): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="talks"></div>';
	const talk = {
		id: "talk-1",
		date: "2030-04-07",
		talkNumber: 12,
		title: "A public talk",
		isLocal: !options.visiting,
		speakerParticipantId: options.visiting ? null : "speaker-1",
		speakerName: options.speakerName ?? (options.visiting ? "Visiting Speaker" : "Speaker One"),
		speakerCongregation: options.speakerCongregation ?? (options.visiting ? "Visiting Congregation" : ""),
		songNumber: null,
		hasMedia: options.hasMedia ?? false,
		mediaNotes: options.hasMedia ? "Video clip" : "",
		hospitality: options.hospitality ?? false,
		chairmanParticipantId: null,
		watchtowerReaderParticipantId: null,
		status: options.status ?? "confirmed",
		rowVersion: options.rowVersion ?? 7,
		hospitalityGroupIds: options.hospitalityGroupIds ?? [],
		hospitalityGroups: options.hospitalityGroups ?? [],
		hospitalityHostId: options.host?.id ?? null,
		hospitalityHost: options.host?.name ?? null,
	};
	const candidates = {
		localSpeakers: [
			{ id: "speaker-1", firstName: "Speaker", lastName: "One", groupLabel: "North" },
			{ id: "speaker-2", firstName: "Speaker", lastName: "Two", groupLabel: "South" },
		],
		sundayChairmen: [],
		watchtowerReaders: [],
		hospitalityGroups: options.hospitalityChoices ?? [],
	};
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "talks",
			locale: "en_ZA",
			caps: { clm_manage_public_talks: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { weekendMeetingDay: "sunday", midweekMeetingDay: "thursday" },
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "talks") return response({ talks: [talk] });
		if (path === "talks/talk-1" && ["GET", "PUT"].includes(method)) return response(talk);
		if (path === "talk-assignment-candidates") {
			return response({ ...candidates, hospitalityHosts: options.hostsOn?.[url.searchParams.get("date") ?? ""] ?? [] });
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	}));
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function startEmergencyView(options: {
	hasRecord?: boolean;
	hasActiveInvite?: boolean;
	hasPrimaryContact?: boolean;
	invites?: Array<Record<string, unknown>>;
	recordSource?: string;
	onDeleteInvite?: () => Promise<Response>;
	onDeleteRecord?: () => Promise<Response>;
} = {}): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="emergency"></div>';
	const hasPrimaryContact = options.hasPrimaryContact ?? true;
	const hasRecord = options.hasRecord ?? true;
	const invites = options.invites ?? (options.hasActiveInvite
		? [{
			id: "invite-1",
			label: "Family invite",
			expiresAt: "2035-01-01 00:00:00",
			maxUses: 1,
			useCount: 0,
			disabled: false,
			lastUsedAt: null,
		}]
		: []);
	const hasActiveInvite = options.hasActiveInvite ?? false;
	const familySummary = {
		id: "family-1",
		name: "Example Family",
		groupId: 1,
		memberCount: 1,
		hasRecord,
		hasActiveInvite,
	};
	const members = [
		{
			participantId: "participant-1",
			firstName: "Alex",
			lastName: "Example",
			isPrimaryContact: hasPrimaryContact,
			canReportForFamily: false,
			relationship: "Head",
		},
	];
	const familyDetail = {
		...familySummary,
		notes: "",
		members,
		invites,
		record: hasRecord ? { id: "record-1" } : null,
	};
	const recordData = {
		id: "record-1",
		familyId: "family-1",
		source: options.recordSource ?? "overseer_entry",
		submittedAt: "2026-08-01 10:00:00",
		payload: {
			contactName: "Alex Example",
			contactPhone: "+27 11 555 0100",
			contactEmail: "alex@example.test",
			emergencyContactName: "Jordan Example",
			emergencyContactRelationship: "Sibling",
			emergencyContactPhone: "+27 11 555 0101",
			emergencyContactEmail: "jordan@example.test",
			currentAddress: { line1: "1 Main Rd", city: "Cape Town", country: "South Africa" },
			emergencyAddress: { line1: "2 Side Rd", city: "Cape Town", country: "South Africa" },
			additionalNotes: "",
		},
	};
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "emergency",
			locale: "en_ZA",
			caps: { clm_manage_emergency: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { defaultCountry: "South Africa" },
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "emergency/families" && method === "GET") return response({ families: [familySummary] });
		if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "emergency/participants" && method === "GET") {
			return response({ participants: [{ id: "participant-1", firstName: "Alex", lastName: "Example", groupId: 1, active: true }] });
		}
		if (path === "emergency/deletion-requests" && method === "GET") return response({ requests: [] });
		if (path === "emergency/families/family-1" && method === "GET") return response(familyDetail);
		if (path === "emergency/records/record-1" && method === "GET") return response(recordData);
		if (path === "emergency/invites/invite-1" && method === "DELETE") {
			return options.onDeleteInvite ? options.onDeleteInvite() : response({ deleted: true });
		}
		if (path === "emergency/records/record-1" && method === "DELETE") {
			return options.onDeleteRecord ? options.onDeleteRecord() : response({ deleted: true });
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("administrator dialog accessibility", () => {
	it("opens only one pairing flow after repeated activation and restores the launcher on cancel", async () => {
		const mount = startMobileView();
		await vi.waitFor(() => expect(buttonNamed("Create one-time code", mount)).toBeTruthy());
		const launcher = buttonNamed("Create one-time code", mount);
		launcher.click();
		launcher.click();

		await waitForElement<HTMLElement>('.clm-dialog[aria-label="Create a one-time code"]');
		expect(document.querySelectorAll('.clm-dialog[aria-label="Create a one-time code"]')).toHaveLength(1);
		expect(document.querySelectorAll(".clm-dialog-backdrop")).toHaveLength(1);
		// One flow for every code (plugin 0.1.230): the person and the device are chosen there.
		const launchers = [...mount.querySelectorAll<HTMLButtonElement>('[data-mobile-pairing-launcher="true"]')];
		expect(launchers).toHaveLength(1);
		expect(launchers.every((control) => control.disabled && control.getAttribute("aria-busy") === "true")).toBe(true);
		expect(mount.querySelector(".clm-mobile-pairing-status")?.textContent).toContain("Finish or cancel");

		buttonNamed("Cancel", document.querySelector(".clm-dialog") as HTMLElement).click();
		expect(document.querySelector(".clm-dialog")).toBeNull();
		expect(launchers.every((control) => !control.disabled && !control.hasAttribute("aria-busy"))).toBe(true);
	});

	it("makes a dispatched pairing write visibly non-cancellable and restores the dialog after failure", async () => {
		let rejectPairing: (error: Error) => void = () => {};
		const mount = startMobileView({
			createPairing: () => new Promise<Response>((_resolve, reject) => { rejectPairing = reject; }),
		});
		const dialog = await openCodeDialog(mount);
		const submit = buttonNamed("Create one-time code", dialog);
		const cancel = buttonNamed("Cancel", dialog);
		submit.click();

		expect(dialog.querySelector("form")?.getAttribute("aria-busy")).toBe("true");
		expect(submit.disabled).toBe(true);
		expect(submit.textContent).toBe("Working…");
		expect(cancel.disabled).toBe(true);
		expect(dialog.querySelector<HTMLElement>(".clm-dialog-pending-status")?.hidden).toBe(false);
		expect(dialog.textContent).toContain("cannot be cancelled safely");
		cancel.click();
		expect(document.body.contains(dialog)).toBe(true);

		rejectPairing(new Error("The pairing service is unavailable."));
		await vi.waitFor(() => expect(dialog.textContent).toContain("The pairing service is unavailable."));
		expect(dialog.querySelector("form")?.hasAttribute("aria-busy")).toBe(false);
		expect(submit.disabled).toBe(false);
		expect(submit.textContent).toBe("Create one-time code");
		expect(cancel.disabled).toBe(false);
		expect(dialog.querySelector<HTMLElement>(".clm-dialog-pending-status")?.hidden).toBe(true);
	});

	it("closes a successful pairing grant without announcing an object value", async () => {
		const mount = startMobileView({
			createPairing: async () => response(pairingGrant("admin")),
		});
		const requestDialog = await openCodeDialog(mount);
		choose(requestDialog, "u:7");
		buttonNamed("Create one-time code", requestDialog).click();

		const grantDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the phone"]');
		buttonNamed("Done", grantDialog).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(mount.querySelector(".clm-mobile-pairing-status")?.textContent).toBe("Pairing setup closed.");
		expect(mount.textContent).not.toContain("[object Object]");
	});

	it("names only the person and the device, locks both during the write, and identifies the recipient", async () => {
		let resolvePairing: (value: Response) => void = () => {};
		const createPairing = vi.fn((init?: RequestInit) => {
			expect(init?.signal).toBeInstanceOf(AbortSignal);
			return new Promise<Response>((resolvePairingRequest) => {
				resolvePairing = resolvePairingRequest;
			});
		});
		const people = pairingPeople([
			{ id: "participant-1", displayName: "Alex Example", groupLabel: "North" },
			{ id: "participant-2", displayName: "Sam Example", groupLabel: "South" },
		]);
		const mount = startMobileView({ createPairing, people });
		const requestDialog = await openCodeDialog(mount);
		// No screen asks for the kind any more (plugin 0.1.230): the person and the device only.
		expect([...requestDialog.querySelectorAll("select")].map((control) => control.name)).toEqual(["person", "clientType"]);
		const device = requestDialog.querySelector<HTMLSelectElement>('select[name="clientType"]');
		expect([...device!.options].map((option) => option.textContent)).toEqual(["Android phone", "iPhone or iPad"]);
		choose(requestDialog, "p:participant-2");
		expect(requestDialog.textContent).toContain("Publisher code for Sam Example — South. The Android app can read the minimized congregation schedule");
		buttonNamed("Create one-time code", requestDialog).click();

		expect(requestDialog.querySelector<HTMLSelectElement>('select[name="person"]')!.disabled).toBe(true);
		expect(device!.disabled).toBe(true);
		expect(JSON.parse(String(createPairing.mock.calls[0]?.[0]?.body))).toEqual({
			mode: "auto",
			clientType: "android",
			participantId: "participant-2",
		});
		resolvePairing(response(pairingGrant("participant")));

		const grantDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the phone"]');
		const recipient = grantDialog.querySelector<HTMLInputElement>('input[name="pairingParticipant"]');
		expect(recipient?.readOnly).toBe(true);
		expect(recipient?.value).toBe("Sam Example — South");
		// The result says which kind was made and what it can do.
		expect(grantDialog.textContent).toContain("Publisher code for Sam Example — South.");
		buttonNamed("Done", grantDialog).click();
	});

	it("shows a participant web-app code as XXXX-XXXX-XXXX, large, and copies it grouped", async () => {
		const createPairing = vi.fn(async (init?: RequestInit) => {
			void init;
			return response(pairingGrant("participant", "web"));
		});
		const mount = startMobileView({ createPairing });
		const requestDialog = await openCodeDialog(mount);
		choose(requestDialog, "p:participant-1", "web");
		expect(requestDialog.querySelector<HTMLElement>(".clm-mobile-web-enrollment")?.hidden).toBe(false);
		buttonNamed("Create one-time code", requestDialog).click();
		expect(JSON.parse(String(createPairing.mock.calls[0]?.[0]?.body))).toEqual({ mode: "auto", clientType: "web", participantId: "participant-1" });

		const grantDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the participant web app"]');
		const code = grantDialog.querySelector<HTMLInputElement>('input[name="pairingCode"]');
		expect(code?.value).toBe("H0K1-M2P3-Q4R5");
		expect(code?.readOnly).toBe(true);
		expect(code?.classList.contains("clm-mobile-pairing-code-web")).toBe(true);
		expect(grantDialog.textContent).toContain("type the 12-character connection code (capitals and dashes don’t matter). Or copy it, press and hold in the code box and tap Paste.");
		expect(grantDialog.textContent).not.toContain("43-character code");
		expect(grantDialog.textContent).toContain("Publisher code for Alex Example — North. The participant web app can read");
		expect(grantDialog.querySelector(".clm-mobile-pairing-qr")).toBeNull();

		const writeText = vi.fn(async (text: string) => { void text; });
		Object.defineProperty(window.navigator, "clipboard", { configurable: true, value: { writeText } });
		grantDialog.querySelector<HTMLButtonElement>('button[data-mobile-pairing-copy="true"]')!.click();
		await vi.waitFor(() => expect(writeText).toHaveBeenCalledOnce());
		const copiedMessage = String(writeText.mock.calls[0]?.[0]);
		expect(copiedMessage).toContain("Open the address below in Safari on your iPhone or iPad. Tap Share, then Add to Home Screen.");
		expect(copiedMessage).toContain("Web app address: https://example.test/clm/app/");
		expect(copiedMessage).toContain("Connection code: H0K1-M2P3-Q4R5\n");
		buttonNamed("Done", grantDialog).click();
	});

	it("refuses a web grant that still carries a 43-character code", async () => {
		const longWebGrant = () => {
			const grant = pairingGrant("participant", "web");
			const longCode = "A".repeat(43);
			return {
				...grant,
				pairingCode: longCode,
				pairingPayload: JSON.stringify({ ...JSON.parse(grant.pairingPayload), pairingCode: longCode }),
			};
		};
		const mount = startMobileView({ createPairing: async () => response(longWebGrant()) });
		const requestDialog = await openCodeDialog(mount);
		choose(requestDialog, null, "web");
		buttonNamed("Create one-time code", requestDialog).click();
		await vi.waitFor(() => expect(document.body.textContent).toContain("The server did not return a safe mobile pairing code."));
		expect(document.querySelector('.clm-dialog[aria-label="Connect the participant web app"]')).toBeNull();
	});

	describe("an administrator's code, decided from the person", () => {
		const secretaryScopes = [
			"schedule:read", "assignments:self", "schedule:candidates", "schedule:swap", "service-schedule:candidates",
			"service-schedule:swap", "field-service:read", "field-service:write",
			"participants:read", "participants:write", "emergency:read",
		];
		const people: PairingPeople = {
			people: [
				{ id: "participant-1", displayName: "Alex Example", groupLabel: "North", kind: "publisher", available: true },
				{ id: "participant-3", displayName: "Sam Secretary", groupLabel: "South", kind: "administrator", roleLabel: "Secretary", available: true, scopes: secretaryScopes },
			],
			accounts: [
				{ userId: 19, displayName: "Pat Unassigned", kind: "administrator", roleLabel: "Service Overseer", available: false, reason: "Assigned to only some groups." },
			],
		};
		const grantFor = (scopes: string[], clientType: "android" | "web" = "android") => ({ ...pairingGrant("admin", clientType, scopes), roleLabel: "Secretary" });

		it("lists each person with the kind WordPress decided, sends the chosen person, and checks the answer against that person's plan", async () => {
			const createPairing = vi.fn(async (...args: [RequestInit?]) => { void args; return response(grantFor(secretaryScopes)); });
			const mount = startMobileView({ people, createPairing });
			const dialog = await openCodeDialog(mount);
			const person = dialog.querySelector<HTMLSelectElement>('select[name="person"]')!;

			expect([...person.options].map((option) => option.textContent)).toEqual([
				"Alex Example — North",
				"Sam Secretary — South · Administrator (Secretary)",
				"Pat Unassigned · Administrator (Service Overseer) (unavailable)",
			]);
			expect(person.options[2].disabled).toBe(true);
			// The unavailable account cannot be chosen, so it is grouped inside a collapsed disclosure
			// and aria-describedby points only at the concise <summary> count line.
			const disclosure = dialog.querySelector<HTMLDetailsElement>("details.clm-unavailable-people")!;
			expect(disclosure.open).toBe(false);
			const summary = dialog.querySelector<HTMLElement>("#clm-pairing-unavailable-people")!;
			expect(summary.tagName).toBe("SUMMARY");
			expect(summary.textContent).toBe("1 person is not available here");
			expect(summary.querySelectorAll("li")).toHaveLength(0);
			expect([...disclosure.querySelectorAll(".clm-unavailable-people-group")].map((item) => [
				item.querySelector(".clm-unavailable-people-reason")?.textContent,
				item.querySelector(".clm-unavailable-people-names")?.textContent,
			])).toEqual([
				["Assigned to only some groups.", "Pat Unassigned · Administrator (Service Overseer)"],
			]);
			expect(person.getAttribute("aria-describedby")).toBe("clm-pairing-unavailable-people");
			expect(dialog.textContent).toContain("under their account when it is linked to none");
			choose(dialog, "p:participant-3");
			expect(dialog.textContent).toContain("Administrator code for Sam Secretary (Secretary). This phone will act as Sam Secretary.");
			expect(dialog.textContent).toContain("stops working if their access or password changes");

			buttonNamed("Create one-time code", dialog).click();
			const grantDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the phone"]');
			expect(JSON.parse(String(createPairing.mock.calls[0]?.[0]?.body))).toEqual({
				mode: "auto",
				clientType: "android",
				participantId: "participant-3",
			});
			expect(grantDialog.querySelector<HTMLInputElement>('input[name="pairingParticipant"]')?.value).toBe("Sam Secretary — Secretary");
			expect(grantDialog.textContent).toContain("Administrator code for Sam Secretary (Secretary).");
			expect(grantDialog.querySelector<HTMLInputElement>('input[name="mobileMode"]')?.value).toBe("Administrator");
			// An Android code keeps the Android setup (its QR square when WordPress could draw one).
			expect(grantDialog.querySelector(".clm-mobile-pairing-scan")).not.toBeNull();
			expect(grantDialog.querySelector<HTMLInputElement>('input[name="mobileServer"]')?.value).toBe("https://example.test/wp-json/clm-mobile/v1");
		});

		it("names an administrator account linked to no publisher by its account", async () => {
			const createPairing = vi.fn(async (...args: [RequestInit?]) => { void args; return response(pairingGrant("admin")); });
			const mount = startMobileView({ createPairing });
			const dialog = await openCodeDialog(mount);
			choose(dialog, "u:7");
			expect(dialog.textContent).toContain("Administrator code for Test Overseer (Coordinator). This phone will act as Test Overseer.");
			buttonNamed("Create one-time code", dialog).click();
			await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the phone"]');
			expect(JSON.parse(String(createPairing.mock.calls[0]?.[0]?.body))).toEqual({ mode: "auto", clientType: "android", wpUserId: 7 });
		});

		it("shows an administrator's iPhone/iPad code with that person's plan", async () => {
			const mount = startMobileView({ people, createPairing: async () => response(grantFor(secretaryScopes, "web")) });
			const dialog = await openCodeDialog(mount);
			choose(dialog, "p:participant-3", "web");
			expect(dialog.textContent).toContain("This web app will act as Sam Secretary.");
			buttonNamed("Create one-time code", dialog).click();
			const grantDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the administrator web app"]');
			expect(grantDialog.textContent).toContain("Administrator code for Sam Secretary (Secretary). This web app will act as Sam Secretary.");
			expect(grantDialog.querySelector<HTMLInputElement>('input[name="pairingCode"]')?.value).toBe("H0K1-M2P3-Q4R5");
			buttonNamed("Done", grantDialog).click();
		});

		for (const [name, answer] of [
			["scopes differ from the plan shown for the chosen person", () => grantFor([...secretaryScopes, "territories:manage"])],
			["kind is not the one listed for the chosen person", () => pairingGrant("participant")],
		] as const) {
			it(`refuses a code whose ${name}`, async () => {
				const pairingCodes = vi.fn(async () => response({ codes: [] }));
				const mount = startMobileView({ people, createPairing: async () => response(answer()), pairingCodes });
				const dialog = await openCodeDialog(mount);
				choose(dialog, "p:participant-3");
				buttonNamed("Create one-time code", dialog).click();

				// The page re-lists the waiting codes (WordPress made one), and the
				// error is shown after that refresh instead of being wiped by it.
				await vi.waitFor(() => expect(pairingCodes).toHaveBeenCalledTimes(2));
				await vi.waitFor(() => expect(mount.querySelector('.notice-error[role="alert"]')?.textContent).toContain("did not return a safe mobile pairing code"));
				expect(mount.textContent).toContain("Waiting one-time codes");
				expect(document.querySelector('.clm-dialog[aria-label="Connect the phone"]')).toBeNull();
			});
		}

		it("explains that nobody can be connected when WordPress lists nobody", async () => {
			const mount = startMobileView({ people: { people: [], accounts: [people.accounts[0]] } });
			buttonNamed("Create one-time code", await (async () => {
				await vi.waitFor(() => expect(buttonNamed("Create one-time code", mount)).toBeTruthy());
				return mount;
			})()).click();
			await vi.waitFor(() => expect(mount.querySelector('.notice-error[role="alert"]')?.textContent).toContain("There is nobody you can make a one-time code for here. Ask the Coordinator or the Secretary for a code or a connect link."));
			// Not every such maker is a group overseer, so the notice does not say why.
			expect(mount.textContent).not.toContain("A group overseer connects as a publisher");
			expect(document.querySelector(".clm-dialog")).toBeNull();
			await vi.waitFor(() => expect(buttonNamed("Create one-time code", mount).disabled).toBe(false));
		});
	});

	describe("waiting one-time codes", () => {
		const waitingCode = {
			id: "code-1",
			mode: "participant",
			clientType: "android",
			participantName: "Alex Example",
			personName: null,
			groupLabel: "North",
			forOther: false,
			createdByName: "Test Overseer",
			createdAt: "2030-01-01 12:00:00",
			expiresAt: "2030-01-02 12:00:00",
		};

		it("lists waiting codes and revokes one after confirming", async () => {
			let codes: Array<Record<string, unknown>> = [waitingCode];
			const pairingCodes = vi.fn(async () => response({ codes }));
			const revokeCode = vi.fn(async () => {
				codes = [];
				return response({ success: true });
			});
			const mount = startMobileView({ pairingCodes, revokeCode });
			await vi.waitFor(() => expect(mount.textContent).toContain("Waiting one-time codes"));
			expect(mount.textContent).toContain("Alex Example — North");
			expect(mount.textContent).toContain("Participant Android app");
			expect(mount.textContent).toContain("2030-01-02 12:00:00 UTC");

			const revoke = mount.querySelector<HTMLButtonElement>('button[aria-label="Revoke the one-time code for Alex Example (Participant Android app)"]');
			expect(revoke).toBeTruthy();
			revoke!.click();
			const confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
			expect(confirmDialog.textContent).toContain("Revoke the one-time code for Alex Example (Participant Android app)? It stops working at once.");
			const confirmButton = buttonNamed("Revoke code", confirmDialog);
			expect(confirmButton.classList.contains("clm-button-danger")).toBe(true);
			confirmButton.click();
			await vi.waitFor(() => expect(revokeCode).toHaveBeenCalledWith("mobile/pairings/code-1"));
			await vi.waitFor(() => expect(mount.textContent).toContain("No one-time codes are waiting to be used."));
			expect(document.body.textContent).toContain("The one-time code for Alex Example was revoked.");
		});

		it("shows a new code in the list once its screen is closed", async () => {
			let codes: Array<Record<string, unknown>> = [];
			const pairingCodes = vi.fn(async () => response({ codes }));
			const mount = startMobileView({
				pairingCodes,
				createPairing: async () => {
					codes = [{ ...waitingCode, mode: "admin", participantName: null, personName: "Test Overseer", groupLabel: null }];
					return response(pairingGrant("admin"));
				},
			});
			await vi.waitFor(() => expect(mount.textContent).toContain("No one-time codes are waiting to be used."));
			const requestDialog = await openCodeDialog(mount);
			choose(requestDialog, "u:7");
			buttonNamed("Create one-time code", requestDialog).click();
			const grantDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Connect the phone"]');
			expect(grantDialog.textContent).toContain("works once and expires after 24 hours");
			expect(grantDialog.textContent).toContain("Send this code only to the person it is for, directly");
			const writeText = vi.fn(async (text: string) => { void text; });
			Object.defineProperty(window.navigator, "clipboard", { configurable: true, value: { writeText } });
			grantDialog.querySelector<HTMLButtonElement>('button[data-mobile-pairing-copy="true"]')!.click();
			await vi.waitFor(() => expect(writeText).toHaveBeenCalledOnce());
			const copiedMessage = String(writeText.mock.calls[0]?.[0]);
			expect(copiedMessage).toContain("tap Advanced, choose Administrator as the connection type");
			expect(copiedMessage).toContain("Server address: ");
			expect(copiedMessage).toContain("It works once and expires in 24 hours.");
			expect(grantDialog.querySelector<HTMLInputElement>('input[name="mobileMode"]')?.value).toBe("Administrator");
			expect(grantDialog.textContent).toContain("On the phone, tap Advanced, choose Administrator as the connection type");
			buttonNamed("Done", grantDialog).click();

			await vi.waitFor(() => expect(mount.textContent).toContain("Administrator Android app"));
			await vi.waitFor(() => expect(mount.querySelector('button[aria-label="Revoke the one-time code for Test Overseer (Administrator Android app)"]')).toBeTruthy());
			expect(pairingCodes).toHaveBeenCalledTimes(2);
		});
	});

	it("times out an unseen pairing grant without retrying the write", async () => {
		const createPairing = vi.fn((init?: RequestInit) => new Promise<Response>((_resolve, reject) => {
			init?.signal?.addEventListener("abort", () => reject(new DOMException("Aborted", "AbortError")));
		}));
		const mount = startMobileView({ createPairing });
		const dialog = await openCodeDialog(mount);
		vi.useFakeTimers();
		buttonNamed("Create one-time code", dialog).click();
		await vi.advanceTimersByTimeAsync(30_000);

		expect(createPairing).toHaveBeenCalledOnce();
		expect(dialog.textContent).toContain("No code was shown");
		expect(dialog.textContent).toContain("it shows under Waiting one-time codes once you close this setup, and can be revoked there");
		expect(dialog.textContent).toContain("cancel this setup and try again");
		expect(buttonNamed("Create one-time code", dialog).disabled).toBe(false);
		expect(buttonNamed("Cancel", dialog).disabled).toBe(false);
	});

	it("re-lists the waiting codes when a setup whose code request failed is cancelled", async () => {
		let codes: Array<Record<string, unknown>> = [];
		const pairingCodes = vi.fn(async () => response({ codes }));
		const createPairing = vi.fn(async () => {
			// WordPress made the code, but the answer never reached the page.
			codes = [{
				id: "code-1", mode: "admin", clientType: "android", participantName: null, personName: "Test Overseer",
				groupLabel: null, forOther: false, createdByName: "Test Overseer",
				createdAt: "2030-01-01 12:00:00", expiresAt: "2030-01-02 12:00:00",
			}];
			throw new TypeError("Failed to fetch");
		});
		const mount = startMobileView({ pairingCodes, createPairing });
		await vi.waitFor(() => expect(mount.textContent).toContain("No one-time codes are waiting to be used."));
		const dialog = await openCodeDialog(mount);
		choose(dialog, "u:7");
		buttonNamed("Create one-time code", dialog).click();
		await vi.waitFor(() => expect(createPairing).toHaveBeenCalledOnce());
		await vi.waitFor(() => expect(buttonNamed("Cancel", dialog).disabled).toBe(false));
		buttonNamed("Cancel", dialog).click();

		await vi.waitFor(() => expect(mount.querySelector('button[aria-label="Revoke the one-time code for Test Overseer (Administrator Android app)"]')).toBeTruthy());
		expect(pairingCodes).toHaveBeenCalledTimes(2);
	});

	it("does not re-list the waiting codes when a setup is cancelled before any code was requested", async () => {
		const pairingCodes = vi.fn(async () => response({ codes: [] }));
		const mount = startMobileView({ pairingCodes });
		await vi.waitFor(() => expect(mount.textContent).toContain("No one-time codes are waiting to be used."));
		const dialog = await openCodeDialog(mount);
		buttonNamed("Cancel", dialog).click();

		await vi.waitFor(() => expect(buttonNamed("Create one-time code", mount).disabled).toBe(false));
		expect(pairingCodes).toHaveBeenCalledOnce();
	});

	describe("connect links, decided from the person", () => {
		const connectFixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-connect-links-v1.json"), "utf8"));

		it("lists each person's kind, keeps unavailable people unchosen, and shows an administrator's link as one", async () => {
			const createConnectLink = vi.fn(async (...args: [RequestInit?]) => { void args; return response(connectFixture.combined.createdAdminLink); });
			const mount = startMobileView({
				connectLinks: async () => response(connectFixture.combined.overviewAsSecretary),
				createConnectLink,
			});
			await vi.waitFor(() => expect(mount.textContent).toContain("Administrator Android link"));
			expect(mount.textContent).toContain("Sam Secretary — Group 1 (Secretary)");
			buttonNamed("Create connect link", mount).click();
			const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Create a connect link"]');
			const person = dialog.querySelector<HTMLSelectElement>('select[name="participantId"]')!;
			expect([...person.options].map((option) => option.textContent)).toEqual([
				"Jordan Ellis — Group 1",
				"Alex Mokoena — Group 2",
				"Sam Secretary — Group 1 · Administrator (Secretary)",
				"Chris Coordinator — Group 2 · Administrator (Coordinator) (unavailable)",
			]);
			expect([...person.options].map((option) => option.disabled)).toEqual([false, false, false, true]);
			// A disabled option cannot be chosen, nor read by every screen reader, so
			// unavailable people are grouped inside a collapsed disclosure and aria-describedby
			// points only at the concise <summary> count line.
			const disclosure = dialog.querySelector<HTMLDetailsElement>("details.clm-unavailable-people")!;
			expect(disclosure.open).toBe(false);
			const summary = dialog.querySelector<HTMLElement>("#clm-connect-link-unavailable-people")!;
			expect(summary.tagName).toBe("SUMMARY");
			expect(summary.textContent).toBe("1 person is not available here");
			expect(summary.querySelectorAll("li")).toHaveLength(0);
			expect([...disclosure.querySelectorAll(".clm-unavailable-people-group")].map((item) => [
				item.querySelector(".clm-unavailable-people-reason")?.textContent,
				item.querySelector(".clm-unavailable-people-names")?.textContent,
			])).toEqual([
				["Only the Coordinator can connect another administrator's app.", "Chris Coordinator — Group 2 · Administrator (Coordinator)"],
			]);
			expect(person.getAttribute("aria-describedby")).toBe("clm-connect-link-unavailable-people");
			expect(dialog.textContent).toContain("The link connects the Android app, or the web app on an iPhone or iPad");
			person.value = "participant-3";
			person.dispatchEvent(new Event("change"));
			expect(dialog.textContent).toContain("This is an administrator link: it connects the Android app as Sam Secretary (Secretary)");
			expect(dialog.textContent).toContain("Update Congregation Assistant to the latest version first: older versions cannot open an administrator link.");
			expect(dialog.textContent).toContain("The link does not work on an iPhone or iPad.");
			buttonNamed("Create link", dialog).click();

			const ready = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Administrator link ready"]');
			expect(JSON.parse(String(createConnectLink.mock.calls[0]?.[0]?.body))).toEqual({ participantId: "participant-3", clientType: "android" });
			expect(ready.querySelector<HTMLInputElement>('input[name="connectLink"]')?.value).toBe(connectFixture.combined.createdAdminLink.url);
			expect(ready.textContent).toContain("Send this administrator link only to Sam Secretary — Group 1");
			expect(ready.textContent).toContain("as an administrator (Secretary)");
			expect(ready.textContent).toContain("Update Congregation Assistant to the latest version first: older versions cannot open an administrator link. The phone needs Android 10 or newer and a screen lock.");
			const writeText = vi.fn(async (text: string) => { void text; });
			Object.defineProperty(window.navigator, "clipboard", { configurable: true, value: { writeText } });
			buttonNamed("Copy link", ready).click();
			await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith(`${connectFixture.combined.createdAdminLink.url}\n\nIt expires in 24 hours.`));
			buttonNamed("Done", ready).click();
		});

		it("refuses an administrator's link that lost its marker", async () => {
			const unmarked = { ...connectFixture.combined.createdAdminLink, url: connectFixture.combined.createdAdminLink.url.replace("&m=a", "") };
			const mount = startMobileView({
				connectLinks: async () => response(connectFixture.combined.overviewAsSecretary),
				createConnectLink: async () => response(unmarked),
			});
			await vi.waitFor(() => expect(buttonNamed("Create connect link", mount)).toBeTruthy());
			buttonNamed("Create connect link", mount).click();
			const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Create a connect link"]');
			buttonNamed("Create link", dialog).click();
			await vi.waitFor(() => expect(document.body.textContent).toContain("The server did not return a safe connect link."));
			expect(document.querySelector('.clm-dialog[aria-label="Administrator link ready"]')).toBeNull();
			expect(document.querySelector('.clm-dialog[aria-label="Connect link ready"]')).toBeNull();
		});
	});

	it("times out the people list, restores the launcher, and keeps the error until dismissal", async () => {
		const loadPeople = vi.fn((init?: RequestInit) => new Promise<Response>((_resolve, reject) => {
			init?.signal?.addEventListener("abort", () => reject(new DOMException("Aborted", "AbortError")));
		}));
		const mount = startMobileView({ loadPeople });
		await vi.waitFor(() => expect(buttonNamed("Create one-time code", mount)).toBeTruthy());
		vi.useFakeTimers();
		buttonNamed("Create one-time code", mount).click();
		expect(buttonNamed("Create one-time code", mount).disabled).toBe(true);
		await vi.advanceTimersByTimeAsync(30_000);

		expect(loadPeople).toHaveBeenCalledOnce();
		const error = mount.querySelector<HTMLElement>('.notice-error[role="alert"]');
		expect(error?.textContent).toContain("list of people took too long");
		expect(buttonNamed("Create one-time code", mount).disabled).toBe(false);
		await vi.advanceTimersByTimeAsync(60_000);
		expect(mount.contains(error)).toBe(true);
		buttonNamed("Dismiss this notice.", error as HTMLElement).click();
		expect(mount.contains(error)).toBe(false);
	});
	it("preserves an intentional talk status across schedule change-and-revert", async () => {
		const mount = startTalksView();
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		const date = dialog.querySelector<HTMLInputElement>('input[name="date"]');
		const status = dialog.querySelector<HTMLSelectElement>('select[name="status"]');
		const speaker = dialog.querySelector<HTMLSelectElement>('select[name="speakerParticipantId"]');
		expect(date).not.toBeNull();
		expect(status).not.toBeNull();
		expect(speaker).not.toBeNull();

		status!.value = "cancelled";
		status!.dispatchEvent(new Event("change", { bubbles: true }));
		date!.value = "2030-04-14";
		date!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("cancelled");
		date!.value = "2030-04-07";
		date!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("cancelled");
		expect(document.body.textContent).not.toContain("Date changed.");

		status!.value = "confirmed";
		status!.dispatchEvent(new Event("change", { bubbles: true }));
		date!.value = "2030-04-14";
		date!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("planned");
		speaker!.value = "speaker-2";
		speaker!.dispatchEvent(new Event("change", { bubbles: true }));
		date!.value = "2030-04-07";
		date!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("planned");
		speaker!.value = "speaker-1";
		speaker!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("confirmed");
		expect(document.body.textContent).not.toContain("Date changed.");
		expect(document.body.textContent).not.toContain("Speaker changed.");
	});

	it("enters visiting speakers by hand and lists them as visiting with their congregation", async () => {
		const mount = startTalksView({ visiting: true, hasMedia: true, hospitality: true });
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());

		// No invitation can be created; the list marks the visiting speaker.
		expect([...mount.querySelectorAll("button")].some((item) => item.textContent === "Create invite")).toBe(false);
		expect(mount.textContent).toContain("Visiting");
		expect(mount.textContent).toContain("Visiting Congregation");
		expect(mount.textContent).toContain("Brings media · Stays for hospitality");

		buttonNamed("Edit", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		expect(dialog.querySelector('input[name="speakerEmail"]')).toBeNull();
		expect(dialog.querySelector('select[name="status"] option[value="invited"]')).toBeNull();
		const song = dialog.querySelector<HTMLInputElement>('input[name="songNumber"]');
		expect(song?.type).toBe("number");
		expect(song?.required).toBe(false);
		expect(dialog.querySelector<HTMLInputElement>('input[name="talkNumber"]')?.required).toBe(false);
		const media = dialog.querySelector<HTMLInputElement>('input[name="hasMedia"]');
		const stays = dialog.querySelector<HTMLInputElement>('input[name="hospitality"]');
		const notes = dialog.querySelector<HTMLTextAreaElement>('textarea[name="mediaNotes"]');
		const name = dialog.querySelector<HTMLInputElement>('input[name="speakerName"]');
		expect(media?.checked).toBe(true);
		expect(stays?.checked).toBe(true);
		expect(notes?.value).toBe("Video clip");

		// Media and hospitality belong to the speaker: a new speaker starts blank,
		// and changing back restores them.
		name!.value = "Another Visitor";
		name!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(media?.checked).toBe(false);
		expect(stays?.checked).toBe(false);
		expect(notes?.value).toBe("");
		expect(dialog.textContent).toContain("Speaker changed. Media and hospitality were cleared for the new speaker");
		name!.value = "Visiting Speaker";
		name!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(media?.checked).toBe(true);
		expect(stays?.checked).toBe(true);
		expect(notes?.value).toBe("Video clip");

		song!.value = "54";
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => {
			const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "PUT");
			expect(request).toBeTruthy();
			const body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
			expect(body).not.toHaveProperty("speakerEmail");
			expect(body.songNumber).toBe(54);
			expect(body.hasMedia).toBe(true);
			expect(body.hospitality).toBe(true);
			expect(body.isLocal).toBe(false);
		});
	});

	it("names the groups whose publishers may offer hospitality for a visiting speaker", async () => {
		const mount = startTalksView({
			visiting: true,
			hospitalityGroupIds: [2, 3],
			hospitalityGroups: ["Group 2"],
			hospitalityChoices: [{ id: 1, label: "Group 1" }, { id: 2, label: "Group 2" }],
		});
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		// The list names the active groups the talk names.
		expect(mount.textContent).toContain("Hospitality from Group 2");

		buttonNamed("Edit", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		const field = dialog.querySelector<HTMLFieldSetElement>(".clm-talk-hospitality-groups");
		expect(field?.hidden).toBe(false);
		expect(field?.textContent).toContain("Tick none to let anyone offer.");
		const boxes = [...(field?.querySelectorAll<HTMLInputElement>('input[type="checkbox"]') ?? [])];
		// Only the active groups are offered, the talk's own ticked; group 3 is no longer active.
		expect(boxes.map((box) => box.parentElement?.textContent?.trim())).toEqual(["Group 1", "Group 2"]);
		expect(boxes.map((box) => box.checked)).toEqual([false, true]);
		// The boxes aren't form fields of their own: the save sends the ticked ids.
		expect(boxes.every((box) => !box.name)).toBe(true);
		boxes[0].click();

		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => {
			const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "PUT");
			expect(request).toBeTruthy();
			const body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
			expect(body.hospitalityGroupIds).toEqual([1, 2]);
		});
	});

	it("starts the talk dialog with the shared fixture's groups ticked", async () => {
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json"), "utf8"),
		) as {
			editor: {
				hospitalityGroupChoices: Array<{ id: number; label: string }>;
				talks: Record<string, { hospitalityGroupIds: number[]; preselected: number[] }>;
			};
		};
		const choices = fixture.editor.hospitalityGroupChoices;
		for (const [id, expected] of Object.entries(fixture.editor.talks)) {
			vi.unstubAllGlobals();
			const mount = startTalksView({ visiting: true, hospitalityGroupIds: expected.hospitalityGroupIds, hospitalityChoices: choices });
			await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
			buttonNamed("Edit", mount).click();
			const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
			const boxes = [...dialog.querySelectorAll<HTMLInputElement>('.clm-talk-hospitality-groups input[type="checkbox"]')];
			expect(boxes, id).toHaveLength(choices.length);
			expect(choices.filter((_, index) => boxes[index].checked).map((group) => group.id), id).toEqual(expected.preselected);
		}
	});

	it("keeps hospitality groups off a local talk and leaves them alone without choices", async () => {
		const mount = startTalksView({ hospitalityChoices: [{ id: 1, label: "Group 1" }] });
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		expect(dialog.querySelector<HTMLFieldSetElement>(".clm-talk-hospitality-groups")?.hidden).toBe(true);
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => {
			const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "PUT");
			expect(request).toBeTruthy();
			const body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
			expect(body.hospitalityGroupIds).toEqual([]);
		});
		document.querySelector<HTMLElement>(".clm-dialog")?.remove();

		// With no choices to show, the save doesn't touch the groups a talk names.
		vi.unstubAllGlobals();
		const plain = startTalksView({ visiting: true, hospitalityGroupIds: [2] });
		await vi.waitFor(() => expect(buttonNamed("Edit", plain)).toBeTruthy());
		buttonNamed("Edit", plain).click();
		const plainDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		expect(plainDialog.querySelector(".clm-talk-hospitality-groups")).toBeNull();
		buttonNamed("Update", plainDialog).click();
		await vi.waitFor(() => {
			const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "PUT");
			expect(request).toBeTruthy();
			const body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
			expect(body).not.toHaveProperty("hospitalityGroupIds");
		});
	});

	describe("the hospitality host of a visiting speaker", () => {
		const hal = { id: "host-hal", name: "Hal Host" };
		const ida = { id: "host-ida", name: "Ida Host" };

		async function openTalk(options: Parameters<typeof startTalksView>[0]) {
			const mount = startTalksView({ visiting: true, ...options });
			await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
			buttonNamed("Edit", mount).click();
			const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
			return {
				dialog,
				host: dialog.querySelector<HTMLSelectElement>('select[name="hospitalityHostId"]')!,
				change(name: string, value: string) {
					const control = dialog.querySelector<HTMLInputElement | HTMLSelectElement>(`[name="${name}"]`)!;
					control.value = value;
					control.dispatchEvent(new Event("change", { bubbles: true }));
				},
				async saved() {
					buttonNamed("Update", dialog).click();
					let body: Record<string, unknown> = {};
					await vi.waitFor(() => {
						const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "PUT");
						expect(request).toBeTruthy();
						body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
					});
					return body;
				},
			};
		}

		it("is sent with a new speaker, also when the same host is chosen again", async () => {
			const hostsOn = { "2030-04-07": [hal, ida] };
			const again = await openTalk({ host: hal, hostsOn });
			again.change("speakerName", "Another Visitor");
			expect(again.host.value).toBe("");
			again.change("hospitalityHostId", hal.id);
			// WordPress releases the host of the speaker who was coming unless one is sent.
			expect((await again.saved()).hospitalityHostId).toBe(hal.id);

			vi.unstubAllGlobals();
			const nobody = await openTalk({ host: hal, hostsOn });
			nobody.change("speakerCongregation", "Another Congregation");
			expect((await nobody.saved()).hospitalityHostId).toBeNull();

			// The same speaker and host: nothing to say about the host.
			vi.unstubAllGlobals();
			const same = await openTalk({ host: hal, hostsOn });
			same.change("title", "A new title");
			expect(await same.saved()).not.toHaveProperty("hospitalityHostId");
		});

		it("comes back with the loaded speaker, also when no longer free that day", async () => {
			const hostsOn = { "2030-04-07": [ida] };
			const mode = await openTalk({ host: hal, hostsOn });
			mode.change("isLocal", "1");
			expect(mode.host.value).toBe("");
			mode.change("isLocal", "0");
			expect(mode.host.value).toBe(hal.id);
			expect(mode.host.selectedOptions[0]?.textContent).toBe("Hal Host — retained; review eligibility");
			expect(await mode.saved()).not.toHaveProperty("hospitalityHostId");

			vi.unstubAllGlobals();
			const name = await openTalk({ host: hal, hostsOn });
			name.change("speakerName", "Another Visitor");
			// Any other assignment change lists the choices again.
			name.change("chairmanParticipantId", "");
			name.change("speakerName", "Visiting Speaker");
			expect(name.host.value).toBe(hal.id);
			expect(await name.saved()).not.toHaveProperty("hospitalityHostId");
		});

		it("is cleared when a new date's choices leave them out, and kept otherwise", async () => {
			const hostsOn = { "2030-04-07": [ida], "2030-04-14": [ida], "2030-04-21": [hal, ida] };
			const moved = await openTalk({ host: hal, hostsOn });
			// Not offered on the talk's own date any more, but kept until someone changes it.
			expect(moved.host.value).toBe(hal.id);
			moved.change("date", "2030-04-14");
			await vi.waitFor(() => expect(moved.host.value).toBe(""));
			expect([...moved.host.options].map((option) => option.value)).toEqual(["", ida.id]);
			expect(document.body.textContent).toContain("Assignments that are unavailable on the new date were cleared.");
			// Changing the speaker and back doesn't bring them back either.
			moved.change("speakerName", "Another Visitor");
			moved.change("speakerName", "Visiting Speaker");
			expect(moved.host.selectedOptions[0]?.textContent).toBe("Unassigned");
			const body = await moved.saved();
			expect(body.date).toBe("2030-04-14");
			expect(body.hospitalityHostId).toBeNull();

			vi.unstubAllGlobals();
			const kept = await openTalk({ host: hal, hostsOn });
			kept.change("date", "2030-04-21");
			await vi.waitFor(() => expect(kept.host.hasAttribute("aria-busy")).toBe(false));
			expect(kept.host.value).toBe(hal.id);
			expect(await kept.saved()).not.toHaveProperty("hospitalityHostId");
		});
	});

	it("keeps an Invited status that predates the switch-off until it is changed", async () => {
		const mount = startTalksView({ visiting: true, status: "invited" });
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		const status = dialog.querySelector<HTMLSelectElement>('select[name="status"]');
		expect(status?.value).toBe("invited");
	});

	it("sends the loaded row version with an existing public-talk edit", async () => {
		const mount = startTalksView({ rowVersion: 41 });
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => {
			const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "PUT");
			expect(request).toBeTruthy();
			const body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
			expect(body.expectedVersion).toBe(41);
		});
	});

	it("does not invent a row version when creating a public talk", async () => {
		const mount = startTalksView();
		await vi.waitFor(() => expect(buttonNamed("Add talk", mount)).toBeTruthy());
		buttonNamed("Add talk", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Add public talk"]');
		const date = dialog.querySelector<HTMLInputElement>('input[name="date"]');
		const speaker = dialog.querySelector<HTMLSelectElement>('select[name="speakerParticipantId"]');
		expect(date).not.toBeNull();
		expect(speaker).not.toBeNull();
		date!.value = "2030-04-07";
		speaker!.value = "speaker-1";
		buttonNamed("Add", dialog).click();

		await vi.waitFor(() => {
			const request = vi.mocked(fetch).mock.calls.find(([, init]) => String(init?.method || "GET").toUpperCase() === "POST");
			expect(request).toBeTruthy();
			const body = JSON.parse(String(request?.[1]?.body || "{}")) as Record<string, unknown>;
			expect(body).not.toHaveProperty("expectedVersion");
		});
	});

	it("canonicalizes visiting identity comparisons like the server", async () => {
		const mount = startTalksView({ visiting: true });
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		const name = dialog.querySelector<HTMLInputElement>('input[name="speakerName"]');
		const congregation = dialog.querySelector<HTMLInputElement>('input[name="speakerCongregation"]');
		const status = dialog.querySelector<HTMLSelectElement>('select[name="status"]');
		expect(name).not.toBeNull();
		expect(congregation).not.toBeNull();
		expect(status).not.toBeNull();

		name!.value = "  Visiting   Speaker  ";
		name!.dispatchEvent(new Event("change", { bubbles: true }));
		congregation!.value = " Visiting\t Congregation ";
		congregation!.dispatchEvent(new Event("change", { bubbles: true }));

		expect(status!.value).toBe("confirmed");
		expect(document.body.textContent).not.toContain("Speaker changed.");
	});

	it("keeps visiting identity fields collision-free and matches percent normalization", async () => {
		const mount = startTalksView({
			visiting: true,
			speakerName: "A B|North",
			speakerCongregation: "Cong",
		});
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		const name = dialog.querySelector<HTMLInputElement>('input[name="speakerName"]');
		const congregation = dialog.querySelector<HTMLInputElement>('input[name="speakerCongregation"]');
		const status = dialog.querySelector<HTMLSelectElement>('select[name="status"]');
		expect(name).not.toBeNull();
		expect(congregation).not.toBeNull();
		expect(status).not.toBeNull();

		name!.value = "A B";
		name!.dispatchEvent(new Event("change", { bubbles: true }));
		congregation!.value = "North|Cong";
		congregation!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("planned");
		expect(document.body.textContent).toContain("Speaker changed.");

		name!.value = "A %20 B|North";
		name!.dispatchEvent(new Event("change", { bubbles: true }));
		congregation!.value = "Cong";
		congregation!.dispatchEvent(new Event("change", { bubbles: true }));
		expect(status!.value).toBe("confirmed");
		expect(document.body.textContent).not.toContain("Speaker changed.");
	});

	it("warns when a planned speaker change will clear speaker-bound state", async () => {
		const mount = startTalksView({ status: "planned" });
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		buttonNamed("Edit", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		const speaker = dialog.querySelector<HTMLSelectElement>('select[name="speakerParticipantId"]');
		const status = dialog.querySelector<HTMLSelectElement>('select[name="status"]');
		expect(speaker).not.toBeNull();
		expect(status).not.toBeNull();

		speaker!.value = "speaker-2";
		speaker!.dispatchEvent(new Event("change", { bubbles: true }));

		expect(status!.value).toBe("planned");
		expect(document.body.textContent).toContain("Speaker changed. Media and hospitality were cleared for the new speaker");
		expect(document.body.textContent).not.toContain("Status was set to Planned");
	});

	it("says the loading message through the announcer and not through the loading line", async () => {
		const mount = startSupportView({ holdSupport: true });
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer");
		// The page did not supply the announcer here, so the script added one right after the mount.
		expect(announcer).not.toBeNull();
		expect(mount.nextElementSibling).toBe(announcer);
		expect(mount.contains(announcer)).toBe(false);
		expect(announcer?.getAttribute("role")).toBe("status");
		expect(announcer?.getAttribute("aria-live")).toBe("polite");
		expect(announcer?.textContent).toBe("");

		const loading = mount.querySelector<HTMLElement>(".clm-loading");
		expect(loading?.textContent).toBe("Loading support roster…");
		expect(loading?.hasAttribute("role")).toBe(false);
		expect(loading?.hasAttribute("aria-live")).toBe(false);
		expect(mount.hasAttribute("aria-live")).toBe(false);

		await vi.waitFor(() => expect(announcer?.textContent).toBe("Loading support roster…"));
	});

	it("uses the announcer the page supplies", async () => {
		document.body.innerHTML = '<div class="wrap"><h1>Support Roster</h1><div id="clm-overseer-app" data-module="support"></div>'
			+ '<div id="clm-overseer-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></div></div>';
		const supplied = document.querySelector<HTMLElement>("#clm-overseer-announcer");
		Object.assign(window, {
			CLM_OVERSEER: {
				restRoot: "https://example.test/wp-json/clm/v1/",
				nonce: "test-nonce",
				module: "support",
				caps: { clm_manage_support_roster: true },
				user: { id: 7, displayName: "Test Overseer" },
				congregationProfile: { supportRoles: {} },
				congregationProfileReadable: true,
			},
		});
		vi.stubGlobal("fetch", vi.fn(() => new Promise<Response>(() => {})));
		window.eval(adminScript);

		expect(document.querySelectorAll("#clm-overseer-announcer")).toHaveLength(1);
		await vi.waitFor(() => expect(supplied?.textContent).toBe("Loading support roster…"));
	});

	it("says which month is shown and returns the focus to the month button", async () => {
		const mount = startSupportView();
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer") as HTMLElement;
		await vi.waitFor(() => expect(buttonNamed("Next month →", mount)).toBeTruthy());
		await vi.waitFor(() => expect(announcer.textContent).toBe("Showing August 2026."));
		const label = mount.querySelector<HTMLElement>("[data-clm-view-label]");
		expect(label?.textContent).toBe("August 2026");
		expect(label?.hasAttribute("aria-live")).toBe(false);

		const next = buttonNamed("Next month →", mount);
		next.focus();
		next.click();
		expect(next.isConnected).toBe(false);

		await vi.waitFor(() => expect(announcer.textContent).toBe("Showing September 2026."));
		const newNext = buttonNamed("Next month →", mount);
		expect(newNext).not.toBe(next);
		expect(document.activeElement).toBe(newNext);
	});

	it("says a finished screen has loaded and leaves the focus alone when no month button had it", async () => {
		const mount = startTalksView();
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer") as HTMLElement;
		await vi.waitFor(() => expect(buttonNamed("Edit", mount)).toBeTruthy());
		await vi.waitFor(() => expect(announcer.textContent).toBe("Screen loaded."));
		expect(document.activeElement).toBe(document.body);
	});

	it("says the auto-fill preview result and the saved message through the announcer", async () => {
		const mount = startTalksView();
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer") as HTMLElement;
		const spoken: string[] = [];
		const observer = new MutationObserver(() => {
			const text = announcer.textContent || "";
			if (text && spoken[spoken.length - 1] !== text) spoken.push(text);
		});
		observer.observe(announcer, { childList: true, characterData: true, subtree: true });
		await vi.waitFor(() => expect(buttonNamed("Auto-fill", mount)).toBeTruthy());

		let proposals = [
			{ date: "2030-04-14", participantName: "Speaker One", outlineNumber: 12, title: "A public talk" },
			{ date: "2030-04-21", participantName: "Speaker Two", outlineNumber: 15, title: "Another talk" },
		];
		vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
			if (path === "public-talk-auto-fill/preview") {
				return response({ preview: { proposals, unfilled: [{ date: "2030-04-28" }], kept: [] } });
			}
			if (path === "public-talk-auto-fill/apply") return response({});
			if (path === "talks") return response({ talks: [] });
			if (path === "talk-assignment-candidates") {
				return response({ localSpeakers: [], sundayChairmen: [], watchtowerReaders: [], hospitalityGroups: [] });
			}
			throw new Error(`Unexpected request: ${rawUrl}`);
		}));

		buttonNamed("Auto-fill", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Preview", mount)).toBeTruthy());
		buttonNamed("Preview", mount).click();
		await vi.waitFor(() => expect(announcer.textContent).toBe(
			"2 talks proposed. The preview is at the end of this screen. 1 date could not be filled.",
		));

		proposals = [];
		buttonNamed("Preview", mount).click();
		await vi.waitFor(() => expect(announcer.textContent).toBe("Nothing to fill. 1 date could not be filled."));

		proposals = [{ date: "2030-04-14", participantName: "Speaker One", outlineNumber: 12, title: "A public talk" }];
		buttonNamed("Preview", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Save this plan", mount)).toBeTruthy());
		spoken.length = 0;
		buttonNamed("Save this plan", mount).click();
		// The saved message is not lost to the "Loading…" line of the screen that is redrawn after it.
		await vi.waitFor(() => expect(spoken).toContain("Auto-fill saved. Those talks stay unlocked until you edit them. The names stay a draft until you publish them."));
		observer.disconnect();
		expect(spoken).not.toContain("Loading public talks…");
	});

	it("says a result message once, through the announcer, and keeps an error as an alert", async () => {
		const mount = startTalksView();
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer") as HTMLElement;
		await vi.waitFor(() => expect(buttonNamed("Import CSV", mount)).toBeTruthy());
		vi.stubGlobal("fetch", vi.fn(async () => response({ ready: 3, blocked: 1, rows: [] })));
		buttonNamed("Import CSV", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Preview", mount)).toBeTruthy());

		// No file chosen yet: the error banner is an alert, which is read when it is added.
		buttonNamed("Preview", mount).click();
		await vi.waitFor(() => expect(mount.querySelector('.notice-error[role="alert"]')?.textContent).toContain("Choose a CSV file."));
		expect(mount.querySelector(".notice-error")?.getAttribute("aria-live")).toBe("assertive");
		expect(announcer.textContent).not.toContain("Choose a CSV file.");

		Object.defineProperty(mount.querySelector('input[name="file"]'), "files", {
			configurable: true,
			value: [{ text: async () => "type,date" }],
		});
		buttonNamed("Preview", mount).click();
		await vi.waitFor(() => expect(announcer.textContent).toBe("3 ready, 1 not ready."));
		const banner = mount.querySelector<HTMLElement>(".notice-success");
		expect(banner?.textContent).toContain("3 ready, 1 not ready.");
		// The banner is not a live region of its own, so the message is not read twice.
		expect(banner?.hasAttribute("role")).toBe(false);
		expect(banner?.hasAttribute("aria-live")).toBe(false);

		// The same message again is still spoken: the announcer is emptied first.
		const changes: string[] = [];
		const observer = new MutationObserver(() => changes.push(announcer.textContent || ""));
		observer.observe(announcer, { childList: true, characterData: true, subtree: true });
		buttonNamed("Preview", mount).click();
		await vi.waitFor(() => expect(changes).toEqual(["", "3 ready, 1 not ready."]));
		observer.disconnect();
	});

	it("renders unsafe REST origin boot errors inside a role=alert container", () => {
		document.body.innerHTML =
			'<p class="clm-js-required">JavaScript required</p>' +
			'<div id="clm-overseer-app" data-module="dashboard"></div>';
		Object.assign(window, {
			CLM_OVERSEER: {
				restRoot: "http://evil.example/wp-json/clm/v1/",
				nonce: "test-nonce",
				module: "dashboard",
				congregationProfileReadable: true,
			},
		});

		window.eval(adminScript);

		const mount = document.querySelector<HTMLElement>("#clm-overseer-app");
		const alert = mount?.querySelector<HTMLElement>('[role="alert"]');
		expect(alert).not.toBeNull();
		expect(alert?.getAttribute("aria-live")).toBe("assertive");
		expect(alert?.getAttribute("aria-atomic")).toBe("true");
		expect(alert?.textContent).toContain("HTTPS REST origin is not configured safely");
	});

	it("renders unreadable congregation settings boot errors inside a role=alert container", () => {
		document.body.innerHTML =
			'<p class="clm-js-required">JavaScript required</p>' +
			'<div id="clm-overseer-app" data-module="dashboard"></div>';
		Object.assign(window, {
			CLM_OVERSEER: {
				restRoot: "https://example.test/wp-json/clm/v1/",
				nonce: "test-nonce",
				module: "dashboard",
				congregationProfileReadable: false,
			},
		});

		window.eval(adminScript);

		const mount = document.querySelector<HTMLElement>("#clm-overseer-app");
		const alert = mount?.querySelector<HTMLElement>('[role="alert"]');
		expect(alert).not.toBeNull();
		expect(alert?.getAttribute("aria-live")).toBe("assertive");
		expect(alert?.getAttribute("aria-atomic")).toBe("true");
		expect(alert?.textContent).toContain("congregation workflow settings could not be read safely");
	});

	it("keeps hidden export fields out of the focus loop", async () => {
		const mount = startSupportView();
		await vi.waitFor(() => expect(buttonNamed("Export PDF roster", mount)).toBeTruthy());
		const exportButton = buttonNamed("Export PDF roster", mount);
		exportButton.focus();
		exportButton.click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export support roster"]');
		const hiddenScope = dialog.querySelector<HTMLInputElement>('input[type="hidden"][name="groupId"]');
		const month = dialog.querySelector<HTMLSelectElement>('select[name="month"]');
		expect(hiddenScope).not.toBeNull();
		expect(document.activeElement).toBe(month);
		const cssHidden = document.createElement("div");
		cssHidden.style.display = "none";
		cssHidden.innerHTML = "<button type=\"button\">CSS-hidden action</button>";
		dialog.querySelector("form")?.prepend(cssHidden);

		month?.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", shiftKey: true, bubbles: true, cancelable: true,
		}));
		const cancel = buttonNamed("Cancel", dialog);
		expect(document.activeElement).toBe(cancel);
		cancel.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", bubbles: true, cancelable: true,
		}));
		expect(document.activeElement).toBe(month);

		cancel.click();
		expect(document.querySelector(".clm-dialog")).toBeNull();
		expect(document.activeElement).toBe(exportButton);
	});

	it("focuses the dialog itself when no tabbable control remains", async () => {
		const mount = startSupportView();
		await vi.waitFor(() => expect(buttonNamed("Export PDF roster", mount)).toBeTruthy());
		const exportButton = buttonNamed("Export PDF roster", mount);
		exportButton.focus();
		exportButton.click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export support roster"]');

		for (const control of dialog.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLButtonElement>("input,select,button")) {
			control.disabled = true;
		}
		dialog.focus();
		dialog.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", bubbles: true, cancelable: true,
		}));
		expect(document.activeElement).toBe(dialog);

		dialog.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Escape", bubbles: true, cancelable: true,
		}));
		expect(document.querySelector(".clm-dialog")).toBeNull();
		expect(document.activeElement).toBe(exportButton);
	});

	it("matches closed and open assigned-territory details in the focus loop", async () => {
		const mount = startSupportView();
		await vi.waitFor(() => expect(buttonNamed("Export PDF roster", mount)).toBeTruthy());
		buttonNamed("Export PDF roster", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export support roster"]');
		const form = dialog.querySelector("form");
		const month = dialog.querySelector<HTMLSelectElement>('select[name="month"]');
		const details = document.createElement("details");
		details.className = "clm-assigned-territory-coordinate-details";
		details.innerHTML = [
			"<summary>Accessible coordinate details</summary>",
			'<label>Boundary coordinates<textarea name="boundaryCoordinates"></textarea></label>',
		].join("");
		form?.append(details);

		const summary = details.querySelector<HTMLElement>("summary");
		const coordinates = details.querySelector<HTMLTextAreaElement>("textarea");
		expect(month).not.toBeNull();
		expect(summary).not.toBeNull();
		expect(coordinates).not.toBeNull();

		summary?.focus();
		summary?.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", bubbles: true, cancelable: true,
		}));
		expect(document.activeElement).toBe(month);

		month?.focus();
		month?.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", shiftKey: true, bubbles: true, cancelable: true,
		}));
		expect(document.activeElement).toBe(summary);

		details.open = true;
		coordinates?.focus();
		coordinates?.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", bubbles: true, cancelable: true,
		}));
		expect(document.activeElement).toBe(month);

		month?.dispatchEvent(new KeyboardEvent("keydown", {
			key: "Tab", shiftKey: true, bubbles: true, cancelable: true,
		}));
		expect(document.activeElement).toBe(coordinates);
	});

	it("uses the checked radio as the access dialog tab stop", async () => {
		const mount = startAccessView();
		await vi.waitFor(() => expect(buttonNamed("Manage access", mount)).toBeTruthy());
		buttonNamed("Manage access", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Manage Congregation Assistant access"]');
		const radios = [...dialog.querySelectorAll<HTMLInputElement>('input[name="roleType"]')];
		const checked = radios.find((radio) => radio.checked);
		expect(radios.length).toBeGreaterThan(1);
		expect(checked?.value).toBe("none");
		expect(document.activeElement).toBe(checked);

		const groupOverseer = radios.find((radio) => radio.value === "clm_group_overseer");
		expect(groupOverseer).not.toBeNull();
		groupOverseer?.click();
		groupOverseer?.focus();
		const reverseTab = new KeyboardEvent("keydown", {
			key: "Tab", shiftKey: true, bubbles: true, cancelable: true,
		});
		groupOverseer?.dispatchEvent(reverseTab);
		const cancel = buttonNamed("Cancel", dialog);
		expect(reverseTab.defaultPrevented).toBe(true);
		expect(document.activeElement).toBe(cancel);

		const forwardTab = new KeyboardEvent("keydown", {
			key: "Tab", bubbles: true, cancelable: true,
		});
		cancel.dispatchEvent(forwardTab);
		expect(forwardTab.defaultPrevented).toBe(true);
		expect(document.activeElement).toBe(groupOverseer);
	});

	describe("emergency dialog close handles", () => {
		function trackBeforeUnloadListeners() {
			const active = new Set<EventListenerOrEventListenerObject>();
			const originalAdd = window.addEventListener.bind(window);
			const originalRemove = window.removeEventListener.bind(window);
			const addSpy = vi.spyOn(window, "addEventListener").mockImplementation(((
				type: string,
				listener: EventListenerOrEventListenerObject,
				options?: boolean | AddEventListenerOptions,
			) => {
				if (type === "beforeunload") active.add(listener);
				return originalAdd(type, listener, options);
			}) as typeof window.addEventListener);
			const removeSpy = vi.spyOn(window, "removeEventListener").mockImplementation(((
				type: string,
				listener: EventListenerOrEventListenerObject,
				options?: boolean | EventListenerOptions,
			) => {
				if (type === "beforeunload") active.delete(listener);
				return originalRemove(type, listener, options);
			}) as typeof window.removeEventListener);
			return { active, addSpy, removeSpy };
		}

		it("routes Revoke in manageEmergencyInvites through openDialog close, releasing beforeunload and restoring focus", async () => {
			const listeners = trackBeforeUnloadListeners();
			const mount = startEmergencyView({ hasActiveInvite: true });
			await vi.waitFor(() => expect(buttonNamed("Manage invite", mount)).toBeTruthy());
			const opener = buttonNamed("Manage invite", mount);
			opener.focus();
			const focusSpy = vi.spyOn(opener, "focus");
			opener.click();

			const invitesDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Manage invites · Example Family"]');
			expect(listeners.active.size).toBe(1);

			buttonNamed("Revoke", invitesDialog).click();
			const confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
			buttonNamed("Revoke invitation", confirmDialog).click();

			await vi.waitFor(() => expect(document.querySelector(".clm-dialog-backdrop")).toBeNull());
			expect(listeners.active.size).toBe(0);
			expect(focusSpy).toHaveBeenCalledOnce();
		});

		it("keeps the manage invites dialog open when Revoke DELETE fails", async () => {
			const listeners = trackBeforeUnloadListeners();
			const rejection = new Promise<unknown>((resolve) => {
				process.once("unhandledRejection", resolve);
			});
			const mount = startEmergencyView({
				hasActiveInvite: true,
				onDeleteInvite: async () => ({
					ok: false,
					status: 500,
					headers: new Headers({ "content-type": "application/json" }),
					json: async () => ({ message: "Could not revoke invitation." }),
					text: async () => JSON.stringify({ message: "Could not revoke invitation." }),
				} as Response),
			});
			await vi.waitFor(() => expect(buttonNamed("Manage invite", mount)).toBeTruthy());
			buttonNamed("Manage invite", mount).click();

			const invitesDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Manage invites · Example Family"]');
			buttonNamed("Revoke", invitesDialog).click();
			const confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
			buttonNamed("Revoke invitation", confirmDialog).click();

			await rejection;
			await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).toBeNull());
			expect(document.body.contains(invitesDialog)).toBe(true);
			expect(listeners.active.size).toBe(1);
			buttonNamed("Cancel", invitesDialog).click();
			expect(listeners.active.size).toBe(0);
		});

		it("routes Choose primary contact through openDialog close so the chained family dialog preserves opener focus", async () => {
			const listeners = trackBeforeUnloadListeners();
			const mount = startEmergencyView({
				hasActiveInvite: true,
				hasPrimaryContact: false,
			});
			await vi.waitFor(() => expect(buttonNamed("Manage invite", mount)).toBeTruthy());
			const opener = buttonNamed("Manage invite", mount);
			opener.focus();
			opener.click();

			const invitesDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Manage invites · Example Family"]');
			expect(listeners.active.size).toBe(1);

			buttonNamed("Choose primary contact", invitesDialog).click();
			const familyDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit family"]');
			expect(document.querySelectorAll(".clm-dialog-backdrop")).toHaveLength(1);
			expect(document.body.contains(invitesDialog)).toBe(false);
			expect(listeners.active.size).toBe(1);

			buttonNamed("Cancel", familyDialog).click();
			expect(document.querySelector(".clm-dialog-backdrop")).toBeNull();
			expect(listeners.active.size).toBe(0);
			expect(document.activeElement).toBe(opener);
		});

		it("routes Create another invite through openDialog close so the chained invite dialog preserves opener focus", async () => {
			const listeners = trackBeforeUnloadListeners();
			const mount = startEmergencyView({
				hasActiveInvite: false,
				hasPrimaryContact: true,
				invites: [{
					id: "invite-expired",
					label: "Old invite",
					expiresAt: "2020-01-01 00:00:00",
					maxUses: 1,
					useCount: 0,
					disabled: false,
					lastUsedAt: null,
				}],
			});
			await vi.waitFor(() => expect(buttonNamed("Invite primary contact", mount)).toBeTruthy());
			const opener = buttonNamed("Invite primary contact", mount);
			opener.focus();
			opener.click();

			const invitesDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Manage invites · Example Family"]');
			expect(listeners.active.size).toBe(1);

			buttonNamed("Create another invite", invitesDialog).click();
			const inviteDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Invite Alex Example"]');
			expect(document.querySelectorAll(".clm-dialog-backdrop")).toHaveLength(1);
			expect(document.body.contains(invitesDialog)).toBe(false);
			expect(listeners.active.size).toBe(1);

			buttonNamed("Cancel", inviteDialog).click();
			expect(document.querySelector(".clm-dialog-backdrop")).toBeNull();
			expect(listeners.active.size).toBe(0);
			expect(document.activeElement).toBe(opener);
		});

		it("routes Update manual record through openDialog close so the chained record dialog preserves opener focus", async () => {
			const listeners = trackBeforeUnloadListeners();
			const mount = startEmergencyView({
				hasRecord: true,
				recordSource: "overseer_entry",
			});
			await vi.waitFor(() => expect(buttonNamed("Reveal record", mount)).toBeTruthy());
			const opener = buttonNamed("Reveal record", mount);
			opener.focus();
			opener.click();

			const recordDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Emergency record · Example Family"]');
			expect(listeners.active.size).toBe(1);

			buttonNamed("Update manual record", recordDialog).click();
			const editorDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Update emergency record · Example Family"]');
			expect(document.querySelectorAll(".clm-dialog-backdrop")).toHaveLength(1);
			expect(document.body.contains(recordDialog)).toBe(false);
			expect(listeners.active.size).toBe(1);

			buttonNamed("Cancel", editorDialog).click();
			expect(document.querySelector(".clm-dialog-backdrop")).toBeNull();
			expect(listeners.active.size).toBe(0);
			expect(document.activeElement).toBe(opener);
		});

		it("routes Delete record in openEmergencyRecord through openDialog close, releasing beforeunload and restoring focus", async () => {
			const listeners = trackBeforeUnloadListeners();
			const mount = startEmergencyView({ hasRecord: true });
			await vi.waitFor(() => expect(buttonNamed("Reveal record", mount)).toBeTruthy());
			const opener = buttonNamed("Reveal record", mount);
			opener.focus();
			const focusSpy = vi.spyOn(opener, "focus");
			opener.click();

			const recordDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Emergency record · Example Family"]');
			expect(listeners.active.size).toBe(1);

			buttonNamed("Delete record", recordDialog).click();
			const confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
			buttonNamed("Delete record", confirmDialog).click();

			await vi.waitFor(() => expect(document.querySelector(".clm-dialog-backdrop")).toBeNull());
			expect(listeners.active.size).toBe(0);
			expect(focusSpy).toHaveBeenCalledOnce();
		});

		it("keeps the emergency record dialog open when Delete record DELETE fails", async () => {
			const listeners = trackBeforeUnloadListeners();
			const rejection = new Promise<unknown>((resolve) => {
				process.once("unhandledRejection", resolve);
			});
			const mount = startEmergencyView({
				hasRecord: true,
				onDeleteRecord: async () => ({
					ok: false,
					status: 500,
					headers: new Headers({ "content-type": "application/json" }),
					json: async () => ({ message: "Could not delete record." }),
					text: async () => JSON.stringify({ message: "Could not delete record." }),
				} as Response),
			});
			await vi.waitFor(() => expect(buttonNamed("Reveal record", mount)).toBeTruthy());
			buttonNamed("Reveal record", mount).click();

			const recordDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Emergency record · Example Family"]');
			buttonNamed("Delete record", recordDialog).click();
			const confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
			buttonNamed("Delete record", confirmDialog).click();

			await rejection;
			await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).toBeNull());
			expect(document.body.contains(recordDialog)).toBe(true);
			expect(listeners.active.size).toBe(1);
			buttonNamed("Cancel", recordDialog).click();
			expect(listeners.active.size).toBe(0);
		});
	});
});
