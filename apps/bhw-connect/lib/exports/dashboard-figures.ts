import "server-only";
import {
  fhsisBreakdownBars,
  fhsisChildBars,
  fhsisFigureFormat,
  fhsisProgramCharts,
  fhsisUnitLabel,
  isPercentUnit,
} from "@/lib/charts/fhsis";
import {
  FHSIS_OVER_100_NOTE,
  FHSIS_RELEASE_LABEL,
  fhsisBreakdownLabel,
  fhsisPeriodLabel,
  fhsisPrograms,
  fhsisRateLabel,
  getFhsisArea,
  getFhsisBreakdowns,
  getFhsisChildren,
  getFhsisDefinitions,
  type FhsisIndicator,
} from "@/lib/db/fhsis";
import { getGeoByCode } from "@/lib/db/geo";
import { getUucPhcChildren, type UucPhcChild } from "@/lib/db/uuc-phc";
import { FHSIS_CADRES } from "@/lib/fhsis/cadres";
import { NATIONAL_GEO_CODE } from "@/lib/filters/schema";
import { editionIssuanceLine, type UucEdition } from "@/lib/uuc-phc/editions";
import { sortUucChildren } from "@/lib/uuc-phc/order";
import type { DashboardBarFigure, DashboardFigure } from "./dashboard-file";
import type { DashboardFigureRef } from "./dashboard-links";
import { slugify } from "./query";

const FHSIS_SOURCE = `Department of Health, ${FHSIS_RELEASE_LABEL}`;
const NOT_REPORTED = "Not reported";
const cell = (value: number | null) => value ?? NOT_REPORTED;

/** The rate exactly as stored, or the page's own words for why there is none. */
const rateCell = (i: FhsisIndicator) =>
  i.reported && i.rate !== null ? i.rate : fhsisRateLabel(i);
const measureRow = (label: string, i: FhsisIndicator) => [
  label,
  rateCell(i),
  cell(i.numerator),
  cell(i.denominator),
  i.over100 ? "Over 100% (†)" : "",
];
const measureHead = (first: string, unit: string) => [
  first,
  unit === "count" ? "Rate" : `Rate (${fhsisUnitLabel(unit)})`,
  "Numerator",
  "Denominator",
  "Note",
];
const over100 = (rows: { over100: boolean }[]) =>
  rows.some((r) => r.over100) ? [FHSIS_OVER_100_NOTE] : [];

/** The regions of one edition of the list, in the order the page's own table gives them. */
export function uucRegionsFigure(children: UucPhcChild[], edition: UucEdition): DashboardBarFigure {
  const rows = sortUucChildren(children);
  const missing = rows.filter((c) => c.sharePct === null).map((c) => c.geoName);
  return {
    title: `Share of each region's barangays on the ${edition.year} list`,
    caption: `Philippines · ${edition.year} edition · Barangays on the list out of all barangays in the region`,
    data: rows.flatMap((c) =>
      c.sharePct === null
        ? []
        : [{ label: c.geoName, value: c.sharePct, count: c.nListed, geoCode: c.geoCode }],
    ),
    xLabel: "Barangays on the list (%)",
    yLabel: "Region",
    valueSuffix: "%",
    preserveOrder: true,
    table: [
      ["Region", "On the list", "All barangays", "Share (%)"],
      ...rows.map((c) => [c.geoName, c.nListed, c.nBarangays, c.sharePct ?? "Not available"]),
    ],
    notes: missing.length ? [`No share available: ${missing.join(", ")}.`] : [],
    source: `Department of Health. ${editionIssuanceLine(edition)}`,
    filename: slugify("uuc-phc", edition.year, "regions"),
  };
}

/**
 * The figure an address names, built from the readers and chart rules its page uses. `null`: there is no
 * such figure (the page shows none either). `"failed"`: the data could not be read.
 */
export async function readDashboardFigure(
  ref: DashboardFigureRef,
  edition: UucEdition | null,
): Promise<DashboardFigure | "failed" | null> {
  if (ref.figure === "uuc-regions") {
    if (!edition) return null;
    const children = await getUucPhcChildren(NATIONAL_GEO_CODE, "national", edition.slug);
    return children.length ? uucRegionsFigure(children, edition) : "failed";
  }
  const { geoCode, geoLevel } = ref;
  if (geoLevel === "barangay") return null;
  const geo = geoLevel === "national" ? null : await getGeoByCode(geoCode);
  if (geoLevel === "national" ? geoCode !== NATIONAL_GEO_CODE : geo?.geoLevel !== geoLevel)
    return null;
  const place = geo?.geoName ?? "Philippines";
  const filename = (...parts: string[]) => slugify("fhsis-2025", geoCode, ...parts);

  if (ref.figure === "fhsis-workforce") {
    const area = await getFhsisArea(geoCode, geoLevel);
    if (!area) return "failed";
    const data = area.workforce.flatMap((row) =>
      row.total === null || row.total <= 0
        ? []
        : [{ label: FHSIS_CADRES[row.cadre] ?? row.cadre, value: row.total }],
    );
    if (data.length < 2) return null;
    return {
      title: `Health workforce · ${place}`,
      caption: `LGU- and DOH-hired staff · ${FHSIS_RELEASE_LABEL}`,
      data,
      xLabel: "Staff",
      yLabel: "Cadre",
      table: [
        ["Cadre", "LGU hired", "DOH hired", "Total"],
        ...area.workforce.map((row) => [
          FHSIS_CADRES[row.cadre] ?? row.cadre,
          cell(row.lgu_hired),
          cell(row.doh_hired),
          cell(row.total),
        ]),
      ],
      notes: [
        "Only cadres with at least one reported staff member are drawn. Every cadre is in the CSV and XLSX files.",
      ],
      source: FHSIS_SOURCE,
      filename: filename("workforce"),
    };
  }

  if (ref.figure === "fhsis-program") {
    const area = await getFhsisArea(geoCode, geoLevel);
    if (!area) return "failed";
    const members = area.indicators.filter((i) => i.program_area === ref.program);
    const chart = fhsisProgramCharts(members).find((c) => c.unit === ref.unit);
    if (!chart) return null;
    const program = fhsisPrograms(area.indicators).find((p) => p.key === ref.program)!.label;
    const rows = members.filter((i) => i.unit === ref.unit);
    return {
      title: `${program}: ${chart.title.toLowerCase()} · ${place}`,
      caption: `${place} · ${FHSIS_RELEASE_LABEL}. Periods differ by indicator.`,
      data: chart.data,
      xLabel: chart.title,
      yLabel: "Indicator",
      valueSuffix: fhsisFigureFormat(chart.unit).valueSuffix,
      table: [
        [...measureHead("Indicator", ref.unit), "Period"],
        ...rows.map((i) => [...measureRow(i.label, i), fhsisPeriodLabel(i.indicator_key)]),
      ],
      notes: [
        ...(chart.available > chart.data.length
          ? [
              `The chart shows the highest ${chart.data.length} of ${chart.available}. The CSV and XLSX files hold them all.`,
            ]
          : []),
        ...over100(rows),
      ],
      source: FHSIS_SOURCE,
      filename: filename(ref.program, fhsisUnitLabel(ref.unit) === "%" ? "coverage" : ref.unit),
    };
  }

  const definition = (await getFhsisDefinitions())?.find((d) => d.indicator_key === ref.indicator);
  if (!definition) return null;
  const period = fhsisPeriodLabel(ref.indicator);

  if (ref.figure === "fhsis-areas") {
    const children = await getFhsisChildren(geoCode, geoLevel, ref.indicator);
    if (children === null) return "failed";
    const { data, missing } = fhsisChildBars(children);
    if (data.length < 2) return null;
    const { unit } = definition;
    return {
      title: `${definition.label} by area`,
      caption: `${place} · ${FHSIS_RELEASE_LABEL} · ${period}`,
      data,
      xLabel:
        unit === "count" ? "Count" : isPercentUnit(unit) ? "Coverage (%)" : fhsisUnitLabel(unit),
      yLabel: "Area",
      valueSuffix: fhsisFigureFormat(unit).valueSuffix,
      preserveOrder: true,
      table: [
        measureHead("Area", unit),
        ...children.map((c) => measureRow(c.geoName, c.indicator)),
      ],
      notes: [
        ...(missing.length ? [`No value reported: ${missing.join(", ")}.`] : []),
        `Denominator: ${definition.denominator_def}`,
        ...over100(children.map((c) => c.indicator)),
      ],
      source: FHSIS_SOURCE,
      filename: filename("areas", ref.indicator),
    };
  }

  const breakdowns = await getFhsisBreakdowns(geoCode, geoLevel);
  if (breakdowns === null) return "failed";
  const rows = breakdowns.filter((b) => b.indicator_key === ref.indicator);
  const bars = fhsisBreakdownBars(
    definition.unit,
    rows.map((b) => ({ ...b, label: fhsisBreakdownLabel(b.breakdown) })),
  );
  if (!bars) return null;
  return {
    title: `${definition.label}: age and sex · ${place}`,
    caption: `${period} · ${FHSIS_RELEASE_LABEL}. Groups overlap; do not add them.`,
    data: bars.data,
    xLabel: bars.unit === "count" ? "Count" : fhsisUnitLabel(bars.unit),
    yLabel: "Group",
    valueSuffix: fhsisFigureFormat(bars.unit).valueSuffix,
    preserveOrder: true,
    table: [
      measureHead("Group", definition.unit),
      ...rows.map((b) => measureRow(fhsisBreakdownLabel(b.breakdown), b)),
    ],
    notes: [`Denominator: ${definition.denominator_def}`, ...over100(rows)],
    source: FHSIS_SOURCE,
    filename: filename("age-sex", ref.indicator),
  };
}
