import "server-only";
import type { SupabaseClient } from "@supabase/supabase-js";
import type { CatalogSelection } from "@/lib/catalog/types";
import { createSupabaseServerClient } from "@/lib/db/supabase";

/** The card tables are newer than the generated database types, so rows are typed where they are read. */
export const cardDb = (): SupabaseClient =>
  createSupabaseServerClient() as unknown as SupabaseClient;

type Answer = { data: unknown; error: unknown };
/** A failed or cut-off read is an error, never an empty result. */
export async function rowsOf<T>(query: PromiseLike<Answer>): Promise<T[]> {
  const { data, error } = await query;
  if (error || !Array.isArray(data) || data.length >= 1000) throw new Error("Card read failed");
  return data as T[];
}

type Open = Exclude<CatalogSelection, { mode: "district" }>;
/** "PH" for all reporting places, a region code, or null when one place is chosen. */
export function scopeOf(selection: Open): string | null {
  if (selection.mode === "all" || selection.level === "national") return "PH";
  return selection.level === "region" ? selection.code : null;
}

export const REGIONS = [
  "01",
  "02",
  "03",
  "04",
  "05",
  "06",
  "07",
  "08",
  "09",
  "10",
  "11",
  "12",
  "13",
  "14",
  "16",
  "17",
  "18",
  "19",
] as const;
export const provinceShapes = (scope: string): string[] =>
  (scope === "PH" ? [...REGIONS] : [scope]).map((region) => `provinces/${region}.json`);

export async function regionNames(): Promise<Map<string, string>> {
  const rows = await rowsOf<{ geo_code: string; geo_name: string }>(
    cardDb().from("dim_geo").select("geo_code,geo_name").eq("geo_level", "region"),
  );
  return new Map(rows.map((row) => [row.geo_code, row.geo_name.trim()]));
}

/** Nothing to show here, in the card's own words. */
export const closed = (state: "unsupported" | "unavailable", reason: string) => ({
  state,
  reason,
  sentence: null,
  headlines: [],
  figures: [],
  map: null,
  hasMap: false,
  measures: { available: 0, total: 0 },
});
