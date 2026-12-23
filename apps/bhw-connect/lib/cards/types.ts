import type { GeoLevel } from "@/lib/filters/schema";
import type { CatalogId, CatalogSelection, DataState, PublicSource } from "@/lib/catalog/types";

/**
 * The card standard (docs/CARD_STANDARD.md). A dataset added after the first six is described once, by
 * a `CardDescriptor`, and drawn from it: its names, wording, levels, limits and links live nowhere else.
 */
export type CardId = "lhs-ml" | "lgu-hsc" | "liph";
export type DatasetId = CatalogId | CardId;

/** Colour is never the only sign of a state: every tone is drawn beside its words. */
export type CardTone = "strong" | "good" | "fair" | "low" | "none";

export type CardColumn = {
  key: string;
  label: string;
  /** Printed after a number: "%" goes through the shared percentage format. */
  unit?: string;
  /** What an absent value means here. A missing value is never printed as zero. */
  empty?: string;
  /** A raw number for a spreadsheet, when the page already says it in words. */
  exportOnly?: boolean;
};
export type CardCell = string | number | null;
export type CardRow = {
  id: string;
  label: string;
  /** Rows sharing a group are listed under its heading, in source order. */
  group?: string;
  cells: Readonly<Record<string, CardCell>>;
  tone?: CardTone;
  /** Percent of the full bar, 0 to 100, with an optional target mark on the same scale. */
  bar?: { share: number; target?: number };
  note?: string;
};
export type CardFigure = {
  id: string;
  /** A plain question a reader would ask; it is the figure's title. */
  question: string;
  caption: string;
  /** One sentence that says what the figure shows. */
  takeaway: string;
  columns: readonly CardColumn[];
  rows: readonly CardRow[];
  /** "About this figure": definitions, denominators and limits. */
  notes: readonly string[];
};
export type CardMapGroup = { key: string; label: string; tone: CardTone };
/** One thing coloured at a time. A map with several layers lets the reader choose which. */
export type CardMapLayer = {
  key: string;
  label: string;
  takeaway: string;
  /** Ordered: the legend reads from the first group to the last. */
  groups: readonly CardMapGroup[];
  /** By place code: its group, and words that differ from the group's label. */
  results: Readonly<Record<string, { group: string; text?: string }>>;
};
export type CardMap = {
  question: string;
  /** `shape` is the boundary to colour when it is not the place's own code. */
  places: readonly { code: string; name: string; shape?: string }[];
  layers: readonly CardMapLayer[];
  /** Boundary files under public/geo, without the prefix. */
  shapes: readonly string[];
  notes: readonly string[];
};
export type CardReading = {
  state: DataState;
  /** Why there is nothing to show, or what limits what is shown. */
  reason: string | null;
  source: PublicSource | null;
  /** One true sentence for the card, for the place chosen or for all reporting places. */
  sentence: string | null;
  headlines: readonly { label: string; value: string; note?: string }[];
  figures: readonly CardFigure[];
  map: CardMap | null;
  /** True whenever this place has a map, also when only the card was read. */
  hasMap: boolean;
  measures: { available: number; total: number };
};
export type CardSection = { heading: string; body: readonly string[] };
export type CardDescriptor = {
  id: CardId;
  title: string;
  category: string;
  /** The accepted release, declared here and nowhere else. */
  release: string;
  /** First line of the card: what this is and its year. */
  about: string;
  question: string;
  levels: readonly GeoLevel[];
  /** Said at a level the source does not report. */
  unsupported: string;
  /** Said in congressional-district mode. */
  district: string;
  methodology: readonly CardSection[];
  /** Same place, other card. */
  related: readonly { id: CardId; prompt: string }[];
  /** Levels at which the portal search offers this card for a place. */
  searchLevels: readonly GeoLevel[];
};
export type CardView = { card: CardDescriptor; reading: CardReading };
export type CardPlace = Extract<CatalogSelection, { mode: "psgc" }>;
