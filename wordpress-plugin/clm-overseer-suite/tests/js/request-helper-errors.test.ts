import { webcrypto } from "node:crypto";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const publicFormsScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/public-forms.js"),
	"utf8",
);
const adminWebAppSource = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-web-app.mjs"),
	"utf8",
);
const participantWebAppSource = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/participant-web-app.mjs"),
	"utf8",
);

const UNREACHABLE_MESSAGE = "This device is offline or could not reach WordPress. Check the connection, then try again.";
const ADMIN_SESSION_EXPIRED_MESSAGE =
	"This page was open for too long, or you are no longer signed in. Copy anything you have not saved, then reload the page.";
const REOPEN_LINK_MESSAGE = "Reopen your invitation link to start again.";

function jsonResponse(data: unknown, status = 200): Response {
	return {
		ok: status >= 200 && status < 300,
		status,
		headers: new Headers({ "content-type": "application/json" }),
		json: async () => structuredClone(data),
		text: async () => JSON.stringify(data),
	} as Response;
}

function htmlResponse(html: string, status: number): Response {
	return {
		ok: status >= 200 && status < 300,
		status,
		headers: new Headers({ "content-type": "text/html; charset=utf-8" }),
		json: async () => {
			throw new SyntaxError("Unexpected token < in JSON");
		},
		text: async () => html,
	} as unknown as Response;
}

function b64url(bytes: Uint8Array): string {
	return Buffer.from(bytes).toString("base64").replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
}

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	await vi.waitFor(() => expect(root.querySelector(selector)).not.toBeNull());
	return root.querySelector(selector) as T;
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")].find((btn) => btn.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

function startAdminTalks(fetchImpl: (request: string | URL | Request, init?: RequestInit) => Promise<Response>): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="talks"></div>';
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
	vi.stubGlobal("fetch", vi.fn(fetchImpl));
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function setupPublicTalkForm(fetchImpl: (request: string | URL | Request, init?: RequestInit) => Promise<Response>): void {
	const token = b64url(new Uint8Array(32).fill(0x42));
	window.history.replaceState(null, "", `/clm/talk/#t=${token}`);
	Object.defineProperty(window, "isSecureContext", { value: true, configurable: true });
	Object.defineProperty(window, "crypto", { value: webcrypto, configurable: true });
	document.body.innerHTML = `
		<main
			id="clm-form-content"
			class="clm-public-shell"
			data-purpose="talk"
			data-session-url="https://example.test/wp-json/clm/v1/public/session"
			data-session-extend-url="https://example.test/wp-json/clm/v1/public/session/extend"
			data-emergency-url="https://example.test/wp-json/clm/v1/public/emergency"
			data-deletion-url="https://example.test/wp-json/clm/v1/public/emergency/deletion-request"
			data-talk-url="https://example.test/wp-json/clm/v1/public/talk-confirmation"
		>
			<header class="clm-public-header">
				<p id="clm-target-summary">Checking your secure invitation…</p>
			</header>
			<div id="clm-public-message" class="clm-notice" role="status" aria-live="polite" tabindex="-1"></div>
			<p id="clm-session-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
			<p id="clm-session-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>
			<div id="clm-session-warning" class="clm-notice clm-notice--warning clm-session-banner" hidden>
				<p id="clm-session-warning-text" class="clm-session-banner__text"></p>
				<button type="button" id="clm-extend-session" class="clm-secondary-button clm-session-banner__action" hidden>Extend session (+15 min)</button>
			</div>
			<form id="clm-talk-form" class="clm-public-form" hidden novalidate>
				<input name="talkNumber" type="number">
				<input name="title" required>
				<input name="songNumber" type="number" required>
				<input name="contact">
				<input name="hasMedia" type="checkbox">
				<div id="clm-media-fields" class="clm-media-fields" hidden>
					<textarea name="mediaNotes"></textarea>
					<label id="clm-media-upload-row" hidden>
						<input name="mediaFile" type="file" disabled>
					</label>
					<p id="clm-media-message"></p>
				</div>
				<input name="hospitality" type="checkbox">
				<textarea name="notes"></textarea>
				<button type="submit" class="clm-primary-button">Confirm talk securely</button>
			</form>
		</main>
	`;
	vi.stubGlobal("fetch", vi.fn(fetchImpl));
	window.eval(publicFormsScript);
}

function validTalkSessionResponse(): Response {
	return jsonResponse({
		aad: "public-talk-aad-v1",
		csrf: "csrf-token-123",
		transportSalt: b64url(new Uint8Array(32).fill(0x11)),
		expiresIn: 1800,
		extensionsRemaining: 3,
		target: {
			date: "2030-05-12",
			speakerName: "Jordan Patel",
			speakerCongregation: "Riverview",
			talkNumber: 42,
			title: "",
			songNumber: "",
			contact: "",
			hasMedia: false,
			mediaNotes: "",
			hospitality: false,
			notes: "",
		},
		mediaUpload: { allowed: false },
	});
}

afterEach(() => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
	document.body.innerHTML = "";
	window.history.replaceState(null, "", "/wp-admin/admin.php?page=clm-support");
});

describe("request helper wording alignment", () => {
	it("matches the companion web apps' unreachable message verbatim", () => {
		expect(adminWebAppSource).toContain(`ADMIN_UNREACHABLE_MESSAGE = ${JSON.stringify(UNREACHABLE_MESSAGE)}`);
		expect(participantWebAppSource).toContain(`UNREACHABLE_MESSAGE = ${JSON.stringify(UNREACHABLE_MESSAGE)}`);
	});
});

describe("admin-app.js api() error translation", () => {
	it.each(["Failed to fetch", "Load failed"])(
		"translates fetch TypeError(%s) in showError() while preserving TypeError, code, and cause",
		async (browserMessage) => {
			const originalError = new TypeError(browserMessage);
			const assignedErrors: unknown[] = [];
			const originalAssign = Object.assign;
			vi.spyOn(Object, "assign").mockImplementation((target: object, ...sources: unknown[]) => {
				const result = originalAssign(target, ...sources);
				if (result instanceof TypeError) assignedErrors.push(result);
				return result;
			});

			const mount = startAdminTalks(async () => {
				throw originalError;
			});

			const alert = await waitForElement<HTMLElement>('[role="alert"]', mount);
			expect(alert.textContent).toContain(UNREACHABLE_MESSAGE);
			expect(alert.textContent).not.toContain(browserMessage);

			const networkError = assignedErrors.find((err) => err instanceof TypeError && err.message === UNREACHABLE_MESSAGE) as
				| (TypeError & { code?: string; cause?: unknown })
				| undefined;
			expect(networkError).toBeInstanceOf(TypeError);
			expect(networkError?.code).toBe("local_network_unavailable");
			expect(networkError?.cause).toBe(originalError);
		},
	);

	it("translates fetch TypeError inside openDialog() while keeping typed fields intact", async () => {
		const talk = {
			id: "talk-1",
			date: "2030-04-07",
			talkNumber: 12,
			title: "Initial talk title",
			isLocal: true,
			speakerParticipantId: "speaker-1",
			speakerName: "Speaker One",
			speakerCongregation: "",
			songNumber: 10,
			hasMedia: false,
			mediaNotes: "",
			hospitality: false,
			chairmanParticipantId: null,
			watchtowerReaderParticipantId: null,
			status: "confirmed",
			rowVersion: 7,
			hospitalityGroupIds: [],
			hospitalityGroups: [],
		};
		const candidates = {
			localSpeakers: [{ id: "speaker-1", firstName: "Speaker", lastName: "One", groupLabel: "North" }],
			sundayChairmen: [],
			watchtowerReaders: [],
			hospitalityGroups: [],
		};

		const mount = startAdminTalks(async (request, init) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
			const method = String(init?.method || "GET").toUpperCase();
			if (path === "talks" && method === "GET") return jsonResponse({ talks: [talk] });
			if (path === "talks/talk-1" && method === "GET") return jsonResponse(talk);
			if (path === "talk-assignment-candidates" && method === "GET") return jsonResponse(candidates);
			if (path === "talks/talk-1" && method === "PUT") {
				throw new TypeError("Failed to fetch");
			}
			throw new Error(`Unexpected request: ${method} ${path}`);
		});

		await waitForElement("button", mount);
		await vi.waitFor(() => expect(mount.textContent).toContain("Initial talk title"));
		buttonNamed("Edit", mount).click();

		const dialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const titleInput = dialog.querySelector<HTMLInputElement>('input[name="title"]');
		expect(titleInput).not.toBeNull();
		titleInput!.value = "Edited unsaved talk title";

		const submitButton = dialog.querySelector<HTMLButtonElement>(".clm-actions button");
		expect(submitButton).not.toBeNull();
		submitButton!.click();

		const dialogAlert = await waitForElement<HTMLElement>(".clm-dialog-error", dialog);
		expect(dialogAlert.textContent).toContain(UNREACHABLE_MESSAGE);
		expect(dialogAlert.textContent).not.toContain("Failed to fetch");
		expect(titleInput!.value).toBe("Edited unsaved talk title");
	});

	it("translates WordPress rest_cookie_invalid_nonce into a plain sign-in expiry message", async () => {
		const mount = startAdminTalks(async () =>
			jsonResponse({ code: "rest_cookie_invalid_nonce", message: "Cookie check failed", data: { status: 403 } }, 403),
		);

		const alert = await waitForElement<HTMLElement>('[role="alert"]', mount);
		expect(alert.textContent).toContain(ADMIN_SESSION_EXPIRED_MESSAGE);
		expect(alert.textContent).not.toContain("Cookie check failed");
		expect(alert.textContent).not.toMatch(/nonce/i);
	});

	it("translates 401 cookie-check responses into the plain sign-in expiry message", async () => {
		const mount = startAdminTalks(async () =>
			jsonResponse({ code: "", message: "Cookie check failed" }, 401),
		);

		const alert = await waitForElement<HTMLElement>('[role="alert"]', mount);
		expect(alert.textContent).toContain(ADMIN_SESSION_EXPIRED_MESSAGE);
		expect(alert.textContent).not.toContain("Cookie check failed");
	});

	it.each([
		[429, "WordPress is busy right now. Wait a moment, then try again."],
		[502, "WordPress is temporarily unavailable. Wait a moment, then try again."],
		[503, "WordPress is temporarily unavailable. Wait a moment, then try again."],
		[504, "WordPress is temporarily unavailable. Wait a moment, then try again."],
		[500, "WordPress is temporarily unavailable. Wait a moment, then try again."],
		[404, "The request could not be completed. Try again."],
	])("translates non-JSON HTML HTTP %i responses without exposing numeric status codes", async (status, expectedMessage) => {
		const mount = startAdminTalks(async () => htmlResponse(`<html><body>${status} Error</body></html>`, status));

		const alert = await waitForElement<HTMLElement>('[role="alert"]', mount);
		expect(alert.textContent).toContain(expectedMessage);
		expect(alert.textContent).not.toContain(`Request failed (${status})`);
		expect(alert.textContent).not.toContain(String(status));
	});

	it("preserves structured JSON error messages from plugin REST endpoints", async () => {
		const mount = startAdminTalks(async () =>
			jsonResponse({ code: "clm_forbidden", message: "You do not have permission to view public talks.", data: { status: 403 } }, 403),
		);

		const alert = await waitForElement<HTMLElement>('[role="alert"]', mount);
		expect(alert.textContent).toContain("You do not have permission to view public talks.");
	});
});

describe("public-forms.js requestJson() and failureMessage() error translation", () => {
	it.each(["Failed to fetch", "Load failed"])(
		"translates fetch TypeError(%s) on submit while keeping typed form values intact",
		async (browserMessage) => {
			setupPublicTalkForm(async (request) => {
				const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
				if (rawUrl.endsWith("/public/session")) return validTalkSessionResponse();
				if (rawUrl.endsWith("/public/talk-confirmation")) {
					throw new TypeError(browserMessage);
				}
				throw new Error(`Unexpected request: ${rawUrl}`);
			});

			const form = await waitForElement<HTMLFormElement>("#clm-talk-form");
			await vi.waitFor(() => expect(form.hidden).toBe(false));

			const titleInput = form.querySelector<HTMLInputElement>('input[name="title"]')!;
			const songInput = form.querySelector<HTMLInputElement>('input[name="songNumber"]')!;
			titleInput.value = "Hope for the Future";
			songInput.value = "55";

			form.dispatchEvent(new Event("submit", { cancelable: true }));

			await vi.waitFor(() => {
				const notice = document.querySelector("#clm-public-message");
				expect(notice?.textContent).toContain(UNREACHABLE_MESSAGE);
			});

			const notice = document.querySelector("#clm-public-message")!;
			expect(notice.textContent).not.toContain(browserMessage);
			expect(titleInput.value).toBe("Hope for the Future");
			expect(songInput.value).toBe("55");
		},
	);

	it("translates fetch TypeError on initial session load", async () => {
		setupPublicTalkForm(async () => {
			throw new TypeError("Load failed");
		});

		await vi.waitFor(() => {
			const notice = document.querySelector("#clm-public-message");
			expect(notice?.textContent).toContain(UNREACHABLE_MESSAGE);
		});

		const notice = document.querySelector("#clm-public-message")!;
		expect(notice.textContent).not.toContain("Load failed");
		// The link's key is no longer in the address, so reloading the page would not help.
		expect(window.location.hash).toBe("");
		expect(notice.textContent).toContain(REOPEN_LINK_MESSAGE);
	});

	it("says to reopen the link after a busy proxy on load, and leaves the server's own refusal as it is", async () => {
		setupPublicTalkForm(async () => htmlResponse("<html><body>429</body></html>", 429));
		await vi.waitFor(() => {
			expect(document.querySelector("#clm-public-message")?.textContent).toBe(
				`This site is busy right now. Wait a moment, then try again. ${REOPEN_LINK_MESSAGE}`,
			);
		});

		setupPublicTalkForm(async () => jsonResponse({ code: "clm_link_unavailable", message: "This secure link is unavailable." }, 404));
		await vi.waitFor(() => {
			expect(document.querySelector("#clm-public-message")?.textContent).toBe("This secure link is unavailable.");
		});
	});

	it("does not call a fault in the page a lost connection", async () => {
		const requests: string[] = [];
		setupPublicTalkForm(async (request) => {
			requests.push(String(request));
			return validTalkSessionResponse();
		});
		const form = await waitForElement<HTMLFormElement>("#clm-talk-form");
		await vi.waitFor(() => expect(form.hidden).toBe(false));
		form.querySelector<HTMLInputElement>('input[name="title"]')!.value = "Hope for the Future";
		form.querySelector<HTMLInputElement>('input[name="songNumber"]')!.value = "55";
		vi.spyOn(webcrypto.subtle, "encrypt").mockRejectedValue(new TypeError("undefined is not an object"));

		form.dispatchEvent(new Event("submit", { cancelable: true }));

		await vi.waitFor(() => {
			expect(document.querySelector("#clm-public-message")?.textContent).toBe("The secure request could not be completed. Try again.");
		});
		expect(requests).toHaveLength(1);
	});

	it.each([
		[429, "This site is busy right now. Wait a moment, then try again."],
		[502, "This site is temporarily unavailable. Wait a moment, then try again."],
		[503, "This site is temporarily unavailable. Wait a moment, then try again."],
		[504, "This site is temporarily unavailable. Wait a moment, then try again."],
	])("translates non-JSON HTML HTTP %i proxy responses on submit while keeping entries intact", async (status, expectedMessage) => {
		setupPublicTalkForm(async (request) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			if (rawUrl.endsWith("/public/session")) return validTalkSessionResponse();
			if (rawUrl.endsWith("/public/talk-confirmation")) {
				return htmlResponse(`<html><body>${status} Gateway Error</body></html>`, status);
			}
			throw new Error(`Unexpected request: ${rawUrl}`);
		});

		const form = await waitForElement<HTMLFormElement>("#clm-talk-form");
		await vi.waitFor(() => expect(form.hidden).toBe(false));

		const titleInput = form.querySelector<HTMLInputElement>('input[name="title"]')!;
		const songInput = form.querySelector<HTMLInputElement>('input[name="songNumber"]')!;
		titleInput.value = "Steadfast Faith";
		songInput.value = "88";

		form.dispatchEvent(new Event("submit", { cancelable: true }));

		await vi.waitFor(() => {
			const notice = document.querySelector("#clm-public-message");
			expect(notice?.textContent).toContain(expectedMessage);
		});

		const notice = document.querySelector("#clm-public-message")!;
		expect(notice.textContent).not.toContain(String(status));
		expect(titleInput.value).toBe("Steadfast Faith");
		expect(songInput.value).toBe("88");
	});

	it("preserves structured JSON validation messages and error.fields on submit", async () => {
		setupPublicTalkForm(async (request) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			if (rawUrl.endsWith("/public/session")) return validTalkSessionResponse();
			if (rawUrl.endsWith("/public/talk-confirmation")) {
				return jsonResponse(
					{
						code: "clm_invalid_fields",
						message: "Please check the song number before submitting.",
						data: {
							fields: {
								songNumber: "Enter a song number between 1 and 151.",
							},
						},
					},
					400,
				);
			}
			throw new Error(`Unexpected request: ${rawUrl}`);
		});

		const form = await waitForElement<HTMLFormElement>("#clm-talk-form");
		await vi.waitFor(() => expect(form.hidden).toBe(false));

		const titleInput = form.querySelector<HTMLInputElement>('input[name="title"]')!;
		const songInput = form.querySelector<HTMLInputElement>('input[name="songNumber"]')!;
		titleInput.value = "Steadfast Faith";
		songInput.value = "999";

		form.dispatchEvent(new Event("submit", { cancelable: true }));

		await vi.waitFor(() => {
			const notice = document.querySelector("#clm-public-message");
			expect(notice?.textContent).toContain("Please check the song number before submitting.");
		});

		expect(songInput.getAttribute("aria-invalid")).toBe("true");
		expect(form.textContent).toContain("Enter a song number between 1 and 151.");
	});
});
