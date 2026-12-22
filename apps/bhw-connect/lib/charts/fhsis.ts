import type { BarDatum } from "./bar-chart";

/**
 * Chart data for the FHSIS dashboard. Every chart holds one unit only: percentages, rates per
 * population and plain counts never share an axis, and rates are never summed or averaged.
 */
type Measure = {
  indicator_key: string;
  label: string;
  unit: string;
  rate: number | null;
  numerator: number | null;
  over100: boolean;
  reported: boolean;
};

export const isPercentUnit = (unit: string) => unit.startsWith("percent");

/** The unit as a reader says it: "%", "per 100,000 population", "persons per barangay". */
export function fhsisUnitLabel(unit: string): string {
  if (isPercentUnit(unit)) return "%";
  if (unit === "count") return "count";
  if (unit.startsWith("persons per ")) return unit;
  const per = unit.indexOf("per ");
  return per >= 0 ? unit.slice(per) : unit;
}

/** How a FigureView shows values in this unit. Rates are not shares of a total: no "% of total". */
export function fhsisFigureFormat(unit: string): {
  valueFormat: "percent" | "count";
  valueSuffix?: string;
  tableKind: "percent" | "amount";
} {
  return isPercentUnit(unit)
    ? { valueFormat: "percent", valueSuffix: "%", tableKind: "percent" }
    : unit === "count"
      ? { valueFormat: "count", tableKind: "amount" }
      : { valueFormat: "count", valueSuffix: ` ${fhsisUnitLabel(unit)}`, tableKind: "amount" };
}

const roundRate = (unit: string, value: number) =>
  isPercentUnit(unit) ? value : Math.round(value * 10) / 10;

export const FHSIS_CHART_LIMIT = 25;

export type FhsisChartGroup = {
  unit: string;
  title: string;
  data: BarDatum[];
  /** How many indicators had a rate; more than `data.length` when the chart shows the top ones. */
  available: number;
};

/** One bar chart per unit for a program's reported rates, highest first; counts are left to the table. */
export function fhsisProgramCharts(indicators: Measure[]): FhsisChartGroup[] {
  const units = [...new Set(indicators.map((i) => i.unit))].filter((u) => u !== "count");
  return units.flatMap((unit) => {
    const rated = indicators
      .filter((i) => i.unit === unit && i.reported && i.rate !== null)
      .sort((a, b) => (b.rate as number) - (a.rate as number));
    if (rated.length < 2) return [];
    const label = fhsisUnitLabel(unit);
    return [
      {
        unit,
        title: label === "%" ? "Coverage (%)" : label.charAt(0).toUpperCase() + label.slice(1),
        data: rated.slice(0, FHSIS_CHART_LIMIT).map((i) => ({
          label: i.label + (i.over100 ? " †" : ""),
          value: roundRate(unit, i.rate as number),
          ...(isPercentUnit(unit) && i.numerator !== null ? { count: i.numerator } : {}),
        })),
        available: rated.length,
      },
    ];
  });
}

type ChildMeasure = { geoCode: string; geoName: string; indicator: Measure };

/** Child areas with a value, for a ranked bar chart; areas without one are named separately. */
export function fhsisChildBars(children: ChildMeasure[]): {
  data: BarDatum[];
  missing: string[];
} {
  const data: BarDatum[] = [];
  const missing: string[] = [];
  for (const child of children) {
    const { indicator } = child;
    const value = indicator.unit === "count" ? indicator.numerator : indicator.rate;
    if (!indicator.reported || value === null) {
      missing.push(child.geoName);
      continue;
    }
    data.push({
      label: child.geoName + (indicator.over100 ? " †" : ""),
      value: roundRate(indicator.unit, value),
      geoCode: child.geoCode,
      ...(isPercentUnit(indicator.unit) && indicator.numerator !== null
        ? { count: indicator.numerator }
        : {}),
    });
  }
  return { data, missing };
}

type BreakdownMeasure = Omit<Measure, "indicator_key" | "label"> & { label: string };

/**
 * A breakdown's groups in source order: rates when at least two groups have one, otherwise counts.
 * Age groups and sexes overlap, so neither view is a share of a total.
 */
export function fhsisBreakdownBars(
  unit: string,
  rows: BreakdownMeasure[],
): { data: BarDatum[]; unit: string } | null {
  const withRate = rows.filter((r) => r.reported && r.rate !== null);
  if (unit !== "count" && withRate.length >= 2)
    return {
      unit,
      data: withRate.map((r) => ({
        label: r.label + (r.over100 ? " †" : ""),
        value: roundRate(unit, r.rate as number),
      })),
    };
  const withCount = rows.filter((r) => r.reported && r.numerator !== null);
  if (withCount.length < 2) return null;
  return {
    unit: "count",
    data: withCount.map((r) => ({ label: r.label, value: r.numerator as number })),
  };
}
