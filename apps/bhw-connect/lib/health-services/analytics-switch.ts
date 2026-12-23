import "server-only";

/**
 * The switch for the Health services layout of charts (docs/ANALYTICS_VISUALS.md). Read at request time, so
 * the operator turns it with one line in the server's .env and a restart, without a build. Only the word
 * "on" turns it on. Off gives back the pages as they were, which the golden tests in components/dashboards
 * hold.
 */
export function fhsisAnalyticsOn(
  value: string | undefined = process.env.BHW_ANALYTICS_FHSIS,
): boolean {
  return value?.trim().toLowerCase() === "on";
}
