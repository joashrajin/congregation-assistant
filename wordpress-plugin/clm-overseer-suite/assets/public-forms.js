(() => {
	"use strict";

	const root = document.querySelector(".clm-public-shell");
	if (!root) return;

	const encoder = new TextEncoder();
	const purpose = root.dataset.purpose === "emergency" ? "emergency" : "talk";
	const message = document.querySelector("#clm-public-message");
	const publicStatusLive = document.querySelector("#clm-public-status-live");
	const publicAlertLive = document.querySelector("#clm-public-alert-live");
	const sessionWarning = document.querySelector("#clm-session-warning");
	const sessionWarningText = document.querySelector("#clm-session-warning-text");
	const sessionStatusLive = document.querySelector("#clm-session-status-live");
	const sessionAlertLive = document.querySelector("#clm-session-alert-live");
	const extendSessionButton = document.querySelector("#clm-extend-session");
	const summary = document.querySelector("#clm-target-summary");
	const SESSION_WARNING_MS = 5 * 60 * 1000;
	const MAX_SESSION_EXTENSIONS = 10;
	const SESSION_EXPIRED_MESSAGE =
		"Your secure session has expired. Reopen your invitation link to start a new session and submit your information.";
	// The words of UNREACHABLE_MESSAGE in assets/participant-web-app.mjs.
	const UNREACHABLE_MESSAGE = "This device is offline or could not reach WordPress. Check the connection, then try again.";
	const REOPEN_LINK_MESSAGE = "Reopen your invitation link to start again.";
	const PHONE_PATTERN = /^[0-9+().\-\s]{5,40}$/;
	const PHONE_FIELDS = new Set(["contactPhone", "emergencyContactPhone"]);
	const PHONE_ERROR_MESSAGE = "Use digits, spaces, or + ( ) . - only (5 to 40 characters).";
	const COORDINATE_PAIR_MESSAGE = "Enter both latitude and longitude, or leave both blank.";
	const VALIDATION_SUMMARY_MESSAGE = "Please review the highlighted fields and try again.";
	const ADDRESS_FIELDS = [
		"line1",
		"line2",
		"unit",
		"suburb",
		"city",
		"province",
		"postalCode",
		"country",
		"latitude",
		"longitude",
	];
	const CLEARED_MESSAGE =
		`For your privacy, this form was cleared when you left the page. ${REOPEN_LINK_MESSAGE}`;
	let transportKey = null;
	let transportAad = "";
	let csrf = "";
	let sessionExpiresAtMs = 0;
	let sessionTimerId = 0;
	let extensionsRemaining = MAX_SESSION_EXTENSIONS;
	let extendInFlight = false;
	// Bumped when a session starts and when the forms are scrubbed, so a reply
	// for a session that has since been submitted or left changes nothing.
	let sessionGeneration = 0;
	let submissionsInFlight = 0;
	// Set once the visitor leaves the page: nothing they typed may survive that.
	let cleared = false;
	let lastSessionAnnouncement = { text: "", level: "" };
	let publicAnnouncementSeq = 0;
	let publicAnnouncementTimerId = 0;
	let lastPublicAnnouncement = { text: "", level: "" };

	function scrollElementIntoView(element, block = "center") {
		if (!element || typeof element.scrollIntoView !== "function") return;
		const reducedMotion = Boolean(window.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches);
		element.scrollIntoView({ behavior: reducedMotion ? "auto" : "smooth", block });
	}

	function announcePublicMessage(text, kind = "info") {
		publicAnnouncementSeq += 1;
		const seq = publicAnnouncementSeq;
		if (publicAnnouncementTimerId) {
			window.clearTimeout(publicAnnouncementTimerId);
			publicAnnouncementTimerId = 0;
		}
		if (!text) {
			if (publicStatusLive) publicStatusLive.textContent = "";
			if (publicAlertLive) publicAlertLive.textContent = "";
			lastPublicAnnouncement = { text: "", level: "" };
			return;
		}
		const level = kind === "error" ? "alert" : "status";
		const activeRegion = level === "alert" ? publicAlertLive : publicStatusLive;
		const inactiveRegion = level === "alert" ? publicStatusLive : publicAlertLive;
		if (inactiveRegion && inactiveRegion.textContent !== "") {
			inactiveRegion.textContent = "";
		}
		if (!activeRegion) {
			lastPublicAnnouncement = { text, level };
			return;
		}
		const isRepeat =
			activeRegion.textContent === text ||
			(lastPublicAnnouncement.text === text && lastPublicAnnouncement.level === level);
		lastPublicAnnouncement = { text, level };
		if (isRepeat) {
			activeRegion.textContent = "";
			publicAnnouncementTimerId = window.setTimeout(() => {
				publicAnnouncementTimerId = 0;
				if (seq !== publicAnnouncementSeq) return;
				activeRegion.textContent = text;
			}, 0);
		} else {
			activeRegion.textContent = text;
		}
	}

	function setMessage(text, kind = "info", { focus = true, scroll = kind === "error" || kind === "warning" } = {}) {
		if (!message) return;
		const wasFocused = document.activeElement === message;
		message.className = `clm-notice${kind === "error" ? " clm-notice--error" : kind === "success" ? " clm-notice--success" : kind === "warning" ? " clm-notice--warning" : ""}`;
		if (!publicStatusLive || !publicAlertLive) {
			// A cached page from before the two live regions: the message announces itself.
			message.setAttribute("role", kind === "error" ? "alert" : "status");
			message.setAttribute("aria-live", kind === "error" ? "assertive" : "polite");
		}
		message.textContent = text;
		// Moving focus to the message reads it out already, so the live region
		// speaks only when focus stays elsewhere or was on the message before.
		announcePublicMessage(focus && !wasFocused ? "" : text, kind);
		if (scroll) {
			scrollElementIntoView(message, "nearest");
		}
		if (focus) {
			if (scroll) {
				message.focus();
			} else {
				message.focus({ preventScroll: true });
			}
		}
	}

	function clearSessionTimer() {
		if (sessionTimerId) {
			window.clearInterval(sessionTimerId);
			sessionTimerId = 0;
		}
	}

	function hasExtensionsLeft() {
		return Boolean(
			extendSessionButton &&
			root.dataset.sessionExtendUrl &&
			csrf &&
			!cleared &&
			!isSessionExpired() &&
			extensionsRemaining > 0
		);
	}

	function isInWarningWindow() {
		return sessionExpiresAtMs > 0 && sessionExpiresAtMs - Date.now() <= SESSION_WARNING_MS;
	}

	// Each extension is counted, and one asked for earlier than the last five
	// minutes would add almost no time, so the button is offered only then.
	function canExtendSession() {
		return submissionsInFlight === 0 && hasExtensionsLeft() && isInWarningWindow();
	}

	function isStaleSession(generation) {
		return cleared || !csrf || generation !== sessionGeneration;
	}

	// A submission may consume the session, so it cannot be extended meanwhile.
	function beginSubmission() {
		submissionsInFlight += 1;
		if (extendSessionButton) {
			extendSessionButton.disabled = true;
			extendSessionButton.hidden = true;
		}
		syncSessionBannerOffset();
	}

	function endSubmission() {
		submissionsInFlight = Math.max(0, submissionsInFlight - 1);
		if (submissionsInFlight > 0 || !extendSessionButton) return;
		if (!extendInFlight) extendSessionButton.disabled = false;
		extendSessionButton.hidden = !(sessionWarning && !sessionWarning.hidden && canExtendSession());
		syncSessionBannerOffset();
		updateSessionCountdown();
	}

	function syncSessionBannerOffset() {
		const rootElement = document.documentElement;
		if (!rootElement) return;
		if (!sessionWarning || sessionWarning.hidden) {
			rootElement.classList.remove("clm-has-session-banner");
			rootElement.style.removeProperty("--clm-session-banner-offset");
			return;
		}
		rootElement.classList.add("clm-has-session-banner");
		const height =
			typeof sessionWarning.getBoundingClientRect === "function"
				? sessionWarning.getBoundingClientRect().height
				: 0;
		if (Number.isFinite(height) && height > 0) {
			rootElement.style.setProperty("--clm-session-banner-offset", `${Math.ceil(height + 72)}px`);
		} else {
			rootElement.style.removeProperty("--clm-session-banner-offset");
		}
	}

	function canRestoreExtendFocus(hadButtonFocus) {
		if (!hadButtonFocus) return false;
		const active = document.activeElement;
		return !active || active === document.body || active === extendSessionButton;
	}

	function announceSessionWarning(text, kind = "warning") {
		if (!text) {
			if (sessionStatusLive) sessionStatusLive.textContent = "";
			if (sessionAlertLive) sessionAlertLive.textContent = "";
			lastSessionAnnouncement = { text: "", level: "" };
			return;
		}
		const level = kind === "error" ? "alert" : "status";
		if (lastSessionAnnouncement.text === text && lastSessionAnnouncement.level === level) {
			return;
		}
		const activeRegion = level === "alert" ? sessionAlertLive : sessionStatusLive;
		const inactiveRegion = level === "alert" ? sessionStatusLive : sessionAlertLive;
		if (inactiveRegion && inactiveRegion.textContent !== "") {
			inactiveRegion.textContent = "";
		}
		if (activeRegion) {
			activeRegion.textContent = text;
		}
		lastSessionAnnouncement = { text, level };
	}

	function setSessionWarning(text, kind = "warning", { showExtendButton = false, restoreFocus = false } = {}) {
		if (!sessionWarning) {
			syncSessionBannerOffset();
			return;
		}
		const statusTarget = sessionWarningText || sessionWarning;
		if (!text) {
			sessionWarning.hidden = true;
			statusTarget.textContent = "";
			announceSessionWarning("");
			if (extendSessionButton) extendSessionButton.hidden = true;
			syncSessionBannerOffset();
			return;
		}
		const variant =
			kind === "error"
				? " clm-notice--error"
				: kind === "success"
					? " clm-notice--success"
					: " clm-notice--warning";
		sessionWarning.className = `clm-notice${variant} clm-session-banner`;
		const activeElement = document.activeElement;
		const focusDropped = restoreFocus && (!activeElement || activeElement === document.body);
		// Hiding or disabling the focused button drops keyboard focus to the page,
		// so move focus to the message that takes its place, or return it to the
		// button when it stays available for retry.
		const focusMessage = Boolean(
			extendSessionButton &&
			!showExtendButton &&
			(activeElement === extendSessionButton || focusDropped)
		);
		const focusExtendButton = Boolean(
			extendSessionButton &&
			showExtendButton &&
			!extendSessionButton.disabled &&
			focusDropped
		);
		if (extendSessionButton) {
			extendSessionButton.hidden = !showExtendButton;
		}
		sessionWarning.hidden = false;
		if (statusTarget.textContent !== text) statusTarget.textContent = text;
		announceSessionWarning(text, kind);
		syncSessionBannerOffset();
		if (focusMessage) {
			statusTarget.tabIndex = -1;
			statusTarget.focus({ preventScroll: true });
		} else if (focusExtendButton) {
			extendSessionButton.focus({ preventScroll: true });
		}
	}

	function isSessionExpired() {
		return sessionExpiresAtMs > 0 && Date.now() >= sessionExpiresAtMs;
	}

	function formatMinutes(remainingMs) {
		const minutes = Math.max(1, Math.ceil(remainingMs / 60000));
		return minutes === 1 ? "1 minute" : `${minutes} minutes`;
	}

	function updateSessionCountdown() {
		if (!sessionExpiresAtMs || extendInFlight) return;
		const remainingMs = sessionExpiresAtMs - Date.now();
		if (remainingMs <= 0) {
			clearSessionTimer();
			setSessionWarning(SESSION_EXPIRED_MESSAGE, "error", { showExtendButton: false });
			return;
		}
		if (remainingMs <= SESSION_WARNING_MS) {
			// While a submission is in flight the button is hidden, but the
			// session is not yet in its final window.
			const warningText = hasExtensionsLeft()
				? `Your secure session expires in ${formatMinutes(remainingMs)}. Extend your session or submit soon so you do not lose your entries.`
				: `Your secure session expires in ${formatMinutes(remainingMs)}. This is the final time window for this session; submit soon so you do not lose your entries.`;
			setSessionWarning(warningText, "warning", { showExtendButton: canExtendSession() });
		}
	}

	// The deadline is counted on this device from the session's lifetime, so a
	// phone whose clock is wrong still gets the right warning. The server alone
	// decides whether a submission is still accepted.
	function startSessionCountdown(lifetimeSeconds, startedAtMs) {
		clearSessionTimer();
		sessionExpiresAtMs = 0;
		setSessionWarning("");
		if (!Number.isFinite(lifetimeSeconds) || lifetimeSeconds <= 0) return 0;
		sessionExpiresAtMs = startedAtMs + lifetimeSeconds * 1000;
		updateSessionCountdown();
		if (sessionExpiresAtMs > Date.now()) {
			sessionTimerId = window.setInterval(updateSessionCountdown, 15000);
		}
		return Math.max(0, sessionExpiresAtMs - Date.now());
	}

	async function handleExtendSession() {
		if (!extendSessionButton || extendInFlight || !canExtendSession()) return;
		const hadButtonFocus = document.activeElement === extendSessionButton;
		extendInFlight = true;
		setButtonBusy(extendSessionButton, "Extending session…");
		const generation = sessionGeneration;
		const startedAtMs = Date.now();
		try {
			const data = await requestJson(root.dataset.sessionExtendUrl, { purpose }, csrf);
			// Submitted or left meanwhile: the reply belongs to a finished session.
			if (isStaleSession(generation)) return;
			const shouldRestoreFocus = canRestoreExtendFocus(hadButtonFocus);
			extensionsRemaining = Number.isInteger(data.extensionsRemaining) ? Math.max(0, data.extensionsRemaining) : 0;
			clearButtonBusy(extendSessionButton);
			extendInFlight = false;
			const remainingMs = startSessionCountdown(data.expiresIn, startedAtMs);
			if (remainingMs <= 0) {
				setSessionWarning(SESSION_EXPIRED_MESSAGE, "error", {
					showExtendButton: false,
					restoreFocus: shouldRestoreFocus,
				});
				return;
			}
			const finalWindowNote = hasExtensionsLeft() ? "" : " This is the final time window for this session.";
			const confirmationText = `Session extended. You now have ${formatMinutes(remainingMs)} remaining.${finalWindowNote}`;
			setSessionWarning(
				confirmationText,
				remainingMs <= SESSION_WARNING_MS ? "warning" : "success",
				{ showExtendButton: canExtendSession(), restoreFocus: shouldRestoreFocus }
			);
		} catch (error) {
			if (isStaleSession(generation)) return;
			const shouldRestoreFocus = canRestoreExtendFocus(hadButtonFocus);
			extendInFlight = false;
			clearButtonBusy(extendSessionButton);
			if (isSessionExpired()) {
				clearSessionTimer();
				setSessionWarning(SESSION_EXPIRED_MESSAGE, "error", {
					showExtendButton: false,
					restoreFocus: shouldRestoreFocus,
				});
				return;
			}
			const retryable = canExtendSession();
			const errorText = retryable
				? `${failureMessage(error)} Try extending your session again or submit soon.`
				: failureMessage(error);
			setSessionWarning(errorText, "error", {
				showExtendButton: retryable,
				restoreFocus: shouldRestoreFocus,
			});
		}
	}

	extendSessionButton?.addEventListener("click", handleExtendSession);

	if (sessionWarning) {
		if (typeof window.ResizeObserver === "function") {
			const sessionBannerResizeObserver = new window.ResizeObserver(() => {
				syncSessionBannerOffset();
			});
			sessionBannerResizeObserver.observe(sessionWarning);
		}
		window.addEventListener("resize", syncSessionBannerOffset);
	}

	function isTypeError(error) {
		return error instanceof TypeError || Boolean(error && typeof error === "object" && error.name === "TypeError");
	}

	function translatePublicHttpError(status, serverMessage) {
		if (serverMessage) return serverMessage;
		if (status === 429) return "This site is busy right now. Wait a moment, then try again.";
		if (status >= 500) return "This site is temporarily unavailable. Wait a moment, then try again.";
		return "The secure request could not be completed. Try again.";
	}

	function failureMessage(error) {
		if (isSessionExpired()) return SESSION_EXPIRED_MESSAGE;
		// Any other TypeError is a fault in this page, not a lost connection, and its words are the browser's own.
		const isPageFault = isTypeError(error) && error.code !== "local_network_unavailable";
		return error instanceof Error && error.message && !isPageFault ? error.message : translatePublicHttpError(0, "");
	}

	/** The link's key is gone from the page once it was read, so "try again" here means opening the link again. */
	function startFailureMessage(error) {
		const text = failureMessage(error);
		return isTypeError(error) || error?.withoutServerMessage ? `${text} ${REOPEN_LINK_MESSAGE}` : text;
	}

	function setButtonBusy(button, busyLabel = "Encrypting and submitting…") {
		if (!button) return;
		if (!button.dataset.idleLabel) {
			button.dataset.idleLabel = button.textContent || "";
		}
		button.disabled = true;
		button.setAttribute("aria-busy", "true");
		button.textContent = "";
		const spinner = document.createElement("span");
		spinner.className = "clm-spinner";
		spinner.setAttribute("aria-hidden", "true");
		button.appendChild(spinner);
		button.appendChild(document.createTextNode(busyLabel));
	}

	function clearButtonBusy(button) {
		if (!button) return;
		button.disabled = false;
		button.removeAttribute("aria-busy");
		if (typeof button.dataset.idleLabel === "string") {
			button.textContent = button.dataset.idleLabel;
		}
	}

	function consumeFragmentToken() {
		const fragment = location.hash.startsWith("#") ? location.hash.slice(1) : "";
		// Clear both the fragment and any accidental query data before doing any
		// network work. Valid invite links never require a query string.
		history.replaceState(null, document.title, location.pathname);
		if (!fragment) return "";
		const params = new URLSearchParams(fragment);
		return params.get("t") || "";
	}

	function decodeBase64url(value) {
		if (typeof value !== "string" || !/^[A-Za-z0-9_-]+$/.test(value)) throw new Error("invalid encoding");
		const padded = value.replace(/-/g, "+").replace(/_/g, "/").padEnd(Math.ceil(value.length / 4) * 4, "=");
		const binary = atob(padded);
		return Uint8Array.from(binary, (char) => char.charCodeAt(0));
	}

	function encodeBase64url(bytes) {
		let binary = "";
		const chunk = 0x8000;
		for (let offset = 0; offset < bytes.length; offset += chunk) {
			binary += String.fromCharCode(...bytes.subarray(offset, offset + chunk));
		}
		return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
	}

	function secureSameOriginUrl(value) {
		const endpoint = new URL(String(value || ""), window.location.href);
		if (
			window.location.protocol !== "https:" ||
			endpoint.protocol !== "https:" ||
			endpoint.origin !== window.location.origin ||
			endpoint.username ||
			endpoint.password ||
			endpoint.hash
		) {
			throw new Error("Secure form configuration is unavailable.");
		}
		return endpoint.href;
	}

	async function requestJson(url, body, csrfValue = "") {
		const endpoint = secureSameOriginUrl(url);
		const headers = { "Content-Type": "application/json" };
		if (csrfValue) headers["X-CLM-CSRF"] = csrfValue;
		let response;
		try {
			response = await fetch(endpoint, {
				method: "POST",
				headers,
				body: JSON.stringify(body),
				credentials: "same-origin",
				cache: "no-store",
				referrerPolicy: "no-referrer",
				redirect: "error",
			});
		} catch (error) {
			if (isTypeError(error)) {
				throw Object.assign(new TypeError(UNREACHABLE_MESSAGE), {
					code: "local_network_unavailable",
					cause: error,
				});
			}
			throw error;
		}
		const rawData = await response.json().catch(() => ({}));
		const data = rawData && typeof rawData === "object" && !Array.isArray(rawData) ? rawData : {};
		if (!response.ok) {
			const serverMessage = typeof data.message === "string" && data.message.trim() ? data.message.trim() : "";
			const error = new Error(translatePublicHttpError(response.status, serverMessage));
			if (typeof data.code === "string") error.code = data.code;
			error.status = response.status;
			error.withoutServerMessage = !serverMessage;
			const rawFields = data?.data?.fields ?? data?.fields;
			if (rawFields && typeof rawFields === "object" && !Array.isArray(rawFields)) {
				const fields = {};
				for (const [key, value] of Object.entries(rawFields)) {
					if (typeof value === "string" && value.trim()) {
						fields[key] = value.trim();
					}
				}
				if (Object.keys(fields).length > 0) error.fields = fields;
			}
			throw error;
		}
		return data;
	}

	async function deriveTransportKey(rawToken, saltEncoded) {
		const tokenBytes = decodeBase64url(rawToken);
		const salt = decodeBase64url(saltEncoded);
		if (tokenBytes.length !== 32 || salt.length !== 32) throw new Error("invalid key material");
		try {
			const material = await crypto.subtle.importKey("raw", tokenBytes, "HKDF", false, ["deriveKey"]);
			return await crypto.subtle.deriveKey(
				{ name: "HKDF", hash: "SHA-256", salt, info: encoder.encode("clm-public-form-transport-v1") },
				material,
				{ name: "AES-GCM", length: 256 },
				false,
				["encrypt"]
			);
		} finally {
			tokenBytes.fill(0);
			salt.fill(0);
		}
	}

	async function encryptPayload(payload) {
		if (!transportKey || !transportAad) throw new Error("Secure session unavailable.");
		const iv = crypto.getRandomValues(new Uint8Array(12));
		const plaintext = encoder.encode(JSON.stringify(payload));
		try {
			const encrypted = new Uint8Array(
				await crypto.subtle.encrypt(
					{ name: "AES-GCM", iv, additionalData: encoder.encode(transportAad), tagLength: 128 },
					transportKey,
					plaintext
				)
			);
			return { v: 1, alg: "A256GCM-HKDF-SHA256", iv: encodeBase64url(iv), ciphertext: encodeBase64url(encrypted) };
		} finally {
			plaintext.fill(0);
		}
	}

	function field(form, name) {
		const element = form.elements.namedItem(name);
		return element && "value" in element ? element.value.trim() : "";
	}

	function optionalNumber(form, name) {
		const value = field(form, name);
		if (!value) return null;
		const number = Number(value);
		if (!Number.isFinite(number)) throw new Error("Please check the numeric fields.");
		return number;
	}

	function address(form, prefix) {
		return {
			line1: field(form, `${prefix}_line1`),
			line2: field(form, `${prefix}_line2`),
			unit: field(form, `${prefix}_unit`),
			suburb: field(form, `${prefix}_suburb`),
			city: field(form, `${prefix}_city`),
			province: field(form, `${prefix}_province`),
			postalCode: field(form, `${prefix}_postalCode`),
			country: field(form, `${prefix}_country`),
			latitude: optionalNumber(form, `${prefix}_latitude`),
			longitude: optionalNumber(form, `${prefix}_longitude`),
		};
	}

	function fieldErrorId(form, control) {
		const formId = (form.id || "form").replace(/[^A-Za-z0-9_-]/g, "_");
		const name = (control.name || "field").replace(/[^A-Za-z0-9_-]/g, "_");
		return `clm-error-${formId}-${name}`;
	}

	function setFieldError(form, control, errorText) {
		if (!control || !control.name) return;
		const errorId = fieldErrorId(form, control);
		if (typeof control.dataset.clmBaseDescribedby !== "string") {
			control.dataset.clmBaseDescribedby = control.getAttribute("aria-describedby") || "";
		}
		let errorEl = form.querySelector(`#${errorId}`);
		if (!errorEl) {
			errorEl = document.createElement("span");
			errorEl.id = errorId;
			errorEl.className = "clm-field-error";
			const checkboxWrapper =
				control.type === "checkbox"
					? control.closest(".clm-checkbox-card") || control.closest("label.clm-checkbox")
					: null;
			if (checkboxWrapper) {
				checkboxWrapper.insertAdjacentElement("afterend", errorEl);
			} else {
				control.insertAdjacentElement("afterend", errorEl);
			}
		}
		errorEl.textContent = errorText;
		control.setAttribute("aria-invalid", "true");
		const baseIds = control.dataset.clmBaseDescribedby.split(/\s+/).filter(Boolean);
		const describedBy = [errorId, ...baseIds.filter((id) => id !== errorId)].join(" ");
		control.setAttribute("aria-describedby", describedBy);
	}

	function clearFieldError(form, control) {
		if (!control || !control.name) return;
		const errorId = fieldErrorId(form, control);
		control.removeAttribute("aria-invalid");
		if (typeof control.dataset.clmBaseDescribedby === "string") {
			const baseIds = control.dataset.clmBaseDescribedby.trim();
			if (baseIds) control.setAttribute("aria-describedby", baseIds);
			else control.removeAttribute("aria-describedby");
			delete control.dataset.clmBaseDescribedby;
		}
		form.querySelector(`#${errorId}`)?.remove();
	}

	function clearFormErrors(form) {
		if (!form) return;
		for (const control of form.elements) {
			if (
				control instanceof HTMLInputElement ||
				control instanceof HTMLTextAreaElement ||
				control instanceof HTMLSelectElement
			) {
				clearFieldError(form, control);
			}
		}
		for (const errorEl of form.querySelectorAll(".clm-field-error")) {
			errorEl.remove();
		}
	}

	function openDetailsForControl(control) {
		let parent = control?.parentElement;
		while (parent) {
			if (parent.matches?.("details.clm-details")) {
				parent.open = true;
			}
			parent = parent.parentElement;
		}
	}

	function focusInvalidControl(control) {
		if (!control) return;
		openDetailsForControl(control);
		scrollElementIntoView(control, "center");
		control.focus({ preventScroll: true });
	}

	function applyFieldErrors(form, fieldErrors, summaryText = VALIDATION_SUMMARY_MESSAGE) {
		clearFormErrors(form);
		let firstInvalid = null;
		for (const control of form.elements) {
			if (
				!(
					control instanceof HTMLInputElement ||
					control instanceof HTMLTextAreaElement ||
					control instanceof HTMLSelectElement
				)
			) {
				continue;
			}
			const errorText = fieldErrors.get(control);
			if (!errorText) continue;
			openDetailsForControl(control);
			setFieldError(form, control, errorText);
			if (!firstInvalid) firstInvalid = control;
		}
		if (!firstInvalid) return false;
		setMessage(summaryText, "error", { focus: false, scroll: false });
		focusInvalidControl(firstInvalid);
		return true;
	}

	function resolveServerFieldControl(form, serverKey) {
		const direct = form.elements.namedItem(serverKey);
		if (
			direct instanceof HTMLInputElement ||
			direct instanceof HTMLTextAreaElement ||
			direct instanceof HTMLSelectElement
		) {
			return direct;
		}
		if (serverKey.startsWith("currentAddress.")) {
			const current = form.elements.namedItem(`current_${serverKey.slice("currentAddress.".length)}`);
			if (
				current instanceof HTMLInputElement ||
				current instanceof HTMLTextAreaElement ||
				current instanceof HTMLSelectElement
			) {
				return current;
			}
		}
		if (serverKey.startsWith("emergencyAddress.")) {
			const subKey = serverKey.slice("emergencyAddress.".length);
			const emergency = form.elements.namedItem(`emergency_${subKey}`);
			if (
				emergency instanceof HTMLInputElement ||
				emergency instanceof HTMLTextAreaElement ||
				emergency instanceof HTMLSelectElement
			) {
				if (!emergency.disabled) return emergency;
				const currentFallback = form.elements.namedItem(`current_${subKey}`);
				if (
					currentFallback instanceof HTMLInputElement ||
					currentFallback instanceof HTMLTextAreaElement ||
					currentFallback instanceof HTMLSelectElement
				) {
					return currentFallback;
				}
			}
		}
		return null;
	}

	function handleSubmissionError(form, error) {
		if (!isSessionExpired() && error && typeof error === "object" && error.fields && typeof error.fields === "object") {
			const mapped = new Map();
			for (const [serverKey, errorText] of Object.entries(error.fields)) {
				if (typeof errorText !== "string" || !errorText.trim()) continue;
				const control = resolveServerFieldControl(form, serverKey);
				if (control && !mapped.has(control)) {
					mapped.set(control, errorText.trim());
				}
			}
			// The focused field reads out its own error, so the summary must not repeat it.
			const errorText = failureMessage(error);
			const summaryText = [...mapped.values()].includes(errorText) ? VALIDATION_SUMMARY_MESSAGE : errorText;
			if (mapped.size > 0 && applyFieldErrors(form, mapped, summaryText)) {
				return;
			}
		}
		setMessage(failureMessage(error), "error");
	}

	function attachFieldErrorClearing(form) {
		if (!form) return;
		const onEdit = (event) => {
			const target = event.target;
			if (
				!(
					target instanceof HTMLInputElement ||
					target instanceof HTMLTextAreaElement ||
					target instanceof HTMLSelectElement
				)
			) {
				return;
			}
			clearFieldError(form, target);
			if (target.name.endsWith("_latitude") || target.name.endsWith("_longitude")) {
				const prefix = target.name.slice(0, target.name.lastIndexOf("_"));
				const siblingName = target.name.endsWith("_latitude") ? `${prefix}_longitude` : `${prefix}_latitude`;
				const sibling = form.elements.namedItem(siblingName);
				if (sibling instanceof HTMLInputElement) {
					clearFieldError(form, sibling);
				}
			}
		};
		form.addEventListener("input", onEdit);
		form.addEventListener("change", onEdit);
	}

	function validateTalkMediaFile(file, maxBytes, acceptedTypes) {
		if (!(file instanceof File) || !Number.isInteger(maxBytes) || maxBytes < 1 || maxBytes > 8 * 1024 * 1024) {
			return "The selected file cannot be uploaded securely.";
		}
		if (file.size < 1 || file.size > maxBytes) {
			return "Choose a file no larger than 8 MiB.";
		}
		if (!Array.isArray(acceptedTypes) || !acceptedTypes.includes(file.type)) {
			return "Choose one of the listed image, audio, or video file types.";
		}
		return "";
	}

	function mediaFieldError(errorMessage) {
		const error = new Error(errorMessage);
		error.fields = { mediaFile: errorMessage };
		return error;
	}

	function validateControl(control, options = {}) {
		if (control.disabled) return "";
		if (control.closest("[hidden]")) return "";
		if (control instanceof HTMLInputElement && control.type === "checkbox") {
			if (control.required && !control.checked) {
				return control.name === "consentAccepted"
					? "Please confirm your consent before submitting."
					: "This field is required.";
			}
			return "";
		}
		if (control instanceof HTMLInputElement && control.type === "file") {
			if (control.name === "mediaFile" && options.media) {
				const selectedFile = control.files?.[0];
				if (selectedFile) {
					return validateTalkMediaFile(selectedFile, options.media.maxBytes, options.media.acceptedTypes);
				}
			}
			return "";
		}
		const rawValue = typeof control.value === "string" ? control.value : "";
		const trimmed = rawValue.trim();
		const hasBadInput = Boolean(control.validity?.badInput);

		if (control instanceof HTMLInputElement && control.type === "number") {
			if (hasBadInput) {
				const minText = control.min !== "" ? control.min : "";
				const maxText = control.max !== "" ? control.max : "";
				if (minText !== "" && maxText !== "") {
					return control.step === "1"
						? `Enter a whole number between ${minText} and ${maxText}.`
						: `Enter a number between ${minText} and ${maxText}.`;
				}
				return "Enter a valid number.";
			}
			if (trimmed === "") {
				if (control.required) {
					return control.name === "songNumber"
						? "Enter a song number between 1 and 200."
						: "This field is required.";
				}
				return "";
			}
			const numeric = Number(trimmed);
			const min = control.min !== "" ? Number(control.min) : null;
			const max = control.max !== "" ? Number(control.max) : null;
			const wholeOnly = control.step === "1";
			if (
				!Number.isFinite(numeric) ||
				(wholeOnly && !Number.isInteger(numeric)) ||
				(min !== null && numeric < min) ||
				(max !== null && numeric > max)
			) {
				if (min !== null && max !== null) {
					return wholeOnly
						? `Enter a whole number between ${min} and ${max}.`
						: `Enter a number between ${min} and ${max}.`;
				}
				return "Enter a valid number.";
			}
			return "";
		}

		if (control.required && trimmed === "") {
			return control.name === "mediaNotes" ? "Describe the media you plan to use." : "This field is required.";
		}
		if (trimmed === "") return "";

		if (control.maxLength > 0 && [...trimmed].length > control.maxLength) {
			return `Must be ${control.maxLength} characters or fewer.`;
		}
		if (PHONE_FIELDS.has(control.name) && !PHONE_PATTERN.test(trimmed)) {
			return PHONE_ERROR_MESSAGE;
		}
		if (control instanceof HTMLInputElement && control.type === "email") {
			if (control.validity?.typeMismatch || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmed)) {
				return "Enter a valid email address.";
			}
		}
		return "";
	}

	function requireValid(form, options = {}) {
		const errors = new Map();
		for (const control of form.elements) {
			if (
				!(
					control instanceof HTMLInputElement ||
					control instanceof HTMLTextAreaElement ||
					control instanceof HTMLSelectElement
				)
			) {
				continue;
			}
			const errorText = validateControl(control, options);
			if (errorText) errors.set(control, errorText);
		}
		for (const prefix of ["current", "emergency"]) {
			const latControl = form.elements.namedItem(`${prefix}_latitude`);
			const lonControl = form.elements.namedItem(`${prefix}_longitude`);
			if (
				!(latControl instanceof HTMLInputElement) ||
				!(lonControl instanceof HTMLInputElement) ||
				latControl.disabled ||
				lonControl.disabled
			) {
				continue;
			}
			const hasLat = latControl.value.trim() !== "" || Boolean(latControl.validity?.badInput);
			const hasLon = lonControl.value.trim() !== "" || Boolean(lonControl.validity?.badInput);
			if (hasLat !== hasLon && !errors.has(latControl) && !errors.has(lonControl)) {
				errors.set(hasLat ? lonControl : latControl, COORDINATE_PAIR_MESSAGE);
			}
		}
		if (errors.size > 0) {
			applyFieldErrors(form, errors);
			return false;
		}
		clearFormErrors(form);
		return true;
	}

	function scrubForms(remove = false) {
		sessionGeneration += 1;
		clearSessionTimer();
		sessionExpiresAtMs = 0;
		extensionsRemaining = 0;
		extendInFlight = false;
		clearButtonBusy(extendSessionButton);
		setSessionWarning("");
		syncSessionBannerOffset();
		for (const form of document.querySelectorAll(".clm-public-form")) {
			clearFormErrors(form);
			form.reset();
			for (const control of form.elements) {
				control.disabled = true;
				if (control instanceof HTMLInputElement) {
					if (control.type === "checkbox" || control.type === "radio") control.checked = false;
					else control.value = "";
				} else if (control instanceof HTMLTextAreaElement || control instanceof HTMLSelectElement) {
					control.value = "";
				}
			}
			if (remove) form.remove();
		}
		// form.reset() leaves this text alone, and it repeats the typed address.
		const addressHint = document.querySelector("#clm-same-address-hint");
		if (addressHint) addressHint.textContent = "";
		transportKey = null;
		transportAad = "";
		csrf = "";
		if (remove && summary) summary.textContent = "Submission complete";
	}

	async function submitEncrypted(url, payload) {
		const envelope = await encryptPayload(payload);
		await requestJson(url, { envelope }, csrf);
		scrubForms(true);
	}

	async function uploadTalkMedia(url, file, maxBytes, acceptedTypes) {
		const validationError = validateTalkMediaFile(file, maxBytes, acceptedTypes);
		if (validationError) {
			throw mediaFieldError(validationError);
		}
		let bytes;
		try {
			bytes = new Uint8Array(await file.arrayBuffer());
		} catch {
			throw mediaFieldError("The selected file could not be read. Choose it again or choose another file.");
		}
		if (bytes.byteLength !== file.size || bytes.byteLength > maxBytes) {
			bytes.fill(0);
			throw mediaFieldError("The selected file changed while it was being read.");
		}
		let contentBase64 = "";
		try {
			contentBase64 = encodeBase64url(bytes);
			// Enforce the encoded bound too; the server independently repeats both
			// pre- and post-decode checks before any file is written.
			if (contentBase64.length > Math.ceil(maxBytes / 3) * 4) {
				throw mediaFieldError("The selected file is too large.");
			}
			const envelope = await encryptPayload({
				fileName: file.name,
				mimeType: file.type,
				byteSize: bytes.byteLength,
				contentBase64,
			});
			try {
				return await requestJson(url, { envelope }, csrf);
			} catch (error) {
				// Only 413 is certainly about the file. The server gives the same
				// 400 for a refused file, an ended session and a full store.
				throw error?.status === 413 ? mediaFieldError("The selected file is too large.") : error;
			}
		} finally {
			bytes.fill(0);
			contentBase64 = "";
		}
	}

	function configureEmergency(data) {
		const emergencyForm = document.querySelector("#clm-emergency-form");
		const deletionForm = document.querySelector("#clm-deletion-form");
		const consentText = document.querySelector("#clm-consent-text");
		const consentBox = emergencyForm?.elements.namedItem("consentAccepted");
		const sameAddressBox = emergencyForm?.elements.namedItem("sameAsCurrentAddress");
		const emergencyAddressFields = document.querySelector("#clm-emergency-address-fields");
		const sameAddressHint = document.querySelector("#clm-same-address-hint");
		if (!emergencyForm || !deletionForm || !data.consent || typeof data.consent.text !== "string") throw new Error("Secure form configuration is unavailable.");

		if (summary) summary.textContent = data.target?.label || "Your family";
		if (consentText) consentText.textContent = data.consent.text;
		if (consentBox) consentBox.disabled = false;

		const updateSameAddressHint = () => {
			if (!sameAddressHint) return;
			if (sameAddressBox?.checked === true) {
				const parts = [field(emergencyForm, "current_line1"), field(emergencyForm, "current_city")].filter(Boolean);
				sameAddressHint.textContent = parts.length
					? `Using ${parts.join(", ")} (uncheck to enter a different emergency address).`
					: "Using your current address (uncheck to enter a different emergency address).";
			} else {
				sameAddressHint.textContent = "Check this box to use your current address as your emergency address.";
			}
		};

		// Disabled fields are left out of validation and keep whatever was typed,
		// so unticking the box brings a different emergency address back.
		const syncSameAddress = () => {
			const same = sameAddressBox?.checked === true;
			if (emergencyAddressFields) emergencyAddressFields.hidden = same;
			for (const key of ADDRESS_FIELDS) {
				const control = emergencyForm.elements.namedItem(`emergency_${key}`);
				if (control) {
					control.disabled = same;
					if (same) clearFieldError(emergencyForm, control);
				}
			}
			updateSameAddressHint();
		};

		attachFieldErrorClearing(emergencyForm);
		attachFieldErrorClearing(deletionForm);

		sameAddressBox?.addEventListener("change", syncSameAddress);
		for (const key of ["line1", "city"]) {
			emergencyForm.elements.namedItem(`current_${key}`)?.addEventListener("input", updateSameAddressHint);
		}
		syncSameAddress();

		emergencyForm.hidden = false;
		deletionForm.hidden = false;

		emergencyForm.addEventListener("submit", async (event) => {
			event.preventDefault();
			if (!requireValid(emergencyForm)) return;
			const button = emergencyForm.querySelector("button[type='submit']");
			setButtonBusy(button, "Encrypting and submitting…");
			setMessage("Encrypting and submitting your emergency information…");
			beginSubmission();
			try {
				const currentAddress = address(emergencyForm, "current");
				const emergencyAddress =
					sameAddressBox?.checked === true ? { ...currentAddress } : address(emergencyForm, "emergency");
				const payload = {
					contactName: field(emergencyForm, "contactName"),
					contactPhone: field(emergencyForm, "contactPhone"),
					contactEmail: field(emergencyForm, "contactEmail"),
					currentAddress,
					emergencyContactName: field(emergencyForm, "emergencyContactName"),
					emergencyContactRelationship: field(emergencyForm, "emergencyContactRelationship"),
					emergencyContactPhone: field(emergencyForm, "emergencyContactPhone"),
					emergencyContactEmail: field(emergencyForm, "emergencyContactEmail"),
					emergencyAddress,
					additionalNotes: field(emergencyForm, "additionalNotes"),
					consentName: field(emergencyForm, "consentName"),
					consentAccepted: emergencyForm.elements.namedItem("consentAccepted")?.checked === true,
				};
				await submitEncrypted(root.dataset.emergencyUrl, payload);
				setMessage("Your emergency information was submitted securely.", "success");
			} catch (error) {
				if (cleared) return;
				handleSubmissionError(emergencyForm, error);
				clearButtonBusy(button);
			} finally {
				endSubmission();
			}
		});

		deletionForm.addEventListener("submit", async (event) => {
			event.preventDefault();
			if (!requireValid(deletionForm)) return;
			const button = deletionForm.querySelector("button[type='submit']");
			setButtonBusy(button, "Encrypting and submitting…");
			setMessage("Encrypting and submitting your deletion request…");
			beginSubmission();
			try {
				await submitEncrypted(root.dataset.deletionUrl, {
					requesterName: field(deletionForm, "requesterName"),
					requesterContact: field(deletionForm, "requesterContact"),
					reason: field(deletionForm, "reason"),
				});
				setMessage("Your deletion request was sent securely. The responsible party will verify it before acting.", "success");
			} catch (error) {
				if (cleared) return;
				handleSubmissionError(deletionForm, error);
				clearButtonBusy(button);
			} finally {
				endSubmission();
			}
		});
	}

	function configureTalk(data) {
		const form = document.querySelector("#clm-talk-form");
		if (!form) throw new Error("Secure form configuration is unavailable.");
		const target = data.target || {};
		const date = typeof target.date === "string" ? target.date : "";
		const speaker = typeof target.speakerName === "string" ? target.speakerName : "Visiting speaker";
		if (summary) summary.textContent = date ? `${date} — ${speaker}` : speaker;
		if (Number.isInteger(target.talkNumber)) form.elements.namedItem("talkNumber").value = String(target.talkNumber);
		if (typeof target.title === "string") form.elements.namedItem("title").value = target.title;
		const mediaMessage = document.querySelector("#clm-media-message");
		if (mediaMessage && typeof data.media?.message === "string") mediaMessage.textContent = data.media.message;
		const hasMedia = form.elements.namedItem("hasMedia");
		const mediaFields = document.querySelector("#clm-media-fields");
		const mediaNotes = form.elements.namedItem("mediaNotes");
		const mediaUploadRow = document.querySelector("#clm-media-upload-row");
		const mediaFile = form.elements.namedItem("mediaFile");
		const mediaEnabled = data.media?.enabled === true && typeof data.media?.uploadUrl === "string";
		const mediaMaxBytes = Number.isInteger(data.media?.maxBytes) ? data.media.maxBytes : 0;
		const acceptedTypes = Array.isArray(data.media?.acceptedTypes)
			? data.media.acceptedTypes.filter((type) => typeof type === "string")
			: [];
		if (mediaEnabled && mediaUploadRow && mediaFile instanceof HTMLInputElement) {
			mediaUploadRow.hidden = false;
			mediaFile.accept = acceptedTypes.join(",");
		}
		const syncMediaRequired = () => {
			const planningMedia = hasMedia?.checked === true;
			if (mediaFields) mediaFields.hidden = !planningMedia;
			if (mediaNotes) {
				mediaNotes.required = planningMedia;
				if (!planningMedia) clearFieldError(form, mediaNotes);
			}
			if (mediaFile instanceof HTMLInputElement) {
				mediaFile.disabled = !mediaEnabled || !planningMedia;
				if (!planningMedia) {
					mediaFile.value = "";
					clearFieldError(form, mediaFile);
				}
			}
		};
		attachFieldErrorClearing(form);
		hasMedia?.addEventListener("change", syncMediaRequired);
		syncMediaRequired();
		form.hidden = false;

		form.addEventListener("submit", async (event) => {
			event.preventDefault();
			syncMediaRequired();
			if (!requireValid(form, { media: { maxBytes: mediaMaxBytes, acceptedTypes } })) return;
			const button = form.querySelector("button[type='submit']");
			setButtonBusy(button, "Encrypting and submitting…");
			beginSubmission();
			try {
				const selectedFile =
					mediaEnabled && hasMedia?.checked === true && mediaFile instanceof HTMLInputElement ? mediaFile.files?.[0] : null;
				if (selectedFile) {
					// Always send it again after a failure: the server keeps one pending
					// file per talk, so another tab may have replaced this one, and it
					// recognises a repeat of the same file from the same session.
					setMessage("Encrypting and storing the private media file…");
					await uploadTalkMedia(data.media.uploadUrl, selectedFile, mediaMaxBytes, acceptedTypes);
					// The page was left during the upload; the cleared fields must not be sent.
					if (cleared) return;
				}
				setMessage("Encrypting and submitting your talk confirmation…");
				await submitEncrypted(root.dataset.talkUrl, {
					talkNumber: optionalNumber(form, "talkNumber"),
					title: field(form, "title"),
					songNumber: optionalNumber(form, "songNumber"),
					contact: field(form, "contact"),
					hasMedia: hasMedia?.checked === true,
					mediaNotes: field(form, "mediaNotes"),
					hospitality: form.elements.namedItem("hospitality")?.checked === true,
					notes: field(form, "notes"),
				});
				setMessage("Thank you. Your talk confirmation was submitted securely.", "success");
			} catch (error) {
				if (cleared) return;
				handleSubmissionError(form, error);
				clearButtonBusy(button);
			} finally {
				endSubmission();
			}
		});
	}

	async function start() {
		if (!window.isSecureContext || !window.crypto?.subtle) {
			throw new Error("This secure form requires HTTPS and a modern browser.");
		}
		let token = consumeFragmentToken();
		if (!token) throw new Error("This secure link is unavailable.");
		let data;
		const startedAtMs = Date.now();
		try {
			data = await requestJson(root.dataset.sessionUrl, { purpose, token });
			transportKey = await deriveTransportKey(token, data.transportSalt);
		} finally {
			token = "";
		}
		if (cleared) {
			transportKey = null;
			return;
		}
		if (typeof data.aad !== "string" || typeof data.csrf !== "string") throw new Error("Secure form configuration is unavailable.");
		transportAad = data.aad;
		csrf = data.csrf;
		sessionGeneration += 1;
		extendInFlight = false;
		extensionsRemaining = MAX_SESSION_EXTENSIONS;
		if (purpose === "emergency") configureEmergency(data);
		else configureTalk(data);
		const remainingMs = startSessionCountdown(data.expiresIn, startedAtMs);
		if (remainingMs > 0) {
			setMessage(
				`Your invitation is ready. Your details are encrypted before sending. Session expires in ${formatMinutes(remainingMs)}.`
			);
		} else {
			setMessage("Your invitation is ready. Your details are encrypted before sending.");
		}
	}

	// Leaving the page (not merely switching apps, which does not fire this) must
	// not keep anyone's details in the back/forward cache of a shared device.
	window.addEventListener("pagehide", () => {
		// After a successful submission the forms are already gone.
		if (!document.querySelector(".clm-public-form")) return;
		cleared = true;
		scrubForms(false);
		for (const form of document.querySelectorAll(".clm-public-form")) form.hidden = true;
		if (summary) summary.textContent = "";
		setMessage(CLEARED_MESSAGE);
	});

	start().catch((error) => {
		if (cleared) return;
		if (summary) summary.textContent = "Invitation unavailable";
		setMessage(startFailureMessage(error), "error");
	});
})();
