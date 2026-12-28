import { describe, it, expect, beforeEach, vi } from "vitest";
import {
  AUTH_STORAGE_KEY,
  getStoredAuth,
  ingestUrlAuthSync,
  setStoredAuth,
  signInWithGoogle,
  signupUser,
  signinUser,
  signoutUser,
  type AuthSession,
} from "./authStore";
import { api, ApiError } from "./apiClient";

describe("authStore", () => {
  beforeEach(() => {
    localStorage.clear();
    setStoredAuth(null);
    vi.restoreAllMocks();
  });

  const mockSession: AuthSession = {
    account_id: "42",
    email: "test@letsmarknow.com",
    name: "Test User",
    default_organization_id: "7",
    access_token: "1|sanctum-token",
  };

  // Laravel payload: { data: { user, organization, access_token } } with int ids.
  const laravelAuthData = {
    user: { id: 42, name: "Test User", email: "test@letsmarknow.com" },
    organization: { id: 7, name: "Test User's Workspace" },
    access_token: "1|sanctum-token",
    token_type: "Bearer",
  };

  it("stores and retrieves auth session from localStorage", () => {
    expect(getStoredAuth()).toBeNull();

    setStoredAuth(mockSession);
    const retrieved = getStoredAuth();

    expect(retrieved).toEqual(mockSession);
    expect(localStorage.getItem(AUTH_STORAGE_KEY)).toContain('"account_id":"42"');
  });

  it("clears auth session and resets apiClient on null", () => {
    setStoredAuth(mockSession);
    expect(getStoredAuth()).not.toBeNull();

    setStoredAuth(null);
    expect(getStoredAuth()).toBeNull();
    expect(localStorage.getItem(AUTH_STORAGE_KEY)).toBeNull();
  });

  it("signupUser posts password_confirmation and maps the Laravel shape", async () => {
    const post = vi.spyOn(api, "post").mockResolvedValueOnce({ data: laravelAuthData });

    const session = await signupUser({
      name: "New User",
      email: "new@example.com",
      password: "Password123!",
    });

    expect(post).toHaveBeenCalledWith("/auth/signup", {
      name: "New User",
      email: "new@example.com",
      password: "Password123!",
      password_confirmation: "Password123!",
    });
    expect(session.account_id).toBe("42");
    expect(session.default_organization_id).toBe("7");
    expect(session.email).toBe("test@letsmarknow.com");
    expect(getStoredAuth()?.access_token).toBe("1|sanctum-token");
  });

  it("signinUser maps the Laravel shape and saves session", async () => {
    const post = vi.spyOn(api, "post").mockResolvedValueOnce({ data: laravelAuthData });

    const session = await signinUser({
      email: "test@letsmarknow.com",
      password: "Password123!",
    });

    expect(post).toHaveBeenCalledWith("/auth/signin", {
      email: "test@letsmarknow.com",
      password: "Password123!",
    });
    expect(session.account_id).toBe("42");
    expect(getStoredAuth()?.access_token).toBe("1|sanctum-token");
  });

  it("signoutUser clears stored session", async () => {
    setStoredAuth(mockSession);
    vi.spyOn(api, "post").mockResolvedValueOnce({ data: { signed_out: true } });

    await signoutUser();

    expect(getStoredAuth()).toBeNull();
  });

  it("signInWithGoogle sends only a real ID token to /auth/google", async () => {
    const post = vi.spyOn(api, "post").mockResolvedValueOnce({ data: laravelAuthData });

    const session = await signInWithGoogle({ credential: "aaa.bbb.ccc" });

    expect(post).toHaveBeenCalledWith("/auth/google", { id_token: "aaa.bbb.ccc" });
    expect(session.auth_provider).toBe("google");
    expect(getStoredAuth()?.account_id).toBe("42");
  });

  it("signInWithGoogle rejects a non-JWT token instead of minting a session from an email", async () => {
    const post = vi.spyOn(api, "post");

    await expect(
      signInWithGoogle({ token: "someone@gmail.com" } as never)
    ).rejects.toThrow(/ID token/);
    expect(post).not.toHaveBeenCalled();
    expect(getStoredAuth()).toBeNull();
  });

  it("signInWithGoogle surfaces an honest error when the server has Google disabled (503)", async () => {
    vi.spyOn(api, "post").mockRejectedValueOnce(
      new ApiError(503, { code: "HTTP_503", message: "Google auth not configured" })
    );

    await expect(signInWithGoogle({ credential: "aaa.bbb.ccc" })).rejects.toThrow(
      /not available on the server yet/
    );
    expect(getStoredAuth()).toBeNull();
  });

  it("does not ingest a session from a #auth_sync= URL fragment", () => {
    const payload = encodeURIComponent(JSON.stringify(mockSession));
    window.history.replaceState(null, "", `/#auth_sync=${payload}`);

    expect(ingestUrlAuthSync()).toBeNull();
    expect(getStoredAuth()).toBeNull();
    expect(window.location.hash).not.toContain("auth_sync");
  });
});
