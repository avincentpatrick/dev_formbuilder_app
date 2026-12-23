# Charts on the analytics pages

The dashboards say much in words that a chart says faster. They get charts one page group at a time, each
behind a switch that is off by default. This page holds what those charts share, and what each switch turns on.

| Switch                | Pages                                         | Default |
| --------------------- | --------------------------------------------- | ------- |
| `BHW_ANALYTICS_FHSIS` | Health services, at every level it reports on | off     |

## Health services (`BHW_ANALYTICS_FHSIS`)

`components/health-services/analytics-dashboard.tsx` takes the place of `area-dashboard.tsx`, which is
untouched and is what the switch goes back to. From the top:

1. **Headline measures.** Eight tiles: the rate, its counts, and a strip with this area, its region or
   province, the Philippines, and a grey dot for each area beside it. A tile links to its row in the table.
2. **Program scorecard** (not on a city or municipality). The areas below this one by fifteen measures, one
   for each program with a percentage and a few more. Read in one query (`getFhsisScorecard`), totals only.
3. **Leading reported causes of illness.** The ten diseases with the highest reported rates, beside the region
   or province and the Philippines. It is on every program's page; the Diseases program has no second chart of
   the same rates. It puts causes in order, never places. An area without disease rates has none.
4. **One program.** Its percentages as dots against the larger areas, its counts in a figure of their own,
   and other rates as the bars they were. The definitions table is closed under them.
5. **Area comparison.** The bars as they were and, above them, **every area** inside this one on one scale: a
   line for each level, the areas with a value out of all of them, and the lowest and highest in a table.
   Areas over 100% are counted at the end of the line with †, not placed on it: one area at 2,000% would
   press all the others together. There is no average and no ranking. The CSV and XLSX name every area.
6. **Age and sex breakdowns.** A headline measure's groups stand open, sexes under one heading and ages under
   another, because they are two views of the same services. The others are closed blocks, as they were.
7. **Workforce.** Each kind of staff split by who hired them, with the source's own total at the end.
8. **About these figures.** Every caution of the old page, word for word (`lib/health-services/caveats.ts`),
   closed. The small "i" beside a figure opens it at the caution that governs it.

What stays in view: † and its meaning, the release label, the period of each headline, what is missing, "This
is not a ranking", and "These counts can overlap; do not add them".

What it never does: average a rate, put two units on one scale, add overlapping groups, or show an age group
outside its own section. The population summary has no counts figure, because people and health
stations are not one scale. The source splits only diseases by age and sex at once, so no other chart does. The small "Program indicators" table of the old page is gone: the scorecard and
the program tables hold its numbers.

**A disease's own page** (`/health-services/morbidity/…`) shows its cases as an age and sex pyramid, with the 16
age groups in a table and every sentence of the old page.

### Ages 10 to 14 of cities and municipalities

`FHSIS_2025_PLAN.md`, Decision 4, leaves these small counts to the dataset owner. The charts bring none of
them closer than they were:

- A city or municipality has no pyramid (its disease pages are the old ones), no open breakdown, and no file
  of either. The file route answers 404 for them.
- **City or municipality** means also the highly urbanised cities and Pateros, which the source files among
  the provinces (`isCityOrMunicipality`). This is the careful reading of the decision.
- "Every area" is not drawn for the indicators that are themselves about mothers of 10 to 14 or younger
  (`isAboutAge10to14`), because its file would list every municipality's count.

### The switch

Only `on` turns it on. It is read at request time (`lib/health-services/analytics-switch.ts`), so a restart is
enough and no build is needed. On the server, from an admin PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File C:\meridian\test-app\apps\bhw-connect\scripts\fhsis-analytics-switch.ps1 -Turn on
```

`-Turn off` turns it off. The script backs `.env` up, changes one line, restarts `bhw-connect`, checks the
real page, and puts `.env` back if anything fails.

It does not need `BHW_VISUALS_DASHBOARDS`: the new layout brings its own files and deck. With both on, the new
layout wins on the Health services pages.

### Tests

- `fhsis-analytics-off-golden` (off): the area pages against output frozen before the layout was written.
- `caveats`: every sentence of the old page is in the new one, for every program, at three levels.
- `morbidity-off-golden` (off): a disease's page, frozen before it had a chart.
- `depth` (on): the ages 10 to 14 above, the causes, the pyramid, the groups, staff, and every area.
- `analytics-dashboard` (on): order, missing values, †, no age group in the open, every file in six formats.
- `e2e/fhsis-analytics.spec.ts`: CI runs it against a copy of the built server with the switch on.

## The eight kinds

`lib/cards/analytics-svg.ts` draws them on the server as SVG text, like the charts of the three newer cards
(`CARD_VISUALS.md`): one drawing for the page and its files, a narrow layout for phones, and no chart library
in the browser.

| Kind        | Answers                                                 | Kept in it                                          |
| ----------- | ------------------------------------------------------- | --------------------------------------------------- |
| `heatmap`   | How much, for many places and many measures of one unit | The number in every cell; no row or column averages |
| `diverging` | How many went down and how many up                      | Two counts and their net on one scale               |
| `dumbbell`  | What changed between two values                         | Each value's own mark, whichever is larger          |
| `pyramid`   | How two groups differ over age                          | A side not reported is written out                  |
| `strip`     | Where one place stands among many                       | Every place, in no order; columns from 120 places   |
| `bars`      | How much, for causes or groups                          | A value left out is said in words; headings divide  |
| `stacked`   | What a total is made of                                 | The source's own total, never a sum made here       |
| `interval`  | How sure an estimate is                                 | The interval as published, below zero too           |

`lib/cards/made-up-analytics.ts` holds a made-up chart of each kind, for the tests.

## Rules

- **Missing is not zero.** It is hatched, or said in words, and the legend names the hatching.
- **A scale reaches every value on it.** Nothing is cut off or moved to an edge.
- **One unit in one chart.**
- **Over 100% keeps its †.** The page passes its own formatted text to a cell, a row or a dumbbell. The note
  that explains it stays in view.
- **Order is the page's own.** A chart never sorts, so it cannot rank places.
- **Colour is never alone.** A number, a shape or a position says the same.
- **The table stays.** A chart is an addition to it.
- **No ids in a drawing.** A page holds the wide and the narrow drawing at once, and an id in both can make
  one of them point at the hidden one.

The rules of each source (FHSIS, UUC for PHC, official statistics) still hold and are not repeated here.

## Files

`DashboardFigure` in `lib/exports/dashboard-file.ts` takes either the bars it always took or a drawing, and
`/api/export/dashboard` gives both in all six formats. Each switch brings its own figure names; the area,
program, breakdown and workforce figures of Health services come with either. The route answers 404 while
both `BHW_VISUALS_DASHBOARDS` and `BHW_ANALYTICS_FHSIS` are off.

## The frozen pages

`components/dashboards/pages-golden.test.tsx` compares 25 pages, on made-up data, with output frozen before
the first chart was drawn: with no switch set, with every switch off, and with the older switches on.
`visuals-on-golden.test.tsx` does so for the pages `BHW_VISUALS_DASHBOARDS` changes. **Never refresh those
files to make a chart pass.** Refresh one only when its page was meant to change for everybody, and say so in
the pull request.

`/uuc-phc/methodology` and the wording of published disagreements are left out: they are being reworded in
another pull request.

## Rollback, smallest first

1. Turn the switch off. The pages are what they were.
2. Revert the pull request of that page group. None has a migration or data in it.
