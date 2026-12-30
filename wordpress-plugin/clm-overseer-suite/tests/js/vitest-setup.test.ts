import { afterEach, describe, expect, it, vi } from "vitest";

afterEach(() => {
	vi.useRealTimers();
});

describe("what vitest-setup.mjs changes", () => {
	it("still draws after a test that used the fake clock", async () => {
		const drawn = vi.fn();
		vi.useFakeTimers();
		window.requestAnimationFrame(drawn);
		vi.useRealTimers();
		window.requestAnimationFrame(drawn);
		await vi.waitFor(() => expect(drawn).toHaveBeenCalledTimes(2), { timeout: 3000 });
	});

	it("waits longer than a second for a slow answer, and keeps a limit of the test's own", async () => {
		const started = performance.now();
		await vi.waitFor(() => expect(performance.now() - started).toBeGreaterThan(1200));
		await expect(vi.waitFor(() => { throw new Error("No."); }, { timeout: 100 })).rejects.toThrow("No.");
		await expect(vi.waitFor(() => { throw new Error("No."); }, 100)).rejects.toThrow("No.");
		expect(performance.now() - started).toBeLessThan(10_000);
	});
});
