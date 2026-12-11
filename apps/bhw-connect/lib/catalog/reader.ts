import "server-only";
import { createSupabaseServerClient } from "@/lib/db/supabase";
import { readDatasetBySlug, type DatasetRead } from "@/lib/db/dataset";
import {
  ACCEPTED_RELEASES,
  CATALOG,
  FHSIS_KEYS,
  type IndicatorSpec,
  type CatalogTable,
} from "./definitions";
import { createBarangayReader } from "./barangay";
import { UUC_EDITIONS } from "@/lib/uuc-phc/editions";

/**
 * The one accepted release with a stand-in. The UUC for PHC list ships edition by edition, and its
 * newest edition is written only where the geography is loaded (20261124090000_…uuc_phc_2026.sql):
 * the testing server has it, CI and the local copy do not. Where an edition is absent its card
 * reads the edition before it, and says so — the source it reports is the one it read.
 */
export const UUC_FALLBACK: Readonly<Record<string, string>> = Object.fromEntries(
  UUC_EDITIONS.slice(0, -1).map((e, i) => [e.slug, UUC_EDITIONS[i + 1].slug]),
);
import type { CatalogSelection, CatalogIndicator } from "./types";

export type Row = Record<string, unknown>;
export type RowsRead =
  | {
      state: "available";
      rows: Row[];
      note?: { reason: string; partial?: boolean; coverage?: CatalogIndicator["coverage"] };
    }
  | { state: "failed" };
export type ProbeRead =
  { state: "available"; count: number; hasSuppressed: boolean } | { state: "failed" };
export interface CatalogReader {
  source(slug: string): Promise<DatasetRead>;
  privacy(spec: IndicatorSpec, datasetId: number): Promise<"clear" | "suppressed" | "failed">;
  rows(
    spec: IndicatorSpec,
    datasetId: number,
    selection: Extract<CatalogSelection, { mode: "psgc" }>,
  ): Promise<RowsRead>;
  probe(spec: IndicatorSpec, datasetId: number): Promise<ProbeRead>;
  fhsisDefinitions(): Promise<RowsRead>;
}

const specs = CATALOG.flatMap((d) => d.indicators);
/** One allowlisted projection per aggregate. Never SELECT * or request a service-role client. */
export function columns(table: CatalogTable): string {
  if (table === "agg_poverty_official")
    return "poverty_incidence,reference_year,is_suppressed,ci_low,ci_high,cv,source_label,source_table,boundary_note,publication_note,value_status";
  return [
    ...new Set(
      specs
        .filter((s) => s.table === table)
        .flatMap((s) => [
          s.column,
          ...Object.keys(s.filters ?? {}),
          ...Object.values(s.attributes ?? {}),
          ...(s.suppression ? [s.suppression] : []),
          ...(s.categoryColumn ? [s.categoryColumn] : []),
          ...(s.table === "agg_uuc_phc_criteria" ? ["n_listed"] : []),
          ...(s.table === "fact_fhsis_indicator" ? ["numerator_exact", "denominator_exact"] : []),
        ]),
    ),
  ].join(",");
}

/** Per-request caches deduplicate metadata and selected-area queries (including training topics).
 * All-locations uses HEAD exact counts: no profiles, rows, or example values leave the database.
 */
export function createCatalogReader(): CatalogReader {
  const barangay = createBarangayReader();
  const privacy = new Map<string, Promise<"clear" | "suppressed" | "failed">>();
  const sources = new Map<string, Promise<DatasetRead>>();
  const rows = new Map<string, Promise<RowsRead>>();
  let definitions: Promise<RowsRead> | undefined;
  return {
    source(slug) {
      if (!sources.has(slug))
        sources.set(
          slug,
          readDatasetBySlug(slug, slug === ACCEPTED_RELEASES.bhw).then((read) =>
            read.state === "unavailable" && UUC_FALLBACK[slug]
              ? this.source(UUC_FALLBACK[slug])
              : read,
          ),
        );
      return sources.get(slug)!;
    },
    privacy(spec, datasetId) {
      if (!spec.suppression) return Promise.resolve("clear");
      const key = JSON.stringify([datasetId, spec.table, spec.filters]);
      if (!privacy.has(key))
        privacy.set(
          key,
          (async () => {
            try {
              let query = createSupabaseServerClient()
                .from(spec.table)
                .select(spec.suppression!, { head: true, count: "exact" })
                .eq("dataset_id", datasetId)
                .eq(spec.suppression!, true);
              for (const [column, value] of Object.entries(spec.filters ?? {}))
                query = query.eq(column, value);
              const result = await query;
              if (
                result.error ||
                result.count === null ||
                !Number.isSafeInteger(result.count) ||
                result.count < 0
              )
                return "failed";
              return result.count > 0 ? "suppressed" : "clear";
            } catch {
              return "failed";
            }
          })(),
        );
      return privacy.get(key)!;
    },
    rows(spec, datasetId, selection) {
      if (
        selection.level === "barangay" &&
        ["agg_nhfr_counts", "agg_uuc_phc_counts", "agg_uuc_phc_criteria"].includes(spec.table)
      )
        return barangay(spec.table, datasetId, selection.code);
      const key = JSON.stringify([spec.table, datasetId, selection.level, selection.code]);
      if (!rows.has(key))
        rows.set(
          key,
          (async (): Promise<RowsRead> => {
            try {
              const client = createSupabaseServerClient();
              // One cached read serves all registered FHSIS totals at this place, excluding
              // the age/sex and morbidity rows that can fill the 1,000-row response.
              const projection = columns(spec.table);
              const query =
                spec.table === "fact_fhsis_indicator"
                  ? client
                      .from(spec.table)
                      .select(projection)
                      .eq("breakdown", "total")
                      .in("indicator_key", FHSIS_KEYS)
                  : client.from(spec.table).select(projection);
              const { data, error } = await query
                .eq("dataset_id", datasetId)
                .eq("geo_code", selection.code)
                .eq("geo_level", selection.level)
                .limit(1000);
              if (error || !data || data.length >= 1000) return { state: "failed" };
              return { state: "available", rows: data as unknown as Row[] };
            } catch {
              return { state: "failed" };
            }
          })(),
        );
      return rows.get(key)!;
    },
    async probe(spec, datasetId) {
      try {
        let query = createSupabaseServerClient()
          .from(spec.table)
          .select(spec.column, { head: true, count: "exact" })
          .eq("dataset_id", datasetId)
          .in("geo_level", [...spec.levels])
          .not(spec.column, "is", null);
        for (const [key, value] of Object.entries(spec.filters ?? {})) query = query.eq(key, value);
        if (spec.suppression) query = query.eq(spec.suppression, false);
        const { count, error } = await query;
        if (error || count === null || !Number.isSafeInteger(count) || count < 0)
          return { state: "failed" };
        let hasSuppressed = false;
        if (spec.suppression) {
          let hidden = createSupabaseServerClient()
            .from(spec.table)
            .select(spec.suppression, { head: true, count: "exact" })
            .eq("dataset_id", datasetId)
            .in("geo_level", [...spec.levels])
            .eq(spec.suppression, true);
          for (const [key, value] of Object.entries(spec.filters ?? {}))
            hidden = hidden.eq(key, value);
          const result = await hidden;
          if (result.error || result.count === null) return { state: "failed" };
          hasSuppressed = result.count > 0;
        }
        return { state: "available", count, hasSuppressed };
      } catch {
        return { state: "failed" };
      }
    },
    fhsisDefinitions() {
      definitions ??= (async (): Promise<RowsRead> => {
        try {
          const { data, error } = await createSupabaseServerClient()
            .from("ref_fhsis_indicator")
            .select("indicator_key,label,unit,numerator_def,denominator_def,source_workbook");
          return error || !data ? { state: "failed" } : { state: "available", rows: data };
        } catch {
          return { state: "failed" };
        }
      })();
      return definitions;
    },
  };
}
