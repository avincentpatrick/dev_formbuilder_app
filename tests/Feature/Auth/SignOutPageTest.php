<?php

declare(strict_types=1);

use App\Enums\SettingKey;
use App\Http\Middleware\EnforceTenantTwoFactor;
use App\Models\User;
use App\Services\Settings\TenantSettingRegistry;
use App\Support\Auth\SignInPass;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Cookie;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M277 (`R-57dc6d64`, `D242` A) — the log-out page a browser can open
|--------------------------------------------------------------------------
| iConnect Analytics moved to its own host, so its sign-out can no longer POST to Collection's `/logout`: the form
| would carry Analytics' origin and no Collection CSRF token. Instead it links to Collection's `GET /logout`, a page
| with one Log out button, and that button makes the ordinary `POST /logout`, which clears the session and the shared
| sign-in pass together.
|
| ⚠️ THE GET SIGNS NOBODY OUT. Anything can make a browser GET a URL (a prefetch, an image tag, a pasted link), so
| the page only asks. The case below proves the session survives it.
|
| ⚠️ IT SITS BESIDE THE 2FA INTERSTITIAL, OUTSIDE `verified` AND OUTSIDE EnforceTenantTwoFactor. A member the
| workspace is holding at the verify-your-email page or the two-factor page is exactly someone who may want to leave,
| and a log-out page that bounced them back to the gate would be a link that does nothing. The two HTTP cases and the
| manifest case reddening together is what a "tidy" move into the main group looks like.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->tenant = inboxTenant();

    $this->owner = User::factory()->create();
    enterTenant($this->tenant->id, $this->owner->id);
    makeActiveMember($this->owner, 'owner');

    $this->member = User::factory()->create();
    enterTenant($this->tenant->id, $this->member->id);
    makeActiveMember($this->member, 'viewer');

    enterTenant($this->tenant->id, $this->owner->id);
});

afterEach(fn () => app(PermissionRegistrar::class)->setPermissionsTeamId(null));

const SIGN_OUT_PAGE = 'http://acme.meridian.test/logout';

it('shows a signed-in member the log-out page, and signs nobody out by being opened', function (): void {
    $this->withoutVite();

    $this->actingAs($this->member)
        ->get(SIGN_OUT_PAGE)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('auth/SignOut', false)
            ->where('auth.user.email', $this->member->email)
        );

    $this->assertAuthenticatedAs($this->member);
});

it('sends a guest to the sign-in page', function (): void {
    $this->get(SIGN_OUT_PAGE)->assertRedirect('http://acme.meridian.test/login');
});

it('still opens for a member whose email is not yet verified', function (): void {
    // In the main group `verified` would send this person to /email/verify instead.
    $this->withoutVite();

    $unverified = User::factory()->unverified()->create();
    enterTenant($this->tenant->id, $unverified->id);
    makeActiveMember($unverified, 'viewer');

    $this->actingAs($unverified)
        ->get(SIGN_OUT_PAGE)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('auth/SignOut', false));
});

it('still opens for a member the workspace is holding at the two-factor page', function (): void {
    // In the main group EnforceTenantTwoFactor would send this person to /two-factor/required instead.
    $this->withoutVite();

    enterTenant($this->tenant->id, $this->owner->id);
    app(TenantSettingRegistry::class)->put($this->tenant, [SettingKey::SecurityRequireTwoFactor->value => true]);
    app(TenantSettingRegistry::class)->forget();

    // The premise: this member really is being held.
    $this->actingAs($this->member)
        ->get('http://acme.meridian.test/dashboard')
        ->assertRedirect('http://acme.meridian.test/two-factor/required');

    $this->actingAs($this->member)
        ->get(SIGN_OUT_PAGE)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('auth/SignOut', false));
});

it('keeps the page structurally outside the email and two-factor gates', function (): void {
    $route = Route::getRoutes()->getByName('logout.page');

    expect($route)->not->toBeNull('no route is named logout.page')
        ->and($route?->methods())->toBe(['GET', 'HEAD'])
        ->and($route?->uri())->toBe('logout');

    $middleware = $route?->gatherMiddleware() ?? [];

    expect($middleware)->toContain('auth')
        ->not->toContain('verified')
        ->not->toContain(EnforceTenantTwoFactor::class);

    // And both gates really are on the app, so the assertions above are not vacuous.
    $dashboard = Route::getRoutes()->getByName('dashboard')?->gatherMiddleware() ?? [];

    expect($dashboard)->toContain('verified')->toContain(EnforceTenantTwoFactor::class);
});

it('leaves the POST that the button sends signing out and clearing the shared pass', function (): void {
    config(['session.signin_pass_domain' => 'meridian.test', 'session.driver' => 'array']);

    $response = $this->actingAs($this->member)->post(SIGN_OUT_PAGE);

    $this->assertGuest();

    $cookie = collect($response->headers->getCookies())->first(fn (Cookie $c): bool => $c->getName() === SignInPass::COOKIE);
    expect($cookie)->not->toBeNull('sign-out sent no cleared pass')
        ->and($cookie?->getDomain())->toBe('meridian.test')
        ->and($cookie?->isCleared())->toBeTrue();
});
