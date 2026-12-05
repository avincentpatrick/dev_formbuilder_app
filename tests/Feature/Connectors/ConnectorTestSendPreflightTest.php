<?php

declare(strict_types=1);

use App\Enums\ConnectionStatus;
use App\Jobs\Connectors\RefreshOneConnectionJob;
use App\Models\Connection;
use App\Models\ConnectionSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M264 (`R-42d2d9e8`) — "Send test message" renews first, as the setup-time directories do (M95).
|
| It had no pre-flight: a rule whose grant's token had just expired answered the test with the provider's
| refusal although the grant was healthy and the next refresh renews it. The grants here are SLACK WITH TOKEN
| ROTATION (a refresh token and an expiry), the one provider whose test send reaches the token today: a
| spreadsheet or table rule refuses a `test.ping` before calling out, which is its own row.
|
| Helpers are named apart from ConnectionWebTest's: Pest loads every spec into one process.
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

    Queue::fake();
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function preflightTestUrl(ConnectionSubscription $rule): string
{
    return 'http://acme.meridian.test/integrations/rules/'.$rule->id.'/test';
}

/** A live Slack grant with token rotation on, whose access token expires in `$seconds`. */
function preflightRule(int $seconds, bool $rotating = true): ConnectionSubscription
{
    $factory = Connection::factory();
    $connection = ($rotating ? $factory->expiringIn($seconds) : $factory)
        ->create(['external_account_label' => 'Acme HQ', 'status' => ConnectionStatus::Active]);

    return ConnectionSubscription::factory()->forConnection($connection)->create(['name' => 'New submissions']);
}

/** Slack's answer to an access token it will not take — `ok:false` at HTTP 200, as Slack does. */
function slackRefuses(string $error = 'token_expired'): array
{
    return ['ok' => false, 'error' => $error];
}

it('hands a token about to expire to the refresh job and sends nothing', function (): void {
    Http::fake();
    $rule = preflightRule(30);

    $this->actingAs($this->admin)->post(preflightTestUrl($rule))
        ->assertRedirect()
        ->assertSessionHas('testResult', fn (array $r): bool => $r['delivered'] === false
            && $r['error'] === '[access_renewing]'
            && $r['response_status'] === null);

    Http::assertNothingSent();
    Queue::assertPushed(RefreshOneConnectionJob::class, 1);
});

it('says a renewal did not take when one was already tried in the window', function (): void {
    Http::fake();
    $rule = preflightRule(30);
    Cache::put('connector-refresh-attempted:'.$rule->connection_id, true, 900);

    $this->actingAs($this->admin)->post(preflightTestUrl($rule))
        ->assertSessionHas('testResult', fn (array $r): bool => $r['error'] === '[access_renewal_stalled]');

    Http::assertNothingSent();
});

it('sends on a healthy token without touching the grant', function (): void {
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true], 200)]);
    $rule = preflightRule(3600);

    $this->actingAs($this->admin)->post(preflightTestUrl($rule))
        ->assertSessionHas('testResult', fn (array $r): bool => $r['delivered'] === true);

    Http::assertSentCount(1);
    Queue::assertNotPushed(RefreshOneConnectionJob::class);
});

it('sends once more with the stored token when the sweep renewed the grant after the route read it', function (): void {
    $rule = preflightRule(3600);
    $renewed = 'xoxe.renewed-by-the-sweep';
    $tenantId = $this->tenant->id;

    // The first send carries the token the route bound; as Slack refuses it, the hourly sweep commits a new one.
    Http::fake(function (Request $request) use ($rule, $renewed): mixed {
        if ($request->hasHeader('Authorization', 'Bearer '.$renewed)) {
            return Http::response(['ok' => true], 200);
        }

        $grant = Connection::query()->findOrFail($rule->connection_id);
        $grant->access_token = $renewed;
        $grant->save();

        return Http::response(slackRefuses(), 200);
    });

    $this->actingAs($this->admin)->post(preflightTestUrl($rule))
        ->assertSessionHas('testResult', fn (array $r): bool => $r['delivered'] === true);

    Http::assertSentCount(2);
    Queue::assertNotPushed(RefreshOneConnectionJob::class);
    enterTenant($tenantId, $this->admin->id);
    expect(Connection::query()->findOrFail($rule->connection_id)->status)->toBe(ConnectionStatus::Active);
});

it('hands a refused token to the refresh job when nothing has renewed it, keeping what Slack answered', function (): void {
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(slackRefuses(), 200)]);
    $rule = preflightRule(3600);

    $this->actingAs($this->admin)->post(preflightTestUrl($rule))
        ->assertSessionHas('testResult', fn (array $r): bool => $r['delivered'] === false
            && $r['error'] === '[access_renewing]'
            && $r['response_status'] === 200);

    Http::assertSentCount(1);
    Queue::assertPushed(RefreshOneConnectionJob::class, 1);
});

it('reports the refusal as before on a grant that can never be refreshed, and leaves it alone', function (): void {
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(slackRefuses('invalid_auth'), 200)]);
    $rule = preflightRule(0, rotating: false);

    $this->actingAs($this->admin)->post(preflightTestUrl($rule))
        ->assertSessionHas('testResult', fn (array $r): bool => $r['delivered'] === false
            && str_starts_with((string) $r['error'], '[invalid_auth]'));

    Http::assertSentCount(1);
    Queue::assertNotPushed(RefreshOneConnectionJob::class);
    enterTenant($this->tenant->id, $this->admin->id);
    expect(Connection::query()->findOrFail($rule->connection_id)->status)->toBe(ConnectionStatus::Active);
});
