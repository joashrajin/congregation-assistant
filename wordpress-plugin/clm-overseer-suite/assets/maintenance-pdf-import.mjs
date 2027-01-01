/**
 * Reads task cards from PDF files a congregation chooses itself, in the browser, with the Mozilla
 * PDF.js in assets/pdfjs/. It recognises a layout, not a particular card: a large title, a
 * description, a list of tasks under headings, and a code such as "EX-01". The manager checks and
 * changes the result before it is saved.
 *
 * cleanTitleFromFilename, normalizeCardCode and parseTaskCardTextItems need no browser.
 */

const MAX_SOURCE_PDF_BYTES = 4 * 1024 * 1024;
/** A task card is a few pages. What is larger was chosen by mistake, and could stop the browser. */
const MAX_READ_PDF_BYTES = 25 * 1024 * 1024;
const MAX_PDF_PAGES = 20;

/** A reason the page can show as it is. */
function unreadable(reason) {
	return Object.assign(new Error(reason), { name: "TaskCardPdfError" });
}

/**
 * A card title from the name of its file, for a PDF whose title is a drawing and not text.
 *
 * @param {string} fileName
 * @returns {string}
 */
export function cleanTitleFromFilename(fileName) {
	const base = String(fileName || "")
		.split(/[\\/]/)
		.pop()
		.replace(/\.pdf$/i, "")
		.replace(/^\d+[\s._-]+/, "")
		.replace(/[_-]+/g, " ")
		.replace(/\s+/g, " ")
		.trim();
	return base ? sentenceCase(base) : "Task card";
}

/** "GARDEN TAP CHECK" as "Garden tap check". */
function sentenceCase(raw) {
	const text = String(raw || "").trim().toLowerCase();
	return text.charAt(0).toUpperCase() + text.slice(1);
}

/** The dashes a PDF can have where a code has "-". */
const plainDashes = (text) => String(text || "").replace(/[\u2010-\u2015\u2212\ufe58\ufe63\uff0d]/g, "-");

/**
 * A card's code, letters and then a number ("EX-01", "EX-GA-1"), also when the PDF has a space
 * between its letters ("E X - 0 1"). Empty when there is none.
 *
 * @param {string} raw
 * @returns {string}
 */
export function normalizeCardCode(raw) {
	const letters = "(?:[A-Z]{1,6}|[A-Z](?: [A-Z]){1,5})";
	const match = plainDashes(raw).toUpperCase().match(
		new RegExp(`(?<![A-Z0-9-])${letters}(?: ?- ?${letters}){0,2} ?- ?\\d(?: ?\\d){0,2}(?![A-Z0-9-])`)
	);
	const code = match ? match[0].replace(/ /g, "") : "";
	return /^(?:PAGE|P|REV|V|VER)-/.test(code) ? "" : code;
}

/**
 * Group raw PDF.js text items into horizontal visual lines per page.
 *
 * @param {Array<{str:string,x:number,y:number,width?:number,height?:number,page?:number}>} items
 * @returns {Array<{page:number,y:number,minX:number,maxHeight:number,text:string}>}
 */
function groupTextLines(items) {
	const pages = new Map();
	for (const raw of Array.isArray(items) ? items : []) {
		const str = String(raw?.str ?? "").replace(/\u00a0/g, " ");
		if (!str.trim()) continue;
		const page = Number.isFinite(raw.page) ? Number(raw.page) : 1;
		const x = Number.isFinite(raw.x) ? Number(raw.x) : 0;
		const y = Number.isFinite(raw.y) ? Number(raw.y) : 0;
		const width = Number.isFinite(raw.width) ? Number(raw.width) : 0;
		const height = Number.isFinite(raw.height) ? Number(raw.height) : 0;
		if (!pages.has(page)) pages.set(page, []);
		pages.get(page).push({ str, x, y, width, height });
	}

	const lines = [];
	const sortedPages = Array.from(pages.keys()).sort((a, b) => a - b);
	for (const page of sortedPages) {
		const pageItems = pages.get(page).sort((a, b) => (b.y - a.y) || (a.x - b.x));
		const buckets = [];
		for (const item of pageItems) {
			const bucket = buckets.find((candidate) => Math.abs(candidate.y - item.y) <= 2.6);
			if (bucket) {
				bucket.items.push(item);
				bucket.maxHeight = Math.max(bucket.maxHeight, item.height);
				bucket.minX = Math.min(bucket.minX, item.x);
			} else {
				buckets.push({ page, y: item.y, minX: item.x, maxHeight: item.height, items: [item] });
			}
		}
		buckets.sort((a, b) => b.y - a.y);
		for (const bucket of buckets) {
			bucket.items.sort((a, b) => a.x - b.x);
			let text = "";
			let prev = null;
			for (const part of bucket.items) {
				const piece = part.str;
				if (prev) {
					const sameWord = prev.width > 0
						? (part.x - (prev.x + prev.width)) < 1.2
						: Math.abs(part.x - prev.x) < 1.5;
					if (!sameWord && !text.endsWith(" ") && !piece.startsWith(" ")) {
						text += " ";
					}
				}
				text += piece;
				prev = part;
			}
			const clean = text
				.replace(/\s+/g, " ")
				.replace(/\(\s+/g, "(")
				.replace(/\s+\)/g, ")")
				.trim();
			if (clean) {
				lines.push({
					page: bucket.page,
					y: bucket.y,
					minX: bucket.minX,
					maxHeight: bucket.maxHeight,
					text: clean,
				});
			}
		}
	}
	return lines;
}

/**
 * Normalize optional checkbox row y-coordinates into a page -> sorted y[] map.
 *
 * @param {Array<{page?:number,y:number}>|Map<number,number[]>|number[]|null|undefined} checkboxRows
 * @returns {Map<number,number[]>}
 */
function normalizeCheckboxRows(checkboxRows) {
	const map = new Map();
	if (checkboxRows instanceof Map) {
		for (const [page, ys] of checkboxRows.entries()) {
			const cleanYs = (Array.isArray(ys) ? ys : [])
				.filter((y) => Number.isFinite(y))
				.map((y) => Number(y));
			if (cleanYs.length > 0) map.set(Number(page), cleanYs);
		}
		return map;
	}
	if (!Array.isArray(checkboxRows)) return map;
	for (const entry of checkboxRows) {
		const page = typeof entry === "number" ? 1 : (Number.isFinite(entry?.page) ? Number(entry.page) : 1);
		const y = typeof entry === "number" ? entry : (Number.isFinite(entry?.y) ? Number(entry.y) : NaN);
		if (!Number.isFinite(y)) continue;
		if (!map.has(page)) map.set(page, []);
		const list = map.get(page);
		if (!list.some((existing) => Math.abs(existing - y) <= 3)) {
			list.push(y);
		}
	}
	for (const list of map.values()) {
		list.sort((a, b) => b - a);
	}
	return map;
}

function isLikelySectionHeading(line) {
	if (line.minX >= 56) return false;
	const text = line.text.trim();
	if (!text.endsWith(":") || text.length < 3 || text.length > 100) return false;
	const stem = text.slice(0, -1).trim();
	if (/^(NOTE|CAUTION|REMINDER|INSTRUCTIONS|ASSIGNED TO|ASSISTED BY|FREQUENCY|DATE)$/i.test(stem)) return false;
	return stem === stem.toUpperCase() && /[A-Z]/.test(stem);
}

function isNoteLine(line) {
	return /^(NOTE|CAUTION)\s*:/i.test(line.text.trim());
}

function isBandHeading(text, name) {
	const collapsed = text.replace(/\s+/g, "").toUpperCase();
	return collapsed === name.replace(/\s+/g, "").toUpperCase();
}

function startsNewChecklistItem(prevText, nextText, yGap) {
	if (!prevText) return true;
	if (/^[•\-*\u2022\u25a0\u25a1\u2610]/.test(nextText)) return true;
	if (yGap > 15.5) return true;
	if (/[.!?;]\s*$/.test(prevText) && /^[A-Z]/.test(nextText) && yGap > 10.5) return true;
	return false;
}

function stripItemPrefix(text) {
	return String(text || "")
		.replace(/^[•\-*\u2022\u25a0\u25a1\u2610]\s*/, "")
		.replace(/^N\/A\s+/i, "")
		.trim();
}

/**
 * Parse PDF.js positioned text items from a task card PDF into
 * an editable structure matching Maintenance::import_cards_batch().
 *
 * @param {Array<{str:string,x:number,y:number,width?:number,height?:number,page?:number}>} items
 * @param {string} fileName
 * @param {Array<{page?:number,y:number}>|Map<number,number[]>|number[]} [checkboxRows]
 * @returns {{title:string,code:string,isHighRisk:boolean,reminders:string[],checklist:Array<{heading:string,items:Array<{id:string,text:string}>,notes:string[]}>,fileName:string}}
 */
export function parseTaskCardTextItems(items, fileName = "", checkboxRows = []) {
	const lines = groupTextLines(items);
	const cbByPage = normalizeCheckboxRows(checkboxRows);
	const firstPage = lines.filter((l) => l.page === 1);

	let code = "";
	// The line the code stands on: it is not a task as well.
	let codeLine = null;
	for (const line of lines) {
		if (line.y <= 40) {
			const found = normalizeCardCode(line.text);
			if (found) {
				code = found;
				codeLine = line;
				break;
			}
		}
	}
	if (!code) {
		for (const line of lines) {
			// Above the foot of the page only a line with nothing else on it: a part number is no code.
			const found = normalizeCardCode(line.text);
			if (found && found === plainDashes(line.text).replace(/\s+/g, "").toUpperCase()) {
				code = found;
				codeLine = line;
				break;
			}
		}
	}

	const isHighRisk = lines.some((l) => /\bHIGH[\s-]+RISK\b/.test(l.text));

	let title = "";
	const titleCandidates = firstPage
		.filter((l) => l.y >= 748 && l.maxHeight >= 15)
		.filter((l) => !/^TASK\b.*\bCARD$|HIGH[\s-]+RISK/i.test(l.text));
	if (titleCandidates.length > 0) {
		const maxH = Math.max(...titleCandidates.map((l) => l.maxHeight));
		title = titleCandidates
			.filter((l) => l.maxHeight >= maxH - 2)
			.map((l) => l.text)
			.join(" ")
			.replace(/\s+/g, " ")
			.trim();
	}
	if (!title || title.length < 3 || (code && normalizeCardCode(title) === code)) {
		title = cleanTitleFromFilename(fileName);
	} else if (title === title.toUpperCase()) {
		title = sentenceCase(title);
	}

	let zone = "header";
	const reminders = [];
	const checklist = [];
	let currentSection = null;
	let lastItemLine = null;
	let lastReminder = null;
	let inNote = false;

	const ensureSection = (heading = "GENERAL", preserveCase = false) => {
		const stripped = heading.replace(/:+$/, "").trim() || "GENERAL";
		const cleanHeading = preserveCase ? stripped : stripped.toUpperCase();
		if (!currentSection || currentSection.heading !== cleanHeading) {
			currentSection = { heading: cleanHeading, items: [], notes: [] };
			checklist.push(currentSection);
		}
		lastItemLine = null;
		inNote = false;
		return currentSection;
	};

	for (const line of lines) {
		if (line.y <= 32 || line === codeLine) continue;
		const text = line.text.trim();
		if (!text) continue;

		if (isBandHeading(text, "TASK DESCRIPTION")) {
			zone = "description";
			lastReminder = null;
			continue;
		}
		if (isBandHeading(text, "TASK")) {
			zone = "task";
			lastReminder = null;
			lastItemLine = null;
			inNote = false;
			continue;
		}
		if (/^N ?O ?T ?E ?S(?: ?[/&:] ?[A-Z /&]*)?$/.test(text)) {
			zone = "repairs";
			lastItemLine = null;
			lastReminder = null;
			inNote = false;
			continue;
		}

		if (zone === "description") {
			if (/^REMINDER\s*:?$/i.test(text)) {
				lastReminder = null;
				continue;
			}
			const cleanText = text.replace(/^[•\-*\u2022]\s*/, "").trim();
			if (!cleanText) continue;
			const canMerge = Boolean(
				lastReminder
				&& lastReminder.page === line.page
				&& !/^[•\-*\u2022]/.test(text)
				&& (
					/^[a-z]/.test(cleanText)
					|| (
						Math.abs(lastReminder.y - line.y) <= 11.8
						&& !/[.!?]\s*$/.test(reminders[reminders.length - 1] || "")
						&& !isNoteLine(line)
					)
				)
			);
			if (canMerge) {
				reminders[reminders.length - 1] = `${reminders[reminders.length - 1]} ${cleanText}`.trim();
				lastReminder = line;
			} else {
				reminders.push(cleanText);
				lastReminder = line;
			}
		} else if (zone === "task") {
			if (/^(?:✓\s*)?N\/A$/i.test(text) && line.minX < 68) {
				continue;
			}
			const pageCbYs = cbByPage.get(line.page) || [];
			if (pageCbYs.length > 0) {
				const hasCb = pageCbYs.some((cy) => Math.abs(cy - line.y) <= 5.5);
				if (!hasCb && isNoteLine(line)) {
					const sec = currentSection || ensureSection("GENERAL", true);
					sec.notes.push(text);
					lastItemLine = null;
					inNote = true;
					continue;
				}
				if (!hasCb && line.minX < 58 && !inNote) {
					ensureSection(text, true);
					continue;
				}
				if (hasCb) {
					const cleanText = stripItemPrefix(text);
					if (!cleanText) continue;
					const sec = currentSection || ensureSection("GENERAL", true);
					sec.items.push({ id: "", text: cleanText });
					lastItemLine = line;
					inNote = false;
				} else if (inNote && currentSection && currentSection.notes.length > 0) {
					currentSection.notes[currentSection.notes.length - 1] = `${currentSection.notes[currentSection.notes.length - 1]} ${text}`.trim();
				} else if (lastItemLine && currentSection && currentSection.items.length > 0) {
					currentSection.items[currentSection.items.length - 1].text = `${currentSection.items[currentSection.items.length - 1].text} ${text}`.trim();
				}
			} else {
				if (isLikelySectionHeading(line)) {
					ensureSection(text);
					continue;
				}
				const cleanText = stripItemPrefix(text);
				if (!cleanText) continue;

				if (isNoteLine(line)) {
					const sec = currentSection || ensureSection("GENERAL");
					sec.notes.push(cleanText);
					lastItemLine = null;
					inNote = true;
					continue;
				}

				const sec = currentSection || ensureSection("GENERAL");
				const yGap = lastItemLine && lastItemLine.page === line.page ? Math.abs(lastItemLine.y - line.y) : 999;
				if (inNote && sec.notes.length > 0 && lastItemLine === null && line.minX < 62) {
					sec.notes[sec.notes.length - 1] = `${sec.notes[sec.notes.length - 1]} ${cleanText}`.trim();
					continue;
				}
				if (
					lastItemLine
					&& lastItemLine.page === line.page
					&& sec.items.length > 0
					&& !startsNewChecklistItem(sec.items[sec.items.length - 1].text, text, yGap)
				) {
					sec.items[sec.items.length - 1].text = `${sec.items[sec.items.length - 1].text} ${cleanText}`.trim();
				} else {
					sec.items.push({ id: "", text: cleanText });
				}
				lastItemLine = line;
				inNote = false;
			}
		}
	}

	const normalizedChecklist = checklist
		.filter((sec) => sec.items.length > 0 || sec.notes.length > 0)
		.map((sec, sIdx) => ({
			heading: sec.heading,
			items: sec.items.map((item, iIdx) => ({
				id: `s${sIdx + 1}-i${iIdx + 1}`,
				text: item.text,
			})),
			notes: sec.notes,
		}));

	return {
		title,
		code,
		isHighRisk,
		reminders,
		checklist: normalizedChecklist,
		fileName: String(fileName || ""),
	};
}

function bytesToBase64(bytes) {
	let binary = "";
	const chunk = 0x8000;
	for (let i = 0; i < bytes.length; i += chunk) {
		binary += String.fromCharCode(...bytes.subarray(i, i + chunk));
	}
	return btoa(binary);
}

/**
 * Load a PDF File in the browser via the locally bundled PDF.js assets and
 * extract both structured card fields and an optional base64 original PDF.
 *
 * @param {File} file
 * @param {{pdfJsUrl:string,pdfWorkerUrl:string}} options
 * @throws {Error} Named TaskCardPdfError when its message is meant for the manager.
 */
export async function parseTaskCardPdfFile(file, options) {
	if (file.size > MAX_READ_PDF_BYTES) throw unreadable("it is larger than 25 MB");
	const pdfjs = await import(options.pdfJsUrl);
	if (pdfjs.GlobalWorkerOptions) {
		pdfjs.GlobalWorkerOptions.workerSrc = options.pdfWorkerUrl;
	}
	const buffer = await file.arrayBuffer();
	const bytes = new Uint8Array(buffer);
	const task = pdfjs.getDocument({
		data: bytes.slice(),
		password: "",
		isEvalSupported: false,
	});
	const items = [];
	const checkboxRows = [];
	try {
		const doc = await task.promise.catch(() => {
			throw unreadable("it is damaged, needs a password or is not a PDF");
		});
		if (doc.numPages > MAX_PDF_PAGES) throw unreadable(`it has more than ${MAX_PDF_PAGES} pages`);
		for (let pageNum = 1; pageNum <= doc.numPages; pageNum += 1) {
			const page = await doc.getPage(pageNum);
			const content = await page.getTextContent();
			for (const entry of content.items || []) {
				if (typeof entry?.str !== "string") continue;
				const tx = Array.isArray(entry.transform) ? entry.transform : [1, 0, 0, 1, 0, 0];
				items.push({
					page: pageNum,
					str: entry.str,
					x: Number(tx[4]) || 0,
					y: Number(tx[5]) || 0,
					width: Number(entry.width) || 0,
					height: Number(entry.height) || Math.abs(Number(tx[3]) || 0),
				});
			}
			const annots = typeof page.getAnnotations === "function" ? await page.getAnnotations() : [];
			const pageYs = [];
			for (const annot of annots || []) {
				if (annot?.subtype === "Widget" && annot.checkBox && Array.isArray(annot.rect)) {
					const cy = (Number(annot.rect[1]) + Number(annot.rect[3])) / 2;
					if (Number.isFinite(cy) && !pageYs.some((existing) => Math.abs(existing - cy) <= 3)) {
						pageYs.push(cy);
						checkboxRows.push({ page: pageNum, y: cy });
					}
				}
			}
		}
	} finally {
		await task.destroy();
	}
	const parsed = parseTaskCardTextItems(items, file.name || "", checkboxRows);
	return {
		...parsed,
		sourcePdfBase64: bytes.byteLength <= MAX_SOURCE_PDF_BYTES ? bytesToBase64(bytes) : null,
		sourcePdfTooLarge: bytes.byteLength > MAX_SOURCE_PDF_BYTES,
	};
}
