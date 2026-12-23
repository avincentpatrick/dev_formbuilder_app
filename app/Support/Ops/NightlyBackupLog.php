<?php

declare(strict_types=1);

namespace App\Support\Ops;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads the testing box's nightly backup log and judges its newest night — M268 (`R-91237328`, `D240`).
 *
 * ── WHY THE LOG, AND NOT THE DUMP OR THE TARGET ─────────────────────────────────────────────────
 * `scripts/nightly-backup.ps1` takes a dump on the box, then copies it to a share on another machine and compares
 * SHA-256 on both sides. Nothing in this application can read that share: only SYSTEM's vaulted credential reaches it
 * (runbook §8.2 step 12). And the age of the newest dump ON the box cannot tell a lost copy from a good night, because
 * codes 2 and 3 take a perfectly fresh dump and fail only the copy. The script's own last `result=` line carries the
 * verdict it measured, so that line is what is read.
 *
 * ── THE LINE, AND ITS TWIN ──────────────────────────────────────────────────────────────────────
 * `Write-BackupLog` stamps every line `yyyy-MM-ddTHH:mm:ssZ` in UTC, and `Stop-Backup` writes `result=<code> <message>`
 * once, as a run's last line. {@see self::RESULT_LINE} is that shape, and `tests/Feature/Docs/BackupRunbookTest.php`
 * pins the script's two format strings and its default path against this class, so an edit to either half fails there.
 *
 * Pure: no framework and no database, so the judgement is tested without either. Only the last
 * {@see self::TAIL_BYTES} are read; the log grows by a few lines a night, so the newest run is always inside them.
 */
final class NightlyBackupLog
{
    /** `scripts/nightly-backup.ps1`'s `-LogFile` default, which the task on the box does not override. */
    public const BOX_DEFAULT_PATH = 'C:\meridian\backups\backup.log';

    /** A run's last line: the UTC stamp, then `result=<code> <message>`. */
    public const RESULT_LINE = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z) result=(\d+) ?(.*)$/';

    public const TAIL_BYTES = 65536;

    public function judge(string $path, CarbonImmutable $now, int $maxAgeHours): NightlyBackupVerdict
    {
        if (! is_file($path)) {
            return NightlyBackupVerdict::unreadable($path, $maxAgeHours, missing: ! file_exists($path));
        }

        $tail = $this->tail($path);
        if ($tail === null) {
            return NightlyBackupVerdict::unreadable($path, $maxAgeHours, missing: false);
        }

        // explode(), never a regex newline class: a split on `\R` without the unicode modifier breaks inside UTF-8.
        foreach (array_reverse(explode("\n", $tail)) as $line) {
            if (preg_match(self::RESULT_LINE, rtrim($line, "\r"), $match) !== 1) {
                continue;
            }

            // Native, not Carbon's: Carbon's strict mode throws on a malformed stamp, and one bad line must not hide the rest.
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $match[1], new DateTimeZone('UTC'));
            if ($parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $match[1]) {
                continue; // an impossible date, which createFromFormat would otherwise roll over into a real one
            }
            $at = CarbonImmutable::instance($parsed);

            return NightlyBackupVerdict::ran(
                $path,
                $maxAgeHours,
                $at,
                (int) $match[2],
                $match[3],
                recent: $at->greaterThanOrEqualTo($now->subHours($maxAgeHours)),
            );
        }

        return NightlyBackupVerdict::neverRan($path, $maxAgeHours);
    }

    /** The last {@see self::TAIL_BYTES} of the file, its first partial line dropped; null when it cannot be read. */
    private function tail(string $path): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $size = filesize($path);
            $offset = $size === false ? 0 : max(0, $size - self::TAIL_BYTES);
            if ($offset > 0 && fseek($handle, $offset) !== 0) {
                return null;
            }

            $bytes = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if ($bytes === false) {
            return null;
        }

        if ($offset > 0) {
            $newline = strpos($bytes, "\n");
            $bytes = $newline === false ? '' : substr($bytes, $newline + 1);
        }

        return $bytes;
    }
}
