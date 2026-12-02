<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| M258 (`R-38ba2f94`, `restore-drill-no-owner`) — the quarterly restore drill comes up on its own.
|--------------------------------------------------------------------------
| `docs/deployment-infrastructure.md` §5 item 4 asks for a database restore drill every quarter, because a backup never
| test-restored is not a verified backup. `M216` ran the first on 2026-11-09, and nothing said when the next was due.
| `scripts/restore-drill.php` dates it from `docs/claims/restore-drills.md`, and `scripts/preflight.php` runs it at every
| session start. The script is host PHP with no `vendor/` and no git, so it is run here as a process over throwaway logs.
|
| Four things carry the weight, and each has a case that a plausible wrong script passes and this one does not:
|  · ONLY A PASSED DRILL DATES THE NEXT ONE. A failed drill logged later must not move the due date, or logging a failure
|    would silence the warning it should raise.
|  · A DATE AFTER TODAY IS REFUSED, NOT COUNTED. A typo of the year would otherwise push the next drill out a year, quietly.
|  · QUARTERLY IS THREE CALENDAR MONTHS, CLAMPED. PHP's `modify('+3 months')` turns 2026-11-30 into 2027-03-02 (measured on
|    the host before this file was written); a drill on the last day of a month falls due on the last day of the third
|    month after it.
|  · PREFLIGHT WARNS AND NEVER BLOCKS. A due drill is the user's to run on the box; it must not stop a session building.
|
| ⚠️ Helpers are prefixed `restoreDrill*`: Pest loads every file in this directory into one process, so a same-named
| file-scope helper is a fatal redeclaration.
*/

const RESTORE_DRILL_NOT_DUE = 0;

const RESTORE_DRILL_DUE = 1;

const RESTORE_DRILL_CANNOT_MEASURE = 2;

const RESTORE_DRILL_USAGE = 3;

/**
 * Run the script over one argument list and return [exit code, combined output]. The exit code is read directly,
 * never through a pipe, because a pipe hides it.
 *
 * @param  list<string>  $arguments
 * @return array{0: int, 1: string}
 */
function restoreDrillRun(array $arguments): array
{
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/restore-drill.php'));

    foreach ($arguments as $argument) {
        $command .= ' '.escapeshellarg($argument);
    }

    $output = [];
    $status = 0;
    exec($command.' 2>&1', $output, $status);

    return [$status, implode("\n", $output)];
}

/** One row of the log's table, in the real log's columns. */
function restoreDrillRow(string $date, string $result): string
{
    return "| {$date} | `meridian` | the nightly dump, into a scratch database | {$result} | `M000` |";
}

/**
 * A throwaway log holding these rows under the real log's header, written into this test's scratch folder.
 *
 * @param  list<string>  $rows
 */
function restoreDrillLog(string $scratch, array $rows): string
{
    $path = $scratch.'/restore-drills-'.Str::random(6).'.md';
    file_put_contents($path, "# Restore drills\n\nSome prose, and a date in it: 2030-01-01.\n\n"
        ."| Date | Database | Restored from | Result | Record |\n|---|---|---|---|---|\n"
        .implode("\n", $rows)."\n");

    return $path;
}

beforeEach(function (): void {
    $this->scratch = sys_get_temp_dir().'/restore-drill-'.Str::random(8);
    mkdir($this->scratch, 0777, true);
});

afterEach(function (): void {
    foreach (glob($this->scratch.'/*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($this->scratch);
});

it('is not due two months after a passed drill, and names the last drill and the next', function (): void {
    $log = restoreDrillLog($this->scratch, [restoreDrillRow('2026-11-09', 'Passed - all 70 tables')]);

    [$status, $out] = restoreDrillRun(['--log='.$log, '--today=2026-12-02']);

    expect($status)->toBe(RESTORE_DRILL_NOT_DUE, $out)
        ->and($out)->toContain('2026-11-09')
        ->and($out)->toContain('2027-02-09');
});

it('starts warning fourteen days before the due date, and not a day sooner', function (): void {
    $log = restoreDrillLog($this->scratch, [restoreDrillRow('2026-11-09', 'Passed')]);

    [$dayBefore, $outBefore] = restoreDrillRun(['--log='.$log, '--today=2027-01-25']);
    [$firstDay, $outFirst] = restoreDrillRun(['--log='.$log, '--today=2027-01-26']);

    expect($dayBefore)->toBe(RESTORE_DRILL_NOT_DUE, $outBefore)
        ->and($firstDay)->toBe(RESTORE_DRILL_DUE, $outFirst)
        ->and($outFirst)->toContain('2027-02-09');
});

it('is due on its due date, and says overdue the day after', function (): void {
    $log = restoreDrillLog($this->scratch, [restoreDrillRow('2026-11-09', 'Passed')]);

    [$onTheDay, $outOnTheDay] = restoreDrillRun(['--log='.$log, '--today=2027-02-09']);
    [$dayAfter, $outAfter] = restoreDrillRun(['--log='.$log, '--today=2027-02-10']);

    expect($onTheDay)->toBe(RESTORE_DRILL_DUE, $outOnTheDay)
        ->and($outOnTheDay)->not->toMatch('/overdue/i')
        ->and($dayAfter)->toBe(RESTORE_DRILL_DUE, $outAfter)
        ->and($outAfter)->toMatch('/overdue/i')
        ->and($outAfter)->toContain('2027-02-09');
});

it('never lets a failed drill reset the clock', function (): void {
    // Without the filter the newest row, 2027-02-01, would date the next drill to 2027-05-01 and read as not due.
    $log = restoreDrillLog($this->scratch, [
        restoreDrillRow('2026-11-09', 'Passed - all 70 tables'),
        restoreDrillRow('2027-02-01', 'Failed - pg_restore exit 1'),
    ]);

    [$status, $out] = restoreDrillRun(['--log='.$log, '--today=2027-02-05']);

    expect($status)->toBe(RESTORE_DRILL_DUE, $out)
        ->and($out)->toContain('2027-02-09')
        ->and($out)->not->toContain('2027-05-01');
});

it('says so when no drill has ever passed', function (): void {
    $log = restoreDrillLog($this->scratch, [restoreDrillRow('2026-11-09', 'Failed - pg_restore exit 1')]);

    [$status, $out] = restoreDrillRun(['--log='.$log, '--today=2026-11-10']);

    expect($status)->toBe(RESTORE_DRILL_DUE, $out)
        ->and($out)->toMatch('/no passed drill/i');
});

it('takes the newest passed drill wherever its row sits', function (): void {
    $log = restoreDrillLog($this->scratch, [
        restoreDrillRow('2026-11-09', 'Passed'),
        restoreDrillRow('2026-08-01', 'Passed'),
    ]);

    [$status, $out] = restoreDrillRun(['--log='.$log, '--today=2026-12-02']);

    expect($status)->toBe(RESTORE_DRILL_NOT_DUE, $out)
        ->and($out)->toContain('2027-02-09');
});

it('counts three calendar months, and a month end falls due on the last day of the third month', function (): void {
    $log = restoreDrillLog($this->scratch, [restoreDrillRow('2026-11-30', 'Passed')]);

    [$status, $out] = restoreDrillRun(['--log='.$log, '--today=2026-12-01']);

    expect($status)->toBe(RESTORE_DRILL_NOT_DUE, $out)
        ->and($out)->toContain('2027-02-28')
        ->and($out)->not->toContain('2027-03-02');
});

it('cannot measure a log it cannot trust', function (array $rows, string $today, string $why): void {
    $log = restoreDrillLog($this->scratch, $rows);

    [$status, $out] = restoreDrillRun(['--log='.$log, '--today='.$today]);

    expect($status)->toBe(RESTORE_DRILL_CANNOT_MEASURE, $why.': '.$out);
})->with([
    'a header and no rows' => [[], '2026-12-02', 'an empty table must not read as never drilled or as fine'],
    // Without the refusal the newest row would date the next drill to 2028-02-09 and read as not due.
    'a date after today' => [[restoreDrillRow('2026-11-09', 'Passed'), restoreDrillRow('2027-11-09', 'Passed')], '2026-12-02', 'a mistyped year must not push the drill out'],
    'a date that does not exist' => [[restoreDrillRow('2026-02-30', 'Passed')], '2026-12-02', 'an impossible date must not be rolled into the next month'],
    'a row whose first cell is not a date' => [[restoreDrillRow('9 Nov 2026', 'Passed')], '2026-12-02', 'a row that cannot be read must not be skipped'],
    'a row too short to carry a result' => [['| 2026-11-09 | `meridian` |'], '2026-12-02', 'a row with no Result cell must not be guessed at'],
]);

it('cannot measure a log that is not there', function (): void {
    [$status, $out] = restoreDrillRun(['--log='.$this->scratch.'/absent.md', '--today=2026-12-02']);

    expect($status)->toBe(RESTORE_DRILL_CANNOT_MEASURE, $out);
});

it('refuses an option it does not know and a today that is not a date', function (string $argument): void {
    [$status, $out] = restoreDrillRun([$argument]);

    expect($status)->toBe(RESTORE_DRILL_USAGE, $out);
})->with([
    'an unknown option' => ['--lgo=docs/claims/restore-drills.md'],
    'a month that does not exist' => ['--today=2026-13-01'],
    'an empty log path' => ['--log='],
]);

it('reads the real log, whose newest passed drill is the one M216 ran or a later one', function (): void {
    $log = (string) file_get_contents(base_path('docs/claims/restore-drills.md'));

    expect($log)->toMatch('/^\| 2026-11-09 \| `meridian` \|.*\| Passed\b/m');

    [$status, $out] = restoreDrillRun([]);
    $named = preg_match('/\b(\d{4}-\d{2}-\d{2})\b/', $out, $match);

    expect($status)->toBeIn([RESTORE_DRILL_NOT_DUE, RESTORE_DRILL_DUE], $out)
        ->and($named)->toBe(1, $out)
        ->and(($match[1] ?? '') >= '2026-11-09')->toBeTrue($out);
});

it('dates the drill in preflight, before the result, and never blocks on it', function (): void {
    $source = (string) file_get_contents(base_path('scripts/preflight.php'));

    $feedback = strpos($source, 'section("Testers\' feedback")');
    $drill = strpos($source, "section('Restore drill')");
    $result = strpos($source, "section('Result')");

    expect($feedback)->not->toBeFalse()
        ->and($drill)->not->toBeFalse('preflight has no Restore drill section')
        ->and($result)->not->toBeFalse()
        ->and($drill)->toBeGreaterThan((int) $feedback)
        ->and($drill)->toBeLessThan((int) $result);

    $block = substr($source, (int) $drill, (int) $result - (int) $drill);

    expect($block)->toContain('scripts/restore-drill.php')
        // ⛔ The one property that matters: a due drill is the user's to run on the box, so this section may inform and
        // warn, and never fail — neither a blocking failure nor a [FAIL] line that reads as one.
        ->and($block)->not->toContain('$failures[]')
        ->and($block)->not->toContain('fail(');
});

it('says in the runbook where drills are logged, what reminds, and who runs one', function (): void {
    $runbook = (string) file_get_contents(base_path('docs/deployment-infrastructure.md'));
    $start = strpos($runbook, '## 5. PostgreSQL Backup');
    $end = strpos($runbook, '## 6. Queue');
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

    $backups = substr($runbook, (int) $start, (int) $end - (int) $start);

    expect($backups)->toContain('docs/claims/restore-drills.md')
        ->and($backups)->toContain('scripts/preflight.php')
        ->and($backups)->toMatch('/the user runs it on the box/i')
        ->and($backups)->not->toContain('Nothing yet reminds anyone')
        // One copy of the date: the log holds it, and the runbook points at the log.
        ->and($backups)->not->toContain('2026-11-09');
});

it('tells a session at its start that preflight dates the restore drill', function (): void {
    $claude = (string) file_get_contents(base_path('CLAUDE.md'));
    $start = strpos($claude, "\n## Start every session");
    $end = strpos($claude, "\n## ", (int) $start + 4);
    expect($start)->not->toBeFalse();

    expect(substr($claude, (int) $start, $end === false ? null : (int) $end - (int) $start))->toMatch('/restore drill/i');
});
