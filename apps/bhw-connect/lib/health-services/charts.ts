import { FHSIS_CHART_LIMIT, isPercentUnit } from "@/lib/charts/fhsis";
import type { BarDatum } from "@/lib/charts/bar-chart";
import {
  PERCENT_BINS,
  PLACE_GREY,
  type AnalyticsChart,
  type AnalyticsMark,
} from "@/lib/cards/analytics-svg";
import {
  FHSIS_HEADLINE_KEYS,
  fhsisRateLabel,
  type FhsisAreaRow,
  type FhsisIndicator,
} from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import type { GeoLevel } from "@/lib/filters/schema";
import { percentageFormatter } from "@/lib/format";
import { measureOf, type FhsisStanding } from "./standing";

/**
 * The charts of the Health services layout (docs/ANALYTICS_VISUALS.md), from the page's own readings. Every
 * one holds percentages only, or counts only. None averages, adds, or gives a missing value a place.
 */
type Strip = Extract<AnalyticsChart, { kind: "strip" }>;
type StripMark = Strip["rows"][number]["marks"][number];
type Heatmap = Extract<AnalyticsChart, { kind: "heatmap" }>;

export const THIS_AREA = "#237f7c";
export const COUNTRY = "#b8741a";

/** Names short enough for a column or a tile. The table beside every chart has the source's own. */
const SHORT: Record<string, string> = {
  fic: "Fully immunised children",
  anc4: "4 antenatal visits",
  anc8: "8 antenatal visits",
  ncd_20_59_assessed: "Risk check, ages 20–59",
  ncd_60plus_assessed: "Risk check, ages 60 and over",
  water_basic: "Basic safe water",
  sanitation_basic: "Basic sanitation",
  tb_tsr_dstb: "TB treatment success",
  fp_demand_q4: "Family planning demand met",
  birth_shp: "Births with skilled staff",
  pnc2: "2 postpartum check-ups",
  nutrition_early_bf: "Breastfed within an hour",
  nutrition_mam_enrolled: "Children with MAM enrolled",
  child_pneumonia_abx: "Pneumonia given antibiotics",
  oral_infant_first: "Infants’ first dental visit",
};
export const shortMeasure = (i: { indicator_key: string; label: string }) =>
  SHORT[i.indicator_key] ?? i.label;
/** "REGION I (ILOCOS REGION)" reads as "REGION I" in a legend. */
export const shortPlace = (name: string) => name.split(" (")[0];

const NOUNS: Record<GeoLevel, readonly [one: string, many: string]> = {
  national: ["country", "countries"],
  region: ["region", "regions"],
  province: ["province or HUC", "provinces and HUCs"],
  citymun: ["city or municipality", "cities and municipalities"],
  barangay: ["barangay", "barangays"],
};
export const areaNoun = (level: GeoLevel, n: number) => NOUNS[level][n === 1 ? 0 : 1];

/** A rate that has a place on a scale. A rate the source gives without a denominator is not one. */
export function plotted(i: FhsisIndicator | undefined): number | null {
  return i?.reported && i.rate !== null && !fhsisRateLabel(i).startsWith("Not defined")
    ? i.rate
    : null;
}
const isNumber = (value: number | null): value is number => value !== null;

/** The larger areas as marks, and this area over them. */
export function marksOf(i: FhsisIndicator | undefined, key: string, { larger }: FhsisStanding) {
  const at = (value: number | null, shape: StripMark["shape"], fill: string): StripMark[] =>
    value === null ? [] : [{ value, shape, fill }];
  const parent = larger.length > 1 ? larger[0] : null;
  const country = larger.at(-1);
  return [
    ...(parent ? at(plotted(measureOf(parent.area, key)), "tick", "currentColor") : []),
    ...(country ? at(plotted(measureOf(country.area, key)), "ring", COUNTRY) : []),
    ...at(plotted(i), "diamond", THIS_AREA),
  ];
}
export function legendOf(
  geo: GeoOption,
  { larger }: FhsisStanding,
  dots?: GeoLevel,
): AnalyticsMark[] {
  return [
    { label: shortPlace(geo.geoName), fill: THIS_AREA, shape: "diamond" },
    ...(larger.length > 1
      ? [
          {
            label: shortPlace(larger[0].geoName),
            fill: "currentColor",
            shape: "tick",
          } satisfies AnalyticsMark,
        ]
      : []),
    ...(larger.length
      ? [{ label: "Philippines", fill: COUNTRY, shape: "ring" } satisfies AnalyticsMark]
      : []),
    ...(dots
      ? [
          {
            label: `One ${areaNoun(dots, 1)}`,
            fill: PLACE_GREY,
            shape: "dot",
          } satisfies AnalyticsMark,
        ]
      : []),
  ];
}
/** "REGION I 62%, Philippines 48%": what the marks say, for the pointer. */
export function tipOf(geo: GeoOption, i: FhsisIndicator, standing: FhsisStanding, show?: Show) {
  return [
    `${shortPlace(geo.geoName)} ${fhsisRateLabel(i, show)}`,
    ...standing.larger.map((g) => {
      const other = measureOf(g.area, i.indicator_key);
      return `${shortPlace(g.geoName)} ${other ? fhsisRateLabel(other, show) : "not available"}`;
    }),
  ].join(", ");
}
type Show = (rate: number) => string;

export type Headline = {
  indicator: FhsisIndicator;
  value: string;
  /** This area among the ones beside it; none when nobody reported. */
  strip: Strip | null;
  /** Of the areas beside this one, how many have a rate. */
  reported: number;
};
export type Headlines = {
  items: Headline[];
  /** All of them in one drawing, for the file. */
  chart: Strip;
  legend: AnalyticsMark[];
  /** The level of the areas beside this one, and how many there are. */
  level: GeoLevel | null;
  areas: number;
};

export function fhsisHeadlines(
  geo: GeoOption,
  indicators: FhsisIndicator[],
  standing: FhsisStanding,
): Headlines | null {
  const siblings = standing.siblings ?? [];
  const level = siblings[0]?.geoLevel ?? null;
  const items = FHSIS_HEADLINE_KEYS.flatMap((key): Headline[] => {
    const indicator = indicators.find((i) => i.indicator_key === key);
    if (!indicator || !isPercentUnit(indicator.unit)) return [];
    const others = siblings.filter((area) => area.geoCode !== geo.geoCode);
    const values = others.map((area) => plotted(measureOf(area, key))).filter(isNumber);
    const marks = marksOf(indicator, key, standing);
    // The precision of the numbers written beside each other; the dots carry none.
    const show = percentageFormatter(marks.map((m) => m.value));
    const value = fhsisRateLabel(indicator, show);
    return [
      {
        indicator,
        value,
        reported: siblings.filter((area) => plotted(measureOf(area, key)) !== null).length,
        strip:
          values.length || marks.length
            ? {
                kind: "strip",
                about: "",
                legend: [],
                scale: { min: 0, max: 100, unit: "%" },
                rows: [
                  {
                    label: "",
                    tip: tipOf(geo, indicator, standing, show),
                    values,
                    marks,
                    text: "",
                  },
                ],
              }
            : null,
      },
    ];
  });
  if (!items.length) return null;
  const legend = legendOf(geo, standing, level ?? undefined);
  return {
    items,
    legend,
    level,
    areas: siblings.length,
    chart: {
      kind: "strip",
      about: headlineAbout(standing, level),
      legend,
      scale: { min: 0, max: 100, unit: "%" },
      rows: items.map(({ indicator, strip, value }) => ({
        label: shortMeasure(indicator),
        tip: strip?.rows[0].tip ?? value,
        values: strip?.rows[0].values ?? [],
        marks: strip?.rows[0].marks ?? [],
        text: plotted(indicator) === null ? "No rate" : value,
      })),
    },
  };
}
function headlineAbout({ larger }: FhsisStanding, level: GeoLevel | null) {
  if (!level) return "Each line is one measure, on its own scale.";
  const where = larger.length ? ` in ${shortPlace(larger[0].geoName)}` : "";
  return larger.length
    ? `Each grey dot is another ${areaNoun(level, 1)}${where}; the diamond is this one.`
    : `Each grey dot is one ${areaNoun(level, 1)}; the diamond is the whole country, as published.`;
}

export type Scorecard = {
  chart: Heatmap | null;
  /** The same in drawings of three measures each, for a phone. */
  parts: { title: string; chart: Heatmap }[];
  /** Areas in the order given, with every measure. */
  areas: FhsisAreaRow[];
  /** Measures none of these areas has a rate for: named in words, with no column. */
  empty: string[];
};

/** Child areas by measures. `order` is the page's own order of them; one it does not name comes last. */
export function fhsisScorecard(rows: FhsisAreaRow[], order: readonly string[]): Scorecard {
  const place = (area: FhsisAreaRow) => {
    const at = order.indexOf(area.geoCode);
    return at < 0 ? order.length : at;
  };
  const areas = rows.toSorted((a, b) => place(a) - place(b));
  const measures = (areas[0]?.indicators ?? []).filter((i) => isPercentUnit(i.unit));
  const has = (key: string) => areas.some((area) => plotted(measureOf(area, key)) !== null);
  const drawn = measures.filter((i) => has(i.indicator_key));
  const missing = areas.some((area) =>
    drawn.some((i) => {
      const measure = measureOf(area, i.indicator_key);
      return measure?.reported && plotted(measure) === null;
    }),
  )
    ? "Not reported, or no rate"
    : "Not reported";
  const show = new Map(
    drawn.map(({ indicator_key: key }) => [
      key,
      percentageFormatter(areas.map((area) => plotted(measureOf(area, key))).filter(isNumber)),
    ]),
  );
  const heatmap = (some: FhsisIndicator[]): Heatmap => ({
    kind: "heatmap",
    about: "Each cell is one area’s rate for one measure. A darker cell is a higher rate.",
    legend: [],
    bins: PERCENT_BINS,
    missing,
    columns: some.map(shortMeasure),
    rows: areas.map((area) => ({
      label: area.geoName,
      cells: some.map(({ indicator_key: key }) => {
        const measure = measureOf(area, key)!;
        const value = plotted(measure);
        return { value, text: value === null ? "" : fhsisRateLabel(measure, show.get(key)) };
      }),
    })),
  });
  const parts = [];
  for (let from = 0; from < drawn.length; from += 3) {
    const some = drawn.slice(from, from + 3);
    parts.push({ title: some.map(shortMeasure).join(" · "), chart: heatmap(some) });
  }
  return {
    chart: drawn.length ? heatmap(drawn) : null,
    parts,
    areas,
    empty: measures.filter((i) => !has(i.indicator_key)).map(shortMeasure),
  };
}

/** A program's percentages, highest first, each against the larger areas. The page's rule for its bars. */
export function fhsisProgramDots(
  geo: GeoOption,
  indicators: FhsisIndicator[],
  standing: FhsisStanding,
): { chart: Strip; shown: number; available: number } | null {
  const rated = indicators
    .filter((i) => isPercentUnit(i.unit) && plotted(i) !== null)
    .toSorted((a, b) => b.rate! - a.rate!);
  if (!rated.length) return null;
  const shown = rated.slice(0, FHSIS_CHART_LIMIT);
  const show = percentageFormatter(shown.map((i) => i.rate!));
  return {
    shown: shown.length,
    available: rated.length,
    chart: {
      kind: "strip",
      about: standing.larger.length
        ? `Each line is one indicator: ${shortPlace(geo.geoName)} beside the larger areas it sits in.`
        : "Each line is one indicator.",
      legend: standing.larger.length ? legendOf(geo, standing) : [],
      scale: { min: 0, max: 100, unit: "%" },
      rows: shown.map((i) => ({
        label: i.label,
        tip: `${i.label}: ${tipOf(geo, i, standing, show)}`,
        values: [],
        marks: marksOf(i, i.indicator_key, standing),
        text: fhsisRateLabel(i, show),
      })),
    },
  };
}

/**
 * A program's counts in a figure of their own, highest first. The population summary has none: people,
 * households and health stations are counts of different things, and one scale would hide all but people.
 */
export function fhsisCountBars(
  program: string,
  indicators: FhsisIndicator[],
): { data: BarDatum[]; available: number } | null {
  if (program === "demographics") return null;
  const counted = indicators
    .filter((i) => i.unit === "count" && i.reported && i.numerator !== null)
    .toSorted((a, b) => b.numerator! - a.numerator!);
  return counted.length < 2
    ? null
    : {
        data: counted
          .slice(0, FHSIS_CHART_LIMIT)
          .map((i) => ({ label: i.label, value: i.numerator! })),
        available: counted.length,
      };
}
export const daggered = (rows: readonly { over100: boolean }[]) => rows.some((i) => i.over100);
