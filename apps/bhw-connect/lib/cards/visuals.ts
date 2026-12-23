import "server-only";

/**
 * The switch for the newer cards' charts, deck and full map (docs/CARD_VISUALS.md). Read at request
 * time, so the operator turns it with one line in the server's .env and a restart, without a build.
 * Only the word "on" turns it on. Off gives back the page as it was, which
 * components/cards/visuals-off-golden.test.tsx holds.
 */
export function cardVisualsOn(value: string | undefined = process.env.BHW_VISUALS_CARDS): boolean {
  return value?.trim().toLowerCase() === "on";
}
