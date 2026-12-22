# Charts on the newer cards

The cards built by `CARD_STANDARD.md` (Local health system maturity, LGU Health Scorecard, Local
Investment Plan for Health) can show charts, one full-screen run of every figure, and their map at full
size. All of it sits behind one switch, **off by default**. The first six cards are untouched in both
positions.

## The switch

`BHW_VISUALS_CARDS` in the server's `.env`. Only `on` turns it on. It is read at request time
(`lib/cards/visuals.ts`), so a restart is enough and no build is needed. On the server, from an admin
PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File C:\meridian\test-app\apps\bhw-connect\scripts\visuals-switch.ps1 -Turn on
```

`-Turn off` turns it off. The script backs `.env` up, changes one line, restarts `bhw-connect`, checks the
real page, and puts `.env` back if anything fails.

## Rollback, smallest first

1. `-Turn off`. The pages, exports and `/map` are what they were before this work;
   `components/cards/visuals-off-golden.test.tsx` compares them with output frozen before the first
   change. Never refresh those files to make a change pass.
2. Revert the one pull request. It has no migration, no data and no other work in it.

The old output stays: `CardFigureView` still draws the switched-off page, and is still the Table view.

## What a chart may do

`lib/cards/charts.ts` decides which figures have one. A figure it returns `null` for keeps its table.

- **The table is always there.** Chart and Table are two views of a figure. A screen reader meets the
  table, not the drawing. CSV and XLSX always hold every row.
- **A chart repeats the table's numbers.** It computes nothing a reader could not count from the rows.
- **Places are never ranked.** Regions keep the source's order. Lists of LGUs, peers and plans have no
  chart. Only categories (who pays, which program) are ordered by size.
- **Missing is not zero.** "Not reported", "No form" and "No items" are drawn or written as themselves.
- **No invented bands, no added years, no pesos.**
- **Over 100%** a mark stands at the edge with an arrow, and the text says it is not to scale.
- **Colour is never alone.** Blocks carry their number or stand beside a legend in the same order; "met"
  and "not met" also differ in shape.

Charts are drawn on the server as SVG text (`lib/cards/chart-svg.ts`), in a wide and a narrow layout. The
browser gets no chart library, and PNG, SVG, PDF and PPTX files use the same drawing. A picture follows the
view that is open.

## The map

These maps are categories on simplified outlines, so they are not among the numeric datasets of
`lib/maps/`. `/map?mode=…&location=…&dataset=<card id>` shows the card's own map at full size, with every
place listed. With the switch off, that address is the map page as it was.

## Tests

`visuals-off-golden` (off), `visuals-on` and `charts.test.ts` (on). In CI, `playwright.config.ts` starts a
second copy of the built server with the switch on, and runs every `card-*.spec.ts` against it.
