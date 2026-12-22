import "server-only";

/**
 * The switch for the FHSIS and UUC for PHC pages' exports, deck, chart and map
 * (docs/DASHBOARD_VISUALS.md). Read at request time, so the operator turns it with one line in the
 * server's .env and a restart, without a build. Only the word "on" turns it on. Off gives back the pages
 * as they were, which components/dashboards/visuals-off-golden.test.tsx holds.
 */
export function dashboardVisualsOn(
  value: string | undefined = process.env.BHW_VISUALS_DASHBOARDS,
): boolean {
  return value?.trim().toLowerCase() === "on";
}
