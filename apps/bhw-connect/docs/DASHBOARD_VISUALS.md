# Visuals on the Health services and UUC for PHC pages

What the switch adds, and nothing else:

- **Health services** (`/health-services`, every level): under each chart its caption and files (CSV, XLSX,
  PNG, SVG, PDF, PPTX), and a Present button that runs the headline figures, the area comparison, the
  program charts and the workforce full screen.
- **UUC for PHC overview** (`/uuc-phc`): a chart of each region's share, with files, in the deck; and the
  list on the shared map, which opens regions, provinces, cities and municipalities.

FHSIS has no map: its release has no approved map indicators yet (`PLANNED_MAP_WORK` in
`lib/maps/definitions.ts`).

## The switch

`BHW_VISUALS_DASHBOARDS` in the server's `.env`, **off by default**. Only `on` turns it on. It is read at
request time (`lib/exports/dashboard-visuals.ts`), so a restart is enough and no build is needed. On the
server, from an admin PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File C:\meridian\test-app\apps\bhw-connect\scripts\dashboard-visuals-switch.ps1 -Turn on
```

`-Turn off` turns it off. The script backs `.env` up, changes one line, restarts `bhw-connect`, checks the
real page, and puts `.env` back if anything fails.

## Rollback, smallest first

1. `-Turn off`. The pages are what they were, and `/api/export/dashboard` answers 404.
   `components/dashboards/visuals-off-golden.test.tsx` compares the pages with output frozen before the
   first change. Never refresh those files to make a change pass.
2. Revert the one pull request. It has no migration, no data and no other work in it.

## Rules

- **A file agrees with its page.** `lib/exports/dashboard-figures.ts` uses the page's readers and chart
  rules. CSV and XLSX hold every row, including those a chart cannot draw.
- **Missing is not zero.** A place that reported nothing is named, with no bar.
- **Over 100%** keeps its † and the note that explains it, on the page, on a slide and in every file.
- **Order is the page's own.** The chart of regions follows the table above it.
- Breakdown charts sit in closed sections, so they have files but no slide.

## Tests

`visuals-off-golden` (off), `visuals-on` (on: every old word still there in order, every file arrives). In
CI, `playwright.config.ts` starts a second copy of the built server with the switch on and runs
`dashboard-visuals.spec.ts` and the existing `health-services.spec.ts` against it.
