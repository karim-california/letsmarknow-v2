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

type UnauthorizedHandler = () => void;

class ApiClient {
  private baseUrl: string;
  private activeOrgId?: string;
  private accessToken?: string;
  private onUnauthorized?: UnauthorizedHandler;

  constructor() {
    this.baseUrl = (import.meta.env.VITE_API_URL || DEFAULT_API_URL).replace(/\/+$/, "");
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

  public async request<T>(
    endpoint: string,
    options: RequestInit & { idempotencyKey?: string } = {}
  ): Promise<T> {
    const url = endpoint.startsWith("http")
      ? endpoint
      : `${this.baseUrl}${endpoint.startsWith("/") ? "" : "/"}${endpoint}`;

    const headers = new Headers(options.headers || {});
    if (!headers.has("Content-Type")) {
      headers.set("Content-Type", "application/json");
    }
    headers.set("Accept", "application/json");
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

    const response = await fetch(url, {
      ...options,
      headers,
      // Bearer-token auth only; never send cookies to the Laravel API.
      credentials: "omit",
    });

    if (!response.ok) {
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
        error?: ApiErrorPayload;
        message?: string;
        errors?: Record<string, string[]>;
      } = {};
      try {
        errorData = await response.json();
      } catch {
        // Fallback for non-JSON error
      }

      if (errorData.error) {
        throw new ApiError(response.status, errorData.error);
      }

      // Laravel shape: { message, errors: { field: [msg, ...] } }
      const firstField = errorData.errors ? Object.keys(errorData.errors)[0] : undefined;
      const firstFieldMessage = firstField ? errorData.errors?.[firstField]?.[0] : undefined;
      throw new ApiError(response.status, {
        code:
          response.status === 401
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

    // For 204 No Content
    if (response.status === 204) {
      return {} as T;
    }

    return response.json() as Promise<T>;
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
