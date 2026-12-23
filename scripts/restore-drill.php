<?php

declare(strict_types=1);

/*
 * When the testing site's next database restore drill is due (M258, `R-38ba2f94`).
 *
 * WHY THIS EXISTS. `docs/deployment-infrastructure.md` §5 item 4 asks for a restore drill every quarter, because a
 * backup never test-restored is not a verified backup. `M216` ran the first on 2026-11-09, and nothing said when the
 * next was due: a drill prescribed in prose is a drill that goes unrun. This reads the drill log and dates the next
 * one, and `scripts/preflight.php` runs it at every session start, so the drill comes up on its own.
 *
 * THE LOG. `docs/claims/restore-drills.md` — one markdown table whose rows start with the drill's date (`YYYY-MM-DD`)
 * and whose fourth cell, Result, starts with `Passed` or `Failed`. It sits under `docs/claims/` so that a drill is
 * logged on the trunk as one commit with no CI run and no deploy.
 *
 * WHAT IT REFUSES TO GUESS AT, and why each is "cannot measure" rather than a verdict:
 *   - a date after today: a mistyped year would otherwise push the next drill out by a year, quietly;
 *   - a date that does not exist (2026-02-30): PHP would roll it into March;
 *   - a table row that is neither the header, the separator nor a dated row with a Result cell;
 *   - no log, or a table with no rows.
 * And ONLY A PASSED DRILL DATES THE NEXT ONE: a failed drill logged later must keep the warning up, not silence it.
 *
 * QUARTERLY IS THREE CALENDAR MONTHS, CLAMPED to the last day of the month it lands in. `modify('+3 months')` turns
 * 2026-11-30 into 2027-03-02 (measured on the host's PHP 8.4.14 before this was written).
 *
 * Host PHP, no `vendor/`, and no git — `git` is not installed in the app container, and Pest runs every arm of this
 * there (`tests/Feature/Docs/RestoreDrillReminderTest.php`).
 *
 * Usage:
 *   php scripts/restore-drill.php [--log=<file>] [--today=YYYY-MM-DD]
 *
 * EXIT CODES — distinct, so `preflight` can tell them apart:
 *   0 not due yet · 1 due within the lead, due today, overdue, or no drill has ever passed ·
 *   2 cannot measure (named on the line) · 3 usage
 */

/** The drill's interval, in calendar months: §5 item 4's "quarterly". */
const DRILL_EVERY_MONTHS = 3;

/** How many days before the due date the reminder starts — time enough to find an hour at the box. */
const DRILL_LEAD_DAYS = 14;

const DRILL_LOG = 'docs/claims/restore-drills.md';

const EXIT_NOT_DUE = 0;
const EXIT_DUE = 1;
const EXIT_CANNOT_MEASURE = 2;
const EXIT_USAGE = 3;

$root = dirname(__DIR__);
$utc = new DateTimeZone('UTC');
$logPath = $root.'/'.DRILL_LOG;
$today = new DateTimeImmutable('today', $utc);

// Every argument is checked against the list, reading $argv rather than getopt(), which silently drops an unknown long
// option and would let a typo fall through to the default log.
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--log=(.+)$/', $argument, $m) === 1) {
        $logPath = $m[1];
    } elseif (preg_match('/^--today=(.*)$/', $argument, $m) === 1) {
        $parsed = drill_date($m[1], $utc);
        if ($parsed === null) {
            usage("--today must be a real date, YYYY-MM-DD; got '{$m[1]}'.");
        }
        $today = $parsed;
    } else {
        usage("unknown argument '{$argument}'.");
    }
}

if (! is_file($logPath) || ($text = file_get_contents($logPath)) === false) {
    cannot_measure("no drill log at {$logPath}.");
}

$rows = 0;
$lastPassed = null;

// ⛔ explode("\n"), never preg_split on \R: without the /u modifier \R matches a byte inside common UTF-8 characters.
foreach (explode("\n", $text) as $line) {
    $line = trim(rtrim($line, "\r"));

    if (! str_starts_with($line, '|')) {
        continue;
    }

    $cells = array_map('trim', explode('|', trim($line, '|')));

    if ($cells[0] === 'Date' || preg_match('/^:?-+:?$/', $cells[0]) === 1) {
        continue;
    }

    $date = drill_date($cells[0], $utc);
    if ($date === null) {
        cannot_measure("a row of {$logPath} does not start with a real date (YYYY-MM-DD): {$line}");
    }
    if (count($cells) < 4) {
        cannot_measure("a row of {$logPath} has no Result cell: {$line}");
    }
    if ($date > $today) {
        cannot_measure("a row of {$logPath} is dated after today ({$today->format('Y-m-d')}): {$line}");
    }

    $rows++;

    if (preg_match('/^passed\b/i', $cells[3]) === 1 && ($lastPassed === null || $date > $lastPassed)) {
        $lastPassed = $date;
    }
}

if ($rows === 0) {
    cannot_measure("{$logPath} records no drill at all.");
}

if ($lastPassed === null) {
    say("no passed drill is recorded in {$logPath} - a backup never test-restored is not a verified backup.");
    exit(EXIT_DUE);
}

$due = drill_due($lastPassed, $utc);
$days = (int) $today->diff($due)->format('%r%a');
$last = $lastPassed->format('Y-m-d');
$dueOn = $due->format('Y-m-d');

if ($days < 0) {
    say("the restore drill is OVERDUE: it was due {$dueOn}, ".(-$days)." day(s) ago (last passed {$last}).");
    exit(EXIT_DUE);
}

if ($days === 0) {
    say("the restore drill is due today, {$dueOn} (last passed {$last}).");
    exit(EXIT_DUE);
}

if ($days <= DRILL_LEAD_DAYS) {
    say("the restore drill is due {$dueOn}, in {$days} day(s) (last passed {$last}).");
    exit(EXIT_DUE);
}

say("last passed restore drill {$last}; the next is due {$dueOn}, in {$days} days.");
exit(EXIT_NOT_DUE);

// ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────

/** A `YYYY-MM-DD` that names a real day, or null. */
function drill_date(string $value, DateTimeZone $utc): ?DateTimeImmutable
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }

    return new DateTimeImmutable($value, $utc);
}

/** The last passed drill plus DRILL_EVERY_MONTHS calendar months, clamped to the last day of the month it lands in. */
function drill_due(DateTimeImmutable $last, DateTimeZone $utc): DateTimeImmutable
{
    $months = (int) $last->format('Y') * 12 + (int) $last->format('n') - 1 + DRILL_EVERY_MONTHS;
    $year = intdiv($months, 12);
    $month = $months % 12 + 1;
    $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $utc))->format('t');

    return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, min((int) $last->format('j'), $lastDay)), $utc);
}

function say(string $message): void
{
    fwrite(STDOUT, "restore-drill: {$message}\n");
}

function cannot_measure(string $why): never
{
    say("cannot measure - {$why}");
    exit(EXIT_CANNOT_MEASURE);
}

function usage(string $why): never
{
    fwrite(STDERR, "restore-drill: {$why}\nusage: php scripts/restore-drill.php [--log=<file>] [--today=YYYY-MM-DD]\n");
    exit(EXIT_USAGE);
}
