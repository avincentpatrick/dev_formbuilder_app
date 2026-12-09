<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Maintenance\WatchNightlyBackupJob;
use App\Support\Ops\NightlyBackupVerdict;
use App\Support\Ops\NightlyBackupWatch;
use Illuminate\Console\Command;

/**
 * M268 (`R-91237328`, `D240`) — reads the nightly backup's newest night exactly as the daily
 * {@see WatchNightlyBackupJob} does, for a person at the box.
 *
 * Exit 0: a recent good night. Exit 1: a night that needs attention (the job mails it). Exit 2: nothing was measured,
 * because no log is configured on this host or the log cannot be read. `--test-mail` also sends one alert, marked as a
 * test, to `MERIDIAN_BACKUP_ALERT_MAIL`, so the box proves the alert reaches a person before a real failure has to.
 */
final class NightlyBackupStatusCommand extends Command
{
    protected $signature = 'backup:nightly-status
                            {--test-mail : Also send one test alert to MERIDIAN_BACKUP_ALERT_MAIL}';

    protected $description = "Read the nightly backup's newest night from its log, as the daily alert does";

    public function handle(NightlyBackupWatch $watch): int
    {
        $verdict = $watch->verdict();

        if ($verdict === null) {
            $summary = 'No nightly backup log is configured on this host, so nothing was read (MERIDIAN_NIGHTLY_BACKUP_LOG).';
            $this->warn($summary);
            $exit = 2;
        } else {
            $summary = $verdict->summary();
            $verdict->isOk() ? $this->info($summary) : $this->error($summary);
            if (($verdict->scriptMessage ?? '') !== '') {
                $this->line("The backup script's own words: {$verdict->scriptMessage}");
            }
            $exit = match ($verdict->state) {
                NightlyBackupVerdict::OK => 0,
                NightlyBackupVerdict::UNREADABLE => 2,
                default => 1,
            };
        }

        if (! $this->option('test-mail')) {
            return $exit;
        }

        $sentTo = $verdict === null
            ? $watch->tell($summary, '', 'no log configured', test: true)
            : $watch->tellAbout($verdict, test: true);

        if ($sentTo === null) {
            $this->error('MERIDIAN_BACKUP_ALERT_MAIL is not set, so no test mail was sent.');

            return 2;
        }

        $this->info("Sent a test alert to {$sentTo}. It leaves through the queue's mail worker.");

        return $exit;
    }
}
