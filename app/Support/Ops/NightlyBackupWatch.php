<?php

declare(strict_types=1);

namespace App\Support\Ops;

use App\Jobs\Maintenance\WatchNightlyBackupJob;
use App\Jobs\MaintenanceJob;
use App\Notifications\Ops\NightlyBackupNeedsAttention;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * The nightly backup's verdict on this host, and the one address told about it — M268 (`R-91237328`, `D240`).
 *
 * Shared by the daily {@see WatchNightlyBackupJob} and `php artisan backup:nightly-status`, so the box's hand check
 * reads exactly what the morning mail reads. Configured in `config/deploy.php`:
 *   - `nightly_log`: the script's log. Null on every machine that keeps no nightly backup, which checks nothing.
 *   - `nightly_max_age_hours`: how old the newest run may be before it counts as no backup.
 *   - `backup_alert_mail`: one address, set in the box's `.env`. Never every super admin: `users` sits under row
 *     security a {@see MaintenanceJob} may not read, and a demo seed can leave super admins with addresses
 *     nobody reads.
 */
final class NightlyBackupWatch
{
    public function __construct(private readonly NightlyBackupLog $log) {}

    public function logPath(): ?string
    {
        $path = config('deploy.nightly_log');

        return is_string($path) && $path !== '' ? $path : null;
    }

    public function address(): ?string
    {
        $address = config('deploy.backup_alert_mail');

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    /** Null on a host with no nightly backup log configured. */
    public function verdict(): ?NightlyBackupVerdict
    {
        $path = $this->logPath();

        return $path === null ? null : $this->log->judge(
            $path,
            CarbonImmutable::now('UTC'),
            max(1, (int) config('deploy.nightly_max_age_hours', 26)),
        );
    }

    /**
     * Mail the configured address. Returns that address, or null when none is set, which is written to the log as a
     * warning naming the setting, because a verdict nobody is told is the defect this class exists to end.
     */
    public function tell(string $summary, string $scriptMessage, string $logPath, bool $test = false): ?string
    {
        $address = $this->address();
        if ($address === null) {
            Log::warning("The nightly backup needs attention, and MERIDIAN_BACKUP_ALERT_MAIL is not set, so nobody was told: {$summary}");

            return null;
        }

        Notification::route('mail', $address)->notify(new NightlyBackupNeedsAttention(
            summary: $summary,
            scriptMessage: $scriptMessage,
            logPath: $logPath,
            test: $test,
        ));

        return $address;
    }

    public function tellAbout(NightlyBackupVerdict $verdict, bool $test = false): ?string
    {
        return $this->tell($verdict->summary(), $verdict->scriptMessage ?? '', $verdict->logPath, $test);
    }
}
