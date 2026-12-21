<?php

declare(strict_types=1);

namespace App\Services\Submissions;

use App\Enums\AuditEvent;
use App\Enums\UsageMetric;
use App\Exceptions\Entitlements\QuotaExceededException;
use App\Jobs\Submissions\GeneratePdfJob;
use App\Models\Submission;
use App\Models\User;
use App\Services\Entitlements\QuotaGuard;
use App\Services\Entitlements\UsageMeter;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Everything that must happen IN-REQUEST when a staff user asks for a submission PDF
 * (Increment H17), before {@see GeneratePdfJob} takes over on a worker.
 *
 * Each of the three steps is here rather than in the job for a specific reason:
 *
 *  1. QUOTA PRE-FLIGHT. `QuotaExceededException` is rendered as a 402 / error toast by
 *     `bootstrap/app.php`, which needs a request. Thrown on a worker it is just a job failure the
 *     user never sees. Asking for one byte answers the only question decidable before the render:
 *     "is this tenant already at its ceiling?" — the common case. The job re-checks with the real
 *     byte count, which is the only place the exact size is knowable.
 *  2. METER. `UsageMetric::ExportsCount` is metered, never enforced: it is `Unclassified`, and all
 *     three `QuotaGuard` methods throw `LogicException` on a non-`HardBlock` metric. Reclassifying
 *     it would flip `isGauge()` and break `EnforcementModeTest`, so H17 does what
 *     `SubmissionExporter` does — meters the REQUEST, not the completion. A refused or failed
 *     render still counts, exactly as a streamed export that the user cancels does.
 *  3. AUDIT. `AuditLogger` hard-codes `is_system_action = false` and resolves the actor from
 *     `Auth::id()`, so a row written from a worker is malformed — H12a met this and chose to write
 *     no audit at all. At enqueue the actor is live, so the row is correct. This is the FIRST call
 *     site of `AuditEvent::Exported`, which has been in the enum (and in the `audits_event_check`
 *     constraint) since H4 with nothing writing it.
 *
 * No `DomainEventType` case is added. That enum doubles as the webhook and connector SUBSCRIPTION
 * vocabulary, so a new case silently widens both products' event catalogues and both UIs' option
 * lists — and it is CHECK-constrained, so it is a migration too. A PDF request is not a domain
 * event anyone has asked to subscribe to.
 *
 * ── ONE REQUEST AT A TIME, PER PERSON AND SUBMISSION (M264, `R-463a1768`) ───────────────────────
 * Nothing de-duplicated a second request: asked again while the first was still being made — a
 * second click once the toast had gone, a second tab — it rendered twice, emailed twice, wrote two
 * in-app notifications, two `exported` audit rows and two meter ticks. (Not two stored files or two
 * storage charges: the job supersedes by a fixed path and charges only the size difference.) A
 * double click never reached it, because the button ignores clicks while it is loading.
 *
 * A `Cache::add` per submission AND requester, taken after the quota pre-flight and before the
 * meter, the audit and the dispatch, so a repeat changes nothing at all. Per requester, because the
 * job emails the person who asked: a colleague asking for the same response still gets their own
 * copy. {@see GeneratePdfJob} clears the key when it ends, whatever the outcome. If the job throws
 * and is retried, the database cache's delete rolls back with the job's transaction, so the key
 * stays while a retry is still coming; after a final failure it lapses by {@see self::PENDING_SECONDS}.
 * `ShouldBeUnique` on the job alone would still have metered and audited the repeat.
 */
final class SubmissionPdfRequestService
{
    /**
     * How long a request counts as still being made, if the job never says otherwise. Comfortably
     * above the job's own 110-second timeout, short enough that after a crash the person can simply
     * ask again a few minutes later.
     */
    public const int PENDING_SECONDS = 300;

    public function __construct(
        private readonly QuotaGuard $quota,
        private readonly UsageMeter $meter,
        private readonly AuditLogger $audit,
    ) {}

    /** The cache key that marks one person's request for one submission's PDF as still being made. */
    public static function pendingKey(string $submissionId, string $userId): string
    {
        return "submission-pdf-pending:{$submissionId}:{$userId}";
    }

    /**
     * Pre-flight, record, and dispatch — unless this person's request for this PDF is still being made.
     *
     * @return bool true when a render was queued; false when an earlier request is still pending, in
     *              which case nothing was metered, audited or dispatched
     *
     * @throws QuotaExceededException when the tenant is already at its storage ceiling
     */
    public function queue(Submission $submission, User $user): bool
    {
        $this->quota->assertCanCreate(UsageMetric::StorageBytes);

        $pending = self::pendingKey((string) $submission->getKey(), (string) $user->getKey());

        if (! Cache::add($pending, true, self::PENDING_SECONDS)) {
            return false;
        }

        try {
            $this->meter->increment(UsageMetric::ExportsCount);

            $this->audit->record(
                AuditEvent::Exported,
                'submission',
                (string) $submission->getKey(),
                null,
                ['format' => 'pdf'],
                (string) $user->getKey(),
            );

            GeneratePdfJob::dispatch(
                (string) $submission->getKey(),
                (string) TenantContext::currentTenantId(),
                (string) $user->getKey(),
            );
        } catch (Throwable $e) {
            // Nothing was queued, so nothing is pending: the next click must be allowed to try again.
            Cache::forget($pending);

            throw $e;
        }

        return true;
    }
}
