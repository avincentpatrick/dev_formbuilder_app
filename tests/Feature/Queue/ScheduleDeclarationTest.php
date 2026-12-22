<?php

declare(strict_types=1);

use App\Enums\QueueName;
use App\Jobs\Maintenance\PruneFailedJobsJob;
use App\Jobs\Maintenance\ReapExpiredDraftsJob;
use App\Jobs\Maintenance\RefreshConnectorTokensJob;
use App\Jobs\Maintenance\RollUpUsageCountersJob;
use App\Jobs\Maintenance\SweepScheduledFormsJob;
use App\Jobs\Maintenance\SweepWebhookRetriesJob;
use App\Jobs\Maintenance\VerifyCustomDomainsJob;
use App\Jobs\Maintenance\WatchNightlyBackupJob;
use App\Jobs\MaintenanceJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0007's scheduler tier. Pest boots the CONSOLE kernel, so routes/console.php is loaded in the
 * test suite and the declarations are really registered here.
 *
 * ASSERTS REGISTRATION, NEVER SUPPRESSION. The schedule mutex and WithoutOverlapping locks ride the
 * cache store, which phpunit.xml pins to `array` — per-process, so a test claiming "the second run was
 * suppressed" would be measuring the wrong thing.
 */
uses(RefreshDatabase::class);

it('registers the failed-jobs sweep on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), PruneFailedJobsJob::class),
    );

    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('10 3 * * *');
});

it('registers the usage-counter rollup on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), RollUpUsageCountersJob::class),
    );

    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('40 2 * * *'); // dailyAt('02:40')
});

it('registers the draft-expiry reaper on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), ReapExpiredDraftsJob::class),
    );

    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('40 3 * * *'); // dailyAt('03:40')
});

it('registers the scheduled-forms state-flip sweep on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), SweepScheduledFormsJob::class),
    );

    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('*/5 * * * *'); // everyFiveMinutes()
});

it('registers the webhook retry-ladder sweep on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), SweepWebhookRetriesJob::class),
    );

    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('*/5 * * * *'); // everyFiveMinutes()
});

it('registers the connector token-refresh sweep on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), RefreshConnectorTokensJob::class),
    );

    // hourly() against a 2-hour refresh lead (H15a / ADR-0009 §D6). For a one-hour token that renews every grant
    // on every sweep, so one missed sweep does expire it; the request and delivery paths hand off (M95).
    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('0 * * * *');
});

it('registers the custom-domain verification sweep on the expected cadence', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), VerifyCustomDomainsJob::class),
    );

    // everyFifteenMinutes(), not five: an impatient tenant can trigger a check on demand from
    // POST /api/v1/domains/{domain}/verify, so the sweep only covers the unattended cases — the
    // propagation tail, expired claims, and the periodic re-read of a domain whose DNS has lapsed
    // (H22a / ADR-0012).
    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('*/15 * * * *');
});

it('registers the nightly backup watch once a day, after the backup and inside office hours', function (): void {
    $events = app(Schedule::class)->events();

    $match = collect($events)->first(
        fn ($event): bool => str_contains($event->getSummaryForDisplay(), WatchNightlyBackupJob::class),
    );

    // M268 (`R-91237328`, `D240`): 01:00 UTC is 09:00 on the box, about seven and a half hours after the 01:30 backup
    // starts. Once a day, so a night that needs attention is mailed every morning until a good one.
    expect($match)->not->toBeNull()
        ->and($match->expression)->toBe('0 1 * * *');
});

it('keeps every scheduled job queueable rather than inline', function (): void {
    // Schedule::job() silently falls back to dispatchNow() for a non-ShouldQueue object. A job that
    // lost its interface would then run INSIDE the scheduler process — synchronously, without the
    // §D4 listener's worker edges and without the fairness limiter, while blocking the next tick.
    foreach ([PruneFailedJobsJob::class, RollUpUsageCountersJob::class, ReapExpiredDraftsJob::class, SweepScheduledFormsJob::class, SweepWebhookRetriesJob::class, RefreshConnectorTokensJob::class, VerifyCustomDomainsJob::class, WatchNightlyBackupJob::class] as $job) {
        expect(is_subclass_of($job, ShouldQueue::class))->toBeTrue()
            ->and(is_subclass_of($job, MaintenanceJob::class))->toBeTrue();
    }
});

it('never introduces a console kernel', function (): void {
    // Illuminate\Foundation\Console\Kernel::shouldDiscoverCommands() is `get_class($this) === __CLASS__`,
    // so ANY console-kernel subclass silently stops routes/console.php being loaded — killing every
    // schedule declaration and the `inspire` command, with no error. Cheap to assert, invisible to
    // debug if it ever happens.
    expect(file_exists(app_path('Console/Kernel.php')))->toBeFalse();
});

it('prunes only failed jobs older than the retention window', function (): void {
    $retention = (int) config('queue.failed.retention_days', 14);

    DB::table('failed_jobs')->insert([
        [
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => QueueName::Submissions->value,
            'payload' => '{}',
            'exception' => 'stale',
            'failed_at' => now()->subDays($retention + 1),
        ],
        [
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => QueueName::Submissions->value,
            'payload' => '{}',
            'exception' => 'recent',
            'failed_at' => now()->subDay(),
        ],
    ]);

    (new PruneFailedJobsJob)->handle();

    // The recent one must survive: this is a retention sweep, not a truncate. `failed_jobs` is the
    // only record a failure ever happened, so over-pruning destroys the evidence §D12 depends on.
    expect(DB::table('failed_jobs')->pluck('exception')->all())->toBe(['recent']);
});
