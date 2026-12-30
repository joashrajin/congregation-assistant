/**
 * Counts what the page of the test [t] still has under way with WordPress, the signing of a
 * request and the reading of its answer included, which take their time on a busy machine.
 * A test that goes on, or puts its page and the globals away, before that has ended sees the
 * page as it was before the answer, or has the answer drawn on no page ("document is not
 * defined").
 */
export function countRequests(t) {
	let underWay = 0;
	const counted = (work) => async (...args) => {
		underWay += 1;
		try {
			return await work(...args);
		} finally {
			underWay -= 1;
		}
	};
	const countMethod = (object, name) => {
		const own = object[name];
		t.mock.method(object, name, function (...args) {
			return counted(() => own.apply(this, args))();
		});
	};
	// The saved login is opened for each request, and what is kept on the device is sealed.
	for (const name of ['decrypt', 'digest', 'encrypt', 'sign']) countMethod(crypto.subtle, name);
	for (const name of ['arrayBuffer', 'json', 'text']) countMethod(Response.prototype, name);
	return {
		/** The same fetch, counted. */
		counted,
		/** Waits until nothing is on its way, or about to be asked or drawn. */
		async ended() {
			const started = performance.now();
			for (let quiet = 0; quiet <= 10; quiet = underWay === 0 ? quiet + 1 : 0) {
				if (performance.now() - started > 20_000) throw new Error('Timed out waiting for the last answers.');
				await new Promise((resolve) => setTimeout(resolve, 5));
			}
		},
	};
}
