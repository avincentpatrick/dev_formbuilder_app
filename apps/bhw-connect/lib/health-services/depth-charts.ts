import { PLACE_GREY, type AnalyticsChart, type AnalyticsMark } from "@/lib/cards/analytics-svg";
import { isPercentUnit } from "@/lib/charts/fhsis";
import {
  FHSIS_HEADLINE_KEYS,
  fhsisBreakdownLabel,
  fhsisRateLabel,
  type FhsisBreakdown,
  type FhsisIndicator,
  type FhsisSpreadLevel,
  type WorkforceRow,
} from "@/lib/db/fhsis";
import type { GeoOption } from "@/lib/db/geo";
import { FHSIS_CADRES } from "@/lib/fhsis/cadres";
import type { GeoLevel } from "@/lib/filters/schema";
import { percentageFormatter } from "@/lib/format";
import { COUNTRY, THIS_AREA, areaNoun, legendOf, marksOf, plotted, tipOf } from "./charts";
import type { FhsisStanding } from "./standing";

/**
 * The charts that go one step deeper into the Health services pages (docs/ANALYTICS_VISUALS.md): causes of
 * illness, age and sex, staff, and every area inside a place. As in `charts.ts`, none averages a rate, adds
 * groups up, or gives a missing value a place.
 */
type Kind<K extends AnalyticsChart["kind"]> = Extract<AnalyticsChart, { kind: K }>;
const isNumber = (value: number | null): value is number => value !== null;
const number = (value: number) => value.toLocaleString("en-PH");
/** "3,000.1 per 100,000" on a chart that names its unit is "3,000.1". */
const bare = (i: FhsisIndicator) => fhsisRateLabel(i).replace(/ per .*$/, "");

/**
 * A city or a municipality. The highly urbanised cities and Pateros stand among the provinces in these
 * data, but they are cities and a municipality all the same.
 */
export const isCityOrMunicipality = (geo: Pick<GeoOption, "geoLevel" | "geoName">) =>
  geo.geoLevel === "citymun" ||
  (geo.geoLevel === "province" && /\(HUC\)|^PATEROS$/i.test(geo.geoName.trim()));

export const LEADING_CAUSES = 10;
export const CAUSES_NOTE =
  "These are case reports, not unique patients. Disease categories can overlap; do not add them.";

/** The diseases with the highest reported rates. It puts causes in order, never places. */
export function fhsisLeadingCauses(
  geo: GeoOption,
  indicators: FhsisIndicator[],
  standing: FhsisStanding,
): { chart: Kind<"bars">; causes: FhsisIndicator[]; available: number } | null {
  const rated = indicators
    .filter((i) => i.program_area === "morbidity" && (plotted(i) ?? 0) > 0)
    .toSorted((a, b) => b.rate! - a.rate!);
  if (!rated.length) return null;
  const causes = rated.slice(0, LEADING_CAUSES);
  const [here, ...larger] = legendOf(geo, standing);
  return {
    causes,
    available: rated.length,
    chart: {
      kind: "bars",
      about: `Each bar is one disease: cases reported for every 100,000 people in 2025${larger.length ? ", beside the rate of the larger areas. The number is this area’s own" : ""}.`,
      legend: larger.length ? [{ ...here, shape: "block" }, ...larger] : [],
      scale: { min: 0, max: 0 },
      rows: causes.map((i) => ({
        label: i.label,
        tip: `${i.label}: ${tipOf(geo, i, standing)}`,
        value: i.rate,
        text: bare(i),
        fill: THIS_AREA,
        marks: marksOf(i, i.indicator_key, standing).filter((m) => m.shape !== "diamond"),
      })),
    },
  };
}

/** The source's age groups of a disease, oldest first: a pyramid stands on its youngest. */
const AGES = [
  "60plus",
  "55-59",
  "50-54",
  "45-49",
  "40-44",
  "35-39",
  "30-34",
  "25-29",
  "20-24",
  "15-19",
  "10-14",
  "5-9",
  "1-4",
  "29d-11m",
  "7-28d",
  "0-6d",
];
export type AgeRow = { label: string; male: number | null; female: number | null };
const ageLabel = (age: string) =>
  fhsisBreakdownLabel(`age:${age}:total`).replace(", both sexes", "");

/** The source's groups of a disease one by one, the youngest first, as a sheet has them. */
export function morbidityGroups(groups: FhsisBreakdown[]) {
  const row = (age: string, sex: string, key: string) => {
    const group = groups.find((g) => g.breakdown === key);
    return group ? [{ age, sex, cases: group.numerator }] : [];
  };
  return [
    ...row("All ages", "Male", "male"),
    ...row("All ages", "Female", "female"),
    ...AGES.toReversed().flatMap((age) => [
      ...row(ageLabel(age), "Male", `age:${age}:male`),
      ...row(ageLabel(age), "Female", `age:${age}:female`),
      ...row(ageLabel(age), "Both sexes", `age:${age}:total`),
    ]),
  ];
}

/**
 * A disease's cases by age and sex. A city or municipality has none: its counts for ages 10 to 14 are not
 * to be made easier to reach (FHSIS_2025_PLAN.md, Decision 4). Nor has an area without one case.
 */
export function fhsisAgePyramid(
  geo: GeoOption,
  groups: FhsisBreakdown[],
): { chart: Kind<"pyramid">; rows: AgeRow[] } | null {
  if (isCityOrMunicipality(geo)) return null;
  const cases = (age: string, sex: string) =>
    groups.find((g) => g.breakdown === `age:${age}:${sex}`)?.numerator ?? null;
  const rows = AGES.map((age) => ({
    label: ageLabel(age),
    male: cases(age, "male"),
    female: cases(age, "female"),
  }));
  if (!rows.some((row) => (row.male ?? 0) > 0 || (row.female ?? 0) > 0)) return null;
  const said = (value: number | null) => (value === null ? "not reported" : number(value));
  return {
    rows,
    chart: {
      kind: "pyramid",
      about:
        "Each line is an age group, the oldest at the top. The bars are reported cases, not rates, and the groups do not all cover the same number of years.",
      legend: [],
      sides: ["Male", "Female"],
      fills: [THIS_AREA, COUNTRY],
      missing: "Not reported",
      rows: rows.map((row) => ({
        label: row.label,
        tip: `${row.label}: male ${said(row.male)}, female ${said(row.female)}`,
        left: row.male,
        right: row.female,
      })),
    },
  };
}

/** The headline measures' groups stand open, except where that would show the ages 10 to 14 of a city. */
export const opensGroups = (geo: GeoOption, indicator: FhsisIndicator) =>
  !isCityOrMunicipality(geo) &&
  (FHSIS_HEADLINE_KEYS as readonly string[]).includes(indicator.indicator_key);

const SEXES = ["male", "female"];
/**
 * An indicator's groups, sexes apart from ages: they are two views of the same services. Rates when at
 * least two groups have one, otherwise counts; a group without the chosen one says so in words.
 */
export function fhsisGroupBars(
  indicator: FhsisIndicator,
  groups: FhsisBreakdown[],
): { chart: Kind<"bars">; unit: string; over100: boolean } | null {
  const rates = groups.map(plotted).filter(isNumber);
  const rated = indicator.unit !== "count" && rates.length >= 2;
  const values = groups.map((g) => (rated ? plotted(g) : g.reported ? g.numerator : null));
  if (values.filter(isNumber).length < 2) return null;
  const percent = rated && isPercentUnit(indicator.unit);
  const show = percentageFormatter(rates);
  const bars = groups.map((g, i) => {
    const label = fhsisBreakdownLabel(g.breakdown);
    const text =
      values[i] !== null
        ? !rated
          ? number(values[i])
          : percent
            ? fhsisRateLabel(g, show)
            : bare(g)
        : rated && g.numerator !== null
          ? `No rate; count ${number(g.numerator)}`
          : "Not reported";
    return { sex: SEXES.includes(g.breakdown), label, text, value: values[i] };
  });
  const sections = [
    { heading: "Sex", rows: bars.filter((b) => b.sex) },
    { heading: "Age group", rows: bars.filter((b) => !b.sex) },
  ].filter((section) => section.rows.length);
  return {
    unit: rated ? indicator.unit : "count",
    over100: percent && groups.some((g) => g.over100),
    chart: {
      kind: "bars",
      about: `Each bar is the source’s ${rated ? "rate" : "count"} for one group.${sections.length > 1 ? " Sex and age are two views of the same services." : ""}`,
      legend: [],
      scale: percent ? { min: 0, max: 100, unit: "%" } : { min: 0, max: 0 },
      rows: sections.flatMap(({ heading, rows }) =>
        rows.map(({ label, text, value }, i) => ({
          ...(i === 0 ? { heading } : {}),
          label,
          tip: `${label}: ${text}`,
          value,
          text,
          fill: THIS_AREA,
        })),
      ),
    },
  };
}

/** Staff by who hired them, the largest group first. The number at the end is the source's own total. */
export function fhsisStaffBars(
  workforce: readonly Pick<WorkforceRow, "cadre" | "lgu_hired" | "doh_hired" | "total">[],
): { chart: Kind<"stacked">; notes: string[] } | null {
  if (!workforce.some((row) => (row.total ?? 0) > 0)) return null;
  const rows = workforce.toSorted((a, b) => (b.total ?? -1) - (a.total ?? -1));
  const name = (row: { cadre: string }) => FHSIS_CADRES[row.cadre] ?? row.cadre;
  const said = (value: number | null) => (value === null ? "not reported" : number(value));
  const split = (row: (typeof rows)[number]) => row.lgu_hired !== null && row.doh_hired !== null;
  const unsplit = rows.some((row) => !split(row) && (row.total ?? 0) > 0);
  const differ = rows.filter(
    (row) => split(row) && row.total !== null && row.lgu_hired! + row.doh_hired! !== row.total,
  );
  const legend: AnalyticsMark[] = [
    { label: "Hired by the LGU", fill: THIS_AREA, shape: "block" },
    { label: "Hired by the DOH", fill: COUNTRY, shape: "block" },
    ...(unsplit
      ? [
          {
            label: "Who hired them is not fully reported",
            fill: PLACE_GREY,
            shape: "hatch",
          } satisfies AnalyticsMark,
        ]
      : []),
  ];
  return {
    notes: differ.length
      ? [
          `The source’s total is not the sum of its two parts: ${differ.map(name).join(", ")}. The number at the end of a bar is the source’s total.`,
        ]
      : [],
    chart: {
      kind: "stacked",
      about: "Each bar is one kind of health worker, by who hired them. The number is the total.",
      legend,
      rows: rows.map((row) => ({
        label: name(row),
        tip: `${name(row)}: LGU ${said(row.lgu_hired)}, DOH ${said(row.doh_hired)}, total ${said(row.total)}`,
        parts: split(row)
          ? [
              { value: row.lgu_hired!, fill: THIS_AREA },
              { value: row.doh_hired!, fill: COUNTRY },
            ]
          : row.total
            ? [{ value: row.total, fill: "hatch" }]
            : [],
        text: row.total === null ? "Total not reported" : number(row.total),
      })),
    },
  };
}

export type SpreadRow = {
  level: GeoLevel;
  areas: number;
  reported: number;
  lowest: string;
  highest: string;
};
const inFull = (i: FhsisIndicator) => (i.unit === "count" ? i.numerator : plotted(i));
const sayValue = (i: FhsisIndicator) =>
  i.unit === "count" ? number(i.numerator!) : fhsisRateLabel(i);
const capital = (text: string) => text.charAt(0).toUpperCase() + text.slice(1);

/**
 * Every area inside a place on one scale, a line for each level. One area far over 100% would press all the
 * others together, and its true coverage is unknown: such areas are counted at the end of the line.
 */
export function fhsisSpread(
  geo: GeoOption,
  indicator: FhsisIndicator,
  standing: FhsisStanding,
  spread: readonly FhsisSpreadLevel[],
): { chart: Kind<"strip">; rows: SpreadRow[]; empty: GeoLevel[]; over100: boolean } | null {
  const levels = spread.map(({ level, areas }) => {
    // Each value is worked out once: the country has some 1,700 areas, and sorting asks for each many times.
    const known = areas
      .flatMap(({ indicator: i }) => {
        const value = i.reported ? inFull(i) : null;
        return value === null ? [] : [{ i, value }];
      })
      .toSorted((a, b) => a.value - b.value);
    return { level, areas: areas.length, known, over: known.filter(({ i }) => i.over100).length };
  });
  const drawn = levels.filter(({ known }) => known.length);
  if (!drawn.some(({ known }) => known.length >= 2)) return null;
  const percent = isPercentUnit(indicator.unit);
  // A count of the whole place is far larger than any part of it: beside it they would all sit at zero.
  const marks =
    indicator.unit === "count" ? [] : marksOf(indicator, indicator.indicator_key, standing);
  const over = drawn.some((line) => line.over);
  return {
    over100: over || (percent && marks.some((m) => m.value > 100)),
    empty: levels.filter(({ known }) => !known.length).map(({ level }) => level),
    rows: levels.map(({ level, areas, known }) => ({
      level,
      areas,
      reported: known.length,
      lowest: known.length ? sayValue(known[0].i) : "Not reported",
      highest: known.length ? sayValue(known.at(-1)!.i) : "Not reported",
    })),
    chart: {
      kind: "strip",
      about: `Each line holds every area of one level that has a value: a dot for each or, where there are many, columns that are taller where more areas are.${over ? " Areas over 100% are counted at the end of the line, not placed on it." : ""}`,
      legend: [
        ...legendOf(geo, standing).filter((item) => marks.some((m) => m.shape === item.shape)),
        { label: "Areas", fill: PLACE_GREY, shape: "dot" },
      ],
      scale: percent ? { min: 0, max: 100, unit: "%" } : { min: 0, max: 0 },
      rows: drawn.map(({ level, areas, known, over: n }) => {
        const label = `${capital(areaNoun(level, areas))}: ${number(known.length)} of ${number(areas)}`;
        const beyond = n ? `+${number(n)} over 100%†` : "";
        return {
          label,
          tip: [`${label} with a value`, beyond && `${number(n)} over 100%†`]
            .filter(Boolean)
            .join("; "),
          values: known.filter(({ i }) => !i.over100).map(({ value }) => value),
          marks,
          text: beyond,
        };
      }),
    },
  };
}
