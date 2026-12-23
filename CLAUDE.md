# CLAUDE.md — the imperatives

> **Working only under `apps/bhw-connect/`? This file is not for you.** It is Meridian's. BHW Connect's
> rules are `apps/bhw-connect/CLAUDE.md`, and the page both developers agreed to is
> `docs/working-agreement.md`.

**This file is the imperative layer and nothing else.** Every *why* — the incident that produced a
rule, what it cost, who decided it — lives in `PROGRESS.md` under `## Standing Rules`. Neither file
restates the other; when they disagree, `PROGRESS.md` holds the reasoning and this file holds the
instruction.

⛔ **THIS FILE CONTAINS NO NUMBERS, BY CONTRACT.** No increment number, no migration prefix, no
sub-decision id. Every one of them is derived — see *Numbers*, below — and a number written here is a
copy that will be wrong within days. `scripts/tracker-lint.php` R8 enforces it as a merge gate, and
`scripts/state.php --check` reports it locally.

---

## Start every session

```
php scripts/preflight.php --lane=a
php scripts/state.php
php scripts/feedback-pull.php --out=<this session's scratchpad>\feedback
```

`preflight` asserts the branch base, whether your claim is published, whether another suite is
running, and whether the tracker is safe to splice. It exits non-zero on anything blocking. Run it
again with `--with-gates --with-pint` before you push. It also says when the testing site's quarterly
restore drill is due, and never blocks on it: put a due drill to the user before the first row.

`state.php` derives the numbers and prints what is stale. Neither is a CI step, and neither belongs
in `composer run quality` — do not "fix" that by registering them.

⛔ **The pull reads the testers' New and Ongoing feedback — triage every report before the first row**, by
the feedback rule in `PROGRESS.md`'s Standing Rules: already fixed and live → `--resolve=<id> --version=<sha>`;
already queued → `--ongoing=<id>` and cite the report on its row; new → file a row (a bug `early-testing`, a
suggestion `during-testing`, a question answered in a draft the user approves) and `--ongoing=<id>`.
**Nothing but the stock fixed note reaches a tester without the user's approval** (`--user-approved`). The
token lives outside the repository, and screenshots land only in the scratchpad. No token file yet, or the
server unreachable — say so in one line and carry on; `preflight` prints the New count and never blocks on it.

⛔ **What the testers said since the last pull is triaged exactly like a new report** — a **REOPENED** report
(a tester pressed Still a problem on a fix) and a tester's **comment**. A reply to a tester goes to the user
first (`--comment=<id|reference> --note="…" --user-approved`). Relayed comments are summarised in one line and
listed only when reopened or commented on: each is cited by its **reference** on its row, and wherever the pull
takes an id, the reference may stand in for it.

## The trunk

- `main` is the trunk. `git fetch && git checkout -b <branch> origin/main` — **never** from local `HEAD`.
- PR into `main`. ⛔ **Merge only at a planned merge point, never a lone small PR** — every green run on `main`
  deploys under the testers. Between merge points a PR waits green. At a merge point, **after the user has taken the
  staging data census**, merge the batch in order, each PR on **every required check green** with each job's step count
  parsed individually, and each only once the previous deploy has finished and the site answers; **then the user takes the
  census again**. No backup is run by hand: every deploy backs the database up and counts every table's rows around
  its migration, refusing to migrate when the backup fails and staying down when a count drops — read both from its log.
- ⛔ **Migrations are additive only:** no dropped table or column, no truncate, no row delete. Staging data is never removed.
- ⛔ **`apps/` is another application's tree** — BHW Connect, its own developer's, per the ADR named
  *second-application-under-one-host*. Never claim, lint, renumber or tidy inside it, and never let a Meridian gate
  read it. A PR that changes only `apps/bhw-connect/` is its owner's to merge whenever it is green; every other PR,
  ours included when it touches theirs, keeps the merge-point rule above. Ownership and the shared paths are
  `.github/CODEOWNERS`; the rules between the two developers are `docs/working-agreement.md`.
- One worktree per agent. Never two sessions in one checkout. Never `checkout` a branch another
  worktree holds.

## Your claim is a pushed commit

- Write it in `docs/claims/lane-a.md` or `lane-b.md` — **one writer each**, and never the other's.
- `git push origin HEAD:main` **before you open the first file**. An unpushed claim does not exist.
- Before touching any shared or paired artefact, `git fetch` and read **both** claim files in full —
  not their `## Status` lines. A forward queue is a claim and does not live under that heading.
- The template and its required fields are in `docs/claims/TEMPLATE.md`. Point at it; never copy it.
- **Verify the row's evidence, its remedy and its premise separately — three answers, not one.**
  Evidence is whether the citations still resolve. Remedy is whether the prescribed fix works, measured
  before you write the test. **Premise is what the row believes about the world *around* the defect** —
  who owns a file, whether a second copy exists, whether a precondition still holds, which cases it
  carved out — and it is the half that rots while the code stays exactly as described. `preflight`
  refuses an active claim missing any of the three.
- **A row is a floor, not a census:** open every citation and look at what sits next to it.

## Numbers

⛔ **Derive them. Never read them from a sentence, including a sentence in this repository.**

```
php scripts/state.php            # increment · ADR · migration prefix · open rows · decisions
php scripts/state.php --json     # the same, for a machine
php scripts/state.php --check    # exit 1 when a generated declaration disagrees with the tree
```

The increment number comes from the `## RELEASED` headings of both claim files, truncated at each
file's `## Template` heading, and is cross-checked against merged pull-request titles. Reading the
current maximum is **not** a reservation — claim the number and push it before you use it.

⚠️ **The one namespace fact a directory listing cannot carry:** `docs/adr/` has **no gap**. Its one
reservation — H1d, the OCR provider bake-off — was filled by that ADR. `state.php` refuses to measure if a
gap appears, because a gap is either a reservation or a deletion and nothing on disk can tell them apart:
**to hold a number open, record the reservation in `state.php` first.**

Cite an ADR by **filename**, never by bare number, in any document another lane might also edit.

## Gate numbers

⛔ **They live in `docs/gate-baselines.md`, and a hand-off or claim that restates them is the defect.**
Regenerate it with `php scripts/gate-baselines.php` from a post-merge run on the trunk; reference the
file, never copy out of it. `state.php` reports how far behind the trunk that file has fallen.

## Taking a row

- **The queue is `docs/pipeline.md` — one generated line holding every remaining task, ordered by tier
  first and readiness second.** Regenerate it with `php scripts/pipeline.php`; never hand-edit it.
  `docs/backlog-triage.md` keeps its own job — the operability ranking *within* the defect segment — and
  its counts are a dated census rather than the tree. `state.php` counts the tree.
- ⛔ **Every row and every open decision carries a tier:** `before-testing` → `early-testing` →
  `during-testing` → `before-launch` → `after-launch`. **Take work from the most urgent tier that has open
  work** — the line's Next section names it — and group the rows of one tier into an increment by file
  overlap. A row is filed with `**Tier: x.**` after its Filed-by clause, a marker takes `tier=`, and an open
  decision carries the token on its heading line. **A retier out of `before-testing` records its reason at
  the row.**
- **A row whose remaining work is a user decision says so by name** — `**Awaits Dn.**` on the row,
  `decision=` on a marker — and the line shows it blocked on that decision. **Every open decision is itself
  a row.**
- ⛔ **An open item found in any document is filed as a row or a decision the moment it is found. No
  document may hold an unqueued obligation.** A threat-model item, a runbook gap, a product question and a
  stale sentence claiming something is unbuilt are all work, and the line cannot see work that lives only
  in prose.
- ⛔ **A branch push that changes `PROGRESS.md`, `docs/claims/decisions.md`, or any row's tier, awaits or
  liveness regenerates `docs/pipeline.md` in the same push.** The first two sit in `paths-ignore`, so a stale
  line reaches the trunk with no run to notice it. **Recording an answer also strips or retargets every Awaits
  token that names it, and performs every retier it answers at the row itself**, written on the answer's
  *What the answer files* line as `` `R-x` retiered `tier` `` — the shape `state.php --check` reads.
- ⛔ **Between merge points, a push straight to `main` — a claim, a held record, an answer recorded between
  pull requests — carries `paths-ignore` files only.** The line and the backlog are not in that list, so a
  push carrying either runs CI and deploys under the testers: a merge outside a merge point. An answer
  recorded there leaves its retiers, its Awaits edits, the work it files and the line to the increment's own
  pull request, which makes them and regenerates the line in the same push.
- ⛔ **The session that closes the last open `before-testing` row tells the user the app is ready for a
  testing server** — a push notification, then the Testing Server Checklist page, sent to them as a file.
  **It is owed ONCE, by that session, and the gate records that it was sent.** The zero is not the signal
  on its own: `docs/pipeline.md`'s `Notified:` line is, and a `done` marker at its point of truth is what
  sets it. `state.php` and the generated hand-off say *send it* only while that line reads `no`.
  ⛔ **Never send it because a tier reads zero.** Read the `Notified:` line first.
- **`scripts/pipeline-lint.php` gates that line on every push, and it runs on the host.** It refuses a
  hand edit, a roadmap phase claiming work in flight without naming a row still in the line, a second
  queue, a held row missing from either the line or `loop.php`'s stop-list, a documented column that
  exists, is used by nothing and is scheduled nowhere, a row or open decision with no tier or an unknown
  one, an open decision missing from the line, a row awaiting an answered or unknown decision, and an
  open decision whose heading names a row that is not on the line or is more urgent than the question.
  ⛔ **It proves that what is written down is queued — never that everything worth writing down has
  been.** An obligation living only in a document no rule reads is still invisible to it.
- A plan item enters the line by a marker at its **point of truth**, never by a second list. The
  grammar is in `scripts/pipeline.php`'s header. A marker inside a table or a list breaks the render,
  so it goes at the end of the section it governs and carries its own title.
- Decisions live in `docs/claims/decisions.md`. When something is genuinely the user's call, **append
  the question, two or three real options and your recommendation, then take the next row in the same
  turn.** Never idle on a question, and never re-ask an answered one.
- ⛔ **Ask every decision in the session that files it.** Before that session ends, put it to the user by
  name — in plain words, with its options and your recommendation — and record the answer the moment it
  comes. One left unanswered is asked again first thing by the next session, before any row it blocks.
  **Never leave a decision unasked, and never read the board at the user:** ask the questions themselves, a
  few at a time, never a count or a list of ids. A recommendation creates work as often as it ratifies what
  is built, so recording an answer files that work with a tier, in the push that carries the line.
- **A held row is unscheduled, not invisible.** It sits in the line, in its position, with its blocker
  named. Do not start one, do not offer it as the next step, and do not re-derive its blocker for the
  user — it becomes work only on their explicit signal. **Progress is counted over the whole pipeline,
  held rows included**, and the generator refuses a held row that names no blocker.
- When a phase's remaining rows are all held, start the next phase without asking.

## Where each gate actually runs

| Gate | Where |
|---|---|
| Pint | **Host, bare `vendor/bin/pint --test`.** The scoped form every hand-off used to prescribe misses `scripts/`, `config/`, `routes/` and `bootstrap/` entirely. |
| PHPStan | Container only, and it scans `app`, `database` and `routes` — a `scripts/`-only or test-only diff cannot move it. Say that instead of quoting an unchanged number. |
| The lint gates | **Host.** Inside the app container `RecursiveDirectoryIterator` descends the Windows bind mount only partially, and a gate with no floor reports `passed` while blind. |
| Vitest | Cannot run on the host. Container, `--pool=forks`. |
| Storybook axe | Cannot run in the musl node container — glibc Chromium fails `ENOENT` with the binary present. |
| E2E | `docker compose run --rm e2e`. A full local run takes hours at one worker, so run the specs your diff reaches and **say which**. |
| BHW Connect | **Host**, in `apps/bhw-connect`: `npm ci`, then `npm run lint`, `npm run typecheck`, `npx vitest run` (its own Vitest, unlike Meridian's). Its database cases need `docker compose up -d` there and `BHW_TEST_DATABASE_URL`. In CI, the `bhw-connect` job — which skips itself and still reports success on a PR that leaves the folder alone. |

## Prove a gate you just wrote

⛔ **A green gate proves nothing about a gate you have just written. Only a deliberate defect that
turns it red does.** Use `php scripts/mutate.php` — it takes its tokens from files so no shell can eat
them, aborts unless the sha256 moves, refuses to run beside a live suite, and restores by byte
comparison rather than `git checkout --`.

**Commit the mutation.** Left in the working tree, a diff-based check still sees the unmutated file at
the parent commit and accidentally gives the right answer.

## Traps on this host

- **`HEAD~1`, never `HEAD` followed by a caret.** PHP's `exec()` runs through `cmd.exe`, where the
  caret is the escape character, so the caret form silently resolves to `HEAD` itself — and
  `rev-parse --verify` still succeeds, so no guard fires.
- **`wc -l`, never `grep -c`** — `grep -c` exits non-zero on zero matches and reads as a failure.
- **A pipe hides the exit status.** Capture it, or read `PIPESTATUS`.
- **`/tmp` is shared between lanes and is invisible to Windows PHP** — use the session scratchpad.
- **Git Bash rewrites a value that starts with `/` into a Windows path** before a native program sees it —
  an argument, and an environment variable too (`/bhw-connect` arrived as `C:/Program Files/Git/bhw-connect`).
  `MSYS_NO_PATHCONV=1` for arguments, `MSYS2_ENV_CONV_EXCL=<NAME>` for a variable.
- **The tool layer collapses doubled backslashes**, so build an escape as a character code rather than
  writing one. A quoted heredoc is otherwise safe; verify the bytes afterwards.
- **Never split lines on the regex newline class without the unicode modifier.** It matches a byte that
  occurs inside common UTF-8 emoji, and silently shifts every line number after the first one.

## Merging

- **Every required check green, each job's step count read individually.** A job reporting no steps never acquired a
  runner and proves nothing.
- **A push filtered out by `paths-ignore` produces no run at all.** Read that as *correctly skipped* —
  never as *pending*. Require a positive count of completed checks equal to the required set, never merely "none incomplete".
- **The required set is `main`'s ruleset, not `ci.yml`.** `Boundary (from main)` is its own workflow, and it runs from
  `main`'s copy, so a change to it judges nothing until it merges: check that pull request's label by hand, with the
  script's `--events-file`.
- **A pull request changing only BHW Connect skips Meridian's jobs, which report skipped with no steps, and so does a
  push to `main` whose every other path a green run on `main` already judged.** There it is correct, and CI's `scope`
  job says why. On any pull request that changes Meridian, no steps still means no runner.
- ⛔ **A squash merge must land the surgery marker on a line of its own, and neither default does it.**
  An empty `--body` discards the commit bodies outright; GitHub's *default* body renders each commit
  subject as `* <subject>`, which demotes the marker off line start — the trunk then carries the text
  and the gate matches nothing. **Pass an explicit `--body` whose first content line is the marker.**
  The gate also accepts it behind a single `* `, `- ` or `+ `, so a web-UI merge arms it too; an
  indented or mid-sentence mention still does not, deliberately.
- ⛔ **Never put the marker in the PR title.** The merged-title cross-check in `scripts/state.php`
  anchors on the increment-number prefix, so a marker in front of it silently drops that pull request
  out of the second, independent source for the increment number — trading the surgery gate for a
  numbering collision.

## The tracker

- Status bullets are **pointers**. An increment's full record belongs in the claim file and in
  `PROGRESS_ARCHIVE.md`.
- Each lane edits **only its own status block and its own hand-off line**, and never reformats the
  other's.
- ⛔ **A large removal from `PROGRESS.md` requires the surgery marker at the start of a line in the
  commit message, and it must survive onto the trunk.** Mentioning it mid-sentence deliberately does
  not count. **Large is measured in bytes as well as lines, and the byte half is the one that catches
  this file** — its hand-off and status bullets are single lines thousands of bytes long, so a few
  dozen of them outweigh hundreds of ordinary ones. `scripts/tracker-lint.php` holds both limits and
  prints both deltas on every run; read them there rather than restating either here.
- **Split by pre-measured line index, never by search.** These files contain verbatim examples of their
  own anchors; that is how a search once deleted a thousand lines and merged green.
- ⛔ **Prove the move with `scripts/tracker-surgery.php`, and never by hand.** It holds the assertions —
  a counted multiset of line hashes, exact byte conservation with the added bytes stated rather than
  inferred, the paths touched, and an independent slice hash — and it **refuses with a distinct exit
  status rather than passing** when it cannot measure. Run it while both files are still uncommitted:
  the paths arm reads the working tree, so it sees nothing once the change is committed. Every surgery
  before it hand-rolled this check and threw it away, and most of those checks were wrong on their first
  run against a correct tree. Never prove a move by "the archive got bigger", and never with a tolerance.
- **Do not cite line numbers in a file you are editing.** Counts and filenames are stable; line numbers
  are not.

## Closing out

⛔ **A change a person can see ships its version and its notes in the same pull request.** Bump `VERSION` — a fix the
last number, a new feature the middle one — and put the release's entry at the top of `database/data/releases.json`, in
the plain words a tester reads in What's new. `ReleaseNotesFileTest` refuses notes whose newest entry disagrees with
`VERSION`; every deploy copies them into the `releases` table.

1. Close the row in `docs/feature-backlog.md`, and **file anything you decided not to fix, the moment
   you decide it.**
2. Release your claim in `docs/claims/lane-a.md`, recording how the prediction fared — including the
   parts that were wrong.
3. Regenerate `docs/gate-baselines.md` from your own post-merge run.
4. Update only your own status block, run `php scripts/pipeline.php` — the bullet you prepend moves the
   markers the line cites — then `php scripts/next.php --lane=a --write`, and push them together.
5. Mark Resolved the testers' reports whose rows you closed —
   `php scripts/feedback-pull.php --resolve=<id|reference> --version=<sha>` — **only once the deploy is live**;
   the reporter and everyone in the thread are told at once. A relayed report is resolved by the reference its
   row cites.
6. End with a three-to-five bullet status and the bare next-prompt line.

⛔ **A fix to a user's comment is announced by name.** The close-out quotes the comment, says it is fixed
and where it is live, and gives the exact clicks to check it. Until the user confirms it, the next session
opens with that check — before any step that depends on it, and before asking for anything that step needs.
Say what a step is *for* in one line before any question about its inputs.

## Signalling

- Before **any** pause, say in one line what is running, roughly how long, and that nothing is needed
  from the user yet. Use the word *wait*.
- Say **done** when it returns, before the results. Mark **your turn** when the turn is genuinely
  theirs. Never end ambiguous.
- The next prompt is owed when the **work** is done, not when the user asks a question. A question is
  not a stop instruction.

## Design

- One shared design system across every page — app shell, component library, tokens. Any exception
  needs a written rationale.
- Every page ships fully styled from shared components. Do not re-ask "styled or unstyled?".
