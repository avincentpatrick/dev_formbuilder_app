<?php

declare(strict_types=1);

use App\Support\Ops\NightlyBackupLog;
use App\Support\Ops\NightlyBackupVerdict;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| M268 (`R-91237328`, `D240`): the nightly backup's own log is the only witness to whether last night's copy left the box.
|--------------------------------------------------------------------------
| `scripts/nightly-backup.ps1` ends every run with one `result=<code> <message>` line, and nothing in the app can read the
| off-box target itself (only SYSTEM's vaulted credential reaches it). These cases pin how that line is judged: a code
| other than 0, a newest run older than the allowed age, and a log that cannot be read are each something to tell a
| person, and only a recent `result=0` is not. Pure: no framework, no database.
*/

/** A throwaway log holding exactly these bytes. PowerShell's Add-Content writes CRLF, so the cases do too. */
function nightlyBackupLogFile(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'nightly-backup-log-');
    file_put_contents($path, $contents);

    return $path;
}

/** One line as the script writes it: Write-BackupLog's UTC stamp, a space, then the message. */
function nightlyBackupLine(string $stamp, string $message): string
{
    return $stamp.' '.$message."\r\n";
}

function nightlyBackupNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-12-09T01:00:00Z');
}

function judgeNightlyBackup(string $contents, int $maxAgeHours = 26): NightlyBackupVerdict
{
    return (new NightlyBackupLog)->judge(nightlyBackupLogFile($contents), nightlyBackupNow(), $maxAgeHours);
}

it('reads a recent result=0 as a night that worked', function (): void {
    $verdict = judgeNightlyBackup(
        nightlyBackupLine('2026-12-08T17:30:12Z', 'dumped C:\meridian\backups\nightly\deploy-20261208-173012.dump (1173778 bytes)')
        .nightlyBackupLine('2026-12-08T17:30:14Z', 'copied to \\192.168.1.119\MeridianBackup$\deploy-20261208-173012.dump, SHA-256 A2395B01')
        .nightlyBackupLine('2026-12-08T17:30:14Z', 'result=0 dump taken, copied off the box and checked'),
    );

    expect($verdict->isOk())->toBeTrue()
        ->and($verdict->state)->toBe(NightlyBackupVerdict::OK)
        ->and($verdict->code)->toBe(0)
        ->and($verdict->at?->toIso8601ZuluString())->toBe('2026-12-08T17:30:14Z')
        ->and($verdict->scriptMessage)->toBe('dump taken, copied off the box and checked');
});

it('reads every code the script defines as a night that needs attention, in its own plain words', function (int $code, string $words): void {
    $verdict = judgeNightlyBackup(nightlyBackupLine('2026-12-08T17:30:14Z', "result={$code} the script's own words"));

    expect($verdict->isOk())->toBeFalse()
        ->and($verdict->state)->toBe(NightlyBackupVerdict::FAILED)
        ->and($verdict->code)->toBe($code)
        ->and($verdict->scriptMessage)->toBe("the script's own words")
        ->and($verdict->summary())->toContain($words)
        ->and($verdict->summary())->toContain('2026-12-08 17:30 UTC');
})->with([
    'no dump' => [1, 'took no dump'],
    'the copy failed' => [2, 'is on the box only'],
    'no target' => [3, 'no target is set'],
    'a code the script does not define' => [7, 'code 7'],
]);

it('keeps the script\'s message free of the carriage return PowerShell writes', function (): void {
    $verdict = judgeNightlyBackup(nightlyBackupLine('2026-12-08T17:30:14Z', 'result=2 the target cannot be reached'));

    expect($verdict->scriptMessage)->toBe('the target cannot be reached');
});

it('judges the newest result, whichever way the nights went', function (): void {
    $failedThenFixed = judgeNightlyBackup(
        nightlyBackupLine('2026-12-07T17:30:14Z', 'result=2 the copy failed')
        .nightlyBackupLine('2026-12-08T17:30:14Z', 'result=0 dump taken, copied off the box and checked'),
    );
    $fineThenFailed = judgeNightlyBackup(
        nightlyBackupLine('2026-12-07T17:30:14Z', 'result=0 dump taken, copied off the box and checked')
        .nightlyBackupLine('2026-12-08T17:30:14Z', 'result=2 the copy failed'),
    );

    expect($failedThenFixed->isOk())->toBeTrue()
        ->and($fineThenFailed->isOk())->toBeFalse()
        ->and($fineThenFailed->code)->toBe(2);
});

it('ignores every line that is not a result, and a result line with an impossible date', function (): void {
    $verdict = judgeNightlyBackup(
        nightlyBackupLine('2026-12-08T17:30:14Z', 'result=2 the copy failed')
        .nightlyBackupLine('2026-12-08T17:30:20Z', 'pruned deploy-20261108-173012.dump from the target')
        ."could not write the log: access denied\r\n"
        .nightlyBackupLine('2026-13-45T99:99:99Z', 'result=0 not a real night')
        ."\r\n",
    );

    expect($verdict->code)->toBe(2)
        ->and($verdict->at?->toIso8601ZuluString())->toBe('2026-12-08T17:30:14Z');
});

it('reads a result whose message ran on to a second line', function (): void {
    $verdict = judgeNightlyBackup(
        nightlyBackupLine('2026-12-08T17:30:14Z', "result=2 the copy of deploy-20261208-173012.dump failed: The network path\r\nwas not found."),
    );

    expect($verdict->code)->toBe(2)
        ->and($verdict->scriptMessage)->toBe('the copy of deploy-20261208-173012.dump failed: The network path');
});

it('reads a good night older than the allowed age as no backup at all', function (): void {
    $verdict = judgeNightlyBackup(nightlyBackupLine('2026-12-07T17:30:14Z', 'result=0 dump taken, copied off the box and checked'));

    expect($verdict->isOk())->toBeFalse()
        ->and($verdict->state)->toBe(NightlyBackupVerdict::STALE)
        ->and($verdict->summary())->toContain('No nightly backup has finished since 2026-12-07 17:30 UTC')
        ->and($verdict->summary())->toContain('26 hours');
});

it('allows exactly the age, and not one second more', function (): void {
    $atTheLimit = judgeNightlyBackup(nightlyBackupLine('2026-12-07T23:00:00Z', 'result=0 dump taken, copied off the box and checked'));
    $pastTheLimit = judgeNightlyBackup(nightlyBackupLine('2026-12-07T22:59:59Z', 'result=0 dump taken, copied off the box and checked'));

    expect($atTheLimit->isOk())->toBeTrue()
        ->and($pastTheLimit->state)->toBe(NightlyBackupVerdict::STALE);
});

it('says when the last run it found also failed', function (): void {
    $verdict = judgeNightlyBackup(nightlyBackupLine('2026-12-05T17:30:14Z', 'result=2 the copy failed'));

    expect($verdict->state)->toBe(NightlyBackupVerdict::STALE)
        ->and($verdict->code)->toBe(2)
        ->and($verdict->summary())->toContain('is on the box only');
});

it('reads a log with no result at all as no backup at all', function (string $contents): void {
    $verdict = judgeNightlyBackup($contents);

    expect($verdict->state)->toBe(NightlyBackupVerdict::STALE)
        ->and($verdict->at)->toBeNull()
        ->and($verdict->code)->toBeNull()
        ->and($verdict->summary())->toContain('records no nightly backup');
})->with([
    'an empty log' => [''],
    'a run that never finished' => [nightlyBackupLine('2026-12-08T17:30:12Z', 'dumped C:\meridian\backups\nightly\deploy-20261208-173012.dump (1173778 bytes)')],
]);

it('reads a missing log as something to tell a person, never as silence', function (): void {
    $missing = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nightly-backup-log-that-does-not-exist.log';

    $verdict = (new NightlyBackupLog)->judge($missing, nightlyBackupNow(), 26);

    expect($verdict->isOk())->toBeFalse()
        ->and($verdict->state)->toBe(NightlyBackupVerdict::UNREADABLE)
        ->and($verdict->summary())->toContain($missing)
        ->and($verdict->summary())->toContain('does not exist');
});

it('reads a folder where the log should be as a log that cannot be read', function (): void {
    $verdict = (new NightlyBackupLog)->judge(sys_get_temp_dir(), nightlyBackupNow(), 26);

    expect($verdict->state)->toBe(NightlyBackupVerdict::UNREADABLE)
        ->and($verdict->summary())->toContain('cannot be read');
});

it('reads only the end of a long log', function (): void {
    $filler = str_repeat(nightlyBackupLine('2026-12-08T17:30:13Z', 'pruned deploy-20261001-173012.dump from the target'), 2000);

    $endsWell = judgeNightlyBackup(
        nightlyBackupLine('2026-12-01T17:30:14Z', 'result=2 an old failure')
        .$filler
        .nightlyBackupLine('2026-12-08T17:30:14Z', 'result=0 dump taken, copied off the box and checked'),
    );
    $onlyResultTooFarBack = judgeNightlyBackup(
        nightlyBackupLine('2026-12-08T17:30:12Z', 'result=0 dump taken, copied off the box and checked').$filler,
    );

    expect(strlen($filler))->toBeGreaterThan(NightlyBackupLog::TAIL_BYTES)
        ->and($endsWell->isOk())->toBeTrue()
        ->and($onlyResultTooFarBack->state)->toBe(NightlyBackupVerdict::STALE)
        ->and($onlyResultTooFarBack->at)->toBeNull();
});
