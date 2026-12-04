<?php

declare(strict_types=1);

use App\Enums\ConnectionStatus;
use App\Enums\ConnectorProviderKey;
use App\Enums\ConnectorSubscriptionStatus;
use App\Jobs\Connectors\RefreshOneConnectionJob;
use App\Models\Connection;
use App\Models\ConnectionSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Connectors\ConnectionTokenRefresher;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M256 (`R-5e7551aa`) — the E2E fixture's expiring grants must not lapse on a long-lived database.
|
| responsive-axe's "Sheets rule detail — drift" scan waits for **Review columns**, which `RuleShow.vue` renders
| only while the rule's grant is `active`. The seeder used the factories' one-hour tokens, and the hourly refresh
| sweep runs with a two-hour lead, so the dev stack's scheduler handed both grants to a refresh at its FIRST sweep.
| The refresh reached Google and Airtable with fake tokens, `markDead()` followed, and the page showed "needs to be
| reconnected" instead. Measured in the dev database: both grants `refresh_failed` 50 minutes after seeding. CI
| runs no scheduler, so only a local run failed, and it read like a regression.
|
| A year after seeding, neither grant may be due, at either lead. Each grant is asserted on its own and by its
| provider, so the line that fails names the grant that would lapse.
|--------------------------------------------------------------------------
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

afterEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

it('keeps the seeded Google Sheets and Airtable grants live a year after seeding, so the drift scan still finds its card', function (): void {
    (new E2eSeeder)->run();

    $tenant = Tenant::query()->where('slug', 'acme')->firstOrFail();
    /** @var User $owner */
    $owner = User::query()->withoutGlobalScopes()->findOrFail($tenant->owner_user_id);

    // The dev database R-5e7551aa was measured on had been seeded more than three months earlier.
    $this->travel(400)->days();
    Queue::fake([RefreshOneConnectionJob::class]);

    $read = DB::transaction(function () use ($tenant, $owner): array {
        TenantContext::applyLocal($tenant->id, (string) $owner->getKey());

        $now = Carbon::now();
        $sweepLead = (int) config('connectors.refresh_lead_seconds');
        $deliveryLead = (int) config('connectors.delivery_refresh_lead_seconds');

        $grants = Connection::query()
            ->whereIn('provider', [ConnectorProviderKey::GoogleSheets->value, ConnectorProviderKey::Airtable->value])
            ->get()
            ->mapWithKeys(fn (Connection $c): array => [$c->provider->value => [
                'active' => $c->status === ConnectionStatus::Active,
                // A real grant of either provider always carries both. A "fix" that nulled them would also stop
                // the lapse, by modelling a grant that cannot exist (ConnectionFactory's docblocks).
                'refreshable' => $c->refresh_token !== null && $c->token_expires_at !== null,
                'due_for_sweep' => $c->needsRefresh($now, $sweepLead),
                'due_for_delivery' => $c->needsRefresh($now, $deliveryLead),
            ]])
            ->all();

        $drift = ConnectionSubscription::query()->with('grant')->where('name', 'Clinic Intake → responses sheet')->firstOrFail();

        return [
            'grants' => $grants,
            // What the sweep would hand off, read in the same tenant context as the grants above.
            'handed_off' => app(ConnectionTokenRefresher::class)->sweep($now),
            'drift' => [
                'rule_paused' => $drift->status === ConnectorSubscriptionStatus::Paused,
                'grant_provider' => $drift->grant?->provider->value,
                'spreadsheet_id' => $drift->config['spreadsheet_id'] ?? null,
                // ConnectionPresenter::pausedReasons() reads the reason card from a `[code] …` excerpt.
                'blocked_reason' => WebhookDelivery::query()
                    ->where('connection_subscription_id', $drift->getKey())
                    ->where('response_body_excerpt', 'like', '[%]%')
                    ->exists(),
            ],
        ];
    });

    // Anti-vacuity: a travelled, tenant-scoped read that saw no grants would make every line below true.
    expect(array_keys($read['grants']))->toEqualCanonicalizing(['google_sheets', 'airtable']);

    foreach (['google_sheets', 'airtable'] as $provider) {
        $grant = $read['grants'][$provider];

        expect($grant['active'])->toBeTrue("the seeded {$provider} grant is not active");
        expect($grant['refreshable'])->toBeTrue("the seeded {$provider} grant lost its refresh token or expiry");
        expect($grant['due_for_sweep'])->toBeFalse("the seeded {$provider} grant is due for the hourly refresh sweep a year after seeding, so the dev stack's scheduler would send it to the provider and mark it dead");
        expect($grant['due_for_delivery'])->toBeFalse("the seeded {$provider} grant is due for a delivery's pre-flight refresh a year after seeding");
    }

    expect($read['handed_off'])->toBe(0);
    Queue::assertNotPushed(RefreshOneConnectionJob::class);

    // The drift card's own conditions in RuleShow.vue: a paused rule, on a live grant, with a destination and a
    // blocked delivery to explain it.
    expect($read['drift'])->toBe([
        'rule_paused' => true,
        'grant_provider' => 'google_sheets',
        'spreadsheet_id' => 'E2E_SHEET_0000000000000002',
        'blocked_reason' => true,
    ]);
});
