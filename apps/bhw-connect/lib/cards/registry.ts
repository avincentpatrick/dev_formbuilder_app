import { CATALOG } from "@/lib/catalog/definitions";
import { LGU_HSC } from "./lgu-hsc";
import { LHS_ML } from "./lhs-ml";
import { LIPH } from "./liph";
import type { CardDescriptor, CardId } from "./types";

/** Cards built on the standard, in the order they are listed after the first six. */
export const CARDS: readonly CardDescriptor[] = [LHS_ML, LGU_HSC, LIPH];

export function getCard(id: string | null | undefined): CardDescriptor | undefined {
  return CARDS.find((card) => card.id === id);
}
export function isCardId(id: string): id is CardId {
  return getCard(id) !== undefined;
}
/** A dataset count is derived, never typed: the first six plus the cards released here. */
export function datasetCount(releasedCards: number): number {
  return CATALOG.length + releasedCards;
}
