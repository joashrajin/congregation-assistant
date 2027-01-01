import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createNoticePreviews, noticeFileLabels, noticeFilesText, noticeFileView, pinnedNoticeFiles } from "../assets/participant-web-core-v1.mjs";

/*
 * What a notice shows of its files, in the participant and the administrator web app: a picture itself
 * and the first page of a PDF, and never their names. Android has the same rules (NoticeFilesShownTest).
 */
const file = (fileName, byteSize = 617 * 1024) => ({
	id: fileName, fileName, byteSize, mimeType: fileName.endsWith(".pdf") ? "application/pdf" : "image/jpeg",
});
const settle = async () => { for (let turn = 0; turn < 20; turn += 1) await new Promise((resolve) => { setTimeout(resolve, 0); }); };

describe("what a file is called for who reads the notice", () => {
	it("is its kind, with a number where there are more of them", () => {
		expect(noticeFileLabels([file("a.pdf")])).toEqual(["PDF document"]);
		expect(noticeFileLabels([file("a.jpg"), file("b.pdf"), file("c.jpg")])).toEqual(["Picture 1", "PDF document", "Picture 2"]);
	});

	it("is counted on a closed notice without a text", () => {
		const text = (...names) => noticeFilesText(names.map((name) => file(name)));
		expect([text(), text("a.jpg"), text("a.pdf"), text("a.jpg", "b.jpg"), text("a.pdf", "b.jpg", "c.pdf")])
			.toEqual(["", "Picture", "PDF document", "2 pictures", "2 PDF documents and 1 picture"]);
	});
});

describe("the files that open notices show", () => {
	const reader = () => {
		const waiting = [];
		const asked = [];
		const previews = createNoticePreviews({
			fetchBytes: (route) => {
				asked.push(route);
				return new Promise((resolve, reject) => { waiting.push({ come: () => resolve(new TextEncoder().encode(route)), fail: () => reject(new Error("Lost.")) }); });
			},
		});
		return { previews, asked, waiting };
	};

	it("are read one after the other and once each, and are opened from here", async () => {
		const { previews, asked, waiting } = reader();
		const first = previews.read("one", file("a.jpg"));
		expect(previews.read("one", file("a.jpg"))).toBe(first);
		const second = previews.read("two", file("b.pdf"));
		await settle();
		expect(asked).toEqual(["one"]);
		waiting[0].come();
		expect([await (await first).text(), (await first).type]).toEqual(["one", "image/jpeg"]);
		await settle();
		expect(asked).toEqual(["one", "two"]);
		waiting[1].come();
		await second;
		for (let turn = 0; turn < 2; turn += 1) {
			const bytes = await previews.bytes("one", file("a.jpg"));
			expect(new TextDecoder().decode(bytes)).toBe("one");
			// Who opens a file wipes its bytes: the ones that are shown are others.
			bytes.fill(0);
		}
		expect(asked).toEqual(["one", "two"]);
	});

	it("are read again after a failure, which leaves the others alone", async () => {
		const { previews, asked, waiting } = reader();
		const first = previews.read("one", file("a.jpg"));
		const second = previews.read("two", file("b.jpg"));
		await settle();
		waiting[0].fail();
		await expect(first).rejects.toThrow("Lost.");
		await settle();
		waiting[1].come();
		expect(await (await second).text()).toBe("two");
		const again = previews.bytes("one", file("a.jpg"));
		await settle();
		expect(asked).toEqual(["one", "two", "one"]);
		waiting[2].come();
		expect(new TextDecoder().decode(await again)).toBe("one");
	});

	it("don't keep a tap waiting for the others, and start anew after the connection ended", async () => {
		const { previews, asked, waiting } = reader();
		const [lost, queued] = ["one", "two"].map((route) => previews.read(route, file("a.jpg")));
		await settle();
		// The first one never comes. The tap asks for its own file at once.
		const tapped = previews.bytes("two", file("a.jpg"));
		await settle();
		expect(asked).toEqual(["one", "two"]);
		waiting[1].come();
		expect(new TextDecoder().decode(await tapped)).toBe("two");

		previews.clear();
		const next = previews.read("three", file("a.jpg"));
		await settle();
		expect(asked).toEqual(["one", "two", "three"]);
		waiting[2].come();
		expect(await (await next).text()).toBe("three");
		waiting[0].come();
		expect(await (await lost).text()).toBe("one");
		await expect(queued).rejects.toThrow("ended");
	});

	it("are the last six, and none once the connection ended", async () => {
		const asked = [];
		const previews = createNoticePreviews({ fetchBytes: async (route) => { asked.push(route); return new Uint8Array([1]); } });
		for (let number = 1; number <= 7; number += 1) await previews.read(`file-${number}`, file("a.jpg"));
		await settle();
		await previews.read("file-2", file("a.jpg"));
		expect(asked).toHaveLength(7);
		await previews.read("file-1", file("a.jpg"));
		expect(asked).toHaveLength(8);
		await settle();
		const queued = previews.read("file-8", file("a.jpg"));
		previews.clear();
		await expect(queued).rejects.toThrow("ended");
		expect(asked).toHaveLength(8);
		await previews.read("file-7", file("a.jpg"));
		expect(asked).toHaveLength(9);
	});
});

describe("a file in an open notice", () => {
	let images;
	let revoked;
	const button = () => Object.assign(document.createElement("button"), { textContent: "Open" });
	const view = (shown, over = {}) => {
		const row = noticeFileView(document, { file: shown, label: noticeFileLabels([shown])[0], button: button(), readPreview: vi.fn(async () => new Blob(["x"], { type: shown.mimeType })), ...over });
		return { row, words: row.querySelector(".clm-notice-attachment-name"), image: () => row.querySelector(".clm-notice-preview img") };
	};
	const apple = (vendor) => vi.stubGlobal("navigator", { vendor });

	beforeEach(() => {
		images = [];
		revoked = [];
		vi.stubGlobal("URL", { createObjectURL: () => `blob:${images.length}`, revokeObjectURL: (url) => revoked.push(url) });
		const create = document.createElement.bind(document);
		vi.spyOn(document, "createElement").mockImplementation((tag) => {
			const node = create(tag);
			if (tag === "img") images.push(node);
			return node;
		});
	});
	afterEach(() => {
		vi.restoreAllMocks();
		vi.unstubAllGlobals();
	});

	it("is the picture itself, with nothing under it and never its name", async () => {
		const { row, words, image } = view(file("Screenshot_2026-12-28.jpg"));
		expect(row.textContent).toBe("Picture (617 KB)Open");
		expect(words.hidden).toBe(false);
		await settle();
		expect(image()).toBeNull();
		images[0].onload();
		await settle();
		expect([image().alt, words.hidden, row.firstElementChild.contains(image())]).toEqual(["Picture", true, true]);
		// The button comes right after the hidden words: that is how it lies over the picture.
		expect(words.nextElementSibling.textContent).toBe("Open");
		expect(revoked).toEqual(["blob:0"]);
	});

	it("has its room on the page before it is there, where its size is known", async () => {
		const room = (row) => row.querySelector(".clm-notice-preview--waiting");
		const sized = { ...file("a.jpg"), width: 1240, height: 1560 };
		const { row, words, image } = view(sized);
		const box = room(row).firstElementChild;
		expect(["width", "height"].map((side) => box.style.getPropertyValue(`--clm-preview-${side}`))).toEqual(["1240", "1560"]);
		expect(words.hidden).toBe(false);
		await settle();
		images[0].onload();
		await settle();
		expect([room(row), image() !== null]).toEqual([null, true]);

		// One that does not come leaves no hole.
		const lost = view(sized, { readPreview: async () => { throw new Error("Lost."); } });
		expect(room(lost.row)).not.toBeNull();
		await settle();
		expect(room(lost.row)).toBeNull();

		// Nobody knows it of a picture from before, and nothing comes for one that is not read.
		expect(room(view(file("a.jpg")).row)).toBeNull();
		expect(room(view(sized, { button: null }).row)).toBeNull();
		expect(room(view({ ...sized, byteSize: 3 * 1024 * 1024 }).row)).toBeNull();
		apple("Apple Computer, Inc.");
		expect(room(view(file("Letter.pdf")).row)).not.toBeNull();
	});

	it("is saved on the device only when it is the pinned notice's, small enough, drawn here and not for the elders alone", () => {
		apple("Google Inc.");
		const notice = (id, over = {}) => ({ id, isPinned: true, audienceType: "all", attachments: [file(`${id}.jpg`)], ...over });
		const routes = (...notices) => pinnedNoticeFiles(notices).map(({ route }) => route);
		expect(routes(notice("a", { isPinned: false }), notice("b"), notice("c"))).toEqual(["messages/b/attachments/b.jpg"]);
		expect(routes(notice("a", { audienceType: "elders" }))).toEqual([]);
		expect(routes(notice("a", { attachments: [] }))).toEqual([]);
		expect(routes(notice("a", { attachments: [file("large.jpg", 2 * 1024 * 1024 + 1), file("b.pdf"), file("c.png")] }))).toEqual(["messages/a/attachments/c.png"]);
		apple("Apple Computer, Inc.");
		expect(routes(notice("a", { attachments: [file("b.pdf")] }))).toEqual(["messages/a/attachments/b.pdf"]);
	});

	it("is the first page of a PDF where the browser draws one, and what it is stays under it", async () => {
		apple("Apple Computer, Inc.");
		const { words, image } = view(file("Letter.pdf"));
		await settle();
		images[0].onload();
		await settle();
		expect(image().alt).toBe("PDF document");
		expect([words.hidden, words.textContent]).toEqual([false, "PDF document (617 KB)"]);

		// Safari draws an empty page for one that asks for a password.
		const locked = view(file("Locked.pdf"), { readPreview: async () => new Blob(["%PDF-1.7 trailer <</Encrypt 5 0 R>>"]) });
		await settle();
		expect(images).toHaveLength(1);
		expect(locked.words.hidden).toBe(false);

		apple("Google Inc.");
		const readPreview = vi.fn();
		view(file("Letter.pdf"), { readPreview });
		await settle();
		expect(readPreview).not.toHaveBeenCalled();
	});

	it("stays what it is when it can't be shown", async () => {
		const broken = view(file("a.jpg"));
		const lost = view(file("b.jpg"), { readPreview: async () => { throw new Error("Lost."); } });
		await settle();
		images[0].onerror();
		await settle();
		for (const { image, words } of [broken, lost]) expect([image(), words.hidden]).toEqual([null, false]);
		expect(revoked).toEqual(["blob:0"]);

		// A large one is not read before somebody opens it, nor any while the files can't be opened.
		for (const over of [{ file: file("c.jpg", 2 * 1024 * 1024 + 1) }, { button: null }, { readPreview: null }]) {
			const readPreview = vi.fn();
			view(file("c.jpg"), { readPreview, ...over });
			await settle();
			expect(readPreview).not.toHaveBeenCalled();
		}
		const last = view(file("d.jpg", 2 * 1024 * 1024));
		await settle();
		images.at(-1).onload();
		await settle();
		expect(last.image()).not.toBeNull();
	});

	it("is read once it is nearly on the screen", async () => {
		const seen = [];
		vi.stubGlobal("IntersectionObserver", class {
			constructor(tell) { this.tell = tell; this.disconnect = vi.fn(); seen.push(this); }
			observe(node) { this.node = node; }
		});
		const readPreview = vi.fn(async () => new Blob(["x"]));
		const { row } = view(file("a.jpg"), { readPreview });
		expect(seen[0].node).toBe(row);
		seen[0].tell([{ isIntersecting: false }]);
		expect(readPreview).not.toHaveBeenCalled();
		seen[0].tell([{ isIntersecting: true }]);
		expect(readPreview).toHaveBeenCalledTimes(1);
		expect(seen[0].disconnect).toHaveBeenCalledTimes(1);
	});
});
