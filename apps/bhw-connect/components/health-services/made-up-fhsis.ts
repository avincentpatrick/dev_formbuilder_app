/**
 * A made-up FHSIS release behind the real readers: a few places, and one indicator of every kind the page
 * treats differently. No figure here comes from a real source.
 */
import { vi } from "vitest";
import { FHSIS_SCORECARD_KEYS, type IndicatorDefinition, type IndicatorRow } from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import type { GeoLevel } from "@/lib/filters/schema";

const place = (geoCode: string, geoLevel: GeoLevel, geoName: string): GeoOption => ({
  geoCode,
  geoLevel,
  geoName,
  incomeClass: null,
});
export const PLACES = [
  place("PH", "national", "Philippines"),
  place("01", "region", "REGION I (PLACE A & B)"),
  place("02", "region", "REGION <II>"),
  place("03", "region", "REGION III"),
  place("01028", "province", "Province One"),
  place("01029", "province", "Province Two"),
  place("0102801", "citymun", "Town A"),
  place("0102802", "citymun", "Town B"),
];
const inside = (child: GeoOption, parent: GeoOption) =>
  parent.geoLevel === "national"
    ? child.geoLevel === "region"
    : child.geoCode !== parent.geoCode &&
      child.geoCode.startsWith(parent.geoCode) &&
      child.geoLevel === (parent.geoLevel === "region" ? "province" : "citymun");
export const childrenOf = (code: string) => {
  const parent = PLACES.find((p) => p.geoCode === code)!;
  return PLACES.filter((p) => inside(p, parent));
};
export const ancestorsOf = (code: string) => {
  const at = (level: GeoLevel) =>
    PLACES.find((p) => p.geoLevel === level && code.startsWith(p.geoCode)) ?? null;
  return { region: at("region"), province: at("province"), citymun: at("citymun") };
};

const PROGRAM_OF: Record<string, string> = {
  fic: "immunization",
  ncd_20_59_assessed: "ncd",
  ncd_60plus_assessed: "ncd",
  water_basic: "envi",
  sanitation_basic: "envi",
  tb_tsr_dstb: "tb",
  fp_demand_q4: "family_planning",
  nutrition_early_bf: "nutrition",
  nutrition_mam_enrolled: "nutrition",
  child_pneumonia_abx: "child_health",
  oral_infant_first: "oral_health",
};
const define = (key: string, program: string, unit = "percent"): IndicatorDefinition => ({
  indicator_key: key,
  program_area: program,
  label: `Label of ${key}`,
  unit,
  numerator_def: `Numerator of ${key}`,
  denominator_def: `Denominator of ${key}`,
  source_workbook: "made-up.xlsx",
  uuc_criterion_d: false,
});
/** The one disease with a page of its own: the page takes no other form of key. */
export const MORBIDITY = "morb_01_001";
export const DEFINITIONS: IndicatorDefinition[] = [
  ...FHSIS_SCORECARD_KEYS.map((key) => define(key, PROGRAM_OF[key] ?? "maternal")),
  define("fp_users_end", "family_planning", "count"),
  define("fp_new_acceptors", "family_planning", "count"),
  define("morb_flu", "morbidity", "per 100,000 population"),
  define("morb_dengue", "morbidity", "per 100,000 population"),
  define(MORBIDITY, "morbidity", "cases per 100,000 population"),
  define("demo_population", "demographics", "count"),
  define("demo_households", "demographics", "count"),
  define("vital_births", "vital_statistics", "count"),
  define("infect_schisto_treated", "infectious"),
  define("oral_pregnant_first", "oral_health", "count"),
];

/** The 16 age groups of a disease, youngest first, as the source keys them. */
const AGES =
  "0-6d 7-28d 29d-11m 1-4 5-9 10-14 15-19 20-24 25-29 30-34 35-39 40-44 45-49 50-54 55-59 60plus";
/** A disease's 50 groups: counts only. One is a real zero, one was left out, and ages 10-14 stand out. */
function morbidityGroups(total: IndicatorRow): IndicatorRow[] {
  const counts = (breakdown: string, numerator: number | null): IndicatorRow => ({
    ...total,
    breakdown,
    numerator,
    denominator: null,
    rate_pct: null,
    over_100: false,
  });
  return [
    counts("female", 5100),
    counts("male", 4900),
    ...AGES.split(" ").flatMap((age, i) => {
      const [male, female] =
        age === "10-14" ? [8881, 8882] : age === "0-6d" ? [0, null] : [100 + i, 200 + i];
      return [
        counts(`age:${age}:female`, female),
        counts(`age:${age}:male`, male),
        counts(`age:${age}:total`, male + (female ?? 0)),
      ];
    }),
  ];
}

/** Region III reports nothing; Province Two's FIC is over 100%; nobody reports early breastfeeding. */
export const ROWS: IndicatorRow[] = PLACES.filter((p) => p.geoCode !== "03").flatMap((p, at) =>
  DEFINITIONS.filter((d) => d.indicator_key !== "nutrition_early_bf").flatMap((d, i) => {
    const rate =
      p.geoCode === "01029" && d.indicator_key === "fic"
        ? 112.4
        : p.geoCode === "01028" && d.indicator_key === "anc4"
          ? 0
          : 20 + ((at * 13 + i * 7) % 70);
    const total: IndicatorRow = {
      id: 1,
      dataset_id: 1,
      geo_code: p.geoCode,
      geo_level: p.geoLevel,
      indicator_key: d.indicator_key,
      breakdown: "total",
      numerator: rate * 10,
      denominator: d.unit === "count" ? null : 1000,
      numerator_exact: null,
      denominator_exact: null,
      rate_pct: d.unit === "count" ? null : rate,
      over_100: d.unit === "percent" && rate > 100,
      source_psgc: null,
      source_area_name: null,
    };
    if (d.indicator_key === MORBIDITY) return [total, ...morbidityGroups(total)];
    // An age group whose figures no chart of totals may ever show.
    return d.indicator_key === "anc4"
      ? [total, { ...total, breakdown: "10-14", numerator: 7777, rate_pct: 77.7 }]
      : [total];
  }),
);
const TABLES: Record<string, object[]> = {
  /** Read when asked for, so a test can add a place. */
  get dim_geo() {
    return PLACES.map((p) => ({
      geo_code: p.geoCode,
      geo_level: p.geoLevel,
      geo_name: p.geoName,
      income_class: p.incomeClass,
      region_code: p.geoCode.slice(0, 2),
      province_code: p.geoCode.slice(0, 5),
    }));
  },
  ref_fhsis_indicator: DEFINITIONS,
  fact_fhsis_indicator: ROWS,
  fact_fhsis_workforce: PLACES.flatMap((p) =>
    ["physician", "nurse"].map((cadre, i) => ({
      dataset_id: 1,
      geo_code: p.geoCode,
      geo_level: p.geoLevel,
      cadre,
      lgu_hired: 4 + i,
      doh_hired: 2,
      total: 6 + i,
    })),
  ),
  ref_fhsis_reconciliation_exact: [
    {
      dataset_id: 1,
      parent_geo_code: "01",
      breakdown: "total",
      indicator_key: "fic",
      published_parent: 500,
      child_sum: 490,
      child_count: 2,
      residual: 10,
    },
  ],
};

/** Every table read, by name. */
export const reads: string[] = [];
/** As much of supabase-js as the FHSIS readers use, over the tables above. */
export function madeUpClient() {
  return {
    from: (table: string) => {
      reads.push(table);
      let rows = TABLES[table] as Record<string, unknown>[];
      const keep = (test: (row: Record<string, unknown>) => boolean) => {
        rows = rows.filter(test);
        return query;
      };
      const query = {
        select: () => query,
        order: () => query,
        eq: (key: string, value: unknown) => keep((row) => row[key] === value),
        neq: (key: string, value: unknown) => keep((row) => row[key] !== value),
        in: (key: string, values: unknown[]) => keep((row) => values.includes(row[key])),
        not: (key: string, _: "like", like: string) =>
          keep((row) => !String(row[key]).startsWith(like.replace("%", ""))),
        limit: (n: number) => ((rows = rows.slice(0, n)), query),
        range: (from: number, to: number) => ((rows = rows.slice(from, to + 1)), query),
        then: (done: (answer: { data: object[]; error: null }) => unknown) =>
          Promise.resolve({ data: rows, error: null }).then(done),
      };
      return query;
    },
  };
}

vi.mock("server-only", () => ({}));
vi.mock("next/navigation", () => ({
  usePathname: () => "/",
  useRouter: () => ({ push: () => undefined }),
  useSearchParams: () => new URLSearchParams(),
}));
vi.mock("@/lib/db/supabase", () => ({ createSupabaseServerClient: madeUpClient }));
vi.mock("@/lib/db/dataset", async (original) => ({
  ...(await original<object>()),
  getDatasetIdBySlug: async () => 1,
}));
vi.mock("@/lib/db/geo", async (original) => ({
  ...(await original<object>()),
  getGeoByCode: async (code: string) => PLACES.find((p) => p.geoCode === code) ?? null,
  getChildGeos: async (code: string) => childrenOf(code),
  getGeoAncestors: async (code: string) => ancestorsOf(code),
}));
vi.mock("@/lib/db/indicators", async (original) => ({
  ...(await original<object>()),
  getBhwCounts: async () => ({ nTotal: 300 }),
}));
