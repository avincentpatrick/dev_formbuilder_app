# Working agreement — two applications, one repository, one server

**For:** both developers — avincentpatrick (Meridian) and jongsky25 (BHW Connect). Plain rules, no
Meridian jargon. Why it is set up this way is `docs/adr/0024-second-application-under-one-host.md`; the
decisions behind it are `D172`–`D185` and `D211` in `docs/claims/decisions.md`. Changes to this page are
avincentpatrick's to make, and they tell jongsky25 (`D211`).

## Handed over (2026-11-05)

BHW Connect runs wholly on the testing server — its code, its database, its admin sign-in and its
settings — and it is jongsky25's (`bhw-handover`; the decisions are `D198`, `D199`, `D204`, `D206`,
`D207` and `D209`). His lines are back in `.github/CODEOWNERS`, and every section below applies as
written. **What is yours, where everything lives and your first-day steps:**
`apps/bhw-connect/docs/HANDOVER.md`.

## 1. Who owns what

- **Everything under `apps/bhw-connect/` is BHW Connect's — jongsky25's.**
- **Everything else is Meridian's — avincentpatrick's.**
- **Shared:** `apps/bhw-connect/ops/`, BHW's deploy. Each of you needs the other's label there.
- **avincentpatrick's alone, since `D211`:** `.github/`, `deploy.ps1` and this page. A change here can take BHW
  down too, so they tell jongsky25 first, but it waits for nobody. A change here from jongsky25 needs their label.

Ownership lives in `.github/CODEOWNERS`. You never need the other person for a change on your own side. A
pull request that touches the other person's files, or a shared one, needs **their** approval: they add
the label `boundary-approved` to it. CI's **Boundary (from main)** check reads that, and that the label was
added by the right person. It runs from `main`'s copy of the rule, so a pull request can't change the rule that
judges it, and it runs again by itself when the label changes. If you push new commits after they approved, ask
them to remove the label and add it again.

## 2. One trunk

Branch from `origin/main`. Open a pull request into `main`. Merge only when every required check is green.
Never push to `main` directly, and never force-push a branch someone else works on.

## 3. What a merge does

Every merge to `main` deploys to the testing server, `https://iconnect.com.de` (`staging.pitahc.gov.ph` until `D216`).

- **A BHW-only merge** — only files under `apps/bhw-connect/` — rebuilds and restarts **only BHW**, once `main`'s
  checks have run. When nothing of Meridian has changed since `main`'s last green run, Meridian's checks skip
  themselves on `main` as they do on the pull request, and it is live in about 10–15 minutes (predicted from
  the pull-request runs; measured on the first such merge after `M284`). When Meridian has changed since, they
  run first, and it takes 30–60 minutes. Meridian is not touched and its testers notice nothing. jongsky25 may
  merge one **whenever its checks are green**.
- ⚠️ **Except after a failed deploy.** If the last Deploy run on GitHub is red, the next merge of any kind
  takes Meridian's full path, with a short maintenance window. Look at the last Deploy run first; if it is
  red, tell avincentpatrick before merging.
- **A Meridian merge** follows Meridian's own merge points (the testers are told), and never touches BHW.
- **A merge that touches both sides** does both, so it follows Meridian's merge points. Ask first.

## 4. How BHW is tested and shipped — from a phone

1. Your AI session runs the checks: `npm ci`, `npm run lint`, `npm run typecheck`,
   `npx vitest run`, and the build the way CI builds it (the command is in `apps/bhw-connect/CLAUDE.md`).
2. Open the pull request. CI's **BHW Connect** check repeats all of it. Meridian's checks skip themselves and
   show as passed, and the secret scan still runs, so it takes minutes. A change under `ops/` is shared, so it
   runs them all and takes about 30–40 minutes.
3. Green → merge it.
4. Look at it on `https://iconnect.com.de/bhw-connect` about 10–15 minutes later, or 30–60 when Meridian has
   changed since `main`'s last green run (§3). **Staging is BHW's preview.**
5. Broken? Either open a revert pull request (one more CI run), or ask avincentpatrick to roll back on
   the server — seconds, no rebuild.

## 5. The database

- `bhw_connect` is BHW's; `meridian` is Meridian's. Neither application ever connects to the other's.
- Schema changes are SQL files in `apps/bhw-connect/supabase/migrations/`, applied automatically at
  deploy. **Additive only on the testing server**: no dropping a table or column, no TRUNCATE, no
  DELETE FROM, no type change, no rename. CI refuses them. If one truly has to remove data, its first line
  is `-- bhw:destructive`, and avincentpatrick must approve the pull request.
- **Data never goes into git** — the repository is public and the BHW dataset is personal data. A new
  data load is prepared in your AI session, sent to avincentpatrick privately (for example a shared
  Drive file), and loaded on the server by them.
- **For development you never need the real data.** The committed development copy — the live schema
  and made-up figures (`D207`) — builds a local database, and CI builds the same one for every pull
  request (`apps/bhw-connect/CLAUDE.md`, *Database*).

## 6. Secrets

Never in git, never in chat. BHW's live settings are in a file on the server, `C:\meridian\bhw\.env`.
Two kinds of setting live there.

**BHW's own settings: jongsky25's, set in GitHub (`D199`).** These are the AI providers' keys
(`GEMINI_API_KEY`, `GROQ_API_KEY`, `OPENROUTER_API_KEY`, `MISTRAL_API_KEY`), `CRON_SECRET` and
`USAGE_EVENTS_IP_SALT`.
- **Where they live:** each is a repository secret named `BHW_<NAME>`, set under the repository's Settings →
  Secrets and variables → Actions.
- **When they reach the server:** every deploy writes them into the file before BHW's deploy runs. For a
  changed key with no code change, run the **BHW Connect settings** workflow from the Actions tab
  (`gh workflow run bhw-settings.yml`). It writes them and restarts BHW, and it deploys nothing.
- **An unset secret keeps the server's value**, so a key can't be blanked by accident. The log shows which
  names changed, never a value.

**The server's own settings: avincentpatrick's, set on the box.** These are the database address, PostgREST's
keys, and every `NEXT_PUBLIC_` value, which the build compiles in.

**A new BHW setting** is a line in `apps/bhw-connect/.env.example` and a note in the pull request.
- To make it one of the GitHub-managed ones, add it to `ops/write-settings.ps1`'s list and to both workflows.
  `tests/Feature/Deploy/DeployWorkflowTest.php` holds the three equal.
- Otherwise avincentpatrick adds it on the server before the merge.

**Trust.** Anyone who can set repository secrets can set Meridian's too, and a workflow change can read any
secret. That is why a change to `.github/` from jongsky25 needs avincentpatrick's label (§1). That rule covers what
merges. A workflow on a branch runs when it is pushed, with no pull request, so this still rests on trust
between the two of you.

## 7. Each application keeps its own things

- Its own `package.json` and lockfile; no shared installs. BHW never imports from Meridian's folders, and
  Meridian never imports from `apps/`. The only contract between the two is Meridian's "who is signed in"
  endpoint (from phase P3) and the links in each other's menus.
- Its own documents and decisions. BHW's stay in `apps/bhw-connect/docs/`. Meridian's tracker, claims,
  queue, decisions, version number and release notes are Meridian's own bookkeeping; BHW never edits them
  and is never asked to.
- Its own look. BHW keeps its own design.

## 8. URLs inside BHW

BHW is served under `/bhw-connect`. Links made with `next/link`, `router.push` and `redirect()` get the
prefix by themselves. A raw `<a href="/…">`, a `fetch("/…")` or a `window.location` change does not:
wrap it in `withBasePath()` from `apps/bhw-connect/lib/base-path.ts`. A test fails on the literal ones.

**Changing at the switch to three addresses (`D236`, the user's decision of 2026-11-26).** BHW becomes
**iConnect Analytics** at the root of `analytics.iconnect.com.de`, with an empty base path. Its home page
becomes the portal at `iconnect.com.de`. Meridian becomes **iConnect Collection** at
`collection.iconnect.com.de`. Keep `withBasePath()` everywhere: CI still builds BHW under `/bhw-connect`
until BHW's own specs stop naming it. On the portal host, `/admin`, `/api/v1`, `/api/platform`, `/oauth`
and `/auth` stay Collection's. Collection's sign-in reaches BHW through a pass, the cookie
`iconnect-signin`, which `/api/v1/auth/whoami` accepts as it accepts the session today. The server side
is avincentpatrick's (Meridian's runbook §8.5). What changes inside `apps/bhw-connect/` is jongsky25's.

## 9. When the trunk breaks

If `main` is red because of your side, fix it forward or revert within the day. The other person may
revert your merge if it blocks theirs — and tells you.

## 10. Reachability

Be reachable within a working day for a label, a load, a secret or a rollback.
