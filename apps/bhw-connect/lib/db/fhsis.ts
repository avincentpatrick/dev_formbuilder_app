import "server-only";
import { cache } from "react";
import type { Database } from "./database.types";
import { createSupabaseServerClient } from "./supabase";
import { DATASET_SLUGS, getDatasetIdBySlug } from "./dataset";
import { getChildGeos, type GeoOption } from "./geo";
import type { GeoLevel } from "@/lib/filters/schema";

export const FHSIS_BRAND_LABEL = "Health services";
export const FHSIS_RELEASE_LABEL = "FHSIS 2025 (partial release)";
export const FHSIS_OVER_100_NOTE =
  "† The source recorded more services than its stated denominator; for population-based coverage this is a projected eligible population. The true coverage is unknown.";

export type IndicatorDefinition = Database["public"]["Tables"]["ref_fhsis_indicator"]["Row"];
export type IndicatorRow = Database["public"]["Tables"]["fact_fhsis_indicator"]["Row"];
export type WorkforceRow = Database["public"]["Tables"]["fact_fhsis_workforce"]["Row"];
export type FhsisIndicator = IndicatorDefinition & {
  reported: boolean;
  numerator: number | null;
  denominator: number | null;
  rate: number | null;
  over100: boolean;
};
export type FhsisArea = { indicators: FhsisIndicator[]; workforce: WorkforceRow[] };
export type FhsisChild = GeoOption & { indicator: FhsisIndicator };

export function isFhsisLevel(level: string): level is "region" | "province" | "citymun" {
  return ["region", "province", "citymun"].includes(level);
}
export function fhsisAreaHref(level: GeoLevel, code: string): string {
  return level === "national" ? "/health-services" : `/health-services/${level}/${code}`;
}
/** The source's program areas, in reading order. An area the dictionary gains later still shows, last. */
export const FHSIS_PROGRAMS: readonly { key: string; label: string }[] = [
  { key: "immunization", label: "Immunisation" },
  { key: "maternal", label: "Maternal care" },
  { key: "family_planning", label: "Family planning" },
  { key: "child_health", label: "Child health" },
  { key: "nutrition", label: "Nutrition" },
  { key: "oral_health", label: "Oral health" },
  { key: "ncd", label: "Chronic disease" },
  { key: "tb", label: "Tuberculosis" },
  { key: "infectious", label: "Other infectious diseases" },
  { key: "envi", label: "Water and sanitation" },
  { key: "vital_statistics", label: "Births and deaths" },
  { key: "morbidity", label: "Diseases reported" },
  { key: "demographics", label: "Population and facilities" },
];
export const FHSIS_PROGRAM_PARAM = "program";
export type FhsisProgram = { key: string; label: string; total: number; reported: number };
/** Program areas present in this dictionary, with how many of their indicators this area reports. */
export function fhsisPrograms(
  indicators: Pick<FhsisIndicator, "program_area" | "reported">[],
): FhsisProgram[] {
  const order = FHSIS_PROGRAMS.map((p) => p.key);
  const keys = [...new Set(indicators.map((i) => i.program_area))].sort(
    (a, b) =>
      (order.includes(a) ? order.indexOf(a) : order.length) -
        (order.includes(b) ? order.indexOf(b) : order.length) || a.localeCompare(b),
  );
  return keys.map((key) => {
    const members = indicators.filter((i) => i.program_area === key);
    return {
      key,
      label:
        FHSIS_PROGRAMS.find((p) => p.key === key)?.label ??
        key.charAt(0).toUpperCase() + key.slice(1).replaceAll("_", " "),
      total: members.length,
      reported: members.filter((i) => i.reported).length,
    };
  });
}
/** The program the URL asks for when it is one of these; otherwise the first that this area reports. */
export function resolveFhsisProgram(
  requested: string | undefined,
  programs: FhsisProgram[],
): string | null {
  if (requested && programs.some((p) => p.key === requested)) return requested;
  return (programs.find((p) => p.reported > 0) ?? programs[0])?.key ?? null;
}
export function fhsisProgramHref(
  level: GeoLevel,
  code: string,
  program: string,
  options: { showAll?: boolean; hash?: string; compare?: string } = {},
): string {
  return (
    `${fhsisAreaHref(level, code)}?${FHSIS_PROGRAM_PARAM}=${encodeURIComponent(program)}` +
    (options.showAll ? "&indicators=all" : "") +
    (options.compare ? `&compare=${encodeURIComponent(options.compare)}` : "") +
    (options.hash ? `#${options.hash}` : "")
  );
}
/** Diseases read best highest case rate first; every other program keeps its dictionary order. */
export function orderFhsisProgramIndicators<T extends Pick<FhsisIndicator, "rate">>(
  program: string,
  indicators: T[],
): T[] {
  if (program !== "morbidity") return indicators;
  return [...indicators].sort((a, b) =>
    a.rate === null || b.rate === null
      ? Number(a.rate === null) - Number(b.rate === null)
      : b.rate - a.rate,
  );
}
export function toFhsisIndicator(
  definition: IndicatorDefinition,
  row?: IndicatorRow,
): FhsisIndicator {
  const percentage = definition.unit.startsWith("percent");
  return {
    ...definition,
    reported: row !== undefined,
    numerator: row?.numerator_exact ?? row?.numerator ?? null,
    denominator: row?.denominator_exact ?? row?.denominator ?? null,
    rate: row?.rate_pct ?? null,
    // TB notifications use per 100,000: a value above 100 is not excess coverage.
    over100: percentage && !!row && (row.over_100 || (row.rate_pct !== null && row.rate_pct > 100)),
  };
}
export function fhsisRateLabel(
  indicator: FhsisIndicator,
  formatPercentage?: (rate: number) => string,
): string {
  if (!indicator.reported) return "Not reported in 2025";
  if (indicator.unit === "count") return "Count only";
  if (indicator.unit.startsWith("persons per ") && indicator.denominator === 0)
    return "Not defined (zero units)";
  if (
    [
      "ncd_cervical_lesions",
      "infect_schisto_treated",
      "ncd_60plus_assessed",
      "ncd_60plus_htn",
      "ncd_60plus_dm",
    ].includes(indicator.indicator_key) &&
    indicator.rate !== null
  ) {
    if (indicator.denominator === 0) return "Not defined (zero denominator)";
    if (indicator.denominator === null) return "Not defined (denominator missing)";
  }
  if (indicator.rate === null) return "Rate not reported";
  if (formatPercentage && indicator.unit.startsWith("percent"))
    return formatPercentage(indicator.rate) + (indicator.over100 ? "†" : "");
  const value = indicator.rate.toLocaleString(
    "en-PH",
    indicator.rate !== 0 && Math.abs(indicator.rate) < 1
      ? { maximumSignificantDigits: 3 }
      : { maximumFractionDigits: 1 },
  );
  if (indicator.unit.startsWith("persons per ")) return `${value} ${indicator.unit}`;
  const suffix = indicator.unit.startsWith("percent")
    ? "%"
    : indicator.unit.includes("1,000")
      ? " per 1,000" +
        (indicator.unit.includes("live births") ? " live births" : " age-group population")
      : indicator.unit.includes("10,000")
        ? " per 10,000"
        : " per 100,000" + (indicator.unit.includes("live births") ? " live births" : "");
  return `${value}${suffix}${indicator.over100 ? "†" : ""}`;
}
export function fhsisPeriodLabel(key: string): string {
  if (key.startsWith("ncd_dec_")) return "December 2025";
  if (key === "fp_demand_q4") return "Q4 2025";
  if (key.startsWith("fp_begin_")) return "Beginning of 2025";
  if (key.startsWith("fp_end_")) return "End of 2025";
  if (key === "anc8") return "Q3–Q4 2025";
  if (key.startsWith("water_") || key.startsWith("sanitation_")) return "Q4 2025";
  return "Annual 2025";
}
export function fhsisCaption(indicator: FhsisIndicator, area: string): string {
  const n =
    indicator.denominator === null ? "not reported" : indicator.denominator.toLocaleString("en-PH");
  return `${indicator.label} · ${area} · ${FHSIS_RELEASE_LABEL} · ${fhsisPeriodLabel(indicator.indicator_key)} · Denominator N = ${n}: ${indicator.denominator_def}`;
}
export function workforceRatio(bhwCount: number | null, staffCount: number | null): number | null {
  return bhwCount === null || staffCount === null || staffCount <= 0 ? null : bhwCount / staffCount;
}
/** Coverage reads lowest first, where the gaps are; case rates and counts read highest first.
 * Areas without a value come last either way. */
export function sortFhsisChildren(children: FhsisChild[]): FhsisChild[] {
  const value = (c: FhsisChild) =>
    c.indicator.unit === "count" ? c.indicator.numerator : c.indicator.rate;
  const ascending = children[0]?.indicator.unit.startsWith("percent") ?? true;
  return [...children].sort((a, b) => {
    const [x, y] = [value(a), value(b)];
    if (x === null || y === null)
      return Number(x === null) - Number(y === null) || a.geoName.localeCompare(b.geoName);
    return (ascending ? x - y : y - x) || a.geoName.localeCompare(b.geoName);
  });
}

export const getFhsisDefinitions = cache(async (): Promise<IndicatorDefinition[] | null> => {
  try {
    const { data, error } = await createSupabaseServerClient()
      .from("ref_fhsis_indicator")
      .select("*")
      .order("program_area")
      .order("indicator_key");
    return error || !data?.length ? null : data;
  } catch {
    return null;
  }
});

/** Only call a missing area "not reported" once this release has usable total rows somewhere.
 * RLS can also hide rows, so an empty public probe means unavailable, not "DOH did not report".
 */
const hasFhsisReports = cache(async (datasetId: number): Promise<boolean> => {
  const { data, error } = await createSupabaseServerClient()
    .from("fact_fhsis_indicator")
    .select("id")
    .eq("dataset_id", datasetId)
    .eq("breakdown", "total")
    .limit(1);
  return !error && !!data?.length;
});

/** null means unavailable; a missing area in an otherwise available release is not reported. */
export const getFhsisArea = cache(
  async (code: string, level: GeoLevel): Promise<FhsisArea | null> => {
    try {
      const [id, definitions] = await Promise.all([
        getDatasetIdBySlug(DATASET_SLUGS.fhsis),
        getFhsisDefinitions(),
      ]);
      if (id === null || !definitions || !(await hasFhsisReports(id))) return null;
      const client = createSupabaseServerClient();
      const [facts, workforce] = await Promise.all([
        client
          .from("fact_fhsis_indicator")
          .select("*")
          .eq("dataset_id", id)
          .eq("geo_code", code)
          .eq("geo_level", level)
          .eq("breakdown", "total"),
        client
          .from("fact_fhsis_workforce")
          .select("*")
          .eq("dataset_id", id)
          .eq("geo_code", code)
          .eq("geo_level", level)
          .neq("cadre", "bhw")
          .order("cadre"),
      ]);
      if (facts.error || workforce.error || !facts.data || !workforce.data) return null;
      const byKey = new Map(facts.data.map((row) => [row.indicator_key, row]));
      return {
        indicators: definitions.map((def) => toFhsisIndicator(def, byKey.get(def.indicator_key))),
        workforce: workforce.data,
      };
    } catch {
      return null;
    }
  },
);

export const getFhsisChildren = cache(
  async (code: string, level: GeoLevel, key = "fic"): Promise<FhsisChild[] | null> => {
    if (level === "citymun" || level === "barangay") return [];
    try {
      const [id, definitions, children] = await Promise.all([
        getDatasetIdBySlug(DATASET_SLUGS.fhsis),
        getFhsisDefinitions(),
        getChildGeos(code, level),
      ]);
      const definition = definitions?.find((d) => d.indicator_key === key);
      if (id === null || !definition) return null;
      if (!children.length) return [];
      // Direct children only, and one indicator: comfortably below PostgREST's row cap.
      const { data, error } = await createSupabaseServerClient()
        .from("fact_fhsis_indicator")
        .select("*")
        .eq("dataset_id", id)
        .eq("indicator_key", key)
        .eq("breakdown", "total")
        .eq("geo_level", children[0].geoLevel)
        .in(
          "geo_code",
          children.map((g) => g.geoCode),
        );
      if (error || !data) return null;
      const rows = new Map(data.map((row) => [row.geo_code, row]));
      return sortFhsisChildren(
        children.map((g) => ({
          ...g,
          indicator: toFhsisIndicator(definition, rows.get(g.geoCode)),
        })),
      );
    } catch {
      return null;
    }
  },
);

/** The headline measures, in the page's reading order. All are percentages. */
export const FHSIS_HEADLINE_KEYS = [
  "fic",
  "anc4",
  "anc8",
  "ncd_20_59_assessed",
  "ncd_60plus_assessed",
  "water_basic",
  "sanitation_basic",
  "tb_tsr_dstb",
] as const;
/** The scorecard's measures: the headlines, then a percentage from each program they leave out. */
export const FHSIS_SCORECARD_KEYS = [
  ...FHSIS_HEADLINE_KEYS,
  "fp_demand_q4",
  "birth_shp",
  "pnc2",
  "nutrition_early_bf",
  "nutrition_mam_enrolled",
  "child_pneumonia_abx",
  "oral_infant_first",
] as const;
/** An area and its scorecard measures, one per key the dictionary has, in the order above. */
export type FhsisAreaRow = GeoOption & { indicators: FhsisIndicator[] };

/**
 * The child areas of a place with every scorecard measure, by name. One read of areas by indicators, not
 * one per indicator; totals only, so an age or sex group can never reach it. `null`: not available now.
 */
export const getFhsisScorecard = cache(
  async (code: string, level: GeoLevel): Promise<FhsisAreaRow[] | null> => {
    if (level === "citymun" || level === "barangay") return [];
    try {
      const [id, definitions, children] = await Promise.all([
        getDatasetIdBySlug(DATASET_SLUGS.fhsis),
        getFhsisDefinitions(),
        getChildGeos(code, level),
      ]);
      if (id === null || !definitions) return null;
      if (!children.length) return [];
      const byArea = new Map<string, Map<string, IndicatorRow>>();
      // Pages of 500, as for the breakdowns: a longer answer could be cut by PostgREST without a word.
      for (let offset = 0; ; offset += 500) {
        const { data, error } = await createSupabaseServerClient()
          .from("fact_fhsis_indicator")
          .select("*")
          .eq("dataset_id", id)
          .eq("breakdown", "total")
          .eq("geo_level", children[0].geoLevel)
          .in("indicator_key", [...FHSIS_SCORECARD_KEYS])
          .in(
            "geo_code",
            children.map((g) => g.geoCode),
          )
          .order("geo_code")
          .order("indicator_key")
          .range(offset, offset + 499);
        if (error || !data) return null;
        for (const row of data) {
          const rows = byArea.get(row.geo_code) ?? new Map<string, IndicatorRow>();
          byArea.set(row.geo_code, rows.set(row.indicator_key, row));
        }
        if (data.length < 500) break;
      }
      const measures = FHSIS_SCORECARD_KEYS.flatMap(
        (key) => definitions.find((d) => d.indicator_key === key) ?? [],
      );
      return children.map((g) => ({
        ...g,
        indicators: measures.map((d) =>
          toFhsisIndicator(d, byArea.get(g.geoCode)?.get(d.indicator_key)),
        ),
      }));
    } catch {
      return null;
    }
  },
);

/** Every area inside a place at one level, for one indicator. */
export type FhsisSpreadLevel = { level: GeoLevel; areas: FhsisChild[] };
/** An indicator that is itself about mothers or children of 10 to 14, or younger mothers. */
export function isAboutAge10to14(d: Pick<IndicatorDefinition, "indicator_key" | "label">): boolean {
  return (
    /(^|_)(10_14|under_?10)(_|$)/.test(d.indicator_key) ||
    /\b10\s*(-|–|to)\s*14\b|younger than 10\b/i.test(d.label)
  );
}
/**
 * All the areas inside a place, not only the ones directly under it, for one indicator: totals only. An
 * indicator about ages 10 to 14 has none. Its counts for cities and municipalities must not be put
 * together in one place (FHSIS_2025_PLAN.md, Decision 4). `null`: not available now.
 */
export const getFhsisSpread = cache(
  async (code: string, level: GeoLevel, key: string): Promise<FhsisSpreadLevel[] | null> => {
    const all: GeoLevel[] = ["region", "province", "citymun"];
    const levels = all.slice(all.indexOf(level) + 1);
    if (level === "citymun" || level === "barangay") return [];
    try {
      const [id, definitions] = await Promise.all([
        getDatasetIdBySlug(DATASET_SLUGS.fhsis),
        getFhsisDefinitions(),
      ]);
      const definition = definitions?.find((d) => d.indicator_key === key);
      if (id === null || !definition) return null;
      if (isAboutAge10to14(definition)) return [];
      const client = createSupabaseServerClient();
      const readPlaces = everyRow((from, to) => {
        const query = client
          .from("dim_geo")
          .select("geo_code, geo_level, geo_name, income_class")
          .in("geo_level", levels);
        const inside =
          level === "region"
            ? query.eq("region_code", code)
            : level === "province"
              ? query.eq("province_code", code)
              : query;
        return inside.order("geo_code").range(from, to);
      });
      // A region has some 150 areas, which fit in an address. The country's are all of them.
      const inside = level === "national" ? null : (await readPlaces)?.map((g) => g.geo_code);
      const readFacts = everyRow((from, to) => {
        const query = client
          .from("fact_fhsis_indicator")
          .select("*")
          .eq("dataset_id", id)
          .eq("indicator_key", key)
          .eq("breakdown", "total")
          .in("geo_level", levels);
        return (inside ? query.in("geo_code", inside) : query)
          .order("geo_level")
          .order("geo_code")
          .range(from, to);
      });
      const [places, facts] = await Promise.all([readPlaces, readFacts]);
      if (!places || !facts) return null;
      // A city can stand at two levels under one code, so a row belongs to a level and a code.
      const rows = new Map(facts.map((row) => [`${row.geo_level} ${row.geo_code}`, row]));
      return levels.flatMap((at) => {
        const areas = places
          .filter((g) => g.geo_level === at)
          .map((g) => ({
            geoCode: g.geo_code,
            geoLevel: at,
            geoName: g.geo_name,
            incomeClass: g.income_class,
            indicator: toFhsisIndicator(definition, rows.get(`${at} ${g.geo_code}`)),
          }));
        return areas.length ? [{ level: at, areas }] : [];
      });
    } catch {
      return null;
    }
  },
);
/** Pages of 500: a longer answer could be cut by PostgREST without a word. */
async function everyRow<T>(
  read: (from: number, to: number) => PromiseLike<{ data: T[] | null; error: unknown }>,
): Promise<T[] | null> {
  const rows: T[] = [];
  for (let from = 0; ; from += 500) {
    const { data, error } = await read(from, from + 499);
    if (error || !data) return null;
    rows.push(...data);
    if (data.length < 500) return rows;
  }
}

export const getFhsisReconciliation = cache(async (code: string) => {
  try {
    const id = await getDatasetIdBySlug(DATASET_SLUGS.fhsis);
    if (id === null) return null;
    const { data, error } = await createSupabaseServerClient()
      .from("ref_fhsis_reconciliation_exact")
      .select("*")
      .eq("dataset_id", id)
      .eq("parent_geo_code", code)
      .eq("breakdown", "total")
      .order("indicator_key");
    return error ? null : data;
  } catch {
    return null;
  }
});

export type FhsisBreakdown = FhsisIndicator & { breakdown: string };
export function fhsisBreakdownLabel(key: string): string {
  if (key.startsWith("age:")) {
    const [, age, sex] = key.split(":");
    const ageLabel =
      (
        {
          "0-6d": "0–6 days",
          "7-28d": "7–28 days",
          "29d-11m": "29 days–11 months",
          "60plus": "60 years and above",
        } as Record<string, string>
      )[age] ?? `${age.replace("-", "–")} years`;
    return `${ageLabel}, ${sex === "total" ? "both sexes" : sex}`;
  }
  return (
    (
      {
        male: "Male",
        female: "Female",
        "10-14": "Age 10–14",
        "15-19": "Age 15–19",
        "20-49": "Age 20–49",
        "0-14": "Age 0–14",
        "15+": "Age 15+",
        unknown: "Age unknown",
      } as Record<string, string>
    )[key] ?? key
  );
}
export function fhsisLimitedGeography(key: string): boolean {
  return (
    key.startsWith("birth_") ||
    (key.startsWith("demo_") && !["demo_population", "demo_households"].includes(key)) ||
    key.startsWith("vital_") ||
    key.startsWith("morb_") ||
    key.startsWith("oral_") ||
    (key.startsWith("ncd_") &&
      ![
        "ncd_20_59_assessed",
        "ncd_20_59_htn",
        "ncd_20_59_dm",
        "ncd_60plus_assessed",
        "ncd_60plus_htn",
        "ncd_60plus_dm",
      ].includes(key)) ||
    key.startsWith("fp_") ||
    key.startsWith("infect_") ||
    key.startsWith("maternal_") ||
    key.startsWith("nutrition_") ||
    key.startsWith("school_") ||
    key.startsWith("child_") ||
    key === "pnc2" ||
    key === "pnc4"
  );
}
/** Fetch only this area; paginate so new programmes cannot silently hit PostgREST's cap. */
export const getFhsisBreakdowns = cache(
  async (
    code: string,
    level: GeoLevel,
    morbidityKey?: string,
  ): Promise<FhsisBreakdown[] | null> => {
    try {
      const [id, definitions] = await Promise.all([
        getDatasetIdBySlug(DATASET_SLUGS.fhsis),
        getFhsisDefinitions(),
      ]);
      if (id === null || !definitions) return null;
      const result: FhsisBreakdown[] = [];
      const byKey = new Map(definitions.map((d) => [d.indicator_key, d]));
      for (let offset = 0; ; offset += 500) {
        const query = createSupabaseServerClient()
          .from("fact_fhsis_indicator")
          .select("*")
          .eq("dataset_id", id)
          .eq("geo_code", code)
          .eq("geo_level", level)
          .neq("breakdown", "total")
          .order("indicator_key")
          .order("breakdown")
          .range(offset, offset + 499);
        // Morbidity has 50 breakdowns per disease. Read them on its detail page,
        // keeping the overview bounded as chapters are loaded.
        const { data, error } = await (morbidityKey
          ? query.eq("indicator_key", morbidityKey)
          : query.not("indicator_key", "like", "morb_%"));
        if (error || !data) return null;
        for (const row of data) {
          const definition = byKey.get(row.indicator_key);
          if (definition)
            result.push({ ...toFhsisIndicator(definition, row), breakdown: row.breakdown });
        }
        if (data.length < 500) return result;
      }
    } catch {
      return null;
    }
  },
);
