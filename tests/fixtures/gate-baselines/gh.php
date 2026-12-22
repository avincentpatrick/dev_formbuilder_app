<?php

declare(strict_types=1);

/*
 * A stub `gh` for the controls in tests/Feature/Docs/GateBaselinesTest.php (M74).
 *
 * ⚠️ IT REPLACES THE RUNTIME, NEVER A GUARD. Every refusal in scripts/gate-baselines.php still runs
 * exactly as it does in anger; this only decides which run the CLI reports, so an arm can be driven
 * deterministically instead of depending on whatever GitHub happens to return today. The shape and
 * the argument are scripts/mutate.php's `docker_bin()` seam, copied rather than reinvented.
 *
 * The scenario is named by GATE_BASELINES_SCENARIO and read from the sibling <scenario>.json.
 */

$scenario = getenv('GATE_BASELINES_SCENARIO');

if ($scenario === false || $scenario === '') {
    fwrite(STDERR, "gh-stub: GATE_BASELINES_SCENARIO is not set.\n");
    exit(64);
}

$path = __DIR__.'/'.$scenario.'.json';

if (! is_file($path)) {
    fwrite(STDERR, "gh-stub: no such scenario: {$path}\n");
    exit(64);
}

$run = json_decode((string) file_get_contents($path), true);

if (! is_array($run)) {
    fwrite(STDERR, "gh-stub: scenario {$scenario} is not a JSON object.\n");
    exit(64);
}

$arguments = array_slice($_SERVER['argv'] ?? [], 1);
$verb = $arguments[0] ?? '';
$noun = $arguments[1] ?? '';

// `gh run view <id> --log` — the scraped text. Checked BEFORE the --json arm because both are
// `run view`, and the log arm is the one distinguished by a flag rather than by position.
//
// ⚠️ SCENARIO-SPECIFIC LOG, FALLING BACK TO THE SHARED ONE (M75). Until M75 this read `ci-log.txt`
// unconditionally, which meant every scenario scraped a log satisfying all twelve patterns — so the
// `$missing > 0` branch in scripts/gate-baselines.php could not be reached by any control, and the
// row about what that branch DOES had nothing asserting it. The fallback is what keeps the six older
// scenarios sharing one log, which is still right for them: they are about the recency guard, which
// runs a hundred lines before the scrape.
if ($verb === 'run' && $noun === 'view' && in_array('--log', $arguments, true)) {
    $scenarioLog = __DIR__.'/ci-log-'.$scenario.'.txt';
    fwrite(STDOUT, (string) file_get_contents(is_file($scenarioLog) ? $scenarioLog : __DIR__.'/ci-log.txt'));
    exit(0);
}

// M284: a scenario may hold a `list` of runs, newest first, which `run list` answers in order; `run view <id>`
// and a run's jobs are then that entry's. A scenario without one is a list of itself, as before.
$entries = isset($run['list']) && is_array($run['list']) ? $run['list'] : [$run];

/** The entry whose databaseId is the one asked for; the scenario itself when none is. */
$entryFor = static function (string $id) use ($entries, $run): array {
    foreach ($entries as $entry) {
        if ((string) ($entry['databaseId'] ?? '') === $id) {
            return $entry;
        }
    }

    return $run;
};

// The six keys scripts/gate-baselines.php reads off a run, and nothing else: a stub that answered
// more than the caller asks for would hide a caller that started asking for more.
$metaOf = static fn (array $entry): array => [
    'databaseId' => $entry['databaseId'],
    'headSha' => $entry['headSha'],
    'createdAt' => $entry['createdAt'],
    'conclusion' => $entry['conclusion'],
    'url' => $entry['url'],
    'event' => $entry['event'],
    'headBranch' => $entry['headBranch'],
];

if ($verb === 'run' && $noun === 'list') {
    // ⛔ A LIST, AND THE DEFECT UNDER TEST IS THAT [0] IS A CONVENTION RATHER THAN A CONTRACT. A scenario
    //    without a `list` returns exactly one element, so those cases are about what the guard does with the
    //    run it was handed — never about re-litigating gh's ordering, which is unobservable from here. A
    //    `list` scenario (M284) is about which entry the default path passes over, in the order given.
    fwrite(STDOUT, json_encode(array_map($metaOf, $entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    exit(0);
}

if ($verb === 'run' && $noun === 'view') {
    fwrite(STDOUT, json_encode($metaOf($entryFor((string) ($arguments[2] ?? ''))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    exit(0);
}

if ($verb === 'api') {
    // Already reduced by the caller's --jq to {name, conclusion, steps}; the stub emits that shape
    // directly rather than modelling jq. The run is read from the path, `…/runs/<id>/jobs`.
    $entry = preg_match('#/runs/(\d+)/jobs#', (string) $noun, $m) === 1 ? $entryFor($m[1]) : $run;
    fwrite(STDOUT, json_encode($entry['jobs'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    exit(0);
}

fwrite(STDERR, 'gh-stub: unhandled invocation: '.implode(' ', $arguments)."\n");
exit(64);
