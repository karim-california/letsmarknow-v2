import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { api, ApiError, DEFAULT_API_URL, resolveApiBaseUrl } from "./apiClient";

function jsonResponse(status: number, body: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    statusText: "",
    json: async () => body,
  } as Response;
}

describe("apiClient (Laravel)", () => {
  const originalBase = api.getBaseUrl();

  beforeEach(() => {
    api.setBaseUrl(DEFAULT_API_URL);
    api.setAccessToken(undefined);
    api.setActiveOrgId(undefined);
    api.setUnauthorizedHandler(undefined);
    vi.restoreAllMocks();
  });

  afterEach(() => {
    api.setBaseUrl(originalBase);
  });

  it("defaults to the production Laravel API base", () => {
    expect(DEFAULT_API_URL).toBe("https://letsmarknow.riseup-asia.co/api/v1");
    expect(api.getBaseUrl()).toBe("https://letsmarknow.riseup-asia.co/api/v1");
  });

  it("resolveApiBaseUrl prefers VITE_API_URL, then same-origin on /web, else production", () => {
    expect(
      resolveApiBaseUrl("/api/v1", { protocol: "chrome-extension:", pathname: "/app.html" })
    ).toBe("/api/v1");
    expect(
      resolveApiBaseUrl("http://localhost:8000/api/v1/", {
        protocol: "https:",
        pathname: "/web/login",
      })
    ).toBe("http://localhost:8000/api/v1");
    // Laravel-served old web UI without a build-time env var.
    expect(
      resolveApiBaseUrl(undefined, { protocol: "https:", pathname: "/web/app" })
    ).toBe("/api/v1");
    expect(resolveApiBaseUrl("", { protocol: "http:", pathname: "/web" })).toBe("/api/v1");
    // Extension pages keep the absolute production default.
    expect(
      resolveApiBaseUrl(undefined, { protocol: "chrome-extension:", pathname: "/web/app" })
    ).toBe(DEFAULT_API_URL);
    expect(
      resolveApiBaseUrl(undefined, { protocol: "https:", pathname: "/" })
    ).toBe(DEFAULT_API_URL);
    expect(resolveApiBaseUrl(undefined, undefined)).toBe(DEFAULT_API_URL);
  });

  it("sends Bearer token and X-Organization-Id, without cookies", async () => {
    api.setAccessToken("1|sanctum-token");
    api.setActiveOrgId("7");
    const fetchMock = vi
      .spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(jsonResponse(200, { data: [] }));

    await api.get("/spaces");

    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe("https://letsmarknow.riseup-asia.co/api/v1/spaces");
    expect(init.credentials).toBe("omit");
    const headers = init.headers as Headers;
    expect(headers.get("Authorization")).toBe("Bearer 1|sanctum-token");
    expect(headers.get("X-Organization-Id")).toBe("7");
  });

  it("on 401 clears the token, notifies the handler, and never calls a refresh endpoint", async () => {
    api.setAccessToken("1|dead-token");
    api.setActiveOrgId("7");
    const onUnauthorized = vi.fn();
    api.setUnauthorizedHandler(onUnauthorized);
    const fetchMock = vi
      .spyOn(globalThis, "fetch")
      .mockResolvedValueOnce(jsonResponse(401, { message: "Unauthenticated." }));

    await expect(api.get("/spaces")).rejects.toMatchObject({
      statusCode: 401,
      code: "UNAUTHENTICATED",
    });

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(String(fetchMock.mock.calls[0][0])).not.toContain("/auth/");
    expect(onUnauthorized).toHaveBeenCalledTimes(1);

    // Token is gone: the next request carries no Authorization header.
    fetchMock.mockResolvedValueOnce(jsonResponse(200, { data: [] }));
    await api.get("/spaces");
    const headers = (fetchMock.mock.calls[1][1] as RequestInit).headers as Headers;
    expect(headers.get("Authorization")).toBeNull();
    expect(headers.get("X-Organization-Id")).toBeNull();
  });

  it("maps Laravel validation errors ({message, errors}) onto ApiError", async () => {
    vi.spyOn(globalThis, "fetch").mockResolvedValueOnce(
      jsonResponse(422, {
        message: "The email has already been taken.",
        errors: { email: ["The email has already been taken."] },
      })
    );

    const err = await api
      .post("/auth/signup", { email: "a@b.co" })
      .catch((e: unknown) => e);

    expect(err).toBeInstanceOf(ApiError);
    expect((err as ApiError).statusCode).toBe(422);
    expect((err as ApiError).code).toBe("VALIDATION_ERROR");
    expect((err as ApiError).field).toBe("email");
    expect((err as ApiError).message).toContain("already been taken");
  });

  it("checkHealth hits {base}/health", async () => {
    const fetchMock = vi.spyOn(globalThis, "fetch").mockResolvedValueOnce(
      jsonResponse(200, {
        status: "ok",
        version: "0.1.0",
        timestamp: "2026-12-28T00:00:00+00:00",
        environment: "production",
        services: { database: "ok", cache: "file" },
      })
    );

    const health = await api.checkHealth();

    expect(health.status).toBe("ok");
    expect(fetchMock.mock.calls[0][0]).toBe(
      "https://letsmarknow.riseup-asia.co/api/v1/health"
    );
  });
});
