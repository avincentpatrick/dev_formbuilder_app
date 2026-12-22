<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Stancl\Tenancy\Exceptions\NotASubdomainException;
use Stancl\Tenancy\Exceptions\TenantCouldNotBeIdentifiedOnDomainException;

uses(RefreshDatabase::class);

/*
| A web request for a tenant route (e.g. /dashboard, routes/tenant.php) reaches it only through a tenant
| subdomain. Hitting one on the central/non-subdomain host (localhost, 127.0.0.1, the apex) or an unknown
| subdomain must redirect to the central app home — not surface a raw NotASubdomainException /
| TenantCouldNotBeIdentifiedOnDomainException 500 (bootstrap/app.php withExceptions).
|
| The `auth` middleware is priority-ordered BEFORE the tenancy pipeline, so an UNAUTHENTICATED request to a
| tenant route redirects to login and never reaches the tenancy identification (no exception). The failure
| the user hit surfaces once authenticated — hence actingAs() here.
*/

it('redirects a tenant route on the central host to the central home', function (): void {
    // `localhost` is a central domain (config/tenancy.php) → no subdomain → NotASubdomainException.
    $this->actingAs(User::factory()->create())
        ->get('http://localhost/dashboard')
        ->assertRedirect(config('app.url'));
});

it('redirects a tenant route on an unknown subdomain to the central home', function (): void {
    // `ghost` is a subdomain with no tenant → TenantCouldNotBeIdentifiedOnDomainException.
    $this->actingAs(User::factory()->create())
        ->get('http://ghost.localhost/dashboard')
        ->assertRedirect(config('app.url'));
});

/*
| M265 (`R-02fddbe1`): the two redirects above are expected, so neither may write an ERROR with a stack trace. The
| framework reports BEFORE it renders, so the renderer cannot stop the entry — `bootstrap/app.php` says it instead:
| - the central host is not reported at all: the operator's own sign-in lands there (`config/fortify.php` sends a
|   fresh session to `/dashboard`), and so does every stray visit to the apex, `localhost` or a bare address;
| - an unknown host is still reported, at WARNING: it is the fail-closed signal for a workspace whose `domains` row
|   is missing or unusable, and silencing it would send every tester away with nothing in the log.
*/

it('does not report the central host as an error (M265, R-02fddbe1)', function (): void {
    Exceptions::fake([NotASubdomainException::class]);

    $this->actingAs(User::factory()->create())
        ->get('http://localhost/dashboard')
        ->assertRedirect(config('app.url'));

    Exceptions::assertNotReported(NotASubdomainException::class);
});

it('still reports an unknown host — the control on the case above (M265)', function (): void {
    // Anti-vacuity: the fake records what these requests report, so "not reported" above is the rule at work, not a
    // request that never reached the tenancy pipeline.
    Exceptions::fake([TenantCouldNotBeIdentifiedOnDomainException::class]);

    $this->actingAs(User::factory()->create())
        ->get('http://ghost.localhost/dashboard')
        ->assertRedirect(config('app.url'));

    Exceptions::assertReported(TenantCouldNotBeIdentifiedOnDomainException::class);
});

it('logs an unknown host once, as a WARNING and never an ERROR (M265, R-02fddbe1)', function (): void {
    $user = User::factory()->create();
    Log::spy();

    $this->actingAs($user)
        ->get('http://ghost.localhost/dashboard')
        ->assertRedirect(config('app.url'));

    $isIt = static fn (mixed $message, mixed $context = []): bool => is_array($context)
        && ($context['exception'] ?? null) instanceof TenantCouldNotBeIdentifiedOnDomainException;

    Log::shouldHaveReceived('warning')->withArgs($isIt)->once();
    Log::shouldNotHaveReceived('error', [Mockery::any(), Mockery::on(static fn (mixed $context): bool => $isIt(null, $context))]);
});
