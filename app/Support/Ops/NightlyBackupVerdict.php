<?php

declare(strict_types=1);

namespace App\Support\Ops;

use Carbon\CarbonImmutable;

/**
 * What the nightly backup's own log says about the newest night — M268 (`R-91237328`, `D240`).
 *
 * Read by {@see NightlyBackupLog}, mailed by {@see NightlyBackupWatch}, printed by `backup:nightly-status`. Only `ok`
 * is silent: a failed run, no run within the allowed age and a log that cannot be read are each something a person must
 * hear about, because each one can mean that nothing has left the box.
 */
final readonly class NightlyBackupVerdict
{
    /** The newest run ended `result=0` within the allowed age: a dump was taken, copied off the box and checked. */
    public const OK = 'ok';

    /** The newest run, within the allowed age, ended with any other code. */
    public const FAILED = 'failed';

    /** No run finished within the allowed age, or the log records none at all. */
    public const STALE = 'stale';

    /** The log is missing, or cannot be read. */
    public const UNREADABLE = 'unreadable';

    /** What `scripts/nightly-backup.ps1`'s `.NOTES` says each code means, in the words a person reads. */
    private const CODES = [
        0 => 'took a dump, copied it off the box and checked the copy',
        1 => 'took no dump',
        2 => 'took a dump, but the copy off the box failed or did not match, so that dump is on the box only',
        3 => 'took a dump, but no target is set, so nothing is off the box and that dump is on the box only',
    ];

    private function __construct(
        public string $state,
        public string $logPath,
        public int $maxAgeHours,
        public ?CarbonImmutable $at = null,
        public ?int $code = null,
        public ?string $scriptMessage = null,
        public bool $missing = false,
    ) {}

    public static function ran(string $logPath, int $maxAgeHours, CarbonImmutable $at, int $code, string $message, bool $recent): self
    {
        $state = ! $recent ? self::STALE : ($code === 0 ? self::OK : self::FAILED);

        return new self($state, $logPath, $maxAgeHours, $at, $code, $message);
    }

    public static function neverRan(string $logPath, int $maxAgeHours): self
    {
        return new self(self::STALE, $logPath, $maxAgeHours);
    }

    public static function unreadable(string $logPath, int $maxAgeHours, bool $missing): self
    {
        return new self(self::UNREADABLE, $logPath, $maxAgeHours, missing: $missing);
    }

    public function isOk(): bool
    {
        return $this->state === self::OK;
    }

    /** One plain sentence, or two when the last run found was both too old and not a good one. */
    public function summary(): string
    {
        if ($this->state === self::UNREADABLE) {
            return $this->missing
                ? "The backup log {$this->logPath} does not exist, so nothing is known about the nightly backup."
                : "The backup log {$this->logPath} cannot be read, so nothing is known about the nightly backup.";
        }

        if ($this->at === null || $this->code === null) {
            return "The backup log {$this->logPath} records no nightly backup that finished, so nothing is known to be off the box.";
        }

        $when = $this->at->utc()->format('Y-m-d H:i').' UTC';
        $ran = "The nightly backup at {$when} ".$this->meaning($this->code).'.';

        if ($this->state !== self::STALE) {
            return $ran;
        }

        $stale = "No nightly backup has finished since {$when}, more than {$this->maxAgeHours} hours ago.";

        return $this->code === 0 ? $stale : $stale.' '.$ran;
    }

    private function meaning(int $code): string
    {
        return self::CODES[$code] ?? "ended with code {$code}, which the script does not define";
    }
}
