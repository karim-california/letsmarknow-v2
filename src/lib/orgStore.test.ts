import { describe, it, expect, beforeEach, vi } from "vitest";
import {
  fetchMyOrganizations,
  createOrganization,
  fetchOrgMembers,
  inviteOrgMembers,
  removeOrgMember,
  changeOrgMemberRole,
  acceptOrgInvite,
} from "./orgStore";
import { api } from "./apiClient";

const laravelOrg = {
  id: "org-1",
  name: "Personal",
  slug: "personal",
  owner_id: "user-1",
  description: null,
  created_at: "2026-12-28T00:00:00Z",
  updated_at: "2026-12-28T00:00:00Z",
  pivot: { role: "owner" },
};

describe("orgStore (Laravel)", () => {
  beforeEach(() => {
    vi.restoreAllMocks();
  });

  it("fetchMyOrganizations maps Laravel org + pivot.role", async () => {
    vi.spyOn(api, "get").mockResolvedValueOnce({ data: [laravelOrg] });
    const result = await fetchMyOrganizations();
    expect(result).toHaveLength(1);
    expect(result[0].name).toBe("Personal");
    expect(result[0].my_role).toBe("owner");
    expect(result[0].is_default).toBe(true);
    expect(api.get).toHaveBeenCalledWith("/organizations");
  });

  it("createOrganization posts only {name} to /organizations", async () => {
    vi.spyOn(api, "post").mockResolvedValueOnce({
      data: { ...laravelOrg, id: "org-2", name: "Engineering", slug: "engineering", pivot: undefined },
    });
    const result = await createOrganization({ name: "Engineering", theme: "indigo" });
    expect(result.id).toBe("org-2");
    expect(result.my_role).toBe("owner");
    expect(api.post).toHaveBeenCalledWith("/organizations", { name: "Engineering" });
  });

  it("fetchOrgMembers resolves first org then GET /organizations/{id}/members", async () => {
    vi.spyOn(api, "get")
      .mockResolvedValueOnce({ data: [laravelOrg] })
      .mockResolvedValueOnce({
        data: [
          {
            id: "user-1",
            user_id: "user-1",
            name: "Alice",
            email: "alice@example.com",
            role: "owner",
            joined_at: "2026-12-28T00:00:00Z",
            user: { id: "user-1", name: "Alice", email: "alice@example.com" },
          },
          {
            id: "user-2",
            user_id: "user-2",
            name: "Bob",
            email: "bob@example.com",
            role: "member",
            joined_at: null,
          },
        ],
      });
    const result = await fetchOrgMembers();
    expect(result).toHaveLength(2);
    expect(result[0].organization_id).toBe("org-1");
    expect(result[0].account_id).toBe("user-1");
    expect(result[1].role).toBe("member");
    expect(result[1].status).toBe("active");
    expect(api.get).toHaveBeenNthCalledWith(1, "/organizations");
    expect(api.get).toHaveBeenNthCalledWith(2, "/organizations/org-1/members");
  });

  it("inviteOrgMembers posts per-email invites, mapping editor->member and billing->viewer", async () => {
    vi.spyOn(api, "get").mockResolvedValueOnce({ data: [laravelOrg] });
    vi.spyOn(api, "post")
      .mockResolvedValueOnce({
        data: {
          id: "inv-1",
          organization_id: "org-1",
          email: "bob@example.com",
          role: "member",
          token: "plain-token",
          invite_url: "https://letsmarknow.riseup-asia.co/invite/plain-token",
        },
      })
      .mockResolvedValueOnce({
        data: {
          id: "inv-2",
          organization_id: "org-1",
          email: "carol@example.com",
          role: "viewer",
          token: "plain-token-2",
          invite_url: "https://letsmarknow.riseup-asia.co/invite/plain-token-2",
        },
      });

    const result = await inviteOrgMembers([
      { email: "bob@example.com", role: "editor" },
      { email: "carol@example.com", role: "billing" },
    ]);
    expect(api.post).toHaveBeenNthCalledWith(1, "/organizations/org-1/invites", {
      email: "bob@example.com",
      role: "member",
    });
    expect(api.post).toHaveBeenNthCalledWith(2, "/organizations/org-1/invites", {
      email: "carol@example.com",
      role: "viewer",
    });
    expect(result.results[0].status).toBe(201);
    expect(result.results[0].invite_token).toBe("plain-token");
    expect(result.results[0].invite_url).toContain("/invite/plain-token");
  });

  it("inviteOrgMembers reports a per-invite error instead of throwing", async () => {
    vi.spyOn(api, "get").mockResolvedValueOnce({ data: [laravelOrg] });
    const { ApiError } = await import("./apiClient");
    vi.spyOn(api, "post").mockRejectedValueOnce(
      new ApiError(422, {
        code: "VALIDATION_ERROR",
        message: "That person is already a member of this organization.",
      })
    );
    const result = await inviteOrgMembers([{ email: "alice@example.com", role: "admin" }]);
    expect(result.results[0].status).toBe(422);
    expect(result.results[0].error).toContain("already a member");
  });

  it("removeOrgMember deletes /organizations/{org}/members/{userId}", async () => {
    vi.spyOn(api, "get").mockResolvedValueOnce({ data: [laravelOrg] });
    vi.spyOn(api, "delete").mockResolvedValueOnce({ data: { removed: true, user_id: "user-2" } });
    await removeOrgMember("user-2");
    expect(api.delete).toHaveBeenCalledWith("/organizations/org-1/members/user-2");
  });

  it("changeOrgMemberRole patches with the mapped Laravel role", async () => {
    vi.spyOn(api, "get").mockResolvedValueOnce({ data: [laravelOrg] });
    vi.spyOn(api, "patch").mockResolvedValueOnce({
      data: { organization_id: "org-1", user_id: "user-2", role: "admin" },
    });
    await changeOrgMemberRole("user-2", "admin");
    expect(api.patch).toHaveBeenCalledWith("/organizations/org-1/members/user-2", {
      role: "admin",
    });
  });

  it("acceptOrgInvite posts /invites/accept and maps {organization, role}", async () => {
    vi.spyOn(api, "post").mockResolvedValueOnce({
      data: { organization: laravelOrg, role: "member" },
    });
    const result = await acceptOrgInvite("token-123");
    expect(result.organization_id).toBe("org-1");
    expect(result.role).toBe("member");
    expect(result.requires_signup).toBe(false);
    expect(result.access_token).toBeNull();
    expect(api.post).toHaveBeenCalledWith("/invites/accept", { token: "token-123" });
  });
});
