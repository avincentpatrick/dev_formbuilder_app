import type { UucPhcChild } from "@/lib/db/uuc-phc";

/** Largest share first, then the count: the one order of the table, its chart and their files. */
export const sortUucChildren = (items: UucPhcChild[]) =>
  [...items].sort((a, b) => (b.sharePct ?? -1) - (a.sharePct ?? -1) || b.nListed - a.nListed);
