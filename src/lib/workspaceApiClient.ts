import { api } from "./apiClient";

export interface BackendSpace {
  id: string;
  organization_id: string;
  name: string;
  slug: string;
  description: string | null;
  icon: string | null;
  color: string | null;
  position: number;
  is_starred: boolean;
  visibility: "private" | "org";
  collection_count: number;
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface BackendCollection {
  id: string;
  space_id: string;
  organization_id: string;
  name: string;
  slug: string | null;
  description: string | null;
  color: string;
  position: number;
  is_starred: boolean;
  default_view_mode: "list" | "grid" | "compact" | "mindmap" | "column";
  item_count_cache: number;
  group_count_cache: number;
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface BackendGroup {
  id: string;
  collection_id: string;
  space_id: string | null;
  organization_id: string;
  name: string;
  color: string;
  position: number;
  is_starred: boolean;
  is_hidden: boolean;
  item_count_cache: number;
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

interface Envelope<T> {
  data: T;
}

// ===================== SPACES =====================
export async function fetchBackendSpaces(): Promise<BackendSpace[]> {
  const res = await api.get<Envelope<BackendSpace[]>>("/spaces");
  return res.data;
}

export async function createBackendSpace(params: {
  name: string;
  description?: string;
  color?: string;
  icon?: string;
  visibility?: "private" | "org";
}): Promise<BackendSpace> {
  const res = await api.post<Envelope<BackendSpace>>("/spaces", params);
  return res.data;
}

export async function updateBackendSpace(
  spaceId: string,
  params: {
    name?: string;
    description?: string;
    color?: string;
    icon?: string;
    visibility?: "private" | "org";
  }
): Promise<BackendSpace> {
  const res = await api.patch<Envelope<BackendSpace>>(`/spaces/${spaceId}`, params);
  return res.data;
}

export async function deleteBackendSpace(spaceId: string): Promise<void> {
  await api.delete(`/spaces/${spaceId}`);
}

// ===================== COLLECTIONS =====================
export async function fetchBackendCollections(spaceId?: string): Promise<BackendCollection[]> {
  const url = spaceId ? `/collections?space_id=${spaceId}` : "/collections";
  const res = await api.get<Envelope<BackendCollection[]>>(url);
  return res.data;
}

export async function createBackendCollection(params: {
  spaceId: string;
  name: string;
  description?: string;
  color?: string;
  viewMode?: "list" | "grid" | "compact" | "mindmap" | "column";
}): Promise<BackendCollection> {
  const res = await api.post<Envelope<BackendCollection>>("/collections", {
    space_id: params.spaceId,
    name: params.name,
    description: params.description,
    color: params.color,
    view_mode: params.viewMode,
  });
  return res.data;
}

export async function updateBackendCollection(
  collectionId: string,
  params: {
    name?: string;
    description?: string;
    color?: string;
    isStarred?: boolean;
    viewMode?: "list" | "grid" | "compact" | "mindmap" | "column";
  }
): Promise<BackendCollection> {
  const res = await api.patch<Envelope<BackendCollection>>(`/collections/${collectionId}`, {
    name: params.name,
    description: params.description,
    color: params.color,
    is_starred: params.isStarred,
    view_mode: params.viewMode,
  });
  return res.data;
}

export async function moveBackendCollection(
  collectionId: string,
  toSpaceId: string
): Promise<BackendCollection> {
  const res = await api.post<Envelope<BackendCollection>>(`/collections/${collectionId}/move`, {
    to_space_id: toSpaceId,
  });
  return res.data;
}

export async function deleteBackendCollection(collectionId: string): Promise<void> {
  await api.delete(`/collections/${collectionId}`);
}

// ===================== GROUPS =====================
export async function fetchBackendGroups(collectionId: string): Promise<BackendGroup[]> {
  const res = await api.get<Envelope<BackendGroup[]>>(`/groups?collection_id=${collectionId}`);
  return res.data;
}

export async function createBackendGroup(params: {
  collectionId: string;
  name: string;
  color?: string;
}): Promise<BackendGroup> {
  const res = await api.post<Envelope<BackendGroup>>("/groups", {
    collection_id: params.collectionId,
    name: params.name,
    color: params.color,
  });
  return res.data;
}

export async function updateBackendGroup(
  groupId: string,
  params: {
    name?: string;
    color?: string;
    position?: number;
  }
): Promise<BackendGroup> {
  const res = await api.patch<Envelope<BackendGroup>>(`/groups/${groupId}`, params);
  return res.data;
}

export async function deleteBackendGroup(groupId: string): Promise<void> {
  await api.delete(`/groups/${groupId}`);
}

// ===================== ITEMS =====================
export interface BackendItem {
  id: string;
  collection_id: string;
  group_id: string | null;
  space_id: string | null;
  organization_id: string;
  title: string;
  url: string;
  domain: string;
  description: string | null;
  favicon_url: string | null;
  color: string;
  position: number;
  is_starred: boolean;
  source: string;
  deleted_at: string | null;
  created_at: string;
  updated_at: string;
}

export async function fetchBackendItems(options: {
  collectionId?: string;
  groupId?: string;
  includeGroups?: boolean;
  isStarred?: boolean;
  q?: string;
}): Promise<BackendItem[]> {
  const params = new URLSearchParams();
  if (options.collectionId) params.append("collection_id", options.collectionId);
  if (options.groupId) params.append("group_id", options.groupId);
  if (options.includeGroups) params.append("include_groups", "true");
  if (options.isStarred !== undefined) params.append("is_starred", String(options.isStarred));
  if (options.q) params.append("q", options.q);

  const res = await api.get<Envelope<BackendItem[]>>(`/items?${params.toString()}`);
  return res.data;
}

export async function createBackendItem(params: {
  collectionId?: string;
  groupId?: string;
  url: string;
  title?: string;
  description?: string;
  color?: string;
  source?: string;
}): Promise<BackendItem> {
  const res = await api.post<Envelope<BackendItem>>("/items", {
    collection_id: params.collectionId,
    group_id: params.groupId,
    url: params.url,
    title: params.title,
    description: params.description,
    color: params.color,
    source: params.source,
  });
  return res.data;
}

export async function updateBackendItem(
  itemId: string,
  params: {
    title?: string;
    url?: string;
    description?: string;
    color?: string;
    isStarred?: boolean;
    position?: number;
  }
): Promise<BackendItem> {
  const res = await api.patch<Envelope<BackendItem>>(`/items/${itemId}`, {
    title: params.title,
    url: params.url,
    description: params.description,
    color: params.color,
    is_starred: params.isStarred,
    position: params.position,
  });
  return res.data;
}

export async function moveBackendItem(
  itemId: string,
  params: {
    toCollectionId?: string;
    toGroupId?: string;
  }
): Promise<BackendItem> {
  const res = await api.post<Envelope<BackendItem>>(`/items/${itemId}/move`, {
    to_collection_id: params.toCollectionId,
    to_group_id: params.toGroupId,
  });
  return res.data;
}

export async function starBackendItem(itemId: string): Promise<void> {
  await api.post(`/items/${itemId}/star`, {});
}

export async function unstarBackendItem(itemId: string): Promise<void> {
  await api.post(`/items/${itemId}/unstar`, {});
}

export async function deleteBackendItem(itemId: string): Promise<void> {
  await api.delete(`/items/${itemId}`);
}

export async function restoreBackendItem(itemId: string): Promise<BackendItem> {
  const res = await api.post<Envelope<BackendItem>>(`/items/${itemId}/restore`, {});
  return res.data;
}

// ===================== SESSIONS SAVE =====================
export interface SessionSaveResult {
  destination: {
    kind: "new_collection" | "existing_collection" | "new_group" | "existing_group";
    collection_id?: string;
    group_id?: string | null;
  };
  items_created: number;
  items_skipped: number;
  items_failed: number;
  skipped: Array<{ url: string; reason: string }>;
  history_event_id: string;
  undo_token: string;
}

export interface SessionPreviewResult {
  would_create: number;
  would_skip: number;
  skipped: Array<{ url: string; reason: string }>;
  destination_resolved: {
    kind: string;
    name: string;
  };
  entitlement_blocking: boolean;
}

export async function saveSessionToBackend(payload: {
  destination: {
    kind: "new_collection" | "existing_collection" | "new_group" | "existing_group";
    space_id?: string;
    collection_id?: string;
    group_id?: string;
    name?: string;
    color?: string;
  };
  tabs: Array<{
    url: string;
    title?: string;
    favicon_data_url?: string;
    pinned?: boolean;
    active?: boolean;
    window_position?: number;
  }>;
  options?: {
    close_tabs_after_save?: boolean;
    exclude_pinned?: boolean;
    exclude_chrome_internal?: boolean;
    dedupe_within_session?: boolean;
    dedupe_against_collection?: boolean;
  };
  client?: {
    window_id?: number;
    extension_version?: string;
    browser?: string;
  };
}): Promise<SessionSaveResult> {
  const res = await api.post<Envelope<SessionSaveResult>>("/sessions/save", payload);
  return res.data;
}

export async function previewSessionSave(payload: {
  destination: {
    kind: "new_collection" | "existing_collection" | "new_group" | "existing_group";
    space_id?: string;
    collection_id?: string;
    group_id?: string;
    name?: string;
    color?: string;
  };
  tabs: Array<{
    url: string;
    title?: string;
    favicon_data_url?: string;
    pinned?: boolean;
    active?: boolean;
    window_position?: number;
  }>;
  options?: {
    close_tabs_after_save?: boolean;
    exclude_pinned?: boolean;
    exclude_chrome_internal?: boolean;
    dedupe_within_session?: boolean;
    dedupe_against_collection?: boolean;
  };
}): Promise<SessionPreviewResult> {
  const res = await api.post<Envelope<SessionPreviewResult>>("/sessions/save/preview", payload);
  return res.data;
}

// ===================== TAGS =====================
export interface BackendTag {
  id: string;
  organization_id: string;
  name: string;
  slug: string;
  color: string;
  usage_count: number;
  created_by: string | null;
  created_at: string;
  updated_at: string;
}

export interface TagSuggestion {
  id: string | null;
  name: string;
  color: string | null;
  match: "prefix" | "create_new";
}

export async function fetchBackendTags(options?: {
  q?: string;
  sort?: "name" | "-usage_count" | "-created_at";
  limit?: number;
}): Promise<BackendTag[]> {
  const params = new URLSearchParams();
  if (options?.q) params.append("q", options.q);
  if (options?.sort) params.append("sort", options.sort);
  if (options?.limit) params.append("limit", String(options.limit));

  const url = params.toString() ? `/tags?${params.toString()}` : "/tags";
  const res = await api.get<Envelope<BackendTag[]>>(url);
  return res.data;
}

export async function createBackendTag(params: {
  name: string;
  color?: string;
  description?: string;
}): Promise<BackendTag> {
  const res = await api.post<Envelope<BackendTag>>("/tags", params);
  return res.data;
}

export async function updateBackendTag(
  tagId: string,
  params: {
    name?: string;
    color?: string;
    description?: string;
  }
): Promise<BackendTag> {
  const res = await api.patch<Envelope<BackendTag>>(`/tags/${tagId}`, params);
  return res.data;
}

export async function deleteBackendTag(tagId: string): Promise<void> {
  await api.delete(`/tags/${tagId}`);
}

export async function suggestBackendTags(q: string, limit?: number): Promise<TagSuggestion[]> {
  const params = new URLSearchParams({ q });
  if (limit) params.append("limit", String(limit));
  const res = await api.get<Envelope<TagSuggestion[]>>(`/tags/suggest?${params.toString()}`);
  return res.data;
}

export async function setItemBackendTags(
  itemId: string,
  payload: {
    add?: string[];
    remove?: string[];
    create?: Array<{ name: string; color?: string }>;
  }
): Promise<{ item_id: string; tag_ids: string[] }> {
  const res = await api.post<Envelope<{ item_id: string; tag_ids: string[] }>>(
    `/items/${itemId}/tags`,
    payload
  );
  return res.data;
}

// ===================== BULK OPERATIONS (207 MULTI-STATUS) =====================
export interface BulkOperationInput {
  op: "create" | "update" | "move" | "delete" | "star" | "tag";
  id?: string;
  data?: Record<string, unknown>;
  if_match?: string;
}

export interface BulkResultItem {
  index: number;
  status: number;
  data?: unknown;
  error?: {
    code: string;
    message: string;
  };
}

export interface BulkItemsResponse {
  results: BulkResultItem[];
}

export async function executeBulkItems(
  operations: BulkOperationInput[],
  allOrNothing = false
): Promise<BulkItemsResponse> {
  const res = await api.post<Envelope<BulkItemsResponse>>("/bulk/items", {
    all_or_nothing: allOrNothing,
    operations,
  });
  return res.data;
}

// ===================== SEARCH =====================
export interface GlobalSearchResultItem {
  type: "item" | "collection" | "group" | "tag";
  id: string;
  title?: string;
  name?: string;
  url?: string;
  favicon_url?: string | null;
  collection?: { id: string; name: string; color: string } | null;
  score: number;
  highlight?: Record<string, string>;
}

export interface GlobalSearchResponse {
  data: GlobalSearchResultItem[];
  page: { next_cursor: string | null; has_more: boolean; limit: number };
  meta: {
    took_ms: number;
    parsed_query: {
      terms: string[];
      filters: Record<string, unknown>;
    };
  };
}

export interface QuickSearchResultItem {
  id: string;
  title: string;
  url: string;
  favicon_url: string | null;
  collection_name: string;
  score: number;
}

export interface SearchSuggestions {
  queries: string[];
  tags: Array<{ id: string; name: string }>;
  collections: Array<{ id: string; name: string }>;
  domains: string[];
}

export interface RecentSearchItem {
  q: string;
  last_used_at: string;
  results_count: number;
}

export async function searchGlobal(
  q: string,
  options?: { types?: string[]; limit?: number; highlight?: boolean }
): Promise<GlobalSearchResponse> {
  const params = new URLSearchParams({ q });
  if (options?.types) params.append("types", options.types.join(","));
  if (options?.limit) params.append("limit", String(options.limit));
  if (options?.highlight !== undefined) params.append("highlight", String(options.highlight));

  return api.get<GlobalSearchResponse>(`/search?${params.toString()}`);
}

export async function searchQuick(
  q: string,
  limit?: number
): Promise<QuickSearchResultItem[]> {
  const params = new URLSearchParams({ q });
  if (limit) params.append("limit", String(limit));

  const res = await api.get<Envelope<QuickSearchResultItem[]>>(`/search/quick?${params.toString()}`);
  return res.data;
}

export async function searchSuggest(
  q: string,
  limit?: number
): Promise<SearchSuggestions> {
  const params = new URLSearchParams({ q });
  if (limit) params.append("limit", String(limit));

  const res = await api.get<Envelope<SearchSuggestions>>(`/search/suggest?${params.toString()}`);
  return res.data;
}

export async function fetchRecentSearches(): Promise<RecentSearchItem[]> {
  const res = await api.get<Envelope<RecentSearchItem[]>>("/search/recent");
  return res.data;
}

export async function deleteRecentSearches(q?: string): Promise<void> {
  const url = q ? `/search/recent?q=${encodeURIComponent(q)}` : "/search/recent";
  await api.delete(url);
}

// ===================== IMPORT & EXPORT =====================
export interface ImportJobResponse {
  import_id: string;
  source?: string;
  status: "awaiting_upload" | "queued" | "running" | "succeeded" | "partial" | "failed" | "canceled";
  size_bytes?: number;
  sha256?: string;
  preview_url?: string;
  created_at?: string;
  finished_at?: string | null;
}

export interface ImportPreviewResponse {
  import_id: string;
  source: string;
  parsed_at: string;
  totals: {
    spaces: number;
    collections: number;
    groups: number;
    items: number;
    tags: number;
  };
  duplicates: {
    by_url_in_org: number;
    by_url_in_destination: number;
    by_canonical_url: number;
  };
  warnings: Array<{ code: string; count?: number; samples?: string[] }>;
  tree: Array<{
    kind: string;
    name: string;
    items: number;
    groups: number;
    sample_items?: Array<{ title: string; url: string }>;
  }>;
  expires_at?: string;
}

export interface ImportStatusResponse {
  import_id: string;
  status: string;
  phase?: string;
  progress?: { processed: number; total: number; percent: number };
  summary?: {
    spaces_created: number;
    collections_created: number;
    groups_created: number;
    items_created: number;
    items_skipped_duplicate: number;
    items_failed: number;
    tags_created: number;
  };
  committed_at?: string;
  updated_at?: string;
}

export interface ExportJobResponse {
  export_id: string;
  status: string;
  estimated_completion_at?: string;
}

export interface ExportStatusResponse {
  export_id: string;
  status: string;
  format: "lmn_native_json" | "bookmarks_html" | "csv_flat" | "pocket_csv";
  download_url: string;
  download_expires_at?: string;
  size_bytes?: number;
  sha256?: string;
  items_count: number;
}

export interface ExportDetailResponse {
  export_id: string;
  format: string;
  status: string;
  size_bytes: number;
  items_count: number;
  download_url: string;
  created_at: string;
}

/**
 * Laravel import/export is synchronous, not job-based:
 *   POST /import/preview { content, format } -> { data: { format, counts, structure } }
 *   POST /import/commit  { content, format, space_id?, dedupe? }
 *                        -> { data: { format, space_id, created, skipped, counts } }
 *   POST /export         { format: json|html|markdown } -> file download
 * The upload -> preview -> commit call sequence the page already uses is
 * preserved by holding the file content in memory between preview and
 * commit (import_id is a client-side handle for that pending content,
 * not a server job). Nothing is created server-side until commit.
 */
interface LaravelImportPreview {
  format: string;
  counts: {
    spaces: number;
    collections: number;
    groups: number;
    items: number;
    tags: number;
    invalid_items?: number;
  };
  structure: {
    spaces: Array<{
      name: string | null;
      collections: Array<{
        name: string;
        groups: Array<{ name: string; items: number }>;
        ungrouped_items: number;
        items: number;
      }>;
      loose_items: number;
    }>;
  };
}

interface PendingImport {
  content: string;
  format?: string;
  source: string;
  preview: ImportPreviewResponse;
}

const pendingImports = new Map<string, PendingImport>();
let pendingImportCounter = 0;

/** Old UI source names -> Laravel import format values. */
function toLaravelImportFormat(source?: string, filename?: string): string | undefined {
  switch ((source || "").toLowerCase()) {
    case "lmn_native_json":
    case "json":
    case "json_backup":
      return "json";
    case "bookmarks_html":
    case "html":
    case "netscape":
      return "html";
    case "toby_json":
    case "toby":
      return "toby";
    case "csv_flat":
    case "csv":
      return "csv";
    default:
      break;
  }
  const ext = filename?.split(".").pop()?.toLowerCase();
  if (ext === "json") return "json";
  if (ext === "html" || ext === "htm") return "html";
  if (ext === "csv") return "csv";
  return undefined; // Laravel auto-detects from content
}

function mapImportPreview(
  importId: string,
  source: string,
  data: LaravelImportPreview
): ImportPreviewResponse {
  return {
    import_id: importId,
    source,
    parsed_at: new Date().toISOString(),
    totals: {
      spaces: data.counts.spaces,
      collections: data.counts.collections,
      groups: data.counts.groups,
      items: data.counts.items,
      tags: data.counts.tags,
    },
    duplicates: {
      // Laravel preview does not compute duplicate counts; commit reports
      // skipped duplicates. Zero here means "not computed", not "none".
      by_url_in_org: 0,
      by_url_in_destination: 0,
      by_canonical_url: 0,
    },
    warnings: data.counts.invalid_items
      ? [{ code: "invalid_items", count: data.counts.invalid_items }]
      : [],
    tree: data.structure.spaces.flatMap((space) =>
      space.collections.map((collection) => ({
        kind: "collection",
        name: collection.name,
        items: collection.items,
        groups: collection.groups.length,
      }))
    ),
  };
}

export async function uploadImport(
  content: string,
  params: {
    source?: string;
    filename?: string;
    destination?: {
      kind?: "new_space" | "existing_space" | "existing_collection";
      space_name?: string;
      space_id?: string;
      collection_id?: string;
    };
    options?: {
      dedupe_urls?: boolean;
      on_duplicate?: "skip" | "overwrite" | "create_new" | "merge_tags" | "merge_by_url" | "skip_duplicates" | "keep_both";
      tag_prefix?: string;
      preserve_dates?: boolean;
    };
  } = {}
): Promise<ImportJobResponse> {
  const format = toLaravelImportFormat(params.source, params.filename);
  const res = await api.post<Envelope<LaravelImportPreview>>("/import/preview", {
    content,
    ...(format ? { format } : {}),
  });
  pendingImportCounter += 1;
  const importId = `pending-${Date.now()}-${pendingImportCounter}`;
  const source = params.source || res.data.format;
  pendingImports.set(importId, {
    content,
    format,
    source,
    preview: mapImportPreview(importId, source, res.data),
  });
  return {
    import_id: importId,
    source,
    // Preview parsed successfully; nothing committed yet.
    status: "awaiting_upload",
    size_bytes: content.length,
    created_at: new Date().toISOString(),
  };
}

export async function fetchImportPreview(importId: string): Promise<ImportPreviewResponse> {
  const pending = pendingImports.get(importId);
  if (!pending) {
    throw new Error("Import preview is no longer available. Please choose the file again.");
  }
  return pending.preview;
}

export async function fetchImportStatus(importId: string): Promise<ImportStatusResponse> {
  // No server-side import job exists on Laravel; a pending import is
  // simply previewed-but-not-committed.
  if (!pendingImports.has(importId)) {
    throw new Error("Import not found. Please choose the file again.");
  }
  return { import_id: importId, status: "awaiting_upload" };
}

export async function commitImport(
  importId: string,
  params: {
    destination?: {
      kind?: "new_space" | "existing_space" | "existing_collection";
      space_name?: string;
      space_id?: string;
      collection_id?: string;
    };
    options?: {
      dedupe_urls?: boolean;
      on_duplicate?: "skip" | "overwrite" | "create_new" | "merge_tags" | "merge_by_url" | "skip_duplicates" | "keep_both";
      tag_prefix?: string;
      preserve_dates?: boolean;
    };
  } = {}
): Promise<ImportStatusResponse> {
  const pending = pendingImports.get(importId);
  if (!pending) {
    throw new Error("Import content is no longer available. Please choose the file again.");
  }
  const dedupe =
    params.options?.dedupe_urls ??
    (params.options?.on_duplicate ? params.options.on_duplicate !== "keep_both" : true);
  const res = await api.post<
    Envelope<{
      format: string;
      space_id: string;
      created: { spaces: number; collections: number; groups: number; items: number; tags: number };
      skipped: { items: number; invalid_items: number };
    }>
  >("/import/commit", {
    content: pending.content,
    ...(pending.format ? { format: pending.format } : {}),
    ...(params.destination?.space_id ? { space_id: params.destination.space_id } : {}),
    dedupe,
  });
  pendingImports.delete(importId);
  return {
    import_id: importId,
    status: "succeeded",
    summary: {
      spaces_created: res.data.created.spaces,
      collections_created: res.data.created.collections,
      groups_created: res.data.created.groups,
      items_created: res.data.created.items,
      items_skipped_duplicate: res.data.skipped.items,
      items_failed: res.data.skipped.invalid_items,
      tags_created: res.data.created.tags,
    },
    committed_at: new Date().toISOString(),
  };
}

export async function cancelImport(importId: string): Promise<void> {
  pendingImports.delete(importId);
}

export async function fetchImportsList(_limit = 20): Promise<ImportJobResponse[]> {
  // Laravel keeps no import history; only uncommitted previews exist.
  return [...pendingImports.entries()].map(([importId, pending]) => ({
    import_id: importId,
    source: pending.source,
    status: "awaiting_upload" as const,
    size_bytes: pending.content.length,
  }));
}

/**
 * Download a server export file. Laravel export formats are
 * json | html | markdown (no CSV — CSV export stays a local build).
 */
export async function downloadBackendExport(
  format: "json" | "html" | "markdown"
): Promise<{ blob: Blob; filename: string | null }> {
  return api.downloadFile("/export", { format });
}

// ===================== SHARES (STEP 11) =====================
export interface BackendShare {
  id: string;
  slug: string;
  url: string;
  target_type: "space" | "collection" | "group" | "item";
  target_id: string;
  organization_id: string;
  mode: "public" | "password" | "invite_only";
  created_by: string | null;
  title_override: string | null;
  description_override: string | null;
  expires_at: string | null;
  allow_clone_to_my_account: boolean;
  show_branding: boolean;
  analytics_enabled: boolean;
  default_view_mode: string;
  password_set: boolean;
  allowed_emails: string[];
  view_count: number;
  unique_viewer_count: number;
  click_count: number;
  revoked_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface PublicShareMetadata {
  slug: string;
  mode: "public" | "password" | "invite_only";
  target_type: "space" | "collection" | "group" | "item";
  title: string;
  description: string | null;
  owner: {
    organization_name: string;
    avatar_token: string;
    avatar_color: string;
    avatar_image_url: string | null;
    show_branding: boolean;
  };
  expires_at: string | null;
  requires_password: boolean;
  requires_invite_auth: boolean;
  allow_clone_to_my_account: boolean;
  analytics_enabled: boolean;
  meta: {
    title: string | null;
    description: string | null;
    image_url: string | null;
  };
}

export interface PublicShareContentsResponse {
  slug: string;
  target_type: string;
  target: {
    id: string;
    name?: string;
    title?: string;
    color?: string;
    description?: string | null;
    url?: string;
  };
  groups: Array<{
    id: string;
    name: string;
    color?: string;
    items: Array<{
      id: string;
      title: string;
      url: string;
      favicon_url?: string | null;
      description?: string | null;
    }>;
  }>;
  items: Array<{
    id: string;
    title: string;
    url: string;
    favicon_url?: string | null;
    description?: string | null;
  }>;
}

export async function fetchBackendShares(params: {
  space_id?: string;
  collection_id?: string;
  group_id?: string;
  item_id?: string;
  include_revoked?: boolean;
}): Promise<BackendShare[]> {
  const query = new URLSearchParams();
  if (params.space_id) query.set("space_id", params.space_id);
  if (params.collection_id) query.set("collection_id", params.collection_id);
  if (params.group_id) query.set("group_id", params.group_id);
  if (params.item_id) query.set("item_id", params.item_id);
  if (params.include_revoked) query.set("include_revoked", "true");

  const qs = query.toString();
  const res = await api.get<Envelope<BackendShare[]>>(`/shares${qs ? `?${qs}` : ""}`);
  return res.data;
}

export async function createBackendShare(params: {
  target_type: "space" | "collection" | "group" | "item";
  target_id: string;
  mode?: "public" | "password" | "invite_only";
  slug?: string | null;
  title_override?: string | null;
  description_override?: string | null;
  expires_at?: string | null;
  password?: string | null;
  allowed_emails?: string[];
  allow_clone_to_my_account?: boolean;
  show_branding?: boolean;
  analytics_enabled?: boolean;
  default_view_mode?: string;
}): Promise<BackendShare> {
  const res = await api.post<Envelope<BackendShare>>("/shares", params);
  return res.data;
}

export async function publishBackendShare(params: {
  name: string;
  description?: string | null;
  slug?: string | null;
  mode?: "public" | "password" | "invite_only";
  password?: string | null;
  groups?: Array<{
    name: string;
    color?: string;
    items?: Array<{
      title: string;
      url: string;
      description?: string | null;
      favicon_url?: string | null;
      tags?: string[];
    }>;
  }>;
  items?: Array<{
    title: string;
    url: string;
    description?: string | null;
    favicon_url?: string | null;
    tags?: string[];
  }>;
}): Promise<BackendShare> {
  const res = await api.post<Envelope<BackendShare>>("/shares/publish", params);
  return res.data;
}

export async function fetchBackendShare(shareId: string): Promise<BackendShare> {
  const res = await api.get<Envelope<BackendShare>>(`/shares/${shareId}`);
  return res.data;
}

export async function updateBackendShare(
  shareId: string,
  params: {
    mode?: "public" | "password" | "invite_only";
    title_override?: string | null;
    description_override?: string | null;
    expires_at?: string | null;
    password?: string | null;
    allowed_emails?: string[];
    allow_clone_to_my_account?: boolean;
    show_branding?: boolean;
    analytics_enabled?: boolean;
    default_view_mode?: string;
  }
): Promise<BackendShare> {
  const res = await api.patch<Envelope<BackendShare>>(`/shares/${shareId}`, params);
  return res.data;
}

export async function rotateBackendShareSlug(
  shareId: string,
  newSlug?: string | null
): Promise<BackendShare> {
  const res = await api.post<Envelope<BackendShare>>(`/shares/${shareId}/rotate-slug`, {
    new_slug: newSlug,
  });
  return res.data;
}

export async function revokeBackendShare(shareId: string): Promise<BackendShare> {
  const res = await api.post<Envelope<BackendShare>>(`/shares/${shareId}/revoke`);
  return res.data;
}

export async function restoreBackendShare(shareId: string): Promise<BackendShare> {
  const res = await api.post<Envelope<BackendShare>>(`/shares/${shareId}/restore`);
  return res.data;
}

export async function purgeBackendShare(
  shareId: string,
  confirmSlug: string
): Promise<{ share_id: string; slug_at_purge: string; purged_at: string }> {
  const res = await api.post<Envelope<{ share_id: string; slug_at_purge: string; purged_at: string }>>(
    `/shares/${shareId}/purge`,
    { confirm_slug: confirmSlug }
  );
  return res.data;
}

export async function fetchPublicShareMetadata(slug: string): Promise<PublicShareMetadata> {
  const res = await api.get<Envelope<PublicShareMetadata>>(`/public/shares/${slug}`);
  return res.data;
}

export async function unlockPublicShare(
  slug: string,
  password: string
): Promise<{ unlocked: boolean; expires_in: number }> {
  const res = await api.post<Envelope<{ unlocked: boolean; expires_in: number }>>(
    `/public/shares/${slug}/unlock`,
    { password }
  );
  return res.data;
}

export async function fetchPublicShareContents(
  slug: string,
  options: { view?: string; expand?: string } = {}
): Promise<PublicShareContentsResponse> {
  const query = new URLSearchParams();
  if (options.view) query.set("view", options.view);
  if (options.expand) query.set("expand", options.expand);

  const qs = query.toString();
  const res = await api.get<Envelope<PublicShareContentsResponse>>(
    `/public/shares/${slug}/contents${qs ? `?${qs}` : ""}`
  );
  return res.data;
}

// ===================== HISTORY & TRASH =====================

export interface BackendHistoryEvent {
  id: string;
  organization_id: string;
  user_id: string;
  batch_id: string | null;
  client: string;
  event_type: string;
  entity_type: string;
  entity_id: string;
  is_undoable: boolean;
  undone_at: string | null;
  redone_at: string | null;
  undo_expires_at: string | null;
  metadata: Record<string, any> | null;
  entity_snapshot: Record<string, any> | null;
  created_at: string;
}

export interface BackendTrashItem {
  id: string;
  organization_id: string;
  entity_type: "item" | "group" | "collection" | "space";
  title: string;
  url?: string | null;
  color?: string | null;
  icon?: string | null;
  deleted_at: string;
  purges_at: string;
  collection_id?: string | null;
  space_id?: string | null;
}

export interface HistoryUndoResponse {
  undone_event_id: string;
  undone_at: string;
  entities_affected: number;
  batch_id: string | null;
}

export interface HistoryRedoResponse {
  redone_event_id: string;
  redone_at: string;
  entities_affected: number;
  batch_id: string | null;
}

export interface TrashBatchResponse {
  restored_count?: number;
  restored_ids?: string[];
  purged_count?: number;
  purged_ids?: string[];
  emptied_count?: number;
}

export async function fetchBackendHistory(params?: {
  entity_type?: string;
  entity_id?: string;
  event_type?: string;
  limit?: number;
  before?: string;
}): Promise<BackendHistoryEvent[]> {
  const query = new URLSearchParams();
  if (params?.entity_type) query.set("entity_type", params.entity_type);
  if (params?.entity_id) query.set("entity_id", params.entity_id);
  if (params?.event_type) query.set("event_type", params.event_type);
  if (params?.limit) query.set("limit", String(params.limit));
  if (params?.before) query.set("before", params.before);

  const qs = query.toString();
  const res = await api.get<Envelope<BackendHistoryEvent[]>>(`/history${qs ? `?${qs}` : ""}`);
  return res.data;
}

export async function fetchBackendHistoryEvent(id: string): Promise<BackendHistoryEvent> {
  const res = await api.get<Envelope<BackendHistoryEvent>>(`/history/${id}`);
  return res.data;
}

export async function undoBackendHistoryEvent(
  eventId: string,
  undoEntireBatch?: boolean
): Promise<HistoryUndoResponse> {
  const res = await api.post<Envelope<HistoryUndoResponse>>(`/history/${eventId}/undo`, {
    undo_entire_batch: undoEntireBatch,
  });
  return res.data;
}

export async function redoBackendHistoryEvent(
  eventId: string
): Promise<HistoryRedoResponse> {
  const res = await api.post<Envelope<HistoryRedoResponse>>(`/history/${eventId}/redo`);
  return res.data;
}

export async function fetchBackendTrash(params?: {
  entity_type?: string;
  limit?: number;
}): Promise<BackendTrashItem[]> {
  const query = new URLSearchParams();
  if (params?.entity_type) query.set("entity_type", params.entity_type);
  if (params?.limit) query.set("limit", String(params.limit));

  const qs = query.toString();
  const res = await api.get<Envelope<BackendTrashItem[]>>(`/trash${qs ? `?${qs}` : ""}`);
  return res.data;
}

export async function restoreBackendTrash(
  entityIds: string[]
): Promise<TrashBatchResponse> {
  const res = await api.post<Envelope<TrashBatchResponse>>("/trash/restore", {
    entity_ids: entityIds,
  });
  return res.data;
}

export async function purgeBackendTrash(
  entityIds: string[]
): Promise<TrashBatchResponse> {
  const res = await api.post<Envelope<TrashBatchResponse>>("/trash/purge", {
    entity_ids: entityIds,
  });
  return res.data;
}

export async function emptyBackendTrash(): Promise<TrashBatchResponse> {
  const res = await api.post<Envelope<TrashBatchResponse>>("/trash/empty");
  return res.data;
}

// ===================== MINDMAP LAYOUTS =====================

export interface BackendMindmapNode {
  id: string;
  kind: "item" | "group" | "collection" | "tag" | "note";
  ref_id?: string;
  x: number;
  y: number;
  collapsed?: boolean;
  color?: string | null;
  pinned?: boolean;
}

export interface BackendMindmapEdge {
  from: string;
  to: string;
  kind: string;
  label?: string;
  weight?: number;
}

export interface BackendMindmapViewport {
  x: number;
  y: number;
  zoom: number;
}

export interface BackendMindmapLayoutSummary {
  id: string;
  name: string;
  scope_type: "space" | "collection" | "group";
  scope_id: string;
  is_default: boolean;
  node_count: number;
  created_by_account_id: string;
  shared_with_org: boolean;
  created_at: string;
  updated_at: string;
}

export interface BackendMindmapLayout {
  id: string;
  name: string;
  scope_type: "space" | "collection" | "group";
  scope_id: string;
  is_default: boolean;
  viewport: BackendMindmapViewport;
  nodes: BackendMindmapNode[];
  edges: BackendMindmapEdge[];
  created_by_account_id: string;
  shared_with_org: boolean;
  created_at: string;
  updated_at: string;
}

export interface DeleteMindmapLayoutResponse {
  id: string;
  deleted_at: string;
  was_default: boolean;
  new_default_id: string | null;
  already_deleted?: boolean;
}

export async function fetchBackendMindmapLayouts(params: {
  scope_type: "space" | "collection" | "group";
  scope_id: string;
  include_shared?: boolean;
}): Promise<BackendMindmapLayoutSummary[]> {
  const query = new URLSearchParams();
  query.set("scope_type", params.scope_type);
  query.set("scope_id", params.scope_id);
  if (params.include_shared !== undefined) {
    query.set("include_shared", String(params.include_shared));
  }

  const res = await api.get<{ data: BackendMindmapLayoutSummary[] }>(
    `/mindmap-layouts?${query.toString()}`
  );
  return res.data;
}

export async function fetchBackendMindmapLayout(
  id: string
): Promise<BackendMindmapLayout> {
  const res = await api.get<Envelope<BackendMindmapLayout>>(`/mindmap-layouts/${id}`);
  return res.data;
}

export async function createBackendMindmapLayout(params: {
  name: string;
  scope_type: "space" | "collection" | "group";
  scope_id: string;
  is_default?: boolean;
  shared_with_org?: boolean;
  viewport?: BackendMindmapViewport;
  nodes?: BackendMindmapNode[];
  edges?: BackendMindmapEdge[];
}): Promise<BackendMindmapLayout> {
  const res = await api.post<Envelope<BackendMindmapLayout>>("/mindmap-layouts", params);
  return res.data;
}

export async function updateBackendMindmapLayout(
  id: string,
  params: {
    name?: string;
    is_default?: boolean;
    shared_with_org?: boolean;
    viewport?: BackendMindmapViewport;
    nodes?: BackendMindmapNode[];
    edges?: BackendMindmapEdge[];
  }
): Promise<BackendMindmapLayout> {
  const res = await api.patch<Envelope<BackendMindmapLayout>>(
    `/mindmap-layouts/${id}`,
    params
  );
  return res.data;
}

export async function deleteBackendMindmapLayout(
  id: string
): Promise<DeleteMindmapLayoutResponse> {
  const res = await api.delete<Envelope<DeleteMindmapLayoutResponse>>(
    `/mindmap-layouts/${id}`
  );
  return res.data;
}

// ===================== ACCOUNT & SESSIONS =====================

export interface BackendAccount {
  id: string;
  email: string;
  name?: string;
  avatar_url?: string;
  email_verified: boolean;
  preferences?: BackendAccountPreferences;
  created_at?: string;
  updated_at?: string;
}

export interface BackendAccountPreferences {
  default_view?: "list" | "grid" | "compact" | "mindmap" | "column";
  theme?: "system" | "light" | "dark";
  locale?: string;
  timezone?: string;
  layout?: {
    sidebar_width_px?: number;
    right_pane_width_px?: number;
    section_heights_px?: Record<string, number>;
  };
  keyboard_layout?: "qwerty" | "dvorak" | "colemak";
  notifications?: {
    email_digest?: "off" | "daily" | "weekly";
    in_app?: boolean;
  };
  experiments?: Record<string, boolean>;
  [key: string]: unknown;
}

export interface BackendSession {
  id: string;
  client?: string;
  ip?: string;
  user_agent?: string;
  current: boolean;
  created_at: string;
}

export interface GdprExportResponse {
  request_id: string;
  eta_hours: number;
}

export async function fetchBackendAccount(): Promise<BackendAccount> {
  const res = await api.get<Envelope<BackendAccount>>("/account");
  return res.data;
}

export async function updateBackendAccount(params: {
  name?: string;
  avatar_url?: string;
}): Promise<BackendAccount> {
  const res = await api.patch<Envelope<BackendAccount>>("/account", params);
  return res.data;
}

export async function fetchBackendAccountPreferences(): Promise<{
  preferences: BackendAccountPreferences;
  updated_at: string;
}> {
  // Laravel: GET /account -> { data: { ..., preferences, organizations } }
  const res = await api.get<
    Envelope<{ preferences?: BackendAccountPreferences; updated_at?: string }>
  >("/account");
  return {
    preferences: res.data.preferences || {},
    updated_at: res.data.updated_at || "",
  };
}

export async function updateBackendAccountPreferences(
  preferences: Partial<BackendAccountPreferences>,
  ifMatch?: string
): Promise<{ preferences: BackendAccountPreferences; updated_at: string }> {
  const headers: Record<string, string> = {};
  if (ifMatch) {
    headers["If-Match"] = ifMatch;
  }
  // Laravel: PATCH /account { preferences } merges into user.preferences.
  const res = await api.patch<
    Envelope<{ preferences?: BackendAccountPreferences; updated_at?: string }>
  >("/account", { preferences }, headers);
  return {
    preferences: res.data.preferences || preferences,
    updated_at: res.data.updated_at || "",
  };
}

export async function changeBackendPassword(params: {
  current_password: string;
  new_password: string;
}): Promise<void> {
  await api.post("/account/password", {
    current_password: params.current_password,
    password: params.new_password,
    password_confirmation: params.new_password,
  });
}

export async function fetchBackendSessions(): Promise<BackendSession[]> {
  const res = await api.get<Envelope<BackendSession[]>>("/auth/sessions");
  return res.data;
}

export async function revokeBackendSession(sessionId: string): Promise<void> {
  await api.delete(`/auth/sessions/${sessionId}`);
}

export async function signoutAllBackendSessions(): Promise<void> {
  await api.post("/auth/signout-all");
}

export async function triggerBackendGdprExport(params?: {
  destination_email?: string;
  include_orgs?: string[];
}): Promise<GdprExportResponse> {
  const res = await api.post<Envelope<GdprExportResponse>>(
    "/me/gdpr-export",
    params || {}
  );
  return res.data;
}

// ===================== BACKGROUND JOBS & LINK HEALTH (Step 15) =====================

export interface BackendJob {
  job_id: string;
  kind: string;
  status: "queued" | "running" | "succeeded" | "partial" | "failed" | "canceled";
  phase: string | null;
  progress: {
    processed: number;
    total: number;
    percent: number;
  };
  eta_seconds: number | null;
  result_url: string | null;
  result_summary: Record<string, any> | null;
  error: {
    code: string;
    message: string;
    details?: any;
  } | null;
  organization_id: string;
  created_by_account_id: string | null;
  created_at: string;
  updated_at: string;
  finished_at: string | null;
  expires_at: string;
}

export interface LinkHealthStats {
  total_items: number;
  healthy: number;
  broken: number;
  redirects: number;
  timeouts: number;
  last_checked_at: string | null;
}

export async function fetchBackendJob(jobId: string): Promise<BackendJob> {
  const res = await api.get<Envelope<BackendJob>>(`/jobs/${jobId}`);
  return res.data;
}

export async function listBackendJobs(filters?: {
  kind?: string;
  status?: string;
  limit?: number;
}): Promise<BackendJob[]> {
  const params: Record<string, string> = {};
  if (filters?.kind) params.kind = filters.kind;
  if (filters?.status) params.status = filters.status;
  if (filters?.limit) params.limit = String(filters.limit);

  const qs = new URLSearchParams(params).toString();
  const res = await api.get<Envelope<BackendJob[]>>(`/jobs${qs ? `?${qs}` : ""}`);
  return res.data;
}

export async function cancelBackendJob(jobId: string): Promise<BackendJob> {
  const res = await api.post<Envelope<BackendJob>>(`/jobs/${jobId}/cancel`);
  return res.data;
}

export async function triggerBackendLinkHealth(params?: {
  space_id?: string;
  collection_id?: string;
  urls?: string[];
  mock_statuses?: Record<string, number>;
}): Promise<{
  job_id: string;
  status: string;
  phase?: string | null;
  progress: { processed: number; total: number; percent: number };
  result_summary?: Record<string, any> | null;
}> {
  const res = await api.post<
    Envelope<{
      job_id: string;
      status: string;
      phase?: string | null;
      progress: { processed: number; total: number; percent: number };
      result_summary?: Record<string, any> | null;
    }>
  >("/jobs/link-health", params || {});
  return res.data;
}

export async function fetchBackendLinkHealthStats(): Promise<LinkHealthStats> {
  const res = await api.get<Envelope<LinkHealthStats>>("/jobs/link-health/stats");
  return res.data;
}

export async function triggerBackendFaviconFetch(params?: {
  space_id?: string;
  collection_id?: string;
  force_refresh?: boolean;
}): Promise<{
  job_id: string;
  status: string;
  phase?: string | null;
  progress: { processed: number; total: number; percent: number };
  result_summary?: Record<string, any> | null;
}> {
  const res = await api.post<
    Envelope<{
      job_id: string;
      status: string;
      phase?: string | null;
      progress: { processed: number; total: number; percent: number };
      result_summary?: Record<string, any> | null;
    }>
  >("/jobs/favicon-fetch", params || {});
  return res.data;
}

// ===================== FEATURE FLAGS & LICENSES (Step 16) =====================

export interface BackendFlagEvaluation {
  variant: string;
  reason: string;
  payload?: Record<string, unknown> | null;
}

export interface BackendFlagsResponse {
  evaluated_at: string;
  ttl_seconds: number;
  flags: Record<string, BackendFlagEvaluation>;
  exposure_logged: boolean;
}

export interface OrgEntitlement {
  organization_id: string;
  plan: string;
  status: string;
  trial_ends_at: string | null;
  current_period_end: string | null;
  seats: number;
  seats_used: number;
  features: {
    max_organizations: number;
    max_spaces_per_org: number;
    max_collections_per_org: number;
    max_groups_per_collection: number;
    max_items_per_org: number;
    max_active_shares: number;
    max_tags_per_org: number;
    password_share: boolean;
    expiring_share: boolean;
    invite_only_share: boolean;
    custom_share_slug: boolean;
    share_analytics: boolean;
    remove_branding: boolean;
    bulk_import: boolean;
    bulk_export: boolean;
    history_retention_days: number;
    ai_tagging: boolean;
    priority_support: boolean;
  };
  lifetime_license: {
    code_masked: string;
    tier: string;
    stacked_seats: number;
    redeemed_at: string;
    redeemed_by_account_id: string;
  } | null;
}

export interface AccountEntitlementsResponse {
  account_id: string;
  entitlements_hash: string;
  by_organization: OrgEntitlement[];
}

export interface OrgBillingSummary {
  plan: string;
  status: string;
  billing_provider: string;
  customer_id: string;
  subscription_id: string | null;
  interval: "month" | "year";
  amount: { amount_cents: number; currency: string };
  seats: number;
  seats_used: number;
  current_period_start: string;
  current_period_end: string;
  cancel_at_period_end: boolean;
  trial_ends_at: string | null;
  next_invoice_estimate: { amount_cents: number; currency: string };
  default_payment_method: {
    type: string;
    brand: string;
    last4: string;
    exp_month: number;
    exp_year: number;
  };
  lifetime_license: {
    code_masked: string;
    tier: string;
    stacked_seats: number;
    redeemed_at: string;
    redeemed_by_account_id: string;
  } | null;
}

export async function fetchBackendFlags(): Promise<BackendFlagsResponse> {
  const res = await api.get<Envelope<BackendFlagsResponse>>("/flags");
  return res.data;
}

export async function evaluateBackendFlags(
  flags: string[],
  context?: Record<string, unknown>
): Promise<BackendFlagsResponse> {
  const res = await api.post<Envelope<BackendFlagsResponse>>("/flags/evaluate", {
    flags,
    context,
  });
  return res.data;
}

export async function fetchAccountEntitlements(): Promise<AccountEntitlementsResponse> {
  const res = await api.get<Envelope<AccountEntitlementsResponse>>("/me/entitlements");
  return res.data;
}

export async function fetchOrgBillingSummary(orgId: string): Promise<OrgBillingSummary> {
  const res = await api.get<Envelope<OrgBillingSummary>>(`/organizations/${orgId}/billing`);
  return res.data;
}

export async function createCheckoutSession(
  orgId: string,
  params: {
    plan?: string;
    interval?: string;
    seats?: number;
    success_url: string;
    cancel_url: string;
  }
): Promise<{ checkout_url: string; session_id: string; expires_at: string }> {
  const res = await api.post<
    Envelope<{ checkout_url: string; session_id: string; expires_at: string }>
  >(`/organizations/${orgId}/billing/checkout`, params);
  return res.data;
}

export async function openBillingPortal(
  orgId: string,
  returnUrl?: string
): Promise<{ portal_url: string }> {
  const res = await api.post<Envelope<{ portal_url: string }>>(
    `/organizations/${orgId}/billing/portal`,
    { return_url: returnUrl }
  );
  return res.data;
}

export async function changeOrgPlan(
  orgId: string,
  params: {
    plan: "free" | "pro" | "team" | "enterprise";
    interval?: "month" | "year";
    seats?: number;
    prorate?: boolean;
  }
): Promise<{
  applied: boolean;
  effective_at: string;
  proration_amount: { amount_cents: number; currency: string };
  subscription_id: string;
}> {
  const res = await api.post<
    Envelope<{
      applied: boolean;
      effective_at: string;
      proration_amount: { amount_cents: number; currency: string };
      subscription_id: string;
    }>
  >(`/organizations/${orgId}/billing/change`, params);
  return res.data;
}

export async function cancelOrgSubscription(
  orgId: string,
  params?: { at_period_end?: boolean; reason?: string; feedback?: string }
): Promise<OrgBillingSummary> {
  const res = await api.post<Envelope<OrgBillingSummary>>(
    `/organizations/${orgId}/billing/cancel`,
    params || {}
  );
  return res.data;
}

interface LaravelLicenseRedeemResponse {
  redeemed: boolean;
  license: {
    plan_key: string;
    seats: number;
    expires_at: string | null;
  };
  entitlements?: {
    organization_id?: string;
    plan_key?: string;
    license?: { redeemed_at?: string | null } | null;
  };
}

function maskLicenseCode(code: string): string {
  const parts = code.trim().toUpperCase().split("-").filter(Boolean);
  if (parts.length <= 2) return parts.length ? `${parts[0]}-****` : "****";
  return [parts[0], ...parts.slice(1, -1).map(() => "****"), parts[parts.length - 1]].join("-");
}

async function redeemLicenseCode(code: string): Promise<{
  lifetime_license: {
    code_masked: string;
    tier: string;
    stacked_seats: number;
    redeemed_at: string;
    redeemed_by_account_id: string;
  };
  plan: string;
  status: string;
}> {
  // Laravel: POST /billing/license/redeem { code } against the active
  // organization (X-Organization-Id header / first org). The orgId
  // argument of the old per-org route is therefore not sent.
  const res = await api.post<Envelope<LaravelLicenseRedeemResponse>>(
    "/billing/license/redeem",
    { code }
  );
  return {
    lifetime_license: {
      code_masked: maskLicenseCode(code),
      tier: res.data.license.plan_key,
      stacked_seats: res.data.license.seats,
      redeemed_at: res.data.entitlements?.license?.redeemed_at || "",
      redeemed_by_account_id: "",
    },
    plan: res.data.entitlements?.plan_key || res.data.license.plan_key,
    status: "active",
  };
}

export async function redeemLifetimeLicense(
  _orgId: string,
  code: string
): Promise<{
  lifetime_license: {
    code_masked: string;
    tier: string;
    stacked_seats: number;
    redeemed_at: string;
    redeemed_by_account_id: string;
  };
  plan: string;
  status: string;
}> {
  return redeemLicenseCode(code);
}

export async function stackLifetimeLicense(
  _orgId: string,
  code: string
): Promise<{
  lifetime_license: {
    code_masked: string;
    tier: string;
    stacked_seats: number;
    redeemed_at: string;
    redeemed_by_account_id: string;
  };
  plan: string;
  status: string;
}> {
  // Laravel has no seat-stacking endpoint: redeeming another code replaces
  // the license subscription with that code's plan/seats. Same call, so
  // the UI result is real, but seats do not accumulate server-side.
  return redeemLicenseCode(code);
}

export async function fetchInvoicePdfMetadata(
  invoiceId: string
): Promise<{
  invoice_id: string;
  processor: string;
  pdf_url: string;
  pdf_url_expires_at: string;
  number: string;
  amount_total_cents: number;
  currency: string;
  issued_at: string;
}> {
  const res = await api.get<
    Envelope<{
      invoice_id: string;
      processor: string;
      pdf_url: string;
      pdf_url_expires_at: string;
      number: string;
      amount_total_cents: number;
      currency: string;
      issued_at: string;
    }>
  >(`/billing/invoices/${invoiceId}/pdf`, {
    headers: { Accept: "application/json" },
  });
  return res.data;
}

// ===================== NEXT QUEUE =====================
export interface BackendNextItem {
  id: string;
  accountId: string;
  nextCollectionId: string;
  itemId: string | null;
  sourceCollectionId: string | null;
  titleSnapshot: string;
  urlSnapshot: string;
  faviconUrlSnapshot: string | null;
  position: number;
  isDone: boolean;
  isTombstone: boolean;
  createdAt: string;
  updatedAt: string;
  isExisting?: boolean;
  reopened?: boolean;
  softCapWarning?: boolean;
}

export interface AddToNextPayload {
  item_id?: string | null;
  url: string;
  title?: string | null;
  favicon_url?: string | null;
  source_kind?: "collection" | "browser_tab" | "manual" | "session" | "bulk";
  source_collection_id?: string | null;
  position?: number;
  insert_position?: "top" | "bottom";
}

export interface UpdateNextItemPayload {
  is_done?: boolean;
  position?: number;
  title?: string;
}

export interface NextQueueResponse {
  items: BackendNextItem[];
  total_count: number;
  open_count: number;
}

export interface NextQueueRealtimeEvent {
  type: "next.item.added" | "next.item.updated" | "next.item.removed" | "next.item.tombstoned";
  channel: string;
  data: {
    item?: BackendNextItem;
    itemId?: string;
    accountId: string;
    timestamp: string;
  };
}

/**
 * Laravel next queue: /next-items CRUD + GET /next-items/poll.
 * There is no SSE endpoint, and EventSource cannot send the Sanctum
 * Bearer header (a token in the URL would leak into logs), so realtime
 * updates poll instead — with the relative /api/v1 web base this stays
 * same-origin exactly like the fetch calls.
 */
interface LaravelNextItem {
  id: string | number;
  organization_id?: string | number;
  user_id?: string | number;
  item_id?: string | number | null;
  title: string;
  url?: string | null;
  note?: string | null;
  position: number;
  completed_at?: string | null;
  deleted_at?: string | null;
  created_at?: string;
  updated_at?: string;
}

function mapNextItem(item: LaravelNextItem): BackendNextItem {
  return {
    id: String(item.id),
    accountId: item.user_id !== undefined ? String(item.user_id) : "",
    nextCollectionId: "",
    itemId: item.item_id !== undefined && item.item_id !== null ? String(item.item_id) : null,
    sourceCollectionId: null,
    titleSnapshot: item.title,
    urlSnapshot: item.url || "",
    faviconUrlSnapshot: null,
    position: item.position,
    isDone: Boolean(item.completed_at),
    isTombstone: Boolean(item.deleted_at),
    createdAt: item.created_at || "",
    updatedAt: item.updated_at || "",
  };
}

export async function fetchNextQueue(options?: { includeDone?: boolean }): Promise<NextQueueResponse> {
  const query = options?.includeDone === false ? "?completed=false" : "";
  const res = await api.get<Envelope<LaravelNextItem[]>>(`/next-items${query}`);
  const items = (res.data || []).map(mapNextItem);
  return {
    items,
    total_count: items.length,
    open_count: items.filter((item) => !item.isDone).length,
  };
}

export async function addToNextQueue(payload: AddToNextPayload): Promise<{ data: BackendNextItem; message: string }> {
  const res = await api.post<Envelope<LaravelNextItem>>("/next-items", {
    ...(payload.item_id ? { item_id: payload.item_id } : {}),
    title: payload.title || payload.url,
    url: payload.url,
    ...(payload.position !== undefined ? { position: payload.position } : {}),
  });
  return { data: mapNextItem(res.data), message: "Added to Next" };
}

export async function updateNextQueueItem(id: string, patch: UpdateNextItemPayload): Promise<BackendNextItem> {
  const res = await api.patch<Envelope<LaravelNextItem>>(`/next-items/${id}`, {
    ...(patch.title !== undefined ? { title: patch.title } : {}),
    ...(patch.position !== undefined ? { position: patch.position } : {}),
    ...(patch.is_done !== undefined
      ? { completed_at: patch.is_done ? new Date().toISOString() : null }
      : {}),
  });
  return mapNextItem(res.data);
}

export async function removeNextQueueItem(id: string): Promise<{ ok: boolean; removed_id: string }> {
  await api.delete(`/next-items/${id}`);
  return { ok: true, removed_id: id };
}

export async function clearCompletedNextQueue(): Promise<{ deleted_count: number }> {
  const res = await api.post<Envelope<{ deleted_count: number }>>(
    "/next-items/clear-completed",
    {}
  );
  return { deleted_count: res.data.deleted_count };
}

export const NEXT_QUEUE_POLL_INTERVAL_MS = 15000;

export function subscribeNextQueueSSE(
  onEvent: (event: NextQueueRealtimeEvent) => void,
  onError?: (err: any) => void
): () => void {
  let isClosed = false;
  let cursor = new Date().toISOString();

  const poll = async () => {
    if (isClosed) return;
    try {
      const res = await api.get<
        Envelope<{ changed: LaravelNextItem[]; server_time: string }>
      >(`/next-items/poll?updated_since=${encodeURIComponent(cursor)}`);
      if (isClosed) return;
      if (res.data.server_time) {
        cursor = res.data.server_time;
      }
      for (const changed of res.data.changed || []) {
        const item = mapNextItem(changed);
        onEvent({
          type: changed.deleted_at ? "next.item.removed" : "next.item.added",
          channel: "next-items",
          data: {
            item,
            itemId: item.id,
            accountId: item.accountId,
            timestamp: changed.updated_at || cursor,
          },
        });
      }
    } catch (err) {
      if (!isClosed) {
        onError?.(err);
      }
    }
  };

  const timer = setInterval(poll, NEXT_QUEUE_POLL_INTERVAL_MS);

  return () => {
    isClosed = true;
    clearInterval(timer);
  };
}
