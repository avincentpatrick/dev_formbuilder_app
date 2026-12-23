<?php

declare(strict_types=1);

/*
 * Pipeline lint (M81 structural, M82 coverage) — the gate over the one ordered line.
 *
 * WHY THIS EXISTS. `scripts/pipeline.php` (M79) made every remaining task visible in one generated
 * line. It could not make an UNQUEUED one impossible, and said so in its own output: "until it lands
 * this file is a floor rather than a census." Five separate realignments have found work that was
 * documented and unscheduled at the same time, and EVERY ONE WAS CAUGHT BY A HUMAN AUDIT. None by a
 * gate. This is the gate.
 *
 * ⛔ IT RUNS ON THE HOST AND MUST NEVER BE `docker exec`ed. Inside the app container
 * RecursiveDirectoryIterator descends the Windows bind mount only partially — controller-gate saw 49
 * of 97 files, M77 pinned 87 of 114 migrations, D17 measured 40 whole test files lost — and a scan
 * that goes blind returns a SHORT LIST rather than an error. Every floor below therefore fails as
 * exit 2, and P5 exists for no other reason.
 *
 * ⛔ WHAT WAS MEASURED BEFORE ANY RULE WAS WRITTEN, because six of the approved design's predicates
 * did not survive contact with the tree. Recorded here rather than in a claim, because the next
 * author will read this file and not that one.
 *
 *   P4   The design said "set equality both directions" against loop.php's held-topic list. That list
 *        is TWELVE KEYWORDS mapping MANY-TO-ONE onto five held rows, so set equality is not a thing
 *        that can be written. What is written below is bidirectional COVERAGE, which catches the same
 *        two failures — a dropped row, and a dropped keyword — and can actually be satisfied.
 *
 *   P3   The one row reading BUILDING named its three obligations in PROSE. A rule requiring it to
 *        cite ids was red on arrival until that cell was corrected, which is the rule working.
 *
 *   P3c  The defect it was designed to catch NO LONGER EXISTS — M79 archived both lane queues — so
 *        the predicate matches nothing on a correct tree. Its only live hit is a QUOTATION of the
 *        defect inside the sentence recording the repair. It is therefore proved from a fixture, and
 *        a rule that fired on the quotation would be the mention-as-declaration failure this
 *        repository has now shipped four times.
 *
 *   P2d  "Absent from the code" is NOT a defect predicate here: documented-and-not-built is a
 *        permanent legitimate state, and 12 of 20 sampled lines were ratified decisions. Absence
 *        alone cannot separate a decision from a debt. The join below is what separates them, and it
 *        needed FIVE terms rather than the three the design named — the two it lacked are the ADR
 *        corpus and THE PIPELINE ITSELF.
 *
 *   P5   The generator's own file floor is 40 against a live scan of 869 — 22x slack, so a walk that
 *        went half-blind in exactly the way the constant's comment cites would sail through it.
 *
 *   P2a  The design said every obligation site carries a marker or an explicit state=n/a. NO SUCH
 *   P2b  ATTRIBUTION EXISTS: every live marker sits at END OF FILE by a deliberate, recorded
 *   P2c  convention, so a marker's position says nothing about what it discharges — and file-scoped
 *   P2e  attribution would have let one marker in docs/PRD.md discharge all fourteen features at
 *        once. The block above the coverage constants records what is built instead, and why.
 *        Measured separately: the design's REPLACEMENT deferral vocabulary matches 114 lines against
 *        the original seven's 25, and its "deferral whose destination phase has closed" predicate —
 *        which it calls worth more than the whole phrase list — has ZERO precision on this tree.
 *
 * ⚠️ EACH COVERAGE REFINEMENT WAS MEASURED AGAINST THE LIVE CORPUS, NOT ONLY AGAINST A FIXTURE, and
 * every one removes exactly one live false positive. Deleting P2b's narration guard takes the section
 * count 23 -> 24; deleting P2c's quotation arm takes the deferral count 8 -> 9; deleting its negative
 * lookahead does the same. Two more were caught only by the digest, with the count unchanged: an
 * identity keyed on heading text rather than feature number, and one that stops stripping a section
 * number. That last pair is the whole argument for pinning a digest as well as a count.
 *
 * ⚠️ AND THE DECLARATION SET FOR P2d IS FOUR THINGS, NOT ONE. Measured on the column this rule exists
 * for: its occurrences are a property docblock, a fillable entry, a cast entry, a docblock stating it
 * has no writer, two schema lines and a test's column inventory. NOT ONE IS A USE. A first pass
 * counting only schema files as declarations found 7 dormant columns; the corrected set finds 41.
 * Under-collecting is the BLIND direction and it reports green.
 *
 *   P7   (M93) The tier rules. The approved design pinned P7a's untiered residue as a DIGEST, like P2's;
 *        that is impossible to reproduce in a fixture of synthetic rows, so `M93` shipped a one-way COUNT
 *        of 158 — and `M94` tiered every one of those rows and deleted it, so no class has an allowance. And
 *        P7b parses the decisions file ITSELF: the generator's decision rows come from state.php's
 *        parse of the same file, and comparing them with the generator's own copy of that parse would
 *        compare a thing with itself and pass for free.
 *
 * Usage:
 *   php scripts/pipeline-lint.php            # all rules, failures only
 *   php scripts/pipeline-lint.php --verbose  # print every measurement, not only the failures
 *
 * Exit 0 = clean. Exit 1 = a rule failed. Exit 2 = could not measure — NEVER a silent skip.
 */

chdir(dirname(__DIR__));

const PIPELINE = 'docs/pipeline.md';
const TRACKER = 'PROGRESS.md';
const IMPERATIVES = 'CLAUDE.md';
const LOOP = 'scripts/loop.php';
const BACKLOG = 'docs/feature-backlog.md';
const DECISIONS = 'docs/claims/decisions.md';
const DICTIONARY_HEADER = '| Column | Type | Nullable | Default | PII? | Description |';

/**
 * The generator, resolved through a seam so a control can stand a stub in its place.
 *
 * This is `scripts/mutate.php`'s own device for the container runtime, and it is the reason the
 * controls for this gate need no directory of their own: a fixture supplies a document, and every
 * rule below reads a document plus a handful of NAMED files.
 */
const GENERATOR_ENV = 'PIPELINE_LINT_GENERATOR';

/**
 * Floors, every one measured on the tree this gate was written against rather than chosen.
 *
 * Live figures at the time of writing: 869 files reached by the generator, 129 rows in the line, 5
 * held, 9 plan markers, 7 roadmap rows, 2 dictionary documents, 39 column tables, 556 column rows,
 * 814 files in the app corpus. These sit below those so ordinary editing does not trip them, and far
 * enough above zero that a scan which has gone blind fails LOUDLY instead of reporting a short list.
 */
const MIN_GENERATOR_FILES = 600;

const MIN_ROWS = 90;

// Lowered from 5 by `M127` (2026-10-03, user-approved in chat). The floor had sat AT the live count rather
// than below it, so the first held row the user released — OCR, under `D72` — read as a blind scan. Four
// remain; three keeps the floor one below the live count, as every other floor here sits.
const MIN_HELD_ROWS = 3;

const MIN_PLAN_ROWS = 8;

const MIN_ROADMAP_ROWS = 7;

const MIN_DICTIONARY_DOCUMENTS = 2;

const MIN_COLUMN_TABLES = 30;

const MIN_COLUMN_ROWS = 450;

const MIN_APP_FILES = 600;

/**
 * ═══ THE COVERAGE RULES (M82) — P2a, P2b, P2c, P2e ═══════════════════════════════════════════════
 *
 * ⛔ THE APPROVED DESIGN'S DISCHARGE MECHANISM DOES NOT EXIST, AND EVERY CONSTANT BELOW IS SHAPED BY
 * THAT. All four rules were specified as "every obligation site carries a marker or an explicit
 * state=n/a", with M81's own correction prescribing attribution by NEAREST PRECEDING HEADING.
 * Measured before a line was written: all nine live markers sit at END OF FILE, under a comment in
 * each file saying that placement is deliberate — "a marker inserted mid-document shifts every line
 * beneath it, and this repository cites documents as path:N". So the nearest preceding heading of a
 * marker is whichever section happens to be LAST, and position carries no information at all. The
 * four sections that appeared discharged under that attribution were discharged by coincidence of
 * file layout.
 *
 * ⛔ AND FILE-SCOPED ATTRIBUTION, THE OBVIOUS REPAIR, IS SELF-DEFEATING. Under it one marker anywhere
 * in docs/PRD.md discharges all fourteen feature sections at once — and the increment that wrote
 * these rules had to add a marker there, because the residue itself becomes a row. The rule would
 * have been satisfied by the commit that filed the work it was measuring.
 *
 * SO THESE RULES DO NOT CLAIM TO KNOW WHETHER A SITE IS QUEUED. They claim the SET OF OBLIGATION
 * SITES IS UNCHANGED: a new PRD feature, a new Out-of-Scope section or a new "still unbuilt" sentence
 * cannot reach the trunk without an author either queuing it or deliberately moving a constant. That
 * is tracker-lint's EXPECTED_CROSS_FILE_NEXT_SESSION pattern, whose own comment records that it
 * shipped pinning a KNOWN-BAD state because asserting the good one would have been red on arrival —
 * here the good state is 131 undischarged sites away, which is the M40 gate that can never merge.
 *
 * ⚠️ A GATE WHOSE EXPECTATION AN INCREMENT INVALIDATES MUST BE UPDATED BY THAT INCREMENT, or main
 * merges red. Disposition a site and you lower the constant in the same commit; that is the point.
 *
 * ✅ M190: P2b AND P2c NOW DISCHARGE, AND NOT BY A MARKER. Everything above stays true of markers.
 * What M82 could not find was a discharge that needs no attribution, and the corpus
 * already had one: the PRD's end-of-line italic parenthetical, which records an outcome AT THE LINE IT
 * IS ABOUT. So every item of a P2b section and every P2c sentence now ends in one of three words —
 * Built, Queued (naming a row the line holds), Not planned — and a site carrying none is a failure,
 * not a constant to move. The pins stay: they still catch a site set that changed underneath.
 *
 * ✅ M191: AND SO DO P2a AND P2e. Every acceptance criterion ends in the same three words, and every
 * feature's `**Phase:**` line — the line directly under its heading — ends in the word its criteria
 * roll up to. Nothing in the four corpora is pinned as undischarged any more.
 *
 * ⛔ EACH CORPUS PINS A DIGEST AS WELL AS A COUNT, AND THE DIGEST IS THE HALF THAT EARNS ITS KEEP. A
 * count alone is blind to a SWAP — remove one site, add another — which is exactly the shape
 * tracker-surgery.php exists for: a deleted block is simply a smaller file, and this repository has
 * shipped that reading twice. The digest is taken over LINE-NUMBER-FREE identities, so ordinary prose
 * editing and the line shifts a marker causes leave it alone, while an addition, a removal or a move
 * between files does not. Run with --verbose to see the sites it is taken over.
 */

/** P2a — the PRD's feature headings. Floor first: a blind scan must refuse, not report a change. */
const MIN_FEATURE_SITES = 10;

const EXPECTED_FEATURE_SITES = 14;

const DIGEST_FEATURE_SITES = '04021df8ddc03536';

/**
 * P2b — sections that DECLARE a disposition.
 *
 * ⚠️ THE PREDICATE SEPARATES A HEADING THAT NAMES ITS DISPOSITION FROM ONE THAT NARRATES SOMEBODY
 * ELSE'S, AND IT WAS MEASURED INTO THAT SHAPE. A plain substring test over headings collected
 * "Import Target: an Existing Form's Draft (resolving the deferred question)" — a section RESOLVING a
 * deferral, read as one declaring it, which is the mention-versus-declaration trap for the fifth time
 * in this repository. The canonical section names are unambiguous and always count; the bare word
 * "deferred" counts only where it is used as a NAME (capitalised) or opens the parenthetical that
 * qualifies the section, and not where it sits inside a phrase describing something else.
 */
const MIN_DISPOSITION_SECTIONS = 16;

const EXPECTED_DISPOSITION_SECTIONS = 23;

const DIGEST_DISPOSITION_SECTIONS = 'd5dc9f0538d3c191';

/**
 * P2c — the deferral-phrase vocabulary.
 *
 * ⛔ THIS ARM IS BOOKKEEPING, NOT DISCOVERY, AND IT SAYS SO HERE SO NOBODY SELLS IT AS PREVENTION.
 * Measured across two independent passes: PRECISION 5% (twenty hits yielded one genuine unscheduled
 * obligation) and RECALL ~2% (zero of fifty-four sweep findings is reachable by any phrase). It is
 * kept for disposition hygiene and for the stale sentences it surfaces — documents still calling
 * built things unbuilt — and for nothing more.
 *
 * ⛔ EVERY PHRASE IS ANCHORED TO A LINE THAT EXISTS TODAY, WHICH IS WHY THREE OF THE ORIGINAL SEVEN
 * ARE ABSENT. "not implemented" matches NOTHING (and is worse than dead: the one line it was written
 * for reads "not yet implemented", and the intervening word defeats the substring). "deferred to
 * Phase" matches twelve lines and every one is a ratified decision — a thing assigned to a phase is
 * BY DEFINITION scheduled. "Phase 2/3 enhancement" matches two lines in the one file that motivated
 * it: a memorised answer, not a rule. A RULE THAT GOVERNS NO LINE CANNOT BE REDDENED AND MUST NOT
 * SHIP.
 *
 * ⛔ AND THE DESIGN'S REPLACEMENT LIST IS WORSE THAN WHAT IT REPLACES — measured, not argued. Its six
 * phrases match 114 lines against the original seven's 25; "does not exist|has no writer" alone
 * matches 45, including CLAUDE.md's own "an unpushed claim does not exist" and a line of a GENERATED
 * file. The same measurement retired the design's "a deferral whose destination phase has closed"
 * predicate, which it calls worth more than the whole phrase list: ten lines target a phase the
 * roadmap reads COMPLETE, and all ten are records of a discharge or of a superseded statement.
 */
const DEFERRAL_VOCABULARY = [
    'has not been built' => '/has not been built/i',
    'is not built' => '/is not built\b(?! on| upon| atop| around| against)/i',
    'still unbuilt' => '/still unbuilt/i',
    'remains unbuilt' => '/remains unbuilt/i',
];

const MIN_DEFERRAL_SITES = 4;

// 8 -> 7 by M190: `docs/PRD.md`'s Feature #4 trend bullet called the trends unfinished after H24a built them.
const EXPECTED_DEFERRAL_SITES = 7;

const DIGEST_DEFERRAL_SITES = '6dfe8780e5b59052';

/**
 * P2b and P2c — what a deferral site may say became of it (M190) — and since M191 what a PRD feature
 * (P2a) and acceptance criterion (P2e) may say too. One vocabulary for the four rules, not two.
 *
 * ⛔ A CLOSED VOCABULARY OF THREE, AND `Deferred` IS DELIBERATELY NOT IN IT. At a deferral site
 * "deferred" is the QUESTION — every one of these sites already says something is deferred — and
 * accepting the word would let a site answer itself. P2e used to accept it, as an answer about a
 * promise deferred to a phase; M191 retired that, because a "Deferred" naming no row is precisely the
 * unqueued obligation the line exists to refuse. Each word must name what it rests on after its dash:
 *
 *   Built — <who>          the deferred thing exists now; the document had gone stale
 *   Queued — <ids>         a row in the line carries it; every id in backticks, every one checked
 *   Not planned — <ground> a non-goal the document ratifies, or owed only on a trigger not yet fired
 *
 * ⛔ A QUEUED ID IS JOINED AGAINST THE LINE, which is what keeps a site honest after its row closes:
 * the close-out that takes the row off the line turns this gate red at the site, naming it, until the
 * site says Built. That is P3's own live-and-known join, pointed at prose.
 */
const DISPOSITION_WORDS = ['Built', 'Queued', 'Not planned'];

/**
 * Measured at 114 items over the 23 sections when M190 wrote it. The floor sits well below so ordinary
 * editing does not trip it, and well above zero so an item walk that has gone blind refuses rather
 * than reporting a short list as work dispositioned.
 */
const MIN_DISPOSITION_ITEMS = 80;

/**
 * P2e — the PRD's acceptance criteria, each of which says what became of it (M191).
 *
 * ✅ THE RESIDUE IS GONE. Until M191 eighty-nine of ninety-three criteria carried no disposition, and
 * the residue was PINNED rather than required — a gate red on arrival by 89 is one that gets deleted
 * rather than satisfied (M40) — and itself a row in the line. M191 measured every criterion against
 * the code and wrote the answer at the criterion's own line, so one carrying none is now a failure, as
 * M190 made it for P2b and P2c, and the vocabulary is theirs (`Shipped`, `Partially shipped` and `ADR-`
 * retired with `Deferred`: each let a criterion answer without naming what it rests on).
 *
 * ⛔ THE CORPUS STAYS PINNED, COUNT AND DIGEST, because deleting a criterion is the one change a
 * per-criterion failure cannot see: a promise removed is simply one line fewer to check.
 */
const MIN_ACCEPTANCE_BULLETS = 70;

const EXPECTED_ACCEPTANCE_BULLETS = 93;

const DIGEST_ACCEPTANCE_BULLETS = '4de61aeca03b007b';

/**
 * The closed vocabulary a roadmap Status cell may speak.
 *
 * Closed rather than free text because three cells claimed in-progress work that had finished months
 * earlier and nothing could see it. A cell speaking none of these is a cell nobody can machine-read.
 */
const ROADMAP_VOCABULARY = ['COMPLETE', 'BUILDING', 'Deferred', 'SHIPPED', 'HELD'];

/** The token a roadmap cell uses to claim work is in flight. Only this one owes a citation. */
const ROADMAP_IN_FLIGHT = 'BUILDING';

/**
 * Lines that are GENERATED and therefore cannot go stale, so P3c does not read them.
 *
 * ⚠️ This is a structural exemption, not an allow-list of known offenders. The hand-off line restates
 * the pipeline counts, and would trip a second-queue rule on every run — but it is rewritten from the
 * tree by `scripts/next.php` at every close-out, so it is incapable of the drift the rule exists to
 * catch. An allow-list would have to name the offender; this names the PROPERTY.
 */
const GENERATED_LINE_PREFIXES = ['**LANE A NEXT PROMPT', '**LANE B NEXT PROMPT'];

/**
 * Three struck-through spans on one line, which is what a retired queue looks like.
 *
 * ⛔ THE THRESHOLD IS MEASURED, NOT CHOSEN. M79 derived it: at three it matched EXACTLY the two lane
 * queue lines and nothing else, and at two it also caught a roadmap row. The arrow-chain predicate
 * the design originally specified matched SIXTEEN lines, of which fourteen were legitimate.
 */
const STRUCK_SPAN_THRESHOLD = 3;

/**
 * P8 — a citation of the generated line BY LINE NUMBER (M218, `R-a06e5589`).
 *
 * The lookbehind keeps it to this file: `docs/ocr-pipeline.md:12` or `apps/x/docs/pipeline.md:5` would
 * end in the same characters and are other files. The `docs/` is optional because a bare
 * `pipeline.md:48` is the same citation written shorter.
 */
const QUEUE_LINE_CITATION = '~(?<![\w./-])(?:docs/)?pipeline\.md:\d+~';

/**
 * ═══ THE TIER RULES (M93, P7d added M108, P7f M296) — P7a to P7f ══════════════════════════════
 *
 * The user's priority became a property of every row — a tier, written at the row's point of truth —
 * and an open decision became a row. These rules hold that SHAPE. They prove nothing about whether a
 * tier is RIGHT, exactly as P4 proves a held row is visible and not that it deserves to be held.
 *
 * ⛔ THE VOCABULARY IS A COPY, AND THE COPY IS PINNED. This gate's controls run against a STUB generator
 * that defines no constants, so reading the list out of `scripts/pipeline.php` would refuse in every
 * control. `tests/Feature/Docs/PipelineLintControlsTest.php` asserts this list equals the ones in
 * `scripts/pipeline.php` and `scripts/state.php`, in the same order.
 */
const TIERS = ['before-testing', 'early-testing', 'during-testing', 'before-launch', 'after-launch'];

/**
 * A row id written into a decision heading, in backticks (P7f, M296). Row ids are eight hex characters of
 * the sha1 of the row's headline (`state.php`'s `finish_row()`); plan rows' slugs are not read, because a
 * backticked slug cannot be told from any other code span in a heading.
 */
const NAMED_ROW = '/`(R-[0-9a-f]{8})`/u';

$flags = ['verbose', 'help'];
$opts = getopt('', $flags);

foreach (array_slice($argv, 1) as $argument) {
    if (! in_array(ltrim($argument, '-'), $flags, true)) {
        fwrite(STDERR, sprintf(
            "pipeline-lint: unrecognised argument %s. Known: --%s.\n",
            $argument,
            implode(' --', $flags)
        ));

        exit(1);
    }
}

if (isset($opts['help'])) {
    fwrite(STDOUT, implode("\n", [
        'pipeline-lint — the gate over '.PIPELINE.', the one ordered line of remaining work.',
        '',
        '  php scripts/pipeline-lint.php            all rules, failures only',
        '  php scripts/pipeline-lint.php --verbose  print every measurement',
        '',
        'Runs on the HOST. Never inside the app container: the bind mount truncates a directory walk',
        'and a gate with no floor reports passed while blind.',
        '',
        'Exit 0 = clean. 1 = a rule failed. 2 = could not measure.',
        '',
    ])."\n");

    exit(0);
}

$verbose = isset($opts['verbose']);
$failures = [];
$groups = [];
$notes = [];

// ── The document under test. Everything below reads this or a named file; nothing walks a tree. ──
$document = read_pipeline_document();
$rows = $document['rows'];
$offLine = $document['off_the_line'] ?? [];

// ── P5. The floors come FIRST, because every rule after them is meaningless over a short list. ────
if ($document['files_scanned'] < MIN_GENERATOR_FILES) {
    cannot_measure(sprintf(
        'the generator reached only %d file(s), under the floor of %d. A directory walk that has gone '
        .'blind returns a SHORT LIST rather than an error, so this refuses rather than ruling over a '
        .'document that is missing whatever it could not see.',
        $document['files_scanned'],
        MIN_GENERATOR_FILES
    ));
}

$held = array_values(array_filter($rows, static fn (array $r): bool => $r['state'] === 'held'));
$plan = array_values(array_filter($rows, static fn (array $r): bool => $r['class'] === 'plan'));

foreach ([
    ['rows in the line', count($rows), MIN_ROWS],
    ['held rows', count($held), MIN_HELD_ROWS],
    ['plan rows', count($plan), MIN_PLAN_ROWS],
] as [$what, $actual, $floor]) {
    if ($actual < $floor) {
        cannot_measure(sprintf('%s: %d, under the floor of %d.', $what, $actual, $floor));
    }
}

$notes[] = sprintf(
    'the line holds %d row(s) — %d held, %d from the plan — over %d file(s) scanned',
    count($rows),
    count($held),
    count($plan),
    $document['files_scanned']
);

// ── P1. Drift. The generator already answers this exactly; asking it twice would be a second parser.
p1_drift();

// ── P3 / P3c. The tracker's roadmap, and the absence of a second queue. ──────────────────────────
p3_roadmap($rows, $offLine);
p3c_no_second_queue();

// ── P4. Held rows are visible, and the stop-list and the line agree in BOTH directions. ──────────
p4_held_visibility($held);

// ── P7. Every row tiered, the vocabulary closed, every open decision a row, no row awaiting a ghost ──
//    or a question less urgent than itself, and no open question naming a row it sits below (P7f).
$decisionSplit = decisions_split();

p7a_tiered($rows);
p7b_decisions($rows, $decisionSplit);
p7c_tier_vocabulary($rows);
p7d_awaits_tier($rows, $decisionSplit);
p7e_awaits($rows, $decisionSplit);
p7f_named_rows($rows, $decisionSplit);

// ── P2d. Documented artefacts that exist, are used by nothing, and are scheduled nowhere. ────────
p2d_artefact_drift($rows);

// ── P2a / P2b / P2c / P2e. The obligation corpora, over the GENERATOR'S OWN file list. ──────────
$coverage = coverage_corpus($document);
$lineIds = line_ids($rows, $offLine);
$features = prd_features($coverage);

p2a_prd_features($features, $lineIds);
p2b_disposition_sections($coverage, $lineIds);
p2c_deferral_sites($coverage, $lineIds);
p2e_acceptance_criteria($features, $lineIds);

// ── P6. The generated file may not arm the next run. ────────────────────────────────────────────
p6_self_arming();

// ── P8. The generated file is cited by row, never by line. ──────────────────────────────────────
p8_queue_cited_by_row($document);

// ── Report. ─────────────────────────────────────────────────────────────────────────────────────
foreach ($notes as $note) {
    fwrite(STDOUT, "pipeline-lint: {$note}\n");
}

if ($failures !== []) {
    fwrite(STDERR, 'pipeline-lint: FAILED — '.count($failures).' check(s) in '.
        count(array_unique($failures)).' rule group(s): '.implode(', ', array_unique($failures))."\n");
    exit(1);
}

// ⚠️ THE COUNT IS DERIVED, NEVER TYPED. `scripts/gate-baselines.php` reads this figure out of this
//    line, so a literal here would publish itself as a baseline and disagree with the gate the first
//    time a rule was added — which is exactly what `P7d` did to the literal that used to sit here.
fwrite(STDOUT, sprintf(
    "pipeline-lint: passed (%d rule groups, %d row(s), %d held, %d file(s) scanned).\n",
    count(array_unique($groups)),
    count($rows),
    count($held),
    $document['files_scanned']
));

exit(0);

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// Rules
// ═══════════════════════════════════════════════════════════════════════════════════════════════

/**
 * P1 — the committed line matches the tree.
 *
 * Delegated rather than reimplemented. `scripts/loop.php` recorded what a second parser costs when
 * its first draft hand-rolled one, and the generator's own comparison already excludes the
 * provenance line for the right reason: that line names a commit, so comparing it would report
 * staleness as drift, and those are different questions.
 */
function p1_drift(): void
{
    $status = 0;
    sh(generator().' --check', $status);

    if ($status === 0) {
        pass('P1 drift', PIPELINE.' matches the tree');

        return;
    }

    if ($status === 1) {
        fail('P1 drift', PIPELINE.' has DRIFTED from the tree. Regenerate it with scripts/pipeline.php '
            .'rather than editing it — it is generated, and a hand edit is a defect rather than a shortcut.');

        return;
    }

    cannot_measure('the generator exited '.$status.' on --check, so drift is UNKNOWN rather than absent.');
}

/**
 * The ids a citation may name: LIVE (a row in the line) and KNOWN (live, or a row that has left it).
 *
 * One definition for every rule that joins prose to the line — P3's roadmap cells and, since M190, the
 * Queued dispositions of P2b and P2c. Telling the two apart is what lets a failure say "it finished,
 * write that down" rather than "no such row", which are different repairs.
 *
 * @return array{live: array<string, true>, known: array<string, true>}
 */
function line_ids(array $rows, array $offLine): array
{
    $live = [];

    foreach ($rows as $row) {
        $live[$row['id']] = true;
    }

    $known = $live;

    foreach ($offLine as $row) {
        $known[$row['id']] = true;
    }

    return ['live' => $live, 'known' => $known];
}

/**
 * P3 — the roadmap speaks a closed vocabulary, and a row claiming work is in flight cites a row that
 * is actually in the line.
 *
 * ⛔ THE CITATION HALF IS THE WHOLE RULE. Three cells claimed in-progress work that had finished
 * months earlier — one had not been touched in four months — and nothing in the repository could
 * tell, because a Status cell was free prose accountable to nothing. A cell that must name a LIVE
 * pipeline id cannot make that claim without something being true.
 */
function p3_roadmap(array $rows, array $offLine): void
{
    $cells = roadmap_cells();

    if (count($cells) < MIN_ROADMAP_ROWS) {
        cannot_measure(sprintf(
            'the roadmap table yielded %d row(s), under the floor of %d. A reformatted table header '
            .'makes this rule blind, so it refuses rather than ruling over what it could still see.',
            count($cells),
            MIN_ROADMAP_ROWS
        ));
    }

    ['live' => $liveIds, 'known' => $knownIds] = line_ids($rows, $offLine);

    foreach ($cells as $cell) {
        $spoken = [];
        $declaration = status_declaration($cell['status']);

        foreach (ROADMAP_VOCABULARY as $word) {
            if (str_contains($declaration, $word)) {
                $spoken[] = $word;
            }
        }

        if ($spoken === []) {
            fail('P3 roadmap', sprintf(
                'the roadmap row "%s" states a status in none of the closed vocabulary (%s). A cell '
                .'accountable to no vocabulary is one nothing can read.',
                $cell['phase'],
                implode(', ', ROADMAP_VOCABULARY)
            ));

            continue;
        }

        if (! in_array(ROADMAP_IN_FLIGHT, $spoken, true)) {
            continue;
        }

        // A row claiming work is in flight owes at least one id that is STILL IN THE LINE.
        $cited = [];

        if (preg_match_all('/`([a-z][a-z0-9-]{2,48})`/', $cell['status'], $matches) > 0) {
            foreach ($matches[1] as $candidate) {
                if (isset($knownIds[$candidate])) {
                    $cited[$candidate] = isset($liveIds[$candidate]);
                }
            }
        }

        if ($cited === []) {
            fail('P3 roadmap', sprintf(
                'the roadmap row "%s" claims %s and cites no pipeline id. A phase in flight names the '
                .'rows that make it so, or the claim is accountable to nothing — which is how three '
                .'cells came to describe work that had finished months earlier.',
                $cell['phase'],
                ROADMAP_IN_FLIGHT
            ));

            continue;
        }

        if (! in_array(true, $cited, true)) {
            fail('P3 roadmap', sprintf(
                'the roadmap row "%s" claims %s but every id it cites (%s) is off the line. A phase '
                .'whose every row is finished is not in flight.',
                $cell['phase'],
                ROADMAP_IN_FLIGHT,
                implode(', ', array_keys($cited))
            ));

            continue;
        }

        pass('P3 roadmap', sprintf('"%s" cites a live row', $cell['phase']));
    }

    pass('P3 roadmap', sprintf('%d row(s), every status inside the closed vocabulary', count($cells)));
}

/**
 * P3c — there is one queue, and it is the generated one.
 *
 * ⚠️ WHAT THIS LOOKS FOR IS A RETIRED QUEUE, NOT A QUEUE. A hand-maintained queue in this repository
 * decays into a chain of struck-through entries with the survivors on the end, and that shape is what
 * a second queue looks like after two increments. Three spans on one line matched exactly the two
 * lane queues and nothing else; two also caught a roadmap row.
 */
function p3c_no_second_queue(): void
{
    $scanned = 0;

    foreach ([TRACKER, IMPERATIVES] as $path) {
        foreach (explode("\n", read_or_die($path)) as $i => $line) {
            $scanned++;

            if (is_generated_line($line)) {
                continue;
            }

            if (preg_match_all('/~~[^~]+~~/', $line) >= STRUCK_SPAN_THRESHOLD) {
                fail('P3c one queue', sprintf(
                    '%s line %d carries %d struck-through spans, which is the shape of a retired '
                    .'queue. There is one queue and it is %s, which is generated.',
                    $path,
                    $i + 1,
                    preg_match_all('/~~[^~]+~~/', $line),
                    PIPELINE
                ));
            }
        }
    }

    if ($scanned < 200) {
        cannot_measure('P3c scanned only '.$scanned.' line(s) across the tracker and the imperatives.');
    }

    pass('P3c one queue', sprintf('%d line(s) carry no retired-queue shape', $scanned));
}

/**
 * P4 — every held row is visible with its blocker named, and the stop-list agrees with the line.
 *
 * ⛔ BOTH DIRECTIONS, AND THE REASON IS MEASURED ELSEWHERE IN THIS REPOSITORY. A catalog gate
 * asserting only "the document mentions every case" passes over a document naming a case the enum
 * does not have; that is how an API published a shape it never returned through 25 green assertions.
 * Here the two failures are different in kind: a held row dropped from the line becomes invisible
 * work, and a keyword dropped from the stop-list lets an unattended run START held work.
 *
 * ⚠️ IT IS COVERAGE, NOT EQUALITY. The stop-list is keywords and the line is rows, many-to-one. The
 * approved design specified set equality, which cannot be written against these two shapes at all.
 */
function p4_held_visibility(array $held): void
{
    foreach ($held as $row) {
        if (trim((string) $row['blocker']) === '') {
            fail('P4 held', sprintf(
                'the held row `%s` names no blocker. A held row without a stated blocker is exactly '
                .'the invisibility the line exists to remove.',
                $row['id']
            ));
        }
    }

    $topics = held_topics();

    if ($topics === []) {
        cannot_measure('no held-topic list could be read from '.LOOP.', so the cross-check below '
            .'would pass vacuously in both directions.');
    }

    $haystacks = [];

    foreach ($held as $row) {
        $haystacks[$row['id']] = strtolower(
            $row['id'].' '.($row['title'] ?? '').' '.($row['headline'] ?? '').' '.$row['blocker']
        );
    }

    // Direction 1 — every stop-list keyword is represented by a row that is actually in the line.
    foreach ($topics as $topic) {
        $matched = false;

        foreach ($haystacks as $haystack) {
            if (str_contains($haystack, $topic)) {
                $matched = true;

                break;
            }
        }

        if (! $matched) {
            fail('P4 held', sprintf(
                'the stop-list refuses "%s" and NO held row in the line covers it. The topic is held '
                .'and invisible at once, which is the state five realignments were spent correcting.',
                $topic
            ));
        }
    }

    // Direction 2 — every held row is refused by the stop-list that guards unattended work.
    foreach ($haystacks as $id => $haystack) {
        $matched = false;

        foreach ($topics as $topic) {
            if (str_contains($haystack, $topic)) {
                $matched = true;

                break;
            }
        }

        if (! $matched) {
            fail('P4 held', sprintf(
                'the held row `%s` is matched by no keyword in %s, so an unattended run would not '
                .'refuse it. An under-refusing stop-list is unsafe where an over-refusing one is '
                .'merely annoying.',
                $id,
                LOOP
            ));
        }
    }

    pass('P4 held', sprintf(
        '%d held row(s) and %d stop-list keyword(s) cover each other in both directions',
        count($held),
        count($topics)
    ));
}

/**
 * P2d — a documented artefact that exists, that nothing uses, and that nothing has scheduled.
 *
 * ⛔ THE PREDICATE IS A FIVE-TERM JOIN AND EVERY TERM WAS EARNED. Absence alone is not a defect:
 * documented-and-unbuilt is a permanent legitimate state here, and a gate on absence manufactures
 * obligations out of settled questions. Measured, the terms remove in this order — 556 documented
 * columns, 41 with no use outside a declaration, 22 once the corpus is widened past the app tree,
 * and 10 once the four scheduling surfaces are consulted.
 *
 *   1. It must EXIST. A documented column present in no schema file is a documented NON-column,
 *      which is a different and already-filed class. Both survivors of an earlier four-term version
 *      were exactly this, one of them a row whose own text says the column does not exist.
 *   2. Nothing may USE it, where a declaration and a comment are not uses.
 *   3. It must be absent from the defect ledger.
 *   4. It must be absent from the decision record — WHICH IS THREE FILES, NOT ONE. A rejection
 *      ratified in an architecture record is still a decision, and the term was added because a
 *      column refused on the record survived a join that could not read one.
 *   5. It must be absent from THE LINE ITSELF. The column this rule exists for survived every other
 *      term while sitting at position two of the queue. A gate asking whether an obligation is
 *      scheduled, that cannot read the schedule, is absurd.
 */
function p2d_artefact_drift(array $rows): void
{
    $documents = dictionary_documents();

    if (count($documents) < MIN_DICTIONARY_DOCUMENTS) {
        cannot_measure(sprintf(
            'only %d document(s) carry a column table, under the floor of %d. A reformatted table '
            .'header makes this rule blind.',
            count($documents),
            MIN_DICTIONARY_DOCUMENTS
        ));
    }

    $tables = 0;
    $cells = [];

    foreach ($documents as $path) {
        $parsed = dictionary_parse($path);
        $tables += $parsed['tables'];
        $cells = array_merge($cells, $parsed['cells']);
    }

    if ($tables < MIN_COLUMN_TABLES || count($cells) < MIN_COLUMN_ROWS) {
        cannot_measure(sprintf(
            'the dictionary scan found %d column table(s) and %d row(s), under the floors of %d and %d.',
            $tables,
            count($cells),
            MIN_COLUMN_TABLES,
            MIN_COLUMN_ROWS
        ));
    }

    $corpus = app_corpus();

    if (count($corpus) < MIN_APP_FILES) {
        cannot_measure(sprintf(
            'the code corpus reached only %d file(s), under the floor of %d. This is the bind-mount '
            .'truncation signature, and a blind corpus reports every documented column as dormant.',
            count($corpus),
            MIN_APP_FILES
        ));
    }

    $schema = concat_files(glob('database/migrations/*.php') ?: []);

    // ⛔ THE DISPOSITION BUFFER IS A LIST OF PARAGRAPHS, NOT ONE FLAT STRING, AND THAT IS THE M89
    // REPAIR. It used to be concatenated and searched for the column NAME with no table, so a mention of
    // `trial_ends_at` anywhere in the ledger discharged EVERY column of that name in every table — which
    // is how a phantom `tenants.trial_ends_at` silently discharged the real `subscriptions.trial_ends_at`
    // and made the row it fed say four columns where there are five.
    //
    // ⚠ THE OBVIOUS REPAIR IS WORSE AND WAS MEASURED BEFORE BEING REJECTED. Requiring the literal
    // `table.column` reddens EIGHT columns on this tree, and every one of them is already dispositioned —
    // in prose that names its table in the same sentence (ADR-0008 §D1's five `subscriptions` lifecycle
    // timestamps, ADR-0011 §D6's `submissions` axes, the ledger's `forms.allow_*` set). It would force four
    // documents to be reworded to satisfy a string format, which is the gate serving itself rather than the
    // reader. Requiring the table in the same PARAGRAPH discharges all eight, and — measured against the
    // tree at 3c0cbbe — still reddens `subscriptions.trial_ends_at` while still discharging the `tenants`
    // phantom. It catches the defect this rule was repaired for and manufactures nothing.
    $scheduled = [];

    foreach (array_merge([read_or_die(BACKLOG), read_or_die(DECISIONS)], array_map(
        static fn (string $f): string => (string) file_get_contents($f),
        glob('docs/adr/*.md') ?: []
    )) as $document) {
        foreach (paragraphs(strtolower($document)) as $paragraph) {
            $scheduled[] = $paragraph;
        }
    }

    // Each row of the line is its own paragraph: a row's title naming a column must name its table too,
    // on exactly the same terms as a document does.
    foreach ($rows as $row) {
        $scheduled[] = strtolower($row['id'].' '.($row['title'] ?? '').' '.($row['headline'] ?? ''));
    }

    $dormant = [];

    foreach ($cells as $cell) {
        $column = $cell['column'];

        // ⚠️ THE TERMS ARE A CONJUNCTION, SO THEIR ORDER CHANGES ONLY THE COST — AND IT CHANGES IT BY
        // AN ORDER OF MAGNITUDE. The corpus term reads files; the other three are string tests over
        // buffers already in memory. Running the cheap ones first leaves the walk with a handful of
        // candidates instead of every documented column.

        // Term 1 — it must exist.
        if (! str_contains($schema, "'".$column."'")) {
            continue;
        }

        // Terms 3, 4 and 5 — the ledger, the decision record and the line. The disposition must name
        // the TABLE as well as the column, and in the same paragraph: see the buffer note above.
        if (disposition_names_table($scheduled, (string) $cell['table'], $column)) {
            continue;
        }

        // Term 2 — nothing may use it. Last, because it is the only one that touches a disk.
        if (column_is_used($column, $corpus)) {
            continue;
        }

        $dormant[] = $cell;
    }

    foreach ($dormant as $cell) {
        fail('P2d artefact', sprintf(
            '`%s.%s` is documented at %s:%d, exists in the schema, is used by nothing outside a '
            .'declaration, and is scheduled nowhere — not in the ledger, not in the decision record, '
            .'not in the line. Either give it a row, or record the decision not to.',
            $cell['table'],
            $cell['column'],
            $cell['doc'],
            $cell['line']
        ));
    }

    pass('P2d artefact', sprintf(
        '%d documented column(s) over %d table(s) in %d document(s), %d file(s) of code corpus',
        count($cells),
        $tables,
        count($documents),
        count($corpus)
    ));
}

/**
 * The markdown half of the generator's corpus, TAKEN FROM THE GENERATOR AND NEVER RESTATED.
 *
 * ⛔ THIS IS THE ANSWER TO M81's FORWARD CAUTION, AND IT IS THE REASON `--json` GREW A KEY. A
 * coverage rule that walks its own tree can demand a disposition in a file the generator never opens,
 * and any marker added to satisfy it would be INVISIBLE to the generator — a lint-green pipeline
 * still missing the row, which is the exact failure this whole design exists to end. The two corpora
 * are therefore ONE DEFINITION rather than two that happen to agree. Measured while writing this: a
 * hand-rolled reproduction reached 56 markdown files against the generator's 55, and the extra was
 * `CLAUDE.md`, in which a marker could never have been read.
 *
 * @return list<array{path: string, lines: list<string>}>
 */
function coverage_corpus(array $document): array
{
    if (! isset($document['corpus']) || ! is_array($document['corpus'])) {
        cannot_measure('the generator published no corpus, so the coverage rules would have to walk '
            .'their own tree — and a corpus the generator cannot see is one no marker can be read '
            .'from. Refusing rather than ruling over a second, silently different definition.');
    }

    $out = [];

    foreach ($document['corpus'] as $path) {
        if (! is_string($path) || ! str_ends_with($path, '.md')) {
            continue;
        }

        if (! is_file($path)) {
            cannot_measure(sprintf(
                'the generator published %s in its corpus and it is not readable from here. A skipped '
                .'file is a silently smaller corpus, which reads as work having been dispositioned.',
                $path
            ));
        }

        $out[] = ['path' => $path, 'lines' => explode("\n", (string) file_get_contents($path))];
    }

    return $out;
}

/**
 * The shared shape of all four coverage rules: a floor that REFUSES, a count that must match, and a
 * digest that catches the swap a count cannot see.
 *
 * ⚠️ THE FLOOR AND THE COUNT ARE NOT THE SAME CHECK EVEN THOUGH EITHER WOULD CATCH A COLLAPSE. A
 * corpus that has gone blind must exit 2 — could not measure — because reporting it as a rule failure
 * tells the author that the DOCUMENTS changed when what changed is the gate's own sight. That
 * distinction is the whole reason the M65+ generation fails floors as 2, and it is the difference
 * between "somebody dispositioned fourteen features" and "the walk saw nothing".
 *
 * @param  list<array{identity: string, where: string}>  $sites
 */
function pin(string $rule, string $what, array $sites, int $floor, int $expected, string $expectedDigest): void
{
    global $verbose;

    $count = count($sites);

    if ($count < $floor) {
        cannot_measure(sprintf(
            '%s reached %d %s, under the floor of %d. A corpus walk that has gone blind returns a '
            .'SHORT LIST rather than an error, and a short list here reads as work dispositioned.',
            $rule,
            $count,
            $what,
            $floor
        ));
    }

    $identities = array_map(static fn (array $site): string => $site['identity'], $sites);
    sort($identities);
    $digest = substr(hash('sha256', implode("\n", $identities)), 0, 16);

    if ($verbose) {
        foreach ($sites as $site) {
            fwrite(STDOUT, sprintf("pipeline-lint: [site] %s — %s (%s)\n", $rule, $site['identity'], $site['where']));
        }
    }

    if ($count !== $expected) {
        fail($rule, sprintf(
            'the corpus holds %d %s and the pinned expectation is %d. Either queue what was added and '
            .'raise the constant, or record the disposition that removed one and lower it — IN THIS '
            .'COMMIT, or the trunk merges red. The digest to pin alongside it is %s.',
            $count,
            $what,
            $expected,
            $digest
        ));

        return;
    }

    if ($digest !== $expectedDigest) {
        fail($rule, sprintf(
            'the SET of %s has changed while its SIZE has not — one was removed and another added, '
            .'which no count can see and which is exactly the shape tracker-surgery.php exists for. '
            .'Digest %s, pinned %s. Run with --verbose to see the sites it is taken over.',
            $what,
            $digest,
            $expectedDigest
        ));

        return;
    }

    pass($rule, sprintf('%d %s, digest %s', $count, $what, $digest));
}

/**
 * Make every identity unique, in corpus order, so a digest is a set rather than a multiset.
 *
 * Two sites can legitimately share one identity — the same phrase twice in one document — and a
 * collapsed duplicate would take the digest silently out of step with the count.
 *
 * @param  list<array{identity: string, where: string}>  $sites
 * @return list<array{identity: string, where: string}>
 */
function identify(array $sites): array
{
    $seen = [];
    $out = [];

    foreach ($sites as $site) {
        $key = $site['identity'];
        $seen[$key] = ($seen[$key] ?? 0) + 1;

        if ($seen[$key] > 1) {
            $site['identity'] = $key.'#'.$seen[$key];
        }

        $out[] = $site;
    }

    return $out;
}

/**
 * P2a — the documented product features.
 *
 * The PRD's fourteen `### Feature #N` headings are the highest-level obligation this repository
 * states about itself, and not one of them carried a marker when this rule was written. The heading
 * NUMBER is the identity, not its title: a feature renamed is the same obligation, and the PRD's own
 * §5 records that the numbering is kept for traceability and never renumbered.
 *
 * ✅ M191: EACH FEATURE SAYS WHAT BECAME OF IT, ON ITS `**Phase:**` LINE — the feature's own line,
 * directly under the heading, and appending to it moves no `path:N` citation. ⛔ THE WORD IS NOT FREE:
 * it must equal what the feature's criteria roll up to (feature_rollup()), because a feature answering
 * Built over a criterion still Queued is a second copy of the answer that has already drifted from the
 * first.
 *
 * @param  list<array{path: string, number: string, line: int, phase: ?array{line: int, text: string}, criteria: list<array{line: int, text: string}>}>  $features
 * @param  array{live: array<string, true>, known: array<string, true>}  $ids
 */
function p2a_prd_features(array $features, array $ids): void
{
    $sites = [];
    $clean = true;

    foreach ($features as $feature) {
        $sites[] = [
            'identity' => $feature['path'].'#feature-'.$feature['number'],
            'where' => $feature['path'].':'.$feature['line'],
        ];

        $name = sprintf('Feature #%s at %s:%d', $feature['number'], $feature['path'], $feature['line']);

        if ($feature['phase'] === null) {
            $clean = false;
            fail('P2a features', $name.' has no **Phase:** line directly under its heading, so nothing '
                .'can say what became of it.');

            continue;
        }

        $inner = last_disposition($feature['phase']['text']);
        $error = disposition_error($inner, $ids, 'it is a documented feature');

        if ($error !== null) {
            $clean = false;
            fail('P2a features', sprintf('the Phase line of %s %s', $name, $error));

            continue;
        }

        $word = disposition_word($inner);
        $owed = feature_rollup(array_map(
            static fn (array $criterion): ?string => disposition_word(last_disposition($criterion['text'])),
            $feature['criteria']
        ));

        if ($owed !== null && $word !== $owed) {
            $clean = false;
            fail('P2a features', sprintf(
                'the Phase line of %s says %s, and its criteria roll up to %s. A feature is Queued while '
                .'any criterion is, else Built while any criterion is, else Not planned.',
                $name,
                $word,
                $owed
            ));
        }
    }

    pin(
        'P2a features',
        'documented feature heading(s)',
        identify($sites),
        MIN_FEATURE_SITES,
        EXPECTED_FEATURE_SITES,
        DIGEST_FEATURE_SITES
    );

    if ($clean) {
        pass('P2a features', sprintf('%d feature(s), each saying the word its criteria roll up to', count($features)));
    }
}

/**
 * The word a feature owes, from its criteria's words: Queued while any is Queued, else Built while
 * any is Built, else Not planned — or null when no criterion carries a readable word yet (each such
 * criterion fails P2e on its own, so this rule does not report it twice).
 *
 * ⚠️ NOT M190's ITEM RULE, ON PURPOSE. M190 reads one bundled item by its least-finished part, so a
 * declined part makes the item Not planned. A feature is many promises: one declined criterion does
 * not make a shipped feature "not planned", and that criterion already says so at its own line.
 *
 * @param  list<?string>  $words
 */
function feature_rollup(array $words): ?string
{
    foreach (['Queued', 'Built', 'Not planned'] as $word) {
        if (in_array($word, $words, true)) {
            return $word;
        }
    }

    return null;
}

/**
 * The PRD's features, each with its `**Phase:**` line and its acceptance criteria — one walk, read by
 * both P2a and P2e, so the two rules cannot disagree about what a feature holds.
 *
 * A feature runs from a `Feature #N` heading to the next heading of any level. Its Phase line is the
 * first non-blank line under the heading, when that line opens `**Phase`. A criterion is a top-level
 * `- ` bullet after an `Acceptance criteria` line; several such blocks (one per phase) are one list,
 * so a criterion's ordinal runs across them. ⚠️ AN INDENTED CONTINUATION IS PROSE, NOT A CRITERION
 * AND NOT ITS ANSWER: the answer is the last thing on the criterion's own line (`R-283b9c0d`,
 * superseded by M191 rather than accepted).
 *
 * @return list<array{path: string, number: string, line: int, phase: ?array{line: int, text: string}, criteria: list<array{line: int, text: string}>}>
 */
function prd_features(array $corpus): array
{
    $features = [];

    foreach ($corpus as $file) {
        $current = null;
        $inAcceptance = false;
        $seekingPhase = false;

        foreach ($file['lines'] as $i => $line) {
            $text = rtrim($line, "\r");

            if (preg_match('/^#{1,6} (.*)$/', $text, $m) === 1) {
                if ($current !== null) {
                    $features[] = $current;
                }

                $current = preg_match('/^Feature #(\d+)\b/', $m[1], $f) === 1
                    ? ['path' => $file['path'], 'number' => $f[1], 'line' => $i + 1, 'phase' => null, 'criteria' => []]
                    : null;
                $inAcceptance = false;
                $seekingPhase = $current !== null;

                continue;
            }

            if ($current === null) {
                continue;
            }

            if ($seekingPhase && trim($text) !== '') {
                $seekingPhase = false;

                if (str_starts_with($text, '**Phase')) {
                    $current['phase'] = ['line' => $i + 1, 'text' => $text];

                    continue;
                }
            }

            if (preg_match('/^Acceptance criteria/i', $text) === 1) {
                $inAcceptance = true;

                continue;
            }

            if ($inAcceptance && str_starts_with($text, '- ')) {
                $current['criteria'][] = ['line' => $i + 1, 'text' => $text];
            }
        }

        if ($current !== null) {
            $features[] = $current;
        }
    }

    return $features;
}

/**
 * P2b — sections that declare a disposition.
 *
 * A document announcing "Out of Scope / Deferred" is stating future work, or stating that there is
 * none; either way the statement is an obligation site and a new one may not appear unnoticed. The
 * identity is the heading with its SECTION NUMBER STRIPPED — inserting a section above renumbers
 * every heading below it, and that is a renumbering rather than a new obligation.
 *
 * ✅ AND SINCE M190 EVERY ITEM IN EVERY SUCH SECTION SAYS WHAT BECAME OF IT. See deferral_items() for
 * what an item is and DISPOSITION_WORDS for what it may say.
 *
 * @param  array{live: array<string, true>, known: array<string, true>}  $ids
 */
function p2b_disposition_sections(array $corpus, array $ids): void
{
    $sites = [];
    $items = [];

    foreach ($corpus as $file) {
        foreach ($file['lines'] as $i => $line) {
            if (preg_match('/^(#{1,6}) (.*)$/', rtrim($line, "\r"), $m) !== 1) {
                continue;
            }

            if (! declares_a_disposition($m[2])) {
                continue;
            }

            $sites[] = [
                'identity' => $file['path'].'#'.normalise_heading($m[2]),
                'where' => $file['path'].':'.($i + 1),
            ];

            $found = deferral_items($file['lines'], $i, strlen($m[1]));

            if ($found === []) {
                fail('P2b sections', sprintf(
                    '%s:%d declares a disposition and holds no item that could carry one. Give it a list, '
                    .'or a paragraph ending in Built, Queued or Not planned.',
                    $file['path'],
                    $i + 1
                ));
            }

            foreach ($found as $item) {
                $items[] = ['where' => $file['path'].':'.$item['line'], 'text' => $item['text']];
            }
        }
    }

    pin(
        'P2b sections',
        'section(s) declaring a disposition',
        identify($sites),
        MIN_DISPOSITION_SECTIONS,
        EXPECTED_DISPOSITION_SECTIONS,
        DIGEST_DISPOSITION_SECTIONS
    );

    if (count($items) < MIN_DISPOSITION_ITEMS) {
        cannot_measure(sprintf(
            'P2b reached %d item(s) in its sections, under the floor of %d. An item walk that has gone '
            .'blind returns a SHORT LIST, and a short list here reads as every deferral answered.',
            count($items),
            MIN_DISPOSITION_ITEMS
        ));
    }

    $clean = true;

    foreach ($items as $item) {
        $error = disposition_error(last_disposition(without_table_edge($item['text'])), $ids, 'the item is a deferral');

        if ($error !== null) {
            $clean = false;
            fail('P2b sections', sprintf('the item at %s %s', $item['where'], $error));
        }
    }

    if ($clean) {
        pass('P2b sections', sprintf(
            '%d item(s) across %d section(s), each saying Built, Queued or Not planned',
            count($items),
            count($sites)
        ));
    }
}

/**
 * The items of the deferral section whose heading is at $heading (0-based), at heading level $level.
 *
 * AN ITEM IS WHERE A DISPOSITION CAN STAND AT THE END OF THE THING IT IS ABOUT:
 *   - a top-level list item, read as its FIRST PARAGRAPH — the bullet line and the lines that continue
 *     it, up to a blank line, a heading, the next item, a `>` line, a `<!--` line, a table or a fence;
 *   - a table body row;
 *   - in a section with neither, the section's first paragraph.
 *
 * ⛔ THE FIRST PARAGRAPH AND NOT THE WHOLE ITEM, AND THAT WAS DECIDED BY TWO SHAPES THIS CORPUS HOLDS.
 * ADR-0002 hangs an indented `>` amendment under each bullet, and a later author appends prose to an
 * item after a blank line. Read as part of the item, both would move its disposition into a quotation
 * or a paragraph nobody reads as the item's own. The bullet's paragraph is the statement; what follows
 * is commentary on it.
 *
 * ⚠️ A NESTED HEADING ENDS THE SECTION ONLY WHEN IT IS A SITE ITSELF, OR NO DEEPER THAN THIS ONE. A
 * deeper heading that declares nothing is a subdivision, and its items are this section's items —
 * otherwise a section could shed every obligation by putting a subheading over them.
 *
 * @param  list<string>  $lines
 * @return list<array{line: int, text: string}>
 */
function deferral_items(array $lines, int $heading, int $level): array
{
    $items = [];
    $open = null;
    $prose = null;
    $proseClosed = false;
    $inFence = false;
    $inComment = false;

    $close = static function () use (&$items, &$open): void {
        if ($open !== null) {
            $items[] = $open;
            $open = null;
        }
    };

    for ($i = $heading + 1, $n = count($lines); $i < $n; $i++) {
        $text = rtrim($lines[$i], "\r");

        if (preg_match('/^\s*(```|~~~)/', $text) === 1) {
            $close();
            $inFence = ! $inFence;

            continue;
        }

        if ($inFence) {
            continue;
        }

        // An HTML comment — a pipeline marker, a note to the next author — is never an item, however
        // many lines it runs to.
        if ($inComment || preg_match('/^\s*<!--/', $text) === 1) {
            $close();
            $proseClosed = $prose !== null;
            $inComment = ! str_contains($text, '-->');

            continue;
        }

        if (preg_match('/^(#{1,6}) (.*)$/', $text, $m) === 1) {
            if (strlen($m[1]) <= $level || declares_a_disposition($m[2])) {
                break;
            }

            $close();
            $proseClosed = $prose !== null;

            continue;
        }

        if (preg_match('/^([-*+]|\d+[.)]) /', $text) === 1) {
            $close();
            $open = ['line' => $i + 1, 'text' => $text];

            continue;
        }

        if (str_starts_with($text, '|')) {
            $close();
            $proseClosed = $prose !== null;
            $next = rtrim($lines[$i + 1] ?? '', "\r");

            // A separator row, or a header row (the line under it is the separator), is not an item.
            if (is_table_separator($text) || is_table_separator($next)) {
                continue;
            }

            $items[] = ['line' => $i + 1, 'text' => $text];

            continue;
        }

        if (trim($text) === '' || preg_match('/^\s*>/', $text) === 1) {
            $close();
            $proseClosed = $prose !== null;

            continue;
        }

        if ($open !== null) {
            $open['text'] .= ' '.trim($text);
        } elseif (! $proseClosed) {
            $prose = $prose === null
                ? ['line' => $i + 1, 'text' => $text]
                : ['line' => $prose['line'], 'text' => $prose['text'].' '.trim($text)];
        }
    }

    $close();

    if ($items === [] && $prose !== null) {
        return [$prose];
    }

    return $items;
}

function is_table_separator(string $line): bool
{
    return preg_match('/^\|[\s|:-]+\|?\s*$/', $line) === 1 && str_contains($line, '-');
}

/** A table row's closing pipe is markup, not text: the disposition is the last thing in its last cell. */
function without_table_edge(string $text): string
{
    $trimmed = rtrim($text);

    return str_starts_with(ltrim($trimmed), '|') && str_ends_with($trimmed, '|')
        ? rtrim(substr($trimmed, 0, -1))
        : $trimmed;
}

/**
 * What is wrong with a site's disposition, or null when it is sound — for all four coverage rules.
 * `$what` says why the site owes an answer, in the failure that reports it missing.
 *
 * @param  array{live: array<string, true>, known: array<string, true>}  $ids
 */
function disposition_error(?string $inner, array $ids, string $what): ?string
{
    if ($inner === null) {
        return 'ends in no disposition. End it with *(Built — <who>)*, *(Queued — `<row id>`)* or '
            .'*(Not planned — <ground>)*: '.$what.', and nothing records what became of it.';
    }

    if (preg_match('/^('.implode('|', DISPOSITION_WORDS).') — (\S.*)$/u', $inner, $m) !== 1) {
        return sprintf(
            'ends in *(%s)*, which opens with none of %s followed by " — " and what it rests on.',
            $inner,
            implode(', ', DISPOSITION_WORDS)
        );
    }

    if ($m[1] !== 'Queued') {
        return null;
    }

    if (preg_match_all('/`([^`]+)`/', $m[2], $cited) === 0) {
        return 'says Queued and names no row id in backticks, so nothing can check the row exists.';
    }

    foreach ($cited[1] as $id) {
        if (isset($ids['live'][$id])) {
            continue;
        }

        return isset($ids['known'][$id])
            ? sprintf('is Queued on `%s`, which has LEFT the line. Write what became of it — *(Built — Mnn)* '
                .'if it landed — because a site cannot be queued on finished work.', $id)
            : sprintf('is Queued on `%s`, which is not a row in the line — closed or mistyped. A closed row '
                .'means the site is Built or Not planned now; say which.', $id);
    }

    return null;
}

/**
 * Does this heading NAME its disposition, or narrate somebody else's?
 *
 * ⛔ MEASURED INTO THIS SHAPE BY A LIVE FALSE POSITIVE. A substring test over headings collected
 * "Import Target: an Existing Form's Draft (resolving the deferred question)" — a section RESOLVING a
 * deferral, read as one declaring it. The canonical names are never adjectives and always declare;
 * the bare word is a declaration where it is used as a NAME or opens the parenthetical qualifying the
 * section, and not where it sits inside a phrase about something else.
 */
function declares_a_disposition(string $heading): bool
{
    if (preg_match('/(out[- ]of[- ]scope|non-?goals?)/i', $heading) === 1) {
        return true;
    }

    return preg_match('/\bDeferred\b/', $heading) === 1
        || preg_match('/[(\[]\s*deferred\b/i', $heading) === 1;
}

function normalise_heading(string $heading): string
{
    $text = (string) preg_replace('/^\d+(\.\d+)*\.?\s*/', '', strip_emphasis($heading));

    return strtolower(trim((string) preg_replace('/\s+/', ' ', $text)));
}

/**
 * P2c — sentences declaring that something is not built.
 *
 * See DEFERRAL_VOCABULARY above for what this arm is worth, which is much less than the design
 * assumed and is written down rather than implied. The identity is the file and the PHRASE, not the
 * sentence: rewording a paragraph is not a new obligation, and moving it to another document is.
 *
 * ✅ SINCE M190 EACH SUCH LINE ALSO ENDS IN WHAT BECAME OF IT — the LINE, not the paragraph, because
 * the line is the site this rule names and a stale sentence is corrected where it stands.
 *
 * @param  array{live: array<string, true>, known: array<string, true>}  $ids
 */
function p2c_deferral_sites(array $corpus, array $ids): void
{
    $sites = [];
    $clean = true;

    foreach ($corpus as $file) {
        foreach ($file['lines'] as $i => $line) {
            $text = strip_mentions(rtrim($line, "\r"));

            foreach (DEFERRAL_VOCABULARY as $label => $pattern) {
                if (preg_match($pattern, $text) !== 1) {
                    continue;
                }

                $sites[] = [
                    'identity' => $file['path'].'#'.$label,
                    'where' => $file['path'].':'.($i + 1),
                ];

                $error = disposition_error(last_disposition(without_table_edge(rtrim($line, "\r"))), $ids, 'the item is a deferral');

                if ($error !== null) {
                    $clean = false;
                    fail('P2c deferrals', sprintf('the sentence at %s:%d %s', $file['path'], $i + 1, $error));
                }

                break;
            }
        }
    }

    pin(
        'P2c deferrals',
        'deferral sentence(s)',
        identify($sites),
        MIN_DEFERRAL_SITES,
        EXPECTED_DEFERRAL_SITES,
        DIGEST_DEFERRAL_SITES
    );

    if ($clean) {
        pass('P2c deferrals', sprintf('%d sentence(s), each saying Built, Queued or Not planned', count($sites)));
    }
}

/**
 * Remove the spans in which this corpus MENTIONS a phrase rather than asserting it.
 *
 * ⛔ THE QUOTATION ARM WAS ADDED BECAUSE THE TRAP WAS LIVE, FOR THE FIFTH TIME IN THIS REPOSITORY.
 * `docs/multi-tenancy-rbac-design.md` carries a line reading, in full, that it USED to say the
 * feature was not built and no longer does — the repair, quoting the defect. Without this the gate
 * counts that repair as an obligation, which is the same failure P3 shipped on its first run.
 *
 * ⚠️ THE NARROW FORM IS DELIBERATE. This repository quotes its own prior text as *"…"*, and stripping
 * every quoted span was measured to give the SAME eight sites — so the narrower rule is taken,
 * because it cannot swallow a declaration that merely happens to contain a quoted phrase.
 */
function strip_mentions(string $line): string
{
    return (string) preg_replace('/\*"[^"]*"\*/', '', (string) preg_replace('/`[^`]*`/', '', $line));
}

/**
 * P2e — every acceptance criterion says what became of it (M191).
 *
 * TWO HALVES, AND THE SECOND IS WHY THE FIRST MEANS ANYTHING. Each criterion must END in Built, Queued
 * or Not planned, a Queued one naming rows the line holds. And the corpus is pinned, count and digest:
 * a rule reading only the criteria that exist goes green when a whole feature's criteria are deleted,
 * because a deleted promise is one fewer line to check.
 *
 * @param  list<array{path: string, number: string, line: int, phase: ?array{line: int, text: string}, criteria: list<array{line: int, text: string}>}>  $features
 * @param  array{live: array<string, true>, known: array<string, true>}  $ids
 */
function p2e_acceptance_criteria(array $features, array $ids): void
{
    $sites = [];
    $clean = true;

    foreach ($features as $feature) {
        foreach ($feature['criteria'] as $ordinal => $criterion) {
            $sites[] = [
                'identity' => $feature['path'].'#feature-'.$feature['number'].'#'.($ordinal + 1),
                'where' => $feature['path'].':'.$criterion['line'],
            ];

            $error = disposition_error(last_disposition($criterion['text']), $ids, 'it is a stated product promise');

            if ($error !== null) {
                $clean = false;
                fail('P2e criteria', sprintf('the criterion at %s:%d %s', $feature['path'], $criterion['line'], $error));
            }
        }
    }

    pin(
        'P2e criteria',
        'acceptance criteria',
        identify($sites),
        MIN_ACCEPTANCE_BULLETS,
        EXPECTED_ACCEPTANCE_BULLETS,
        DIGEST_ACCEPTANCE_BULLETS
    );

    if ($clean) {
        pass('P2e criteria', sprintf('%d criteria, each saying Built, Queued or Not planned', count($sites)));
    }
}

/** The word a sound disposition opens with, or null when it opens with none of the three. */
function disposition_word(?string $inner): ?string
{
    if ($inner === null || preg_match('/^('.implode('|', DISPOSITION_WORDS).') — /u', $inner, $m) !== 1) {
        return null;
    }

    return $m[1];
}

/**
 * The body of the italic parenthetical that ENDS this text, or null when the text ends in none.
 *
 * Shared by all four coverage rules, so the suffix rule — the last thing on the line, found by the
 * last opening rather than the first — is one definition and not four.
 *
 * ⛔ THE LAST, NOT THE FIRST, AND THAT IS M84's MENTION-VERSUS-DECLARATION TRAP. A first-match reader
 * is wrong in both directions: a line whose prose opens with an incidental parenthetical hides its
 * real disposition behind it, and — the worse half — a line that merely QUOTES a disposition
 * discharges itself. A declaration is the one at the END; everything earlier is prose.
 *
 * ⚠️ WHY THIS IS NOT AN ANCHORED REGEX. A pattern anchored at both ends passes only by luck: a line
 * carrying an inner `)` earlier on (`docs/PRD.md`'s Owner/Editor dashboard criterion does) stops a
 * `[^)]+` body in the wrong place. A last-match search plus a suffix test has no such dependency.
 */
function last_disposition(string $text): ?string
{
    $trimmed = rtrim($text);

    if (! str_ends_with($trimmed, ')*')) {
        return null;
    }

    $opens = strrpos($trimmed, '*(');

    if ($opens === false) {
        return null;
    }

    return substr($trimmed, $opens + 2, -2);
}

/**
 * P6 — the committed line carries no marker that would arm the next generation.
 *
 * ⚠️ NOT A DUPLICATE OF THE GENERATOR'S OWN GUARD, AND THE DIFFERENCE IS THE POINT. That one refuses
 * to WRITE a self-arming document; this one refuses to accept one that is already ON DISK. A hand
 * edit is precisely the gap between those two, and this file exists because hand edits happen.
 */
function p6_self_arming(): void
{
    $lines = explode("\n", read_or_die(PIPELINE));

    foreach ($lines as $i => $line) {
        if (str_starts_with($line, '<!-- pipeline:')) {
            fail('P6 self-arming', sprintf(
                '%s line %d starts a marker at column 0. The generated file would be harvested on the '
                .'next run, making it its own input.',
                PIPELINE,
                $i + 1
            ));
        }
    }

    pass('P6 self-arming', sprintf('%s carries no line-start marker over %d line(s)', PIPELINE, count($lines)));
}

/**
 * P8 — the generated line is cited by its row ids, never by its line numbers (M218, `R-a06e5589`).
 *
 * ⛔ A LINE CITATION INTO THE GENERATED FILE GOES WRONG WITHIN AN INCREMENT OR TWO, AND NOTHING ELSE CAN
 * SEE IT. `scripts/pipeline.php` re-ranks the line at every close-out, so the row at a given line changes
 * while the line itself stays alive, and `scripts/citation-liveness-lint.php` checks only that a cited
 * line is alive, never that it still says what the citing sentence claims. That gate also excludes
 * `docs/claims/**` from tier 1, which is where the last such citation lived: `D38`'s, which pointed at
 * line 50 and was wrong the day it was written, because in the commit that wrote it line 50 held a
 * different row. A row id lasts as long as the row does, and the generator already cites decisions by
 * id for the same reason.
 *
 * WHAT IT READS: every file in the generator's corpus, code as well as prose, because a comment cites as
 * readily as a paragraph. Then three files the generator does not read: the backlog, the decisions file
 * and `CLAUDE.md`. The generated file is not in the corpus, so it is never read. Neither are the claim
 * ledgers or the archive: those are records of what was true when they were written, and the claim
 * template already forbids the citation there.
 *
 * ⚠️ NO FLOOR OF ITS OWN, ON PURPOSE. The list is the generator's, and P5 already floors it; every path
 * in it must be readable or this refuses, because a partial read is a smaller corpus that reads as clean.
 */
function p8_queue_cited_by_row(array $document): void
{
    if (! isset($document['corpus']) || ! is_array($document['corpus'])) {
        cannot_measure('P8 has no corpus from the generator, so it would have to walk a tree of its own.');
    }

    $paths = array_values(array_unique(array_merge(
        array_values(array_filter($document['corpus'], 'is_string')),
        [BACKLOG, DECISIONS, IMPERATIVES]
    )));
    $scanned = 0;

    foreach ($paths as $path) {
        if (! is_file($path)) {
            cannot_measure(sprintf(
                'P8 cannot read %s, so it would rule over a smaller corpus than the generator\'s and read as clean.',
                $path
            ));
        }

        $scanned++;

        foreach (explode("\n", (string) file_get_contents($path)) as $i => $line) {
            if (preg_match_all(QUEUE_LINE_CITATION, $line, $found) > 0) {
                fail('P8 queue cited by row', sprintf(
                    '%s line %d cites %s by line number (%s). That file is re-ranked at every close-out, so the '
                    .'row at a line changes while the citation still resolves. Cite the row by its R- id instead.',
                    $path,
                    $i + 1,
                    PIPELINE,
                    implode(', ', $found[0])
                ));
            }
        }
    }

    pass('P8 queue cited by row', sprintf('%d file(s) cite %s by row, never by line', $scanned, PIPELINE));
}

/**
 * P7a — every row in the line carries a tier, and no class has an allowance.
 *
 * ⚠️ READS `rows` ONLY, NEVER `off_the_line`. A done or n/a row is not work, and demanding a priority of
 * finished work would be red on arrival for every row that finished before tiers existed.
 *
 * ✅ THE RESIDUE IS GONE (M94). `M93` let untiered DEFECT rows through up to a pinned one-way count, because
 * tiering the ledger row by row was its own increment. `M94` tiered every one and deleted the count, so a
 * ledger row is now refused exactly as a plan row or a decision row is.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function p7a_tiered(array $rows): void
{
    $bad = 0;

    foreach ($rows as $row) {
        if ((string) ($row['tier'] ?? '') !== '') {
            continue;
        }

        $bad++;
        fail('P7a tiered', sprintf(
            'the %s row `%s` carries no tier. A plan marker takes `tier=`, an open decision carries the token '
            .'on its heading line, and a ledger row carries **Tier: x.** after its Filed-by clause.',
            (string) ($row['class'] ?? 'unknown'),
            (string) ($row['id'] ?? '?')
        ));
    }

    if ($bad === 0) {
        pass('P7a tiered', sprintf('all %d row(s) in the line carry a tier', count($rows)));
    }
}

/**
 * P7b — every open decision is a row in the line, and every decision row has an open decision behind it.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array{open: list<string>, answered: list<string>}  $split
 */
function p7b_decisions(array $rows, array $split): void
{
    $rowIds = [];

    foreach ($rows as $row) {
        if (($row['class'] ?? '') === 'decision') {
            $rowIds[] = (string) $row['id'];
        }
    }

    $missing = array_values(array_diff($split['open'], $rowIds));
    $orphans = array_values(array_diff($rowIds, $split['open']));

    foreach ($missing as $id) {
        fail('P7b decisions', sprintf(
            '%s is open in %s and has no row in the line. A question waiting on the user is work waiting on '
            .'the user, and a queue that cannot see it is the hidden task this project realigned six times to end.',
            $id,
            DECISIONS
        ));
    }

    foreach ($orphans as $id) {
        fail('P7b decisions', sprintf(
            'the line carries a decision row `%s` with no open decision behind it in %s — answered, renumbered '
            .'or never filed. Regenerate the line in the same push that records an answer.',
            $id,
            DECISIONS
        ));
    }

    if ($missing === [] && $orphans === []) {
        pass('P7b decisions', sprintf('%d open decision(s), each a row in the line', count($split['open'])));
    }
}

/**
 * P7c — a tier, where one is written, is in the closed vocabulary.
 *
 * ⚠️ A DOUBLED TOKEN ARRIVES HERE AS ONE VALUE JOINED WITH A PIPE, which no vocabulary contains — so a
 * row carrying two tiers is refused by name rather than silently resolved to whichever came first.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function p7c_tier_vocabulary(array $rows): void
{
    $bad = 0;

    foreach ($rows as $row) {
        $tier = (string) ($row['tier'] ?? '');

        if ($tier === '' || in_array($tier, TIERS, true)) {
            continue;
        }

        $bad++;
        fail('P7c tier vocabulary', sprintf(
            '`%s` declares the tier "%s"; the vocabulary is %s.',
            (string) ($row['id'] ?? '?'),
            $tier,
            implode(', ', TIERS)
        ));
    }

    if ($bad === 0) {
        pass('P7c tier vocabulary', 'every written tier is one of '.implode(', ', TIERS));
    }
}

/**
 * P7d — a row does not await a decision LESS URGENT than itself (M108).
 *
 * ⛔ THE DEFECT IS DIRECTIONAL, AND A SYMMETRIC RULE WOULD BE WRONG. An `early-testing` row parked
 * behind a `before-launch` question is published in the Next section every session is pointed at,
 * while the only thing that can unblock it is queued two tiers down — that is the failure. The
 * INVERSE is correct ordering: a later row awaiting an earlier decision gets its answer first, and a
 * `!==` rule would redden it. `M105` met the first shape three times in one sweep; retiering `D15`
 * to `early-testing` creates the second immediately, in `R-8990648c`.
 *
 * ⛔ WHAT THIS PROVES, AND THE LIMIT IS THE POINT. It proves a DECLARED await is tier-consistent. It
 * proves NOTHING about a dependency nobody declared: `R-b6b9bfa4` needs `D15` and says so nowhere, so
 * this rule passes straight over it. A gate that claims more than it measures is the decorative gate
 * `M43` found, and the way this one stays honest is by saying where it stops.
 *
 * ⚠️ GREEN ON ARRIVAL, DELIBERATELY. No row on the line violated this the day it was written — every
 * cost case the filing row cited had already resolved inside `M105` and `M106`. A rule that is red on
 * arrival can never merge (`M40`), so the proof is `scripts/mutate.php` against the controls in
 * `tests/Feature/Docs/PipelineLintControlsTest.php` rather than a live failure.
 *
 * ⚠️ P7e OWNS AN AWAITS NAMING AN ANSWERED OR UNKNOWN DECISION, and P7a and P7c own an absent or
 * mistyped tier. This rule skips both rather than double-reporting one defect under two names.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array{open: list<string>, answered: list<string>, tiers: array<string, string>}  $split
 */
function p7d_awaits_tier(array $rows, array $split): void
{
    $checked = 0;
    $bad = 0;

    foreach ($rows as $row) {
        $awaits = (string) ($row['awaits'] ?? '');

        if ($awaits === '' || ! in_array($awaits, $split['open'], true)) {
            continue;
        }

        if (! isset($split['tiers'][$awaits])) {
            cannot_measure(sprintf(
                '%s is open in %s and its heading carries no `**Tier: x.**` token, so the tier of the '
                .'question `%s` waits on cannot be read. This REFUSES rather than passing: a missing tier '
                .'would make every comparison in this rule vacuous while it reported green.',
                $awaits,
                DECISIONS,
                (string) ($row['id'] ?? '?')
            ));
        }

        $rowTier = (string) ($row['tier'] ?? '');
        $decisionTier = $split['tiers'][$awaits];

        $rowRank = array_search($rowTier, TIERS, true);
        $decisionRank = array_search($decisionTier, TIERS, true);

        if ($rowRank === false || $decisionRank === false) {
            continue;
        }

        $checked++;

        if ($rowRank >= $decisionRank) {
            continue;
        }

        $bad++;
        fail('P7d awaits tier', sprintf(
            '`%s` is tiered %s and awaits %s, which is tiered %s. The row is published as startable work '
            .'in a tier the user has prioritised, while the only thing that can unblock it sits behind every '
            .'question in %s. Retier one of the two in the push that fixes this.',
            (string) ($row['id'] ?? '?'),
            $rowTier,
            $awaits,
            $decisionTier,
            $decisionTier
        ));
    }

    if ($bad === 0) {
        pass('P7d awaits tier', sprintf(
            '%d row(s) await an open decision whose tier could be read, and none awaits one less urgent '
            .'than itself',
            $checked
        ));
    }
}

/**
 * P7e — a row that awaits a decision awaits one that is still OPEN.
 *
 * ⛔ AN ANSWERED ONE IS THE FAILURE THIS RULE EXISTS FOR. The generator leaves such a row's state alone,
 * so it would sit in the line reading as startable while its text still says it is waiting — the exact
 * shape `R-f0525946` measured, arriving from the other side. Recording an answer strips or retargets
 * every token naming it, in the same push.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array{open: list<string>, answered: list<string>}  $split
 */
function p7e_awaits(array $rows, array $split): void
{
    $checked = 0;
    $bad = 0;

    foreach ($rows as $row) {
        $awaits = (string) ($row['awaits'] ?? '');

        if ($awaits === '') {
            continue;
        }

        $checked++;

        if (in_array($awaits, $split['open'], true)) {
            continue;
        }

        $bad++;
        fail('P7e awaits', in_array($awaits, $split['answered'], true)
            ? sprintf(
                '`%s` awaits %s, which is ANSWERED. Strip or retarget the token in the push that records the '
                .'answer, or the row stays parked on a question nobody is asking.',
                (string) ($row['id'] ?? '?'),
                $awaits
            )
            : sprintf(
                '`%s` awaits "%s", which is no decision in %s. A mistyped id would otherwise leave the row '
                .'reading as ready.',
                (string) ($row['id'] ?? '?'),
                $awaits,
                DECISIONS
            ));
    }

    if ($bad === 0) {
        pass('P7e awaits', sprintf('%d row(s) await a decision, and every one is open', $checked));
    }
}

/**
 * P7f — an open decision that NAMES a row in its heading names one on the line, and is not less urgent
 * than that row (M296, `R-7d0853f5`).
 *
 * ⛔ THIS IS P7d'S INVERSE, AND IT HAS NO TOKEN TO READ. P7d judges a row that DECLARES `**Awaits Dn.**`.
 * A decision asking "which tier should `R-x` have?" declares nothing at the row: `R-e7d6f223` sat `ready`
 * while `D53`, the question of its own tier, sat three tiers below it, and `R-5ecfa6cd` sat the same way
 * behind `D51`. The only link is the id in the decision's heading, so this rule reads that.
 *
 * ⛔ AND THAT LINK ROTS, SO THE FIRST HALF IS A CITATION CHECK. A row id hashes the row's headline, so
 * rewording or striking the row changes it, and the heading then names nothing. For an ANSWERED heading
 * that is normal (`scripts/retier-payload.php` lists such ids and never fails them, since a closed row is
 * struck); for an OPEN one it means the question no longer points at its row, so it fails here.
 *
 * ⚠️ A ROW THAT AWAITS THE DECISION IS P7d'S, and a decision with no tier is P7a's and P7c's: both are
 * skipped, so one defect is never reported under two names.
 *
 * ⚠️ GREEN ON ARRIVAL, LIKE P7d: no open decision exists on the day it was written, so the proof is the
 * controls in `tests/Feature/Docs/PipelineLintControlsTest.php` and `scripts/mutate.php`, not the tree.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  array{open: list<string>, answered: list<string>, tiers: array<string, string>, names: array<string, list<string>>}  $split
 */
function p7f_named_rows(array $rows, array $split): void
{
    $byId = [];

    foreach ($rows as $row) {
        $byId[(string) ($row['id'] ?? '')] = $row;
    }

    $checked = 0;
    $bad = 0;

    foreach ($split['names'] as $decision => $ids) {
        foreach ($ids as $id) {
            $checked++;

            if (! isset($byId[$id])) {
                $bad++;
                fail('P7f named rows', sprintf(
                    '%s is open and its heading names `%s`, which is no row on the line. A row id is the hash of '
                    .'its headline, so that row was reworded, struck or closed under the question. Write the row\'s '
                    .'current id into the heading, or answer the decision.',
                    $decision,
                    $id
                ));

                continue;
            }

            $row = $byId[$id];

            if ((string) ($row['awaits'] ?? '') === $decision || ! isset($split['tiers'][$decision])) {
                continue;
            }

            $rowTier = (string) ($row['tier'] ?? '');
            $decisionTier = $split['tiers'][$decision];
            $rowRank = array_search($rowTier, TIERS, true);
            $decisionRank = array_search($decisionTier, TIERS, true);

            if ($rowRank === false || $decisionRank === false || $rowRank >= $decisionRank) {
                continue;
            }

            $bad++;
            fail('P7f named rows', sprintf(
                '`%s` is tiered %s, and %s, an open question about it, is tiered %s. The row is published as '
                .'startable work while the question of it waits behind every question in %s. Retier one of the '
                .'two, or have the row await %s, in the push that fixes this.',
                $id,
                $rowTier,
                $decision,
                $decisionTier,
                $decisionTier,
                $decision
            ));
        }
    }

    if ($bad === 0) {
        pass('P7f named rows', sprintf(
            '%d row(s) named by an open decision, each on the line and none more urgent than its question',
            $checked
        ));
    }
}

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// Measurement helpers
// ═══════════════════════════════════════════════════════════════════════════════════════════════

/**
 * The open and answered decision ids, and every OPEN decision's tier, parsed out of the decisions
 * file BY THIS GATE.
 *
 * ⛔ NOT READ FROM THE GENERATOR, AND THAT IS THE WHOLE VALUE OF P7b. See the P7 note in the header.
 * A file missing its ANSWERED heading cannot be split, and both rules that read the split would then pass
 * over an empty set — so that refuses rather than reporting green.
 *
 * ⛔ THE TIER IS PARSED HERE RATHER THAN TAKEN OFF THE DECISION ROW, AND THAT IS THE WHOLE VALUE OF
 * P7d (M108). Reading it from the generator was the cheaper route and it was rejected: `p7a_tiered()`
 * proves a decision row CARRIES a tier and `p7c_tier_vocabulary()` proves the value is in the
 * vocabulary, but NEITHER proves it is the tier the file states. A rule fed by the generator would
 * measure the generator's own parse against itself and agree with it however wrong it was.
 *
 * ⚠️ A heading carrying no tier is ABSENT from the map rather than defaulted, so P7d can refuse by
 * name instead of comparing against a value nobody wrote.
 *
 * @return array{open: list<string>, answered: list<string>, tiers: array<string, string>, names: array<string, list<string>>}
 */
function decisions_split(): array
{
    $parts = preg_split('/^## ANSWERED$/m', read_or_die(DECISIONS), 2);

    if (! is_array($parts) || ! isset($parts[1])) {
        cannot_measure(DECISIONS.' has no ANSWERED heading, so an open decision cannot be told from an '
            .'answered one — and P7b and P7e would each pass over an empty set.');
    }

    $ids = static fn (string $section): array => preg_match_all('/^### (D\d+) — /mu', $section, $m) > 0 ? $m[1] : [];

    // The tier token sits on the open decision's own heading line — the same line the id comes from —
    // so one pass over those headings answers both without a second traversal of the file. M296: so do
    // the row ids a heading names, which P7f reads (`R-7d0853f5`).
    $tiers = [];
    $names = [];

    if (preg_match_all('/^### (D\d+) — .*$/mu', (string) $parts[0], $headings, PREG_SET_ORDER) > 0) {
        foreach ($headings as $heading) {
            if (preg_match('/\*\*Tier:\s*([a-z-]+)\.\*\*/u', $heading[0], $tier) === 1) {
                $tiers[$heading[1]] = $tier[1];
            }

            if (preg_match_all(NAMED_ROW, $heading[0], $named) > 0) {
                $names[$heading[1]] = array_values(array_unique($named[1]));
            }
        }
    }

    return [
        'open' => $ids((string) $parts[0]),
        'answered' => $ids((string) $parts[1]),
        'tiers' => $tiers,
        'names' => $names,
    ];
}

function generator(): string
{
    $override = getenv(GENERATOR_ENV);

    return $override === false || $override === '' ? 'php scripts/pipeline.php' : $override;
}

/**
 * @return array{files_scanned: int, rows: list<array<string, mixed>>, off_the_line: list<array<string, mixed>>}
 */
function read_pipeline_document(): array
{
    $status = 0;
    $raw = sh(generator().' --json', $status);

    if ($status !== 0) {
        cannot_measure('the generator exited '.$status.' on --json, so there is no document to rule over.');
    }

    $decoded = json_decode($raw, true);

    if (! is_array($decoded) || ! isset($decoded['rows']) || ! isset($decoded['files_scanned'])) {
        cannot_measure('the generator did not return an object carrying rows and a file count.');
    }

    return $decoded;
}

/**
 * The roadmap's phase and status cells.
 *
 * @return list<array{phase: string, status: string}>
 */
function roadmap_cells(): array
{
    $out = [];
    $inTable = false;

    foreach (explode("\n", read_or_die(TRACKER)) as $line) {
        if (str_starts_with($line, '## ')) {
            $inTable = str_contains($line, 'Roadmap Phases');

            continue;
        }

        if (! $inTable || ! str_starts_with($line, '| ')) {
            continue;
        }

        $parts = array_map('trim', explode('|', trim($line, '|')));

        if (count($parts) < 3 || $parts[0] === 'Phase' || str_starts_with($parts[0], '---')) {
            continue;
        }

        $out[] = ['phase' => strip_emphasis($parts[0]), 'status' => $parts[2]];
    }

    return $out;
}

/**
 * The part of a Status cell that DECLARES the phase's state, as opposed to discussing it.
 *
 * ⛔ THIS RULE WALKED INTO THE MENTION-AS-DECLARATION TRAP ON ITS FIRST RUN, WHICH IS THE FOURTH
 * TIME THIS REPOSITORY HAS SHIPPED IT AND THE FIRST TIME INSIDE THE GATE MEANT TO CATCH IT. A cell
 * reading "this cell read <the in-flight token> until it was corrected" is a RECORD of a repair, and
 * a substring test over the whole cell reads that record as a fresh claim — so the gate demanded a
 * citation from the one row that had already been fixed.
 *
 * Every cell in this corpus opens with its verdict in a bold span. That span is the declaration; the
 * prose after it is commentary, and commentary is entitled to quote anything. A cell with no bold
 * span declares in the clear, so the opening runs of text stand in.
 */
function status_declaration(string $status): string
{
    if (preg_match('/\*\*(.+?)\*\*/s', $status, $m) === 1) {
        return $m[1];
    }

    return substr($status, 0, 120);
}

function is_generated_line(string $line): bool
{
    foreach (GENERATED_LINE_PREFIXES as $prefix) {
        if (str_starts_with($line, $prefix)) {
            return true;
        }
    }

    return false;
}

/**
 * The held-topic stop-list, read out of the driver rather than restated here.
 *
 * ⚠️ RESOLVED FROM THE FILE, NEVER COPIED. A second copy of this list is the defect the whole
 * increment is about: the same list has already existed in three places and drifted.
 *
 * @return list<string>
 */
function held_topics(): array
{
    $body = read_or_die(LOOP);

    if (preg_match('/const HELD_TOPICS = \[(.*?)\];/s', $body, $m) !== 1) {
        cannot_measure('no held-topic list could be parsed out of '.LOOP.'. It is the other half of '
            .'a two-way check, and half a two-way check passes for free.');
    }

    preg_match_all("/'([^']+)'/", $m[1], $found);

    return $found[1];
}

/** @return list<string> */
function dictionary_documents(): array
{
    $found = [];

    foreach (glob('docs/*.md') ?: [] as $path) {
        if (str_contains((string) file_get_contents($path), DICTIONARY_HEADER)) {
            $found[] = str_replace('\\', '/', $path);
        }
    }

    sort($found);

    return $found;
}

/**
 * Parse one document into its column rows.
 *
 * The table name comes from the nearest preceding heading that names one, which is the convention
 * `tests/Feature/Migrations/DocumentedDefaultDriftTest.php` already established over this same
 * corpus. Split on the newline character only: the pattern class for a line break matches a byte
 * that occurs inside common UTF-8 characters, and these documents are full of them.
 *
 * @return array{tables: int, cells: list<array{doc: string, line: int, table: string, column: string}>}
 */
function dictionary_parse(string $path): array
{
    $table = null;
    $inTable = false;
    $tables = 0;
    $cells = [];

    foreach (explode("\n", (string) file_get_contents($path)) as $i => $line) {
        $line = rtrim($line, "\r");

        if (str_starts_with($line, '## ') || str_starts_with($line, '### ')) {
            $inTable = false;

            if (preg_match('/`([a-z][a-z0-9_]*)`/', $line, $m) === 1) {
                $table = $m[1];
            }

            continue;
        }

        if ($line === DICTIONARY_HEADER) {
            $inTable = true;
            $tables++;

            continue;
        }

        if (! $inTable) {
            continue;
        }

        // ⛔ THE SEPARATOR TEST MUST PRECEDE THE ROW TEST. A separator row does not open with a space
        // after its bar, so testing the row shape first ends every table on its own separator and
        // yields ZERO rows from 39 tables — which reads as a clean short list rather than an error.
        if (str_starts_with($line, '|---') || str_starts_with($line, '| ---')) {
            continue;
        }

        if (! str_starts_with($line, '| ')) {
            $inTable = false;

            continue;
        }

        $parts = array_map('trim', explode('|', trim($line, '|')));

        if (count($parts) < 6 || $table === null) {
            continue;
        }

        if (preg_match('/^`([a-z][a-z0-9_]*)`$/', $parts[0], $m) !== 1) {
            continue;
        }

        $cells[] = ['doc' => $path, 'line' => $i + 1, 'table' => $table, 'column' => $m[1]];
    }

    return ['tables' => $tables, 'cells' => $cells];
}

/**
 * The code corpus a column may be used in.
 *
 * ⚠️ WIDER THAN THE APP TREE, MEASURED RATHER THAN ASSUMED. Restricting this to the app tree reports
 * 41 dormant columns; widening it reports 22. Nineteen of those were used somewhere the design pass
 * never looked, and every one would have been filed as a defect.
 *
 * @return list<string>
 */
function app_corpus(): array
{
    $out = [];

    foreach (['app', 'resources', 'routes', 'config', 'database/seeders', 'database/factories', 'tests', 'packages'] as $root) {
        if (! is_dir($root)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if (preg_match('#/(vendor|node_modules|storage|\.git|public/build|coverage)/#', $path) === 1) {
                continue;
            }

            if (preg_match('/\.(php|vue|ts|js)$/', $path) === 1) {
                $out[] = $path;
            }
        }
    }

    sort($out);

    return $out;
}

/**
 * Is this line a DECLARATION of the column rather than a use of it?
 *
 * ⛔ FOUR SHAPES, AND A PASS THAT KNEW ONLY THE FIRST FOUND SEVEN DORMANT COLUMNS WHERE THERE ARE
 * FORTY-ONE. Under-collecting here is the blind direction: it reports a dormant column as live and
 * the gate goes green over exactly the defect it was built for.
 */
function is_declaration_line(string $line, string $column): bool
{
    $trimmed = ltrim($line);

    // A comment, in every syntax this corpus uses. A document explaining a dormant column must name
    // it, so reading prose as a use lets the gate clear itself with its own warning.
    if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*')
        || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#')
        || str_starts_with($trimmed, '<!--')) {
        return true;
    }

    $quoted = preg_quote("'".$column."'", '/');

    // A fillable/guarded/hidden entry: the name standing alone.
    if (preg_match('/^'.$quoted.'\s*,?$/', $trimmed) === 1) {
        return true;
    }

    // ⛔ A CAST IS RECOGNISED BY ITS VALUE, NEVER BY ITS SHAPE, AND THE FIRST DRAFT OF THIS LINE
    // REPORTED TEN LIVE COLUMNS AS DORMANT. A cast entry and an array-literal WRITE are the same
    // bytes at line level — `'x' => 'datetime',` against `'x' => Carbon::now(),` — so a pattern
    // accepting any right-hand side swallows every write in the codebase and calls the column dead.
    // Two of the ten were being written one frame from where the gate said nothing touched them.
    // The cast vocabulary is closed and short; an expression is not in it.
    if (preg_match(
        '/^'.$quoted.'\s*=>\s*(\'(datetime|immutable_datetime|date|timestamp|boolean|bool|integer|'
        .'int|float|double|string|array|object|collection|json|hashed|encrypted[a-z:]*|decimal:\d+)\''
        .'|[A-Z][A-Za-z0-9_\\\\]*::class)\s*,?$/',
        $trimmed
    ) === 1) {
        return true;
    }

    // A column inventory: the name inside a long run of space-separated identifiers.
    return preg_match('/[\'"][a-z0-9_]+(\s+[a-z0-9_]+){4,}[\'"]/', $trimmed) === 1;
}

function column_is_used(string $column, array $corpus): bool
{
    foreach ($corpus as $path) {
        // The schema files are the declaration site by definition.
        if (str_contains($path, 'database/migrations/')) {
            continue;
        }

        $body = (string) file_get_contents($path);

        if (! str_contains($body, $column)) {
            continue;
        }

        foreach (explode("\n", $body) as $line) {
            if (! str_contains($line, $column) || is_declaration_line($line, $column)) {
                continue;
            }

            return true;
        }
    }

    return false;
}

/**
 * Split a document into blank-line-separated paragraphs.
 *
 * ⚠ explode("
") and never preg_split on a newline CLASS: `\R` and `
` match a byte that occurs
 * inside common UTF-8 emoji, and these documents are full of them — which silently shifts every
 * paragraph after the first one. A literal "
" has no such reading.
 *
 * @return list<string>
 */
function paragraphs(string $text): array
{
    $out = [];
    $current = '';

    foreach (explode("\n", $text) as $line) {
        $blank = trim($line) === '';

        // A new top-level bullet starts a paragraph too. These ledgers run dozens of consecutive
        // bullets with no blank line between them, so blank lines ALONE would put a whole increment's
        // worth of rows in one paragraph. Measured: bullet-scoping splits the corpus into 2365
        // paragraphs rather than 1733 and changes NO verdict, on this tree or on the tree at 3c0cbbe
        // — strictly tighter at no cost, which is the only kind of tightening worth taking.
        if ($blank || str_starts_with($line, '- ') || str_starts_with($line, '* ')) {
            if (trim($current) !== '') {
                $out[] = $current;
            }

            $current = $blank ? '' : $line."\n";

            continue;
        }

        $current .= $line."\n";
    }

    if (trim($current) !== '') {
        $out[] = $current;
    }

    return $out;
}

/**
 * Is this column dispositioned somewhere that also names its table?
 *
 * ⛔ BOTH TOKENS IN ONE PARAGRAPH, never merely both somewhere in the corpus. The whole defect this
 * repairs is a mention of a column in a paragraph about a DIFFERENT table discharging it.
 *
 * @param  list<string>  $scheduled  lowercased paragraphs
 */
function disposition_names_table(array $scheduled, string $table, string $column): bool
{
    $table = strtolower($table);

    foreach ($scheduled as $paragraph) {
        if (str_contains($paragraph, $column) && str_contains($paragraph, $table)) {
            return true;
        }
    }

    return false;
}

function concat_files(array $paths): string
{
    $out = '';

    foreach ($paths as $path) {
        $out .= (string) file_get_contents($path);
    }

    return $out;
}

function strip_emphasis(string $text): string
{
    return trim(str_replace(['**', '*', '`'], '', $text));
}

// ═══════════════════════════════════════════════════════════════════════════════════════════════
// Plumbing
// ═══════════════════════════════════════════════════════════════════════════════════════════════

function sh(string $command, ?int &$status = null): string
{
    $output = [];
    exec($command.' 2>&1', $output, $status);

    return implode("\n", $output);
}

function read_or_die(string $path): string
{
    if (! is_file($path)) {
        cannot_measure($path.' does not exist, so the rule that reads it would pass vacuously.');
    }

    return (string) file_get_contents($path);
}

function fail(string $rule, string $message): void
{
    global $failures;

    $failures[] = $rule;
    fwrite(STDERR, "pipeline-lint: [FAIL] {$rule} — {$message}\n");
}

/**
 * ⛔ IT RECORDS THE GROUP WHETHER OR NOT IT PRINTS, AND THAT ASYMMETRY IS THE POINT (M108). The
 * pass line's rule-group count used to be a hand-typed literal, which went wrong the moment `P7d`
 * was added — and `scripts/gate-baselines.php` parses that number out of this gate's own output, so
 * the stale copy would have been published as a baseline. Recording here and counting at the end
 * derives it. Tying the record to `$verbose` would make the count depend on a display flag.
 */
function pass(string $rule, string $message): void
{
    global $verbose, $groups;

    $groups[] = $rule;

    if ($verbose) {
        fwrite(STDOUT, "pipeline-lint: [ok]   {$rule} — {$message}\n");
    }
}

function cannot_measure(string $why): never
{
    fwrite(STDERR, "pipeline-lint: CANNOT MEASURE — {$why}\n");

    exit(2);
}
