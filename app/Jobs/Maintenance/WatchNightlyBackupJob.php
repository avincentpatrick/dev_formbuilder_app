<?php

declare(strict_types=1);

namespace App\Jobs\Maintenance;

use App\Jobs\MaintenanceJob;
use App\Support\Ops\NightlyBackupWatch;

/**
 * Tells a person when the testing box's nightly backup did not leave the box — M268 (`R-91237328`, `D240`).
 *
 * Until this job, `scripts/nightly-backup.ps1` reported only through its exit code and its log, and nothing read
 * either, so a lost off-box copy (the half of the backup that survives a dead disk) could go unnoticed for weeks.
 * Scheduled daily at 01:00 UTC, 09:00 on the box (`routes/console.php`): it judges the log's newest night and mails
 * `deploy.backup_alert_mail` about anything but a recent good one. It repeats every morning until a good night.
 *
 * Does its work INLINE, as {@see VerifyCustomDomainsJob} does: it reads one file and touches no table, so it has no
 * tenant to fan out to, and the mail it sends is queued on `mail` with scalars only, like every sibling notification.
 */
final class WatchNightlyBackupJob extends MaintenanceJob
{
    protected function sweep(): void
    {
        $watch = app(NightlyBackupWatch::class);

        $verdict = $watch->verdict();
        if ($verdict === null || $verdict->isOk()) {
            return;
        }

        $watch->tellAbout($verdict);
    }
}
