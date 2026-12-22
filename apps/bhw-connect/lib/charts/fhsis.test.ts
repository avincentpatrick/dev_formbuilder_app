import { describe, expect, it } from "vitest";
import {
  fhsisBreakdownBars,
  fhsisChildBars,
  fhsisFigureFormat,
  fhsisProgramCharts,
  fhsisUnitLabel,
  FHSIS_CHART_LIMIT,
} from "./fhsis";

const PERCENT = "percent (0-100, may exceed)";
const PER_100K = "cases per 100,000 population";
const measure = (over: Partial<Parameters<typeof fhsisProgramCharts>[0][number]>) => ({
  indicator_key: "k",
  label: "Measure",
  unit: PERCENT,
  rate: 50,
  numerator: 10,
  over100: false,
  reported: true,
  ...over,
});

describe("FHSIS units", () => {
  it("names each unit as a reader says it", () => {
    expect(fhsisUnitLabel(PERCENT)).toBe("%");
    expect(fhsisUnitLabel(PER_100K)).toBe("per 100,000 population");
    expect(fhsisUnitLabel("deaths per 1,000 live births")).toBe("per 1,000 live births");
    expect(fhsisUnitLabel("persons per barangay")).toBe("persons per barangay");
    expect(fhsisUnitLabel("count")).toBe("count");
  });
  it("never presents a rate or a count as a share of a total", () => {
    expect(fhsisFigureFormat(PERCENT)).toEqual({
      valueFormat: "percent",
      valueSuffix: "%",
      tableKind: "percent",
    });
    expect(fhsisFigureFormat(PER_100K)).toEqual({
      valueFormat: "count",
      valueSuffix: " per 100,000 population",
      tableKind: "amount",
    });
    expect(fhsisFigureFormat("count").tableKind).toBe("amount");
  });
});

describe("FHSIS program charts", () => {
  it("draws one chart per unit, highest first, and leaves counts to the table", () => {
    const charts = fhsisProgramCharts([
      measure({ label: "A", rate: 40 }),
      measure({ label: "B", rate: 104, over100: true }),
      measure({ label: "C", unit: PER_100K, rate: 12.345 }),
      measure({ label: "D", unit: PER_100K, rate: 3 }),
      measure({ label: "E", unit: "count", rate: null }),
      measure({ label: "F", unit: "count", rate: null }),
      measure({ label: "G", rate: null }),
      measure({ label: "H", rate: 90, reported: false }),
    ]);
    expect(charts.map((c) => c.title)).toEqual(["Coverage (%)", "Per 100,000 population"]);
    expect(charts[0].data).toEqual([
      { label: "B †", value: 104, count: 10 },
      { label: "A", value: 40, count: 10 },
    ]);
    expect(charts[1].data.map((d) => d.value)).toEqual([12.3, 3]);
  });
  it("skips a unit with fewer than two rates and caps a long program", () => {
    expect(fhsisProgramCharts([measure({})])).toEqual([]);
    const many = Array.from({ length: FHSIS_CHART_LIMIT + 5 }, (_, n) =>
      measure({ label: `M${n}`, unit: PER_100K, rate: n }),
    );
    const [chart] = fhsisProgramCharts(many);
    expect(chart.data).toHaveLength(FHSIS_CHART_LIMIT);
    expect(chart.available).toBe(FHSIS_CHART_LIMIT + 5);
    expect(chart.data[0].label).toBe(`M${FHSIS_CHART_LIMIT + 4}`);
  });
});

describe("FHSIS child-area bars", () => {
  it("charts areas with a value and names the ones without", () => {
    const result = fhsisChildBars([
      { geoCode: "01", geoName: "North", indicator: measure({ rate: 101, over100: true }) },
      { geoCode: "02", geoName: "South", indicator: measure({ reported: false, rate: null }) },
      { geoCode: "03", geoName: "East", indicator: measure({ rate: null }) },
      {
        geoCode: "04",
        geoName: "West",
        indicator: measure({ unit: "count", rate: null, numerator: 7 }),
      },
    ]);
    expect(result.data).toEqual([
      { label: "North †", value: 101, geoCode: "01", count: 10 },
      { label: "West", value: 7, geoCode: "04" },
    ]);
    expect(result.missing).toEqual(["South", "East"]);
  });
});

describe("FHSIS breakdown bars", () => {
  const row = (label: string, rate: number | null, numerator: number | null) => ({
    label,
    unit: PERCENT,
    rate,
    numerator,
    over100: false,
    reported: true,
  });
  it("prefers rates, falls back to counts, and draws nothing for a single group", () => {
    expect(fhsisBreakdownBars(PERCENT, [row("Male", 40, 4), row("Female", 60, 6)])).toEqual({
      unit: PERCENT,
      data: [
        { label: "Male", value: 40 },
        { label: "Female", value: 60 },
      ],
    });
    expect(fhsisBreakdownBars(PERCENT, [row("Male", null, 4), row("Female", null, 6)])).toEqual({
      unit: "count",
      data: [
        { label: "Male", value: 4 },
        { label: "Female", value: 6 },
      ],
    });
    expect(fhsisBreakdownBars(PERCENT, [row("Male", 40, 4)])).toBeNull();
  });
});
