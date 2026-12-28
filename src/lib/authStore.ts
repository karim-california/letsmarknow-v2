import { useEffect, useSyncExternalStore } from "react";
import { api, ApiError } from "./apiClient";

export const AUTH_STORAGE_KEY = "lmn_auth_session_v1";

export interface AuthSession {
  account_id: string;
  email: string;
  name?: string;
  avatar_url?: string;
  default_organization_id: string;
  access_token: string;
  expires_in?: number;
  auth_provider?: string;
  has_password?: boolean;
}

interface AuthResponseEnvelope<T> {
  data: T;
}

/**
 * Laravel auth payload (POST /api/v1/auth/signup|signin|google):
 * { data: { user, organization, access_token, token_type } }
 * Ids are integers on the server; they are coerced to strings here so the
 * rest of the extension keeps one id type.
 */
interface LaravelAuthData {
  user?: {
    id: string | number;
    email: string;
    name?: string;
    avatar_url?: string;
  };
  organization?: { id: string | number } | null;
  access_token: string;
  token_type?: string;
  // Legacy Fastify shape, tolerated so an old payload cannot crash sign-in.
  account_id?: string | number;
  default_organization_id?: string | number;
  expires_in?: number;
}

interface AccountData {
  id: string;
  email: string;
  name?: string;
  avatar_url?: string;
  email_verified: boolean;
  auth_provider?: string;
  has_password?: boolean;
  created_at: string;
}

function sessionFromLaravelAuth(
  data: LaravelAuthData,
  fallback: { email?: string; name?: string; authProvider?: string } = {}
): AuthSession {
  const accountId = data.user?.id ?? data.account_id;
  const organizationId = data.organization?.id ?? data.default_organization_id;
  if (accountId === undefined || !data.access_token) {
    throw new Error("Unexpected sign-in response from the server. Please try again.");
  }
  const email = data.user?.email || fallback.email || "";
  return {
    account_id: String(accountId),
    email,
    name: data.user?.name || fallback.name || (email ? email.split("@")[0] : undefined),
    avatar_url: data.user?.avatar_url,
    default_organization_id: organizationId !== undefined && organizationId !== null ? String(organizationId) : "",
    access_token: data.access_token,
    expires_in: data.expires_in,
    auth_provider: fallback.authProvider,
    has_password: fallback.authProvider === "google" ? false : true,
  };
}

// In-memory auth cache with subscriber notification
let currentSession: AuthSession | null = null;
const subscribers = new Set<() => void>();

function notifySubscribers() {
  subscribers.forEach((callback) => callback());
}

function isSameAuthSession(a: AuthSession | null, b: AuthSession | null): boolean {
  if (a === b) return true;
  if (!a || !b) return false;
  return (
    a.account_id === b.account_id &&
    a.access_token === b.access_token &&
    a.email === b.email &&
    a.default_organization_id === b.default_organization_id
  );
}

function applySessionToApi(session: AuthSession | null): void {
  api.setAccessToken(session?.access_token);
  api.setActiveOrgId(session?.default_organization_id || undefined);
}

export function isTokenExpired(token?: string, bufferSeconds: number = 30): boolean {
  if (!token) return true;
  try {
    const parts = token.split(".");
    // Sanctum tokens are opaque ("id|hash"), not JWTs: no client-side expiry.
    // A revoked/expired token surfaces as a 401, which clears the session.
    if (parts.length !== 3) return false;
    const base64 = parts[1].replace(/-/g, "+").replace(/_/g, "/");
    const jsonStr = decodeURIComponent(
      atob(base64)
        .split("")
        .map((c) => "%" + ("00" + c.charCodeAt(0).toString(16)).slice(-2))
        .join("")
    );
    const payload = JSON.parse(jsonStr);
    if (!payload.exp) return false;
    return Date.now() >= payload.exp * 1000 - bufferSeconds * 1000;
  } catch {
    return false;
  }
}

// Same-origin tab sync only (BroadcastChannel + storage events). Sessions
// are never broadcast with postMessage("*") and never accepted from
// arbitrary window messages: any page could otherwise inject or steal one.
let authChannel: BroadcastChannel | null = null;
if (typeof window !== "undefined" && typeof BroadcastChannel !== "undefined") {
  try {
    authChannel = new BroadcastChannel("lmn_auth_channel");
    authChannel.onmessage = (event) => {
      if (event.data?.type === "SESSION_SYNC") {
        const next = (event.data.session as AuthSession | null) || null;
        if (isSameAuthSession(next, currentSession)) return;
        currentSession = next;
        applySessionToApi(next);
        notifySubscribers();
      }
    };
  } catch {
    // BroadcastChannel unsupported or blocked
  }
}

if (typeof window !== "undefined") {
  window.addEventListener("storage", (event) => {
    if (event.key === AUTH_STORAGE_KEY) {
      try {
        const next = event.newValue ? (JSON.parse(event.newValue) as AuthSession) : null;
        if (isSameAuthSession(next, currentSession)) return;
        currentSession = next;
        applySessionToApi(next);
        notifySubscribers();
      } catch {
        // ignore
      }
    }
  });
}

// Extension surfaces (popup / sidepanel / app tab) sync through
// chrome.storage.local, which is only readable inside the extension.
if (typeof chrome !== "undefined" && chrome?.storage?.onChanged?.addListener) {
  try {
    chrome.storage.onChanged.addListener((changes, area) => {
      if (area !== "local" || !changes[AUTH_STORAGE_KEY]) return;
      const next = (changes[AUTH_STORAGE_KEY].newValue as AuthSession | undefined) || null;
      if (isSameAuthSession(next, currentSession)) return;
      currentSession = next;
      applySessionToApi(next);
      // Keep this surface's localStorage mirror in step without re-writing
      // chrome.storage (which would loop back through onChanged).
      try {
        if (typeof window !== "undefined" && window.localStorage) {
          if (next) window.localStorage.setItem(AUTH_STORAGE_KEY, JSON.stringify(next));
          else window.localStorage.removeItem(AUTH_STORAGE_KEY);
        }
      } catch {
        // ignore
      }
      notifySubscribers();
    });
  } catch {
    // ignore
  }
}

// A 401 from the Laravel API means the Sanctum token is dead: drop the
// stored session so the UI falls back to local-first / sign-in state.
api.setUnauthorizedHandler(() => {
  if (currentSession) {
    setStoredAuth(null);
  }
});

/**
 * Deprecated: sessions used to be passed between extension and web via a
 * `#auth_sync=` URL fragment. Tokens in URLs leak into history/logs, so
 * they are no longer ingested. Any leftover parameter is stripped from
 * the address bar and ignored. Session sync now happens through
 * chrome.storage.local (extension) and same-origin storage events (web).
 */
export function ingestUrlAuthSync(): AuthSession | null {
  if (typeof window === "undefined" || !window.location) return null;
  try {
    if (window.location.hash.includes("auth_sync=") || window.location.search.includes("auth_sync=")) {
      let cleanSearch = window.location.search.replace(/[?&]auth_sync=[^&]+/, "");
      if (cleanSearch.startsWith("&")) cleanSearch = `?${cleanSearch.slice(1)}`;
      let cleanHash = window.location.hash.replace(/[#&]auth_sync=[^&]+/, "");
      if (cleanHash.startsWith("&")) cleanHash = `#${cleanHash.slice(1)}`;
      if (cleanHash === "#") cleanHash = "";
      window.history?.replaceState(null, "", `${window.location.pathname}${cleanSearch}${cleanHash}`);
    }
  } catch {
    // ignore history update failures
  }
  return null;
}

export function getStoredAuth(): AuthSession | null {
  if (currentSession) return currentSession;
  if (typeof window === "undefined" || !window.localStorage) return null;

  try {
    const raw = window.localStorage.getItem(AUTH_STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as AuthSession;
    if (parsed && typeof parsed.access_token === "string" && parsed.account_id != null) {
      parsed.account_id = String(parsed.account_id);
      if (parsed.default_organization_id != null) {
        parsed.default_organization_id = String(parsed.default_organization_id);
      }
      currentSession = parsed;
      applySessionToApi(parsed);
      return parsed;
    }
  } catch {
    // Malformed storage
  }
  return null;
}

export function setStoredAuth(session: AuthSession | null): void {
  if (session && isSameAuthSession(session, currentSession)) {
    return;
  }
  const hadSession = currentSession !== null;
  currentSession = session;
  applySessionToApi(session);

  if (typeof window !== "undefined" && window.localStorage) {
    try {
      if (session) {
        window.localStorage.setItem(AUTH_STORAGE_KEY, JSON.stringify(session));
      } else {
        window.localStorage.removeItem(AUTH_STORAGE_KEY);
      }
    } catch {
      // ignore
    }
  }

  // Persist in extension storage so popup/sidepanel/app share the session.
  if (typeof chrome !== "undefined" && chrome?.storage?.local) {
    try {
      if (session) {
        chrome.storage.local.set({ [AUTH_STORAGE_KEY]: session });
      } else {
        chrome.storage.local.remove([AUTH_STORAGE_KEY]);
      }
    } catch {
      // ignore
    }
  }

  // Synchronize same-origin tabs using BroadcastChannel.
  if (authChannel && (session || hadSession)) {
    try {
      authChannel.postMessage({ type: "SESSION_SYNC", session });
    } catch {
      // ignore
    }
  }

  if (session || hadSession) {
    notifySubscribers();
  }
}

/**
 * Restores a session from local storage only (in-memory, localStorage,
 * then chrome.storage.local). There is no refresh-cookie auto-login on
 * the Laravel server; without a stored Sanctum token the user signs in.
 */
export async function attemptAutoLogin(): Promise<AuthSession | null> {
  if (currentSession && !isTokenExpired(currentSession.access_token)) {
    return currentSession;
  }

  const stored = getStoredAuth();
  if (stored && !isTokenExpired(stored.access_token)) {
    return stored;
  }

  if (typeof chrome !== "undefined" && chrome?.storage?.local) {
    try {
      const extSession = await new Promise<AuthSession | null>((resolve) => {
        chrome.storage.local.get([AUTH_STORAGE_KEY], (res) => {
          resolve((res?.[AUTH_STORAGE_KEY] as AuthSession) || null);
        });
      });
      if (extSession?.access_token && !isTokenExpired(extSession.access_token)) {
        extSession.account_id = String(extSession.account_id);
        if (extSession.default_organization_id != null) {
          extSession.default_organization_id = String(extSession.default_organization_id);
        }
        setStoredAuth(extSession);
        return extSession;
      }
    } catch {
      // ignore
    }
  }

  return currentSession || stored || null;
}

// Initialize on file import
if (typeof window !== "undefined") {
  ingestUrlAuthSync();
  getStoredAuth();
}

export async function signupUser(params: {
  email: string;
  password: string;
  name?: string;
}): Promise<AuthSession> {
  const name = params.name?.trim() || params.email.split("@")[0];
  const res = await api.post<AuthResponseEnvelope<LaravelAuthData>>("/auth/signup", {
    name,
    email: params.email,
    password: params.password,
    password_confirmation: params.password,
  });

  const session = sessionFromLaravelAuth(res.data, { email: params.email, name });
  setStoredAuth(session);
  return session;
}

export async function signinUser(params: {
  email: string;
  password: string;
}): Promise<AuthSession> {
  const res = await api.post<AuthResponseEnvelope<LaravelAuthData>>("/auth/signin", {
    email: params.email,
    password: params.password,
  });

  const session = sessionFromLaravelAuth(res.data, { email: params.email });
  setStoredAuth(session);
  return session;
}

export async function signoutUser(): Promise<void> {
  try {
    await api.post("/auth/signout");
  } catch {
    // Ignore network error on signout; local session is cleared regardless.
  } finally {
    setStoredAuth(null);
  }
}

export async function fetchCurrentAccount(): Promise<AccountData> {
  // Laravel: GET /api/v1/user -> { data: user }
  const res = await api.get<AuthResponseEnvelope<Record<string, unknown>>>("/user");
  const user = res.data || {};
  const account: AccountData = {
    id: String(user.id ?? currentSession?.account_id ?? ""),
    email: (user.email as string) || currentSession?.email || "",
    name: user.name as string | undefined,
    avatar_url: user.avatar_url as string | undefined,
    email_verified: Boolean(user.email_verified_at ?? user.email_verified),
    auth_provider: user.auth_provider as string | undefined,
    has_password: user.has_password as boolean | undefined,
    created_at: (user.created_at as string) || "",
  };
  if (currentSession) {
    setStoredAuth({
      ...currentSession,
      email: account.email || currentSession.email,
      name: account.name || currentSession.name,
      avatar_url: account.avatar_url || currentSession.avatar_url,
      auth_provider: account.auth_provider || currentSession.auth_provider,
      has_password: account.has_password ?? currentSession.has_password,
    });
  }
  return account;
}

export async function updateCurrentAccount(params: {
  name?: string;
  avatar_url?: string;
}): Promise<AccountData> {
  const res = await api.patch<AuthResponseEnvelope<Record<string, unknown>>>("/account", params);
  const user = res.data || {};
  if (currentSession) {
    setStoredAuth({
      ...currentSession,
      name: (user.name as string) || params.name || currentSession.name,
      avatar_url: (user.avatar_url as string) || currentSession.avatar_url,
    });
  }
  return {
    id: String(user.id ?? currentSession?.account_id ?? ""),
    email: (user.email as string) || currentSession?.email || "",
    name: (user.name as string) || params.name,
    avatar_url: user.avatar_url as string | undefined,
    email_verified: Boolean(user.email_verified_at ?? user.email_verified),
    auth_provider: user.auth_provider as string | undefined,
    has_password: user.has_password as boolean | undefined,
    created_at: (user.created_at as string) || "",
  };
}

export interface GoogleAuthParams {
  /** Google ID token (JWT credential from Google Identity Services). */
  credential?: string;
  /** Alias for credential. Must be an ID token, not an OAuth access token. */
  id_token?: string;
  /** Deprecated alias; only accepted when it is a JWT ID token. */
  token?: string;
}

function isJwt(value: string): boolean {
  return value.split(".").length === 3;
}

/**
 * Obtains a real Google ID token on the web via Google Identity Services
 * (google.accounts.id). Rejects with an honest message when the prompt
 * cannot be shown; there is no email-only fallback.
 */
export async function launchGoogleWebAuth(clientId: string): Promise<string> {
  if (typeof window === "undefined") {
    throw new Error("Web Google auth is only available in browser environments.");
  }

  if (!(window as any).google?.accounts?.id) {
    await new Promise<void>((resolve, reject) => {
      const existing = document.querySelector<HTMLScriptElement>(
        'script[src="https://accounts.google.com/gsi/client"]'
      );
      if (existing) {
        if ((window as any).google?.accounts?.id) return resolve();
        existing.addEventListener("load", () => resolve(), { once: true });
        existing.addEventListener(
          "error",
          () => reject(new Error("Failed to load Google Identity Services script")),
          { once: true }
        );
        return;
      }
      const script = document.createElement("script");
      script.src = "https://accounts.google.com/gsi/client";
      script.async = true;
      script.defer = true;
      script.onload = () => resolve();
      script.onerror = () =>
        reject(new Error("Unable to load Google Identity Services. Check adblockers or network."));
      document.head.appendChild(script);
    });
  }

  const google = (window as any).google;
  if (!google?.accounts?.id) {
    throw new Error("Google Identity Services is not available.");
  }

  return new Promise<string>((resolve, reject) => {
    let settled = false;
    const done = (fn: () => void) => {
      if (!settled) {
        settled = true;
        fn();
      }
    };
    try {
      google.accounts.id.initialize({
        client_id: clientId,
        callback: (res: any) => {
          if (res?.credential) {
            done(() => resolve(res.credential));
          } else {
            done(() => reject(new Error("No ID token returned from Google.")));
          }
        },
      });
      google.accounts.id.prompt((notification: any) => {
        if (notification?.isNotDisplayed?.() || notification?.isSkippedMoment?.()) {
          done(() =>
            reject(
              new Error(
                "Google sign-in prompt could not be shown. Please use email and password instead."
              )
            )
          );
        }
      });
    } catch (err) {
      done(() => reject(err));
    }
  });
}

/** Obtains a Google ID token inside the extension via chrome.identity. */
async function launchGoogleExtensionAuth(clientId: string): Promise<string> {
  const redirectUri = chrome.identity.getRedirectURL("oauth2");
  const nonce = Math.random().toString(36).slice(2) + Date.now().toString(36);
  const authUrl =
    `https://accounts.google.com/o/oauth2/v2/auth?client_id=${encodeURIComponent(clientId)}` +
    `&response_type=id_token&redirect_uri=${encodeURIComponent(redirectUri)}` +
    `&scope=${encodeURIComponent("openid email profile")}&nonce=${encodeURIComponent(nonce)}`;

  const responseUrl = await new Promise<string>((resolve, reject) => {
    chrome.identity.launchWebAuthFlow({ url: authUrl, interactive: true }, (redirectResponse) => {
      if (chrome.runtime.lastError || !redirectResponse) {
        reject(
          new Error(
            chrome.runtime.lastError?.message || "Google sign-in was cancelled or failed."
          )
        );
      } else {
        resolve(redirectResponse);
      }
    });
  });

  const fragment = responseUrl.includes("#")
    ? responseUrl.split("#")[1]
    : responseUrl.split("?")[1] || "";
  const urlParams = new URLSearchParams(fragment);
  const error = urlParams.get("error");
  if (error) {
    throw new Error(`Google OAuth: ${urlParams.get("error_description") || error}`);
  }
  const idToken = urlParams.get("id_token");
  if (!idToken) {
    throw new Error("No ID token returned from Google.");
  }
  return idToken;
}

/**
 * Google sign-in is only possible with a real Google ID token, verified
 * by the server at POST /api/v1/auth/google { id_token }. Typing an
 * email address never creates a session.
 */
export async function signInWithGoogle(params?: GoogleAuthParams): Promise<AuthSession> {
  let idToken = params?.credential || params?.id_token || undefined;
  if (!idToken && params?.token) {
    if (!isJwt(params.token)) {
      throw new Error(
        "Google sign-in requires a Google ID token. Please use the Google sign-in button, or sign in with email and password."
      );
    }
    idToken = params.token;
  }

  if (!idToken) {
    const clientId = import.meta.env.VITE_GOOGLE_CLIENT_ID;
    if (!clientId) {
      throw new Error(
        "Google sign-in is not configured (missing VITE_GOOGLE_CLIENT_ID). Please sign in with email and password."
      );
    }
    if (typeof chrome !== "undefined" && chrome?.identity?.launchWebAuthFlow) {
      idToken = await launchGoogleExtensionAuth(clientId);
    } else if (typeof window !== "undefined") {
      idToken = await launchGoogleWebAuth(clientId);
    } else {
      throw new Error("Google sign-in is not available in this environment.");
    }
  }

  let res: AuthResponseEnvelope<LaravelAuthData>;
  try {
    res = await api.post<AuthResponseEnvelope<LaravelAuthData>>("/auth/google", {
      id_token: idToken,
    });
  } catch (err) {
    if (err instanceof ApiError && err.statusCode === 503) {
      throw new Error(
        "Google sign-in is not available on the server yet. Please sign in with email and password."
      );
    }
    throw err;
  }

  const session = sessionFromLaravelAuth(res.data, { authProvider: "google" });
  setStoredAuth(session);
  return session;
}

export function useAuth() {
  const session = useSyncExternalStore(
    (callback) => {
      subscribers.add(callback);
      return () => subscribers.delete(callback);
    },
    () => getStoredAuth(),
    () => null
  );

  useEffect(() => {
    if (!session) {
      attemptAutoLogin().catch(() => {});
    }
  }, [session]);

  return {
    session,
    isAuthenticated: Boolean(session && session.access_token),
    account: session,
    signin: signinUser,
    signup: signupUser,
    signInWithGoogle,
    signout: signoutUser,
    refreshProfile: fetchCurrentAccount,
    updateProfile: updateCurrentAccount,
    attemptAutoLogin,
  };
}
