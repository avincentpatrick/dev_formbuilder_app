/** Made-up readings for the FHSIS and UUC for PHC pages. No figure here comes from a real source. */
import type { FhsisBreakdown, IndicatorDefinition, IndicatorRow } from "@/lib/db/fhsis";
import { toFhsisIndicator } from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { toUucPhcCounts, type UucPhcChild } from "@/lib/db/uuc-phc";
import type { GeoLevel } from "@/lib/filters/schema";

const define = (
  key: string,
  program: string,
  unit: string,
  label: string,
): IndicatorDefinition => ({
  indicator_key: key,
  program_area: program,
  label,
  unit,
  numerator_def: `Made-up numerator of ${key}`,
  denominator_def: `Made-up denominator of ${key}`,
  source_workbook: "made-up.xlsx",
  uuc_criterion_d: false,
});

export const DEFINITIONS: IndicatorDefinition[] = [
  define("fic", "immunization", "percent", "Fully immunised children (FIC)"),
  define("vax_pentavalent3_0_12m", "immunization", "percent", "Pentavalent 3 & <12 months"),
  define("vax_missing", "immunization", "percent", "A vaccine nobody reported"),
  define("anc4", "maternal", "percent", "Four antenatal visits"),
  define("anc8", "maternal", "percent", "Eight antenatal visits"),
  define("morb_flu", "morbidity", "per 100,000 population", "Influenza"),
  define("morb_dengue", "morbidity", "per 100,000 population", "Dengue"),
  define("demo_population", "demographics", "count", "Population"),
];

const VALUES: Record<string, [number | null, number | null, number | null]> = {
  fic: [820, 1000, 82],
  vax_pentavalent3_0_12m: [1040, 1000, 104],
  anc4: [500, 1000, 50],
  anc8: [0, 1000, 0],
  morb_flu: [30, 1000, 3000.04],
  morb_dengue: [12, 1000, 1200],
  demo_population: [12345, null, null],
};

const row = (
  key: string,
  geoCode: string,
  geoLevel: GeoLevel,
  [numerator, denominator, rate]: [number | null, number | null, number | null],
  breakdown = "total",
): IndicatorRow => ({
  id: 1,
  dataset_id: 1,
  geo_code: geoCode,
  geo_level: geoLevel,
  indicator_key: key,
  breakdown,
  numerator,
  denominator,
  numerator_exact: null,
  denominator_exact: null,
  rate_pct: rate,
  over_100: rate !== null && rate > 100,
  source_psgc: null,
  source_area_name: null,
});

const staff = (cadre: string, lgu: number | null, doh: number | null, total: number | null) => ({
  id: 1,
  dataset_id: 1,
  geo_code: "PH",
  geo_level: "national" as const,
  cadre,
  lgu_hired: lgu,
  doh_hired: doh,
  total,
  population_2025: null,
  households_2025: null,
  source_psgc: null,
  source_area_name: null,
});

export function madeUpArea(code: string, level: GeoLevel) {
  return {
    indicators: DEFINITIONS.map((d) =>
      toFhsisIndicator(
        d,
        VALUES[d.indicator_key] && row(d.indicator_key, code, level, VALUES[d.indicator_key]),
      ),
    ),
    workforce: [
      staff("physician", 10, 5, 15),
      staff("nurse", 40, 20, 60),
      staff("dentist", null, null, null),
      staff("midwife", 0, 0, 0),
    ],
  };
}

const place = (geoCode: string, geoLevel: GeoLevel, geoName: string): GeoOption => ({
  geoCode,
  geoLevel,
  geoName,
  incomeClass: null,
});

export function madeUpChildren(level: GeoLevel, key: string) {
  if (level === "citymun" || level === "barangay") return [];
  const definition = DEFINITIONS.find((d) => d.indicator_key === key)!;
  const childLevel: GeoLevel = level === "national" ? "region" : "province";
  // The last one reported nothing: it must read as missing, never as zero.
  return (
    [
      ["01", "Place A & B", [0, 100, 0]],
      ["02", "Place <C>", [60, 100, 60]],
      ["03", "Place D", [110, 100, 110]],
      ["04", "Place E", null],
    ] as const
  ).map(([code, name, values]) => ({
    ...place(code, childLevel, name),
    indicator: toFhsisIndicator(
      definition,
      values ? row(key, code, childLevel, [...values]) : undefined,
    ),
  }));
}

export function madeUpBreakdowns(): FhsisBreakdown[] {
  return (["male", "female"] as const).map((breakdown, i) => ({
    ...toFhsisIndicator(
      DEFINITIONS[0],
      row("fic", "PH", "national", [400 + 20 * i, 500, 80 + 4 * i], breakdown),
    ),
    breakdown,
  }));
}

export const madeUpReconciliation = () => [
  { indicator_key: "fic", published_parent: 820, child_sum: 810, child_count: 3, residual: 10 },
];

export const madeUpUucCounts = () =>
  toUucPhcCounts({ geo_code: "PH", geo_level: "national", n_listed: 120, n_barangays: 1000 });

export const madeUpUucChildren = (): UucPhcChild[] =>
  (
    [
      ["01", "Region One & Only", 20, 400],
      ["02", "Region Two", 100, 500],
      ["03", "Region None", 0, 100],
      ["04", "Region Unknown", 0, 0],
    ] as const
  ).map(([code, geoName, listed, all]) => ({
    ...toUucPhcCounts({ geo_code: code, geo_level: "region", n_listed: listed, n_barangays: all }),
    geoName,
  }));
