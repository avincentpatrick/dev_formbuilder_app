import "server-only";
import type { CatalogSelection } from "@/lib/catalog/types";
import type { CardId, CardReading } from "./types";

/** Reads one release for all reporting places, or for one place at a level the card supports. */
export type CardReader = (
  datasetId: number,
  selection: Exclude<CatalogSelection, { mode: "district" }>,
) => Promise<Omit<CardReading, "source">>;
export type CardReaders = Partial<Record<CardId, CardReader>>;

export const CARD_READERS: CardReaders = {};
