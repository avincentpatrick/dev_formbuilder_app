<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\AuditEvent;
use App\Enums\BillingInterval;
use App\Enums\FeedbackParty;
use App\Enums\FeedbackStatus;
use App\Enums\SettingKey;
use App\Enums\SettingScope;
use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Exceptions\Admin\SuperAdminException;
use App\Exceptions\Feedback\FeedbackLifecycleException;
use App\Exceptions\Feedback\FeedbackRelayException;
use App\Exceptions\Settings\PlatformSettingsConflictException;
use App\Models\Attachment;
use App\Models\Audit;
use App\Models\Concerns\BelongsToTenant;
use App\Models\FeedbackComment;
use App\Models\FeedbackReport;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Audit\AuditLogPresenter;
use App\Services\Entitlements\EntitlementService;
use App\Services\Feedback\FeedbackLifecycle;
use App\Services\Feedback\FeedbackRelay;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Settings\PlatformSettings;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\SuperAdminContext;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantIsolation;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one narrow, named super-admin service (RBAC §9 / ADR-0002 §D3): every cross-tenant platform
 * operation routes through here, never through an inline `if ($user->is_super_admin)` branch scattered
 * across controllers. Callers are gated upstream by the `superadmin` + `superadmin.mfa` middleware.
 *
 * Two kinds of operation live here:
 *   - Central-table operations (list/suspend/reactivate tenants) run on the DEFAULT connection —
 *     `tenants` is RLS-exempt (the discriminator table), so the ordinary owner role reaches it with
 *     full privilege. Routing these through the elevated role would need pointless extra GRANTs and is
 *     deliberately NOT done — §9 requires "route through the one service", not "elevate every op".
 *   - Cross-tenant reads of an RLS-protected table (listAllUsers) run inside elevated(), the single
 *     place the `app.is_superadmin_context` GUC is ever opened, transaction-locally on the dedicated
 *     `pgsql_superadmin` connection.
 *
 * Super-admin actions ARE audited (H4), into the AFFECTED tenant's own log (RBAC §9 transparency), by
 * writing the audit UNDER that tenant's context on the default connection — atomically with the status
 * change — so the strict INSERT policy passes with no elevated connection or INSERT bypass. It records the
 * acting super-admin's id (a human acted; `is_system_action` stays false).
 *
 * I5 adds the console's PLATFORM settings write, which is the first operation here that genuinely needs
 * the elevated connection to WRITE rather than to read — see {@see updatePlatformSettings()}.
 *
 * I7a adds the feedback-report console: {@see listFeedback()} reads across tenants through a SELECT-only
 * bypass, while {@see transitionFeedback()} writes through the adopt-context pattern instead — the
 * clearest illustration in this file of the rule its header states, that §9 requires routing through the
 * one service and NOT elevating every operation. Still deferred: the billing console.
 *
 * I7b adds both halves once more, and one genuinely new thing. {@see tenantSnapshot()} is adopt-context —
 * eight RLS-scoped tables reached by one `SET LOCAL` rather than by eight new GRANTs. {@see listPlatformAudits()}
 * is the third elevated read, and the FIRST whose carve-out is NARROWED rather than unrestricted: it uses
 * {@see TenantIsolation::platformRowsBypass()}, whose gate carries `AND tenant_id IS NULL`,
 * because the generic bypass on `audits` would have handed the operator every tenant's complete history.
 * The generalising rule, for the next console surface: a cross-tenant read of a table whose base policy is
 * not `nullable_global` needs a carve-out narrowed to the slice it actually serves.
 */
final class SuperAdminService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FeedbackLifecycle $feedback,
        private readonly FeedbackRelay $relay,
    ) {}

    /**
     * The window the console's invitation counts cover (M259, `R-72af89da`). `D33` let a workspace admin
     * invite any address and asked in return that invitation VOLUME be watched on the testing server, so
     * the console shows a recent rate rather than an all-time total. A week also happens to be how long an
     * invitation stays open, though nothing ties the two together.
     */
    public const int INVITATION_WINDOW_DAYS = 7;

    /**
     * Every tenant on the platform, display-ready. The rows are the central, RLS-exempt `tenants` table on
     * the default connection; `invitations_recent` is the one column that is not (see
     * {@see recentInvitationsByTenant()}).
     *
     * @return list<array{id: string, name: string, slug: string, status: ?string, invitations_recent: int}>
     */
    public function listTenants(): array
    {
        /** @var Collection<int, Tenant> $tenants */
        $tenants = Tenant::query()->orderBy('name')->get();
        $recent = $this->recentInvitationsByTenant($tenants);

        return array_values($tenants->map(fn (Tenant $t): array => [
            'id' => (string) $t->getKey(),
            'name' => $t->name,
            'slug' => $t->slug,
            'status' => $t->status,
            'invitations_recent' => $recent[(string) $t->getKey()] ?? 0,
        ])->all());
    }

    /**
     * Each workspace's invitations in the window, for the list (M259) — keyed by tenant id.
     *
     * ── ADOPT-CONTEXT, ONE WORKSPACE AT A TIME, IN ONE TRANSACTION ──────────────────────────────────────
     * `tenant_users` is strict RLS and the console holds no bypass on it (B2c granted SELECT only so the
     * `users` join policy can be evaluated), so a single cross-tenant GROUP BY would silently return no
     * rows. The read is {@see tenantSnapshot()}'s instead: adopt the workspace, count, move on. `applyLocal()`
     * is `SET LOCAL`, which a later `applyLocal()` in the same transaction replaces, so one transaction
     * serves every workspace — measured on the dev database before this was written: each pass saw exactly
     * one `tenant_id`, its own, and none outside a context. The saved pair goes back in a `finally`, as in
     * {@see changeStatus()}; a missed restore would leave the LAST workspace adopted for the rest of the
     * request, and `InvitationVolumeConsoleTest` asserts it does not.
     *
     * ⚠️ One query per workspace. Fine for an operator page over the handful of workspaces `D44` lets only an
     * operator create; it is the thing to revisit if that ever becomes self-serve.
     *
     * @param  Collection<int, Tenant>  $tenants
     * @return array<string, int>
     */
    private function recentInvitationsByTenant(Collection $tenants): array
    {
        if ($tenants->isEmpty()) {
            return [];
        }

        /** @var array<string, int> $counts */
        $counts = DB::transaction(function () use ($tenants): array {
            $savedTenant = TenantContext::currentTenantId();
            $savedUser = TenantContext::currentUserId();
            $counts = [];

            try {
                foreach ($tenants as $tenant) {
                    $tenantId = (string) $tenant->getKey();
                    TenantContext::applyLocal($tenantId);
                    $counts[$tenantId] = $this->invitationCounts()['recent'];
                }
            } finally {
                TenantContext::applyLocal($savedTenant, $savedUser);
            }

            return $counts;
        });

        return $counts;
    }

    /**
     * The ADOPTED workspace's invitations (M259): `recent` — addresses invited in the last
     * {@see INVITATION_WINDOW_DAYS} days, whatever became of them — and `pending`, those still open.
     *
     * ── WHY `invited_at`, AND WHAT IT CANNOT SEE ────────────────────────────────────────────────────────
     * `invite()` writes no audit row (see `AuditReplayMap`'s header), so the membership row is the only
     * record. `invite()` sets `invited_at` on every send and `accept()`/`decline()` keep it, so an accepted or
     * declined invitation still counts as sent; the self-serve doors leave it null, so a self-registered
     * member never does. ⚠️ **A re-send to the same address overwrites the date on the same row** —
     * `(tenant_id, user_id)` is unique — so it counts ONCE, at its latest send. The number is addresses, not
     * emails, and the page says so.
     *
     * ⚠️ Call it only under an adopted context, inside a transaction: outside one, RLS hides every row and
     * this returns two honest-looking zeros.
     *
     * @return array{recent: int, pending: int}
     */
    private function invitationCounts(): array
    {
        $now = now();

        $row = TenantUser::query()->toBase()
            ->selectRaw('count(*) filter (where invited_at >= ?) as recent', [$now->copy()->subDays(self::INVITATION_WINDOW_DAYS)])
            ->selectRaw('count(*) filter (where status = ? and invite_expires_at > ?) as pending', [TenantUserStatus::Invited->value, $now])
            ->first();

        return [
            'recent' => (int) ($row->recent ?? 0),
            'pending' => (int) ($row->pending ?? 0),
        ];
    }

    /** Suspend a tenant (RBAC §9 console scope: `tenants.status`). Central table — a plain update. */
    public function suspendTenant(Tenant $tenant, User $actor): void
    {
        if ($tenant->status === TenantStatus::Suspended->value) {
            throw SuperAdminException::alreadySuspended();
        }

        $this->changeStatus($tenant, $actor, TenantStatus::Active->value, TenantStatus::Suspended->value);
    }

    /** Reactivate a suspended tenant. Central table — a plain update. */
    public function reactivateTenant(Tenant $tenant, User $actor): void
    {
        if ($tenant->status === TenantStatus::Active->value) {
            throw SuperAdminException::alreadyActive();
        }

        $this->changeStatus($tenant, $actor, TenantStatus::Suspended->value, TenantStatus::Active->value);
    }

    /**
     * Flip the tenant's status and audit it into the AFFECTED tenant's own log (RBAC §9 transparency), in
     * ONE transaction. `tenants` is central/RLS-exempt so the update needs no context; the audit is written
     * UNDER the affected tenant's context so the strict append-only INSERT policy (`tenant_id = ctx`) passes
     * — no elevated connection or INSERT bypass. The affected tenant's context is adopted only for this write
     * and BOTH the DB GUC and the PHP mirror are restored after (via applyLocal of the saved pair), so
     * nothing leaks into the rest of the central-host request — belt-and-braces, since a nested test
     * savepoint would not reset a transaction-local GUC on its own.
     */
    private function changeStatus(Tenant $tenant, User $actor, string $from, string $to): void
    {
        DB::transaction(function () use ($tenant, $actor, $from, $to): void {
            $tenant->forceFill(['status' => $to])->save();

            $savedTenant = TenantContext::currentTenantId();
            $savedUser = TenantContext::currentUserId();
            TenantContext::applyLocal((string) $tenant->getKey());

            try {
                $this->audit->record(
                    AuditEvent::Updated,
                    'tenant',
                    (string) $tenant->getKey(),
                    old: ['status' => $from],
                    new: ['status' => $to],
                    actorId: (string) $actor->getKey(),
                );
            } finally {
                TenantContext::applyLocal($savedTenant, $savedUser);
            }
        });
    }

    /**
     * Assign (or change) a tenant's plan (ADR-0008 §D1/§D10) — admin-assigned, no Cashier. Upserts the
     * tenant's primary `default` subscription and emits a `subscription.updated` audit through the H4
     * {@see AuditLogger} (the FIRST new consumer of that substrate).
     *
     * Uses the H4 adopt-tenant-context pattern (see {@see changeStatus}), NOT an elevated connection: in ONE
     * transaction the affected tenant's context is adopted, so both the strict `subscriptions` write (`tenant_id`
     * auto-fills to ctx, WITH CHECK passes) and the audit INSERT succeed on the app connection with no bypass
     * and no extra GRANT — then the prior context is restored in `finally`. Records the acting super-admin's
     * `user_id` (a human acted; `is_system_action` stays false).
     */
    public function assignPlan(
        Tenant $tenant,
        Plan $plan,
        User $actor,
        BillingInterval $interval = BillingInterval::Monthly,
    ): void {
        DB::transaction(function () use ($tenant, $plan, $actor, $interval): void {
            $savedTenant = TenantContext::currentTenantId();
            $savedUser = TenantContext::currentUserId();
            TenantContext::applyLocal((string) $tenant->getKey());

            try {
                // The tenant's primary subscription (RLS-scoped to the adopted tenant). Upsert it: change the
                // plan on an existing row, or create the row on first assignment.
                $subscription = Subscription::query()->where('name', 'default')->first();

                $old = $subscription === null ? null : [
                    'plan_id' => $subscription->plan_id,
                    'billing_interval' => $subscription->billing_interval->value,
                    'stripe_status' => $subscription->stripe_status,
                ];

                $subscription ??= new Subscription;
                // forceFill: quantity is deliberately omitted — a new row takes the DB default (1) and an
                // existing row keeps its value. tenant_id auto-fills from the adopted context (BelongsToTenant).
                $subscription->forceFill([
                    'plan_id' => $plan->getKey(),
                    'name' => 'default',
                    'stripe_status' => 'active',
                    'billing_interval' => $interval,
                ])->save();

                $this->audit->record(
                    AuditEvent::Updated,
                    'subscription',
                    (string) $subscription->getKey(),
                    old: $old,
                    new: [
                        'plan_id' => $plan->getKey(),
                        'plan_code' => $plan->code->value,
                        'billing_interval' => $interval->value,
                        'stripe_status' => 'active',
                    ],
                    actorId: (string) $actor->getKey(),
                );

                // Drop any memoized plan/usage for this tenant (H5b — the first caller of H5a's forget()
                // seam) so a later read in the same request resolves the newly-assigned plan, not a stale one.
                app(EntitlementService::class)->forget((string) $tenant->getKey());
            } finally {
                TenantContext::applyLocal($savedTenant, $savedUser);
            }
        });
    }

    /**
     * Everything about ONE tenant that only that tenant's own context can answer (I7b) — its entitlement
     * snapshot, its governing subscription, its owner, and since M259 its invitations. The read behind
     * `GET /admin/tenants/{tenant}`.
     *
     * ── WHY THIS IS ADOPT-CONTEXT AND NOT elevated() ────────────────────────────────────────────────────
     * Every table involved (`subscriptions`, `forms`, `attachments`, `tenant_users`, `webhook_endpoints`,
     * `usage_counters`, `legacy_overrides`, `users`) is reachable under the ordinary app role once the
     * affected tenant's context is adopted — the {@see feedbackScreenshot()} argument applied to eight
     * tables instead of one. Elevating instead would have needed eight new GRANTs and eight new bypass
     * policies to read what one `SET LOCAL` already reaches, and §9 requires routing through the one
     * service, not elevating every operation.
     *
     * ⚠️ **THE TRANSACTION IS MANDATORY AND EVERY FAILURE MODE HERE IS SILENT.**
     * {@see TenantContext::applyLocal()} is `SET LOCAL` — outside a transaction it is a no-op, and
     * {@see EntitlementService::snapshot()} then returns **null** (it early-returns off-tenant) while every
     * gauge reads 0 and the owner reads null. Nothing throws. Move any line below out of the closure and
     * the page renders a plausible, wrong tenant.
     *
     * ⚠️ **THE OWNER IS ONLY READABLE FROM INSIDE.** `users` has the join-shape visibility policy
     * ({@see TenantIsolation::usersVisibilitySql()}), whose second disjunct matches
     * every ACTIVE member of the current tenant — so the owner resolves under the adopted context and
     * returns null everywhere else. Null is also the honest answer when the owner is no longer an active
     * member; the presenter says so rather than rendering an em dash.
     *
     * **`forget()` is called on BOTH sides, and the reason for the leading one is not the obvious one.**
     * It is not about leaking into the shared Inertia props: inertia-laravel's middleware calls
     * `Inertia::share()` BEFORE the controller runs, and `EntitlementService::currentPlan()` early-returns
     * on a null tenant id before it ever consults the memo, so that leak is structurally impossible. The
     * real reason is the test process: the service is bound `scoped()`, and only the queue worker calls
     * `forgetScopedInstances()` — so one instance survives every `$this->get()`/`$this->post()` in a Pest
     * test, and a test that renders, mutates, then re-renders would read a memoized plan and assert a stale
     * answer IN THE PASSING DIRECTION. The trailing one is hygiene: the request-scoped service ends holding
     * no foreign tenant's plan, gauges or overrides.
     *
     * @return array{
     *     entitlements: array{plan: array{code: string, name: string}, features: array<string, bool>, quotas: array<string, array{limit: int|null, used: int}>}|null,
     *     subscription: array{plan_id: string, plan_code: ?string, plan_name: ?string, name: string, stripe_status: string, billing_interval: string, assigned_at: ?string}|null,
     *     owner: array{name: string, email: string}|null,
     *     invitations: array{recent: int, pending: int},
     * }
     */
    public function tenantSnapshot(Tenant $tenant): array
    {
        $tenantId = (string) $tenant->getKey();
        $entitlements = app(EntitlementService::class);

        /** @var array{entitlements: array{plan: array{code: string, name: string}, features: array<string, bool>, quotas: array<string, array{limit: int|null, used: int}>}|null, subscription: array{plan_id: string, plan_code: ?string, plan_name: ?string, name: string, stripe_status: string, billing_interval: string, assigned_at: ?string}|null, owner: array{name: string, email: string}|null, invitations: array{recent: int, pending: int}} $result */
        $result = DB::transaction(function () use ($tenant, $tenantId, $entitlements): array {
            $savedTenant = TenantContext::currentTenantId();
            $savedUser = TenantContext::currentUserId();
            TenantContext::applyLocal($tenantId);

            try {
                $entitlements->forget($tenantId);

                // The GOVERNING subscription — deliberately the same row EntitlementService::resolvePlan()
                // picks (active, latest), NOT `where('name', 'default')` which is the row assignPlan()
                // upserts. The two selectors can disagree, and this codebase has already been bitten by
                // that; the presenter ships `name` so a divergence is visible instead of silently wrong.
                $subscription = Subscription::query()->active()->with('plan')->latest('created_at')->first();

                $owner = $tenant->owner_user_id === null
                    ? null
                    : User::query()->find($tenant->owner_user_id);

                $snapshot = $entitlements->snapshot();

                return [
                    'entitlements' => $snapshot,
                    'subscription' => $subscription === null ? null : [
                        'plan_id' => (string) $subscription->plan_id,
                        'plan_code' => $subscription->plan?->code->value,
                        'plan_name' => $subscription->plan?->name,
                        'name' => $subscription->name,
                        'stripe_status' => $subscription->stripe_status,
                        'billing_interval' => $subscription->billing_interval->value,
                        'assigned_at' => $subscription->updated_at?->toIso8601String(),
                    ],
                    'owner' => $owner === null ? null : ['name' => $owner->name, 'email' => $owner->email],
                    // M259 — inside the closure for the owner's reason: `tenant_users` is strict RLS, so outside
                    // the adopted context this reads two zeros and nothing throws.
                    'invitations' => $this->invitationCounts(),
                ];
            } finally {
                TenantContext::applyLocal($savedTenant, $savedUser);
                $entitlements->forget($tenantId);
            }
        });

        return $result;
    }

    /**
     * Write one or more PLATFORM (NULL-tenant) settings — the signup toggle and the platform maintenance
     * pair (I5, PRD Feature #10). The console's only write besides tenant status and plan assignment.
     *
     * ── WHY THIS CANNOT BE AN ORDINARY UPDATE ──────────────────────────────────────────────────────────
     * `settings` is nullable_global: the SELECT policy reveals platform rows to everyone, but INSERT and
     * UPDATE stay STRICT (`tenant_id = ctx`) so no tenant connection can author one. The failure mode is
     * the quiet one — a strict UPDATE that matches no row affects ZERO rows and raises nothing, so a naive
     * implementation would look like it worked and change nothing forever. `SettingsRlsTest` pins that
     * no-op; this method is the reason it never happens in production code.
     *
     * So both the settings write AND its audit run inside {@see elevated()}, on the `pgsql_superadmin`
     * connection with the transaction-local `app.is_superadmin_context` GUC open — through the two bypass
     * policies added in 2026_08_06_000002 (settings INSERT/UPDATE) and 2026_08_06_000003 (audits INSERT).
     * The audit row carries `tenant_id = NULL` because there is no tenant context on the central console
     * and {@see BelongsToTenant} only fills what it can see. That makes the row
     * invisible to every tenant's /audit-log, which is the point: the ledger is tenant-scoped and a tenant
     * must not read the operator's platform actions.
     *
     * `updateOrCreate` needs the SELECT grant as well as INSERT/UPDATE — it reads before it writes, and
     * without it every save would insert a duplicate and hit `settings_platform_key_unique`.
     *
     * ── THE CONCURRENCY TOKEN, AND WHY IT HAS NO DEFAULT (M103, R-2173fe28) ────────────────────────────
     * `$expectedFingerprint` is the {@see PlatformSettings::fingerprint()} the caller's page was rendered
     * with. A mismatch means somebody else changed these settings in between, and the whole write is
     * refused with {@see PlatformSettingsConflictException} rather than partly applied.
     *
     * ⛔ IT IS DELIBERATELY NOT OPTIONAL, AND `null` IS DELIBERATELY STILL LEGAL. An omitted parameter
     * defaulting to "no check" is the shape this repository keeps paying for — a gate that reports
     * `passed` because nothing asked it anything. Requiring the argument makes every caller state which
     * it wants, and a `null` at a call site is greppable evidence that an unconditional write was chosen
     * on purpose (a seeder, a console command, a fixture) rather than forgotten.
     *
     * ⛔ THE COMPARISON RUNS INSIDE {@see elevated()}, NOT IN THE FORM REQUEST. Validating the token
     * where the request is validated would read the settings in one transaction and write them in
     * another, which is a race against exactly the event it exists to catch. The read that produces
     * `$before` and the writes below are the same transaction on the same connection.
     *
     * ── UNCHANGED KEYS ARE NOT WRITTEN, AND NOTHING IS AUDITED WHEN NOTHING MOVED ──────────────────────
     * The console posts all three fields on every Save whatever the operator touched. Writing a value
     * back over itself would churn `updated_by`/`updated_at` and file an audit row saying nothing
     * happened, which is noise in the ledger a reader consults precisely to find what did. A key whose
     * posted value equals its RESOLVED current value is skipped, so the table also stays sparse — which
     * {@see SettingKey} documents as the design rather than an accident.
     *
     * @param  array<string, bool|string>  $values  key ⇒ new value, already validated by the caller
     * @param  ?string  $expectedFingerprint  the token the caller read, or null to write unconditionally
     * @return list<string> the setting keys whose stored value actually moved — `[]` when nothing did
     */
    public function updatePlatformSettings(array $values, User $actor, ?string $expectedFingerprint): array
    {
        if ($values === []) {
            return [];
        }

        $changed = $this->elevated(function () use ($values, $actor, $expectedFingerprint): array {
            $before = $this->platformValues();

            if ($expectedFingerprint !== null && PlatformSettings::fingerprintFor($before) !== $expectedFingerprint) {
                throw new PlatformSettingsConflictException($this->resolvedPlatformValues($before));
            }

            $old = [];
            $new = [];

            foreach ($values as $key => $value) {
                $known = SettingKey::tryFrom($key);
                $current = $known !== null
                    ? PlatformSettings::resolve($known, $before[$key] ?? null)
                    : ($before[$key] ?? null);

                if ($current === $value) {
                    continue;
                }

                $old[$key] = $current;
                $new[$key] = $value;

                Setting::on(SuperAdminContext::CONNECTION)->updateOrCreate(
                    ['tenant_id' => null, 'key' => $key],
                    ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_by' => $actor->getKey()],
                );
            }

            if ($new === []) {
                return [];
            }

            $this->audit->record(
                AuditEvent::Updated,
                'settings',
                (string) $actor->getKey(),
                old: $old,
                new: $new,
                actorId: (string) $actor->getKey(),
                connection: SuperAdminContext::CONNECTION,
            );

            return array_keys($new);
        });

        // The read side is memoized per request; without this the console's own redirect would re-render
        // the page it just changed from a stale map.
        app(PlatformSettings::class)->forget();

        return $changed;
    }

    /**
     * The platform keys resolved against their defaults — what the operator would see on the page.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, bool|string>
     */
    private function resolvedPlatformValues(array $stored): array
    {
        $resolved = [];

        foreach (SettingKey::cases() as $key) {
            if ($key->scope() === SettingScope::Platform) {
                $resolved[$key->value] = PlatformSettings::resolve($key, $stored[$key->value] ?? null);
            }
        }

        return $resolved;
    }

    /**
     * The platform rows as they stand, decoded — read on the ELEVATED connection inside {@see elevated()}
     * so the "before" snapshot and the write see the same transaction.
     *
     * `auditable_id` on the emitted row is the acting super-admin's user id, not a settings-row uuid. That
     * is audit spec §1's standing device (used for role grants and for domain events since I2): when the
     * target has no single addressable uuid — here it is a set of platform-wide keys, not one record — the
     * row is keyed on the owning tenant or user, and the payload carries what changed.
     *
     * @return array<string, mixed>
     */
    private function platformValues(): array
    {
        /** @var array<string, mixed> $rows */
        $rows = Setting::on(SuperAdminContext::CONNECTION)
            ->whereNull('tenant_id')
            ->pluck('value', 'key')
            ->map(static fn (mixed $raw): mixed => is_string($raw) ? json_decode($raw, true) : $raw)
            ->all();

        return $rows;
    }

    /**
     * Every user across every tenant, display-ready — the flagship demonstration of the elevated
     * carve-out. The join-shape `users` RLS hides users from non-co-tenants; this reads them through the
     * `superadmin_bypass` policy, visible only while the elevated context is open.
     *
     * @return list<array{id: string, name: string, email: string, two_factor_enrolled: bool}>
     */
    public function listAllUsers(): array
    {
        return $this->elevated(function (): array {
            /** @var Collection<int, User> $users */
            $users = User::on(SuperAdminContext::CONNECTION)->orderBy('email')->get();

            return array_values($users->map(fn (User $u): array => [
                'id' => (string) $u->getKey(),
                'name' => $u->name,
                'email' => $u->email,
                // M107 — WHETHER they are enrolled, never what they enrolled with. The console offers a
                // two-factor reset per row and must not offer one for an account that has nothing to
                // reset; the secret and the recovery codes stay out of the payload entirely (the model
                // hides them, and not shipping them is the stronger statement).
                'two_factor_enrolled' => $u->two_factor_confirmed_at !== null,
            ])->all());
        });
    }

    /**
     * One page of feedback reports across EVERY tenant (I7a, PRD Feature #11 / RBAC §9 console scope:
     * "the internal `feedback_reports` (§21) review queue"). The second elevated read after
     * {@see self::listAllUsers()}, and the first that joins two bypassed tables.
     *
     * ── THREE DELIBERATE CHOICES ────────────────────────────────────────────────────────────────────────
     * 1. **Reporter names are fetched with a second explicit query, not `with('user')`.** Eager loading
     *    does propagate the parent's connection (`newRelatedInstance()` sets it), so the elegant version
     *    very probably works — but its failure mode if that ever changes is silent and wrong rather than
     *    loud: the related query would run on the app connection, which on the central host has no tenant
     *    context, so every reporter would simply render as null. An explicit `User::on(CONNECTION)` cannot
     *    fail that way.
     * 2. **Tenant names are resolved OUTSIDE the elevated connection**, on the default one. `tenants` is
     *    central and RLS-exempt, so the ordinary role reads it in full; joining it here would mean granting
     *    the elevated role a privilege it has no other reason to hold.
     * 3. **`orderByDesc('submitted_at')`**, served by the index added in 2026_08_07_000001. `id` would give
     *    recency for free (uuidv7) as the audit viewer exploits — but rows are created per tenant and read
     *    across all of them, and `submitted_at` is the column the operator is actually sorting by.
     *
     * ⚠️ **`withoutGlobalScope($tenantScope)` IS MANDATORY HERE, AND ITS ABSENCE FAILS SILENTLY.** The RLS
     * carve-out is only the DATABASE half. {@see BelongsToTenant} also injects a PHP-side
     * `where tenant_id = <context>` into every query, and with no context — which is exactly the console's
     * situation, since it runs on the central host — that predicate becomes the NO_TENANT_SENTINEL, so the
     * query asks for rows belonging to a tenant that cannot exist. The result is an empty list with no
     * error, on a page whose empty state reads "No feedback yet". {@see listAllUsers()} needs no such call
     * only because `users` has no tenant column and does not use the trait; every future cross-tenant read
     * of a tenant-scoped table does.
     *
     * M175 (`R-2ce2f274`): each row carries its kind and the page's full address and title, and `type` narrows
     * by kind.
     *
     * M175 (`R-78f43f26`) adds the platform support API's two filters: `statuses`, a SET of stored values (the
     * pull asks for New and Ongoing at once), and `since`, the earliest `submitted_at`.
     *
     * M179 (`R-e727ca94`) adds three more — `source`, `reference`, and `commented_since`: reports with a MEMBER's
     * message newer than that, so the pull sees a reopen or a tester's comment and never our own replies as news —
     * and every row carries its thread, read through `feedback_comments`' own SELECT carve-out with the ORM tenant
     * scope dropped for the reason above.
     *
     * @param  array{status?: ?string, statuses?: list<string>, tenant_id?: ?string, type?: ?string, since?: ?CarbonInterface, source?: ?string, reference?: ?string, commented_since?: ?CarbonInterface}  $filters
     * @return array{rows: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int, per_page: int}}
     */
    public function listFeedback(array $filters, int $perPage, int $page): array
    {
        /** @var array{rows: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, total: int, per_page: int}} $result */
        $result = $this->elevated(function () use ($filters, $perPage, $page): array {
            $query = FeedbackReport::on(SuperAdminContext::CONNECTION)
                ->withoutGlobalScope(FeedbackReport::$tenantScope)
                ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when(($filters['statuses'] ?? []) !== [], fn ($q) => $q->whereIn('status', $filters['statuses'] ?? []))
                ->when($filters['tenant_id'] ?? null, fn ($q, $v) => $q->where('tenant_id', $v))
                ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
                ->when($filters['since'] ?? null, fn ($q, $v) => $q->where('submitted_at', '>=', $v))
                ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
                // Table-qualified: a support handle (`U8`), never `submissions.reference`, which J2e's disclosure
                // test keeps to one lookup site.
                ->when($filters['reference'] ?? null, fn ($q, $v) => $q->where('feedback_reports.reference', $v))
                ->when($filters['commented_since'] ?? null, fn ($q, $v) => $q->whereExists(
                    fn ($sub) => $sub->selectRaw('1')
                        ->from('feedback_comments')
                        ->whereColumn('feedback_comments.feedback_report_id', 'feedback_reports.id')
                        ->where('feedback_comments.author_kind', FeedbackParty::Member->value)
                        ->where('feedback_comments.created_at', '>', $v)
                ))
                ->orderByDesc('submitted_at');

            $total = (clone $query)->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $current = min(max(1, $page), $lastPage);

            /** @var Collection<int, FeedbackReport> $reports */
            $reports = $query->forPage($current, $perPage)->get();

            $threads = $this->threadsFor($reports);
            $names = $this->reporterNames($reports, $threads);

            return [
                'rows' => array_values($reports->map(fn (FeedbackReport $r): array => $this->feedbackRow($r, $names, $threads[(string) $r->getKey()] ?? []))->all()),
                'meta' => [
                    'current_page' => $current,
                    'last_page' => $lastPage,
                    'total' => $total,
                    'per_page' => $perPage,
                ],
            ];
        });

        return $result;
    }

    /**
     * One report in {@see self::listFeedback()}'s row shape, for a report the caller already holds — the platform
     * support API answers a status change with the row it just wrote (M175). The names come through the
     * `users` bypass in an elevated transaction of their own; the report itself is never re-read there, because
     * the caller's write may not be committed yet.
     *
     * @return array<string, mixed>
     */
    public function describeFeedback(FeedbackReport $report): array
    {
        /** @var list<FeedbackComment> $thread */
        $thread = $report->relationLoaded('comments') ? array_values($report->comments->all()) : [];

        return $this->feedbackRow(
            $report,
            $this->userNames(array_values(array_unique(array_filter([
                $report->user_id,
                $report->resolved_by,
                $report->confirmed_by,
                ...array_map(static fn (FeedbackComment $c): ?string => $c->user_id, $thread),
            ])))),
            $thread,
        );
    }

    /**
     * Every listed report's thread, oldest first, keyed by report id — one query through `feedback_comments`'
     * SELECT carve-out, inside the caller's elevated transaction (M179).
     *
     * @param  Collection<int, FeedbackReport>  $reports
     * @return array<string, list<FeedbackComment>>
     */
    private function threadsFor(Collection $reports): array
    {
        $ids = $reports->map(fn (FeedbackReport $r): string => (string) $r->getKey())->all();

        if ($ids === []) {
            return [];
        }

        /** @var Collection<int, FeedbackComment> $comments */
        $comments = FeedbackComment::on(SuperAdminContext::CONNECTION)
            ->withoutGlobalScope(FeedbackComment::$tenantScope)
            ->whereIn('feedback_report_id', $ids)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $threads = [];
        foreach ($comments as $comment) {
            $threads[(string) $comment->feedback_report_id][] = $comment;
        }

        return $threads;
    }

    /**
     * @param  array<string, array{name: string, email: string}>  $names
     * @param  list<FeedbackComment>  $thread
     * @return array<string, mixed>
     */
    private function feedbackRow(FeedbackReport $r, array $names, array $thread = []): array
    {
        return [
            'id' => (string) $r->getKey(),
            'tenant_id' => $r->tenant_id,
            'type' => $r->type?->value,
            'route' => $r->route,
            'page_url' => $r->page_url,
            'page_title' => $r->page_title,
            'remarks' => $r->remarks,
            'browser_info' => $r->browser_info,
            'status' => $r->status->value,
            'submitted_at' => $r->submitted_at->toIso8601String(),
            'resolved_at' => $r->resolved_at?->toIso8601String(),
            'resolution_note' => $r->resolution_note,
            'reporter' => $names[$r->user_id] ?? null,
            // The role the reporter held when they sent it (M175), snapshotted at submit; null before.
            'reporter_role' => $r->reporter_role,
            'resolver' => $r->resolved_by === null ? null : ($names[$r->resolved_by] ?? null),
            'has_screenshot' => $r->screenshot_attachment_id !== null,
            // M179 (`R-e727ca94`) — where it came from, the code the testers know it by, who confirmed the fix,
            // and the thread. A support reply has no author (`user_id` NULL); a member's names their account.
            'source' => $r->source->value,
            'source_label' => $r->source_label,
            'reference' => $r->reference,
            'title' => $r->title,
            'confirmed_at' => $r->confirmed_at?->toIso8601String(),
            'confirmer' => $r->confirmed_by === null ? null : ($names[$r->confirmed_by] ?? null),
            'last_comment_at' => $r->last_comment_at?->toIso8601String(),
            'comments' => array_map(fn (FeedbackComment $c): array => $this->commentRow($c, $names), $thread),
        ];
    }

    /**
     * One thread message in the support API's shape (M179) — also the answer to a support reply.
     *
     * @param  array<string, array{name: string, email: string}>  $names
     * @return array<string, mixed>
     */
    public function commentRow(FeedbackComment $c, array $names = []): array
    {
        return [
            'id' => (string) $c->getKey(),
            'feedback_report_id' => (string) $c->feedback_report_id,
            'author_kind' => $c->author_kind->value,
            'author' => $c->user_id === null ? null : ($names[$c->user_id] ?? null),
            'action' => $c->action?->value,
            'body' => $c->body,
            'created_at' => $c->created_at->toIso8601String(),
            'has_screenshot' => $c->screenshot_attachment_id !== null,
        ];
    }

    /**
     * Reporter + resolver display names for one page, keyed by user id — one query through the `users`
     * SELECT bypass (2026_07_05_040100), inside the caller's already-open elevated transaction.
     *
     * @param  Collection<int, FeedbackReport>  $reports
     * @param  array<string, list<FeedbackComment>>  $threads
     * @return array<string, array{name: string, email: string}>
     */
    private function reporterNames(Collection $reports, array $threads = []): array
    {
        $commenters = [];
        foreach ($threads as $thread) {
            foreach ($thread as $comment) {
                if ($comment->user_id !== null) {
                    $commenters[] = (string) $comment->user_id;
                }
            }
        }

        $ids = $reports
            ->flatMap(fn (FeedbackReport $r): array => array_filter([$r->user_id, $r->resolved_by, $r->confirmed_by]))
            ->merge(array_filter($commenters))
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        /** @var Collection<int, User> $users */
        $users = User::on(SuperAdminContext::CONNECTION)->whereIn('id', $ids)->get(['id', 'name', 'email']);

        /** @var array<string, array{name: string, email: string}> $map */
        $map = $users->mapWithKeys(fn (User $u): array => [
            (string) $u->getKey() => ['name' => $u->name, 'email' => $u->email],
        ])->all();

        return $map;
    }

    /**
     * Names and emails for a set of user ids, read through the `users` SELECT bypass in an elevated transaction
     * of its own (M175) — for the console's support-token list, whose owners are platform super-admins that
     * no tenant context would reveal on the ordinary connection.
     *
     * @param  list<string>  $ids
     * @return array<string, array{name: string, email: string}>
     */
    public function userNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<string, array{name: string, email: string}> $map */
        $map = $this->elevated(function () use ($ids): array {
            /** @var Collection<int, User> $users */
            $users = User::on(SuperAdminContext::CONNECTION)->whereIn('id', $ids)->get(['id', 'name', 'email']);

            return $users->mapWithKeys(fn (User $u): array => [
                (string) $u->getKey() => ['name' => $u->name, 'email' => $u->email],
            ])->all();
        });

        return $map;
    }

    /**
     * Write one PLATFORM audit row (`tenant_id` NULL) — M175's support tokens and every call made with one.
     *
     * The second caller of {@see AuditLogger::record()}'s `$connection` (the first is
     * {@see self::updatePlatformSettings()}), for the same reason: a row that belongs to no tenant cannot pass
     * the strict append-only INSERT policy on the app connection, so it is written on the elevated connection
     * through `audits_superadmin_insert`, inside {@see self::elevated()} — still the only place elevation opens.
     * Redaction stays single-sourced: `platform_api_tokens.token_hash` is an unconditional secret.
     *
     * @param  ?array<string, mixed>  $old
     * @param  ?array<string, mixed>  $new
     */
    public function recordPlatformAudit(
        AuditEvent $event,
        string $auditableType,
        string $auditableId,
        ?array $old = null,
        ?array $new = null,
        ?string $actorId = null,
    ): void {
        $this->elevated(function () use ($event, $auditableType, $auditableId, $old, $new, $actorId): void {
            $this->audit->record(
                $event,
                $auditableType,
                $auditableId,
                old: $old,
                new: $new,
                actorId: $actorId,
                connection: SuperAdminContext::CONNECTION,
            );
        });
    }

    /**
     * One page of the PLATFORM ledger — `audits` rows with `tenant_id IS NULL` (I7b, PRD Feature #12).
     * The third elevated read, and the only one whose policy is narrowed rather than unrestricted
     * ({@see TenantIsolation::platformRowsBypass()}). A super-admin action against a
     * SPECIFIC tenant is deliberately not here: it lands in that tenant's own ledger (RBAC §9).
     *
     * ⚠️ **`withoutGlobalScope(Audit::$tenantScope)` IS MANDATORY AND ITS ABSENCE FAILS SILENTLY** — the
     * same trap {@see listFeedback()} documents, now on a second surface. {@see BelongsToTenant} injects a
     * PHP-side `where tenant_id = <context ?? NO_TENANT_SENTINEL>` into every query independently of RLS,
     * and `Model::on()` does not remove it. On the console there is no context, so the sentinel matches
     * nothing and the page renders "No platform activity yet" over a populated ledger.
     *
     * ⚠️ **`whereNull('tenant_id')` IS SEPARATELY MANDATORY — it is THREE things and only one of them is
     * belt-and-braces.** Dropping a scope does not add a predicate, so:
     *   1. it is the ORM half of the isolation, keeping the two-layer agreement {@see BelongsToTenant}'s
     *      docblock says this project keeps rather than making the application depend on the database for
     *      a correctness property;
     *   2. it is the query plan. `audits_tenant_select` carries no `TO` clause, so it defaults to PUBLIC
     *      and applies to the elevated role too, and Postgres OR-composes same-command permissive policies.
     *      The planner cannot know at plan time that the tenant branch is unsatisfiable here, so an OR over
     *      two branches costs the ordered index path. A user-level `IS NULL` on a plain column is leakproof,
     *      may be pushed below the security barrier, and restores the backward scan on
     *      `audits_tenant_recent_idx (tenant_id, id)` with `id DESC` satisfied and no sort;
     *   3. it is what makes the surface's contract legible at the call site.
     * "The policy already does that" is exactly the reasoning that would delete it.
     *
     * **Plain arrays, never a paginator and never live models.** `paginate()` would work on this connection
     * inside this transaction, but (a) it does not clamp `page`, and `?page=999` on a three-row ledger
     * returns nothing while `empty_reason` computes `no_rows` — printing "nobody has saved a change on the
     * Platform page" over a non-empty compliance ledger; and (b) the GUC is transaction-local, so ANY model
     * returned out of {@see elevated()} carries dead elevation: a later `load()`/`refresh()` would hit the
     * strict base policies and return nothing, silently. Arrays cannot fail that way.
     *
     * **`orderByDesc('id')`, never `created_at`** — uuidv7 gives recency for free and no index leads with
     * the timestamp. **Actor names via an explicit second query, not `with('user:id,name')`** — reason 1 of
     * {@see listFeedback()}, and here the silent failure would render every row's actor as "Unknown user"
     * on the one screen built to attribute actions to people.
     *
     * @param  array{user_id?: ?string, from?: ?CarbonInterface, to?: ?CarbonInterface}  $filters
     * @return array{rows: list<array<string, mixed>>, actors: list<array{value: string, label: string}>, meta: array{current_page: int, last_page: int, total: int, per_page: int}}
     */
    public function listPlatformAudits(array $filters, int $perPage, int $page): array
    {
        /** @var array{rows: list<array<string, mixed>>, actors: list<array{value: string, label: string}>, meta: array{current_page: int, last_page: int, total: int, per_page: int}} $result */
        $result = $this->elevated(function () use ($filters, $perPage, $page): array {
            $query = Audit::on(SuperAdminContext::CONNECTION)
                ->withoutGlobalScope(Audit::$tenantScope)
                ->whereNull('tenant_id')
                ->when($filters['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
                ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
                ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
                ->orderByDesc('id');

            $total = (clone $query)->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $current = min(max(1, $page), $lastPage);

            /** @var Collection<int, Audit> $rows */
            $rows = $query->forPage($current, $perPage)->get();

            $names = $this->platformActorNames($rows);

            return [
                'rows' => array_values($rows->map(fn (Audit $a): array => [
                    'id' => (string) $a->getKey(),
                    'created_at' => $a->created_at?->toIso8601String(),
                    'event' => $a->event->value,
                    'auditable_type' => $a->auditable_type,
                    'auditable_id' => (string) $a->auditable_id,
                    // Three states, matching AuditLogPresenter::actorLabel(). `is_system` is derived from
                    // a null user_id, NOT from the is_system_action column, which AuditLogger hard-codes
                    // false on every row.
                    'actor' => $a->user_id === null ? 'System' : ($names[$a->user_id] ?? 'Unknown user'),
                    'is_system' => $a->user_id === null,
                    'ip_address' => $a->ip_address,
                    'old_values' => $a->old_values,
                    'new_values' => $a->new_values,
                    'redacted_fields' => $a->redacted_fields ?? [],
                ])->all()),
                'actors' => $this->platformOperators(),
                'meta' => [
                    'current_page' => $current,
                    'last_page' => $lastPage,
                    'total' => $total,
                    'per_page' => $perPage,
                ],
            ];
        });

        return $result;
    }

    /**
     * Actor display names for one page of the platform ledger, keyed by user id — one query through the
     * `users` SELECT bypass, inside the caller's already-open elevated transaction.
     *
     * @param  Collection<int, Audit>  $rows
     * @return array<string, string>
     */
    private function platformActorNames(Collection $rows): array
    {
        // `user_id` ONLY. `acting_as_user_id` is deliberately not collected: this viewer reads the
        // `tenant_id IS NULL` slice, and an impersonated row is tenant-scoped by construction, so no row
        // reaching here can carry one. See PlatformAuditPresenter for the full argument.
        /** @var list<string> $ids */
        $ids = $rows->pluck('user_id')->filter()->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        /** @var Collection<int, User> $users */
        $users = User::on(SuperAdminContext::CONNECTION)->whereIn('id', $ids)->get(['id', 'name']);

        $map = [];
        foreach ($users as $user) {
            $map[(string) $user->getKey()] = $user->name;
        }

        return $map;
    }

    /**
     * The actor-filter catalog for the platform ledger: the PLATFORM OPERATOR roster, not every user.
     *
     * This is {@see AuditLogPresenter::actorOptions()}'s argument — read the roster,
     * never `SELECT DISTINCT` on `audits` — transplanted to the correct roster for this surface. That
     * method itself does NOT port: it runs `User::query()` under tenant RLS, which on the console has
     * neither a tenant context nor the elevated connection, and would return an empty catalog with no
     * error. {@see listAllUsers()} is equally wrong here for the opposite reason — it returns every user
     * in the deployment, hundreds of options of which none but a super-admin can ever match a row.
     *
     * Accepted limitation, stated so it is not later read as a bug: a person whose `is_super_admin` flag
     * was revoked stops being a filter OPTION while their existing rows still render under their real name
     * ({@see platformActorNames()} looks up by id, unconditionally). Losing a filter entry is recoverable;
     * a dropdown of bare uuids is not.
     *
     * @return list<array{value: string, label: string}>
     */
    private function platformOperators(): array
    {
        /** @var Collection<int, User> $users */
        $users = User::on(SuperAdminContext::CONNECTION)
            ->where('is_super_admin', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return array_values($users->map(fn (User $u): array => [
            'value' => (string) $u->getKey(),
            'label' => $u->name !== '' ? $u->name : 'Unknown user',
        ])->all());
    }

    /**
     * One feedback report by id, read across tenants (I7a). Used by the console's screenshot route, which
     * must learn the report's `tenant_id` before it can adopt that tenant's context to reach the
     * attachment row. Returns null when the id is unknown — the caller 404s.
     *
     * The returned model is bound to the ELEVATED connection and its elevation is already gone (the GUC is
     * transaction-local). Treat it as a read-only value object: never `save()` it.
     *
     * Drops the ORM tenant scope for the reason {@see listFeedback()} spells out — without it this returns
     * null for every id and the console 404s reports that plainly exist.
     */
    public function findFeedback(string $reportId): ?FeedbackReport
    {
        /** @var ?FeedbackReport $report */
        $report = $this->elevated(fn (): ?FeedbackReport => FeedbackReport::on(SuperAdminContext::CONNECTION)
            ->withoutGlobalScope(FeedbackReport::$tenantScope)
            ->find($reportId));

        return $report;
    }

    /**
     * The {@see Attachment} row behind a report's screenshot, read for the console (I7a).
     *
     * **This is why `attachments` needs no super-admin bypass of its own, and must not get one.** The
     * report already names its tenant, so the attachment is reachable through the H4 adopt-context pattern:
     * one transaction with that tenant's context adopted, the ordinary strict SELECT policy passing
     * unaided, context restored in `finally`. A bypass on `attachments` would have handed the operator
     * every respondent's uploaded file and every OCR source scan in the deployment — an enormous
     * widening, bought to read one image the platform is already entitled to see.
     *
     * Returns null when the report has no screenshot, or when the row is soft-deleted (the SoftDeletes
     * global scope, which is what actually stops a deleted screenshot rendering — not the FK).
     */
    public function feedbackScreenshot(FeedbackReport $report): ?Attachment
    {
        if ($report->screenshot_attachment_id === null) {
            return null;
        }

        return DB::transaction(function () use ($report): ?Attachment {
            $savedTenant = TenantContext::currentTenantId();
            $savedUser = TenantContext::currentUserId();
            TenantContext::applyLocal($report->tenant_id);

            try {
                /** @var ?Attachment $attachment */
                $attachment = Attachment::query()->find($report->screenshot_attachment_id);

                return $attachment;
            } finally {
                TenantContext::applyLocal($savedTenant, $savedUser);
            }
        });
    }

    /**
     * Move a feedback report through its lifecycle (I7a) — the console's one write, and the event
     * `docs/audit-compliance-logging-spec.md` §1 registers for this table: *"`updated` (status transitions
     * by platform support) — support-team accountability for how a tenant's feedback report was handled."*
     *
     * ── NO ELEVATED WRITE, BY DESIGN ────────────────────────────────────────────────────────────────────
     * The bypass on `feedback_reports` is SELECT-only. A transition names exactly one report whose tenant
     * is already known, so this uses the H4 adopt-tenant-context pattern ({@see self::changeStatus()}):
     * one transaction on the ORDINARY connection with the affected tenant's context adopted, so both the
     * UPDATE and its audit INSERT pass the strict policies unaided, and the prior context is restored in
     * `finally`. The audit therefore lands in the AFFECTED TENANT'S OWN LEDGER — RBAC §9 transparency: the
     * workspace that reported a problem can see, on its own /audit-log, that the operator handled it. An
     * elevated write would have produced a `tenant_id = NULL` row invisible to exactly the people entitled
     * to see it.
     *
     * ⚠️ **The auditable type is `'feedback_reports'` — PLURAL.** `AuditRedactor::PII` and
     * `AuditableTypes::LABELS` are both keyed that way for this table, unlike the singular `'submission'`
     * and `'attachment'`. Emitting `'feedback_report'` would still write a perfectly valid-looking row,
     * and would silently switch OFF redaction of `remarks`/`browser_info` for it.
     *
     * ── THE REPORTER IS TOLD (M175, `R-9bfd832e`, `D139`) ──────────────────────────────────────────────────
     * `$note` is the support team's reply, stored on the report (`resolution_note`) whenever one is given and
     * kept when none is. Reaching Resolved or Declined dispatches `feedback_closed` to the REPORTER (since M179 also to
     * every member who wrote in the thread — `FeedbackLifecycle::tell()`) — inside
     * this transaction, so the bell row, the preference lookup and the reporter's address all pass the strict
     * policies under the adopted context, and the queued email waits for the commit (`after_commit`). The reply
     * reaches the email as mail-only context, never `data` ({@see NotificationDispatcher::dispatch()}), and the
     * audit records that it changed without its words ({@see AuditRedactor::PII}).
     *
     * Returns the row as written, so the platform support API can answer with it without re-reading it on
     * another connection before the write is committed (M175).
     *
     * ── THE MOVE ITSELF LIVES IN THE FEEDBACK LIFECYCLE (M179, `R-129c44c3`) ──────────────────────────────────
     * This method is the support DOOR: it adopts the tenant context and hands the move to
     * {@see FeedbackLifecycle::support()}, which the testers' door shares. Until M179 the guard ran here, before
     * the transaction, against the model the caller held — and the row was then re-read with no lock, so two
     * moves at once could both pass a guard against a status that no longer held, and the audit recorded the
     * stale status as the old one. The lifecycle reads the row `FOR UPDATE` under this adopted context and judges
     * the move by it. `$report` now only says WHICH report and in WHICH workspace.
     *
     * @throws SuperAdminException on a transition the lifecycle does not offer from the row's real status
     */
    public function transitionFeedback(FeedbackReport $report, FeedbackStatus $to, User $actor, ?string $note = null): FeedbackReport
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        try {
            /** @var FeedbackReport $written */
            $written = DB::transaction(function () use ($report, $to, $actor, $note): FeedbackReport {
                $savedTenant = TenantContext::currentTenantId();
                $savedUser = TenantContext::currentUserId();
                TenantContext::applyLocal($report->tenant_id);

                try {
                    // The thread is loaded HERE, under the adopted context: after the commit the API holds no
                    // tenant context, and the elevated connection cannot see an uncommitted write.
                    return $this->feedback->support((string) $report->getKey(), $to, $actor, $note)->load('comments');
                } finally {
                    TenantContext::applyLocal($savedTenant, $savedUser);
                }
            });
        } catch (FeedbackLifecycleException $refused) {
            throw new SuperAdminException($refused->getMessage(), previous: $refused);
        }

        return $written;
    }

    /**
     * Load comments relayed outside the Feedback button into one workspace (M179, `R-e727ca94`, `D150`; ADR-0023
     * §D7) — the support API's `POST /feedback/relayed`, and its only caller. Resolves the workspace (by slug or
     * id) and the reporter (an ACTIVE member of it, by email; the workspace's owner when none is named), then
     * adopts that workspace's tenant context and hands the batch to {@see FeedbackRelay}: create or update by
     * reference, never rewriting a status, telling no one, every item audited in the workspace's own ledger.
     * All or nothing: one transaction.
     *
     * @param  list<array{reference: string, title: string, remarks: string, source_label?: ?string, status?: ?string, note?: ?string, type?: ?string, received_at?: ?string, confirmed_at?: ?string}>  $items
     * @return list<array{reference: string, id: string, outcome: string}>
     *
     * @throws FeedbackRelayException for an unknown workspace or a reporter who is not an active member of it
     */
    public function relayFeedback(string $tenantKey, ?string $reporterEmail, array $items, User $actor): array
    {
        /** @var Tenant|null $tenant */
        $tenant = Str::isUuid($tenantKey)
            ? Tenant::query()->find($tenantKey)
            : Tenant::query()->where('slug', $tenantKey)->first();

        if ($tenant === null) {
            throw FeedbackRelayException::unknownTenant($tenantKey);
        }

        // `runFor()`, not the save/apply/`finally`-restore shape `transitionFeedback()` above still carries: a
        // database error inside the batch must reach the caller as itself, not as the 25P02 a restore issued on
        // an aborted transaction would replace it with (the open row the M3 adversarial pass filed on that shape).
        /** @var list<array{reference: string, id: string, outcome: string}> $results */
        $results = TenantContext::runFor(
            (string) $tenant->getKey(),
            fn (): array => $this->relay->relay($this->relayReporter($tenant, $reporterEmail), $items, $actor),
        );

        return $results;
    }

    /** The relayed reports' reporter: an active member named by email, or the workspace's owner. */
    private function relayReporter(Tenant $tenant, ?string $email): User
    {
        $userId = $email === null || trim($email) === ''
            ? $tenant->owner_user_id
            : User::query()->whereRaw('lower(email) = lower(?)', [trim($email)])->value('id');

        $active = $userId !== null && TenantUser::query()
            ->where('user_id', $userId)
            ->where('status', TenantUserStatus::Active->value)
            ->exists();

        /** @var User|null $user */
        $user = $active ? User::query()->find($userId) : null;

        if ($user === null) {
            throw FeedbackRelayException::unknownReporter();
        }

        return $user;
    }

    /**
     * The support team's reply in a report's thread (M179, `R-129c44c3`, `D151`) — the console's reply box and
     * the support API's `POST /feedback/{id}/comments`. The same door as {@see self::transitionFeedback()}: adopt
     * the report's tenant context on the ordinary connection, so the message and its audit pass the strict
     * policies and the audit lands in that workspace's own ledger; {@see FeedbackLifecycle::supportReply()} does
     * the rest, and tells the reporter and the thread.
     */
    public function replyToFeedback(FeedbackReport $report, User $actor, ?string $body): FeedbackComment
    {
        // `runFor()`, for the reason {@see self::relayFeedback()} gives.
        /** @var FeedbackComment $comment */
        $comment = TenantContext::runFor(
            (string) $report->tenant_id,
            fn (): FeedbackComment => $this->feedback->supportReply((string) $report->getKey(), $actor, $body),
        );

        return $comment;
    }

    /**
     * Open the elevated super-admin RLS context for exactly one transaction on the dedicated
     * connection, run the callback, and let the context die on commit/rollback (is_local = true). The
     * ONLY place elevation is ever opened.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function elevated(Closure $callback): mixed
    {
        return DB::connection(SuperAdminContext::CONNECTION)->transaction(function () use ($callback) {
            SuperAdminContext::applyLocal();

            return $callback();
        });
    }
}
