# Charts on the analytics pages

The dashboards say much in words that a chart says faster. They get charts one page group at a time, each
behind a switch that is off by default. This page holds what those charts share. **Nothing here is on a page
yet:** the first increment only adds the drawings, the file support and the frozen pages below.

## The six kinds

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
`/api/export/dashboard` gives both in all six formats. The route has no new figure names yet, and answers 404
while `BHW_VISUALS_DASHBOARDS` is off, as before.

## The frozen pages

`components/dashboards/pages-golden.test.tsx` compares 25 pages, on made-up data, with output frozen before
the first chart was drawn: with no switch set, with every switch off, and with the older switches on.
`visuals-on-golden.test.tsx` does so for the pages `BHW_VISUALS_DASHBOARDS` changes. **Never refresh those
files to make a chart pass.** Refresh one only when its page was meant to change for everybody, and say so in
the pull request.

`/uuc-phc/methodology` and the wording of published disagreements are left out: they are being reworded in
another pull request.

## Rollback

Revert the one pull request. It has no migration, data, switch or page change in it.
