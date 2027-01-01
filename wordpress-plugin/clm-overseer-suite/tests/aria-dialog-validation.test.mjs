// @vitest-environment jsdom
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";
import {
	buildSelfEmergencyInfoPayload,
	buildShepherdingCallSavePayload,
	createNoticeProposalsView,
	createValidationState,
	ensureAlertId,
} from "../assets/participant-web-core-v1.mjs";
import { renderOpsSection } from "../assets/admin-web-ops.mjs";

const proposalsFixture = JSON.parse(
	readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-proposals-v1.json"), "utf8")
);

afterEach(() => {
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe("createValidationState and ensureAlertId", () => {
	it("assigns unique stable ids to alerts without overwriting an existing id", () => {
		const a = document.createElement("p");
		const b = document.createElement("p");
		const c = document.createElement("p");
		c.id = "custom-alert-id";

		const idA = ensureAlertId(a, "clm-test-alert");
		const idB = ensureAlertId(b, "clm-test-alert");
		const idC = ensureAlertId(c, "clm-test-alert");

		expect(idA).toMatch(/^clm-test-alert-\d+$/);
		expect(idB).toMatch(/^clm-test-alert-\d+$/);
		expect(idA).not.toBe(idB);
		expect(ensureAlertId(a, "clm-test-alert")).toBe(idA);
		expect(idC).toBe("custom-alert-id");
	});

	it("marks invalid controls, preserves existing aria-describedby tokens, and clears on edit or replacement", () => {
		const alertEl = document.createElement("p");
		alertEl.setAttribute("role", "alert");
		const validation = createValidationState(alertEl, { prefix: "clm-unit-alert" });
		const alertId = validation.getAlertId();
		expect(alertId).toBe(alertEl.id);
		expect(alertId).toMatch(/^clm-unit-alert-\d+$/);

		const first = document.createElement("input");
		first.setAttribute("aria-describedby", "first-help");
		const second = document.createElement("input");

		// Mark first control: preserves existing token
		validation.sync("First field is required.", "error", first);
		expect(first.getAttribute("aria-invalid")).toBe("true");
		expect(first.getAttribute("aria-describedby")).toBe(`first-help ${alertId}`);

		// Replace with second control: clears first and preserves first-help
		validation.sync("Second field is required.", "error", second);
		expect(first.hasAttribute("aria-invalid")).toBe(false);
		expect(first.getAttribute("aria-describedby")).toBe("first-help");
		expect(second.getAttribute("aria-invalid")).toBe("true");
		expect(second.getAttribute("aria-describedby")).toBe(alertId);

		// Editing second control clears aria-invalid and removes aria-describedby completely
		second.dispatchEvent(new Event("input", { bubbles: true }));
		expect(second.hasAttribute("aria-invalid")).toBe(false);
		expect(second.hasAttribute("aria-describedby")).toBe(false);

		// Re-mark first and clear via empty message or success message
		validation.sync("Still invalid.", "error", first);
		expect(first.getAttribute("aria-invalid")).toBe("true");
		validation.sync("Saved.", "success", first);
		expect(first.hasAttribute("aria-invalid")).toBe(false);
		expect(first.getAttribute("aria-describedby")).toBe("first-help");
	});

	it("clears invalid state on a fieldset or group container when a nested radio or checkbox changes", () => {
		const alertEl = document.createElement("p");
		const validation = createValidationState(alertEl, { prefix: "clm-group-alert" });
		const group = document.createElement("fieldset");
		const cb = document.createElement("input");
		cb.type = "checkbox";
		group.append(cb);
		document.body.append(alertEl, group);

		validation.mark(group);
		expect(group.getAttribute("aria-invalid")).toBe("true");
		expect(group.getAttribute("aria-describedby")).toBe(alertEl.id);

		cb.checked = true;
		cb.dispatchEvent(new Event("change", { bubbles: true }));
		expect(group.hasAttribute("aria-invalid")).toBe(false);
		expect(group.hasAttribute("aria-describedby")).toBe(false);
	});
});

describe("what takes a mark away, and what does not", () => {
	const marked = (node) => node.getAttribute("aria-invalid") === "true";
	const send = (node, type) => node.dispatchEvent(new Event(type, { bubbles: true }));

	it("keeps the mark of a group while somebody searches in it, and drops it at a choice", () => {
		const validation = createValidationState(document.createElement("p"));
		const group = document.createElement("fieldset");
		group.innerHTML = '<input type="search"><input type="checkbox">';
		validation.mark(group);
		send(group.children[0], "input");
		expect(marked(group)).toBe(true);
		send(group.children[1], "change");
		expect(marked(group)).toBe(false);
	});

	it("drops the mark when a related control puts it right, and listens no longer after that", () => {
		const alertEl = document.createElement("p");
		const validation = createValidationState(alertEl);
		const date = document.createElement("input");
		const toBeDecided = document.createElement("input");
		toBeDecided.type = "checkbox";
		validation.sync("Choose the date.", "error", date, [toBeDecided, null]);
		send(toBeDecided, "change");
		expect(marked(date)).toBe(false);

		const other = document.createElement("input");
		validation.sync("Enter a name.", "error", other);
		send(toBeDecided, "change");
		send(date, "input");
		expect(marked(other)).toBe(true);
		// A refusal that is no field's fault takes the mark of the last one away and blames nobody.
		validation.sync("WordPress could not be reached.", "error");
		expect(document.querySelectorAll("[aria-invalid]").length).toBe(0);
		expect(marked(other)).toBe(false);
	});

	it("names the other fields that can put a shepherding call right", () => {
		const bundle = { from: "2029-01-10", to: "2030-07-09", visitors: [{ id: "v-1", appointment: "elder" }, { id: "v-2", appointment: "elder" }] };
		const draft = { dateTbd: false, visitDate: "2030-01-10", householdIds: ["v-1"], visitorIds: ["v-1", "v-2"], status: "planned", notes: "" };
		expect(buildShepherdingCallSavePayload(draft, null, bundle)).toMatchObject({ field: "visitorIds", related: ["householdIds"] });
		expect(buildShepherdingCallSavePayload({ ...draft, householdIds: ["h-1"], dateTbd: true, status: "completed" }, null, bundle))
			.toMatchObject({ field: "visitDate", related: ["status"] });
	});
});

describe("Notice Proposal validation passes failing control to dialog.say", () => {
	it("passes title, body, and group controls when validation fails", async () => {
		const calls = [];
		let dialogNode = null;
		const view = createNoticeProposalsView({
			doc: document,
			request: async () => structuredClone({ ...proposalsFixture.elder, groups: [], waiting: [], answered: [] }),
			fileButton: () => document.createElement("button"),
			openDialog: (build) => {
				dialogNode = document.createElement("div");
				const alertEl = document.createElement("p");
				alertEl.setAttribute("role", "alert");
				const validation = createValidationState(alertEl, { prefix: "clm-proposal-alert" });
				build(dialogNode, {
					say: (text, kind = "error", control = null) => {
						calls.push({ text, kind, control, alertId: alertEl.id });
						validation.sync(text, kind, control);
					},
					isOpen: () => true,
					saving: () => {},
				});
				dialogNode.append(alertEl);
				document.body.append(dialogNode);
			},
			closeDialog: () => {},
			confirm: () => {},
			say: () => {},
			failed: async () => false,
			readBoard: async () => [],
		});
		document.body.append(view.node);
		view.take({ canSend: false, canPropose: true });
		await view.load();

		const writeBtn = [...view.node.querySelectorAll("button")].find((b) => b.textContent.includes("Write a notice"));
		writeBtn.click();

		const sendBtn = [...dialogNode.querySelectorAll("button")].find((b) => b.textContent === "Send for approval");
		const titleInput = dialogNode.querySelector('input[type="text"]');
		const bodyTextarea = dialogNode.querySelector("textarea");
		const selects = [...dialogNode.querySelectorAll("select")];
		const audienceSelect = selects[1];
		const groupSelect = selects[2];

		// Empty title -> marks title input
		sendBtn.click();
		expect(calls.at(-1).control).toBe(titleInput);
		expect(titleInput.getAttribute("aria-invalid")).toBe("true");
		expect(titleInput.getAttribute("aria-describedby")).toBe(calls.at(-1).alertId);

		// Typing in title clears aria-invalid immediately
		titleInput.value = "Circuit assembly reminder";
		titleInput.dispatchEvent(new Event("input", { bubbles: true }));
		expect(titleInput.hasAttribute("aria-invalid")).toBe(false);

		// Empty body -> marks body textarea
		sendBtn.click();
		expect(calls.at(-1).control).toBe(bodyTextarea);
		expect(bodyTextarea.getAttribute("aria-invalid")).toBe("true");

		// Typing in body clears aria-invalid
		bodyTextarea.value = "Please arrive early.";
		bodyTextarea.dispatchEvent(new Event("input", { bubbles: true }));
		expect(bodyTextarea.hasAttribute("aria-invalid")).toBe(false);

		// Audience "group" with no groups -> marks group select
		audienceSelect.value = "group";
		audienceSelect.dispatchEvent(new Event("change", { bubbles: true }));
		sendBtn.click();
		expect(calls.at(-1).control).toBe(groupSelect);
		expect(groupSelect.getAttribute("aria-invalid")).toBe("true");
	});
});

describe("Payload builders identify failing field keys", () => {
	it("buildSelfEmergencyInfoPayload returns field keys for top-level and address fields", () => {
		const base = {
			contactName: "Sam Sample",
			contactPhone: "+1 555 0100",
			contactEmail: "sam@example.test",
			currentAddress: { line1: "10 Oak St", line2: "", suburb: "North", city: "Sampleton", province: "CA", postalCode: "12345", country: "US" },
			emergencyContactName: "Pat Sample",
			emergencyContactRelationship: "Sibling",
			emergencyContactPhone: "+1 555 0101",
			emergencyContactEmail: "",
			emergencyAddress: { line1: "20 Pine St", line2: "", suburb: "South", city: "Sampleton", province: "CA", postalCode: "12346", country: "US" },
			additionalNotes: "",
		};
		expect(buildSelfEmergencyInfoPayload({ ...base, contactName: " " }).field).toBe("contactName");
		expect(buildSelfEmergencyInfoPayload({ ...base, contactEmail: "not-an-email" }).field).toBe("contactEmail");
		expect(buildSelfEmergencyInfoPayload({
			...base,
			currentAddress: { ...base.currentAddress, postalCode: "9".repeat(25) },
		}).field).toBe("currentAddress.postalCode");
		expect(buildSelfEmergencyInfoPayload({ ...base, additionalNotes: "a".repeat(2005) }).field).toBe("additionalNotes");
	});

	it("buildShepherdingCallSavePayload returns field keys for date, households, visitors, and notes", () => {
		const bundle = {
			today: "2030-01-10",
			from: "2029-01-10",
			to: "2030-07-09",
			households: [{ id: "h-1", displayName: "Sam Sample" }],
			visitors: [
				{ id: "v-1", displayName: "Elder One", appointment: "elder" },
				{ id: "v-2", displayName: "Servant Two", appointment: "ministerial_servant" },
			],
		};
		const elderId = "v-1";
		const otherVisitor = "v-2";
		const householdId = "h-1";

		expect(buildShepherdingCallSavePayload({
			dateTbd: false, visitDate: "", householdIds: [householdId], visitorIds: [elderId, otherVisitor], status: "planned", notes: "",
		}, null, bundle).field).toBe("visitDate");

		expect(buildShepherdingCallSavePayload({
			dateTbd: true, visitDate: "", householdIds: [], visitorIds: [elderId, otherVisitor], status: "planned", notes: "",
		}, null, bundle).field).toBe("householdIds");

		expect(buildShepherdingCallSavePayload({
			dateTbd: true, visitDate: "", householdIds: [householdId], visitorIds: [elderId], status: "planned", notes: "",
		}, null, bundle).field).toBe("visitorIds");

		expect(buildShepherdingCallSavePayload({
			dateTbd: true, visitDate: "", householdIds: [householdId], visitorIds: [elderId, otherVisitor], status: "planned", notes: "x".repeat(4001),
		}, null, bundle).field).toBe("notes");
	});
});

describe("admin-web-ops openParticipantDialog ARIA validation", () => {
	it("assigns a unique alert id, marks failing inputs and radio group, preserves tokens, and clears on edit", async () => {
		const container = document.createElement("div");
		document.body.appendChild(container);
		const ctx = {
			scopes: ["participants:read", "participants:write"],
			profile: {},
			request: vi.fn(async () => ({
				groups: [{ id: 3, label: "Group Alpha" }],
				participants: [],
			})),
			helpers: { createValidationState: (alertEl) => createValidationState(alertEl, { prefix: "clm-ops-dialog-alert" }) },
		};
		await renderOpsSection("directory", container, ctx);
		const addBtn = [...container.querySelectorAll("button")].find((b) => b.textContent.trim() === "Add publisher");
		addBtn.click();

		const dialog = document.querySelector(".clm-ops-dialog");
		const errBox = dialog.querySelector('[role="alert"]');
		expect(errBox.id).toMatch(/^clm-ops-dialog-alert-\d+$/);

		const textInputs = [...dialog.querySelectorAll('input[type="text"]')];
		const firstInput = textInputs[0];
		const lastInput = textInputs[1];
		const genderGroup = dialog.querySelector('fieldset');
		expect(dialog.querySelector('[role="group"]')).toBeNull();
		const radios = [...genderGroup.querySelectorAll('input[type="radio"]')];
		const submitBtn = [...dialog.querySelectorAll("button")].find((b) => b.textContent.trim() === "Add publisher");

		// Existing aria-describedby token on firstInput must be preserved
		firstInput.setAttribute("aria-describedby", "existing-hint");

		// Two-step confirm button: click twice to trigger submit()
		submitBtn.click();
		submitBtn.click();
		expect(firstInput.getAttribute("aria-invalid")).toBe("true");
		expect(firstInput.getAttribute("aria-describedby")).toBe(`existing-hint ${errBox.id}`);

		// Typing first name clears aria-invalid and restores existing-hint
		firstInput.value = "Nadia";
		firstInput.dispatchEvent(new Event("input", { bubbles: true }));
		expect(firstInput.hasAttribute("aria-invalid")).toBe(false);
		expect(firstInput.getAttribute("aria-describedby")).toBe("existing-hint");

		// Missing last name -> marks lastInput
		submitBtn.click();
		submitBtn.click();
		expect(lastInput.getAttribute("aria-invalid")).toBe("true");
		expect(lastInput.getAttribute("aria-describedby")).toBe(errBox.id);

		lastInput.value = "North";
		lastInput.dispatchEvent(new Event("input", { bubbles: true }));
		expect(lastInput.hasAttribute("aria-invalid")).toBe(false);

		// Missing brother/sister -> marks genderGroup container
		submitBtn.click();
		submitBtn.click();
		expect(genderGroup.getAttribute("aria-invalid")).toBe("true");
		expect(genderGroup.getAttribute("aria-describedby")).toBe(errBox.id);

		// Selecting a radio clears aria-invalid on genderGroup
		radios[1].checked = true;
		radios[1].dispatchEvent(new Event("change", { bubbles: true }));
		expect(genderGroup.hasAttribute("aria-invalid")).toBe(false);
		expect(genderGroup.hasAttribute("aria-describedby")).toBe(false);

		// What WordPress refuses for another reason is said, and no field is blamed.
		ctx.request.mockRejectedValueOnce(Object.assign(new Error("Too many requests."), { status: 429 }));
		submitBtn.click();
		submitBtn.click();
		await vi.waitFor(() => expect(errBox.hidden).toBe(false));
		expect(dialog.querySelector("[aria-invalid]")).toBeNull();
	});

	it("still says what is wrong on a page that has no createValidationState to give", async () => {
		const container = document.createElement("div");
		document.body.appendChild(container);
		await renderOpsSection("directory", container, {
			scopes: ["participants:read", "participants:write"],
			profile: {},
			request: async () => ({ groups: [{ id: 3, label: "Group Alpha" }], participants: [] }),
			helpers: {},
		});
		[...container.querySelectorAll("button")].find((b) => b.textContent.trim() === "Add publisher").click();
		const dialog = document.querySelector(".clm-ops-dialog");
		const submitBtn = [...dialog.querySelectorAll("button")].find((b) => b.textContent.trim() === "Add publisher");
		submitBtn.click();
		submitBtn.click();
		expect(dialog.querySelector('[role="alert"]').textContent).toBe("Enter a first name.");
		expect(dialog.querySelector("[aria-invalid]")).toBeNull();
	});
});
