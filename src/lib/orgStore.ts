import { api } from "./apiClient";

/**
 * Organization / member / invite calls against the Laravel API.
 *
 * Laravel routes (server/routes/api-account.php):
 *   GET    /organizations                              -> { data: [org + pivot.role] }
 *   POST   /organizations                              -> { data: org }
 *   GET    /organizations/{id}/members                 -> { data: [{id,user_id,name,email,role,joined_at}] }
 *   POST   /organizations/{id}/invites {email, role}   -> 201 { data: invite + token + invite_url }
 *   PATCH  /organizations/{id}/members/{userId} {role}
 *   DELETE /organizations/{id}/members/{userId}
 *   POST   /invites/accept {token}                     -> { data: { organization, role } }
 *
 * There is no org-less /members endpoint on Laravel, so member calls first
 * resolve the active organization as the user's FIRST organization — the
 * same fallback Laravel's ScopesToOrganization uses when no
 * X-Organization-Id header is sent. Multi-org users therefore manage their
 * first org from the web team page until an org switcher is wired here.
 *
 * Role mapping: Laravel roles are owner/admin/member/viewer and only
 * admin/member/viewer are assignable (OrganizationMembership::ASSIGNABLE_ROLES).
 * The old UI vocabulary maps editor -> member; billing has no Laravel
 * equivalent and maps to viewer (least privilege) rather than being
 * silently upgraded. Incoming "member" is kept as-is (TeamPage renders it
 * as "Member").
 */

export type OrgRole =
  | "owner"
  | "admin"
  | "member"
  | "editor"
  | "viewer"
  | "billing"
  | "guest"
  | "system";

export interface OrganizationSummary {
  id: string;
  name: string;
  slug: string;
  avatar_token: string;
  avatar_color: string;
  avatar_image_url: string | null;
  theme: string;
  my_role: OrgRole;
  subscription_plan: string;
  is_default: boolean;
  last_active_at: string;
}

export interface OrgMemberSummary {
  /** Laravel member rows are keyed by user id (id === user_id). */
  id: string;
  organization_id: string;
  account_id: string | null;
  email: string;
  name: string;
  avatar_url: string | null;
  role: OrgRole;
  status: "active" | "pending";
  invited_by?: string | null;
  joined_at?: string | null;
  last_active_at?: string;
}

interface Envelope<T> {
  data: T;
}

interface LaravelOrganization {
  id: string | number;
  name: string;
  slug?: string;
  owner_id?: string | number;
  description?: string | null;
  created_at?: string;
  updated_at?: string;
  pivot?: { role?: string } | null;
  // Tolerated if a future payload carries the old summary fields.
  my_role?: string;
  avatar_token?: string;
  avatar_color?: string;
  avatar_image_url?: string | null;
  theme?: string;
  subscription_plan?: string;
  is_default?: boolean;
  last_active_at?: string;
}

interface LaravelMember {
  id: string | number;
  user_id?: string | number;
  name?: string;
  email?: string;
  role?: string;
  joined_at?: string | null;
  user?: { id: string | number; name?: string; email?: string };
}

interface LaravelInvite {
  id: string | number;
  organization_id: string | number;
  email: string;
  role: string;
  invited_by?: string | number | null;
  expires_at?: string | null;
  accepted_at?: string | null;
  created_at?: string;
  token?: string;
  invite_url?: string;
}

function toOrgRole(role: string | undefined): OrgRole {
  switch (role) {
    case "owner":
    case "admin":
    case "member":
    case "editor":
    case "viewer":
    case "billing":
    case "guest":
    case "system":
      return role;
    default:
      return "viewer";
  }
}

/** Old UI role -> Laravel assignable role (admin/member/viewer only). */
function toLaravelRole(
  role: "admin" | "editor" | "viewer" | "billing" | "member"
): "admin" | "member" | "viewer" {
  switch (role) {
    case "admin":
      return "admin";
    case "editor":
    case "member":
      return "member";
    case "viewer":
    case "billing":
      // No billing role on Laravel; viewer is the least-privilege mapping.
      return "viewer";
  }
}

function mapOrganization(org: LaravelOrganization, index: number): OrganizationSummary {
  const name = org.name || "Workspace";
  return {
    id: String(org.id),
    name,
    slug: org.slug || "",
    avatar_token:
      org.avatar_token ||
      name
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join("") ||
      "W",
    avatar_color: org.avatar_color || "#6366f1",
    avatar_image_url: org.avatar_image_url ?? null,
    theme: org.theme || "indigo",
    my_role: toOrgRole(org.pivot?.role || org.my_role),
    // Laravel /organizations does not carry plan info (see
    // GET /billing/entitlements); empty means "unknown", not "free".
    subscription_plan: org.subscription_plan || "",
    is_default: org.is_default ?? index === 0,
    last_active_at: org.last_active_at || org.updated_at || org.created_at || "",
  };
}

export async function fetchMyOrganizations(): Promise<OrganizationSummary[]> {
  const res = await api.get<Envelope<LaravelOrganization[]>>("/organizations");
  return (res.data || []).map(mapOrganization);
}

export async function createOrganization(params: {
  name: string;
  theme?: string;
  brand_color?: string;
}): Promise<OrganizationSummary> {
  // Laravel accepts { name, description } only; theme/brand_color are
  // old-UI fields with no server column, so they are not sent.
  const res = await api.post<Envelope<LaravelOrganization>>("/organizations", {
    name: params.name,
  });
  return { ...mapOrganization(res.data, 1), my_role: "owner", is_default: false };
}

/** First organization = active organization (see header note). */
async function resolveActiveOrganizationId(): Promise<string> {
  const organizations = await fetchMyOrganizations();
  const active = organizations[0];
  if (!active) {
    throw new Error("No organization found for this account.");
  }
  return active.id;
}

export async function fetchOrgMembers(): Promise<OrgMemberSummary[]> {
  const organizationId = await resolveActiveOrganizationId();
  const res = await api.get<Envelope<LaravelMember[]>>(
    `/organizations/${organizationId}/members`
  );
  return (res.data || []).map((member) => {
    const userId = String(member.user_id ?? member.user?.id ?? member.id);
    return {
      id: userId,
      organization_id: organizationId,
      account_id: userId,
      email: member.email || member.user?.email || "",
      name: member.name || member.user?.name || member.email || "Member",
      avatar_url: null,
      role: toOrgRole(member.role),
      status: "active" as const,
      joined_at: member.joined_at ?? null,
    };
  });
}

export async function inviteOrgMembers(
  invites: Array<{
    email: string;
    role: "admin" | "editor" | "viewer" | "billing" | "member";
    message?: string;
  }>
): Promise<{
  results: Array<{
    index: number;
    status: number;
    member_id?: string;
    invite_token?: string;
    invite_url?: string;
    email?: string;
    role?: string;
    error?: string;
  }>;
}> {
  const organizationId = await resolveActiveOrganizationId();
  const results: Array<{
    index: number;
    status: number;
    member_id?: string;
    invite_token?: string;
    invite_url?: string;
    email?: string;
    role?: string;
    error?: string;
  }> = [];

  // Laravel creates one invite per request; a failure for one address
  // (e.g. already a member) must not hide the others, so each result
  // carries its own status/error instead of throwing on the first failure.
  for (const [index, invite] of invites.entries()) {
    try {
      const res = await api.post<Envelope<LaravelInvite>>(
        `/organizations/${organizationId}/invites`,
        { email: invite.email, role: toLaravelRole(invite.role) }
      );
      results.push({
        index,
        status: 201,
        member_id: String(res.data.id),
        invite_token: res.data.token,
        invite_url: res.data.invite_url,
        email: res.data.email,
        role: res.data.role,
      });
    } catch (err) {
      const status =
        err && typeof err === "object" && "statusCode" in err
          ? Number((err as { statusCode: unknown }).statusCode) || 422
          : 422;
      results.push({
        index,
        status,
        email: invite.email,
        error: err instanceof Error ? err.message : "Invitation failed.",
      });
    }
  }

  return { results };
}

/** memberId is the Laravel user id (see OrgMemberSummary.id). */
export async function removeOrgMember(memberId: string): Promise<void> {
  const organizationId = await resolveActiveOrganizationId();
  await api.delete(`/organizations/${organizationId}/members/${memberId}`);
}

export async function changeOrgMemberRole(
  memberId: string,
  role: "admin" | "editor" | "viewer" | "billing" | "member"
): Promise<void> {
  const organizationId = await resolveActiveOrganizationId();
  await api.patch(`/organizations/${organizationId}/members/${memberId}`, {
    role: toLaravelRole(role),
  });
}

export async function acceptOrgInvite(token: string): Promise<{
  organization_id: string;
  member_id: string;
  role: string;
  requires_signup: boolean;
  access_token: string | null;
}> {
  // Laravel requires an authenticated user whose email matches the invite;
  // it returns no access token (the existing session stays in use).
  const res = await api.post<
    Envelope<{
      organization: LaravelOrganization;
      role: string | null;
    }>
  >("/invites/accept", { token });
  return {
    organization_id: String(res.data.organization.id),
    member_id: "",
    role: res.data.role || "member",
    requires_signup: false,
    access_token: null,
  };
}
