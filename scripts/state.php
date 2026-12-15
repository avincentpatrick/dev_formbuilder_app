<?php

declare(strict_types=1);

/*
 * Project state, derived from the tree (M42).
 *
 * WHY THIS EXISTS. Every number needed to start an increment has, at some point, been read out of a
 * sentence — and prose does not change when the tree does. Standing Rule 7(g) declared the next free
 * ADR number as 0021 from M15, the increment that SPENT 0021, until M38 corrected it 23 increments
 * later, sitting directly above its own sentence boasting it had done exactly this once before with
 * 0020. scripts/preflight.php derives the increment number by scraping the highest M<n> LITERAL out of
 * both claim files, so a forecast, a quoted hand-off, or a sentence about that very bug all read as a
 * spend — measured at +3, answering "next free is M42" when the truth was M40.
 *
 * So every figure below is derived from the filesystem or from git, and NONE is parsed out of a
 * sentence. Prose is scanned only to report which sentences now disagree with the tree.
 *
 * ⛔ THIS IS DELIBERATELY NOT A ci.yml STEP AND NOT PART OF `composer run quality` — the same status
 * as scripts/preflight.php, whose header says so in terms. It is an instrument you run at session open.
 * The merge-blocking half of this increment is R8 in scripts/tracker-lint.php, which gates CLAUDE.md.
 *
 * ⛔ THE ## RELEASED SCAN IS TRUNCATED AT ## Template BEFORE IT MATCHES ANYTHING, AND THAT TRUNCATION
 * IS THE WHOLE DIFFERENCE BETWEEN THIS AND A SEARCH. Both claim files carry a verbatim
 * "## RELEASED — <row name> (merged as PR #<n>, <sha>, 6/6)" line under their own Template heading —
 * an anchor quoted inside the file it anchors. That exact shape deleted 1,086 lines from PROGRESS.md
 * on 2026-08-16 (f565ac9). The truncation is then PROVEN rather than assumed: exactly one Template
 * heading per file, and NOTHING NUMBERED below it — which is the assertion that matters, because
 * lane-a.md's template example was moved out to TEMPLATE.md in M36 and lane-b.md's is still there, so
 * counting what truncation discards would be red on a correct tree.
 *
 * ⛔ AND THE MAXIMUM IS CROSS-CHECKED AGAINST A SECOND, INDEPENDENT SOURCE, because the failure mode
 * of a mis-truncated scan is SILENT — it yields a LOWER maximum, not an error, and a lower maximum is
 * a number collision. `gh pr list --state merged` is that second source. It is allowed to hold a
 * SMALLER set (M24 landed on main with no PR at all) but not a different maximum.
 *
 * Usage:
 *   php scripts/state.php                 # human report
 *   php scripts/state.php --json          # the document on STDOUT and NOTHING else
 *   php scripts/state.php --check         # exit 1 when a live declaration disagrees with the tree
 *   php scripts/state.php --no-rows       # omit the bulky lists: backlog rows and the prose scan
 *   php scripts/state.php --offline       # skip every network call; those fields report why
 *
 * Exit 0 = clean. Exit 1 = a --check violation. Exit 2 = COULD NOT MEASURE — never a silent skip, and
 * never a document containing a guessed field.
 */

require_once __DIR__.'/next-section.php';
require_once __DIR__.'/retier-payload.php';
require_once __DIR__.'/held-claims.php';

const CLAIM_FILES = ['a' => 'docs/claims/lane-a.md', 'b' => 'docs/claims/lane-b.md'];
const TRACKER = 'PROGRESS.md';
const IMPERATIVES = 'CLAUDE.md';
const ADR_DIR = 'docs/adr';
const MIGRATION_DIR = 'database/migrations';
const BACKLOG = 'docs/feature-backlog.md';
const TRIAGE = 'docs/backlog-triage.md';
const PIPELINE = 'docs/pipeline.md';
const DECISIONS = 'docs/claims/decisions.md';
const BASELINES = 'docs/gate-baselines.md';
const CI_WORKFLOW = '.github/workflows/ci.yml';
const EXCEPTIONS_LOG = 'docs/ux/exceptions-log.md';

// ⛔ `ls` CANNOT TELL A RESERVATION FROM A DELETION, so a gap in docs/adr/ is named here rather than
//    inferred. There is none: 0010 was held for H1d, the OCR provider bake-off, while 0011–0022 were
//    written around it, and M152 filled it (`0010-ocr-provider-cloud-vision.md`). A gap that appears is
//    therefore not measurable: it means either a deleted ADR or an unrecorded reservation, and guessing
//    between those is how 0017 came to mean two different documents (133 references across 66 files to
//    repair). A new reservation is recorded here, with its reason, before the number is skipped.
const ADR_RESERVED = [];

// An empty-scan floor, not a ratchet. A parse that matches nothing must never report "highest 0, so
// the next free number is M1" — four lint gates gained a floor in M36 for exactly this reason, after
// controller-gate printed `passed` while scanning 49 of 97 files.
const MIN_RELEASED_HEADINGS = 20;

// Lane A writes its own claim file and never lane-b.md; one writer each is what makes a claim conflict
// structurally impossible rather than merely unlikely. A disagreement inside lane-b.md is therefore
// REPORTED and never gated on — Lane A cannot fix it without breaking the rule that found it.
const LANE_A_WRITABLE = [TRACKER, IMPERATIVES, 'docs/claims/lane-a.md'];

// ⛔⛔ THE ONE CONSTRAINED FORM IN THIS PROJECT, AND IT TOOK THREE FAILED ATTEMPTS IN ONE SITTING TO
//     ARRIVE AT IT. A declaration and a quotation of a declaration are the same bytes: preflight reads
//     any M<n> literal in a claim file as a spend; R7 read a MENTION of its surgery marker as a
//     DECLARATION because the commit EXPLAINING the marker armed it; this script's first draft went red
//     on its own claim, and its second went red on every increment the hand-off narrates. Natural
//     language cannot carry a machine token safely.
//
//     So the token is not natural language, and it is POSITIONAL as well as structural: an anchored
//     bracket immediately after the hand-off arrow, rendered end to end by scripts/next.php out of this
//     script's figures. Prose quoting it later in the line cannot arm it, because the pattern only ever
//     matches at that one offset.
const HANDOFF_STATE_MARKER = '/^\*\*LANE ([AB]) NEXT PROMPT →\*\* `\[state ([^\]]*)\]/';

// ⛔ THE TIER VOCABULARY (M93) — CLOSED, AND ORDERED MOST URGENT FIRST. It exists in four places on
//    purpose: here, scripts/pipeline.php, scripts/pipeline-lint.php (whose controls run against a stub
//    generator with no constants) and BacklogProvenanceTest. tests/Feature/Docs/PipelineLintControlsTest.php
//    pins every copy equal and in the same order, because an unpinned copy is two facts that drift.
//    ⚠️ No name may contain "upload": scripts/loop.php's HELD_TOPICS matches that substring and would
//    refuse every row carrying it as held work.
const TIERS = ['before-testing', 'early-testing', 'during-testing', 'before-launch', 'after-launch'];

/** Both row tokens, as they are removed from a title before it is hashed into a row id. */
const TOKEN_STRIP = '/\s*\*\*(?:Tier: [^*]+?|Awaits D\d+)\.\*\*/u';

$root = dirname(__DIR__);
chdir($root);

$opts = getopt('', ['json', 'check', 'no-rows', 'offline']);
$asJson = isset($opts['json']);
$checking = isset($opts['check']);
$withRows = ! isset($opts['no-rows']);
$offline = isset($opts['offline']);

// ⛔ M283 (`R-75b15e4a`): the held increments are read first, because the ADR and migration namespaces are read past
//    what their branches already carry, not past the working tree alone.
$increment = derive_increment($offline);
$held = read_held_trees($increment['held']);

$state = [
    'increment' => $increment,
    'held_trees' => ['unread' => $held['unread'], 'read' => $held['read']],
    'adr' => derive_adr($held),
    'migration' => derive_migration($held),
    'exceptions' => derive_exceptions(),
    'claims' => derive_claims(),
    'decisions' => derive_decisions(),
    'backlog' => derive_backlog($withRows),
    'baselines' => derive_baselines(),
    'triage' => derive_triage(),
    'pipeline' => derive_pipeline(),
    'testing_gate' => derive_testing_gate(),
    'worktrees' => derive_worktrees(),
];

$state['d5'] = derive_d5($state['backlog'], (int) $state['increment']['highest_released']);
$state['retiers'] = derive_retiers($state['backlog']);

$state['declarations'] = scan_declarations($state);
$state['check'] = run_check($state);

// The prose scan is advisory and long — 226 literals today, most of them correct history. It is data,
// not noise, but it is far too heavy to inject into every session, so --no-rows drops it alongside the
// backlog rows and keeps the per-file summary that actually gets read.
$state['declaration_summary'] = summarise_declarations($state['declarations']);

if (! $withRows) {
    $state['declarations'] = null;
}

if ($asJson) {
    fwrite(STDOUT, json_encode(
        $state,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    )."\n");

    exit($checking && $state['check']['failures'] !== [] ? 1 : 0);
}

render($state);

exit($checking && $state['check']['failures'] !== [] ? 1 : 0);

// ── derivations ──────────────────────────────────────────────────────────────────────────────────

/**
 * The increment number: one past the highest of the ## RELEASED, ## HELD and active-claim headings of both claim files.
 *
 * ⛔ M283 (`R-75b15e4a`): RELEASED ALONE NAMED A NUMBER A HELD PULL REQUEST ALREADY CARRIED. Since `D137` an
 *    increment waits for a merge point under a `## HELD` heading, so the hand-off read `next=M281` while `M281`
 *    and `M282` were both held. The highest RELEASED number is still what the merged-title cross-check compares
 *    and what `D5`'s window ends at: a held increment has no merged title, and its filings are not yet final.
 *
 * @return array<string, mixed>
 */
function derive_increment(bool $offline): array
{
    $numbered = [];
    $unnumbered = [];
    $perFile = [];
    $held = [];

    foreach (CLAIM_FILES as $lane => $path) {
        $body = read_tracked_file($path);

        // Prove the truncation boundary before using it. Exactly one Template heading, and exactly one
        // ## RELEASED heading after it — the verbatim example that would otherwise be matched.
        $templates = preg_match_all('/^## Template$/m', $body);

        if ($templates !== 1) {
            cannot_measure("{$path} has {$templates} '## Template' heading(s) — expected exactly 1. The ".
                           'RELEASED scan cannot be truncated safely, and an untruncated scan matches the '.
                           'template example that lives under it.');
        }

        $parts = preg_split('/^## Template$/m', $body, 2);
        $live = is_array($parts) ? (string) $parts[0] : '';
        $tail = is_array($parts) && isset($parts[1]) ? (string) $parts[1] : '';

        // ⛔ WHAT MUST BE ASSERTED IS THAT TRUNCATION DISCARDS NOTHING REAL, NOT THAT IT DISCARDS A
        //    FIXED NUMBER OF THINGS. lane-b.md still carries a verbatim RELEASED example under its
        //    Template heading; lane-a.md's was moved to TEMPLATE.md in M36 and its section holds none.
        //    Requiring exactly one would therefore be red on a correct tree. What is never acceptable
        //    is an M-NUMBERED heading below the boundary: that means either the template acquired a
        //    real number or a release was filed under it, and in both cases truncation is hiding a
        //    spend — which is a number collision, silently.
        $numberedAfter = preg_match_all('/^## RELEASED — `?M\d{1,3}`?[,\s]/m', $tail);

        if ($numberedAfter !== 0) {
            cannot_measure("{$path} has {$numberedAfter} NUMBERED RELEASED heading(s) below its Template ".
                           'heading. Truncating there would discard a real spend, and the failure mode of '.
                           'a discarded spend is a LOWER maximum rather than an error.');
        }

        $total = preg_match_all('/^## RELEASED/m', $live);
        $excluded = preg_match_all('/^## RELEASED/m', $tail);
        $found = preg_match_all('/^## RELEASED — `?M(\d{1,3})`?[,\s]/m', $live, $m) === false ? [] : $m[1];
        $perFile[$lane] = [
            'path' => $path,
            'released' => $total,
            'numbered' => count($found),
            'excluded_by_truncation' => $excluded,
        ];

        foreach ($found as $n) {
            $numbered[] = (int) $n;
        }

        foreach (held_claims($live) as $claim) {
            $held[] = $claim + ['lane' => $lane];
        }

        // Two lane-a releases carry no M number at all. That is correct, not a parse failure — but it
        // is reported, because a NEW one would be an anomaly worth seeing.
        foreach (lines($live) as $line) {
            if (str_starts_with($line, '## RELEASED') && preg_match('/^## RELEASED — `?M\d{1,3}`?[,\s]/', $line) !== 1) {
                $unnumbered[] = trim($line);
            }
        }
    }

    if (count($numbered) < MIN_RELEASED_HEADINGS) {
        cannot_measure('found only '.count($numbered).' M-numbered RELEASED heading(s) across both claim '.
                       'files, below the floor of '.MIN_RELEASED_HEADINGS.'. A scan that matches almost '.
                       'nothing reports a LOW maximum, not an error, and a low maximum is a collision.');
    }

    $highest = max($numbered);
    [$remoteMax, $remoteReason] = $offline ? [null, 'skipped by --offline'] : remote_highest();
    $next = next_increment($highest, $held);

    return [
        'highest_released' => $highest,
        'highest_held' => $next['highest_held'],
        'highest_active' => $next['highest_active'],
        'held' => $held,
        'next_free' => $next['next_free'],
        'source' => 'the RELEASED, HELD and active-claim headings of both claim files, truncated at the Template heading',
        'headings_numbered' => count($numbered),
        'headings_unnumbered' => $unnumbered,
        'per_file' => $perFile,
        'remote_max' => $remoteMax,
        'remote_reason' => $remoteReason,
        'sources_agree' => $remoteMax === null ? null : $remoteMax === $highest,
    ];
}

/**
 * The second, independent maximum: merged pull-request titles.
 *
 * ⛔ THE TITLE MUST BEGIN WITH THE INCREMENT FORM, AND ONE OTHER GATE USED TO ASK FOR THE OPPOSITE.
 *    The anchor below is why: a title that does not START with `M<n>:` is silently invisible here,
 *    and the failure mode of an invisible spend is a LOWER maximum rather than an error — i.e. a
 *    number collision. Until M47, R7 in scripts/tracker-lint.php told anyone whose surgery marker
 *    had been eaten by a squash to "put it in the PR title", which would have prefixed exactly this
 *    string and dropped that pull request out of the cross-check. The two gates wanted incompatible
 *    first characters and neither file mentioned the other. R7 now accepts the marker behind the
 *    bullet a squash produces and no longer sends anyone here; if this anchor is ever loosened,
 *    that advice becomes safe again and R7's message should be revisited in the same commit.
 *
 * @return array{0: ?int, 1: ?string}
 */
function remote_highest(): array
{
    $status = 0;
    $json = sh('gh pr list --state merged --limit 300 --json title 2>&1', $status);

    if ($status !== 0) {
        return [null, 'gh exited '.$status.' — '.first_line($json)];
    }

    $prs = json_decode($json, true);

    if (! is_array($prs) || $prs === []) {
        return [null, 'gh returned no merged pull requests'];
    }

    $max = null;

    foreach ($prs as $pr) {
        if (is_array($pr) && preg_match('/^M(\d{1,3}):/', (string) ($pr['title'] ?? ''), $m) === 1) {
            $max = max($max ?? 0, (int) $m[1]);
        }
    }

    return $max === null ? [null, 'no merged pull-request title matched the M<n> form'] : [$max, null];
}

/**
 * The ADRs and migrations each held increment's branch adds, read from its remote-tracking ref (M283, `R-75b15e4a`).
 *
 * ⛔ A BRANCH THAT CANNOT BE READ IS REPORTED, NEVER A REFUSAL. CI checks out one ref, and `backlog-triage.php` runs
 *    this script there through `pipeline-lint`, so no held branch exists to read. Refusing would stop the generator;
 *    guessing would print a low number as if measured. The human report and the JSON name every unread branch, and
 *    nothing the generated line prints depends on these numbers: only the hand-off (`next.php`, on the host) does.
 *    An ACTIVE claim's branch may not be pushed yet, and its files are in the working tree when it is checked out,
 *    so its absence is not reported.
 *
 * @param  list<array{n: int, kind: string, branch: ?string, lane: string}>  $claims
 * @return array{adr: list<array{name: string, branch: string}>, migration: list<array{name: string, branch: string}>, unread: list<string>, read: list<string>}
 */
function read_held_trees(array $claims): array
{
    $out = ['adr' => [], 'migration' => [], 'unread' => [], 'read' => []];
    $status = 0;
    // ⚠️ No `--format=%(refname)`: PHP's exec() runs through cmd.exe here, and a `%` there is an expansion character
    //    (escapeshellarg() even replaces it with a space). The default line is `<sha> <type>TAB<refname>`.
    $refs = sh('git for-each-ref refs/remotes/origin/ 2>&1', $status);
    $known = [];

    foreach ($status === 0 ? explode("\n", $refs) : [] as $line) {
        $tab = strrpos($line, "\t");

        if ($tab !== false) {
            $known[trim(substr($line, $tab + 1))] = true;
        }
    }

    foreach ($claims as $claim) {
        $branch = $claim['branch'];

        if ($branch === null) {
            if ($claim['kind'] === 'held') {
                $out['unread'][] = 'M'.$claim['n'].' (its heading names no branch)';
            }

            continue;
        }

        $ref = 'refs/remotes/origin/'.$branch;

        if (! isset($known[$ref])) {
            if ($claim['kind'] === 'held') {
                $out['unread'][] = $branch;
            }

            continue;
        }

        $listing = sh('git ls-tree --name-only '.escapeshellarg($ref).' -- '.escapeshellarg(ADR_DIR.'/').' '
            .escapeshellarg(MIGRATION_DIR.'/').' 2>&1', $status);

        if ($status !== 0) {
            $out['unread'][] = $branch;

            continue;
        }

        $out['read'][] = $branch;

        foreach (explode("\n", $listing) as $path) {
            $path = trim($path);

            if (str_starts_with($path, ADR_DIR.'/')) {
                $out['adr'][] = ['name' => basename($path), 'branch' => $branch];
            } elseif (str_starts_with($path, MIGRATION_DIR.'/')) {
                $out['migration'][] = ['name' => basename($path), 'branch' => $branch];
            }
        }
    }

    return $out;
}

/**
 * ⛔ M283: the gap check reads the directory alone, and the next free number is past what the held branches add too.
 *    #625 carried `0026-respondent-changes-own-response.md` while the hand-off named `0026` free.
 *
 * @param  array{adr: list<array{name: string, branch: string}>, migration: list<array{name: string, branch: string}>, unread: list<string>, read: list<string>}  $held
 * @return array<string, mixed>
 */
function derive_adr(array $held): array
{
    $numbers = adr_numbers(list_dir(ADR_DIR));

    if ($numbers === []) {
        cannot_measure('no numbered ADR found in '.ADR_DIR.' — the pattern is broken or the directory moved.');
    }

    sort($numbers);
    $highest = max($numbers);
    $gaps = array_values(array_diff(range(1, $highest), $numbers));

    $heldHighest = null;
    $heldBranch = null;

    foreach ($held['adr'] as $file) {
        foreach (adr_numbers([$file['name']]) as $n) {
            if ($n > $highest && ($heldHighest === null || $n > $heldHighest)) {
                [$heldHighest, $heldBranch] = [$n, $file['branch']];
            }
        }
    }

    if ($gaps !== ADR_RESERVED) {
        cannot_measure(ADR_DIR.' has gap(s) '.implode(', ', array_map('pad4', $gaps)).', expected exactly '.
                       implode(', ', array_map('pad4', ADR_RESERVED)).'. A gap is either a reservation or '.
                       'a deletion and a directory listing cannot tell them apart — settle it in the ADRs, '.
                       'then update ADR_RESERVED in this file.');
    }

    return [
        'next_free' => pad4(max($highest, $heldHighest ?? 0) + 1),
        'highest' => pad4($highest),
        'held_highest' => $heldHighest === null ? null : pad4($heldHighest),
        'held_branch' => $heldBranch,
        'count' => count($numbers),
        'reserved' => array_map('pad4', ADR_RESERVED),
        'reserved_note' => 'a gap in the listing held for a named ADR, not an allocation',
        'source' => 'the contents of '.ADR_DIR,
    ];
}

/**
 * ⛔ M283: the duplicate count reads the directory alone, and the next free prefix is past what the held branches add
 *    too. Seven held branches carried `2026_08_17_000150` to `000157` while the hand-off named `000150` free.
 *
 * @param  array{adr: list<array{name: string, branch: string}>, migration: list<array{name: string, branch: string}>, unread: list<string>, read: list<string>}  $held
 * @return array<string, mixed>
 */
function derive_migration(array $held): array
{
    $prefixes = migration_prefixes(list_dir(MIGRATION_DIR));

    if ($prefixes === []) {
        cannot_measure('no migration matched the prefix pattern in '.MIGRATION_DIR.'.');
    }

    // ⛔ The date part is NOT frozen and the counter is NOT globally monotonic — it restarts per date.
    //    Take the maximum over the WHOLE prefix string; never hardcode a date.
    sort($prefixes);
    $highest = (string) highest_migration_prefix($prefixes);

    $heldHighest = null;
    $heldBranch = null;

    foreach ($held['migration'] as $file) {
        foreach (migration_prefixes([$file['name']]) as $prefix) {
            if (strcmp($prefix, $highest) > 0 && ($heldHighest === null || strcmp($prefix, $heldHighest) > 0)) {
                [$heldHighest, $heldBranch] = [$prefix, $file['branch']];
            }
        }
    }

    $seen = [];
    $duplicates = [];

    foreach ($prefixes as $prefix) {
        if (isset($seen[$prefix])) {
            $duplicates[$prefix] = true;
        }

        $seen[$prefix] = true;
    }

    return [
        'next_free' => next_migration_prefix($heldHighest ?? $highest),
        'highest' => $highest,
        'held_highest' => $heldHighest,
        'held_branch' => $heldBranch,
        'files' => count($prefixes),
        'unique_prefixes' => count($seen),
        'duplicate_prefixes' => array_keys($duplicates),
        'duplicate_note' => $duplicates === []
            ? null
            : 'two-lane collisions, kept visible rather than tidied away — ADR-0018 records them',
        'source' => 'the contents of '.MIGRATION_DIR,
    ];
}

/**
 * The design-system exceptions log is a third shared namespace, and the log warns about exactly this
 * failure in its own words: a log that miscounts its own entries is the failure mode it exists to
 * prevent. Its entries are `## #<n> — …` headings, and its bodies cite other entries by number
 * mid-sentence, so the scan is line-anchored for the same reason every other scan here is.
 *
 * @return array<string, mixed>
 */
function derive_exceptions(): array
{
    if (! is_file(EXCEPTIONS_LOG)) {
        return [
            'next_free' => null,
            'reason' => EXCEPTIONS_LOG.' does not exist',
            'count' => null,
            'source' => EXCEPTIONS_LOG,
        ];
    }

    $found = preg_match_all('/^## #(\d+) /m', read_tracked_file(EXCEPTIONS_LOG), $m) === false ? [] : $m[1];

    if ($found === []) {
        return [
            'next_free' => null,
            'reason' => 'no `## #<n>` entry heading matched — the pattern is broken, which is NOT a zero',
            'count' => 0,
            'source' => EXCEPTIONS_LOG,
        ];
    }

    return [
        'next_free' => '#'.(max(array_map('intval', $found)) + 1),
        'reason' => null,
        'count' => count($found),
        'source' => EXCEPTIONS_LOG,
    ];
}

/**
 * Claim status is read from origin/main, not the working tree: an unpushed claim does not exist (M14),
 * and reading it from disk would show a session its own uncommitted intentions as though published.
 *
 * @return array<string, mixed>
 */
function derive_claims(): array
{
    $out = [];

    foreach (CLAIM_FILES as $lane => $path) {
        $status = first_line_matching(show_from_main($path), '/^## Status:/');
        $out['lane_'.$lane] = [
            'file' => $path,
            'status' => $status === null ? null : trim($status),
            'reason' => $status === null ? 'no Status heading found on origin/main' : null,
            'active' => $status !== null && str_contains($status, 'ACTIVE CLAIM'),
        ];
    }

    $out['source'] = 'git show origin/main — an unpushed claim does not exist';

    return $out;
}

/**
 * @return array<string, mixed>
 */
function derive_decisions(): array
{
    $body = read_tracked_file(DECISIONS);
    $parts = preg_split('/^## ANSWERED$/m', $body, 2);

    if (! is_array($parts) || ! isset($parts[1])) {
        cannot_measure(DECISIONS.' has no ANSWERED heading — the open/answered split cannot be made.');
    }

    $ids = static function (string $section): array {
        return preg_match_all('/^### D(\d+) — /m', $section, $m) === false ? [] : array_map('intval', $m[1]);
    };

    $open = $ids((string) $parts[0]);
    $answered = $ids((string) $parts[1]);
    sort($open);
    sort($answered);

    // ⛔ ONE ROW PER OPEN DECISION, BECAUSE A DECISION IS NOW A PIPELINE ROW (M93). The tier is read from
    //    the HEADING LINE ONLY. A decision's body may quote the token, or record a retier reason in bold,
    //    and a body scan would count either as a second declaration. Code spans are stripped from the
    //    heading first, as they are from a backlog row, so a heading that NAMES the grammar does not arm it.
    $openRows = [];

    foreach (lines((string) $parts[0]) as $i => $line) {
        if (preg_match('/^### D(\d+) — (.*)$/u', $line, $m) !== 1) {
            continue;
        }

        preg_match_all('/\*\*Tier: ([^*]+?)\.\*\*/u', (string) preg_replace('/`[^`]*`/u', '', $m[2]), $tokens);

        $openRows[] = [
            'id' => 'D'.$m[1],
            'title' => trim((string) preg_replace(TOKEN_STRIP, '', $m[2])),
            'tier' => token_value($tokens[1] ?? [], ''),
            'line' => $i + 1,
        ];
    }

    usort($openRows, static fn (array $a, array $b): int => (int) substr($a['id'], 1) <=> (int) substr($b['id'], 1));

    return [
        'open' => array_map(static fn (int $n): string => 'D'.$n, $open),
        'answered' => array_map(static fn (int $n): string => 'D'.$n, $answered),
        'open_rows' => $openRows,
        'source' => DECISIONS.', split on its ANSWERED heading',
    ];
}

/**
 * @return array<string, mixed>
 */
function derive_backlog(bool $withRows): array
{
    $lines = lines(read_tracked_file(BACKLOG));
    $rows = [];
    $current = null;

    foreach ($lines as $i => $line) {
        // ⛔ Rows are frequently NOT separated by a blank line, so a paragraph split is simply wrong.
        if (str_starts_with($line, '- ')) {
            if ($current !== null) {
                $rows[] = finish_row($current);
            }

            $current = ['line' => $i + 1, 'first' => $line, 'body' => $line];

            continue;
        }

        if ($line !== '' && $line[0] === '#') {
            if ($current !== null) {
                $rows[] = finish_row($current);
                $current = null;
            }

            continue;
        }

        if ($current !== null) {
            $current['body'] .= "\n".$line;
        }
    }

    if ($current !== null) {
        $rows[] = finish_row($current);
    }

    $severity = array_values(array_filter($rows, static fn (array $r): bool => $r['severity'] !== null));
    $open = array_values(array_filter($severity, static fn (array $r): bool => $r['state'] === 'open'));
    $counts = ['major' => 0, 'minor' => 0, 'nit' => 0];
    $everCounts = ['major' => 0, 'minor' => 0, 'nit' => 0];

    foreach ($open as $row) {
        $counts[(string) $row['severity']]++;
    }

    foreach ($severity as $row) {
        $everCounts[(string) $row['severity']]++;
    }

    return [
        'open' => count($open),
        'by_severity' => $counts,
        // ⛔ EVERY severity bullet, open AND closed. D5's second clause asks which increment FILED each
        //    `major`, and a `major` filed and closed inside one increment was still filed by it — so a
        //    parser that can only see the open shape cannot evaluate the bar at all. Until M64 this
        //    one could not: its severity regex matched `- **`major` ·` and nothing else, which is why
        //    `total_bullets` read 185 while `open` read 84 and the 77 closed bullets existed nowhere.
        'severity_bullets' => count($severity),
        'ever_by_severity' => $everCounts,
        'total_bullets' => count($rows),
        'rows' => $withRows ? $open : null,
        'severity_rows' => $severity,
        'rows_reason' => $withRows ? null : 'omitted by --no-rows',
        'source' => BACKLOG,
    ];
}

/**
 * @param  array{line: int, first: string, body: string}  $row
 * @return array<string, mixed>
 */
function finish_row(array $row): array
{
    // ⛔ THE SEPARATOR IS U+00B7 MIDDLE DOT, NOT AN EM DASH. The same rows use an em dash elsewhere, so
    //    splitting on the dash a reader notices first mis-fires on nearly every row.
    //
    // A severity bullet exists in exactly three shapes, measured across the whole file (M64):
    //     open       - **`minor` · Title**
    //     struck     - ~~**`major` · Title**~~
    //     closed-by  - ✅ **CLOSED BY `M17` (2026-08-26) — `major` · ~~Title~~**
    // All three carry the severity token followed by the middle dot ON THE FIRST LINE, which is the
    // only anchor common to them. Requiring it on the first line is not fastidiousness: a bullet that
    // was MOVED OUT to decisions.md keeps the original row verbatim inside its body, so a parser that
    // reads the whole body counts a 162nd row that is deliberately no longer one.
    $severity = null;
    $title = $row['first'];
    $state = 'open';
    $closer = null;

    if (preg_match('/^- (?:~~)?\*\*`(major|minor|nit)` \x{00B7} (.*)$/u', $row['first'], $m) === 1) {
        $severity = $m[1];
        $title = $m[2];
        $state = str_starts_with($row['first'], '- ~~') ? 'closed' : 'open';
    } elseif (preg_match('/^- .*CLOSED BY `([A-Z]\d{1,3}[a-z]?\d?)`.*`(major|minor|nit)` \x{00B7} (.*)$/u', $row['first'], $m) === 1) {
        $closer = $m[1];
        $severity = $m[2];
        $title = $m[3];
        $state = 'closed';
    }

    // The id hashes the title WITHOUT its severity token. A minor-to-major promotion is a decision
    // somebody just took deliberately, and re-identifying the row there would fire the "this row
    // changed, re-triage it" signal on the one change that needs no re-triage.
    //
    // ⛔ THE PROVENANCE FORM IS EXACT, AND THE LOOSE ONE IT REPLACED WAS MEASURABLY WRONG. Until M64
    //    this matched `Filed|Found by|in <id>` anywhere in the body in any of fifteen free-text
    //    shapes, and took the FIRST hit. The maintenance-fan-out row quotes the row it superseded
    //    under a "THE ROW AS FILED FOLLOWS" heading, so the loose form read `M32` out of a QUOTATION
    //    while the row's own first paragraph says M44 filed it. One form, in backticks, is what makes
    //    a quotation distinguishable from a record.
    //
    // ⚠️ `(unattributed)` IS NOT THE SAME AS SILENCE, and the two must not collapse into one null.
    //    An explicit `(unattributed)` is a filer somebody looked for and could not find; a missing
    //    clause is a filer nobody looked for. D5's second clause is a hole in the first case and
    //    simply unevaluated in the second, so `recorded` is carried beside `provenance`.
    $provenance = null;
    $recorded = false;

    if (preg_match('/Filed by `([A-Z]\d{1,3}[a-z]?\d?|\(unattributed\))`/u', $row['body'], $m) === 1) {
        $recorded = true;
        $provenance = $m[1] === '(unattributed)' ? null : $m[1];
    }

    // Liveness is reported here and GATED FOR PRESENCE by tests/Feature/Docs/BacklogProvenanceTest.php
    // since M65, which backfilled the 30 open rows that carried no marker. M64's note here said the
    // marker was deliberately not gated because deciding it is a judgement against the code — the M37
    // triage job — rather than a text edit. That was true while the judgements were unmade; the
    // backfill is the making of them, and the gate now holds the NORMALISATION rather than the
    // judgement. Neither the gate nor this reporter checks that a verdict is CORRECT.
    //
    // ⛔ INLINE CODE SPANS ARE STRIPPED FIRST, AND THAT IS NOT PRECAUTIONARY. scripts/loop.php's
    //    NOT_LIVE_MARKER carries a comment claiming it is "anchored on the bolded literal, never a
    //    substring" — but a bolded literal INSIDE BACKTICKS is still a substring, and a row that
    //    merely names the vocabulary is indistinguishable from one that uses it. M64 filed a row
    //    whose text reads `**Not live**` while the row itself says **Live.**, and it was classified
    //    not-live on the first run. The stripped copy is used for detection ONLY; nothing else reads it.
    $prose = preg_replace('/`[^`]*`/u', '', $row['body']) ?? $row['body'];
    $liveness = null;

    foreach (['**Not live**' => 'not-live', '**Live.**' => 'live', '**Live**' => 'live', '**Latent.**' => 'latent', '**Latent**' => 'latent'] as $marker => $value) {
        if (str_contains($prose, $marker)) {
            $liveness = $value;

            break;
        }
    }

    // ⛔ THE TIER AND AWAITS TOKENS ARE READ POSITION-FREE, FROM THE SAME STRIPPED COPY (M93). The
    //    Filed-by clause sits mid-sentence in four rows and on the id-hashed first line in two, so a
    //    rule anchored on "right after the clause" would be red on arrival. The capture is LOOSE on
    //    purpose: a malformed value comes back as itself, so `pipeline-lint` P7c can refuse it, rather
    //    than vanishing into "untiered", where it would read as a missing tier rather than a wrong one.
    preg_match_all('/\*\*Tier: ([^*]+?)\.\*\*/u', $prose, $tierTokens);
    preg_match_all('/\*\*Awaits D(\d+)\.\*\*/u', $prose, $awaitsTokens);

    // ⛔ AND BOTH TOKENS ARE STRIPPED FROM THE TITLE BEFORE IT IS HASHED, so writing a tier onto a row
    //    whose whole text is one physical line can never re-identify it.
    $title = (string) preg_replace(TOKEN_STRIP, '', $title);

    return [
        'id' => 'R-'.substr(sha1(rtrim($title)), 0, 8),
        'severity' => $severity,
        'title' => rtrim($title),
        'line' => $row['line'],
        'provenance' => $provenance,
        'provenance_recorded' => $recorded,
        'state' => $state,
        'closed_by' => $closer,
        'liveness' => $liveness,
        'tier' => token_value($tierTokens[1] ?? [], ''),
        'awaits' => token_value($awaitsTokens[1] ?? [], 'D'),
        // Whether the row says its tier was moved, so an answered retier it outlived is not a failure (M231).
        'records_retier' => row_records_retier($row['body']),
    ];
}

/**
 * How many consecutive increments D5's second clause asks for — READ OUT OF THE DECISION, never typed.
 *
 * ⛔ A CONSTANT HERE WOULD BE THE DEFECT THIS WHOLE SCRIPT EXISTS TO END. The bar is a user decision
 * recorded in one place; a `const D5_WINDOW = 3` beside it is a second copy that stays 3 after somebody
 * changes the decision to four, and the bar would then be declared met on the old terms. So it is
 * parsed, and an unparseable heading is a CANNOT MEASURE rather than a default.
 */
function d5_window_size(): int
{
    $body = read_tracked_file(DECISIONS);

    if (preg_match('/^### D5 — .*$/m', $body, $m) !== 1) {
        cannot_measure(DECISIONS.' has no `### D5` heading; the exit bar cannot be read.');
    }

    $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];

    if (preg_match('/\b(\d+|'.implode('|', array_keys($words)).')\s+consecutive\b/i', $m[0], $w) !== 1) {
        cannot_measure(DECISIONS.'\'s D5 heading states no "<n> consecutive" clause: '.trim($m[0]));
    }

    $token = strtolower($w[1]);

    return $words[$token] ?? (int) $token;
}

/**
 * D5's exit bar for the M-series, computed rather than argued.
 *
 * ⛔ THE BAR IS READ FROM decisions.md AND NEVER RESTATED HERE. As answered: zero open `major` rows,
 * PLUS three consecutive increments filing no new `major`. D5 recorded that its second clause could
 * not be evaluated at all, because eleven of the twelve `major` bullets did not record which increment
 * filed them and provenance appeared in at least fifteen free-text shapes. M64 normalised the file to
 * one form and backfilled it from history, so the clause is now arithmetic on the tree.
 *
 * ⚠️ WHAT THIS STILL CANNOT DO, said here rather than discovered later. It reports whether a filer is
 * RECORDED, never whether it is CORRECT — a wrong id passes, the same way citation-liveness-lint
 * checks a line is alive and not that it says what the citation claims. And a `major` filed by the
 * CURRENT increment is unknowable until that increment releases, so the window below deliberately ends
 * at the highest RELEASED increment rather than at the one in progress.
 *
 * @param  array<string, mixed>  $backlog
 * @return array<string, mixed>
 */
function derive_d5(array $backlog, int $highestReleased): array
{
    $size = d5_window_size();
    $rows = is_array($backlog['severity_rows'] ?? null) ? $backlog['severity_rows'] : [];
    $majors = array_values(array_filter($rows, static fn (array $r): bool => $r['severity'] === 'major'));

    $window = [];

    for ($n = max(1, $highestReleased - $size + 1); $n <= $highestReleased; $n++) {
        $window['M'.$n] = 0;
    }

    $unattributed = [];

    foreach ($majors as $row) {
        if ($row['provenance'] === null) {
            $unattributed[] = ['line' => $row['line'], 'recorded' => $row['provenance_recorded'], 'title' => $row['title']];

            continue;
        }

        if (array_key_exists($row['provenance'], $window)) {
            $window[$row['provenance']]++;
        }
    }

    $missing = array_values(array_filter($rows, static fn (array $r): bool => $r['provenance_recorded'] === false));
    $openMajor = (int) ($backlog['by_severity']['major'] ?? -1);
    $clause1 = $openMajor === 0;
    $clause2 = $unattributed === [] && array_sum($window) === 0;

    $liveness = ['live' => 0, 'not-live' => 0, 'latent' => 0, 'unmarked' => 0];

    foreach ($rows as $row) {
        if ($row['state'] !== 'open') {
            continue;
        }

        $liveness[$row['liveness'] ?? 'unmarked']++;
    }

    return [
        'clause_1_met' => $clause1,
        'clause_1' => 'zero open `major` rows',
        'open_major' => $openMajor,
        'clause_2_met' => $clause2,
        'clause_2' => $size.' consecutive released increments filing no new `major`',
        'window_size' => $size,
        'window' => $window,
        'majors_total' => count($majors),
        'majors_unattributed' => count($unattributed),
        'unattributed' => $unattributed,
        'bullets_without_a_clause' => count($missing),
        'liveness' => $liveness,
        'met' => $clause1 && $clause2,
        'source' => 'computed from '.BACKLOG.'; the BAR itself is stated in '.DECISIONS.' and is never restated here',
    ];
}

/**
 * The `paths-ignore` set, READ FROM `ci.yml` AND NEVER COPIED (M70).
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
 * @return list<string>|null null when the block cannot be found or is empty
 */
function ci_paths_ignore(): ?array
{
    // ⚠️ NOT `read_tracked_file()`, DELIBERATELY. That helper calls `cannot_measure()` on a missing or
    // empty file, which ABORTS the whole run — so routing this through it would make every number
    // `state.php` derives newly conditional on `ci.yml` being present. A missing workflow makes exactly
    // one measurement impossible, and that is what this returns.
    if (! is_file(CI_WORKFLOW)) {
        return null;
    }

    $body = (string) file_get_contents(CI_WORKFLOW);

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
 * How far a sha is behind the trunk, counted TWICE — raw, and excluding paths that cannot produce a run.
 *
 * ⛔ THE RAW COUNT OVER-REPORTS, AND M42's ROW PREDICTED EXACTLY THIS BEFORE IT WAS MEASURED: *"count
 * only commits that touch a non-ignored path, or the signal cries wolf on every close-out and gets
 * ignored exactly like the number it replaced."* A close-out is four or five commits of tracker,
 * claim, baselines and triage — every one of them inside `ci.yml`'s `paths-ignore`, so none of them
 * can produce a CI run at all, so none of them can invalidate a measurement. Reporting them as
 * "behind" trains the reader to skip the line.
 *
 * ⚠️ BOTH NUMBERS ARE RETURNED AND BOTH ARE PRINTED. Silently swapping one constant for another would
 * leave a reader unable to tell a quiet trunk from a broken parser, and the difference between the two
 * is the only evidence that this function did anything.
 *
 * ⚠️ WHAT IT STILL CANNOT SAY, stated so it is not oversold: a non-ignored commit is one that COULD
 * produce a run, not one that could move a number in the table. A `scripts/`-only change produces a
 * run and cannot shift Pint's file count, PHPStan's `app`/`database`/`routes` scan, Pest, Vitest, axe
 * or E2E. Narrowing further would mean modelling each gate's scope here, which is a second copy of
 * `ci.yml` by another route.
 *
 * @return array{raw: int|null, effective: int|null, reason: string|null, ignored: list<string>|null}
 */
function commits_behind_trunk(?string $sha): array
{
    if ($sha === null) {
        return ['raw' => null, 'effective' => null, 'reason' => 'no sha to count from', 'ignored' => null];
    }

    $range = escapeshellarg($sha.'..origin/main');
    $status = 0;
    $raw = trim(sh('git rev-list --count '.$range.' 2>&1', $status));

    if ($status !== 0 || ! ctype_digit($raw)) {
        return [
            'raw' => null,
            'effective' => null,
            'reason' => 'git could not count from that sha — '.first_line($raw),
            'ignored' => null,
        ];
    }

    $patterns = ci_paths_ignore();

    if ($patterns === null) {
        return [
            'raw' => (int) $raw,
            'effective' => null,
            'reason' => 'could not read a non-empty `paths-ignore` block from '.CI_WORKFLOW,
            'ignored' => null,
        ];
    }

    // `docs/claims/**` is a YAML glob; git's default pathspec does not treat `*` as crossing `/`, so a
    // trailing `/**` becomes a plain directory pathspec, which git already means recursively.
    $excludes = '';

    foreach ($patterns as $pattern) {
        $excludes .= ' '.escapeshellarg(':(exclude)'.preg_replace('#/\*\*$#', '', $pattern));
    }

    $status = 0;
    $effective = trim(sh('git rev-list --count '.$range.' -- . '.$excludes.' 2>&1', $status));

    return [
        'raw' => (int) $raw,
        'effective' => $status === 0 && ctype_digit($effective) ? (int) $effective : null,
        'reason' => $status === 0 && ctype_digit($effective) ? null : 'git refused the exclude pathspec — '.first_line($effective),
        'ignored' => $patterns,
    ];
}

/**
 * @return array<string, mixed>
 */
function derive_baselines(): array
{
    $body = read_tracked_file(BASELINES);
    $line = first_line_matching($body, '/^\*\*Measured from/');

    if ($line === null) {
        return [
            'run_id' => null, 'sha' => null, 'event' => null, 'branch' => null,
            'is_push_on_main' => null, 'commits_behind_main' => null,
            'commits_behind_reason' => 'no provenance line in '.BASELINES,
            'stale' => null, 'source' => BASELINES,
        ];
    }

    $run = preg_match('/runs\/(\d+)/', $line, $m) === 1 ? $m[1] : null;
    $sha = preg_match('/sha `([0-9a-f]{7,40})`/', $line, $m) === 1 ? $m[1] : null;
    $event = null;
    $branch = null;

    if (preg_match('/`(push|schedule|workflow_dispatch|pull_request)` on `([^`]+)`/', $line, $m) === 1) {
        $event = $m[1];
        $branch = $m[2];
    }

    $counted = commits_behind_trunk($sha);
    $behind = $counted['raw'];
    $effective = $counted['effective'];
    $behindReason = $sha === null ? 'no sha in the provenance line' : $counted['reason'];

    // ⛔ STALENESS IS DECIDED ON THE EFFECTIVE COUNT, AND THAT IS THE WHOLE CHANGE (M70). A commit
    //    inside `ci.yml`'s `paths-ignore` produces NO RUN AT ALL, so it cannot have invalidated a
    //    measurement and must not be reported as having done so. The raw count falls back only when
    //    the effective one could not be taken — a missing answer must not read as a clean one.
    $decidingCount = $effective ?? $behind;

    return [
        'run_id' => $run,
        'sha' => $sha,
        'event' => $event,
        'branch' => $branch,
        'is_push_on_main' => $event === null ? null : ($event !== 'pull_request' && $branch === 'main'),
        'commits_behind_main' => $behind,
        'commits_behind_effective' => $effective,
        'commits_behind_reason' => $behindReason,
        'paths_ignored' => $counted['ignored'],
        'stale' => $decidingCount === null ? null : $decidingCount > 0,
        'source' => BASELINES.', generated by scripts/gate-baselines.php',
    ];
}

/**
 * @return array<string, mixed>
 */
function derive_triage(): array
{
    $line = first_line_matching(read_tracked_file(TRIAGE), '/^\*\*Measured /');
    $sha = $line !== null && preg_match('/at `([0-9a-f]{7,40})`/', $line, $m) === 1 ? $m[1] : null;

    // ⛔ THE IDENTICAL BARE-COUNT DEFECT LIVED HERE TOO, TWENTY LINES FROM THE OTHER ONE (M70). Fixing
    //    only the baselines half would have left a knowingly-wrong twin in the same file — and this one
    //    over-reports harder, because a close-out regenerates `docs/backlog-triage.md` itself and that
    //    commit is inside `paths-ignore`, so the file was counted as stale by its own regeneration.
    $counted = commits_behind_trunk($sha);

    return [
        'sha' => $sha,
        'commits_behind_main' => $counted['raw'],
        'commits_behind_effective' => $counted['effective'],
        'note' => 'generated by scripts/backlog-triage.php from the tree at that sha — regenerate it rather than editing it',
        'source' => TRIAGE,
    ];
}

/**
 * @return list<string>
 */
/**
 * The one ordered line, and how far behind the trunk it has fallen.
 *
 * ⚠️ THIS READS THE PROVENANCE LINE, IT DOES NOT INVOKE THE GENERATOR. `scripts/pipeline.php` shells
 * `backlog-triage.php --json`, which shells this file — so calling it here would be a cycle. The
 * staleness question is answerable from the file's own banner, exactly as it is for the triage.
 *
 * @return array<string, mixed>
 */
function derive_pipeline(): array
{
    $line = first_line_matching(read_tracked_file(PIPELINE), '/^\*\*Measured /');
    $sha = $line !== null && preg_match('/at `([0-9a-f]{7,40})`/', $line, $m) === 1 ? $m[1] : null;
    $rows = $line !== null && preg_match('/\*\*(\d+) row\(s\)\*\*/', $line, $r) === 1 ? (int) $r[1] : null;
    $held = $line !== null && preg_match('/(\d+) held/', $line, $h) === 1 ? (int) $h[1] : null;

    $counted = commits_behind_trunk($sha);

    return [
        'sha' => $sha,
        'rows' => $rows,
        'held' => $held,
        'commits_behind_main' => $counted['raw'],
        'commits_behind_effective' => $counted['effective'],
        'note' => 'generated by scripts/pipeline.php — regenerate it rather than editing it; a held row is '
            .'unscheduled, not invisible, and is counted here',
        'source' => PIPELINE,
    ];
}

/**
 * The before-testing gate, and the pointer to the next work — READ OUT OF THE GENERATED LINE (M93).
 *
 * ⛔ THIS NEVER REFUSES, AND THAT IS LOAD-BEARING RATHER THAN LENIENT. `scripts/pipeline.php` shells
 * `backlog-triage.php --json`, which shells THIS FILE. A reader that exited 2 on a missing gate line
 * would therefore stop the generator from ever writing the line it is waiting for. A document generated
 * before the gate existed yields nulls and a reason, exactly as `derive_pipeline()` does for a missing
 * banner, and every consumer prints the reason rather than a confident zero.
 *
 * ⚠️ AND IT IS NEVER A --check FAILURE. Standing Rule 5: the user's testing never gates development. The
 * gate says when the app is ready for a testing server; it does not stop a merge.
 *
 * @return array<string, mixed>
 */
function derive_testing_gate(): array
{
    $body = read_tracked_file(PIPELINE);
    $line = first_line_matching($body, '/^\*\*Testing gate:\*\* /u');
    $out = [
        'tiers' => TIERS,
        'tier' => TIERS[0],
        'open' => null,
        'total' => null,
        'waiting' => null,
        'held' => null,
        'waiting_ids' => [],
        'next' => parse_next_section([]),
        // ⛔ NULL, NOT FALSE, AND THE DIFFERENCE IS THE WHOLE GUARD (M99). `false` would mean "measured,
        //    and not yet sent"; `null` means "could not measure", which happens against a pipeline
        //    document written before this line existed. The imperative below fires only on an explicit
        //    `false`, so an unmeasurable gate is silent rather than ordering a duplicate notification —
        //    which is the defect being fixed, and it would be absurd to reintroduce it as the fallback.
        'notified' => null,
        'notified_by' => null,
        'reason' => null,
        'source' => PIPELINE.', its Testing gate and Next sections',
    ];

    if ($line === null
        || preg_match('/^\*\*Testing gate:\*\* ([a-z-]+) — (\d+) open of (\d+) · (\d+) waiting on you · (\d+) held/u', $line, $m) !== 1) {
        $out['reason'] = PIPELINE.' carries no parseable Testing gate line — regenerate it with scripts/pipeline.php';

        return $out;
    }

    $out['tier'] = $m[1];
    $out['open'] = (int) $m[2];
    $out['total'] = (int) $m[3];
    $out['waiting'] = (int) $m[4];
    $out['held'] = (int) $m[5];

    $waiting = first_line_matching($body, '/^Waiting on you: /u');

    if ($waiting !== null && preg_match_all('/`(D\d+)`/', $waiting, $w) > 0) {
        $out['waiting_ids'] = $w[1];
    }

    // ⛔ THE ONE FACT THAT STOPS THE ZERO SENTENCE FIRING FOREVER (M99). The gate's zero is an EVENT,
    //    and this function is the only place a consumer could learn that the event has already been
    //    handled — it derives the whole gate by regex over this document and never walks the corpus,
    //    so `scripts/pipeline.php` publishes the answer and this reads it back. An unrecognised or
    //    absent line leaves `notified` null, and a null never orders anything.
    $notified = first_line_matching($body, '/^Notified: /u');

    if ($notified !== null && preg_match('/^Notified: (yes|no)\b/u', $notified, $n) === 1) {
        $out['notified'] = $n[1] === 'yes';
        $out['notified_by'] = $n[1] === 'yes' && preg_match('/^Notified: yes, by (.+?)\. Owed once/u', $notified, $b) === 1
            ? $b[1]
            : null;
    }

    // ⛔ THE CLASS TRAVELS WITH THE ID (M215, `R-98b2d568`). A flat list of ids here is what put blocked rows
    //    under "take work from" in every report and in the hand-off. See scripts/next-section.php.
    $out['next'] = parse_next_section(lines($body));

    return $out;
}

function derive_worktrees(): array
{
    return array_values(array_filter(array_map('trim', explode("\n", sh('git worktree list 2>&1')))));
}

// ── prose, scanned only to report where it disagrees ─────────────────────────────────────────────

/**
 * @param  array<string, mixed>  $state
 * @return list<array<string, mixed>>
 */
function scan_declarations(array $state): array
{
    $found = [];

    foreach (array_merge([TRACKER, IMPERATIVES], array_values(CLAIM_FILES)) as $path) {
        if (! is_file($path)) {
            continue;
        }

        foreach (lines((string) file_get_contents($path)) as $i => $line) {
            if (stripos($line, 'next free') === false) {
                continue;
            }

            foreach (claimed_values($line) as $claim) {
                $derived = match ($claim['kind']) {
                    'adr' => (string) $state['adr']['next_free'],
                    'migration' => (string) $state['migration']['next_free'],
                    default => 'M'.$state['increment']['next_free'],
                };

                $found[] = [
                    'file' => $path,
                    'line' => $i + 1,
                    'kind' => $claim['kind'],
                    'claimed' => $claim['value'],
                    'derived' => $derived,
                    'agrees' => $claim['value'] === $derived,
                    'writable_by_lane_a' => in_array($path, LANE_A_WRITABLE, true),
                ];
            }
        }
    }

    return $found;
}

/**
 * @param  list<array<string, mixed>>  $declarations
 * @return array<string, array{literals: int, disagreeing: int}>
 */
function summarise_declarations(array $declarations): array
{
    $summary = [];

    foreach ($declarations as $declaration) {
        $file = (string) $declaration['file'];
        $summary[$file] ??= ['literals' => 0, 'disagreeing' => 0];
        $summary[$file]['literals']++;
        $summary[$file]['disagreeing'] += $declaration['agrees'] === false ? 1 : 0;
    }

    return $summary;
}

/**
 * Every namespace-shaped literal sitting on a line that also says "next free".
 *
 * @return list<array{kind: string, value: string}>
 */
function claimed_values(string $line): array
{
    $out = [];

    if (preg_match_all('/\b(\d{4}_\d{2}_\d{2}_\d{6})\b/', $line, $m) !== false) {
        foreach ($m[1] as $value) {
            $out[] = ['kind' => 'migration', 'value' => $value];
        }
    }

    if (preg_match_all('/\bM(\d{1,3})\b/', $line, $m) !== false) {
        foreach ($m[1] as $value) {
            $out[] = ['kind' => 'increment', 'value' => 'M'.$value];
        }
    }

    if (stripos($line, 'adr') !== false && preg_match_all('/`(\d{4})`/', $line, $m) !== false) {
        foreach ($m[1] as $value) {
            $out[] = ['kind' => 'adr', 'value' => $value];
        }
    }

    return $out;
}

/**
 * ⛔ THE CHECK IS STRUCTURAL, NOT TEXTUAL, AND THE REASON IS THE ONE M41 PAID FOR. Inside PROGRESS.md a
 * live declaration and a dated quotation of a past one are TEXTUALLY IDENTICAL — the constitution's own
 * forward claim and a RELEASED bullet recording what was true two months ago differ only in which is
 * still true. A mention is indistinguishable from a declaration unless the FORM is constrained, so this
 * gates only the two places where the form IS constrained by structure: a claim file's Status block, and
 * the tracker's hand-off lines. Everything else is reported and never gated.
 *
 * @param  array<string, mixed>  $state
 * @return array<string, mixed>
 */
function run_check(array $state): array
{
    $failures = [];
    $warnings = [];
    $expected = [
        'next' => 'M'.$state['increment']['next_free'],
        'adr' => (string) $state['adr']['next_free'],
        'migration' => (string) $state['migration']['next_free'],
    ];

    foreach (lines(read_tracked_file(TRACKER)) as $i => $line) {
        if (preg_match('/^\*\*LANE ([AB]) NEXT PROMPT/', $line, $lane) !== 1) {
            continue;
        }

        if (preg_match(HANDOFF_STATE_MARKER, $line, $m) !== 1) {
            $warnings[] = sprintf(
                '%s:%d — lane %s\'s hand-off is hand-written: it carries no `[state …]` block, so nothing '.
                'about it can be checked. Regenerate it with scripts/next.php.',
                TRACKER, $i + 1, $lane[1],
            );

            continue;
        }

        foreach (parse_state_marker($m[2]) as $key => $value) {
            if (! isset($expected[$key])) {
                $failures[] = sprintf('%s:%d — unknown key `%s` in the state block', TRACKER, $i + 1, $key);

                continue;
            }

            if ($value !== $expected[$key]) {
                $failures[] = sprintf(
                    '%s:%d — the state block says %s=%s; the tree says %s',
                    TRACKER, $i + 1, $key, $value, $expected[$key],
                );
            }
        }

        foreach (array_diff(array_keys($expected), array_keys(parse_state_marker($m[2]))) as $missing) {
            $failures[] = sprintf('%s:%d — the state block omits `%s`', TRACKER, $i + 1, $missing);
        }
    }

    // CLAUDE.md carries no namespace literal at all, by contract: it is the imperative layer and every
    // number in it would be a copy. Its merge-blocking twin is R8 in scripts/tracker-lint.php.
    if (is_file(IMPERATIVES)) {
        foreach (lines((string) file_get_contents(IMPERATIVES)) as $i => $line) {
            if (preg_match('/\b\d{4}_\d{2}_\d{2}_\d{6}\b|\bM\d{1,3}\b|§D\d+/u', $line) === 1) {
                $failures[] = IMPERATIVES.':'.($i + 1).' carries a namespace literal; it is a pointer file';
            }
        }
    }

    // An answered retier that never reached the row it names (M231, `R-f6eab58d`). An id no row carries is
    // listed by render_retiers() and never fails: a struck row and a reworded one look the same from here.
    foreach ($state['retiers']['failures'] as $message) {
        $failures[] = DECISIONS.' — '.$message;
    }

    return ['failures' => $failures, 'warnings' => $warnings];
}

/**
 * @return array<string, string>
 */
function parse_state_marker(string $body): array
{
    $out = [];

    foreach (preg_split('/\s+/', trim($body)) ?: [] as $pair) {
        if ($pair !== '' && str_contains($pair, '=')) {
            [$key, $value] = explode('=', $pair, 2);
            $out[$key] = $value;
        }
    }

    return $out;
}

// ── rendering ────────────────────────────────────────────────────────────────────────────────────

/**
 * @param  array<string, mixed>  $state
 */
function render(array $state): void
{
    section('Increment');
    info('highest released', 'M'.$state['increment']['highest_released']);
    info('highest held', $state['increment']['highest_held'] === null ? 'none' : 'M'.$state['increment']['highest_held'].
        '  ('.count(array_filter($state['increment']['held'], static fn (array $c): bool => $c['kind'] === 'held')).' held)');

    if ($state['increment']['highest_active'] !== null) {
        info('active claim', 'M'.$state['increment']['highest_active']);
    }

    info('next free', 'M'.$state['increment']['next_free']);
    info('derived from', (string) $state['increment']['source']);
    info('numbered RELEASED headings', (string) $state['increment']['headings_numbered']);

    if ($state['increment']['sources_agree'] === true) {
        pass('merged pull-request titles agree independently (max M'.$state['increment']['remote_max'].')');
    } elseif ($state['increment']['sources_agree'] === false) {
        fail('merged pull-request titles top out at M'.$state['increment']['remote_max'].' — the sources disagree.');
        note('A mis-truncated RELEASED scan fails SILENTLY, by returning a LOWER maximum.');
    } else {
        warn('no independent cross-check: '.(string) $state['increment']['remote_reason']);
    }

    foreach ($state['increment']['headings_unnumbered'] as $heading) {
        note('release with no number (correct, not a parse failure): '.$heading);
    }

    section('Namespaces');
    info('next free ADR', $state['adr']['next_free'].'  (highest '.$state['adr']['highest'].', '.$state['adr']['count'].' files'
        .($state['adr']['held_highest'] === null ? '' : '; held '.$state['adr']['held_highest'].' on '.$state['adr']['held_branch']).')');
    if ($state['adr']['reserved'] !== []) {
        note('reserved, NOT free: '.implode(', ', $state['adr']['reserved']).' — '.$state['adr']['reserved_note']);
    }
    info('next free migration prefix', (string) $state['migration']['next_free'].($state['migration']['held_highest'] === null
        ? '' : '  (held '.$state['migration']['held_highest'].' on '.$state['migration']['held_branch'].')'));
    info('held branches read', count($state['held_trees']['read']).' of '.(count($state['held_trees']['read']) + count($state['held_trees']['unread'])));

    if ($state['held_trees']['unread'] !== []) {
        warn(count($state['held_trees']['unread']).' held branch(es) not read: '.implode(', ', $state['held_trees']['unread']));
        note('`git fetch` and run again: a migration or ADR a held branch already takes may be named free above.');
    }
    info('next free exceptions entry', (string) ($state['exceptions']['next_free'] ?? 'NOT FOUND — '.$state['exceptions']['reason']));
    info('migrations', $state['migration']['files'].' files, '.$state['migration']['unique_prefixes'].' unique prefixes');

    if ($state['migration']['duplicate_prefixes'] !== []) {
        warn(count($state['migration']['duplicate_prefixes']).' duplicate prefix(es): '.implode(', ', $state['migration']['duplicate_prefixes']));
        note((string) $state['migration']['duplicate_note']);
    }

    section('Claims');

    foreach (['a', 'b'] as $lane) {
        info('lane-'.$lane, (string) ($state['claims']['lane_'.$lane]['status'] ?? $state['claims']['lane_'.$lane]['reason']));
    }

    info('worktrees', "\n".indent(implode("\n", $state['worktrees'])));

    section('Queue');
    info('open backlog rows', $state['backlog']['open'].'  ('.$state['backlog']['by_severity']['major'].' major, '.
                              $state['backlog']['by_severity']['minor'].' minor, '.$state['backlog']['by_severity']['nit'].' nit)');
    info('open decisions', $state['decisions']['open'] === [] ? '(none)' : count($state['decisions']['open']).', by tier');

    foreach (decisions_by_tier($state['decisions']['open_rows'] ?? []) as $tier => $ids) {
        note($tier.' — '.implode(', ', $ids));
    }

    info('answered decisions', implode(', ', $state['decisions']['answered']));

    info('severity bullets, ever', $state['backlog']['severity_bullets'].'  ('.$state['backlog']['ever_by_severity']['major'].' major, '.
                                   $state['backlog']['ever_by_severity']['minor'].' minor, '.$state['backlog']['ever_by_severity']['nit'].' nit) — open and closed');

    if ($state['pipeline']['sha'] === null) {
        warn('pipeline', PIPELINE.' carries no provenance line. It is the single queue, so a missing '
            .'banner means the count below is not the tree.');
    } else {
        info('pipeline', sprintf(
            '%d row(s), %d held — %s, %s',
            (int) $state['pipeline']['rows'],
            (int) $state['pipeline']['held'],
            substr((string) $state['pipeline']['sha'], 0, 7),
            $state['pipeline']['commits_behind_effective'] === null
                ? $state['pipeline']['commits_behind_main'].' commits behind main (raw)'
                : $state['pipeline']['commits_behind_effective'].' commit(s) behind main that could produce '
                  .'a CI run, of '.$state['pipeline']['commits_behind_main'].' raw'
        ));
        note((string) $state['pipeline']['note']);
    }

    if ($state['triage']['commits_behind_main'] !== null) {
        info('triage census', $state['triage']['sha'].', '.
            ($state['triage']['commits_behind_effective'] === null
                ? $state['triage']['commits_behind_main'].' commits behind main (raw — the exclude pathspec failed)'
                : $state['triage']['commits_behind_effective'].' commits behind main that could produce a CI run, of '.
                  $state['triage']['commits_behind_main'].' raw'));
        note((string) $state['triage']['note']);
    } else {
        // ⛔ THIS else IS THE POINT OF THE BLOCK, AND IT WAS MISSING (M65). The baselines report a
        //    few lines below warns when its sha will not resolve; this one printed NOTHING AT ALL,
        //    so a triage file naming a sha that is not on the trunk — a branch commit, a squashed
        //    one, a typo — was indistinguishable from a healthy file in the human report. Same
        //    measurement, and one of the two was silent about failing to make it.
        warn('triage staleness not measurable — '.TRIAGE.' names no sha, or names one that is not on '.
             'origin/main. Regenerate it with scripts/backlog-triage.php after a fetch.');
    }

    render_testing_gate($state['testing_gate']);
    render_d5($state['d5']);
    render_retiers($state['retiers']);

    section('Gate baselines');

    // Both counts, always, and never one in place of the other: the difference between them is the
    // only evidence the exclude pathspec did anything, and a reader who sees a single number cannot
    // tell a quiet trunk from a parser that harvested nothing (M70).
    $rawBehind = $state['baselines']['commits_behind_main'];
    $effectiveBehind = $state['baselines']['commits_behind_effective'];
    $counts = $effectiveBehind === null
        ? $rawBehind.' raw (could not exclude '.CI_WORKFLOW."'s paths-ignore)"
        : $effectiveBehind.' that could produce a CI run, of '.$rawBehind.' raw';

    if ($state['baselines']['stale'] === true) {
        warn('measured at '.$state['baselines']['sha'].', '.$counts.
             ' — regenerate it from a post-merge run');
    } elseif ($state['baselines']['stale'] === false) {
        if ((int) $rawBehind > 0) {
            pass('measured at '.$state['baselines']['sha'].' — '.$counts.', so nothing since it could have');
            note('A commit inside '.CI_WORKFLOW."'s `paths-ignore` produces NO RUN AT ALL, so it cannot");
            note('have invalidated this measurement. A close-out is four or five such commits, which is');
            note('why the raw count cried wolf on every one of them and taught the reader to skip it.');
        } else {
            pass('measured at the head of origin/main');
        }
    } else {
        warn('staleness not measurable: '.(string) $state['baselines']['commits_behind_reason']);
    }

    if ($state['baselines']['paths_ignored'] !== null) {
        info('paths-ignore, read from '.CI_WORKFLOW, implode(' · ', $state['baselines']['paths_ignored']));
    }

    info('run', (string) ($state['baselines']['run_id'] ?? 'NOT FOUND'));
    info('push on main', $state['baselines']['is_push_on_main'] === true
        ? 'yes'
        : 'NO — a branch run measures a proposal, not the trunk');

    section('Declarations in prose (advisory — never gated)');

    foreach ($state['declaration_summary'] as $file => $counts) {
        info($file, $counts['literals'].' literal(s), '.$counts['disagreeing'].' disagreeing with the tree');
    }

    note('These are NOT failures. Most sit inside dated RELEASED bullets and are correct AS HISTORY —');
    note('a dated record is not a stale forward claim, and rewriting one would falsify the log. This');
    note('scan cannot tell a declaration from a quotation of one, which is why nothing here is gated.');

    section('Result');

    foreach ($state['check']['warnings'] as $message) {
        warn((string) $message);
    }

    if ($state['check']['failures'] === []) {
        fwrite(STDOUT, "state: OK — every gated declaration agrees with the tree.\n");

        return;
    }

    foreach ($state['check']['failures'] as $message) {
        fail((string) $message);
    }

    fwrite(STDERR, 'state: '.count($state['check']['failures'])." live declaration(s) disagree with the tree.\n");
}

// ── helpers ──────────────────────────────────────────────────────────────────────────────────────

function section(string $title): void
{
    fwrite(STDOUT, "\n== {$title} ".str_repeat('=', max(0, 74 - strlen($title)))."\n");
}

/**
 * ⚠️ PRINTED, NEVER GATED — Standing Rule 5. Held rows and questions waiting on the user are shown beside
 * the count and do not block it: both are the user's to move, not work an increment can take.
 *
 * @param  array<string, mixed>  $gate
 */
function render_testing_gate(array $gate): void
{
    section('Testing gate');

    if ($gate['open'] === null) {
        warn('not measurable — '.(string) $gate['reason']);

        return;
    }

    info((string) $gate['tier'], sprintf(
        '%d open of %d · %d waiting on you · %d held',
        $gate['open'],
        $gate['total'],
        $gate['waiting'],
        $gate['held']
    ));

    if ($gate['waiting_ids'] !== []) {
        info('waiting on you', implode(', ', $gate['waiting_ids']).' — answered on the Decision Board');
    }

    foreach (next_section_rows($gate['next']) as $label => $value) {
        info($label, $value);
    }

    $unreadable = next_section_unreadable($gate['next']);

    if ($unreadable !== null) {
        warn($unreadable);
    }

    // ⛔ KEYED ON THE NOTIFIED FACT, NOT ON THE ZERO ALONE (M99). This is an IMPERATIVE — it tells the
    //    reader to send something now — and it used to fire on every run from the moment the tier
    //    emptied, four increments and counting after M95 actually sent it. The obligation is owed once,
    //    by one session; a sentence that repeats it is not a reminder, it is an instruction to send the
    //    user a duplicate. `$gate['notified']` is null when it could not be measured, and a null is
    //    deliberately silent here: see derive_testing_gate().
    if ($gate['open'] === 0 && ($gate['notified'] ?? null) === false) {
        note('ZERO open before-testing rows: the app is ready for the testing server. The session that closed');
        note('the last one owes the user the push notification and the Testing Server Checklist (CLAUDE.md).');
    }

    if ($gate['open'] === 0 && ($gate['notified'] ?? null) === true) {
        info('testing-server notice', 'already sent'
            .(($gate['notified_by'] ?? null) === null ? '' : ' — '.$gate['notified_by'])
            .'. Owed once; do not send it again.');
    }
}

/**
 * ⛔ THIS PRINTS THE ARITHMETIC AND NOT A VERDICT ON WHETHER TO STOP. D5's own warning is that a bar
 * which cannot be measured gets declared met by whoever wants to stop; a bar that CAN be measured is
 * still a decision to take with the user, not a thing a script announces. So the two clauses are
 * reported, the window is printed increment by increment so the reader can see what it is made of, and
 * any `major` with no filer is named as a HOLE rather than counted as a pass.
 *
 * @param  array<string, mixed>  $d5
 */
function render_d5(array $d5): void
{
    section('Series exit — D5 (ended by D12)');

    info('clause 1', ($d5['clause_1_met'] ? 'MET' : 'not met').' — '.$d5['clause_1'].
        ' ('.$d5['open_major'].' open)');
    info('clause 2', ($d5['clause_2_met'] ? 'MET' : 'not met').' — '.$d5['clause_2']);

    $window = [];

    foreach ($d5['window'] as $increment => $filed) {
        $window[] = $increment.'='.$filed;
    }

    info('majors filed, per increment', implode('  ', $window).'   (of '.$d5['majors_total'].' `major` bullets ever)');

    if ($d5['majors_unattributed'] > 0) {
        warn($d5['majors_unattributed'].' `major` bullet(s) record no filer, so clause 2 has a HOLE — '.
             'an unknown filer cannot be shown NOT to be one of the increments in the window');

        foreach ($d5['unattributed'] as $row) {
            note('line '.$row['line'].($row['recorded'] ? ' — explicitly `(unattributed)`' : ' — NO clause at all').': '.
                 mb_substr((string) $row['title'], 0, 70));
        }
    }

    if ($d5['bullets_without_a_clause'] > 0) {
        warn($d5['bullets_without_a_clause'].' severity bullet(s) carry no provenance clause at all');
    }

    $liveness = $d5['liveness'];
    info('liveness on open rows', 'live='.$liveness['live'].'  latent='.$liveness['latent'].
        '  not-live='.$liveness['not-live'].'  UNMARKED='.$liveness['unmarked']);
    note('Presence of the marker is GATED (M65) by tests/Feature/Docs/BacklogProvenanceTest.php, so an');
    note('UNMARKED above is a failing test rather than a backlog item. ⛔ What is gated is that a verdict');
    note('is RECORDED, never that it is right — a row marked live whose defect is dead passes everything.');

    // ⛔ THE CONVERSATION THIS BLOCK EXISTED TO PROMPT HAS HAPPENED. D12 was answered B on 2026-09-14: the
    //    series ended and the tiered pipeline succeeds it. The clauses stay printed as history, and the
    //    queue's own exit signal is now the Testing gate above.
    note('D12 ended the series (2026-09-14). These clauses are history; the Testing gate above is the');
    note('signal that replaced them — see D12 in '.DECISIONS.'.');
}

/**
 * Every retier an answered decision commissions, judged against the row it names (M231, `R-f6eab58d`).
 * The parsing and the judgement are in scripts/retier-payload.php, which a test can load; this only feeds it.
 *
 * @param  array<string, mixed>  $backlog
 * @return array{pairs: int, judged: int, failures: list<string>, unresolved: list<string>}
 */
function derive_retiers(array $backlog): array
{
    return judge_retiers(retier_payloads(read_tracked_file(DECISIONS)), $backlog['severity_rows'], TIERS);
}

/**
 * @param  array{pairs: int, judged: int, failures: list<string>, unresolved: list<string>}  $retiers
 */
function render_retiers(array $retiers): void
{
    section('Retiers answered');

    info('payloads read', $retiers['pairs'].' — '.$retiers['judged'].' row(s) judged, '
        .count($retiers['unresolved']).' id(s) resolving to no row');

    if ($retiers['unresolved'] !== []) {
        info('unresolved, never failed', implode(', ', $retiers['unresolved']));
        note("A struck row's id stops resolving, exactly as a reworded open row's does, and nothing on disk");
        note('tells the two apart. Check a new one by hand.');
    }

    if ($retiers['failures'] === []) {
        pass('every answered retier reached the row it names, or the row records why it moved again');

        return;
    }

    foreach ($retiers['failures'] as $message) {
        fail($message);
    }
}

function pass(string $message): void
{
    fwrite(STDOUT, "  [ok]    {$message}\n");
}

function fail(string $message): void
{
    fwrite(STDOUT, "  [FAIL]  {$message}\n");
}

function warn(string $message): void
{
    fwrite(STDOUT, "  [warn]  {$message}\n");
}

function info(string $key, string $value): void
{
    fwrite(STDOUT, sprintf("  %-38s %s\n", $key, $value));
}

function note(string $message): void
{
    fwrite(STDOUT, "          {$message}\n");
}

function indent(string $text): string
{
    return implode("\n", array_map(static fn (string $l): string => '          '.$l, explode("\n", trim($text))));
}

/**
 * @return never
 */
function cannot_measure(string $message)
{
    fwrite(STDERR, "state: CANNOT MEASURE — {$message}\n");
    exit(2);
}

function read_tracked_file(string $path): string
{
    if (! is_file($path)) {
        cannot_measure("{$path} does not exist.");
    }

    $body = (string) file_get_contents($path);

    if (trim($body) === '') {
        cannot_measure("{$path} is empty.");
    }

    return $body;
}

/**
 * @return list<string>
 */
function list_dir(string $path): array
{
    if (! is_dir($path)) {
        cannot_measure("{$path} does not exist.");
    }

    return array_values(array_diff(scandir($path) ?: [], ['.', '..']));
}

function pad4(int $number): string
{
    return str_pad((string) $number, 4, '0', STR_PAD_LEFT);
}

function sh(string $command, ?int &$status = null): string
{
    $output = [];
    exec($command, $output, $status);

    return implode("\n", $output);
}

function show_from_main(string $path): string
{
    return sh('git show '.escapeshellarg('origin/main:'.$path).' 2>&1');
}

function first_line_matching(string $haystack, string $pattern): ?string
{
    foreach (explode("\n", $haystack) as $line) {
        if (preg_match($pattern, $line) === 1) {
            return $line;
        }
    }

    return null;
}

function first_line(string $text): string
{
    $lines = explode("\n", trim($text));

    return trim($lines[0]);
}

/**
 * One token's value: null when absent, the value when present once, and EVERY value joined with a pipe
 * when present more than once. No vocabulary contains a pipe, so a doubled token reaches
 * `scripts/pipeline-lint.php` as an unknown value and is refused there — rather than being resolved,
 * silently, to whichever copy happened to come first.
 *
 * @param  list<string>  $values
 */
function token_value(array $values, string $prefix): ?string
{
    if ($values === []) {
        return null;
    }

    return implode('|', array_map(static fn (string $value): string => $prefix.trim($value), $values));
}

/**
 * Open decision ids grouped by tier, most urgent first, with anything outside the vocabulary last.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, list<string>>
 */
function decisions_by_tier(array $rows): array
{
    $out = array_fill_keys([...TIERS, 'untiered'], []);

    foreach ($rows as $row) {
        $tier = in_array($row['tier'] ?? null, TIERS, true) ? (string) $row['tier'] : 'untiered';
        $out[$tier][] = (string) $row['id'];
    }

    return array_filter($out);
}

/**
 * ⛔ NEVER preg_split ON \R HERE, AND THIS IS MEASURED RATHER THAN CAUTIOUS. Without the /u modifier
 * PCRE's \R matches the single BYTE 0x85 as a Unicode NEL — and 0x85 is the third byte of the UTF-8
 * encoding of ✅ (E2 9C 85), which this corpus is full of. A first draft of this script split
 * docs/claims/lane-a.md into 2,297 lines where the file has 2,273, so every line number it reported
 * after the first check mark was wrong by a growing offset. Both tracker files are asserted CR-free by
 * scripts/tracker-lint.php R5, so explode on a newline is exact and cannot drift.
 *
 * @return list<string>
 */
function lines(string $body): array
{
    return explode("\n", $body);
}
