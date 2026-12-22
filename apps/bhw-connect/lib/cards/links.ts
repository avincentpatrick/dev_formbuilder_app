import { catalogHref } from "@/lib/catalog/navigation";
import type { CatalogSelection } from "@/lib/catalog/types";
import type { CardId } from "./types";

export const CARD_MAP_ANCHOR = "card-map";
export const cardHref = (selection: CatalogSelection, id: CardId): string =>
  catalogHref(selection, id);
export const cardMapHref = (selection: CatalogSelection, id: CardId): string =>
  `${cardHref(selection, id)}#${CARD_MAP_ANCHOR}`;

/** The card's own map on the full map page, for the same place. Only offered with the visuals on. */
export const cardFullMapHref = (selection: CatalogSelection, id: CardId): string =>
  `/map?${cardHref(selection, id).split("?")[1]}`;

export const CARD_EXPORT_FORMATS = ["csv", "xlsx", "png", "svg", "pdf", "pptx"] as const;
export type CardExportFormat = (typeof CARD_EXPORT_FORMATS)[number];

/** The same scope the reader is looking at; the route reads the figure again from it. */
export function cardExportPath(
  selection: CatalogSelection,
  id: CardId,
  figure: string,
  format: CardExportFormat,
  view?: "chart",
): string {
  const query = new URLSearchParams(cardHref(selection, id).split("?")[1]);
  query.set("figure", figure);
  query.set("format", format);
  if (view) query.set("view", view);
  return `/api/export/card?${query}`;
}
