import "server-only";
import { readDatasetBySlug, type DatasetRead } from "@/lib/db/dataset";
import { isReleasePublic } from "@/lib/releases/visibility";
import type { CatalogSelection, DataState, PublicSource } from "@/lib/catalog/types";
import { CARD_READERS, type CardReaders } from "./readers";
import { CARDS } from "./registry";
import type { CardDescriptor, CardReading, CardView } from "./types";

const none = (
  state: DataState,
  reason: string,
  source: PublicSource | null = null,
): CardReading => ({
  state,
  reason,
  source,
  sentence: null,
  headlines: [],
  figures: [],
  map: null,
  measures: { available: 0, total: 0 },
});

type Deps = {
  source: (slug: string) => Promise<DatasetRead>;
  readers: CardReaders;
};
const live: Deps = { source: readDatasetBySlug, readers: CARD_READERS };

/**
 * One card at one place. Null means the card does not exist for the public: its release is held back,
 * or has not been loaded here. A failed read is a different answer and says so.
 */
export async function readCard(
  card: CardDescriptor,
  selection: CatalogSelection,
  deps: Deps = live,
): Promise<CardReading | null> {
  if (!isReleasePublic(card.release)) return null;
  const read = await deps.source(card.release);
  if (read.state === "unavailable") return null;
  if (read.state !== "available")
    return none("failed", "The figures could not be loaded. Please try again.");
  const info = read.value;
  const source: PublicSource = {
    slug: info.slug,
    name: info.name,
    sourceName: info.sourceName,
    license: info.license,
    asOfDate: info.asOfDate,
    lastUpdatedAt: info.lastUpdatedAt,
  };
  if (selection.mode === "district") return none("unsupported", card.district, source);
  if (selection.mode === "psgc" && !card.levels.includes(selection.level))
    return none("unsupported", card.unsupported, source);
  const reader = deps.readers[card.id];
  if (!reader) return null;
  try {
    return { ...(await reader(info.datasetId, selection)), source };
  } catch {
    return none("failed", "The figures could not be loaded. Please try again.", source);
  }
}

export async function readCards(
  selection: CatalogSelection,
  cards: readonly CardDescriptor[] = CARDS,
  deps: Deps = live,
): Promise<CardView[]> {
  const views = await Promise.all(
    cards.map(async (card) => ({ card, reading: await readCard(card, selection, deps) })),
  );
  return views.flatMap(({ card, reading }) => (reading ? [{ card, reading }] : []));
}
