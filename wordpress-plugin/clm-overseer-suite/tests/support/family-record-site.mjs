/**
 * WordPress's side of a family's emergency information (Emergency::save_self_emergency_info() and
 * confirm_self_emergency_info()), for the tests of both web apps. A save or a confirmation that
 * names another version than the saved one is refused (409 stale_row), and each one it takes gives
 * the record a new version, a confirmation too, although it changes nothing. It keeps text its own
 * way: runs of spaces as one, and email addresses in small letters.
 */
const kept = (details) => Object.fromEntries(Object.entries(details).map(([key, value]) => {
	if (value && typeof value === 'object') return [key, kept(value)];
	if (typeof value !== 'string') return [key, value];
	const text = value.replace(/ +/g, ' ');
	return [key, (key.endsWith('Email') ? text.toLowerCase() : text) || null];
}));

export function familyRecordSite(response) {
	let record = structuredClone(response);
	let minute = 10;
	const now = () => `2030-01-07 09:${++minute}:00`;
	const site = {
		/** Each version WordPress was sent a save for. */
		saves: [],
		/** Whether the family answered the request: WordPress marks the notice about it read then. */
		answered: false,
		record: () => record,
		/** Taps "Still up to date" on another phone. */
		confirm() {
			record = { ...record, updatedAt: now() };
			site.answered = true;
		},
		/** Saves other details on another phone. */
		change(details) {
			record = { ...record, hasRecord: true, payload: { ...record.payload, ...details }, updatedAt: now() };
			site.answered = true;
		},
		remove() {
			record = { ...record, hasRecord: false, payload: null, updatedAt: null };
		},
		/** WordPress's answer to what the page sent, as a body and its status. */
		answer({ method, route, body }) {
			if (method === 'GET') return { body: record, status: 200 };
			const { expectedUpdatedAt, ...details } = body;
			if (method === 'PUT') site.saves.push(expectedUpdatedAt);
			if (expectedUpdatedAt !== record.updatedAt) {
				return { body: { code: 'clm_stale_row', message: 'Someone else changed this. Refresh and try again.' }, status: 409 };
			}
			if (route.endsWith('/confirm')) {
				site.confirm();
				return { body: { confirmed: true, familyId: record.familyId, updatedAt: record.updatedAt }, status: 200 };
			}
			site.change(kept(details));
			return { body: record, status: 200 };
		},
	};
	return site;
}
