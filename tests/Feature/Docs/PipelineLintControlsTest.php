<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Positive controls for scripts/pipeline-lint.php (M81).
|--------------------------------------------------------------------------
| ⛔ A GREEN GATE PROVES NOTHING ABOUT A GATE YOU HAVE JUST WRITTEN. Only a deliberate defect that
| turns it red does. Every case below is such a defect, plus the refusals the gate must make instead
| of passing, and each asserts an EXIT CODE and a STRING — never an exit code alone, because 1 and 2
| mean opposite things here and an exit-code-only control calls both of them "not zero".
|
| ⛔ WHY THIS IS A PEST FILE AND NOT A `scripts/*-controls.php` SIBLING, WHICH IS THE OPPOSITE OF
| WHAT `scripts/tracker-lint-controls.php` DECIDED. That file could not be a test because R7's input
| is the COMMIT GRAPH and `scripts/mutate.php` drives Pest and nothing else. This gate's input is a
| JSON document plus a handful of named files, so `mutate.php` CAN drive it — and being drivable is
| the whole point, since the rules below are the ones a future edit is most likely to quietly break.
|
| ⚠️ AND THE FIXTURE LIVES IN THE SYSTEM TEMP DIRECTORY, WHICH IS NOT A CONVENIENCE. Pest runs in the
| app container, where `RecursiveDirectoryIterator` descends the Windows bind mount only partially —
| `controller-gate` saw 49 of 97 files there, `M77` pinned 87 of 114 migrations, `D17` measured 40
| whole test files lost. The gate under test walks a directory, so a fixture on the bind mount would
| truncate and the controls would measure the mount instead of the code. Container-local storage does
| not truncate. This is also why the gate itself is a HOST script and never `docker exec`ed.
|
| HOW IT WORKS. `scripts/pipeline-lint.php` opens with `chdir(dirname(__DIR__))`, so a copy of its
| SHIPPED BYTES at `<fixture>/scripts/` makes the fixture its repository root and no `--root=` surface
| has to be added to the gate. That is `tracker-lint-controls.php`'s mechanism exactly. The generator
| it shells is a STUB at `<fixture>/scripts/pipeline.php` which prints whatever JSON the case wants —
| `MutateHarnessTest`'s device for the container runtime, applied to a different seam.
|
| ⚠️ ONE FIXTURE, PERTURBED AND RESTORED, RATHER THAN ONE PER CASE. The base tree must satisfy every
| shipped floor honestly — 600 corpus files, 450 documented columns, 30 column tables — so rebuilding
| it per case would dominate the run. Each case writes one file, runs, and restores by BYTE
| COMPARISON, and `pipelineLintPerturb()` asserts the baseline was green before it wrote and is green
| again after it restored. A red proves nothing if you cannot show it was green.
|
| Helper names are prefixed `pipelineLint*` deliberately: Pest loads every file in a directory into
| one process, so a same-named file-scope helper is a fatal redeclaration.
*/

/** The three-way contract the gate publishes. Exit 2 is a REFUSAL, never a pass and never a failure. */
const PIPELINE_LINT_CLEAN = 0;

const PIPELINE_LINT_FAILED = 1;

const PIPELINE_LINT_CANNOT_MEASURE = 2;

/**
 * Build the fixture once and cache it.
 *
 * Every number here is chosen to clear a SHIPPED floor rather than to be round: the gate's own
 * constants are the specification, and a fixture that cleared them by luck would stop clearing them
 * the day a floor moved.
 */
function pipelineLintRoot(): string
{
    static $root = null;

    if ($root !== null) {
        return $root;
    }

    $root = sys_get_temp_dir().'/m81-pipeline-lint-'.getmypid();

    foreach (['scripts', 'docs', 'docs/adr', 'docs/claims', 'database/migrations', 'app/Generated'] as $dir) {
        if (! is_dir($root.'/'.$dir)) {
            mkdir($root.'/'.$dir, 0o777, true);
        }
    }

    // The gate under test, by its SHIPPED BYTES. A control that runs a copied-and-edited gate is
    // testing something nobody ships.
    copy(base_path('scripts/pipeline-lint.php'), $root.'/scripts/pipeline-lint.php');

    pipelineLintWrite('scripts/pipeline.php', pipelineLintStub());
    pipelineLintWrite('scripts/loop.php', pipelineLintLoop(['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'zeta']));
    pipelineLintWrite('PROGRESS.md', pipelineLintTracker());
    pipelineLintWrite('CLAUDE.md', pipelineLintFiller(120));
    pipelineLintWrite('docs/pipeline.md', "# The pipeline\n\nGenerated. Do not hand-edit.\n");
    pipelineLintWrite('docs/feature-backlog.md', "# Backlog\n\n- nothing filed.\n");
    pipelineLintWrite('docs/claims/decisions.md', pipelineLintDecisions());
    pipelineLintWrite('docs/adr/0001-example.md', "# ADR 1\n\nNothing rejected here.\n");

    // ⚠️ NAMED so they cannot collide with the REAL `docs/data-dictionary.md`, which the coverage
    // corpus below copies in. A synthetic file overwriting a real one would make the fixture measure
    // itself.
    pipelineLintWrite('docs/fixture-dictionary-a.md', pipelineLintDictionary(0, 25, 15));
    pipelineLintWrite('docs/fixture-dictionary-b.md', pipelineLintDictionary(25, 10, 15));

    pipelineLintCopyCoverageCorpus();

    // The schema declares every documented column, so term 1 never masks a later term.
    $schema = "<?php\n\n// Fixture schema.\n";

    for ($i = 0; $i < 40; $i++) {
        for ($j = 0; $j < 15; $j++) {
            $schema .= "\$table->string('".pipelineLintColumn($i, $j)."');\n";
        }
    }

    pipelineLintWrite('database/migrations/2026_01_01_000001_create_fixture.php', $schema);

    // A corpus above MIN_APP_FILES that USES every documented column except the ones a case makes
    // dormant. One file per column keeps each read small.
    for ($i = 0; $i < 40; $i++) {
        for ($j = 0; $j < 15; $j++) {
            $column = pipelineLintColumn($i, $j);
            pipelineLintWrite(
                'app/Generated/Use'.$i.'x'.$j.'.php',
                "<?php\n\n\$row->update(['".$column."' => \$value]);\n"
            );
        }
    }

    // Padding to clear the corpus floor without adding column noise.
    for ($k = 0; $k < 40; $k++) {
        pipelineLintWrite('app/Generated/Pad'.$k.'.php', "<?php\n\n// padding\n");
    }

    return $root;
}

/**
 * Copy the LIVE markdown corpus into the fixture, and remember what was copied.
 *
 * ⛔ THIS IS THE ONE PLACE THE FIXTURE MIRRORS THE REPOSITORY INSTEAD OF INVENTING IT, AND THE REASON
 * IS THE DIGEST. P2a, P2b, P2c and P2e pin a digest over site identities, and an identity carries the
 * file path — so a synthetic corpus can reproduce the shipped COUNTS and can never reproduce the
 * shipped DIGESTS. The choice was between weakening the gate to a count, which is blind to a swap and
 * is the exact hole `scripts/tracker-surgery.php` exists to fill, and pointing the controls at the
 * real prose. The real prose is also the better evidence: these four predicates are then measured
 * against the documents they will actually rule over, not against text written to satisfy them.
 *
 * ⚠️ THE COROLLARY IS WORTH STATING. If the trunk itself violates one of these four rules, the base
 * fixture is red and every case below reports "the baseline was not green before the perturbation"
 * rather than its own failure. That is the honest reading — a control cannot prove a red gate reddens
 * — and the gate's own CI step is where that failure is meant to be read.
 *
 * The list is taken from the GENERATOR, never re-derived: `corpus()` is one definition, and a second
 * walk here would be a second definition that agrees until it does not. It is asked through
 * `--corpus` rather than `--json` because this runs in a container with no git remote, and `--json`
 * needs the defect ranking and the trunk sha — the corpus needs neither.
 *
 * ⚠️ AND THE BIND MOUNT DOES TRUNCATE HERE — IT JUST DOES NOT TRUNCATE THIS HALF, WHICH WAS MEASURED
 * RATHER THAN HOPED. Run from the host the walk reaches 869 files; run inside the app container it
 * reaches 774. All 95 of the lost files are under `app/`, and the markdown half is 55 in both, path
 * for path. That is why these four rules can be driven from a container test at all while the gate
 * itself still cannot be — P2d walks `app/` and would go blind. The floor below is what turns a
 * change in that finding into a loud failure instead of four quietly wrong counts.
 *
 * @return list<string>
 */
function pipelineLintCoverageCorpus(): array
{
    static $paths = null;

    if ($paths !== null) {
        return $paths;
    }

    $output = [];
    $status = 0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/pipeline.php')).' --corpus 2>&1', $output, $status);

    expect($status)->toBe(0, "the generator could not be read for its corpus:\n".implode("\n", $output));

    $paths = array_values(array_filter(
        array_map(static fn (string $line): string => trim($line), $output),
        static fn (string $path): bool => str_ends_with($path, '.md') && $path !== 'PROGRESS.md'
    ));

    expect(count($paths))->toBeGreaterThanOrEqual(
        50,
        'the markdown corpus reached '.count($paths).' file(s). It is 55 on the host AND inside the '
        .'container; a smaller number here means the bind-mount truncation has reached the half these '
        .'rules read, and every count below would be wrong rather than merely different.'
    );

    return $paths;
}

function pipelineLintCopyCoverageCorpus(): void
{
    foreach (pipelineLintCoverageCorpus() as $path) {
        pipelineLintWrite($path, (string) file_get_contents(base_path($path)));
    }
}

/**
 * Every row id the live corpus cites in a `Queued` disposition (M190).
 *
 * ⛔ THE STUB LINE MUST HOLD THEM, OR EVERY CASE BELOW STARTS RED. Since M190 the gate joins each
 * backticked id in a P2b or P2c `*(Queued — …)*` against the generator's rows, and the copied corpus
 * names real ones (`R-…`, `ocr-linelist`) that the synthetic line does not carry.
 *
 * ⚠️ THIS IS A SECOND READING OF THE DISPOSITION SHAPE, AND THE BASELINE ASSERTION IS WHAT KEEPS IT
 * HONEST. If it misses an id the gate reads, the base fixture goes red and every case says "the
 * baseline was not green" — loud, never a silently weaker control. It reads the REAL documents, once:
 * a case that perturbs a copy to cite an unknown id must find that id absent from the line.
 *
 * @return list<string>
 */
function pipelineLintQueuedIds(): array
{
    static $ids = null;

    if ($ids !== null) {
        return $ids;
    }

    $found = [];

    foreach (pipelineLintCoverageCorpus() as $path) {
        preg_match_all('/\*\(Queued — ([^\n]*?)\)\*/u', (string) file_get_contents(base_path($path)), $dispositions);

        foreach ($dispositions[1] as $body) {
            preg_match_all('/`([^`]+)`/', $body, $cited);

            foreach ($cited[1] as $id) {
                $found[$id] = true;
            }
        }
    }

    return $ids = array_keys($found);
}

/** A documented column name, stable across the schema, the corpus and the dictionary. */
function pipelineLintColumn(int $table, int $index): string
{
    return 'fx'.$table.'_col'.$index;
}

function pipelineLintWrite(string $relative, string $contents): void
{
    $path = pipelineLintRoot().'/'.$relative;

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0o777, true);
    }

    file_put_contents($path, $contents);
}

/**
 * The generator stub.
 *
 * It answers `--json` from a document the case can replace and `--check` from a file holding the
 * exit code, so P1 is provable without a real pipeline, a real backlog or a real git repository.
 */
function pipelineLintStub(): string
{
    return <<<'PHP'
        <?php

        $root = dirname(__DIR__);

        if (in_array('--check', $argv, true)) {
            $code = is_file($root.'/fixture-check-code') ? (int) trim(file_get_contents($root.'/fixture-check-code')) : 0;

            if ($code !== 0) {
                fwrite(STDERR, "stub: drifted\n");
            }

            exit($code);
        }

        if (in_array('--json', $argv, true)) {
            echo file_get_contents($root.'/fixture-document.json');

            exit(0);
        }

        exit(0);
        PHP;
}

/** A document clearing every row floor, with three held rows matching the stub stop-list. */
function pipelineLintDocument(array $overrides = []): string
{
    $rows = [];

    // ⚠️ EVERY ROW IS TIERED (M93). P7a gives no row an allowance (since M94), and a base fixture
    // that tripped it would turn all forty-odd cases into "the baseline was not green".
    foreach (['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'zeta'] as $topic) {
        $rows[] = [
            'id' => $topic.'-work',
            'class' => 'plan',
            'state' => 'held',
            'blocker' => 'user: the '.$topic.' decision is theirs',
            'title' => 'The '.$topic.' feature',
            'phase' => '4',
            'size' => 'L',
            'tier' => 'before-launch',
        ];
    }

    for ($i = 0; $i < 10; $i++) {
        $rows[] = [
            'id' => 'plan-row-'.$i,
            'class' => 'plan',
            'state' => 'ready',
            'blocker' => '',
            'title' => 'Plan row '.$i,
            'phase' => '4',
            'size' => 'M',
            'tier' => 'during-testing',
        ];
    }

    for ($i = 0; $i < 95; $i++) {
        $rows[] = [
            'id' => 'R-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'class' => 'defect',
            'state' => 'ready',
            'blocker' => '',
            'headline' => 'Defect row '.$i,
            'phase' => 'n/a',
            'size' => '',
            'tier' => 'after-launch',
        ];
    }

    // One row per OPEN decision in pipelineLintDecisions(), which P7b checks in both directions.
    foreach (['D2' => 'early-testing', 'D3' => 'after-launch'] as $id => $tier) {
        $rows[] = [
            'id' => $id,
            'class' => 'decision',
            'state' => 'blocked',
            'blocker' => 'user: answer '.$id.' on the Decision Board',
            'title' => 'Fixture question '.$id,
            'phase' => 'n/a',
            'size' => '',
            'tier' => $tier,
        ];
    }

    // M190: one row per id the live corpus's Queued dispositions cite, which P2b and P2c join against.
    // APPENDED LAST, because cases above address rows by position (`$rows[111]` is D2).
    foreach (pipelineLintQueuedIds() as $id) {
        $rows[] = [
            'id' => $id,
            'class' => 'defect',
            'state' => 'ready',
            'blocker' => '',
            'headline' => 'A row a deferral site is queued on',
            'phase' => 'n/a',
            'size' => '',
            'tier' => 'after-launch',
        ];
    }

    $document = [
        'sha' => str_repeat('a', 40),
        'files_scanned' => 869,
        // The coverage rules read THIS list and never walk a tree, which is what lets one case add a
        // heading to one copied document without disturbing any other rule.
        'corpus' => array_merge(['PROGRESS.md'], pipelineLintCoverageCorpus()),
        'rows' => $rows,
        'off_the_line' => [[
            'id' => 'finished-row',
            'class' => 'plan',
            'state' => 'done',
            'blocker' => '',
            'title' => 'Something that landed',
            'phase' => '4',
            'size' => 'S',
        ]],
    ];

    return (string) json_encode(array_replace($document, $overrides), JSON_PRETTY_PRINT);
}

/**
 * A decisions file carrying the one split the gate reads — two open, one answered — whose open ids match
 * the decision rows in pipelineLintDocument(). No paragraph names a fixture table and its column together,
 * because this file also feeds P2d's disposition buffer and must not discharge a dormant column by accident.
 */
function pipelineLintDecisions(): string
{
    return "# Decisions\n\n## OPEN\n\n"
        ."### D2 — A question the fixture keeps open **Tier: early-testing.**\n\nStill open.\n\n"
        ."### D3 — Another open question **Tier: after-launch.**\n\nStill open.\n\n"
        ."## ANSWERED\n\n"
        ."### D1 — A question already answered **Yes.**\n\nAnswered.\n";
}

/** The stop-list, in the shape the gate parses out of the driver. */
function pipelineLintLoop(array $topics): string
{
    return "<?php\n\nconst HELD_TOPICS = [\n    '".implode("', '", $topics)."',\n];\n";
}

/** A tracker whose roadmap clears the row floor and whose in-flight row cites a live id. */
function pipelineLintTracker(string $phaseFourStatus = '🚧 **BUILDING** — carried by `plan-row-0`.'): string
{
    $out = "# Fixture tracker\n\n".pipelineLintFiller(120)."\n## Roadmap Phases (from the approved plan)\n\n";
    $out .= "| Phase | Contents | Status |\n|---|---|---|\n";

    for ($i = 0; $i < 6; $i++) {
        $out .= '| **Phase '.$i." — fixture** | things | ✅ **COMPLETE** (PRs) |\n";
    }

    $out .= '| **Phase 6 — fixture** | things | '.$phaseFourStatus." |\n\n";

    return $out;
}

function pipelineLintFiller(int $lines): string
{
    $out = '';

    for ($i = 0; $i < $lines; $i++) {
        $out .= 'Filler line '.$i." carrying no queue shape and no marker.\n";
    }

    return $out;
}

/** A dictionary document carrying `$tables` column tables of `$perTable` rows each. */
function pipelineLintDictionary(int $first, int $tables, int $perTable): string
{
    $out = "# Fixture dictionary\n\n";

    for ($t = $first; $t < $first + $tables; $t++) {
        $out .= "\n## `fixture_table_".$t."`\n\n";
        $out .= "| Column | Type | Nullable | Default | PII? | Description |\n";
        $out .= "|---|---|---|---|---|---|\n";

        for ($c = 0; $c < $perTable; $c++) {
            $out .= '| `'.pipelineLintColumn($t, $c)."` | `text` | Yes | — | No | A documented column. |\n";
        }
    }

    return $out;
}

/**
 * Run the gate inside the fixture.
 *
 * @return array{0: int, 1: string}
 */
function pipelineLintRun(): array
{
    $root = pipelineLintRoot();
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/scripts/pipeline-lint.php').' --verbose';

    $output = [];
    $status = 0;
    exec($command.' 2>&1', $output, $status);

    return [$status, implode("\n", $output)];
}

/** Put the base fixture into its known-good state. */
function pipelineLintReset(): void
{
    pipelineLintWrite('fixture-document.json', pipelineLintDocument());
    pipelineLintWrite('fixture-check-code', '0');
    pipelineLintWrite('scripts/loop.php', pipelineLintLoop(['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'zeta']));
    pipelineLintWrite('PROGRESS.md', pipelineLintTracker());
    pipelineLintWrite('docs/pipeline.md', "# The pipeline\n\nGenerated. Do not hand-edit.\n");
    pipelineLintWrite('docs/feature-backlog.md', "# Backlog\n\n- nothing filed.\n");
    pipelineLintWrite('docs/claims/decisions.md', pipelineLintDecisions());
}

/**
 * Perturb one file, run, and restore by byte comparison.
 *
 * ⛔ THE BASELINE ASSERTION IS NOT CEREMONY. A case that reddens a gate which was ALREADY red has
 * measured nothing, and this repository has shipped that reading twice.
 */
function pipelineLintPerturb(string $relative, string $contents, callable $assert): void
{
    pipelineLintReset();

    [$baseline, $baselineOutput] = pipelineLintRun();
    expect($baseline)->toBe(PIPELINE_LINT_CLEAN, "the baseline was not green before the perturbation:\n".$baselineOutput);

    $path = pipelineLintRoot().'/'.$relative;
    $original = is_file($path) ? (string) file_get_contents($path) : null;

    pipelineLintWrite($relative, $contents);

    try {
        $assert(...pipelineLintRun());
    } finally {
        $original === null ? @unlink($path) : file_put_contents($path, $original);
    }

    [$restored, $restoredOutput] = pipelineLintRun();
    expect($restored)->toBe(PIPELINE_LINT_CLEAN, "the fixture did not return to green after the restore:\n".$restoredOutput);
}

// ═══════════════════════════════════════════════════════════════════════════════════════════════

it('is GREEN on a well-formed fixture, which every case below is measured against', function (): void {
    pipelineLintReset();

    [$status, $output] = pipelineLintRun();

    expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    expect($output)->toContain('rule groups');
});

/*
 * ⛔ THE COUNT IS COMPARED AGAINST THE GROUPS THAT ACTUALLY REPORTED, NEVER AGAINST A LITERAL (M108).
 * This case used to assert `passed (15 rule groups` — and that number was WRONG BEFORE P7d WAS
 * ADDED: the shipped gate ran FOURTEEN groups while its own pass line claimed fifteen, so this
 * control was asserting the gate's own mistake back at it, and `docs/gate-baselines.md` published
 * the same wrong figure because it parses that line. A literal on both sides of a measurement is not
 * a control; it is two copies of one claim agreeing with each other.
 *
 * ⚠️ It is a WEAKER assertion about the number and a STRONGER one about the gate: it now fails if any
 * rule silently stops reporting, which the literal could never see.
 */
it('reports a rule-group count DERIVED from the groups that actually ran', function (): void {
    pipelineLintReset();

    [$status, $output] = pipelineLintRun();

    expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    expect(preg_match_all('/^pipeline-lint: \[ok\]\s+(\S+)/mu', $output, $matches))->toBeGreaterThan(0);

    $reported = count(array_unique($matches[1]));

    expect($output)->toContain("passed ({$reported} rule groups");
});

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// P7 (M93) — the tier rules.
// ═══════════════════════════════════════════════════════════════════════════════════════════════

/** A shipped script's TIERS constant, read by regex — every one of those scripts executes at include time. */
function pipelineLintTiersIn(string $relative): array
{
    preg_match('/const TIERS = \[(.*?)\];/s', (string) file_get_contents(base_path($relative)), $m);
    preg_match_all("/'([^']+)'/", $m[1] ?? '', $found);

    return $found[1];
}

it('P7 — every copy of the tier vocabulary is equal, in the same order, and none can trip the stop-list', function (): void {
    $gate = pipelineLintTiersIn('scripts/pipeline-lint.php');

    expect($gate)->toHaveCount(5);
    expect(pipelineLintTiersIn('scripts/pipeline.php'))->toBe($gate);
    expect(pipelineLintTiersIn('scripts/state.php'))->toBe($gate);

    foreach ($gate as $tier) {
        expect(str_contains($tier, 'upload'))->toBeFalse('the tier "'.$tier.'" contains a scripts/loop.php HELD_TOPICS substring.');
    }
});

it('P7a — reddens when a plan row carries no tier', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    unset($rows[6]['tier']);

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the plan row `plan-row-0` carries no tier');
    });
});

// ⛔ M94 DELETED THE RESIDUE AND ITS TWO CONTROLS TOGETHER. `M93` let untiered defect rows through up to a
// pinned count while the ledger was tiered row by row; with every row tiered, a defect row gets no allowance,
// and these two cases are what prove the class branch that granted one is really gone.
it('P7a — reddens when a defect row carries no tier', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    expect($rows[16]['id'])->toBe('R-0000');
    unset($rows[16]['tier']);

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the defect row `R-0000` carries no tier');
    });
});

it('P7a — reddens when a decision row carries no tier', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    expect($rows[111]['id'])->toBe('D2');
    unset($rows[111]['tier']);

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the decision row `D2` carries no tier');
    });
});

it('P7b — reddens when an open decision has no row in the line', function (): void {
    $decisions = str_replace(
        '## ANSWERED',
        "### D4 — A question nobody queued **Tier: after-launch.**\n\nOpen.\n\n## ANSWERED",
        pipelineLintDecisions()
    );

    pipelineLintPerturb('docs/claims/decisions.md', $decisions, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('D4 is open in docs/claims/decisions.md and has no row in the line');
    });
});

it('P7b — reddens when a decision row has no open decision behind it', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[] = [
        'id' => 'D9',
        'class' => 'decision',
        'state' => 'blocked',
        'blocker' => 'user: answer D9 on the Decision Board',
        'title' => 'A question that was never filed',
        'phase' => 'n/a',
        'size' => '',
        'tier' => 'after-launch',
    ];

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('decision row `D9` with no open decision behind it');
    });
});

it('P7b — REFUSES rather than passing when the decisions file cannot be split', function (): void {
    pipelineLintPerturb('docs/claims/decisions.md', "# Decisions\n\n- nothing decided.\n", function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('has no ANSWERED heading');
    });
});

it('P7c — reddens on a tier outside the vocabulary', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['tier'] = 'before-tesing';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('declares the tier "before-tesing"');
    });
});

/*
 * P7d (M108) — a row may not await a decision LESS URGENT than itself.
 *
 * The fixture already ships exactly what these need: `pipelineLintDecisions()` opens `D2` at
 * `early-testing` and `D3` at `after-launch`, and `pipelineLintDocument()` gives row 20 the tier
 * `after-launch`. So the red cases and both green cases are settings of two fields.
 *
 * ⛔ THE TWO GREEN CASES ARE NOT PADDING. A rule written with `!==` instead of a direction would pass
 * the red cases and fail them, and that is the single most likely way to get this rule wrong. It is
 * also a LIVE shape rather than a hypothetical: retiering `D15` to `early-testing` leaves
 * `R-8990648c` (`after-launch`) awaiting it on the real tree, and a symmetric rule would redden the
 * trunk on the first run.
 */
it('P7d — reddens when an early-testing row awaits an after-launch decision', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['tier'] = 'early-testing';
    $rows[20]['awaits'] = 'D3';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is tiered early-testing and awaits D3, which is tiered after-launch');
    });
});

it('P7d — reddens for a during-testing row too, so the rule is not pinned to one tier', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['tier'] = 'during-testing';
    $rows[20]['awaits'] = 'D3';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is tiered during-testing and awaits D3, which is tiered after-launch');
    });
});

it('P7d — does NOT fire when the row and its decision share a tier', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['awaits'] = 'D3';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        expect($output)->toContain('none awaits one less urgent than itself');
    });
});

it('P7d — does NOT fire on the INVERSE, which is correct ordering rather than a defect', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['awaits'] = 'D2';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        expect($output)->toContain('1 row(s) await an open decision whose tier could be read');
    });
});

/*
 * ⚠️ THIS ONE CANNOT USE `pipelineLintPerturb()`, AND THE REASON IS WORTH THE LINES. That helper
 * resets the fixture and then writes ONE file, and this case needs two to disagree: a row that
 * awaits `D3`, and a `D3` whose heading has lost its tier. So the baseline-green and
 * restored-green assertions the helper makes are made here by hand rather than skipped — a case
 * that reddens a gate which was already red has measured nothing.
 */
it('P7d — REFUSES rather than passing when the awaited decision carries no tier', function (): void {
    pipelineLintReset();

    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['awaits'] = 'D3';
    pipelineLintWrite('fixture-document.json', pipelineLintDocument(['rows' => $rows]));

    [$baseline, $baselineOutput] = pipelineLintRun();
    expect($baseline)->toBe(PIPELINE_LINT_CLEAN, "the baseline was not green before the perturbation:\n".$baselineOutput);

    try {
        // `D3` keeps its heading and its id, so P7b still sees it open — only the tier token goes.
        pipelineLintWrite('docs/claims/decisions.md', str_replace(
            '### D3 — Another open question **Tier: after-launch.**',
            '### D3 — Another open question',
            pipelineLintDecisions()
        ));

        [$status, $output] = pipelineLintRun();

        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('carries no `**Tier: x.**` token');
    } finally {
        pipelineLintReset();
    }

    [$restored, $restoredOutput] = pipelineLintRun();
    expect($restored)->toBe(PIPELINE_LINT_CLEAN, "the fixture did not return to green after the restore:\n".$restoredOutput);
});

it('P7e — reddens when a row awaits a decision that is ANSWERED', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['awaits'] = 'D1';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('awaits D1, which is ANSWERED');
    });
});

it('P7e — reddens when a row awaits a decision that does not exist', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['awaits'] = 'D99';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('awaits "D99", which is no decision');
    });
});

it('P7e — does NOT fire when a row awaits a decision that is still open', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['awaits'] = 'D2';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        expect($output)->toContain('1 row(s) await a decision, and every one is open');
    });
});

/*
 * P7f (M296, `R-7d0853f5`) — an open decision that names a row in its heading names one on the line, and is
 * not less urgent than it: P7d's inverse, which has no `Awaits` token to read.
 *
 * ⚠️ TWO FILES MUST DISAGREE, SO THESE CANNOT USE `pipelineLintPerturb()`: the row's id lives in the document
 * and the naming heading in the decisions file. The base fixture's ids are four digits (`R-0004`), which a
 * real heading never names, so row 20 takes an eight-hex id first — and the baseline is asserted green with
 * that id in place, before the heading names it, as the helper below does by hand.
 */
function pipelineLintNamedRow(array $rows, string $openHeadings, callable $assert, ?array $perturbedRows = null): void
{
    pipelineLintReset();
    pipelineLintWrite('fixture-document.json', pipelineLintDocument(['rows' => $rows]));

    [$baseline, $baselineOutput] = pipelineLintRun();
    expect($baseline)->toBe(PIPELINE_LINT_CLEAN, "the baseline was not green before the perturbation:\n".$baselineOutput);

    try {
        if ($perturbedRows !== null) {
            pipelineLintWrite('fixture-document.json', pipelineLintDocument(['rows' => $perturbedRows]));
        }

        pipelineLintWrite('docs/claims/decisions.md', "# Decisions\n\n## OPEN\n\n".$openHeadings
            ."## ANSWERED\n\n### D1 — A question already answered **Yes.**\n\nAnswered.\n");
        $assert(...pipelineLintRun());
    } finally {
        pipelineLintReset();
    }

    [$restored, $restoredOutput] = pipelineLintRun();
    expect($restored)->toBe(PIPELINE_LINT_CLEAN, "the fixture did not return to green after the restore:\n".$restoredOutput);
}

/** The fixture's rows with row 20 given a real-shaped id and the tier asked for. */
function pipelineLintNamedRows(string $tier, ?string $awaits = null): array
{
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[20]['id'] = 'R-0000abcd';
    $rows[20]['tier'] = $tier;

    if ($awaits !== null) {
        $rows[20]['awaits'] = $awaits;
    }

    return $rows;
}

it('P7f — reddens when an early-testing row is named by an after-launch open question', function (): void {
    pipelineLintNamedRow(
        pipelineLintNamedRows('early-testing'),
        "### D2 — A question the fixture keeps open **Tier: early-testing.**\n\nStill open.\n\n"
        ."### D3 — `R-0000abcd`, Which tier? **Tier: after-launch.**\n\nStill open.\n\n",
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
            expect($output)->toContain('`R-0000abcd` is tiered early-testing, and D3, an open question about it, is tiered after-launch');
        }
    );
});

it('P7f — reddens when an open question names a row id no row on the line carries', function (): void {
    pipelineLintNamedRow(
        pipelineLintNamedRows('after-launch'),
        "### D2 — `R-ffffffff` reads wrong **Tier: early-testing.**\n\nStill open.\n\n"
        ."### D3 — Another open question **Tier: after-launch.**\n\nStill open.\n\n",
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
            expect($output)->toContain('D2 is open and its heading names `R-ffffffff`, which is no row on the line');
        }
    );
});

it('P7f — does NOT fire when the row and the question naming it share a tier', function (): void {
    pipelineLintNamedRow(
        pipelineLintNamedRows('after-launch'),
        "### D2 — A question the fixture keeps open **Tier: early-testing.**\n\nStill open.\n\n"
        ."### D3 — `R-0000abcd`, Which tier? **Tier: after-launch.**\n\nStill open.\n\n",
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
            expect($output)->toContain('1 row(s) named by an open decision, each on the line and none more urgent than its question');
        }
    );
});

it('P7f — does NOT fire on the INVERSE, a question more urgent than the row it names', function (): void {
    pipelineLintNamedRow(
        pipelineLintNamedRows('after-launch'),
        "### D2 — `R-0000abcd`, Which tier? **Tier: early-testing.**\n\nStill open.\n\n"
        ."### D3 — Another open question **Tier: after-launch.**\n\nStill open.\n\n",
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
            expect($output)->toContain('1 row(s) named by an open decision');
        }
    );
});

it('P7f — leaves a row that AWAITS the question to P7d, so one defect is reported once', function (): void {
    // The await goes in with the heading: before it, an early-testing row awaiting the after-launch `D3` is
    // already P7d's red, and the baseline would measure nothing.
    pipelineLintNamedRow(
        pipelineLintNamedRows('early-testing'),
        "### D2 — A question the fixture keeps open **Tier: early-testing.**\n\nStill open.\n\n"
        ."### D3 — `R-0000abcd`, Which tier? **Tier: after-launch.**\n\nStill open.\n\n",
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
            expect($output)->toContain('[FAIL] P7d awaits tier')
                ->and($output)->not->toContain('[FAIL] P7f named rows');
        },
        perturbedRows: pipelineLintNamedRows('early-testing', awaits: 'D3'),
    );
});

it('P7f — does NOT read an ANSWERED heading, whose row may rightly be struck', function (): void {
    pipelineLintReset();

    pipelineLintPerturb('docs/claims/decisions.md', str_replace(
        '### D1 — A question already answered',
        '### D1 — `R-ffffffff`, Which tier?',
        pipelineLintDecisions()
    ), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        expect($output)->toContain('0 row(s) named by an open decision');
    });
});

it('P1 — reddens when the generator reports the committed line has drifted', function (): void {
    pipelineLintPerturb('fixture-check-code', '1', function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('has DRIFTED from the tree');
    });
});

it('P1 — REFUSES rather than passing when the generator cannot answer at all', function (): void {
    pipelineLintPerturb('fixture-check-code', '2', function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('drift is UNKNOWN rather than absent');
    });
});

it('P3 — reddens when a phase claims work in flight and cites no row at all', function (): void {
    pipelineLintPerturb('PROGRESS.md', pipelineLintTracker('🚧 **BUILDING** — lots left to do.'), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('cites no pipeline id');
    });
});

it('P3 — reddens when every row a phase cites has already left the line', function (): void {
    // The second direction, and the one a containment check cannot see: the citation RESOLVES, and
    // it resolves to work that is finished.
    pipelineLintPerturb('PROGRESS.md', pipelineLintTracker('🚧 **BUILDING** — carried by `finished-row`.'), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is off the line');
    });
});

it('P3 — reddens when a status speaks no word of the closed vocabulary', function (): void {
    pipelineLintPerturb('PROGRESS.md', pipelineLintTracker('🚧 **Coming along nicely.**'), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('closed vocabulary');
    });
});

it('P3 — does NOT read a status cell QUOTING the in-flight token as claiming it', function (): void {
    // ⛔ THE OVER-COLLECTING DIRECTION, AND IT IS NOT HYPOTHETICAL: this gate shipped it on its first
    // run against the real tree. A cell recording that it USED to claim work in flight is a repair,
    // and a rule that demands a citation from it punishes the fix.
    pipelineLintPerturb(
        'PROGRESS.md',
        pipelineLintTracker('✅ **COMPLETE** — this cell read `BUILDING` until it was corrected.'),
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        }
    );
});

it('P3 — REFUSES rather than passing when the roadmap table cannot be found', function (): void {
    pipelineLintPerturb('PROGRESS.md', "# Fixture tracker\n\n".pipelineLintFiller(220), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('under the floor');
    });
});

it('P3c — reddens on a line carrying the struck-through shape of a retired queue', function (): void {
    $tracker = pipelineLintTracker()."\nQueue: ~~one~~ ~~two~~ ~~three~~ four\n";

    pipelineLintPerturb('PROGRESS.md', $tracker, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('shape of a retired queue');
    });
});

it('P3c — does NOT fire on a GENERATED line, which cannot go stale', function (): void {
    $tracker = pipelineLintTracker()."\n**LANE A NEXT PROMPT →** ~~one~~ ~~two~~ ~~three~~ four\n";

    pipelineLintPerturb('PROGRESS.md', $tracker, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P4 — reddens when a held row names no blocker', function (): void {
    $rows = json_decode(pipelineLintDocument(), true)['rows'];
    $rows[0]['blocker'] = '';

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('names no blocker');
    });
});

it('P4 — reddens when a held row is dropped from the line but the stop-list still refuses it', function (): void {
    $rows = array_values(array_filter(
        json_decode(pipelineLintDocument(), true)['rows'],
        static fn (array $r): bool => $r['id'] !== 'beta-work'
    ));

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => $rows]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('NO held row in the line covers it');
    });
});

it('P4 — reddens IN THE OTHER DIRECTION when the stop-list drops a topic the line still holds', function (): void {
    // ⛔ TWO CASES BECAUSE THEY ARE DIFFERENT FAILURES. Above, work becomes invisible. Here, an
    // unattended run stops refusing held work and may START it. A one-directional rule sees one.
    pipelineLintPerturb('scripts/loop.php', pipelineLintLoop(['alpha', 'gamma', 'delta', 'epsilon', 'zeta']), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is matched by no keyword');
    });
});

it('P4 — REFUSES rather than passing when the stop-list cannot be parsed at all', function (): void {
    pipelineLintPerturb('scripts/loop.php', "<?php\n\n// the list moved somewhere else\n", function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('half a two-way check passes for free');
    });
});

it('P2d — reddens on a documented column that exists, is used by nothing and is scheduled nowhere', function (): void {
    pipelineLintPerturb('app/Generated/Use0x0.php', "<?php\n\n// the writer was deleted\n", function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is scheduled nowhere');
        expect($output)->toContain(pipelineLintColumn(0, 0));
    });
});

it('P2d — does NOT count a cast entry as a use, which is how a dormant column hides', function (): void {
    // The column appears, in an Eloquent shape, and is still dormant.
    $body = "<?php\n\nprotected function casts(): array\n{\n    return [\n        '".pipelineLintColumn(0, 0)."' => 'datetime',\n    ];\n}\n";

    pipelineLintPerturb('app/Generated/Use0x0.php', $body, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain(pipelineLintColumn(0, 0));
    });
});

it('P2d — DOES count an array-literal write as a use, which a shape-only rule cannot tell from a cast', function (): void {
    // ⛔ THE OVER-COLLECTING DIRECTION. The first draft of this arm accepted any right-hand side and
    // reported ten live columns as dormant, two of them written one frame from where it looked.
    $body = "<?php\n\n\$row->update(['".pipelineLintColumn(0, 0)."' => Carbon::now()]);\n";

    pipelineLintPerturb('app/Generated/Use0x0.php', $body, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

/**
 * Make fx0_col0 dormant, write $ledger as the whole ledger, and return the gate's status.
 *
 * The three cases below differ ONLY in that ledger text, which is what makes them a control set
 * for the disposition predicate rather than three restatements of P2d.
 *
 * @return array{0: int, 1: string}
 */
function pipelineLintDischargedBy(string $ledger): array
{
    pipelineLintReset();
    pipelineLintWrite('app/Generated/Use0x0.php', "<?php\n\n// the writer was deleted\n");

    [$before, $beforeOutput] = pipelineLintRun();
    expect($before)->toBe(PIPELINE_LINT_FAILED, $beforeOutput);

    pipelineLintWrite('docs/feature-backlog.md', $ledger);

    $result = pipelineLintRun();

    pipelineLintWrite('app/Generated/Use0x0.php', "<?php\n\n\$row->update(['".pipelineLintColumn(0, 0)."' => \$value]);\n");
    pipelineLintReset();

    return $result;
}

it('P2d — a dormant column is DISCHARGED by a ledger paragraph naming its column AND its table', function (): void {
    [$after, $output] = pipelineLintDischargedBy(
        "# Backlog\n\n- `fixture_table_0`.`".pipelineLintColumn(0, 0)."` has no writer; filed.\n"
    );

    expect($after)->toBe(PIPELINE_LINT_CLEAN, $output);
});

it('P2d — a disposition naming the WRONG table does not discharge it', function (): void {
    // ⛔ THE DEFECT M89 REPAIRED, STAGED EXACTLY. The skip used to be a bare str_contains over the
    // whole corpus, so a paragraph about ANOTHER table that happened to mention this column name
    // silently discharged it. Not hypothetical: a phantom `tenants.trial_ends_at` discharged the
    // real `subscriptions.trial_ends_at`, and the row it fed reported four columns where there were
    // five. This case PASSES against the predicate as it stood before M89, which is the point.
    [$after, $output] = pipelineLintDischargedBy(
        "# Backlog\n\n- `fixture_table_1`.`".pipelineLintColumn(0, 0)."` has no writer; filed.\n"
    );

    expect($after)->toBe(PIPELINE_LINT_FAILED, $output);
    expect($output)->toContain('is scheduled nowhere');
});

it('P2d — the table must be in the SAME paragraph, not merely somewhere in the document', function (): void {
    // ⚠ Without this the repair degrades to "both tokens appear in the file", which any
    // sufficiently long document satisfies by accident — a WEAKER rule than the one it replaced,
    // wearing the same name.
    [$after, $output] = pipelineLintDischargedBy(
        "# Backlog\n\n- `fixture_table_0` is a table this ledger discusses at length.\n\n"
        .'- `'.pipelineLintColumn(0, 0)."` has no writer; filed.\n"
    );

    expect($after)->toBe(PIPELINE_LINT_FAILED, $output);
});

it('P5 — REFUSES rather than passing when the generator scan has gone blind', function (): void {
    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['files_scanned' => 40]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('returns a SHORT LIST rather than an error');
    });
});

it('P5 — REFUSES rather than passing when the line itself has collapsed', function (): void {
    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['rows' => []]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('under the floor');
    });
});

it('P6 — reddens when the generated line carries a marker that would arm the next run', function (): void {
    $body = "# The pipeline\n\n<!-- pipeline: id=harvested title=\"x\" phase=4 state=ready size=S -->\n";

    pipelineLintPerturb('docs/pipeline.md', $body, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('would be harvested on the next run');
    });
});

it('P6 — does NOT fire on an INDENTED marker, which the generator emits by design', function (): void {
    $body = "# The pipeline\n\nAn example of the grammar:\n\n    <!-- pipeline: id=example title=\"x\" phase=4 state=ready size=S -->\n";

    pipelineLintPerturb('docs/pipeline.md', $body, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// P8 (M218, `R-a06e5589`) — the generated line is cited by row, never by line. The two red cases plant
// the citation in the two kinds of file the rule reads: one the gate names itself (the backlog, which
// the generator never reads and where the first such citation lived) and one from the generator's corpus.
// ═══════════════════════════════════════════════════════════════════════════════════════════════

it('P8 — reddens on a line citation of the queue in the backlog, which the generator does not read', function (): void {
    $backlog = "# Backlog\n\n- nothing filed.\n- **`minor` · A row.** It sits at `docs/pipeline.md:50` today.\n";

    pipelineLintPerturb('docs/feature-backlog.md', $backlog, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('P8 queue cited by row');
        expect($output)->toContain('docs/feature-backlog.md line 4 cites docs/pipeline.md by line number (docs/pipeline.md:50)');
    });
});

it('P8 — reddens on the short form in a corpus document, so dropping the folder does not hide it', function (): void {
    $tracker = pipelineLintTracker()."\nThe next row is at `pipeline.md:48`.\n";

    pipelineLintPerturb('PROGRESS.md', $tracker, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('PROGRESS.md line');
        expect($output)->toContain('(pipeline.md:48)');
    });
});

it('P8 — does NOT fire on a row id, a bare mention of the file, or another file ending in the same name', function (): void {
    $decisions = pipelineLintDecisions()
        ."\n`R-fcfc1f52`'s row in `docs/pipeline.md` cites a line. Regenerate docs/pipeline.md after."
        ."\nSee `docs/ocr-pipeline.md:12` and `apps/bhw-connect/docs/pipeline.md:5`, which are other files.\n";

    pipelineLintPerturb('docs/claims/decisions.md', $decisions, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        expect($output)->toContain('P8 queue cited by row');
    });
});

it('P8 — REFUSES rather than passing when a corpus file the markdown rules skip is unreadable', function (): void {
    // The coverage rules read only the corpus's markdown and refuse on a missing document themselves, so a
    // missing CODE file reaches P8 alone, which is the case this proves.
    $corpus = array_merge(['PROGRESS.md'], pipelineLintCoverageCorpus(), ['app/NotThere.php']);

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['corpus' => $corpus]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('P8 cannot read app/NotThere.php');
    });
});

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// The coverage rules (M82). Every case below perturbs a COPY of a real document, so the predicate
// under test is measured against the prose it will actually rule over.
//
// ⚠️ SEVERAL CASES REDDEN TWO RULES AT ONCE AND THAT IS NOT SLOPPINESS. The four corpora overlap in
// `docs/PRD.md` by construction — a feature heading is P2a's site and the anchor P2e attributes its
// bullets to — so removing one moves both. Each case asserts the rule it is about; the second
// failure is a true consequence of the same edit, and avoiding it would mean writing a perturbation
// nobody would ever make.
// ═══════════════════════════════════════════════════════════════════════════════════════════════

/** Read a copied corpus document out of the fixture, for a case that edits real prose. */
function pipelineLintDoc(string $relative): string
{
    return (string) file_get_contents(pipelineLintRoot().'/'.$relative);
}

it('P2a — reddens when a newly documented feature appears with nothing scheduling it', function (): void {
    $prd = pipelineLintDoc('docs/PRD.md')."\n### Feature #15 — A newly documented feature\n";

    pipelineLintPerturb('docs/PRD.md', $prd, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('holds 15 documented feature heading(s)');
        expect($output)->toContain('pinned expectation is 14');
    });
});

it('P2a — reddens IN THE OTHER DIRECTION when a documented feature quietly disappears', function (): void {
    // ⛔ THE HALF A ONE-WAY RULE CANNOT SEE. Above, work is added and nobody schedules it. Here a
    // stated product commitment is deleted, and no other gate in this repository would notice —
    // a deleted heading is simply a smaller file, which is how M79 destroyed a backlog row and
    // merged green.
    $prd = str_replace('### Feature #14 — ', '### Two-Factor Authentication — ', pipelineLintDoc('docs/PRD.md'));

    pipelineLintPerturb('docs/PRD.md', $prd, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('holds 13 documented feature heading(s)');
    });
});

it('P2a — reddens on a SWAP, which no count can see and which is why a digest is pinned', function (): void {
    // One feature renumbered: the corpus still holds fourteen, and it is not the same fourteen.
    $prd = str_replace('### Feature #14 — ', '### Feature #99 — ', pipelineLintDoc('docs/PRD.md'));

    pipelineLintPerturb('docs/PRD.md', $prd, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('SET of documented feature heading(s) has changed while its SIZE has not');
    });
});

it('P2a — does NOT fire when a feature is RETITLED, which is prose and not an obligation', function (): void {
    // ⛔ THE OVER-COLLECTING DIRECTION. A rule keyed on heading text turns every copy-edit into a
    // merge failure, and a gate that cries on ordinary editing is a gate somebody deletes.
    $prd = str_replace(
        '### Feature #12 — Audit trail (user-facing)',
        '### Feature #12 — Audit trail, as the user sees it',
        pipelineLintDoc('docs/PRD.md')
    );

    pipelineLintPerturb('docs/PRD.md', $prd, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2b — reddens when a document grows a new Out of Scope section', function (): void {
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')."\n## 12. Out of Scope / Deferred\n\n- A newly deferred thing.\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('holds 24 section(s) declaring a disposition');
        // M190: and the new section's one item says nothing of what became of it.
        expect($output)->toContain('ends in no disposition');
    });
});

it('P2b — does NOT fire on a heading that NARRATES a deferral rather than declaring one', function (): void {
    // ⛔ THE MEASURED FALSE POSITIVE, REPRODUCED AS A CONTROL. A substring test over headings collects
    // "(resolving the deferred question)" — a section CLOSING a deferral, read as one opening it.
    // That is the mention-versus-declaration trap, which this repository has now shipped five times,
    // twice inside the gate built to catch it.
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')
        ."\n## 12. Import Target: an Existing Draft (resolving the deferred question)\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2b — does NOT fire when a section is RENUMBERED, which shifts every heading below it', function (): void {
    $strategy = str_replace(
        '## 7. Out of Scope / Deferred',
        '## 8. Out of Scope / Deferred',
        pipelineLintDoc('docs/testing-strategy.md')
    );

    pipelineLintPerturb('docs/testing-strategy.md', $strategy, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2c — reddens when a document gains a sentence saying something is not built', function (): void {
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')."\nThe export runner is still unbuilt.\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        // 7 since M190, which corrected the one stale sentence of the eight; the added one makes 8.
        expect($output)->toContain('holds 8 deferral sentence(s)');
        expect($output)->toContain('ends in no disposition');
    });
});

it('P2c — does NOT fire on the phrase inside a QUOTATION, which is a record of a repair', function (): void {
    // ⛔ THIS WAS LIVE ON THE TRUNK, in the multi-tenancy RBAC design: a line stating that it USED to
    // say the feature was not built, and no longer does. Without the quotation arm the gate counts
    // the repair as an obligation — the same failure P3 shipped on its first run.
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')
        ."\nThis line read *\"the export runner is still unbuilt\"* until the runner shipped.\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2c — does NOT fire on "is not built ON", which is a sentence about composition', function (): void {
    // The negative lookahead, and the phrase it protects is live: the design pass found
    // "is not built on StepProjection" and read it as a declaration that something was missing.
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')
        ."\nThe submissions projection is not built on the step projection, deliberately.\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// M190 — every deferral site says what became of it: Built, Queued (on a row the line holds), or Not
// planned. Each case below edits a copy of `docs/testing-strategy.md` §7, a real deferral list, by
// inserting lines after one of its items; the section count never moves, so a red here is the item
// rule's and not the pin's.
// ═══════════════════════════════════════════════════════════════════════════════════════════════

/**
 * `docs/testing-strategy.md` with $insert placed after its §7 property-based-testing item.
 *
 * @return array{0: string, 1: int} the document, and the 1-based line the insertion starts on
 */
function pipelineLintDeferralList(string $insert): array
{
    $lines = explode("\n", pipelineLintDoc('docs/testing-strategy.md'));

    foreach ($lines as $i => $line) {
        if (str_starts_with($line, '- Property-based testing adoption')) {
            array_splice($lines, $i + 1, 0, explode("\n", $insert));

            return [implode("\n", $lines), $i + 2];
        }
    }

    throw new RuntimeException('docs/testing-strategy.md §7 no longer holds its property-based-testing item.');
}

it('P2b — reddens on a new item in an existing deferral section that says nothing of what became of it', function (): void {
    [$doc, $line] = pipelineLintDeferralList('- A newly deferred thing.');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output) use ($line): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain("the item at docs/testing-strategy.md:{$line} ends in no disposition");
        expect($output)->not->toContain('section(s) declaring a disposition and the pinned expectation');
    });
});

it('P2b — does NOT fire when the new item ends in a disposition', function (): void {
    [$doc] = pipelineLintDeferralList('- A newly deferred thing. *(Not planned — a non-goal of this fixture)*');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2b — a disposition QUOTED mid-item does not discharge it, which is M84\'s trap a sixth time', function (): void {
    [$doc, $line] = pipelineLintDeferralList('- A newly deferred thing, unlike its neighbour *(Built — M1)* which shipped.');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output) use ($line): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain("the item at docs/testing-strategy.md:{$line} ends in no disposition");
    });
});

it('P2b — the LAST parenthetical is the answer, so an earlier one cannot vouch for a refused word', function (): void {
    // The suffix rule above cannot see this shape: the line DOES end in a parenthetical. Read from the
    // first `*(` instead of the last, the item opens "Built — M1)* and …" and passes as Built.
    [$doc] = pipelineLintDeferralList('- A newly deferred thing, like *(Built — M1)* and *(Deferred — to later)*');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('ends in *(Deferred — to later)*, which opens with none of');
    });
});

it('P2b — a hard-wrapped item is read to the END of its paragraph, so a disposition there counts', function (): void {
    [$doc] = pipelineLintDeferralList(
        "- A newly deferred thing whose sentence\n  wraps onto a second line. *(Not planned — a non-goal of this fixture)*"
    );

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2b — and a disposition on a wrapped item\'s FIRST line is not its last thing, so it does not count', function (): void {
    [$doc, $line] = pipelineLintDeferralList(
        "- A newly deferred thing whose sentence *(Not planned — a non-goal of this fixture)*\n  wraps onto a second line."
    );

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output) use ($line): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain("the item at docs/testing-strategy.md:{$line} ends in no disposition");
    });
});

it('P2b — refuses "Deferred" as an answer, because every one of these sites already says it', function (): void {
    [$doc] = pipelineLintDeferralList('- A newly deferred thing. *(Deferred — to a later increment)*');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('opens with none of Built, Queued, Not planned');
    });
});

it('P2b — a section with no list is read as its first paragraph, and that paragraph must answer', function (): void {
    // ADR-0021's option C is the corpus's one prose-only deferral section.
    $path = 'docs/adr/0021-respondent-scoped-device-outbox.md';
    $doc = pipelineLintDoc($path);
    $heading = '### C. A device-owner gate / kiosk unlock (deferred — it is a different feature)';

    expect($doc)->toContain($heading);

    [$before, $after] = explode($heading, $doc, 2);
    $stripped = $before.$heading.(string) preg_replace('/ \*\([^\n]*\)\*(?=\n)/', '', $after, 1);
    $line = substr_count($before, "\n") + 3;

    pipelineLintPerturb($path, $stripped, function (int $status, string $output) use ($path, $line): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain("the item at {$path}:{$line} ends in no disposition");
    });
});

it('P2b — an amendment quoted under an item and an HTML comment are commentary, not items', function (): void {
    // ADR-0002 hangs an indented `>` amendment under each bullet; three deferral sections carry
    // pipeline markers in comments, and a note to the next author can run to several lines.
    [$doc] = pipelineLintDeferralList(
        "  > An amendment under the item above, carrying no disposition of its own.\n"
        ."<!-- a note to the next author -->\n"
        ."<!-- a note that\n   runs to a second line -->"
    );

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
    });
});

it('P2b — a table body row in a deferral section is an item, and its header row is not', function (): void {
    [$doc, $line] = pipelineLintDeferralList(
        "\n| Deferred thing | Why |\n|---|---|\n| A deferred table row | no reason given |\n"
    );

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output) use ($line): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the item at docs/testing-strategy.md:'.($line + 3).' ends in no disposition');
        expect($output)->not->toContain('the item at docs/testing-strategy.md:'.($line + 1).' ');
    });
});

it('P2b — Queued on an id the line does not hold reddens, naming it', function (): void {
    [$doc] = pipelineLintDeferralList('- A newly deferred thing. *(Queued — `R-00000000`)*');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is Queued on `R-00000000`, which is not a row in the line — closed or mistyped');
    });
});

it('P2b — Queued on a row that has LEFT the line reddens with the repair, not "no such row"', function (): void {
    // `finished-row` is the stub's one off-the-line row. Telling it apart is the whole of line_ids()'s
    // second half: a finished row means the site is Built now, a missing one means a typo.
    [$doc] = pipelineLintDeferralList('- A newly deferred thing. *(Queued — `finished-row`)*');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is Queued on `finished-row`, which has LEFT the line');
    });
});

it('P2b — Queued with no id in backticks reddens, because nothing could check it', function (): void {
    [$doc] = pipelineLintDeferralList('- A newly deferred thing. *(Queued — in the next increment)*');

    pipelineLintPerturb('docs/testing-strategy.md', $doc, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('says Queued and names no row id in backticks');
    });
});

it('P2c — a new deferral sentence that answers still moves the pin, so the set cannot grow unseen', function (): void {
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')
        ."\nThe export runner is still unbuilt. *(Not planned — a non-goal of this fixture)*\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('holds 8 deferral sentence(s)');
        expect($output)->not->toContain('ends in no disposition');
    });
});

it('P2c — a sentence in a table row answers in its last cell, before the closing pipe', function (): void {
    $guide = pipelineLintDoc('docs/TESTING-GUIDE.md')
        ."\n| Runner | State |\n|---|---|\n| export | The export runner is still unbuilt. *(Not planned — a non-goal of this fixture)* |\n";

    pipelineLintPerturb('docs/TESTING-GUIDE.md', $guide, function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('holds 8 deferral sentence(s)');
        expect($output)->not->toContain('ends in no disposition');
    });
});

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// P2a and P2e discharge (M191). Every criterion and every feature's Phase line now ENDS in its answer,
// so a case cannot anchor on a criterion's prose prefix any more: replacing a prefix with "prefix +
// new line" would hand the original criterion's disposition to the line inserted after it. Each case
// below edits a WHOLE line, found by the shape the gate reads.
//
// ⚠️ THE HELPERS ARE A SECOND READING OF THAT SHAPE, AND THE BASELINE ASSERTION KEEPS THEM HONEST. If
// one finds the wrong line, the perturbation reddens the wrong site and the case's own message
// assertion fails — loud, never a silently weaker control.
// ═══════════════════════════════════════════════════════════════════════════════════════════════

/** @return list<string> */
function pipelineLintPrdLines(): array
{
    return explode("\n", pipelineLintDoc('docs/PRD.md'));
}

/** The index of the PRD's first acceptance criterion: a top-level bullet after `Acceptance criteria`, inside a feature. */
function pipelineLintFirstCriterion(array $lines): int
{
    $feature = false;
    $acceptance = false;

    foreach ($lines as $i => $line) {
        if (preg_match('/^#{1,6} (.*)$/', $line, $m) === 1) {
            $feature = str_starts_with($m[1], 'Feature #');
            $acceptance = false;

            continue;
        }

        if ($feature && preg_match('/^Acceptance criteria/i', $line) === 1) {
            $acceptance = true;

            continue;
        }

        if ($feature && $acceptance && str_starts_with($line, '- ')) {
            return $i;
        }
    }

    throw new RuntimeException('the PRD holds no acceptance criterion');
}

/** The index of Feature #N's Phase line — the line directly under its heading. */
function pipelineLintPhaseLine(array $lines, int $feature): int
{
    foreach ($lines as $i => $line) {
        if (str_starts_with($line, "### Feature #{$feature} ")) {
            expect($lines[$i + 1] ?? '')->toStartWith('**Phase');

            return $i + 1;
        }
    }

    throw new RuntimeException("the PRD holds no Feature #{$feature}");
}

/** The line without the italic parenthetical that ends it. */
function pipelineLintWithoutDisposition(string $line): string
{
    $opens = strrpos($line, '*(');

    expect($opens)->not->toBeFalse("this line ends in no disposition to remove:\n{$line}");

    return rtrim(substr($line, 0, (int) $opens));
}

/** The word the line's closing disposition opens with. */
function pipelineLintDispositionWord(string $line): string
{
    expect(preg_match('/\*\((Built|Queued|Not planned) — (?!.*\*\().*\)\*$/u', $line, $m))->toBe(1, $line);

    return $m[1];
}

it('P2e — reddens when a new acceptance criterion carries no disposition', function (): void {
    $lines = pipelineLintPrdLines();
    $at = pipelineLintFirstCriterion($lines);
    array_splice($lines, $at + 1, 0, ['- A newly promised capability with nothing recording what became of it.']);

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($at): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the criterion at docs/PRD.md:'.($at + 2).' ends in no disposition');
        expect($output)->toContain('holds 94 acceptance criteria and the pinned expectation is 93');
    });
});

it('P2e — reddens when a criterion LOSES its disposition, naming the criterion', function (): void {
    $lines = pipelineLintPrdLines();
    $at = pipelineLintFirstCriterion($lines);
    $lines[$at] = pipelineLintWithoutDisposition($lines[$at]);

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($at): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the criterion at docs/PRD.md:'.($at + 1).' ends in no disposition');
        expect($output)->not->toContain('pinned expectation is 93');
    });
});

it('P2e — reddens when a DISPOSITIONED criterion is deleted, which no per-criterion check can see', function (): void {
    // ⛔ WHY P2e STILL PINS THE CORPUS. A deleted criterion is one fewer line to check, so a rule that
    // only reads the criteria that exist reports green while a stated product promise has gone.
    $lines = pipelineLintPrdLines();
    unset($lines[pipelineLintFirstCriterion($lines)]);

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('holds 92 acceptance criteria and the pinned expectation is 93');
        expect($output)->not->toContain('ends in no disposition');
    });
});

it('P2e — refuses the retired "Deferred", which answers without naming the row that carries it', function (): void {
    $lines = pipelineLintPrdLines();
    $at = pipelineLintFirstCriterion($lines);
    $lines[$at] = pipelineLintWithoutDisposition($lines[$at]).' *(Deferred — to a later phase)*';

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($at): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the criterion at docs/PRD.md:'.($at + 1).' ends in *(Deferred — to a later phase)*, which opens with none of Built, Queued, Not planned');
    });
});

it('P2e — refuses the retired "Shipped:", the form the PRD used before M191', function (): void {
    $lines = pipelineLintPrdLines();
    $at = pipelineLintFirstCriterion($lines);
    $lines[$at] = pipelineLintWithoutDisposition($lines[$at]).' *(Shipped: in an earlier increment.)*';

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($at): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the criterion at docs/PRD.md:'.($at + 1).' ends in *(Shipped: in an earlier increment.)*');
    });
});

it('P2e — Queued on an id the line does not hold reddens, naming it', function (): void {
    $lines = pipelineLintPrdLines();
    $at = pipelineLintFirstCriterion($lines);
    $lines[$at] = pipelineLintWithoutDisposition($lines[$at]).' *(Queued — `R-00000000`, a fixture)*';

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('is Queued on `R-00000000`, which is not a row in the line');
    });
});

it('P2e — a criterion that merely QUOTES a disposition mid-line does not discharge itself', function (): void {
    // ⛔ M84's OVER-COLLECT DIRECTION, the worse one: under a first-match reader a criterion that only
    // MENTIONS an answer would count as answered, and a live promise would stop being checked.
    $lines = pipelineLintPrdLines();
    $at = pipelineLintFirstCriterion($lines);
    $lines[$at] = pipelineLintWithoutDisposition($lines[$at])
        .' The sibling criterion reads *(Built — an earlier increment)* and this one has not been.';

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($at): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the criterion at docs/PRD.md:'.($at + 1).' ends in no disposition');
    });
});

it('P2e — a criterion whose PROSE also carries an italic parenthetical is still read by its LAST one', function (): void {
    // M84's UNDER-COLLECT direction. The bot-challenge criterion carries `(e.g., CAPTCHA)` in plain
    // parentheses; italicising it puts a vocabulary-free parenthetical ahead of the real answer, which
    // a first-match reader would take and refuse.
    $prd = pipelineLintDoc('docs/PRD.md');

    expect($prd)->toContain('(e.g., CAPTCHA)');

    pipelineLintPerturb('docs/PRD.md', str_replace('(e.g., CAPTCHA)', '*(e.g., CAPTCHA)*', $prd), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CLEAN, $output);
        expect($output)->toContain('93 criteria, each saying Built, Queued or Not planned');
    });
});

it('P2a — reddens when a feature\'s Phase line loses its disposition', function (): void {
    $lines = pipelineLintPrdLines();
    $phase = pipelineLintPhaseLine($lines, 1);
    $lines[$phase] = pipelineLintWithoutDisposition($lines[$phase]);

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($phase): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('the Phase line of Feature #1 at docs/PRD.md:'.$phase.' ends in no disposition');
    });
});

it('P2a — reddens when a feature has no Phase line directly under its heading', function (): void {
    $lines = pipelineLintPrdLines();
    $phase = pipelineLintPhaseLine($lines, 14);
    $lines[$phase] = str_replace('**Phase', '**Stage', $lines[$phase]);

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($phase): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('Feature #14 at docs/PRD.md:'.$phase.' has no **Phase:** line directly under its heading');
    });
});

it('P2a — reddens when a Built feature says another word, because the criteria are the answer', function (): void {
    // ⛔ THE FEATURE'S WORD IS A SECOND COPY OF ITS CRITERIA'S, so the copy is checked against them.
    $lines = pipelineLintPrdLines();
    $phase = pipelineLintPhaseLine($lines, 1);
    $word = pipelineLintDispositionWord($lines[$phase]);
    $other = $word === 'Built' ? 'Not planned' : 'Built';
    $lines[$phase] = pipelineLintWithoutDisposition($lines[$phase]).' *('.$other.' — a fixture)*';

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output) use ($word, $other): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('Feature #1 at docs/PRD.md:');
        expect($output)->toContain("says {$other}, and its criteria roll up to {$word}");
    });
});

it('P2a — a feature with any criterion still Queued is Queued, however much of it is Built', function (): void {
    // The rollup's first rule, and the one a reader is most tempted to get wrong: a feature mostly
    // shipped is still owed while a row carries any of it.
    $lines = pipelineLintPrdLines();
    $queued = null;

    foreach ($lines as $i => $line) {
        if (str_starts_with($line, '**Phase') && str_starts_with($lines[$i - 1] ?? '', '### Feature #') && pipelineLintDispositionWord($line) === 'Queued') {
            $queued = $i;

            break;
        }
    }

    expect($queued)->not->toBeNull('the PRD holds no Queued feature, so this case has nothing to perturb');

    $lines[$queued] = pipelineLintWithoutDisposition($lines[$queued]).' *(Built — a fixture)*';

    pipelineLintPerturb('docs/PRD.md', implode("\n", $lines), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_FAILED, $output);
        expect($output)->toContain('says Built, and its criteria roll up to Queued');
    });
});

it('the coverage rules REFUSE rather than passing when the generator publishes no corpus', function (): void {
    // ⛔ THE ANSWER TO M81's FORWARD CAUTION. A gate that falls back to walking its own tree can
    // demand a disposition in a file the generator never opens, and any marker added to satisfy it
    // would be INVISIBLE to the generator — a lint-green pipeline still missing the row.
    $document = json_decode(pipelineLintDocument(), true);
    unset($document['corpus']);

    pipelineLintPerturb(
        'fixture-document.json',
        (string) json_encode($document, JSON_PRETTY_PRINT),
        function (int $status, string $output): void {
            expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
            expect($output)->toContain('the generator published no corpus');
        }
    );
});

it('the coverage rules REFUSE rather than passing when the published corpus has gone blind', function (): void {
    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['corpus' => ['PROGRESS.md']]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('under the floor of 10');
    });
});

it('the coverage rules REFUSE rather than passing when a published corpus path is unreadable', function (): void {
    // A skipped file is a silently smaller corpus, and a smaller corpus here reads as work having
    // been dispositioned rather than as a gate that cannot see.
    $corpus = array_merge(['PROGRESS.md'], pipelineLintCoverageCorpus(), ['docs/a-document-that-is-not-there.md']);

    pipelineLintPerturb('fixture-document.json', pipelineLintDocument(['corpus' => $corpus]), function (int $status, string $output): void {
        expect($status)->toBe(PIPELINE_LINT_CANNOT_MEASURE, $output);
        expect($output)->toContain('not readable from here');
    });
});
