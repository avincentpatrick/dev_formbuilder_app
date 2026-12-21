import { formatPct } from "@/lib/format";
import type { CardCell, CardColumn, CardTone } from "./types";

export function cellText(value: CardCell | undefined, column: CardColumn): string {
  if (value === null || value === undefined) return column.empty ?? "Not reported";
  if (typeof value === "string") return value;
  if (column.unit === "%") return formatPct(value);
  const number = value.toLocaleString("en-PH", { maximumFractionDigits: 2 });
  return column.unit ? `${number} ${column.unit}` : number;
}

/** Fixed colours, dark enough to see on white and distinct without hue (light to dark). */
export const TONE_COLORS: Readonly<Record<CardTone, string>> = {
  strong: "#054a49",
  good: "#237f7c",
  fair: "#7fc0be",
  low: "#d9a441",
  none: "#c3c9cd",
};

/** "1 province", "2 provinces", "1 city", "3 cities". */
export function counted(n: number, one: string, many: string): string {
  return `${n.toLocaleString("en-PH")} ${n === 1 ? one : many}`;
}
