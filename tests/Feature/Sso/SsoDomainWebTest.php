<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\DomainVerificationFailure;
use App\Enums\PlanTier;
use App\Models\Audit;
use App\Models\SsoVerifiedDomain;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Entitlements\EntitlementService;
use App\Services\Sso\SsoDomainService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| The email-domains card on /settings/sso (M293, `R-387dd26e`, ADR-0016 §D34) — a workspace claims, checks and
| releases its own SSO email domain, which only the operator's `sso:domains` command could do before.
|
| `SsoDomainVerificationTest` proves the FACT (the lifecycle, its RLS isolation, the exact-match predicate);
| this file proves the HTTP surface over it: the routes, their gates, the refusal wording, and the `sso_domain`
| audit rows that an authenticated actor now writes and the console still does not.
|
| ⚠️ Both `sso_verified_domains` and `audits` are strict RLS, and the GUC is torn down after every request, so
| every direct read between requests re-enters the tenant first (`ssoDomainRows()` / `ssoDomainAudits()`).
| ⚠️ Enterprise is the only tier carrying `sso_saml`; without assignPlanTier() the plan gate passes through
| and every refusal below would be vacuous.
|--------------------------------------------------------------------------
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'default_locale' => 'en']);
    $this->tenant->domains()->create(['domain' => 'acme']);

    $this->admin = User::factory()->create();
    enterTenant($this->tenant->id, $this->admin->id);
    makeActiveMember($this->admin, 'admin');

    $this->viewer = User::factory()->create();
    makeActiveMember($this->viewer, 'viewer');

    assignPlanTier(PlanTier::Enterprise);

    $this->dns = fakeDns();
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function ssoDomainUrl(string $suffix = ''): string
{
    return 'http://acme.meridian.test/settings/sso/domains'.$suffix;
}

/**
 * This workspace's SSO email-domain rows, re-entering the tenant first (the GUC teardown guard).
 *
 * @return Collection<int, SsoVerifiedDomain>
 */
function ssoDomainRows(Tenant $tenant, User $actor): Collection
{
    enterTenant($tenant->id, $actor->id);

    return SsoVerifiedDomain::query()->orderBy('domain')->get();
}

/**
 * Every `sso_domain` audit row, oldest first, re-entering the tenant first.
 *
 * @return Collection<int, Audit>
 */
function ssoDomainAudits(Tenant $tenant, User $actor): Collection
{
    enterTenant($tenant->id, $actor->id);

    return Audit::query()->where('auditable_type', SsoDomainService::AUDIT_TYPE)->orderBy('id')->get();
}

/** Publish the challenge the service will look for, for the stored row of `$domain`. */
function publishSsoDomainChallenge(Tenant $tenant, User $actor, string $domain): void
{
    enterTenant($tenant->id, $actor->id);
    $row = SsoVerifiedDomain::query()->where('domain', $domain)->firstOrFail();

    /** @var SsoDomainService $service */
    $service = app(SsoDomainService::class);

    test()->dns->publish($service->challengeName($domain), [$service->expectedValue($row->verification_token)]);
}

/*
|--------------------------------------------------------------------------
| The lifecycle over HTTP
|--------------------------------------------------------------------------
*/

it('claims, verifies and releases a domain from the settings page', function (): void {
    $this->actingAs($this->admin)
        ->post(ssoDomainUrl(), ['domain' => 'acme.test'])
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success')
        ->assertSessionHas('toast.message', 'acme.test added. Publish the TXT record shown for it, then check it.');

    $row = ssoDomainRows($this->tenant, $this->admin)->sole();
    expect($row->domain)->toBe('acme.test')
        ->and($row->isVerified())->toBeFalse()
        ->and($row->created_by)->toBe($this->admin->id);

    publishSsoDomainChallenge($this->tenant, $this->admin, 'acme.test');

    $this->actingAs($this->admin)
        ->post(ssoDomainUrl('/acme.test/verify'))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success')
        ->assertSessionHas('toast.message', fn (string $m): bool => str_contains($m, 'acme.test is verified'));

    expect(ssoDomainRows($this->tenant, $this->admin)->sole()->isVerified())->toBeTrue();

    $this->actingAs($this->admin)
        ->delete(ssoDomainUrl('/acme.test'))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success')
        // The consequence an admin is least likely to have in mind: the release stops new joiners, never members.
        ->assertSessionHas('toast.message', fn (string $m): bool => str_contains($m, 'members already here are unaffected'));

    expect(ssoDomainRows($this->tenant, $this->admin))->toHaveCount(0);
});

it('normalises what an admin pastes: a leading at-sign, capitals and a trailing root dot', function (): void {
    $this->actingAs($this->admin)
        ->post(ssoDomainUrl(), ['domain' => '  @Acme.Test.  '])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(ssoDomainRows($this->tenant, $this->admin)->sole()->domain)->toBe('acme.test');
});

it('refuses something that is not a domain, in words an admin can act on', function (string $input): void {
    $this->actingAs($this->admin)
        ->post(ssoDomainUrl(), ['domain' => $input])
        ->assertSessionHasErrors(['domain']);

    expect(ssoDomainRows($this->tenant, $this->admin))->toHaveCount(0);
})->with([
    'an email address' => ['ada@acme.test'],
    'a bare label' => ['localhost'],
    'a URL' => ['https://acme.test/'],
    'empty' => [''],
]);

it('tells an admin what is missing when the check finds no record, and keeps the domain pending', function (): void {
    $this->actingAs($this->admin)->post(ssoDomainUrl(), ['domain' => 'acme.test'])->assertRedirect();

    $this->actingAs($this->admin)
        ->post(ssoDomainUrl('/acme.test/verify'))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'error')
        ->assertSessionHas('toast.message', fn (string $m): bool => str_contains($m, 'No TXT record found for acme.test'));

    $row = ssoDomainRows($this->tenant, $this->admin)->sole();
    expect($row->isVerified())->toBeFalse()
        ->and($row->verification_failure_reason)->toBe(DomainVerificationFailure::NotFound);
});

it('says a lookup failure is nothing to fix on the admin’s side', function (): void {
    $this->actingAs($this->admin)->post(ssoDomainUrl(), ['domain' => 'acme.test'])->assertRedirect();
    $this->dns->failing = true;

    $this->actingAs($this->admin)
        ->post(ssoDomainUrl('/acme.test/verify'))
        ->assertSessionHas('toast.type', 'error')
        ->assertSessionHas('toast.message', fn (string $m): bool => str_contains($m, 'Nothing to fix on your side'));
});

it('returns 404 for a domain this workspace has not claimed', function (string $method, string $suffix): void {
    $this->actingAs($this->admin)->call($method, ssoDomainUrl($suffix))->assertNotFound();
})->with([
    'verify' => ['POST', '/nobody.test/verify'],
    'release' => ['DELETE', '/nobody.test'],
]);

it('cannot reach another workspace’s domain, even by its exact name', function (): void {
    $globex = Tenant::create(['name' => 'Globex', 'slug' => 'globex', 'default_locale' => 'en']);
    TenantContext::runFor((string) $globex->getKey(), function (): void {
        SsoVerifiedDomain::factory()->forDomain('globex.test')->create();
    });

    $this->actingAs($this->admin)->post(ssoDomainUrl('/globex.test/verify'))->assertNotFound();
    $this->actingAs($this->admin)->delete(ssoDomainUrl('/globex.test'))->assertNotFound();

    $stillThere = TenantContext::runFor((string) $globex->getKey(), fn (): int => SsoVerifiedDomain::query()->count());
    expect($stillThere)->toBe(1);
});

/*
|--------------------------------------------------------------------------
| The gates
|--------------------------------------------------------------------------
*/

it('refuses every domain route to a member without tenant.settings.manage', function (string $method, string $suffix): void {
    enterTenant($this->tenant->id, $this->admin->id);
    SsoVerifiedDomain::factory()->forDomain('acme.test')->create();

    $this->actingAs($this->viewer)->call($method, ssoDomainUrl($suffix), ['domain' => 'other.test'])->assertForbidden();

    expect(ssoDomainRows($this->tenant, $this->admin))->toHaveCount(1);
})->with([
    'claim' => ['POST', ''],
    'verify' => ['POST', '/acme.test/verify'],
    'release' => ['DELETE', '/acme.test'],
]);

it('gates claiming and checking on the Enterprise feature but leaves the release open', function (): void {
    // The asymmetry of the connection routes (ADR-0016 §D5): claiming and checking widen what single sign-on may
    // admit, so they need the plan; giving a domain up narrows it, so a downgraded workspace can always do it.
    enterTenant($this->tenant->id, $this->admin->id);
    SsoVerifiedDomain::factory()->forDomain('acme.test')->create();

    assignPlanTier(PlanTier::Business);
    app()->forgetInstance(EntitlementService::class);

    $this->actingAs($this->admin)
        ->post(ssoDomainUrl(), ['domain' => 'other.test'])
        ->assertRedirect()->assertSessionHas('toast.type', 'error');

    publishSsoDomainChallenge($this->tenant, $this->admin, 'acme.test');
    $this->actingAs($this->admin)
        ->post(ssoDomainUrl('/acme.test/verify'))
        ->assertRedirect()->assertSessionHas('toast.type', 'error');

    $rows = ssoDomainRows($this->tenant, $this->admin);
    expect($rows)->toHaveCount(1)->and($rows->sole()->isVerified())->toBeFalse();

    $this->actingAs($this->admin)->delete(ssoDomainUrl('/acme.test'))->assertRedirect();
    expect(ssoDomainRows($this->tenant, $this->admin))->toHaveCount(0);
});

/*
|--------------------------------------------------------------------------
| The audit rows
|--------------------------------------------------------------------------
*/

it('audits a claim, a verify that changes the status, and a release, keyed on the tenant and never with the token', function (): void {
    $this->actingAs($this->admin)->post(ssoDomainUrl(), ['domain' => 'acme.test'])->assertRedirect();
    publishSsoDomainChallenge($this->tenant, $this->admin, 'acme.test');
    $token = ssoDomainRows($this->tenant, $this->admin)->sole()->verification_token;

    $this->actingAs($this->admin)->post(ssoDomainUrl('/acme.test/verify'))->assertSessionHas('toast.type', 'success');
    $this->actingAs($this->admin)->delete(ssoDomainUrl('/acme.test'))->assertRedirect();

    $audits = ssoDomainAudits($this->tenant, $this->admin);

    expect($audits->pluck('event')->all())->toBe([AuditEvent::Created, AuditEvent::Updated, AuditEvent::Deleted]);

    foreach ($audits as $audit) {
        expect($audit->auditable_id)->toBe($this->tenant->id)
            ->and($audit->user_id)->toBe($this->admin->id)
            ->and(json_encode([$audit->old_values, $audit->new_values]))->not->toContain($token);
    }

    [$created, $verified, $released] = $audits->all();
    expect($created->old_values)->toBeNull()
        ->and($created->new_values)->toMatchArray(['domain' => 'acme.test', 'status' => 'pending'])
        ->and($verified->old_values)->toBe(['domain' => 'acme.test', 'status' => 'pending'])
        ->and($verified->new_values)->toMatchArray(['domain' => 'acme.test', 'status' => 'verified'])
        // The row is hard-deleted, so this entry is all that remains of the proof: it says the domain was verified.
        ->and($released->old_values)->toMatchArray(['domain' => 'acme.test', 'status' => 'verified'])
        ->and($released->new_values)->toBeNull();
});

it('writes no audit row for a check that changes nothing', function (): void {
    $this->actingAs($this->admin)->post(ssoDomainUrl(), ['domain' => 'acme.test'])->assertRedirect();

    // Not found: still pending, nothing to account for.
    $this->actingAs($this->admin)->post(ssoDomainUrl('/acme.test/verify'))->assertSessionHas('toast.type', 'error');

    // Verified, then checked again: already verified, nothing changed.
    publishSsoDomainChallenge($this->tenant, $this->admin, 'acme.test');
    $this->actingAs($this->admin)->post(ssoDomainUrl('/acme.test/verify'))->assertSessionHas('toast.type', 'success');
    $this->actingAs($this->admin)->post(ssoDomainUrl('/acme.test/verify'))->assertSessionHas('toast.type', 'success');

    expect(ssoDomainAudits($this->tenant, $this->admin)->pluck('event')->all())
        ->toBe([AuditEvent::Created, AuditEvent::Updated]);
});

it('audits a pending re-claim as the challenge issued again', function (): void {
    $this->actingAs($this->admin)->post(ssoDomainUrl(), ['domain' => 'acme.test'])->assertRedirect();
    $this->actingAs($this->admin)->post(ssoDomainUrl(), ['domain' => 'acme.test'])->assertRedirect();

    $audits = ssoDomainAudits($this->tenant, $this->admin);
    expect($audits->pluck('event')->all())->toBe([AuditEvent::Created, AuditEvent::Updated])
        ->and($audits->last()->new_values)->toMatchArray(['domain' => 'acme.test', 'challenge' => 'issued again']);
});

it('writes no audit row from the console, which has no actor', function (): void {
    TenantContext::flush();
    $this->artisan('sso:domains', ['tenant' => 'acme', '--claim' => 'acme.test'])->assertExitCode(0);

    publishSsoDomainChallenge($this->tenant, $this->admin, 'acme.test');
    TenantContext::flush();
    $this->artisan('sso:domains', ['tenant' => 'acme', '--verify' => 'acme.test'])->assertExitCode(0);

    TenantContext::flush();
    $this->artisan('sso:domains', ['tenant' => 'acme', '--release' => 'acme.test'])->assertExitCode(0);

    expect(ssoDomainRows($this->tenant, $this->admin))->toHaveCount(0)
        ->and(ssoDomainAudits($this->tenant, $this->admin))->toHaveCount(0);
});
