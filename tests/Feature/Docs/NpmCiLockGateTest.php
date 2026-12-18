<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| M290 (`R-3a3add3c`) — CI installs the root lock the way the box's deploy does, with `npm ci`.
|--------------------------------------------------------------------------
| Every job in `ci.yml` installs with `npm install`, which quietly repairs a lock out of step with
| `package.json`. `deploy.ps1` runs `npm ci`, which refuses one. So `M288`'s lock, which lacked two `@emnapi`
| entries that npm 11.16 requires, passed every required check and failed only at Deploy 50034568502
| (`EUSAGE`, "Missing: @emnapi/core@ from lock file"). The gate is a step in the frontend job:
| `npm ci --dry-run --offline`, which compares the lock with `package.json` and reads no registry.
|
| ⛔ THE STEP IS THE GATE, AND THIS FILE IS WHAT KEEPS IT ONE. Three changes would quietly blind it, and
| each is an arm below:
|   (1) the step stops running `npm ci`, or is let off (`continue-on-error`, `|| true`, a step `if:`);
|   (2) it moves after the job's first `npm install`, which rewrites the lock it would read, so it then
|       reads a repaired file and passes whatever was committed;
|   (3) the deploy changes what it installs with `npm ci`. The gate covers the ROOT lock only, because the
|       design system's is installed with `npm install` (`ds:install`), which accepts a lock out of step. If
|       either deploy command changes, this gate's scope must change with it.
|
| ⚠️ Proved red by `scripts/mutate.php`, one mutant per arm, and the step itself by a committed copy of
| `55c19556`'s lock on the pull request (`M290`'s claim records the run ids).
|
| ⚠️ Helpers are prefixed `npmCiLock*`: Pest loads every file in this directory into one process, so a
| same-named file-scope helper is a fatal redeclaration.
*/

use Tests\Support\WorkflowText;

/** The step's name, as `ci.yml` writes it. The job is found by the step it runs, so renaming the job cannot blind this. */
const NPM_CI_LOCK_STEP = 'Lock installs with npm ci';

/** The job that runs the gate, as text. */
function npmCiLockJob(): string
{
    $workflow = WorkflowText::read('.github/workflows/ci.yml');

    return WorkflowText::job($workflow, WorkflowText::jobRunning($workflow, NPM_CI_LOCK_STEP));
}

/** Does a step's runnable text install packages with `npm install` (the root's or a prefix's)? */
function npmCiLockInstalls(string $step): bool
{
    return preg_match('/\bnpm\b[^\n]*\binstall\b/', WorkflowText::executable($step)) === 1;
}

/** The runnable lines of `deploy.ps1`, comments dropped. */
function npmCiLockDeploy(): string
{
    $text = file_get_contents(base_path('deploy.ps1'));

    if ($text === false || $text === '') {
        throw new RuntimeException('cannot read deploy.ps1, so the arm built on it would scan nothing');
    }

    return implode("\n", array_filter(
        explode("\n", str_replace("\r\n", "\n", $text)),
        static fn (string $line): bool => trim($line) !== '' && ! str_starts_with(ltrim($line), '#')
    ));
}

it('runs npm ci over the root lock, dry and offline, and nothing lets it off', function (): void {
    $step = WorkflowText::executable(WorkflowText::step(npmCiLockJob(), NPM_CI_LOCK_STEP));

    expect(preg_match('/^\s*npm ci\b[^\n]*$/m', $step, $command))->toBe(1, "the step no longer runs `npm ci`:\n{$step}");

    // Dry, so it installs nothing the job's own install then has to replace; offline, so a registry outage
    // can neither redden it nor hide a fault. M290's claim measured both, with an empty cache.
    expect($command[0])->toContain('--dry-run')
        ->and($command[0])->toContain('--offline')
        // The ROOT lock: the one the deploy installs with `npm ci`.
        ->and($command[0])->not->toContain('--prefix')
        ->and($step)->not->toContain('working-directory:');

    // Nothing may turn a refused lock into a green step.
    expect($step)->not->toContain('continue-on-error')
        ->and($step)->not->toContain('|| true')
        ->and($step)->not->toContain('set +e')
        ->and(preg_match('/^\s*if:/m', $step))->toBe(0, "the step has its own condition, so it can be skipped:\n{$step}");
});

it('comes before the job installs anything, because npm install rewrites the lock it would read', function (): void {
    $steps = WorkflowText::steps(npmCiLockJob());

    $gate = null;
    $firstInstall = null;

    foreach ($steps as $index => $step) {
        if (str_starts_with($step, '      - name: '.NPM_CI_LOCK_STEP)) {
            $gate = $index;

            continue;
        }

        if ($firstInstall === null && npmCiLockInstalls($step)) {
            $firstInstall = $index;
        }
    }

    expect($gate)->toBeInt('no step named `'.NPM_CI_LOCK_STEP.'…` in its own job')
        ->and($firstInstall)->toBeInt('the gate\'s job installs nothing with `npm install`, so this arm reads nothing');

    expect($gate)->toBeLessThan($firstInstall, sprintf(
        'the gate is step %d and the first `npm install` is step %d: placed after it, the gate reads a repaired lock',
        $gate + 1,
        $firstInstall + 1
    ));
});

it('gates exactly the lock the deploy installs with npm ci', function (): void {
    $deploy = npmCiLockDeploy();

    // The deploy installs the root with `npm ci`, once, from the stage's root (no prefix).
    preg_match_all('/Invoke-Native\s+npm\s+@\(([^)]*)\)/', $deploy, $calls);
    $ci = array_values(array_filter($calls[1], static fn (string $args): bool => preg_match("/'ci'/", $args) === 1));

    expect($calls[1])->not->toBeEmpty('deploy.ps1 runs no `Invoke-Native npm` call, so this arm is blind')
        ->and($ci)->toBe(["'ci'"], 'deploy.ps1 no longer runs `npm ci` at the root, exactly once. The CI gate copies '
            .'that command, so change the frontend job\'s "'.NPM_CI_LOCK_STEP.'" step to match. Found: '.implode(' | ', $calls[1]));

    // The design system is installed with `npm install`, which accepts a lock out of step, so the gate leaves
    // its lock alone. If the deploy ever installs it with `npm ci`, the gate must cover that lock too.
    $package = json_decode((string) file_get_contents(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);
    $dsInstall = (string) ($package['scripts']['ds:install'] ?? '');

    expect($deploy)->toContain("Invoke-Native npm @('run', 'ds:install')")
        ->and($dsInstall)->toContain('--prefix packages/design-system install')
        ->and(preg_match('/\bci\b/', $dsInstall))->toBe(0, "`ds:install` now runs `npm ci` ({$dsInstall}): the CI gate must check "
            .'packages/design-system/package-lock.json too');
});
