<?php

declare(strict_types=1);

/*
 * Does this change touch only BHW Connect (M214, `bhw-ci-fast-path`, ADR-0024, D210; pushes since M284)?
 *
 * WHY THIS EXISTS.
 *
 * Meridian's six CI jobs took about 30 minutes on a pull request that changes nothing of Meridian's, and
 * BHW Connect's owner merges on green. This answers one question for CI's `scope` job. When the answer is
 * yes, Meridian's jobs skip themselves, the secret scan still runs, and BHW's own job does the rest.
 *
 * M284 (`R-f0663272`, `trunk-suite-holds-deploys`): the same merge then waited 30 to 60 minutes on `main`,
 * because a push ran Meridian's whole suite before `deploy.yml` fired, and the deploy ships BHW. So a push may
 * skip too, under the stricter rule below.
 *
 * THE RULE, FOR A PULL REQUEST.
 *
 *   bhw_only=true only when the diff from the merge base is not empty, with every changed path under
 *   `apps/bhw-connect/` and none under `apps/bhw-connect/ops/`.
 *
 * THE RULE, FOR A PUSH TO `main`.
 *
 *   bhw_only=true only when some commit a GREEN CI run on `main` judged (`--verified-file`, newest first) is an
 *   ancestor of the push, and every path changed between that commit and the push is BHW Connect's own (as
 *   above) or in `ci.yml`'s push `paths-ignore`. The answer names that commit.
 *
 *   ⛔ JUDGED AGAINST A GREEN COMMIT, NEVER AGAINST THE PUSH'S OWN DIFF. `deploy.ps1` ships `main`'s tip. A
 *   BHW-only push judged by its own diff would go green on top of an earlier Meridian commit whose run failed,
 *   or is still running, and deploy it. Judged this way, the Meridian tree the push carries is one a green run
 *   already judged, apart from files no push is judged on anyway. `deploy.ps1` step 2b states the same rule
 *   for its own skip: against the recorded deployed-sha, never the push's own diff.
 *
 *   ⚠️ IT IS TRANSITIVE, AND THAT IS WHY A SKIPPED RUN MAY BE IN THE LIST. A push run that skipped Meridian's
 *   jobs went green only because its Meridian tree was a green run's. The nightly `schedule` run is always in
 *   full, so it judges everything a fast run never did, within a day.
 *
 *   ⚠️ `paths-ignore` IS READ FROM `ci.yml`, by `scripts/ci-paths-ignore.php`, never copied. A push of only
 *   those files produces no run at all, so allowing them here judges nothing a push was ever judged on. They
 *   are documents the site never loads (`deploy.ps1`'s site-safe list holds every one of them).
 *
 *   ⛔ ON A PUSH, EVERY DOUBT ANSWERS bhw_only=false AND EXITS 0. An unreadable or empty list, a green commit
 *   the clone does not hold, a failing git call: each runs everything. Exiting 2 instead would fail the scope
 *   job, and a failed job makes the whole run red, so a trunk that had judged everything would skip its deploy.
 *   Only a missing `--head` exits 2 on a push, because that is the workflow's mistake, not a doubt.
 *
 * FOR EVERY EVENT.
 *
 *   ⛔ `ops/` IS NOT BHW-ONLY. It is a shared path in `.github/CODEOWNERS`, the deploy runs it, and
 *   `tests/Feature/Deploy/DeployWorkflowTest.php` reads `ops/write-settings.ps1`, so a change there can turn
 *   Meridian's Pest red. The row named only the secret scan as a carve-out.
 *
 *   ⛔ ONLY THE LITERAL ANSWER SKIPS, SO EVERY DOUBT RUNS EVERYTHING. A job skipped by its condition reports
 *   success on a required check, and so does a job whose `needs:` failed. So the jobs test for this exact
 *   `true` under `!cancelled()`: if this script cannot answer a pull request, it exits 2, its job fails, the
 *   output is empty, and all of them run. Measured on a throwaway repository (M214's claim): a failed
 *   detection job ran the required job rather than passing it.
 *
 *   Paths are `git diff --name-only --no-renames`, so a rename out of Meridian into `apps/` shows both of its
 *   paths and is not BHW-only. git quotes a path with unusual bytes, and a quoted path matches no prefix here,
 *   which is also the safe direction.
 *
 *   A `schedule` or `workflow_dispatch` run is always in full: it is the re-verification of the trunk.
 *
 * USAGE (CI):
 *   php scripts/ci-scope.php --event=pull_request --base=<sha> --head=<sha>
 *   php scripts/ci-scope.php --event=push --head=<sha> --verified-file=<one sha a line, newest first>
 *
 * Prints one `bhw_only=<true|false>` line, for `$GITHUB_OUTPUT`, and explains itself on stderr and, when
 * `GITHUB_STEP_SUMMARY` is set, in the run's summary.
 *
 * EXIT CODES: 0 answered · 2 cannot measure, which is never a skip.
 */

require_once __DIR__.'/ci-paths-ignore.php';

const BHW_PREFIX = 'apps/bhw-connect/';
const SHARED_PREFIX = 'apps/bhw-connect/ops/';
const CI_WORKFLOW_FILE = '.github/workflows/ci.yml';

$options = getopt('', ['event:', 'base:', 'head:', 'verified-file:']);
$event = is_string($options['event'] ?? null) ? $options['event'] : '';

if ($event === '') {
    cannot_measure('--event is required.');
}

if ($event === 'push') {
    judge_push(
        is_string($options['head'] ?? null) ? $options['head'] : '',
        is_string($options['verified-file'] ?? null) ? $options['verified-file'] : ''
    );
}

if ($event !== 'pull_request') {
    answer(false, "the event is {$event}, the trunk's re-verification: this always runs in full.");
}

$base = is_string($options['base'] ?? null) ? $options['base'] : '';
$head = is_string($options['head'] ?? null) ? $options['head'] : '';

if ($base === '' || $head === '') {
    cannot_measure('--base and --head are required on a pull request.');
}

$mergeBase = git_lines(['merge-base', $base, $head])[0] ?? '';

if ($mergeBase === '') {
    cannot_measure("git merge-base {$base} {$head} printed nothing.");
}

$changed = git_lines(['diff', '--name-only', '--no-renames', $mergeBase, $head]);

if ($changed === []) {
    answer(false, 'the diff is empty, and nothing is never a reason to skip.');
}

$outside = first_not_bhw_own($changed, []);

if ($outside !== null) {
    answer(false, $outside);
}

answer(true, sprintf("all %d changed path(s) are BHW Connect's own: Meridian's jobs skip themselves, and the secret scan runs.", count($changed)));

// ---------------------------------------------------------------------------------------------

/** A push to `main`: skip only on top of a commit a green run judged. Every doubt is `false`, exit 0. */
function judge_push(string $head, string $verifiedFile): never
{
    if ($head === '') {
        cannot_measure('--head is required on a push.');
    }

    if ($verifiedFile === '' || ! is_file($verifiedFile)) {
        answer(false, 'no list of green runs on main was given, so nothing is known to be judged: this push runs in full.');
    }

    $verified = [];

    foreach (explode("\n", (string) file_get_contents($verifiedFile)) as $line) {
        $sha = strtolower(trim($line));

        if (preg_match('/^[0-9a-f]{40}$/', $sha) === 1 && ! in_array($sha, $verified, true)) {
            $verified[] = $sha;
        }
    }

    if ($verified === []) {
        answer(false, 'the list of green runs on main is empty or unreadable: this push runs in full.');
    }

    $pushed = commit_in_clone($head);

    if ($pushed === null) {
        answer(false, "the pushed commit {$head} is not in this clone, so nothing can be compared: this push runs in full.");
    }

    $patterns = ci_paths_ignore(CI_WORKFLOW_FILE) ?? [];
    $firstReason = null;

    foreach ($verified as $green) {
        if ($green === $pushed) {
            continue; // A re-run of a green commit: nothing changed since, and nothing is never a reason to skip.
        }

        if (commit_in_clone($green) === null) {
            continue;
        }

        if (! is_ancestor($green, $pushed)) {
            continue;
        }

        $changed = try_git_lines(['diff', '--name-only', '--no-renames', $green, $pushed]);

        if ($changed === null) {
            answer(false, "git could not compare {$green} with {$pushed}: this push runs in full.");
        }

        if ($changed === []) {
            continue;
        }

        $outside = first_not_bhw_own($changed, $patterns);

        if ($outside === null) {
            answer(true, sprintf(
                "every path changed since %s, which a green run on main judged, is BHW Connect's own or in ci.yml's paths-ignore (%d path(s)): Meridian's jobs skip themselves, and the secret scan runs.",
                $green,
                count($changed)
            ));
        }

        $firstReason ??= "since {$green}, the newest green commit under this push, {$outside}";
    }

    answer(false, rtrim($firstReason ?? 'no commit a green run on main judged is under this push', '.').', so this push runs in full.');
}

/**
 * The first changed path that is not BHW Connect's own (nor, on a push, in `paths-ignore`), as a reason; null when none.
 *
 * @param  list<string>  $changed
 * @param  list<string>  $ignored
 */
function first_not_bhw_own(array $changed, array $ignored): ?string
{
    foreach ($changed as $path) {
        if (str_starts_with($path, SHARED_PREFIX)) {
            return "{$path} is shared, and a Meridian test reads that folder.";
        }

        if (str_starts_with($path, BHW_PREFIX)) {
            continue;
        }

        if ($ignored !== [] && ci_path_is_ignored($path, $ignored)) {
            continue;
        }

        return "{$path} is outside ".BHW_PREFIX.'.';
    }

    return null;
}

/**
 * The full sha of a commit this clone holds; null for anything else.
 *
 * ⚠️ NO `^{commit}` PEEL. The controls run this on Windows, where PHP's exec() goes through cmd.exe and a caret
 * is its escape character (`CLAUDE.md`'s host traps). So the object is resolved, then its type is asked.
 */
function commit_in_clone(string $revision): ?string
{
    $sha = try_git_lines(['rev-parse', '--verify', '--quiet', '--end-of-options', $revision])[0] ?? null;

    if ($sha === null || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
        return null;
    }

    return (try_git_lines(['cat-file', '-t', $sha])[0] ?? '') === 'commit' ? $sha : null;
}

function is_ancestor(string $ancestor, string $descendant): bool
{
    $output = [];
    $status = 0;
    exec('git merge-base --is-ancestor '.escapeshellarg($ancestor).' '.escapeshellarg($descendant).' 2>&1', $output, $status);

    // 0 is yes and 1 is no; anything else could not decide, which is never a yes.
    return $status === 0;
}

function answer(bool $bhwOnly, string $why): never
{
    fwrite(STDERR, "ci-scope: {$why}\n");

    $summary = getenv('GITHUB_STEP_SUMMARY');

    if (is_string($summary) && $summary !== '') {
        @file_put_contents($summary, '**Scope:** '.($bhwOnly ? 'BHW Connect only' : 'Meridian too').' — '.$why."\n", FILE_APPEND);
    }

    fwrite(STDOUT, 'bhw_only='.($bhwOnly ? 'true' : 'false')."\n");
    exit(0);
}

/** @return list<string> */
function git_lines(array $arguments): array
{
    $lines = try_git_lines($arguments, $failure);

    if ($lines === null) {
        cannot_measure('git '.implode(' ', $arguments)." failed:\n".$failure);
    }

    return $lines;
}

/** @return list<string>|null null when git exits non-zero */
function try_git_lines(array $arguments, ?string &$failure = null): ?array
{
    $output = [];
    $status = 0;
    exec('git '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1', $output, $status);

    if ($status !== 0) {
        $failure = implode("\n", $output);

        return null;
    }

    return array_values(array_filter(array_map('trim', $output), static fn (string $l): bool => $l !== ''));
}

function cannot_measure(string $why): never
{
    fwrite(STDERR, "ci-scope: CANNOT MEASURE — {$why}\n");
    exit(2);
}
