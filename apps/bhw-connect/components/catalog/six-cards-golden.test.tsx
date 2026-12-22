/**
 * Freezes what the six existing catalog cards render, so a change made for a newer card cannot alter
 * them. The fixture is the markup itself: a difference here is a difference a reader would see.
 * Update it (`npx vitest run -u six-cards-golden`) only in a change that means to alter those cards.
 */
import { createHash } from "node:crypto";
import { renderToStaticMarkup } from "react-dom/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getPublicCatalog } from "@/lib/catalog/catalog";
import { CATALOG, FHSIS_KEYS, type IndicatorSpec } from "@/lib/catalog/definitions";
import type { CatalogReader, Row } from "@/lib/catalog/reader";
import type { CatalogId, CatalogSelection } from "@/lib/catalog/types";
import { CatalogDetails, CatalogResults } from "./catalog-results";

vi.mock("@/components/facilities/facility-context", () => ({ FacilityContext: () => null }));

const SIX: readonly CatalogId[] = ["bhw", "nhfr", "uuc-phc", "fhsis", "population", "poverty"];
const SPECS = CATALOG.filter((d) => SIX.includes(d.id)).flatMap((d) => d.indicators);

/** A stable made-up number per column: no real figure is used or implied. */
const made = (key: string, cap = 90) =>
  1 + (createHash("sha256").update(key).digest().readUInt16BE(0) % cap);

/** Every row a table's measures could ask for, each with one value per column the specs read. */
function rowsFor(table: IndicatorSpec["table"]): Row[] {
  const specs = SPECS.filter((s) => s.table === table);
  if (table === "agg_poverty_official")
    return [
      {
        poverty_incidence: 12.5,
        reference_year: 2023,
        is_suppressed: false,
        ci_low: 10.1,
        ci_high: 14.9,
        cv: 5,
        source_label: "Made-up area",
        source_table: "tab2",
        boundary_note: "Made-up boundary note.",
        publication_note: "Made-up publication note.",
        value_status: "available",
      },
    ];
  const groups = new Map<string, IndicatorSpec[]>();
  for (const spec of specs) {
    const key = JSON.stringify(spec.filters ?? {});
    groups.set(key, [...(groups.get(key) ?? []), spec]);
  }
  return [...groups].flatMap(([key, group]) => {
    const row: Row = { ...(JSON.parse(key) as Row) };
    for (const spec of group) {
      row[spec.column] = made(`${table}.${key}.${spec.column}`);
      for (const column of Object.values(spec.attributes ?? {}))
        row[column] ??= 100 + made(`${table}.${key}.${column}`);
      if (spec.suppression) row[spec.suppression] = false;
    }
    if (table === "agg_uuc_phc_criteria")
      Object.assign(row, { n_listed: 9, n_health_evaluable: 7 });
    const category = group.find((s) => s.categoryColumn)?.categoryColumn;
    if (!category) return [row];
    const labels = table === "agg_cohorts" ? [2019, 2020] : ["First group", "Second group"];
    return labels.map((label, i) => ({
      ...row,
      [category]: label,
      [group[0].column]: made(`${table}.${key}.${label}`) + i,
    }));
  });
}

function reader(gaps = false): CatalogReader {
  const withheld = (spec: IndicatorSpec) => gaps && spec.table === "agg_nhfr_counts";
  return {
    source: async (slug) =>
      gaps && slug.startsWith("psa-sae")
        ? { state: "failed" }
        : {
            state: "available",
            value: {
              datasetId: 42,
              slug,
              name: `Release ${slug}`,
              sourceName: `Publisher of ${slug}`,
              license: slug.startsWith("psa") ? "Made-up licence" : null,
              asOfDate: gaps && slug.startsWith("uuc") ? null : "2025-12-31",
              lastUpdatedAt: "2026-10-01T00:00:00Z",
            },
          },
    privacy: async () => "clear",
    rows: async (spec) =>
      withheld(spec)
        ? { state: "available", rows: [] }
        : { state: "available", rows: rowsFor(spec.table) },
    probe: async (spec) => ({
      state: "available",
      count: withheld(spec) ? 0 : made(`probe.${spec.id}`),
      hasSuppressed: gaps && spec.suppression !== undefined,
    }),
    fhsisDefinitions: async () => ({
      state: "available",
      rows: FHSIS_KEYS.map((key) => ({
        indicator_key: key,
        label: `Published ${key}`,
        unit: key === "tb_notified" ? "cases per 100,000 population" : "percent",
        numerator_def: "Source numerator",
        denominator_def: "Source denominator",
        source_workbook: "Public release.xlsx",
      })),
    }),
  };
}

const SCOPES: readonly (readonly [string, CatalogSelection, string, boolean])[] = [
  ["all", { mode: "all" }, "All locations", false],
  ["national", { mode: "psgc", level: "national", code: "PH" }, "Philippines", false],
  ["region", { mode: "psgc", level: "region", code: "01" }, "Region I", false],
  ["province", { mode: "psgc", level: "province", code: "01028" }, "Ilocos Norte", false],
  ["citymun", { mode: "psgc", level: "citymun", code: "0102801" }, "Adams", false],
  ["region-gaps", { mode: "psgc", level: "region", code: "01" }, "Region I", true],
  ["all-gaps", { mode: "all" }, "All locations", true],
];

/** One tag per line, so a failure names the line that moved. */
const readable = (html: string) => html.replace(/></g, ">\n<") + "\n";

/** The newer cards' charts (docs/CARD_VISUALS.md) alter these six in neither position. */
describe.each(["off", "on"])("the six existing catalog cards, card visuals %s", (visuals) => {
  beforeEach(() => {
    vi.stubEnv("BHW_VISUALS_CARDS", visuals);
    vi.stubEnv("TZ", "UTC");
  });

  it.each(SCOPES)("card list is unchanged: %s", async (name, selection, location, gaps) => {
    const full = await getPublicCatalog(selection, reader(gaps));
    const html = renderToStaticMarkup(<CatalogResults catalog={full} locationName={location} />);
    await expect(readable(html)).toMatchFileSnapshot(`./__golden__/cards-${name}.html`);
  });

  it.each(SCOPES)("detail views are unchanged: %s", async (name, selection, location, gaps) => {
    const full = await getPublicCatalog(selection, reader(gaps));
    const digest = Object.fromEntries(
      SIX.map((id) => {
        const dataset = full.datasets.find((d) => d.id === id)!;
        const html = renderToStaticMarkup(
          <CatalogDetails catalog={full} dataset={dataset} locationName={location} />,
        );
        return [
          id,
          { length: html.length, sha256: createHash("sha256").update(html).digest("hex") },
        ];
      }),
    );
    await expect(JSON.stringify(digest, null, 2) + "\n").toMatchFileSnapshot(
      `./__golden__/details-${name}.json`,
    );
  });
});
