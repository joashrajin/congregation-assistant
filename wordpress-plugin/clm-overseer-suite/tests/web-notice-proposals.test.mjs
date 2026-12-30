import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { beforeEach, describe, expect, it } from "vitest";
import { createNoticeProposalsView } from "../assets/participant-web-core-v1.mjs";

/*
 * Notices that wait for approval, as the participant and the administrator web app both draw them:
 * against the lists of contracts/fixtures/mobile-notice-proposals-v1.json, which plugin, Android and
 * web app share, in a small stand-in for the page they are on.
 */
const { elder, approver, sendNew, sendChange, documentOnly, withFile } = JSON.parse(
	readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-proposals-v1.json"), "utf8")
);
const ELDER = { canSend: false, canPropose: true };
const APPROVER = { canSend: true, canApprove: true };
const NOTICE = Object.freeze({
	id: "notice-1", title: "Letter from the branch", body: "Please read the letter.\nIt is about the convention.", category: "letters",
	isPinned: false, isStanding: false, audienceType: "elders", audienceGroupId: null, audienceLabel: "Elders",
	authorName: "Sam Secretary", mine: false, createdAt: "2030-01-08 09:00:00", updatedAt: null, expiresAt: "2030-01-24 09:00:00", attachments: [],
});
const LIST = "GET messages/proposals";
const SEND = "POST messages/proposals";
const EARLIER_WAITS = "Your earlier change to this notice still waits for approval. Take it back first.";

/** An error as both shells raise it: with its status and WordPress' code and words; without them when no answer came. */
function refused(status, code, message) {
	return Object.assign(new Error(message), status === null ? {} : { status, code: `clm_${code}` });
}
const LOST = () => refused(null, "", "The connection was lost.");

/** The Notice Board of a shell: view.node above the notices, one dialog at a time, and a message line. */
function board(rights, first = { ...elder, waiting: [], answered: [] }) {
	const page = {
		list: first, notices: [NOTICE], rights, asked: [], said: [], confirms: [], changes: [], opened: [], boardReads: 0, dialog: null, ended: false,
		// What the next POST is answered with: an Error, a list, or a promise of either.
		next: null,
	};
	const boardNode = document.createElement("div");
	const buttons = (root) => [...root.querySelectorAll("button")];
	const view = createNoticeProposalsView({
		doc: document,
		request: async (method, route, body) => {
			page.asked.push([`${method} ${route}`, body]);
			const answer = await (method === "POST" && page.next !== null ? page.next : page.list);
			if (method === "POST") page.next = null;
			if (answer instanceof Error) throw answer;
			if (method === "POST") page.list = answer;
			return structuredClone(answer);
		},
		fileButton: (route, file, isOpen, say) => {
			const open = document.createElement("button");
			open.textContent = "Open";
			open.addEventListener("click", () => page.opened.push({ route, file, isOpen, say }));
			return open;
		},
		openDialog: (build, opener) => {
			page.dialog?.node.remove();
			const dialog = { node: document.createElement("div"), opener, error: "", savings: 0 };
			page.dialog = dialog;
			build(dialog.node, {
				say: (text) => { dialog.error = text; },
				isOpen: () => page.dialog === dialog,
				saving: (on) => { dialog.savings += on ? 1 : -1; },
			});
			document.body.append(dialog.node);
		},
		closeDialog: () => {
			page.dialog?.node.remove();
			page.dialog = null;
		},
		confirm: (question, proceed) => page.confirms.push({ ...question, proceed }),
		say: (text, kind, focus = false) => page.said.push([text, kind, focus]),
		failed: async (error) => {
			if (error.status !== 401) return false;
			page.ended = true;
			view.clear();
			return true;
		},
		readBoard: async () => {
			page.boardReads += 1;
			if (page.notices === null) return null;
			view.take(page.rights);
			page.draw();
			// As both shells do after every read of the board.
			await view.load();
			return page.notices;
		},
		changed: (list) => page.changes.push(list === null ? null : list.waiting.length),
	});
	page.view = view;
	page.draw = () => boardNode.replaceChildren(...page.notices.map((notice) => view.changeButton(notice)).filter(Boolean));
	page.settle = async () => { for (let turn = 0; turn < 40; turn += 1) await Promise.resolve(); };
	page.press = async (label, root = document.body) => {
		const button = buttons(root).find((candidate) => candidate.textContent === label);
		if (!button) throw new Error(`No button ${label} in: ${root.textContent}`);
		button.click();
		await page.settle();
		return button;
	};
	page.labels = (root = view.node) => buttons(root).map((button) => button.textContent);
	page.field = (label) => [...page.dialog.node.querySelectorAll("label")].find((candidate) => candidate.textContent.startsWith(label)).querySelector("input, select, textarea");
	page.write = (label, value) => {
		const field = page.field(label);
		field.value = value;
		field.dispatchEvent(new Event(field.tagName === "SELECT" ? "change" : "input"));
	};
	/** Chooses files in the form, and waits until they are read. */
	page.choose = async (...files) => {
		const picker = page.field("Document or picture");
		Object.defineProperty(picker, "files", { configurable: true, value: files });
		picker.dispatchEvent(new Event("change"));
		while (page.dialog.savings > 0) await new Promise((resolve) => { setTimeout(resolve, 1); });
	};
	/** The files in the form or in another place, by name, with their buttons. */
	page.files = (root = page.dialog.node) => [...root.querySelectorAll(".clm-notice-attachment-row")].map((row) => [...row.children].map((part) => part.textContent));
	page.sent = () => page.asked.filter(([route]) => route === SEND).map(([, body]) => body);
	page.open = async () => {
		view.take(rights);
		page.draw();
		await view.load();
	};
	document.body.replaceChildren(view.node, boardNode);
	return page;
}

const waitingOf = (item, ...others) => ({ ...elder, waiting: [item, ...others], answered: [] });
const rowsOf = (version) => [...version.querySelectorAll("dl > div")].map((row) => [...row.children].map((cell) => cell.textContent));

describe("notices for approval on the Notice Board", () => {
	beforeEach(() => document.body.replaceChildren());

	it("shows and asks nothing without a right, as on an older plugin or the saved copy", async () => {
		for (const older of [null, { messages: [], canSend: true }, { canSend: false }]) {
			const page = board(older);
			await page.open();
			expect(page.view.node.hidden).toBe(true);
			expect(page.view.changeButton(NOTICE)).toBeNull();
			expect(page.asked).toEqual([]);
		}
		// The rights go again: with the network, or with being an elder.
		const page = board(ELDER, elder);
		await page.open();
		expect(page.view.node.hidden).toBe(false);
		expect(page.labels(document.body)).toEqual(["Write a notice", "Take back", "Revise and resend", "Revise and resend", "Change"]);
		page.view.take(null);
		expect(page.view.node.hidden).toBe(true);
		expect(page.view.node.textContent).toBe("");
		expect([...document.body.querySelectorAll("button")].every((button) => button.hidden)).toBe(true);
		expect(await page.view.load()).toBe(false);
	});

	it("leaves the board as it is when the list is not there, and offers to try again when it did not load", async () => {
		for (const gone of [refused(404, "rest_no_route", "No route was found."), refused(403, "forbidden", "Only elders can send a notice for approval.")]) {
			const page = board(ELDER, gone);
			await page.open();
			expect(page.view.node.hidden).toBe(true);
			expect(page.said).toEqual([]);
		}
		const page = board(APPROVER, LOST());
		await page.open();
		expect(page.view.node.querySelector('[role="alert"]').textContent).toBe("The notices waiting for approval could not be loaded. Check your connection and try again.");
		page.list = approver;
		await page.press("Try again");
		expect(page.view.node.querySelector('[role="alert"]')).toBeNull();
		expect(page.view.node.querySelectorAll("article")).toHaveLength(2);
		// An ended connection is for the shell.
		page.list = refused(401, "unauthorized", "Pair this device again.");
		expect(await page.view.load()).toBe(false);
		expect(page.ended).toBe(true);
		expect(page.view.node.textContent).toBe("");
	});

	it("shows an elder what they sent, and what was answered", async () => {
		const page = board(ELDER, elder);
		await page.open();
		const section = page.view.node.querySelector("section");
		expect(document.getElementById(section.getAttribute("aria-labelledby")).textContent).toBe("Waiting for approval");
		const card = section.querySelector("article");
		expect(card.querySelector("h3").textContent).toBe("Hall cleaning");
		expect(card.querySelector(".clm-message-body").textContent).toBe(sendNew.body);
		expect([...card.querySelectorAll(".clm-board-badge")].map((badge) => badge.textContent)).toEqual(["New notice", "Schedules"]);
		expect(card.textContent).toContain("For: Group 3 · 14 days from the day it is approved");
		// It is their own: no name, and nobody else's buttons.
		expect(card.textContent).not.toContain("Eli Elder");
		expect(page.labels(card)).toEqual(["Take back"]);
		const back = card.querySelector("button");
		expect(back.getAttribute("aria-label")).toMatch(/^Take back.*Hall cleaning/);

		const answers = page.view.node.querySelector("details");
		// Two of theirs were not approved, and the alert leads here.
		expect(answers.open).toBe(true);
		expect(answers.querySelector("summary").textContent).toBe("Answered in the last 30 days");
		const [lifts, change, approved] = [...answers.querySelectorAll("li")];
		expect([...lifts.querySelectorAll("p")].map((line) => line.textContent)).toEqual([
			"Convention lifts", "Notice", expect.stringMatching(/^Not approved by Sam Secretary, .*Jan.*2030/),
			"Reason: Please say which days it is for, and who to call about the lifts.", "Who needs a lift to the convention?",
		]);
		expect(lifts.querySelector("details").open).toBe(false);
		expect(lifts.querySelector("summary").textContent).toBe("What was sent");
		expect(change.textContent).toContain("Reason: The notice was changed after this was written");
		// It is on the board, so its text is not here a second time.
		expect([...approved.querySelectorAll("p")].map((line) => line.textContent)).toEqual(["Coffee after the meeting", "Notice", expect.stringMatching(/^Approved by Sam Secretary/)]);
		expect(approved.querySelector("details, button")).toBeNull();
	});

	it("shows an approver everybody's, and what a change is about", async () => {
		const page = board(APPROVER, approver);
		await page.open();
		expect(page.labels()).toEqual(["Approve", "Not approved", "Approve", "Not approved"]);
		expect(page.view.changeButton(NOTICE)).toBeNull();
		const [fresh, change] = page.view.node.querySelectorAll("article");
		expect(fresh.textContent).toContain("From Eli Elder");
		expect(fresh.textContent).toContain(sendNew.body);
		const [now, after] = change.querySelectorAll(".clm-proposal-version");
		expect([now, after].map((version) => version.querySelector("h4").textContent)).toEqual(["Now", "After the change"]);
		// What stays the same is read once, in the notice as it would be.
		expect(rowsOf(now)).toEqual([["Text", "Please read the letter.\nIt is about the convention."]]);
		expect(rowsOf(after)).toEqual([
			["Title", "Letter from the branch"], ["Text (changed)", sendChange.body], ["Category", "Letters"], ["Who sees it", "Elders"],
			["Shown", expect.stringMatching(/^Until .*Jan.*2030/)],
		]);
		expect(after.querySelectorAll(".is-changed")).toHaveLength(1);
		const [lifts] = page.view.node.querySelectorAll("details li");
		expect(lifts.textContent).toContain("Notice from Eli Elder");
		expect(lifts.textContent).toContain("Reason: Please say which days it is for");
	});

	it("shows all of the notice when the change would make nothing different any more", async () => {
		const change = approver.waiting[1];
		const page = board(APPROVER, { ...approver, waiting: [{ ...change, outdated: true, current: { ...change.current, body: change.body } }] });
		await page.open();
		const [now, after] = page.view.node.querySelectorAll(".clm-proposal-version");
		expect(rowsOf(now)).toHaveLength(5);
		expect(rowsOf(after)).toEqual(rowsOf(now));
	});

	it("offers only the answer that can still be given to a change that is out of date", async () => {
		const outdated = { ...approver.waiting[1], outdated: true, current: null };
		const page = board(APPROVER, { ...approver, waiting: [outdated] });
		await page.open();
		expect(page.labels()).toEqual(["Not approved"]);
		expect(page.view.node.textContent).toContain("The notice was changed or taken down after this was written, so it can’t be approved any more.");
		expect(page.view.node.querySelector(".clm-message-body").textContent).toBe(sendChange.body);

		const own = board(ELDER, waitingOf({ ...outdated, mine: true }));
		await own.open();
		expect(own.labels()).toEqual(["Write a notice", "Take back"]);
		expect(own.view.node.textContent).toContain("so it can’t be approved any more.");
		expect(own.view.node.textContent).not.toContain("The notice stays as it is until your change is approved.");
	});

	it("asks once before either answer, and says it", async () => {
		const page = board(APPROVER, approver);
		await page.open();
		const [fresh, change] = page.view.node.querySelectorAll("article");
		await page.press("Approve", fresh);
		await page.press("Not approved", change);
		expect(page.asked.map(([route]) => route)).toEqual([LIST]);
		expect(page.confirms.map(({ title, confirmLabel }) => [title, confirmLabel])).toEqual([["Approve this notice?", "Approve"]]);
		expect(page.confirms[0].body).toBe("“Hall cleaning”, from Eli Elder. For: Group 3.\n\nIt goes on the notice board now, and the phones of those who see it are told there is a new notice. You can’t change your answer afterwards.");
		const question = page.dialog.node;
		expect(question.querySelector("h2").textContent).toBe("Answer “Not approved”?");
		expect([...question.querySelectorAll("p")].map((line) => line.textContent)).toEqual([
			"“Letter from the branch”, from Eli Elder.",
			"The notice stays as it is, and Eli Elder can see that the change was not approved. You can’t change your answer afterwards.",
			"Eli Elder reads it with your answer, and can correct the text and send it again.",
		]);

		page.next = { ...approver, waiting: [approver.waiting[1]] };
		page.confirms[0].proceed();
		await page.settle();
		expect(page.asked.at(-1)).toEqual([`POST messages/proposals/${sendNew.id}/approve`, null]);
		// The board is read again, for the new notice on it.
		expect(page.boardReads).toBe(1);
		expect(page.said).toEqual([["Approved: Hall cleaning.", "success", true]]);
		expect(page.changes).toEqual([1]);
		expect(page.labels()).toEqual(["Approve", "Not approved"]);

		page.next = { ...approver, waiting: [] };
		await page.press("Not approved", question);
		expect(page.dialog).toBeNull();
		expect(page.asked.at(-1)).toEqual([`POST messages/proposals/${sendChange.id}/decline`, null]);
		expect(page.boardReads).toBe(1);
		expect(page.said.at(-1)).toEqual(["Not approved: Letter from the branch.", "success", true]);
		expect(page.view.node.querySelector("section")).toBeNull();
	});

	it("reads everything again when someone else was first, and keeps WordPress' words", async () => {
		const page = board(APPROVER, approver);
		await page.open();
		await page.press("Approve", page.view.node.querySelector("article"));
		page.next = refused(409, "proposal_not_open", "This one is no longer waiting for approval.");
		page.list = { ...approver, waiting: [approver.waiting[1]] };
		page.confirms[0].proceed();
		await page.settle();
		expect(page.boardReads).toBe(1);
		expect(page.asked.at(-1)[0]).toBe(LIST);
		expect(page.said).toEqual([["This one is no longer waiting for approval.", "error", true]]);
		expect(page.view.node.querySelectorAll("article")).toHaveLength(1);
		expect(page.changes).toEqual([]);
		expect([...page.view.node.querySelectorAll("button")].some((button) => button.disabled)).toBe(false);

		// Without an answer it can be there: the numbers of the page are read again, and the same button works.
		await page.press("Approve");
		page.next = LOST();
		page.confirms[1].proceed();
		await page.settle();
		expect(page.changes).toEqual([null]);
		expect(page.said.at(-1)).toEqual(["The connection was lost.", "error", true]);
		expect(page.labels()).toEqual(["Approve", "Not approved"]);
	});

	it("sends a new notice as WordPress takes it", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		const form = page.dialog.node;
		expect(form.querySelector("h2").textContent).toBe("Write a notice");
		expect(form.textContent).toContain("The coordinator or secretary reads it first. Until then only you and they can see it.");
		expect(form.textContent).not.toContain("until your change is approved");
		// The pin is for who approves.
		expect(form.querySelectorAll('input[type="checkbox"]')).toHaveLength(0);
		expect([...page.field("Show it").options].map((option) => option.textContent)).toEqual([
			...[7, 14, 30, 60, 90, 180, 365].map((days) => `${days} days from the day it is approved`), "Until it is turned off",
		]);
		expect(page.field("Show it").value).toBe("30");
		expect(page.field("Group").closest("label").hidden).toBe(true);

		await page.press("Send for approval", form);
		expect(page.dialog.error).toBe("Write a title first.");
		expect(page.sent()).toEqual([]);

		page.write("Title", ` ${sendNew.title} `);
		page.write("Text", sendNew.body);
		page.write("Category", "schedules");
		page.write("Who sees it", "group");
		expect(page.field("Group").closest("label").hidden).toBe(false);
		page.write("Show it", "14");
		page.next = elder;
		await page.press("Send for approval", form);
		const [body] = page.sent();
		expect(body).toEqual({ ...sendNew, id: expect.stringMatching(/^[0-9a-f-]{36}$/) });
		expect(Object.keys(body).sort()).toEqual(Object.keys(sendNew).sort());
		expect(page.dialog).toBeNull();
		expect(page.said).toEqual([["Sent for approval.", "success", false]]);
		expect(page.changes).toEqual([1]);
		expect(page.view.node.querySelector("article h3").textContent).toBe("Hall cleaning");

		// Sent is sent: the next one starts empty.
		await page.press("Write a notice");
		expect(page.field("Title").value).toBe("");
		expect(page.labels(page.dialog.node)).toEqual(["Send for approval"]);
	});

	it("sends a change with the revision the notice was opened with", async () => {
		const page = board(ELDER);
		await page.open();
		page.asked.length = 0;
		await page.press("Change");
		// The list before the board: the text is never older than its revision.
		expect(page.asked.map(([route]) => route)).toEqual([LIST]);
		expect(page.boardReads).toBe(1);
		expect(page.dialog.node.querySelector("h2").textContent).toBe("Change this notice");
		expect(page.dialog.node.textContent).toContain("The notice stays as it is until your change is approved.");
		// The button drawn with the board, not the one that was pressed.
		expect(page.dialog.opener.isConnected).toBe(true);
		expect(page.dialog.opener.textContent).toBe("Change");
		expect([page.field("Title").value, page.field("Text").value, page.field("Category").value, page.field("Who sees it").value]).toEqual([
			NOTICE.title, NOTICE.body, "letters", "elders",
		]);
		expect(page.field("Show it").selectedOptions[0].textContent).toBe("Keep the end date");
		page.write("Text", sendChange.body);
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()).toEqual([{ ...sendChange, id: expect.any(String) }]);
	});

	/** The notice of the fixture that is only a title and a file, as both shells have it once it is read. */
	const LETTERS = Object.freeze({ ...NOTICE, id: documentOnly.send.noticeId, title: "Announcements for January", body: "", audienceType: "all", audienceLabel: "All publishers" });
	const ONLY_FILE = "Only the file, no text";
	const openLetters = async (rights, revision, notice = LETTERS) => {
		const page = board(rights, { ...elder, waiting: [], answered: [], notices: [{ id: notice.id, revision }] });
		page.notices = [notice];
		await page.open();
		await page.press("Change");
		return page;
	};

	it("needs no text in a change to a notice that has a file", async () => {
		const page = await openLetters({ ...ELDER, textOptional: true }, documentOnly.send.revision);
		expect(page.dialog.node.textContent).not.toContain("See the attached file.");
		expect([page.field("Title").value, page.field("Text (optional)").value]).toEqual([LETTERS.title, ""]);
		page.write("Title", documentOnly.send.title);
		page.next = waitingOf({ ...documentOnly.waiting, id: "waits" });
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog).toBeNull();
		expect(page.sent()).toEqual([{ ...documentOnly.send, id: expect.any(String) }]);
		expect(page.view.node.querySelector("article .clm-message-body").textContent).toBe(ONLY_FILE);

		// The text of a notice with a file can be taken away.
		const written = await openLetters({ ...ELDER, textOptional: true }, documentOnly.send.revision, { ...LETTERS, body: "Read it by Sunday." });
		expect(written.field("Text (optional)").value).toBe("Read it by Sunday.");
		written.write("Text", " ");
		await written.press("Send for approval", written.dialog.node);
		expect(written.sent()[0].body).toBe("");
	});

	it("still needs a text without a file, and on an older plugin", async () => {
		const plain = documentOnly.send.revision.split("-")[0];
		for (const [rights, revision] of [[{ ...ELDER, textOptional: true }, plain], [ELDER, documentOnly.send.revision]]) {
			const page = await openLetters(rights, revision);
			expect(page.field("Text").value).toBe("");
			expect(page.dialog.node.textContent).toContain("Text (up to 4,000 characters)");
			await page.press("Send for approval", page.dialog.node);
			expect(page.dialog.error).toBe("Write the text first.");
			expect(page.sent()).toEqual([]);
		}
		const page = await openLetters({ ...ELDER, textOptional: true }, documentOnly.send.revision);
		await page.press("Write a notice");
		page.write("Title", "Hall cleaning");
		expect(page.field("Text (up to 4,000 characters)").value).toBe("");
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe("Write the text, or add a document or picture.");
		expect(page.sent()).toEqual([]);
	});

	it("keeps the words of WordPress when the notice has lost its file meanwhile", async () => {
		const page = await openLetters({ ...ELDER, textOptional: true }, documentOnly.send.revision);
		page.write("Title", "Another title");
		const words = "This notice has no text, so it needs a file. Add the new file first, or write a text.";
		page.next = refused(409, "file_required", words);
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe(words);
		expect(page.field("Title").value).toBe("Another title");
	});

	it("says to who approves, and to who reads what was sent, that there is only the document", async () => {
		const wrote = { ...documentOnly.waiting, current: { ...documentOnly.waiting.current, body: "Read it by Sunday.", noText: undefined } };
		const page = board(APPROVER, { ...approver, waiting: [{ ...wrote, mine: false }, { ...documentOnly.waiting, id: "title-only", mine: false }], answered: [] });
		await page.open();
		const [taken, title] = [...page.view.node.querySelectorAll("article")].map((card) => [...card.querySelectorAll(".clm-proposal-version")].map(rowsOf));
		expect(taken[0]).toContainEqual(["Text", "Read it by Sunday."]);
		expect(taken[1]).toContainEqual(["Text (changed)", ONLY_FILE]);
		expect(title[0]).toEqual([["Title", "Announcements for January"]]);
		expect(title[1]).toContainEqual(["Text", ONLY_FILE]);

		const declined = { ...documentOnly.waiting, status: "declined", resolvedAt: "2030-01-11 09:00:00", resolvedByName: "Sam Secretary", decisionNote: null, resent: false };
		const own = board({ ...ELDER, textOptional: true }, { ...elder, waiting: [], answered: [declined], notices: [{ id: declined.noticeId, revision: documentOnly.send.revision }] });
		await own.open();
		expect(own.view.node.querySelector("li details .clm-message-body").textContent).toBe(ONLY_FILE);
		await own.press("Revise and resend");
		expect([own.field("Title").value, own.field("Text (optional)").value]).toEqual([declined.title, ""]);
		await own.press("Send for approval", own.dialog.node);
		expect(own.sent()).toEqual([{ ...documentOnly.send, id: expect.any(String), revises: declined.id }]);
	});

	/* The files of a new notice (since plugin 0.1.330). */

	const [INVITATION] = withFile.send.attachments;
	const SENT_FILE = withFile.waiting.attachments[0];
	const chosen = (name = INVITATION.fileName, content = atob(INVITATION.contentBase64)) => new File([content], name, { type: INVITATION.mimeType });
	const declinedWithFile = { ...withFile.waiting, status: "declined", resolvedAt: "2030-01-11 09:00:00", resolvedByName: "Sam Secretary", decisionNote: "Add the address.", resent: false };
	const openNew = async (list) => {
		const page = board(ELDER, list);
		await page.open();
		await page.press("Write a notice");
		return page;
	};
	/** The list of a plugin before 0.1.330, which says nothing of files. */
	const beforeFiles = ({ waiting, answered, ...list }) => {
		const without = ({ attachments, ...item }) => (void attachments, item);
		for (const key of ["attachmentsEnabled", "attachmentsSetupMessage", "attachmentMaxBytes", "attachmentMaxTotalBytes", "maxAttachments", "acceptedAttachmentTypes"]) delete list[key];
		return { ...list, waiting: waiting.map(without), answered: answered.map(without) };
	};

	it("sends a new notice that is only a title and a document", async () => {
		const page = await openNew();
		const labels = () => [...page.dialog.node.querySelectorAll("label > span")].map((label) => label.textContent).slice(0, 3);
		expect(labels()).toEqual(["Title (up to 120 characters)", "Document or picture", "Text (up to 4,000 characters)"]);
		const picker = page.field("Document or picture");
		expect(picker.accept.split(",")).toEqual(elder.acceptedAttachmentTypes);
		expect(document.getElementById(picker.getAttribute("aria-describedby")).textContent).toBe("A PDF or a picture. With a file, the text is optional. Up to 3 files, 11.0 MB together.");
		page.write("Title", withFile.send.title);
		await page.choose(chosen());
		expect(labels()[2]).toBe("Text (optional)");
		expect(page.files()).toEqual([["Invitation.pdf (14 B)", "Remove"]]);

		page.next = waitingOf(withFile.waiting);
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()).toEqual([{ ...withFile.send, expiryDays: 30, id: expect.any(String) }]);
		expect(page.dialog).toBeNull();
		const card = page.view.node.querySelector("article");
		expect(card.querySelector(".clm-message-body").textContent).toBe(ONLY_FILE);
		expect(page.files(card)).toEqual([["PDF document (14 B)", "Open"]]);
		await page.press("Open", card);
		expect(page.opened[0]).toMatchObject({ route: `messages/proposals/${withFile.waiting.id}/attachments/${SENT_FILE.id}`, file: SENT_FILE, say: undefined });
		// Sent is sent: the next one starts without a file.
		await page.press("Write a notice");
		expect(page.files()).toEqual([]);
	});

	it("takes the files that the Coordinator could add, and says what is wrong with another", async () => {
		const page = await openNew({ ...elder, waiting: [], answered: [], attachmentMaxBytes: 20, attachmentMaxTotalBytes: 40, maxAttachments: 3 });
		await page.choose(chosen("Long.pdf", "x".repeat(21)));
		expect(page.dialog.error).toBe("Long.pdf is larger than 20 B.");
		await page.choose(new File(["x"], "IMG_2042.heic", { type: "image/heic" }));
		expect(page.dialog.error).toBe("IMG_2042.heic can\u2019t be added. A file can be a PDF, JPEG, PNG or WebP.");
		expect(page.files()).toEqual([]);
		await page.choose(chosen("One.pdf", "x".repeat(20)), chosen("Two.pdf", "x".repeat(15)), chosen("Three.pdf", "x".repeat(6)));
		expect(page.dialog.error).toBe("The files of one notice can be up to 40 B together.");
		await page.choose(chosen("Three.pdf", "x"));
		expect(page.dialog.error).toBe("");
		await page.choose(chosen("Four.pdf", "x"));
		expect(page.dialog.error).toBe("A notice can have up to 3 files.");
		expect(page.files().map(([name]) => name)).toEqual(["One.pdf (20 B)", "Two.pdf (15 B)", "Three.pdf (1 B)"]);
		await page.press("Remove", page.dialog.node);
		expect(page.files()).toHaveLength(2);
	});

	it("does not send a notice while its file is still being read", async () => {
		const page = await openNew();
		page.write("Title", withFile.send.title);
		page.write("Text", "Please come.");
		const reading = page.choose(chosen());
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()).toEqual([]);
		await reading;
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[0]).toMatchObject({ body: "Please come.", attachments: [INVITATION] });
	});

	it("offers no files for a change, nor where WordPress takes none", async () => {
		const page = board({ ...ELDER, textOptional: true });
		await page.open();
		await page.press("Change");
		expect(page.dialog.node.querySelector('input[type="file"], .clm-notice-attachments')).toBeNull();
		await page.press("Send for approval", page.dialog.node);
		expect("attachments" in page.sent()[0]).toBe(false);

		const older = await openNew(beforeFiles(elder));
		expect(older.view.node.querySelector("article").textContent).toContain("Bring gloves.");
		expect(older.dialog.node.querySelector('input[type="file"], .clm-notice-attachments')).toBeNull();
		older.write("Title", sendNew.title);
		await older.press("Send for approval", older.dialog.node);
		expect(older.dialog.error).toBe("Write the text first.");
		older.write("Text", sendNew.body);
		await older.press("Send for approval", older.dialog.node);
		expect(Object.keys(older.sent()[0]).sort()).toEqual(Object.keys(sendNew).sort());

		const setup = "Files can’t be added yet.";
		const off = await openNew({ ...elder, waiting: [], attachmentsEnabled: false, attachmentsSetupMessage: setup });
		expect(off.dialog.node.querySelector('input[type="file"]')).toBeNull();
		expect([...off.dialog.node.querySelectorAll("p")].map((line) => line.textContent)).toContain(setup);
		off.write("Title", sendNew.title);
		await off.press("Send for approval", off.dialog.node);
		expect(off.dialog.error).toBe("Write the text first.");
	});

	it("brings the files of what was taken back into the form, and does not send them a second time", async () => {
		const page = board(ELDER, waitingOf(withFile.waiting));
		await page.open();
		page.next = { ...elder, waiting: [] };
		await page.press("Take back");
		expect([page.field("Title").value, page.field("Text (optional)").value]).toEqual([withFile.waiting.title, ""]);
		expect(page.files()).toEqual([["Invitation.pdf (14 B)", "Open", "Remove"]]);
		await page.press("Open", page.dialog.node);
		const [opened] = page.opened;
		expect(opened.route).toBe(`messages/proposals/${withFile.waiting.id}/attachments/${SENT_FILE.id}`);
		opened.say("The file is ready.", "success");
		expect(page.dialog.error).toBe("The file is ready.");
		expect(opened.isOpen()).toBe(true);

		await page.choose(chosen("Map.pdf"));
		page.write("Text", withFile.sendAgain.body);
		// Closed without sending: all of it is there the next time.
		page.dialog.node.remove();
		page.dialog = null;
		expect(opened.isOpen()).toBe(false);
		await page.press("Write a notice");
		expect(page.files().map(([name]) => name)).toEqual(["Invitation.pdf (14 B)", "Map.pdf (14 B)"]);
		page.next = refused(409, "too_many_proposals", "Too many notices wait for approval.");
		await page.press("Send for approval", page.dialog.node);
		await page.press("Remove", [...page.dialog.node.querySelectorAll(".clm-notice-attachment-row")][1]);
		await page.press("Send for approval", page.dialog.node);
		const [both, one] = page.sent();
		expect(both).toEqual({ ...withFile.sendAgain, id: expect.any(String), attachments: [{ id: SENT_FILE.id }, { ...INVITATION, fileName: "Map.pdf" }] });
		expect(one).toEqual({ ...withFile.sendAgain, id: expect.any(String) });
		expect(one.id).not.toBe(both.id);
		expect(both.id).not.toBe(withFile.waiting.id);
	});

	it("brings the files of what was not approved too, and needs a text once they are removed", async () => {
		const page = board(ELDER, { ...elder, waiting: [], answered: [declinedWithFile] });
		await page.open();
		expect(page.files(page.view.node.querySelector("li details"))).toEqual([["PDF document (14 B)", "Open"]]);
		await page.press("Revise and resend");
		await page.press("Remove", page.dialog.node);
		expect(page.files()).toEqual([]);
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe("Write the text, or add a document or picture.");
		// Only the file is gone from it, and that is remembered as well.
		await page.press("Revise and resend");
		expect(page.dialog.node.textContent).toContain("You wrote this before and have not sent it.");
		expect(page.files()).toEqual([]);
		await page.press("Start again", page.dialog.node);
		expect(page.files()).toHaveLength(1);
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()).toEqual([{ ...withFile.send, attachments: [{ id: SENT_FILE.id }], id: expect.any(String), revises: declinedWithFile.id }]);
	});

	it("takes the earlier files out of the form when WordPress has them no more, and keeps the rest", async () => {
		const words = "A file of this notice is no longer there. Remove it, and add it again.";
		const page = board(ELDER, { ...elder, waiting: [], answered: [declinedWithFile] });
		await page.open();
		await page.press("Revise and resend");
		page.write("Text", "Please come.");
		await page.choose(chosen("Map.pdf"));
		page.next = refused(409, "attachment_gone", words);
		page.list = { ...elder, waiting: [], answered: [{ ...declinedWithFile, attachments: [] }] };
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe(words);
		expect([page.field("Title").value, page.field("Text (optional)").value]).toEqual([declinedWithFile.title, "Please come."]);
		expect(page.files()).toEqual([["Map.pdf (14 B)", "Remove"]]);
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[1]).toMatchObject({ body: "Please come.", attachments: [{ ...INVITATION, fileName: "Map.pdf" }] });

		const only = board(ELDER, { ...elder, waiting: [], answered: [declinedWithFile] });
		await only.open();
		await only.press("Revise and resend");
		only.next = refused(409, "attachment_gone", words);
		await only.press("Send for approval", only.dialog.node);
		expect(only.field("Text (up to 4,000 characters)").value).toBe("");
	});

	it("counts the files too when it says whether a notice is the same one", async () => {
		const page = await openNew();
		page.write("Title", withFile.send.title);
		await page.choose(chosen());
		const send = async (answer) => {
			page.next = answer;
			await page.press("Send for approval", page.dialog.node);
			return page.sent().at(-1).id;
		};
		const full = () => refused(409, "attachment_quota_exceeded", "There is no more room for files that wait for approval.");
		const first = await send(full());
		expect(await send(full())).toBe(first);
		await page.press("Remove", page.dialog.node);
		await page.choose(chosen("Another.pdf"));
		const second = await send(LOST());
		expect(second).not.toBe(first);
		expect(page.dialog.error).toBe("The connection was lost. Your notice is still here. You can send it again: it will be there only once.");
		// It is not known whether that one is there, so what is sent now is still the same notice.
		await page.choose(chosen("Third.pdf", "Another size"));
		expect(await send(LOST())).toBe(second);
	});

	it("knows a notice with a file that arrived although its answer was lost, and not one with another file", async () => {
		const page = await openNew();
		page.write("Title", withFile.send.title);
		await page.choose(chosen());
		page.next = LOST();
		await page.press("Send for approval", page.dialog.node);
		const there = { ...withFile.waiting, id: page.sent()[0].id, expiryDays: 30 };
		page.list = waitingOf({ ...there, attachments: [{ ...SENT_FILE, byteSize: 99 }] });
		await page.view.load();
		await page.press("Write a notice");
		expect(page.files()).toHaveLength(1);
		page.list = waitingOf(there);
		await page.view.load();
		await page.press("Write a notice");
		expect(page.files()).toEqual([]);
		expect(page.field("Title").value).toBe("");
	});

	it("keeps a file that was chosen before anything was typed, until the connection ends", async () => {
		const page = await openNew();
		await page.choose(chosen());
		await page.press("Change");
		await page.press("Write a notice");
		expect(page.files()).toEqual([["Invitation.pdf (14 B)", "Remove"]]);
		page.view.clear();
		await page.open();
		await page.press("Write a notice");
		expect(page.files()).toEqual([]);
	});

	it("shows who approves the files, and says which ones it showed", async () => {
		const waiting = { ...withFile.waiting, mine: false, attachments: [SENT_FILE, { ...SENT_FILE, id: "file-8", fileName: "Map.png", mimeType: "image/png" }] };
		const page = board(APPROVER, { ...approver, waiting: [waiting, approver.waiting[0]] });
		await page.open();
		const [card, plain] = page.view.node.querySelectorAll("article");
		expect(page.files(card)).toEqual([["PDF document (14 B)", "Open"], ["Picture (14 B)", "Open"]]);
		expect(plain.querySelector(".clm-notice-attachments")).toBeNull();
		await page.press("Approve", card);
		expect(page.confirms[0].body).toContain("For: All publishers. Attached: 1 PDF document and 1 picture.");
		// Something else was sent meanwhile, or the file has gone: WordPress says so, and the list is read again.
		page.next = refused(409, "attachments_not_shown", "This notice has a file that was not shown to you.");
		page.list = { ...approver, waiting: [{ ...waiting, attachments: [SENT_FILE] }] };
		page.confirms[0].proceed();
		await page.settle();
		expect(page.asked.at(-1)[0]).toBe(LIST);
		expect(page.said).toEqual([["This notice has a file that was not shown to you.", "error", true]]);
		await page.press("Approve");
		page.next = { ...approver, waiting: [] };
		page.confirms[1].proceed();
		await page.settle();
		expect(page.asked.filter(([route]) => route.endsWith("/approve")).map(([, body]) => body)).toEqual([{ attachmentIds: [SENT_FILE.id, "file-8"] }, withFile.approve]);
	});

	it("leaves a file that is being opened alone when the list is drawn again, until it is gone from it", async () => {
		const page = board(APPROVER, { ...approver, waiting: [withFile.waiting], answered: [{ ...declinedWithFile, id: "declined", mine: false }] });
		await page.open();
		const [waiting, declined] = [...page.view.node.querySelectorAll(".clm-notice-attachment-row button")];
		waiting.click();
		declined.click();
		waiting.focus();
		await page.view.load();
		expect(waiting.isConnected).toBe(true);
		expect(document.activeElement).toBe(waiting);
		expect(page.opened.map(({ isOpen }) => isOpen())).toEqual([true, true]);
		page.list = { ...approver, waiting: [], answered: [{ ...declinedWithFile, id: "declined", mine: false }] };
		await page.view.load();
		expect(page.opened.map(({ isOpen }) => isOpen())).toEqual([false, true]);
		page.view.take(null);
		expect(page.opened.map(({ isOpen }) => isOpen())).toEqual([false, false]);
	});

	it("says beside a notice that the own change to it waits, in place of another change", async () => {
		const page = board(ELDER);
		await page.open();
		const [control, waits] = document.querySelector(".clm-notice-change").children;
		const shown = () => [control.hidden, waits.hidden];
		expect(waits.textContent).toBe("Your change waits for approval.");
		expect(shown()).toEqual([false, true]);
		await page.press("Change");
		page.write("Text", sendChange.body);
		page.next = waitingOf({ ...approver.waiting[1], mine: true });
		await page.press("Send for approval", page.dialog.node);
		const [again, waitsNow] = document.querySelector(".clm-notice-change").children;
		expect([again.hidden, waitsNow.hidden]).toEqual([true, false]);
		expect(document.activeElement).toBe(waitsNow);
		// Somebody else's change is no reason, and an elder is not told of it.
		page.list = waitingOf({ ...approver.waiting[1], mine: false });
		await page.view.load();
		expect([again.hidden, waitsNow.hidden]).toEqual([false, true]);
		page.view.take(null);
		expect([again.hidden, waitsNow.hidden]).toEqual([true, true]);
	});

	it("changes a notice without an end, and one for a group that is closed", async () => {
		const page = board(ELDER);
		page.notices = [{ ...NOTICE, isStanding: true, expiresAt: null, audienceType: "group", audienceGroupId: 9, audienceLabel: "Group 8" }];
		await page.open();
		await page.press("Change");
		expect([...page.field("Show it").options].map((option) => option.value)).not.toContain("keep");
		expect(page.field("Show it").value).toBe("standing");
		expect([...page.field("Group").options].map((option) => option.textContent)).toEqual(["Group 3", "Group 8"]);
		page.write("Title", "Another title");
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[0]).toMatchObject({ audienceType: "group", audienceGroupId: 9, isStanding: true, expiryDays: null });
	});

	it("does not open a change that cannot be sent", async () => {
		const page = board(ELDER);
		await page.open();
		// Sent from another device since the list was read.
		page.list = waitingOf({ ...approver.waiting[1], mine: true });
		await page.press("Change");
		expect(page.dialog).toBeNull();
		expect(page.said).toEqual([[EARLIER_WAITS, "error", true]]);

		page.list = { ...elder, waiting: [], notices: [] };
		await page.press("Change");
		expect(page.dialog).toBeNull();
		expect(page.said.at(-1)).toEqual(["That notice is no longer showing.", "error", true]);

		page.list = LOST();
		await page.press("Change");
		expect(page.dialog).toBeNull();
		expect(page.said.at(-1)).toEqual(["The notice could not be opened. Check your connection and try again.", "error", true]);
		expect([...document.body.querySelectorAll("button")].some((button) => button.disabled)).toBe(false);
	});

	it("sends the same identifier again until WordPress has answered", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		page.write("Title", "Hall cleaning");
		page.write("Text", "Saturday.");
		page.next = LOST();
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe("The connection was lost. Your text is still here. You can send it again: it will be there only once.");
		expect(page.dialog.savings).toBe(0);
		expect(page.changes).toEqual([null]);
		// Other words, but it is not known whether the first are there.
		page.write("Text", "Sunday.");
		page.next = refused(503, "unavailable", "Try again later.");
		await page.press("Send for approval", page.dialog.node);
		// They are: the first ones wait, and these words need another identifier once that is taken back.
		const first = { ...elder.waiting[0], id: page.sent()[0].id, body: "Saturday." };
		page.next = refused(409, "proposal_exists", "This notice was sent before with other words. Take it back first.");
		page.list = waitingOf(first);
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe("This notice was sent before with other words. Take it back first.");
		expect(page.field("Text").value).toBe("Sunday.");
		expect(new Set(page.sent().map(({ id }) => id)).size).toBe(1);
		expect(page.view.node.querySelectorAll("article")).toHaveLength(1);

		page.next = { ...elder, waiting: [] };
		await page.press("Take back", page.view.node);
		// The newer words are in the form, not the ones that were taken back.
		expect(page.field("Text").value).toBe("Sunday.");
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()).toHaveLength(4);
		expect(page.sent()[3].id).not.toBe(page.sent()[0].id);
	});

	it("takes another identifier when the first is used up, and not while that one waits", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		page.write("Title", "Hall cleaning");
		page.write("Text", "Saturday.");
		const send = async (answer, list) => {
			page.next = answer;
			page.list = list;
			await page.press("Send for approval", page.dialog.node);
			return page.sent().at(-1).id;
		};
		const first = await send(LOST(), page.list);
		page.write("Text", "Sunday.");
		const there = waitingOf({ ...elder.waiting[0], id: first });
		const nothing = { ...elder, waiting: [] };
		expect(await send(refused(409, "proposal_exists", "It was sent before with other words."), there)).toBe(first);
		expect(await send(refused(409, "proposal_exists", "It was sent before with other words."), there)).toBe(first);
		// Taken back on another device: nothing waits under it, and it cannot be used again.
		expect(await send(refused(409, "proposal_not_open", "It no longer waits for approval."), nothing)).toBe(first);
		expect(page.dialog.error).toBe("It no longer waits for approval.");
		expect(await send(elder, elder)).not.toBe(first);
		expect(page.dialog).toBeNull();
	});

	it("gives other words another identifier after a refusal, and the same words the same one", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		page.write("Title", "Hall cleaning");
		page.write("Text", "Saturday.");
		for (const body of ["Saturday.", "Saturday.", "Sunday."]) {
			page.write("Text", body);
			page.next = refused(409, "too_many_proposals", "Too many notices wait for approval.");
			await page.press("Send for approval", page.dialog.node);
			expect(page.dialog.error).toBe("Too many notices wait for approval.");
		}
		const ids = page.sent().map(({ id }) => id);
		expect(ids[0]).toBe(ids[1]);
		expect(ids[2]).not.toBe(ids[0]);
	});

	it("knows a notice that arrived although its answer was lost", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		page.write("Title", "Hall cleaning");
		page.write("Text", "Saturday.");
		page.next = LOST();
		await page.press("Send for approval", page.dialog.node);
		page.dialog.node.remove();
		page.dialog = null;
		const { id, ...words } = page.sent()[0];
		// It says something else there: what was written stays.
		page.list = waitingOf({ ...elder.waiting[0], ...words, id, body: "Friday.", audienceLabel: "All publishers" });
		await page.view.load();
		await page.press("Write a notice");
		expect(page.field("Text").value).toBe("Saturday.");
		page.list = waitingOf({ ...elder.waiting[0], ...words, id, audienceLabel: "All publishers" });
		await page.view.load();
		await page.press("Write a notice");
		expect(page.field("Text").value).toBe("");
	});

	it("keeps what was written when its form is closed, until it is sent or started again", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		page.write("Title", "Half a notice");
		await page.press("Change");
		expect(page.field("Title").value).toBe(NOTICE.title);
		await page.press("Write a notice");
		expect(page.field("Title").value).toBe("Half a notice");
		expect(page.dialog.node.textContent).toContain("You wrote this before and have not sent it.");
		await page.press("Start again", page.dialog.node);
		expect(page.field("Title").value).toBe("");
		await page.press("Write a notice");
		expect(page.labels(page.dialog.node)).toEqual(["Send for approval"]);
	});

	it("says when the notice was changed meanwhile, and keeps the words for another try", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Change");
		page.write("Text", "My words.");
		page.next = refused(409, "stale_row", "Someone changed this notice after you opened it, so nothing was saved.");
		page.list = { ...elder, waiting: [], notices: [{ id: "notice-1", revision: "2".repeat(32) }] };
		page.notices = [{ ...NOTICE, body: "Read it by Friday." }];
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe("Someone changed this notice after you opened it, so nothing was saved.");
		expect(page.field("Text").value).toBe("My words.");
		expect(page.sent()[0].revision).toBe("1".repeat(32));

		await page.press("Change");
		expect(page.field("Text").value).toBe("My words.");
		expect(page.dialog.node.textContent).toContain("The notice was changed after you wrote this. Compare the two before you send it.");
		expect(rowsOf(page.dialog.node.querySelector(".clm-proposal-version"))[1]).toEqual(["Text", "Read it by Friday."]);
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[1]).toMatchObject({ revision: "2".repeat(32), body: "My words." });
	});

	it("puts the words of what was taken back in the form again, under another identifier", async () => {
		const page = board(ELDER, elder);
		await page.open();
		page.next = { ...elder, waiting: [] };
		await page.press("Take back");
		expect(page.asked.at(-1)).toEqual([`POST messages/proposals/${sendNew.id}/withdraw`, null]);
		expect(page.changes).toEqual([0]);
		expect(page.dialog.node.textContent).toContain("It does not wait for approval any more. Send it again when it is ready.");
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()).toEqual([{ ...sendNew, id: expect.any(String) }]);
		expect(page.sent()[0].id).not.toBe(sendNew.id);
	});

	it("still has the words when it is not known whether a notice was taken back", async () => {
		const page = board(ELDER, elder);
		await page.open();
		page.next = LOST();
		await page.press("Take back");
		expect(page.dialog).toBeNull();
		expect(page.said).toEqual([["The connection was lost.", "error", true]]);
		expect(page.labels().slice(0, 2)).toEqual(["Write a notice", "Take back"]);
		// It was: no list has its text any more.
		page.list = { ...elder, waiting: [] };
		await page.view.load();
		await page.press("Write a notice");
		expect(page.field("Text").value).toBe(sendNew.body);
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[0].id).not.toBe(sendNew.id);

		// It was not: it waits, and the form is empty.
		const other = board(ELDER, elder);
		await other.open();
		other.next = LOST();
		await other.press("Take back");
		await other.view.load();
		await other.press("Write a notice");
		expect(other.field("Text").value).toBe("");
	});

	it("takes back a change to its notice as it is now, or as a new notice when that is gone", async () => {
		const change = { ...approver.waiting[1], mine: true };
		const page = board(ELDER, waitingOf({ ...change, outdated: true }));
		await page.open();
		page.next = { ...elder, waiting: [] };
		await page.press("Take back");
		expect(page.dialog.node.querySelector("h2").textContent).toBe("Change this notice");
		expect(page.dialog.node.textContent).toContain("Compare the two before you send it.");
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[0]).toEqual({ ...sendChange, id: expect.any(String) });

		const gone = board(ELDER, { ...waitingOf({ ...change, outdated: true, current: null }), notices: [] });
		await gone.open();
		gone.next = { ...elder, waiting: [], notices: [] };
		await gone.press("Take back");
		expect(gone.dialog.node.querySelector("h2").textContent).toBe("Write a notice");
		expect(gone.field("Text").value).toBe(sendChange.body);
		await gone.press("Send for approval", gone.dialog.node);
		expect(Object.keys(gone.sent()[0]).sort()).toEqual(Object.keys(sendNew).sort());
	});

	it("does one thing at a time, and forgets everything when the connection ends", async () => {
		const page = board(ELDER, elder);
		await page.open();
		await page.press("Write a notice");
		page.write("Title", "Half a notice");
		let answer;
		page.next = new Promise((done) => { answer = done; });
		await page.press("Take back", page.view.node);
		expect([...page.view.node.querySelectorAll("button")].every((button) => button.disabled)).toBe(true);
		expect(await page.view.load()).toBe(false);
		page.view.clear();
		expect(page.view.node.hidden).toBe(true);
		answer(elder);
		await page.settle();
		// The answer comes too late to be shown, and the words are gone too.
		expect(page.view.node.textContent).toBe("");
		expect(page.changes).toEqual([]);
		await page.open();
		await page.press("Write a notice");
		expect(page.field("Title").value).toBe("");
	});


	it("sends the reason with Not approved, and keeps it until it is sent", async () => {
		const page = board(APPROVER, approver);
		await page.open();
		const [fresh] = page.view.node.querySelectorAll("article");
		await page.press("Not approved", fresh);
		const long = "é".repeat(301);
		page.write("Reason", long);
		await page.press("Not approved", page.dialog.node);
		expect(page.dialog.error).toBe("The reason can be up to 300 characters.");
		expect(page.asked).toHaveLength(1);

		// Closed by accident: it is still there, for this one only.
		page.write("Reason", " Please add the time. ");
		page.dialog.node.remove();
		page.dialog = null;
		await page.press("Not approved", page.view.node.querySelectorAll("article")[1]);
		expect(page.field("Reason").value).toBe("");
		await page.press("Not approved", page.view.node.querySelector("article"));
		expect(page.field("Reason").value).toBe(" Please add the time. ");

		// Without an answer the question stays open, with everything in it.
		page.next = LOST();
		await page.press("Not approved", page.dialog.node);
		expect(page.dialog.error).toBe("The connection was lost.");
		expect(page.dialog.savings).toBe(0);
		expect(page.field("Reason").value).toBe(" Please add the time. ");
		page.next = { ...approver, waiting: [approver.waiting[1]] };
		await page.press("Not approved", page.dialog.node);
		expect(page.asked.at(-1)).toEqual([`POST messages/proposals/${sendNew.id}/decline`, { note: "Please add the time." }]);
		expect(page.dialog).toBeNull();
		expect(page.said).toEqual([["Not approved: Hall cleaning.", "success", true]]);
	});

	it("closes the question when somebody else was first", async () => {
		const page = board(APPROVER, approver);
		await page.open();
		await page.press("Not approved", page.view.node.querySelector("article"));
		page.next = refused(409, "proposal_not_open", "That notice was already answered or taken back.");
		page.list = { ...approver, waiting: [approver.waiting[1]] };
		await page.press("Not approved", page.dialog.node);
		expect(page.dialog).toBeNull();
		expect(page.said).toEqual([["That notice was already answered or taken back.", "error", true]]);
	});

	it("says what is read without a reason when a change is out of date, and asks for none an older plugin would lose", async () => {
		const outdated = { ...approver.waiting[1], outdated: true };
		const page = board(APPROVER, { ...approver, waiting: [outdated] });
		await page.open();
		await page.press("Not approved");
		expect(page.dialog.node.textContent).toContain("Without a reason, Eli Elder reads that the notice was changed or taken down meanwhile.");

		const older = { ...approver };
		delete older.decisionNoteMaxChars;
		const before = board(APPROVER, older);
		await before.open();
		await before.press("Not approved");
		expect(before.dialog.node.querySelector("textarea")).toBeNull();
		before.next = { ...older, waiting: [] };
		await before.press("Not approved", before.dialog.node);
		expect(before.asked.at(-1)).toEqual([`POST messages/proposals/${sendNew.id}/decline`, null]);
	});

	it("reads an answer of an older plugin, which has no text of it", async () => {
		const [declined] = elder.answered;
		const older = Object.fromEntries(["id", "kind", "title", "authorName", "mine", "status", "createdAt", "resolvedAt", "resolvedByName"].map((key) => [key, declined[key]]));
		const page = board(ELDER, { ...elder, waiting: [], answered: [older] });
		await page.open();
		expect(page.view.node.querySelector("li").textContent).toContain("Not approved by Sam Secretary");
		expect(page.view.node.querySelector("li details")).toBeNull();
		expect(page.labels()).toEqual(["Write a notice"]);
	});

	const answeredOnly = (item, more = {}) => ({ ...elder, waiting: [], answered: [item], ...more });

	it("opens what was not approved in the form, and sends it as another notice", async () => {
		const [lifts] = elder.answered;
		const page = board(ELDER, answeredOnly(lifts));
		await page.open();
		await page.press("Revise and resend");
		expect(page.dialog.node.querySelector("h2").textContent).toBe("Write a notice");
		expect(page.dialog.node.textContent).toContain("Not approved. Reason: Please say which days it is for, and who to call about the lifts.");
		expect(["Title", "Text", "Category", "Who sees it", "Show it"].map((label) => page.field(label).value)).toEqual([lifts.title, lifts.body, "general", "all", "30"]);
		page.write("Text", "Who needs a lift on Friday? Call Eli.");
		page.next = { ...elder, answered: [lifts] };
		await page.press("Send for approval", page.dialog.node);
		const [sent] = page.sent();
		expect(sent).toMatchObject({ title: lifts.title, body: "Who needs a lift on Friday? Call Eli.", expiryDays: 30 });
		expect(sent.id).not.toBe(lifts.id);
		expect(sent.revises).toBe(lifts.id);
		expect(Object.keys(sent).sort()).toEqual([...Object.keys(sendNew), "revises"].sort());
		// Sent is sent: the button begins with the first words again.
		await page.press("Revise and resend");
		expect(page.field("Text").value).toBe(lifts.body);
		expect(page.dialog.node.textContent).not.toContain("have not sent it");
	});

	it("opens what was made of it again, and not under Write a notice", async () => {
		const [lifts] = elder.answered;
		const page = board(ELDER, answeredOnly(lifts));
		await page.open();
		await page.press("Revise and resend");
		page.write("Text", "Half corrected");
		await page.press("Write a notice");
		expect(page.field("Text").value).toBe("");
		await page.press("Revise and resend");
		expect(page.field("Text").value).toBe("Half corrected");
		expect(page.dialog.node.textContent).toContain("You wrote this before and have not sent it.");
		expect(page.dialog.node.textContent).toContain("Reason: Please say which days");
		await page.press("Start again", page.dialog.node);
		expect(page.field("Text").value).toBe(lifts.body);
		// Nothing was changed in it: there is nothing to start again from.
		await page.press("Revise and resend");
		expect(page.labels(page.dialog.node)).toEqual(["Send for approval"]);
		page.view.clear();
		await page.open();
		await page.press("Revise and resend");
		expect(page.field("Text").value).toBe(lifts.body);
	});

	it("shows what the notice says now beside a change that came too late, and sends it on that", async () => {
		const change = elder.answered[1];
		const page = board(ELDER, answeredOnly(change));
		await page.open();
		await page.press("Revise and resend");
		expect(page.dialog.node.querySelector("h2").textContent).toBe("Change this notice");
		expect(page.dialog.node.textContent).toContain("The notice was changed after you wrote this. Compare the two before you send it.");
		expect(rowsOf(page.dialog.node.querySelector(".clm-proposal-version"))[1]).toEqual(["Text", change.current.body]);
		expect(page.field("Text").value).toBe(change.body);
		expect(page.field("Show it").value).toBe("keep");
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[0]).toEqual({ ...sendChange, body: change.body, id: expect.any(String), revises: change.id });
		expect(page.sent()[0].id).not.toBe(change.id);

		// One that could still be made has nothing to compare.
		const plain = board(ELDER, answeredOnly({ ...change, outdated: false }));
		await plain.open();
		await plain.press("Revise and resend");
		expect(plain.dialog.node.querySelector(".clm-proposal-version")).toBeNull();
	});

	it("keeps the words for a new notice when the notice they change goes meanwhile", async () => {
		const change = elder.answered[1];
		const page = board(ELDER, answeredOnly(change));
		await page.open();
		await page.press("Revise and resend");
		page.write("Text", "My later words");
		page.list = answeredOnly({ ...change, current: null }, { notices: [] });
		await page.view.load();
		await page.press("Revise and resend");
		expect(page.dialog.node.querySelector("h2").textContent).toBe("Write a notice");
		expect(page.dialog.node.textContent).toContain("The notice you changed is no longer on the board, so this is a new notice now.");
		expect(page.field("Text").value).toBe("My later words");
		expect(page.field("Show it").value).toBe("30");
		await page.press("Send for approval", page.dialog.node);
		expect("noticeId" in page.sent()[0]).toBe(false);
	});

	const again = (lifts) => ({ ...elder.waiting[0], id: "sent-again", revises: lifts.id });

	it("offers what was sent again no second time, until that is taken back", async () => {
		const [lifts] = elder.answered;
		const page = board(ELDER, { ...answeredOnly({ ...lifts, resent: true }), waiting: [again(lifts)] });
		await page.open();
		expect(page.labels()).toEqual(["Write a notice", "Take back"]);
		expect(page.view.node.querySelector("li").textContent).toContain("Sent again");
		expect(page.view.node.querySelector("details").open).toBe(false);

		page.next = answeredOnly(lifts);
		await page.press("Take back");
		page.write("Text", "Later words");
		expect(page.view.node.querySelector("details").open).toBe(true);
		// The latest words of it are the ones taken back, and they stay its words.
		await page.press("Revise and resend");
		expect(page.field("Text").value).toBe("Later words");
		expect(page.dialog.node.textContent).toContain("Reason: Please say which days");
		page.next = elder;
		await page.press("Send for approval", page.dialog.node);
		expect(page.sent()[0].revises).toBe(lifts.id);

		// Sent from the form that Take back opens, it is the same.
		const other = board(ELDER, { ...answeredOnly({ ...lifts, resent: true }), waiting: [again(lifts)] });
		await other.open();
		other.next = answeredOnly(lifts);
		await other.press("Take back");
		other.next = elder;
		await other.press("Send for approval", other.dialog.node);
		expect(other.sent()[0].revises).toBe(lifts.id);
	});

	it("says it when another device sent it again first, and keeps the words", async () => {
		const [lifts] = elder.answered;
		const page = board(ELDER, answeredOnly(lifts));
		await page.open();
		await page.press("Revise and resend");
		page.write("Text", "My words");
		page.next = refused(409, "proposal_resent", "You have already sent this notice again.");
		page.list = { ...answeredOnly({ ...lifts, resent: true }), waiting: [again(lifts)] };
		await page.press("Send for approval", page.dialog.node);
		expect(page.dialog.error).toBe("You have already sent this notice again.");
		expect(page.field("Text").value).toBe("My words");
		expect(page.labels()).toEqual(["Write a notice", "Take back"]);
	});

	it("sends an older plugin no key it does not know, and leaves the answers folded", async () => {
		const lifts = { ...elder.answered[0] };
		delete lifts.resent;
		const page = board(ELDER, answeredOnly(lifts));
		await page.open();
		expect(page.view.node.querySelector("details").open).toBe(false);
		await page.press("Revise and resend");
		await page.press("Send for approval", page.dialog.node);
		expect("revises" in page.sent()[0]).toBe(false);
	});

	it("leaves the answers as the person folded them, until another one is not approved", async () => {
		const [lifts, change] = elder.answered;
		const page = board(ELDER, answeredOnly(lifts));
		await page.open();
		const answers = () => page.view.node.querySelector("details");
		expect(answers().open).toBe(true);
		// A browser sends this for how it was drawn, too.
		answers().dispatchEvent(new Event("toggle"));
		answers().open = false;
		answers().dispatchEvent(new Event("toggle"));
		await page.view.load();
		expect(answers().open).toBe(false);
		page.list = answeredOnly(lifts, { answered: [change, lifts] });
		await page.view.load();
		expect(answers().open).toBe(true);

		const others = board(APPROVER, { ...approver, answered: [{ ...lifts, mine: false }] });
		await others.open();
		expect(others.view.node.querySelector("details").open).toBe(false);
	});

	it("offers no second change while the first waits, and nothing of what somebody else wrote", async () => {
		const change = elder.answered[1];
		const page = board(ELDER, { ...answeredOnly(change), waiting: [{ ...approver.waiting[1], mine: true }] });
		await page.open();
		expect(page.labels()).toEqual(["Write a notice", "Take back"]);
		expect(page.view.node.querySelector("li").textContent).toContain("Your change waits for approval.");
		const other = board(ELDER, answeredOnly({ ...change, mine: false }));
		await other.open();
		expect(other.labels()).toEqual(["Write a notice"]);
	});

	it("keeps the focus on the same button when the list is drawn again", async () => {
		const page = board(APPROVER, approver);
		await page.open();
		const decline = [...page.view.node.querySelectorAll("button")].at(-1);
		decline.focus();
		await page.view.load();
		expect(decline.isConnected).toBe(false);
		expect(document.activeElement.dataset.clmOverviewControl).toBe(`notice-decline-${sendChange.id}`);
		page.view.node.querySelector("details").open = true;
		page.view.node.querySelector("details").dispatchEvent(new Event("toggle"));
		await page.view.load();
		expect(page.view.node.querySelector("details").open).toBe(true);
	});

	it("attaches valid PDFs from a mixed batch and reports unsupported and 0-byte files together", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		const first = new File(["%PDF-1.4 accounts"], "accounts.pdf", { type: "application/pdf" });
		const unsupported = new File(["notes"], "draft-notes.docx", { type: "application/vnd.openxmlformats-officedocument.wordprocessingml.document" });
		const empty = new File([], "empty.pdf", { type: "application/pdf" });
		const second = new File(["%PDF-1.4 schedule"], "schedule.pdf", { type: "application/pdf" });
		await page.choose(first, unsupported, empty, second);
		expect(page.files()).toEqual([
			["accounts.pdf (17 B)", "Remove"],
			["schedule.pdf (17 B)", "Remove"],
		]);
		expect(page.dialog.error).toContain("draft-notes.docx can\u2019t be added.");
		expect(page.dialog.error).toContain("empty.pdf is empty.");
	});

	it("rejects a standalone 0-byte file without attaching it", async () => {
		const page = board(ELDER);
		await page.open();
		await page.press("Write a notice");
		await page.choose(new File([], "blank.pdf", { type: "application/pdf" }));
		expect(page.files()).toEqual([]);
		expect(page.dialog.error).toBe("blank.pdf is empty.");
	});

	it("shows read-only target notice attachments on change-proposal cards using the notice attachment route", async () => {
		const existingFile = { id: "file-99", fileName: "Midweek-Schedule-Jan.pdf", mimeType: "application/pdf", byteSize: 245760 };
		const newFile = { id: "file-7", fileName: "Invitation.pdf", mimeType: "application/pdf", byteSize: 4096 };
		const waitingList = {
			...approver,
			waiting: [
				{ ...approver.waiting[0], attachments: [newFile] },
				approver.waiting[1],
			],
		};
		const page = board(APPROVER, waitingList);
		page.view.take({ ...APPROVER, messages: [{ ...NOTICE, attachments: [existingFile] }] });
		page.draw();
		await page.view.load();

		const [newCard, changeCard] = [...page.view.node.querySelectorAll("article")];
		expect(changeCard.textContent).toContain("Existing files");
		expect(page.files(changeCard)).toEqual([["PDF document (240 KB)", "Open"]]);
		const existingBox = changeCard.querySelector(".clm-notice-attachments");
		const versionsBox = changeCard.querySelector(".clm-proposal-versions");
		expect(existingBox.compareDocumentPosition(versionsBox) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

		// Opening the change proposal's existing file uses the notice attachment route; new notice uses the proposal route.
		await page.press("Open", changeCard);
		await page.press("Open", newCard);
		expect(page.opened.map((entry) => entry.route)).toEqual([
			`messages/${NOTICE.id}/attachments/${existingFile.id}`,
			`messages/proposals/${approver.waiting[0].id}/attachments/${newFile.id}`,
		]);

		// When the target notice is removed from the board (e.g. outdated), the card degrades cleanly without errors.
		page.view.take({ ...APPROVER, messages: [] });
		const [, updatedChangeCard] = [...page.view.node.querySelectorAll("article")];
		expect(updatedChangeCard.querySelector(".clm-notice-attachments")).toBeNull();
		expect(updatedChangeCard.textContent).not.toContain("Existing files");
	});
});
