export interface ApiErrorPayload {
  code: string;
  message: string;
  field?: string;
  details?: Record<string, unknown>;
  request_id?: string;
  doc_url?: string;
}

export class ApiError extends Error {
  public readonly code: string;
  public readonly statusCode: number;
  public readonly field?: string;
  public readonly details?: Record<string, unknown>;
  public readonly requestId?: string;

  constructor(status: number, payload: ApiErrorPayload) {
    super(payload.message || `Request failed with status ${status}`);
    this.name = "ApiError";
    this.statusCode = status;
    this.code = payload.code || "UNKNOWN_ERROR";
    this.field = payload.field;
    this.details = payload.details;
    this.requestId = payload.request_id;
  }
}

export interface BackendHealthResponse {
  status: "ok" | string;
  version: string;
  timestamp: string;
  uptimeSeconds?: number;
  environment: string;
  services: {
    database: string;
    cache: string;
  };
}

/**
 * Laravel API base. Production default; override with VITE_API_URL for a
 * local Laravel server, e.g. VITE_API_URL=http://localhost:8000/api/v1
 * (see .env.example). Auth is a Sanctum Bearer token — there is no
 * refresh-cookie flow on the Laravel server.
 */
export const DEFAULT_API_URL = "https://letsmarknow.riseup-asia.co/api/v1";

/** Same-origin API base used when the old web UI is served by Laravel. */
export const SAME_ORIGIN_API_URL = "/api/v1";

/**
 * Resolve the API base:
 * 1. VITE_API_URL when set (deploy builds the web UI with /api/v1).
 * 2. Same-origin /api/v1 when running as the Laravel-served web UI
 *    (http(s) page under /web...), so a build without the env var still
 *    talks to the server that served it instead of production.
 * 3. The absolute production default otherwise — notably the extension
 *    (chrome-extension: pages), which has no same-origin API.
 */
export function resolveApiBaseUrl(
  envUrl: string | undefined,
  location: { protocol: string; pathname: string } | undefined =
    typeof window !== "undefined" ? window.location : undefined
): string {
  const fromEnv = envUrl?.trim();
  if (fromEnv) {
    return fromEnv.replace(/\/+$/, "");
  }
  if (
    location &&
    (location.protocol === "http:" || location.protocol === "https:") &&
    location.pathname.startsWith("/web")
  ) {
    return SAME_ORIGIN_API_URL;
  }
  return DEFAULT_API_URL;
}

type UnauthorizedHandler = () => void;

class ApiClient {
  private baseUrl: string;
  private activeOrgId?: string;
  private accessToken?: string;
  private onUnauthorized?: UnauthorizedHandler;

  constructor() {
    this.baseUrl = resolveApiBaseUrl(import.meta.env.VITE_API_URL);
  }

  public setBaseUrl(url: string): void {
    this.baseUrl = url.replace(/\/+$/, "");
  }

  public getBaseUrl(): string {
    return this.baseUrl;
  }

  public setActiveOrgId(orgId: string | undefined): void {
    this.activeOrgId = orgId;
  }

  public setAccessToken(token: string | undefined): void {
    this.accessToken = token;
  }

  /**
   * Registered by authStore so a 401 also clears the stored session.
   * Kept as a callback to avoid a circular import (authStore -> apiClient).
   */
  public setUnauthorizedHandler(handler: UnauthorizedHandler | undefined): void {
    this.onUnauthorized = handler;
  }

  private buildUrl(endpoint: string): string {
    return endpoint.startsWith("http")
      ? endpoint
      : `${this.baseUrl}${endpoint.startsWith("/") ? "" : "/"}${endpoint}`;
  }

  private buildHeaders(options: RequestInit & { idempotencyKey?: string }): Headers {
    const headers = new Headers(options.headers || {});
    if (!headers.has("Content-Type")) {
      headers.set("Content-Type", "application/json");
    }
    if (!headers.has("Accept")) {
      headers.set("Accept", "application/json");
    }
    headers.set("X-Client", "web/0.2.11");

    if (this.accessToken && !headers.has("Authorization")) {
      headers.set("Authorization", `Bearer ${this.accessToken}`);
    }

    if (this.activeOrgId && !headers.has("X-Organization-Id")) {
      headers.set("X-Organization-Id", this.activeOrgId);
    }

    if (options.idempotencyKey) {
      headers.set("Idempotency-Key", options.idempotencyKey);
    }
    return headers;
  }

  private async throwIfError(response: Response, endpoint: string): Promise<void> {
    if (response.ok) {
      return;
    }
    if (response.status === 401 && !endpoint.includes("/auth/")) {
      // Sanctum token is missing/revoked/expired and Laravel has no
      // refresh endpoint: drop the dead token and surface the error
      // so the UI can ask the user to sign in again.
      this.setAccessToken(undefined);
      this.setActiveOrgId(undefined);
      try {
        this.onUnauthorized?.();
      } catch {
        // Handler failures must not mask the original auth error.
      }
    }

    let errorData: {
      error?: ApiErrorPayload | string;
      message?: string;
      errors?: Record<string, string[]>;
    } = {};
    try {
      errorData = await response.json();
    } catch {
      // Fallback for non-JSON error
    }

    if (errorData.error && typeof errorData.error === "object") {
      throw new ApiError(response.status, errorData.error);
    }

    // Laravel shapes: { message, errors: { field: [msg, ...] } } and
    // { error: "provider_not_configured", message } (billing checkout).
    const firstField = errorData.errors ? Object.keys(errorData.errors)[0] : undefined;
    const firstFieldMessage = firstField ? errorData.errors?.[firstField]?.[0] : undefined;
    throw new ApiError(response.status, {
      code:
        typeof errorData.error === "string"
          ? errorData.error
          : response.status === 401
            ? "UNAUTHENTICATED"
            : response.status === 422
              ? "VALIDATION_ERROR"
              : `HTTP_${response.status}`,
      message:
        firstFieldMessage ||
        errorData.message ||
        response.statusText ||
        "Request failed",
      field: firstField,
      details: errorData.errors as Record<string, unknown> | undefined,
    });
  }

  public async request<T>(
    endpoint: string,
    options: RequestInit & { idempotencyKey?: string } = {}
  ): Promise<T> {
    const response = await fetch(this.buildUrl(endpoint), {
      ...options,
      headers: this.buildHeaders(options),
      // Bearer-token auth only; never send cookies to the Laravel API.
      credentials: "omit",
    });

    await this.throwIfError(response, endpoint);

    // For 204 No Content
    if (response.status === 204) {
      return {} as T;
    }

    return response.json() as Promise<T>;
  }

  /**
   * POST that returns a file instead of JSON (Laravel POST /export).
   * The Bearer token stays in the header; no token-in-URL download link.
   */
  public async downloadFile(
    endpoint: string,
    body?: unknown
  ): Promise<{ blob: Blob; filename: string | null }> {
    const options: RequestInit = {
      method: "POST",
      body: body ? JSON.stringify(body) : undefined,
      headers: { Accept: "*/*" },
    };
    const response = await fetch(this.buildUrl(endpoint), {
      ...options,
      headers: this.buildHeaders(options),
      credentials: "omit",
    });

    await this.throwIfError(response, endpoint);

    const disposition = response.headers.get("Content-Disposition") || "";
    const filenameMatch = disposition.match(/filename="?([^";]+)"?/i);
    return {
      blob: await response.blob(),
      filename: filenameMatch ? filenameMatch[1] : null,
    };
  }

  public get<T>(endpoint: string, headers?: HeadersInit): Promise<T> {
    return this.request<T>(endpoint, { method: "GET", headers });
  }

  public post<T>(
    endpoint: string,
    body?: unknown,
    options?: { idempotencyKey?: string; headers?: HeadersInit; signal?: AbortSignal }
  ): Promise<T> {
    return this.request<T>(endpoint, {
      method: "POST",
      body: body ? JSON.stringify(body) : undefined,
      headers: options?.headers,
      idempotencyKey: options?.idempotencyKey,
      signal: options?.signal,
    });
  }

  public patch<T>(
    endpoint: string,
    body?: unknown,
    headers?: HeadersInit
  ): Promise<T> {
    return this.request<T>(endpoint, {
      method: "PATCH",
      body: body ? JSON.stringify(body) : undefined,
      headers,
    });
  }

  public delete<T>(endpoint: string, headers?: HeadersInit): Promise<T> {
    return this.request<T>(endpoint, { method: "DELETE", headers });
  }

  public async checkHealth(): Promise<BackendHealthResponse> {
    // Laravel: GET {base}/health, e.g. https://letsmarknow.riseup-asia.co/api/v1/health
    return this.get<BackendHealthResponse>("/health");
  }
}

export const api = new ApiClient();
