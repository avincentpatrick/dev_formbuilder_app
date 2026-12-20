# LIPH analytics and readability

Phase 0 worksheet, completed 20 December 2026. Card: Local Investment Plan for Health, on the card standard
(`docs/CARD_STANDARD.md`).

Reader question: **What does this area plan to invest in for health, and who is expected to pay?**

## Source and release

| Item        | Finding                                                                                                                              |
| ----------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| Publisher   | DOH, Local Investment Plan for Health Information System (LIPHIS v3)                                                                 |
| Extract     | Snapshot of 29 October 2026, with its own dictionary, manifest and checksums                                                         |
| Coverage    | One three-year cycle, 2026-2027-2028; one plan record per province or independent city                                               |
| Release     | `liph-2026-2028`, approved for publication by the owner on 20 December 2026                                                          |
| Privacy     | No people in the extract. Its README asks that row-level data with office and role not be published; only counts per plan are loaded |
| Reuse terms | Not stated in the extract                                                                                                            |

## Peso amounts are not published

⛔ The owner decided this on 20 December 2026: **counts of planned items, no peso totals.**

Costs are typed by hand as quantity and unit cost, and some entries are impossible. Added up as encoded,
the plans exceed any real budget many times over. LIPHIS flags suspicious lines itself, but leaving those
out still gives totals that cannot be right, and the total keeps changing with any cut-off chosen. A cut-off
of our own would also remove real hospital projects. Counts and shares of items do not depend on cost.

Pesos can be added from a corrected extract, as a new release. Never compute one from this release.

## What is loaded

`db/load-liph.mjs` reads `liph_list`, `analytics_rollup` and three code lists. `analytics_rollup` is the
source's own summary, with the same numbers as the LIPHIS dashboard. The line-level files are not needed,
so free text is never copied to the server, and no facility, office or role enters the database.

| Data point    | Field                     | Unit             | Meaning and limits                                                                         |
| ------------- | ------------------------- | ---------------- | ------------------------------------------------------------------------------------------ |
| Planned items | `total`                   | Count            | One thing to be funded in one year. Deleted lines are already excluded by the source       |
| Payer         | `fund_source_id`          | Seven codes      | Code 7, `UNFUNDED`, is shown as “No funding source yet” and is never called a payer        |
| Program       | `program_id`              | 32 codes         | The twenty MOH-BARMM programs are shown as one line                                        |
| Expense type  | `expense_cat_id`          | Three codes      | Capital outlay, personal services, other operating expenses                                |
| Year          | `aop_year`                | 2026, 2027, 2028 | Never added together: a continuing item is listed in each year                             |
| Plan          | `list_id`, `prov_huc_icc` | Place            | Independent cities go to the city's own place, with its province-level area as `node_code` |

Each breakdown counts the same items again, so the loader checks every row against all of them and the page
never adds them.

## States

| State              | Rule                                                                                                                                                                                                         |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| No items           | The plan record exists and has no items for the year. Never “no plan”, “not yet” or zero pesos: many of these records carry the same status as plans with items, so the items may be missing from the source |
| Starts later       | The page opens on the first year that has items, and names the empty years                                                                                                                                   |
| Not supported      | Municipalities, component cities and city districts plan inside their province or city; barangays and congressional districts have no plan                                                                   |
| Retired place code | Seven codes of renamed, moved or divided areas are left out. Only the former Negros Oriental code holds items; they may repeat its current plan. The loader reports how many                                 |

Review status: almost all 2026 items were verified by a DOH regional office (CHD). Almost all 2027 and 2028 items were
validated by a DOH representative. A few hundred pending items are in the source's own summary and stay in.

## Excluded

Costs and the source's cost flags, monitoring (two records), comments, free text, facilities, encoder roles, lock
tables, and any ranking of places.

## Open

1. Corrected costs from the LIPHIS team, before any peso figure. (owner)
2. Whether the items under the former Negros Oriental code are real or repeated. (LIPHIS team)
