<?php

declare(strict_types=1);

use App\Enums\TenantUserStatus;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M259 (`R-72af89da`) — the console counts invitations, so `D33`'s "watch invitation volume on the testing
| server" has something to watch with.
|
| `invite()` writes no audit row, so the count is `tenant_users.invited_at`: an ADDRESS invited in the
| window, at its latest send. A re-send overwrites the date on the same row, so it counts once — what the
| page says under the numbers.
|
| ⚠️ Every read here adopts a workspace's context on the DEFAULT connection, inside RefreshDatabase's open
| transaction, so ordinary factory rows are visible — the TenantDetailConsoleTest arrangement, not I7a's
| committed fixtures.
|
| ⚠️ Pest helpers are GLOBAL across the suite, hence the `m259` prefix. `leaveTenant()` and `consoleAdmin()`
| belong to TenantDetailConsoleTest and are not callable from a single-file run of this one.
*/

$m259Admin = fn (string $path): string => 'http://'.config('tenancy.central_domain')."/admin{$path}";

/** No tenant, no team: the state a real central-host request starts in. */
function m259LeaveTenant(): void
{
    TenantContext::applyLocal(null);
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
}

/** One membership row in the CURRENT tenant's context, shaped the way `invite()`/`accept()`/`decline()` leave it. */
function m259Membership(TenantUserStatus $status, ?Carbon $invitedAt, ?Carbon $expiresAt = null): TenantUser
{
    return TenantUser::create([
        'user_id' => User::factory()->create()->id,
        'status' => $status,
        'invited_role_id' => catalogRole('viewer'),
        'invited_at' => $invitedAt,
        'invite_expires_at' => $expiresAt ?? $invitedAt?->copy()->addDays(7),
        'joined_at' => $status === TenantUserStatus::Active ? now() : null,
    ]);
}

/** A workspace holding `$recent` pending invitations sent today. */
function m259Workspace(string $slug, int $recent): Tenant
{
    $tenant = inboxTenant($slug);
    enterTenant($tenant->id);

    for ($i = 0; $i < $recent; $i++) {
        m259Membership(TenantUserStatus::Invited, now());
    }

    m259LeaveTenant();

    return $tenant;
}

/**
 * The list's rows keyed by workspace id. Read from the page's props rather than by position, so a workspace
 * another fixture left behind cannot shift the row a case asserts.
 *
 * @return array<string, array<string, mixed>>
 */
function m259ListRows(TestResponse $response): array
{
    /** @var list<array<string, mixed>> $rows */
    $rows = $response->viewData('page')['props']['tenants'];

    return array_column($rows, null, 'id');
}

/** @return array<string, mixed> */
function m259DetailInvitations(TestResponse $response): array
{
    return $response->viewData('page')['props']['invitations'];
}

beforeEach(function (): void {
    TenantContext::flush();
    confirmPasswordNow(); // the console carries `step-up` (I8a)
    (new RolePermissionSeeder)->run();
});

/* ── The list ────────────────────────────────────────────────────────────────────────────────────────── */

it('shows each workspace its own invitations on the list, not the first one\'s or none', function () use ($m259Admin): void {
    // ⭐ Two workspaces with DIFFERENT counts. The list adopts each workspace's context in turn; a read that
    // kept the first one's context would show 3 twice, and one that adopted none would show 0 twice —
    // strict RLS returns no `tenant_users` row at all outside a context, silently.
    $this->withoutVite();
    $alpha = m259Workspace('m259-alpha', 3);
    $bravo = m259Workspace('m259-bravo', 1);

    $response = $this->actingAs(User::factory()->superAdmin()->confirmedTwoFactor()->create())
        ->get($m259Admin('/tenants'))
        ->assertOk();

    $rows = m259ListRows($response);
    expect($rows[$alpha->id]['invitations_recent'])->toBe(3)
        ->and($rows[$bravo->id]['invitations_recent'])->toBe(1);
});

it('leaves no workspace context behind after the list has read every workspace', function () use ($m259Admin): void {
    $this->withoutVite();
    m259Workspace('m259-noleak-a', 1);
    m259Workspace('m259-noleak-b', 2);

    $this->actingAs(User::factory()->superAdmin()->confirmedTwoFactor()->create())
        ->get($m259Admin('/tenants'))
        ->assertOk();

    // The GUC is `SET LOCAL`, and RefreshDatabase's outer transaction makes the list's own transaction a
    // savepoint, so a workspace id left set would survive to here. Measured: a cleared placeholder GUC reads
    // back as '' in a session that has set it before, not as NULL — so "no workspace" is either.
    expect(TenantContext::currentTenantId())->toBeNull()
        ->and(DB::selectOne("select current_setting('app.current_tenant_id', true) as v")->v)->toBeIn([null, '']);
});

/* ── What counts ─────────────────────────────────────────────────────────────────────────────────────── */

it('counts an invitation sent inside the last seven days and not one sent before them', function () use ($m259Admin): void {
    $this->withoutVite();
    $tenant = inboxTenant('m259-window');
    enterTenant($tenant->id);
    m259Membership(TenantUserStatus::Invited, now()->subDays(6));
    m259Membership(TenantUserStatus::Invited, now()->subDays(8)); // lapsed a day ago, and outside the window
    m259LeaveTenant();

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    expect(m259ListRows($this->actingAs($admin)->get($m259Admin('/tenants'))->assertOk())[$tenant->id]['invitations_recent'])
        ->toBe(1);
    expect(m259DetailInvitations($this->actingAs($admin)->get($m259Admin("/tenants/{$tenant->id}"))->assertOk()))
        ->toBe(['window_days' => 7, 'recent' => 1, 'pending' => 1]);
});

it('counts a re-sent invitation once, by its latest send', function () use ($m259Admin): void {
    // `invite()` reuses the address's row — `(tenant_id, user_id)` is unique — and overwrites `invited_at`.
    // So an invitation first sent a fortnight ago and sent again today is one address, inside the window.
    $this->withoutVite();
    $tenant = inboxTenant('m259-resend');
    enterTenant($tenant->id);
    $row = m259Membership(TenantUserStatus::Invited, now()->subDays(14));
    $row->fill(['invited_at' => now(), 'invite_expires_at' => now()->addDays(7)])->save();
    m259LeaveTenant();

    expect(m259DetailInvitations(
        $this->actingAs(User::factory()->superAdmin()->confirmedTwoFactor()->create())
            ->get($m259Admin("/tenants/{$tenant->id}"))
            ->assertOk()
    ))->toBe(['window_days' => 7, 'recent' => 1, 'pending' => 1]);
});

it('counts accepted and declined invitations as sent, and only an open one as awaiting an answer', function () use ($m259Admin): void {
    // `accept()` and `decline()` leave `invited_at` alone, so both are invitations this workspace SENT this
    // week. Only the one still open — status invited, not yet lapsed — is awaiting an answer.
    $this->withoutVite();
    $tenant = inboxTenant('m259-answers');
    enterTenant($tenant->id);
    m259Membership(TenantUserStatus::Invited, now()->subDays(1));
    m259Membership(TenantUserStatus::Active, now()->subDays(2));
    m259Membership(TenantUserStatus::Declined, now()->subDays(3));
    m259LeaveTenant();

    expect(m259DetailInvitations(
        $this->actingAs(User::factory()->superAdmin()->confirmedTwoFactor()->create())
            ->get($m259Admin("/tenants/{$tenant->id}"))
            ->assertOk()
    ))->toBe(['window_days' => 7, 'recent' => 3, 'pending' => 1]);
});

it('does not count a lapsed invitation as awaiting an answer', function () use ($m259Admin): void {
    // Status still `invited`, but `invite_expires_at` has passed: the link no longer works, so nobody is
    // waiting on it. Sent five days ago with a short life, so it is still inside the window.
    $this->withoutVite();
    $tenant = inboxTenant('m259-lapsed');
    enterTenant($tenant->id);
    m259Membership(TenantUserStatus::Invited, now()->subDays(5), now()->subDay());
    m259LeaveTenant();

    expect(m259DetailInvitations(
        $this->actingAs(User::factory()->superAdmin()->confirmedTwoFactor()->create())
            ->get($m259Admin("/tenants/{$tenant->id}"))
            ->assertOk()
    ))->toBe(['window_days' => 7, 'recent' => 1, 'pending' => 0]);
});

it('does not count a member who joined without an invitation', function () use ($m259Admin): void {
    // The self-serve doors (`attachMember()`) and the founding owner leave `invited_at` null.
    $this->withoutVite();
    $tenant = inboxTenant('m259-selfserve');
    enterTenant($tenant->id);
    makeActiveMember(User::factory()->create(), 'viewer');
    m259LeaveTenant();

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    expect(m259ListRows($this->actingAs($admin)->get($m259Admin('/tenants'))->assertOk())[$tenant->id]['invitations_recent'])
        ->toBe(0);
    expect(m259DetailInvitations($this->actingAs($admin)->get($m259Admin("/tenants/{$tenant->id}"))->assertOk()))
        ->toBe(['window_days' => 7, 'recent' => 0, 'pending' => 0]);
});

it('counts the workspace being viewed, not another one', function () use ($m259Admin): void {
    $this->withoutVite();
    $viewed = m259Workspace('m259-viewed', 2);
    m259Workspace('m259-other', 5);

    expect(m259DetailInvitations(
        $this->actingAs(User::factory()->superAdmin()->confirmedTwoFactor()->create())
            ->get($m259Admin("/tenants/{$viewed->id}"))
            ->assertOk()
    ))->toBe(['window_days' => 7, 'recent' => 2, 'pending' => 2]);
});
