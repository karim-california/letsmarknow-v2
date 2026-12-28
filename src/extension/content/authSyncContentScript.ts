/**
 * LetsMarkNow Extension Content Script
 *
 * Runs on LetsMarkNow web surfaces. It deliberately does NOT sync the
 * auth session into the page: posting the access token with
 * window.postMessage("*") or writing it into the page's localStorage
 * would hand the token to any script running on that origin.
 *
 * Session sharing now stays inside trusted boundaries:
 * - extension surfaces (popup / sidepanel / app tab) share the session
 *   through chrome.storage.local + chrome.storage.onChanged;
 * - web tabs share it through same-origin localStorage storage events
 *   and BroadcastChannel;
 * - the web dashboard signs in on its own (email/password or Google).
 *
 * The only job left here is asking the service worker to make sure the
 * extension workspace tab is open alongside the web dashboard.
 */

try {
  if (typeof chrome !== "undefined" && chrome.runtime?.sendMessage) {
    chrome.runtime.sendMessage({ type: "ENSURE_EXTENSION_WINDOW" }).catch(() => {});
  }
} catch {
  // Ignored if runtime unavailable
}
