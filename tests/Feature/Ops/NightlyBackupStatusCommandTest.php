<?php

declare(strict_types=1);

use App\Notifications\Ops\NightlyBackupNeedsAttention;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/*
|--------------------------------------------------------------------------
| M268 (`R-91237328`, `D240`): `php artisan backup:nightly-status` reads the same verdict the daily check mails.
|--------------------------------------------------------------------------
| Run on the box by hand. Its exit code says what it read: 0 a recent good night, 1 a night that needs attention,
| 2 nothing measured (no log configured, or a log it cannot read). `--test-mail` sends one alert marked as a test to the
| configured address, which is how the box proves that the alert reaches a person before a real failure has to.
*/

function nightlyBackupStatusLog(string $result, int $hoursAgo = 8): string
{
    $path = tempnam(sys_get_temp_dir(), 'nightly-backup-status-');
    $stamp = CarbonImmutable::now('UTC')->subHours($hoursAgo)->format('Y-m-d\TH:i:s\Z');
    file_put_contents($path, "{$stamp} {$result}\r\n");

    return $path;
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09T01:00:00Z'));
    Notification::fake();
    config()->set('deploy.backup_alert_mail', 'operator@example.test');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('exits 0 and says so after a good night', function (): void {
    config()->set('deploy.nightly_log', nightlyBackupStatusLog('result=0 dump taken, copied off the box and checked'));

    $this->artisan('backup:nightly-status')
        ->expectsOutputToContain('copied it off the box and checked the copy')
        ->assertExitCode(0);

    Notification::assertNothingSent();
});

it('exits 1 for a night that needs attention, and quotes the script', function (string $result, int $hoursAgo, string $words): void {
    config()->set('deploy.nightly_log', nightlyBackupStatusLog($result, $hoursAgo));

    $this->artisan('backup:nightly-status')
        ->expectsOutputToContain($words)
        ->assertExitCode(1);

    Notification::assertNothingSent();
})->with([
    'the copy failed' => ['result=2 the copy did not match', 8, 'the copy did not match'],
    'no recent night' => ['result=0 dump taken, copied off the box and checked', 31, 'No nightly backup has finished since'],
]);

it('exits 2 when it measured nothing', function (?string $log, string $words): void {
    config()->set('deploy.nightly_log', $log);

    $this->artisan('backup:nightly-status')
        ->expectsOutputToContain($words)
        ->assertExitCode(2);
})->with([
    'no log configured' => [null, 'MERIDIAN_NIGHTLY_BACKUP_LOG'],
    'a log that is not there' => [sys_get_temp_dir().DIRECTORY_SEPARATOR.'nightly-backup-status-missing.log', 'does not exist'],
]);

it('sends one test alert to the configured address with --test-mail', function (): void {
    config()->set('deploy.nightly_log', nightlyBackupStatusLog('result=0 dump taken, copied off the box and checked'));

    $this->artisan('backup:nightly-status', ['--test-mail' => true])
        ->expectsOutputToContain('operator@example.test')
        ->assertExitCode(0);

    Notification::assertSentOnDemandTimes(NightlyBackupNeedsAttention::class, 1);
    Notification::assertSentOnDemand(
        NightlyBackupNeedsAttention::class,
        fn (NightlyBackupNeedsAttention $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'operator@example.test'
            && $mail->test === true
            && str_contains($mail->summary, 'copied it off the box and checked the copy'),
    );
});

it('sends a test alert even where no log is configured, so the mail path can be proved on its own', function (): void {
    config()->set('deploy.nightly_log', null);

    $this->artisan('backup:nightly-status', ['--test-mail' => true])->assertExitCode(2);

    Notification::assertSentOnDemand(
        NightlyBackupNeedsAttention::class,
        fn (NightlyBackupNeedsAttention $mail): bool => $mail->test === true && str_contains($mail->summary, 'MERIDIAN_NIGHTLY_BACKUP_LOG'),
    );
});

it('refuses --test-mail with exit 2 when no address is set', function (): void {
    config()->set('deploy.nightly_log', nightlyBackupStatusLog('result=0 dump taken, copied off the box and checked'));
    config()->set('deploy.backup_alert_mail', null);

    $this->artisan('backup:nightly-status', ['--test-mail' => true])
        ->expectsOutputToContain('MERIDIAN_BACKUP_ALERT_MAIL')
        ->assertExitCode(2);

    Notification::assertNothingSent();
});
