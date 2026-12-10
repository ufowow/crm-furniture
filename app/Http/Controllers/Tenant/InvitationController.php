<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\User;
use App\Services\LimitService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InvitationController extends Controller
{
    public function __construct(
        protected TenantContext $context,
        protected LimitService $limits,
    ) {}

    /**
     * Invite an employee by email or phone, optionally with a role (spec §6.5).
     * The invited member occupies a seat of the tariff (spec §10).
     */
    public function store(Request $request): RedirectResponse
    {
        $tenant = $this->context->tenant();

        if (! $tenant) {
            return redirect()->route('tenant.select');
        }

        $this->limits->assertAllowed($tenant, LimitService::USERS);

        $data = $request->validate([
            'email' => ['nullable', 'required_without:phone', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:255'],
            'role_id' => [
                'nullable',
                Rule::exists('roles', 'id')->where('tenant_id', $tenant->id)->withoutTrashed(),
            ],
        ]);

        $user = User::query()
            ->when($data['email'] ?? null, fn ($query, $email) => $query->where('email', $email))
            ->when($data['phone'] ?? null, fn ($query, $phone) => $query->where('phone', $phone))
            ->first();

        if (! $user) {
            $user = User::create([
                'name' => null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'password' => Str::random(32),
            ]);
        }

        $membershipExists = $user->memberships()->where('tenant_id', $tenant->id)->exists();

        if ($membershipExists) {
            throw ValidationException::withMessages([
                'email' => __('Пользователь уже состоит в этой мастерской.'),
            ]);
        }

        $membership = $user->memberships()->create([
            'tenant_id' => $tenant->id,
            'role_id' => $data['role_id'] ?? null,
            'status' => Membership::STATUS_INVITED,
        ]);

        // Back to the screen the invitation was sent from; the workspace selection
        // page stays the fallback so the invite link is always shown somewhere.
        return redirect()
            ->back(fallback: route('tenant.select'))
            ->with('invite_url', URL::signedRoute('invitation.accept', $membership));
    }

    /**
     * Display the password form behind a signed link.
     */
    public function show(Membership $membership): View
    {
        $this->assertInvitable($membership);

        return view('invitations.accept', [
            'membership' => $membership,
            'acceptUrl' => URL::signedRoute('invitation.accept.store', $membership),
        ]);
    }

    /**
     * Accept an invitation: set the password and activate the membership.
     */
    public function accept(Request $request, Membership $membership): RedirectResponse
    {
        $this->assertInvitable($membership);

        $data = $request->validate([
            'name' => [$membership->user->name ? 'nullable' : 'required', 'string', 'max:255'],
            'email' => [
                $membership->user->email ? 'nullable' : 'required',
                'string',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($membership->user_id),
            ],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $membership->user->fill(array_filter([
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
        ]))->save();

        $membership->update(['status' => Membership::STATUS_ACTIVE]);

        Auth::login($membership->user);
        $request->session()->regenerate();
        $request->session()->put('tenant_id', $membership->tenant_id);

        return redirect()->route('dashboard');
    }

    protected function assertInvitable(Membership $membership): void
    {
        abort_if($membership->status !== Membership::STATUS_INVITED, 403);
    }
}
