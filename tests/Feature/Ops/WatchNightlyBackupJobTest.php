<?php

declare(strict_types=1);

use App\Jobs\Maintenance\WatchNightlyBackupJob;
use App\Notifications\Ops\NightlyBackupNeedsAttention;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/*
|--------------------------------------------------------------------------
| M268 (`R-91237328`, `D240`): a night whose copy did not leave the box is mailed to one address set on the box.
|--------------------------------------------------------------------------
| The daily check reads the nightly backup's own log (`NightlyBackupLog`) and tells `deploy.backup_alert_mail` about
| anything but a recent `result=0`: a failed run, no run in the allowed age, or a log it cannot read. A good night sends
| nothing, and a host that keeps no nightly backup (no log configured: every machine but the box) checks nothing.
*/

/** A log whose last line is this result, stamped this many hours before the frozen now. */
function watchedNightlyBackupLog(string $result, int $hoursAgo = 8): string
{
    $path = tempnam(sys_get_temp_dir(), 'watched-nightly-backup-');
    $stamp = CarbonImmutable::now('UTC')->subHours($hoursAgo)->format('Y-m-d\TH:i:s\Z');
    file_put_contents($path, "{$stamp} dumped deploy.dump (1173778 bytes)\r\n{$stamp} {$result}\r\n");

    return $path;
}

function watchNightlyBackup(?string $log, ?string $address = 'operator@example.test'): void
{
    config()->set('deploy.nightly_log', $log);
    config()->set('deploy.backup_alert_mail', $address);

    (new WatchNightlyBackupJob)->handle();
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T01:00:00Z'));
    Notification::fake();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('sends nothing after a good night', function (): void {
    watchNightlyBackup(watchedNightlyBackupLog('result=0 dump taken, copied off the box and checked'));

    Notification::assertNothingSent();
});

it('checks nothing on a host that keeps no nightly backup', function (?string $log): void {
    watchNightlyBackup($log);

    Notification::assertNothingSent();
})->with(['not set' => [null], 'empty' => ['']]);

it('mails the address once when last night\'s copy did not leave the box', function (): void {
    watchNightlyBackup(watchedNightlyBackupLog('result=2 the target on the desktop cannot be reached'));

    Notification::assertSentOnDemandTimes(NightlyBackupNeedsAttention::class, 1);
    Notification::assertSentOnDemand(
        NightlyBackupNeedsAttention::class,
        fn (NightlyBackupNeedsAttention $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'operator@example.test'
            && str_contains($mail->summary, 'is on the box only')
            && str_contains($mail->scriptMessage, 'cannot be reached')
            && $mail->test === false,
    );
});

it('mails the address when no night has finished within the allowed age', function (): void {
    watchNightlyBackup(watchedNightlyBackupLog('result=0 dump taken, copied off the box and checked', hoursAgo: 31));

    Notification::assertSentOnDemand(
        NightlyBackupNeedsAttention::class,
        fn (NightlyBackupNeedsAttention $mail): bool => str_contains($mail->summary, 'No nightly backup has finished since'),
    );
});

it('mails the address when the log cannot be read, never staying silent', function (): void {
    $missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'a-nightly-backup-log-that-is-not-there.log';

    watchNightlyBackup($missing);

    Notification::assertSentOnDemand(
        NightlyBackupNeedsAttention::class,
        fn (NightlyBackupNeedsAttention $mail): bool => str_contains($mail->summary, 'does not exist')
            && $mail->logPath === $missing,
    );
});

it('writes a warning naming the missing setting when there is nobody to mail', function (): void {
    Log::spy();

    watchNightlyBackup(watchedNightlyBackupLog('result=2 the copy failed'), address: null);

    Notification::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message): bool => str_contains($message, 'MERIDIAN_BACKUP_ALERT_MAIL')
            && str_contains($message, 'is on the box only'),
    );
});

it('says in the mail what happened, what is still safe and where to look', function (): void {
    $mail = (new NightlyBackupNeedsAttention(
        summary: 'The nightly backup at 2026-12-08 17:30 UTC took a dump, but the copy off the box failed or did not match, so that dump is on the box only.',
        scriptMessage: 'the copy of deploy-20261208-173012.dump did not match',
        logPath: 'C:\meridian\backups\backup.log',
    ))->toMail(new AnonymousNotifiable);
    $text = implode("\n", array_map(static fn (mixed $line): string => (string) $line, $mail->introLines));

    expect($mail->subject)->toBe('The nightly backup needs attention')
        ->and($text)->toContain('is on the box only')
        ->and($text)->toContain('the copy of deploy-20261208-173012.dump did not match')
        ->and($text)->toContain('every deploy takes its own dump')
        ->and($text)->toContain('meridian-test-db-backup')
        ->and($text)->toContain('C:\meridian\backups\backup.log')
        ->and($text)->toContain('section 8.2, step 12')
        ->and($text)->toContain('every morning');
});

it('marks a test alert as a test in its subject and its first line', function (): void {
    $mail = (new NightlyBackupNeedsAttention(
        summary: 'The nightly backup at 2026-12-08 17:30 UTC took a dump, copied it off the box and checked the copy.',
        scriptMessage: '',
        logPath: 'C:\meridian\backups\backup.log',
        test: true,
    ))->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toStartWith('Test:')
        ->and((string) $mail->introLines[0])->toContain('This is a test');
});
