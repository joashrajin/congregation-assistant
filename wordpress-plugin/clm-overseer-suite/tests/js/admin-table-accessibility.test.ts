import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

const response = (data: unknown, status = 200): Response => ({
	ok: status >= 200 && status < 300,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function extractFunction(source: string, name: string): string {
	const marker = `\tfunction ${name}(`;
	const start = source.indexOf(marker);
	if (start === -1) throw new Error(`Function not found: ${name}`);
	let parenDepth = 0;
	let bodyStart = -1;
	for (let i = start + marker.length - 1; i < source.length; i += 1) {
		const ch = source[i];
		if (ch === "(") parenDepth += 1;
		else if (ch === ")") {
			parenDepth -= 1;
			if (parenDepth === 0) {
				bodyStart = source.indexOf("{", i + 1);
				break;
			}
		}
	}
	if (bodyStart === -1) throw new Error(`Function body not found: ${name}`);
	let depth = 0;
	let inString: string | null = null;
	for (let i = bodyStart; i < source.length; i += 1) {
		const ch = source[i];
		if (inString) {
			if (ch === "\\") {
				i += 1;
				continue;
			}
			if (ch === inString) inString = null;
			continue;
		}
		if (ch === "'" || ch === '"' || ch === "`") {
			inString = ch;
			continue;
		}
		if (ch === "{") {
			depth += 1;
		} else if (ch === "}") {
			depth -= 1;
			if (depth === 0) {
				return source.slice(start, i + 1);
			}
		}
	}
	throw new Error(`Unterminated function: ${name}`);
}

type TableFn = (
	headers: unknown[],
	rows: unknown[][],
	empty?: string,
) => HTMLElement;

function loadTableHelper(): TableFn {
	const nodeSrc = extractFunction(adminScript, "node");
	const headerSrc = extractFunction(adminScript, "tableHeaderCell");
	const tableSrc = extractFunction(adminScript, "table");
	const factory = new Function(
		`${nodeSrc}\nconst div = (attrs, children) => node('div', attrs, children);\n${headerSrc}\n${tableSrc}\nreturn table;`,
	) as () => TableFn;
	return factory();
}

function collectTableHeaderArguments(source: string): Array<{ line: number; arg: string }> {
	const results: Array<{ line: number; arg: string }> = [];
	const pattern = /(?<![.\w])table\(/g;
	let match: RegExpExecArray | null;
	while ((match = pattern.exec(source)) !== null) {
		const pos = match.index;
		const before = source.slice(Math.max(0, pos - 20), pos);
		if (/function\s+$/.test(before)) continue;
		const line = source.slice(0, pos).split("\n").length;
		let depth = 0;
		let arg = "";
		let inString: string | null = null;
		for (let i = pos + 6; i < source.length; i += 1) {
			const ch = source[i];
			if (inString) {
				arg += ch;
				if (ch === "\\") {
					arg += source[++i] || "";
					continue;
				}
				if (ch === inString) inString = null;
				continue;
			}
			if (ch === "'" || ch === '"' || ch === "`") {
				inString = ch;
				arg += ch;
				continue;
			}
			if (ch === "[" || ch === "(" || ch === "{") depth += 1;
			else if (ch === "]" || ch === ")" || ch === "}") {
				if (depth === 0) break;
				depth -= 1;
			} else if (ch === "," && depth === 0) break;
			arg += ch;
		}
		results.push({ line, arg: arg.replace(/\s+/g, " ").trim() });
	}
	return results;
}

function assertNoEmptyTableHeaders(root: ParentNode): void {
	const headers = [...root.querySelectorAll("table th")];
	expect(headers.length).toBeGreaterThan(0);
	for (const th of headers) {
		expect(th.getAttribute("scope")).toBe("col");
		expect(th.textContent?.trim()).not.toBe("");
	}
}

afterEach(() => {
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
	document.body.innerHTML = "";
	delete (window as unknown as Record<string, unknown>).CLM_OVERSEER;
});

describe("WordPress Admin table() accessibility", () => {
	it("renders visually hidden header descriptors as <th scope=\"col\"><span class=\"screen-reader-text\">", () => {
		const table = loadTableHelper();
		const wrap = table(
			["Name", { label: "Actions", srOnly: true }, { label: "Row controls", srOnly: true }],
			[["Alice", "Edit", "Delete"]],
		);
		const ths = [...wrap.querySelectorAll("thead th")];
		expect(ths).toHaveLength(3);

		expect(ths[0].getAttribute("scope")).toBe("col");
		expect(ths[0].textContent).toBe("Name");
		expect(ths[0].querySelector(".screen-reader-text")).toBeNull();

		expect(ths[1].outerHTML).toBe('<th scope="col"><span class="screen-reader-text">Actions</span></th>');
		expect(ths[2].outerHTML).toBe('<th scope="col"><span class="screen-reader-text">Row controls</span></th>');
	});

	it("renders visible descriptor objects and preserves DOM Node headers", () => {
		const table = loadTableHelper();
		const checkboxLabel = document.createElement("label");
		checkboxLabel.textContent = "Select all";

		const wrap = table(
			[checkboxLabel, { label: "Status", srOnly: false }, { label: "Group" }],
			[["x", "Active", "North"]],
		);
		const ths = [...wrap.querySelectorAll("thead th")];
		expect(ths).toHaveLength(3);
		expect(ths[0].firstElementChild).toBe(checkboxLabel);
		expect(ths[1].outerHTML).toBe('<th scope="col">Status</th>');
		expect(ths[2].outerHTML).toBe('<th scope="col">Group</th>');
	});

	it("never outputs an empty <th> when given empty, whitespace-only, nullish, or blank descriptor headers", () => {
		const table = loadTableHelper();
		const wrap = table(
			["", "   ", null, undefined, { label: "", srOnly: true }, { label: "   ", srOnly: false }],
			[["a", "b", "c", "d", "e", "f"]],
		);
		const ths = [...wrap.querySelectorAll("thead th")];
		expect(ths).toHaveLength(6);
		for (const th of ths) {
			expect(th.outerHTML).toBe('<th scope="col"><span class="screen-reader-text">Actions</span></th>');
		}
	});

	it("renders visually hidden Actions headers in the Public Talks admin table", async () => {
		document.body.innerHTML = '<div id="clm-overseer-app" data-module="talks"></div>';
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
		vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
			if (path === "talks") {
				return response({
					talks: [{
						id: "talk-1",
						date: "2030-04-07",
						talkNumber: 12,
						title: "A public talk",
						isLocal: true,
						speakerParticipantId: "speaker-1",
						speakerName: "Speaker One",
						speakerCongregation: "",
						songNumber: null,
						hasMedia: false,
						mediaNotes: "",
						hospitality: false,
						chairmanParticipantId: null,
						watchtowerReaderParticipantId: null,
						status: "confirmed",
						rowVersion: 1,
						hospitalityGroupIds: [],
						hospitalityGroups: [],
					}],
				});
			}
			if (path === "talk-assignment-candidates") {
				return response({ localSpeakers: [], sundayChairmen: [], watchtowerReaders: [], hospitalityGroups: [] });
			}
			if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
			throw new Error(`Unexpected request: ${rawUrl}`);
		}));

		window.eval(adminScript);
		const mount = document.querySelector("#clm-overseer-app") as HTMLElement;
		await vi.waitFor(() => expect(mount.querySelector("table.clm-table")).not.toBeNull());

		assertNoEmptyTableHeaders(mount);
		const ths = [...mount.querySelectorAll("table.clm-table thead th")];
		expect(ths.at(-1)?.outerHTML).toBe('<th scope="col"><span class="screen-reader-text">Actions</span></th>');
	});

	it("uses the shared descriptor across all admin-app.js table() call sites with no empty string headers or duplicate actionsHeader helper", () => {
		expect(adminScript).not.toContain("const actionsHeader =");
		expect(adminScript).not.toContain("actionsHeader()");

		const calls = collectTableHeaderArguments(adminScript);
		expect(calls.length).toBeGreaterThanOrEqual(26);

		const emptyHeaderCalls = calls.filter(({ arg }) => /['"]\s*['"]/.test(arg));
		expect(emptyHeaderCalls).toEqual([]);

		// Users table keeps its visible 'Actions' header unchanged.
		expect(adminScript).toContain(
			"table(['User', 'Email', 'Role type', 'Groups', 'Linked participant', 'Special duties', 'Included access', 'Actions'], rows)",
		);
	});
});
