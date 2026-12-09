<?php

declare(strict_types=1);

namespace App\Notifications\Ops;

use App\Enums\QueueName;
use App\Jobs\Maintenance\WatchNightlyBackupJob;
use App\Notifications\Concerns\CarriesTenantBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\Queue;

/**
 * Tells the box's operator that the nightly backup needs attention — M268 (`R-91237328`, `D240`).
 *
 * Sent by {@see WatchNightlyBackupJob} every morning while the newest night is not a recent good one, and once, marked
 * as a test, by `php artisan backup:nightly-status --test-mail`. The only notification addressed to the platform's
 * operator rather than to a workspace: it goes to the one address in `deploy.backup_alert_mail`, as an on-demand
 * notifiable, and carries scalars only, the shape of every sibling in `scripts/job-payload-lint.php`'s EXEMPT_JOBS. No
 * workspace sends it, so it renders the product palette ({@see CarriesTenantBrand}'s empty default).
 */
#[Queue(QueueName::Mail)]
final class NightlyBackupNeedsAttention extends Notification implements ShouldQueue
{
    use CarriesTenantBrand;
    use Queueable;

    public function __construct(
        public readonly string $summary,
        public readonly string $scriptMessage,
        public readonly string $logPath,
        public readonly bool $test = false,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->test
            ? 'Test: the nightly backup alert reaches you'
            : 'The nightly backup needs attention');

        if ($this->test) {
            $mail->line('This is a test of the nightly backup alert, sent by `php artisan backup:nightly-status --test-mail` on the box. It shows what a real alert looks like, and the reading below is today\'s.');
        }

        $mail->line($this->summary);

        if ($this->scriptMessage !== '') {
            $mail->line("The backup script's own words: {$this->scriptMessage}");
        }

        return $this->branded(
            $mail
                ->line('Still safe: every deploy takes its own dump before it changes anything, and that does not depend on the nightly task.')
                ->line("Where to look, on the box: the Last Run Result of the task meridian-test-db-backup in Task Scheduler, and the end of {$this->logPath}. docs/deployment-infrastructure.md, section 8.2, step 12, sets the task up and says what each result means.")
                ->line('This mail comes every morning while the backup needs attention, and stops after a good night.')
        );
    }
}
