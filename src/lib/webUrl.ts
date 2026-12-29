/**
 * Single source of truth for the LetsMarkNow web origin.
 *
 * Production default is the live site. Override at build time with
 * VITE_WEB_URL for local development, e.g.
 * VITE_WEB_URL=http://localhost:5173 (see .env.example).
 */
export const DEFAULT_WEB_URL = "https://letsmarknow.riseup-asia.co";

export function resolveWebUrl(envUrl: string | undefined): string {
  const fromEnv = envUrl?.trim();
  return (fromEnv || DEFAULT_WEB_URL).replace(/\/+$/, "");
}

export const WEB_URL = resolveWebUrl(import.meta.env?.VITE_WEB_URL as string | undefined);

/** Absolute web URL for a path such as "/web/account". */
export function webUrl(path: string): string {
  return `${WEB_URL}${path.startsWith("/") ? "" : "/"}${path}`;
}

/**
 * Origin to use when building share/invite links.
 * On a normal http(s) web page, links point back to that same origin
 * (so a dev server links to itself). Inside the extension
 * (chrome-extension: pages) there is no web origin, so links use the
 * production web URL.
 */
export function resolveLinkOrigin(
  location: { protocol: string; origin: string } | undefined =
    typeof window !== "undefined" ? window.location : undefined
): string {
  if (
    location &&
    (location.protocol === "http:" || location.protocol === "https:") &&
    location.origin.startsWith("http")
  ) {
    return location.origin.replace(/\/+$/, "");
  }
  return WEB_URL;
}

/** True for a stored legacy local-dev web URL that must be migrated. */
export function isLegacyLocalWebUrl(url: string | undefined): boolean {
  if (!url) return false;
  try {
    const host = new URL(url).hostname;
    return host === "localhost" || host === "127.0.0.1";
  } catch {
    return false;
  }
}
