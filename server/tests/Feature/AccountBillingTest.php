<?php

namespace Tests\Feature;

use App\Models\BugReport;
use App\Models\FeatureFlag;
use App\Models\License;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\WorkspaceProvisioner;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountBillingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Organization} */
    private function userWithOrg(array $overrides = []): array
    {
        $user = User::factory()->create($overrides);
        $org = app(WorkspaceProvisioner::class)->provision($user);

        return [$user, $org];
    }

    private function addMember(Organization $org, string $role = 'member', array $overrides = []): User
    {
        $user = User::factory()->create($overrides);
        OrganizationMember::create([
            'organization_id' => $org->id,
            'user_id' => $user->id,
            'role' => $role,
        ]);

        return $user;
    }

    public function test_members_list_role_change_remove_and_guards(): void
    {
        [$owner, $org] = $this->userWithOrg();
        $member = $this->addMember($org);
        $admin = $this->addMember($org, 'admin');

        Sanctum::actingAs($owner);
        $this->getJson("/api/v1/organizations/{$org->id}/members")
            ->assertOk()->assertJsonCount(3, 'data');

        // Owner promotes member to admin.
        $this->patchJson("/api/v1/organizations/{$org->id}/members/{$member->id}", ['role' => 'admin'])
            ->assertOk()->assertJsonPath('data.role', 'admin');

        // Owner cannot be demoted or removed, and cannot leave.
        $this->patchJson("/api/v1/organizations/{$org->id}/members/{$owner->id}", ['role' => 'member'])
            ->assertForbidden();
        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$owner->id}")->assertForbidden();
        $this->postJson("/api/v1/organizations/{$org->id}/leave")->assertForbidden();

        // A plain member cannot change roles or remove people.
        $plain = $this->addMember($org);
        Sanctum::actingAs($plain);
        $this->patchJson("/api/v1/organizations/{$org->id}/members/{$member->id}", ['role' => 'viewer'])
            ->assertForbidden();
        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$member->id}")->assertForbidden();

        // Non-member cannot even see the member list.
        [$outsider] = $this->userWithOrg();
        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/organizations/{$org->id}/members")->assertNotFound();

        // Admin removes a member; member can leave on their own.
        Sanctum::actingAs($admin);
        $this->deleteJson("/api/v1/organizations/{$org->id}/members/{$plain->id}")->assertOk();
        $this->assertDatabaseMissing('organization_members', [
            'organization_id' => $org->id, 'user_id' => $plain->id,
        ]);

        Sanctum::actingAs($member);
        $this->postJson("/api/v1/organizations/{$org->id}/leave")->assertOk();
        $this->assertDatabaseMissing('organization_members', [
            'organization_id' => $org->id, 'user_id' => $member->id,
        ]);
    }

    public function test_invite_create_accept_email_mismatch_and_reuse(): void
    {
        [$owner, $org] = $this->userWithOrg();
        Sanctum::actingAs($owner);

        $response = $this->postJson("/api/v1/organizations/{$org->id}/invites", [
            'email' => 'New@Example.com', 'role' => 'admin',
        ])->assertCreated();
        $token = $response->json('data.token');
        $this->assertNotEmpty($token);
        $response->assertJsonPath('data.email', 'new@example.com');

        // Only the hash is stored, never the plain token.
        $invite = OrganizationInvite::firstOrFail();
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertNotSame($token, $invite->token_hash);
        $this->assertTrue($invite->expires_at->isFuture());

        $this->getJson("/api/v1/organizations/{$org->id}/invites")
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.token');

        // Wrong email cannot accept.
        $wrong = User::factory()->create(['email' => 'wrong@example.com']);
        Sanctum::actingAs($wrong);
        $this->postJson('/api/v1/invites/accept', ['token' => $token])->assertUnprocessable();

        // Invited email joins with the invited role.
        $invitee = User::factory()->create(['email' => 'new@example.com']);
        Sanctum::actingAs($invitee);
        $this->postJson('/api/v1/invites/accept', ['token' => $token])
            ->assertOk()->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.organization.id', $org->id);
        $this->assertNotNull($invite->fresh()->accepted_at);

        // Reusing the same invite fails.
        $this->postJson('/api/v1/invites/accept', ['token' => $token])->assertUnprocessable();

        // Expired invite fails; invite can be deleted by an admin/owner.
        Sanctum::actingAs($owner);
        $expiredToken = $this->postJson("/api/v1/organizations/{$org->id}/invites", [
            'email' => 'late@example.com',
        ])->assertCreated()->json('data.token');
        OrganizationInvite::where('email', 'late@example.com')
            ->update(['expires_at' => now()->subDay()]);
        $late = User::factory()->create(['email' => 'late@example.com']);
        Sanctum::actingAs($late);
        $this->postJson('/api/v1/invites/accept', ['token' => $expiredToken])->assertUnprocessable();

        Sanctum::actingAs($owner);
        $inviteId = OrganizationInvite::where('email', 'late@example.com')->value('id');
        $this->deleteJson("/api/v1/organizations/{$org->id}/invites/{$inviteId}")->assertOk();
        $this->assertDatabaseMissing('organization_invites', ['id' => $inviteId]);
    }

    public function test_account_patch_merges_preferences_and_password_change(): void
    {
        [$user] = $this->userWithOrg([
            'password' => Hash::make('old-password'),
            'preferences' => ['theme' => 'dark', 'nested' => ['a' => 1, 'b' => 2]],
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/account')->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.preferences.theme', 'dark');

        $this->patchJson('/api/v1/account', [
            'name' => 'Renamed User',
            'preferences' => ['default_view_mode' => 'grid', 'nested' => ['b' => 3]],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Renamed User')
            ->assertJsonPath('data.preferences.theme', 'dark')
            ->assertJsonPath('data.preferences.default_view_mode', 'grid')
            ->assertJsonPath('data.preferences.nested.a', 1)
            ->assertJsonPath('data.preferences.nested.b', 3);

        $this->postJson('/api/v1/account/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/account/password', [
            'current_password' => 'old-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk()->assertJsonPath('data.password_updated', true);
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_flags_evaluate_is_deterministic_with_rollout_and_rules(): void
    {
        (new DatabaseSeeder)->run();
        (new DatabaseSeeder)->run(); // idempotent
        $this->assertSame(4, FeatureFlag::count());

        [$user] = $this->userWithOrg();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/flags')->assertOk()->assertJsonCount(4, 'data');

        $keys = ['new_dashboard', 'experimental_mindmap', 'beta_search', 'missing_flag'];
        $first = $this->postJson('/api/v1/flags/evaluate', ['keys' => $keys])
            ->assertOk()->json('data');
        $second = $this->postJson('/api/v1/flags/evaluate', ['keys' => $keys])
            ->assertOk()->json('data');

        $this->assertSame($first, $second, 'Evaluation must be deterministic for the same user.');
        $this->assertTrue($first['new_dashboard']);       // enabled, 100% rollout
        $this->assertFalse($first['experimental_mindmap']); // disabled
        $this->assertFalse($first['missing_flag']);
        $this->assertIsBool($first['beta_search']);        // 50% hash bucket

        // Explicit allow/deny rules beat rollout.
        FeatureFlag::create([
            'key' => 'rule_flag', 'name' => 'Rule flag', 'enabled' => true,
            'rollout_percentage' => 0,
            'rules' => ['allow_emails' => [$user->email]],
        ]);
        FeatureFlag::create([
            'key' => 'denied_flag', 'name' => 'Denied flag', 'enabled' => true,
            'rollout_percentage' => 100,
            'rules' => ['deny_user_ids' => [$user->id]],
        ]);
        $this->postJson('/api/v1/flags/evaluate', ['keys' => ['rule_flag', 'denied_flag']])
            ->assertOk()
            ->assertJsonPath('data.rule_flag', true)
            ->assertJsonPath('data.denied_flag', false);
    }

    public function test_bug_report_upsert_by_session_and_own_only(): void
    {
        [$user] = $this->userWithOrg();
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/v1/bug-reports', [
            'session_id' => 'session-1',
            'title' => 'Save button broken',
            'description' => 'Nothing happens',
            'payload' => ['url' => 'https://example.com'],
            'screenshots' => [['name' => 'shot.png']],
        ])->assertCreated()->json('data');

        $updated = $this->postJson('/api/v1/bug-reports', [
            'session_id' => 'session-1',
            'title' => 'Save button broken (updated)',
            'description' => 'Still nothing',
            'payload' => ['url' => 'https://example.com/other'],
            'screenshots' => [],
        ])->assertOk()->json('data');

        $this->assertSame($created['id'], $updated['id']);
        $this->assertSame(1, BugReport::count());
        $this->assertSame('Save button broken (updated)', $updated['title']);

        $this->getJson('/api/v1/bug-reports')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/bug-reports/{$created['id']}")->assertOk();

        [$other] = $this->userWithOrg();
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/bug-reports')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/bug-reports/{$created['id']}")->assertNotFound();
    }

    public function test_google_unconfigured_returns_503(): void
    {
        config(['services.google.client_id' => null]);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'anything'])
            ->assertStatus(503)
            ->assertJsonPath('error', 'google_not_configured');
    }

    public function test_google_valid_token_creates_user_and_invalid_aud_is_422(): void
    {
        config(['services.google.client_id' => 'test-client-id']);

        $claims = [
            'iss' => 'https://accounts.google.com',
            'aud' => 'test-client-id',
            'sub' => 'google-sub-123',
            'email' => 'google.user@example.com',
            'email_verified' => 'true',
            'name' => 'Google User',
            'exp' => now()->addHour()->timestamp,
        ];
        Http::fake(fn ($request) => str_contains($request->url(), 'bad-token')
            ? Http::response(array_merge($claims, ['aud' => 'someone-elses-client-id', 'sub' => 'other-sub']))
            : Http::response($claims));

        $this->postJson('/api/v1/auth/google', ['id_token' => 'valid-token'])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'google.user@example.com')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['access_token', 'organization']]);

        $user = User::where('email', 'google.user@example.com')->firstOrFail();
        $this->assertSame('google-sub-123', $user->google_id);
        $this->assertNotEmpty($user->organizations()->first(), 'New Google user gets a provisioned workspace.');

        // Second sign-in reuses the same user.
        $this->postJson('/api/v1/auth/google', ['id_token' => 'valid-token'])->assertOk();
        $this->assertSame(1, User::where('email', 'google.user@example.com')->count());

        // Wrong audience is rejected (fake above returns bad aud for 'bad-token').
        $this->postJson('/api/v1/auth/google', ['id_token' => 'bad-token'])
            ->assertUnprocessable();
    }

    public function test_license_issue_redeem_entitlements_and_checkout_503(): void
    {
        (new DatabaseSeeder)->run();
        [$owner, $org] = $this->userWithOrg();
        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/billing/plans')->assertOk()->assertJsonCount(4, 'data');

        // Starts on free with real seeded limits.
        $this->getJson('/api/v1/billing/entitlements')->assertOk()
            ->assertJsonPath('data.plan_key', 'free')
            ->assertJsonPath('data.source', 'free')
            ->assertJsonPath('data.entitlements.max_items', 100);

        // Checkout is honestly unavailable: no provider configured.
        config(['services.billing.provider' => null]);
        $this->postJson('/api/v1/billing/checkout', ['plan_key' => 'pro'])
            ->assertStatus(503)
            ->assertJsonPath('error', 'provider_not_configured');

        // Invalid code is rejected.
        $this->postJson('/api/v1/billing/license/redeem', ['code' => 'LMNL-XXXX-XXXX-XXXX'])
            ->assertUnprocessable();

        // Issue a real license via artisan; plain code printed once, hash stored.
        $exit = Artisan::call('license:issue', ['--plan' => 'pro', '--seats' => 3]);
        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/LMNL-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}/', $output);
        preg_match('/LMNL-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}/', $output, $matches);
        $code = $matches[0];

        $license = License::firstOrFail();
        $this->assertSame(hash('sha256', $code), $license->code_hash);
        $this->assertSame('issued', $license->status);
        $this->assertNull($license->organization_id);

        // Redeem: org gets pro entitlements.
        $this->postJson('/api/v1/billing/license/redeem', ['code' => strtolower($code)])
            ->assertOk()
            ->assertJsonPath('data.redeemed', true)
            ->assertJsonPath('data.entitlements.plan_key', 'pro')
            ->assertJsonPath('data.entitlements.entitlements.max_items', 10000);

        $license->refresh();
        $this->assertSame('redeemed', $license->status);
        $this->assertSame($org->id, $license->organization_id);
        $this->assertNotNull($license->redeemed_at);
        $this->assertDatabaseHas('subscriptions', [
            'organization_id' => $org->id, 'plan_key' => 'pro', 'status' => 'active',
        ]);

        $this->getJson('/api/v1/billing/entitlements')->assertOk()
            ->assertJsonPath('data.plan_key', 'pro')
            ->assertJsonPath('data.entitlements.max_members', 5);

        // The same code cannot be redeemed twice.
        $this->postJson('/api/v1/billing/license/redeem', ['code' => $code])
            ->assertUnprocessable();
    }

    public function test_web_account_team_settings_billing_and_invite_pages(): void
    {
        (new DatabaseSeeder)->run();
        [$owner, $org] = $this->userWithOrg();
        $this->createWebAppFixture();

        // Legacy top-level paths redirect to the SPA, guest or signed in;
        // the SPA screens themselves serve the built index.html.
        foreach (['account', 'settings', 'team', 'billing'] as $path) {
            $this->get('/'.$path)->assertRedirect('/web/'.$path);
            $this->get('/web/'.$path)->assertOk()->assertSee(self::WEBAPP_FIXTURE_MARKER);
        }

        // No POST web checkout; the SPA calls the API, which honestly
        // reports the missing payment provider.
        $this->post('/billing/checkout', ['plan_key' => 'pro'])->assertNotFound();
        Sanctum::actingAs($owner);
        config(['services.billing.provider' => null]);
        $this->postJson('/api/v1/billing/checkout', ['plan_key' => 'pro'])
            ->assertStatus(503)
            ->assertJsonPath('error', 'provider_not_configured');

        // Invite links redirect to the SPA invite screen (valid or not;
        // the SPA + API decide what to show).
        $token = $this->postJson("/api/v1/organizations/{$org->id}/invites", [
            'email' => 'guest@example.com',
        ])->assertCreated()->json('data.token');

        $this->get("/invite/{$token}")->assertRedirect("/web/invite/{$token}");
        $this->get("/web/invite/{$token}")->assertOk()->assertSee(self::WEBAPP_FIXTURE_MARKER);
        $this->get('/invite/not-a-real-token')->assertRedirect('/web/invite/not-a-real-token');
    }
}
