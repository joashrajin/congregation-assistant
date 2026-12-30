import { vi } from "vitest";

// vi.waitFor gives up after one second, which is too short on a busy computer.
const waitFor = vi.waitFor;
vi.waitFor = (callback, options = {}) => waitFor(callback, {
	timeout: 15_000,
	...(typeof options === "number" ? { timeout: options } : options),
});

// jsdom times its next frame with setTimeout. One still due on the fake clock would never come
// once the real clock is back, and jsdom would then draw nothing more for the rest of the file.
const useRealTimers = vi.useRealTimers;
vi.useRealTimers = () => {
	if (vi.isFakeTimers()) vi.advanceTimersByTime(17);
	return useRealTimers();
};
