<?php

declare(strict_types=1);

use App\Enums\ConnectionStatus;
use App\Jobs\Connectors\DeliverConnectorMessageJob;
use App\Jobs\Connectors\RefreshOneConnectionJob;
use App\Jobs\Connectors\RefreshTenantConnectorTokensJob;
use App\Models\Connection;
use App\Models\ConnectionSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Connectors\ConnectionTokenRefresher;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| A queued token refresh stands down when its grant was renewed after it was queued (M260, `R-593e29cd`).
|
| `refreshNow()` used to re-check only `connectors.refresh_lead_seconds` (7200), and a one-hour Google or Airtable
| token is ALWAYS inside that lead — so the re-check its docblock promised could never stop a rotation. Three
| paths queue `RefreshOneConnectionJob`: the hourly sweep, the request-side hand-offs, and the delivery
| pre-flight, which queues one job PER DELIVERY with no dedupe. Every one of them rotated, and Airtable
| invalidates the previous refresh token on each rotation.
|
| Each job now carries the expiry its dispatcher saw. A grant whose expiry has moved past it since was renewed
| by someone else, and the job sends nothing. The two guard cases matter as much: a job queued for the CURRENT
| expiry still renews, and a revoked grant handed off after a 401 still reaches `invalid_grant`.
*/

beforeEach(function (): void {
    TenantContext::flush();
    config()->set('queue.default', 'database');
    config()->set('connectors.tenant_url_scheme', 'http');
    Http::preventStrayRequests();
    $this->seed(RolePermissionSeeder::class);

    $this->owner = User::factory()->create();
    $this->tenant = Tenant::create([
        'name' => 'Acme',
        'slug' => 'acme',
        'default_locale' => 'en',
        'owner_user_id' => $this->owner->id,
    ]);
    $this->tenant->domains()->create(['domain' => 'acme']);
    enterTenant($this->tenant->id, $this->owner->id);
    makeActiveMember($this->owner, 'owner');
    enterTenant($this->tenant->id);
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** Airtable answers each renewal with a new pair, so a second exchange shows in the stored refresh token. */
function fakeAirtableRenewalPairs(): void
{
    Http::fake(['airtable.com/oauth2/v1/token' => Http::sequence()
        ->push(['access_token' => 'oaa-first', 'refresh_token' => 'oar-first', 'expires_in' => 3600, 'token_type' => 'Bearer'], 200)
        ->push(['access_token' => 'oaa-second', 'refresh_token' => 'oar-second', 'expires_in' => 3600, 'token_type' => 'Bearer'], 200)]);
}

/** Renew a grant the way another job's `applyRefreshedGrant()` would: a new pair, and an expiry an hour out. */
function renewGrantElsewhere(Connection $connection): void
{
    Connection::query()->whereKey($connection->getKey())->firstOrFail()->forceFill([
        'access_token' => 'oaa-elsewhere',
        'refresh_token' => 'oar-elsewhere',
        'token_expires_at' => Carbon::now()->addHour(),
        'last_refreshed_at' => Carbon::now(),
    ])->save();
}

/** How many refresh exchanges reached Airtable's token endpoint. */
function airtableTokenExchanges(): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'airtable.com/oauth2/v1/token'))->count();
}

it('makes one exchange when two deliveries find the same Airtable grant about to expire', function (): void {
    fakeAirtableRenewalPairs();

    /** @var Tenant $tenant */
    $tenant = test()->tenant;

    $connection = Connection::factory()->airtable()->create(['token_expires_at' => Carbon::now()->addSeconds(60)]);
    $subscription = ConnectionSubscription::factory()->forConnection($connection)->create();
    $deliveries = WebhookDelivery::factory()->forSubscription($subscription)->count(2)->create();

    foreach ($deliveries as $delivery) {
        DeliverConnectorMessageJob::dispatch($tenant->id, (string) $delivery->id);
        workOneJob('webhooks');
        enterTenant($tenant->id);
    }

    // Each delivery deferred and queued a renewal of its own: the pre-flight has no dedupe.
    expect(DB::table('jobs')->where('queue', 'scheduled-maintenance')->count())->toBe(2);

    workOneJob('scheduled-maintenance');
    workOneJob('scheduled-maintenance');
    enterTenant($tenant->id);

    // The second job finds the grant renewed after it was queued, and leaves the first renewal's pair alone.
    expect(airtableTokenExchanges())->toBe(1)
        ->and($connection->fresh()->refresh_token)->toBe('oar-first')
        ->and($connection->fresh()->status)->toBe(ConnectionStatus::Active);
});

it('stands the sweep\'s renewal down when another job renewed the grant first', function (): void {
    fakeAirtableRenewalPairs();

    /** @var Tenant $tenant */
    $tenant = test()->tenant;

    $connection = Connection::factory()->airtable()->create(['token_expires_at' => Carbon::now()->addSeconds(60)]);

    RefreshTenantConnectorTokensJob::dispatch($tenant->id);
    workOneJob('scheduled-maintenance');
    expect(DB::table('jobs')->count())->toBe(1);

    enterTenant($tenant->id);
    renewGrantElsewhere($connection);

    workOneJob('scheduled-maintenance');
    enterTenant($tenant->id);

    Http::assertNothingSent();
    expect($connection->fresh()->refresh_token)->toBe('oar-elsewhere');
});

it('stands a hand-off\'s renewal down when the grant was renewed after it was queued', function (): void {
    fakeAirtableRenewalPairs();

    /** @var Tenant $tenant */
    $tenant = test()->tenant;

    $connection = Connection::factory()->airtable()->create(['token_expires_at' => Carbon::now()->addSeconds(60)]);

    expect(app(ConnectionTokenRefresher::class)->handOffIfDue($connection, Carbon::now()))
        ->toBe(ConnectionTokenRefresher::HANDOFF_RENEWING);

    renewGrantElsewhere($connection);

    workOneJob('scheduled-maintenance');
    enterTenant($tenant->id);

    Http::assertNothingSent();
    expect($connection->fresh()->refresh_token)->toBe('oar-elsewhere');
});

it('still renews a grant whose expiry is the one the job was queued for', function (): void {
    fakeAirtableRenewalPairs();

    /** @var Tenant $tenant */
    $tenant = test()->tenant;

    $connection = Connection::factory()->airtable()->create(['token_expires_at' => Carbon::now()->addSeconds(60)]);

    RefreshOneConnectionJob::dispatch($tenant->id, (string) $connection->getKey(), $connection->fresh()->token_expires_at);
    workOneJob('scheduled-maintenance');
    enterTenant($tenant->id);

    expect(airtableTokenExchanges())->toBe(1)
        ->and($connection->fresh()->refresh_token)->toBe('oar-first');
});

it('still reaches invalid_grant when a rejected token on a revoked grant is handed off', function (): void {
    // A 401 can come back on a token renewed a moment ago, because the grant was revoked. The hand-off carries
    // that same expiry, so nothing has moved past it, and the refresh runs and learns the grant is dead.
    Notification::fake();
    Http::fake(['airtable.com/oauth2/v1/token' => Http::response(['error' => 'invalid_grant'], 400)]);

    /** @var Tenant $tenant */
    $tenant = test()->tenant;

    $connection = Connection::factory()->airtable()->create(['token_expires_at' => Carbon::now()->addHour()]);

    expect(app(ConnectionTokenRefresher::class)->handOffAfterRejection($connection))
        ->toBe(ConnectionTokenRefresher::HANDOFF_RENEWING);

    workOneJob('scheduled-maintenance');
    enterTenant($tenant->id);

    expect(airtableTokenExchanges())->toBe(1)
        ->and($connection->fresh()->status)->toBe(ConnectionStatus::RefreshFailed);
});

it('keeps the lead-only check for a job that carries no expiry, as every job queued before this change does', function (): void {
    fakeAirtableRenewalPairs();

    /** @var Tenant $tenant */
    $tenant = test()->tenant;

    $connection = Connection::factory()->airtable()->create(['token_expires_at' => Carbon::now()->addSeconds(60)]);
    $job = new RefreshOneConnectionJob($tenant->id, (string) $connection->getKey());

    // `SerializesModels` leaves out a property still at its default, so this payload is byte-for-byte the shape
    // of one queued before M260, and it unserialises to the same `null`.
    expect(serialize($job))->not->toContain('queuedForExpiry')
        ->and(unserialize(serialize($job))->queuedForExpiry)->toBeNull();

    renewGrantElsewhere($connection);

    dispatch($job);
    workOneJob('scheduled-maintenance');
    enterTenant($tenant->id);

    // With nothing to compare against, it renews whenever the lead says so — today's behaviour, unchanged.
    expect(airtableTokenExchanges())->toBe(1)
        ->and($connection->fresh()->refresh_token)->toBe('oar-first');
});
