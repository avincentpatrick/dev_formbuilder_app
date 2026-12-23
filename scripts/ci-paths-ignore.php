<?php

declare(strict_types=1);

/*
 * `ci.yml`'s push `paths-ignore` set, read from the workflow and never copied (M70, moved here by M284).
 *
 * WHY THIS IS ITS OWN FILE. `scripts/state.php` read this set to count the commits that can produce a CI run.
 * `M284` (`R-f0663272`) gave `scripts/ci-scope.php` the same need: a push to `main` may skip Meridian's jobs
 * when everything it changed since a green run is BHW Connect's own or in this set. Two readers of one block
 * would be two parsers that drift, so the parser lives here and both require it.
 *
 * ⛔ PURE. It does nothing on load, as `scripts/held-claims.php` and `scripts/next-section.php` do, because
 * `state.php` runs top to bottom when loaded and `ci-scope.php` prints its answer and exits.
 *
 * ⚠️ `scripts/pre-push-guard.php` still has a line scan of its own. It asserts that its protocol set is a
 * superset of this one, with a floor of three entries, and it is filed as a nit rather than moved here.
 */

/**
 * The `paths-ignore` patterns of a workflow file.
 *
 * ⛔ WHY THIS IS A PARSER AND NOT A CONSTANT. The set already exists in exactly one place that can
 * decide anything — `ci.yml`'s `push` filter — and it is *described* in `docs/gate-baselines.md`. A
 * literal list here would be a third statement of one fact, in the file whose whole job is to derive
 * rather than restate, and this repository has twice recorded what that costs. When the set changes,
 * the number below has to change with it or it silently starts lying in the other direction.
 *
 * ⚠️ IT HAS A FLOOR, AND THE FLOOR IS THE POINT. A YAML parse that harvests nothing would otherwise
 * make every commit "non-ignored" and read as a perfectly healthy, slightly pessimistic answer — the
 * succeeds-on-empty-input class this project has now measured five times. An empty harvest is
 * returned as `null` (cannot measure), never as `[]` (nothing is ignored).
 *
 * @return list<string>|null null when the file or the block cannot be found, or the block is empty
 */
function ci_paths_ignore(string $workflow): ?array
{
    // ⚠️ A missing workflow makes exactly one measurement impossible, and that is what this returns. It never
    // aborts its caller: `state.php` derives every other number without it, and `ci-scope.php` runs in full.
    if (! is_file($workflow)) {
        return null;
    }

    $body = (string) file_get_contents($workflow);

    if (trim($body) === '') {
        return null;
    }

    $patterns = [];
    $inBlock = false;

    // explode, never the regex newline class — `\R` without `/u` matches a byte INSIDE common UTF-8
    // characters, and this file is full of them (M42).
    foreach (explode("\n", $body) as $line) {
        $line = rtrim($line, "\r");

        if (preg_match('/^\s*paths-ignore:\s*$/', $line) === 1) {
            $inBlock = true;

            continue;
        }

        if (! $inBlock) {
            continue;
        }

        // A list item under the block. Anything else — a blank line, a comment, the next key — ends it.
        if (preg_match("/^\s*-\s*'([^']+)'\s*$/", $line, $m) === 1 || preg_match('/^\s*-\s*"([^"]+)"\s*$/', $line, $m) === 1) {
            $patterns[] = $m[1];

            continue;
        }

        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
            continue;
        }

        break;
    }

    return $patterns === [] ? null : $patterns;
}

/**
 * Whether a repository path is one of the patterns, as GitHub's push filter would read it.
 *
 * Two shapes are understood, the two the block holds: an exact file (`PROGRESS.md`) and a directory with
 * everything under it (`docs/claims/**`). ⛔ ANY OTHER SHAPE MATCHES NOTHING, which is the safe direction for
 * the one caller that skips work on a match: a pattern this cannot read never lets a path through. The
 * directory form keeps its slash, so `docs/claims/**` does not match `docs/claimsX/a.md`.
 *
 * @param  list<string>  $patterns
 */
function ci_path_is_ignored(string $path, array $patterns): bool
{
    foreach ($patterns as $pattern) {
        if (str_ends_with($pattern, '/**')) {
            $directory = substr($pattern, 0, -2);

            if (! str_contains($directory, '*') && str_starts_with($path, $directory)) {
                return true;
            }

            continue;
        }

        if (! str_contains($pattern, '*') && $path === $pattern) {
            return true;
        }
    }

    return false;
}
