<?php

declare(strict_types=1);

namespace App\Services\Connectors;

use App\Enums\ConnectionStatus;
use App\Enums\DomainEventType;
use App\Events\DomainEvent;
use App\Exceptions\Connectors\UnknownConnectorProviderException;
use App\Jobs\Connectors\DeliverConnectorMessageJob;
use App\Models\Connection;
use App\Models\ConnectionSubscription;
use App\Jobs\Connectors\RefreshOneConnectionJob;
use App\Services\Webhooks\WebhookTester;
use App\Support\Connectors\ConnectorDeliveryResult;
use App\Support\Connectors\ConnectorProvider;
use App\Support\Connectors\ConnectorRegistry;
use App\Support\Tenancy\TenantContext;
use Ramsey\Uuid\Uuid;

/**
 * Sends one synthetic `test.ping` through a delivery rule so a tenant can prove the wiring before a real event
 * depends on it (H15b) — the {@see WebhookTester} analogue for native connectors.
 *
 * It matters more here than it does for webhooks. Slack grants `channels:read` over every public channel but
 * `chat:write` only over channels the app has joined, so the single most likely failure is a rule pointed at a
 * channel nobody invited the bot to — and without a test send the tenant discovers that when their first real
 * submission silently fails to arrive.
 *
 * IT GOES THROUGH THE ADAPTER'S OWN {@see ConnectorProvider::deliver()}, not a private
 * copy of it. That is the whole point of a test: exercising the shipped path means it inherits the SSRF guard,
 * the no-redirect option, the bounded timeouts and — critically — Slack's `ok:false`-at-HTTP-200 classification,
 * none of which can then drift away from what a real delivery does. It also means H16's providers get a tester
 * for free.
 *
 * SYNCHRONOUS and side-effect-free by construction: it persists no `webhook_deliveries` row and consumes no
 * quota, because both of those live in {@see DeliverConnectorMessageJob} rather than in `deliver()`.
 *
 * A CREDENTIAL REJECTION IS NEVER ACTED ON HERE — BUT SINCE M264 IT IS NO LONGER THE LAST WORD (`R-42d2d9e8`).
 * The delivery job revokes a grant and pauses its rules when Slack rejects the token, and that stays the job's
 * job: a transient blip during a voluntary test must not be able to tear down a working connection the tenant
 * never asked us to touch. What changed is what happens BEFORE the report, in the three steps the setup-time
 * directories already take (M95):
 *   1. a token already expired, or inside the 120s delivery lead, is handed to {@see RefreshOneConnectionJob}
 *      before the send, and the test answers "renewing" instead of spending a call on a token the provider will
 *      refuse — this had no pre-flight at all, so a healthy grant answered a test with a refusal;
 *   2. a refused token (Slack's `token_expired` and kin; the 401 Google and Airtable answer an expired token
 *      with) re-reads the grant first: the hourly sweep may have rotated it since the route bound this row, and
 *      then one send with the stored token is the whole fix;
 *   3. otherwise a refreshable grant is handed off, and only a grant that can never be refreshed (Slack without
 *      rotation) keeps the provider's own refusal.
 * None of the three exchanges a token: {@see ConnectionTokenRefresher::handOffIfDue()} says why a request must
 * not, and a hand-off only queues the worker's refresh — whose verdict, `invalid_grant` or a timeout, is the only
 * one that may mark a grant dead, so a blip still tears nothing down.
 *
 * ⚠️ TODAY STEPS 2 AND 3 ARE REACHED BY SLACK ALONE. A spreadsheet or table rule's adapter answers a `test.ping`
 * with `[unsupported_event]` before it calls the provider, because a test carries no submission to write — so
 * the "Google refused the write." the row described cannot happen on this path. That refusal is its own row.
 *
 * `test.ping` is deliberately NOT a {@see DomainEventType} (the H13b convention) — it exists only in
 * this request body, never in the ledger's `event_type` vocabulary, which a DB CHECK and the model's enum cast
 * pin to the real catalog.
 */
final class ConnectorTester
{
    /** The test was not sent: the grant's access is being renewed by the worker. No detail — the modal words it. */
    public const MARKER_RENEWING = '[access_renewing]';

    /** The test was not sent: an earlier renewal did not leave the grant usable, so it was queued again. */
    public const MARKER_RENEWAL_STALLED = '[access_renewal_stalled]';

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectionTokenRefresher $refresher,
    ) {}

    /**
     * @return array{delivered: bool, response_status: ?int, response_time_ms: ?int, response_body_excerpt: ?string, error: ?string}
     */
    public function send(Connection $connection, ConnectionSubscription $subscription): array
    {
        if ($connection->status !== ConnectionStatus::Active) {
            return $this->result(false, null, null, null, '[connection_inactive] Reconnect this workspace before sending a test message.');
        }

        try {
            $adapter = $this->registry->for($connection->provider);
        } catch (UnknownConnectorProviderException) {
            return $this->result(false, null, null, null, '[provider_unavailable] This integration is not available right now.');
        }

        // Step 1 — the pre-flight. Nothing is sent, so there is no status and no timing to report.
        $handOff = $this->refresher->handOffIfDue($connection, now());

        if ($handOff !== null) {
            return $this->result(false, null, null, null, $this->renewalMarker($handOff));
        }

        [$outcome, $elapsedMs] = $this->attempt($adapter, $connection, $subscription);

        if ($this->accessRefused($outcome)) {
            // Step 2 — the sweep may already have rotated the grant; one send with the stored token, never two.
            $fresh = $connection->fresh();

            if ($fresh instanceof Connection
                && $fresh->status === ConnectionStatus::Active
                && $fresh->access_token !== $connection->access_token) {
                [$outcome, $elapsedMs] = $this->attempt($adapter, $fresh, $subscription);
                $connection = $fresh;
            }

            // Step 3 — still refused: hand a refreshable grant to the worker. The provider DID answer, so its
            // status and the time it took are kept; only the reason is ours.
            $handOff = $this->accessRefused($outcome) ? $this->refresher->handOffAfterRejection($connection) : null;

            if ($handOff !== null) {
                return $this->result(false, $outcome->responseStatus, $elapsedMs, null, $this->renewalMarker($handOff));
            }
        }

        // On failure the adapter's excerpt is always a `[marker] message` string, so it goes in `error` — the
        // field the result modal parses for a human reason. Putting it in `response_body_excerpt` (where a
        // receiver's own body belongs) would render it as a raw code block under "the delivery could not be
        // completed", which is exactly the unhelpful outcome the marker convention exists to avoid.
        return $outcome->delivered
            ? $this->result(true, $outcome->responseStatus, $elapsedMs, $outcome->responseExcerpt, null)
            : $this->result(false, $outcome->responseStatus, $elapsedMs, null, $outcome->responseExcerpt);
    }

    /**
     * One send through the adapter's own `deliver()`, timed.
     *
     * @return array{0: ConnectorDeliveryResult, 1: int}
     */
    private function attempt(ConnectorProvider $adapter, Connection $connection, ConnectionSubscription $subscription): array
    {
        $startedAt = microtime(true);
        $outcome = $adapter->deliver($connection, $subscription, $this->envelope());

        return [$outcome, (int) round((microtime(true) - $startedAt) * 1000)];
    }

    /**
     * Did the provider refuse the ACCESS TOKEN? Two shapes, because the adapters classify deliberately apart:
     * Slack's refusals (`token_expired`, `invalid_auth`, …) are {@see ConnectorDeliveryResult::credentialRejected()};
     * Google and Airtable answer an expired token and a revoked grant with the same 401 and report it as a
     * retryable failure, since only a refresh can tell the two apart.
     */
    private function accessRefused(ConnectorDeliveryResult $outcome): bool
    {
        return ! $outcome->delivered && ($outcome->credentialRejected || $outcome->responseStatus === 401);
    }

    /** @param  ConnectionTokenRefresher::HANDOFF_*  $handOff */
    private function renewalMarker(string $handOff): string
    {
        return $handOff === ConnectionTokenRefresher::HANDOFF_STALLED ? self::MARKER_RENEWAL_STALLED : self::MARKER_RENEWING;
    }

    /**
     * The synthetic envelope. Shaped like a real {@see DomainEvent} envelope so the provider's formatter takes
     * exactly the path it takes in production, with no `form_id` — a test belongs to the rule, not to a form.
     *
     * @return array<string, mixed>
     */
    private function envelope(): array
    {
        return [
            'event_id' => Uuid::uuid7()->toString(),
            'event_type' => 'test.ping',
            'occurred_at' => now()->toIso8601String(),
            'tenant_id' => TenantContext::currentTenantId(),
            'api_version' => DomainEvent::API_VERSION,
            'data' => ['message' => 'This is a test event from your form-builder workspace.'],
        ];
    }

    /**
     * The {@see WebhookTester::send()} return shape, byte for byte. Not a coincidence and not worth forking:
     * it lets the outcome ride the existing `testResult` flash key, type as the existing `FlashTestResult`, and
     * render through the existing TestResultModal — which already parses the `[marker] message` prefix the
     * Slack adapter emits.
     *
     * @return array{delivered: bool, response_status: ?int, response_time_ms: ?int, response_body_excerpt: ?string, error: ?string}
     */
    private function result(bool $delivered, ?int $status, ?int $ms, ?string $excerpt, ?string $error): array
    {
        return [
            'delivered' => $delivered,
            'response_status' => $status,
            'response_time_ms' => $ms,
            'response_body_excerpt' => $excerpt,
            'error' => $error,
        ];
    }
}
