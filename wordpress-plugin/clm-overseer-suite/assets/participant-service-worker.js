"use strict";

/*
 * Static app-shell cache for offline launch of the Home Screen tile.
 * Authenticated /clm-mobile/v1/ API responses and participant data MUST NEVER
 * enter Cache Storage: only the exact data-empty shell, static scripts,
 * manifest, stylesheet, and icons on the same origin are allowlisted.
 */
const SHELL_CACHE = "clm-app-shell-v1";
// Every version of this cache starts with this; nothing else on the site is ours to delete.
const SHELL_CACHE_PREFIX = "clm-app-shell-";
// Keep concurrent shell fetches bounded so shared hosts do not refuse them with HTTP 429.
const REFRESH_CONCURRENCY = 3;
// How long after a page was answered a request with no page of its own is taken to belong to it.
const LOAD_CLAIM_MS = 30000;
const MAX_REMEMBERED_LOADS = 20;
const ALLOWLISTED_SHELL_SUFFIXES = [
  "/clm/app/",
  "/clm/app/app",
  "/clm/app/core",
  "/clm/app/admin",
  "/clm/app/admin-ops",
  "/clm/app/manifest",
  "/clm/app/app.js",
  "/clm/app/core-v1.js",
  "/clm/app/admin.js",
  "/clm/app/admin-ops.js",
  "/clm/app/manifest.webmanifest",
  "/assets/participant-web-app.css",
  "/assets/participant-app-icon.svg",
  "/assets/participant-app-icon-180.png",
  "/assets/participant-app-icon-192.png",
  "/assets/participant-app-icon-512.png",
];

function isAllowlistedShellUrl(url) {
  if (!url || url.origin !== self.location.origin) return false;
  const path = String(url.pathname || "");
  if (
    path.includes("/clm-mobile/") ||
    path.includes("/wp-json/") ||
    path.includes("/wp-admin/")
  ) {
    return false;
  }
  return ALLOWLISTED_SHELL_SUFFIXES.some((suffix) => path.endsWith(suffix));
}

function isCacheableShellResponse(response) {
  return Boolean(response && response.status === 200 && response.type === "basic");
}

/*
 * The stylesheet and icons the shell page links to. The page that installs
 * this worker loaded them before the worker was in control, so they are read
 * out of the shell's own HTML and saved at install, ready for an offline start.
 */
function linkedShellAssets(html, shellHref) {
  const found = new Set();
  const pattern = /\s(?:href|src)=(["'])(.*?)\1/gi;
  let match = pattern.exec(html);
  while (match !== null) {
    const raw = match[2].replace(/&(?:amp|#0*38|#x0*26);/gi, "&");
    try {
      const url = new URL(raw, shellHref);
      url.hash = "";
      if (isAllowlistedShellUrl(url)) found.add(url.href);
    } catch {
      // Not an address: skip it.
    }
    match = pattern.exec(html);
  }
  return [...found];
}

/** A network answer that says the server cannot serve this now: a saved copy is better. */
function isRefusal(response) {
  return Boolean(response && (response.status === 429 || response.status >= 500));
}

/** The hosting provider's own "too many requests" page: WordPress never saw the request. */
function isEdgeRefusal(response) {
  return Boolean(
    response && response.status === 429 && !String(response.headers?.get("content-type") || "").includes("json")
  );
}

function pause(milliseconds) {
  return new Promise((resolve) => {
    setTimeout(resolve, milliseconds);
  });
}

/**
 * One shell file to save, or null when the answer cannot be saved. A request
 * the hosting provider refused is sent once more after a pause, as the page
 * does with its own requests.
 */
async function fetchForSaving(href, answered) {
  let response = answered || (await fetch(href));
  if (isEdgeRefusal(response)) {
    await pause(500 + Math.floor(Math.random() * 2000));
    response = await fetch(href);
  }
  return isCacheableShellResponse(response) ? response : null;
}

/**
 * Run an async worker over `items` with at most `limit` operations in flight.
 * When `stopOnNull` is true, a falsy result stops new work and resolves to null.
 */
async function mapBounded(items, limit, worker, { stopOnNull = false } = {}) {
  const results = new Array(items.length);
  let nextIndex = 0;
  let stopped = false;

  async function runWorker() {
    while (!stopped && nextIndex < items.length) {
      const index = nextIndex;
      nextIndex += 1;
      const result = await worker(items[index], index);
      if (stopOnNull && !result) {
        stopped = true;
        return;
      }
      results[index] = result;
    }
  }

  const workerCount = Math.min(limit, items.length);
  await Promise.all(Array.from({ length: workerCount }, () => runWorker()));
  return stopped ? null : results;
}

/*
 * Bring the saved shell up to date as one set. The page and its scripts are
 * fetched with bounded concurrency (the hosting provider refuses an address
 * with about ten requests in progress, and the page is sending its own), and
 * are saved only when every one of them was fetched: a newer script saved
 * beside an older core would not start offline. `shellAnswer` is the shell
 * page's network answer when the caller already has it.
 */
async function refreshShell(shellAnswer) {
  const scope = self.registration?.scope || self.location.href;
  const cache = await caches.open(SHELL_CACHE);
  // Both administrator scripts are part of the set only on a device that has
  // loaded them (an administrator, a pioneer or overseer who opened an
  // embedded operations section, or a device set up before they became lazy).
  let hasCachedAdmin = false;
  try {
    hasCachedAdmin = Boolean(await cache.match(new URL("admin", scope).href));
  } catch {
    hasCachedAdmin = false;
  }
  let hasCachedAdminOps = false;
  try {
    hasCachedAdminOps = Boolean(await cache.match(new URL("admin-ops", scope).href));
  } catch {
    hasCachedAdminOps = false;
  }
  const rels = ["", "app", "core"];
  if (hasCachedAdmin) rels.push("admin");
  if (hasCachedAdminOps) rels.push("admin-ops");
  rels.push("manifest");
  const urls = rels.map((rel) => new URL(rel, scope).href);
  let fetched;
  if (shellAnswer) {
    const first = await fetchForSaving(urls[0], shellAnswer);
    if (!first) return;
    const rest = await mapBounded(
      urls.slice(1),
      REFRESH_CONCURRENCY,
      (href) => fetchForSaving(href),
      { stopOnNull: true }
    );
    if (!rest) return;
    fetched = [first, ...rest];
  } else {
    fetched = await mapBounded(
      urls,
      REFRESH_CONCURRENCY,
      (href) => fetchForSaving(href),
      { stopOnNull: true }
    );
    if (!fetched) return;
  }
  let linked = [];
  try {
    linked = linkedShellAssets(await fetched[0].clone().text(), urls[0]).filter((href) => !urls.includes(href));
  } catch {
    linked = [];
  }
  // Last in the list first, so the core is saved before the script that imports it.
  for (let index = urls.length - 1; index >= 0; index -= 1) {
    await cache.put(urls[index], fetched[index]);
  }
  // The stylesheet and icons do not have to match the scripts: each is saved as it arrives.
  await mapBounded(linked, REFRESH_CONCURRENCY, async (href) => {
    try {
      const response = await fetchForSaving(href);
      if (response) await cache.put(href, response);
    } catch {
      // Keep whatever was saved before.
    }
  });
}

/** The saved answer for a shell request, or undefined when there is none. */
async function savedShellResponse(request) {
  try {
    const cache = await caches.open(SHELL_CACHE);
    const exact = await cache.match(request);
    if (exact) return exact;
    const url = new URL(request.url);
    if (url.pathname.endsWith("/assets/participant-web-app.css") || url.pathname.includes("/assets/participant-app-icon")) {
      const fallbackAsset = await cache.match(request, { ignoreSearch: true });
      if (fallbackAsset) return fallbackAsset;
    }
    if (request.mode === "navigate") {
      const scope = self.registration?.scope || self.location.href;
      const shellMatch = await cache.match(new URL("./", scope).href);
      if (shellMatch) return shellMatch;
    }
  } catch {
    // Cache Storage is unavailable: the network answer is all there is.
  }
  return undefined;
}

/** Save a network answer. A failed save (no space left, say) never spoils the answer itself. */
async function saveShellResponse(request, copy) {
  try {
    const cache = await caches.open(SHELL_CACHE);
    await cache.put(request, copy);
  } catch {
    // Keep whatever was saved before.
  }
}

/*
 * One page load is answered from one place. The app script imports the core
 * by name, so a newer script from the network beside an older saved core
 * does not start. The first request of a load (the page itself) decides:
 * every later request of that load follows it. Each entry is a promise of
 * true when the load is answered from the saved copy.
 */
const loads = new Map();
// The latest page answered, for a request whose page is not in `loads` (a browser that names no client).
let latestLoad = null;

function rememberLoad(clientId, fromSaved) {
  const latest = { fromSaved, answeredAt: 0 };
  latestLoad = latest;
  const answered = () => {
    latest.answeredAt = Date.now();
  };
  fromSaved.then(answered, answered);
  if (!clientId) return;
  loads.delete(clientId);
  loads.set(clientId, fromSaved);
  while (loads.size > MAX_REMEMBERED_LOADS) loads.delete(loads.keys().next().value);
}

/** How this request's page load was answered, or null when this request is the first of it. */
function loadDecision(clientId) {
  if (clientId && loads.has(clientId)) return loads.get(clientId);
  const latest = latestLoad;
  if (!latest || (latest.answeredAt !== 0 && Date.now() - latest.answeredAt >= LOAD_CLAIM_MS)) return null;
  if (clientId) {
    latestLoad = null;
    loads.set(clientId, latest.fromSaved);
  }
  return latest.fromSaved;
}

/*
 * The first request of a page load: serve the saved copy immediately when one
 * exists (while the caller brings the saved set up to date in the background),
 * and fall back to the network when nothing is saved yet. `copy` is the
 * network answer to save, when it is the one handed back.
 */
async function firstAnswer(request, network) {
  const saved = await savedShellResponse(request);
  if (saved) return { response: saved, fromSaved: true, copy: null };
  const response = await network;
  return { response, fromSaved: false, copy: isCacheableShellResponse(response) ? response.clone() : null };
}

/*
 * A later request of a page load. A load answered from the saved copy gets
 * the saved file straight away, and the network only for a file that was
 * never saved. A load answered from the network waits for the network, and
 * gets the saved file only when the network fails or refuses.
 */
async function laterAnswer(request, fromSaved) {
  const saved = await savedShellResponse(request);
  if (saved && (await fromSaved)) return { response: saved, copy: null };
  let response;
  try {
    response = await fetch(request);
  } catch (error) {
    if (saved) return { response: saved, copy: null };
    throw error;
  }
  if (saved && isRefusal(response)) return { response: saved, copy: null };
  return { response, copy: isCacheableShellResponse(response) ? response.clone() : null };
}

self.addEventListener("install", (event) => {
  // A failed download leaves the saved shell as it was; the worker is still installed.
  event.waitUntil(
    refreshShell()
      .catch(() => {})
      .then(() => self.skipWaiting())
  );
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) =>
        // Only this app's own older caches: Cache Storage is shared by the whole site.
        Promise.all(
          keys
            .filter((key) => key.startsWith(SHELL_CACHE_PREFIX) && key !== SHELL_CACHE)
            .map((key) => caches.delete(key))
        )
      )
      .then(() => self.clients.claim())
  );
});

self.addEventListener("fetch", (event) => {
  const request = event.request;
  if (!request || request.method !== "GET") return;
  let url;
  try {
    url = new URL(request.url);
  } catch {
    return;
  }
  if (!isAllowlistedShellUrl(url)) return;
  const isPage = request.mode === "navigate";
  const decided = isPage ? null : loadDecision(event.clientId);
  if (decided) {
    const answer = laterAnswer(request, decided);
    // Keeps the worker alive until the answer has been saved.
    event.waitUntil(answer.then(({ copy }) => (copy ? saveShellResponse(request, copy) : undefined)).catch(() => {}));
    event.respondWith(answer.then(({ response }) => response));
    return;
  }
  const network = fetch(request);
  // Prevent unhandled-rejection warnings if `network` fails while `savedShellResponse()` resolves.
  network.catch(() => {});
  const answer = firstAnswer(request, network);
  rememberLoad(
    isPage ? event.resultingClientId : event.clientId,
    answer.then(
      ({ fromSaved }) => fromSaved,
      () => false
    )
  );
  event.waitUntil(
    answer
      .then(({ fromSaved, copy }) => {
        if (copy) return saveShellResponse(request, copy);
        if (!fromSaved) return undefined;
        // The saved copy answered. Once the network does answer, the whole saved set is brought up to date.
        return network.then((late) => refreshShell(isPage ? late : undefined));
      })
      .catch(() => {})
  );
  event.respondWith(answer.then(({ response }) => response));
});

const GENERIC_PUSH_COPY = {
  message: "New notice on the notice board. Open the app to read it.",
  assignment: "You have an upcoming assignment. Open the app to view details.",
  inbox: "You have new updates in your inbox. Open the app to view them.",
  report_reminder: "Reminder to submit your monthly field service report. Open the app to report.",
  test: "Notifications are working on this device.",
  fallback: "Open Congregation Assistant to check for updates.",
};

const APP_NAME = "Congregation Assistant";
// Longer than the server ever sends.
const MAX_PUSH_WORDS = 1000;

/** What the encrypted notice itself says, or "" when it says nothing (always so from a server before 0.1.329). */
function pushWords(value) {
  return typeof value === "string" ? value.trim().slice(0, MAX_PUSH_WORDS) : "";
}

self.addEventListener("push", (event) => {
  let type = "fallback";
  let tag = "clm-update";
  let title = "";
  let words = "";
  try {
    const parsed = event.data && typeof event.data.json === "function" ? event.data.json() : null;
    if (parsed && typeof parsed === "object") {
      if (parsed.type === "message" || parsed.type === "assignment" || parsed.type === "inbox" || parsed.type === "report_reminder" || parsed.type === "test") {
        type = parsed.type;
        tag = `clm-${type}`;
        title = pushWords(parsed.title);
        words = title ? pushWords(parsed.body) : "";
        // Two notices stand beside each other, as on an iPhone, which keeps every alert whatever its tag.
        if (type === "message" && title) tag = `clm-message:${title}`;
      }
    }
  } catch {
    type = "fallback";
  }
  const body = words || GENERIC_PUSH_COPY[type] || GENERIC_PUSH_COPY.fallback;
  const scopeUrl = self.registration?.scope || "./";
  event.waitUntil(
    self.registration.showNotification(title || APP_NAME, {
      body,
      tag,
      // A newer notice takes the place of an unread one of its kind; without this it would arrive without a sound or banner.
      renotify: true,
      data: { url: scopeUrl, type },
    })
  );
});

const NOTIFICATION_DESTINATIONS = {
  inbox: { hash: "inbox", message: "clm-open-inbox" },
  report_reminder: { hash: "report", message: "clm-open-report" },
  message: { hash: "messages", message: "clm-open-messages" },
  assignment: { hash: "assignments", message: "clm-open-assignments" },
};

self.addEventListener("notificationclick", (event) => {
  const type = event.notification?.data?.type;
  event.notification?.close?.();
  const scopeUrl = self.registration?.scope || "./";
  // Where a tap leads: the page (or the administrator's sections) opens the matching screen.
  const destination = typeof type === "string" && Object.hasOwn(NOTIFICATION_DESTINATIONS, type) ? NOTIFICATION_DESTINATIONS[type] : null;
  const targetUrl = destination ? `${scopeUrl}#${destination.hash}` : scopeUrl;
  const clientMessageType = destination ? destination.message : null;
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((windowClients) => {
      for (const client of windowClients) {
        if (typeof client.url === "string" && client.url.startsWith(scopeUrl) && typeof client.focus === "function") {
          return client.focus().then((focusedClient) => {
            if (clientMessageType && focusedClient && typeof focusedClient.postMessage === "function") {
              focusedClient.postMessage({ type: clientMessageType });
            } else if (clientMessageType && typeof client.postMessage === "function") {
              client.postMessage({ type: clientMessageType });
            }
            return focusedClient;
          });
        }
      }
      if (typeof self.clients.openWindow === "function") {
        return self.clients.openWindow(targetUrl);
      }
      return undefined;
    })
  );
});
