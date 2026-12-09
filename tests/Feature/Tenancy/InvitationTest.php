<?php

namespace Tests\Feature\Tenancy;

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private function createMember(): array
    {
        $user = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $ownerRole = collect(app(RoleService::class)->createPresets($tenant))->firstWhere('is_owner', true);
        $user->memberships()->create(['tenant_id' => $tenant->id, 'role_id' => $ownerRole->id, 'status' => 'active']);

        return [$user, $tenant];
    }

    private function createInvitedMembership(string $email = 'worker@example.com'): Membership
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['email' => $email]);

        return Membership::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'invited',
        ]);
    }

    public function test_member_can_invite_user_by_email(): void
    {
        [$user, $tenant] = $this->createMember();

        $response = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->post('/tenant/invitations', [
                'email' => 'worker@example.com',
            ]);

        $membership = Membership::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'invited')
            ->first();

        $this->assertNotNull($membership);
        $this->assertNull($membership->role_id);
        $this->assertSame('worker@example.com', $membership->user->email);
        $response->assertRedirect(route('tenant.select', absolute: false));
    }

    public function test_member_can_invite_user_by_phone(): void
    {
        [$user, $tenant] = $this->createMember();

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->post('/tenant/invitations', [
                'phone' => '+79990000000',
            ]);

        $membership = Membership::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'invited')
            ->first();

        $this->assertNotNull($membership);
        $this->assertNull($membership->user->email);
        $this->assertSame('+79990000000', $membership->user->phone);
    }

    public function test_invitation_requires_email_or_phone(): void
    {
        [$user, $tenant] = $this->createMember();

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->post('/tenant/invitations', [])
            ->assertSessionHasErrors(['email', 'phone']);
    }

    public function test_invited_user_can_accept_via_signed_link(): void
    {
        $membership = $this->createInvitedMembership();

        $this->get(URL::signedRoute('invitation.accept', $membership))->assertOk();

        $response = $this->post(URL::signedRoute('invitation.accept.store', $membership), [
            'name' => 'Worker',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $this->assertSame('Worker', $membership->user->fresh()->name);
        $this->assertSame('active', $membership->fresh()->status);
        $this->assertSame($membership->tenant_id, session('tenant_id'));
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_accept_link_is_rejected_without_valid_signature(): void
    {
        $membership = $this->createInvitedMembership();

        $this->get(route('invitation.accept', $membership))->assertForbidden();

        $this->post(route('invitation.accept.store', $membership), [
            'name' => 'Worker',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertForbidden();

        $this->assertGuest();
        $this->assertSame('invited', $membership->fresh()->status);
    }
}
