import "server-only";
import { drawAnalytics, type AnalyticsChart } from "@/lib/cards/analytics-svg";
import { WIDE } from "@/lib/cards/chart-svg";
import {
  fhsisBreakdownBars,
  fhsisChildBars,
  fhsisFigureFormat,
  fhsisProgramCharts,
  fhsisUnitLabel,
  isPercentUnit,
} from "@/lib/charts/fhsis";
import {
  FHSIS_HEADLINE_KEYS,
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
  getFhsisScorecard,
  getFhsisSpread,
  type FhsisIndicator,
} from "@/lib/db/fhsis";
import { getGeoByCode, type GeoOption } from "@/lib/db/geo";
import { getUucPhcChildren, type UucPhcChild } from "@/lib/db/uuc-phc";
import { FHSIS_CADRES } from "@/lib/fhsis/cadres";
import { NATIONAL_GEO_CODE } from "@/lib/filters/schema";
import {
  areaNoun,
  fhsisCountBars,
  fhsisHeadlines,
  fhsisProgramDots,
  fhsisScorecard,
} from "@/lib/health-services/charts";
import {
  CAUSES_NOTE,
  fhsisAgePyramid,
  fhsisGroupBars,
  fhsisLeadingCauses,
  fhsisSpread,
  fhsisStaffBars,
  isCityOrMunicipality,
  morbidityGroups,
} from "@/lib/health-services/depth-charts";
import { getFhsisStanding, measureOf } from "@/lib/health-services/standing";
import { editionIssuanceLine, type UucEdition } from "@/lib/uuc-phc/editions";
import { sortUucChildren } from "@/lib/uuc-phc/order";
import type { DashboardBarFigure, DashboardFigure } from "./dashboard-file";
import type { DashboardFigureRef, FhsisAnalyticsRef } from "./dashboard-links";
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

const drawnFigure = (chart: AnalyticsChart) => ({
  drawn: drawAnalytics(chart, WIDE),
  about: chart.about,
});
const over100Of = (areas: { indicators: FhsisIndicator[] }[]) =>
  over100(areas.flatMap((area) => area.indicators));
/** One row for each measure of each area: a sheet a person can filter. */
const longTable = (areas: { geoName: string; indicators: FhsisIndicator[] }[]) => [
  ["Area", "Measure", "Period", "Rate (%)", "Numerator", "Denominator", "Note"],
  ...areas.flatMap((area) =>
    area.indicators.map((i) => {
      const [label, ...values] = measureRow(i.label, i);
      return [area.geoName, label, fhsisPeriodLabel(i.indicator_key), ...values];
    }),
  ),
];

/** The figures of the layout behind BHW_ANALYTICS_FHSIS. */
async function readAnalyticsFigure(
  ref: FhsisAnalyticsRef,
  geo: GeoOption,
  filename: (...parts: string[]) => string,
): Promise<DashboardFigure | "failed" | null> {
  const shared = { source: FHSIS_SOURCE, caption: `${geo.geoName} · ${FHSIS_RELEASE_LABEL}` };
  if (ref.figure === "fhsis-scorecard") {
    const [rows, order] = await Promise.all([
      getFhsisScorecard(geo.geoCode, geo.geoLevel),
      getFhsisChildren(geo.geoCode, geo.geoLevel, ref.indicator),
    ]);
    if (rows === null || order === null) return "failed";
    const { chart, areas, empty } = fhsisScorecard(
      rows,
      order.map((area) => area.geoCode),
    );
    if (!chart) return null;
    return {
      ...shared,
      ...drawnFigure(chart),
      title: `Program scorecard · ${geo.geoName}`,
      caption: `${shared.caption}. Periods differ by measure. Not a ranking of areas.`,
      table: longTable(areas),
      notes: [
        ...(empty.length ? [`No area reported a rate: ${empty.join(", ")}.`] : []),
        ...over100Of(areas),
      ],
      filename: filename("scorecard"),
    };
  }

  if (ref.figure === "fhsis-ages" || ref.figure === "fhsis-groups") {
    // The page has neither for a city or municipality: no address may either.
    if (isCityOrMunicipality(geo)) return null;
    const ages = ref.figure === "fhsis-ages";
    const [definitions, found] = await Promise.all([
      getFhsisDefinitions(),
      getFhsisBreakdowns(geo.geoCode, geo.geoLevel, ages ? ref.indicator : undefined),
    ]);
    const definition = definitions?.find((d) => d.indicator_key === ref.indicator);
    if (!definitions || found === null) return "failed";
    if (!definition || (definition.program_area === "morbidity") !== ages) return null;
    const groups = found.filter((g) => g.indicator_key === ref.indicator);
    const period = fhsisPeriodLabel(ref.indicator);
    if (ages) {
      const pyramid = fhsisAgePyramid(geo, groups);
      if (!pyramid) return null;
      return {
        ...shared,
        ...drawnFigure(pyramid.chart),
        title: `${definition.label}: cases by age and sex · ${geo.geoName}`,
        caption: `${shared.caption} · ${period}. Case reports, not unique patients.`,
        table: [
          ["Age group", "Sex", "Reported cases"],
          ...morbidityGroups(groups).map((g) => [g.age, g.sex, cell(g.cases)]),
        ],
        notes: [
          "Ages and sexes are different views of the same cases; do not add them together.",
          "Counts only: the source supplies no matching population denominators.",
        ],
        filename: filename("ages", ref.indicator),
      };
    }
    const bars = fhsisGroupBars({ ...definition, ...groups[0] }, groups);
    if (!bars) return null;
    return {
      ...shared,
      ...drawnFigure(bars.chart),
      title: `${definition.label}: age and sex · ${geo.geoName}`,
      caption: `${shared.caption} · ${period}. Groups overlap; do not add them.`,
      table: [
        measureHead("Group", definition.unit),
        ...groups.map((g) => measureRow(fhsisBreakdownLabel(g.breakdown), g)),
      ],
      notes: [`Denominator: ${definition.denominator_def}`, ...over100(groups)],
      filename: filename("groups", ref.indicator),
    };
  }

  const [area, standing] = await Promise.all([
    getFhsisArea(geo.geoCode, geo.geoLevel),
    getFhsisStanding(geo.geoCode, geo.geoLevel),
  ]);
  if (!area) return "failed";
  if (ref.figure === "fhsis-headlines") {
    const headlines = fhsisHeadlines(geo, area.indicators, standing);
    if (!headlines) return null;
    const only = (indicators: FhsisIndicator[]) =>
      FHSIS_HEADLINE_KEYS.flatMap((key) => measureOf({ indicators }, key) ?? []);
    const areas = [
      { geoName: geo.geoName, indicators: only(area.indicators) },
      ...standing.larger.flatMap((larger) =>
        larger.area ? [{ geoName: larger.geoName, indicators: only(larger.area.indicators) }] : [],
      ),
      ...(standing.siblings ?? [])
        .filter((sibling) => sibling.geoCode !== geo.geoCode)
        .map((sibling) => ({ ...sibling, indicators: only(sibling.indicators) })),
    ];
    return {
      ...shared,
      ...drawnFigure(headlines.chart),
      title: `Health services delivered · ${geo.geoName}`,
      caption: `${shared.caption}. Periods differ by measure.`,
      table: longTable(areas),
      notes: [
        ...(standing.siblings === null ? ["The areas beside this one could not be read."] : []),
        ...over100Of(areas),
      ],
      filename: filename("headlines"),
    };
  }

  if (ref.figure === "fhsis-causes") {
    const found = fhsisLeadingCauses(geo, area.indicators, standing);
    if (!found) return null;
    return {
      ...shared,
      ...drawnFigure(found.chart),
      title: `Leading reported causes of illness · ${geo.geoName}`,
      caption: `${shared.caption} · ${fhsisPeriodLabel(found.causes[0].indicator_key)}. Cases per 100,000 people.`,
      table: [
        [
          "Disease",
          "Rate (per 100,000)",
          "Cases",
          ...standing.larger.map((larger) => `${larger.geoName} (per 100,000)`),
        ],
        ...area.indicators
          .filter((i) => i.program_area === "morbidity")
          .toSorted((a, b) => (b.rate ?? -1) - (a.rate ?? -1))
          .map((i) => [
            i.label,
            rateCell(i),
            cell(i.numerator),
            ...standing.larger.map((larger) => {
              const other = measureOf(larger.area, i.indicator_key);
              return other ? rateCell(other) : "Not available";
            }),
          ]),
      ],
      notes: [CAUSES_NOTE, ...cut(found.causes.length, found.available)],
      filename: filename("leading-causes"),
    };
  }
  if (ref.figure === "fhsis-staff") {
    const staff = fhsisStaffBars(area.workforce);
    if (!staff) return null;
    return {
      ...shared,
      ...drawnFigure(staff.chart),
      title: `Health workforce by who hired them · ${geo.geoName}`,
      table: [
        ["Cadre", "LGU hired", "DOH hired", "Total"],
        ...area.workforce.map((row) => [
          FHSIS_CADRES[row.cadre] ?? row.cadre,
          cell(row.lgu_hired),
          cell(row.doh_hired),
          cell(row.total),
        ]),
      ],
      notes: staff.notes,
      filename: filename("staff"),
    };
  }
  if (ref.figure === "fhsis-spread") {
    const indicator = measureOf(area, ref.indicator);
    if (!indicator) return null;
    const spread = await getFhsisSpread(geo.geoCode, geo.geoLevel, ref.indicator);
    if (spread === null) return "failed";
    const found = fhsisSpread(geo, indicator, standing, spread);
    if (!found) return null;
    return {
      ...shared,
      ...drawnFigure(found.chart),
      title: `${indicator.label}: every area · ${geo.geoName}`,
      caption: `${shared.caption} · ${fhsisPeriodLabel(ref.indicator)}. Not a ranking of areas.`,
      table: [
        ["Level", ...measureHead("Area", indicator.unit)],
        ...spread.flatMap(({ level, areas }) =>
          areas.map((a) => [areaNoun(level, 1), ...measureRow(a.geoName, a.indicator)]),
        ),
      ],
      notes: [
        `Denominator: ${indicator.denominator_def}`,
        ...(found.over100 ? [FHSIS_OVER_100_NOTE] : []),
      ],
      filename: filename("spread", ref.indicator),
    };
  }

  const members = area.indicators.filter((i) => i.program_area === ref.program);
  const program = fhsisPrograms(area.indicators).find((p) => p.key === ref.program)?.label;
  const caption = `${shared.caption}. Periods differ by indicator.`;
  if (ref.figure === "fhsis-counts") {
    const bars = fhsisCountBars(ref.program, members);
    if (!bars) return null;
    const rows = members.filter((i) => i.unit === "count");
    return {
      ...shared,
      title: `${program}: counts · ${geo.geoName}`,
      caption,
      data: bars.data,
      xLabel: "Count",
      yLabel: "Indicator",
      table: [
        ["Indicator", "Count", "Period"],
        ...rows.map((i) => [i.label, cell(i.numerator), fhsisPeriodLabel(i.indicator_key)]),
      ],
      notes: [
        "These counts can overlap; do not add them.",
        ...cut(bars.data.length, bars.available),
      ],
      filename: filename(ref.program, "counts"),
    };
  }
  const dots = fhsisProgramDots(geo, members, standing);
  if (!dots) return null;
  const rows = members.filter((i) => isPercentUnit(i.unit));
  return {
    ...shared,
    ...drawnFigure(dots.chart),
    title: `${program}: coverage (%) · ${geo.geoName}`,
    caption,
    table: [
      [
        ...measureHead("Indicator", "percent"),
        "Period",
        ...standing.larger.map((larger) => `${larger.geoName} (%)`),
      ],
      ...rows.map((i) => [
        ...measureRow(i.label, i),
        fhsisPeriodLabel(i.indicator_key),
        ...standing.larger.map((larger) => {
          const other = measureOf(larger.area, i.indicator_key);
          return other ? rateCell(other) : "Not available";
        }),
      ]),
    ],
    notes: [
      ...cut(dots.shown, dots.available),
      ...over100([
        ...rows,
        ...standing.larger.flatMap((larger) =>
          rows.flatMap((i) => measureOf(larger.area, i.indicator_key) ?? []),
        ),
      ]),
    ],
    filename: filename(ref.program, "coverage"),
  };
}
const cut = (shown: number, available: number) =>
  available > shown
    ? [
        `The chart shows the highest ${shown} of ${available}. The CSV and XLSX files hold them all.`,
      ]
    : [];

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

  if (
    ref.figure !== "fhsis-areas" &&
    ref.figure !== "fhsis-breakdown" &&
    ref.figure !== "fhsis-program" &&
    ref.figure !== "fhsis-workforce"
  )
    return readAnalyticsFigure(
      ref,
      geo ?? { geoCode, geoLevel, geoName: place, incomeClass: null },
      filename,
    );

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
