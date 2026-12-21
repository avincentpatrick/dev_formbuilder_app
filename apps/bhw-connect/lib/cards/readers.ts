import "server-only";
import { readLguHsc } from "./lgu-hsc-reader";
import { readLhsMl } from "./lhs-ml-reader";
import { readLiph } from "./liph-reader";
import type { CatalogSelection } from "@/lib/catalog/types";
import type { CardId, CardReading } from "./types";

/**
 * Reads one release for all reporting places, or for one place at a level the card supports.
 * Without `detail` it reads only what the card itself shows: no figures and no map.
 */
export type CardReader = (
  datasetId: number,
  selection: Exclude<CatalogSelection, { mode: "district" }>,
  detail: boolean,
) => Promise<Omit<CardReading, "source">>;
export type CardReaders = Partial<Record<CardId, CardReader>>;

export const CARD_READERS: CardReaders = {
  "lhs-ml": readLhsMl,
  "lgu-hsc": readLguHsc,
  liph: readLiph,
};
