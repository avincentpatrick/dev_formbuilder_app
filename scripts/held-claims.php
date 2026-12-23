<?php

declare(strict_types=1);

/*
 * Held and active increments, read from a claim file (M283, `R-75b15e4a`).
 *
 * WHY THIS EXISTS. `scripts/state.php` took the next free increment from the `## RELEASED` headings alone.
 * Since merges wait for a merge point (`D137`), an increment is built, pushed and held for days or weeks
 * under a `## HELD` heading, and none of those numbers is RELEASED. So the hand-off named a number a held
 * pull request already carried: `next=M255` while #647 was `M255`, and `next=M281` while `M281` and `M282`
 * were both held. The ADR and migration namespaces had the same blind spot one level down: the held
 * branches had already taken migrations `2026_08_17_000150` to `000157` and `docs/adr/0026-…`, while the
 * hand-off named `000150` and `0026` as free. A number named free that a held branch carries is a
 * collision the day both merge.
 *
 * ⛔ PURE, AND THAT IS WHY IT IS ITS OWN FILE. `state.php` runs top to bottom and shells `git` and `gh`
 * when loaded, so a test cannot require it. This file does nothing on load, so
 * `tests/Feature/Docs/HeldClaimsTest.php` calls the real parser and `scripts/mutate.php` can prove those
 * tests. `scripts/next-section.php` is the same arrangement, for the same reason.
 *
 * ⛔ THE HEADINGS ARE THE CONSTRAINED FORM, AND NOTHING ELSE IS READ. A held increment's number is taken
 * from its `## HELD — `M<n>`` heading and an active one's from `## Status: ACTIVE CLAIM — `M<n>``, both
 * anchored at the start of a line, exactly as `state.php` reads `## RELEASED`. A sentence that mentions
 * `M290` never moves the number; a heading cannot be written by accident.
 */

/** A held increment's heading. */
const HELD_CLAIM_HEADING = '/^## HELD — `?M(\d{1,3})`?[,\s]/u';

/** The active claim's heading, as `docs/claims/TEMPLATE.md` opens it. */
const ACTIVE_CLAIM_HEADING = '/^## Status: ACTIVE CLAIM — `?M(\d{1,3})`?[,\s]/u';

/**
 * The branch a heading names, in brackets: `(m282-xlsform-import-carries-renames)`. The LAST such bracket
 * on the line, because a heading may quote something in brackets before it, such as "(`D242` A)".
 */
const CLAIM_HEADING_BRANCH = '/\((m\d{1,3}-[a-z0-9][a-z0-9-]*)\)/u';

/** An ADR's file name, and its number. `state.php` reads the directory with the same pattern. */
const ADR_FILE_PATTERN = '/^(\d{4})-.+\.md$/';

/** A migration's file name, and its prefix's two halves. `state.php` reads the directory with the same pattern. */
const MIGRATION_FILE_PATTERN = '/^(\d{4}_\d{2}_\d{2})_(\d{6})_.+\.php$/';

/**
 * Every held or active increment in a claim file's LIVE part — the caller cuts it at `## Template` first,
 * as `derive_increment()` does, so the template's example can never count.
 *
 * @return list<array{n: int, kind: string, branch: ?string}>
 */
function held_claims(string $live): array
{
    $claims = [];

    foreach (explode("\n", $live) as $line) {
        $line = rtrim($line, "\r");

        if (preg_match(HELD_CLAIM_HEADING, $line, $m) === 1) {
            $kind = 'held';
        } elseif (preg_match(ACTIVE_CLAIM_HEADING, $line, $m) === 1) {
            $kind = 'active';
        } else {
            continue;
        }

        $branch = null;

        if (preg_match_all(CLAIM_HEADING_BRANCH, $line, $b) > 0) {
            $branch = (string) end($b[1]);
        }

        $claims[] = ['n' => (int) $m[1], 'kind' => $kind, 'branch' => $branch];
    }

    return $claims;
}

/**
 * The next free increment: one past the highest number RELEASED, HELD or ACTIVE.
 *
 * @param  list<array{n: int, kind: string, branch: ?string}>  $claims
 * @return array{next_free: int, highest_held: ?int, highest_active: ?int}
 */
function next_increment(int $highestReleased, array $claims): array
{
    $held = array_map(static fn (array $c): int => $c['n'], array_filter($claims, static fn (array $c): bool => $c['kind'] === 'held'));
    $active = array_map(static fn (array $c): int => $c['n'], array_filter($claims, static fn (array $c): bool => $c['kind'] === 'active'));

    $highestHeld = $held === [] ? null : max($held);
    $highestActive = $active === [] ? null : max($active);

    return [
        'next_free' => max($highestReleased, $highestHeld ?? 0, $highestActive ?? 0) + 1,
        'highest_held' => $highestHeld,
        'highest_active' => $highestActive,
    ];
}

/**
 * The ADR numbers among some file names.
 *
 * @param  iterable<string>  $names  base names
 * @return list<int>
 */
function adr_numbers(iterable $names): array
{
    $numbers = [];

    foreach ($names as $name) {
        if (preg_match(ADR_FILE_PATTERN, $name, $m) === 1) {
            $numbers[] = (int) $m[1];
        }
    }

    return $numbers;
}

/**
 * The migration prefixes among some file names, as `YYYY_MM_DD_NNNNNN`.
 *
 * @param  iterable<string>  $names  base names
 * @return list<string>
 */
function migration_prefixes(iterable $names): array
{
    $prefixes = [];

    foreach ($names as $name) {
        if (preg_match(MIGRATION_FILE_PATTERN, $name, $m) === 1) {
            $prefixes[] = $m[1].'_'.$m[2];
        }
    }

    return $prefixes;
}

/**
 * The highest migration prefix, compared as a whole string. ⛔ The date part is NOT frozen and the counter is NOT
 * globally monotonic — it restarts per date — so the maximum is over the WHOLE prefix, never over the counter.
 *
 * @param  list<string>  $prefixes
 */
function highest_migration_prefix(array $prefixes): ?string
{
    if ($prefixes === []) {
        return null;
    }

    sort($prefixes);

    return (string) end($prefixes);
}

/** The prefix after a given one, on the same date. */
function next_migration_prefix(string $highest): string
{
    return sprintf('%s_%06d', substr($highest, 0, 10), (int) substr($highest, 11, 6) + 1);
}
